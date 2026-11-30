<?php

require __DIR__ . '/config.php';

if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

$errors = [];
$username = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedUsername = $_POST['username'] ?? null;
    $postedEmail = $_POST['email'] ?? null;
    $password = $_POST['password'] ?? null;
    $confirm = $_POST['confirm'] ?? null;
    $username = is_string($postedUsername) ? trim($postedUsername) : '';
    $email = is_string($postedEmail) ? trim($postedEmail) : '';

    if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $errors[] = 'Your form expired. Please try again.';
    } else {
        if (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
            $errors[] = 'Use 3 to 30 letters, numbers, or underscores for your username.';
        }
        if (strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address of up to 100 characters.';
        }
        if (!is_string($password) || strlen($password) > 72 || mb_strlen($password, 'UTF-8') < 6
            || strpos($password, "\0") !== false
        ) {
            $errors[] = 'Use at least 6 characters and at most 72 bytes for your password.';
        }
        if (!is_string($confirm) || $password !== $confirm) {
            $errors[] = 'Passwords must match.';
        }

        if (!$errors) {
            $duplicateMessage = 'That username or email is already registered.';

            try {
                $stmt = mysqli_prepare($conn, 'SELECT COUNT(*) FROM users WHERE username = ? OR email = ?');
                mysqli_stmt_bind_param($stmt, 'ss', $username, $email);
                mysqli_stmt_execute($stmt);
                $count = 0;
                mysqli_stmt_bind_result($stmt, $count);
                mysqli_stmt_fetch($stmt);
                mysqli_stmt_close($stmt);

                if ($count > 0) {
                    $errors[] = $duplicateMessage;
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = mysqli_prepare($conn, 'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)');
                    mysqli_stmt_bind_param($stmt, 'sss', $username, $email, $hash);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);

                    header('Location: login.php?registered=1', true, 303);
                    exit;
                }
            } catch (mysqli_sql_exception $error) {
                if ((int) $error->getCode() === 1062) {
                    $errors[] = $duplicateMessage;
                } else {
                    error_log('DeadDrop registration query failed.');
                    $errors[] = 'Registration is unavailable right now.';
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create an account | DeadDrop</title>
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
            <h1>Create an account</h1>
            <?php if ($errors): ?>
                <ul class="alert error" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <li><?= e($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <form method="post" action="register.php" class="auth-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <label for="username">Username</label>
                <input id="username" name="username" value="<?= e($username) ?>"
                       minlength="3" maxlength="30" autocomplete="username" required>
                <label for="email">Email</label>
                <input type="email" id="email" name="email" value="<?= e($email) ?>"
                       maxlength="100" autocomplete="email" required>
                <label for="password">Password</label>
                <input type="password" id="password" name="password" minlength="6" maxlength="72"
                       autocomplete="new-password" required>
                <label for="confirm">Confirm password</label>
                <input type="password" id="confirm" name="confirm" minlength="6" maxlength="72"
                       autocomplete="new-password" required>
                <button type="submit">Create account</button>
            </form>
            <p class="form-footer">Already registered? <a href="login.php">Sign in</a></p>
        </section>
    </main>
</body>
</html>
