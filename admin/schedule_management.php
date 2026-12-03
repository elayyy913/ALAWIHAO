<?php
session_start();
include '../db_connect.php';

// Check if logged in and if admin/super admin
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] !== 'Admin' && $_SESSION['role'] !== 'Super Admin')) {
    header("Location: login.php");
    exit();
}

if (array_key_exists('busy_times_date', $_GET)) {
    header('Content-Type: application/json; charset=utf-8');
    $busyTimesDate = $_GET['busy_times_date'];
    $parsedBusyDate = is_string($busyTimesDate) ? DateTime::createFromFormat('!Y-m-d', $busyTimesDate) : false;
    $busyDateErrors = DateTime::getLastErrors();
    $validBusyDate = $parsedBusyDate
        && $parsedBusyDate->format('Y-m-d') === $busyTimesDate
        && ($busyDateErrors === false
            || ($busyDateErrors['warning_count'] === 0 && $busyDateErrors['error_count'] === 0));
    if (!$validBusyDate) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid schedule date.']);
        exit();
    }

    $busyTimesStmt = $conn->prepare("SELECT category,
            TIME_FORMAT(schedule_time, '%H:%i') AS schedule_time,
            COALESCE(appointment_type, 'Check-up') AS appointment_type,
            COALESCE(service_type, '') AS service_type,
            dose_number
        FROM schedules
        WHERE schedule_date = ?
          AND LOWER(TRIM(status)) IN ('pending', 'approved', 'rescheduled', 'reschedule requested')
        ORDER BY schedule_time");
    if (!$busyTimesStmt) {
        error_log('Unable to prepare unavailable schedule times: ' . $conn->error);
        http_response_code(500);
        echo json_encode(['error' => 'Unable to load unavailable schedule times.']);
        exit();
    }

    $busyTimesStmt->bind_param('s', $busyTimesDate);
    if (!$busyTimesStmt->execute()) {
        error_log('Unable to load unavailable schedule times: ' . $busyTimesStmt->error);
        $busyTimesStmt->close();
        http_response_code(500);
        echo json_encode(['error' => 'Unable to load unavailable schedule times.']);
        exit();
    }

    $busyTimesResult = $busyTimesStmt->get_result();
    $busyTimes = [];
    while ($busyTime = $busyTimesResult->fetch_assoc()) {
        $busyTimes[] = [
            'category' => $busyTime['category'],
            'time' => $busyTime['schedule_time'],
            'appointment_type' => $busyTime['appointment_type'],
            'service_type' => $busyTime['service_type'],
            'dose_number' => $busyTime['dose_number'] !== null ? (int) $busyTime['dose_number'] : null,
        ];
    }
    $busyTimesStmt->close();
    echo json_encode(['times' => $busyTimes]);
    exit();
}

if (!ensureRescheduleRequestsTable($conn)) {
    die("Unable to prepare reschedule requests: " . mysqli_error($conn));
}

$scheduleAppointmentTypeColumn = $conn->query("SHOW COLUMNS FROM schedules LIKE 'appointment_type'");
if (!$scheduleAppointmentTypeColumn) {
    die("Unable to check appointment type schema: " . $conn->error);
}
if ($scheduleAppointmentTypeColumn->num_rows === 0) {
    if (!$conn->query("ALTER TABLE schedules ADD COLUMN appointment_type VARCHAR(30) NOT NULL DEFAULT 'Check-up' AFTER category")) {
        die("Unable to add appointment type to schedules: " . $conn->error);
    }
    if (!$conn->query("UPDATE schedules SET appointment_type = 'Immunization'
        WHERE LOWER(service_type) REGEXP 'immuni|vaccin|bcg|hepatitis|hep.?b|pentavalent|penta|opv|ipv|pcv|mmr|tetanus|measles|polio'")) {
        die("Unable to classify existing immunization schedules: " . $conn->error);
    }
}
$scheduleDoseColumn = $conn->query("SHOW COLUMNS FROM schedules LIKE 'dose_number'");
if (!$scheduleDoseColumn) {
    die("Unable to check vaccine dose schema: " . $conn->error);
}
if ($scheduleDoseColumn->num_rows === 0 && !$conn->query(
    "ALTER TABLE schedules ADD COLUMN dose_number TINYINT UNSIGNED NULL AFTER service_type"
)) {
    die("Unable to add vaccine dose to schedules: " . $conn->error);
}
if (!ensureRescheduleAllowedDateColumn($conn)) {
    die("Unable to add allowed reschedule date to schedules: " . $conn->error);
}
if (!ensureScheduleRescheduleAllowedDatesTable($conn)) {
    die("Unable to prepare allowed reschedule dates: " . $conn->error);
}
if (!ensureScheduleRescheduleAllowedTimesTable($conn)) {
    die("Unable to prepare allowed reschedule times: " . $conn->error);
}

$scheduleChangeApprovalTable = "CREATE TABLE IF NOT EXISTS schedule_change_approvals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    schedule_id INT NOT NULL,
    requested_by INT NOT NULL,
    patient_name VARCHAR(255) NOT NULL,
    category VARCHAR(50) NOT NULL,
    appointment_type VARCHAR(30) NOT NULL DEFAULT 'Check-up',
    schedule_date DATE NOT NULL,
    reschedule_allowed_date DATE NULL,
    schedule_time TIME NOT NULL,
    service_type VARCHAR(255) NOT NULL,
    dose_number TINYINT UNSIGNED NULL,
    notes TEXT NULL,
    proposed_status VARCHAR(30) NOT NULL DEFAULT 'Pending',
    status VARCHAR(30) NOT NULL DEFAULT 'Pending',
    reviewed_by INT NULL,
    reviewed_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_schedule_change_status (status, created_at),
    INDEX idx_schedule_change_schedule (schedule_id, status)
)";
if (!$conn->query($scheduleChangeApprovalTable)) {
    die("Unable to prepare schedule change approvals: " . $conn->error);
}
$approvalRescheduleDateColumn = $conn->query("SHOW COLUMNS FROM schedule_change_approvals LIKE 'reschedule_allowed_date'");
if (!$approvalRescheduleDateColumn) {
    die("Unable to check schedule change reschedule date schema: " . $conn->error);
}
if ($approvalRescheduleDateColumn->num_rows === 0 && !$conn->query(
    "ALTER TABLE schedule_change_approvals ADD COLUMN reschedule_allowed_date DATE NULL AFTER schedule_date"
)) {
    die("Unable to update schedule change reschedule date schema: " . $conn->error);
}
$proposedStatusColumn = $conn->query("SHOW COLUMNS FROM schedule_change_approvals LIKE 'proposed_status'");
if (!$proposedStatusColumn) {
    die("Unable to check schedule change approval schema: " . $conn->error);
}
if ($proposedStatusColumn->num_rows === 0 && !$conn->query(
    "ALTER TABLE schedule_change_approvals ADD COLUMN proposed_status VARCHAR(30) NOT NULL DEFAULT 'Pending' AFTER notes"
)) {
    die("Unable to update schedule change approval schema: " . $conn->error);
}
$approvalAppointmentTypeColumn = $conn->query("SHOW COLUMNS FROM schedule_change_approvals LIKE 'appointment_type'");
if (!$approvalAppointmentTypeColumn) {
    die("Unable to check schedule change appointment type schema: " . $conn->error);
}
if ($approvalAppointmentTypeColumn->num_rows === 0) {
    if (!$conn->query(
        "ALTER TABLE schedule_change_approvals ADD COLUMN appointment_type VARCHAR(30) NOT NULL DEFAULT 'Check-up' AFTER category"
    )) {
        die("Unable to update schedule change appointment type schema: " . $conn->error);
    }
    if (!$conn->query("UPDATE schedule_change_approvals SET appointment_type = 'Immunization'
        WHERE LOWER(service_type) REGEXP 'immuni|vaccin|bcg|hepatitis|hep.?b|pentavalent|penta|opv|ipv|pcv|mmr|tetanus|measles|polio'")) {
        die("Unable to classify existing immunization approval requests: " . $conn->error);
    }
}
$approvalDoseColumn = $conn->query("SHOW COLUMNS FROM schedule_change_approvals LIKE 'dose_number'");
if (!$approvalDoseColumn) {
    die("Unable to check schedule change dose schema: " . $conn->error);
}
if ($approvalDoseColumn->num_rows === 0 && !$conn->query(
    "ALTER TABLE schedule_change_approvals ADD COLUMN dose_number TINYINT UNSIGNED NULL AFTER service_type"
)) {
    die("Unable to update schedule change dose schema: " . $conn->error);
}

$scheduleChangeCsrfToken = $_SESSION['schedule_change_csrf'] ??= bin2hex(random_bytes(32));

$legacy_pattern = '/(?:\[Requester ID:\s*(\d+)\]\s*)?Request:\s*(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2}(?::\d{2})?)\s*\|\s*Reason:\s*(.*?)(?=\s*\|\s*(?:\[Requester ID:\s*\d+\]\s*)?Request:|\s*\|\s*Rescheduled \(Orig:|$)/s';
$legacy_result = $conn->query("SELECT id, notes FROM schedules WHERE status = 'Reschedule Requested'");
if (!$legacy_result) {
    die("Unable to load legacy reschedule requests: " . $conn->error);
}
while ($legacy_schedule = $legacy_result->fetch_assoc()) {
    $legacy_notes = $legacy_schedule['notes'] ?? '';
    if (!preg_match_all($legacy_pattern, $legacy_notes, $legacy_matches, PREG_SET_ORDER)) {
        continue;
    }

    $legacy_schedule_id = (int) $legacy_schedule['id'];
    $legacy_seen = [];
    $legacy_existing_counts = [];
    foreach ($legacy_matches as $legacy_match) {
        $legacy_requester_id = isset($legacy_match[1]) ? (int) $legacy_match[1] : 0;
        $legacy_date = $legacy_match[2];
        $legacy_time = $legacy_match[3];
        $legacy_reason = trim($legacy_match[4]);

        $legacy_key = hash('sha256', json_encode([
            $legacy_schedule_id,
            $legacy_requester_id,
            $legacy_date,
            $legacy_time,
            $legacy_reason
        ]));
        $legacy_seen[$legacy_key] = ($legacy_seen[$legacy_key] ?? 0) + 1;

        if (!array_key_exists($legacy_key, $legacy_existing_counts)) {
            $count_request = $conn->prepare("SELECT COUNT(*) AS request_count
                FROM schedule_reschedule_requests
                WHERE schedule_id = ? AND requester_id = ? AND requested_date = ?
                    AND requested_time = ? AND reason = ?");
            if (!$count_request) {
                die("Unable to check legacy reschedule request: " . $conn->error);
            }
            $count_request->bind_param(
                "iisss",
                $legacy_schedule_id,
                $legacy_requester_id,
                $legacy_date,
                $legacy_time,
                $legacy_reason
            );
            if (!$count_request->execute()) {
                $count_error = $count_request->error;
                $count_request->close();
                die("Unable to check legacy reschedule request: " . $count_error);
            }
            $legacy_existing_counts[$legacy_key] = (int) $count_request->get_result()->fetch_assoc()['request_count'];
            $count_request->close();
        }

        if ($legacy_seen[$legacy_key] <= $legacy_existing_counts[$legacy_key]) {
            continue;
        }

        $legacy_insert = $conn->prepare("INSERT INTO schedule_reschedule_requests
            (schedule_id, requester_id, requested_date, requested_time, reason)
            VALUES (?, ?, ?, ?, ?)");
        if (!$legacy_insert) {
            die("Unable to import legacy reschedule request: " . $conn->error);
        }
        $legacy_insert->bind_param(
            "iisss",
            $legacy_schedule_id,
            $legacy_requester_id,
            $legacy_date,
            $legacy_time,
            $legacy_reason
        );
        if (!$legacy_insert->execute()) {
            $legacy_error = $legacy_insert->error;
            $legacy_insert->close();
            die("Unable to import legacy reschedule request: " . $legacy_error);
        }
        $legacy_insert->close();
        $legacy_existing_counts[$legacy_key]++;
    }
}
$legacy_result->free();

// ── Notification helper ───────────────────────────────────────────────────────
function notify_user_id($conn, $user_id, $schedule_id, $title, $message, $type) {
    $user_id = (int) $user_id;
    if ($user_id < 1) {
        return true;
    }

    $ins = $conn->prepare("INSERT INTO notifications
        (user_id, target_role, schedule_id, title, message, type)
        VALUES (?, 'User', ?, ?, ?, ?)");
    if (!$ins) {
        error_log('Unable to prepare schedule notification: ' . $conn->error);
        return false;
    }
    $ins->bind_param("iisss", $user_id, $schedule_id, $title, $message, $type);
    $saved = $ins->execute();
    if (!$saved) {
        error_log('Unable to create schedule notification: ' . $ins->error);
    }
    $ins->close();
    return $saved;
}

function notify_user_by_schedule($conn, $schedule_id, $patient_name, $title, $message, $type) {
    $schedule_id = (int) $schedule_id;
    $stmt = $conn->prepare("SELECT patient_id, category, patient_name, notes FROM schedules WHERE id = ? LIMIT 1");
    if (!$stmt) {
        error_log('Unable to load schedule notification recipient: ' . $conn->error);
        return false;
    }
    $stmt->bind_param("i", $schedule_id);
    if (!$stmt->execute()) {
        error_log('Unable to load schedule notification recipient: ' . $stmt->error);
        $stmt->close();
        return false;
    }
    $schedule = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$schedule) {
        error_log('Unable to find schedule for user notification.');
        return false;
    }

    $user_id = 0;
    $patient_id = (int) ($schedule['patient_id'] ?? 0);
    if ($patient_id > 0 && $schedule['category'] === 'Maternal') {
        $patient_stmt = $conn->prepare("SELECT user_id FROM maternal_registration WHERE id = ? LIMIT 1");
        if ($patient_stmt) {
            $patient_stmt->bind_param("i", $patient_id);
            if ($patient_stmt->execute()) {
                $patient = $patient_stmt->get_result()->fetch_assoc();
                $user_id = (int) ($patient['user_id'] ?? 0);
            } else {
                error_log('Unable to resolve maternal schedule notification recipient: ' . $patient_stmt->error);
                $patient_stmt->close();
                return false;
            }
            $patient_stmt->close();
        } else {
            error_log('Unable to prepare maternal schedule notification recipient lookup: ' . $conn->error);
            return false;
        }
    } elseif ($patient_id > 0 && $schedule['category'] === 'Child') {
        $patient_stmt = $conn->prepare("SELECT user_id FROM children WHERE id = ? LIMIT 1");
        if ($patient_stmt) {
            $patient_stmt->bind_param("i", $patient_id);
            if ($patient_stmt->execute()) {
                $patient = $patient_stmt->get_result()->fetch_assoc();
                $user_id = (int) ($patient['user_id'] ?? 0);
            } else {
                error_log('Unable to resolve child schedule notification recipient: ' . $patient_stmt->error);
                $patient_stmt->close();
                return false;
            }
            $patient_stmt->close();
        } else {
            error_log('Unable to prepare child schedule notification recipient lookup: ' . $conn->error);
            return false;
        }
    }

    if ($user_id < 1 && preg_match('/\[Requester ID:\s*(\d+)\]/', $schedule['notes'] ?? '', $matches)) {
        $user_id = (int) $matches[1];
    }
    if ($user_id > 0) {
        return notify_user_id($conn, $user_id, $schedule_id, $title, $message, $type);
    }

    if ($patient_id > 0) {
        return true;
    }

    $patient_name = $schedule['patient_name'] ?? $patient_name;
    if ($schedule['category'] === 'Maternal') {
        $lookup = $conn->prepare("SELECT user_id FROM maternal_registration
            WHERE LOWER(TRIM(CONCAT_WS(' ', TRIM(client_fname), TRIM(client_lname)))) = LOWER(TRIM(?))
            LIMIT 2");
    } elseif ($schedule['category'] === 'Child') {
        $lookup = $conn->prepare("SELECT user_id FROM children
            WHERE LOWER(TRIM(child_name)) = LOWER(TRIM(?))
            LIMIT 2");
    } else {
        return true;
    }

    if (!$lookup) {
        error_log('Unable to prepare schedule notification recipient lookup: ' . $conn->error);
        return false;
    }
    $lookup->bind_param("s", $patient_name);
    if (!$lookup->execute()) {
        error_log('Unable to look up schedule notification recipient: ' . $lookup->error);
        $lookup->close();
        return false;
    }
    $recipients = $lookup->get_result();
    if ($recipients->num_rows !== 1) {
        $lookup->close();
        return true;
    }
    $recipient = $recipients->fetch_assoc();
    $lookup->close();
    return notify_user_id($conn, (int) ($recipient['user_id'] ?? 0), $schedule_id, $title, $message, $type);
}

function apply_schedule_change($conn, array $change, array $old_schedule): bool {
    $category = $change['category'];
    $patient_name = trim($change['patient_name']);
    $patient_id = null;

    if ($category === 'Maternal') {
        $patient_lookup = $conn->prepare("SELECT id FROM maternal_registration
            WHERE status = 'Approved'
              AND LOWER(TRIM(CONCAT_WS(' ', TRIM(client_fname), TRIM(client_lname)))) = LOWER(TRIM(?))
            LIMIT 2");
    } elseif ($category === 'Child') {
        $patient_lookup = $conn->prepare("SELECT id FROM children
            WHERE LOWER(TRIM(child_name)) = LOWER(TRIM(?))
            LIMIT 2");
    } else {
        error_log('Unable to resolve schedule patient: unsupported category.');
        return false;
    }

    if (!$patient_lookup) {
        error_log('Unable to prepare schedule patient lookup: ' . $conn->error);
        return false;
    }

    $patient_lookup->bind_param("s", $patient_name);
    if ($patient_lookup->execute()) {
        $matches = $patient_lookup->get_result();
        if ($matches->num_rows === 1) {
            $patient_id = (int) $matches->fetch_assoc()['id'];
        }
    } else {
        error_log('Unable to resolve schedule patient: ' . $patient_lookup->error);
        $patient_lookup->close();
        return false;
    }
    $patient_lookup->close();

    if ($patient_id === null
        && $old_schedule['category'] === $category
        && strcasecmp(trim($old_schedule['patient_name']), $patient_name) === 0
        && !empty($old_schedule['patient_id'])) {
        $patient_id = (int) $old_schedule['patient_id'];
    }
    if ($patient_id === null
        && ($old_schedule['category'] !== $category
            || strcasecmp(trim($old_schedule['patient_name']), $patient_name) !== 0)) {
        error_log('Schedule update references an unknown or ambiguous patient.');
        return false;
    }

    $stmt = $conn->prepare("UPDATE schedules
        SET patient_id = ?, patient_name = ?, category = ?, appointment_type = ?, schedule_date = ?,
            reschedule_allowed_date = ?, schedule_time = ?, service_type = ?, dose_number = ?, notes = ?, status = ?
        WHERE id = ?");
    if (!$stmt) {
        error_log('Unable to prepare schedule update: ' . $conn->error);
        return false;
    }
    $schedule_id = (int) $change['schedule_id'];
    $stmt->bind_param(
        "isssssssissi",
        $patient_id,
        $patient_name,
        $category,
        $change['appointment_type'],
        $change['schedule_date'],
        $change['reschedule_allowed_date'],
        $change['schedule_time'],
        $change['service_type'],
        $change['dose_number'],
        $change['notes'],
        $change['status'],
        $schedule_id
    );
    $updated = $stmt->execute();
    if (!$updated) {
        error_log('Unable to update schedule: ' . $stmt->error);
        $stmt->close();
        return false;
    }
    $stmt->close();

    $changed = $old_schedule['patient_name'] !== $patient_name
        || $old_schedule['category'] !== $category
        || ($old_schedule['appointment_type'] ?? 'Check-up') !== $change['appointment_type']
        || $old_schedule['service_type'] !== $change['service_type']
        || ($old_schedule['reschedule_allowed_date'] ?? null) !== $change['reschedule_allowed_date']
        || (int) ($old_schedule['dose_number'] ?? 0) !== (int) ($change['dose_number'] ?? 0)
        || $old_schedule['schedule_date'] !== $change['schedule_date']
        || substr((string) $old_schedule['schedule_time'], 0, 5) !== substr((string) $change['schedule_time'], 0, 5)
        || (string) ($old_schedule['notes'] ?? '') !== (string) ($change['notes'] ?? '')
        || $old_schedule['status'] !== $change['status'];
    if (!$changed) {
        return true;
    }

    $date_fmt = date('F j, Y', strtotime($change['schedule_date']));
    $time_fmt = date('g:i A', strtotime($change['schedule_time']));
    $title = $change['status'] === 'Cancelled' ? 'Schedule Cancelled' : 'Schedule Updated';
    $dose_description = !empty($change['dose_number']) ? " Dose {$change['dose_number']}." : '';
    $notification_message = $change['status'] === 'Cancelled'
        ? "Your {$change['service_type']} schedule on {$date_fmt} at {$time_fmt} has been cancelled by the health center."
        : "Your {$change['appointment_type']} schedule has been updated. Service: {$change['service_type']}; date: {$date_fmt}; time: {$time_fmt}; status: {$change['status']}.{$dose_description}";
    if (!notify_user_by_schedule(
        $conn,
        $schedule_id,
        $patient_name,
        $title,
        $notification_message,
        $change['status'] === 'Cancelled' ? 'cancelled_schedule' : 'updated_schedule'
    )) {
        return false;
    }

    logAdminAction(
        $conn,
        "Updated schedule ID {$schedule_id} for {$patient_name} ({$change['service_type']}) to {$change['schedule_date']} at {$change['schedule_time']}, status: {$change['status']}."
    );
    return true;
}
// ─────────────────────────────────────────────────────────────────────────────

$message = "";
$scheduleServiceTypes = [
    'Child' => [
        'Immunization' => [
            'BCG Vaccine',
            'Hepatitis B Vaccine',
            'Pentavalent Vaccine (DPT-Hep B-HIB)',
            'Oral Polio Vaccine (OPV)',
            'Inactivated Polio Vaccine (IPV)',
            'Pneumococcal Conjugate Vaccine (PCV)',
            'Measles, Mumps, Rubella Vaccine (MMR)'
        ],
        'Check-up' => ['Child Check-up']
    ],
    'Maternal' => [
        'Immunization' => ['Tetanus Toxoid'],
        'Check-up' => ['Prenatal Check-up']
    ]
];
$scheduleVaccineDoseCounts = [
    'BCG Vaccine' => 1,
    'Hepatitis B Vaccine' => 1,
    'Pentavalent Vaccine (DPT-Hep B-HIB)' => 3,
    'Oral Polio Vaccine (OPV)' => 3,
    'Inactivated Polio Vaccine (IPV)' => 2,
    'Pneumococcal Conjugate Vaccine (PCV)' => 3,
    'Measles, Mumps, Rubella Vaccine (MMR)' => 2,
    'Tetanus Toxoid' => 3
];
$patientLinkColumn = mysqli_query($conn, "SHOW COLUMNS FROM schedules LIKE 'patient_id'");
$schedulePatientLinkReady = $patientLinkColumn && mysqli_num_rows($patientLinkColumn) > 0;

// Handle Batch Add Schedule
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_schedule_batch'])) {
    $category = is_string($_POST['category'] ?? null) ? trim($_POST['category']) : '';
    $schedule_date = trim((string) ($_POST['schedule_date'] ?? ''));
    $allowed_slots_input = $_POST['reschedule_allowed_slots'] ?? [];
    $legacy_allowed_dates_input = $_POST['reschedule_allowed_dates'] ?? [];
    if (!array_key_exists('reschedule_allowed_slots', $_POST)
        && !array_key_exists('reschedule_allowed_dates', $_POST)
        && isset($_POST['reschedule_allowed_date'])
        && is_string($_POST['reschedule_allowed_date'])
        && trim($_POST['reschedule_allowed_date']) !== '') {
        $legacy_allowed_dates_input = [trim($_POST['reschedule_allowed_date'])];
    }
    $reschedule_allowed_dates = [];
    $reschedule_allowed_slots = [];
    $validRescheduleAllowedDates = is_array($allowed_slots_input) && is_array($legacy_allowed_dates_input);
    if ($validRescheduleAllowedDates) {
        foreach ($allowed_slots_input as $allowed_slot_input) {
            if (!is_array($allowed_slot_input)
                || !is_string($allowed_slot_input['date'] ?? null)
                || !is_string($allowed_slot_input['time'] ?? null)) {
                $validRescheduleAllowedDates = false;
                break;
            }
            $allowed_date = trim($allowed_slot_input['date']);
            $allowed_time = trim($allowed_slot_input['time']);
            $parsed_allowed_date = DateTime::createFromFormat('!Y-m-d', $allowed_date);
            $allowed_date_errors = DateTime::getLastErrors();
            $parsed_allowed_time = DateTime::createFromFormat('!H:i', $allowed_time);
            $allowed_time_errors = DateTime::getLastErrors();
            if (!$parsed_allowed_date || $parsed_allowed_date->format('Y-m-d') !== $allowed_date
                || $allowed_date < date('Y-m-d')
                || ($allowed_date_errors !== false
                    && ($allowed_date_errors['warning_count'] > 0 || $allowed_date_errors['error_count'] > 0))
                || !$parsed_allowed_time || $parsed_allowed_time->format('H:i') !== $allowed_time
                || ($allowed_time_errors !== false
                    && ($allowed_time_errors['warning_count'] > 0 || $allowed_time_errors['error_count'] > 0))) {
                $validRescheduleAllowedDates = false;
                break;
            }
            $reschedule_allowed_dates[] = $allowed_date;
            $reschedule_allowed_slots[] = [
                'date' => $allowed_date,
                'time' => $parsed_allowed_time->format('H:i:s'),
            ];
        }
        foreach ($legacy_allowed_dates_input as $allowed_date_input) {
            if (!is_string($allowed_date_input)) {
                $validRescheduleAllowedDates = false;
                break;
            }
            $allowed_date = trim($allowed_date_input);
            $parsed_allowed_date = DateTime::createFromFormat('!Y-m-d', $allowed_date);
            $allowed_date_errors = DateTime::getLastErrors();
            if (!$parsed_allowed_date || $parsed_allowed_date->format('Y-m-d') !== $allowed_date
                || $allowed_date < date('Y-m-d')
                || ($allowed_date_errors !== false
                    && ($allowed_date_errors['warning_count'] > 0 || $allowed_date_errors['error_count'] > 0))) {
                $validRescheduleAllowedDates = false;
                break;
            }
            $reschedule_allowed_dates[] = $allowed_date;
        }
    }
    $reschedule_allowed_dates = array_values(array_unique($reschedule_allowed_dates));
    sort($reschedule_allowed_dates);
    $unique_allowed_slots = [];
    foreach ($reschedule_allowed_slots as $allowed_slot) {
        $unique_allowed_slots[$allowed_slot['date'] . ' ' . $allowed_slot['time']] = $allowed_slot;
    }
    $reschedule_allowed_slots = array_values($unique_allowed_slots);
    usort($reschedule_allowed_slots, static function ($first, $second) {
        return [$first['date'], $first['time']] <=> [$second['date'], $second['time']];
    });
    $reschedule_allowed_date = $reschedule_allowed_dates[0] ?? null;
    $schedule_time = trim((string) ($_POST['schedule_time'] ?? ''));
    $schedule_end_time = trim((string) ($_POST['schedule_end_time'] ?? ''));
    $appointment_type = is_string($_POST['appointment_type'] ?? null) ? trim($_POST['appointment_type']) : '';
    $selected_service_type = is_string($_POST['service_type'] ?? null) ? trim($_POST['service_type']) : '';
    $custom_service_type = is_string($_POST['custom_service_type'] ?? null) ? trim($_POST['custom_service_type']) : '';
    $service_type = $selected_service_type === '__other__' ? $custom_service_type : $selected_service_type;
    $dose_input = trim((string) ($_POST['dose_number'] ?? ''));
    $dose_number = $appointment_type === 'Immunization' && ctype_digit($dose_input) ? (int) $dose_input : null;
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $status = 'Pending';
    $patient_ids = $_POST['patient_ids'] ?? [];
    $validAppointmentType = in_array($appointment_type, ['Immunization', 'Check-up'], true);
    $validServiceType = isset($scheduleServiceTypes[$category][$appointment_type])
        && (in_array($selected_service_type, $scheduleServiceTypes[$category][$appointment_type], true)
            || ($selected_service_type === '__other__' && $custom_service_type !== ''));
    $max_doses = $scheduleVaccineDoseCounts[$service_type] ?? 3;
    $validDoseNumber = $appointment_type === 'Check-up'
        ? $dose_input === ''
        : ($dose_number !== null && $dose_number >= 1 && $dose_number <= $max_doses);
    $parsedDate = DateTime::createFromFormat('!Y-m-d', $schedule_date);
    $dateErrors = DateTime::getLastErrors();
    $parsedTime = DateTime::createFromFormat('!H:i', $schedule_time);
    $timeErrors = DateTime::getLastErrors();
    $parsedEndTime = DateTime::createFromFormat('!H:i', $schedule_end_time);
    $endTimeErrors = DateTime::getLastErrors();
    $validDate = $parsedDate && $parsedDate->format('Y-m-d') === $schedule_date
        && ($dateErrors === false || ($dateErrors['warning_count'] === 0 && $dateErrors['error_count'] === 0));
    $validTime = $parsedTime && $parsedTime->format('H:i') === $schedule_time
        && ($timeErrors === false || ($timeErrors['warning_count'] === 0 && $timeErrors['error_count'] === 0));
    $validEndTime = $parsedEndTime && $parsedEndTime->format('H:i') === $schedule_end_time
        && ($endTimeErrors === false || ($endTimeErrors['warning_count'] === 0 && $endTimeErrors['error_count'] === 0));
    $startMinute = $validTime ? ((int) $parsedTime->format('H')) * 60 + (int) $parsedTime->format('i') : 0;
    $endMinute = $validEndTime ? ((int) $parsedEndTime->format('H')) * 60 + (int) $parsedEndTime->format('i') : 0;

    if (!in_array($category, ['Child', 'Maternal'], true) || !$validDate || !$validRescheduleAllowedDates
        || !$validTime || !$validEndTime
        || $startMinute < 7 * 60 || $endMinute > 17 * 60
        || ($startMinute - 7 * 60) % 20 !== 0
        || $endMinute <= $startMinute
        || !$validAppointmentType || !$validServiceType || !$validDoseNumber || strlen($service_type) > 255
        || !is_array($patient_ids) || !$patient_ids) {
        $message = "Error: Schedule time must be between 7:00 AM and 5:00 PM, with the end time later than the start. Check the other schedule details and patient selection.";
    } elseif (!$schedulePatientLinkReady) {
        $message = "Run database_maternal_schedule_links.sql in phpMyAdmin before creating schedules.";
    } else {
        $patient_ids = array_values(array_unique(array_filter(array_map(
            static function ($patientId) {
                return filter_var($patientId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            },
            $patient_ids
        ))));

        if (!$patient_ids) {
            $message = "Error: Select at least one valid patient.";
        } elseif (!$conn->begin_transaction()) {
            error_log('Unable to begin batch schedule transaction: ' . $conn->error);
            $message = "Unable to start schedule creation. Please try again.";
        } else {
            $busyStmt = $conn->prepare("SELECT TIME_TO_SEC(schedule_time) AS slot_seconds
                FROM schedules
                WHERE schedule_date = ?
                  AND LOWER(TRIM(status)) IN ('pending', 'approved', 'rescheduled', 'reschedule requested')
                FOR UPDATE");
            $insertStmt = $conn->prepare("INSERT INTO schedules
                (category, appointment_type, patient_id, patient_name, schedule_date, reschedule_allowed_date,
                    schedule_time, service_type, dose_number, notes, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $allowedDateStmt = $conn->prepare("INSERT INTO schedule_reschedule_allowed_dates (schedule_id, allowed_date)
                VALUES (?, ?)");
            $allowedTimeStmt = $conn->prepare("INSERT INTO schedule_reschedule_allowed_times
                (schedule_id, allowed_date, allowed_time) VALUES (?, ?, ?)");
            $patientQuery = $category === 'Child'
                ? "SELECT child_name AS full_name FROM children WHERE id = ? LIMIT 1"
                : "SELECT CONCAT(client_fname, ' ', client_lname) AS full_name FROM maternal_registration WHERE id = ? LIMIT 1";
            $patientStmt = $conn->prepare($patientQuery);

            if (!$busyStmt || !$insertStmt || !$allowedDateStmt || !$allowedTimeStmt || !$patientStmt) {
                $prepareError = $conn->error;
                $conn->rollback();
                if ($busyStmt) $busyStmt->close();
                if ($insertStmt) $insertStmt->close();
                if ($allowedDateStmt) $allowedDateStmt->close();
                if ($allowedTimeStmt) $allowedTimeStmt->close();
                if ($patientStmt) $patientStmt->close();
                error_log('Unable to prepare batch schedule: ' . $prepareError);
                $message = "Unable to prepare the schedules. Please try again.";
            } else {
                $busyStmt->bind_param('s', $schedule_date);
                if (!$busyStmt->execute()) {
                    $queryError = $busyStmt->error;
                    $busyStmt->close();
                    $insertStmt->close();
                    $allowedDateStmt->close();
                    $allowedTimeStmt->close();
                    $patientStmt->close();
                    $conn->rollback();
                    error_log('Unable to check existing appointment times: ' . $queryError);
                    $message = "Unable to check existing appointments. No schedules were created.";
                } else {
                    $busyTimes = [];
                    $busyResult = $busyStmt->get_result();
                    while ($busyRow = $busyResult->fetch_assoc()) {
                        $busyTimes[] = (int) floor(((int) $busyRow['slot_seconds']) / 60);
                    }
                    $busyStmt->close();

                    $assignedTimes = [];
                    $success = true;
                    $failureMessage = '';
                    $slotIntervalMinutes = 20;

                    foreach ($patient_ids as $patient_id) {
                        $patientStmt->bind_param('i', $patient_id);
                        if (!$patientStmt->execute()) {
                            $failureMessage = 'Unable to load a selected patient. No schedules were created.';
                            error_log('Unable to load patient for batch schedule: ' . $patientStmt->error);
                            $success = false;
                            break;
                        }
                        $patientRow = $patientStmt->get_result()->fetch_assoc();
                        if (!$patientRow) {
                            $failureMessage = 'A selected patient could not be found. No schedules were created.';
                            $success = false;
                            break;
                        }

                        $slotMinute = $startMinute;
                        while ($slotMinute + $slotIntervalMinutes <= $endMinute && $slotMinute < 1440) {
                            $hasConflict = false;
                            foreach ($busyTimes as $busyMinute) {
                                if (abs($slotMinute - $busyMinute) < $slotIntervalMinutes) {
                                    $hasConflict = true;
                                    break;
                                }
                            }
                            if (!$hasConflict) {
                                break;
                            }
                            $slotMinute += $slotIntervalMinutes;
                        }

                        if ($slotMinute + $slotIntervalMinutes > $endMinute || $slotMinute >= 1440) {
                            $failureMessage = 'There is not enough time before the selected end time to assign every patient a 20-minute appointment slot. No schedules were created.';
                            $success = false;
                            break;
                        }

                        $slotTime = sprintf('%02d:%02d:00', intdiv($slotMinute, 60), $slotMinute % 60);
                        $patient_name = $patientRow['full_name'];
                        $insertStmt->bind_param(
                            'ssisssssiss',
                            $category,
                            $appointment_type,
                            $patient_id,
                            $patient_name,
                            $schedule_date,
                            $reschedule_allowed_date,
                            $slotTime,
                            $service_type,
                            $dose_number,
                            $notes,
                            $status
                        );
                        if (!$insertStmt->execute()) {
                            $failureMessage = 'Unable to save all schedules. No schedules were created.';
                            error_log('Unable to save batch schedule: ' . $insertStmt->error);
                            $success = false;
                            break;
                        }

                        $new_schedule_id = $conn->insert_id;
                        foreach ($reschedule_allowed_dates as $allowed_date) {
                            $allowedDateStmt->bind_param('is', $new_schedule_id, $allowed_date);
                            if (!$allowedDateStmt->execute()) {
                                $failureMessage = 'Unable to save allowed reschedule dates. No schedules were created.';
                                error_log('Unable to save allowed reschedule date: ' . $allowedDateStmt->error);
                                $success = false;
                                break 2;
                            }
                        }
                        foreach ($reschedule_allowed_slots as $allowed_slot) {
                            $allowedTimeStmt->bind_param(
                                'iss',
                                $new_schedule_id,
                                $allowed_slot['date'],
                                $allowed_slot['time']
                            );
                            if (!$allowedTimeStmt->execute()) {
                                $failureMessage = 'Unable to save allowed reschedule times. No schedules were created.';
                                error_log('Unable to save allowed reschedule time: ' . $allowedTimeStmt->error);
                                $success = false;
                                break 2;
                            }
                        }

                        $busyTimes[] = $slotMinute;
                        $assignedTimes[] = [
                            'id' => $new_schedule_id,
                            'patient_name' => $patient_name,
                            'time' => $slotTime
                        ];
                    }

                    $patientStmt->close();
                    $insertStmt->close();
                    $allowedDateStmt->close();
                    $allowedTimeStmt->close();

                    if (!$success) {
                        $conn->rollback();
                        $message = $failureMessage;
                    } elseif (!$conn->commit()) {
                        $conn->rollback();
                        error_log('Unable to commit batch schedule transaction: ' . $conn->error);
                        $message = "Unable to save the schedules. Please try again.";
                    } else {
                        foreach ($assignedTimes as $assigned) {
                            $new_schedule_id = (int) $assigned['id'];
                            $patient_name = $assigned['patient_name'];
                            $slotTime = $assigned['time'];
                            logAdminAction(
                                $conn,
                                "Created {$category} schedule ID {$new_schedule_id} for {$patient_name} ({$service_type}) on {$schedule_date} at {$slotTime}."
                            );
                            $date_fmt = date('F j, Y', strtotime($schedule_date));
                            $time_fmt = date('g:i A', strtotime($slotTime));
                            notify_user_by_schedule(
                                $conn,
                                $new_schedule_id,
                                $patient_name,
                                "New Schedule: {$service_type}",
                                "You have a new {$appointment_type} schedule for {$patient_name} — {$service_type}"
                                    . ($dose_number !== null ? " (Dose {$dose_number})" : '')
                                    . " on {$date_fmt} at {$time_fmt}.",
                                'new_schedule'
                            );
                        }
                        $message = "Successfully created 20-minute appointment slots for " . count($assignedTimes) . " patient(s).";
                    }
                }
            }
        }
    }
}

// Handle Super Admin approval or rejection of an Admin's schedule change.
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['review_schedule_change'])) {
    $request_id = filter_var($_POST['change_request_id'] ?? null, FILTER_VALIDATE_INT);
    $action = $_POST['schedule_change_action'] ?? '';
    $csrf_valid = hash_equals($scheduleChangeCsrfToken, (string) ($_POST['schedule_change_csrf'] ?? ''));

    if (($_SESSION['role'] ?? '') !== 'Super Admin') {
        http_response_code(403);
        $message = "Only a Super Admin can review schedule changes.";
    } elseif (!$csrf_valid || !$request_id || !in_array($action, ['approve', 'reject'], true)) {
        http_response_code($csrf_valid ? 400 : 403);
        $message = "Invalid schedule change review request.";
    } else {
        $conn->begin_transaction();
        $approval_stmt = $conn->prepare("SELECT * FROM schedule_change_approvals
            WHERE id = ? AND status = 'Pending' FOR UPDATE");
        if (!$approval_stmt) {
            $conn->rollback();
            $message = "Unable to load schedule change request: " . $conn->error;
        } else {
            $approval_stmt->bind_param("i", $request_id);
            if (!$approval_stmt->execute()) {
                $approval_error = $approval_stmt->error;
                $approval_stmt->close();
                $conn->rollback();
                $message = "Unable to load schedule change request: " . $approval_error;
            } else {
                $approval = $approval_stmt->get_result()->fetch_assoc();
                $approval_stmt->close();
                if (!$approval) {
                    $conn->rollback();
                    $message = "This schedule change has already been reviewed.";
                } else {
                    $schedule_id = (int) $approval['schedule_id'];
                    $old_stmt = $conn->prepare("SELECT patient_id, patient_name, category, appointment_type, service_type, dose_number,
                            schedule_date, reschedule_allowed_date, schedule_time, notes, status
                        FROM schedules WHERE id = ? FOR UPDATE");
                    if (!$old_stmt) {
                        $conn->rollback();
                        $message = "Unable to load the scheduled appointment: " . $conn->error;
                    } else {
                        $old_stmt->bind_param("i", $schedule_id);
                        if (!$old_stmt->execute()) {
                            $old_error = $old_stmt->error;
                            $old_stmt->close();
                            $conn->rollback();
                            $message = "Unable to load the scheduled appointment: " . $old_error;
                        } else {
                            $old_schedule = $old_stmt->get_result()->fetch_assoc();
                            $old_stmt->close();
                            if (!$old_schedule) {
                                if ($action === 'reject') {
                                    $review_stmt = $conn->prepare("UPDATE schedule_change_approvals
                                        SET status = 'Rejected', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP
                                        WHERE id = ? AND status = 'Pending'");
                                    if (!$review_stmt) {
                                        $conn->rollback();
                                        $message = "Unable to reject the stale schedule change: " . $conn->error;
                                    } else {
                                        $reviewer_id = (int) $_SESSION['user_id'];
                                        $review_stmt->bind_param("ii", $reviewer_id, $request_id);
                                        $review_saved = $review_stmt->execute() && $review_stmt->affected_rows === 1;
                                        $review_error = $review_stmt->error;
                                        $review_stmt->close();
                                        if (!$review_saved) {
                                            $conn->rollback();
                                            $message = "Unable to reject the stale schedule change: " . $review_error;
                                        } else {
                                            $conn->commit();
                                            $message = "Schedule change rejected because the original appointment no longer exists.";
                                        }
                                    }
                                } else {
                                    $conn->rollback();
                                    $message = "The scheduled appointment no longer exists; this change cannot be approved.";
                                }
                            } else {
                                $updated = true;
                                if ($action === 'approve') {
                                    $change = $approval;
                                    $change['schedule_id'] = $schedule_id;
                                    $change['status'] = $approval['proposed_status'];
                                    $updated = apply_schedule_change($conn, $change, $old_schedule);
                                }

                                if (!$updated) {
                                    $conn->rollback();
                                    $message = "Unable to apply the schedule change. No changes were saved.";
                                } else {
                                    $new_status = $action === 'approve' ? 'Approved' : 'Rejected';
                                    $review_stmt = $conn->prepare("UPDATE schedule_change_approvals
                                        SET status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP
                                        WHERE id = ? AND status = 'Pending'");
                                    if (!$review_stmt) {
                                        $conn->rollback();
                                        $message = "Unable to save the review result: " . $conn->error;
                                    } else {
                                        $reviewer_id = (int) $_SESSION['user_id'];
                                        $review_stmt->bind_param("sii", $new_status, $reviewer_id, $request_id);
                                        $review_saved = $review_stmt->execute() && $review_stmt->affected_rows === 1;
                                        $review_error = $review_stmt->error;
                                        $review_stmt->close();
                                        if (!$review_saved) {
                                            $conn->rollback();
                                            $message = "Unable to save the review result: " . $review_error;
                                        } else {
                                            $conn->commit();
                                            $message = $action === 'approve'
                                                ? "Schedule change approved and applied. The scheduled account was notified if linked."
                                                : "Schedule change rejected. The original schedule remains unchanged.";
                                            logAdminAction(
                                                $conn,
                                                "{$new_status} schedule change request ID {$request_id} for schedule ID {$schedule_id}."
                                            );
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

// Admin edits are queued for Super Admin approval. Super Admin edits apply immediately.
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['update_schedule'])) {
    $id = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT);
    $category = trim((string) ($_POST['category'] ?? ''));
    $patient_name = trim((string) ($_POST['patient_name'] ?? ''));
    $schedule_date = trim((string) ($_POST['schedule_date'] ?? ''));
    $reschedule_allowed_date_input = trim((string) ($_POST['reschedule_allowed_date'] ?? ''));
    $reschedule_allowed_date = $reschedule_allowed_date_input !== '' ? $reschedule_allowed_date_input : null;
    $schedule_time = trim((string) ($_POST['schedule_time'] ?? ''));
    $appointment_type = trim((string) ($_POST['appointment_type'] ?? ''));
    $service_type = trim((string) ($_POST['service_type'] ?? ''));
    $dose_input = trim((string) ($_POST['dose_number'] ?? ''));
    $dose_number = $appointment_type === 'Immunization' && ctype_digit($dose_input) ? (int) $dose_input : null;
    $notes = trim((string) ($_POST['notes'] ?? ''));
    $status = trim((string) ($_POST['status'] ?? ''));
    $csrf_valid = hash_equals($scheduleChangeCsrfToken, (string) ($_POST['schedule_change_csrf'] ?? ''));
    $valid_date = DateTime::createFromFormat('!Y-m-d', $schedule_date);
    $valid_date = $valid_date && $valid_date->format('Y-m-d') === $schedule_date;
    $valid_reschedule_date = $reschedule_allowed_date === null
        ? true
        : DateTime::createFromFormat('!Y-m-d', $reschedule_allowed_date);
    $valid_reschedule_date = $valid_reschedule_date === true
        || ($valid_reschedule_date
            && $valid_reschedule_date->format('Y-m-d') === $reschedule_allowed_date
            && $reschedule_allowed_date >= date('Y-m-d'));
    $valid_time_minute = DateTime::createFromFormat('!H:i', $schedule_time);
    $valid_time_second = DateTime::createFromFormat('!H:i:s', $schedule_time);
    $valid_time = ($valid_time_minute && $valid_time_minute->format('H:i') === $schedule_time)
        || ($valid_time_second && $valid_time_second->format('H:i:s') === $schedule_time);
    $max_doses = $scheduleVaccineDoseCounts[$service_type] ?? 3;
    $validDoseNumber = $appointment_type === 'Check-up'
        ? $dose_input === ''
        : ($dose_number !== null && $dose_number >= 1 && $dose_number <= $max_doses);

    if (!$csrf_valid || !$id || !in_array($category, ['Child', 'Maternal'], true)
        || !in_array($appointment_type, ['Immunization', 'Check-up'], true)
        || $patient_name === '' || $service_type === '' || !$valid_date || !$valid_reschedule_date
        || !$valid_time || !$validDoseNumber
        || !in_array($status, ['Pending', 'Approved', 'Completed', 'Cancelled', 'Reschedule Requested'], true)) {
        http_response_code($csrf_valid ? 400 : 403);
        $message = "Invalid schedule details. Please refresh the page and try again.";
    } else {
        $change = [
            'schedule_id' => (int) $id,
            'patient_name' => $patient_name,
            'category' => $category,
            'appointment_type' => $appointment_type,
            'schedule_date' => $schedule_date,
            'reschedule_allowed_date' => $reschedule_allowed_date,
            'schedule_time' => $schedule_time,
            'service_type' => $service_type,
            'dose_number' => $dose_number,
            'notes' => $notes,
            'status' => $status,
        ];
        $conn->begin_transaction();
        $old_stmt = $conn->prepare("SELECT patient_id, patient_name, category, appointment_type, service_type, dose_number,
                schedule_date, reschedule_allowed_date, schedule_time, notes, status
            FROM schedules WHERE id = ? FOR UPDATE");
        if (!$old_stmt) {
            $conn->rollback();
            $message = "Unable to load the scheduled appointment: " . $conn->error;
        } else {
            $old_stmt->bind_param("i", $id);
            if (!$old_stmt->execute()) {
                $old_error = $old_stmt->error;
                $old_stmt->close();
                $conn->rollback();
                $message = "Unable to load the scheduled appointment: " . $old_error;
            } else {
                $old_schedule = $old_stmt->get_result()->fetch_assoc();
                $old_stmt->close();
                if (!$old_schedule) {
                    $conn->rollback();
                    $message = "The scheduled appointment no longer exists.";
                } elseif (($_SESSION['role'] ?? '') === 'Admin') {
                    $pending_stmt = $conn->prepare("SELECT id FROM schedule_change_approvals
                        WHERE schedule_id = ? AND status = 'Pending' LIMIT 1");
                    if (!$pending_stmt) {
                        $conn->rollback();
                        $message = "Unable to check pending approvals: " . $conn->error;
                    } else {
                        $pending_stmt->bind_param("i", $id);
                        if (!$pending_stmt->execute()) {
                            $pending_error = $pending_stmt->error;
                            $pending_stmt->close();
                            $conn->rollback();
                            $message = "Unable to check pending approvals: " . $pending_error;
                        } elseif ($pending_stmt->get_result()->num_rows > 0) {
                            $pending_stmt->close();
                            $conn->rollback();
                            $message = "This schedule already has a pending Super Admin approval.";
                        } else {
                            $pending_stmt->close();
                            $request_stmt = $conn->prepare("INSERT INTO schedule_change_approvals
                                (schedule_id, requested_by, patient_name, category, appointment_type, schedule_date,
                                    reschedule_allowed_date, schedule_time, service_type, dose_number, notes, proposed_status)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                            if (!$request_stmt) {
                                $conn->rollback();
                                $message = "Unable to submit the schedule change for approval: " . $conn->error;
                            } else {
                                $requester_id = (int) $_SESSION['user_id'];
                                $request_stmt->bind_param(
                                    "iisssssssiss",
                                    $id,
                                    $requester_id,
                                    $patient_name,
                                    $category,
                                    $appointment_type,
                                    $schedule_date,
                                    $reschedule_allowed_date,
                                    $schedule_time,
                                    $service_type,
                                    $dose_number,
                                    $notes,
                                    $status
                                );
                                if ($request_stmt->execute()) {
                                    $request_id = (int) $conn->insert_id;
                                    $request_stmt->close();
                                    $admin_notification = $conn->prepare("INSERT INTO notifications
                                        (user_id, target_role, schedule_id, title, message, type)
                                        VALUES (0, 'Super Admin', ?, 'Schedule Change Approval Needed', ?, 'updated_schedule')");
                                    if (!$admin_notification) {
                                        $conn->rollback();
                                        $message = "Unable to notify Super Admin about this change: " . $conn->error;
                                    } else {
                                        $admin_notice = "Admin #{$requester_id} submitted a {$appointment_type} schedule edit for {$patient_name} ({$service_type}) for review.";
                                        $admin_notification->bind_param("is", $id, $admin_notice);
                                        if (!$admin_notification->execute()) {
                                            $notification_error = $admin_notification->error;
                                            $admin_notification->close();
                                            $conn->rollback();
                                            $message = "Unable to notify Super Admin about this change: " . $notification_error;
                                        } else {
                                            $admin_notification->close();
                                            $conn->commit();
                                            $message = "Schedule change submitted for Super Admin approval. The current schedule remains active until it is approved.";
                                            logAdminAction(
                                                $conn,
                                                "Submitted schedule change request ID {$request_id} for schedule ID {$id} ({$patient_name})."
                                            );
                                        }
                                    }
                                } else {
                                    $request_error = $request_stmt->error;
                                    $request_stmt->close();
                                    $conn->rollback();
                                    $message = "Unable to submit the schedule change for approval: " . $request_error;
                                }
                            }
                        }
                    }
                } elseif (($_SESSION['role'] ?? '') === 'Super Admin') {
                    if (apply_schedule_change($conn, $change, $old_schedule)) {
                        $conn->commit();
                        $message = "Schedule updated successfully. The scheduled account was notified if linked.";
                    } else {
                        $conn->rollback();
                        $message = "Unable to update the schedule. No changes were saved.";
                    }
                } else {
                    $conn->rollback();
                    http_response_code(403);
                    $message = "You are not allowed to edit schedules.";
                }
            }
        }
    }
}

// Handle Delete Schedule
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['delete_schedule'])) {
    $id = intval($_POST['schedule_id']);
    $sched_stmt = $conn->prepare("SELECT patient_name, service_type, schedule_date FROM schedules WHERE id = ?");
    $sched = null;
    if ($sched_stmt) {
        $sched_stmt->bind_param("i", $id);
        if ($sched_stmt->execute()) {
            $sched = $sched_stmt->get_result()->fetch_assoc();
        }
        $sched_stmt->close();
    }

    if ($sched) {
        $date_fmt = date('F j, Y', strtotime($sched['schedule_date']));
        notify_user_by_schedule($conn, $id, $sched['patient_name'],
            "Schedule Cancelled",
            "Your {$sched['service_type']} schedule on {$date_fmt} was cancelled by the health center.",
            'cancelled_schedule'
        );
    }

    $sql = "DELETE FROM schedules WHERE id = ?";
    if ($stmt = $conn->prepare($sql)) {
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            $message = "Schedule deleted successfully!";
            if ($sched) {
                logAdminAction(
                    $conn,
                    "Deleted schedule ID {$id} for {$sched['patient_name']} ({$sched['service_type']}) dated {$sched['schedule_date']}."
                );
            } else {
                logAdminAction($conn, "Deleted schedule ID {$id}.");
            }
            $return_tab = preg_replace('/[^a-zA-Z]/', '', $_POST['return_tab'] ?? 'childTab');
            header("Location: schedule_management.php?tab=" . urlencode($return_tab) . "&msg=deleted");
            exit();
        } else {
            $message = "Error deleting schedule: " . $conn->error;
        }
        $stmt->close();
    }
}

// Handle Reschedule Confirmation (Approve / Reject)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['handle_reschedule'])) {
    $request_id = (int) ($_POST['reschedule_request_id'] ?? 0);
    $action = $_POST['reschedule_action'] ?? '';
    if ($request_id < 1 || !in_array($action, ['approve', 'reject'], true)) {
        $message = "Invalid reschedule request.";
    } else {
        $conn->begin_transaction();
        $request_stmt = $conn->prepare("SELECT r.schedule_id, r.requester_id, r.requested_date,
                r.requested_time, s.patient_name, s.service_type, s.schedule_date, s.schedule_time, s.notes
            FROM schedule_reschedule_requests r
            JOIN schedules s ON s.id = r.schedule_id
            WHERE r.id = ? AND r.status = 'Pending'
            FOR UPDATE");
        if (!$request_stmt) {
            $conn->rollback();
            $message = "Unable to load reschedule request: " . $conn->error;
        } else {
            $request_stmt->bind_param("i", $request_id);
            if (!$request_stmt->execute()) {
                $request_error = $request_stmt->error;
                $request_stmt->close();
                $conn->rollback();
                $message = "Unable to load reschedule request: " . $request_error;
            } else {
                $request = $request_stmt->get_result()->fetch_assoc();
                $request_stmt->close();

                if (!$request) {
                    $conn->rollback();
                    $message = "This reschedule request has already been processed.";
                } else {
                    $new_request_status = $action === 'approve' ? 'Approved' : 'Rejected';
                    $update_request = $conn->prepare("UPDATE schedule_reschedule_requests
                        SET status = ? WHERE id = ? AND status = 'Pending'");
                    $update_request->bind_param("si", $new_request_status, $request_id);
                    $request_updated = $update_request->execute() && $update_request->affected_rows === 1;
                    $update_error = $update_request->error;
                    $update_request->close();

                    if (!$request_updated) {
                        $conn->rollback();
                        $message = "Unable to process reschedule request: " . $update_error;
                    } else {
                        $schedule_id = (int) $request['schedule_id'];

                        // On approve: always set to Approved.
                        // On reject: check if any other pending requests remain; if not, revert to Pending.
                        if ($action === 'approve') {
                            $schedule_status = 'Approved';
                            // Also close out any other stale pending requests for this schedule
                            $conn->query("UPDATE schedule_reschedule_requests
                                SET status = 'Superseded'
                                WHERE schedule_id = $schedule_id
                                  AND id != $request_id
                                  AND LOWER(status) = 'pending'");
                        } else {
                            $remaining = $conn->query("SELECT COUNT(*) AS c
                                FROM schedule_reschedule_requests
                                WHERE schedule_id = $schedule_id AND LOWER(status) = 'pending'");
                            $rem_count = $remaining ? (int)$remaining->fetch_assoc()['c'] : 0;
                            $schedule_status = $rem_count > 0 ? 'Reschedule Requested' : 'Pending';
                        }

                        $old_date = $request['schedule_date'];
                        $notes = $request['notes'] ?? '';

                        // Worker may override the requested date/time from the modal
                        $override_date = trim($_POST['override_date'] ?? '');
                        $override_time = trim($_POST['override_time'] ?? '');
                        $worker_note   = trim($_POST['worker_note']   ?? '');

                        $final_date = ($action === 'approve' && !empty($override_date))
                            ? $override_date
                            : $request['requested_date'];
                        $final_time = ($action === 'approve' && !empty($override_time))
                            ? $override_time
                            : $request['requested_time'];

                        if ($action === 'approve') {
                            $notes = trim($notes . ' | Rescheduled (Orig: ' . $old_date . ')');
                            if (!empty($override_date) && $override_date !== $request['requested_date']) {
                                $notes = trim($notes . ' | Worker adjusted to: ' . $override_date);
                            }
                        }
                        if (!empty($worker_note)) {
                            $notes = trim($notes . ' | Worker note: ' . $worker_note);
                        }

                        if ($action === 'approve') {
                            $update_schedule = $conn->prepare("UPDATE schedules
                                SET schedule_date = ?, schedule_time = ?, status = ?, notes = ? WHERE id = ?");
                            if ($update_schedule) {
                                $update_schedule->bind_param(
                                    "ssssi",
                                    $final_date,
                                    $final_time,
                                    $schedule_status,
                                    $notes,
                                    $schedule_id
                                );
                            }
                        } else {
                            // On reject, still save the worker note to the schedule notes if provided
                            if (!empty($worker_note)) {
                                $update_schedule = $conn->prepare("UPDATE schedules SET status = ?, notes = ? WHERE id = ?");
                                if ($update_schedule) {
                                    $update_schedule->bind_param("ssi", $schedule_status, $notes, $schedule_id);
                                }
                            } else {
                                $update_schedule = $conn->prepare("UPDATE schedules SET status = ? WHERE id = ?");
                                if ($update_schedule) {
                                    $update_schedule->bind_param("si", $schedule_status, $schedule_id);
                                }
                            }
                        }

                        if (!$update_schedule) {
                            $schedule_error = $conn->error;
                            $conn->rollback();
                            $message = "Unable to prepare schedule update: " . $schedule_error;
                        } elseif (!$update_schedule->execute()) {
                            $schedule_error = $update_schedule->error;
                            $update_schedule->close();
                            $conn->rollback();
                            $message = "Unable to update schedule: " . $schedule_error;
                        } else {
                            $update_schedule->close();
                            $requester_id = (int) $request['requester_id'];
                            if ($requester_id < 1) {
                                $conn->rollback();
                                $message = "Unable to notify the user: the reschedule request has no linked user account.";
                            } else {
                                $date = $action === 'approve' ? $final_date : $request['schedule_date'];
                                $time = $action === 'approve' ? $final_time : $request['schedule_time'];
                                $date_fmt = date('F j, Y', strtotime($date));
                                $time_fmt = date('g:i A', strtotime($time));
                                $title = $action === 'approve'
                                    ? "Reschedule Request Approved"
                                    : "Reschedule Request Rejected";
                                $notification_message = $action === 'approve'
                                    ? "Your reschedule request for {$request['service_type']} has been approved. Your schedule is now {$date_fmt} at {$time_fmt}."
                                    : "Your reschedule request for {$request['service_type']} was not approved. The current schedule on {$date_fmt} at {$time_fmt} remains.";
                                $notification = $conn->prepare("INSERT INTO notifications
                                    (user_id, target_role, schedule_id, title, message, type)
                                    VALUES (?, 'User', ?, ?, ?, 'updated_schedule')");

                                if (!$notification) {
                                    $notification_error = $conn->error;
                                    $conn->rollback();
                                    $message = "Unable to prepare the user notification: " . $notification_error;
                                } else {
                                    $notification->bind_param(
                                        "iiss",
                                        $requester_id,
                                        $schedule_id,
                                        $title,
                                        $notification_message
                                    );
                                    if (!$notification->execute()) {
                                        $notification_error = $notification->error;
                                        $notification->close();
                                        $conn->rollback();
                                        $message = "Unable to save the user notification: " . $notification_error;
                                    } else {
                                        $notification->close();
                                        if (!$conn->commit()) {
                                            $commit_error = $conn->error;
                                            $conn->rollback();
                                            $message = "Unable to save the reschedule decision: " . $commit_error;
                                        } else {
                                            $message = $action === 'approve'
                                                ? "Reschedule approved. The schedule is now set for " . date('F j, Y', strtotime($final_date)) . " at " . date('g:i A', strtotime($final_time)) . "."
                                                : "Reschedule request rejected.";
                                            $reschedule_action_label = $action === 'approve' ? 'Approved' : 'Rejected';
                                            $reschedule_action_detail = $action === 'approve'
                                                ? "to {$final_date} at {$final_time}"
                                                : "requested for {$request['requested_date']} at {$request['requested_time']}";
                                            logAdminAction(
                                                $conn,
                                                "{$reschedule_action_label} reschedule request ID {$request_id} for schedule ID {$schedule_id} ({$request['patient_name']}) {$reschedule_action_detail}."
                                            );
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

// Handle Reschedule Request Form Submission
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['request_reschedule'])) {
    $schedule_id = intval($_POST['schedule_id']);
    $new_date = trim($_POST['new_date'] ?? '');
    $new_time = trim($_POST['new_time'] ?? '');
    $reason = trim($_POST['reason'] ?? '');

    $update_query = "UPDATE schedules 
                     SET status = 'Reschedule Requested', 
                         notes = CONCAT(COALESCE(notes, ''), ' | Request: ', ?, ' ', ?, ' | Reason: ', ?)
                     WHERE id = ?";

    if ($stmt = $conn->prepare($update_query)) {
        $stmt->bind_param("sssi", $new_date, $new_time, $reason, $schedule_id);
        
        if ($stmt->execute()) {
            $request_insert = $conn->prepare("INSERT INTO schedule_reschedule_requests
                (schedule_id, requester_id, requested_date, requested_time, reason)
                VALUES (?, 0, ?, ?, ?)");
            if ($request_insert) {
                $request_insert->bind_param("isss", $schedule_id, $new_date, $new_time, $reason);
                if ($request_insert->execute()) {
                    $message = "<div class='alert success'><i class='fa fa-check-circle'></i> Tagumpay na naipadala ang iyong request para sa pagbabago ng iskedyul!</div>";
                    logAdminAction(
                        $conn,
                        "Submitted a reschedule request for schedule ID {$schedule_id}: {$new_date} at {$new_time}. Reason: {$reason}"
                    );
                } else {
                    $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Nabigo ang pag-save ng request: " . htmlspecialchars($request_insert->error) . "</div>";
                }
                $request_insert->close();
            } else {
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Nabigo ang pag-save ng request: " . htmlspecialchars($conn->error) . "</div>";
            }
        } else {
            $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Nabigo ang pag-request: " . htmlspecialchars($stmt->error) . "</div>";
        }
        $stmt->close();
    }
}
// SECURED QUERIES
// Move appointments whose scheduled date has passed into the completed records.
$completePastSchedules = $conn->query("UPDATE schedules
    SET status = 'Completed'
    WHERE schedule_date < CURDATE()
      AND LOWER(TRIM(status)) IN ('pending', 'approved', 'rescheduled')");
if (!$completePastSchedules) {
    die("Unable to complete past schedules: " . $conn->error);
}

// Deduplicate: for each patient+service combination, prefer the latest Approved row
// over any older Pending row. We pick the row with the highest id per patient+service.
$result_child = $conn->query("
    SELECT s.*
    FROM schedules s
    WHERE LOWER(s.category) = 'child'
      AND s.status IN ('Pending', 'Approved')
      AND s.id = (
          SELECT s2.id FROM schedules s2
          WHERE LOWER(s2.category) = 'child'
            AND s2.status IN ('Pending', 'Approved')
            AND LOWER(TRIM(s2.patient_name)) = LOWER(TRIM(s.patient_name))
            AND LOWER(TRIM(s2.service_type))  = LOWER(TRIM(s.service_type))
          ORDER BY
              CASE WHEN LOWER(s2.status) = 'approved' THEN 0 ELSE 1 END ASC,
              s2.id DESC
          LIMIT 1
      )
    ORDER BY s.schedule_date ASC, s.schedule_time ASC");
$result_maternal = $conn->query("
    SELECT s.*
    FROM schedules s
    WHERE LOWER(s.category) = 'maternal'
      AND s.status IN ('Pending', 'Approved')
      AND s.id = (
          SELECT s2.id FROM schedules s2
          WHERE LOWER(s2.category) = 'maternal'
            AND s2.status IN ('Pending', 'Approved')
            AND LOWER(TRIM(s2.patient_name)) = LOWER(TRIM(s.patient_name))
            AND LOWER(TRIM(s2.service_type))  = LOWER(TRIM(s.service_type))
          ORDER BY
              CASE WHEN LOWER(s2.status) = 'approved' THEN 0 ELSE 1 END ASC,
              s2.id DESC
          LIMIT 1
      )
    ORDER BY s.schedule_date ASC, s.schedule_time ASC");
$resched_base_sql = "SELECT r.id AS request_id, r.requester_id, r.requested_date,
        r.requested_time, r.reason, r.created_at, s.id AS schedule_id, s.patient_name, s.service_type,
        s.schedule_date, s.schedule_time, s.category
    FROM schedule_reschedule_requests r
    JOIN schedules s ON s.id = r.schedule_id
    WHERE r.status = 'Pending' AND s.status = 'Reschedule Requested'
      AND NOT EXISTS (
          SELECT 1
          FROM schedule_reschedule_requests approved
          WHERE approved.schedule_id = r.schedule_id
            AND LOWER(approved.status) = 'approved'
            AND approved.requested_date = r.requested_date
            AND approved.requested_time = r.requested_time
            AND approved.requested_date = s.schedule_date
            AND approved.requested_time = s.schedule_time
      )";
$result_reschedule_child    = $conn->query($resched_base_sql . " AND LOWER(s.category) = 'child'    ORDER BY r.created_at ASC, r.id ASC");
if (!$result_reschedule_child) {
    die("Unable to load pending child reschedule requests: " . $conn->error);
}
$result_reschedule_maternal = $conn->query($resched_base_sql . " AND LOWER(s.category) = 'maternal' ORDER BY r.created_at ASC, r.id ASC");
if (!$result_reschedule_maternal) {
    die("Unable to load pending maternal reschedule requests: " . $conn->error);
}
$result_cancelled_reschedules = $conn->query("SELECT r.id AS request_id, r.requested_date,
        r.requested_time, r.reason, r.cancellation_reason, r.created_at,
        s.patient_name, s.category, s.service_type, s.schedule_date, s.schedule_time
    FROM schedule_reschedule_requests r
    LEFT JOIN schedules s ON s.id = r.schedule_id
    WHERE LOWER(TRIM(r.status)) = 'cancelled'
    ORDER BY r.created_at DESC, r.id DESC");
if (!$result_cancelled_reschedules) {
    die("Unable to load cancelled reschedule requests: " . $conn->error);
}
// Count only actionable requests included in the child and maternal lists.
$result_reschedule_count = $conn->query("SELECT COUNT(*) AS c FROM (" . $resched_base_sql . ") AS pending_reschedule_requests");
if (!$result_reschedule_count) {
    die("Unable to count pending reschedule requests: " . $conn->error);
}
$resched_total = $result_reschedule_count ? (int)$result_reschedule_count->fetch_assoc()['c'] : 0;
$result_completed = $conn->query("SELECT * FROM schedules WHERE status = 'Completed' ORDER BY schedule_date DESC, schedule_time DESC");
$result_schedule_change_approvals = false;
if (($_SESSION['role'] ?? '') === 'Super Admin') {
    $result_schedule_change_approvals = $conn->query("SELECT a.*, s.patient_name AS current_patient_name,
            s.category AS current_category, s.appointment_type AS current_appointment_type,
            s.schedule_date AS current_schedule_date,
            s.schedule_time AS current_schedule_time, s.service_type AS current_service_type,
            s.status AS current_status
        FROM schedule_change_approvals a
        LEFT JOIN schedules s ON s.id = a.schedule_id
        WHERE a.status = 'Pending'
        ORDER BY a.created_at ASC, a.id ASC");
    if (!$result_schedule_change_approvals) {
        die("Unable to load schedule change approvals: " . $conn->error);
    }
}

$result_infants = $conn->query("SELECT c.id, c.child_name AS full_name,
        COALESCE(NULLIF(TRIM(c.mother_name), ''), NULLIF(TRIM(c.father_name), '')) AS guardian_name,
        'Child' AS category
    FROM children c
    WHERE c.user_id IS NULL
       OR c.id = (
            SELECT MAX(c2.id)
            FROM children c2
            WHERE c2.user_id = c.user_id
              AND LOWER(TRIM(c2.child_name)) = LOWER(TRIM(c.child_name))
       )
    ORDER BY c.child_name ASC");
$result_maternal_patients = $conn->query("SELECT m.id,
        TRIM(CONCAT(COALESCE(m.client_fname, ''), ' ', COALESCE(m.client_lname, ''))) AS full_name,
        TIMESTAMPDIFF(YEAR, m.dob, CURDATE()) AS age_years,
        NULLIF(TRIM(m.barangay), '') AS barangay,
        'Maternal' AS category
    FROM maternal_registration m
    WHERE m.user_id IS NULL
       OR m.id = (
            SELECT MAX(m2.id)
            FROM maternal_registration m2
            WHERE m2.user_id = m.user_id
              AND LOWER(TRIM(CONCAT(COALESCE(m2.client_fname, ''), ' ', COALESCE(m2.client_lname, ''))))
                  = LOWER(TRIM(CONCAT(COALESCE(m.client_fname, ''), ' ', COALESCE(m.client_lname, ''))))
       )
    ORDER BY m.client_lname ASC, m.client_fname ASC");

function isImmunizationService($service_type, $appointment_type = '') {
    if (in_array($appointment_type, ['Immunization', 'Check-up'], true)) {
        return $appointment_type === 'Immunization';
    }

    return preg_match(
        '/\b(immuni[sz]ation|vaccin(?:e|ation)|bakuna|bcg|opv|ipv|pcv|mmr|pentavalent|penta|hepa?\s*b|hepatitis\s*b|hib|dpt|tdap|rotavirus|influenza|tetanus|pneumococcal|oral polio|inactivated polio)\b/i',
        (string) $service_type
    ) === 1;
}

function renderScheduleSection($title, $category, $schedules) {
    ?>
    <section class="schedule-section">
        <h3><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?> Appointments (<?= count($schedules) ?>)</h3>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Patient Name (<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>)</th>
                        <th>Appointment Type / Vaccine / Check-up</th>
                        <th>Date &amp; Time</th>
                        <th>Status</th>
                        <th>Notes</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($schedules): ?>
                        <?php foreach ($schedules as $row):
                            $total_req = (int) ($row['total_resched_count'] ?? 0);
                            $orig_date = '';
                            if (preg_match('/Rescheduled \(Orig: ([^)]+)\)/', $row['notes'] ?? '', $match)) {
                                $orig_date = date('M d, Y', strtotime($match[1]));
                            }
                        ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($row['patient_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td>
                                    <small><?= htmlspecialchars($row['appointment_type'] ?? 'Check-up', ENT_QUOTES, 'UTF-8') ?></small><br>
                                    <?= htmlspecialchars($row['service_type'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (!empty($row['dose_number'])): ?><br><small>Dose <?= (int) $row['dose_number'] ?></small><?php endif; ?>
                                </td>
                                <td>
                                    <?= date('M d, Y', strtotime($row['schedule_date'])) ?><br>
                                    <small><?= date('h:i A', strtotime($row['schedule_time'])) ?></small><br>
                                    <?php if ($orig_date): ?>
                                        <small style="color:#888;font-size:11px;">Orig: <?= htmlspecialchars($orig_date, ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge-active"><?= htmlspecialchars($row['status'] ?? '', ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td>
                                    <?php if ($orig_date): ?>
                                        <small style="color:#6b7280;">Rescheduled from <?= htmlspecialchars($orig_date, ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php else: ?>
                                        <small style="color:#aaa;">—</small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="display:flex;gap:5px;align-items:center;">
                                        <a href="#" style="color:var(--sage-green);font-weight:bold;text-decoration:none;"
                                           onclick="openEditModal(
                                               '<?= (int) $row['id'] ?>',
                                               '<?= htmlspecialchars($row['patient_name'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['category'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['service_type'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['schedule_date'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['schedule_time'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['status'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['notes'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['appointment_type'] ?? 'Check-up', ENT_QUOTES) ?>',
                                               '<?= (int) ($row['dose_number'] ?? 0) ?>',
                                               '<?= htmlspecialchars($row['reschedule_allowed_date'] ?? '', ENT_QUOTES) ?>'
                                           )">Edit</a>
                                        <span>|</span>
                                        <form method="POST" data-delete-form style="margin:0;">
                                            <input type="hidden" name="schedule_id" value="<?= (int) $row['id'] ?>">
                                            <button type="button" class="btn-delete" onclick="openDeleteModal(this.closest('form'))">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="6" class="empty-schedule">No <?= strtolower(htmlspecialchars($title, ENT_QUOTES, 'UTF-8')) ?> appointments found.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php
}

$childSchedules = $result_child ? $result_child->fetch_all(MYSQLI_ASSOC) : [];
$maternalSchedules = $result_maternal ? $result_maternal->fetch_all(MYSQLI_ASSOC) : [];
$childImmunizationSchedules = array_values(array_filter($childSchedules, function ($schedule) {
    return isImmunizationService($schedule['service_type'] ?? '', $schedule['appointment_type'] ?? '');
}));
$childCheckupSchedules = array_values(array_filter($childSchedules, function ($schedule) {
    return !isImmunizationService($schedule['service_type'] ?? '', $schedule['appointment_type'] ?? '');
}));
$maternalImmunizationSchedules = array_values(array_filter($maternalSchedules, function ($schedule) {
    return isImmunizationService($schedule['service_type'] ?? '', $schedule['appointment_type'] ?? '');
}));
$maternalCheckupSchedules = array_values(array_filter($maternalSchedules, function ($schedule) {
    return !isImmunizationService($schedule['service_type'] ?? '', $schedule['appointment_type'] ?? '');
}));
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Schedule Management | Alawihao Health Center</title>
    <style>
        :root {
            --sage-green: #718355;
            --light-beige: #fdfbf7;
            --border-color: #d1d5db;
            --sidebar-width: 280px;
        }

        body { 
            background-color: var(--light-beige); 
            margin: 0; 
            font-family: 'Times New Roman', serif; 
            overflow-x: hidden;
            color: #111;
        }

        #main { 
            margin-left: var(--sidebar-width); 
            width: calc(100% - var(--sidebar-width));
            padding: 20px 30px;
            box-sizing: border-box;
            min-height: 100vh;
            transition: margin-left 0.3s ease, width 0.3s ease;
        }

        body.sidebar-collapsed #main {
            margin-left: 0 !important;
            width: 100%;
        }

        .container {
            width: 100%;
            max-width: none;
            margin: 0;
        }

        .page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            border-bottom: 1px solid #111;
            padding-bottom: 10px;
        }

        .page-header h2 {
            margin: 0;
            font-size: 1.2rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* The sidebar's fixed bell handles notifications */

        .btn-add {
            background-color: var(--sage-green);
            color: white;
            border: none;
            padding: 8px 15px;
            border-radius: 3px;
            cursor: pointer;
            font-family: inherit;
            text-transform: uppercase;
            font-size: 0.8rem;
            font-weight: bold;
            margin-right: 56px; /* clear the fixed notification bell */
        }

        .btn-delete {
            background-color: #991b1b;
            color: white;
            border: none;
            padding: 4px 10px;
            border-radius: 3px;
            cursor: pointer;
            font-family: inherit;
            text-transform: uppercase;
            font-size: 0.75rem;
            font-weight: bold;
            text-decoration: none;
        }

        .tabs {
            display: flex;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border-color);
            flex-wrap: wrap;
            gap: 5px;
        }

        .tab {
            padding: 10px 20px;
            cursor: pointer;
            text-transform: uppercase;
            font-size: 0.85rem;
            font-weight: bold;
            color: #666;
            background: transparent;
            border: none;
            border-bottom: 3px solid transparent;
            font-family: inherit;
        }

        .tab.active {
            color: var(--sage-green);
            border-bottom-color: var(--sage-green);
        }

        .tab-content {
            display: none;
            background: #fff;
            padding: 20px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
        }

        .tab-content.active {
            display: block;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.9rem;
        }

        .table-scroll {
            width: 100%;
            overflow-x: auto;
        }

        .schedule-section {
            margin-bottom: 18px;
            padding: 16px 18px;
            background: #fff;
            border: 1px solid #edf0eb;
            border-radius: 10px;
            box-shadow: 0 4px 14px rgba(31, 41, 55, 0.08);
        }

        .schedule-section:last-child {
            margin-bottom: 0;
        }

        .schedule-section h3 {
            margin: 0 0 12px;
            color: var(--sage-green);
            font-size: 1rem;
        }

        .empty-schedule {
            padding: 24px 12px;
            color: #94a3b8;
            text-align: center;
        }

        .reschedule-requests-table {
            min-width: 1000px;
        }

        .reschedule-requests-table th:nth-child(1) { min-width: 145px; }
        .reschedule-requests-table th:nth-child(4) { min-width: 150px; }
        .reschedule-requests-table th:nth-child(5) { min-width: 240px; }

        th, td {
            padding: 12px 15px;
            text-align: left;
            border-bottom: 1px solid var(--border-color);
        }

        th {
            text-transform: uppercase;
            font-size: 0.8rem;
            color: #4b5563;
            background-color: #fafaf9;
        }

        .badge {
            padding: 4px 8px;
            border-radius: 2px;
            font-size: 0.75rem;
            text-transform: uppercase;
            font-weight: bold;
        }
        .badge-active { background: #e0f2fe; color: #0369a1; }
        .badge-completed { background: #f0fdf4; color: #166534; }
        .badge-cancelled { background: #ffeeef; color: #991b1b; }
        .badge-resched { background: #fef3c7; color: #92400e; }
        .btn-record-link {
            display: inline-block;
            padding: 7px 10px;
            border-radius: 6px;
            background: #718355;
            color: #fff;
            font-size: 0.78rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }
        .btn-record-link:hover { background: #5e7044; }

        .modal {
            display: none; 
            position: fixed; 
            z-index: 1000; 
            left: 0; top: 0; 
            width: 100%; height: 100%; 
            background-color: rgba(0,0,0,0.5); 
            overflow-y: auto;
        }

        .modal-content {
            background-color: #fff;
            margin: 3% auto;
            padding: 25px;
            border-radius: 4px;
            width: 480px;
        }

        .form-group {
            margin-bottom: 15px;
        }

        .form-group label {
            display: block;
            font-size: 0.8rem;
            text-transform: uppercase;
            color: #4b5563;
            margin-bottom: 5px;
        }

        .form-group input, .form-group select, .form-group textarea {
            width: 100%;
            padding: 8px;
            border: 1px solid var(--border-color);
            border-radius: 2px;
            font-family: inherit;
            box-sizing: border-box;
        }

        .patient-checklist-box {
            max-height: 150px;
            overflow-y: auto;
            border: 1px solid var(--border-color);
            padding: 8px;
            background: #fafaf9;
            border-radius: 2px;
        }

        .patient-checkbox-item {
            display: flex;
            align-items: center;
            margin-bottom: 6px;
            font-size: 0.85rem;
        }

        .patient-checkbox-item input {
            width: auto;
            margin-right: 8px;
        }

        .btn-submit {
            width: 100%;
            background-color: var(--sage-green);
            color: white;
            border: none;
            padding: 10px;
            cursor: pointer;
            text-transform: uppercase;
            font-weight: bold;
            margin-top: 10px;
        }
        
        .success-msg {
            color: #166534; background: #f0fdf4; padding: 10px;
            border-left: 3px solid var(--sage-green); margin-bottom: 15px;
        }

        .error-msg {
            color: #b42318; background: #fff1f0; padding: 10px;
            border-left: 3px solid #d92d20; margin-bottom: 15px;
        }

        @media (max-width: 900px) {
            #main {
                margin-left: 0;
                width: 100%;
                padding: 20px;
            }
            .page-header {
                align-items: flex-start;
                gap: 12px;
                flex-wrap: wrap;
            }
            .page-header > div {
                flex-wrap: wrap;
            }
            .btn-add {
                margin-right: 0;
            }
            .tab-content {
                padding: 14px;
            }
        }

        @media (max-width: 560px) {
            #main { padding: 14px 12px; }
            .page-header h2 { font-size: 1rem; }
            .tabs {
                flex-wrap: nowrap;
                overflow-x: auto;
                white-space: nowrap;
            }
            .tab { padding: 10px 13px; font-size: 0.75rem; }
            th, td { padding: 10px 12px; }
        }
    </style>

    <!-- ── Delete Confirmation Modal ── -->
    <style>
        .delete-modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.45);
            z-index: 9999;
            align-items: center;
            justify-content: center;
        }
        .delete-modal-overlay.is-open { display: flex; }
        .delete-modal {
            background: #fff;
            border-radius: 14px;
            padding: 32px 28px 24px;
            width: 100%;
            max-width: 380px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.18);
            text-align: center;
            animation: deleteModalIn 0.18s ease;
        }
        @keyframes deleteModalIn {
            from { transform: scale(0.92); opacity: 0; }
            to   { transform: scale(1);    opacity: 1; }
        }
        .delete-modal-icon {
            width: 56px; height: 56px;
            background: #fee2e2;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            margin: 0 auto 16px;
            font-size: 1.5rem;
            color: #991b1b;
        }
        .delete-modal h3 {
            margin: 0 0 8px;
            font-size: 1rem;
            font-weight: 700;
            color: #1a1a1a;
        }
        .delete-modal p {
            margin: 0 0 24px;
            font-size: 0.85rem;
            color: #6b7280;
            line-height: 1.55;
        }
        .delete-modal-actions {
            display: flex;
            gap: 10px;
            justify-content: center;
        }
        .delete-modal-cancel {
            flex: 1;
            padding: 10px 18px;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background: #fff;
            color: #374151;
            font-size: 0.88rem;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.15s;
        }
        .delete-modal-cancel:hover { background: #f3f4f6; }
        .delete-modal-confirm {
            flex: 1;
            padding: 10px 18px;
            border: none;
            border-radius: 8px;
            background: #991b1b;
            color: #fff;
            font-size: 0.88rem;
            font-weight: 700;
            cursor: pointer;
            transition: background 0.15s;
        }
        .delete-modal-confirm:hover { background: #7f1d1d; }
    </style>

<?php $notif_path='../'; include '../notif_assets.php'; ?>
</head>
<body>

<!-- ── Delete Confirmation Modal ── -->
<div class="delete-modal-overlay" id="deleteModalOverlay" role="dialog" aria-modal="true" aria-labelledby="deleteModalTitle">
    <div class="delete-modal">
        <div class="delete-modal-icon"><i class="fa fa-trash-can"></i></div>
        <h3 id="deleteModalTitle">Delete Schedule</h3>
        <p>Sigurado ka bang gusto mong idelete ang schedule na ito?<br>Hindi na ito mababawi.</p>
        <div class="delete-modal-actions">
            <button class="delete-modal-cancel" onclick="closeDeleteModal()">Cancel</button>
            <button class="delete-modal-confirm" id="deleteModalConfirm">Delete</button>
        </div>
    </div>
</div>

<?php 
    if (isset($_SESSION['role']) && $_SESSION['role'] === 'Super Admin') {
        include 'super_admin_sidebar.php';
    } else {
        include 'admin_sidebar.php'; 
    }
?>

<div id="main">
    <div class="container">
        
        <div class="page-header">
            <h2>Schedule Management</h2>
            <div style="display:flex;align-items:center;gap:12px;">
                <button class="btn-add" onclick="document.getElementById('addModal').style.display='block'">+ Add New Batch Schedule</button>
                <?php include '../notif_bell.php'; ?>
            </div>
        </div>

        <?php
            $messageHttpStatus = http_response_code();
            $messageIsError = $messageHttpStatus !== false && $messageHttpStatus >= 400;
        ?>
        <?php if (!empty($message)): ?>
            <div class="<?= $messageIsError ? 'error-msg' : 'success-msg' ?>"
                role="<?= $messageIsError ? 'alert' : 'status' ?>"><?= $message ?></div>
        <?php endif; ?>
        <?php if (!$schedulePatientLinkReady): ?>
            <div class="success-msg" style="color:#92400e;background:#fffbeb;border-left-color:#f59e0b;">
                Run <code>database_maternal_schedule_links.sql</code> in phpMyAdmin to enable reliable patient links for schedules.
            </div>
        <?php endif; ?>

    <div class="tabs">
        <button class="tab active" onclick="openTab(event, 'childTab')">Child Schedule</button>
        <button class="tab" onclick="openTab(event, 'maternalTab')">Maternal Schedule</button>
        <button class="tab" onclick="openTab(event, 'reschedTab')">Reschedule Requests<?php if ($resched_total > 0): ?> (<?= $resched_total ?>)<?php endif; ?></button>
        <button class="tab" onclick="openTab(event, 'completedTab')">Completed Appointments</button>
        <?php if (($_SESSION['role'] ?? '') === 'Super Admin'): ?>
            <button class="tab" onclick="openTab(event, 'scheduleChangeApprovalsTab')">
                Admin Edit Approvals<?php if ($result_schedule_change_approvals->num_rows > 0): ?> (<?= (int) $result_schedule_change_approvals->num_rows ?>)<?php endif; ?>
            </button>
        <?php endif; ?>
    </div>

        <!-- Child Schedule Tab Content -->
        <div id="childTab" class="tab-content active">
            <?php renderScheduleSection('Immunization', 'Child', $childImmunizationSchedules); ?>
            <?php renderScheduleSection('Check-up', 'Child', $childCheckupSchedules); ?>
        </div>

        <!-- Maternal Schedule Tab Content -->
        <div id="maternalTab" class="tab-content">
            <?php renderScheduleSection('Immunization', 'Maternal', $maternalImmunizationSchedules); ?>
            <?php renderScheduleSection('Check-up', 'Maternal', $maternalCheckupSchedules); ?>
        </div>

        <!-- Reschedule Requests Tab Content -->
        <div id="reschedTab" class="tab-content">

            <?php
            // Helper to render one reschedule requests table
            function renderReschedTable($result, $label) { ?>
            <section class="schedule-section">
                <h3><?= htmlspecialchars($label) ?> Reschedule Requests
                    (<?= $result ? $result->num_rows : 0 ?>)
                </h3>
                <div class="table-scroll">
                <table class="reschedule-requests-table">
                    <thead>
                        <tr>
                            <th>Patient Name</th>
                            <th>Appointment Type / Vaccine / Check-up</th>
                            <th>Current Schedule</th>
                            <th>Requested Date &amp; Time</th>
                            <th>Reason</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($result && $result->num_rows > 0): ?>
                            <?php while($row = $result->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($row['patient_name'] ?? '') ?></strong></td>
                                    <td><?= htmlspecialchars($row['service_type'] ?? '') ?></td>
                                    <td><?= date('M d, Y', strtotime($row['schedule_date'])) ?><br><small><?= date('h:i A', strtotime($row['schedule_time'])) ?></small></td>
                                    <td><?= date('M d, Y', strtotime($row['requested_date'])) ?><br><small><?= date('h:i A', strtotime($row['requested_time'])) ?></small></td>
                                    <td><?= nl2br(htmlspecialchars($row['reason'] ?? 'No reason provided')) ?></td>
                                    <td><span class="badge badge-resched">Resched Requested</span></td>
                                    <td>
                                        <button class="btn-add" style="padding: 4px 8px; font-size: 0.75rem;"
                                            onclick='openReschedModal(
                                                <?= (int) $row["request_id"] ?>,
                                                <?= json_encode($row["patient_name"] ?? "", JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                                                <?= json_encode($row["requested_date"], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                                                <?= json_encode(substr($row["requested_time"], 0, 5), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>,
                                                <?= json_encode($row["reason"] ?? "", JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP) ?>
                                            )'>Review</button>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="7" style="text-align:center;">No pending <?= strtolower(htmlspecialchars($label)) ?> reschedule requests.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                </div>
            </section>
            <?php } ?>

            <?php renderReschedTable($result_reschedule_maternal, 'Maternal'); ?>
            <?php renderReschedTable($result_reschedule_child,    'Child'); ?>

            <section class="schedule-section">
                <h3>Cancelled Reschedule Requests (<?= $result_cancelled_reschedules->num_rows ?>)</h3>
                <div class="table-scroll">
                <table class="reschedule-requests-table">
                    <thead>
                        <tr>
                            <th>Patient Name</th>
                            <th>Category</th>
                            <th>Appointment / Vaccine / Check-up</th>
                            <th>Current Schedule</th>
                            <th>Requested Date &amp; Time</th>
                            <th>Request Reason</th>
                            <th>Cancellation Reason</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($result_cancelled_reschedules->num_rows > 0): ?>
                            <?php while ($row = $result_cancelled_reschedules->fetch_assoc()): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($row['patient_name'] ?? 'Appointment no longer exists', ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td><?= htmlspecialchars($row['category'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($row['service_type'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <?php if (!empty($row['schedule_date'])): ?>
                                            <?= date('M d, Y', strtotime($row['schedule_date'])) ?><br>
                                            <small><?= date('h:i A', strtotime($row['schedule_time'])) ?></small>
                                        <?php else: ?>
                                            Appointment no longer exists
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= date('M d, Y', strtotime($row['requested_date'])) ?><br>
                                        <small><?= date('h:i A', strtotime($row['requested_time'])) ?></small>
                                    </td>
                                    <td><?= nl2br(htmlspecialchars($row['reason'] ?? 'No reason provided', ENT_QUOTES, 'UTF-8')) ?></td>
                                    <td><?= nl2br(htmlspecialchars($row['cancellation_reason'] ?? 'No cancellation reason provided', ENT_QUOTES, 'UTF-8')) ?></td>
                                    <td><span class="badge badge-cancelled">Cancelled</span></td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="8" style="text-align:center;">No cancelled reschedule requests.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                </div>
            </section>

        </div>

        <!-- Completed Appointments Tab Content -->
        <div id="completedTab" class="tab-content">
            <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Patient Name</th>
                        <th>Category</th>
                        <th>Service / Check-up</th>
                        <th>Date & Time Completed</th>
                        <th>Status</th>
                        <th>Notes</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($result_completed && $result_completed->num_rows > 0): ?>
                        <?php while($row = $result_completed->fetch_assoc()): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($row['patient_name']) ?></strong></td>
                                <td><?= htmlspecialchars($row['category']) ?></td>
                                <td>
                                    <small><?= htmlspecialchars($row['appointment_type'] ?? 'Check-up', ENT_QUOTES, 'UTF-8') ?></small><br>
                                    <?= htmlspecialchars($row['service_type'], ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td><?= date('M d, Y', strtotime($row['schedule_date'])) ?><br><small><?= date('h:i A', strtotime($row['schedule_time'])) ?></small></td>
                                <td><span class="badge badge-completed"><?= htmlspecialchars($row['status']) ?></span></td>
                                <td><small><?= htmlspecialchars($row['notes'] ?? 'None') ?></small></td>
                                <td>
                                    <div style="display: flex; gap: 5px; align-items: center;">
                                        <a href="#" style="color: var(--sage-green); font-weight: bold; text-decoration: none;" 
                                           onclick="openEditModal(
                                               '<?= $row['id'] ?>', 
                                               '<?= htmlspecialchars($row['patient_name'], ENT_QUOTES) ?>', 
                                               '<?= $row['category'] ?>', 
                                               '<?= htmlspecialchars($row['service_type'], ENT_QUOTES) ?>', 
                                               '<?= $row['schedule_date'] ?>', 
                                               '<?= $row['schedule_time'] ?>', 
                                               '<?= $row['status'] ?>',
                                               '<?= htmlspecialchars($row['notes'] ?? '', ENT_QUOTES) ?>',
                                               '<?= htmlspecialchars($row['appointment_type'] ?? 'Check-up', ENT_QUOTES) ?>',
                                               '<?= (int) ($row['dose_number'] ?? 0) ?>',
                                               '<?= htmlspecialchars($row['reschedule_allowed_date'] ?? '', ENT_QUOTES) ?>'
                                           )">Edit</a>
                                        <span>|</span>
                                        <form method="POST" data-delete-form style="margin:0;">
                                            <input type="hidden" name="schedule_id" value="<?= $row['id'] ?>">
                                            <button type="button" class="btn-delete" onclick="openDeleteModal(this.closest('form'))">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="7" style="text-align:center;">No completed appointments records yet.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>

        <?php if (($_SESSION['role'] ?? '') === 'Super Admin'): ?>
        <div id="scheduleChangeApprovalsTab" class="tab-content">
            <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Requested By</th>
                        <th>Patient</th>
                        <th>Current Schedule</th>
                        <th>Proposed Schedule</th>
                        <th>Service / Status</th>
                        <th>Notes</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($result_schedule_change_approvals->num_rows > 0): ?>
                        <?php while ($change_request = $result_schedule_change_approvals->fetch_assoc()): ?>
                            <tr>
                                <td>Admin #<?= (int) $change_request['requested_by'] ?><br><small><?= htmlspecialchars($change_request['created_at'], ENT_QUOTES, 'UTF-8') ?></small></td>
                                <td>
                                    <?= htmlspecialchars($change_request['patient_name'], ENT_QUOTES, 'UTF-8') ?>
                                    <br><small><?= htmlspecialchars($change_request['category'], ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php if ($change_request['current_patient_name'] !== null && $change_request['current_patient_name'] !== $change_request['patient_name']): ?>
                                        <br><small>Current: <?= htmlspecialchars($change_request['current_patient_name'], ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($change_request['current_schedule_date'] !== null): ?>
                                        <?= htmlspecialchars(date('M d, Y', strtotime($change_request['current_schedule_date'])), ENT_QUOTES, 'UTF-8') ?>
                                        <br><small><?= htmlspecialchars(date('h:i A', strtotime($change_request['current_schedule_time'])), ENT_QUOTES, 'UTF-8') ?>
                                        · <?= htmlspecialchars($change_request['current_appointment_type'] ?? 'Check-up', ENT_QUOTES, 'UTF-8') ?>
                                        · <?= htmlspecialchars($change_request['current_service_type'], ENT_QUOTES, 'UTF-8') ?>
                                        · <?= htmlspecialchars($change_request['current_status'], ENT_QUOTES, 'UTF-8') ?></small>
                                    <?php else: ?>
                                        <span>Appointment no longer exists</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= htmlspecialchars(date('M d, Y', strtotime($change_request['schedule_date'])), ENT_QUOTES, 'UTF-8') ?>
                                    <br><small><?= htmlspecialchars(date('h:i A', strtotime($change_request['schedule_time'])), ENT_QUOTES, 'UTF-8') ?></small>
                                </td>
                                <td>
                                    <?= htmlspecialchars($change_request['appointment_type'], ENT_QUOTES, 'UTF-8') ?>
                                    · <?= htmlspecialchars($change_request['service_type'], ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (!empty($change_request['dose_number'])): ?>
                                        · Dose <?= (int) $change_request['dose_number'] ?>
                                    <?php endif; ?>
                                    <br><small><?= htmlspecialchars($change_request['proposed_status'], ENT_QUOTES, 'UTF-8') ?></small>
                                </td>
                                <td><?= nl2br(htmlspecialchars($change_request['notes'] ?? '', ENT_QUOTES, 'UTF-8')) ?></td>
                                <td>
                                    <form method="POST" action="?tab=scheduleChangeApprovalsTab" style="display:flex;flex-direction:column;gap:6px;min-width:110px;">
                                        <input type="hidden" name="schedule_change_csrf" value="<?= htmlspecialchars($scheduleChangeCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="change_request_id" value="<?= (int) $change_request['id'] ?>">
                                        <?php if ($change_request['current_schedule_date'] !== null): ?>
                                            <button type="submit" name="schedule_change_action" value="approve" class="btn-add" style="margin:0;">Approve</button>
                                        <?php endif; ?>
                                        <button type="submit" name="schedule_change_action" value="reject" class="btn-delete">Reject</button>
                                        <input type="hidden" name="review_schedule_change" value="1">
                                    </form>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr><td colspan="7" style="text-align:center;">No schedule edits awaiting approval.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<!-- Add Batch Schedule Modal -->
<div id="addModal" class="modal">
    <div class="modal-content">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 style="margin: 0; text-transform: uppercase; font-size: 1rem;">Add Batch Schedule</h3>
            <span style="cursor: pointer; font-weight: bold;" onclick="document.getElementById('addModal').style.display='none'">&times;</span>
        </div>
        
        <form method="POST">
            <div class="form-group">
                <label>Category</label>
                <select name="category" id="batch_category" required onchange="filterPatientsByCategory(); updateServiceTypeOptions()">
                    <option value="Child">Child Schedule</option>
                    <option value="Maternal">Maternal Schedule</option>
                </select>
            </div>
            <div class="form-group">
                <label>Schedule Date</label>
                <input type="date" name="schedule_date" id="batch_schedule_date" value="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="form-group">
                <label for="allowedRescheduleDateInput">User Reschedule Date and Time Options (Optional)</label>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <input type="date" id="allowedRescheduleDateInput" min="<?= date('Y-m-d') ?>">
                    <input type="time" id="allowedRescheduleTimeInput">
                    <button type="button" class="btn-add" id="addAllowedRescheduleDateButton"
                        onclick="addAllowedRescheduleSlot()" disabled
                        style="width:auto; margin:0; white-space:nowrap;">Add option</button>
                </div>
                <small>Add each date and time users may request. Leave empty to allow any date and time.</small>
                <div id="allowedRescheduleDateList" style="display:flex; flex-wrap:wrap; gap:6px; margin-top:6px;"></div>
                <div id="allowedRescheduleDateInputs"></div>
            </div>
            <div class="form-group">
                <label for="batch_schedule_time">Schedule Time (7:00 AM-4:40 PM)</label>
                <select name="schedule_time" id="batch_schedule_time" required disabled>
                    <?php for ($timeOptionMinute = 7 * 60; $timeOptionMinute < 17 * 60; $timeOptionMinute += 20): ?>
                        <?php $timeOptionValue = sprintf('%02d:%02d', intdiv($timeOptionMinute, 60), $timeOptionMinute % 60); ?>
                        <option value="<?= $timeOptionValue ?>"
                            data-label="<?= date('h:i A', strtotime($timeOptionValue)) ?>"
                            <?= $timeOptionValue === '08:00' ? 'selected' : '' ?>>
                            <?= date('h:i A', strtotime($timeOptionValue)) ?>
                        </option>
                    <?php endfor; ?>
                </select>
                <small id="batchBusyTimeStatus" aria-live="polite"
                    style="display:block; white-space:normal; line-height:1.4;">Checking unavailable times...</small>
                <small>20-minute slots; each appointment must finish by 5:00 PM.</small>
                <button type="button" id="retryBusyTimesButton" onclick="loadBusyScheduleTimes()"
                    hidden style="margin-top:4px;padding:4px 8px;">Retry availability check</button>
            </div>
            <div class="form-group">
                <label for="batch_schedule_end_time">Appointment End Time (up to 5:00 PM)</label>
                <input type="time" name="schedule_end_time" id="batch_schedule_end_time"
                    value="17:00" min="07:20" max="17:00" required>
                <small></small>
            </div>
            <div class="form-group">
                <label for="batch_appointment_type">Appointment Type</label>
                <select name="appointment_type" id="batch_appointment_type" required onchange="updateServiceTypeOptions()">
                    <option value="" selected disabled>-- Select appointment type --</option>
                    <option value="Immunization">Immunization</option>
                    <option value="Check-up">Check-up</option>
                </select>
            </div>
            <div class="form-group">
                <label for="batch_service_type">Vaccine / Check-up</label>
                <select name="service_type" id="batch_service_type" required onchange="toggleCustomServiceType(); updateBatchDoseOptions()">
                    <option value="" selected disabled>-- Select appointment type first --</option>
                    <?php foreach ($scheduleServiceTypes as $serviceCategory => $appointmentTypes): ?>
                        <?php foreach ($appointmentTypes as $serviceAppointmentType => $serviceTypes): ?>
                            <?php foreach ($serviceTypes as $serviceType): ?>
                            <option value="<?= htmlspecialchars($serviceType, ENT_QUOTES, 'UTF-8') ?>"
                                data-category="<?= htmlspecialchars($serviceCategory, ENT_QUOTES, 'UTF-8') ?>"
                                data-appointment-type="<?= htmlspecialchars($serviceAppointmentType, ENT_QUOTES, 'UTF-8') ?>"
                                data-dose-count="<?= (int) ($scheduleVaccineDoseCounts[$serviceType] ?? 3) ?>">
                                <?= htmlspecialchars($serviceType, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <option value="__other__">Other / custom vaccine or service</option>
                </select>
                <div class="form-group" id="customServiceTypeGroup" style="display:none; margin:10px 0 0;">
                    <label for="custom_service_type">Enter vaccine or check-up name</label>
                    <input type="text" name="custom_service_type" id="custom_service_type" maxlength="255" disabled>
                </div>
            </div>
            <div class="form-group" id="batchDoseGroup" style="display:none;">
                <label for="batch_dose_number">Dose / Take Number</label>
                <select name="dose_number" id="batch_dose_number" disabled>
                    <option value="" selected disabled>-- Select dose number --</option>
                    <option value="1">Dose 1</option>
                    <option value="2">Dose 2</option>
                    <option value="3">Dose 3</option>
                </select>
            </div>
            <div class="form-group">
                <label for="batchPatientSearch">Search and select patients</label>
                <input type="search" id="batchPatientSearch" placeholder="Type a patient name to search..."
                    autocomplete="off">
                <small id="batchPatientSelectionCount" aria-live="polite">No patients selected</small>
                <div class="patient-checklist-box" id="patientChecklistContainer"
                    style="max-height:180px; overflow-y:auto; display:none;">
                    <?php if ($result_infants && $result_infants->num_rows > 0): ?>
                        <?php while($p = $result_infants->fetch_assoc()): ?>
                            <div class="patient-checkbox-item patient-item-row" data-category="Child"
                                data-patient-name="<?= htmlspecialchars($p['full_name'] ?? 'Unnamed Child', ENT_QUOTES, 'UTF-8') ?>">
                                <input type="checkbox" name="patient_ids[]" value="<?= $p['id'] ?>" id="pat_child_<?= $p['id'] ?>">
                                <label for="pat_child_<?= $p['id'] ?>" style="display:inline; margin:0; text-transform:none; cursor:pointer;">
                                    <?= htmlspecialchars($p['full_name'] ?? 'Unnamed Child', ENT_QUOTES, 'UTF-8') ?>
                                    <small style="color:#666;">(Guardian: <?= !empty($p['guardian_name']) ? htmlspecialchars($p['guardian_name'], ENT_QUOTES, 'UTF-8') : 'N/A' ?>)</small>
                                </label>
                            </div>
                        <?php endwhile; ?>
                    <?php endif; ?>

                    <?php if ($result_maternal_patients && $result_maternal_patients->num_rows > 0): ?>
                        <?php while($p = $result_maternal_patients->fetch_assoc()): ?>
                            <div class="patient-checkbox-item patient-item-row" data-category="Maternal"
                                data-patient-name="<?= htmlspecialchars($p['full_name'] ?? 'Unnamed Mother', ENT_QUOTES, 'UTF-8') ?>"
                                style="display:none;">
                                <input type="checkbox" name="patient_ids[]" value="<?= $p['id'] ?>" id="pat_mat_<?= $p['id'] ?>">
                                <label for="pat_mat_<?= $p['id'] ?>" style="display:inline; margin:0; text-transform:none; cursor:pointer;">
                                    <?= htmlspecialchars($p['full_name'] ?? 'Unnamed Mother', ENT_QUOTES, 'UTF-8') ?>
                                    <small style="color:#666;">
                                        (<?= $p['age_years'] !== null ? (int) $p['age_years'] . ' yrs' : 'Age N/A' ?>
                                        · <?= !empty($p['barangay']) ? 'Brgy. ' . htmlspecialchars($p['barangay'], ENT_QUOTES, 'UTF-8') : 'Barangay N/A' ?>
                                        · ID: <?= (int) $p['id'] ?>)
                                    </small>
                                </label>
                            </div>
                        <?php endwhile; ?>
                    <?php endif; ?>
                    <small id="batchPatientNoResults" style="display:none; padding:8px;">No patients match your search.</small>
                </div>
            </div>
            <div class="form-group">
                <label>Notes / Remarks</label>
                <textarea name="notes" rows="2" placeholder="Optional notes..."></textarea>
            </div>
            <button type="submit" name="add_schedule_batch" id="batchScheduleSubmitButton"
                class="btn-submit" disabled>Save Batch Schedule</button>
        </form>
    </div>
</div>

<!-- Edit Schedule Modal -->
<div id="editModal" class="modal">
    <div class="modal-content">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
            <h3 style="margin: 0; text-transform: uppercase; font-size: 1rem;">Edit Schedule & Status</h3>
            <span style="cursor: pointer; font-weight: bold;" onclick="document.getElementById('editModal').style.display='none'">&times;</span>
        </div>
        
        <form method="POST">
            <input type="hidden" name="schedule_change_csrf" value="<?= htmlspecialchars($scheduleChangeCsrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="schedule_id" id="edit_schedule_id">
            <div class="form-group">
                <label>Patient Name</label>
                <input type="text" name="patient_name" id="edit_patient_name" required>
            </div>
            <div class="form-group">
                <label>Category</label>
                <select name="category" id="edit_category" required>
                    <option value="Child">Child Schedule</option>
                    <option value="Maternal">Maternal Schedule</option>
                </select>
            </div>
            <div class="form-group">
                <label>Appointment Type</label>
                <select name="appointment_type" id="edit_appointment_type" required onchange="updateEditDoseOptions()">
                    <option value="Immunization">Immunization</option>
                    <option value="Check-up">Check-up</option>
                </select>
            </div>
            <div class="form-group">
                <label>Vaccine / Check-up</label>
                <input type="text" name="service_type" id="edit_service_type" required oninput="updateEditDoseOptions()">
            </div>
            <div class="form-group" id="editDoseGroup">
                <label>Dose / Take Number</label>
                <select name="dose_number" id="edit_dose_number">
                    <option value="">Not applicable (check-up)</option>
                    <option value="1">Dose 1</option>
                    <option value="2">Dose 2</option>
                    <option value="3">Dose 3</option>
                </select>
            </div>
            <div class="form-group">
                <label>Schedule Date</label>
                <input type="date" name="schedule_date" id="edit_schedule_date" required>
            </div>
            <div class="form-group">
                <label>User Reschedule Date (Optional)</label>
                <input type="date" name="reschedule_allowed_date" id="edit_reschedule_allowed_date" min="<?= date('Y-m-d') ?>">
                <small></small>
            </div>
            <div class="form-group">
                <label>Schedule Time</label>
                <input type="time" name="schedule_time" id="edit_schedule_time" required>
            </div>
            <div class="form-group">
                <label>Status</label>
                <select name="status" id="edit_status" required>
                    <option value="Pending">Pending</option>
                    <option value="Approved">Approved</option>
                    <option value="Completed">Completed</option>
                    <option value="Cancelled">Cancelled</option>
                    <option value="Reschedule Requested">Reschedule Requested</option>
                </select>
            </div>
            <div class="form-group">
                <label>Notes / Remarks</label>
                <textarea name="notes" id="edit_notes" rows="2"></textarea>
            </div>
            <div style="display: flex; gap: 10px; margin-top: 10px;">
                <button type="submit" name="update_schedule" class="btn-submit" style="margin-top: 0; flex: 2;">Update Schedule</button>
                <button type="button" class="btn-delete" style="flex: 1; padding: 10px; font-size: 0.8rem;" onclick="openDeleteModal(this.closest('form'))">Delete</button>
            </div>
        </form>
    </div>
</div>

<!-- Reschedule Review Modal -->
<div id="reschedModal" class="modal">
    <div class="modal-content" style="max-width:500px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
            <h3 style="margin:0;text-transform:uppercase;font-size:1rem;">Review Reschedule Request</h3>
            <span style="cursor:pointer;font-weight:bold;font-size:1.3rem;" onclick="document.getElementById('reschedModal').style.display='none'">&times;</span>
        </div>

        <form method="POST">
            <input type="hidden" name="reschedule_request_id" id="resched_request_id">

            <!-- Read-only info -->
            <div class="form-group">
                <label>Patient Name</label>
                <input type="text" id="resched_patient_name" readonly style="background:#f3f4f6;">
            </div>

            <div style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;padding:14px 16px;margin-bottom:14px;">
                <p style="margin:0 0 8px;font-size:0.75rem;font-weight:700;color:#6b7280;text-transform:uppercase;letter-spacing:.04em;">Patient's Requested Schedule</p>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.72rem;">Date</label>
                        <input type="date" id="resched_proposed_date" readonly style="background:#fff;">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.72rem;">Time</label>
                        <input type="time" id="resched_proposed_time" readonly style="background:#fff;">
                    </div>
                </div>
            </div>

            <div class="form-group">
                <label>Reason from Patient</label>
                <textarea id="resched_reason" rows="2" readonly style="background:#f3f4f6;resize:none;"></textarea>
            </div>

            <!-- Worker override section -->
            <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:14px 16px;margin-bottom:14px;">
                <p style="margin:0 0 8px;font-size:0.75rem;font-weight:700;color:#92400e;text-transform:uppercase;letter-spacing:.04em;">Worker Override <span style="font-weight:400;text-transform:none;color:#b45309;">(optional — fill if you want a different date)</span></p>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.72rem;">Override Date</label>
                        <input type="date" name="override_date" id="resched_override_date">
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label style="font-size:0.72rem;">Override Time</label>
                        <input type="time" name="override_time" id="resched_override_time">
                    </div>
                </div>
            </div>

            <div class="form-group">
                <label>Worker Note <span style="font-weight:400;color:#6b7280;">(optional)</span></label>
                <textarea name="worker_note" rows="2" placeholder="Add a note for the patient (e.g. please bring your health card)..." style="resize:vertical;"></textarea>
            </div>

            <div class="form-group">
                <label>Action</label>
                <select name="reschedule_action" id="resched_action" required onchange="toggleOverride(this.value)">
                    <option value="approve">Approve Reschedule</option>
                    <option value="reject">Reject Reschedule</option>
                </select>
            </div>

            <button type="submit" name="handle_reschedule" class="btn-submit">Process Request</button>
        </form>
    </div>
</div>

<script>
    const scheduleVaccineDoseCounts = <?= json_encode($scheduleVaccineDoseCounts, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const allowedRescheduleSlots = new Set();
    let busyTimeRequestNumber = 0;

    function scheduleTimeToMinutes(timeValue) {
        const [hours, minutes] = timeValue.split(':').map(Number);
        return hours * 60 + minutes;
    }

    function loadBusyScheduleTimes() {
        const dateInput = document.getElementById('batch_schedule_date');
        const timeSelect = document.getElementById('batch_schedule_time');
        const status = document.getElementById('batchBusyTimeStatus');
        const retryButton = document.getElementById('retryBusyTimesButton');
        const submitButton = document.getElementById('batchScheduleSubmitButton');
        const requestNumber = ++busyTimeRequestNumber;

        timeSelect.disabled = true;
        submitButton.disabled = true;
        retryButton.hidden = true;
        status.style.display = 'block';
        if (!dateInput.value) {
            status.textContent = 'Choose a schedule date to check unavailable times.';
            return;
        }

        status.textContent = 'Checking unavailable times...';
        fetch('schedule_management.php?busy_times_date=' + encodeURIComponent(dateInput.value), {
            headers: { Accept: 'application/json' }
        })
            .then(response => {
                if (!response.ok) {
                    throw new Error('Availability request failed with status ' + response.status);
                }
                return response.json();
            })
            .then(data => {
                if (requestNumber !== busyTimeRequestNumber) return;
                if (!data || !Array.isArray(data.times) || !data.times.every(schedule =>
                    schedule && typeof schedule.category === 'string'
                    && typeof schedule.time === 'string' && /^\d{2}:\d{2}$/.test(schedule.time)
                    && typeof schedule.appointment_type === 'string'
                    && typeof schedule.service_type === 'string'
                )) {
                    throw new Error('Availability response has an invalid format.');
                }

                const busyMinutes = data.times.map(schedule => scheduleTimeToMinutes(schedule.time));
                const availableOptions = [];
                let firstAvailableOption = null;
                let scheduledOptionCount = 0;
                const currentTime = timeSelect.value;
                const currentTimeUnavailable = busyMinutes.some(busyMinute =>
                    Math.abs(scheduleTimeToMinutes(currentTime) - busyMinute) < 20
                );

                Array.from(timeSelect.options).forEach(option => {
                    const overlappingSchedules = data.times.filter(schedule =>
                        Math.abs(scheduleTimeToMinutes(option.value) - scheduleTimeToMinutes(schedule.time)) < 20
                    );
                    const hasScheduledAppointment = overlappingSchedules.length > 0;
                    const appointmentLabels = [...new Set(overlappingSchedules.map(schedule => {
                        const appointment = schedule.service_type
                            ? schedule.appointment_type + ': ' + schedule.service_type
                            : schedule.appointment_type;
                        const category = schedule.category || 'Schedule';
                        return category + ' - ' + appointment + (Number(schedule.dose_number) > 0
                            ? ' (Dose ' + schedule.dose_number + ')'
                            : '');
                    }))];

                    option.disabled = hasScheduledAppointment;
                    option.textContent = option.dataset.label + (hasScheduledAppointment
                        ? ' - ' + appointmentLabels.join('; ')
                        : '');
                    if (hasScheduledAppointment) {
                        scheduledOptionCount++;
                    } else {
                        availableOptions.push(option);
                        if (!firstAvailableOption) firstAvailableOption = option;
                    }
                });

                timeSelect.disabled = !firstAvailableOption;
                submitButton.disabled = !firstAvailableOption;
                if (!firstAvailableOption) {
                    status.textContent = 'No schedule times are available for this date.';
                    status.style.display = 'block';
                    return;
                }
                if (currentTimeUnavailable) {
                    const selectedTimeMinutes = scheduleTimeToMinutes(currentTime);
                    const nextAvailableOption = availableOptions.find(option =>
                        scheduleTimeToMinutes(option.value) >= selectedTimeMinutes
                    ) || firstAvailableOption;
                    timeSelect.value = nextAvailableOption.value;
                }
                status.textContent = scheduledOptionCount ? '' : 'All times are available for this date.';
                status.style.display = scheduledOptionCount > 0 ? 'none' : 'block';
            })
            .catch(error => {
                if (requestNumber !== busyTimeRequestNumber) return;
                console.error('Unable to check unavailable schedule times:', error);
                status.textContent = 'Could not load unavailable times. Retry the check before saving.';
                retryButton.hidden = false;
            });
    }

    function openTab(evt, tabName) {
        const contents = document.querySelectorAll('.tab-content');
        contents.forEach(content => content.classList.remove('active'));
        
        const tabs = document.querySelectorAll('.tab');
        tabs.forEach(tab => tab.classList.remove('active'));
        
        document.getElementById(tabName).classList.add('active');
        if (evt && evt.currentTarget) evt.currentTarget.classList.add('active');
    }

    function openTabFromUrl(tabName) {
        var targetTab = document.getElementById(tabName);
        var targetBtn = document.querySelector('[onclick*="' + tabName + '"]');
        if (!targetTab) return;

        document.querySelectorAll('.tab-content').forEach(function(content) { content.classList.remove('active'); });
        document.querySelectorAll('.tab').forEach(function(button) { button.classList.remove('active'); });
        targetTab.classList.add('active');
        if (targetBtn) targetBtn.classList.add('active');
    }

    function renderAllowedRescheduleDates() {
        const dateList = document.getElementById('allowedRescheduleDateList');
        const dateInputs = document.getElementById('allowedRescheduleDateInputs');
        dateList.replaceChildren();
        dateInputs.replaceChildren();

        Array.from(allowedRescheduleSlots).sort().forEach((dateTimeValue, index) => {
            const [dateValue, timeValue] = dateTimeValue.split('|');
            const [year, month, day] = dateValue.split('-').map(Number);
            const [hours, minutes] = timeValue.split(':').map(Number);
            const formattedDate = new Date(year, month - 1, day).toLocaleDateString('en-US', {
                year: 'numeric',
                month: 'short',
                day: 'numeric'
            });
            const formattedTime = new Date(2000, 0, 1, hours, minutes).toLocaleTimeString('en-US', {
                hour: 'numeric',
                minute: '2-digit'
            });
            const dateChip = document.createElement('span');
            dateChip.style.cssText = 'display:inline-flex;align-items:center;gap:6px;padding:4px 8px;background:#e8f5e9;border-radius:14px;font-size:12px;';
            dateChip.textContent = formattedDate + ' at ' + formattedTime;

            const removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.textContent = '×';
            removeButton.setAttribute('aria-label', 'Remove ' + formattedDate + ' at ' + formattedTime);
            removeButton.style.cssText = 'border:0;background:none;color:#b91c1c;cursor:pointer;padding:0 2px;';
            removeButton.addEventListener('click', () => {
                allowedRescheduleSlots.delete(dateTimeValue);
                renderAllowedRescheduleDates();
                document.getElementById('allowedRescheduleDateInput').dispatchEvent(new Event('input'));
                document.getElementById('allowedRescheduleTimeInput').dispatchEvent(new Event('input'));
            });
            dateChip.appendChild(removeButton);
            dateList.appendChild(dateChip);

            const hiddenDateInput = document.createElement('input');
            hiddenDateInput.type = 'hidden';
            hiddenDateInput.name = `reschedule_allowed_slots[${index}][date]`;
            hiddenDateInput.value = dateValue;
            dateInputs.appendChild(hiddenDateInput);

            const hiddenTimeInput = document.createElement('input');
            hiddenTimeInput.type = 'hidden';
            hiddenTimeInput.name = `reschedule_allowed_slots[${index}][time]`;
            hiddenTimeInput.value = timeValue;
            dateInputs.appendChild(hiddenTimeInput);
        });
    }

    function addAllowedRescheduleSlot() {
        const dateInput = document.getElementById('allowedRescheduleDateInput');
        const timeInput = document.getElementById('allowedRescheduleTimeInput');
        const dateTimeValue = dateInput.value + '|' + timeInput.value;
        if (!dateInput.value || !timeInput.value || allowedRescheduleSlots.has(dateTimeValue)) return;
        allowedRescheduleSlots.add(dateTimeValue);
        timeInput.value = '';
        dateInput.dispatchEvent(new Event('input'));
        timeInput.dispatchEvent(new Event('input'));
        renderAllowedRescheduleDates();
    }

    function updateBatchPatientSearch() {
        const searchInput = document.getElementById('batchPatientSearch');
        const results = document.getElementById('patientChecklistContainer');
        const noResults = document.getElementById('batchPatientNoResults');
        const selectionCount = document.getElementById('batchPatientSelectionCount');
        const selectedCategory = document.getElementById('batch_category').value;
        const query = searchInput.value.trim().toLocaleLowerCase();
        let visibleCount = 0;
        let selectedCount = 0;

        document.querySelectorAll('.patient-item-row').forEach(item => {
            const checkbox = item.querySelector('input[type="checkbox"]');
            const matches = query !== ''
                && item.dataset.category === selectedCategory
                && (item.dataset.patientName || '').toLocaleLowerCase().includes(query);
            item.style.display = matches ? 'flex' : 'none';
            if (matches) visibleCount++;
            if (checkbox && checkbox.checked) selectedCount++;
        });

        results.style.display = query ? 'block' : 'none';
        noResults.style.display = query && visibleCount === 0 ? 'block' : 'none';
        selectionCount.textContent = selectedCount === 1
            ? '1 patient selected'
            : selectedCount + ' patients selected';
    }

    function filterPatientsByCategory() {
        const selectedCategory = document.getElementById('batch_category').value;
        const items = document.querySelectorAll('.patient-item-row');
        
        items.forEach(item => {
            const cat = item.getAttribute('data-category');
            if (cat !== selectedCategory) {
                const checkbox = item.querySelector('input[type="checkbox"]');
                if (checkbox) checkbox.checked = false;
            }
        });
        updateBatchPatientSearch();
    }

    function updateServiceTypeOptions() {
        const selectedCategory = document.getElementById('batch_category').value;
        const appointmentType = document.getElementById('batch_appointment_type').value;
        const serviceSelect = document.getElementById('batch_service_type');
        let selectedOptionIsValid = false;

        Array.from(serviceSelect.options).forEach(option => {
            const optionCategory = option.getAttribute('data-category');
            const optionAppointmentType = option.getAttribute('data-appointment-type');
            const isAvailable = option.value === ''
                || (option.value === '__other__'
                    ? appointmentType !== ''
                    : (!optionCategory || optionCategory === selectedCategory)
                        && (!optionAppointmentType || optionAppointmentType === appointmentType));
            option.hidden = !isAvailable;
            option.disabled = !isAvailable;
            if (option.selected && isAvailable) {
                selectedOptionIsValid = true;
            }
        });

        if (!selectedOptionIsValid) {
            serviceSelect.value = '';
        }
        toggleCustomServiceType();
        updateBatchDoseOptions();
    }

    function toggleCustomServiceType() {
        const serviceSelect = document.getElementById('batch_service_type');
        const customGroup = document.getElementById('customServiceTypeGroup');
        const customInput = document.getElementById('custom_service_type');
        const isCustom = serviceSelect.value === '__other__';

        customGroup.style.display = isCustom ? 'block' : 'none';
        customInput.disabled = !isCustom;
        customInput.required = isCustom;
        if (!isCustom) {
            customInput.value = '';
        }
    }

    function updateBatchDoseOptions() {
        const appointmentType = document.getElementById('batch_appointment_type').value;
        const serviceSelect = document.getElementById('batch_service_type');
        const doseGroup = document.getElementById('batchDoseGroup');
        const doseSelect = document.getElementById('batch_dose_number');
        const selectedOption = serviceSelect.options[serviceSelect.selectedIndex];
        const maxDoses = Number((selectedOption && selectedOption.dataset.doseCount) || 3);
        const isImmunization = appointmentType === 'Immunization';

        doseGroup.style.display = isImmunization ? 'block' : 'none';
        doseSelect.disabled = !isImmunization;
        doseSelect.required = isImmunization;
        Array.from(doseSelect.options).forEach(option => {
            const dose = Number(option.value);
            if (option.value) {
                option.hidden = dose > maxDoses;
                option.disabled = dose > maxDoses;
            }
        });
        if (doseSelect.value && Number(doseSelect.value) > maxDoses) {
            doseSelect.value = '';
        }
    }

    function updateEditDoseOptions() {
        const appointmentType = document.getElementById('edit_appointment_type').value;
        const serviceType = document.getElementById('edit_service_type').value.trim();
        const doseSelect = document.getElementById('edit_dose_number');
        const isImmunization = appointmentType === 'Immunization';
        const maxDoses = Number(scheduleVaccineDoseCounts[serviceType] || 3);

        doseSelect.disabled = !isImmunization;
        doseSelect.required = isImmunization;
        Array.from(doseSelect.options).forEach(option => {
            const dose = Number(option.value);
            if (option.value) {
                option.hidden = dose > maxDoses;
                option.disabled = dose > maxDoses;
            }
        });
        if (!isImmunization || (doseSelect.value && Number(doseSelect.value) > maxDoses)) {
            doseSelect.value = '';
        }
    }

    window.addEventListener('DOMContentLoaded', () => {
        filterPatientsByCategory();
        updateServiceTypeOptions();

        document.getElementById('batchPatientSearch').addEventListener('input', updateBatchPatientSearch);
        document.getElementById('patientChecklistContainer').addEventListener('change', updateBatchPatientSearch);
        const allowedDateInput = document.getElementById('allowedRescheduleDateInput');
        const allowedTimeInput = document.getElementById('allowedRescheduleTimeInput');
        const addAllowedDateButton = document.getElementById('addAllowedRescheduleDateButton');
        const updateAllowedSlotButton = () => {
            const dateTimeValue = allowedDateInput.value + '|' + allowedTimeInput.value;
            addAllowedDateButton.disabled = !allowedDateInput.value || !allowedTimeInput.value
                || allowedRescheduleSlots.has(dateTimeValue);
        };
        allowedDateInput.addEventListener('input', updateAllowedSlotButton);
        allowedTimeInput.addEventListener('input', updateAllowedSlotButton);

        const scheduleDateInput = document.getElementById('batch_schedule_date');
        scheduleDateInput.addEventListener('change', loadBusyScheduleTimes);
        loadBusyScheduleTimes();

        const main = document.getElementById('main');
        const sidebar = document.getElementById('mainSidebar') || document.getElementById('mySidenav');
        if (main && sidebar) {
            const syncMainWidth = () => {
                const sidebarClosed = sidebar.classList.contains('is-hidden')
                    || sidebar.getBoundingClientRect().width === 0;
                document.body.classList.toggle('sidebar-collapsed', sidebarClosed);
            };
            const sidebarObserver = new MutationObserver(syncMainWidth);
            sidebarObserver.observe(sidebar, { attributes: true, attributeFilter: ['class', 'style'] });
            syncMainWidth();
        }

        // Auto-open tab if ?tab= is in the URL (e.g. from notification redirect)
        var urlParams = new URLSearchParams(window.location.search);
        var tabParam  = urlParams.get('tab');
        if (tabParam) {
            openTabFromUrl(tabParam);
        }
    });

    function openEditModal(id, patientName, category, serviceType, scheduleDate, scheduleTime, status, notes, appointmentType, doseNumber, rescheduleAllowedDate) {
        document.getElementById('edit_schedule_id').value = id;
        document.getElementById('edit_patient_name').value = patientName;
        document.getElementById('edit_category').value = category;
        document.getElementById('edit_appointment_type').value = appointmentType;
        document.getElementById('edit_service_type').value = serviceType;
        document.getElementById('edit_dose_number').value = doseNumber && Number(doseNumber) > 0 ? doseNumber : '';
        updateEditDoseOptions();
        document.getElementById('edit_schedule_date').value = scheduleDate;
        document.getElementById('edit_reschedule_allowed_date').value = rescheduleAllowedDate || '';
        document.getElementById('edit_schedule_time').value = scheduleTime;
        document.getElementById('edit_status').value = status;
        document.getElementById('edit_notes').value = notes;
        
        document.getElementById('editModal').style.display = 'block';
    }

    function openReschedModal(requestId, patientName, scheduleDate, scheduleTime, reason) {
        document.getElementById('resched_request_id').value   = requestId;
        document.getElementById('resched_patient_name').value = patientName;
        document.getElementById('resched_proposed_date').value = scheduleDate;
        document.getElementById('resched_proposed_time').value = scheduleTime;
        document.getElementById('resched_reason').value       = reason;
        // Clear override fields and worker note each time modal opens
        document.getElementById('resched_override_date').value = '';
        document.getElementById('resched_override_time').value = scheduleTime; // default to same time
        document.querySelector('[name="worker_note"]').value    = '';
        document.getElementById('resched_action').value        = 'approve';
        toggleOverride('approve');
        document.getElementById('reschedModal').style.display = 'block';
    }

    function toggleOverride(action) {
        // Hide the override / worker-note section when rejecting (still present but less prominent)
        const overrideBox = document.getElementById('resched_override_date')
            ?.closest('[style*="background:#fffbeb"]');
        if (overrideBox) {
            overrideBox.style.opacity = action === 'reject' ? '0.4' : '1';
            overrideBox.style.pointerEvents = action === 'reject' ? 'none' : '';
        }
    }
</script>

<?php include 'footer.php'; ?>
<?php $notif_path='../'; include '../notif_js.php'; ?>

<script>
(function () {
    let _pendingForm = null;

    window.openDeleteModal = function (form) {
        _pendingForm = form;
        document.getElementById('deleteModalOverlay').classList.add('is-open');
        document.getElementById('deleteModalConfirm').focus();
    };

    window.closeDeleteModal = function () {
        _pendingForm = null;
        document.getElementById('deleteModalOverlay').classList.remove('is-open');
    };

    document.getElementById('deleteModalConfirm').addEventListener('click', function () {
        if (!_pendingForm) return;

        // Ensure delete_schedule hidden input exists
        if (!_pendingForm.querySelector('[name="delete_schedule"]')) {
            const h = document.createElement('input');
            h.type = 'hidden'; h.name = 'delete_schedule'; h.value = '1';
            _pendingForm.appendChild(h);
        }

        // Detect which tab this form lives in and send it back as return_tab
        if (!_pendingForm.querySelector('[name="return_tab"]')) {
            const tabContent = _pendingForm.closest('.tab-content');
            const tabId = tabContent ? tabContent.id : 'childTab';
            const rt = document.createElement('input');
            rt.type = 'hidden'; rt.name = 'return_tab'; rt.value = tabId;
            _pendingForm.appendChild(rt);
        }

        _pendingForm.submit();
    });

    // Close on overlay click
    document.getElementById('deleteModalOverlay').addEventListener('click', function (e) {
        if (e.target === this) closeDeleteModal();
    });

    // Close on Escape
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeDeleteModal();
    });
})();
</script>
</body>
</html>