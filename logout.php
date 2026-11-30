<?php

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (!is_string($_COOKIE[session_name()] ?? null) || $_COOKIE[session_name()] === '') {
    http_response_code(403);
    exit('Forbidden.');
}

require __DIR__ . '/config.php';

if (!verifyCsrf($_POST['csrf_token'] ?? null)) {
    session_abort();
    http_response_code(403);
    exit('Forbidden.');
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}

session_destroy();
header('Location: login.php?logged_out=1', true, 303);
exit;
