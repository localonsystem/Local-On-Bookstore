<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== 'user') {
    header("Location: login.php");
    exit();
}

$username   = $_SESSION["username"];
$role       = $_SESSION["role"];
$profilePic = avatar_path($_SESSION["profile_picture"] ?? '');
$user_id    = $_SESSION["user_id"];

$current_rentals = 0;
try {
    $stmt = $conn->prepare("SELECT COUNT(*) as count FROM rentals WHERE user_id = ? AND status = 'active'");
    if ($stmt) { $stmt->bind_param("i", $user_id); $stmt->execute(); $r = $stmt->get_result()->fetch_assoc(); $current_rentals = $r['count']; }
} catch (Exception $e) {}

$contentPage = isset($_GET['page']) ? $_GET['page'] : 'dashboard';
$userPages = ['dashboard', 'manage_books', 'manage_renting', 'manage_profile'];
if (!in_array($contentPage, $userPages)) $contentPage = 'dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>User Dashboard</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root {
    --primary:#9c3b2e;--primary-dark:#7a2c22;--secondary:#1c1712;
    --dark:#1c1712;--surface:#2a2116;--surface-light:#2a2116;
    --text:#d8c9a8;--text-muted:#a89a80;
    --success:#4d7a4a;--warning:#b6883f;--error:#b0392b;
    --glow:0 0 10px rgba(156,59,46,0.7);--transition:all 0.3s cubic-bezier(0.25,0.46,0.45,0.94);
}
body{font-family:'IBM Plex Sans', sans-serif;margin:0;background:#f1e8d6;color:#241d15;display:flex;height:100vh;overflow:hidden}
.sidebar{width:70px;background:var(--secondary);color:white;height:100vh;position:fixed;top:0;left:0;display:flex;flex-direction:column;z-index:1000;box-shadow:2px 0 10px rgba(0,0,0,.1);transition:width .3s ease;overflow:hidden}
.sidebar:hover{width:220px}
.sidebar-container{flex:1;display:flex;flex-direction:column;overflow-y:auto;overflow-x:hidden;padding-bottom:20px}
.profile{text-align:center;padding:20px 10px;border-bottom:1px solid rgba(255,255,255,.2);background:rgba(0,0,0,.1);min-height:120px;flex-shrink:0}
.profile img{width:45px;height:45px;border-radius:50%;margin-bottom:8px;border:2px solid var(--primary);object-fit:cover;box-shadow:var(--glow);transition:all .3s ease}
.sidebar:hover .profile img{width:60px;height:60px}
.profile h3,.profile p{opacity:0;transform:translateX(-20px);transition:all .3s ease;margin:2px 0;white-space:nowrap;overflow:hidden}
.sidebar:hover .profile h3,.sidebar:hover .profile p{opacity:1;transform:translateX(0)}
.profile h3{font-size:var(--fs-base,0.875rem);font-weight:600;margin-top:5px}
.profile p{font-size:var(--fs-xs,0.75rem);color:#cbbb98}
.user-badge{background:var(--primary);padding:2px 6px;border-radius:0;font-size:var(--fs-xs,0.75rem);font-weight:600;letter-spacing:.5px}
.nav-items{flex:1;display:flex;flex-direction:column;gap:2px;padding:10px 0}
.sidebar a{padding:12px 15px;text-decoration:none;color:white;display:flex;align-items:center;gap:15px;transition:var(--transition);cursor:pointer;border-left:3px solid transparent;font-size:var(--fs-base,0.875rem);white-space:nowrap;position:relative}
.sidebar a i{width:20px;text-align:center;font-size:var(--fs-md,1rem);flex-shrink:0;transition:transform .2s ease}
.sidebar a span{opacity:0;transform:translateX(-10px);transition:all .3s ease;font-weight:500}
.sidebar:hover a span{opacity:1;transform:translateX(0)}
.sidebar a:hover{background:var(--surface-light);border-left-color:var(--primary);padding-left:12px}
.sidebar a.active{background:var(--surface-light);border-left-color:var(--primary);font-weight:600}
.profile-section{margin-top:auto;border-top:1px solid rgba(255,255,255,.2);background:rgba(0,0,0,.1);flex-shrink:0}
.main{margin-left:70px;flex:1;display:flex;flex-direction:column;height:100vh;background:#f1e8d6;transition:margin-left .3s ease}
.sidebar:hover~.main{margin-left:220px}
.main-header{background:#f7f1e3;padding:20px 30px;border-bottom:1px solid #d8c9a8;box-shadow:0 2px 10px rgba(0,0,0,.08);display:flex;align-items:center;justify-content:space-between}
.main-header h2{margin:0;color:var(--secondary);font-weight:600;font-size:var(--fs-xl,1.375rem)}
.content-area{flex:1;padding:0;overflow:hidden;position:relative;background:#f7f1e3}
.content-frame{width:100%;height:100%;border:none;background:#f7f1e3;display:none}
.content-frame.active{display:block}
.dashboard-content{padding:30px;height:100%;overflow-y:auto;background:linear-gradient(135deg,#f1e8d6 0%,#e8dcc0 100%)}
.welcome{margin-bottom:24px;padding:22px 26px;background:#f7f1e3;border-radius:0;box-shadow:0 4px 15px rgba(0,0,0,.08);border-left:5px solid var(--primary);}
.welcome h2{font-size:var(--fs-xl,1.375rem);color:var(--secondary);margin-bottom:6px;font-weight:600;}
.welcome p{color:#6b5f4d;font-size:var(--fs-base,0.875rem);margin:4px 0;}
.stats-section{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:16px;margin-bottom:24px}
.stat-card{background:#f7f1e3;padding:20px;border-radius:0;text-align:center;box-shadow:0 2px 8px rgba(0,0,0,.08);border-left:4px solid var(--primary)}
.stat-card h3{margin:0;font-size:var(--fs-2xl,1.75rem);color:var(--secondary)}
.stat-card p{margin:5px 0 0;color:#6b5f4d;font-size:var(--fs-sm,0.8125rem)}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:16px;margin-bottom:24px}
.card{background:#f7f1e3;padding:20px;border-radius:0;text-align:center;box-shadow:0 2px 8px rgba(0,0,0,.08);transition:transform .2s;cursor:pointer;border-top:3px solid var(--primary)}
.card:hover{transform:translateY(-4px);box-shadow:0 8px 20px rgba(0,0,0,.12)}
.card i{font-size:var(--fs-2xl,1.75rem);color:var(--primary);margin-bottom:8px}
.card a{text-decoration:none;color:var(--secondary);font-weight:700;font-size:var(--fs-md,1rem);display:block;margin-bottom:6px}
.card p{font-size:var(--fs-xs,0.75rem);color:#6b5f4d;margin:0}
.quote-section{background:#f7f1e3;padding:20px;border-radius:0;box-shadow:0 2px 8px rgba(0,0,0,.08);text-align:center}
.quote-section h3{margin:0 0 10px;color:var(--secondary);font-size:var(--fs-md,1rem)}
.quote-section p{font-style:italic;color:#444;font-size:var(--fs-md,1rem);line-height:1.6}
.quote-section span{font-size:var(--fs-xs,0.75rem);color:var(--primary);display:block;margin-top:8px}
.hidden{display:none}
.modal-overlay{display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,.5);z-index:9999;justify-content:center;align-items:center}
.modal-overlay.active{display:flex}
.modal{background:#f7f1e3;border-radius:0;padding:32px 28px;max-width:360px;width:90%;text-align:center;box-shadow:0 20px 50px rgba(0,0,0,.3)}
.modal>i{font-size:var(--fs-3xl,2.25rem);color:#b0392b;margin-bottom:12px;display:block}
.modal h3{color:var(--secondary);margin:0 0 8px;font-size:var(--fs-lg,1.125rem)}
.modal p{color:#6b5f4d;font-size:var(--fs-base,0.875rem);margin-bottom:22px}
.modal-btns{display:flex;gap:10px;justify-content:center}
.btn-cancel{width:auto;padding:10px 24px;border:2px solid #d8c9a8;border-radius:0;background:#f7f1e3;color:#4a4034;font-weight:600;cursor:pointer;font-size:var(--fs-base,0.875rem);transition:var(--transition)}
.btn-logout{width:auto;padding:10px 24px;border:none;border-radius:0;background:#b0392b;color:white;font-weight:600;cursor:pointer;font-size:var(--fs-base,0.875rem);transition:var(--transition);text-decoration:none;display:inline-flex;align-items:center;gap:6px}
.btn-logout:hover{background:#8f2d21}
@media(max-width:600px){.sidebar{width:60px}.sidebar:hover{width:200px}.main{margin-left:60px}.sidebar:hover~.main{margin-left:200px}}
#cartBtn{position:relative;background:#f7f1e3;border:1px solid #d8c9a8;color:#9c3b2e;width:40px;height:40px;cursor:pointer;font-size:var(--fs-md,1rem);display:inline-flex;align-items:center;justify-content:center;transition:.15s}
#cartBtn:hover{background:#e8dcc0;border-color:#9c3b2e}
#cartBadge{position:absolute;top:-7px;right:-7px;min-width:18px;height:18px;padding:0 4px;background:#9c3b2e;color:#fff;font-size:var(--fs-xs,0.75rem);font-weight:700;line-height:18px;text-align:center;border-radius:9px}
#cartModal{position:fixed;inset:0;background:rgba(28,23,18,.55);display:none;align-items:flex-start;justify-content:flex-end;z-index:5000;padding:70px 24px 24px}
#cartModal.show{display:flex}
#cartBox{background:#f7f1e3;border:1px solid #d8c9a8;box-shadow:0 12px 40px rgba(0,0,0,.25);width:min(560px,100%);max-height:calc(100vh - 100px);display:flex;flex-direction:column}
#cartBox header{display:flex;justify-content:space-between;align-items:center;padding:14px 18px;border-bottom:1px solid #d8c9a8}
#cartBox header h3{margin:0;font-size:var(--fs-lg,1.125rem);color:#1c1712}
#cartBox header button{background:none;border:0;font-size:var(--fs-lg,1.125rem);cursor:pointer;color:#6b5f4d}
#cartBody{padding:14px 18px;overflow:auto;flex:1}
.cart-row{display:flex;align-items:center;gap:10px;padding:10px 0;border-bottom:1px dashed #d8c9a8}
.cart-row .ci{flex:1;min-width:0}
.cart-row .ct{font-weight:600;font-size:var(--fs-base,0.875rem);color:#1c1712}
.cart-row .ca{font-size:var(--fs-xs,0.75rem);color:#6b5f4d}
.cart-row .cp{font-weight:700;font-size:var(--fs-sm,0.8125rem);color:#9c3b2e;white-space:nowrap}
.cart-row .cw{font-size:var(--fs-xs,0.75rem);color:#b0392b}
.cart-row button{background:none;border:0;color:#6b5f4d;cursor:pointer;font-size:var(--fs-base,0.875rem)}
.cart-row button:hover{color:#b0392b}
.cart-head-btns{display:flex;align-items:center;gap:10px}
#cartBox header .cart-edit{border:1px solid #1c1712;background:#f7f1e3;color:#1c1712;font:inherit;font-size:var(--fs-xs,0.875rem);font-weight:700;letter-spacing:1px;text-transform:uppercase;padding:7px 14px;cursor:pointer}
#cartBox header .cart-edit:hover{background:#e8dcc0}
#cartBox header .cart-edit.done{background:#1c1712;color:#f7f1e3}
#cartTools{display:flex;gap:8px;justify-content:flex-end;align-items:center;padding:10px 18px;background:#efe3cc;border-bottom:1px solid #d8c9a8;flex-wrap:wrap}
#cartTools button{border:1px solid #8a7d68;background:#f7f1e3;color:#4a4034;font:inherit;font-size:var(--fs-xs,0.875rem);font-weight:600;padding:6px 12px;cursor:pointer}
#cartTools button:hover{background:#e8dcc0}
#cartTools .cart-trash{background:#b0392b;border-color:#b0392b;color:#fff;width:38px;padding:6px 0}
#cartTools .cart-trash:hover{background:#8f2d21}
#cartTools .cart-trash:disabled{opacity:.45;cursor:not-allowed}
.cart-row .cchk{width:20px;height:20px;accent-color:#9c3b2e;cursor:pointer;flex:none}
.cart-row .ci{cursor:pointer}
.cart-row .ci:hover .ct{color:#9c3b2e;text-decoration:underline}
.cart-empty{text-align:center;color:#6b5f4d;padding:28px 0;font-size:var(--fs-base,0.875rem)}
#cartFoot{padding:14px 18px;border-top:1px solid #d8c9a8}
.cart-tot{display:flex;justify-content:space-between;font-weight:700;margin-bottom:10px;font-size:var(--fs-md,1rem)}
.cart-note{font-size:var(--fs-xs,0.75rem);color:#6b5f4d;margin:0 0 10px;line-height:1.5}
.cart-go{width:100%;padding:11px;border:0;background:#9c3b2e;color:#fff;font:inherit;font-weight:600;cursor:pointer}
.cart-go:hover{background:#7a2c22}.cart-go:disabled{opacity:.5;cursor:not-allowed}
.cart-link{background:none;border:0;color:#6b5f4d;font:inherit;font-size:var(--fs-xs,0.75rem);cursor:pointer;text-decoration:underline;margin-top:8px}
.cart-center{text-align:center;padding:10px 0}
.cart-bar{height:8px;background:#e8dcc0;margin:14px 0 8px}.cart-bar i{display:block;height:100%;width:0;background:#9c3b2e;transition:width .6s}
.cart-right{display:flex;flex-direction:column;align-items:flex-end;gap:4px;flex:none}
.cart-ctl{display:flex;align-items:center;gap:8px}
.cart-ctl .cart-trash{background:none;border:0;color:#6b5f4d;cursor:pointer;padding:4px;font-size:var(--fs-base,0.875rem)}
.cart-ctl .cart-trash:hover{color:#b0392b}
.cart-row .ci{padding-right:2px}
.cart-row .ct{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.cart-step{display:inline-flex;align-items:stretch;border:1px solid #d8c9a8;background:#fff}
.cart-step button{width:28px;border:0;background:#f7f1e3;color:#4a4034;font-size:var(--fs-base,0.875rem);font-weight:700;cursor:pointer;line-height:1;padding:0}
.cart-step button:hover:not(:disabled){background:#e8dcc0;color:#9c3b2e}
.cart-step button:disabled{opacity:.35;cursor:not-allowed}
.cart-step .cn{min-width:34px;text-align:center;font-weight:700;font-size:var(--fs-sm,0.8125rem);color:#1c1712;display:flex;align-items:center;justify-content:center;border-left:1px solid #d8c9a8;border-right:1px solid #d8c9a8}
.cart-unit{font-size:var(--fs-xs,0.75rem);color:#8a7d68}
.cart-warn{font-size:var(--fs-xs,0.75rem);color:#8a5a1c;background:#f6ecd2;border-left:3px solid #c98a2b;padding:6px 10px;margin:0 0 10px;line-height:1.5}
.cart-slots{font-size:var(--fs-xs,0.75rem);color:#8a7d68;margin:0 0 8px}
.cart-slots.over{color:#8a5a1c;font-weight:600}
</style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
</head>
<body>

<div class="modal-overlay" id="logoutModal">
    <div class="modal">
        <i class="fas fa-sign-out-alt"></i>
        <h3>Confirm Logout</h3>
        <p>Are you sure you want to logout?</p>
        <div class="modal-btns">
            <button class="btn-cancel" onclick="closeLogoutModal()">Cancel</button>
            <a href="logout.php" class="btn-logout"><i class="fas fa-sign-out-alt" style="margin-right:6px"></i> Logout</a>
        </div>
    </div>
</div>

<div class="sidebar">
    <div class="sidebar-container">
        <div class="profile">
            <img src="<?= htmlspecialchars($profilePic) ?>" alt="Profile">
            <h3><?= htmlspecialchars($username) ?></h3>
            <p>Library User <span class="user-badge">USER</span></p>
        </div>
        <div class="nav-items">
            <a href="javascript:void(0)" onclick="showContent('dashboard')" class="<?= $contentPage=='dashboard'?'active':'' ?>">
                <i class="fa fa-home"></i><span>Dashboard</span>
            </a>
            <a href="javascript:void(0)" onclick="showContent('manage_books')" class="<?= $contentPage=='manage_books'?'active':'' ?>">
                <i class="fa fa-book"></i><span>Browse Books</span>
            </a>
            <a href="javascript:void(0)" onclick="showContent('manage_renting')" class="<?= $contentPage=='manage_renting'?'active':'' ?>">
                <i class="fa fa-book-reader"></i><span>My Rentals</span>
            </a>
        </div>
        <div class="profile-section">
            <a href="javascript:void(0)" onclick="showContent('manage_profile')" class="<?= $contentPage=='manage_profile'?'active':'' ?>">
                <i class="fas fa-user-cog"></i><span>Manage Profile</span>
            </a>
            <a href="javascript:void(0)" onclick="confirmLogout()">
                <i class="fas fa-sign-out-alt"></i><span>Logout</span>
            </a>
        </div>
    </div>
</div>

<div class="main">
    <div class="main-header">
        <h2 id="pageTitle"><?php
            $titles = ['dashboard'=>'User Dashboard','manage_books'=>'Browse Books','manage_renting'=>'My Rentals','manage_profile'=>'Manage Profile'];
            echo $titles[$contentPage] ?? 'User Dashboard';
        ?></h2>
        <div style="display:flex;align-items:center;gap:10px">
            <span id="currentTime" style="color:#6b5f4d;font-size:var(--fs-base,0.875rem)"></span>
            <button type="button" id="cartBtn" onclick="openCart()" title="Items in cart" aria-label="Items in cart">
                <i class="fa fa-shopping-cart"></i><span id="cartBadge" style="display:none">0</span>
            </button>
        </div>
    </div>

    <div class="content-area" id="contentArea">
        <div id="dashboardContent" class="dashboard-content <?= $contentPage=='dashboard'?'':'hidden' ?>">
            <div class="welcome">
                <h2>Welcome back, <?= htmlspecialchars($username) ?>! 📚</h2>
                <p>What would you like to do today?</p>
            </div>

            <div class="stats-section">
                <div class="stat-card">
                    <h3><?= $current_rentals ?></h3>
                    <p>Currently Renting</p>
                </div>
            </div>

            <div class="cards">
                <div class="card" onclick="showContent('manage_books')">
                    <i class="fa fa-book"></i>
                    <a href="javascript:void(0)">Browse Books</a>
                    <p>Find books by mood or category</p>
                </div>
                <div class="card" onclick="showContent('manage_renting')">
                    <i class="fa fa-book-reader"></i>
                    <a href="javascript:void(0)">My Rentals</a>
                    <p>View and manage your rented books</p>
                </div>
                <div class="card" onclick="showContent('manage_profile')">
                    <i class="fa fa-user-cog"></i>
                    <a href="javascript:void(0)">Manage Profile</a>
                    <p>Update your personal information</p>
                </div>
            </div>
        </div>

        <?php foreach (['manage_books','manage_renting','manage_profile'] as $page): ?>
        <iframe
            id="frame_<?= $page ?>"
            src="<?= $page ?>.php"
            class="content-frame <?= $contentPage==$page?'active':'' ?>"
            data-page="<?= $page ?>"
            frameborder="0">
        </iframe>
        <?php endforeach; ?>
    </div>
</div>


<div id="cartModal" onclick="if(event.target===this)closeCart()">
  <div id="cartBox" role="dialog" aria-label="Items in cart">
    <header><h3 id="cartTitle"><i class="fa fa-shopping-cart"></i> Items in Cart</h3>
      <div class="cart-head-btns"><button type="button" id="cartEditBtn" class="cart-edit" onclick="cartToggleEdit()"><i class="fa fa-pen"></i> Edit</button><button type="button" onclick="closeCart()" aria-label="Close">&times;</button></div></header>
    <div id="cartTools" style="display:none">
      <button type="button" onclick="cartSelAll()">Select all</button>
      <button type="button" onclick="cartSelNone()">Deselect all</button>
      <button type="button" onclick="cartSelInvert()">Invert selection</button>
      <button type="button" class="cart-trash" id="cartTrash" onclick="cartRemoveSelected()" title="Remove selected from cart" aria-label="Remove selected"><i class="fa fa-trash"></i></button>
    </div>
    <div id="cartBody"></div>
    <div id="cartFoot"></div>
  </div>
</div>
<script>
let currentPage = '<?= $contentPage ?>';
const iframes = {};

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.content-frame').forEach(f => { iframes[f.getAttribute('data-page')] = f; });
    showContent(currentPage, false);
    updateCurrentTime();
    setInterval(updateCurrentTime, 60000);
});

function updateCurrentTime() {
    document.getElementById('currentTime').textContent = new Date().toLocaleString('en-US',{weekday:'long',year:'numeric',month:'long',day:'numeric',hour:'2-digit',minute:'2-digit'});
}

function showContent(page, updateHistory = true) {
    const backBtn = document.getElementById('backToDashBtn');
    if (backBtn) backBtn.style.display = (page !== 'dashboard') ? 'inline-block' : 'none';
    const pageTitles = {dashboard:'User Dashboard',manage_books:'Browse Books',manage_renting:'My Rentals',manage_profile:'Manage Profile'};
    document.getElementById('pageTitle').textContent = pageTitles[page] || 'User Dashboard';
    document.querySelectorAll('.sidebar a').forEach(link => {
        link.classList.remove('active');
        const oc = link.getAttribute('onclick');
        if (oc && oc.includes(`'${page}'`)) link.classList.add('active');
    });
    if (page === 'dashboard') {
        document.getElementById('dashboardContent').style.display = 'block';
        Object.values(iframes).forEach(f => { f.style.display = 'none'; f.classList.remove('active'); });
    } else {
        document.getElementById('dashboardContent').style.display = 'none';
        Object.keys(iframes).forEach(pageName => {
            const f = iframes[pageName];
            if (pageName === page) {
                f.style.display = 'block'; f.classList.add('active');
                if (!f.getAttribute('data-loaded')) { f.setAttribute('src', `${page}.php`); f.setAttribute('data-loaded','1'); }
                setTimeout(() => { try { f.contentWindow.focus(); } catch(e){} }, 100);
            } else { f.style.display = 'none'; f.classList.remove('active'); }
        });
    }
    currentPage = page;
    if (updateHistory) {
        window.history.pushState({page}, '', window.location.pathname + '?page=' + page);
    }
}

window.addEventListener('popstate', function(e) {
    const page = new URLSearchParams(window.location.search).get('page') || 'dashboard';
    showContent(page, false);
});

window.addEventListener('message', function(event) {
    if (!event.data) return;
    if (event.data.action === 'navigate') showContent(event.data.page);
    if (event.data.action === 'cartCount') setCartBadge(parseInt(event.data.count) || 0);
});



let cartData = [], cartBusy = false, cartMeta = {open:0, max:10, max_days:14, pickup_days:3, noshow:{}};
let cartEdit = false, cartView = 'list';
const CART_DESEL_KEY = 'lo_cart_desel_<?= (int)$user_id ?>';
let cartDesel = new Set();
try { cartDesel = new Set(JSON.parse(localStorage.getItem(CART_DESEL_KEY) || '[]')); } catch (e) {}
function saveDesel() { try { localStorage.setItem(CART_DESEL_KEY, JSON.stringify([...cartDesel])); } catch (e) {} }
function setCartBadge(n) {
    const b = document.getElementById('cartBadge');
    b.textContent = n; b.style.display = n > 0 ? '' : 'none';
}
async function cartFetch() {
    try {
        const r = await fetch('manage_books.php?cart_get=1', {cache:'no-store'}); const j = await r.json();
        cartData = j.items || []; cartMeta = Object.assign(cartMeta, {open:j.open, max:j.max, max_days:j.max_days, pickup_days:j.pickup_days, noshow:j.noshow || {}});
        setCartBadge(cartData.length);
        const ids = new Set(cartData.map(i => i.id)); let ch = false;
        cartDesel.forEach(id => { if (!ids.has(id)) { cartDesel.delete(id); ch = true; } });
        if (ch) saveDesel();
    } catch (e) {}
}
function esc(t) { const d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
async function openCart() { cartEdit = false; cartView = 'list'; document.getElementById('cartModal').classList.add('show'); await cartFetch(); renderCart(); }
function closeCart() { if (cartBusy) return; document.getElementById('cartModal').classList.remove('show'); }
function cartOk(i) { return i.stock > 0 && !i.rented; }
const isSel = i => !cartDesel.has(i.id);
function cartToggleEdit() { cartEdit = !cartEdit; renderCart(); }
function cartToggleOne(id, on) { if (on) cartDesel.delete(id); else cartDesel.add(id); saveDesel(); renderCart(true); }
function cartSelAll() { cartDesel.clear(); saveDesel(); renderCart(true); }
function cartSelNone() { cartData.forEach(i => cartDesel.add(i.id)); saveDesel(); renderCart(true); }
function cartSelInvert() { cartData.forEach(i => { if (cartDesel.has(i.id)) cartDesel.delete(i.id); else cartDesel.add(i.id); }); saveDesel(); renderCart(true); }
async function cartRemoveSelected() {
    const ids = cartData.filter(isSel).map(i => i.id); if (!ids.length) return;
    if (!confirm('Remove ' + ids.length + ' book' + (ids.length === 1 ? '' : 's') + ' from your cart?')) return;
    await cartPost('cart_op=remove_many&ids=' + ids.join(',')); await cartFetch(); renderCart(); tellFrames();
}
async function cartSetDays(id, d) {
    const it = cartData.find(i => i.id === id); if (!it) return;
    d = Math.max(1, Math.min(cartMeta.max_days, d)); if (d === it.days) return;
    it.days = d; renderCart(true);
    try { await cartPost('cart_op=set_days&book_id=' + id + '&days=' + d); } catch (e) {}
}
function cartOpenBook(id) {
    if (cartBusy) return;
    document.getElementById('cartModal').classList.remove('show');
    window.__pendingBook = id;
    showContent('manage_books');
    const f = iframes['manage_books'];
    try { if (f && f.contentWindow && f.contentDocument && f.contentDocument.readyState === 'complete' && f.getAttribute('data-loaded')) f.contentWindow.postMessage({action:'openBook', id}, '*'); } catch (e) {}
}
function renderCart(keepScroll) {
    const body = document.getElementById('cartBody'), foot = document.getElementById('cartFoot');
    const tools = document.getElementById('cartTools'), eb = document.getElementById('cartEditBtn');
    cartView = 'list';
    const scroll = keepScroll ? body.scrollTop : 0;
    document.getElementById('cartTitle').innerHTML = '<i class="fa fa-shopping-cart"></i> Items in Cart (' + cartData.length + ')';
    if (!cartData.length) {
        cartEdit = false; tools.style.display = 'none'; eb.style.display = 'none';
        body.innerHTML = '<div class="cart-empty"><i class="fa fa-shopping-cart" style="font-size:2rem;color:#d8c9a8;display:block;margin-bottom:8px"></i>Your cart is empty.<br>Use “Add to cart” on a book to reserve several at once.</div>'; foot.innerHTML = ''; return;
    }
    eb.style.display = ''; eb.className = 'cart-edit' + (cartEdit ? ' done' : '');
    eb.innerHTML = cartEdit ? '<i class="fa fa-check"></i> Done' : '<i class="fa fa-pen"></i> Edit';
    tools.style.display = cartEdit ? 'flex' : 'none';
    const nSel = cartData.filter(isSel).length;
    document.getElementById('cartTrash').disabled = nSel === 0;
    const pay = cartData.filter(i => cartOk(i) && (!cartEdit || isSel(i)));
    const total = pay.reduce((a, i) => a + i.rate * i.days, 0);
    const slots = Math.max(0, cartMeta.max - cartMeta.open), over = pay.length - slots;
    const paused = cartMeta.noshow && cartMeta.noshow.blocked;
    body.innerHTML = cartData.map(i => {
        const ok = cartOk(i);
        return '<div class="cart-row">' +
          (cartEdit ? '<input type="checkbox" class="cchk" ' + (isSel(i) ? 'checked ' : '') + 'onchange="cartToggleOne(' + i.id + ', this.checked)" aria-label="Select ' + esc(i.title) + '">' : '') +
          '<div class="ci" onclick="cartOpenBook(' + i.id + ')" title="Open book details"><div class="ct">' + esc(i.title) + '</div><div class="ca">by ' + esc(i.author) + ' · ₱' + i.rate.toFixed(2) + '/day</div>' +
          (ok ? '' : '<div class="cw">' + (i.rented ? 'You already rented this title' : 'Sold out right now') + ' — won\'t be included</div>') +
          '</div><div class="cart-right"><div class="cp">' + (ok ? '₱' + (i.rate * i.days).toFixed(2) : '—') + '</div>' +
          '<div class="cart-ctl">' +
          (ok ? '<div class="cart-step" role="group" aria-label="Days of rent"><button type="button" aria-label="Fewer days" ' + (i.days <= 1 ? 'disabled ' : '') + 'onclick="cartSetDays(' + i.id + ',' + (i.days - 1) + ')">&minus;</button>' +
                '<span class="cn">' + i.days + '</span><button type="button" aria-label="More days" ' + (i.days >= cartMeta.max_days ? 'disabled ' : '') + 'onclick="cartSetDays(' + i.id + ',' + (i.days + 1) + ')">+</button></div>' : '') +
          (cartEdit ? '' : '<button type="button" class="cart-trash" title="Remove" aria-label="Remove from cart" onclick="cartRemove(' + i.id + ')"><i class="fa fa-trash"></i></button>') + '</div>' +
          (ok ? '<div class="cart-unit">day' + (i.days === 1 ? '' : 's') + ' of rent</div>' : '') +
          '</div></div>';
    }).join('');
    body.scrollTop = scroll;
    let warn = '';
    if (paused) warn = '<p class="cart-warn">' + esc(cartMeta.noshow.message) + '</p>';
    else if (over > 0) warn = '<p class="cart-warn">You can hold up to ' + cartMeta.max + ' books at a time' + (cartMeta.open ? ' (you already have ' + cartMeta.open + ')' : '') + ' — ' + (slots === 0 ? 'there’s no room left right now.' : 'you can reserve ' + slots + ' more.') + ' Remove ' + over + ' to continue.</p>';
    else if (cartMeta.noshow && cartMeta.noshow.warn) warn = '<p class="cart-warn">Reminder: ' + cartMeta.noshow.strikes + ' of your reservations expired unclaimed. Please pick up what you reserve.</p>';
    const blocked = !pay.length || over > 0 || paused;
    const label = (cartEdit ? 'Reserve selected (' : 'Reserve all (') + pay.length + ')';
    foot.innerHTML = warn +
      '<p class="cart-slots' + (over > 0 ? ' over' : '') + '">' + cartMeta.open + ' held · ' + pay.length + ' in this order · limit ' + cartMeta.max + '</p>' +
      '<div class="cart-tot"><span>Cash due at the store</span><span>₱' + total.toFixed(2) + '</span></div>' +
      '<p class="cart-note">' + (cartEdit ? 'Edit mode: only the ticked books are reserved; the rest stay in your cart. ' : '') + 'Nothing is paid online. Pick your books up within <b>' + cartMeta.pickup_days + ' days</b> and pay the clerk <b>in cash</b> — each book\'s rental time starts at pickup.</p>' +
      '<button type="button" class="cart-go" ' + (blocked ? 'disabled' : '') + ' onclick="cartCheckout()"><i class="fa fa-calendar-check"></i> ' + label + '</button>' +
      (cartEdit ? '' : '<div style="text-align:center"><button type="button" class="cart-link" onclick="cartClear()">Clear cart</button></div>');
}
async function cartPost(body) { const r = await fetch('manage_books.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body}); return r.json(); }
async function cartRemove(id) { await cartPost('cart_op=remove&book_id=' + id); await cartFetch(); renderCart(); tellFrames(); }
async function cartClear() { await cartPost('cart_op=clear'); await cartFetch(); renderCart(); tellFrames(); }
function tellFrames() { document.querySelectorAll('.content-frame').forEach(f => { try { f.contentWindow.postMessage({action:'cartChanged'}, '*'); } catch(e){} }); }
async function cartCheckout() {
    const items = cartData.filter(i => cartOk(i) && (!cartEdit || isSel(i))); if (!items.length) return;
    cartBusy = true;
    document.getElementById('cartBody').innerHTML = '<div class="cart-center"><i class="fa fa-spinner fa-spin" style="font-size:1.6rem;color:#9c3b2e"></i><div style="margin-top:10px;color:#6b5f4d">Reserving your books…</div></div>';
    document.getElementById('cartFoot').innerHTML = '';
    let j;
    try { j = await cartPost('cart_checkout=1&ajax=1' + (cartEdit ? '&ids=' + items.map(i => i.id).join(',') : '')); } catch (e) { j = {success:false, message:'Network error. Please try again.'}; }
    cartBusy = false;
    if (!j.success) {
        await cartFetch();
        document.getElementById('cartBody').innerHTML = '<div class="cart-center" style="color:#8a5a1c">' + esc(j.message || 'Could not reserve.') + '</div>';
        document.getElementById('cartFoot').innerHTML = '<button type="button" class="cart-go" onclick="openCart()">Back to cart</button>';
        return;
    }
    cartEdit = false; cartView = 'done';
    await cartFetch(); tellFrames();
    document.getElementById('cartBody').innerHTML = '<div class="cart-center"><i class="fa fa-check-circle" style="font-size:2.4rem;color:#4d7a4a"></i>' +
      '<p style="font-weight:700;margin:8px 0 4px">' + j.count + ' book' + (j.count === 1 ? '' : 's') + ' reserved</p>' +
      '<p style="font-size:var(--fs-sm,0.8125rem);color:#4a4034;margin:0">Bring <b>₱' + j.total.toFixed(2) + '</b> in cash and pick them up within ' + j.pickup_days + ' days. Find them under “My Rentals”.</p>' +
      (j.skipped && j.skipped.length ? '<p style="font-size:var(--fs-xs,0.75rem);color:#8a5a1c;margin-top:8px">Not included: ' + esc(j.skipped.join('; ')) + '</p>' : '') + '</div>';
    document.getElementById('cartFoot').innerHTML = '<button type="button" class="cart-go" onclick="closeCart();showContent(\'manage_renting\')">View My Rentals</button>';
}
cartFetch();

function confirmLogout() { document.getElementById('logoutModal').classList.add('active'); }
function closeLogoutModal() { document.getElementById('logoutModal').classList.remove('active'); }
</script>
</body>
</html>
