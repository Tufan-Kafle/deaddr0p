<?php

function privateConfiguration()
{
    static $settings = null;
    if ($settings === null) {
        $file = 'C:/xampp/deaddrop_private/db_config.php';
        $settings = is_readable($file) ? @require $file : [];
        if (!is_array($settings)) {
            throw new RuntimeException('Invalid private configuration.');
        }
    }
    return $settings;
}

try {
    $settings = privateConfiguration();
    $sessionDir = $settings['session_save_path']
        ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'deaddrop_private' . DIRECTORY_SEPARATOR . 'sessions';
    $cookiePath = $settings['session_cookie_path'] ?? '/WEB_PROJECT/';
    if (!is_string($cookiePath) || !preg_match('~\A(?:/[A-Za-z0-9._%-]+)+/?\z~', $cookiePath)
        || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $cookiePath)
    ) {
        throw new RuntimeException('Invalid session cookie path.');
    }

    if (!is_string($sessionDir) || $sessionDir === ''
        || (!is_dir($sessionDir) && !@mkdir($sessionDir, 0700, true) && !is_dir($sessionDir))
    ) {
        throw new RuntimeException('Session directory unavailable.');
    }
    $sessionDir = realpath($sessionDir);
    $webRoot = realpath(($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__));
    if ($sessionDir === false || $webRoot === false || !is_writable($sessionDir)
        || stripos($sessionDir . DIRECTORY_SEPARATOR, rtrim($webRoot, '/\\') . DIRECTORY_SEPARATOR) === 0
    ) {
        throw new RuntimeException('Session directory must be writable and outside the web root.');
    }
    unset($settings);

    if (session_name('DEADDROP_SESSID') === false || session_save_path($sessionDir) === false
        || ini_set('session.use_strict_mode', '1') === false
        || !session_set_cookie_params([
            'path' => rtrim($cookiePath, '/') . '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ])
        || !@session_start()
    ) {
        throw new RuntimeException('Session initialization failed.');
    }
} catch (Throwable $error) {
    error_log('DeadDrop session initialization failed.');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $script = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
    if (in_array($script, ['api_revoke.php', 'api_status.php'], true)) {
        header('Content-Type: application/json; charset=utf-8');
        respondJson(500, ['ok' => false, 'error' => 'Session unavailable.']);
    }
    http_response_code(500);
    exit('Session unavailable.');
}

function connectDatabase()
{
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $dbConfig = privateConfiguration();
    $dbUser = $dbConfig['user'] ?? '';
    if ($dbUser === '' || strcasecmp($dbUser, 'root') === 0) {
        throw new RuntimeException('Application database account required.');
    }

    // Preserve the current time zone until existing DATETIME values are migrated.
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
