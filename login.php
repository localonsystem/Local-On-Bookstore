<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once __DIR__ . '/login_guard.php';

$message = "";          
$username = "";         
$notifications = [];    

function logLoginAttempt($conn, $user_id, $username, $status, $ip_address = null) {
    if ($ip_address === null) {
        $ip_address = getUserIP();
    }
    
    try {
        $stmt = $conn->prepare("INSERT INTO login_attempts (user_id, username, ip_address, status, attempted_at) VALUES (?, ?, ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("isss", $user_id, $username, $ip_address, $status);
            $stmt->execute();
            return true;
        }
    } catch (Exception $e) {
        error_log("Failed to log login attempt: " . $e->getMessage());
    }
    return false;
}

function logSystemEvent($conn, $event_type, $event_message, $user_id = null) {
    $ip_address = getUserIP();
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown';
    
    try {
        $stmt = $conn->prepare("INSERT INTO system_logs (event_type, event_message, ip_address, user_agent, user_id) VALUES (?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param("ssssi", $event_type, $event_message, $ip_address, $user_agent, $user_id);
            $stmt->execute();
            return true;
        }
    } catch (Exception $e) {
        error_log("Failed to log system event: " . $e->getMessage());
    }
    return false;
}

function getUserIP() {
    return login_client_ip();   // forwarding headers are forgeable, so only the real connection address is used
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = mb_substr(trim($_POST["username"] ?? ''), 0, 30);
    $password = mb_substr(trim($_POST["password"] ?? ''), 0, 64);
    $ip_address = getUserIP();
    
    $bad_username_format = ($username !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $username));
    if ($bad_username_format) { $username = ''; }
    
    [$lock_seconds, $recent_failures] = login_guard_state($conn, $username, $ip_address);
    if ($lock_seconds > 0) {
        $message = "⛔ Locked out. Try again in " . sprintf('%02d:%02d', intdiv($lock_seconds, 60), $lock_seconds % 60);
        logSystemEvent($conn, "SECURITY_BLOCK", "Brute force protection triggered for username: $username from IP: $ip_address");
    } else {
        usleep(login_delay_us($recent_failures));

        if (empty($username) || empty($password)) {
            if (empty($username) && empty($password)) {
                $message = "⚠️ Enter username and password!";
            } elseif (!empty($bad_username_format)) {
                $message = "⚠️ Letters, numbers, _ only.";
            } elseif (empty($username)) {
                $message = "⚠️ Username is required!";
            } else {
                $message = "⚠️ Password is required!";
            }
            
            // Empty fields are not a password guess, so they do not count toward the timeout (still written to the system log)
            logSystemEvent($conn, "LOGIN_FAILED", "Empty credentials for username: $username", null);
            
        } else {
                try {
                    run_rental_maintenance($conn);
                    $stmt = $conn->prepare("SELECT user_id, username, password, email, role, profile_picture, banned_at FROM users WHERE username = ?");
                    if ($stmt) {
                        $stmt->bind_param("s", $username);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        $user = $result->fetch_assoc();

                        if ($user) {
                            if (password_verify($password, $user['password']) && !empty($user['banned_at'])) {
                                $_SESSION['banned_user_id'] = (int)$user['user_id'];
                                $_SESSION['banned_username'] = $user['username'];
                                logSystemEvent($conn, "LOGIN_BANNED", "Banned user {$user['username']} reached the ban notice", $user['user_id']);
                                header("Location: banned.php");
                                exit();
                            } elseif (password_verify($password, $user['password'])) {
                                $_SESSION["user_id"] = $user['user_id'];
                                $_SESSION["username"] = $user['username'];
                                $_SESSION["email"] = $user['email'] ?? '';
                                $_SESSION["role"] = $user['role'] ?? 'user';
                                $_SESSION["profile_picture"] = avatar_path($user['profile_picture'] ?? '');
                                $_SESSION["login_time"] = time();
                                $_SESSION["ip_address"] = $ip_address;
                                $_SESSION["user_agent"] = $_SERVER['HTTP_USER_AGENT'] ?? '';
                                
                                logLoginAttempt($conn, $user['user_id'], $username, 'success', $ip_address);
                                
                                require_once "audit_helper.php";
                                audit_log($conn, $user['user_id'], $user['username'], 'LOGIN_SUCCESS', "User logged in from IP: $ip_address");
                                
                                $history_stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, details) VALUES (?, 'LOGIN', 'Users', ?)");
                                if ($history_stmt) {
                                    $details = "User " . $user['username'] . " logged in successfully from IP: " . $ip_address;
                                    $history_stmt->bind_param("is", $user['user_id'], $details);
                                    $history_stmt->execute();
                                }
                                
                                logSystemEvent($conn, "LOGIN_SUCCESS", "User {$user['username']} logged in successfully", $user['user_id']);
                                
                                if ($user['role'] === 'admin') {
                                    header("Location: admin_dashboard.php");
                                } else {
                                    header("Location: user_dashboard.php");
                                }
                                exit();
                                
                            } else {
                                $message = "❌ Invalid username or password!";
                                logLoginAttempt($conn, $user['user_id'], $username, 'failed', $ip_address);
                                logSystemEvent($conn, "LOGIN_FAILED", "Invalid password for username: $username", $user['user_id']);
                            }
                        } else {
                            $message = "❌ Invalid username or password!";
                            logLoginAttempt($conn, null, $username, 'failed', $ip_address);
                            logSystemEvent($conn, "LOGIN_FAILED", "Invalid username: $username", null);
                        }
                    } else {
                        $message = "❌ Database error. Try again.";
                        logSystemEvent($conn, "DATABASE_ERROR", "Failed to prepare login statement for username: $username");
                    }
                } catch (Exception $e) {
                    $message = "❌ Database error. Try again.";
                    error_log("Login error: " . $e->getMessage());
                    logSystemEvent($conn, "DATABASE_ERROR", "Login exception: " . $e->getMessage());
                }
        }
    }
}

logSystemEvent($conn, "PAGE_ACCESS", "Login page accessed", null);
?>

<!DOCTYPE html>
<html lang="en">
<head>
<script>if (window.top !== window.self) { try { window.top.location.replace(window.location.href); } catch (e) { window.top.location = window.location.href; } }</script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In · Mood Book Finder</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="localon.css">
<script src="localon.js" defer></script>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        @keyframes slideDown { from { transform: translateY(-100%); opacity:0; } to { transform: translateY(0); opacity:1; } }
        .password-row { display: flex; align-items: flex-end; gap: 10px; }
        .password-row .input-wrap { flex: 1; }
        .peek {
            width: auto !important; margin: 0 !important; transform: none !important;
            font-family: 'IBM Plex Mono', monospace; font-size: var(--fs-xs,0.75rem); letter-spacing: 1px; text-transform: uppercase;
            background: none !important; border: none !important; color: var(--text-ink-muted) !important;
            cursor: pointer; padding: 6px 0 10px !important; transition: color .2s ease;
        }
        .peek:hover { color: var(--stamp) !important; background: none !important; }
        .loading-bar {
            position: absolute; left: 0; bottom: -2px; height: 2px; width: 0%;
            background: var(--stamp); transition: width 1.6s linear;
        }
        .loading-bar.run { width: 100%; }
        #motivationalQuote { display: none; }
    </style>
</head>
<body class="lo-auth">


<?php if (isset($_GET['db_recovered']) && $_GET['db_recovered'] == '1'): ?>
<div id="db-recovery-banner" style="
    position: fixed; top: 0; left: 0; right: 0; z-index: 9999;
    background: linear-gradient(135deg, #b0392b, #8f2d21);
    color: white; padding: 16px 24px;
    display: flex; align-items: center; gap: 14px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.4);
    font-family: 'IBM Plex Sans', sans-serif; font-size: var(--fs-md,1rem);
    animation: slideDown 0.5s ease;
">
    <i class="fas fa-database" style="font-size:var(--fs-xl,1.375rem); flex-shrink:0;"></i>
    <div style="flex:1">
        <strong style="font-size:var(--fs-md,1rem);">⚠ Database Corrupted — Auto-Recovery Initiated</strong><br>
        <span style="opacity:0.9; font-size:var(--fs-sm,0.8125rem);">The database was corrupted and has been automatically restored from the latest backup. You may now log in normally.</span>
    </div>
<button 
    type="button"
    onclick="this.parentElement.style.display='none'"
    class="dismiss-btn">
    ✕
</button></div>
<style>
@keyframes slideDown { from { transform: translateY(-100%); opacity:0; } to { transform: translateY(0); opacity:1; } }
</style>
<?php endif; ?>

<?php if (isset($_GET['recovery_success']) && $_GET['recovery_success'] == '1'): ?>
<div id="recovery-success-banner" style="
    position: fixed; top: 0; left: 0; right: 0; z-index: 9999;
    background: linear-gradient(135deg, #4d7a4a, #1e8449);
    color: white; padding: 16px 24px;
    display: flex; align-items: center; gap: 14px;
    box-shadow: 0 4px 20px rgba(0,0,0,0.4);
    font-family: 'IBM Plex Sans', sans-serif; font-size: var(--fs-md,1rem);
    animation: slideDown 0.5s ease;
">
    <i class="fas fa-check-circle" style="font-size:var(--fs-xl,1.375rem); flex-shrink:0;"></i>
    <div style="flex:1">
        <strong style="font-size:var(--fs-md,1rem);">✔ Database Restored Successfully</strong><br>
        <span style="opacity:0.9; font-size:var(--fs-sm,0.8125rem);">
            Recovery complete from:
            <code style="background:rgba(255,255,255,0.2);padding:1px 6px;border-radius:0;">
                <?php echo htmlspecialchars($_GET['file'] ?? 'backup file'); ?>
            </code>
            — Session terminated. Please log in again.
        </span>
    </div>
<button 
    type="button"
    onclick="this.parentElement.style.display='none'"
    class="dismiss-btn">
    ✕
</button>
</div>
<?php endif; ?>

    
<div class="lo-page">

    <div class="lo-side">
        <div class="lo-side-photo"></div>

        <div class="lo-seal">
            <svg viewBox="0 0 100 100" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="50" cy="50" r="47" stroke="#ece3d0" stroke-width="1.2" opacity="0.7"/>
                <circle cx="50" cy="50" r="39" stroke="#ece3d0" stroke-width="0.6" opacity="0.5"/>
                <path id="sealTop" d="M 14 50 A 36 36 0 0 1 86 50" fill="none"/>
                <path id="sealBottom" d="M 86 52 A 36 36 0 0 1 14 52" fill="none"/>
                <text font-family="IBM Plex Mono, monospace" font-size="7" letter-spacing="2.5" fill="#ece3d0">
                    <textPath href="#sealTop" startOffset="50%" text-anchor="middle">MOOD BOOK</textPath>
                </text>
                <text font-family="IBM Plex Mono, monospace" font-size="7" letter-spacing="2.5" fill="#ece3d0">
                    <textPath href="#sealBottom" startOffset="50%" text-anchor="middle">FINDER</textPath>
                </text>
                <path d="M50 38 C 44 33 34 34 34 43 C 34 51 50 62 50 62 C 50 62 66 51 66 43 C 66 34 56 33 50 38 Z" fill="none" stroke="#ece3d0" stroke-width="1" opacity="0.85" transform="translate(0,-4) scale(0.55) translate(41,38)"/>
            </svg>
        </div>

        <div class="lo-side-content">
            <p class="lo-catalog">Circulation Desk &middot; Members Only</p>
            <h1 class="lo-hero">Every good story starts with a <em>mood</em>.</h1>
            <p class="lo-hero-sub">Sign in to manage what you're renting and pick up new reads shelved for exactly how you feel today.</p>
        </div>

        <div class="lo-side-footer">
            <span class="rule"></span>
            <span>Stamped <?php echo date("M j, Y"); ?></span>
        </div>
    </div>

    <div class="lo-form-panel">
        <div id="container">
            <div class="lo-punch"></div>
            <p class="lo-kicker">Member Sign-In</p>
            <h2 class="lo-title">Welcome back</h2>
            <p class="lo-sub">New here? <a href="register.php">Create an account</a></p>
            <div class="lo-perf"></div>

            <form method="POST" action="" id="loginForm">
                <div class="form-group">
                    <label for="loginUsername">Username</label>
                    <div class="input-wrap">
                        <input type="text" name="username" id="loginUsername"
                               value="<?php echo htmlspecialchars($username); ?>"
                               required autocomplete="username">
                    </div>
                </div>

                <div class="form-group">
                    <label for="loginPassword">Password</label>
                    <div class="password-row">
                        <div class="input-wrap">
                            <input type="password" name="password" id="loginPassword" required>
                        </div>
                        <button type="button" class="peek" id="peekBtn" onclick="toggleLoginPwd()">Show</button>
                    </div>
                </div>

                <div class="msg-slot">
                <?php if ($message): ?>
                <div class="message <?php echo strpos($message, '❌') !== false || strpos($message, '⛔') !== false ? 'error' : ''; ?>" id="loginMsg"<?php if (!empty($lock_seconds)) echo ' data-lock="' . (int)$lock_seconds . '"'; ?>><?php echo $message; ?></div>
                <?php endif; ?>
                </div>

                <button type="submit" id="loginButton">
                    <span id="buttonText">Sign In</span>
                    <span class="loading-bar" id="loadingBar"></span>
                </button>

            </form>

            <div class="links">
                <a href="register.php">Create Account</a>
                <a href="forgot-password.php">Forgot Password</a>
            </div>

            <p class="security-badge">Est. <?php echo date("Y"); ?> &middot; Mood Book Finder</p>
        </div>
    </div>

</div>

    <script>
        // Deliberately no client-side username/password checks: the only feedback a login attempt
        // should give is the server's generic "Invalid username or password!"; anything more specific helps guess accounts.
        document.getElementById('loginForm').addEventListener('submit', function(e) {
            const button = document.getElementById('loginButton');
            document.getElementById('buttonText').textContent = 'Stamping…';
            document.getElementById('loadingBar').classList.add('run');
            setTimeout(function () { button.disabled = true; }, 0);
        });

        function toggleLoginPwd() {
            const input = document.getElementById('loginPassword');
            const btn = document.getElementById('peekBtn');
            const isHidden = input.type === 'password';
            input.type = isHidden ? 'text' : 'password';
            btn.textContent = isHidden ? 'Hide' : 'Show';
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.querySelector('input[name="username"]').focus();
        });

        (function () {
            const msg = document.getElementById('loginMsg');
            if (!msg) return;
            const lock = parseInt(msg.dataset.lock || '0', 10);
            if (!lock) { setTimeout(function () { msg.style.visibility = 'hidden'; }, 7000); return; }
            const btn = document.getElementById('loginButton');
            const end = Date.now() + lock * 1000;
            const fmt = function (n) { return (n < 10 ? '0' : '') + n; };
            btn.disabled = true;
            (function tick() {
                const left = Math.max(0, Math.ceil((end - Date.now()) / 1000));
                if (left <= 0) {
                    msg.style.visibility = 'hidden';
                    btn.disabled = false;
                    return;
                }
                msg.textContent = '⛔ Locked out. Try again in ' + fmt(Math.floor(left / 60)) + ':' + fmt(left % 60);
                setTimeout(tick, 250);
            })();
        })();
    </script>
</body>
</html>
