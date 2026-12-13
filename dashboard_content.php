<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== 'admin') {
    header("Location: login.php");
    exit();
}

$username = $_SESSION["username"];

$current_year  = (int)date('Y');
$start_year    = 2026;
$year_list = [];
for ($y = $start_year; $y <= max($start_year, $current_year); $y++) $year_list[] = $y;

$sel_year = isset($_GET['year']) && in_array((int)$_GET['year'], $year_list)
            ? (int)$_GET['year']
            : $current_year;
if ($sel_year < $start_year) $sel_year = $start_year;

$total_users    = (int)($conn->query("SELECT COUNT(*) FROM users WHERE role='user' AND deleted_at IS NULL")->fetch_row()[0] ?? 0);

$total_books    = (int)($conn->query("SELECT COUNT(*) FROM books")->fetch_row()[0] ?? 0);
$low_stock_books= (int)($conn->query("SELECT COUNT(*) FROM books WHERE stock < 5")->fetch_row()[0] ?? 0);

$total_rentals   = (int)($conn->query("SELECT COUNT(*) FROM rentals")->fetch_row()[0] ?? 0);
$active_rentals  = (int)($conn->query("SELECT COUNT(*) FROM rentals WHERE status='active'")->fetch_row()[0] ?? 0);
$overdue_rentals = (int)($conn->query("SELECT COUNT(*) FROM rentals WHERE status='active' AND DATEDIFF(NOW(),rent_date)>14")->fetch_row()[0] ?? 0);
$returned_books  = (int)($conn->query("SELECT COUNT(*) FROM rentals WHERE status IN ('returned','returned_damaged')")->fetch_row()[0] ?? 0);

$pending_pickups  = (int)($conn->query("SELECT COUNT(*) FROM reservations WHERE status='pending_pickup'")->fetch_row()[0] ?? 0);
$unpaid_missing  = (int)($conn->query("SELECT COUNT(*) FROM rentals WHERE status='missing' AND settled_at IS NULL")->fetch_row()[0] ?? 0);
$cash_today_net  = (float)($conn->query("SELECT COALESCE(SUM(CASE WHEN kind='refund_out' THEN -amount ELSE amount END),0) FROM cash_ledger WHERE DATE(created_at)=CURDATE()")->fetch_row()[0] ?? 0);

$year_start = "{$sel_year}-01-01 00:00:00";
$year_end   = "{$sel_year}-12-31 23:59:59";

$total_sales   = (int)($conn->query("SELECT COUNT(*) FROM sales WHERE sale_date BETWEEN '$year_start' AND '$year_end'")->fetch_row()[0] ?? 0);
$rev_row       = $conn->query("SELECT COALESCE(SUM(total_price),0) FROM sales WHERE sale_date BETWEEN '$year_start' AND '$year_end'")->fetch_row();
$total_revenue = (float)($rev_row[0] ?? 0);
$books_sold_row= $conn->query("SELECT COALESCE(SUM(quantity),0) FROM sales WHERE type='purchase' AND sale_date BETWEEN '$year_start' AND '$year_end'")->fetch_row();
$books_sold    = (int)($books_sold_row[0] ?? 0);

$today_rev_row = $conn->query("SELECT COALESCE(SUM(total_price),0) FROM sales WHERE DATE(sale_date)=CURDATE()")->fetch_row();
$today_revenue = (float)($today_rev_row[0] ?? 0);

$monthly_revenue = array_fill(0, 12, 0.0);
$mr_stmt = $conn->prepare(
    "SELECT MONTH(sale_date) m, SUM(total_price) t
     FROM sales
     WHERE YEAR(sale_date) = ?
     GROUP BY MONTH(sale_date)"
);
$mr_stmt->bind_param("i", $sel_year);
$mr_stmt->execute();
$mr_res = $mr_stmt->get_result();
while ($row = $mr_res->fetch_assoc()) {
    $monthly_revenue[(int)$row['m'] - 1] = (float)$row['t'];
}
$mr_stmt->close();

$months_to_show = ($sel_year < $current_year)
    ? 12
    : (int)date('n');
$chart_series = array_slice($monthly_revenue, 0, $months_to_show);

$recent_tx = [];
$tx_stmt = $conn->prepare("
    SELECT s.sale_id, u.username, b.title, s.quantity, s.total_price, s.sale_date, s.type
    FROM sales s
    JOIN users u ON s.user_id = u.user_id
    JOIN books b ON s.book_id = b.book_id
    WHERE s.sale_date BETWEEN ? AND ?
    ORDER BY s.sale_date DESC
    LIMIT 6
");
$tx_stmt->bind_param("ss", $year_start, $year_end);
$tx_stmt->execute();
$tx_res = $tx_stmt->get_result();
if ($tx_res) { while ($row = $tx_res->fetch_assoc()) { $recent_tx[] = $row; } }
$tx_stmt->close();

function svg_series($values, $w, $h, $pad = 6) {
    $n = count($values);
    if ($n < 2) return ['line' => '', 'area' => ''];
    $max = max($values); $min = min($values);
    if ($max == $min) { $max = $min + 1; }
    $stepX = ($w - $pad * 2) / ($n - 1);
    $pts = [];
    foreach ($values as $i => $v) {
        $x = $pad + $i * $stepX;
        $y = $h - $pad - (($v - $min) / ($max - $min)) * ($h - $pad * 2);
        $pts[] = round($x, 2) . ',' . round($y, 2);
    }
    $line = implode(' ', $pts);
    $area = 'M' . $pts[0] . ' L' . implode(' L', $pts) . " L{$w},{$h} L0,{$h} Z";
    return ['line' => $line, 'area' => $area];
}

$sparkline   = svg_series($chart_series, 260, 56, 4);
$trend       = svg_series($chart_series, 1000, 170, 6);
$range_label = $sel_year;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Dashboard</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
:root{
    --primary:#9c3b2e; --primary-dark:#7a2c22; --secondary:#1c1712;
    --transition:all .3s cubic-bezier(.25,.46,.45,.94);
}
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:'IBM Plex Sans', sans-serif;font-size:var(--fs-md,1rem);color:#241d15;padding:28px;background:linear-gradient(135deg,#f1e8d6 0%,#e8dcc0 100%);}

.welcome{margin-bottom:24px;padding:22px 26px;background:#f7f1e3;border-radius:0;box-shadow:0 4px 15px rgba(0,0,0,.08);border-left:5px solid var(--primary);}
.welcome h2{color:var(--secondary);margin-bottom:6px;font-size:var(--fs-2xl,1.75rem);font-weight:600;}
.welcome p{color:#6b5f4d;margin:4px 0;font-size:var(--fs-md,1rem);}

.section-title{font-size:var(--fs-sm,0.8125rem);font-weight:700;color:#7d705b;text-transform:uppercase;letter-spacing:.8px;margin:26px 0 10px;padding-left:4px;}
.section-title:first-of-type{margin-top:4px;}

.tnum{font-variant-numeric:tabular-nums;font-feature-settings:"tnum" 1,"lnum" 1;}

.ov-hero-row{display:grid;grid-template-columns:1.7fr 1fr;gap:16px;align-items:stretch;}
@media(max-width:1000px){.ov-hero-row{grid-template-columns:1fr;}}

.ov-hero{background:#f7f1e3;border:1px solid #d8c9a8;border-radius:0;box-shadow:0 4px 15px rgba(0,0,0,.08);padding:26px 28px;display:flex;flex-direction:column;justify-content:space-between;}
.ov-hero-label{font-size:var(--fs-xs,0.75rem);font-weight:700;color:#7d705b;text-transform:uppercase;letter-spacing:.8px;}
.ov-hero-value{font-size:var(--fs-3xl,2.25rem);font-weight:700;color:var(--secondary);line-height:1.1;margin:8px 0 2px;}
.ov-hero-sub{font-size:var(--fs-sm,0.8125rem);color:#6b5f4d;}
.ov-hero-chart{margin:14px 0;}
.ov-hero-breakdown{display:flex;gap:32px;padding-top:14px;border-top:1px solid #e3d6b8;margin-top:auto;}
.ov-hero-breakdown div span{display:block;}
.ov-bd-label{font-size:var(--fs-xs,0.75rem);color:#7d705b;text-transform:uppercase;letter-spacing:.6px;margin-bottom:3px;}
.ov-bd-value{font-size:var(--fs-lg,1.125rem);font-weight:700;color:var(--secondary);}

.ov-side{display:flex;flex-direction:column;gap:12px;}
.ov-mini{flex:1;background:#f7f1e3;border:1px solid #d8c9a8;border-radius:0;box-shadow:0 2px 10px rgba(0,0,0,.07);padding:16px 18px;display:flex;flex-direction:column;justify-content:center;}
.ov-mini-label{font-size:var(--fs-xs,0.75rem);color:#7d705b;text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px;}
.ov-mini-value{font-size:var(--fs-2xl,1.75rem);font-weight:700;color:var(--secondary);line-height:1;}
.ov-mini-value.is-alert{color:#b0392b;}
.ov-mini-value.is-clear{color:#4d7a4a;}

.ov-secondary{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;}
@media(max-width:900px){.ov-secondary{grid-template-columns:repeat(2,1fr);}}
.ov-small{background:#f7f1e3;border:1px solid #d8c9a8;border-radius:0;box-shadow:0 2px 8px rgba(0,0,0,.06);padding:13px 16px;}
.ov-small-label{font-size:var(--fs-xs,0.75rem);color:#7d705b;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px;}
.ov-small-value{font-size:var(--fs-lg,1.125rem);font-weight:700;color:var(--secondary);}
.ov-small-value.is-alert{color:#b0392b;}

.ov-chart-card{background:#f7f1e3;border:1px solid #d8c9a8;border-radius:0;box-shadow:0 4px 15px rgba(0,0,0,.08);padding:22px 26px;}
.ov-chart-head{display:flex;align-items:baseline;justify-content:space-between;margin-bottom:4px;}
.ov-chart-title{font-size:var(--fs-md,1rem);font-weight:700;color:var(--secondary);}
.ov-chart-sub{font-size:var(--fs-xs,0.75rem);color:#7d705b;}
.ov-chart-svg{width:100%;height:180px;display:block;margin-top:10px;}
.ov-chart-axis{display:flex;justify-content:space-between;font-size:var(--fs-xs,0.75rem);color:#a89a80;margin-top:2px;}

.ov-tx-card{background:#f7f1e3;border:1px solid #d8c9a8;border-radius:0;box-shadow:0 4px 15px rgba(0,0,0,.08);padding:22px 26px 8px;}
.ov-tx-title{font-size:var(--fs-md,1rem);font-weight:700;color:var(--secondary);margin-bottom:14px;}
.ov-tx-row{display:flex;align-items:center;gap:14px;padding:12px 0;border-top:1px solid #e8dcc0;}
.ov-tx-row:first-of-type{border-top:none;}
.ov-tx-avatar{width:36px;height:36px;border-radius:50%;background:var(--primary);color:#f7f1e3;display:flex;align-items:center;justify-content:center;font-size:var(--fs-sm,0.8125rem);font-weight:700;flex-shrink:0;}
.ov-tx-who{flex:1;min-width:0;}
.ov-tx-name{font-size:var(--fs-base,0.875rem);font-weight:600;color:var(--secondary);}
.ov-tx-book{font-size:var(--fs-sm,0.8125rem);color:#7d705b;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.ov-tx-date{font-size:var(--fs-sm,0.8125rem);color:#7d705b;width:78px;flex-shrink:0;}
.ov-tx-amount{font-size:var(--fs-base,0.875rem);font-weight:700;color:var(--secondary);width:110px;text-align:right;flex-shrink:0;}
.ov-tx-status{font-size:var(--fs-xs,0.75rem);font-weight:700;text-transform:uppercase;letter-spacing:.4px;padding:4px 10px;border-radius:0;background:rgba(77,122,74,.15);color:#3d5f39;flex-shrink:0;margin-left:6px;}
.ov-tx-empty{padding:24px 0;text-align:center;color:#7d705b;font-size:var(--fs-base,0.875rem);}

.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:18px;margin-top:22px;}
.card{background:#f7f1e3;padding:22px;border-radius:0;text-align:center;box-shadow:0 4px 15px rgba(0,0,0,.08);transition:var(--transition);cursor:pointer;border:1px solid #d8c9a8;position:relative;overflow:hidden;}
.card::before{content:'';position:absolute;top:0;left:0;width:100%;height:4px;background:var(--primary);}
.card:hover{transform:translateY(-7px);box-shadow:0 8px 25px rgba(0,0,0,.13);}
.card a{text-decoration:none;color:var(--secondary);font-weight:600;display:block;font-size:var(--fs-md,1rem);}
.card i{font-size:var(--fs-2xl,1.75rem);color:var(--primary);margin-bottom:12px;display:block;}
.card p{font-size:var(--fs-sm,0.8125rem);color:#6b5f4d;margin-top:8px;}

::-webkit-scrollbar{width:6px;} ::-webkit-scrollbar-track{background:#e8dcc0;} ::-webkit-scrollbar-thumb{background:var(--primary);border-radius:0;}
</style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script>window.LO_LIVE = 'users,books,sales,rentals,reservations,cash_ledger';</script>
<script src="localon.js" defer></script>
</head>
<body>

<div class="welcome" style="display:flex;align-items:flex-start;justify-content:space-between;gap:24px;flex-wrap:wrap;">
    <div>
        <h2>Welcome, <?php echo htmlspecialchars($username); ?>!</h2>
        <p>Role: <strong>Administrator</strong> &nbsp;|&nbsp; <?php echo date('l, F j, Y'); ?></p>
        <p>You have full access to all system features and administrative controls.</p>
    </div>
    <div style="display:flex;flex-direction:column;align-items:flex-start;gap:6px;flex-shrink:0;">
        <label for="yearSelect" style="font-size:var(--fs-base,0.875rem);font-weight:700;color:var(--secondary);letter-spacing:.3px;">Choose Year:</label>
        <select id="yearSelect" onchange="switchYear(this.value)"
            style="padding:8px 14px;border:2px solid var(--primary);border-radius:0;font-size:var(--fs-md,1rem);font-weight:600;color:var(--secondary);background:#fffdf7;cursor:pointer;min-width:100px;">
            <?php foreach ($year_list as $yr): ?>
            <option value="<?php echo $yr; ?>" <?php echo $yr === $sel_year ? 'selected' : ''; ?>><?php echo $yr; ?></option>
            <?php endforeach; ?>
        </select>
    </div>
</div>
<script>
function switchYear(year) {
    const url = new URL(window.location.href);
    url.searchParams.set('year', year);
    window.location.href = url.toString();
}

function goToLowStock() {
    if (window.parent && window.parent.showContent) {
        window.parent.showContent('manage_books');
    }
    setTimeout(function () {
        const frame = window.parent.document.getElementById('frame_manage_books');
        if (frame && frame.contentWindow) {
            frame.contentWindow.postMessage({ action: 'activateLowStock' }, '*');
        }
    }, 180);
}
window.applyAdminExtras = function(v){ document.querySelectorAll('[data-admin-extra]').forEach(function(c){ c.style.display = v ? '' : 'none'; }); };
try { window.applyAdminExtras(!!(window.parent && window.parent.adminExtrasVisible)); } catch(e){}
</script>

<div class="section-title">Revenue Overview · <?php echo $sel_year; ?></div>
<div class="ov-hero-row">
    <div class="ov-hero">
        <div>
            <div class="ov-hero-label">Revenue</div>
            <div class="ov-hero-value tnum">₱<?php echo number_format($total_revenue, 2); ?></div>
            <div class="ov-hero-sub"><?php echo $sel_year; ?> · <?php echo number_format($total_sales); ?> transaction<?php echo $total_sales !== 1 ? 's' : ''; ?></div>
        </div>
        <div class="ov-hero-chart">
            <?php if ($sparkline['line']): ?>
            <svg viewBox="0 0 260 56" width="260" height="56" preserveAspectRatio="none">
                <polyline points="<?php echo $sparkline['line']; ?>" fill="none" stroke="#9c3b2e" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>
            </svg>
            <?php else: ?>
            <div class="ov-hero-sub">Not enough data yet for a trend line.</div>
            <?php endif; ?>
        </div>
        <div class="ov-hero-breakdown">
            <div><span class="ov-bd-label">Today</span><span class="ov-bd-value tnum">₱<?php echo number_format($today_revenue, 2); ?></span></div>
            <div><span class="ov-bd-label">Books Sold (counter)</span><span class="ov-bd-value tnum"><?php echo number_format($books_sold); ?></span></div>
        </div>
    </div>
    <div class="ov-side">
        <div class="ov-mini">
            <div class="ov-mini-label">Active Members</div>
            <div class="ov-mini-value tnum"><?php echo number_format($total_users); ?></div>
        </div>
        <div class="ov-mini">
            <div class="ov-mini-label">Active Rentals</div>
            <div class="ov-mini-value tnum"><?php echo number_format($active_rentals); ?></div>
        </div>
        <div class="ov-mini">
            <div class="ov-mini-label">Low Stock Books</div>
            <?php if ($low_stock_books > 0): ?>
            <div class="ov-mini-value tnum is-alert"
                 onclick="goToLowStock()"
                 title="Click to view low stock books"
                 style="cursor:pointer;text-decoration:underline dotted 2px;text-underline-offset:3px;">
                <?php echo number_format($low_stock_books); ?>
            </div>
            <?php else: ?>
            <div class="ov-mini-value tnum is-clear"><?php echo number_format($low_stock_books); ?></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="section-title">Library Activity</div>
<div class="ov-secondary">
    <div class="ov-small">
        <div class="ov-small-label">Total Books</div>
        <div class="ov-small-value tnum"><?php echo number_format($total_books); ?></div>
    </div>
    <div class="ov-small">
        <div class="ov-small-label">Total Rentals</div>
        <div class="ov-small-value tnum"><?php echo number_format($total_rentals); ?></div>
    </div>
    <div class="ov-small">
        <div class="ov-small-label">Overdue Books</div>
        <div class="ov-small-value tnum <?php echo $overdue_rentals > 0 ? 'is-alert' : ''; ?>"><?php echo number_format($overdue_rentals); ?></div>
    </div>
    <div class="ov-small">
        <div class="ov-small-label">Returned Books</div>
        <div class="ov-small-value tnum"><?php echo number_format($returned_books); ?></div>
    </div>
</div>

<div class="section-title">Reservations &amp; Cash</div>
<div class="ov-secondary">
    <div class="ov-small">
        <div class="ov-small-label">Pending Pickups</div>
        <div class="ov-small-value tnum"><?php echo number_format($pending_pickups); ?></div>
    </div>
    <div class="ov-small">
        <div class="ov-small-label">Unpaid Missing-Book Balances</div>
        <div class="ov-small-value tnum <?php echo $unpaid_missing > 0 ? 'is-alert' : ''; ?>"><?php echo number_format($unpaid_missing); ?></div>
    </div>
    <div class="ov-small">
        <div class="ov-small-label">Cash Drawer Today (net)</div>
        <div class="ov-small-value tnum">₱<?php echo number_format($cash_today_net, 2); ?></div>
    </div>
</div>

<div class="section-title">Monthly Breakdown · <?php echo $sel_year; ?></div>
<div class="ov-chart-card">
    <div class="ov-chart-head">
        <div class="ov-chart-title">Monthly Revenue</div>
        <div class="ov-chart-sub"><?php echo $sel_year; ?></div>
    </div>
    <?php if ($trend['line']): ?>
    <svg class="ov-chart-svg" viewBox="0 0 1000 170" preserveAspectRatio="none">
        <defs>
            <linearGradient id="revFill" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stop-color="#9c3b2e" stop-opacity="0.22"/>
                <stop offset="100%" stop-color="#9c3b2e" stop-opacity="0"/>
            </linearGradient>
        </defs>
        <path d="<?php echo $trend['area']; ?>" fill="url(#revFill)" stroke="none"/>
        <polyline points="<?php echo $trend['line']; ?>" fill="none" stroke="#9c3b2e" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>
    </svg>
    <div class="ov-chart-axis">
        <?php
        $month_names = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
        for ($mi = 0; $mi < $months_to_show; $mi++):
            if ($mi === 0 || $mi === (int)floor(($months_to_show-1)/2) || $mi === $months_to_show - 1):
        ?>
        <span><?php echo $month_names[$mi]; ?></span>
        <?php endif; endfor; ?>
    </div>
    <?php else: ?>
    <p class="ov-tx-empty">No sales recorded for <?php echo $sel_year; ?> yet.</p>
    <?php endif; ?>
</div>

<div class="section-title">Recent Transactions</div>
<div class="ov-tx-card">
    <?php if (empty($recent_tx)): ?>
        <p class="ov-tx-empty">No sales recorded yet.</p>
    <?php else: foreach ($recent_tx as $tx):
        $initials = strtoupper(substr($tx['username'], 0, 1) . substr($tx['username'], 1, 1));
        $type_labels = ['purchase' => 'Counter Sale', 'rental' => 'Rental', 'damage' => 'Missing/Damaged'];
        $type_label = $type_labels[$tx['type']] ?? 'Paid';
    ?>
        <div class="ov-tx-row">
            <div class="ov-tx-avatar"><?php echo htmlspecialchars($initials); ?></div>
            <div class="ov-tx-who">
                <div class="ov-tx-name"><?php echo htmlspecialchars($tx['username']); ?></div>
                <div class="ov-tx-book"><?php echo htmlspecialchars($tx['title']); ?> &times; <?php echo (int)$tx['quantity']; ?></div>
            </div>
            <div class="ov-tx-date tnum"><?php echo (new DateTime($tx['sale_date']))->format('M j'); ?></div>
            <div class="ov-tx-amount tnum">₱<?php echo number_format($tx['total_price'], 2); ?></div>
            <div class="ov-tx-status"><?php echo htmlspecialchars($type_label); ?></div>
        </div>
    <?php endforeach; endif; ?>
</div>

<div class="section-title">Quick Access</div>
<div class="cards">
    <div class="card" onclick="parent.showContent('register_user')"><i class="fas fa-user-plus"></i><a href="javascript:void(0)">Register User</a><p>Add new library users</p></div>
    <div class="card" onclick="parent.showContent('manage_users')"><i class="fas fa-users"></i><a href="javascript:void(0)">Manage Users</a><p>Manage all user accounts</p></div>
    <div class="card" onclick="parent.showContent('manage_books')"><i class="fas fa-book"></i><a href="javascript:void(0)">Manage Books</a><p>Book catalog & inventory</p></div>
    <div class="card" onclick="parent.showContent('manage_renting')"><i class="fas fa-book-reader"></i><a href="javascript:void(0)">Renting</a><p>Manage rentals and returns</p></div>
    <div class="card" onclick="parent.showContent('manage_sales')"><i class="fas fa-cash-register"></i><a href="javascript:void(0)">Cash &amp; Revenue</a><p>Cash ledger and revenue</p></div>
    <div class="card" data-admin-extra="1" style="display:none" onclick="parent.showContent('audit_logs')"><i class="fas fa-shield-alt"></i><a href="javascript:void(0)">Audit Logs</a><p>Security & system activity</p></div>
    <div class="card" data-admin-extra="1" style="display:none" onclick="parent.showContent('backup_restore')"><i class="fas fa-database"></i><a href="javascript:void(0)">DB Recovery</a><p>Backups and restore</p></div>
    <div class="card" onclick="parent.showContent('manage_profile')"><i class="fas fa-user-cog"></i><a href="javascript:void(0)">Manage Profile</a><p>Update your account</p></div>
</div>

</body>
</html>
