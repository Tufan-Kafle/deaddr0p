<?php

require __DIR__ . '/config.php';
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

if ($method === 'GET') {
    $createdDrop = $_SESSION['created_drop'] ?? [];
    unset($_SESSION['created_drop']);
    if (isset($createdDrop['token'])) {
        $shareUrl = APP_BASE_URL . '/view.php?token=' . $createdDrop['token'];
        $emailLink = 'mailto:?subject=' . rawurlencode('A DeadDrop for you')
            . '&body=' . rawurlencode('Open your DeadDrop: ' . $shareUrl);
    }
    $deliveredTo = $createdDrop['recipient'] ?? null;

    try {
        mysqli_query($conn, "
            UPDATE notes SET status = 'expired', content = ''
            WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at <= NOW()
        ");
    } catch (mysqli_sql_exception $error) {
        error_log('DeadDrop expiration sweep failed.');
        $errors[] = 'The expiration sweep is unavailable right now.';
    }
} elseif ($method === 'POST') {
    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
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

        if (!$errors) {
            $recipientId = null;
            $resolvedUsername = '';
            $transactionStarted = false;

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
                    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';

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

                    $stmt = mysqli_prepare($conn, "
                        INSERT INTO access_logs (note_id, actor_user_id, event_type, details, ip_address)
                        VALUES (?, ?, 'CREATED', ?, ?)
                    ");
                    mysqli_stmt_bind_param($stmt, 'iiss', $noteId, $userId, $details, $ipAddress);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    mysqli_commit($conn);

                    $_SESSION['created_drop'] = $recipientId === null
                        ? ['token' => $rawToken]
                        : ['recipient' => $resolvedUsername];
                    header('Location: dashboard.php', true, 303);
                    exit;
                }
            } catch (mysqli_sql_exception $error) {
                if ($transactionStarted) {
                    try {
                        mysqli_rollback($conn);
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
    $stmt = mysqli_prepare($conn, '
        SELECT n.title, n.status, u.username, n.expires_at, n.created_at
        FROM notes n
        LEFT JOIN users u ON n.recipient_id = u.id
        WHERE n.sender_id = ?
        ORDER BY n.created_at DESC, n.id DESC
    ');
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $dropTitle = '';
    $status = '';
    $recipient = null;
    $expiresAt = null;
    $createdAt = '';
    mysqli_stmt_bind_result($stmt, $dropTitle, $status, $recipient, $expiresAt, $createdAt);
    while (mysqli_stmt_fetch($stmt)) {
        $sentDrops[] = [
            'title' => $dropTitle, 'status' => $status, 'recipient' => $recipient,
            'expires_at' => $expiresAt, 'created_at' => $createdAt,
        ];
    }
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($conn, '
        SELECT n.id, n.title, n.status, u.username, n.expires_at, n.created_at
        FROM notes n
        INNER JOIN users u ON n.sender_id = u.id
        WHERE n.recipient_id = ?
        ORDER BY n.created_at DESC, n.id DESC
    ');
    mysqli_stmt_bind_param($stmt, 'i', $userId);
    mysqli_stmt_execute($stmt);
    $noteId = 0;
    $dropTitle = '';
    $status = '';
    $sender = '';
    $expiresAt = null;
    $createdAt = '';
    mysqli_stmt_bind_result($stmt, $noteId, $dropTitle, $status, $sender, $expiresAt, $createdAt);
    while (mysqli_stmt_fetch($stmt)) {
        $receivedDrops[] = [
            'id' => $noteId, 'title' => $dropTitle, 'status' => $status, 'sender' => $sender,
            'expires_at' => $expiresAt, 'created_at' => $createdAt,
        ];
    }
    mysqli_stmt_close($stmt);
} catch (mysqli_sql_exception $error) {
    error_log('DeadDrop dashboard query failed.');
    $errors[] = 'Some drops could not be loaded.';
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
    <main class="page dashboard-page">
        <?php if ($shareUrl !== null): ?>
            <section class="card share-box" aria-labelledby="share-heading">
                <h2 id="share-heading">Share your drop</h2>
                <p>This link is shown once because DeadDrop stores only its hash.</p>
                <label for="shareUrl">Share link</label>
                <input id="shareUrl" type="url" value="<?= e($shareUrl) ?>" readonly>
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
            <form method="post" action="dashboard.php" class="drop-form">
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
                <button type="submit">Create Drop</button>
            </form>
        </section>

        <section aria-labelledby="sent-heading">
            <h2 id="sent-heading">Sent drops</h2>
            <?php if (!$sentDrops): ?>
                <p>No sent drops yet.</p>
            <?php endif; ?>
            <div class="drop-grid">
                <?php foreach ($sentDrops as $drop): ?>
                    <article class="drop-card">
                        <div class="drop-card-heading">
                            <h3><?= e($drop['title']) ?></h3>
                            <span class="status-pill status-<?= e($drop['status']) ?>"><?= e($drop['status']) ?></span>
                        </div>
                        <p><?= e($drop['recipient'] === null ? 'Share Link' : 'Inbox: @' . $drop['recipient']) ?></p>
                        <dl>
                            <dt>Expiration</dt><dd><?= e($drop['expires_at'] ?? 'No expiration') ?></dd>
                            <dt>Created</dt><dd><?= e($drop['created_at']) ?></dd>
                        </dl>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>

        <section aria-labelledby="inbox-heading">
            <h2 id="inbox-heading">Received inbox</h2>
            <?php if (!$receivedDrops): ?>
                <p>No inbox drops yet.</p>
            <?php endif; ?>
            <div class="drop-grid">
                <?php foreach ($receivedDrops as $drop): ?>
                    <article class="drop-card">
                        <div class="drop-card-heading">
                            <h3><?= e($drop['title']) ?></h3>
                            <span class="status-pill status-<?= e($drop['status']) ?>"><?= e($drop['status']) ?></span>
                        </div>
                        <p>From @<?= e($drop['sender']) ?></p>
                        <dl>
                            <dt>Expiration</dt><dd><?= e($drop['expires_at'] ?? 'No expiration') ?></dd>
                            <dt>Created</dt><dd><?= e($drop['created_at']) ?></dd>
                        </dl>
                        <?php if ($drop['status'] === 'active'): ?>
                            <a href="view.php?id=<?= e($drop['id']) ?>">Open Drop</a>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    </main>
</body>
</html>
