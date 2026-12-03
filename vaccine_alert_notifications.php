<?php
function refreshVaccineAlertNotifications($conn) {
    $state_table_sql = "CREATE TABLE IF NOT EXISTS vaccine_alert_notification_state (
        alert_key VARCHAR(80) NOT NULL PRIMARY KEY,
        is_active TINYINT(1) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB";
    if (!$conn->query($state_table_sql)) {
        error_log('Unable to prepare vaccine alert notification state: ' . $conn->error);
        return false;
    }

    $alerts = [];
    $low_stock_query = $conn->query("SELECT id, vaccine_name, category FROM vaccines WHERE available_stock <= 10");
    if (!$low_stock_query) {
        error_log('Unable to check low vaccine stock for notifications: ' . $conn->error);
        return false;
    }
    while ($vaccine = $low_stock_query->fetch_assoc()) {
        $alert_key = 'low_stock:' . (int) $vaccine['id'];
        $alerts[$alert_key] = [
            'type' => 'vaccine_low_stock',
            'title' => 'Low Vaccine Stock',
            'message' => $vaccine['vaccine_name'] . ' (' . $vaccine['category'] . ') has reached the low-stock threshold of 10 doses or fewer.',
        ];
    }
    $low_stock_query->free();

    $batch_table_query = $conn->query("SHOW TABLES LIKE 'vaccine_stock_batches'");
    if (!$batch_table_query) {
        error_log('Unable to check vaccine batch table for expiry notifications: ' . $conn->error);
        return false;
    }
    $has_batch_table = $batch_table_query->num_rows > 0;
    $batch_table_query->free();

    if ($has_batch_table) {
        $expired_query = $conn->query("SELECT b.id, b.batch_number, b.expiration_date, v.vaccine_name, v.category
            FROM vaccine_stock_batches b
            INNER JOIN vaccines v ON v.id = b.vaccine_id
            WHERE b.expiration_date < CURDATE() AND b.quantity_received > 0");
        if (!$expired_query) {
            error_log('Unable to check expired vaccine batches for notifications: ' . $conn->error);
            return false;
        }
        while ($batch = $expired_query->fetch_assoc()) {
            $alert_key = 'expired_batch:' . (int) $batch['id'];
            $batch_label = trim((string) ($batch['batch_number'] ?? ''));
            $alerts[$alert_key] = [
                'type' => 'vaccine_expired',
                'title' => 'Expired Vaccine Batch',
                'message' => $batch['vaccine_name'] . ' (' . $batch['category'] . ')'
                    . ($batch_label !== '' ? ' batch ' . $batch_label : ' batch')
                    . ' expired on ' . date('M j, Y', strtotime($batch['expiration_date'])) . '.',
            ];
        }
        $expired_query->free();
    }

    if (!$conn->begin_transaction()) {
        error_log('Unable to start vaccine alert notification transaction: ' . $conn->error);
        return false;
    }

    $active_state_query = $conn->query("SELECT alert_key FROM vaccine_alert_notification_state WHERE is_active = 1 FOR UPDATE");
    if (!$active_state_query) {
        error_log('Unable to load current vaccine alert notification state: ' . $conn->error);
        $conn->rollback();
        return false;
    }
    $active_alert_keys = array_fill_keys(array_keys($alerts), true);
    $deactivate_state = $conn->prepare("UPDATE vaccine_alert_notification_state SET is_active = 0 WHERE alert_key = ?");
    if (!$deactivate_state) {
        error_log('Unable to prepare vaccine alert state reset: ' . $conn->error);
        $active_state_query->free();
        $conn->rollback();
        return false;
    }
    while ($state = $active_state_query->fetch_assoc()) {
        if (!isset($active_alert_keys[$state['alert_key']])) {
            $deactivate_state->bind_param('s', $state['alert_key']);
            if (!$deactivate_state->execute()) {
                error_log('Unable to reset resolved vaccine alert state: ' . $deactivate_state->error);
                $active_state_query->free();
                $deactivate_state->close();
                $conn->rollback();
                return false;
            }
        }
    }
    $active_state_query->free();
    $deactivate_state->close();

    $ensure_state = $conn->prepare("INSERT INTO vaccine_alert_notification_state (alert_key, is_active)
        VALUES (?, 0) ON DUPLICATE KEY UPDATE alert_key = VALUES(alert_key)");
    $read_state = $conn->prepare("SELECT is_active FROM vaccine_alert_notification_state WHERE alert_key = ? FOR UPDATE");
    $activate_state = $conn->prepare("UPDATE vaccine_alert_notification_state SET is_active = 1 WHERE alert_key = ?");
    $insert_notification = $conn->prepare("INSERT INTO notifications
        (user_id, target_role, schedule_id, title, message, type, created_at)
        VALUES (0, ?, 0, ?, ?, ?, NOW())");
    if (!$ensure_state || !$read_state || !$activate_state || !$insert_notification) {
        error_log('Unable to prepare vaccine alert notification statements: ' . $conn->error);
        if ($ensure_state) $ensure_state->close();
        if ($read_state) $read_state->close();
        if ($activate_state) $activate_state->close();
        if ($insert_notification) $insert_notification->close();
        $conn->rollback();
        return false;
    }

    foreach ($alerts as $alert_key => $alert) {
        $ensure_state->bind_param('s', $alert_key);
        if (!$ensure_state->execute()) {
            error_log('Unable to create vaccine alert state: ' . $ensure_state->error);
            $ensure_state->close();
            $read_state->close();
            $activate_state->close();
            $insert_notification->close();
            $conn->rollback();
            return false;
        }

        $read_state->bind_param('s', $alert_key);
        if (!$read_state->execute()) {
            error_log('Unable to read vaccine alert state: ' . $read_state->error);
            $ensure_state->close();
            $read_state->close();
            $activate_state->close();
            $insert_notification->close();
            $conn->rollback();
            return false;
        }
        $state_result = $read_state->get_result();
        $state = $state_result->fetch_assoc();
        $state_result->free();

        if ((int) ($state['is_active'] ?? 0) === 0) {
            foreach (['Admin', 'Super Admin'] as $target_role) {
                $insert_notification->bind_param(
                    'ssss',
                    $target_role,
                    $alert['title'],
                    $alert['message'],
                    $alert['type']
                );
                if (!$insert_notification->execute()) {
                    error_log('Unable to insert vaccine alert notification: ' . $insert_notification->error);
                    $ensure_state->close();
                    $read_state->close();
                    $activate_state->close();
                    $insert_notification->close();
                    $conn->rollback();
                    return false;
                }
            }
        }

        $activate_state->bind_param('s', $alert_key);
        if (!$activate_state->execute()) {
            error_log('Unable to activate vaccine alert state: ' . $activate_state->error);
            $ensure_state->close();
            $read_state->close();
            $activate_state->close();
            $insert_notification->close();
            $conn->rollback();
            return false;
        }
    }

    $ensure_state->close();
    $read_state->close();
    $activate_state->close();
    $insert_notification->close();

    if (!$conn->commit()) {
        error_log('Unable to commit vaccine alert notifications: ' . $conn->error);
        $conn->rollback();
        return false;
    }
    return true;
}
