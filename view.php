<?php

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');

require __DIR__ . '/config.php';
require __DIR__ . '/attachment_helpers.php';

$method = $_SERVER['REQUEST_METHOD'];
$isReveal = $method === 'POST';
if ($method !== 'GET' && !$isReveal) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}
if ($isReveal && !verifyCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Forbidden.');
}

function expireViewedDrop($conn, $noteId)
{
    $stmt = mysqli_prepare($conn, "
        UPDATE notes SET status = 'expired', content = ''
        WHERE id = ? AND status = 'active' AND expires_at <= NOW()
    ");
    mysqli_stmt_bind_param($stmt, 'i', $noteId);
    mysqli_stmt_execute($stmt);
    $expired = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    return $expired;
}

$hasToken = array_key_exists('token', $_GET);
$hasId = array_key_exists('id', $_GET);
$token = $_GET['token'] ?? null;
$requestedId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1, 'max_range' => 4294967295],
]);
$actorId = $_SESSION['user_id'] ?? null;
$mode = null;
if ($hasToken && !$hasId && is_string($token) && preg_match('/^[a-f0-9]{64}$/iD', $token)) {
    $mode = 'link';
    $tokenHash = hash('sha256', $token);
} elseif ($hasId && !$hasToken && $requestedId !== false) {
    requireLogin();
    $mode = 'inbox';
}

$available = false;
$revealed = false;
$grantToken = null;
$transactionStarted = false;
if ($mode !== null) {
    try {
        mysqli_begin_transaction($conn);
        $transactionStarted = true;

        $contentColumn = $isReveal ? 'n.content' : "''";
        $scope = $mode === 'link' ? 'n.token_hash = ? AND n.recipient_id IS NULL' : 'n.id = ? AND n.recipient_id = ?';
        $stmt = mysqli_prepare($conn, "
            SELECT n.id, n.title, $contentColumn, u.username, n.status, n.views_remaining, n.expires_at,
                   a.stored_name, a.original_name, a.mime_type, a.file_size
            FROM notes n
            INNER JOIN users u ON n.sender_id = u.id
            LEFT JOIN attachments a ON a.note_id = n.id
            WHERE $scope
            ORDER BY a.id
            LIMIT 1 FOR UPDATE
        ");
        if ($mode === 'link') {
            mysqli_stmt_bind_param($stmt, 's', $tokenHash);
        } else {
            mysqli_stmt_bind_param($stmt, 'ii', $requestedId, $actorId);
        }
        mysqli_stmt_execute($stmt);
        $noteId = 0;
        $title = '';
        $content = '';
        $sender = '';
        $status = '';
        $viewsRemaining = null;
        $expiresAt = null;
        $storedName = null;
        $originalName = null;
        $mimeType = null;
        $fileSize = null;
        mysqli_stmt_bind_result($stmt, $noteId, $title, $content, $sender, $status, $viewsRemaining,
            $expiresAt, $storedName, $originalName, $mimeType, $fileSize);
        $found = mysqli_stmt_fetch($stmt) === true;
        mysqli_stmt_close($stmt);

        $expired = $found && $status === 'active' && $expiresAt !== null && expireViewedDrop($conn, $noteId);
        $available = $found && $status === 'active' && $viewsRemaining > 0 && !$expired;
        $grant = null;

        if ($isReveal && $available) {
            if (attachmentPath($storedName) !== null) {
                // Grants end before the five-minute request-triggered file cleanup.
                $grantToken = bin2hex(random_bytes(32));
                $grant = [
                    'stored_filename' => $storedName,
                    'original_filename' => $originalName,
                    'mime_type' => $mimeType,
                    'note_id' => $noteId,
                    'expires_at' => time() + 240,
                ];
            }

            $stmt = mysqli_prepare($conn, "
                UPDATE notes SET views_remaining = 0, status = 'burned', content = '', redeemed_at = NOW()
                WHERE id = ? AND status = 'active' AND views_remaining > 0
                  AND (expires_at IS NULL OR expires_at > NOW())
            ");
            mysqli_stmt_bind_param($stmt, 'i', $noteId);
            mysqli_stmt_execute($stmt);
            $revealed = mysqli_stmt_affected_rows($stmt) === 1;
            mysqli_stmt_close($stmt);

            if ($revealed) {
                logDropEvent($conn, $noteId, $actorId, 'REDEEMED', 'Drop revealed and consumed.');
            } else {
                $available = false;
                $expired = expireViewedDrop($conn, $noteId);
            }
        }

        mysqli_commit($conn);
        $transactionStarted = false;

        if ($expired) {
            removeAttachmentFile($storedName);
        }
        if ($revealed && $grant !== null) {
            foreach ($_SESSION['download_grants'] ?? [] as $key => $previousGrant) {
                if ($previousGrant['expires_at'] <= time()) {
                    unset($_SESSION['download_grants'][$key]);
                }
            }
            $_SESSION['download_grants'][$grantToken] = $grant;
        }
    } catch (Throwable $error) {
        if ($transactionStarted) {
            try {
                mysqli_rollback($conn);
            } catch (mysqli_sql_exception $rollbackError) {
                error_log('DeadDrop viewer rollback failed.');
            }
        }
        error_log('DeadDrop viewer operation failed.');
        $available = false;
        $revealed = false;
        http_response_code(503);
    }
}
if (!$available && http_response_code() !== 503) {
    http_response_code(404);
}
$backPage = $actorId === null ? 'login.php' : 'dashboard.php';
$backLabel = $actorId === null ? 'Sign in' : 'Back to dashboard';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>View a drop | DeadDrop</title>
    <link rel="stylesheet" href="style.css">
    <script src="script.js" defer></script>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="index.php">DeadDrop</a>
        <button type="button" class="secondary" id="themeBtn">Switch to dark mode</button>
    </header>
    <main class="page viewer-page">
        <section class="card">
            <?php if (!$available): ?>
                <h1>Drop unavailable</h1>
                <p>This drop is unavailable, expired, or has already been burned.</p>
            <?php else: ?>
                <h1><?= e($title) ?></h1>
                <p>From @<?= e($sender) ?></p>
                <?php if ($revealed): ?>
                    <p class="alert success" role="status">Drop consumed — this content cannot be retrieved again.</p>
                    <div class="revealed-note"><?= nl2br(e($content)) ?></div>
                    <?php if ($grantToken !== null): ?>
                        <div class="download-box">
                            <p class="attachment-badge"><?= e($originalName) ?> · <?= e(attachmentSizeLabel($fileSize)) ?></p>
                            <p>You have four minutes and one attempt to download this file.</p>
                            <form method="post" action="download.php">
                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                <input type="hidden" name="grant_token" value="<?= e($grantToken) ?>">
                                <button type="submit">Download Attachment (One-Time)</button>
                            </form>
                        </div>
                    <?php elseif ($originalName !== null): ?>
                        <p>The attachment is unavailable.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($originalName !== null): ?>
                        <p class="attachment-badge"><?= e($originalName) ?> · <?= e(attachmentSizeLabel($fileSize)) ?></p>
                    <?php endif; ?>
                    <p class="alert reveal-warning">Revealing this drop consumes its only view.</p>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <button type="submit">Reveal &amp; Burn Drop</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
            <p class="viewer-back"><a href="<?= e($backPage) ?>"><?= e($backLabel) ?></a></p>
        </section>
    </main>
</body>
</html>
