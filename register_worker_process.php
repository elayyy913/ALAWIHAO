<?php
session_start();
include 'db_connect.php';

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $generated_id = trim($_POST['generated_id'] ?? '');
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $address = trim($_POST['address'] ?? '');
    $contact = trim($_POST['contact_number'] ?? '');

    $emailCheck = $conn->prepare(
        "SELECT email FROM users WHERE email = ?
         UNION
         SELECT email FROM health_workers WHERE email = ?
         LIMIT 1"
    );
    if (!$emailCheck) {
        error_log('Unable to prepare worker email check: ' . $conn->error);
        http_response_code(500);
        echo "ERROR: Unable to verify the worker email. Please try again.";
        exit();
    }

    $emailCheck->bind_param('ss', $email, $email);
    if (!$emailCheck->execute()) {
        error_log('Unable to verify worker email: ' . $emailCheck->error);
        $emailCheck->close();
        http_response_code(500);
        echo "ERROR: Unable to verify the worker email. Please try again.";
        exit();
    }
    $emailExists = $emailCheck->get_result()->num_rows > 0;
    $emailCheck->close();

    if ($emailExists) {
        http_response_code(409);
        echo "ERROR: This email is already registered. Please use a different email.";
        exit();
    }

    try {
        $conn->begin_transaction();

        $workerInsert = $conn->prepare(
            "INSERT INTO health_workers
                (generated_id, first_name, last_name, email, password, address, contact_number, status, created_at, last_activity)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'approved', NOW(), NULL)"
        );
        if (!$workerInsert) {
            throw new mysqli_sql_exception('Unable to prepare health worker registration: ' . $conn->error);
        }
        $workerInsert->bind_param(
            'sssssss',
            $generated_id,
            $first_name,
            $last_name,
            $email,
            $password,
            $address,
            $contact
        );
        $workerInsert->execute();
        $workerInsert->close();

        $userInsert = $conn->prepare(
            "INSERT INTO users
                (generated_id, first_name, last_name, email, password, role, status, created_at, last_activity)
             VALUES (?, ?, ?, ?, ?, 'Admin', 'Approved', NOW(), NULL)"
        );
        if (!$userInsert) {
            throw new mysqli_sql_exception('Unable to prepare user registration: ' . $conn->error);
        }
        $userInsert->bind_param(
            'sssss',
            $generated_id,
            $first_name,
            $last_name,
            $email,
            $password
        );
        $userInsert->execute();
        $userInsert->close();

        $conn->commit();
        echo "SUCCESS:$generated_id";
    } catch (mysqli_sql_exception $exception) {
        $conn->rollback();
        if ($exception->getCode() === 1062) {
            $duplicateEmail = $conn->prepare(
                "SELECT email FROM users WHERE email = ?
                 UNION
                 SELECT email FROM health_workers WHERE email = ?
                 LIMIT 1"
            );
            if ($duplicateEmail) {
                $duplicateEmail->bind_param('ss', $email, $email);
                $duplicateEmail->execute();
                $emailIsTaken = $duplicateEmail->get_result()->num_rows > 0;
                $duplicateEmail->close();
                if ($emailIsTaken) {
                    http_response_code(409);
                    echo "ERROR: This email is already registered. Please use a different email.";
                    exit();
                }
            }
            http_response_code(409);
            echo "ERROR: This worker ID is already in use. Refresh the page and try again.";
            exit();
        }

        error_log('Worker registration failed: ' . $exception->getMessage());
        http_response_code(500);
        echo "ERROR: Worker registration failed. Please try again.";
    }
} else {
    header("Location: register_worker.php");
}
?>