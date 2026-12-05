<?php

$deferDbConnection = true;
require __DIR__ . '/config.php';
require __DIR__ . '/attachment_helpers.php';
require __DIR__ . '/dashboard_data.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respondJson(405, ['ok' => false, 'error' => 'Method not allowed.']);
}
if (!isset($_SESSION['user_id'])) {
    respondJson(401, ['ok' => false, 'error' => 'Authentication required.']);
}

$userId = (int) $_SESSION['user_id'];
session_write_close();

try {
    $conn = connectDatabase();
    $sent = dashboardDrops($conn, $userId, true);
    $received = dashboardDrops($conn, $userId, false);
    $activity = dashboardActivity($conn, $userId);
    respondJson(200, ['ok' => true, 'sent' => $sent, 'received' => $received, 'activity' => $activity]);
} catch (Throwable $error) {
    error_log('DeadDrop status query failed.');
    respondJson(500, ['ok' => false, 'error' => 'Live updates are unavailable right now.']);
}
