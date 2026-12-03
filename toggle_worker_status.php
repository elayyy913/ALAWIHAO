<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../db_connect.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !isset($_SESSION['user_id'])
    || ($_SESSION['role'] ?? '') !== 'Super Admin') {
    http_response_code(403);
    exit('Unauthorized account status change.');
}

$csrfToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['worker_status_csrf'] ?? '';
$workerId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
$newStatus = $_POST['new_status'] ?? '';
$confirmPassword = (string) ($_POST['confirm_password'] ?? '');

if (!is_string($csrfToken) || !is_string($sessionToken)
    || !hash_equals($sessionToken, $csrfToken)
    || $workerId === false || $workerId < 1
    || !in_array($newStatus, ['Approved', 'Deactivated'], true)
    || $confirmPassword === '') {
    header('Location: admin_health_workers.php?error=' . urlencode('Invalid account status request.'));
    exit();
}

$currentAdminId = (int) $_SESSION['user_id'];
$adminStmt = $conn->prepare("SELECT password FROM users WHERE id = ? AND role = 'Super Admin' LIMIT 1");
if (!$adminStmt) {
    error_log('Could not prepare worker status administrator verification: ' . $conn->error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not verify your account.'));
    exit();
}
$adminStmt->bind_param('i', $currentAdminId);
if (!$adminStmt->execute()) {
    error_log('Could not execute worker status administrator verification: ' . $adminStmt->error);
    $adminStmt->close();
    header('Location: admin_health_workers.php?error=' . urlencode('Could not verify your account.'));
    exit();
}
$admin = $adminStmt->get_result()->fetch_assoc();
$adminStmt->close();
$storedPassword = (string) ($admin['password'] ?? '');
$passwordMatches = $storedPassword !== ''
    && (password_verify($confirmPassword, $storedPassword) || hash_equals($storedPassword, $confirmPassword));
if (!$passwordMatches) {
    header('Location: admin_health_workers.php?error=' . urlencode('Incorrect password. No account changes were made.'));
    exit();
}

if (!$conn->begin_transaction()) {
    error_log('Could not begin worker status change: ' . $conn->error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not update the worker account.'));
    exit();
}

$workerStmt = $conn->prepare("SELECT first_name, last_name, email, status
    FROM users
    WHERE id = ? AND role = 'Admin'
    FOR UPDATE");
if (!$workerStmt) {
    $conn->rollback();
    error_log('Could not prepare worker status lookup: ' . $conn->error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not update the worker account.'));
    exit();
}
$workerStmt->bind_param('i', $workerId);
if (!$workerStmt->execute()) {
    $error = $workerStmt->error;
    $workerStmt->close();
    $conn->rollback();
    error_log('Could not load worker for status change: ' . $error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not update the worker account.'));
    exit();
}
$worker = $workerStmt->get_result()->fetch_assoc();
$workerStmt->close();

$workerStatusIsExpected = $newStatus === 'Deactivated'
    ? ($worker && $worker['status'] === 'Approved')
    : ($worker && in_array($worker['status'], ['Deactivated', 'Self-Deactivated'], true));
if (!$workerStatusIsExpected) {
    $conn->rollback();
    header('Location: admin_health_workers.php?error=' . urlencode('The worker account status changed. Refresh the directory and try again.'));
    exit();
}

$updateUserStmt = $conn->prepare("UPDATE users SET status = ? WHERE id = ? AND role = 'Admin'");
if (!$updateUserStmt) {
    $conn->rollback();
    error_log('Could not prepare worker account status update: ' . $conn->error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not update the worker account.'));
    exit();
}
$updateUserStmt->bind_param('si', $newStatus, $workerId);
$updateUserOk = $updateUserStmt->execute() && $updateUserStmt->affected_rows === 1;
$updateUserError = $updateUserStmt->error;
$updateUserStmt->close();
if (!$updateUserOk) {
    $conn->rollback();
    error_log('Could not update worker account status: ' . $updateUserError);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not update the worker account.'));
    exit();
}

$healthWorkerStatus = $newStatus === 'Deactivated' ? 'deactivated' : 'approved';
$healthWorkerStmt = $conn->prepare('UPDATE health_workers SET status = ? WHERE email = ?');
if (!$healthWorkerStmt) {
    $conn->rollback();
    error_log('Could not prepare linked health worker status update: ' . $conn->error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not update the linked worker record.'));
    exit();
}
$healthWorkerStmt->bind_param('ss', $healthWorkerStatus, $worker['email']);
if (!$healthWorkerStmt->execute()) {
    $error = $healthWorkerStmt->error;
    $healthWorkerStmt->close();
    $conn->rollback();
    error_log('Could not update linked health worker status: ' . $error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not update the linked worker record.'));
    exit();
}
$healthWorkerStmt->close();

if (!$conn->commit()) {
    error_log('Could not commit worker account status change: ' . $conn->error);
    $conn->rollback();
    header('Location: admin_health_workers.php?error=' . urlencode('Could not save the worker account status.'));
    exit();
}

$workerName = trim($worker['first_name'] . ' ' . $worker['last_name']);
$action = $newStatus === 'Deactivated' ? 'Deactivated' : 'Reactivated';
logAdminAction($conn, "{$action} worker account ID: {$workerId} ({$workerName}).");
$message = $newStatus === 'Deactivated'
    ? 'Worker account deactivated. Their records were retained.'
    : 'Worker account reactivated.';
header('Location: admin_health_workers.php?msg=' . urlencode($message));
exit();
