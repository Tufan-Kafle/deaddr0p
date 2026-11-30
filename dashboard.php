<?php

require __DIR__ . '/config.php';
requireLogin();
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
    <main class="page">
        <section class="card">
            <h1>Your drops</h1>
            <p>Drop creation is coming next.</p>
        </section>
    </main>
</body>
</html>
