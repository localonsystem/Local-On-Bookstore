<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once "audit_helper.php";
require_once __DIR__ . "/validation_helper.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== 'admin') {
    header("Location: login.php");
    exit();
}

$admin_id = $_SESSION["user_id"];
$_admin_uname = $_SESSION["username"];
$message = $error = "";

audit_log($conn, $admin_id, $_admin_uname, 'MANAGE_USERS_VIEW', 'Viewed Manage Users page');

function isStrongPassword($p) {
    return strlen($p) >= LIM_PASSWORD_MIN && strlen($p) <= LIM_PASSWORD_MAX && preg_match('/[A-Z]/', $p) && preg_match('/[a-z]/', $p)
        && preg_match('/[0-9]/', $p) && preg_match('/[!@#$%^&*]/', $p);
}

require_once __DIR__ . '/rental_helper.php';
if ($_SERVER["REQUEST_METHOD"] == "POST") {

    if (isset($_POST["delete_user"])) {
        $uid = intval($_POST["user_id"]);
        require_once __DIR__ . '/rental_helper.php';
        $blockers = user_delete_blockers($conn, $uid);
        $tq = $conn->query("SELECT role FROM users WHERE user_id = $uid AND deleted_at IS NULL"); $trow = $tq ? $tq->fetch_assoc() : null;
        if ($uid == $admin_id) { $error = "You cannot delete your own account."; }
        elseif ($trow && $trow['role'] === 'admin' && count_active_admins($conn, $uid) < 1) { $error = "This is the last remaining admin, so it can't be deleted. Make another admin first."; }
        elseif ($blockers) { $error = "Can't delete this user yet: " . implode(', ', $blockers) . "."; }
        else {
            if (soft_delete_user($conn, $uid)) {
                $message = "Account deleted. Its rentals, sales and history are kept — purge it from \"Deleted accounts\" below to erase them for good.";
                audit_log($conn, $admin_id, $_admin_uname, 'USER_DELETED', "Deleted user ID: $uid (records kept)");
            } else { $error = "Could not delete this account."; }
        }
    }

    elseif (isset($_POST["purge_user"])) {
        $uid = intval($_POST["user_id"]);
        if (purge_deleted_user($conn, $uid)) {
            $message = "Deleted account and all of its records permanently erased.";
            audit_log($conn, $admin_id, $_admin_uname, 'USER_PURGED', "Permanently purged deleted user ID: $uid and their records");
        } else { $error = "Only an already-deleted account can be purged."; }
    }

    elseif (isset($_POST["clear_noshows"])) {
        $uid = intval($_POST["user_id"]);
        $conn->query("UPDATE reservations SET strike_waived = 1 WHERE user_id = $uid AND status = 'expired'");
        $message = "No-show strikes cleared.";
        audit_log($conn, $admin_id, $_admin_uname, 'NOSHOWS_CLEARED', "Cleared no-show strikes for user ID: $uid");
    }

    elseif (isset($_POST["lift_ban"])) {
        $uid = intval($_POST["user_id"]);
        require_once __DIR__ . '/rental_helper.php';
        $owing = user_delete_blockers($conn, $uid);
        if ($owing) { $error = "Can't lift the ban yet: " . implode(', ', $owing) . "."; }
        else {
            $s = $conn->prepare("UPDATE users SET banned_at = NULL, ban_reason = NULL WHERE user_id = ?");
            $s->bind_param("i", $uid); $s->execute(); $s->close();
            $message = "Ban lifted.";
            audit_log($conn, $admin_id, $_admin_uname, 'USER_UNBANNED', "Lifted ban for user ID $uid (balance settled in cash)");
        }
    }

    elseif (isset($_POST["update_role"])) {
        $uid      = intval($_POST["user_id"]);
        $new_role = $_POST["role"];
        if ($uid == $admin_id) { $error = "You cannot change your own role."; }
        elseif (!in_array($new_role, ['admin','user'])) { $error = "Invalid role."; }
        elseif ($new_role !== 'admin' && count_active_admins($conn, $uid) < 1) { $error = "This is the last remaining admin, so it can't be changed to a user. Make another admin first."; }
        else {
            $s = $conn->prepare("UPDATE users SET role = ? WHERE user_id = ?");
            $s->bind_param("si", $new_role, $uid);
            $message = $s->execute() ? "Role updated." : "Error: " . $conn->error;
            if (strpos($message, 'updated') !== false) audit_log($conn, $admin_id, $_admin_uname, 'USER_ROLE_UPDATED', "Changed role for user ID $uid to: $new_role");
            $s->close();
        }
    }

    elseif (isset($_POST["edit_user"])) {
        $uid        = intval($_POST["user_id"]);
        $username   = v_clean($_POST["username"]   ?? '');
        $surname    = v_clean($_POST["surname"]    ?? '');
        $middle     = v_clean($_POST["middle_name"]?? '');
        $last       = v_clean($_POST["last_name"]  ?? '');
        $email      = v_clean($_POST["email"]      ?? '');
        $birthday   = !empty($_POST["birthday"]) ? $_POST["birthday"] : null;
        $gender     = !empty($_POST["gender"])   ? $_POST["gender"]   : null;
        $new_role   = $_POST["role"]  ?? 'user';
        $new_pass   = $_POST["new_password"] ?? '';
        $conf_pass  = $_POST["confirm_password"] ?? '';

        if ($e = v_username($username)) { $error = $e; }
        elseif ($e = v_email($email, true)) { $error = $e; }
        elseif ($e = v_person_name($surname, "Surname")) { $error = $e; }
        elseif ($e = v_person_name($middle, "Middle name")) { $error = $e; }
        elseif ($e = v_person_name($last, "Last name")) { $error = $e; }
        elseif ($birthday !== null && ($e = v_birthday($birthday))) { $error = $e; }
        elseif ($e = v_gender($gender ?? '')) { $error = $e; }
        elseif (!in_array($new_role, ['admin','user'], true)) { $error = "Invalid role."; }
        elseif ($new_role !== 'admin' && count_active_admins($conn, $uid) < 1) { $error = "This is the last remaining admin, so its role can't be changed. Make another admin first."; }
        elseif (!empty($new_pass) && $new_pass !== $conf_pass) { $error = "Passwords do not match."; }
        elseif (!empty($new_pass) && !isStrongPassword($new_pass)) { $error = "Password must be 8–64 chars with uppercase, lowercase, number, and special char (!@#\$%^&*)."; }
        else {
            $chk = $conn->prepare("SELECT user_id FROM users WHERE username = ? AND user_id != ?");
            $chk->bind_param("si", $username, $uid);
            $chk->execute();
            if ($chk->get_result()->num_rows > 0) { $error = "Username already taken."; }
            $chk->close();

            if (empty($error)) {
                if (!empty($new_pass)) {
                    $hashed = password_hash($new_pass, PASSWORD_DEFAULT);
                    $s = $conn->prepare("UPDATE users SET username=?, password=?, email=?, role=?, surname=?, middle_name=?, last_name=?, birthday=?, gender=? WHERE user_id=?");
                    $s->bind_param("sssssssssi", $username, $hashed, $email, $new_role, $surname, $middle, $last, $birthday, $gender, $uid);
                } else {
                    $s = $conn->prepare("UPDATE users SET username=?, email=?, role=?, surname=?, middle_name=?, last_name=?, birthday=?, gender=? WHERE user_id=?");
                    $s->bind_param("ssssssssi", $username, $email, $new_role, $surname, $middle, $last, $birthday, $gender, $uid);
                }
                if ($s->execute()) {
                    $message = "User updated successfully!";
                    audit_log($conn, $admin_id, $_admin_uname, 'USER_UPDATED', "Admin updated user ID $uid (username: $username, role: $new_role)");
                    $log = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'UPDATE', 'Users', ?, ?)");
                    $det = "Admin updated user ID $uid ($username)";
                    $log->bind_param("iis", $admin_id, $uid, $det);
                    $log->execute(); $log->close();
                } else { $error = "Error: " . $conn->error; }
                $s->close();
            }
        }
    }
}

$search_q = trim($_GET['search'] ?? '');
if ($search_q) {
    $like = "%$search_q%";
    $users_stmt = $conn->prepare("SELECT user_id, username, email, surname, middle_name, last_name, birthday, gender, role, profile_picture, created_at, banned_at FROM users WHERE deleted_at IS NULL AND (username LIKE ? OR email LIKE ? OR surname LIKE ? OR last_name LIKE ?) ORDER BY created_at DESC");
    $users_stmt->bind_param("ssss", $like, $like, $like, $like);
} else {
    $users_stmt = $conn->prepare("SELECT user_id, username, email, surname, middle_name, last_name, birthday, gender, role, profile_picture, created_at, banned_at FROM users WHERE deleted_at IS NULL ORDER BY created_at DESC");
}
$users_stmt->execute();
$users = $users_stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Manage Users</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
body{font-family:'IBM Plex Sans', sans-serif;margin:0;background:#f1e8d6;color:#241d15;padding:20px}
.container{max-width:1920px;margin:0 auto}
.msg{padding:12px 16px;margin-bottom:16px;border-radius:0;border-left:4px solid}
.msg.ok{background:#e0e8d2;color:#3d5f39;border-left-color:#4d7a4a}
.msg.err{background:#efd5cf;color:#7a2c22;border-left-color:#b0392b}
table{width:100%;border-collapse:collapse;background:#f7f1e3;border-radius:0;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.1)}
th,td{padding:12px 15px;text-align:left;border-bottom:1px solid #e3d6b8}
th{background:#1c1712;color:white;font-weight:600}
tr:hover{background:#f1e8d6}
.btn{padding:6px 12px;border:none;border-radius:0;cursor:pointer;font-size:var(--fs-xs,0.75rem);margin:2px;transition:.2s}
.btn:hover{opacity:.85}
.btn-danger{background:#b0392b;color:white}
.btn-edit{background:#9c3b2e;color:white}
.btn-save{background:#9c3b2e;color:white}
.btn-cancel{background:#8a7d68;color:white}
.btn-primary{background:#9c3b2e;color:white}
select{padding:5px 8px;border-radius:0;border:1px solid #d8c9a8;font-size:var(--fs-sm,0.8125rem)}
.user-avatar{width:38px;height:38px;border-radius:50%;object-fit:cover;border:2px solid #e3d6b8}
.role-badge{padding:2px 8px;border-radius:0;font-size:var(--fs-xs,0.75rem);font-weight:700;text-transform:uppercase}
.role-admin{background:#b0392b;color:white}
.role-user{background:#4d7a4a;color:white}

.search-bar{display:flex;gap:10px;align-items:center;margin-bottom:18px;background:#f7f1e3;padding:14px 18px;border-radius:0;box-shadow:0 2px 8px rgba(0,0,0,.08)}
.search-bar input{flex:1;padding:9px 14px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem)}
.search-bar input:focus{outline:none;border-color:#9c3b2e}

.edit-row{display:none}
.edit-panel{background:#efe3cc;border-left:4px solid #9c3b2e;border-radius:0;padding:18px;margin:4px 0}
.edit-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:14px}
.edit-field{display:flex;flex-direction:column;gap:4px}
.edit-field label{font-size:var(--fs-xs,0.75rem);font-weight:600;color:#4a4034}
.edit-field input,.edit-field select{padding:8px 10px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-sm,0.8125rem)}
.edit-field input:focus,.edit-field select:focus{outline:none;border-color:#9c3b2e}
.pass-hint{font-size:var(--fs-xs,0.75rem);color:#7d705b;margin-top:2px}
.edit-actions{display:flex;gap:8px;margin-top:4px}
.header-row{display:block;margin-bottom:20px}
.header-row h2{margin-bottom:10px}
.header-row .hdr-actions{display:flex;align-items:center;gap:10px}
.header-row .role-badge{background:#9c3b2e;color:white;padding:4px 12px;border-radius:0;font-size:var(--fs-base,0.875rem);display:inline-block}
.header-row h2{margin:0;color:#1c1712}
.mail-strip{display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin:0 0 20px;padding:12px 16px;border:1px solid #e0d5bb;background:#fbf6e9;font-size:var(--fs-sm,0.8125rem);color:#5a4f3f}
.mail-strip .mail-msg{font-size:var(--fs-xs,0.75rem)}
.mail-strip .mail-msg.err{color:#b0392b}.mail-strip .mail-msg.ok{color:#3d5f39}
</style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script>window.LO_BUSY = function () { return window.loEditIsOpen && window.loEditIsOpen(); };</script>
<script>window.LO_LIVE = 'users';</script>
<script src="localon.js" defer></script>
<script>
document.addEventListener('DOMContentLoaded', async () => {
    const st = document.getElementById('mailState'), btn = document.getElementById('mailTestBtn'), msg = document.getElementById('mailMsg');
    if (!st) return;
    try {
        const j = await (await fetch('mail_test.php', {credentials: 'same-origin'})).json();
        st.innerHTML = j.configured ? '<i class="fa fa-envelope-circle-check"></i> E-mail settings found in .env — press the button to confirm a message really arrives.'
                                    : '<i class="fa fa-triangle-exclamation"></i> <strong>E-mail is not set up.</strong> New members cannot register and nobody can reset a password until it is.';
        if (!j.configured && j.issues) { msg.className = 'mail-msg err'; msg.textContent = j.issues.join(' '); }
        btn.style.display = '';
    } catch (e) { st.textContent = 'E-mail status unavailable.'; }
    btn.addEventListener('click', async () => {
        btn.disabled = true; msg.className = 'mail-msg'; msg.textContent = 'Sending… (this can take a few seconds)';
        try {
            const r = await fetch('mail_test.php', {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: 'send=1'});
            const j = await r.json();
            msg.textContent = j.message || (j.ok ? 'Sent.' : 'Failed.'); msg.className = 'mail-msg ' + (j.ok ? 'ok' : 'err');
        } catch (e) { msg.textContent = 'Could not reach the server.'; msg.className = 'mail-msg err'; }
        btn.disabled = false;
    });
});
</script>
</head>
<body>
<div class="container">
    <div class="page-head">
        <h2 class="page-title"><i class="fa fa-users"></i> Manage Users</h2>
        <div class="page-actions">
            <span class="role-badge"><?php echo htmlspecialchars($_SESSION["role"] ?? "admin"); ?></span>
            <button type="button" class="page-back" onclick="window.parent.showContent('dashboard')"><i class="fas fa-arrow-left"></i> Back</button>
        </div>
    </div>


    <div class="mail-strip" id="mailStrip">
        <span id="mailState"><i class="fa fa-envelope"></i> E-mail: checking…</span>
        <button type="button" class="btn btn-cancel" id="mailTestBtn" style="display:none"><i class="fa fa-paper-plane"></i> Send test e-mail</button>
        <span id="mailMsg" class="mail-msg"></span>
    </div>
    <?php if ($message): ?><div class="msg ok"><i class="fa fa-check-circle"></i> <?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error):   ?><div class="msg err"><i class="fa fa-exclamation-circle"></i> <?= htmlspecialchars($error) ?></div><?php endif; ?>

    <div class="joined-card">
    <form method="GET" class="search-bar joined-top">
        <i class="fa fa-search" style="color:#a39679"></i>
        <input type="text" name="search" placeholder="Search by username, email, or name…" value="<?= htmlspecialchars($search_q) ?>">
        <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i> Search</button>
        <?php if ($search_q): ?><a href="?" style="text-decoration:none"><button type="button" class="btn btn-cancel"><i class="fa fa-times"></i> Clear</button></a><?php endif; ?>
    </form>

    <div class="joined-bottom" style="overflow-x:auto">
    <table id="usersTable">
        <thead>
            <tr>
                <th>Avatar</th><th>Username</th><th>Name</th><th>Email</th><th>Role</th><th>Joined</th><th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php $count = 0; while ($u = $users->fetch_assoc()): $count++; ?>
            <tr id="user-row-<?= $u['user_id'] ?>">
                <td><img src="<?= htmlspecialchars(avatar_path($u['profile_picture'] ?? '')) ?>" alt="" class="user-avatar"></td>
                <td><strong><?= htmlspecialchars($u['username']) ?></strong><?php if ($u['user_id'] == $admin_id): ?> <span style="color:#a39679;font-size:var(--fs-xs,0.75rem)">(You)</span><?php endif; ?></td>
                <td><?= htmlspecialchars(trim(($u['surname'] ?? '') . ' ' . ($u['last_name'] ?? ''))) ?: '<span style="color:#a39679">—</span>' ?></td>
                <td><?= htmlspecialchars($u['email'] ?? '') ?: '<span style="color:#a39679">—</span>' ?></td>
                <td><span class="role-badge role-<?= $u['role'] ?>"><?= $u['role'] ?></span></td>
                <td><?= date('M j, Y', strtotime($u['created_at'])) ?></td>
                <td>
                    <?php if ($u['user_id'] != $admin_id): ?>
                      <div class="act-pair">
                        <button class="btn btn-edit" onclick="toggleEdit(<?= $u['user_id'] ?>)"><i class="fa fa-edit"></i> Edit</button>
                        <?php if (($u['role'] ?? '') === 'user' && ($ni = noshow_info($conn, $u['user_id'])) && $ni['strikes'] > 0): ?>
                        <form style="display:inline" method="POST" onsubmit="return confirm('Forgive this member\'s no-shows and lift any reservation pause?')">
                            <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                            <button type="submit" name="clear_noshows" class="btn btn-edit" title="<?= (int)$ni['strikes'] ?> no-show(s)<?= $ni['blocked'] ? ', reservations paused' : '' ?>"><i class="fa fa-user-clock"></i> No-shows (<?= (int)$ni['strikes'] ?>)</button>
                        </form>
                        <?php endif; ?>
                        <?php if (!empty($u['banned_at'])): ?>
                        <form style="display:inline" method="POST" onsubmit="return confirm('Lift this ban? Only do this after the balance was paid in cash.')">
                            <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                            <button type="submit" name="lift_ban" class="btn btn-edit"><i class="fa fa-unlock"></i> Lift ban</button>
                        </form>
                        <?php endif; ?>
                        <form style="display:inline" method="POST" onsubmit="return confirm('Delete this user?')">
                            <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                            <button type="submit" name="delete_user" class="btn btn-delete"><i class="fa fa-trash"></i> Delete</button>
                        </form>
                      </div>
                    <?php else: ?>
                        <span style="color:#a39679;font-size:var(--fs-xs,0.75rem)">Current Admin</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php if ($u['user_id'] != $admin_id): ?>
            <tr class="edit-row" id="edit-row-<?= $u['user_id'] ?>">
                <td colspan="7" style="padding:0;border-bottom:2px solid #9c3b2e">
                    <div class="edit-panel">
                        <form method="POST">
                            <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                            <div class="edit-grid">
                                <div class="edit-field">
                                    <label>Username *</label>
                                    <input type="text" name="username" value="<?= htmlspecialchars($u['username']) ?>" required>
                                </div>
                                <div class="edit-field">
                                    <label>First Name (Surname)</label>
                                    <input type="text" name="surname" value="<?= htmlspecialchars($u['surname'] ?? '') ?>">
                                </div>
                                <div class="edit-field">
                                    <label>Middle Name</label>
                                    <input type="text" name="middle_name" value="<?= htmlspecialchars($u['middle_name'] ?? '') ?>">
                                </div>
                                <div class="edit-field">
                                    <label>Last Name</label>
                                    <input type="text" name="last_name" value="<?= htmlspecialchars($u['last_name'] ?? '') ?>">
                                </div>
                                <div class="edit-field">
                                    <label>Email</label>
                                    <input type="email" name="email" value="<?= htmlspecialchars($u['email'] ?? '') ?>">
                                </div>
                                <div class="edit-field">
                                    <label>Birthday</label>
                                    <input type="date" name="birthday" min="<?= earliest_birthday() ?>" max="<?= latest_birthday() ?>" value="<?= htmlspecialchars(!empty($u['birthday']) && $u['birthday'] !== '0000-00-00' ? $u['birthday'] : '') ?>">
                                </div>
                                <div class="edit-field">
                                    <label>Gender</label>
                                    <select name="gender">
                                        <option value="">— Select —</option>
                                        <option value="Male"   <?= ($u['gender']??'')=='Male'   ?'selected':'' ?>>Male</option>
                                        <option value="Female" <?= ($u['gender']??'')=='Female' ?'selected':'' ?>>Female</option>
                                        <option value="Other"  <?= ($u['gender']??'')=='Other'  ?'selected':'' ?>>Prefer not to say</option>
                                    </select>
                                </div>
                                <div class="edit-field">
                                    <label>Role</label>
                                    <select name="role">
                                        <option value="user"  <?= $u['role']=='user'  ?'selected':'' ?>>User</option>
                                        <option value="admin" <?= $u['role']=='admin' ?'selected':'' ?>>Admin</option>
                                    </select>
                                </div>
                            </div>
                            <div style="border-top:1px solid #e8dcc0;padding-top:12px;margin-top:4px">
                                <div style="font-size:var(--fs-xs,0.75rem);font-weight:700;color:#4a4034;margin-bottom:8px"><i class="fa fa-lock"></i> Change Password <span style="font-weight:400;color:#a39679">(leave blank to keep current)</span></div>
                                <div class="edit-grid">
                                    <div class="edit-field">
                                        <label>New Password</label>
                                        <input type="password" name="new_password" id="np_<?= $u['user_id'] ?>" oninput="checkPass(<?= $u['user_id'] ?>)" autocomplete="new-password">
                                        <span class="pass-hint">6+ chars, uppercase, lowercase, number, special (!@#$%^&*)</span>
                                    </div>
                                    <div class="edit-field">
                                        <label>Confirm Password</label>
                                        <input type="password" name="confirm_password" id="cp_<?= $u['user_id'] ?>" oninput="checkPass(<?= $u['user_id'] ?>)" autocomplete="new-password">
                                        <div id="pm_<?= $u['user_id'] ?>" style="font-size:var(--fs-xs,0.75rem);margin-top:2px"></div>
                                    </div>
                                </div>
                            </div>
                            <div class="edit-actions">
                                <button type="submit" name="edit_user" class="btn btn-save"><i class="fa fa-save"></i> Save Changes</button>
                                <button type="button" class="btn btn-cancel" onclick="toggleEdit(<?= $u['user_id'] ?>)"><i class="fa fa-times"></i> Cancel</button>
                            </div>
                        </form>
                    </div>
                </td>
            </tr>
            <?php endif; ?>
        <?php endwhile; ?>
        <?php if ($count === 0): ?>
            <tr><td colspan="7" style="text-align:center;padding:30px;color:#a39679">No users found.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    </div>

    <?php
    $gone = $conn->query("SELECT u.user_id, u.username, u.role, u.deleted_at,
                                 (SELECT COUNT(*) FROM rentals r WHERE r.user_id = u.user_id) AS n_rent,
                                 (SELECT COUNT(*) FROM sales s WHERE s.user_id = u.user_id) AS n_sales,
                                 (SELECT COUNT(*) FROM reservations v WHERE v.user_id = u.user_id) AS n_res
                            FROM users u WHERE u.deleted_at IS NOT NULL ORDER BY u.deleted_at DESC");
    if ($gone && $gone->num_rows > 0): ?>
    <div class="joined-card" style="margin-top:24px">
        <div class="joined-top" style="padding:14px 18px"><strong><i class="fa fa-box-archive"></i> Deleted accounts</strong>
            <span style="color:#6b5f4d;font-size:var(--fs-sm,0.8125rem)"> — they can't sign in, but their rentals, sales and history are kept until you purge them.</span></div>
        <div class="joined-bottom" style="overflow-x:auto"><table>
            <thead><tr><th>Account</th><th>Role</th><th>Deleted</th><th>Records kept</th><th>Actions</th></tr></thead><tbody>
            <?php while ($g = $gone->fetch_assoc()): ?>
                <tr><td><?= htmlspecialchars($g['username']) ?></td><td><?= htmlspecialchars($g['role']) ?></td>
                    <td><?= date('M j, Y g:i A', strtotime($g['deleted_at'])) ?></td>
                    <td><?= (int)$g['n_rent'] ?> rental(s) · <?= (int)$g['n_res'] ?> reservation(s) · <?= (int)$g['n_sales'] ?> sale record(s)</td>
                    <td><form method="POST" style="display:inline" onsubmit="return confirm('PERMANENTLY erase this account and ALL of its rentals, sales and history? This cannot be undone.')">
                        <input type="hidden" name="user_id" value="<?= (int)$g['user_id'] ?>">
                        <button type="submit" name="purge_user" class="btn btn-delete"><i class="fa fa-fire"></i> Purge permanently</button></form></td></tr>
            <?php endwhile; ?></tbody></table></div>
    </div>
    <?php endif; ?>
</div>

<script>
function toggleEdit(uid) {
    const row = document.getElementById('edit-row-' + uid);
    const f = n => { const e = row.querySelector('[name="' + n + '"]'); return e ? e.value : ''; };
    const role = f('role');
    loEditToggle(row, { xl: true, kicker: 'Edit User', icon: 'fa-user-pen', title: f('username'), sub: role ? role.charAt(0).toUpperCase() + role.slice(1) + ' account' : '' });
}

function checkPass(uid) {
    const np = document.getElementById('np_' + uid).value;
    const cp = document.getElementById('cp_' + uid).value;
    const msg = document.getElementById('pm_' + uid);
    if (!np && !cp) { msg.textContent = ''; return; }
    if (np !== cp) { msg.style.color = '#b0392b'; msg.textContent = '✗ Passwords do not match'; }
    else { msg.style.color = '#4d7a4a'; msg.textContent = '✓ Passwords match'; }
}

setTimeout(() => document.querySelectorAll('.msg').forEach(m => m.style.display='none'), 7000);
</script>
</body>
</html>
