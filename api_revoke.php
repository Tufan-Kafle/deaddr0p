<?php

$deferDbConnection = true;
require __DIR__ . '/config.php';
require __DIR__ . '/attachment_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (!isset($_SESSION['user_id'])) {
    respondJson(401, ['ok' => false, 'error' => 'Authentication required.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respondJson(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
    respondJson(403, ['ok' => false, 'error' => 'Your form expired. Please try again.']);
}

$postedId = $_POST['note_id'] ?? null;
$noteId = is_string($postedId) && preg_match('/^[1-9][0-9]{0,9}$/D', $postedId)
    ? filter_var($postedId, FILTER_VALIDATE_INT, ['options' => ['max_range' => 4294967295]])
    : false;
if ($noteId === false) {
    respondJson(400, ['ok' => false, 'error' => 'Invalid drop ID.']);
}

$userId = (int) $_SESSION['user_id'];
$transactionStarted = false;
try {
    $conn = connectDatabase();
    mysqli_begin_transaction($conn);
    $transactionStarted = true;

    $stmt = mysqli_prepare($conn, 'SELECT status FROM notes WHERE id = ? AND sender_id = ? FOR UPDATE');
    mysqli_stmt_bind_param($stmt, 'ii', $noteId, $userId);
    mysqli_stmt_execute($stmt);
    $status = '';
    mysqli_stmt_bind_result($stmt, $status);
    $found = mysqli_stmt_fetch($stmt) === true;
    mysqli_stmt_close($stmt);

    if (!$found) {
        mysqli_rollback($conn);
        respondJson(404, ['ok' => false, 'error' => 'Drop not found.']);
    }
    if ($status !== 'active') {
        mysqli_rollback($conn);
        respondJson(409, ['ok' => false, 'error' => "Drop is already $status.", 'status' => $status]);
    }

    $stmt = mysqli_prepare($conn, "
        UPDATE notes SET status = 'revoked', views_remaining = 0, content = ''
        WHERE id = ? AND (expires_at IS NULL OR expires_at > NOW())
    ");
    mysqli_stmt_bind_param($stmt, 'i', $noteId);
    mysqli_stmt_execute($stmt);
    $revoked = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);

    if ($revoked) {
        logDropEvent($conn, $noteId, $userId, 'REVOKED', 'Sender revoked the drop.');
    } else {
        $stmt = mysqli_prepare($conn, "UPDATE notes SET status = 'expired', content = '' WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $noteId);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    }

    $stmt = mysqli_prepare($conn, 'SELECT stored_name FROM attachments WHERE note_id = ?');
    mysqli_stmt_bind_param($stmt, 'i', $noteId);
    mysqli_stmt_execute($stmt);
    $storedName = '';
    mysqli_stmt_bind_result($stmt, $storedName);
    $files = [];
    while (mysqli_stmt_fetch($stmt)) {
        $files[] = $storedName;
    }
    mysqli_stmt_close($stmt);

    mysqli_commit($conn);
} catch (Throwable $error) {
    if ($transactionStarted) {
        try {
            mysqli_rollback($conn);
        } catch (mysqli_sql_exception $rollbackError) {
            error_log('DeadDrop revocation rollback failed.');
        }
    }
    error_log('DeadDrop revocation failed.');
    respondJson(500, ['ok' => false, 'error' => 'The drop could not be revoked. Please try again.']);
}

foreach ($files as $storedName) {
    removeAttachmentFile($storedName);
}
if (!$revoked) {
    respondJson(409, ['ok' => false, 'error' => 'Drop has already expired.', 'status' => 'expired']);
}
respondJson(200, ['ok' => true, 'note_id' => $noteId, 'status' => 'revoked']);
