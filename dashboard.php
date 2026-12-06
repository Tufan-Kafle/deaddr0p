<?php

require __DIR__ . '/config.php';
require __DIR__ . '/attachment_helpers.php';
require __DIR__ . '/dashboard_data.php';
requireLogin();

$userId = (int) $_SESSION['user_id'];
$method = $_SERVER['REQUEST_METHOD'];
$errors = [];
$title = '';
$recipientUsername = '';
$expiration = '1h';
$expirationMinutes = ['15m' => 15, '1h' => 60, '24h' => 1440, '7d' => 10080, 'never' => null];
$expirationLabels = ['15m' => '15 minutes', '1h' => '1 hour', '24h' => '24 hours', '7d' => '7 days', 'never' => 'Never'];
$shareUrl = null;
$emailLink = '';
$deliveredTo = null;
$sentDrops = [];
$receivedDrops = [];
$activity = [];

if ($method === 'GET') {
    $createdId = filter_var($_GET['created'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $createdDrop = [];
    if ($createdId !== false) {
        $createdDrop = $_SESSION['created_drops'][$createdId] ?? [];
        unset($_SESSION['created_drops'][$createdId]);
    }
    if (isset($createdDrop['token'])) {
        $shareUrl = APP_BASE_URL . '/view.php?token=' . $createdDrop['token'];
        $emailLink = 'mailto:?subject=' . rawurlencode('A DeadDrop for you')
            . '&body=' . rawurlencode('Open your DeadDrop: ' . $shareUrl);
    }
    $deliveredTo = $createdDrop['recipient'] ?? null;

    try {
        sweepExpiredDrops($conn);
    } catch (mysqli_sql_exception $error) {
        error_log('DeadDrop expiration sweep failed.');
        $errors[] = 'The expiration sweep is unavailable right now.';
    }
} elseif ($method === 'POST') {
    if (exceedsPostLimit()) {
        http_response_code(413);
        $errors[] = 'The upload exceeded the server request limit. Attachments must be 2 MB or smaller.';
    } elseif (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errors[] = 'Your form expired. Please try again.';
    } else {
        $postedTitle = $_POST['title'] ?? null;
        $postedContent = $_POST['content'] ?? null;
        $postedRecipient = $_POST['recipient_username'] ?? '';
        $postedExpiration = $_POST['expiration'] ?? null;
        $title = is_string($postedTitle) ? trim($postedTitle) : '';
        $content = is_string($postedContent) ? trim($postedContent) : '';
        $recipientUsername = is_string($postedRecipient) ? trim($postedRecipient) : '';

        if ($title === '' || mb_strlen($title, 'UTF-8') > 120) {
            $errors[] = 'Enter a title of 1 to 120 characters.';
        }
        if ($content === '' || mb_strlen($content, 'UTF-8') > 10000) {
            $errors[] = 'Enter a note of 1 to 10,000 characters.';
        }
        if (!is_string($postedRecipient) || mb_strlen($recipientUsername, 'UTF-8') > 30) {
            $errors[] = 'Enter a recipient username of up to 30 characters.';
        }
        if (!is_string($postedExpiration) || !array_key_exists($postedExpiration, $expirationMinutes)) {
            $errors[] = 'Choose an expiration from the list.';
        } else {
            $expiration = $postedExpiration;
        }

        $attachment = null;
        if (array_key_exists('attachment', $_FILES)) {
            try {
                $attachment = validateAttachment($_FILES['attachment']);
            } catch (InvalidArgumentException $error) {
                $errors[] = $error->getMessage();
            }
        }

        if (!$errors) {
            $recipientId = null;
            $resolvedUsername = '';
            $transactionStarted = false;
            $movedName = null;

            try {
                if ($recipientUsername !== '') {
                    $stmt = mysqli_prepare($conn, 'SELECT id, username FROM users WHERE username = ?');
                    mysqli_stmt_bind_param($stmt, 's', $recipientUsername);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_bind_result($stmt, $recipientId, $resolvedUsername);
                    $recipientFound = mysqli_stmt_fetch($stmt) === true;
                    mysqli_stmt_close($stmt);
                    if (!$recipientFound) {
                        $errors[] = 'No user found with that username.';
                    }
                }

                if (!$errors) {
                    $minutes = $expirationMinutes[$expiration];
                    $rawToken = bin2hex(random_bytes(32));
                    $tokenHash = hash('sha256', $rawToken);
                    $details = $recipientId === null ? 'Link drop created.' : 'Inbox drop created.';
                    mysqli_begin_transaction($conn);
                    $transactionStarted = true;

                    $stmt = mysqli_prepare($conn, "
                        INSERT INTO notes (sender_id, recipient_id, token_hash, title, content,
                                           views_remaining, status, expires_at)
                        VALUES (?, ?, ?, ?, ?, 1, 'active', DATE_ADD(NOW(), INTERVAL ? MINUTE))
                    ");
                    mysqli_stmt_bind_param($stmt, 'iisssi', $userId, $recipientId, $tokenHash, $title, $content, $minutes);
                    mysqli_stmt_execute($stmt);
                    $noteId = mysqli_insert_id($conn);
                    mysqli_stmt_close($stmt);

                    if ($attachment !== null) {
                        $directory = realpath(__DIR__ . '/uploads');
                        $destination = $directory . DIRECTORY_SEPARATOR . $attachment['stored_name'];
                        if ($directory === false || file_exists($destination) || is_link($destination)
                            || !@move_uploaded_file($attachment['tmp_path'], $destination)
                        ) {
                            throw new RuntimeException('Unable to store attachment.');
                        }
                        $movedName = $attachment['stored_name'];
                        $stmt = mysqli_prepare($conn, '
                            INSERT INTO attachments (note_id, original_name, stored_name, mime_type, file_size)
                            VALUES (?, ?, ?, ?, ?)
                        ');
                        mysqli_stmt_bind_param($stmt, 'isssi', $noteId, $attachment['original_name'],
                            $movedName, $attachment['mime_type'], $attachment['file_size']);
                        mysqli_stmt_execute($stmt);
                        mysqli_stmt_close($stmt);
                    }

                    logDropEvent($conn, $noteId, $userId, 'CREATED', $details);
                    mysqli_commit($conn);

                    $_SESSION['created_drops'][$noteId] = $recipientId === null
                        ? ['token' => $rawToken]
                        : ['recipient' => $resolvedUsername];
                    $_SESSION['created_drops'] = array_slice($_SESSION['created_drops'], -5, null, true);
                    header('Location: dashboard.php?created=' . $noteId, true, 303);
                    exit;
                }
            } catch (RuntimeException $error) {
                if ($transactionStarted) {
                    try {
                        mysqli_rollback($conn);
                        if ($movedName !== null) {
                            removeAttachmentFile($movedName);
                        }
                    } catch (mysqli_sql_exception $rollbackError) {
                        error_log('DeadDrop creation rollback failed.');
                    }
                }
                error_log('DeadDrop creation query failed.');
                $errors[] = 'The drop could not be created. Please try again.';
            }
        }
    }
}

try {
    $sentDrops = dashboardDrops($conn, $userId, true);
    $receivedDrops = dashboardDrops($conn, $userId, false);
    $activity = dashboardActivity($conn, $userId);
} catch (mysqli_sql_exception $error) {
    error_log('DeadDrop dashboard query failed.');
    $errors[] = 'Some dashboard data could not be loaded.';
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard | DeadDrop</title>
    <link rel="stylesheet" href="style.css">
    <script src="script.js" defer></script>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="index.php">DeadDrop</a>
        <div class="header-actions">
            <span>Welcome, <?= e($_SESSION['username']) ?></span>
            <button type="button" class="secondary" id="themeBtn">Switch to dark mode</button>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <button type="submit">Logout</button>
            </form>
        </div>
    </header>
    <main class="page dashboard-page" id="liveDashboard" data-csrf-token="<?= e(csrfToken()) ?>">
        <?php if ($shareUrl !== null): ?>
            <section class="card share-box" aria-labelledby="share-heading">
                <h2 id="share-heading">Share your drop</h2>
                <p id="share-help">This link is shown once because DeadDrop stores only its hash.</p>
                <label for="shareUrl">Share link</label>
                <textarea id="shareUrl" rows="2" wrap="soft" aria-describedby="share-help" readonly><?= e($shareUrl) ?></textarea>
                <div class="share-actions">
                    <button type="button" id="copyLink">Copy Link</button>
                    <a href="<?= e($emailLink) ?>">Email Link</a>
                </div>
                <p id="copyStatus" role="status"></p>
            </section>
        <?php elseif ($deliveredTo !== null): ?>
            <p class="alert success" role="status">Drop sent to @<?= e($deliveredTo) ?>.</p>
        <?php endif; ?>

        <section class="card" aria-labelledby="create-heading">
            <h1 id="create-heading">Create a drop</h1>
            <?php if ($errors): ?>
                <ul class="alert error" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <form method="post" action="dashboard.php" enctype="multipart/form-data" class="drop-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <label for="title">Title</label>
                <input id="title" name="title" maxlength="120" value="<?= e($title) ?>" required>
                <label for="content">Note</label>
                <textarea id="content" name="content" maxlength="10000" rows="5" required></textarea>
                <div class="drop-options">
                    <div>
                        <label for="recipient_username">Recipient username (optional)</label>
                        <input id="recipient_username" name="recipient_username" maxlength="30"
                               value="<?= e($recipientUsername) ?>" aria-describedby="recipient-help">
                        <small id="recipient-help">Leave blank to create a share link.</small>
                    </div>
                    <div>
                        <label for="expiration">Expires after</label>
                        <select id="expiration" name="expiration">
                            <?php foreach ($expirationLabels as $key => $label): ?>
                                <option value="<?= e($key) ?>"<?= $key === $expiration ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <label for="attachment">Attachment (optional)</label>
                <input type="file" id="attachment" name="attachment" accept=".txt,.pdf,.png,.jpg,.jpeg"
                       aria-describedby="attachment-help">
                <small id="attachment-help">TXT, PDF, PNG, JPG, or JPEG. Maximum 2 MB.</small>
                <button type="submit">Create Drop</button>
            </form>
        </section>

        <section aria-labelledby="sent-heading">
            <div class="section-heading">
                <h2 id="sent-heading">Sent drops</h2>
                <span class="live-status" id="liveStatus" role="status">Connecting to live updates…</span>
            </div>
            <p id="revokeNotice" role="status"></p>
            <p class="empty-state" id="sentEmpty"<?= $sentDrops ? ' hidden' : '' ?>>No sent drops yet.</p>
            <div class="drop-grid" id="sentDrops">
                <?php foreach ($sentDrops as $drop): ?>
                    <article class="drop-card" data-note-id="<?= e($drop['id']) ?>" data-status="<?= e($drop['status']) ?>">
                        <div class="drop-card-heading">
                            <h3><?= e($drop['title']) ?></h3>
                            <span class="status-pill status-<?= e($drop['status']) ?>"><?= e($drop['status']) ?></span>
                        </div>
                        <p><?= e($drop['recipient_username'] === null ? 'Share Link' : 'Inbox: @' . $drop['recipient_username']) ?></p>
                        <?php if ($drop['attachment_name'] !== null): ?>
                            <p class="attachment-badge"><?= e($drop['attachment_name']) ?> · <?= e(attachmentSizeLabel($drop['attachment_size'])) ?></p>
                        <?php endif; ?>
                        <dl>
                            <dt>Expiration</dt><dd><?= e($drop['expires_at'] ?? 'No expiration') ?></dd>
                            <dt>Created</dt><dd><?= e($drop['created_at']) ?></dd>
                        </dl>
                        <?php if ($drop['status'] === 'burned' && $drop['redeemed_at'] !== null): ?>
                            <p class="burn-receipt">Burned at <?= e($drop['redeemed_at']) ?></p>
                        <?php elseif ($drop['status'] === 'active'): ?>
                            <button type="button" class="btn-revoke" data-note-id="<?= e($drop['id']) ?>">Revoke</button>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <section aria-labelledby="inbox-heading">
            <h2 id="inbox-heading">Received inbox</h2>
            <p class="empty-state" id="receivedEmpty"<?= $receivedDrops ? ' hidden' : '' ?>>No inbox drops yet.</p>
            <div class="drop-grid" id="receivedDrops">
                <?php foreach ($receivedDrops as $drop): ?>
                    <article class="drop-card" data-note-id="<?= e($drop['id']) ?>" data-status="<?= e($drop['status']) ?>">
                        <div class="drop-card-heading">
                            <h3><?= e($drop['title']) ?></h3>
                            <span class="status-pill status-<?= e($drop['status']) ?>"><?= e($drop['status']) ?></span>
                        </div>
                        <p>From @<?= e($drop['sender_username']) ?></p>
                        <?php if ($drop['attachment_name'] !== null): ?>
                            <p class="attachment-badge"><?= e($drop['attachment_name']) ?> · <?= e(attachmentSizeLabel($drop['attachment_size'])) ?></p>
                        <?php endif; ?>
                        <dl>
                            <dt>Expiration</dt><dd><?= e($drop['expires_at'] ?? 'No expiration') ?></dd>
                            <dt>Created</dt><dd><?= e($drop['created_at']) ?></dd>
                        </dl>
                        <?php if ($drop['status'] === 'active'): ?>
                            <a class="open-drop" href="view.php?id=<?= e($drop['id']) ?>">Open Drop</a>
                        <?php elseif ($drop['status'] === 'burned' && $drop['redeemed_at'] !== null): ?>
                            <p class="burn-receipt">Burned at <?= e($drop['redeemed_at']) ?></p>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <section aria-labelledby="activity-heading">
            <h2 id="activity-heading">Recent activity</h2>
            <p class="empty-state" id="activityEmpty"<?= $activity ? ' hidden' : '' ?>>No activity yet.</p>
            <ol class="activity-list" id="activityList">
                <?php foreach ($activity as $event): ?>
                    <li class="activity-row">
                        <span class="event-badge event-<?= e(strtolower($event['event_type'])) ?>"><?= e($event['event_type']) ?></span>
                        <strong><?= e($event['note_title']) ?></strong>
                        <span><?= e($event['actor_username'] === 'Link Recipient' ? 'Link Recipient' : '@' . $event['actor_username']) ?></span>
                        <time datetime="<?= e(str_replace(' ', 'T', $event['created_at'])) ?>"><?= e($event['created_at']) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
    </main>
</body>
</html>
