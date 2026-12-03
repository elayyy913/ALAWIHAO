<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

function notifyMaternalScheduleUser($conn, $patient_id, $schedule_id, $title, $message, $type) {
    $recipient_stmt = $conn->prepare("SELECT user_id FROM maternal_registration WHERE id = ? LIMIT 1");
    if (!$recipient_stmt) {
        error_log('Unable to prepare maternal schedule notification recipient lookup: ' . $conn->error);
        return false;
    }

    $recipient_stmt->bind_param("i", $patient_id);
    if (!$recipient_stmt->execute()) {
        error_log('Unable to resolve maternal schedule notification recipient: ' . $recipient_stmt->error);
        $recipient_stmt->close();
        return false;
    }

    $recipients = $recipient_stmt->get_result();
    $recipient = $recipients->fetch_assoc();
    if (!$recipient || (int) $recipient['user_id'] < 1) {
        error_log('Maternal schedule notification not sent: patient ID ' . (int) $patient_id . ' is not linked to a user account.');
        $recipient_stmt->close();
        return false;
    }

    $recipient_stmt->close();
    $user_id = (int) $recipient['user_id'];

    $notification_stmt = $conn->prepare("
        INSERT INTO notifications (user_id, target_role, schedule_id, title, message, type, created_at)
        VALUES (?, 'User', ?, ?, ?, ?, NOW())
    ");
    if (!$notification_stmt) {
        error_log('Unable to prepare maternal schedule notification: ' . $conn->error);
        return false;
    }

    $notification_stmt->bind_param("iisss", $user_id, $schedule_id, $title, $message, $type);
    $saved = $notification_stmt->execute();
    if (!$saved) {
        error_log('Unable to create maternal schedule notification: ' . $notification_stmt->error);
    }
    $notification_stmt->close();
    return $saved;
}

function getMaternalSchedulePatientId($conn, $schedule_id) {
    $stmt = $conn->prepare("SELECT patient_id FROM maternal_schedules WHERE id = ? LIMIT 1");
    if (!$stmt) {
        error_log('Unable to prepare maternal schedule patient lookup: ' . $conn->error);
        return 0;
    }

    $stmt->bind_param("i", $schedule_id);
    if (!$stmt->execute()) {
        error_log('Unable to load maternal schedule patient: ' . $stmt->error);
        $stmt->close();
        return 0;
    }

    $schedule = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$schedule) {
        error_log('Unable to find maternal schedule ID ' . (int) $schedule_id . ' for notification.');
        return 0;
    }
    return (int) $schedule['patient_id'];
}

$appointment_types = ['Prenatal Checkup', 'Post-partum', 'Consultation'];

// Get the current filter date from URL or default to today
$view_date = isset($_GET['view_date']) ? $_GET['view_date'] : date('Y-m-d');

// --- 1. HANDLE NEW SCHEDULE (Mano-mano Date) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['add_sched'])) {
    $m_id = (int) $_POST['maternal_id'];
    $type = trim($_POST['appointment_type'] ?? '');
    $date = $_POST['appointment_date'];
    $time = $_POST['appointment_time'];

    if (!in_array($type, $appointment_types, true)) {
        error_log('Unable to create maternal schedule: invalid appointment type.');
        header("Location: admin_sched_maternal.php?view_date=$date");
        exit();
    }

    $patient_stmt = $conn->prepare("
        SELECT id, CONCAT_WS(' ', NULLIF(TRIM(client_fname), ''), NULLIF(TRIM(client_mi), ''), NULLIF(TRIM(client_lname), '')) AS full_name
        FROM maternal_registration
        WHERE id = ?
        LIMIT 1
    ");
    if (!$patient_stmt) {
        error_log('Unable to prepare maternal patient lookup: ' . $conn->error);
        header("Location: admin_sched_maternal.php?view_date=$date");
        exit();
    }
    $patient_stmt->bind_param("i", $m_id);
    if (!$patient_stmt->execute()) {
        error_log('Unable to load maternal patient: ' . $patient_stmt->error);
        $patient_stmt->close();
        header("Location: admin_sched_maternal.php?view_date=$date");
        exit();
    }
    $patient = $patient_stmt->get_result()->fetch_assoc();
    $patient_stmt->close();

    if (!$patient) {
        error_log('Unable to create maternal schedule: patient ID ' . $m_id . ' was not found.');
        header("Location: admin_sched_maternal.php?view_date=$date");
        exit();
    }

    $sql = "INSERT INTO maternal_schedules (patient_id, patient_name, schedule_date, schedule_time, purpose, status)
            VALUES (?, ?, ?, ?, ?, 'Pending')";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("issss", $m_id, $patient['full_name'], $date, $time, $type);
    if ($stmt->execute()) {
        $maternal_schedule_id = (int) $conn->insert_id;
        $date_label = date('F j, Y', strtotime($date));
        $time_label = date('g:i A', strtotime($time));
        notifyMaternalScheduleUser(
            $conn,
            $m_id,
            $maternal_schedule_id,
            'New Maternal Appointment',
            "You have a new maternal appointment ({$type}) scheduled for {$date_label} at {$time_label}.",
            'maternal_schedule'
        );
    } else {
        error_log('Unable to create maternal schedule: ' . $stmt->error);
    }
    header("Location: admin_sched_maternal.php?view_date=$date");
    exit();
}

// --- 2. HANDLE EDIT (Update Type, Date, Time only - Name is Read-only) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['edit_sched'])) {
    $s_id = (int) $_POST['sched_id'];
    $type = trim($_POST['appointment_type'] ?? '');
    $date = $_POST['appointment_date'];
    $time = $_POST['appointment_time'];

    if (!in_array($type, $appointment_types, true)) {
        error_log('Unable to update maternal schedule: invalid appointment type.');
        header("Location: admin_sched_maternal.php?view_date=$view_date");
        exit();
    }

    $patient_id = getMaternalSchedulePatientId($conn, $s_id);

    $sql = "UPDATE maternal_schedules SET purpose = ?, schedule_date = ?, schedule_time = ? WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("sssi", $type, $date, $time, $s_id);
    if (!$stmt->execute()) {
        error_log('Unable to update maternal schedule: ' . $stmt->error);
    } elseif ($patient_id > 0) {
        $date_label = date('F j, Y', strtotime($date));
        $time_label = date('g:i A', strtotime($time));
        notifyMaternalScheduleUser(
            $conn,
            $patient_id,
            (int) $s_id,
            'Maternal Appointment Updated',
            "Your maternal appointment has been updated to {$type} on {$date_label} at {$time_label}.",
            'maternal_schedule'
        );
    }
    header("Location: admin_sched_maternal.php?view_date=$view_date");
    exit();
}

// --- 3. HANDLE RESCHEDULE STATUS (Action from the Resched Button) ---
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['resched_action'])) {
    $s_id = (int) $_POST['sched_id'];
    $new_date = $_POST['new_date'];
    $new_time = $_POST['new_time'];

    $patient_id = getMaternalSchedulePatientId($conn, $s_id);

    $sql = "UPDATE maternal_schedules SET schedule_date = ?, schedule_time = ?, status = 'Rescheduled' WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ssi", $new_date, $new_time, $s_id);
    if (!$stmt->execute()) {
        error_log('Unable to reschedule maternal appointment: ' . $stmt->error);
    } elseif ($patient_id > 0) {
        $date_label = date('F j, Y', strtotime($new_date));
        $time_label = date('g:i A', strtotime($new_time));
        notifyMaternalScheduleUser(
            $conn,
            $patient_id,
            (int) $s_id,
            'Maternal Appointment Rescheduled',
            "Your maternal appointment has been rescheduled to {$date_label} at {$time_label}.",
            'maternal_schedule'
        );
    }
    header("Location: admin_sched_maternal.php?view_date=$new_date");
    exit();
}

// --- 4. HANDLE REMOVE (Delete) ---
if (isset($_GET['delete_id'])) {
    $id = (int)$_GET['delete_id'];
    $conn->query("DELETE FROM maternal_schedules WHERE id=$id");
    header("Location: admin_sched_maternal.php?view_date=$view_date");
    exit();
}

// --- 5. HANDLE DONE (Complete) ---
if (isset($_GET['done_id'])) {
    $id = (int)$_GET['done_id'];
    $conn->query("UPDATE maternal_schedules SET status='Completed' WHERE id=$id");
    header("Location: admin_sched_maternal.php?view_date=$view_date");
    exit();
}

// --- 6. FETCH DATA FOR LISTS ---
$mothers = $conn->query("
    SELECT id, CONCAT_WS(' ', NULLIF(TRIM(client_fname), ''), NULLIF(TRIM(client_mi), ''), NULLIF(TRIM(client_lname), '')) AS full_name
    FROM maternal_registration
    ORDER BY client_lname ASC, client_fname ASC
");

// Pending List (Left Side)
$pending_res = $conn->query("SELECT s.*, s.patient_name AS full_name FROM maternal_schedules s
    WHERE s.schedule_date = '$view_date' AND s.status = 'Pending'
    ORDER BY s.schedule_time ASC");

// Rescheduled (Sidebar)
$resched_res = $conn->query("SELECT s.*, s.patient_name AS full_name FROM maternal_schedules s
    WHERE s.schedule_date = '$view_date' AND s.status = 'Rescheduled'
    ORDER BY s.schedule_time ASC");

// Completed (Sidebar)
$completed_res = $conn->query("SELECT s.*, s.patient_name AS full_name FROM maternal_schedules s
    WHERE s.schedule_date = '$view_date' AND s.status = 'Completed'
    ORDER BY s.schedule_time ASC");
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Maternal Operations | Alawihao Health</title>
    <style>
        :root { --sage: #718355; --bg: #f5f5dc; --tan: #d4a373; --white: #ffffff; --dark: #4a5d3f; }
        body { background-color: var(--bg); font-family: 'Times New Roman', serif; margin: 0; }
        #main { margin-left: 260px; padding: 40px; }
        
        .dashboard-container { display: grid; grid-template-columns: 1fr 360px; gap: 30px; align-items: start; }

        .todo-section { background: rgba(255,255,255,0.6); padding: 30px; border-radius: 20px; box-shadow: 0 4px 10px rgba(0,0,0,0.02); }
        .patient-item { display: flex; justify-content: space-between; align-items: center; padding: 15px; background: white; border-radius: 12px; margin-bottom: 12px; }

        .activity-pad { background: var(--dark); color: white; padding: 25px; border-radius: 20px; position: sticky; top: 40px; }
        .pad-box { background: rgba(255,255,255,0.08); border: 1px dashed rgba(255,255,255,0.3); padding: 15px; border-radius: 12px; margin-bottom: 20px; }
        .pad-box h4 { margin: 0 0 10px 0; font-size: 0.8rem; color: rgba(255,255,255,0.6); text-transform: uppercase; }

        .mini-entry { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid rgba(255,255,255,0.1); font-size: 0.9rem; }
        .action-links { display: flex; gap: 10px; }
        .btn-edit-small { color: #d1ffbd; cursor: pointer; text-decoration: none; font-size: 0.75rem; }
        .btn-del-small { color: #ffbaba; cursor: pointer; text-decoration: none; font-size: 0.75rem; }

        .btn-add { background: var(--sage); color: white; padding: 10px 20px; border-radius: 8px; border: none; font-weight: bold; cursor: pointer; }
        .btn-done { background: var(--sage); color: white; padding: 6px 12px; border-radius: 5px; text-decoration: none; font-size: 0.8rem; font-weight: bold; }
        .btn-resched { background: var(--tan); color: white; padding: 6px 12px; border: none; border-radius: 5px; font-size: 0.8rem; cursor: pointer; margin-left: 5px; font-weight: bold; }

        .modal { display: none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.4); }
        .modal-content { background: white; margin: 8% auto; padding: 35px; width: 420px; border-radius: 20px; color: #333; }
        input, select { width: 100%; height: 45px; margin: 10px 0; border: 1px solid #ddd; border-radius: 10px; padding: 0 10px; box-sizing: border-box; }
        .btn-save { width: 100%; background: var(--sage); color: white; border: none; height: 50px; border-radius: 10px; font-weight: bold; cursor: pointer; margin-top: 15px; }
    </style>
</head>
<body>

<?php 
    // SIDEBAR LOGIC
    if (isset($_SESSION['role']) && $_SESSION['role'] == 'Super Admin') {
        include 'super_admin_sidebar.php';
    } else {
        include 'admin_sidebar.php';
    }
?>

<div id="main">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 35px;">
        <h1 style="color: var(--dark); margin: 0;">Maternal Operations</h1>
        <div style="background: white; padding: 8px 15px; border-radius: 10px;">
            <label style="font-size: 0.9rem; color: #777;">Date Filter:</label>
            <input type="date" value="<?= $view_date ?>" onchange="location.href='admin_sched_maternal.php?view_date='+this.value">
        </div>
    </div>

    <div class="dashboard-container">
        <div class="todo-section">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px;">
                <h3 style="margin:0; color: #444;">📅 Today's Waiting List</h3>
                <button class="btn-add" onclick="openModal('schedModal')">+ New Entry</button>
            </div>
            
            <?php if($pending_res->num_rows > 0): ?>
                <?php while($row = $pending_res->fetch_assoc()): ?>
                    <div class="patient-item">
                        <div>
                            <strong><?= htmlspecialchars($row['full_name']) ?></strong><br>
                            <small style="color:#666;"><?= htmlspecialchars($row['purpose']) ?> | <?= date('h:i A', strtotime($row['schedule_time'])) ?></small>
                        </div>
                        <div>
                            <a href="admin_sched_maternal.php?done_id=<?= $row['id'] ?>&view_date=<?= $view_date ?>" class="btn-done">Done</a>
                            <button class="btn-resched" onclick="openReschedModal('<?= $row['id'] ?>', '<?= addslashes($row['full_name']) ?>')">Resched</button>
                        </div>
                    </div>
                <?php endwhile; ?>
            <?php else: ?>
                <p style="text-align:center; color:#aaa; margin-top: 50px;">No pending patients.</p>
            <?php endif; ?>
        </div>

        <div class="activity-pad">
            <h3>Activity Pad</h3>
            <div class="pad-box">
                <h4>🔄 RESCHEDULED</h4>
                <?php while($row = $resched_res->fetch_assoc()): ?>
                    <div class="mini-entry">
                        <span><?= htmlspecialchars($row['full_name']) ?></span>
                        <div class="action-links">
                            <span class="btn-edit-small" onclick="openEditModal('<?= $row['id'] ?>', '<?= addslashes($row['full_name']) ?>', '<?= addslashes($row['purpose']) ?>', '<?= $row['schedule_date'] ?>', '<?= $row['schedule_time'] ?>')">Edit</span>
                            <a href="admin_sched_maternal.php?delete_id=<?= $row['id'] ?>&view_date=<?= $view_date ?>" class="btn-del-small" data-confirm-title="Remove appointment?" data-confirm="Are you sure you want to remove this appointment?" data-confirm-label="Remove">Remove</a>
                        </div>
                    </div>
                <?php endwhile; ?>
            </div>

            <div class="pad-box">
                <h4>✅ COMPLETED</h4>
                <?php while($row = $completed_res->fetch_assoc()): ?>
                    <div class="mini-entry">
                        <span><?= htmlspecialchars($row['full_name']) ?></span>
                        <div class="action-links">
                            <span class="btn-edit-small" onclick="openEditModal('<?= $row['id'] ?>', '<?= addslashes($row['full_name']) ?>', '<?= addslashes($row['purpose']) ?>', '<?= $row['schedule_date'] ?>', '<?= $row['schedule_time'] ?>')">Edit</span>
                            <a href="admin_sched_maternal.php?delete_id=<?= $row['id'] ?>&view_date=<?= $view_date ?>" class="btn-del-small" data-confirm-title="Remove appointment?" data-confirm="Are you sure you want to remove this appointment?" data-confirm-label="Remove">Remove</a>
                        </div>
                    </div>
                <?php endwhile; ?>
            </div>
        </div>
    </div>
</div>

<div id="schedModal" class="modal">
    <div class="modal-content">
        <h3>New Entry</h3>
        <form method="POST">
            <input type="hidden" name="add_sched" value="1">
            <label>Patient</label>
            <select name="maternal_id" required>
                <option value="">Select Patient</option>
                <?php $mothers->data_seek(0); while($m = $mothers->fetch_assoc()): ?>
                    <option value="<?= $m['id'] ?>"><?= htmlspecialchars($m['full_name']) ?></option>
                <?php endwhile; ?>
            </select>
            <label>Appointment Type</label>
            <select name="appointment_type" required>
                <?php foreach ($appointment_types as $appointment_type): ?>
                    <option value="<?= htmlspecialchars($appointment_type) ?>"><?= htmlspecialchars($appointment_type) ?></option>
                <?php endforeach; ?>
            </select>
            <label>Date</label><input type="date" name="appointment_date" required>
            <label>Time</label><input type="time" name="appointment_time" required>
            <button type="submit" class="btn-save">Save Schedule</button>
        </form>
    </div>
</div>

<div id="reschedModal" class="modal">
    <div class="modal-content" style="border-top: 8px solid var(--tan);">
        <h3>Reschedule Patient</h3>
        <p id="resName" style="font-weight:bold;"></p>
        <form method="POST">
            <input type="hidden" name="resched_action" value="1">
            <input type="hidden" name="sched_id" id="resId">
            <label>New Date</label><input type="date" name="new_date" required>
            <label>New Time</label><input type="time" name="new_time" required>
            <button type="submit" class="btn-save" style="background:var(--tan);">Confirm Reschedule</button>
        </form>
    </div>
</div>

<div id="editModal" class="modal">
    <div class="modal-content" style="border-top: 8px solid #666;">
        <h3>Edit Details</h3>
        <p id="editNameDisplay" style="font-weight:bold;"></p>
        <form method="POST">
            <input type="hidden" name="edit_sched" value="1">
            <input type="hidden" name="sched_id" id="editId">
            <label>Type</label>
            <select name="appointment_type" id="editType">
                <?php foreach ($appointment_types as $appointment_type): ?>
                    <option value="<?= htmlspecialchars($appointment_type) ?>"><?= htmlspecialchars($appointment_type) ?></option>
                <?php endforeach; ?>
            </select>
            <label>Date</label><input type="date" name="appointment_date" id="editDate" required>
            <label>Time</label><input type="time" name="appointment_time" id="editTime" required>
            <button type="submit" class="btn-save" style="background:#666;">Update Record</button>
        </form>
    </div>
</div>

<script>
    function openModal(id) { document.getElementById(id).style.display = "block"; }
    function closeModal(id) { document.getElementById(id).style.display = "none"; }
    
    function openReschedModal(id, name) {
        document.getElementById('resId').value = id;
        document.getElementById('resName').innerText = "Rescheduling: " + name;
        openModal('reschedModal');
    }

    function openEditModal(id, name, type, date, time) {
        document.getElementById('editId').value = id;
        document.getElementById('editNameDisplay').innerText = "Editing: " + name;
        document.getElementById('editType').value = type;
        document.getElementById('editDate').value = date;
        document.getElementById('editTime').value = time;
        openModal('editModal');
    }

    window.onclick = function(e) { if(e.target.className == 'modal') closeModal(e.target.id); }
</script>
</body>
</html>