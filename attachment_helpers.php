<?php

const ATTACHMENT_TYPES = [
    'txt' => 'text/plain',
    'pdf' => 'application/pdf',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
];
const ATTACHMENT_MAX_BYTES = 2 * 1024 * 1024;

function exceedsPostLimit()
{
    $limit = trim((string) ini_get('post_max_size'));
    $amount = (int) $limit;
    $multiplier = match (strtoupper(substr($limit, -1))) {
        'K' => 1024,
        'M' => 1024 ** 2,
        'G' => 1024 ** 3,
        default => 1,
    };

    return $amount > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $amount * $multiplier;
}

function validateAttachment($file)
{
    if (!is_array($file) || !is_int($file['error'] ?? null) || !is_int($file['size'] ?? null)
        || !is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null)
    ) {
        throw new InvalidArgumentException('The attachment upload was malformed.');
    }
    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        || $file['size'] > ATTACHMENT_MAX_BYTES
    ) {
        throw new InvalidArgumentException('Attachments must be 2 MB or smaller.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] <= 0 || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('The attachment could not be uploaded or was empty.');
    }

    $size = @filesize($file['tmp_name']);
    if ($size !== $file['size']) {
        throw new InvalidArgumentException('The attachment size could not be verified.');
    }
    if (preg_match('/[\p{Cc}\p{Cf}]/u', $file['name']) !== 0) {
        throw new InvalidArgumentException('The attachment filename contains invalid characters.');
    }

    $name = basename(str_replace('\\', '/', $file['name']));
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!isset(ATTACHMENT_TYPES[$extension]) || preg_match('/\.(?:php\w*|phtml|html?|js|svg)\./i', $name)) {
        throw new InvalidArgumentException('Choose a TXT, PDF, PNG, or JPEG attachment.');
    }
    $finfo = @finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? @finfo_file($finfo, $file['tmp_name']) : false;
    if ($mime !== ATTACHMENT_TYPES[$extension]) {
        throw new InvalidArgumentException('The attachment contents do not match its file extension.');
    }

    $stem = substr($name, 0, -(strlen($extension) + 1));
    $stem = trim(str_replace(['<', '>', ':', '"', '|', '?', '*'], '_', $stem), ' .');
    $stem = mb_substr($stem, 0, 254 - strlen($extension), 'UTF-8');

    return [
        'tmp_path' => $file['tmp_name'],
        'original_name' => ($stem !== '' ? $stem : 'attachment') . '.' . $extension,
        'stored_name' => bin2hex(random_bytes(16)) . '.' . $extension,
        'mime_type' => $mime,
        'file_size' => $size,
    ];
}

function attachmentPath($storedName)
{
    if (!is_string($storedName) || basename($storedName) !== $storedName
        || !preg_match('/^[a-f0-9]{32}\.(txt|pdf|png|jpg|jpeg)$/D', $storedName)
    ) {
        return null;
    }
    $directory = realpath(__DIR__ . '/uploads');
    if ($directory === false) {
        return null;
    }
    $candidate = $directory . DIRECTORY_SEPARATOR . $storedName;
    clearstatcache(true, $candidate);
    $file = realpath($candidate);

    return $file !== false && dirname($file) === $directory && !is_link($candidate) && is_file($file)
        ? $file : null;
}

function removeAttachmentFile($storedName)
{
    $file = attachmentPath($storedName);
    if ($file !== null && !@unlink($file) && attachmentPath($storedName) !== null) {
        error_log('DeadDrop attachment cleanup failed.');
    }
}

function sweepExpiredDrops($conn)
{
    mysqli_query($conn, "
        UPDATE notes SET status = 'expired', content = ''
        WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= NOW()
    ");

    // Request-triggered cleanup retries files whose metadata still exists.
    $stmt = mysqli_prepare($conn, "
        SELECT a.stored_name FROM attachments a
        INNER JOIN notes n ON a.note_id = n.id
        WHERE n.status IN ('expired', 'revoked')
           OR (n.status = 'burned' AND n.redeemed_at <= NOW() - INTERVAL 5 MINUTE)
    ");
    mysqli_stmt_execute($stmt);
    $storedName = '';
    mysqli_stmt_bind_result($stmt, $storedName);
    while (mysqli_stmt_fetch($stmt)) {
        removeAttachmentFile($storedName);
    }
    mysqli_stmt_close($stmt);
}

function attachmentSizeLabel($bytes)
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1024 ** 2) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return number_format($bytes / 1024 ** 2, 1) . ' MB';
}

function logDropEvent($conn, $noteId, $actorId, $event, $details)
{
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
    $stmt = mysqli_prepare($conn, '
        INSERT INTO access_logs (note_id, actor_user_id, event_type, details, ip_address)
        VALUES (?, ?, ?, ?, ?)
    ');
    mysqli_stmt_bind_param($stmt, 'iisss', $noteId, $actorId, $event, $details, $ipAddress);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}
