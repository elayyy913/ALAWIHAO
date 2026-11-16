<?php
session_start();
include 'db_connect.php';
require_once 'profile_picture_helpers.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user_id'];
$message = "";
$deactivationNotice = [
    'invalid_request' => ['error', 'Invalid deactivation request. Please try again.'],
    'incorrect_password' => ['error', 'Incorrect password. Your account was not deactivated.'],
    'account_not_active' => ['error', 'Your account is not active.'],
    'schema_required' => ['error', 'Account deactivation is not configured yet. Please contact the system administrator.'],
    'deactivation_failed' => ['error', 'Could not deactivate your account. Please try again.'],
][$_GET['deactivation'] ?? ''] ?? null;
$account_deactivation_csrf = $_SESSION['account_deactivation_csrf'] ??= bin2hex(random_bytes(32));
$profile_picture_csrf_token = $_SESSION['profile_picture_csrf_token'] ??= bin2hex(random_bytes(32));
$profile_picture_message = $_SESSION['profile_picture_message'] ?? '';
$profile_picture_message_type = $_SESSION['profile_picture_message_type'] ?? 'success';
unset($_SESSION['profile_picture_message'], $_SESSION['profile_picture_message_type']);

// 1. Fetch current user data using 'id'
$sql = "SELECT * FROM users WHERE id = '$user_id'";
$result = $conn->query($sql);
$user = $result->fetch_assoc();

// 2. Handle Profile Info Update
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_profile'])) {
    $current_password = $_POST['current_password'] ?? '';
    $stored_password = (string)($user['password'] ?? '');
    $password_matches = $current_password !== '' && $stored_password !== '' && (
        password_verify($current_password, $stored_password)
        || hash_equals($stored_password, $current_password)
    );

    if (!$password_matches) {
        $message = "<div class='alert error'>Incorrect current password. No changes were saved.</div>";
    } else {
        $first_name = mysqli_real_escape_string($conn, $_POST['first_name'] ?? '');
        $last_name = mysqli_real_escape_string($conn, $_POST['last_name'] ?? '');
        $email = mysqli_real_escape_string($conn, $_POST['email'] ?? '');
        $contact = mysqli_real_escape_string($conn, $_POST['contact'] ?? '');
        $address = mysqli_real_escape_string($conn, $_POST['address'] ?? '');

        $update_sql = "UPDATE users SET
                    first_name='$first_name', 
                    last_name='$last_name', 
                    email='$email', 
                    contact_number='$contact', 
                    address='$address' 
                   WHERE id='$user_id'";

        if ($conn->query($update_sql) === TRUE) {
            $message = "<div class='alert success'>Profile updated successfully!</div>";
            $result = $conn->query("SELECT * FROM users WHERE id = '$user_id'");
            $user = $result->fetch_assoc();
        } else {
            $message = "<div class='alert error'>Update failed: " . $conn->error . "</div>";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fil">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account Settings & Profile | Alawihao Health Center</title>
    <link rel="stylesheet" href="profile_picture.css">
    <style>
        :root {
            --green: #2d5016;
            --accent: #5a7c3a;
            --light: #8fbf5a;
            --bg: #f8fffb;
            --white: #ffffff;
            --text: #333333;
            --muted: #666666;
            --sidebar-width: 260px;
            --border-color: #edf2ed;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Segoe UI', sans-serif; background: var(--bg); color: var(--text); }

        /* PROGRESS BAR */
        .progress-bar {
            position: fixed;
            top: 0;
            left: 0;
            height: 4px;
            background: var(--light);
            width: 0%;
            z-index: 9999;
            transition: width 0.1s;
        }

        /* SIDEBAR CONTAINER */
        .sidebar-container {
            width: var(--sidebar-width) !important;
            min-width: var(--sidebar-width) !important;
            height: 100vh;
            position: fixed;
            top: 0;
            left: 0;
            z-index: 300;
            overflow-y: auto;
            transition: transform 0.3s ease;
        }
        body.sidebar-closed .sidebar-container {
            transform: translateX(-100%);
        }

        /* TOPBAR */
        .topbar {
            background: var(--white);
            border-bottom: 3px solid var(--green);
            padding: 12px 20px;
            display: flex;
            align-items: center;
            gap: 15px;
            position: sticky;
            top: 0;
            z-index: 200;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            margin-left: var(--sidebar-width);
            width: calc(100% - var(--sidebar-width));
            transition: margin-left 0.3s ease, width 0.3s ease;
        }
        body.sidebar-closed .topbar {
            margin-left: 0;
            width: 100%;
        }

        .topbar-brand {
            display: flex;
            align-items: center;
            gap: 15px;
            min-width: 0;
            flex-shrink: 0;
        }

        .topbar .hamburger-btn {
            position: static;
            background: none;
            border: none;
            cursor: pointer;
            color: var(--green);
            font-size: 1.4rem;
            padding: 6px 10px;
            border-radius: 6px;
            transition: background 0.2s;
            display: none;
            flex-shrink: 0;
        }
        body.sidebar-closed .topbar .hamburger-btn { display: inline-flex; align-items: center; justify-content: center; }
        .topbar .hamburger-btn:hover { background: #f0f4f0; }

        .topbar img {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid var(--green);
            flex-shrink: 0;
        }

        .topbar .logo-text { display: flex; flex-direction: column; }
        .topbar .logo-text span { font-size: 0.78rem; color: var(--muted); font-weight: 500; letter-spacing: 0.5px; }
        .topbar .logo-text strong { font-size: 1.15rem; color: var(--green); font-weight: 700; }

        /* MAIN CONTENT */
        #main {
            margin-left: var(--sidebar-width);
            width: calc(100% - var(--sidebar-width));
            transition: margin-left 0.3s ease, width 0.3s ease;
            padding: 30px 24px 60px;
            display: flex;
            flex-direction: column;
            align-items: center;
            min-height: calc(100vh - 70px);
        }
        body.sidebar-closed #main {
            margin-left: 0;
            width: 100%;
        }

        /* CARDS CONTAINER */
        .settings-container {
            width: 100%;
            max-width: 700px;
            display: flex;
            flex-direction: column;
            gap: 25px;
        }

        .settings-card { 
            background: var(--white); 
            width: 100%; 
            padding: 35px 40px; 
            border-radius: 20px; 
            box-shadow: 0 4px 15px rgba(0,0,0,0.06); 
            border: 1px solid #eef2ee;
        }

        .profile-card-header {
            border-top: 6px solid var(--green);
            margin-top: 0;
        }

        .settings-section-title {
            font-size: 0.9rem;
            font-weight: 700;
            color: var(--green);
            margin-bottom: 20px;
            padding-bottom: 8px;
            border-bottom: 2px solid var(--border-color);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .form-group { margin-bottom: 20px; }
        label { display: block; margin-bottom: 6px; font-weight: 600; color: var(--green); font-size: 0.95rem; }
        .info-value { font-size: 1.05rem; color: #333; padding: 8px 0; border-bottom: 1px solid var(--border-color); margin-bottom: 5px; }
        
        .edit-input, .settings-input { 
            width: 100%; 
            padding: 12px; 
            border: 1px solid #ccc; 
            border-radius: 8px; 
            box-sizing: border-box; 
            font-family: inherit; 
            font-size: 1rem; 
            transition: border-color 0.2s; 
        }
        .edit-input { display: none; }
        .edit-input:focus, .settings-input:focus { outline: none; border-color: var(--green); }

        .button-group { display: flex; gap: 12px; margin-top: 25px; }
        .btn { padding: 12px 25px; border-radius: 8px; cursor: pointer; font-weight: 600; border: none; transition: 0.2s; text-align: center; font-size: 1rem; }
        .btn-edit { background: var(--green); color: white; flex: 1; }
        .btn-edit:hover { background: var(--accent); }
        .btn-save { background: var(--accent); color: white; flex: 1; display: none; }
        .btn-save:hover { background: var(--green); }
        .btn-cancel { background: #e2e8f0; color: #475569; flex: 1; display: none; }
        .btn-cancel:hover { background: #cbd5e1; }
        
        .btn-primary-action { background: var(--green); color: white; width: 100%; }
        .btn-primary-action:hover { background: var(--accent); }

        /* Danger Zone Styles */
        .danger-card { border: 1px solid #FED7D7; background-color: #FFF5F5; }
        .danger-title { color: #E53E3E; border-bottom: 2px solid #FED7D7; }
        .danger-text { font-size: 0.9rem; color: #718096; margin-bottom: 20px; line-height: 1.5; }
        .btn-danger { background-color: #E53E3E; color: #FFFFFF; width: 100%; }
        .btn-danger:hover { background-color: #C53030; }

        .alert { padding: 12px; border-radius: 8px; margin-bottom: 20px; text-align: center; font-weight: 500; }
        .success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

        .modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,.5); display: none; justify-content: center; align-items: center; z-index: 9999; backdrop-filter: blur(3px); padding: 20px; }
        .modal-box { background: var(--white); padding: 30px; border-radius: 12px; width: 100%; max-width: 400px; box-shadow: 0 10px 25px rgba(0,0,0,.15); border-top: 5px solid var(--green); }
        .modal-title { font-size: 1.1rem; font-weight: 700; color: var(--green); margin-bottom: 10px; }
        .modal-desc { font-size: .9rem; color: #666; margin-bottom: 20px; }
        .modal-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 20px; }
        .modal-cancel { background: #e2e8f0; color: #334155; padding: 8px 16px; border-radius: 6px; border: none; font-weight: 600; cursor: pointer; }

    </style>
</head>
<body>

<div id="progressBar" class="progress-bar"></div>

<div class="sidebar-container">
    <?php include 'user_sidebar.php'; ?>
</div>

<div class="topbar">
    <button class="hamburger-btn" onclick="toggleSidebar()" title="Toggle Sidebar"><i class="fa fa-bars"></i></button>
    <img src="images/logo.jpg" alt="Brgy Logo">
    <div class="logo-text">
        <span>Barangay Alawihao Health Center</span>
        <strong>ALAWIHAO HEALTH HUB</strong>
    </div>
</div>

<div id="securityModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="securityModalTitle">
    <div class="modal-box">
        <div class="modal-title" id="securityModalTitle"><i class="fa fa-lock"></i> Security Verification</div>
        <div class="modal-desc">Enter your current password to edit your profile.</div>
        <input type="password" id="modalPasswordInput" class="settings-input" placeholder="Enter current password" autocomplete="current-password">
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="closeSecurityModal()">Cancel</button>
            <button type="button" class="btn btn-primary-action" style="width:auto" onclick="continueWithPassword()">Continue</button>
        </div>
    </div>
</div>

<div id="main">
    <div class="settings-container">
        
        <?php echo $message; ?>
        <?php if ($deactivationNotice): ?>
            <div class="alert <?php echo $deactivationNotice[0]; ?>"><?php echo htmlspecialchars($deactivationNotice[1], ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if ($profile_picture_message !== ''): ?>
            <div class="alert <?php echo $profile_picture_message_type === 'error' ? 'error' : 'success'; ?>">
                <?php echo htmlspecialchars($profile_picture_message, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="settings-card">
            <div class="settings-section-title"><i class="fa fa-camera"></i> Profile Picture</div>
            <form action="admin/update_profile_picture.php" method="POST" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($profile_picture_csrf_token, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="form-group">
                    <label for="picture_current_password">Current Password</label>
                    <input type="password" id="picture_current_password" name="current_password" class="settings-input" autocomplete="current-password" required>
                </div>
                <?php $profile_picture_url = profilePictureUrl($user['profile_picture'] ?? ''); ?>
                <?php if ($profile_picture_url !== ''): ?>
                    <img src="<?php echo htmlspecialchars($profile_picture_url, ENT_QUOTES, 'UTF-8'); ?>" alt="Current profile picture" class="profile-avatar" style="width: 84px; height: 84px; margin-bottom: 14px;">
                <?php else: ?>
                    <span class="profile-avatar profile-avatar-fallback" aria-hidden="true" style="width: 84px; height: 84px; margin-bottom: 14px;"><?php echo htmlspecialchars(strtoupper(substr($user['first_name'] ?? 'U', 0, 1)), ENT_QUOTES, 'UTF-8'); ?></span>
                <?php endif; ?>
                <div class="form-group">
                    <label for="profile_picture">Choose a profile picture (JPG, PNG, or WEBP; max 5MB)</label>
                    <input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png,image/webp" required>
                </div>
                <button type="submit" class="btn btn-primary-action"><i class="fa fa-upload"></i> Upload Picture</button>
            </form>
        </div>

        <!-- 1. MY PROFILE SECTION -->
        <div class="settings-card profile-card-header">
            <div class="settings-section-title"><i class="fa fa-user-circle"></i> My Profile Information</div>
            <form id="profileForm" method="POST">
                <div class="form-group">
                    <label>First Name</label>
                    <div class="info-value"><?php echo htmlspecialchars($user['first_name'] ?? ''); ?></div>
                    <input type="text" name="first_name" class="edit-input" value="<?php echo htmlspecialchars($user['first_name'] ?? ''); ?>">
                </div>

                <div class="form-group">
                    <label>Last Name</label>
                    <div class="info-value"><?php echo htmlspecialchars($user['last_name'] ?? ''); ?></div>
                    <input type="text" name="last_name" class="edit-input" value="<?php echo htmlspecialchars($user['last_name'] ?? ''); ?>">
                </div>

                <div class="form-group">
                    <label>Email Address</label>
                    <div class="info-value"><?php echo htmlspecialchars($user['email'] ?? ''); ?></div>
                    <input type="email" name="email" class="edit-input" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>">
                </div>

                <div class="form-group">
                    <label>Contact Number</label>
                    <div class="info-value"><?php echo htmlspecialchars($user['contact_number'] ?? 'Not set'); ?></div>
                    <input type="text" name="contact" class="edit-input" value="<?php echo htmlspecialchars($user['contact_number'] ?? ''); ?>">
                </div>

                <div class="form-group">
                    <label>Home Address</label>
                    <div class="info-value"><?php echo htmlspecialchars($user['address'] ?? 'Not set'); ?></div>
                    <input type="text" name="address" class="edit-input" value="<?php echo htmlspecialchars($user['address'] ?? ''); ?>">
                </div>

                <input type="hidden" name="current_password" id="profile_current_password">

                <div class="button-group">
                    <button type="button" id="editBtn" class="btn btn-edit" onclick="openSecurityModal()"><i class="fa fa-pen-to-square"></i> Edit Profile</button>
                    <button type="submit" name="update_profile" id="saveBtn" class="btn btn-save"><i class="fa fa-check"></i> Save Changes</button>
                    <button type="button" id="cancelBtn" class="btn btn-cancel" onclick="toggleEdit(false)"><i class="fa fa-xmark"></i> Cancel</button>
                </div>
            </form>
        </div>

        <!-- 2. SECURITY SECTION -->
        <div class="settings-card">
            <form action="update_settings.php" method="POST">
                <div class="settings-section-title"><i class="fa fa-shield-halved"></i> Security Credentials</div>

                <div class="form-group">
                    <label for="current_password">Current Password</label>
                    <input type="password" id="current_password" name="current_password" class="settings-input" placeholder="Enter your current password to continue" autocomplete="current-password" required>
                </div>

                <div class="form-group">
                    <label for="new_password">New Password</label>
                    <input type="password" id="new_password" name="new_password" class="settings-input" placeholder="Leave blank if you don't wish to change">
                </div>

                <div style="margin-top: 25px;">
                    <button type="submit" class="btn btn-primary-action">Save Security Settings</button>
                </div>
            </form>
        </div>

        <!-- 3. DANGER ZONE SECTION -->
        <div class="settings-card danger-card">
            <div class="settings-section-title danger-title"><i class="fa fa-triangle-exclamation"></i> Danger Zone</div>
            <p class="danger-text">Temporarily deactivate your account to stop access. You can sign in again with your password to reactivate it. Deleting your account permanently removes it.</p>

            <form action="deactivate_account.php" method="POST"
                data-confirm-title="Deactivate your account?"
                data-confirm="Your account will be temporarily disabled. Sign in again with your password whenever you want to reactivate it."
                data-confirm-label="Deactivate account">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($account_deactivation_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="form-group">
                    <label for="deactivate_password">Enter Password to Confirm Deactivation</label>
                    <input type="password" id="deactivate_password" name="confirm_password" class="settings-input" autocomplete="current-password" required>
                </div>
                <button type="submit" class="btn btn-primary-action">Deactivate My Account</button>
            </form>

            <hr style="border:0; border-top:1px solid #FED7D7; margin:24px 0;">
            <p class="danger-text">Deleting is permanent and cannot be undone.</p>
            
            <form action="delete_account.php" method="POST"
                data-confirm-title="Delete your account?"
                data-confirm="Are you sure you want to permanently delete your account? This action cannot be undone."
                data-confirm-label="Delete account">
                <div class="form-group">
                    <label for="delete_password" style="color: #E53E3E;">Enter Password to Confirm Deletion</label>
                    <input type="password" id="delete_password" name="delete_password" class="settings-input" placeholder="Type your password here" required style="border-color: #FEB2B2;">
                </div>
                <button type="submit" class="btn btn-danger">Delete My Account</button>
            </form>
        </div>

    </div>
</div>

<script>
    // Reading progress bar
    window.addEventListener('scroll', () => {
        const scrollTop = window.scrollY;
        const docHeight = document.documentElement.scrollHeight - window.innerHeight;
        const progress = (scrollTop / docHeight) * 100;
        document.getElementById('progressBar').style.width = progress + '%';
    });

    // Toggle Sidebar Function
    function toggleSidebar() {
        document.body.classList.toggle('sidebar-closed');
    }

    // Toggle Edit Mode for Profile
    function toggleEdit(isEditing) {
        const values = document.querySelectorAll('.info-value');
        const inputs = document.querySelectorAll('.edit-input');
        const editBtn = document.getElementById('editBtn');
        const saveBtn = document.getElementById('saveBtn');
        const cancelBtn = document.getElementById('cancelBtn');

        if (isEditing) {
            values.forEach(v => v.style.display = 'none');
            inputs.forEach(i => i.style.display = 'block');
            editBtn.style.display = 'none';
            saveBtn.style.display = 'flex';
            cancelBtn.style.display = 'flex';
        } else {
            document.getElementById('profile_current_password').value = '';
            values.forEach(v => v.style.display = 'block');
            inputs.forEach(i => i.style.display = 'none');
            editBtn.style.display = 'flex';
            saveBtn.style.display = 'none';
            cancelBtn.style.display = 'none';
        }
    }

    function openSecurityModal() {
        document.getElementById('modalPasswordInput').value = '';
        document.getElementById('securityModal').style.display = 'flex';
        document.getElementById('modalPasswordInput').focus();
    }

    function closeSecurityModal() {
        document.getElementById('securityModal').style.display = 'none';
        document.getElementById('modalPasswordInput').value = '';
    }

    function continueWithPassword() {
        const passwordInput = document.getElementById('modalPasswordInput');
        if (passwordInput.value === '') {
            passwordInput.focus();
            return;
        }

        document.getElementById('profile_current_password').value = passwordInput.value;
        closeSecurityModal();
        toggleEdit(true);
    }
</script>
<?php include 'admin/footer.php'; ?>
</body>
</html>