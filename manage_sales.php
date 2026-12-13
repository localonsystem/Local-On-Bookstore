<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once __DIR__ . "/validation_helper.php";
require_once "audit_helper.php";
require_once __DIR__ . "/commerce_helper.php";

if (!isset($_SESSION["user_id"]) || !($_SESSION["role"] ?? '') === 'admin') {
    header("Location: login.php");
    exit();
}
$username = $_SESSION["username"];
require_once __DIR__ . '/rental_helper.php';
$role = $_SESSION["role"];
$user_id = $_SESSION["user_id"];
audit_log($conn, $user_id, $username, 'MANAGE_SALES_VIEW', 'Viewed Cash & Revenue page');


$success_message = $error_message = "";
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (isset($_POST["process_sale"])) {
        $book_id = (int)($_POST["book_id"] ?? 0);
        $quantity = intval($_POST["quantity"] ?? 0);
        $stmt = $conn->prepare("SELECT title, price, stock FROM books WHERE book_id = ?");
        $stmt->bind_param("i", $book_id); $stmt->execute();
        $book = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($book && $quantity > 0 && $quantity <= 50) {
            $total_price = $book['price'] * $quantity;
            $conn->begin_transaction();
            try {
                // guarded decrement — two clerks can't both sell the last copy
                $stmt = $conn->prepare("UPDATE books SET stock = stock - ? WHERE book_id = ? AND stock >= ?");
                $stmt->bind_param("iii", $quantity, $book_id, $quantity); $stmt->execute();
                if ($stmt->affected_rows < 1) { $stmt->close(); throw new Exception("Insufficient stock. Available: " . $book['stock']); }
                $stmt->close();
                $stmt = $conn->prepare("INSERT INTO sales (book_id, user_id, quantity, total_price, type, sale_date) VALUES (?, ?, ?, ?, 'purchase', CURRENT_TIMESTAMP)");
                $stmt->bind_param("iiid", $book_id, $user_id, $quantity, $total_price); $stmt->execute();
                $sale_id = $stmt->insert_id; $stmt->close();
                cash_record($conn, null, null, $user_id, 'sale_in', $total_price, "Counter sale #$sale_id: $quantity × '{$book['title']}'");
                $details = "Sold {$quantity} copies of '{$book['title']}' for ₱" . number_format($total_price, 2) . " cash";
                $stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'SALE', 'Sales', ?, ?)");
                $stmt->bind_param("iis", $user_id, $sale_id, $details); $stmt->execute(); $stmt->close();
                $conn->commit();
                $success_message = "Sale recorded — COLLECT ₱" . number_format($total_price, 2) . " CASH from the customer.";
                audit_log($conn, $user_id, $username, 'SALE_PROCESSED', $details);
            } catch (Exception $e) {
                $conn->rollback();
                $error_message = "Error processing sale: " . $e->getMessage();
            }
        } else {
            $error_message = "Invalid book or quantity (1–50 copies per sale).";
        }
    }
    elseif (isset($_POST["delete_sale"]) && $role === 'admin') {
        $sale_id = (int)($_POST["sale_id"] ?? 0);
        $stmt = $conn->prepare("SELECT s.book_id, s.quantity, s.total_price, s.type, b.title FROM sales s JOIN books b ON s.book_id = b.book_id WHERE s.sale_id = ?");
        $stmt->bind_param("i", $sale_id); $stmt->execute();
        $sale = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$sale) { $error_message = "Sale record not found."; }
        elseif ($sale['type'] !== 'purchase') { $error_message = "Only counter sales can be voided here. Rental and missing-book money is handled from the Renting page."; }
        else {
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("UPDATE books SET stock = stock + ? WHERE book_id = ?");
                $stmt->bind_param("ii", $sale['quantity'], $sale['book_id']); $stmt->execute(); $stmt->close();
                $stmt = $conn->prepare("DELETE FROM sales WHERE sale_id = ? AND type = 'purchase'");
                $stmt->bind_param("i", $sale_id); $stmt->execute(); $stmt->close();
                cash_record($conn, null, null, $user_id, 'refund_out', $sale['total_price'], "Voided counter sale #$sale_id — cash handed back");
                $details = "Voided sale #$sale_id of {$sale['quantity']} copies of '{$sale['title']}' (₱" . number_format($sale['total_price'], 2) . " handed back)";
                $stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'DELETE', 'Sales', ?, ?)");
                $stmt->bind_param("iis", $user_id, $sale_id, $details); $stmt->execute(); $stmt->close();
                $conn->commit();
                $success_message = "Sale voided — stock restored. GIVE BACK ₱" . number_format($sale['total_price'], 2) . " cash.";
                audit_log($conn, $user_id, $username, 'SALE_VOIDED', $details);
            } catch (Exception $e) { $conn->rollback(); $error_message = "Error voiding sale: " . $e->getMessage(); }
        }
    }
}
$books_result = $conn->query("SELECT book_id, title, author, price, stock FROM books WHERE stock > 0 ORDER BY title");

$date_from = v_filter_date($_GET["date_from"] ?? "");
$date_to   = v_filter_date($_GET["date_to"]   ?? "");
if (!$date_from && !$date_to) { $date_from = $date_to = date('Y-m-d'); }
if (!$date_from) $date_from = $date_to;
if (!$date_to)   $date_to   = $date_from;
if ($date_from > $date_to) { $t = $date_from; $date_from = $date_to; $date_to = $t; }
$staff_filter = (int)($_GET["staff_id"] ?? 0);
$kind_filter  = $_GET["kind"] ?? "";
$kinds = [
    'sale_in'    => ['Counter sale (in)',          1],
    'advance_in' => ['Advance paid (in)',          1],
    'rental_in'  => ['Rental paid on return (in)', 1],
    'extra_in'   => ['Late days paid (in)',        1],
    'damage_in'  => ['Missing/damaged paid (in)',  1],
    'balance_in' => ['Missing balance paid (in)',  1],
    'refund_out' => ['Cash handed back (out)',    -1],
];
if (!isset($kinds[$kind_filter])) $kind_filter = "";

$where = " WHERE DATE(c.created_at) BETWEEN ? AND ?"; $types = "ss"; $params = [$date_from, $date_to];
if ($staff_filter) { $where .= " AND c.staff_id = ?"; $types .= "i"; $params[] = $staff_filter; }
if ($kind_filter)  { $where .= " AND c.kind = ?";     $types .= "s"; $params[] = $kind_filter; }

$st = $conn->prepare("SELECT c.entry_id, c.rental_id, c.member_name, c.staff_name, c.kind, c.amount, c.note, c.created_at
                        FROM cash_ledger c $where ORDER BY c.created_at DESC, c.entry_id DESC");
$st->bind_param($types, ...$params); $st->execute();
$ledger = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();

$cash_in = $cash_out = 0.0; $by_staff = [];
foreach ($ledger as $e) {
    $sn = $e['staff_name'] ?: '(deleted account)';
    $by_staff[$sn] ??= ['in' => 0.0, 'out' => 0.0];
    if ($e['kind'] === 'refund_out') { $cash_out += $e['amount']; $by_staff[$sn]['out'] += $e['amount']; }
    else { $cash_in += $e['amount']; $by_staff[$sn]['in'] += $e['amount']; }
}
$net_cash = $cash_in - $cash_out;

$rv = $conn->prepare("SELECT COALESCE(SUM(total_price),0) FROM sales WHERE DATE(sale_date) BETWEEN ? AND ?");
$rv->bind_param("ss", $date_from, $date_to); $rv->execute();
$revenue = (float)$rv->get_result()->fetch_row()[0]; $rv->close();

$sq = $conn->prepare("SELECT s.sale_id, b.title, b.author, s.quantity, s.total_price, s.sale_date, u.username
                        FROM sales s JOIN books b ON b.book_id = s.book_id JOIN users u ON u.user_id = s.user_id
                       WHERE s.type = 'purchase' AND DATE(s.sale_date) BETWEEN ? AND ? ORDER BY s.sale_date DESC");
$sq->bind_param("ss", $date_from, $date_to); $sq->execute();
$counter_sales = $sq->get_result()->fetch_all(MYSQLI_ASSOC); $sq->close();
$top_books_result = $conn->query("SELECT b.title, SUM(s.quantity) AS total_sold, SUM(s.total_price) AS total_revenue
                                    FROM sales s JOIN books b ON s.book_id = b.book_id WHERE s.type = 'purchase'
                                   GROUP BY b.book_id, b.title ORDER BY total_sold DESC LIMIT 5");
$unpaid = $conn->query("SELECT r.rental_id, u.username, bk.title, r.amount_charged, r.prepaid_amount, r.return_date
                          FROM rentals r JOIN users u ON u.user_id = r.user_id JOIN books bk ON bk.book_id = r.book_id
                         WHERE r.status = 'missing' AND r.settled_at IS NULL ORDER BY r.return_date")->fetch_all(MYSQLI_ASSOC);
$unpaid_total = 0.0; foreach ($unpaid as $u) $unpaid_total += max(0, $u['amount_charged'] - $u['prepaid_amount']);

$staff_list = $conn->query("SELECT user_id, username FROM users WHERE role = 'admin' AND deleted_at IS NULL ORDER BY username")->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Cash &amp; Revenue</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        body {
            font-family: 'IBM Plex Sans', sans-serif;
            margin: 0;
            background: #f1e8d6;
            color: #241d15;
            padding: 20px;
        }
        .container {
            max-width: 1920px;
            margin: 0 auto;
        }
        .header {
            margin-bottom: 30px;
        }
        .header h2 {
            color: #1c1712;
            margin-bottom: 10px;
        }
        .role-badge {
            background: #9c3b2e;
            color: white;
            padding: 4px 12px;
            border-radius: 0;
            font-size: var(--fs-base,0.875rem);
            display: inline-block;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: #f7f1e3;
            padding: 20px;
            border-radius: 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            text-align: center;
        }
        .stat-number {
            font-size: 2em;
            font-weight: bold;
            color: #9c3b2e;
            margin: 10px 0;
        }
        .stat-label {
            color: #6b5f4d;
            font-size: var(--fs-base,0.875rem);
        }
        .form-container, .sales-table, .top-books {
            background: #f7f1e3;
            padding: 25px;
            border-radius: 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 25px;
        }
        .form-container h3, .sales-table h3, .top-books h3 {
            margin-top: 0;
            color: #1c1712;
            border-bottom: 2px solid #f1e8d6;
            padding-bottom: 10px;
        }
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 15px;
        }
        .form-group {
            display: flex;
            flex-direction: column;
        }
        .form-group label {
            margin-bottom: 5px;
            font-weight: bold;
            color: #4a4034;
        }
        .form-container input, .form-container select {
            padding: 10px;
            border: 1px solid #d8c9a8;
            border-radius: 0;
            font-size: var(--fs-base,0.875rem);
        }
        .form-container input:focus, .form-container select:focus {
            outline: none;
            border-color: #9c3b2e;
            box-shadow: 0 0 5px rgba(156,59,46, 0.3);
        }
        .btn {
            padding: 10px 20px;
            border: none;
            border-radius: 0;
            cursor: pointer;
            font-size: var(--fs-base,0.875rem);
            transition: all 0.3s;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .btn-primary {
            background: #9c3b2e;
            color: white;
        }
        .btn-primary:hover {
            background: #7a2c22;
        }
        .btn-secondary {
            background: #9c3b2e;
            color: white;
        }
        .btn-secondary:hover {
            background: #7a2c22;
        }
        .btn-danger {
            background: #b0392b;
            color: white;
            padding: 6px 12px;
            font-size: var(--fs-xs,0.75rem);
        }
        .btn-danger:hover {
            background: #8f2d21;
        }
        .filter-form {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            align-items: end;
            margin-bottom: 20px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        table th, table td {
            padding: 12px 15px;
            text-align: left;
            border-bottom: 1px solid #e3d6b8;
        }
        table th {
            background: #2a2116;
            color: white;
            font-weight: 600;
            position: sticky;
            top: 0;
        }
        table tr:hover {
            background: #f1e8d6;
        }
        .message {
            padding: 15px;
            margin-bottom: 20px;
            border-radius: 0;
            border-left: 4px solid;
        }
        .success {
            background: #e0e8d2;
            color: #3d5f39;
            border-left-color: #4d7a4a;
        }
        .error {
            background: #efd5cf;
            color: #7a2c22;
            border-left-color: #b0392b;
        }
        .empty-state {
            text-align: center;
            padding: 40px;
            color: #6b5f4d;
        }
        .empty-state i {
            font-size: 3em;
            margin-bottom: 15px;
            color: #b8aa8c;
        }
        .price {
            color: #4d7a4a;
            font-weight: bold;
        }
        .quantity {
            background: #e8dcc0;
            color: #9c3b2e;
            padding: 4px 8px;
            border-radius: 0;
            font-size: var(--fs-xs,0.75rem);
            font-weight: bold;
        }
        .timestamp {
            font-size: var(--fs-xs,0.75rem);
            color: #6b5f4d;
        }
        .book-info {
            display: flex;
            flex-direction: column;
        }
        .book-title {
            font-weight: bold;
            color: #1c1712;
        }
        .book-author {
            font-size: var(--fs-xs,0.75rem);
            color: #6b5f4d;
        }
        .top-books-list {
            display: grid;
            gap: 10px;
        }
        .top-book-item {
            display: flex;
            justify-content: between;
            align-items: center;
            padding: 10px;
            background: #f1e8d6;
            border-radius: 0;
        }
        .book-rank {
            background: #9c3b2e;
            color: white;
            width: 24px;
            height: 24px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: var(--fs-xs,0.75rem);
            font-weight: bold;
        }
    </style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script>window.LO_BUSY=function(){var el=document.getElementById('saleBookIdHidden'); return !!(el && el.value);};</script>
<script>window.LO_LIVE = 'sales,cash_ledger,rentals,books';</script>
<script src="localon.js" defer></script>
</head>
<body>
    <div class="container">
        <div class="page-head">
            <h2 class="page-title"><i class="fa fa-cash-register"></i> Sales, Cash &amp; Revenue</h2>
            <div class="page-actions">
                <span class="role-badge"><?php echo htmlspecialchars($role); ?></span>
                <button type="button" class="page-back" onclick="window.parent.showContent('dashboard')"><i class="fas fa-arrow-left"></i> Back</button>
            </div>
        </div>

        <?php if ($success_message): ?><div class="message success"><i class="fa fa-check-circle"></i> <?php echo htmlspecialchars($success_message); ?></div><?php endif; ?>
        <?php if ($error_message): ?><div class="message error"><i class="fa fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_message); ?></div><?php endif; ?>

        <div class="stats-grid">
            <div class="stat-card"><div class="stat-label">Cash received</div><div class="stat-number"><?php echo money($cash_in); ?></div></div>
            <div class="stat-card"><div class="stat-label">Cash handed back</div><div class="stat-number"><?php echo money($cash_out); ?></div></div>
            <div class="stat-card"><div class="stat-label">Cash that should be in the drawer</div><div class="stat-number"><?php echo money($net_cash); ?></div></div>
            <div class="stat-card"><div class="stat-label">Revenue earned (completed rentals)</div><div class="stat-number"><?php echo money($revenue); ?></div></div>
            <div class="stat-card"><div class="stat-label">Unpaid missing-book balances (all time)</div><div class="stat-number" style="<?php echo $unpaid_total > 0 ? '' : 'color:#4d7a4a'; ?>"><?php echo money($unpaid_total); ?></div></div>
        </div>
        <p style="color:#6b5f4d;font-size:var(--fs-sm,0.8125rem);margin:-10px 0 20px">
            Figures cover <strong><?php echo htmlspecialchars($date_from); ?></strong> to <strong><?php echo htmlspecialchars($date_to); ?></strong>.
            Revenue can be higher than cash received while a rental is still out on a prepaid advance, and cash can be higher than revenue for the same reason — the ledger is the source of truth for what is physically in the drawer.
        </p>

        <?php if ($role === 'admin'): ?>
        <div class="form-container">
            <h3><i class="fa fa-cash-register"></i> Process New Counter Sale</h3>
            <div style="margin-bottom:14px">
                <label style="font-weight:700;color:#4a4034;font-size:var(--fs-sm,0.8125rem);display:block;margin-bottom:6px"><i class="fa fa-book"></i> Search Book</label>
                <div style="display:flex;gap:10px;flex-wrap:wrap">
                    <input type="text" id="saleBookSearch" placeholder="Type title or author…" oninput="filterSaleBooks()"
                        autocomplete="off"
                        style="flex:1;min-width:180px;padding:9px 12px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-sm,0.8125rem)">
                    <select id="saleCategoryFilter" onchange="filterSaleBooks()"
                        style="padding:9px 12px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-sm,0.8125rem)">
                        <option value="">All Categories</option>
                        <?php
                        $cats = $conn->query("SELECT category_id, category_name FROM book_categories ORDER BY category_name");
                        if($cats) while($ct=$cats->fetch_assoc()):
                        ?><option value="<?= $ct['category_id'] ?>"><?= htmlspecialchars($ct['category_name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                    <select id="saleMoodFilter" onchange="filterSaleBooks()"
                        style="padding:9px 12px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-sm,0.8125rem)">
                        <option value="">All Moods</option>
                        <?php
                        $mds = $conn->query("SELECT mood_id, mood_name FROM moods ORDER BY mood_name");
                        if($mds) while($md=$mds->fetch_assoc()):
                        ?><option value="<?= $md['mood_id'] ?>"><?= htmlspecialchars($md['mood_name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div id="saleBookCards" style="margin-top:12px;display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px;max-height:280px;overflow-y:auto"></div>
                <div id="saleSelectedBook" style="margin-top:10px;display:none;padding:10px 14px;background:#e8dcc0;border:1px solid #9c3b2e;border-radius:0;font-size:var(--fs-sm,0.8125rem)">
                    <div style="display:flex;justify-content:space-between;align-items:flex-start">
                        <div>
                            <div style="font-weight:700;color:#7a2c22"><i class="fa fa-check-circle"></i> <span id="saleSelectedBookName"></span></div>
                            <div style="font-size:var(--fs-xs,0.75rem);color:#4a4034;margin-top:2px">by <span id="saleSelectedBookAuthor"></span> &nbsp;·&nbsp; ₱<span id="saleSelectedBookPrice"></span> &nbsp;·&nbsp; Stock: <span id="saleSelectedBookStock"></span></div>
                        </div>
                        <button type="button" onclick="clearSaleBook()" title="Unselect this book"
                            style="background:#b0392b;color:white;border:none;border-radius:0;padding:4px 10px;cursor:pointer;font-size:var(--fs-xs,0.75rem);font-weight:600;margin-left:10px;flex-shrink:0">
                            <i class="fa fa-times"></i> Unselect
                        </button>
                    </div>
                </div>
            </div>
            <div id="saleQtyTotalRow" style="display:none;gap:14px;align-items:flex-end;flex-wrap:wrap;margin-bottom:14px">
                <div>
                    <label style="font-weight:700;color:#4a4034;font-size:var(--fs-sm,0.8125rem);display:block;margin-bottom:5px">Quantity</label>
                    <input type="number" id="saleQuantity" min="1" value="1" oninput="updateSaleTotal()"
                        style="width:100px;padding:9px 12px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem)">
                </div>
                <div>
                    <label style="font-weight:700;color:#4a4034;font-size:var(--fs-sm,0.8125rem);display:block;margin-bottom:5px">Total</label>
                    <div id="saleTotalDisplay" style="padding:9px 16px;background:#e8dcc0;border-radius:0;font-weight:700;font-size:var(--fs-md,1rem);color:#7a2c22;min-width:100px">₱0.00</div>
                </div>
            </div>
            <form method="POST" id="saleSubmitForm">
                <input type="hidden" name="book_id" id="saleBookIdHidden">
                <input type="hidden" name="quantity" id="saleQuantityHidden">
                <button type="submit" name="process_sale" class="btn btn-primary" id="saleSubmitBtn" disabled style="opacity:.5">
                    <i class="fa fa-check"></i> Process Sale
                </button>
            </form>
        </div>

        <script>
        const saleBooks = <?php
            $sb = $conn->query("SELECT b.book_id,b.title,b.author,b.price,b.stock,b.category_id,GROUP_CONCAT(bm.mood_id) as mood_ids FROM books b LEFT JOIN book_moods bm ON b.book_id=bm.book_id WHERE b.stock>0 GROUP BY b.book_id ORDER BY b.title");
            $sba=[]; if($sb) while($bk=$sb->fetch_assoc()) $sba[]=$bk;
            echo json_encode($sba);
        ?>;
        let selSaleBookId=null, selSalePrice=0, selSaleStock=0;

        // Escape backslashes first, then quotes, before embedding a string in a single-quoted JS literal inside an onclick="..." attribute;
        // "\'" alone escapes nothing and breaks titles like "Man's Search for Meaning".
        function escAttr(str) {
            return String(str)
                .replace(/\\/g, '\\\\')
                .replace(/'/g, "\\'")
                .replace(/"/g, '&quot;');
        }

        function filterSaleBooks() {
            const q  = document.getElementById('saleBookSearch').value.toLowerCase();
            const cat = document.getElementById('saleCategoryFilter').value;
            const mood = document.getElementById('saleMoodFilter').value;
            let filtered = saleBooks.filter(b=>String(b.book_id)!==String(selSaleBookId));
            if(q)    filtered = filtered.filter(b=>b.title.toLowerCase().includes(q)||b.author.toLowerCase().includes(q));
            if(cat)  filtered = filtered.filter(b=>String(b.category_id)===cat);
            if(mood) filtered = filtered.filter(b=>b.mood_ids && b.mood_ids.split(',').includes(mood));
            const box = document.getElementById('saleBookCards');
            if(!filtered.length) { box.innerHTML='<div style="color:#a39679;font-size:var(--fs-sm,0.8125rem);padding:10px">No books found.</div>'; return; }
            box.innerHTML = filtered.slice(0,30).map(b=>`
                <div onclick="selectSaleBook(${b.book_id},'${escAttr(b.title)}','${escAttr(b.author)}',${b.price},${b.stock})"
                    style="padding:10px 12px;border:1px solid #d8c9a8;border-radius:0;cursor:pointer;background:#f7f1e3;transition:.15s"
                    onmouseover="this.style.borderColor='#9c3b2e';this.style.background='#e8dcc0'"
                    onmouseout="this.style.borderColor='#d8c9a8';this.style.background='#f7f1e3'">
                    <div style="font-weight:600;font-size:var(--fs-sm,0.8125rem);color:#1c1712">${b.title}</div>
                    <div style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d;margin:2px 0">by ${b.author}</div>
                    <div style="font-size:var(--fs-xs,0.75rem);font-weight:700;color:#9c3b2e">₱${parseFloat(b.price).toFixed(2)} &nbsp;<span style="color:#6b5f4d;font-weight:400">· ${b.stock} in stock</span></div>
                </div>`).join('');
        }
        function selectSaleBook(id,title,author,price,stock) {
            selSaleBookId=id; selSalePrice=parseFloat(price); selSaleStock=stock;
            document.getElementById('saleBookIdHidden').value=id;
            document.getElementById('saleSelectedBookName').textContent=title;
            document.getElementById('saleSelectedBookAuthor').textContent=author;
            document.getElementById('saleSelectedBookPrice').textContent=selSalePrice.toFixed(2);
            document.getElementById('saleSelectedBookStock').textContent=stock;
            document.getElementById('saleSelectedBook').style.display='block';
            document.getElementById('saleBookCards').innerHTML='';
            document.getElementById('saleBookSearch').value='';
            document.getElementById('saleQuantity').max=Math.min(stock,50);
            document.getElementById('saleQuantity').value=1;
            document.getElementById('saleQtyTotalRow').style.display='flex';
            updateSaleTotal();
        }
        function updateSaleTotal() {
            const qty = parseInt(document.getElementById('saleQuantity').value)||1;
            document.getElementById('saleQuantityHidden').value=qty;
            const total = selSalePrice*qty;
            document.getElementById('saleTotalDisplay').textContent='₱'+total.toFixed(2);
            const btn=document.getElementById('saleSubmitBtn');
            const ok=selSaleBookId && qty>=1 && qty<=selSaleStock;
            btn.disabled=!ok; btn.style.opacity=ok?'1':'.5';
        }
        function clearSaleBook() {
            selSaleBookId=null; selSalePrice=0; selSaleStock=0;
            document.getElementById('saleBookIdHidden').value='';
            document.getElementById('saleSelectedBook').style.display='none';
            document.getElementById('saleQtyTotalRow').style.display='none';
            document.getElementById('saleTotalDisplay').textContent='₱0.00';
            document.getElementById('saleQuantity').value=1;
            document.getElementById('saleQuantity').removeAttribute('max');
            const btn=document.getElementById('saleSubmitBtn');
            btn.disabled=true; btn.style.opacity='.5';
            filterSaleBooks();
        }
        filterSaleBooks();
        document.getElementById('saleQuantity').addEventListener('input', updateSaleTotal);
        </script>
        <?php endif; ?>

        <div class="form-container">
            <h3><i class="fa fa-filter"></i> Filter</h3>
            <form method="GET" class="form-grid" id="cashFilter">
                <div class="form-group"><label>From</label><input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" max="<?php echo date('Y-m-d'); ?>"></div>
                <div class="form-group"><label>To</label><input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" max="<?php echo date('Y-m-d'); ?>"></div>
                <div class="form-group"><label>Handled by</label>
                    <select name="staff_id"><option value="0">Everyone</option>
                    <?php foreach ($staff_list as $sl): ?><option value="<?php echo (int)$sl['user_id']; ?>" <?php echo $staff_filter == $sl['user_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($sl['username']); ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group"><label>Type</label>
                    <select name="kind"><option value="">All types</option>
                    <?php foreach ($kinds as $k => $kv): ?><option value="<?php echo $k; ?>" <?php echo $kind_filter === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($kv[0]); ?></option><?php endforeach; ?>
                    </select></div>
                <div class="form-group" style="align-self:flex-end"><button class="btn btn-primary" type="submit"><i class="fa fa-search"></i> Apply</button></div>
            </form>
        </div>

        <div class="sales-table">
            <h3><i class="fa fa-triangle-exclamation"></i> Unpaid missing-book balances</h3>
            <?php if (!$unpaid): ?><div class="empty-state"><p>Nothing owed.</p></div><?php else: ?>
            <table><thead><tr><th>Rental</th><th>Member</th><th>Book</th><th>Marked missing</th><th>Owed in cash</th></tr></thead><tbody>
            <?php foreach ($unpaid as $u): ?>
                <tr><td>#<?php echo (int)$u['rental_id']; ?></td><td><?php echo htmlspecialchars($u['username']); ?></td><td><?php echo htmlspecialchars($u['title']); ?></td>
                    <td><?php echo $u['return_date'] ? date('M j, Y', strtotime($u['return_date'])) : '—'; ?></td>
                    <td><strong><?php echo money(max(0, $u['amount_charged'] - $u['prepaid_amount'])); ?></strong></td></tr>
            <?php endforeach; ?></tbody></table>
            <p style="font-size:var(--fs-sm,0.8125rem);color:#6b5f4d;margin-top:10px">Collect these from <strong>Renting → Collect</strong> so the cash is recorded.</p>
            <?php endif; ?>
        </div>

        <div class="sales-table">
            <h3><i class="fa fa-list"></i> Cash ledger</h3>
            <?php if (!$ledger): ?><div class="empty-state"><i class="fa fa-cash-register"></i><p>No cash movements for these filters.</p></div><?php else: ?>
            <div style="overflow-x:auto"><table>
                <thead><tr><th>When</th><th>Type</th><th>Member</th><th>Rental</th><th>Handled by</th><th style="text-align:right">Amount</th><th>Note</th></tr></thead>
                <tbody>
                <?php foreach ($ledger as $e): $out = $e['kind'] === 'refund_out'; ?>
                    <tr>
                        <td><?php echo date('M j, Y g:i A', strtotime($e['created_at'])); ?></td>
                        <td><?php echo htmlspecialchars($kinds[$e['kind']][0]); ?></td>
                        <td><?php echo htmlspecialchars($e['member_name'] ?? '—'); ?></td>
                        <td><?php echo $e['rental_id'] ? '#' . (int)$e['rental_id'] : '—'; ?></td>
                        <td><?php echo htmlspecialchars($e['staff_name'] ?? '—'); ?></td>
                        <td style="text-align:right;font-weight:700;color:<?php echo $out ? '#b0392b' : '#3d5f39'; ?>"><?php echo $out ? '−' : '+'; ?><?php echo money($e['amount']); ?></td>
                        <td style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d"><?php echo htmlspecialchars($e['note'] ?? ''); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr style="background:#f7f1e3;font-weight:700"><td colspan="5" style="text-align:right">Received</td><td style="text-align:right;color:#3d5f39">+<?php echo money($cash_in); ?></td><td></td></tr>
                    <tr style="background:#f7f1e3;font-weight:700"><td colspan="5" style="text-align:right">Handed back</td><td style="text-align:right;color:#b0392b">−<?php echo money($cash_out); ?></td><td></td></tr>
                    <tr style="background:#e8dcc0;font-weight:700"><td colspan="5" style="text-align:right">Should be in the drawer</td><td style="text-align:right"><?php echo money($net_cash); ?></td><td></td></tr>
                    <?php if (count($by_staff) > 1): ?>
                    <tr><td colspan="7" style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d">By person (net): <?php $bits = []; foreach ($by_staff as $n => $t) $bits[] = htmlspecialchars($n) . ' ' . money($t['in'] - $t['out']); echo implode(' · ', $bits); ?></td></tr>
                    <?php endif; ?>
                </tfoot></table></div>
            <?php endif; ?>
        </div>

        <div class="sales-table">
            <h3><i class="fa fa-shopping-bag"></i> Counter sales (<?php echo htmlspecialchars($date_from); ?> – <?php echo htmlspecialchars($date_to); ?>)</h3>
            <?php if (!$counter_sales): ?><div class="empty-state"><p>No counter sales in this period.</p></div><?php else: ?>
            <div style="overflow-x:auto"><table>
                <thead><tr><th>Sale</th><th>Book</th><th>Qty</th><th>Total (cash)</th><th>Processed by</th><th>Date</th><?php if ($role === 'admin'): ?><th>Actions</th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($counter_sales as $sale): ?>
                    <tr>
                        <td>#<?php echo (int)$sale['sale_id']; ?></td>
                        <td><div class="book-info"><span class="book-title"><?php echo htmlspecialchars($sale['title']); ?></span><span class="book-author">by <?php echo htmlspecialchars($sale['author']); ?></span></div></td>
                        <td><span class="quantity"><?php echo (int)$sale['quantity']; ?></span></td>
                        <td class="price"><?php echo money($sale['total_price']); ?></td>
                        <td><?php echo htmlspecialchars($sale['username']); ?></td>
                        <td class="timestamp"><?php echo date('M j, Y g:i A', strtotime($sale['sale_date'])); ?></td>
                        <?php if ($role === 'admin'): ?><td>
                            <form method="POST" style="display:inline;"><input type="hidden" name="sale_id" value="<?php echo (int)$sale['sale_id']; ?>">
                                <button type="submit" name="delete_sale" class="btn btn-danger" onclick="return confirm('Void this sale? Stock goes back and you must hand the cash back to the customer.')"><i class="fa fa-undo"></i> Void</button></form>
                        </td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </div>

        <div class="top-books">
            <h3><i class="fa fa-trophy"></i> Top selling books (counter sales)</h3>
            <?php if ($top_books_result && $top_books_result->num_rows > 0): ?>
            <div class="top-books-list"><?php $rank = 1; while ($tb = $top_books_result->fetch_assoc()): ?>
                <div class="top-book-item"><div style="display:flex;align-items:center;gap:10px;flex:1"><div class="book-rank"><?php echo $rank++; ?></div>
                <div><div style="font-weight:bold"><?php echo htmlspecialchars($tb['title']); ?></div>
                <div style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d">Sold: <?php echo (int)$tb['total_sold']; ?> | Revenue: <?php echo money($tb['total_revenue']); ?></div></div></div></div>
            <?php endwhile; ?></div>
            <?php else: ?><div class="empty-state"><p>No counter sales yet.</p></div><?php endif; ?>
        </div>
    </div>
    <script>setTimeout(function(){document.querySelectorAll('.message').forEach(function(m){m.style.display='none';});},7000);</script>
</body>
</html>
