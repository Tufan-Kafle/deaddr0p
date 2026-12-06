<?php

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

session_name('DEADDROP_SESSID');
$cookieName = session_name();
if (!is_string($_COOKIE[$cookieName] ?? null) || $_COOKIE[$cookieName] === '') {
    http_response_code(403);
    exit('Forbidden.');
}

$deferDbConnection = true;
require __DIR__ . '/config.php';

if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
    session_abort();
    http_response_code(403);
    exit('Forbidden.');
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'],
    ]);
}

session_destroy();
header('Location: login.php?logged_out=1', true, 303);
exit;
