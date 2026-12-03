<?php
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');

$host = "127.0.0.1"; // Pinalitan mula 'localhost' para maiwasan ang IPv6 hanging/loading issue
$user = "root";
$pass = "";
$dbname = "capstone_db";

$conn = mysqli_connect($host, $user, $pass, $dbname, 3306);

if (!$conn) {
    die("Connection failed: " . mysqli_connect_error());
}

if (session_status() === PHP_SESSION_ACTIVE
    && ($_SESSION['role'] ?? '') === 'Admin'
    && isset($_SESSION['user_id'])) {
    $sessionUserId = (int) $_SESSION['user_id'];
    $sessionStatusStmt = $conn->prepare("SELECT status FROM users WHERE id = ? AND role = 'Admin' LIMIT 1");
    $sessionAccountIsActive = false;
    if (!$sessionStatusStmt) {
        error_log('Could not prepare active worker session check: ' . $conn->error);
    } else {
        $sessionStatusStmt->bind_param('i', $sessionUserId);
        if ($sessionStatusStmt->execute()) {
            $sessionStatusRow = $sessionStatusStmt->get_result()->fetch_assoc();
            $sessionAccountIsActive = strtolower((string) ($sessionStatusRow['status'] ?? '')) === 'approved';
        } else {
            error_log('Could not verify active worker session: ' . $sessionStatusStmt->error);
        }
        $sessionStatusStmt->close();
    }

    if (!$sessionAccountIsActive) {
        unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['name']);
        $scriptDirectory = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if (basename($scriptDirectory) === 'admin') {
            $scriptDirectory = rtrim(dirname($scriptDirectory), '/');
        }
        $loginPath = ($scriptDirectory === '' || $scriptDirectory === '.') ? '/login.php' : $scriptDirectory . '/login.php';
        if (!headers_sent()) {
            header('Location: ' . $loginPath . '?account=deactivated');
            exit();
        }
    }
}

// Global Activity Logger Function
if (!function_exists('ensureActivityLogTable')) {
    function ensureActivityLogTable($conn) {
        $create_table = "CREATE TABLE IF NOT EXISTS activity_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_name VARCHAR(100),
            role VARCHAR(50),
            action_description TEXT,
            ip_address VARCHAR(45),
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )";
        @mysqli_query($conn, $create_table);
    }
}

if (!function_exists('ensureRescheduleRequestsTable')) {
    function ensureRescheduleRequestsTable($conn) {
        $create_table = "CREATE TABLE IF NOT EXISTS schedule_reschedule_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            schedule_id INT NOT NULL,
            requester_id INT NOT NULL,
            requested_date DATE NOT NULL,
            requested_time TIME NOT NULL,
            reason TEXT NOT NULL,
            cancellation_reason TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'Pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_schedule_request_status (schedule_id, status),
            INDEX idx_requester_id (requester_id)
        )";
        if (!mysqli_query($conn, $create_table)) {
            return false;
        }

        $column = $conn->query("SHOW COLUMNS FROM schedule_reschedule_requests LIKE 'cancellation_reason'");
        if (!$column) {
            return false;
        }
        if ($column->num_rows > 0) {
            return true;
        }
        return $conn->query("ALTER TABLE schedule_reschedule_requests ADD COLUMN cancellation_reason TEXT NULL AFTER reason");
    }
}

if (!function_exists('ensureRescheduleAllowedDateColumn')) {
    function ensureRescheduleAllowedDateColumn($conn) {
        $column = $conn->query("SHOW COLUMNS FROM schedules LIKE 'reschedule_allowed_date'");
        if (!$column) {
            return false;
        }
        if ($column->num_rows > 0) {
            return true;
        }
        return $conn->query("ALTER TABLE schedules ADD COLUMN reschedule_allowed_date DATE NULL AFTER schedule_date");
    }
}

if (!function_exists('ensureScheduleRescheduleAllowedDatesTable')) {
    function ensureScheduleRescheduleAllowedDatesTable($conn) {
        $create_table = "CREATE TABLE IF NOT EXISTS schedule_reschedule_allowed_dates (
            id INT AUTO_INCREMENT PRIMARY KEY,
            schedule_id INT NOT NULL,
            allowed_date DATE NOT NULL,
            UNIQUE KEY uq_schedule_allowed_date (schedule_id, allowed_date),
            INDEX idx_allowed_date (allowed_date)
        )";
        return mysqli_query($conn, $create_table);
    }
}

if (!function_exists('ensureScheduleRescheduleAllowedTimesTable')) {
    function ensureScheduleRescheduleAllowedTimesTable($conn) {
        $create_table = "CREATE TABLE IF NOT EXISTS schedule_reschedule_allowed_times (
            id INT AUTO_INCREMENT PRIMARY KEY,
            schedule_id INT NOT NULL,
            allowed_date DATE NOT NULL,
            allowed_time TIME NOT NULL,
            UNIQUE KEY uq_schedule_allowed_time (schedule_id, allowed_date, allowed_time),
            INDEX idx_schedule_allowed_times_date (schedule_id, allowed_date)
        )";
        return mysqli_query($conn, $create_table);
    }
}

if (!function_exists('logActivity')) {
    function logActivity($conn, $userName, $role, $actionDesc, $userId = null) {
        if (!$conn) {
            return false;
        }

        ensureActivityLogTable($conn);

        $userName = $userName !== null ? trim((string) $userName) : 'System';
        $role = $role !== null ? trim((string) $role) : 'System';
        $actionDesc = $actionDesc !== null ? trim((string) $actionDesc) : '';
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';

        if ($userName === '') {
            $userName = 'System';
        }
        if ($role === '') {
            $role = 'System';
        }

        if (in_array($role, ['Admin', 'Super Admin'], true) && $userId !== null && $userId !== '') {
            $userName = $userName . ' (ID: ' . trim((string) $userId) . ')';
        }

        $stmt = mysqli_prepare($conn, "INSERT INTO activity_logs (user_name, role, action_description, ip_address) VALUES (?, ?, ?, ?)");
        if (!$stmt) {
            return false;
        }

        mysqli_stmt_bind_param($stmt, "ssss", $userName, $role, $actionDesc, $ipAddress);
        $result = mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        return $result;
    }
}

if (!function_exists('logAdminAction')) {
    function logAdminAction($conn, $actionDesc) {
        $role = $_SESSION['role'] ?? '';
        if (!in_array($role, ['Admin', 'Super Admin'], true)) {
            return false;
        }

        $userName = $_SESSION['name'] ?? $_SESSION['username'] ?? 'Admin';
        $userId = $_SESSION['user_id'] ?? null;

        return logActivity($conn, $userName, $role, $actionDesc, $userId);
    }
}

if (!function_exists('logAction')) {
    function logAction($conn, $userName, $role, $actionDesc) {
        return logActivity($conn, $userName, $role, $actionDesc);
    }
}
?>