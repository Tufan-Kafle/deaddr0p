<?php

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');
session_start();

function connectDatabase()
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $dbConfig = @require 'C:/xampp/deaddrop_private/db_config.php';
    $dbUser = $dbConfig['user'] ?? '';
    if ($dbUser === '' || strcasecmp($dbUser, 'root') === 0) {
        throw new RuntimeException('Application database account required.');
    }

    $conn = @new mysqli($dbConfig['host'], $dbUser, $dbConfig['pass'], $dbConfig['db']);
    mysqli_set_charset($conn, 'utf8mb4');
    if (!defined('APP_BASE_URL')) {
        define('APP_BASE_URL', rtrim($dbConfig['app_base_url'] ?? 'http://localhost/WEB_PROJECT', '/'));
    }
    return $conn;
}

if (($deferDbConnection ?? false) !== true) {
    try {
        $conn = connectDatabase();
    } catch (Throwable $error) {
        error_log('DeadDrop database connection failed.');
        http_response_code(500);
        exit('Database unavailable.');
    }
}

function respondJson($status, $payload)
{
    http_response_code($status);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function e($str)
{
    return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8');
}

function csrfToken()
{
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrf($token = null)
{
    $expected = $_SESSION['csrf_token'] ?? null;
    return is_string($token) && $token !== ''
        && is_string($expected) && $expected !== ''
        && hash_equals($expected, $token);
}

function requireLogin()
{
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
}
