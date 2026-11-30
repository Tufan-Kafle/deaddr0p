<?php

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');
session_start();

try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $dbConfig = @require 'C:/xampp/deaddrop_private/db_config.php';
    $dbUser = $dbConfig['user'] ?? '';
    if ($dbUser === '' || strcasecmp($dbUser, 'root') === 0) {
        throw new RuntimeException('Application database account required.');
    }

    $conn = @new mysqli($dbConfig['host'], $dbUser, $dbConfig['pass'], $dbConfig['db']);
    mysqli_set_charset($conn, 'utf8mb4');
    unset($dbConfig);
} catch (Throwable $error) {
    error_log('DeadDrop database connection failed.');
    http_response_code(500);
    exit('Database unavailable.');
}

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($str)
{
    return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
}

function csrfToken()
{
    return $_SESSION['csrf_token'];
}

function verifyCsrf($token)
{
    return is_string($token) && hash_equals(csrfToken(), $token);
}

function requireLogin()
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
}
