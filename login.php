<?php
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);
include 'db_connect.php';

$loginAlert = $_SESSION['auth_alert'] ?? null;
unset($_SESSION['auth_alert']);
if ($loginAlert === null && ($_GET['account'] ?? '') === 'deactivated') {
    $loginAlert = ['type' => 'error', 'title' => 'Account deactivated', 'message' => 'This worker account has been deactivated. Please contact the system administrator for assistance.'];
} elseif ($loginAlert === null && ($_GET['account'] ?? '') === 'self_deactivated') {
    $loginAlert = ['type' => 'success', 'title' => 'Account deactivated', 'message' => 'Your account is temporarily deactivated. Sign in with your password to reactivate it.'];
}

if (isset($_POST['login'])) {
    $loginAlert = null;
    $login_input = trim($_POST['field_user_id']);
    $pass        = trim($_POST['field_user_pass']); 

    // Hanapin muna sa database kung may tumutugmang email o generated_id
    $stmt = mysqli_prepare($conn, "SELECT * FROM users WHERE email = ? OR generated_id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "ss", $login_input, $login_input);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);

    if ($row = mysqli_fetch_assoc($result)) {
        $role = $row['role'];
        $db_email = $row['email'];
        $db_generated_id = $row['generated_id'];

        // Strict validation base sa role:
        if ($role == 'Super Admin' || $role == 'User') {
            if ($login_input !== $db_email) {
                $loginAlert = ['type' => 'error', 'title' => 'Use your email', 'message' => 'Please sign in with the email address linked to this account.'];
            }
        } else {
            if ($login_input !== $db_generated_id) {
                $loginAlert = ['type' => 'error', 'title' => 'Use your worker code', 'message' => 'Please sign in with your assigned system code.'];
            }
        }

        $stored_password = (string) ($row['password'] ?? '');
        $password_matches = $stored_password !== ''
            && (password_verify($pass, $stored_password) || hash_equals($stored_password, $pass));

        if ($loginAlert === null && !$password_matches) {
            $loginAlert = ['type' => 'error', 'title' => 'Incorrect password', 'message' => 'The password you entered is incorrect. Please try again.'];
        } elseif ($loginAlert === null && strtolower((string) ($row['status'] ?? '')) === 'self-deactivated') {
            $reactivationSucceeded = false;
            if ($conn->begin_transaction()) {
                $reactivateUser = $conn->prepare("UPDATE users SET status = 'Approved' WHERE id = ? AND status = 'Self-Deactivated'");
                if ($reactivateUser) {
                    $reactivateUser->bind_param('i', $row['id']);
                    $reactivationSucceeded = $reactivateUser->execute() && $reactivateUser->affected_rows === 1;
                    $reactivateError = $reactivateUser->error;
                    $reactivateUser->close();
                } else {
                    $reactivateError = $conn->error;
                }

                if ($reactivationSucceeded && $role === 'Admin') {
                    $reactivateWorker = $conn->prepare("UPDATE health_workers SET status = 'approved' WHERE email = ?");
                    if ($reactivateWorker) {
                        $reactivateWorker->bind_param('s', $db_email);
                        $reactivationSucceeded = $reactivateWorker->execute();
                        $reactivateError = $reactivateWorker->error;
                        $reactivateWorker->close();
                    } else {
                        $reactivationSucceeded = false;
                        $reactivateError = $conn->error;
                    }
                }

                if ($reactivationSucceeded && $conn->commit()) {
                    $row['status'] = 'Approved';
                    $_SESSION['user_id'] = $row['id'];
                    $_SESSION['role'] = $row['role'];
                    $_SESSION['name'] = $row['first_name'];

                    if ($role === 'Admin') {
                        header("Location: admin/admin_dashboard.php");
                    } else {
                        header("Location: user_dashboard.php");
                    }
                    exit();
                } else {
                    $conn->rollback();
                    error_log('Unable to reactivate self-deactivated account: ' . ($reactivateError ?? $conn->error));
                    $loginAlert = ['type' => 'error', 'title' => 'Unable to reactivate account', 'message' => 'Your account could not be reactivated. Please try again or contact the system administrator.'];
                }
            } else {
                error_log('Unable to begin self-reactivation transaction: ' . $conn->error);
                $loginAlert = ['type' => 'error', 'title' => 'Unable to reactivate account', 'message' => 'Your account could not be reactivated. Please try again or contact the system administrator.'];
            }
        } elseif ($loginAlert === null && strtolower((string) ($row['status'] ?? '')) === 'deactivated') {
            $loginAlert = ['type' => 'error', 'title' => 'Account deactivated', 'message' => 'This worker account has been deactivated. Please contact the system administrator for assistance.'];
        } elseif ($loginAlert === null && $row['role'] !== 'Super Admin' && strtolower($row['status']) !== 'approved') {
            $loginAlert = ['type' => 'warning', 'title' => 'Account awaiting approval', 'message' => 'Your account is still pending approval. Please try again later.'];
        } elseif ($loginAlert === null) {
            $_SESSION['user_id'] = $row['id'];
            $_SESSION['role']    = $row['role']; 
            $_SESSION['name']    = $row['first_name'];

            if ($row['role'] == 'Super Admin') {
                header("Location: admin/super_admin_dashboard.php");
                exit();
            } 
            elseif ($row['role'] == 'Admin') {
                header("Location: admin/admin_dashboard.php");
                exit();
            } 
            elseif ($row['role'] == 'User') {
                header("Location: user_dashboard.php");
                exit();
            } 
            else {
                header("Location: main_user.php");
                exit();
            }
        }
    } else {
        $loginAlert = ['type' => 'error', 'title' => 'Account not found', 'message' => 'We could not find an account matching those details. Check your email or system ID and try again.'];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | Alawihao Health Center</title>
    <script src="https://unpkg.com/lucide@latest"></script>
    <style>
:root {
    --sage: #75945D;
    --sage-hover: #617C4C;
    --text-dark: #1A202C;
    --text-muted: #4A5568;
    --border-light: rgba(255, 255, 255, 0.6);
}

* { 
    margin: 0; 
    padding: 0; 
    box-sizing: border-box; 
    font-family: 'Plus Jakarta Sans', sans-serif; 
}

body {
    /* Subtle overlay para manatiling buhay at malinaw ang background photo */
    background-image: linear-gradient(rgba(0, 0, 0, 0.2), rgba(0, 0, 0, 0.2)), url('images/alawihao.jpg');
    background-size: cover;
    background-position: center;
    background-repeat: no-repeat;
    background-attachment: fixed;
    display: flex;
    justify-content: center;
    align-items: center;
    min-height: 100vh;
    width: 100vw;
    padding: 20px;
}

.login-card {
    /* White semi-transparent card (Walang blur para kitang-kita ang litrato sa likod) */
    background: rgba(255, 255, 255, 0.70); 
    width: 100%;
    max-width: 420px;
    padding: 44px 40px;
    border-radius: 16px;
    border: 1px solid var(--border-light);
    box-shadow: 0 15px 35px rgba(0, 0, 0, 0.18);
    text-align: center;
    -webkit-backdrop-filter: blur(8px);
}

.logo-area { 
    margin-bottom: 28px; 
}

/* Dark text contrast para madaling basahin sa puting pad */
.logo-area h2 { 
    color: var(--text-dark); 
    font-size: 1.8rem; 
    font-weight: 700; 
    letter-spacing: -0.02em; 
}

.logo-area p { 
    color: var(--text-muted); 
    font-size: 0.95rem; 
    margin-top: 6px; 
    font-weight: 500;
}

.form-group { 
    text-align: left; 
    margin-bottom: 18px; 
    position: relative; 
}

.form-group label { 
    display: block; 
    font-size: 0.85rem; 
    font-weight: 600; 
    color: var(--text-dark); 
    margin-bottom: 8px; 
    margin-left: 2px; 
}

.input-wrapper { 
    position: relative; 
    display: flex; 
    align-items: center; 
}

/* Input fields with slight transparency */
input {
    width: 100%;
    padding: 13px 16px;
    border-radius: 8px;
    border: 1px solid #E2E8F0;
    background: rgba(255, 255, 255, 0.85);
    font-size: 0.95rem;
    color: var(--text-dark);
    font-weight: 500;
    transition: all 0.2s ease;
}

input::placeholder {
    color: #A0AEC0;
    font-weight: 400;
}

.pass-input { 
    padding-right: 48px; 
}

input:focus {
    outline: none;
    border-color: var(--sage);
    background: #FFFFFF;
    box-shadow: 0 0 0 3px rgba(117, 148, 93, 0.25);
}

.toggle-pass {
    position: absolute;
    right: 14px;
    cursor: pointer;
    color: #718096;
    display: flex;
    align-items: center;
    justify-content: center;
    background: none;
    border: none;
    padding: 4px;
    transition: color 0.2s;
    z-index: 10;
}

.toggle-pass svg { 
    width: 20px; 
    height: 20px; 
}

.toggle-pass:hover { 
    color: var(--sage); 
}

.forgot-pass {
    display: block;
    text-align: right;
    font-size: 0.85rem;
    color: var(--sage);
    text-decoration: none;
    font-weight: 600;
    margin-top: -6px;
    margin-bottom: 22px;
    transition: color 0.2s;
}

.forgot-pass:hover { 
    color: var(--sage-hover); 
    text-decoration: underline; 
}

.btn-login {
    width: 100%;
    padding: 14px;
    background: var(--sage);
    color: white;
    border: none;
    border-radius: 8px;
    font-size: 1rem;
    font-weight: 700;
    cursor: pointer;
    transition: all 0.25s ease;
    box-shadow: 0 4px 12px rgba(117, 148, 93, 0.3);
}

.btn-login:hover {
    background: var(--sage-hover);
    transform: translateY(-1px);
}

.footer-text { 
    margin-top: 28px; 
    font-size: 0.9rem; 
    color: var(--text-muted); 
    font-weight: 500; 
}

.footer-text a { 
    color: var(--sage); 
    text-decoration: none; 
    font-weight: 700; 
}

.footer-text a:hover { 
    text-decoration: underline; 
}

.auth-alert-overlay {
    position: fixed;
    inset: 0;
    z-index: 1000;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(15, 23, 42, 0.55);
    -webkit-backdrop-filter: blur(5px);
    backdrop-filter: blur(5px);
    animation: alert-fade-in 0.18s ease-out;
}

.auth-alert-overlay[hidden] {
    display: none;
}

.auth-alert-card {
    position: relative;
    width: min(100%, 390px);
    padding: 32px;
    border: 1px solid rgba(255, 255, 255, 0.8);
    border-radius: 20px;
    background: #fff;
    box-shadow: 0 24px 70px rgba(15, 23, 42, 0.25);
    text-align: center;
    animation: alert-pop-in 0.22s ease-out;
}

.auth-alert-close {
    position: absolute;
    top: 12px;
    right: 14px;
    border: 0;
    background: transparent;
    color: #718096;
    font-size: 24px;
    line-height: 1;
    cursor: pointer;
}

.auth-alert-icon {
    display: grid;
    place-items: center;
    width: 58px;
    height: 58px;
    margin: 0 auto 16px;
    border-radius: 50%;
    background: #FEF2F2;
    color: #DC2626;
    font-size: 28px;
    font-weight: 700;
}

.auth-alert-overlay.warning .auth-alert-icon {
    background: #FFFBEB;
    color: #D97706;
}

.auth-alert-overlay.success .auth-alert-icon {
    background: #ECFDF3;
    color: #15803D;
}

.auth-alert-card h2 {
    margin: 0 0 8px;
    color: #1A202C;
    font-size: 1.3rem;
}

.auth-alert-card p {
    margin: 0;
    color: #64748B;
    font-size: 0.95rem;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.auth-alert-button {
    width: 100%;
    margin-top: 24px;
    padding: 12px 18px;
    border: 0;
    border-radius: 10px;
    background: var(--sage);
    color: #fff;
    font-size: 0.95rem;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.2s, transform 0.2s;
}

.auth-alert-button:hover {
    background: var(--sage-hover);
    transform: translateY(-1px);
}

@keyframes alert-fade-in {
    from { opacity: 0; }
    to { opacity: 1; }
}

@keyframes alert-pop-in {
    from { opacity: 0; transform: translateY(8px) scale(0.97); }
    to { opacity: 1; transform: translateY(0) scale(1); }
}

@media (max-width: 480px) { 
    .login-card { 
        padding: 32px 20px; 
    } 
}
</style> 
</head>
<body>

    <div class="auth-alert-overlay" id="authAlert" role="alertdialog" aria-modal="true" aria-labelledby="authAlertTitle" aria-describedby="authAlertMessage" hidden>
        <div class="auth-alert-card">
            <button type="button" class="auth-alert-close" aria-label="Close alert" onclick="closeAuthAlert()">&times;</button>
            <div class="auth-alert-icon" id="authAlertIcon" aria-hidden="true">!</div>
            <h2 id="authAlertTitle"></h2>
            <p id="authAlertMessage"></p>
            <button type="button" class="auth-alert-button" id="authAlertButton" onclick="closeAuthAlert()">Okay</button>
        </div>
    </div>

    <div class="login-card">
        <div class="logo-area">
            <h2>Welcome Back</h2>
            <p>Access your health center account</p>
        </div>

        <form method="POST" action="login.php" autocomplete="off">
            <input style="display:none" type="text" name="fake_user_field"/>
            <input style="display:none" type="password" name="fake_pass_field"/>

            <div class="form-group">
                <label>Email or System ID</label>
                <input type="text" name="field_user_id" required 
                       placeholder="name@email.com or worker code" 
                       autocomplete="off">
            </div>

            <div class="form-group">
                <label>Password</label>
                <div class="input-wrapper">
                    <input type="password" name="field_user_pass" id="loginPass" 
                           class="pass-input" placeholder="••••••••" required 
                              autocomplete="new-password" onpaste="return false;">
                    <button type="button" class="toggle-pass" id="toggleBtn" onclick="togglePassword()">
                        <i data-lucide="eye"></i>
                    </button>
                </div>
            </div>

            <a href="forgot_password.php" class="forgot-pass">Forgot password?</a>

            <button type="submit" name="login" class="btn-login">Sign In</button>
        </form>

        <div class="footer-text">
            Don't have an account? <a href="signup.php">Create Account</a>
        </div>
    </div>

    <script>
        lucide.createIcons();

        function togglePassword() {
            const passInput = document.getElementById('loginPass');
            const toggleBtn = document.getElementById('toggleBtn');
            
            if (passInput.type === 'password') {
                passInput.type = 'text';
                toggleBtn.innerHTML = '<i data-lucide="eye-off"></i>';
            } else {
                passInput.type = 'password';
                toggleBtn.innerHTML = '<i data-lucide="eye"></i>';
            }
            
            lucide.createIcons();
        }

        function showAuthAlert(alert) {
            const overlay = document.getElementById('authAlert');
            overlay.classList.toggle('warning', alert.type === 'warning');
            overlay.classList.toggle('success', alert.type === 'success');
            document.getElementById('authAlertIcon').textContent = alert.type === 'success' ? '✓' : (alert.type === 'warning' ? '!' : '×');
            document.getElementById('authAlertTitle').textContent = alert.title;
            document.getElementById('authAlertMessage').textContent = alert.message;
            overlay.hidden = false;
            document.getElementById('authAlertButton').focus();
        }

        function closeAuthAlert() {
            document.getElementById('authAlert').hidden = true;
        }

        document.getElementById('authAlert').addEventListener('click', function(event) {
            if (event.target === this) closeAuthAlert();
        });
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') closeAuthAlert();
        });

        <?php if ($loginAlert !== null): ?>
        showAuthAlert(<?php echo json_encode($loginAlert, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>);
        <?php endif; ?>
    </script>
</body>
</html>