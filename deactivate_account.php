<?php
session_start();
require_once 'db_connect.php';

$settingsPage = ($_SESSION['role'] ?? '') === 'Admin' ? 'admin/admin_settings.php' : 'user_settings.php';
function redirectDeactivationError(string $settingsPage, string $code): never
{
    header('Location: ' . $settingsPage . '?deactivation=' . urlencode($code));
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !isset($_SESSION['user_id'])
    || !in_array($_SESSION['role'] ?? '', ['User', 'Admin'], true)) {
    http_response_code(403);
    exit('Only User and Admin accounts can self-deactivate here.');
}

$csrfToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['account_deactivation_csrf'] ?? '';
$password = (string) ($_POST['confirm_password'] ?? '');
if (!is_string($csrfToken) || !is_string($sessionToken)
    || !hash_equals($sessionToken, $csrfToken)
    || $password === '') {
    redirectDeactivationError($settingsPage, 'invalid_request');
}

$userId = (int) $_SESSION['user_id'];
$accountRole = $_SESSION['role'];
$accountStmt = $conn->prepare("SELECT email, password, status FROM users WHERE id = ? AND role = ? LIMIT 1");
if (!$accountStmt) {
    error_log('Unable to prepare self-deactivation account lookup: ' . $conn->error);
    http_response_code(500);
    exit('Unable to verify your account.');
}
$accountStmt->bind_param('is', $userId, $accountRole);
if (!$accountStmt->execute()) {
    error_log('Unable to load self-deactivation account: ' . $accountStmt->error);
    $accountStmt->close();
    http_response_code(500);
    exit('Unable to verify your account.');
}
$account = $accountStmt->get_result()->fetch_assoc();
$accountStmt->close();
$storedPassword = (string) ($account['password'] ?? '');
$passwordMatches = $storedPassword !== ''
    && (password_verify($password, $storedPassword) || hash_equals($storedPassword, $password));
if (!$account || !$passwordMatches) {
    redirectDeactivationError($settingsPage, 'incorrect_password');
}
if ($account['status'] !== 'Approved') {
    redirectDeactivationError($settingsPage, 'account_not_active');
}

$userStatusColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'status'");
$userStatusDefinition = $userStatusColumn ? $userStatusColumn->fetch_assoc() : null;
$schemaReady = $userStatusDefinition
    && strpos((string) $userStatusDefinition['Type'], "'Self-Deactivated'") !== false;
if ($_SESSION['role'] === 'Admin') {
    $workerStatusColumn = $conn->query("SHOW COLUMNS FROM health_workers LIKE 'status'");
    $workerStatusDefinition = $workerStatusColumn ? $workerStatusColumn->fetch_assoc() : null;
    $schemaReady = $schemaReady && $workerStatusDefinition
        && strpos((string) $workerStatusDefinition['Type'], "'self_deactivated'") !== false;
}
if (!$schemaReady) {
    redirectDeactivationError($settingsPage, 'schema_required');
}

if (!$conn->begin_transaction()) {
    error_log('Unable to begin self-deactivation transaction: ' . $conn->error);
    http_response_code(500);
    exit('Unable to deactivate your account. Please try again.');
}

$userUpdate = $conn->prepare("UPDATE users SET status = 'Self-Deactivated' WHERE id = ? AND status = 'Approved'");
if (!$userUpdate) {
    $conn->rollback();
    error_log('Unable to prepare self-deactivation update: ' . $conn->error);
    http_response_code(500);
    exit('Unable to deactivate your account. Please try again.');
}
$userUpdate->bind_param('i', $userId);
$userUpdated = $userUpdate->execute() && $userUpdate->affected_rows === 1;
$userUpdateError = $userUpdate->error;
$userUpdate->close();
if (!$userUpdated) {
    $conn->rollback();
    error_log('Unable to update self-deactivated account status: ' . $userUpdateError);
    redirectDeactivationError($settingsPage, 'deactivation_failed');
}

if ($_SESSION['role'] === 'Admin') {
    $workerUpdate = $conn->prepare("UPDATE health_workers SET status = 'self_deactivated' WHERE email = ?");
    if (!$workerUpdate) {
        $conn->rollback();
        error_log('Unable to prepare linked worker self-deactivation: ' . $conn->error);
        http_response_code(500);
        exit('Unable to deactivate your worker account. Please try again.');
    }
    $workerUpdate->bind_param('s', $account['email']);
    if (!$workerUpdate->execute()) {
        $error = $workerUpdate->error;
        $workerUpdate->close();
        $conn->rollback();
        error_log('Unable to update linked worker self-deactivation: ' . $error);
        http_response_code(500);
        exit('Unable to deactivate your worker account. Please try again.');
    }
    $workerUpdate->close();
}

if (!$conn->commit()) {
    $conn->rollback();
    error_log('Unable to commit self-deactivation: ' . $conn->error);
    http_response_code(500);
    exit('Unable to deactivate your account. Please try again.');
}

logAdminAction($conn, 'Self-deactivated account ID: ' . $userId . '.');
session_unset();
session_destroy();
header('Location: login.php?account=self_deactivated');
exit();
