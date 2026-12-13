<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once __DIR__ . '/email_code_helper.php';

if (isset($_SESSION["user_id"])) {
    header("Location: dashboard.php");
    exit();
}

$step = $_POST['step'] ?? $_GET['step'] ?? 'email';
$posted_step = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $step : null;
if (!in_array($step, ['email','token','newpwd'], true)) { $step = 'email'; }
$message = "";
$message_type = "";

if ($posted_step === 'email') {
    $email = mb_substr(trim($_POST["email"] ?? ''), 0, 100);

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = "⚠️ Please enter a valid email address.";
        $message_type = "error";
        $step = 'email';
    } else {
        $stmt = $conn->prepare("SELECT user_id, username FROM users WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();

        $generic = "If that e-mail is registered, a 6-digit code has been sent to it. Enter it below (valid 10 minutes).";
        unset($_SESSION['reset_verified']);
        $_SESSION['reset_email'] = strtolower($email);
        $step = 'token';
        if (!$user) {
            // Security: answer exactly like the success case so nobody can test which e-mails exist.
            $message = $generic; $message_type = "info";
        } else {
            [$mail_ok, $why, $reason] = emailcode_issue($conn, 'reset', $email, 'Your Local-On Bookstore password reset code', 'Reset your password',
                'We received a request to reset the password of your Local-On Bookstore account. Enter this code on the reset page to choose a new password.', $user['username']);
            $_SESSION['reset_user_id'] = $user['user_id'];
            $_SESSION['reset_username'] = $user['username'];
            $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            $msg = "Password reset requested for: $email" . ($mail_ok ? '' : ' (e-mail NOT sent — see EMAIL_SEND_FAILED log)');
            $log_stmt = $conn->prepare("INSERT INTO system_logs (event_type, event_message, ip_address, user_id) VALUES ('PASSWORD_RESET_REQUEST', ?, ?, ?)");
            if ($log_stmt) { $uid0 = (int)$user['user_id']; $log_stmt->bind_param("ssi", $msg, $ip, $uid0); $log_stmt->execute(); }
            if ($mail_ok) { $message = "✅ A 6-digit code has been e-mailed to you. Enter it below (valid 10 minutes)."; $message_type = "success"; }
            elseif ($reason === 'cooldown') { $message = "ℹ️ A code was already sent a moment ago. Check your inbox (and Spam), then enter it below."; $message_type = "info"; }
            elseif ($reason === 'limit') { $message = "⚠️ " . htmlspecialchars($why); $message_type = "error"; }
            else { $step = 'email'; $message = "❌ " . htmlspecialchars($why); $message_type = "error"; }
        }
    }
}

if ($posted_step === 'token') {
    $reset_email = $_SESSION['reset_email'] ?? '';
    if ($reset_email === '') {
        $message = "❌ Session expired. Please start over."; $message_type = "error"; $step = 'email';
    } elseif (isset($_POST['resend'])) {
        $q = $conn->prepare("SELECT user_id, username FROM users WHERE email = ?"); $q->bind_param("s", $reset_email); $q->execute();
        $u = $q->get_result()->fetch_assoc(); $q->close();
        $step = 'token';
        if ($u) {
            [$mail_ok, $why, $reason] = emailcode_issue($conn, 'reset', $reset_email, 'Your Local-On Bookstore password reset code', 'Reset your password', 'We received a request to reset the password of your Local-On Bookstore account. Enter this code on the reset page to choose a new password.', $u['username']);
            $message = $mail_ok ? "✅ A new code was sent. The older code no longer works." : "⚠️ " . htmlspecialchars($why);
            $message_type = $mail_ok ? "success" : "error";
        } else { $message = "If that e-mail is registered, a new code has been sent."; $message_type = "info"; }
    } elseif (empty($_SESSION['reset_user_id'])) {
        $message = "❌ There is no active code. Please ask for a new one."; $message_type = "error"; $step = 'token';
    } else {
        $err = emailcode_verify($conn, 'reset', $reset_email, $_POST["token"] ?? '');
        if ($err) { $message = "❌ " . htmlspecialchars($err); $message_type = "error"; $step = 'token'; }
        else { $_SESSION['reset_verified'] = true; $step = 'newpwd'; $message = "✅ Code verified. Please set your new password."; $message_type = "success"; }
    }
}

if ($posted_step === 'newpwd') {
    $new_password = $_POST["new_password"] ?? '';
    $confirm_new = $_POST["confirm_new_password"] ?? '';

    if (!isset($_SESSION['reset_verified']) || !$_SESSION['reset_verified']) {
        $message = "❌ Unauthorized. Please start over.";
        $message_type = "error";
        $step = 'email';
    } elseif (strlen($new_password) < 8 || strlen($new_password) > 64) {
        $message = "❌ Password must be 8–64 characters.";
        $message_type = "error";
        $step = 'newpwd';
    } elseif (!preg_match('/[A-Z]/', $new_password) || !preg_match('/[a-z]/', $new_password) || !preg_match('/[0-9]/', $new_password)) {
        $message = "❌ Password must contain uppercase, lowercase, and a number.";
        $message_type = "error";
        $step = 'newpwd';
    } elseif ($new_password !== $confirm_new) {
        $message = "❌ Passwords do not match.";
        $message_type = "error";
        $step = 'newpwd';
    } else {
        $hashed = password_hash($new_password, PASSWORD_BCRYPT);
        $uid = $_SESSION['reset_user_id'];

        $stmt = $conn->prepare("UPDATE users SET password = ? WHERE user_id = ?");
        $stmt->bind_param("si", $hashed, $uid);

        if ($stmt->execute()) {
            $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            $log2 = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'UPDATE', 'Users', ?, 'Password reset via forgot-password')");
            if ($log2) { $log2->bind_param("ii", $uid, $uid); $log2->execute(); }

            $notify_to = $_SESSION['reset_email'] ?? '';
            unset($_SESSION['reset_user_id'], $_SESSION['reset_email'], $_SESSION['reset_verified'], $_SESSION['reset_username']);
            if ($notify_to) {
                $hello = 'Hello ' . ($_SESSION['reset_username'] ?? 'member') . ',';
                $l1 = 'Your Local-On Bookstore password was just changed using the forgot-password page.';
                $l2 = 'If this was not you, please contact the store counter right away.';
                [$n_ok, $n_why] = send_mail($notify_to, 'Your Local-On Bookstore password was changed',
                    mail_wrap('Your password was changed', '<p style="margin:0 0 12px">' . htmlspecialchars($hello) . '</p><p style="margin:0 0 12px">' . $l1 . '</p><p style="margin:0">' . $l2 . '</p>'),
                    mail_text('Your password was changed', [$hello, $l1, $l2]), $conn);
                if (!$n_ok) emailcode_log($conn, 'EMAIL_SEND_FAILED', "password-changed notice to $notify_to was NOT delivered: $n_why");
            }

            $step = 'done';
            $message = "✅ Password changed successfully! You can now login with your new password.";
            $message_type = "success";
        } else {
            $message = "❌ Failed to update password. Please try again.";
            $message_type = "error";
            $step = 'newpwd';
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - Mood Book Finder</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --primary: #9c3b2e; --primary-dark: #7a2c22; --secondary: #1c1712;
            --text: #d8c9a8; --text-muted: #a89a80; --accent: #b6883f;
            --success: #4d7a4a; --error: #b0392b;
            --glow: 0 0 15px rgba(156,59,46,0.4); --transition: all 0.3s ease;
        }
        * { margin:0; padding:0; box-sizing:border-box; }
        body {
            font-family: 'IBM Plex Sans', sans-serif;
            background: linear-gradient(135deg, var(--secondary) 0%, #2a2116 100%);
            min-height: 100vh; display: flex; justify-content: center;
            align-items: center; color: var(--text); padding: 20px;
        }
        .container-wrap { position: relative; width: 100%; max-width: 400px; }
        .back-btn {
            position: absolute; top: -44px; right: 0;
            background: rgba(156,59,46,0.15); color: var(--primary);
            border: 1px solid rgba(156,59,46,0.3); border-radius: 0;
            padding: 6px 14px; font-size: var(--fs-xs,0.75rem); font-weight: 600;
            cursor: pointer; text-decoration: none; transition: var(--transition);
        }
        .back-btn:hover { background: var(--primary); color: white; }
        #container {
            background: rgba(28,23,18,0.92); padding: 32px; border-radius: 0;
            box-shadow: 0 15px 35px rgba(0,0,0,0.5), var(--glow);
            backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.1);
        }
        .logo { text-align: center; margin-bottom: 8px; }
        .logo i { font-size: var(--fs-3xl,2.25rem); color: var(--primary); }
        h2 {
            text-align: center; margin-bottom: 6px; font-size: var(--fs-xl,1.375rem); font-weight: 300;
            background: linear-gradient(135deg, var(--primary), var(--accent));
            -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text;
        }
        .subtitle { text-align: center; font-size: var(--fs-sm,0.8125rem); color: var(--text-muted); margin-bottom: 22px; }
        .steps { display: flex; justify-content: center; gap: 8px; margin-bottom: 24px; }
        .step-dot {
            width: 28px; height: 28px; border-radius: 50%; display: flex; align-items: center;
            justify-content: center; font-size: var(--fs-xs,0.75rem); font-weight: 700; border: 2px solid rgba(255,255,255,0.2);
            color: var(--text-muted);
        }
        .step-dot.active { border-color: var(--primary); background: rgba(156,59,46,0.2); color: var(--primary); }
        .step-dot.done { border-color: var(--success); background: rgba(77,122,74,0.15); color: var(--success); }
        .step-line { width: 24px; height: 2px; background: rgba(255,255,255,0.1); align-self: center; }
        .form-group { margin-bottom: 15px; }
        label { display: block; font-size: var(--fs-sm,0.8125rem); color: var(--text-muted); margin-bottom: 5px; font-weight: 600; }
        .input-wrap { position: relative; }
        input { 
            width: 100%; padding: 11px 40px 11px 14px; border: 1px solid rgba(255,255,255,0.1);
            border-radius: 0; font-size: var(--fs-base,0.875rem); background: rgba(255,255,255,0.08); color: var(--text); transition: var(--transition);
        }
        input:focus { outline: none; border-color: var(--primary); background: rgba(255,255,255,0.12); box-shadow: 0 0 0 2px rgba(156,59,46,0.2); }
        .icon-btn { position: absolute; right: 12px; top: 50%; transform: translateY(-50%); background: none; border: none; color: var(--text-muted); cursor: pointer; padding: 0; }
        .hint { font-size: var(--fs-xs,0.75rem); margin-top: 4px; padding: 3px 8px; border-radius: 0; display: none; }
        .hint.valid { display: block; background: rgba(77,122,74,0.15); color: var(--success); }
        .hint.invalid { display: block; background: rgba(176,57,43,0.15); color: var(--error); }
        button[type="submit"] {
            width: 100%; padding: 13px; margin-top: 6px; border: none; border-radius: 0;
            font-size: var(--fs-base,0.875rem); background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white; font-weight: 600; cursor: pointer; transition: var(--transition);
            text-transform: uppercase; letter-spacing: 1px;
        }
        button[type="submit"]:hover { transform: translateY(-2px); box-shadow: 0 5px 15px rgba(156,59,46,0.4); }
        .message { margin-bottom: 16px; padding: 12px; border-radius: 0; font-size: var(--fs-base,0.875rem); font-weight: 600; text-align: center; }
        .message.success { background: rgba(77,122,74,0.15); border-left: 3px solid var(--success); color: var(--success); }
        .message.error { background: rgba(176,57,43,0.15); border-left: 3px solid var(--error); }
        .message.info { background: rgba(156,59,46,0.15); border-left: 3px solid var(--primary); color: #ddd6fe; }
        .links { text-align: center; margin-top: 18px; font-size: var(--fs-sm,0.8125rem); }
        .links a { color: var(--primary); text-decoration: none; font-weight: 600; }
        .links a:hover { color: var(--accent); }
        .pwd-reqs { background: rgba(255,255,255,0.04); border-radius: 0; padding: 10px 14px; margin-bottom: 12px; font-size: var(--fs-xs,0.75rem); }
        .pwd-reqs p { color: var(--text-muted); font-weight: 600; margin-bottom: 4px; }
        .req { color: var(--text-muted); margin: 2px 0; transition: var(--transition); }
        .req.met { color: var(--success); }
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
            <p class="lo-catalog">Circulation Desk &middot; Lost Card</p>
            <h1 class="lo-hero">Lost your <em>card</em>? We&rsquo;ll stamp you a new one.</h1>
            <p class="lo-hero-sub">Follow the short steps to verify your email and choose a fresh password.</p>
        </div>
        <div class="lo-side-footer"><span class="rule"></span><span>Stamped <?php echo date("M j, Y"); ?></span></div>
    </div>
    <div class="lo-form-panel">
    <div id="container">
        <div class="lo-punch"></div>
        <p class="lo-kicker">Password Reset</p>
        <h2 class="lo-title">Forgot password</h2>
        <p class="lo-sub">Reset your account password</p>
        <div class="lo-perf"></div>

        <div class="steps">
            <div class="step-dot <?php echo ($step=='email') ? 'active' : (($step != 'email') ? 'done' : ''); ?>">1</div>
            <div class="step-line"></div>
            <div class="step-dot <?php echo ($step=='token') ? 'active' : (($step=='newpwd'||$step=='done') ? 'done' : ''); ?>">2</div>
            <div class="step-line"></div>
            <div class="step-dot <?php echo ($step=='newpwd') ? 'active' : ($step=='done' ? 'done' : ''); ?>">3</div>
            <div class="step-line"></div>
            <div class="step-dot <?php echo $step=='done' ? 'done' : ''; ?>"><i class="fas fa-check" style="font-size:var(--fs-xs,0.75rem);"></i></div>
        </div>

        <?php if ($message): ?>
        <div class="message <?php echo $message_type; ?>"><?php echo $message; ?></div>
        <?php endif; ?>

        <?php if ($step === 'email'): ?>
        <form method="POST">
            <input type="hidden" name="step" value="email">
            <div class="form-group">
                <label>EMAIL ADDRESS</label>
                <div class="input-wrap">
                    <input type="email" name="email" placeholder="Enter your registered email"
                           value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" required autofocus>
                    <span class="icon-btn"><i class="fas fa-envelope"></i></span>
                </div>
            </div>
            <button type="submit"><i class="fas fa-paper-plane"></i> Send Reset Code</button>
        </form>

        <?php elseif ($step === 'token'): ?>
        <form method="POST">
            <input type="hidden" name="step" value="token">
            <div class="form-group">
                <label>ENTER 6-DIGIT CODE</label>
                <div class="input-wrap">
                    <input type="text" name="token" placeholder="••••••" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code"
                           maxlength="6" style="letter-spacing:10px;text-align:center;font-size:var(--fs-lg,1.125rem);font-weight:700;" required autofocus>
                    <span class="icon-btn"><i class="fas fa-key"></i></span>
                </div>
            </div>
            <button type="submit"><i class="fas fa-check"></i> Verify Code</button>
        </form>
        <form method="POST" style="text-align:center;margin-top:14px"><input type="hidden" name="step" value="token"><input type="hidden" name="resend" value="1"><button type="submit" style="background:none;border:0;box-shadow:none;width:auto;color:var(--accent);text-decoration:underline;font-size:var(--fs-xs,0.75rem);cursor:pointer;padding:4px"><i class="fas fa-rotate"></i> Send a new code</button></form>

        <?php elseif ($step === 'newpwd'): ?>
        <form method="POST">
            <input type="hidden" name="step" value="newpwd">
            <div class="form-group">
                <label>NEW PASSWORD</label>
                <div class="input-wrap">
                    <input type="password" name="new_password" id="newPwd" placeholder="Enter new password"
                           oninput="checkPwdReset(this)" required autofocus>
                    <button type="button" class="icon-btn" onclick="togglePwd('newPwd','eyeNew')">
                        <i class="fas fa-eye" id="eyeNew"></i>
                    </button>
                </div>
                <div id="newpwd-hint" class="hint" style="display:none;"></div>
            </div>
            <div class="pwd-reqs">
                <p><i class="fas fa-info-circle"></i> Password must have:</p>
                <div class="req" id="r-len"><i class="fas fa-circle-dot"></i> At least 8 characters</div>
                <div class="req" id="r-upper"><i class="fas fa-circle-dot"></i> One uppercase letter</div>
                <div class="req" id="r-lower"><i class="fas fa-circle-dot"></i> One lowercase letter</div>
                <div class="req" id="r-num"><i class="fas fa-circle-dot"></i> One number</div>
            </div>
            <div class="form-group">
                <label>CONFIRM NEW PASSWORD</label>
                <div class="input-wrap">
                    <input type="password" name="confirm_new_password" id="confirmNewPwd"
                           placeholder="Re-enter new password" oninput="checkConfirmReset(this)" required>
                    <button type="button" class="icon-btn" onclick="togglePwd('confirmNewPwd','eyeConfirm')">
                        <i class="fas fa-eye" id="eyeConfirm"></i>
                    </button>
                </div>
                <div id="confirm-new-hint" class="hint"></div>
            </div>
            <button type="submit"><i class="fas fa-save"></i> Save New Password</button>
        </form>

        <?php elseif ($step === 'done'): ?>
        <div style="text-align:center; padding: 16px 0;">
            <i class="fas fa-check-circle" style="font-size: 3rem; color: var(--success); margin-bottom: 12px;"></i>
            <p style="margin-bottom: 20px; color: var(--text-muted);">Your password has been updated successfully.</p>
            <a href="login.php" style="display:inline-block;padding:12px 28px;background:linear-gradient(135deg,#9c3b2e,#7a2c22);color:white;border-radius:0;text-decoration:none;font-weight:600;font-size:var(--fs-base,0.875rem);">
                <i class="fas fa-sign-in-alt"></i> Login Now
            </a>
        </div>
        <?php endif; ?>

        <?php if ($step !== 'done'): ?>
        <div class="links">
            <a href="login.php"><i class="fas fa-arrow-left"></i> Back to Login</a>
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

    function checkPwdReset(input) {
        const v = input.value;
        const hint = document.getElementById('newpwd-hint');
        const reqs = {
            'r-len': v.length >= 8,
            'r-upper': /[A-Z]/.test(v),
            'r-lower': /[a-z]/.test(v),
            'r-num': /[0-9]/.test(v)
        };
        let allMet = true;
        for (const [id, met] of Object.entries(reqs)) {
            document.getElementById(id).className = 'req ' + (met ? 'met' : '');
            if (!met) allMet = false;
        }
        if (!v) { hint.className = 'hint'; return; }
        hint.textContent = allMet ? '✓ Strong password' : 'Does not meet requirements';
        hint.className = allMet ? 'hint valid' : 'hint invalid';
    }

    function checkConfirmReset(input) {
        const hint = document.getElementById('confirm-new-hint');
        const pwd = document.getElementById('newPwd').value;
        const v = input.value;
        if (!v) { hint.className = 'hint'; return; }
        const match = v === pwd;
        hint.textContent = match ? '✓ Passwords match' : 'Passwords do not match';
        hint.className = match ? 'hint valid' : 'hint invalid';
    }
</script>
</body>
</html>
