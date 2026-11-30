<?php

require __DIR__ . '/config.php';

if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$identity = '';
$invalidCredentials = 'Invalid username, email, or password.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedIdentity = $_POST['identity'] ?? null;
    $password = $_POST['password'] ?? null;
    $identity = is_string($postedIdentity) ? trim($postedIdentity) : '';
    $validIdentity = preg_match('/^[a-zA-Z0-9_]{3,30}$/', $identity)
        || (strlen($identity) <= 100 && filter_var($identity, FILTER_VALIDATE_EMAIL));

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $error = 'Your form expired. Please try again.';
    } elseif (!$validIdentity || !is_string($password) || strlen($password) > 72
        || mb_strlen($password, 'UTF-8') < 6 || strpos($password, "\0") !== false
    ) {
        $error = $invalidCredentials;
    } else {
        $authenticated = false;

        try {
            mysqli_begin_transaction($conn);

            $stmt = mysqli_prepare($conn, '
                SELECT id, username, password_hash, failed_attempts, last_failed_at,
                       TIMESTAMPDIFF(SECOND, last_failed_at, NOW())
                FROM users
                WHERE username = ? OR email = ?
                LIMIT 1 FOR UPDATE
            ');
            mysqli_stmt_bind_param($stmt, 'ss', $identity, $identity);
            mysqli_stmt_execute($stmt);
            $id = 0;
            $username = '';
            $hash = '';
            $failedAttempts = 0;
            $lastFailedAt = null;
            $secondsSinceFail = null;
            mysqli_stmt_bind_result($stmt, $id, $username, $hash, $failedAttempts, $lastFailedAt, $secondsSinceFail);
            $foundUser = mysqli_stmt_fetch($stmt) === true;
            mysqli_stmt_close($stmt);

            if (!$foundUser) {
                $error = $invalidCredentials;
            } elseif ($failedAttempts >= 5 && $lastFailedAt !== null && $secondsSinceFail < 600) {
                $minutes = (int) ceil((600 - max(0, $secondsSinceFail)) / 60);
                $unit = $minutes === 1 ? 'minute' : 'minutes';
                $error = "Too many sign-in attempts. Try again in $minutes $unit.";
            } elseif (password_verify($password, $hash)) {
                $stmt = mysqli_prepare($conn, 'UPDATE users SET failed_attempts = 0, last_failed_at = NULL WHERE id = ?');
                mysqli_stmt_bind_param($stmt, 'i', $id);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                $authenticated = true;
            } else {
                $stmt = mysqli_prepare($conn, '
                    UPDATE users
                    SET failed_attempts = CASE
                            WHEN last_failed_at IS NULL OR TIMESTAMPDIFF(SECOND, last_failed_at, NOW()) >= 600 THEN 1
                            ELSE failed_attempts + 1
                        END,
                        last_failed_at = NOW()
                    WHERE id = ?
                ');
                mysqli_stmt_bind_param($stmt, 'i', $id);
                mysqli_stmt_execute($stmt);
                mysqli_stmt_close($stmt);
                $error = $invalidCredentials;
            }

            mysqli_commit($conn);
        } catch (mysqli_sql_exception $exception) {
            try {
                mysqli_rollback($conn);
            } catch (mysqli_sql_exception $rollbackError) {
                error_log('DeadDrop login rollback failed.');
            }
            error_log('DeadDrop login query failed.');
            $authenticated = false;
            $error = 'Sign-in is unavailable right now.';
        }

        if ($authenticated) {
            if (session_regenerate_id(true)) {
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $_SESSION['user_id'] = $id;
                $_SESSION['username'] = $username;
                header('Location: dashboard.php', true, 303);
                exit;
            }

            $error = 'Sign-in is unavailable right now.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in | DeadDrop</title>
    <link rel="stylesheet" href="style.css">
    <script src="script.js" defer></script>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="index.php">DeadDrop</a>
        <button type="button" class="secondary" id="themeBtn">Switch to dark mode</button>
    </header>
    <main class="page auth-page">
        <section class="card">
            <h1>Sign in</h1>
            <?php if ($error !== ''): ?>
                <p class="alert error" role="alert"><?= e($error) ?></p>
            <?php elseif (($_GET['registered'] ?? '') === '1'): ?>
                <p class="alert success" role="status">Account created. You can sign in now.</p>
            <?php elseif (($_GET['logged_out'] ?? '') === '1'): ?>
                <p class="alert success" role="status">You have signed out.</p>
            <?php endif; ?>
            <form method="post" action="login.php" class="auth-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <label for="identity">Username or email</label>
                <input id="identity" name="identity" value="<?= e($identity) ?>"
                       maxlength="100" autocomplete="username" required>
                <label for="password">Password</label>
                <input type="password" id="password" name="password" minlength="6" maxlength="72"
                       autocomplete="current-password" required>
                <button type="submit">Sign in</button>
            </form>
            <p class="form-footer">New to DeadDrop? <a href="register.php">Create an account</a></p>
        </section>
    </main>
</body>
</html>
