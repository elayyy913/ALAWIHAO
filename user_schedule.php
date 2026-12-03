<?php
session_start();
include 'db_connect.php';

// Check kung naka-login ang user
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$message = "";

if (!ensureRescheduleAllowedDateColumn($conn)) {
    die("Unable to prepare allowed reschedule dates: " . mysqli_error($conn));
}
if (!ensureScheduleRescheduleAllowedDatesTable($conn)) {
    die("Unable to prepare allowed reschedule dates: " . mysqli_error($conn));
}
if (!ensureScheduleRescheduleAllowedTimesTable($conn)) {
    die("Unable to prepare allowed reschedule times: " . mysqli_error($conn));
}

// Handle cancellation of the signed-in user's pending reschedule request.
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST['cancel_reschedule'])) {
    if (!ensureRescheduleRequestsTable($conn)) {
        die("Unable to prepare reschedule requests: " . mysqli_error($conn));
    }

    $request_id = filter_var($_POST['reschedule_request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $cancellation_reason = trim((string) ($_POST['cancellation_reason'] ?? ''));
    if (!$request_id || $cancellation_reason === '') {
        $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Maglagay ng dahilan bago kanselahin ang reschedule request.</div>";
    } elseif (!$conn->begin_transaction()) {
        $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi masimulan ang pagkansela: " . htmlspecialchars($conn->error, ENT_QUOTES, 'UTF-8') . "</div>";
    } else {
        $request_stmt = $conn->prepare("SELECT r.schedule_id
            FROM schedule_reschedule_requests r
            JOIN schedules s ON s.id = r.schedule_id
            WHERE r.id = ? AND r.requester_id = ? AND LOWER(r.status) = 'pending'
              AND (
                  (s.category = 'Maternal' AND EXISTS (
                      SELECT 1 FROM maternal_registration m
                      WHERE m.user_id = ?
                        AND LOWER(TRIM(CONCAT(m.client_fname, ' ', m.client_lname))) = LOWER(TRIM(s.patient_name))
                  ))
                  OR (s.category = 'Child' AND EXISTS (
                      SELECT 1 FROM children c
                      WHERE c.user_id = ?
                        AND LOWER(TRIM(c.child_name)) = LOWER(TRIM(s.patient_name))
                  ))
              )
            FOR UPDATE");
        if (!$request_stmt) {
            $request_error = $conn->error;
            $conn->rollback();
            $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi ma-load ang request: " . htmlspecialchars($request_error, ENT_QUOTES, 'UTF-8') . "</div>";
        } else {
            $request_stmt->bind_param("iiii", $request_id, $user_id, $user_id, $user_id);
            if (!$request_stmt->execute()) {
                $request_error = $request_stmt->error;
                $request_stmt->close();
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi ma-verify ang request: " . htmlspecialchars($request_error, ENT_QUOTES, 'UTF-8') . "</div>";
            } else {
                $request = $request_stmt->get_result()->fetch_assoc();
                $request_stmt->close();
                if (!$request) {
                    $conn->rollback();
                    $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi na maaaring kanselahin ang request na ito. Maaaring naproseso na ito.</div>";
                } else {
                    $cancel_stmt = $conn->prepare("UPDATE schedule_reschedule_requests
                        SET status = 'Cancelled', cancellation_reason = ?
                        WHERE id = ? AND requester_id = ? AND LOWER(status) = 'pending'");
                    if (!$cancel_stmt) {
                        $cancel_error = $conn->error;
                        $conn->rollback();
                        $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi maihanda ang pagkansela: " . htmlspecialchars($cancel_error, ENT_QUOTES, 'UTF-8') . "</div>";
                    } else {
                        $cancel_stmt->bind_param("sii", $cancellation_reason, $request_id, $user_id);
                        $cancelled = $cancel_stmt->execute() && $cancel_stmt->affected_rows === 1;
                        $cancel_error = $cancel_stmt->error;
                        $cancel_stmt->close();

                        if (!$cancelled) {
                            $conn->rollback();
                            $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi nakansela ang request: " . htmlspecialchars($cancel_error ?: 'Maaaring naproseso na ito.', ENT_QUOTES, 'UTF-8') . "</div>";
                        } else {
                            $schedule_id = (int) $request['schedule_id'];
                            $logCancellation = function () use ($conn, $user_id, $request_id, $schedule_id) {
                                $requester_name = trim($_SESSION['name'] ?? $_SESSION['username'] ?? 'User');
                                if (!logActivity(
                                    $conn,
                                    $requester_name,
                                    'User',
                                    "Cancelled reschedule request ID {$request_id} for schedule ID {$schedule_id}.",
                                    $user_id
                                )) {
                                    error_log("Unable to log cancellation of reschedule request ID {$request_id}.");
                                }
                            };
                            $remaining_stmt = $conn->prepare("SELECT COUNT(*) AS pending_count
                                FROM schedule_reschedule_requests
                                WHERE schedule_id = ? AND LOWER(status) = 'pending'");
                            if (!$remaining_stmt) {
                                $remaining_error = $conn->error;
                                $conn->rollback();
                                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi makumpirma ang natitirang requests: " . htmlspecialchars($remaining_error, ENT_QUOTES, 'UTF-8') . "</div>";
                            } else {
                                $remaining_stmt->bind_param("i", $schedule_id);
                                if (!$remaining_stmt->execute()) {
                                    $remaining_error = $remaining_stmt->error;
                                    $remaining_stmt->close();
                                    $conn->rollback();
                                    $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi makumpirma ang natitirang requests: " . htmlspecialchars($remaining_error, ENT_QUOTES, 'UTF-8') . "</div>";
                                } else {
                                    $pending_count = (int) $remaining_stmt->get_result()->fetch_assoc()['pending_count'];
                                    $remaining_stmt->close();
                                    if ($pending_count === 0) {
                                        $status_stmt = $conn->prepare("UPDATE schedules SET status = 'Pending'
                                            WHERE id = ? AND status = 'Reschedule Requested'");
                                        if (!$status_stmt) {
                                            $status_error = $conn->error;
                                            $conn->rollback();
                                            $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi ma-update ang appointment: " . htmlspecialchars($status_error, ENT_QUOTES, 'UTF-8') . "</div>";
                                        } else {
                                            $status_stmt->bind_param("i", $schedule_id);
                                            if (!$status_stmt->execute()) {
                                                $status_error = $status_stmt->error;
                                                $status_stmt->close();
                                                $conn->rollback();
                                                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi ma-update ang appointment: " . htmlspecialchars($status_error, ENT_QUOTES, 'UTF-8') . "</div>";
                                            } else {
                                                $status_stmt->close();
                                                if ($conn->commit()) {
                                                    $logCancellation();
                                                    $message = "<div class='alert success'><i class='fa fa-circle-check'></i> Nakansela na ang iyong reschedule request.</div>";
                                                } else {
                                                    $commit_error = $conn->error;
                                                    $conn->rollback();
                                                    $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi makumpleto ang pagkansela: " . htmlspecialchars($commit_error, ENT_QUOTES, 'UTF-8') . "</div>";
                                                }
                                            }
                                        }
                                    } elseif ($conn->commit()) {
                                        $logCancellation();
                                        $message = "<div class='alert success'><i class='fa fa-circle-check'></i> Nakansela na ang iyong reschedule request.</div>";
                                    } else {
                                        $commit_error = $conn->error;
                                        $conn->rollback();
                                        $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi makumpleto ang pagkansela: " . htmlspecialchars($commit_error, ENT_QUOTES, 'UTF-8') . "</div>";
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
    if (!ensureRescheduleRequestsTable($conn)) {
        die("Unable to prepare reschedule requests: " . mysqli_error($conn));
    }

    $schedule_id = intval($_POST['schedule_id']);
    $new_date = trim($_POST['new_date'] ?? '');
    $new_time = trim($_POST['new_time'] ?? '');
    $reason = trim($_POST['reason'] ?? '');
    $requester_marker = '[Requester ID: ' . (int) $user_id . ']';
    $parsedNewDate = DateTime::createFromFormat('!Y-m-d', $new_date);
    $newDateErrors = DateTime::getLastErrors();
    $validNewDate = $parsedNewDate && $parsedNewDate->format('Y-m-d') === $new_date
        && $new_date >= date('Y-m-d')
        && ($newDateErrors === false
            || ($newDateErrors['warning_count'] === 0 && $newDateErrors['error_count'] === 0));
    $parsedNewTime = $new_time === '' ? null : DateTime::createFromFormat('!H:i', $new_time);
    $newTimeErrors = $new_time === '' ? false : DateTime::getLastErrors();
    $validNewTime = $new_time === ''
        || ($parsedNewTime && $parsedNewTime->format('H:i') === $new_time
            && ($newTimeErrors === false
                || ($newTimeErrors['warning_count'] === 0 && $newTimeErrors['error_count'] === 0)));

    $conn->begin_transaction();
    $schedule_stmt = $conn->prepare("SELECT s.status, s.schedule_date, s.schedule_time, s.reschedule_allowed_date,
            EXISTS (
                SELECT 1
                FROM schedule_reschedule_requests previous_request
                WHERE previous_request.schedule_id = s.id
                  AND previous_request.requested_date = ?
                  AND TIME_FORMAT(previous_request.requested_time, '%H:%i')
                      = COALESCE(NULLIF(?, ''), TIME_FORMAT(s.schedule_time, '%H:%i'))
            ) AS has_duplicate_reschedule,
            EXISTS (
                SELECT 1 FROM schedule_reschedule_allowed_dates allowed_date
                WHERE allowed_date.schedule_id = s.id
            ) AS has_exact_allowed_dates,
            EXISTS (
                SELECT 1 FROM schedule_reschedule_allowed_dates allowed_date
                WHERE allowed_date.schedule_id = s.id AND allowed_date.allowed_date = ?
            ) AS is_exact_allowed_date,
            EXISTS (
                SELECT 1 FROM schedule_reschedule_allowed_times allowed_time
                WHERE allowed_time.schedule_id = s.id AND allowed_time.allowed_date = ?
            ) AS has_exact_allowed_times,
            EXISTS (
                SELECT 1 FROM schedule_reschedule_allowed_times allowed_time
                WHERE allowed_time.schedule_id = s.id
                  AND allowed_time.allowed_date = ?
                  AND TIME_FORMAT(allowed_time.allowed_time, '%H:%i')
                      = ?
            ) AS is_exact_allowed_time,
            EXISTS (
                SELECT 1
                FROM schedule_reschedule_requests pending_request
                WHERE pending_request.schedule_id = s.id
                  AND LOWER(pending_request.status) = 'pending'
                  AND NOT (
                      pending_request.requested_date = s.schedule_date
                      AND pending_request.requested_time = s.schedule_time
                      AND EXISTS (
                          SELECT 1
                          FROM schedule_reschedule_requests approved_request
                          WHERE approved_request.schedule_id = s.id
                            AND LOWER(approved_request.status) = 'approved'
                            AND approved_request.requested_date = s.schedule_date
                            AND approved_request.requested_time = s.schedule_time
                      )
                  )
            ) AS has_pending_reschedule
        FROM schedules s
        WHERE s.id = ?
          AND (
              (s.category = 'Maternal' AND EXISTS (
                  SELECT 1 FROM maternal_registration m
                  WHERE m.user_id = ?
                    AND LOWER(TRIM(CONCAT(m.client_fname, ' ', m.client_lname))) = LOWER(TRIM(s.patient_name))
              ))
              OR (s.category = 'Child' AND EXISTS (
                  SELECT 1 FROM children c
                  WHERE c.user_id = ?
                    AND LOWER(TRIM(c.child_name)) = LOWER(TRIM(s.patient_name))
              ))
          )
        FOR UPDATE");
    if (!$schedule_stmt) {
        $conn->rollback();
        $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Nabigo ang pag-request: " . htmlspecialchars($conn->error) . "</div>";
    } else {
        $schedule_stmt->bind_param(
            "ssssssiii",
            $new_date,
            $new_time,
            $new_date,
            $new_date,
            $new_date,
            $new_time,
            $schedule_id,
            $user_id,
            $user_id
        );
        if (!$schedule_stmt->execute()) {
            $schedule_error = $schedule_stmt->error;
            $schedule_stmt->close();
            $conn->rollback();
            $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Nabigo ang pag-request: " . htmlspecialchars($schedule_error) . "</div>";
        } else {
            $schedule = $schedule_stmt->get_result()->fetch_assoc();
            $schedule_stmt->close();
            if ($schedule && $new_time === '') {
                $new_time = substr((string) $schedule['schedule_time'], 0, 5);
            }
            if (!$schedule) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Hindi mahanap ang appointment sa iyong account.</div>";
            } elseif (!$validNewDate || !$validNewTime) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Pumili ng valid na petsa at oras sa hinaharap.</div>";
            } elseif ((int) $schedule['has_pending_reschedule'] === 1) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> May nakabinbin ka pang reschedule request para sa appointment na ito.</div>";
            } elseif ((int) $schedule['has_exact_allowed_dates'] === 1
                && (int) $schedule['is_exact_allowed_date'] !== 1) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Pumili ng isa sa mga petsang pinayagan ng health center.</div>";
            } elseif ((int) $schedule['has_exact_allowed_times'] === 1
                && (int) $schedule['is_exact_allowed_time'] !== 1) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Pumili ng oras na itinakda ng health center para sa napiling petsa.</div>";
            } elseif ((int) $schedule['has_exact_allowed_dates'] !== 1
                && !empty($schedule['reschedule_allowed_date'])
                && $new_date < $schedule['reschedule_allowed_date']) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Maaari kang mag-reschedule simula "
                    . date('F j, Y', strtotime($schedule['reschedule_allowed_date'])) . ".</div>";
            } elseif ($new_date === $schedule['schedule_date']
                && $new_time === substr((string) $schedule['schedule_time'], 0, 5)) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Pareho ang napiling petsa at oras sa kasalukuyang appointment. Pumili ng bagong iskedyul.</div>";
            } elseif ((int) $schedule['has_duplicate_reschedule'] === 1) {
                $conn->rollback();
                $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Na-request mo na dati ang parehong petsa at oras para sa appointment na ito. Pumili ng ibang iskedyul.</div>";
            } else {
                $update_query = "UPDATE schedules
                    SET status = 'Reschedule Requested',
                        notes = CONCAT(COALESCE(notes, ''), ' | ', ?, ' Request: ', ?, ' ', ?, ' | Reason: ', ?)
                    WHERE id = ?";
                $stmt = $conn->prepare($update_query);
                if (!$stmt) {
                    $conn->rollback();
                    $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Nabigo ang pag-request: " . htmlspecialchars($conn->error) . "</div>";
                } else {
                    $stmt->bind_param("ssssi", $requester_marker, $new_date, $new_time, $reason, $schedule_id);
                    $update_succeeded = $stmt->execute();
                    $update_error = $stmt->error;
                    $stmt->close();

                    if ($update_succeeded) {
                        $insert_request = $conn->prepare("INSERT INTO schedule_reschedule_requests
                            (schedule_id, requester_id, requested_date, requested_time, reason)
                            VALUES (?, ?, ?, ?, ?)");
                        if (!$insert_request) {
                            $conn->rollback();
                            die("Unable to save reschedule request: " . $conn->error);
                        }
                        $insert_request->bind_param("iisss", $schedule_id, $user_id, $new_date, $new_time, $reason);
                        if (!$insert_request->execute()) {
                            $insert_error = $insert_request->error;
                            $insert_request->close();
                            $conn->rollback();
                            die("Unable to save reschedule request: " . $insert_error);
                        }
                        $insert_request->close();
                        $conn->commit();
                        $requester_name = trim($_SESSION['name'] ?? $_SESSION['username'] ?? 'User');
                        logActivity(
                            $conn,
                            $requester_name . ' (ID: ' . (int) $user_id . ')',
                            'User',
                            "Requested a reschedule for schedule ID {$schedule_id} to {$new_date} at {$new_time}. Reason: {$reason}"
                        );

                        $schedule_info = $conn->prepare("SELECT patient_name, service_type FROM schedules WHERE id = ? LIMIT 1");
                        $schedule_info->bind_param("i", $schedule_id);
                        $schedule_info->execute();
                        $schedule = $schedule_info->get_result()->fetch_assoc();
                        $schedule_info->close();

                        if ($schedule) {
                            $title = "New Reschedule Request";
                            $notification_message = "{$schedule['patient_name']} requested to reschedule {$schedule['service_type']} to "
                                . date('F j, Y', strtotime($new_date)) . " at " . date('g:i A', strtotime($new_time)) . ".";
                            $notification = $conn->prepare("INSERT INTO notifications
                                (user_id, target_role, schedule_id, title, message, type, created_at)
                                VALUES (0, ?, ?, ?, ?, 'reschedule_request', NOW())");
                            if (!$notification) {
                                error_log('Unable to prepare reschedule notifications: ' . $conn->error);
                            } else {
                                foreach (['Admin', 'Super Admin'] as $target_role) {
                                    $notification->bind_param(
                                        "siss",
                                        $target_role,
                                        $schedule_id,
                                        $title,
                                        $notification_message
                                    );
                                    if (!$notification->execute()) {
                                        error_log('Unable to notify ' . $target_role . ' about reschedule request: ' . $notification->error);
                                    }
                                }
                                $notification->close();
                            }
                        }

                        $message = "<div class='alert success'><i class='fa fa-check-circle'></i> Naipasa na ang pagbabago para sa approval ng Admin o Super Admin. Mananatili ang kasalukuyang iskedyul hanggang maaprubahan ito.</div>";
                    } else {
                        $conn->rollback();
                        $message = "<div class='alert error'><i class='fa fa-triangle-exclamation'></i> Nabigo ang pag-request: " . htmlspecialchars($update_error) . "</div>";
                    }
                }
            }
        }
    }
}

$schedule_notices = [];
$notice_stmt = $conn->prepare("SELECT title, message, created_at
    FROM notifications
    WHERE user_id = ? AND target_role = 'User' AND type = 'updated_schedule'
      AND (title LIKE '%Reschedule%' OR title = 'Schedule Updated')
      AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    ORDER BY created_at DESC
    LIMIT 5");
if ($notice_stmt) {
    $notice_stmt->bind_param("i", $user_id);
    if ($notice_stmt->execute()) {
        $schedule_notices = $notice_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    } else {
        error_log('Unable to load schedule notifications: ' . $notice_stmt->error);
    }
    $notice_stmt->close();
} else {
    error_log('Unable to prepare schedule notifications: ' . $conn->error);
}

$today = date('Y-m-d');
$upcoming_schedules = [];
$history_schedules = [];
$reschedule_history = [];

{
    $request_table_result = mysqli_query($conn, "SHOW TABLES LIKE 'schedule_reschedule_requests'");
    $has_reschedule_requests = $request_table_result && mysqli_num_rows($request_table_result) > 0;
    $latest_request_join = $has_reschedule_requests
        ? " LEFT JOIN (
                SELECT schedule_id, MAX(id) AS latest_id,
                        MAX(CASE WHEN LOWER(status) = 'pending' THEN 1 ELSE 0 END) AS has_pending_reschedule,
                        MAX(CASE WHEN LOWER(status) = 'pending' THEN id ELSE NULL END) AS latest_pending_id
                    FROM schedule_reschedule_requests
                    GROUP BY schedule_id
                ) request_summary ON request_summary.schedule_id = s.id
                LEFT JOIN schedule_reschedule_requests latest_request
                    ON latest_request.id = request_summary.latest_id
                LEFT JOIN schedule_reschedule_requests latest_pending_request
                    ON latest_pending_request.id = request_summary.latest_pending_id"
        : "";
        $latest_request_select = $has_reschedule_requests
            ? ", latest_request.status AS latest_reschedule_status,
                COALESCE(request_summary.has_pending_reschedule, 0) AS has_pending_reschedule,
                latest_pending_request.id AS latest_pending_reschedule_id,
                latest_pending_request.requested_date AS latest_pending_reschedule_date,
                latest_pending_request.requested_time AS latest_pending_reschedule_time,
                EXISTS (
                    SELECT 1
                    FROM schedule_reschedule_requests approved_request
                    WHERE approved_request.schedule_id = s.id
                      AND LOWER(approved_request.status) = 'approved'
                      AND approved_request.requested_date = s.schedule_date
                      AND approved_request.requested_time = s.schedule_time
                ) AS has_approved_current_reschedule"
            : ", NULL AS latest_reschedule_status, 0 AS has_pending_reschedule,
                NULL AS latest_pending_reschedule_id,
                NULL AS latest_pending_reschedule_date, NULL AS latest_pending_reschedule_time,
                0 AS has_approved_current_reschedule";
    $exact_reschedule_dates_select = ",
        (SELECT GROUP_CONCAT(DATE_FORMAT(allowed_date, '%Y-%m-%d') ORDER BY allowed_date SEPARATOR ',')
            FROM schedule_reschedule_allowed_dates
            WHERE schedule_id = s.id) AS exact_reschedule_allowed_dates,
        (SELECT GROUP_CONCAT(
                CONCAT(DATE_FORMAT(allowed_date, '%Y-%m-%d'), '|', TIME_FORMAT(allowed_time, '%H:%i'))
                ORDER BY allowed_date, allowed_time SEPARATOR ','
            )
            FROM schedule_reschedule_allowed_times
            WHERE schedule_id = s.id) AS exact_reschedule_allowed_slots";
    $sched_query = "SELECT s.*{$latest_request_select}{$exact_reschedule_dates_select}
        FROM schedules s{$latest_request_join}
        WHERE (
            (LOWER(s.category) = 'maternal' AND EXISTS (
                SELECT 1 FROM maternal_registration m
                WHERE m.user_id = ?
                  AND (
                      s.patient_id = m.id
                      OR ((s.patient_id IS NULL OR s.patient_id = 0)
                          AND LOWER(TRIM(s.patient_name)) =
                              LOWER(TRIM(CONCAT_WS(' ', m.client_fname, m.client_lname))))
                  )
            ))
            OR (LOWER(s.category) = 'child' AND EXISTS (
                SELECT 1 FROM children c
                WHERE c.user_id = ?
                  AND (
                      s.patient_id = c.id
                      OR ((s.patient_id IS NULL OR s.patient_id = 0)
                          AND LOWER(TRIM(s.patient_name)) = LOWER(TRIM(c.child_name)))
                  )
            ))
        )
        ORDER BY s.schedule_date ASC, s.schedule_time ASC";
    if ($stmt = $conn->prepare($sched_query)) {
        $stmt->bind_param("ii", $user_id, $user_id);

        if (!$stmt->execute()) {
            error_log('Unable to load user appointments: ' . $stmt->error);
        }
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $status = strtolower($row['status'] ?? '');
            $latest_reschedule_status = strtolower($row['latest_reschedule_status'] ?? '');
            $has_approved_current_reschedule = (int) ($row['has_approved_current_reschedule'] ?? 0) === 1;
            $pending_matches_approved_schedule = $has_approved_current_reschedule
                && ($row['latest_pending_reschedule_date'] ?? null) === $row['schedule_date']
                && substr((string) ($row['latest_pending_reschedule_time'] ?? ''), 0, 5)
                    === substr((string) ($row['schedule_time'] ?? ''), 0, 5);
            $has_pending_reschedule = (int) ($row['has_pending_reschedule'] ?? 0) === 1
                && !$pending_matches_approved_schedule;
            $row['has_pending_reschedule'] = $has_pending_reschedule ? 1 : 0;
            $row['latest_pending_reschedule_id'] = $has_pending_reschedule
                ? (int) ($row['latest_pending_reschedule_id'] ?? 0)
                : 0;
            $notes = (string) ($row['notes'] ?? '');
            $has_reschedule_marker = preg_match('/Request:/i', $notes)
                || preg_match('/Rescheduled \(Orig:/i', $notes);
            $is_approved_reschedule = !$has_pending_reschedule
                && ($has_approved_current_reschedule
                    || $latest_reschedule_status === 'approved'
                    || (!$has_reschedule_requests
                        && in_array($status, ['approved', 'rescheduled'], true)
                        && $has_reschedule_marker));
            if ($has_pending_reschedule) {
                $row['display_status'] = 'Reschedule Requested';
            } elseif ($is_approved_reschedule) {
                $row['display_status'] = 'Reschedule Approved';
            } else {
                $row['display_status'] = $row['status'] ?? 'Pending';
            }
            $row['display_status_class'] = strtolower(str_replace(' ', '-', $row['display_status']));
            if ($status == 'completed' || $row['schedule_date'] < $today) {
                $history_schedules[] = $row;
            } else {
                $upcoming_schedules[] = $row;
            }

            if (preg_match('/Request:/i', $notes)
                || preg_match('/Rescheduled \(Orig:/i', $notes)
                || preg_match('/Reschedule Rejected/i', $notes)
                || in_array($status, ['reschedule requested', 'rescheduled'], true)
                || in_array($latest_reschedule_status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
                preg_match_all('/Request:\s*(\d{4}-\d{2}-\d{2})(?:\s+(\d{2}:\d{2}(?::\d{2})?))?/i', $notes, $requested_matches, PREG_SET_ORDER);
                preg_match_all('/Rescheduled \(Orig:\s*(\d{4}-\d{2}-\d{2})\)/i', $notes, $original_matches, PREG_SET_ORDER);

                if ($has_pending_reschedule) {
                    $row['reschedule_state'] = 'Reschedule Requested';
                } elseif ($has_approved_current_reschedule) {
                    $row['reschedule_state'] = 'Reschedule Approved';
                } elseif ($latest_reschedule_status === 'approved') {
                    $row['reschedule_state'] = 'Reschedule Approved';
                } elseif ($latest_reschedule_status === 'rejected') {
                    $row['reschedule_state'] = 'Reschedule Rejected';
                } elseif ($latest_reschedule_status === 'cancelled') {
                    $row['reschedule_state'] = 'Reschedule Cancelled';
                } elseif (preg_match('/Reschedule Rejected/i', $notes)) {
                    $row['reschedule_state'] = 'Reschedule Rejected';
                } elseif ($is_approved_reschedule) {
                    $row['reschedule_state'] = 'Reschedule Approved';
                } elseif ($status === 'rescheduled' || preg_match('/Rescheduled \(Orig:/i', $notes)) {
                    $row['reschedule_state'] = 'Rescheduled';
                } else {
                    $row['reschedule_state'] = 'Reschedule Approved';
                }

                $row['requested_dates'] = [];
                foreach ($requested_matches as $request_match) {
                    $requested_date = date('F j, Y', strtotime($request_match[1]));
                    if (!empty($request_match[2])) {
                        $requested_date .= ' at ' . date('g:i A', strtotime($request_match[2]));
                    }
                    $row['requested_dates'][] = $requested_date;
                }

                $row['original_dates'] = [];
                foreach ($original_matches as $original_match) {
                    $row['original_dates'][] = date('F j, Y', strtotime($original_match[1]));
                }

                $reschedule_history[] = $row;
            }
        }

        $all_schedules = array_merge($upcoming_schedules, $history_schedules);
        $approved_reschedule_origins = [];
        foreach ($all_schedules as $schedule) {
            if ((int) ($schedule['has_approved_current_reschedule'] ?? 0) !== 1
                || !preg_match_all('/Rescheduled \(Orig:\s*(\d{4}-\d{2}-\d{2})\)/i', (string) ($schedule['notes'] ?? ''), $original_matches)) {
                continue;
            }

            foreach ($original_matches[1] as $original_date) {
                $approved_reschedule_origins[] = [
                    'schedule_id' => (int) $schedule['id'],
                    'patient_name' => strtolower(trim((string) $schedule['patient_name'])),
                    'category' => strtolower(trim((string) $schedule['category'])),
                    'service_type' => strtolower(trim((string) $schedule['service_type'])),
                    'original_date' => $original_date
                ];
            }
        }

        $superseded_schedule_ids = [];
        foreach ($all_schedules as $schedule) {
            foreach ($approved_reschedule_origins as $origin) {
                if ((int) $schedule['id'] !== $origin['schedule_id']
                    && strtolower(trim((string) $schedule['patient_name'])) === $origin['patient_name']
                    && strtolower(trim((string) $schedule['category'])) === $origin['category']
                    && strtolower(trim((string) $schedule['service_type'])) === $origin['service_type']
                    && $schedule['schedule_date'] === $origin['original_date']
                    && strtolower((string) $schedule['status']) !== 'reschedule requested') {
                    $superseded_schedule_ids[(int) $schedule['id']] = true;
                }
            }
        }

        if ($superseded_schedule_ids) {
            $is_not_superseded = function ($schedule) use ($superseded_schedule_ids) {
                return !isset($superseded_schedule_ids[(int) $schedule['id']]);
            };
            $upcoming_schedules = array_values(array_filter($upcoming_schedules, $is_not_superseded));
            $history_schedules = array_values(array_filter($history_schedules, $is_not_superseded));
            $reschedule_history = array_values(array_filter($reschedule_history, $is_not_superseded));
        }
        $stmt->close();
    }
}

$schedule_categories = [
    'Maternal' => "Mother's Schedule",
    'Child' => "Child's Schedule"
];
$upcoming_schedules_by_category = ['Maternal' => [], 'Child' => []];
$history_schedules_by_category = ['Maternal' => [], 'Child' => []];
$reschedule_history_by_category = ['Maternal' => [], 'Child' => []];
foreach ($schedule_categories as $category => $label) {
    foreach ($upcoming_schedules as $schedule) {
        if (strcasecmp((string) ($schedule['category'] ?? ''), $category) === 0) {
            $upcoming_schedules_by_category[$category][] = $schedule;
        }
    }
    foreach ($history_schedules as $schedule) {
        if (strcasecmp((string) ($schedule['category'] ?? ''), $category) === 0) {
            $history_schedules_by_category[$category][] = $schedule;
        }
    }
    foreach ($reschedule_history as $schedule) {
        if (strcasecmp((string) ($schedule['category'] ?? ''), $category) === 0) {
            $reschedule_history_by_category[$category][] = $schedule;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="fil">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Appointments | Alawihao Health Center</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
        :root { 
            --green: #2d5016; 
            --sage: #718355; 
            --accent: #5a7c3a;
            --light: #8fbf5a;
            --bg: #f8fffb; 
            --white: #ffffff; 
            --text: #333333;
            --muted: #666666;
            --sidebar-width: 260px;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { background-color: var(--bg); font-family: 'Segoe UI', sans-serif; color: var(--text); }
        
        /* Sidebar: Nakabukas by default (transform: translateX(0)) */
        .sidebar-container {
            width: var(--sidebar-width) !important;
            min-width: var(--sidebar-width) !important;
            height: 100vh;
            position: fixed;
            top: 0; left: 0;
            z-index: 300;
            overflow-y: auto;
            transition: transform 0.3s ease;
            transform: translateX(0); 
        }
        /* Kapag sinara gamit ang hamburger button (nagdagdag ng .sidebar-closed sa body) */
        body.sidebar-closed .sidebar-container { transform: translateX(-100%); }

        /* Topbar: Naka-indent by default dahil nakabukas ang sidebar */
        .topbar {
            background: var(--white);
            border-bottom: 3px solid var(--green);
            padding: 12px 20px;
            display: flex;
            align-items: center;
            gap: 15px;
            position: sticky;
            top: 0; z-index: 200;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            margin-left: var(--sidebar-width);
            width: calc(100% - var(--sidebar-width));
            transition: margin-left 0.3s ease, width 0.3s ease;
        }
        /* Kapag naka-close ang sidebar, lumalawak ang topbar nang buo */
        body.sidebar-closed .topbar { margin-left: 0; width: 100%; }

        .topbar-brand { display: flex; align-items: center; gap: 15px; flex-shrink: 0; }
        
        #hamburgerBtn { display: none !important; }

        .topbar .hamburger-btn {
            background: none; border: none; cursor: pointer; color: var(--green);
            font-size: 20px; padding: 4px 8px; border-radius: 8px; 
            display: inline-flex; align-items: center; justify-content: center;
            position: static; z-index: auto; flex-shrink: 0;
        }
        body:not(.sidebar-closed) .topbar .hamburger-btn { display: none; }

        .topbar .logo-img { width: 42px; height: 42px; border-radius: 50%; object-fit: cover; border: 2px solid var(--green); background: #eef2ee; }
        .topbar .page-label { font-size: 1rem; font-weight: 600; color: var(--green); }

        /* Main Content: Naka-indent din by default para hindi matakpan ng sidebar */
        #main { 
            margin-left: var(--sidebar-width); 
            width: calc(100% - var(--sidebar-width)); 
            transition: margin-left 0.3s ease, width 0.3s ease;
            padding: 30px 24px 60px;
            min-height: calc(100vh - 70px);
        }
        /* Kapag naka-close ang sidebar, sasakop sa buong screen ang main */
        body.sidebar-closed #main { margin-left: 0; width: 100%; }

        .content-container { width: 100%; margin: 0 auto; }
        .header-box { 
            background: var(--white); padding: 25px; border-radius: 15px; 
            border-left: 6px solid var(--green); margin-bottom: 25px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.04);
        }

        .alert { padding: 12px 15px; border-radius: 10px; margin-bottom: 20px; font-weight: 500; font-size: 0.95rem; text-align: center; transition: opacity 0.4s ease; }
        .alert.is-dismissing { opacity: 0; }
        .success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

        .tabs { display: flex; gap: 10px; margin-bottom: 20px; border-bottom: 2px solid #eef2ee; padding-bottom: 10px; }
        .tab-btn { background: #e2e8f0; border: none; padding: 10px 20px; border-radius: 8px; cursor: pointer; font-weight: 600; color: var(--muted); }
        .tab-btn.active { background: var(--green); color: white; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }

        .schedule-group {
            background: #fff;
            border: 1px solid #eef2ee;
            border-radius: 14px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.035);
            margin-bottom: 18px;
            padding: 18px;
        }
        .schedule-group:last-child { margin-bottom: 0; }
        .schedule-group h3 {
            color: var(--sage);
            font-size: 1rem;
            margin: 0 0 14px;
        }

        .sched-card { 
            background: var(--white); padding: 18px; border-radius: 14px; margin-bottom: 12px;
            display: flex; flex-direction: column; gap: 0;
            box-shadow: 0 3px 12px rgba(31, 51, 25, 0.055);
            border: 1px solid #e8eee5;
            border-left: 4px solid var(--sage);
            transition: box-shadow .18s ease, transform .18s ease;
        }
        .sched-card:hover { box-shadow: 0 7px 18px rgba(31, 51, 25, 0.09); transform: translateY(-1px); }
        .sched-card-main { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 20px; }
        .sched-left { display: grid; grid-template-columns: 58px minmax(0, 1fr); align-items: center; gap: 16px; min-width: 0; }
        .sched-details { min-width: 0; }
        .sched-patient-name { margin: 0 0 6px; color: #26351f; font-size: 1rem; font-weight: 700; line-height: 1.3; overflow-wrap: anywhere; }
        .schedule-type-badge { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 6px; padding: 3px 8px; border-radius: 999px; background: #edf4e8; color: #45633a; font-size: .7rem; font-weight: 700; letter-spacing: .025em; }
        .schedule-type-badge.is-checkup { background: #eef2f6; color: #526174; }
        .schedule-service { margin: 0 0 6px; color: #334155; font-size: .88rem; line-height: 1.4; overflow-wrap: anywhere; }
        .schedule-service-label { color: #788276; font-size: .73rem; font-weight: 600; }
        .schedule-time { display: inline-flex; align-items: center; gap: 6px; color: #7b8490; font-size: .76rem; }
        .schedule-time i { color: var(--sage); }
        .sched-right { display: flex; flex-direction: column; align-items: flex-end; gap: 9px; }

        .worker-note-strip {
            margin-top: 14px;
            padding: 10px 14px;
            background: #fffbeb;
            border: 1px solid #fde68a;
            border-radius: 8px;
            display: flex;
            align-items: flex-start;
            gap: 8px;
            font-size: 0.82rem;
            color: #78350f;
            line-height: 1.5;
        }
        .worker-note-strip i { flex-shrink: 0; margin-top: 2px; color: #b45309; }
        .date-badge { background: #f1f5ed; padding: 9px 6px; border-radius: 11px; text-align: center; width: 58px; min-width: 58px; border: 1px solid #e4ebdf; }

        .status-pill { padding: 6px 10px; border-radius: 20px; font-size: 0.68rem; font-weight: bold; text-transform: uppercase; text-align: center; letter-spacing: .025em; }
        .pending { background: #fffcf0; color: #b7791f; border: 1px solid #ecc94b; }
        .approved, .request-approved, .reschedule-approved { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .completed { background: #f0f4e8; color: var(--green); border: 1px solid var(--light); }
        .reschedule-requested { background: #fef2f2; color: #b91c1c; border: 1px solid #f87171; }
        .reschedule-cancelled { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; }

        .btn-resched {
            background: #f1f5f9; color: var(--green); border: 1px solid var(--sage);
            padding: 6px 12px; border-radius: 8px; cursor: pointer; font-size: 0.8rem; font-weight: 600;
        }
        .btn-resched:hover { background: var(--sage); color: white; }
        .btn-resched:disabled { background: #f1f5f9; color: #64748b; border-color: #cbd5e1; cursor: not-allowed; }
        .btn-cancel-resched {
            background: #fff;
            color: #a52a26;
            border: 1px solid #efb7b4;
            padding: 6px 12px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 0.8rem;
            font-weight: 600;
        }
        .btn-cancel-resched:hover { background: #fff1f0; border-color: #d98b86; }

        @media (max-width: 700px) {
            #main { padding: 22px 16px 40px; }
            .schedule-group { padding: 14px; }
            .sched-card { padding: 14px; }
            .sched-card-main { grid-template-columns: minmax(0, 1fr); gap: 13px; }
            .sched-right { flex-direction: row; align-items: center; justify-content: flex-start; flex-wrap: wrap; padding-left: 74px; }
        }
        @media (max-width: 420px) {
            #main { padding: 16px 10px 32px; }
            .schedule-group { padding: 11px; }
            .sched-left { grid-template-columns: 48px minmax(0, 1fr); gap: 11px; align-items: start; }
            .date-badge { width: 48px; min-width: 48px; padding: 8px 4px; }
            .sched-patient-name { font-size: .94rem; }
            .schedule-service { font-size: .82rem; }
            .sched-right { padding-left: 59px; }
            .btn-resched, .btn-cancel-resched { font-size: .74rem; padding: 6px 9px; }
        }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: rgba(0,0,0,0.5); align-items: center; justify-content: center; }
        .modal-content { background: var(--white); padding: 30px; border-radius: 15px; width: 100%; max-width: 450px; border-top: 6px solid var(--green); position: relative; }
        .close-modal { position: absolute; top: 15px; right: 20px; font-size: 20px; cursor: pointer; color: var(--muted); }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; font-weight: 600; margin-bottom: 5px; color: var(--green); font-size: 0.9rem; }
        .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-family: inherit; }
        .btn-submit { background: var(--green); color: white; border: none; padding: 12px; width: 100%; border-radius: 8px; font-weight: 600; cursor: pointer; }
        .no-schedule { background: var(--white); padding: 40px; text-align: center; border-radius: 15px; color: var(--muted); border: 1px solid #eef2ee; }
    </style>
</head>
<body>

<?php include 'user_sidebar.php'; ?>
<div class="topbar">
    <div class="topbar-brand">
        <button class="hamburger-btn" onclick="toggleSidebar()"><i class="fa fa-bars"></i></button>
        <img src="images/logo.jpg" alt="Alawihao.jpg" class="logo-img">
    </div>
    <span class="page-label">My Appointments</span>
</div>

<div id="main">
    <div class="content-container">
        <div class="header-box">
            <h2 style="margin:0; color: var(--green); font-size: 1.3rem;"><i class="fa fa-calendar-check"></i> HEALTH APPOINTMENTS</h2>
            <p style="margin: 5px 0 0; color: var(--muted); font-size: 0.95rem;">Subaybayan ang iyong mga naka-schedule na bakuna at check-up.</p>
        </div>

        <?php echo $message; ?>

        <?php if ($schedule_notices): ?>
            <section aria-label="Schedule updates" style="background:#fffaf0;border:1px solid #f3d9a3;border-left:5px solid #d4a373;border-radius:12px;padding:16px 20px;margin-bottom:20px;">
                <h3 style="margin:0 0 12px;color:#6b4c23;">Schedule Updates</h3>
                <?php foreach ($schedule_notices as $notice): ?>
                    <article style="padding:10px 0;border-top:1px solid #f0e2c7;">
                        <strong><?= htmlspecialchars($notice['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <p style="margin:5px 0;color:#526174;"><?= htmlspecialchars($notice['message'], ENT_QUOTES, 'UTF-8') ?></p>
                        <small style="color:#788276;"><?= date('M j, Y g:i A', strtotime($notice['created_at'])) ?></small>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <div class="tabs">
            <button class="tab-btn active" onclick="switchTab('upcoming', event)">Upcoming (<?= count($upcoming_schedules) ?>)</button>
            <button class="tab-btn" onclick="switchTab('history', event)">History (<?= count($history_schedules) + count($reschedule_history) ?>)</button>
        </div>

        <!-- UPCOMING TAB -->
        <div id="upcoming-tab" class="tab-content active">
            <?php foreach ($schedule_categories as $category => $category_label): ?>
                <?php $category_schedules = $upcoming_schedules_by_category[$category]; ?>
                <section class="schedule-group">
                    <h3><?= htmlspecialchars($category_label, ENT_QUOTES, 'UTF-8') ?> (<?= count($category_schedules) ?>)</h3>
                    <?php if ($category_schedules): ?>
                        <?php foreach($category_schedules as $row): ?>
                        <?php
                            $request_pending = (int) ($row['has_pending_reschedule'] ?? 0) === 1;
                            $display_schedule_date = $request_pending && !empty($row['latest_pending_reschedule_date'])
                                ? $row['latest_pending_reschedule_date']
                                : $row['schedule_date'];
                            $worker_note_text = '';
                            if (preg_match('/\|\s*Worker note:\s*(.+?)(?=\s*\||$)/i', $row['notes'] ?? '', $wn_match)) {
                                $worker_note_text = trim($wn_match[1]);
                            }
                            $appointment_type_label = $row['appointment_type'] ?? 'Check-up';
                            $service_type_label = trim((string) ($row['service_type'] ?? ''));
                            $exact_allowed_dates = !empty($row['exact_reschedule_allowed_dates'])
                                ? array_values(array_filter(explode(',', $row['exact_reschedule_allowed_dates'])))
                                : [];
                            $exact_allowed_times = [];
                            if (!empty($row['exact_reschedule_allowed_slots'])) {
                                foreach (explode(',', $row['exact_reschedule_allowed_slots']) as $allowed_slot) {
                                    [$allowed_date, $allowed_time] = explode('|', $allowed_slot, 2);
                                    $exact_allowed_times[$allowed_date][] = $allowed_time;
                                }
                            }
                            $has_exact_allowed_dates = !empty($row['exact_reschedule_allowed_dates']);
                            if (strcasecmp($service_type_label, $appointment_type_label) === 0 || $service_type_label === '') {
                                $service_type_label = $appointment_type_label === 'Immunization'
                                    ? 'Vaccine details not specified'
                                    : 'Check-up details not specified';
                            }
                        ?>
                    <div class="sched-card">
                        <div class="sched-card-main">
                        <div class="sched-left">
                            <div class="date-badge">
                                <span style="font-size: 0.68rem; color: #788276; text-transform: uppercase; font-weight: 700;"><?= date('M', strtotime($display_schedule_date)) ?></span><br>
                                <b style="font-size: 1.3rem; color: var(--green); line-height:1.2;"><?= date('d', strtotime($display_schedule_date)) ?></b>
                            </div>
                            <div class="sched-details">
                                <h3 class="sched-patient-name"><?= htmlspecialchars($row['patient_name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                <span class="schedule-type-badge<?= $appointment_type_label === 'Check-up' ? ' is-checkup' : '' ?>">
                                    <i class="fa <?= $appointment_type_label === 'Immunization' ? 'fa-syringe' : 'fa-stethoscope' ?>" aria-hidden="true"></i>
                                    <?= htmlspecialchars($appointment_type_label, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <p class="schedule-service">
                                    <span class="schedule-service-label"><?= $appointment_type_label === 'Immunization' ? 'VACCINE' : 'APPOINTMENT' ?></span>
                                    <?= htmlspecialchars($service_type_label, ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (!empty($row['dose_number'])): ?><strong> · Dose <?= (int) $row['dose_number'] ?></strong><?php endif; ?>
                                </p>
                                <small class="schedule-time"><i class="fa fa-clock" aria-hidden="true"></i>
                                    <?= !empty($row['schedule_time']) ? date('h:i A', strtotime($row['schedule_time'])) : 'Time to be confirmed' ?>
                                </small>
                                <?php if ($request_pending): ?>
                                    <small style="display:block; color:#b7791f; margin-top:4px;">
                                        Requested date: <?= date('F j, Y', strtotime($display_schedule_date)) ?> (awaiting approval)
                                    </small>
                                <?php endif; ?>
                            </div>
                        </div>
                        
                        <div class="sched-right">
                            <?php 
                                $display_status = strtoupper($row['display_status'] ?? $row['status'] ?? 'Pending');
                                $status_class = $row['display_status_class'] ?? str_replace(' ', '-', strtolower(trim($row['status'] ?? 'pending')));
                                $reschedule_approved = $row['display_status'] === 'Reschedule Approved';
                            ?>
                            <div class="status-pill <?= $status_class ?>"><?= $display_status ?></div>
                            <button type="button" class="btn-resched" <?= $request_pending ? 'disabled' : '' ?>
                                data-schedule-id="<?= (int) $row['id'] ?>"
                                data-schedule-date="<?= htmlspecialchars($row['schedule_date'], ENT_QUOTES, 'UTF-8') ?>"
                                data-schedule-time="<?= htmlspecialchars(substr((string) $row['schedule_time'], 0, 5), ENT_QUOTES, 'UTF-8') ?>"
                                data-patient-name="<?= htmlspecialchars($row['patient_name'], ENT_QUOTES, 'UTF-8') ?>"
                                data-approved-reschedule="<?= $reschedule_approved ? 'true' : 'false' ?>"
                                data-has-exact-allowed-dates="<?= $has_exact_allowed_dates ? 'true' : 'false' ?>"
                                data-allowed-dates="<?= htmlspecialchars(json_encode($exact_allowed_dates), ENT_QUOTES, 'UTF-8') ?>"
                                data-allowed-times="<?= htmlspecialchars(json_encode($exact_allowed_times), ENT_QUOTES, 'UTF-8') ?>"
                                data-legacy-min-date="<?= htmlspecialchars((string) ($row['reschedule_allowed_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <i class="fa fa-calendar-days"></i>
                                <?= $request_pending ? 'Awaiting review' : ($reschedule_approved ? 'Edit Approved Schedule' : 'Request Resched') ?>
                            </button>
                            <?php if ($request_pending && (int) ($row['latest_pending_reschedule_id'] ?? 0) > 0): ?>
                                <button type="button" class="btn-cancel-resched"
                                    data-request-id="<?= (int) $row['latest_pending_reschedule_id'] ?>">
                                    <i class="fa fa-xmark"></i> Cancel Request
                                </button>
                            <?php endif; ?>
                        </div>
                        </div>
                        <?php if (!empty($worker_note_text)): ?>
                        <div class="worker-note-strip">
                            <i class="fa fa-comment-medical"></i>
                            <span><strong>Note from health center:</strong> <?= htmlspecialchars($worker_note_text) ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="no-schedule" style="padding:24px;">
                            <p>Walang naka-schedule na appointment para sa <?= strtolower(htmlspecialchars($category_label, ENT_QUOTES, 'UTF-8')) ?>.</p>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>

        <!-- HISTORY TAB -->
        <div id="history-tab" class="tab-content">
            <?php foreach ($schedule_categories as $category => $category_label): ?>
                <?php
                    $category_history = $history_schedules_by_category[$category];
                    $category_reschedule_history = $reschedule_history_by_category[$category];
                ?>
                <section class="schedule-group">
                    <h3><?= htmlspecialchars($category_label, ENT_QUOTES, 'UTF-8') ?> History (<?= count($category_history) + count($category_reschedule_history) ?>)</h3>
                    <?php if ($category_history || $category_reschedule_history): ?>
                        <?php foreach($category_history as $row): ?>
                    <div class="sched-card" style="border-left-color: #cbd5e1;">
                        <div class="sched-left">
                            <div class="date-badge" style="background: #f8fafc;">
                                <span style="font-size: 0.75rem; color: #888; text-transform: uppercase; font-weight: 600;"><?= date('M', strtotime($row['schedule_date'])) ?></span><br>
                                <b style="font-size: 1.4rem; color: #64748b;"><?= date('d', strtotime($row['schedule_date'])) ?></b>
                            </div>
                            <div>
                                <h3 style="margin:0; color: #333; font-size: 1.1rem;"><?= htmlspecialchars($row['patient_name']) ?></h3>
                                <p style="margin:3px 0; color: var(--muted); font-size: 0.9rem;">Appointment type: <strong><?= htmlspecialchars($row['appointment_type'] ?? 'Check-up', ENT_QUOTES, 'UTF-8') ?></strong></p>
                                <p style="margin:3px 0; color: var(--muted); font-size: 0.9rem;">Bakuna / check-up: <strong><?= htmlspecialchars($row['service_type'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if (!empty($row['dose_number'])): ?> — Dose <?= (int) $row['dose_number'] ?><?php endif; ?>
                                </p>
                                <small style="color: #888;">Petsa: <?= date('F j, Y', strtotime($row['schedule_date'])) ?></small>
                            </div>
                        </div>
                        <div class="sched-right">
                            <?php 
                                $status_raw_h = strtolower(trim($row['status'] ?? 'completed'));
                                $status_class_h = str_replace(' ', '-', $status_raw_h);
                            ?>
                            <div class="status-pill <?= $status_class_h ?>"><?= strtoupper($row['status']) ?></div>
                        </div>
                    </div>
                        <?php endforeach; ?>
                        <?php foreach($category_reschedule_history as $row): ?>
                    <div class="sched-card" style="border-left-color: #d97706;">
                        <div class="sched-left">
                            <div class="date-badge" style="background: #fff7ed;">
                                <span style="font-size: 0.75rem; color: #888; text-transform: uppercase; font-weight: 600;">Appointment</span><br>
                                <b style="font-size: 1.4rem; color: #b45309;"><?= date('d', strtotime($row['schedule_date'])) ?></b>
                            </div>
                            <div>
                                <h3 style="margin:0; color: #333; font-size: 1.1rem;"><?= htmlspecialchars($row['patient_name']) ?></h3>
                                <p style="margin:3px 0; color: var(--muted); font-size: 0.9rem;">Appointment type: <strong><?= htmlspecialchars($row['appointment_type'] ?? 'Check-up', ENT_QUOTES, 'UTF-8') ?></strong></p>
                                <p style="margin:3px 0; color: var(--muted); font-size: 0.9rem;">Bakuna / check-up: <strong><?= htmlspecialchars($row['service_type'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <?php if (!empty($row['dose_number'])): ?> — Dose <?= (int) $row['dose_number'] ?><?php endif; ?>
                                </p>
                                <small style="color: #888;">Current date: <?= date('F j, Y', strtotime($row['schedule_date'])) ?></small>
                                <?php foreach ($row['original_dates'] as $original_date): ?>
                                    <small style="display:block; color: #888;">Previous date: <?= htmlspecialchars($original_date) ?></small>
                                <?php endforeach; ?>
                                <?php foreach ($row['requested_dates'] as $requested_date): ?>
                                    <small style="display:block; color: #888;">Requested date: <?= htmlspecialchars($requested_date) ?></small>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="sched-right">
                            <?php $reschedule_status_class = str_replace(' ', '-', strtolower($row['reschedule_state'])); ?>
                            <div class="status-pill <?= htmlspecialchars($reschedule_status_class) ?>"><?= htmlspecialchars(strtoupper($row['reschedule_state'])) ?></div>
                        </div>
                    </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="no-schedule" style="padding:24px;">
                            <p>Wala pang history para sa <?= strtolower(htmlspecialchars($category_label, ENT_QUOTES, 'UTF-8')) ?>.</p>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- RESCHEDULE MODAL -->
<div id="reschedModal" class="modal">
    <div class="modal-content">
        <span class="close-modal" onclick="closeReschedModal()">&times;</span>
        <h3 style="color: var(--green); margin-bottom: 5px;"><i class="fa fa-calendar-plus"></i> <span id="reschedModalTitle">Request Reschedule</span></h3>
        <p id="modalChildInfo" style="color: var(--muted); font-size: 0.9rem; margin-bottom: 20px;"></p>
        <small id="approvedScheduleEditHint" style="display:none; color:var(--muted); margin-bottom:16px;">
            I-e-edit ang parehong appointment. Mananatili ang kasalukuyang iskedyul hanggang maaprubahan ng Admin o Super Admin ang pagbabago.
        </small>
        
        <form method="POST">
            <input type="hidden" name="schedule_id" id="modalScheduleId">
            <div class="form-group" id="exactAllowedDateGroup" style="display:none;">
                <label for="modalAllowedDateSelect">Pumili ng petsang pinayagan ng health center</label>
                <select name="new_date" id="modalAllowedDateSelect" disabled>
                    <option value="">-- Piliin ang pinayagang petsa --</option>
                </select>
                <small id="exactAllowedDateHint" style="display:block; white-space:normal;"></small>
            </div>
            <div class="form-group" id="freeRescheduleDateGroup">
                <label for="modalNewDate">Gusto mong ilipat sa anong Petsa?</label>
                <input type="date" name="new_date" id="modalNewDate"
                    data-today="<?= date('Y-m-d') ?>" required min="<?= date('Y-m-d') ?>">
                <small id="legacyAllowedDateHint" style="display:block; white-space:normal;"></small>
            </div>
            <div class="form-group" id="exactAllowedTimeGroup" style="display:none;">
                <label for="modalAllowedTimeSelect">Oras na itinakda ng health center</label>
                <select name="new_time" id="modalAllowedTimeSelect" disabled>
                    <option value="">-- Piliin ang pinayagang oras --</option>
                </select>
            </div>
            <div class="form-group" id="freeRescheduleTimeGroup">
                <label for="modalNewTime">Oras (Opsyonal)</label>
                <input type="time" name="new_time" id="modalNewTime">
            </div>
            <div class="form-group">
                <label>Dahilan ng pagpapalit ng iskedyul:</label>
                <textarea name="reason" rows="3" required></textarea>
            </div>
            <button type="submit" name="request_reschedule" id="submitRescheduleRequestButton" class="btn-submit">Isumite ang Request</button>
        </form>
    </div>
</div>

<div id="cancelRescheduleModal" class="modal">
    <div class="modal-content">
        <span class="close-modal" onclick="closeCancelRescheduleModal()">&times;</span>
        <h3 style="color:var(--green); margin-bottom:8px;"><i class="fa fa-circle-exclamation"></i> Kanselahin ang Request</h3>
        <p style="color:var(--muted); font-size:.9rem;">Ilagay ang dahilan kung bakit mo gustong kanselahin ang reschedule request.</p>
        <form method="POST">
            <input type="hidden" name="reschedule_request_id" id="cancelRescheduleRequestId">
            <input type="hidden" name="cancel_reschedule" value="1">
            <div class="form-group">
                <label for="cancellationReason">Dahilan ng pagkansela</label>
                <textarea name="cancellation_reason" id="cancellationReason" rows="3" maxlength="1000" required></textarea>
            </div>
            <button type="submit" class="btn-submit">Isumite ang Pagkansela</button>
        </form>
    </div>
</div>

<script>
    let currentAllowedRescheduleTimes = {};

    document.addEventListener('DOMContentLoaded', function() {
        const successAlert = document.querySelector('.alert.success');
        if (successAlert) {
            window.setTimeout(function() {
                successAlert.classList.add('is-dismissing');
                window.setTimeout(function() { successAlert.remove(); }, 400);
            }, 3000);
        }

        document.querySelectorAll('.btn-resched[data-schedule-id]:not(:disabled)').forEach(button => {
            button.addEventListener('click', function() {
                openReschedModal(
                    this.dataset.scheduleId,
                    this.dataset.scheduleDate,
                    this.dataset.scheduleTime,
                    this.dataset.patientName,
                    this.dataset.approvedReschedule === 'true',
                    this.dataset.hasExactAllowedDates === 'true',
                    JSON.parse(this.dataset.allowedDates || '[]'),
                    this.dataset.legacyMinDate || '',
                    JSON.parse(this.dataset.allowedTimes || '{}')
                );
            });
        });
        document.querySelectorAll('.btn-cancel-resched[data-request-id]').forEach(button => {
            button.addEventListener('click', function() {
                openCancelRescheduleModal(this.dataset.requestId);
            });
        });
        document.getElementById('modalAllowedDateSelect')
            .addEventListener('change', updateAllowedRescheduleTimes);
    });

    function toggleSidebar() { document.body.classList.toggle('sidebar-closed'); }
    function switchTab(tabName, event) {
        document.querySelectorAll('.tab-content').forEach(el => el.classList.remove('active'));
        document.querySelectorAll('.tab-btn').forEach(el => el.classList.remove('active'));
        document.getElementById(tabName + '-tab').classList.add('active');
        event.currentTarget.classList.add('active');
    }
    function formatRescheduleDate(dateValue) {
        const [year, month, day] = dateValue.split('-').map(Number);
        return new Date(year, month - 1, day).toLocaleDateString('en-US', {
            year: 'numeric',
            month: 'long',
            day: 'numeric'
        });
    }

    function formatRescheduleTime(timeValue) {
        const [hours, minutes] = timeValue.split(':').map(Number);
        return new Date(2000, 0, 1, hours, minutes).toLocaleTimeString('en-US', {
            hour: 'numeric',
            minute: '2-digit'
        });
    }

    function formatNextRescheduleOptions(allowedDates, allowedTimes) {
        return allowedDates.map(dateValue => {
            const times = allowedTimes[dateValue] || [];
            const dateLabel = formatRescheduleDate(dateValue);
            return times.length > 0
                ? dateLabel + ' (' + times.map(formatRescheduleTime).join(', ') + ')'
                : dateLabel;
        }).join('; ');
    }

    function updateAllowedRescheduleTimes() {
        const selectedDate = document.getElementById('modalAllowedDateSelect').value;
        const allowedTimes = currentAllowedRescheduleTimes[selectedDate] || [];
        const exactTimeGroup = document.getElementById('exactAllowedTimeGroup');
        const exactTimeSelect = document.getElementById('modalAllowedTimeSelect');
        const freeTimeGroup = document.getElementById('freeRescheduleTimeGroup');
        const freeTimeInput = document.getElementById('modalNewTime');

        exactTimeSelect.replaceChildren(new Option('-- Piliin ang pinayagang oras --', ''));
        if (!selectedDate) {
            exactTimeGroup.style.display = 'none';
            freeTimeGroup.style.display = 'none';
            exactTimeSelect.disabled = true;
            exactTimeSelect.required = false;
            freeTimeInput.disabled = true;
            freeTimeInput.required = false;
            return;
        }

        if (allowedTimes.length > 0) {
            allowedTimes.forEach(timeValue => {
                exactTimeSelect.add(new Option(formatRescheduleTime(timeValue), timeValue));
            });
            exactTimeGroup.style.display = 'block';
            freeTimeGroup.style.display = 'none';
            exactTimeSelect.disabled = false;
            exactTimeSelect.required = true;
            freeTimeInput.disabled = true;
            freeTimeInput.required = false;
        } else {
            exactTimeGroup.style.display = 'none';
            freeTimeGroup.style.display = 'block';
            exactTimeSelect.disabled = true;
            exactTimeSelect.required = false;
            freeTimeInput.disabled = false;
            freeTimeInput.required = false;
        }
    }

    function openReschedModal(id, currentDate, currentTime, childName, isApprovedReschedule, hasExactAllowedDates, allowedDates, legacyMinDate, allowedTimes) {
        document.getElementById('modalScheduleId').value = id;
        document.getElementById('modalNewTime').value = currentTime;
        currentAllowedRescheduleTimes = allowedTimes || {};
        document.getElementById('modalChildInfo').innerText = "Pasyente: " + childName + " (Kasalukuyang Petsa: " + currentDate + ")";
        document.getElementById('reschedModalTitle').innerText = isApprovedReschedule
            ? 'Edit Approved Schedule'
            : 'Request Reschedule';
        document.getElementById('approvedScheduleEditHint').style.display = isApprovedReschedule ? 'block' : 'none';
        document.getElementById('submitRescheduleRequestButton').textContent = isApprovedReschedule
            ? 'Isumite ang Pagbabago para sa Approval'
            : 'Isumite ang Request';

        const exactDateGroup = document.getElementById('exactAllowedDateGroup');
        const exactDateSelect = document.getElementById('modalAllowedDateSelect');
        const freeDateGroup = document.getElementById('freeRescheduleDateGroup');
        const freeDateInput = document.getElementById('modalNewDate');
        const exactTimeGroup = document.getElementById('exactAllowedTimeGroup');
        const exactTimeSelect = document.getElementById('modalAllowedTimeSelect');
        const freeTimeGroup = document.getElementById('freeRescheduleTimeGroup');
        const freeTimeInput = document.getElementById('modalNewTime');
        const submitButton = document.getElementById('submitRescheduleRequestButton');
        const minimumDate = freeDateInput.dataset.today;

        exactDateSelect.replaceChildren(new Option('-- Piliin ang pinayagang petsa --', ''));
        freeDateInput.value = '';
        if (hasExactAllowedDates) {
            const futureAllowedDates = allowedDates.filter(dateValue => dateValue >= minimumDate);
            futureAllowedDates.forEach(dateValue => {
                exactDateSelect.add(new Option(formatRescheduleDate(dateValue), dateValue));
            });
            exactDateGroup.style.display = 'block';
            freeDateGroup.style.display = 'none';
            exactDateSelect.disabled = false;
            exactDateSelect.required = true;
            freeDateInput.disabled = true;
            freeDateInput.required = false;
            document.getElementById('exactAllowedDateHint').textContent = futureAllowedDates.length
                ? 'Next schedule is: ' + formatNextRescheduleOptions(futureAllowedDates, currentAllowedRescheduleTimes)
                    + '. Pumili ng petsa para makita ang mga oras.'
                : 'Wala nang available na pinayagang reschedule date. Makipag-ugnayan sa health center.';
            submitButton.disabled = futureAllowedDates.length === 0;
            exactTimeGroup.style.display = 'none';
            freeTimeGroup.style.display = 'none';
            exactTimeSelect.disabled = true;
            exactTimeSelect.required = false;
            freeTimeInput.disabled = true;
            freeTimeInput.required = false;
            updateAllowedRescheduleTimes();
        } else {
            exactDateGroup.style.display = 'none';
            freeDateGroup.style.display = 'block';
            exactDateSelect.disabled = true;
            exactDateSelect.required = false;
            freeDateInput.disabled = false;
            freeDateInput.required = true;
            freeDateInput.min = legacyMinDate && legacyMinDate > minimumDate ? legacyMinDate : minimumDate;
            document.getElementById('legacyAllowedDateHint').textContent = legacyMinDate && legacyMinDate >= minimumDate
                ? 'Next schedule is: ' + formatRescheduleDate(legacyMinDate) + '.'
                : 'Walang nakatakdang petsa; maaari kang pumili ng anumang petsa simula ngayon.';
            submitButton.disabled = false;
            exactTimeGroup.style.display = 'none';
            freeTimeGroup.style.display = 'block';
            exactTimeSelect.disabled = true;
            exactTimeSelect.required = false;
            freeTimeInput.disabled = false;
            freeTimeInput.required = false;
        }
        document.getElementById('reschedModal').style.display = 'flex';
    }
    function closeReschedModal() { document.getElementById('reschedModal').style.display = 'none'; }

    function openCancelRescheduleModal(requestId) {
        document.getElementById('cancelRescheduleRequestId').value = requestId;
        document.getElementById('cancellationReason').value = '';
        document.getElementById('cancelRescheduleModal').style.display = 'flex';
        document.getElementById('cancellationReason').focus();
    }

    function closeCancelRescheduleModal() {
        document.getElementById('cancelRescheduleModal').style.display = 'none';
    }

    window.onclick = function(event) {
        if (event.target === document.getElementById('reschedModal')) closeReschedModal();
        if (event.target === document.getElementById('cancelRescheduleModal')) closeCancelRescheduleModal();
    }
</script>

</body>
</html>