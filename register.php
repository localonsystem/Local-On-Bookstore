<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once __DIR__ . "/validation_helper.php";

if (isset($_SESSION["user_id"])) {
    header("Location: dashboard.php");
    exit();
}

$message = "";
$message_type = "";
$form_data = [];
$stage = 'form';
require_once __DIR__ . '/email_code_helper.php';

$pending = $_SESSION['reg_pending'] ?? null;
if ($pending) $stage = 'code';

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $act = $_POST['reg_step'] ?? 'details';

    if ($act === 'cancel') {
        if ($pending) emailcode_cancel($conn, 'register', $pending['email']);
        unset($_SESSION['reg_pending']);
        $pending = null; $stage = 'form';
    }
    elseif ($act === 'resend' && $pending) {
        [$ok, $why, $reason] = emailcode_issue($conn, 'register', $pending['email'], 'Your Local-On Bookstore verification code', 'Confirm your e-mail address', 'Thank you for signing up. Enter this code on the sign-up page to confirm your e-mail address and finish creating your account.', $pending['username']);
        if ($ok) { $message = "✅ A new code was sent to " . htmlspecialchars($pending['email']) . ". The older code no longer works."; $message_type = "success"; }
        else     { $message = "❌ " . htmlspecialchars($why); $message_type = "error"; }
    }
    elseif ($act === 'verify' && $pending) {
        $err = emailcode_verify($conn, 'register', $pending['email'], $_POST['code'] ?? '');
        if ($err) {
            $message = "❌ " . htmlspecialchars($err); $message_type = "error";
        } else {
            $u = $pending['username']; $em = $pending['email'];
            // race-proof: someone else may have taken the name/e-mail while the code was pending
            $c1 = $conn->prepare("SELECT user_id FROM users WHERE username = ? OR email = ?");
            $c1->bind_param("ss", $u, $em); $c1->execute();
            if ($c1->get_result()->num_rows > 0) {
                unset($_SESSION['reg_pending']); $pending = null; $stage = 'form';
                $message = "❌ That username or e-mail was just taken. Please start again."; $message_type = "error";
            } else {
                $c1->close();
                $role = 'user'; $surname = ''; $middle_name = ''; $last_name = ''; $gender = null;
                $stmt3 = $conn->prepare("INSERT INTO users (username, password, email, role, surname, middle_name, last_name, birthday, gender, agreement_accepted, profile_picture) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 'assets/default-avatar.jpg')");
                $stmt3->bind_param("sssssssss", $u, $pending['hash'], $em, $role, $surname, $middle_name, $last_name, $pending['birthday'], $gender);
                if ($stmt3->execute()) {
                    $new_id = $stmt3->insert_id;
                    $details = "New user self-registered (e-mail verified): $u";
                    $log = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'INSERT', 'Users', ?, ?)");
                    if ($log) { $log->bind_param("iis", $new_id, $new_id, $details); $log->execute(); }
                    unset($_SESSION['reg_pending']); $pending = null; $stage = 'done';
                    $message = "✅ E-mail confirmed — account created! You can now login.";
                    $message_type = "success";
                } else {
                    $message = "❌ Registration failed. Please try again."; $message_type = "error";
                }
            }
        }
    }
    elseif ($act === 'details') {
        $username = v_clean($_POST["username"] ?? '');
        $password = $_POST["password"] ?? '';
        $confirm_password = $_POST["confirm_password"] ?? '';
        $email = strtolower(v_clean($_POST["email"] ?? ''));
        $birthday_in = trim($_POST["birthday"] ?? '');

        $form_data = [
            'username' => htmlspecialchars($username),
            'email' => htmlspecialchars($email),
            'birthday' => htmlspecialchars($birthday_in),
        ];

        if (empty($username) || empty($password) || empty($email)) {
            $message = "⚠️ Please fill in all required fields. An e-mail address is required."; $message_type = "error";
        } elseif ($e = v_username($username)) { $message = "❌ $e"; $message_type = "error";
        } elseif ($e = v_email($email, true)) { $message = "❌ $e"; $message_type = "error";
        } elseif ($e = v_birthday($birthday_in)) { $message = "❌ $e"; $message_type = "error";
        } elseif (strlen($password) < LIM_PASSWORD_MIN || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $message = "❌ Password must be at least " . LIM_PASSWORD_MIN . " characters with uppercase, lowercase, and a number."; $message_type = "error";
        } elseif (strlen($password) > LIM_PASSWORD_MAX || preg_match('/[\x00-\x1F\x7F]/', $password)) {
            $message = "❌ Password can be at most " . LIM_PASSWORD_MAX . " characters."; $message_type = "error";
        } elseif ($password !== $confirm_password) {
            $message = "❌ Passwords do not match."; $message_type = "error";
        } elseif (!isset($_POST['agreement']) || !$_POST['agreement']) {
            $message = "❌ You must agree to the Terms and Conditions to register."; $message_type = "error";
        } else {
            $stmt = $conn->prepare("SELECT user_id FROM users WHERE username = ?");
            $stmt->bind_param("s", $username); $stmt->execute();
            $taken_user = $stmt->get_result()->num_rows > 0; $stmt->close();
            $stmt2 = $conn->prepare("SELECT user_id FROM users WHERE email = ?");
            $stmt2->bind_param("s", $email); $stmt2->execute();
            $taken_mail = $stmt2->get_result()->num_rows > 0; $stmt2->close();
            if ($taken_user) { $message = "❌ Username already taken. Please choose another."; $message_type = "error"; }
            elseif ($taken_mail) { $message = "❌ Email already registered. Try logging in or use a different email."; $message_type = "error"; }
            else {
                [$ok, $why, $reason] = emailcode_issue($conn, 'register', $email, 'Your Local-On Bookstore verification code', 'Confirm your e-mail address', 'Thank you for signing up. Enter this code on the sign-up page to confirm your e-mail address and finish creating your account.', $username);
                // Double-click / refresh of the same form: a code is already on its way, so show the code box and do NOT mail again.
                $dupe = (!$ok && $reason === 'cooldown' && $pending && $pending['email'] === $email);
                if ($ok || $dupe) {
                    $_SESSION['reg_pending'] = ['username' => $username, 'email' => $email, 'birthday' => $birthday_in,
                        'hash' => password_hash($password, PASSWORD_BCRYPT)];
                    $pending = $_SESSION['reg_pending']; $stage = 'code'; $form_data = [];
                    $message = $dupe ? "ℹ️ A code was already sent to " . htmlspecialchars($email) . " a moment ago. Check your inbox (and Spam), then enter it below."
                                     : "✅ We sent a 6-digit code to " . htmlspecialchars($email) . ". Enter it below to finish.";
                    $message_type = "success";
                } else {
                    $message = "❌ " . htmlspecialchars($why) . " Your account was not created."; $message_type = "error";
                }
            }
        }
    }
}
if ($stage === 'code' && !$pending) $stage = 'form';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account - Mood Book Finder</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --primary: #9c3b2e; --primary-dark: #7a2c22; --secondary: #1c1712;
            --text: #d8c9a8; --text-muted: #a89a80; --accent: #b6883f;
            --success: #4d7a4a; --error: #b0392b;
            --glow: 0 0 15px rgba(156,59,46,0.4); --transition: all 0.3s ease;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'IBM Plex Sans', sans-serif;
            background: linear-gradient(135deg, var(--secondary) 0%, #2a2116 100%);
            min-height: 100vh; display: flex; justify-content: center;
            align-items: flex-start; color: var(--text); padding: 30px 20px;
        }
        #container {
            background: rgba(28,23,18,0.92); padding: 32px; border-radius: 0;
            box-shadow: 0 15px 35px rgba(0,0,0,0.5), var(--glow);
            width: 100%; max-width: 460px;
            backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.1);
        }
        .logo { text-align: center; margin-bottom: 8px; }
        .logo i { font-size: var(--fs-3xl,2.25rem); color: var(--primary); }
        h2 {
            text-align: center; margin-bottom: 20px; font-size: var(--fs-2xl,1.75rem); font-weight: 300;
            background: linear-gradient(135deg, var(--primary), var(--accent));
            -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text;
        }
        .section-title {
            font-size: var(--fs-xs,0.75rem); font-weight: 700; color: var(--primary);
            letter-spacing: 1px; text-transform: uppercase;
            margin: 16px 0 10px; padding-bottom: 5px;
            border-bottom: 1px solid rgba(156,59,46,0.3);
        }
        .form-grid { display: grid; grid-template-columns: 1fr; gap: 10px; }
        .form-group { position: relative; }
        label { display: block; font-size: var(--fs-xs,0.75rem); color: var(--text-muted); margin-bottom: 4px; font-weight: 600; letter-spacing: 0.4px; }
        .req-star { color: var(--error); margin-left: 2px; }
        .input-wrap { position: relative; }
        input[type="text"], input[type="email"], input[type="password"] {
            width: 100%; padding: 10px 38px 10px 12px;
            border: 1px solid rgba(255,255,255,0.1); border-radius: 0;
            font-size: var(--fs-sm,0.8125rem); background: rgba(255,255,255,0.08);
            color: var(--text); transition: var(--transition);
        }
        input:focus {
            outline: none; border-color: var(--primary);
            background: rgba(255,255,255,0.12); box-shadow: 0 0 0 2px rgba(156,59,46,0.2);
        }
        .input-icon {
            position: absolute; right: 10px; top: 50%; transform: translateY(-50%);
            color: var(--text-muted); pointer-events: none;
            background: none; border: none; padding: 0; font-size: var(--fs-sm,0.8125rem);
        }
        .toggle-btn {
            position: absolute; right: 10px; top: 50%; transform: translateY(-50%);
            color: var(--text-muted); cursor: pointer;
            background: none; border: none; padding: 0; font-size: var(--fs-sm,0.8125rem);
            display: flex; align-items: center; justify-content: center;
            line-height: 1;
        }
        .hint { font-size: var(--fs-xs,0.75rem); margin-top: 3px; padding: 2px 7px; border-radius: 0; display: none; }
        .hint.valid { display: block; background: rgba(77,122,74,0.15); color: var(--success); }
        .hint.invalid { display: block; background: rgba(176,57,43,0.15); color: var(--error); }
        .password-reqs {
            background: rgba(255,255,255,0.05); border-radius: 0;
            padding: 8px 12px; margin-top: 6px; font-size: var(--fs-xs,0.75rem);
        }
        .password-reqs p { margin-bottom: 4px; color: var(--text-muted); font-weight: 600; }
        .req { color: var(--text-muted); margin: 1px 0; }
        .req.met { color: var(--success); }
        button[type="submit"] {
            width: 100%; padding: 13px; margin-top: 18px; border: none; border-radius: 0;
            font-size: var(--fs-base,0.875rem); background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white; font-weight: 600; cursor: pointer; transition: var(--transition);
            text-transform: uppercase; letter-spacing: 1px;
        }
        button[type="submit"]:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(156,59,46,0.4); }
        .code-step { text-align:center; padding: 8px 0 4px; }
        .code-lead { font-size: var(--fs-lg,1.125rem); font-weight: 700; color: #1c1712; margin-bottom: 8px; }
        .code-sub { font-size: var(--fs-sm,0.8125rem); color: #5a4f3f; margin-bottom: 20px; line-height: 1.6; }
        .code-input { width: 100%; max-width: 280px; margin: 0 auto 18px; display: block; text-align: center; letter-spacing: 12px; font-size: 1.75rem; font-weight: 700; padding: 14px 10px 14px 22px; border: 1px solid #d8c9a8; background: #fff; font-family: 'IBM Plex Mono', monospace; }
        .code-actions { display:flex; justify-content:center; gap: 28px; margin-top: 22px; flex-wrap: wrap; }
        .linkbtn { background:none !important; border:0 !important; box-shadow:none !important; color:#9c3b2e !important; text-decoration:underline; cursor:pointer; font: inherit; font-size: var(--fs-xs,0.75rem); width:auto !important; padding: 4px 0 !important; }
        .message { margin-bottom: 16px; padding: 12px; border-radius: 0; font-size: var(--fs-base,0.875rem); font-weight: 600; text-align: center; }
        .message.success { background: rgba(77,122,74,0.15); border-left: 3px solid var(--success); color: var(--success); }
        .message.error { background: rgba(176,57,43,0.15); border-left: 3px solid var(--error); }
        .links { display: flex; justify-content: space-between; margin-top: 18px; font-size: var(--fs-sm,0.8125rem); }
        .links a { color: var(--primary); text-decoration: none; font-weight: 600; padding: 5px; border-radius: 0; transition: var(--transition); }
        .links a:hover { color: var(--accent); }
        .success-center { text-align: center; padding: 16px 0; }
    </style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script src="localon.js" defer></script>
</head>
<body class="lo-auth">
<div class="lo-page">
    <div class="lo-side">
        <div class="lo-side-photo"></div>
        <div class="lo-seal">
            <svg viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="47" stroke="#ece3d0" stroke-width="1.2" opacity="0.7"/>
                <circle cx="50" cy="50" r="39" stroke="#ece3d0" stroke-width="0.6" opacity="0.5"/>
                <path id="sealTop" d="M 14 50 A 36 36 0 0 1 86 50" fill="none"/>
                <path id="sealBottom" d="M 86 52 A 36 36 0 0 1 14 52" fill="none"/>
                <text font-family="IBM Plex Mono, monospace" font-size="7" letter-spacing="2.5" fill="#ece3d0"><textPath href="#sealTop" startOffset="50%" text-anchor="middle">MOOD BOOK</textPath></text>
                <text font-family="IBM Plex Mono, monospace" font-size="7" letter-spacing="2.5" fill="#ece3d0"><textPath href="#sealBottom" startOffset="50%" text-anchor="middle">FINDER</textPath></text>
                <path d="M50 38 C 44 33 34 34 34 43 C 34 51 50 62 50 62 C 50 62 66 51 66 43 C 66 34 56 33 50 38 Z" fill="none" stroke="#ece3d0" stroke-width="1" opacity="0.85" transform="translate(0,-4) scale(0.55) translate(41,38)"/>
            </svg>
        </div>
        <div class="lo-side-content">
            <p class="lo-catalog">New Members &middot; Registration Desk</p>
            <h1 class="lo-hero">Your next great read is waiting for a <em>library card</em>.</h1>
            <p class="lo-hero-sub">Create an account to rent books, track what you have out, and get recommendations that fit your mood.</p>
        </div>
        <div class="lo-side-footer"><span class="rule"></span><span>Stamped <?php echo date("M j, Y"); ?></span></div>
    </div>
    <div class="lo-form-panel">
    <div id="container" class="wide">
        <div class="lo-punch"></div>
        <p class="lo-kicker">New Member</p>
        <h2 class="lo-title">Create your card</h2>
        <div class="lo-perf"></div>

        <?php if ($message): ?>
        <div class="message <?php echo $message_type; ?>"><?php echo $message; ?></div>
        <?php endif; ?>

        <?php if ($stage === 'code'): ?>
        <div class="code-step">
            <p class="code-lead"><i class="fas fa-envelope-open-text"></i> Check your inbox</p>
            <p class="code-sub">We sent a 6-digit code to <strong><?php echo htmlspecialchars($pending['email']); ?></strong>. It works for 10 minutes.</p>
            <form method="POST" action="" autocomplete="off">
                <input type="hidden" name="reg_step" value="verify">
                <input type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="••••••" required autofocus class="code-input" autocomplete="one-time-code">
                <button type="submit" id="registerBtn"><i class="fas fa-check"></i> Confirm &amp; Create Account</button>
            </form>
            <div class="code-actions">
                <form method="POST" action=""><input type="hidden" name="reg_step" value="resend"><button type="submit" class="linkbtn"><i class="fas fa-rotate"></i> Send a new code</button></form>
                <form method="POST" action=""><input type="hidden" name="reg_step" value="cancel"><button type="submit" class="linkbtn"><i class="fas fa-pen"></i> Change e-mail / details</button></form>
            </div>
        </div>
        <?php elseif ($stage !== 'done'): ?>
        <form method="POST" action="" id="regForm">
            <input type="hidden" name="reg_step" value="details">

            <div class="section-title"><i class="fas fa-user-circle"></i> Account Information</div>
            <div class="form-grid">
                <div class="form-group">
                    <label>USERNAME <span class="req-star">*</span></label>
                    <div class="input-wrap">
                        <input type="text" name="username" placeholder="Choose a username"
                               value="<?php echo $form_data['username'] ?? ''; ?>"
                               oninput="checkUser(this)" required autocomplete="username">
                        <i class="fas fa-user input-icon"></i>
                    </div>
                    <div id="username-hint" class="hint"></div>
                </div>
                <div class="form-group">
                    <label>EMAIL ADDRESS <span class="req-star">*</span></label>
                    <div class="input-wrap">
                        <input type="email" name="email" placeholder="Enter your email"
                               value="<?php echo $form_data['email'] ?? ''; ?>"
                               oninput="checkEmail(this)" required autocomplete="email">
                        <i class="fas fa-envelope input-icon"></i>
                    </div>
                    <div id="email-hint" class="hint"></div>
                </div>
                <div class="form-group">
                    <label>DATE OF BIRTH <span class="req-star">*</span></label>
                    <div class="input-wrap">
                        <input type="date" name="birthday" required
                               min="<?php echo earliest_birthday(); ?>" max="<?php echo latest_birthday(); ?>"
                               value="<?php echo $form_data['birthday'] ?? ''; ?>">
                        <i class="fas fa-cake-candles input-icon"></i>
                    </div>
                    <div class="hint">You must be at least 18 years old.</div>
                </div>
                <div class="form-group">
                    <label>PASSWORD <span class="req-star">*</span></label>
                    <div class="input-wrap">
                        <input type="password" name="password" id="password"
                               placeholder="Create a password" oninput="checkPwd(this)" required>
                        <button type="button" class="toggle-btn" onclick="togglePwd('password','eyePwd1')">
                            <i class="fas fa-eye" id="eyePwd1"></i>
                        </button>
                    </div>
                    <div id="pwd-hint" class="hint"></div>
                </div>
                <div class="form-group">
                    <label>CONFIRM PASSWORD <span class="req-star">*</span></label>
                    <div class="input-wrap">
                        <input type="password" name="confirm_password" id="confirm_password"
                               placeholder="Re-enter password" oninput="checkConfirm(this)" required>
                        <i class="fas fa-lock input-icon"></i>
                    </div>
                    <div id="confirm-hint" class="hint"></div>
                </div>
                <div class="password-reqs">
                    <p><i class="fas fa-info-circle"></i> Password must have:</p>
                    <div class="req" id="req-len"><i class="fas fa-circle-dot"></i> At least 8 characters</div>
                    <div class="req" id="req-upper"><i class="fas fa-circle-dot"></i> One uppercase letter</div>
                    <div class="req" id="req-lower"><i class="fas fa-circle-dot"></i> One lowercase letter</div>
                    <div class="req" id="req-num"><i class="fas fa-circle-dot"></i> One number</div>
                </div>
            </div>

            <div style="background:#f1e8d6;border:1px solid #d8c9a8;border-radius:0;padding:14px;margin-bottom:14px">
                <div style="max-height:130px;overflow-y:auto;font-size:var(--fs-xs,0.75rem);color:#4a4034;line-height:1.5;margin-bottom:10px">
                    <strong style="color:#1c1712">Library Terms &amp; Conditions</strong><br><br>
                    By registering, you agree to:<br>
                    • Be at least 18 years old to create an account.<br>
                    • Keep your login credentials secure.<br>
                    • Rentals are billed per day until the book is returned.<br>
                    • A book returned damaged is charged at its full price.<br>
                    • Rentals left out more than 14 days are flagged overdue.<br>
                    • Your personal information is protected under our privacy policy.<br>
                    • The library may suspend accounts for policy violations.<br>
                    • Respectful conduct is required at all times.
                </div>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:var(--fs-sm,0.8125rem);font-weight:600;color:#1c1712">
                    <input type="checkbox" name="agreement" id="agreementCheck" value="1"
                        style="width:16px;height:16px;cursor:pointer;flex-shrink:0"
                        <?php echo (isset($_POST['agreement'])) ? 'checked' : ''; ?>>
                    I have read and agree to the Terms and Conditions
                </label>
                <div id="agreementHint" style="font-size:var(--fs-xs,0.75rem);color:#b0392b;margin-top:5px;display:none">
                    <i class="fas fa-exclamation-circle"></i> You must agree to continue
                </div>
            </div>
            <button type="submit" id="registerBtn">
                <i class="fas fa-user-plus"></i> Create Account
            </button>
        </form>

        <div class="links">
            <a href="login.php"><i class="fas fa-sign-in-alt"></i> Back to Login</a>
            <a href="forgot-password.php"><i class="fas fa-key"></i> Forgot Password?</a>
        </div>

        <?php else: ?>
        <div class="success-center">
            <a href="login.php" style="display:inline-block; padding:12px 28px; background:linear-gradient(135deg,#9c3b2e,#7a2c22); color:white; border-radius:0; text-decoration:none; font-weight:600; font-size:var(--fs-base,0.875rem);">
                <i class="fas fa-sign-in-alt"></i> Login Now
            </a>
        </div>
        <?php endif; ?>
    </div>
    </div>
</div>

    <script>
        function togglePwd(inputId, iconId) {
            const input = document.getElementById(inputId);
            const icon = document.getElementById(iconId);
            input.type = input.type === 'password' ? 'text' : 'password';
            icon.className = input.type === 'password' ? 'fas fa-eye' : 'fas fa-eye-slash';
        }
        function checkUser(input) {
            const hint = document.getElementById('username-hint');
            const v = input.value.trim();
            if (!v) { hint.className = 'hint'; return; }
            const ok = v.length >= 3 && /^[a-zA-Z0-9_]+$/.test(v);
            hint.textContent = ok ? '✓ Valid username' : 'Min 3 chars, letters/numbers/underscore only';
            hint.className = ok ? 'hint valid' : 'hint invalid';
        }
        function checkEmail(input) {
            const hint = document.getElementById('email-hint');
            const v = input.value.trim();
            if (!v) { hint.className = 'hint'; return; }
            const ok = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v);
            hint.textContent = ok ? '✓ Valid email' : 'Enter a valid email address';
            hint.className = ok ? 'hint valid' : 'hint invalid';
        }
        function checkPwd(input) {
            const v = input.value;
            const hint = document.getElementById('pwd-hint');
            const len = v.length >= 8, up = /[A-Z]/.test(v), lo = /[a-z]/.test(v), num = /[0-9]/.test(v);
            document.getElementById('req-len').className = 'req ' + (len ? 'met' : '');
            document.getElementById('req-upper').className = 'req ' + (up ? 'met' : '');
            document.getElementById('req-lower').className = 'req ' + (lo ? 'met' : '');
            document.getElementById('req-num').className = 'req ' + (num ? 'met' : '');
            if (!v) { hint.className = 'hint'; return; }
            const ok = len && up && lo && num;
            hint.textContent = ok ? '✓ Strong password' : 'Password does not meet requirements';
            hint.className = ok ? 'hint valid' : 'hint invalid';
            checkConfirm(document.getElementById('confirm_password'));
        }
        function checkConfirm(input) {
            const hint = document.getElementById('confirm-hint');
            const v = input.value;
            const pwd = document.getElementById('password').value;
            if (!v) { hint.className = 'hint'; return; }
            const ok = v === pwd;
            hint.textContent = ok ? '✓ Passwords match' : 'Passwords do not match';
            hint.className = ok ? 'hint valid' : 'hint invalid';
        }
    const agreeCheck = document.getElementById('agreementCheck');
    const agreeHint = document.getElementById('agreementHint');
    if (agreeCheck) {
        agreeCheck.addEventListener('change', function() {
            agreeHint.style.display = this.checked ? 'none' : 'block';
        });
        document.getElementById('registerBtn')?.closest('form')?.addEventListener('submit', function(e) {
            if (!agreeCheck.checked) {
                e.preventDefault();
                agreeHint.style.display = 'block';
                agreeCheck.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        });
    }
</script>
</body>
</html>
