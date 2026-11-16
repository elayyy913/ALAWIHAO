<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../db_connect.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || !isset($_SESSION['user_id'])
    || ($_SESSION['role'] ?? '') !== 'Super Admin') {
    http_response_code(403);
    exit('Only the Super Admin can delete worker accounts.');
}

$csrfToken = $_POST['csrf_token'] ?? '';
$sessionToken = $_SESSION['worker_status_csrf'] ?? '';
$workerId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
$confirmPassword = (string) ($_POST['confirm_password'] ?? '');

if (!is_string($csrfToken) || !is_string($sessionToken)
    || !hash_equals($sessionToken, $csrfToken)
    || $workerId === false || $workerId < 1
    || $confirmPassword === '') {
    header('Location: admin_health_workers.php?error=' . urlencode('Invalid worker deletion request.'));
    exit();
}

$adminId = (int) $_SESSION['user_id'];
$adminStmt = $conn->prepare("SELECT password FROM users WHERE id = ? AND role = 'Super Admin' AND status = 'Approved' LIMIT 1");
if (!$adminStmt) {
    error_log('Could not prepare worker deletion administrator verification: ' . $conn->error);
    header('Location: admin_health_workers.php?error=' . urlencode('Could not verify your account.'));
    exit();
}
$adminStmt->bind_param('i', $adminId);
if (!$adminStmt->execute()) {
    error_log('Could not execute worker deletion administrator verification: ' . $adminStmt->error);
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
    header('Location: admin_health_workers.php?error=' . urlencode('Incorrect Super Admin password. No account was deleted.'));
    exit();
}

try {
    if (!$conn->begin_transaction()) {
        throw new mysqli_sql_exception('Unable to begin worker deletion transaction: ' . $conn->error);
    }

    $workerStmt = $conn->prepare("SELECT first_name, last_name, email
        FROM users
        WHERE id = ? AND role = 'Admin'
        FOR UPDATE");
    if (!$workerStmt) {
        throw new mysqli_sql_exception('Unable to prepare worker lookup: ' . $conn->error);
    }
    $workerStmt->bind_param('i', $workerId);
    $workerStmt->execute();
    $worker = $workerStmt->get_result()->fetch_assoc();
    $workerStmt->close();

    if (!$worker) {
        $conn->rollback();
        header('Location: admin_health_workers.php?error=' . urlencode('Worker account not found.'));
        exit();
    }

    $healthWorkerStmt = $conn->prepare('DELETE FROM health_workers WHERE email = ?');
    if (!$healthWorkerStmt) {
        throw new mysqli_sql_exception('Unable to prepare linked worker deletion: ' . $conn->error);
    }
    $healthWorkerStmt->bind_param('s', $worker['email']);
    $healthWorkerStmt->execute();
    $healthWorkerStmt->close();

    $userStmt = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'Admin'");
    if (!$userStmt) {
        throw new mysqli_sql_exception('Unable to prepare user deletion: ' . $conn->error);
    }
    $userStmt->bind_param('i', $workerId);
    $userStmt->execute();
    if ($userStmt->affected_rows !== 1) {
        $userStmt->close();
        throw new mysqli_sql_exception('Worker account was not deleted.');
    }
    $userStmt->close();

    if (!$conn->commit()) {
        throw new mysqli_sql_exception('Unable to commit worker account deletion: ' . $conn->error);
    }
} catch (mysqli_sql_exception $exception) {
    $conn->rollback();
    error_log('Worker account deletion failed: ' . $exception->getMessage());
    header('Location: admin_health_workers.php?error=' . urlencode('Could not delete the worker account. It may be linked to other records.'));
    exit();
}

$workerName = trim($worker['first_name'] . ' ' . $worker['last_name']);
logAdminAction($conn, "Deleted worker account ID: {$workerId} ({$workerName}).");
header('Location: admin_health_workers.php?msg=' . urlencode('Worker account deleted.'));
exit();
