<?php
date_default_timezone_set('Asia/Manila');
session_start();
include '../db_connect.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!in_array($_SESSION['role'] ?? '', ['Admin', 'Super Admin'], true)) {
    http_response_code(403);
    exit(json_encode(['error' => 'Unauthorized']));
}
$dashboard_redirect = $_SESSION['role'] === 'Super Admin'
    ? 'super_admin_dashboard.php'
    : 'admin_dashboard.php';

// --- COUNTS ---
$total_newborns = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as t FROM children WHERE status='Approved'"))['t'] ?? 0;
$total_pregnant = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as t FROM maternal_registration WHERE status='Approved'"))['t'] ?? 0;
$total_patients = $total_newborns + $total_pregnant;
$total_workers = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as t FROM users WHERE role='Admin' AND status='Approved'"))['t'] ?? 0;

$total_pending = (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as t FROM children WHERE status='Pending'"))['t'] ?? 0) + 
                 (mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) as t FROM maternal_registration WHERE status='Pending'"))['t'] ?? 0);

if (!ensureRescheduleRequestsTable($conn)) {
    http_response_code(500);
    exit(json_encode(['error' => 'Unable to load pending reschedule requests.']));
}
$pending_reschedule_query = mysqli_query($conn, "SELECT COUNT(*) AS total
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
      )");
if (!$pending_reschedule_query) {
    error_log('Unable to count pending reschedule requests: ' . mysqli_error($conn));
    http_response_code(500);
    exit(json_encode(['error' => 'Unable to count pending reschedule requests.']));
}
$pending_reschedule_count = (int) mysqli_fetch_assoc($pending_reschedule_query)['total'];

// --- REGISTRATION STATUS DISTRIBUTION ---
$mat_status = mysqli_fetch_assoc(mysqli_query($conn, "SELECT
    COUNT(*) AS total,
    SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'approved' THEN 1 ELSE 0 END) AS approved,
    SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'rejected' THEN 1 ELSE 0 END) AS rejected,
    SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) NOT IN ('approved', 'rejected') THEN 1 ELSE 0 END) AS pending
    FROM maternal_registration")) ?: ['total' => 0, 'approved' => 0, 'rejected' => 0, 'pending' => 0];
$mat_total_reg = (int) $mat_status['total'];
$mat_approved = (int) $mat_status['approved'];
$mat_pending = (int) $mat_status['pending'];
$mat_rejected = (int) $mat_status['rejected'];

$child_status = mysqli_fetch_assoc(mysqli_query($conn, "SELECT
    COUNT(*) AS total,
    SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'approved' THEN 1 ELSE 0 END) AS approved,
    SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) = 'rejected' THEN 1 ELSE 0 END) AS rejected,
    SUM(CASE WHEN LOWER(TRIM(COALESCE(status, ''))) NOT IN ('approved', 'rejected') THEN 1 ELSE 0 END) AS pending
    FROM children")) ?: ['total' => 0, 'approved' => 0, 'rejected' => 0, 'pending' => 0];
$child_total_reg = (int) $child_status['total'];
$child_approved = (int) $child_status['approved'];
$child_pending = (int) $child_status['pending'];
$child_rejected = (int) $child_status['rejected'];

// --- FETCH LISTS HTML BLOCKS (Para maiwasan masira ang tables at schedule items) ---
// 1. Pending Newborns
$pending_newborns_html = '';
$nb_query = mysqli_query($conn, "SELECT * FROM children WHERE status='Pending' ORDER BY created_at DESC");
if (!$nb_query) {
    error_log('Unable to load pending newborn dashboard registrations: ' . mysqli_error($conn));
    http_response_code(500);
    exit(json_encode(['error' => 'Unable to load pending newborn registrations.']));
}
$pending_newborn_count = mysqli_num_rows($nb_query);
if (mysqli_num_rows($nb_query) > 0) {
    while($row = mysqli_fetch_assoc($nb_query)) {
        $json_row = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
        $pending_newborns_html .= '<tr>';
        $pending_newborns_html .= '<td>' . htmlspecialchars($row['child_name']) . '</td>';
        $pending_newborns_html .= '<td>' . htmlspecialchars($row['mother_name']) . '</td>';
        $pending_newborns_html .= '<td>';
        $pending_newborns_html .= '<button type="button" class="btn-approve" onclick=\'openNewbornModal(' . $json_row . ')\'>REVIEW</button> ';
        $pending_newborns_html .= '<a href="process_verification.php?remove_id=' . (int) $row['id'] . '&redirect=' . $dashboard_redirect . '" class="btn-reject">REJECT</a>';
        $pending_newborns_html .= '</td>';
        $pending_newborns_html .= '</tr>';
    }
} else {
    $pending_newborns_html = '<tr><td colspan="3" class="table-empty-cell"><div class="dashboard-empty-state"><i class="fa-regular fa-circle-check" aria-hidden="true"></i><span>No pending child registrations. You\'re all caught up.</span></div></td></tr>';
}

// 2. Pending Maternal
$pending_maternal_html = '';
$pm_query = mysqli_query($conn, "SELECT *, 
    CONCAT(COALESCE(street,''), ' ', COALESCE(barangay,''), ' ', COALESCE(municipality,'')) AS computed_address,
    CONCAT(COALESCE(spouse_fname,''), ' ', COALESCE(spouse_lname,'')) AS computed_spouse 
    FROM maternal_registration WHERE status='Pending' ORDER BY created_at DESC");
if (!$pm_query) {
    error_log('Unable to load pending maternal dashboard registrations: ' . mysqli_error($conn));
    http_response_code(500);
    exit(json_encode(['error' => 'Unable to load pending maternal registrations.']));
}
$pending_maternal_count = mysqli_num_rows($pm_query);
if (mysqli_num_rows($pm_query) > 0) {
    while($row = mysqli_fetch_assoc($pm_query)) {
        $row['display_name'] = trim($row['client_fname'] . " " . $row['client_lname']);
        $json_row = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
        $pending_maternal_html .= '<tr>';
        $pending_maternal_html .= '<td>' . htmlspecialchars($row['display_name']) . '</td>';
        $pending_maternal_html .= '<td>';
        $pending_maternal_html .= '<button type="button" class="btn-approve" onclick=\'openVerifyModal(' . $json_row . ')\'>VERIFY & ENROLL</button> ';
        $pending_maternal_html .= '<a href="process_verification.php?remove_preg_id=' . (int) $row['id'] . '&redirect=' . $dashboard_redirect . '" class="btn-reject">REJECT</a>';
        $pending_maternal_html .= '</td>';
        $pending_maternal_html .= '</tr>';
    }
} else {
    $pending_maternal_html = '<tr><td colspan="2" class="table-empty-cell"><div class="dashboard-empty-state"><i class="fa-regular fa-circle-check" aria-hidden="true"></i><span>No pending maternal registrations. You\'re all caught up.</span></div></td></tr>';
}

// 4. Upcoming Schedules (Maternal & Infant)
// Check tables exists helper
if (!function_exists('check_table_exists')) {
    function check_table_exists($conn, $table_name) {
        $result = mysqli_query($conn, "SHOW TABLES LIKE '$table_name'");
        return $result && mysqli_num_rows($result) > 0;
    }
}

$upcoming_maternal_html = '';
$upcoming_infant_html = '';

if (check_table_exists($conn, 'schedules')) {
    // Maternal Schedules HTML
    $mat_upcoming_q = mysqli_query($conn, "
        SELECT id, schedule_date, schedule_time, service_type, status, patient_name AS full_name 
        FROM schedules 
        WHERE category = 'Maternal'
          AND LOWER(status) != 'completed'
          AND schedule_date >= CURDATE()
        ORDER BY schedule_date ASC, schedule_time ASC LIMIT 5
    ");
    if ($mat_upcoming_q && mysqli_num_rows($mat_upcoming_q) > 0) {
        while ($sched = mysqli_fetch_assoc($mat_upcoming_q)) {
            $patientName = $sched['full_name'] ?? 'N/A';
            $serviceType = $sched['service_type'] ?? 'N/A';
            $schedDate = $sched['schedule_date'] ?? date('Y-m-d');
            $schedId = $sched['id'] ?? '';
            $schedStatus = $sched['status'] ?? 'Pending';
            $statusClass = strtolower(str_replace(' ', '-', $schedStatus));

            $upcoming_maternal_html .= '
            <div class="schedule-item maternal-border">
                <div class="sched-header-row">
                    <span class="sched-date">' . htmlspecialchars($schedDate, ENT_QUOTES, 'UTF-8') . '</span>
                    <span class="status-badge ' . htmlspecialchars($statusClass, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($schedStatus, ENT_QUOTES, 'UTF-8') . '</span>
                </div>
                <div class="sched-patient-name">' . htmlspecialchars($patientName, ENT_QUOTES, 'UTF-8') . '</div>
                <div class="sched-type">Type: ' . htmlspecialchars($serviceType, ENT_QUOTES, 'UTF-8') . '</div>
                
                <form method="POST" action="process_verification.php" class="sched-actions">
                    <input type="hidden" name="schedule_id" value="' . $schedId . '">
                    <input type="hidden" name="redirect_to" value="' . $dashboard_redirect . '">
                    <button type="submit" name="mark_done_maternal" class="btn-mark-done">Mark Done</button>
                    <div class="resched-group">
                        <input type="date" name="new_date" class="date-input" required>
                        <button type="submit" name="reschedule_maternal" class="btn-resched">Resched</button>
                    </div>
                </form>
            </div>';
        }
    } else {
        $upcoming_maternal_html = '<div class="dashboard-empty-state"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i><span>No upcoming maternal appointments.</span></div>';
    }

    // Child Schedules HTML
    $inf_upcoming_q = mysqli_query($conn, "
        SELECT id, patient_name as child_name, schedule_date, schedule_time, service_type as vaccine_type, status
        FROM schedules 
        WHERE category = 'Child'
          AND LOWER(status) != 'completed'
          AND schedule_date >= CURDATE()
        ORDER BY schedule_date ASC, schedule_time ASC LIMIT 5
    ");
    if ($inf_upcoming_q && mysqli_num_rows($inf_upcoming_q) > 0) {
        while ($sched = mysqli_fetch_assoc($inf_upcoming_q)) {
            $infantName = $sched['child_name'] ?? 'N/A';
            $vaccineType = $sched['vaccine_type'] ?? 'N/A';
            $schedDateFull = ($sched['schedule_date'] ?? date('Y-m-d')) . (!empty($sched['schedule_time']) ? ' (' . $sched['schedule_time'] . ')' : '');
            $schedId = $sched['id'] ?? '';
            $schedStatus = $sched['status'] ?? 'Pending';
            $statusClass = strtolower(str_replace(' ', '-', $schedStatus));

            $upcoming_infant_html .= '
            <div class="schedule-item infant-border">
                <div class="sched-header-row">
                    <span class="sched-date">' . htmlspecialchars($schedDateFull, ENT_QUOTES, 'UTF-8') . '</span>
                    <span class="status-badge ' . htmlspecialchars($statusClass, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($schedStatus, ENT_QUOTES, 'UTF-8') . '</span>
                </div>
                <div class="sched-patient-name">' . htmlspecialchars($infantName, ENT_QUOTES, 'UTF-8') . '</div>
                <div class="sched-type">Vaccine: ' . htmlspecialchars($vaccineType, ENT_QUOTES, 'UTF-8') . '</div>
                
                <form method="POST" action="process_verification.php" class="sched-actions">
                    <input type="hidden" name="schedule_id" value="' . $schedId . '">
                    <input type="hidden" name="redirect_to" value="' . $dashboard_redirect . '">
                    <button type="submit" name="mark_done_infant" class="btn-mark-done">Mark Done</button>
                    <div class="resched-group">
                        <input type="date" name="new_date" class="date-input" required>
                        <button type="submit" name="reschedule_infant" class="btn-resched">Resched</button>
                    </div>
                </form>
            </div>';
        }
    } else {
        $upcoming_infant_html = '<div class="dashboard-empty-state"><i class="fa-regular fa-calendar-check" aria-hidden="true"></i><span>No upcoming child immunizations.</span></div>';
    }
}

$schedule_metrics = [
    'maternal' => ['total' => 0, 'completed' => 0],
    'child' => ['total' => 0, 'completed' => 0]
];
if (check_table_exists($conn, 'schedules')) {
    $schedule_metrics_query = mysqli_query($conn, "SELECT category, COUNT(*) AS total,
        SUM(CASE WHEN LOWER(status) = 'completed' THEN 1 ELSE 0 END) AS completed
        FROM schedules
        WHERE category IN ('Maternal', 'Child')
        GROUP BY category");
    if (!$schedule_metrics_query) {
        error_log('Unable to load dashboard schedule metrics: ' . mysqli_error($conn));
        http_response_code(500);
        exit(json_encode(['error' => 'Unable to load dashboard schedule metrics.']));
    }
    while ($schedule_metric = mysqli_fetch_assoc($schedule_metrics_query)) {
        $category = strcasecmp($schedule_metric['category'], 'Maternal') === 0 ? 'maternal' : 'child';
        $schedule_metrics[$category] = [
            'total' => (int) $schedule_metric['total'],
            'completed' => (int) $schedule_metric['completed']
        ];
    }
}

// Return JSON output
echo json_encode([
    'updated_at' => date(DATE_ATOM),
    'total_patients' => $total_patients,
    'total_newborns' => $total_newborns,
    'total_pregnant' => $total_pregnant,
    'total_pending' => $total_pending,
    'pending_reschedule_count' => $pending_reschedule_count,
    'total_workers' => $total_workers,
    
    // Registration status breakdowns
    'mat_approved' => $mat_approved,
    'mat_pending' => $mat_pending,
    'mat_rejected' => $mat_rejected,
    'mat_total_reg' => $mat_total_reg,
    'child_approved' => $child_approved,
    'child_pending' => $child_pending,
    'child_rejected' => $child_rejected,
    'child_total_reg' => $child_total_reg,
    'pending_newborn_count' => $pending_newborn_count,
    'pending_maternal_count' => $pending_maternal_count,
    'schedule_maternal_total' => $schedule_metrics['maternal']['total'],
    'schedule_maternal_completed' => $schedule_metrics['maternal']['completed'],
    'schedule_child_total' => $schedule_metrics['child']['total'],
    'schedule_child_completed' => $schedule_metrics['child']['completed'],

    // Tables / Lists HTML
    'pending_newborns_html' => $pending_newborns_html,
    'pending_maternal_html' => $pending_maternal_html,
    'upcoming_maternal_html' => $upcoming_maternal_html,
    'upcoming_infant_html' => $upcoming_infant_html
]);