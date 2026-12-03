<?php
session_start();
include 'db_connect.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$maternalDefaults = [];
$userId = (int) $_SESSION['user_id'];
$prefillStmt = $conn->prepare(
    "SELECT family_serial, client_lname, client_fname, client_mi, client_ext, dob, blood_type,
            highest_educ, occupation, spouse_lname, spouse_fname, spouse_mi, spouse_ext,
            spouse_dob, spouse_blood, street, barangay, municipality, province, contact,
            phic_cat, philhealth_no
     FROM maternal_registration
     WHERE user_id = ?
     ORDER BY id DESC
     LIMIT 1"
);

if (!$prefillStmt) {
    error_log('Maternal registration prefill prepare failed: ' . $conn->error);
} else {
    $prefillStmt->bind_param('i', $userId);
    if (!$prefillStmt->execute()) {
        error_log('Maternal registration prefill query failed: ' . $prefillStmt->error);
    } else {
        $maternalDefaults = $prefillStmt->get_result()->fetch_assoc() ?: [];
    }
    $prefillStmt->close();
}

$escapeValue = static function ($value) {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
};
$maternalDefaults['contact'] = preg_replace('/\D+/', '', (string) ($maternalDefaults['contact'] ?? ''));
if (preg_match('/^63\d{10}$/', $maternalDefaults['contact'])) {
    $maternalDefaults['contact'] = '0' . substr($maternalDefaults['contact'], 2);
}
$hasMaternalProfile = !empty($maternalDefaults);
$patientFullName = trim(implode(' ', array_filter([
    $maternalDefaults['client_fname'] ?? '',
    $maternalDefaults['client_mi'] ?? '',
    $maternalDefaults['client_lname'] ?? '',
    $maternalDefaults['client_ext'] ?? '',
], static function ($value) {
    return trim((string) $value) !== '';
})));
$spouseFullName = trim(implode(' ', array_filter([
    $maternalDefaults['spouse_fname'] ?? '',
    $maternalDefaults['spouse_mi'] ?? '',
    $maternalDefaults['spouse_lname'] ?? '',
    $maternalDefaults['spouse_ext'] ?? '',
], static function ($value) {
    return trim((string) $value) !== '';
})));

$pregnancyStatusColumn = $conn->query("SHOW COLUMNS FROM maternal_registration LIKE 'pregnancy_status'");
$pregnancyStatusSchemaReady = $pregnancyStatusColumn && $pregnancyStatusColumn->num_rows > 0;
$pregnancyStatusLookupError = !$pregnancyStatusColumn;
$activePregnancy = null;
if ($pregnancyStatusSchemaReady) {
    $activePregnancyStmt = $conn->prepare(
        "SELECT id, pregnancy_order, status FROM maternal_registration
         WHERE user_id = ? AND pregnancy_status = 'Active' AND COALESCE(status, '') <> 'Rejected'
         ORDER BY id DESC LIMIT 1"
    );
    if (!$activePregnancyStmt) {
        error_log('Unable to prepare active maternal pregnancy lookup: ' . $conn->error);
        $pregnancyStatusSchemaReady = false;
        $pregnancyStatusLookupError = true;
    } else {
        $activePregnancyStmt->bind_param('i', $userId);
        if ($activePregnancyStmt->execute()) {
            $activePregnancy = $activePregnancyStmt->get_result()->fetch_assoc() ?: null;
        } else {
            error_log('Unable to load active maternal pregnancy: ' . $activePregnancyStmt->error);
            $pregnancyStatusSchemaReady = false;
            $pregnancyStatusLookupError = true;
        }
        $activePregnancyStmt->close();
    }
} else {
    error_log('Maternal pregnancy status schema is not installed.');
}

$statusMessage = '';
$statusIsError = false;
switch ($_GET['status'] ?? '') {
    case 'success':
        $statusMessage = 'Registration submitted successfully. Your maternal record is now pending review.';
        break;
    case 'current_year_dob':
        $statusMessage = 'You cannot register if your birth year is the current year. Please check the Date of Birth.';
        $statusIsError = true;
        break;
    case 'invalid_dob':
        $statusMessage = 'The Date of Birth is invalid. Please check the date you entered.';
        $statusIsError = true;
        break;
    case 'registration_error':
        $statusMessage = 'The registration could not be saved because of a system error. Please try again or contact the health center.';
        $statusIsError = true;
        break;
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Maternal Registration | Alawihao Health Center</title>
    <style>
        :root {
            --sage-green: #718355;
            --light-beige: #f8f9fa; 
            --border-color: #f8f9fa; 
            --sidebar-width: 280px;
        }

        body { 
            background-color: var(--light-beige); 
            margin: 0; 
            font-family: 'Times New Roman', serif; 
        }
        
        #main {
            margin-left: var(--sidebar-width);
            width: calc(100% - var(--sidebar-width));
            padding: 20px;
            box-sizing: border-box;
            transition: margin-left 0.3s ease-in-out, width 0.3s ease-in-out;
        }

        /* Kapag naka-close/collapse ang sidebar */
        body.sidebar-closed #main {
            margin-left: 0 !important;
            width: 100% !important;
        }
        .form-card {
            background: white; 
            padding: 30px; 
            border-radius: 4px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
            max-width: 1400px;
            margin: 0 auto;
        }

        h2 { 
            border-bottom: 1px solid #333; 
            padding-bottom: 5px; 
            font-size: 1rem;
            margin-top: 0;
            text-transform: uppercase;
        }

        .section-header {
            background: transparent;
            padding: 10px 0;
            margin: 25px 0 15px 0;
            font-weight: bold;
            font-size: 0.85rem;
            text-transform: uppercase;
            border-left: 4px solid var(--sage-green);
            padding-left: 10px;
        }

        .row {
            display: flex;
            gap: 12px;
            margin-bottom: 15px;
            flex-wrap: wrap;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            flex: 1;
            min-width: 120px;
        }

        .form-group label {
            font-size: 0.75rem;
            font-weight: bold;
            margin-bottom: 6px;
            color: #333;
            letter-spacing: 0.02em;
        }

        .form-group input, .form-group select {
            padding: 9px 10px;
            border: 1px solid #d7dfce;
            border-radius: 8px;
            font-size: 0.88rem;
            background: linear-gradient(180deg, #ffffff 0%, #f9fbf7 100%);
            color: #1f2b1d;
            transition: all 0.22s ease;
            box-shadow: inset 0 1px 2px rgba(0, 0, 0, 0.02);
        }

        .form-group input:hover, .form-group select:hover,
        .form-group input:focus, .form-group select:focus {
            border-color: var(--sage-green);
            background: linear-gradient(180deg, #ffffff 0%, #f3f8ea 100%);
            box-shadow: 0 0 0 3px rgba(113, 131, 85, 0.12), 0 5px 16px rgba(113, 131, 85, 0.12);
            transform: translateY(-1px);
            outline: none;
        }

        .form-group input:focus, .form-group select:focus {
            border-width: 1.6px;
        }

        .phone-field {
            display: flex;
            align-items: center;
            width: 100%;
            border: 1px solid #d7dfce;
            border-radius: 8px;
            overflow: hidden;
            background: linear-gradient(180deg, #ffffff 0%, #f9fbf7 100%);
            transition: all 0.22s ease;
            box-shadow: inset 0 1px 2px rgba(0, 0, 0, 0.02);
        }

        .phone-field:focus-within {
            border-color: var(--sage-green);
            box-shadow: 0 0 0 3px rgba(113, 131, 85, 0.12);
        }

        .phone-country-select {
            width: 110px;
            min-width: 110px;
            padding: 9px 26px 9px 10px;
            border: none;
            border-right: 1px solid #d7dfce;
            background: #fff;
            color: #1f2b1d;
            font-size: 0.82rem;
            font-weight: 600;
            cursor: pointer;
            background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12'%3E%3Cpath fill='%236b7280' d='M2 4l4 4 4-4z'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 10px center;
            background-size: 10px;
            appearance: none;
        }

        .phone-country-select:focus {
            outline: none;
        }

        .phone-input {
            flex: 1;
            min-width: 0;
            border: none;
            background: transparent;
            padding: 9px 10px;
            font-size: 0.88rem;
            color: #1f2b1d;
        }

        .phone-input:focus {
            outline: none;
        }

        .field-hint {
            margin-top: 4px;
            color: #6b7280;
            font-size: 0.68rem;
        }

        /* CUSTOM SELECT STYLE */
        .table-select {
            appearance: none;
            width: 100%;
            padding: 8px;
            border: 1px solid var(--border-color);
            background-color: #fafaf9;
            cursor: pointer;
            background-image: url("data:image/svg+xml;charset=US-ASCII,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20width%3D%22292.4%22%20height%3D%22292.4%22%3E%3Cpath%20fill%3D%22%23718355%22%20d%3D%22M287%2069.4a17.6%2017.6%200%200%200-13-5.4H18.4c-5%200-9.3%201.8-12.9%205.4A17.6%2017.6%200%200%200%200%2082.2c0%205%201.8%209.3%205.4%2012.9l128%20127.9c3.6%203.6%207.8%205.4%2012.8%205.4s9.2-1.8%2012.8-5.4L287%2095c3.5-3.5%205.4-7.8%205.4-12.8%200-5-1.9-9.2-5.5-12.8z%22%2F%3E%3C%2Fsvg%3E");
            background-repeat: no-repeat;
            background-position: right 8px top 50%;
            background-size: 9px auto;
        }

        /* TABLE STYLING */
        .history-container { overflow-x: auto; margin-top: 20px; }
        table { width: 100%; border-collapse: collapse; font-size: 0.75rem; }
        th, td { border: 1px solid var(--border-color); padding: 10px; text-align: center; }
        th { background: #f8f9fa; font-weight: bold; }
        .row-label { text-align: left; font-weight: bold; width: 280px; background: #fdfdfb; }
        .tagalog-hint { display: block; font-size: 0.65rem; color: #b35a5a; font-style: italic; }

        /* Multiple Child Number Input */
        .multiple-count {
            width: 40px !important;
            margin-top: 5px;
            padding: 4px !important;
            text-align: center;
            display: none; /* Hidden by default */
        }

        .reg-btn {
            background-color: var(--sage-green); color: white; border: none;
            padding: 15px; width: 100%; font-weight: bold; cursor: pointer;
            margin-top: 25px; text-transform: uppercase; border-radius: 4px;
        }

        .form-notification {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 20px;
            padding: 14px 16px;
            color: #245b2a;
            background: #eef8ef;
            border: 1px solid #b9dfbd;
            border-left: 4px solid #3f8f4a;
            border-radius: 8px;
            font-family: Arial, sans-serif;
            font-size: 0.85rem;
            line-height: 1.45;
        }

        .form-notification i {
            color: #3f8f4a;
            font-size: 1rem;
            margin-top: 2px;
        }
        .form-notification.error {
            color: #7a2c25;
            background: #fff3f1;
            border-color: #e7b5ae;
            border-left-color: #bd493b;
        }
        .form-notification.error i { color: #bd493b; }
        .reg-btn:disabled { opacity: .55; cursor: not-allowed; }
        .field-error { display: block; margin-top: 5px; color: #a63227; font: 0.8rem Arial, sans-serif; }
        .field-error[hidden] { display: none; }

        .saved-profile {
            margin: 20px 0;
            padding: 18px;
            border: 1px solid #d7dfce;
            border-radius: 10px;
            background: #f8fbf5;
        }

        .saved-profile-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }

        .saved-profile-title {
            margin: 0;
            color: #35452b;
            font-size: 0.9rem;
            text-transform: uppercase;
        }

        .profile-edit-btn {
            padding: 8px 14px;
            border: 1px solid var(--sage-green);
            border-radius: 6px;
            background: #fff;
            color: #52653b;
            font: inherit;
            font-weight: bold;
            cursor: pointer;
        }

        .profile-edit-btn:hover {
            background: #edf3e7;
        }

        .saved-profile-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
        }

        .saved-profile-item {
            min-width: 0;
            padding: 10px 12px;
            border-radius: 7px;
            background: #fff;
        }

        .saved-profile-item span {
            display: block;
            margin-bottom: 4px;
            color: #687260;
            font-size: 0.68rem;
            font-weight: bold;
            text-transform: uppercase;
        }

        .saved-profile-item strong {
            display: block;
            color: #263321;
            font-size: 0.85rem;
            overflow-wrap: anywhere;
        }

        .profile-fields-collapsed {
            display: none;
        }

        #hamburgerBtn.hamburger-btn {
            color: #2d5016 !important;
        }

        @media (max-width: 768px) {
    #main {
        margin-left: 0;
        width: 100%;
    }
}
    </style>
</head>
<body>

<?php 
    include 'user_sidebar.php'; 
?>

<div id="main">
    <div class="form-card">
        <h2>MATERNAL REGISTRATION</h2>

        <?php if ($statusMessage !== ''): ?>
            <div class="form-notification<?php echo $statusIsError ? ' error' : ''; ?>" role="<?php echo $statusIsError ? 'alert' : 'status'; ?>">
                <i class="fa <?php echo $statusIsError ? 'fa-circle-exclamation' : 'fa-circle-check'; ?>" aria-hidden="true"></i>
                <span><?php echo htmlspecialchars($statusMessage, ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
        <?php endif; ?>
        <?php if (!$pregnancyStatusSchemaReady): ?>
            <div class="form-notification error" role="alert">
                <span>
                    <?php if ($pregnancyStatusLookupError): ?>
                        A system error occurred while checking your pregnancy status. Please try again later or contact the administrator.
                    <?php else: ?>
                        Pregnancy tracking is not set up yet. Ask the administrator to run <code>database_maternal_pregnancy_status.sql</code>.
                    <?php endif; ?>
                </span>
            </div>
        <?php elseif ($activePregnancy): ?>
            <div class="form-notification error" role="status">
                <span>You already have a pregnancy record <?php echo $activePregnancy['status'] === 'Pending' ? 'awaiting review' : 'marked Active'; ?>. You cannot register another pregnancy yet. After an administrator or health worker confirms the delivery, this record will be marked Completed and you can register again.</span>
            </div>
        <?php endif; ?>
        <!-- FIX 1: Ayusin ang form tag mula sa '<<form' patungong '<form' -->
        <form method="POST" action="admin/save_maternal.php">
            
            <!-- FIX 2: I-secure na mapapasa ang status na 'Pending' papunta sa backend processing -->
            <input type="hidden" name="status" value="Pending">

            <?php if ($hasMaternalProfile): ?>
                <section class="saved-profile" aria-labelledby="savedProfileTitle">
                    <div class="saved-profile-header">
                        <h3 class="saved-profile-title" id="savedProfileTitle">Saved personal & family information</h3>
                        <button type="button" class="profile-edit-btn" id="toggleProfileEdit" aria-expanded="false" aria-controls="maternalProfileFields">Edit</button>
                    </div>
                    <div class="saved-profile-grid">
                        <div class="saved-profile-item"><span>Family serial number</span><strong><?php echo $escapeValue($maternalDefaults['family_serial'] ?? '') ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Patient name</span><strong><?php echo $escapeValue($patientFullName) ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Date of birth</span><strong><?php echo $escapeValue($maternalDefaults['dob'] ?? '') ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Blood type</span><strong><?php echo $escapeValue($maternalDefaults['blood_type'] ?? '') ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Address</span><strong><?php echo $escapeValue(implode(', ', array_filter([
                            $maternalDefaults['street'] ?? '',
                            $maternalDefaults['barangay'] ?? '',
                            $maternalDefaults['municipality'] ?? '',
                            $maternalDefaults['province'] ?? '',
                        ], static function ($value) {
                            return trim((string) $value) !== '';
                        }))) ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Spouse</span><strong><?php echo $escapeValue($spouseFullName) ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Highest education</span><strong><?php echo $escapeValue($maternalDefaults['highest_educ'] ?? '') ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Occupation</span><strong><?php echo $escapeValue($maternalDefaults['occupation'] ?? '') ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>Contact number</span><strong><?php echo $escapeValue($maternalDefaults['contact'] ?? '') ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>PHIC category</span><strong><?php echo $escapeValue($maternalDefaults['phic_cat'] ?? '') ?: 'Not provided'; ?></strong></div>
                        <div class="saved-profile-item"><span>PhilHealth number</span><strong><?php echo $escapeValue($maternalDefaults['philhealth_no'] ?? '') ?: 'Not provided'; ?></strong></div>
                    </div>
                </section>
            <?php endif; ?>

            <div id="maternalProfileFields"<?php echo $hasMaternalProfile ? ' class="profile-fields-collapsed" hidden' : ''; ?>>
            <div class="form-group" style="width: 250px; margin-bottom: 20px;">
                <label>FAMILY SERIAL NUMBER:</label>
                <input type="text" name="family_serial" value="<?php echo $escapeValue($maternalDefaults['family_serial'] ?? ''); ?>">
            </div>

            <div class="section-header">PATIENT PERSONAL INFORMATION</div>

            <div class="row">
                <div class="form-group" style="flex: 1.5;">
                    <label>LAST NAME:</label>
                    <input type="text" name="client_lname" value="<?php echo $escapeValue($maternalDefaults['client_lname'] ?? ''); ?>" data-required="true"<?php echo $hasMaternalProfile ? '' : ' required'; ?>>
                </div>
                <div class="form-group" style="flex: 1.5;">
                    <label>FIRST NAME:</label>
                    <input type="text" name="client_fname" value="<?php echo $escapeValue($maternalDefaults['client_fname'] ?? ''); ?>" data-required="true"<?php echo $hasMaternalProfile ? '' : ' required'; ?>>
                </div>
                <div class="form-group" style="flex: 0.8;">
                    <label>MIDDLE INITIAL:</label>
                    <input type="text" name="client_mi" value="<?php echo $escapeValue($maternalDefaults['client_mi'] ?? ''); ?>" maxlength="2">
                </div>
                <div class="form-group" style="flex: 0.5;">
                    <label>EXT. (Jr/Sr):</label>
                    <input type="text" name="client_ext" value="<?php echo $escapeValue($maternalDefaults['client_ext'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label>DATE OF BIRTH:</label>
                    <input type="date" name="dob" id="dob" value="<?php echo $escapeValue($maternalDefaults['dob'] ?? ''); ?>">
                    <small id="dobValidationMessage" class="field-error" aria-live="polite" hidden>The birth year cannot be the current year.</small>
                </div>
                <div class="form-group" style="flex: 0.3;">
                    <label>AGE:</label>
                    <input type="text" name="age" id="age" readonly>
                </div>
                <div class="form-group">
                    <label>BLOOD TYPE:</label>
                    <select name="blood_type" class="table-select">
                        <option value="">--</option>
                        <?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bloodType): ?>
                            <option value="<?php echo $bloodType; ?>" <?php echo ($maternalDefaults['blood_type'] ?? '') === $bloodType ? 'selected' : ''; ?>><?php echo $bloodType; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="section-header">HEALTH & CONTACT INFORMATION</div>
            <div class="row">
                <div class="form-group">
                    <label>HIGHEST EDUC:</label>
                    <input type="text" name="highest_educ" value="<?php echo $escapeValue($maternalDefaults['highest_educ'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label>OCCUPATION:</label>
                    <input type="text" name="occupation" value="<?php echo $escapeValue($maternalDefaults['occupation'] ?? ''); ?>">
                </div>
            </div>
            <div class="row">
                <div class="form-group">
                    <label>CONTACT NUMBER:</label>
                    <div class="phone-field">
                        <select id="countrySelect" class="phone-country-select" name="contact_country" aria-label="Choose country">
                            <option value="PH" data-flag="🇵🇭" data-code="+63" data-pattern="^9\\d{9}$" selected>🇵🇭 +63</option>
                            <option value="US" data-flag="🇺🇸" data-code="+1" data-pattern="^\\d{10}$">🇺🇸 +1</option>
                            <option value="UK" data-flag="🇬🇧" data-code="+44" data-pattern="^\\d{10,11}$">🇬🇧 +44</option>
                            <option value="AU" data-flag="🇦🇺" data-code="+61" data-pattern="^\\d{9}$">🇦🇺 +61</option>
                        </select>
                        <input id="contactInput" class="phone-input" type="tel" name="contact" value="<?php echo $escapeValue($maternalDefaults['contact'] ?? ''); ?>" data-required="true"<?php echo $hasMaternalProfile ? '' : ' required'; ?> inputmode="numeric" maxlength="11" pattern="^9\d{9}$" placeholder="9123456789" title="Enter the 10-digit number after +63">
                    </div>
                    <small class="field-hint" id="contactHint">Enter 10 digits after +63 (e.g. 9123456789)</small>
                </div>
                <div class="form-group">
                    <label>PHIC CAT:</label>
                    <input type="text" name="phic_cat" value="<?php echo $escapeValue($maternalDefaults['phic_cat'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label>PHILHEALTH #:</label>
                    <input type="text" name="philhealth" value="<?php echo $escapeValue($maternalDefaults['philhealth_no'] ?? ''); ?>">
                </div>
            </div>

            <div class="section-header">ADDRESS & SPOUSE INFORMATION</div>
            
            <div class="row">
                <div class="form-group" style="flex: 1.5;">
                    <label>SPOUSE LAST NAME:</label>
                    <input type="text" name="spouse_lname" value="<?php echo $escapeValue($maternalDefaults['spouse_lname'] ?? ''); ?>">
                </div>
                <div class="form-group" style="flex: 1.5;">
                    <label>SPOUSE FIRST NAME:</label>
                    <input type="text" name="spouse_fname" value="<?php echo $escapeValue($maternalDefaults['spouse_fname'] ?? ''); ?>">
                </div>
                <div class="form-group" style="flex: 0.5;">
                    <label>MIDDLE INITIAL:</label>
                    <input type="text" name="spouse_mi" value="<?php echo $escapeValue($maternalDefaults['spouse_mi'] ?? ''); ?>" maxlength="2">
                </div>
                <div class="form-group" style="flex: 0.5;">
                    <label>EXT. (Jr/Sr):</label>
                    <input type="text" name="spouse_ext" value="<?php echo $escapeValue($maternalDefaults['spouse_ext'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label>DATE OF BIRTH:</label>
                    <input type="date" name="spouse_dob" value="<?php echo $escapeValue($maternalDefaults['spouse_dob'] ?? ''); ?>">
                </div>
                <div class="form-group">
                    <label>BLOOD TYPE:</label>
                    <select name="spouse_blood" class="table-select">
                        <option value="">--</option>
                        <?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bloodType): ?>
                            <option value="<?php echo $bloodType; ?>" <?php echo ($maternalDefaults['spouse_blood'] ?? '') === $bloodType ? 'selected' : ''; ?>><?php echo $bloodType; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="row">
                <div class="form-group" style="flex: 1.5;">
                    <label>ADDRESS: (NUMBER, STREET, PUROK)</label>
                    <input type="text" name="street" value="<?php echo $escapeValue($maternalDefaults['street'] ?? ''); ?>">
                </div>
                <div class="form-group"><label>BARANGAY:</label><input type="text" name="barangay" value="<?php echo $escapeValue($maternalDefaults['barangay'] ?? 'Alawihao'); ?>"></div>
                <div class="form-group"><label>MUNICIPALITY:</label><input type="text" name="municipality" value="<?php echo $escapeValue($maternalDefaults['municipality'] ?? 'Daet'); ?>"></div>
                <div class="form-group"><label>PROVINCE:</label><input type="text" name="province" value="<?php echo $escapeValue($maternalDefaults['province'] ?? 'Camarines Norte'); ?>"></div>
            </div>
            </div>

            <div class="section-header">PREGNANCY & HEALTH DETAILS</div>

            <div class="row">
                <div class="form-group">
                    <label>LAST MENSTRUAL PERIOD:</label>
                    <input type="date" name="lmp">
                </div>
            </div>

            <div class="row">
                <div class="form-group"><label>AVERAGE MONTHLY INCOME:</label><input type="text" name="income"></div>
            </div>

            <div class="row">
                <div class="form-group"><label>NO. OF LIVING CHILDREN:</label><input type="number" name="living_children"></div>
                <div class="form-group" style="flex: 2;">
                    <label>BIRTH PLAN (FACILITY):</label>
                    <div style="display: flex; gap: 20px; padding-top: 5px;">
                        <label style="font-weight:normal; font-size:0.8rem;"><input type="radio" name="plan" value="Hospital"> HOSPITAL</label>
                        <label style="font-weight:normal; font-size:0.8rem;"><input type="radio" name="plan" value="RHU"> RHU</label>
                        <label style="font-weight:normal; font-size:0.8rem;"><input type="radio" name="plan" value="Lying-in"> LYING-IN CLINIC</label>
                    </div>
                </div>
            </div>

            <div class="section-header">KARANASAN SA MGA NAUNANG PAGBUBUNTIS AT PANGANGANAK</div>
            <div class="form-group" style="width: 300px; margin-bottom: 15px;">
                <label>ILANG BESES NA NANGANAK: (DROPDOWN)</label>
                <select id="num_preg" name="num_preg" class="table-select">
                    <option value="0">0</option>
                    <?php for($i=1; $i<=6; $i++) echo "<option value='$i'>$i</option>"; ?>
                </select>
            </div>

            <div class="history-container">
                <table>
                    <thead>
                        <tr>
                            <th>FIELD</th>
                            <?php for($i=1; $i<=6; $i++) echo "<th>$i</th>"; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="row-label">DATE OF DELIVERY:</td>
                            <?php for($i=1; $i<=6; $i++) echo "<td><input type='date' name='h_date[]' class='col-$i' disabled style='width:90%; border:1px solid #eaddca;'></td>"; ?>
                        </tr>
                        <tr>
                            <td class="row-label">TYPE OF DELIVERY:</td>
                            <?php for($i=1; $i<=6; $i++): ?>
                                <td>
                                    <select name="h_type[]" class="table-select col-<?php echo $i; ?>" disabled>
                                        <option value="">--</option>
                                        <option value="Normal">Normal</option>
                                        <option value="Cesarean">Cesarean</option>
                                    </select>
                                </td>
                            <?php endfor; ?>
                        </tr>
                        <tr>
                            <td class="row-label">BIRTH OUTCOME:</td>
                            <?php for($i=1; $i<=6; $i++): ?>
                                <td>
                                    <select name="h_outcome[]" class="table-select col-<?php echo $i; ?>" disabled>
                                        <option value="">--</option>
                                        <option value="Alive">Alive (Buhay)</option>
                                        <option value="Miscarriage">Miscarriage (Nakunan)</option>
                                        <option value="Stillbirth">Stillbirth</option>
                                    </select>
                                </td>
                            <?php endfor; ?>
                        </tr>
                        <tr>
                            <td class="row-label">NO. OF CHILDREN DELIVERED:</td>
                            <?php for($i=1; $i<=6; $i++): ?>
                                <td>
                                    <select name="h_child_count[]" class="table-select col-<?php echo $i; ?> child-count-select" data-col="<?php echo $i; ?>" disabled>
                                        <option value="">--</option>
                                        <option value="Single">Single</option>
                                        <option value="Twins">Twins</option>
                                        <option value="Multiple">Multiple</option>
                                    </select>
                                    <input type="number" name="h_multiple_no[]" placeholder="Qty" class="multiple-count count-box-<?php echo $i; ?>" title="Ilan ang nailabas?">
                                </td>
                            <?php endfor; ?>
                        </tr>
                    </tbody>
                </table>
            </div>

            <button type="submit" class="reg-btn" <?php echo (!$pregnancyStatusSchemaReady || $activePregnancy) ? 'disabled' : ''; ?>>Confirm Registration</button>
        </form>
    </div>

</div>

<?php include 'admin/footer.php'; ?>

<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Age Calculation
        const dobInput = document.getElementById('dob');
        if (dobInput) {
            const dobValidationMessage = document.getElementById('dobValidationMessage');
            const validateDobYear = function() {
                const hasCurrentYear = dobInput.value && Number(dobInput.value.slice(0, 4)) >= new Date().getFullYear();
                const profileFieldsHidden = dobInput.closest('[hidden]') !== null;
                dobInput.setCustomValidity(hasCurrentYear && !profileFieldsHidden ? 'The birth year cannot be the current year.' : '');
                dobValidationMessage.hidden = !hasCurrentYear || profileFieldsHidden;
            };
            dobInput.addEventListener('input', validateDobYear);
            dobInput.addEventListener('change', function() {
                validateDobYear();
                const birthDate = new Date(this.value);
                const today = new Date();
                let age = today.getFullYear() - birthDate.getFullYear();
                if (today.getMonth() < birthDate.getMonth() || (today.getMonth() === birthDate.getMonth() && today.getDate() < birthDate.getDate())) age--;
                document.getElementById('age').value = this.value && Number.isFinite(age) ? age : '';
            });
            if (dobInput.value) {
                const birthDate = new Date(dobInput.value);
                const today = new Date();
                let age = today.getFullYear() - birthDate.getFullYear();
                if (today.getMonth() < birthDate.getMonth() || (today.getMonth() === birthDate.getMonth() && today.getDate() < birthDate.getDate())) age--;
                document.getElementById('age').value = Number.isFinite(age) ? age : '';
            }
        }

        const profileFields = document.getElementById('maternalProfileFields');
        const profileEditButton = document.getElementById('toggleProfileEdit');
        if (profileFields && profileEditButton) {
            const requiredProfileFields = profileFields.querySelectorAll('[data-required="true"]');
            requiredProfileFields.forEach(function(field) {
                field.removeAttribute('required');
            });

            profileEditButton.addEventListener('click', function() {
                const isEditing = this.getAttribute('aria-expanded') === 'true';
                this.setAttribute('aria-expanded', String(!isEditing));
                this.textContent = isEditing ? 'Edit' : 'Done editing';
                profileFields.hidden = isEditing;
                profileFields.classList.toggle('profile-fields-collapsed', isEditing);
                dobInput.dispatchEvent(new Event('input'));

                requiredProfileFields.forEach(function(field) {
                    if (isEditing) {
                        field.removeAttribute('required');
                    } else {
                        field.setAttribute('required', '');
                    }
                });
            });
        }

        const countrySelect = document.getElementById('countrySelect');
        const contactInput = document.getElementById('contactInput');
        const contactHint = document.getElementById('contactHint');

        if (countrySelect && contactInput) {
            const countryRules = {
                PH: { maxLength: 10, pattern: /^9\d{9}$/, hint: 'Enter 10 digits after +63 (e.g. 9123456789)', placeholder: 'e.g. 9123456789' },
                US: { maxLength: 10, pattern: /^\d{10}$/, hint: 'US format: 10-digit number', placeholder: 'e.g. 5551234567' },
                UK: { maxLength: 11, pattern: /^\d{10,11}$/, hint: 'UK format: 10-11 digits', placeholder: 'e.g. 7123456789' },
                AU: { maxLength: 9, pattern: /^\d{9}$/, hint: 'Australia format: 9-digit number', placeholder: 'e.g. 412345678' }
            };

            function applyCountryRules() {
                const country = countrySelect.value;
                const rule = countryRules[country] || countryRules.PH;

                contactInput.maxLength = rule.maxLength + (country === 'PH' ? 1 : 0);
                contactInput.placeholder = rule.placeholder;
                contactInput.setAttribute('pattern', rule.pattern.source);
                contactInput.setAttribute('title', 'Enter a valid ' + country + ' phone number.');
                contactHint.textContent = rule.hint;

                let digits = contactInput.value.replace(/\D/g, '');
                if (country === 'PH' && digits.startsWith('63') && digits.length === 12) digits = digits.slice(2);
                if (country === 'PH' && digits.startsWith('0') && digits.length === 11) digits = digits.slice(1);
                contactInput.value = digits.slice(0, rule.maxLength);
                contactInput.setCustomValidity('');
            }

            countrySelect.addEventListener('change', applyCountryRules);

            contactInput.addEventListener('input', function() {
                const country = countrySelect.value;
                const rule = countryRules[country] || countryRules.PH;
                let digits = this.value.replace(/\D/g, '');

                if (country === 'PH') {
                    if (digits.startsWith('63') && digits.length === 12) digits = digits.slice(2);
                    if (digits.startsWith('0') && digits.length > 1) digits = digits.slice(1);
                    digits = digits.slice(0, rule.maxLength);
                } else {
                    digits = digits.slice(0, rule.maxLength);
                }

                this.value = digits;
            });

            contactInput.addEventListener('blur', function() {
                const country = countrySelect.value;
                const rule = countryRules[country] || countryRules.PH;
                const trimmed = this.value.trim();

                if (trimmed && !rule.pattern.test(trimmed)) {
                    this.setCustomValidity('Please enter a valid ' + country + ' phone number.');
                } else {
                    this.setCustomValidity('');
                }
            });

            applyCountryRules();
        }

        // Dynamic Table Columns
        const numPreg = document.getElementById('num_preg');
        if (numPreg) {
            numPreg.addEventListener('change', function() {
                let val = parseInt(this.value);
                for(let i=1; i<=6; i++) {
                    let inputs = document.querySelectorAll('.col-' + i);
                    let countBox = document.querySelector('.count-box-' + i);
                    
                    inputs.forEach(el => {
                        el.disabled = (i > val);
                        el.style.background = (i > val) ? "#f0f0f0" : "#fff";
                    });
                    
                    if (i > val && countBox) {
                        countBox.style.display = 'none';
                        countBox.value = '';
                    }
                }
            });
        }

        // Show/Hide Multiple Child Qty Box
        document.querySelectorAll('.child-count-select').forEach(select => {
            select.addEventListener('change', function() {
                let colNum = this.getAttribute('data-col');
                let countBox = document.querySelector('.count-box-' + colNum);
                if (countBox) {
                    if (this.value === 'Multiple') {
                        countBox.style.display = 'inline-block';
                    } else {
                        countBox.style.display = 'none';
                        countBox.value = '';
                    }
                }
            });
        });
    });
</script>
</body>
</html>