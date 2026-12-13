<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== 'admin') {
    header("Location: login.php");
    exit();
}

$username   = $_SESSION["username"];
$role       = $_SESSION["role"];
$profilePic = avatar_path($_SESSION["profile_picture"] ?? '');

$contentPage = isset($_GET['page']) ? $_GET['page'] : 'dashboard';
$adminPages  = ['dashboard','register_user','manage_users','manage_books','manage_renting','manage_sales','manage_profile','audit_logs','backup_restore'];
if (!in_array($contentPage, $adminPages)) $contentPage = 'dashboard';

$_uid  = $_SESSION['user_id'];
$_ip   = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$_act  = strtoupper($contentPage) . '_VIEW';
$_det  = "Admin navigated to: $contentPage";
$_ns   = $conn->prepare("INSERT INTO audit_logs (user_id, username, action, details, ip_address) VALUES (?,?,?,?,?)");
if ($_ns) { $_ns->bind_param("issss", $_uid, $username, $_act, $_det, $_ip); $_ns->execute(); $_ns->close(); }

$pageTitles = [
    'dashboard'        => 'Admin Dashboard',
    'manage_users'     => 'Manage Users',
    'register_user'    => 'Register User',
    'manage_books'     => 'Manage Books',
    'manage_renting'   => 'Renting Management',
    'manage_sales'     => 'Cash & Revenue',
    'manage_profile'   => 'Manage Profile',
    'audit_logs'       => 'Security Audit Logs',
    'backup_restore'   => 'Backup & Restore',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Admin Dashboard — Mood Book Finder</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
    --primary:#9c3b2e; --primary-dark:#7a2c22; --secondary:#1c1712;
    --dark:#1c1712; --surface:#2a2116; --surface-light:#2a2116;
    --text:#d8c9a8; --text-muted:#a89a80;
    --success:#4d7a4a; --warning:#b6883f; --error:#b0392b;
    --glow:0 0 10px rgba(156,59,46,.7);
    --transition:all .3s cubic-bezier(.25,.46,.45,.94);
}
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'IBM Plex Sans', sans-serif;font-size:var(--fs-md,1rem);background:#f1e8d6;color:#241d15;display:flex;height:100vh;overflow:hidden;}

.sidebar{width:70px;background:var(--secondary);color:white;height:100vh;position:fixed;top:0;left:0;display:flex;flex-direction:column;z-index:1000;box-shadow:2px 0 10px rgba(0,0,0,.1);transition:width .3s ease;overflow:hidden;}
.sidebar:hover{width:220px;}
.sidebar-container{flex:1;display:flex;flex-direction:column;overflow-y:auto;overflow-x:hidden;height:100%;}
.sidebar-container::-webkit-scrollbar{width:4px;}
.sidebar-container::-webkit-scrollbar-track{background:rgba(255,255,255,.1);}
.sidebar-container::-webkit-scrollbar-thumb{background:var(--primary);border-radius:2px;}

.profile{text-align:center;padding:20px 10px;border-bottom:1px solid rgba(255,255,255,.2);background:rgba(0,0,0,.1);min-height:110px;flex-shrink:0;}
.profile img{width:45px;height:45px;border-radius:50%;margin-bottom:6px;border:2px solid var(--primary);object-fit:cover;box-shadow:var(--glow);transition:all .3s ease;}
.sidebar:hover .profile img{width:58px;height:58px;}
.profile h3,.profile p{opacity:0;transform:translateX(-20px);transition:all .3s ease;margin:2px 0;white-space:nowrap;overflow:hidden;}
.sidebar:hover .profile h3,.sidebar:hover .profile p{opacity:1;transform:translateX(0);}
.profile h3{font-size:var(--fs-md,1rem);font-weight:600;margin-top:4px;}
.profile p{font-size:var(--fs-xs,0.75rem);color:#cbbb98;}
.admin-badge{background:var(--primary);padding:2px 6px;border-radius:0;font-size:var(--fs-xs,0.75rem);font-weight:600;}

.nav-items{display:flex;flex-direction:column;gap:2px;padding:10px 0;flex:1;}
.sidebar a{padding:13px 15px;text-decoration:none;color:white;display:flex;align-items:center;gap:15px;transition:var(--transition);cursor:pointer;border-left:3px solid transparent;font-size:var(--fs-md,1rem);white-space:nowrap;}
.sidebar a i{width:20px;text-align:center;font-size:var(--fs-lg,1.125rem);flex-shrink:0;transition:transform .2s ease;}
.sidebar a span{opacity:0;transform:translateX(-10px);transition:all .3s ease;font-weight:500;font-size:var(--fs-md,1rem);}
.sidebar:hover a span{opacity:1;transform:translateX(0);}
.sidebar a:hover{background:var(--surface-light);border-left-color:var(--primary);padding-left:12px;box-shadow:inset 0 0 10px rgba(156,59,46,.2);}
.sidebar a:hover i{transform:scale(1.1);}
.sidebar a.active{background:var(--surface-light);border-left-color:var(--primary);font-weight:600;}
.profile-section{border-top:1px solid rgba(255,255,255,.2);background:rgba(0,0,0,.1);}

.main{margin-left:70px;flex:1;display:flex;flex-direction:column;height:100vh;background:#f1e8d6;transition:margin-left .3s ease;}
.sidebar:hover~.main{margin-left:220px;}
.main-header{background:#f7f1e3;padding:18px 28px;border-bottom:1px solid #d8c9a8;box-shadow:0 2px 10px rgba(0,0,0,.08);display:flex;align-items:center;justify-content:space-between;}
.main-header h2{margin:0;color:var(--secondary);font-weight:600;font-size:var(--fs-xl,1.375rem);}
.content-area{flex:1;overflow:hidden;position:relative;background:#f7f1e3;}
.content-frame{width:100%;height:100%;border:none;background:#f7f1e3;display:none;}
.content-frame.active{display:block;}

::-webkit-scrollbar{width:6px;} ::-webkit-scrollbar-track{background:#e8dcc0;} ::-webkit-scrollbar-thumb{background:var(--primary);border-radius:0;}

.modal-overlay{display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.5);z-index:9999;justify-content:center;align-items:center;}
</style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
</head>
<body>

<div class="sidebar">
    <div class="sidebar-container">
        <div class="profile">
            <img src="<?php echo htmlspecialchars($profilePic); ?>" alt="Profile">
            <h3><?php echo htmlspecialchars($username); ?></h3>
            <p>Administrator <span class="admin-badge">ADMIN</span></p>
        </div>

        <div class="nav-items">
            <a href="javascript:void(0)" onclick="showContent('dashboard')" class="<?php echo $contentPage==='dashboard'?'active':''; ?>">
                <i class="fa fa-home"></i><span>Dashboard</span></a>
            <a href="javascript:void(0)" onclick="showContent('register_user')" class="<?php echo $contentPage==='register_user'?'active':''; ?>">
                <i class="fa fa-user-plus"></i><span>Register User</span></a>
            <a href="javascript:void(0)" onclick="showContent('manage_users')" class="<?php echo $contentPage==='manage_users'?'active':''; ?>">
                <i class="fa fa-users"></i><span>Manage Users</span></a>
            <a href="javascript:void(0)" onclick="showContent('manage_books')" class="<?php echo $contentPage==='manage_books'?'active':''; ?>">
                <i class="fa fa-book"></i><span>Manage Books</span></a>
            <a href="javascript:void(0)" onclick="showContent('manage_renting')" class="<?php echo $contentPage==='manage_renting'?'active':''; ?>">
                <i class="fa fa-book-reader"></i><span>Renting</span></a>
            <a href="javascript:void(0)" onclick="showContent('manage_sales')" class="<?php echo $contentPage==='manage_sales'?'active':''; ?>">
                <i class="fas fa-cash-register"></i><span>Cash &amp; Revenue</span></a>
            <a href="javascript:void(0)" data-admin-extra="1" style="display:none" onclick="showContent('audit_logs')" class="<?php echo $contentPage==='audit_logs'?'active':''; ?>">
                <i class="fas fa-shield-alt"></i><span>Audit Logs</span></a>
            <a href="javascript:void(0)" data-admin-extra="1" style="display:none" onclick="showContent('backup_restore')" class="<?php echo $contentPage==='backup_restore'?'active':''; ?>">
                <i class="fas fa-database"></i><span>Backup & Restore</span></a>

            <div class="profile-section">
                <a href="javascript:void(0)" onclick="showContent('manage_profile')" class="<?php echo $contentPage==='manage_profile'?'active':''; ?>">
                    <i class="fas fa-user-cog"></i><span>Manage Profile</span></a>
                <a href="javascript:void(0)" onclick="confirmLogout()">
                    <i class="fas fa-sign-out-alt"></i><span>Logout</span></a>
            </div>
        </div>
    </div>
</div>

<div class="modal-overlay" id="logoutModal" style="display:none;">
    <div style="background:#f7f1e3;border-radius:0;padding:30px 26px;max-width:340px;width:90%;text-align:center;box-shadow:0 20px 50px rgba(0,0,0,.3);">
        <i class="fas fa-sign-out-alt" style="font-size:var(--fs-3xl,2.25rem);color:#b0392b;margin-bottom:10px;display:block;"></i>
        <h3 style="color:#1c1712;margin:0 0 8px;font-size:var(--fs-lg,1.125rem);">Confirm Logout</h3>
        <p style="color:#6b5f4d;font-size:var(--fs-md,1rem);margin-bottom:20px;">Are you sure you want to logout?</p>
        <div style="display:flex;gap:10px;justify-content:center;">
            <button onclick="closeLogoutModal()" style="padding:10px 22px;border:2px solid #d8c9a8;border-radius:0;background:#f7f1e3;color:#4a4034;font-weight:600;cursor:pointer;font-size:var(--fs-md,1rem);">Cancel</button>
            <a href="logout.php" style="padding:10px 22px;border-radius:0;background:#b0392b;color:white;font-weight:600;cursor:pointer;font-size:var(--fs-md,1rem);text-decoration:none;display:inline-flex;align-items:center;gap:6px;"><i class="fas fa-sign-out-alt"></i>Logout</a>
        </div>
    </div>
</div>

<div class="main">
    <div class="main-header">
        <h2 id="pageTitle"><?php echo $pageTitles[$contentPage] ?? 'Admin Dashboard'; ?></h2>
        <div style="display:flex;align-items:center;gap:10px">
            <span id="currentTime" style="color:#6b5f4d;font-size:var(--fs-md,1rem);"></span>
        </div>
    </div>

    <div class="content-area" id="contentArea">

        <?php foreach(['dashboard','register_user','manage_users','manage_books','manage_renting','manage_sales','manage_profile','audit_logs','backup_restore'] as $pg):
            $src = $pg === 'dashboard' ? 'dashboard_content.php' : "$pg.php";
        ?>
        <iframe id="frame_<?php echo $pg; ?>" src="<?php echo $src; ?>"
                class="content-frame <?php echo $contentPage===$pg?'active':''; ?>"
                data-page="<?php echo $pg; ?>" frameborder="0"
                style="<?php echo $contentPage===$pg?'display:block;width:100%;height:100%;':'display:none;'; ?>">
        </iframe>
        <?php endforeach; ?>

    </div>
</div>

<script>
let currentPage = '<?php echo $contentPage; ?>';
const iframes   = {};
const pageTitles = {
    dashboard:'Admin Dashboard', manage_users:'Manage Users', register_user:'Register User',
    manage_books:'Manage Books', manage_renting:'Renting Management',
    manage_sales:'Cash & Revenue', manage_profile:'Manage Profile',
    audit_logs:'Security Audit Logs', backup_restore:'Backup & Restore'
};

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.content-frame').forEach(f => iframes[f.dataset.page] = f);
    updateCurrentTime();
    setInterval(updateCurrentTime, 60000);
});

// Cosmetic only: the Audit Logs and Backup pages enforce admin access on the server.
window.adminExtrasVisible = false;
function applyAdminExtras(){
    document.querySelectorAll('[data-admin-extra]').forEach(a => a.style.display = window.adminExtrasVisible ? '' : 'none');
    Object.values(iframes).forEach(f => { try { if (f.contentWindow && f.contentWindow.applyAdminExtras) f.contentWindow.applyAdminExtras(window.adminExtrasVisible); } catch(e){} });
}
function toggleAdminExtras(){
    window.adminExtrasVisible = !window.adminExtrasVisible;
    applyAdminExtras();
    return window.adminExtrasVisible;
}

function updateCurrentTime(){
    document.getElementById('currentTime').textContent =
        new Date().toLocaleString('en-US',{weekday:'long',year:'numeric',month:'long',day:'numeric',hour:'2-digit',minute:'2-digit'});
}

function showContent(page, updateHistory=true){
    const backBtn = document.getElementById('backToDashBtn');
    if (backBtn) backBtn.style.display = (page !== 'dashboard') ? 'inline-block' : 'none';
    document.getElementById('pageTitle').textContent = pageTitles[page] || 'Admin Dashboard';
    document.querySelectorAll('.sidebar a').forEach(a => {
        a.classList.toggle('active', (a.getAttribute('onclick')||'').includes(`'${page}'`));
    });
    Object.keys(iframes).forEach(p => {
        const f = iframes[p];
        if (p === page) {
            // Reload the dashboard each time it opens so its figures are never stale.
            if (p === 'dashboard') { f.src = 'dashboard_content.php?t=' + Date.now(); }
            f.style.display = 'block'; f.style.width = '100%'; f.style.height = '100%'; f.classList.add('active');
        } else {
            f.style.display = 'none'; f.classList.remove('active');
        }
    });
    currentPage = page;
    if(updateHistory) history.pushState({page},'',`?page=${page}`);
}

window.addEventListener('popstate', e => {
    const p = new URLSearchParams(window.location.search).get('page') || 'dashboard';
    showContent(p, false);
});
window.addEventListener('message', e => {
    if(e.data?.type==='profileUpdated'){
        if(e.data.profilePicture) document.querySelector('.sidebar .profile img').src = e.data.profilePicture;
        if(e.data.username) document.querySelector('.sidebar .profile h3').textContent = e.data.username;
    }
});
function confirmLogout(){ document.getElementById('logoutModal').style.display='flex'; }
function closeLogoutModal(){ document.getElementById('logoutModal').style.display='none'; }
</script>
</body>
</html>
