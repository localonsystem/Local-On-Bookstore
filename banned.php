<?php
// The only page a banned member can reach. No dashboard session exists for them (see db_connect.php / login.php).
require_once __DIR__ . '/session_boot.php';
require_once __DIR__ . '/db_connect.php';

if (empty($_SESSION['banned_user_id'])) { header("Location: login.php"); exit(); }
$uid = (int)$_SESSION['banned_user_id'];

$q = $conn->prepare("SELECT username, banned_at, ban_reason FROM users WHERE user_id = ? AND banned_at IS NOT NULL");
$q->bind_param("i", $uid); $q->execute();
$u = $q->get_result()->fetch_assoc(); $q->close();
if (!$u) { unset($_SESSION['banned_user_id'], $_SESSION['banned_username']); header("Location: login.php"); exit(); }

$deleted = false; $err = '';
$owing = user_delete_blockers($conn, $uid);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_account']) && $owing) {
    // Deleting the account would erase the unpaid balance — not allowed until it is paid at the store.
    $err = "You still have an unpaid balance or a book out (" . implode(', ', $owing) . "). Please settle it at the store first.";
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_account'])) {
    $uname_before = $u['username'];
    if (soft_delete_user($conn, $uid)) {
        @require_once __DIR__ . '/audit_helper.php';
        if (function_exists('audit_log')) audit_log($conn, null, $uname_before, 'BANNED_ACCOUNT_DELETED', "Banned account '{$uname_before}' was deleted by its owner (records kept)");
        $deleted = true;
        unset($_SESSION['banned_user_id'], $_SESSION['banned_username']);
    } else { $err = "Could not delete the account right now. Please try again."; }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Account Banned</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,500;1,6..72,500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script>if (window.top !== window.self) { window.top.location = window.location.href; }</script>
</head>
<body class="lo-auth">
<div style="max-width:520px;margin:8vh auto;padding:0 18px">
  <div style="background:#f7f1e3;border-top:5px solid #9c3b2e;padding:32px;box-shadow:0 20px 50px rgba(0,0,0,.35);color:#1c1712">
  <?php if ($deleted): ?>
    <h2 style="margin:0 0 12px;font-size:var(--fs-xl)"><i class="fa fa-check-circle" style="color:#4d7a4a"></i> Account deleted</h2>
    <p style="font-size:var(--fs-base);line-height:1.6">Your account has been removed. Please remember that any balance must be paid in cash at the store.</p>
    <a href="login.php" class="btn btn-primary" style="display:inline-flex;text-decoration:none;margin-top:8px">Back to login</a>
  <?php else: ?>
    <h2 style="margin:0 0 6px;font-size:var(--fs-xl)"><i class="fa fa-ban" style="color:#9c3b2e"></i> Your account has been banned</h2>
    <p style="font-size:var(--fs-sm);color:#6b5f4d;margin:0 0 16px">Account: <strong><?= htmlspecialchars($u['username']) ?></strong> · banned <?= date('F j, Y', strtotime($u['banned_at'])) ?></p>
    <div style="background:#efd5cf;border-left:4px solid #b0392b;padding:12px 14px;font-size:var(--fs-base);line-height:1.55;margin-bottom:16px">
      <?= htmlspecialchars($u['ban_reason'] ?: 'A rental was not returned in time.') ?>
    </div>
    <p style="font-size:var(--fs-base);line-height:1.6;margin:0 0 18px">You can no longer sign in or use the store's system. If you owe the store for a book, settle it in cash at the counter; once it is paid you may delete your account.</p>
    <?php if ($err): ?><p style="color:#9c3b2e"><?= htmlspecialchars($err) ?></p><?php endif; ?>
    <form method="POST" onsubmit="return confirm('Delete your account permanently? This cannot be undone.')">
      <button type="submit" name="delete_account" class="btn btn-danger" style="display:inline-flex;align-items:center;gap:8px"><i class="fa fa-trash"></i> Delete my account</button>
      <a href="logout.php" style="margin-left:14px;font-size:var(--fs-sm);color:#6b5f4d">Leave</a>
    </form>
  <?php endif; ?>
  </div>
</div>
</body>
</html>
