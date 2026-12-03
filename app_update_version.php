<?php
session_start();
include 'db_connect.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not logged in.']);
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? 'User';
session_write_close();

ensureActivityLogTable($conn);
$activityResult = $conn->query("SELECT COALESCE(MAX(id), 0) AS latest_id FROM activity_logs");
if (!$activityResult) {
    error_log('Unable to check application activity version: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to check for updates.']);
    exit();
}
$activityVersion = (int) ($activityResult->fetch_assoc()['latest_id'] ?? 0);
$activityResult->free();

if (in_array($role, ['Admin', 'Super Admin'], true)) {
    $notificationStmt = $conn->prepare("SELECT COALESCE(MAX(id), 0) AS latest_id
        FROM notifications
        WHERE (user_id = ? OR user_id = 0) AND target_role = ?");
    if ($notificationStmt) {
        $notificationStmt->bind_param('is', $user_id, $role);
    }
} else {
    $notificationStmt = $conn->prepare("SELECT COALESCE(MAX(id), 0) AS latest_id
        FROM notifications
        WHERE user_id = ? AND target_role = 'User'");
    if ($notificationStmt) {
        $notificationStmt->bind_param('i', $user_id);
    }
}

if (!$notificationStmt) {
    error_log('Unable to prepare application notification version check: ' . $conn->error);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to check for updates.']);
    exit();
}
if (!$notificationStmt->execute()) {
    error_log('Unable to execute application notification version check: ' . $notificationStmt->error);
    $notificationStmt->close();
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to check for updates.']);
    exit();
}

$notificationVersion = (int) ($notificationStmt->get_result()->fetch_assoc()['latest_id'] ?? 0);
$notificationStmt->close();

echo json_encode([
    'success' => true,
    'version' => $activityVersion . ':' . $notificationVersion,
]);
