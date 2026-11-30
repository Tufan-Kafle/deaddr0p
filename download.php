<?php

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

require __DIR__ . '/config.php';
require __DIR__ . '/attachment_helpers.php';

if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit('Forbidden.');
}

$grantToken = $_POST['grant_token'] ?? null;
if (!is_string($grantToken) || !preg_match('/^[a-f0-9]{64}$/D', $grantToken)) {
    http_response_code(410);
    exit('This attachment is no longer available.');
}

$grant = $_SESSION['download_grants'][$grantToken] ?? null;
if ($grant === null || $grant['expires_at'] <= time()) {
    unset($_SESSION['download_grants'][$grantToken]);
    http_response_code(410);
    exit('This attachment is no longer available.');
}

$storedName = $grant['stored_filename'];
$mime = $grant['mime_type'];
$file = attachmentPath($storedName);
$extension = pathinfo($storedName, PATHINFO_EXTENSION);
$handle = $file !== null && (ATTACHMENT_TYPES[$extension] ?? null) === $mime
    ? @fopen($file, 'rb') : false;
$size = $handle !== false ? (@fstat($handle)['size'] ?? 0) : 0;
$actorId = $_SESSION['user_id'] ?? null;

// A valid grant is single-attempt, even if the file or connection fails.
unset($_SESSION['download_grants'][$grantToken]);
ignore_user_abort(true);
$sessionSaved = @session_write_close();
if (!$sessionSaved || $handle === false || $size <= 0) {
    if ($handle !== false) {
        fclose($handle);
    }
    http_response_code($sessionSaved ? 410 : 503);
    exit('This attachment is no longer available.');
}

$filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', $grant['original_filename']);
$filename = trim($filename, ' .');
if ($filename === '') {
    $filename = 'attachment.' . $extension;
}

// Public deployments require HTTPS to protect drop URLs and sessions.
header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . $size);

$sent = @fpassthru($handle);
fclose($handle);
removeAttachmentFile($storedName);

if ($sent === $size && !connection_aborted()) {
    try {
        logDropEvent($conn, $grant['note_id'], $actorId, 'DOWNLOADED', 'Attachment streamed.');
    } catch (mysqli_sql_exception $error) {
        error_log('DeadDrop download audit failed.');
    }
}
