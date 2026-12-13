<?php
// Rental rules shared by every page. Everything runs lazily on page load; there is no cron job.
// Normal rental: due 7 days after pickup (RENT_DEFAULT_DAYS).
// Advance rental: member picks 1–14 days online, pays the clerk cash for all of them at pickup; returning early refunds the unused days.
// Overdue: a notice grants RENT_GRACE_DAYS more; still not returned => status 'missing', full price owed at the store, member banned.
// All money is cash at the counter, recorded in cash_ledger by cash_record().
require_once __DIR__ . '/mail_helper.php';

require_once __DIR__ . '/commerce_helper.php';
if (!defined('RENT_DEFAULT_DAYS')) define('RENT_DEFAULT_DAYS', 7);
if (!defined('RENT_ADVANCE_MAX_DAYS')) define('RENT_ADVANCE_MAX_DAYS', 14);
if (!defined('RENT_GRACE_DAYS')) define('RENT_GRACE_DAYS', 7);

if (!function_exists('ensure_rental_schema')) {
    function ensure_rental_schema($conn) {
        static $done = false;
        if ($done) return; $done = true;
        $cols = function ($table) use ($conn) {
            $have = []; $r = $conn->query("SHOW COLUMNS FROM `$table`");
            if ($r) { while ($row = $r->fetch_assoc()) $have[$row['Field']] = $row; }
            return $have;
        };
        $add = function ($table, $have, $want) use ($conn) {
            foreach ($want as $c => $def) if (!isset($have[$c])) $conn->query("ALTER TABLE `$table` ADD COLUMN `$c` $def");
        };
        $r = $cols('rentals');
        if ($r) {
            $add('rentals', $r, [
                'due_date'       => "DATETIME DEFAULT NULL",
                'prepaid_days'   => "INT NOT NULL DEFAULT 0",
                'prepaid_amount' => "DECIMAL(10,2) NOT NULL DEFAULT 0.00",
                'notice_sent_at' => "DATETIME DEFAULT NULL",
                'notice_result'  => "VARCHAR(160) DEFAULT NULL",
                'refund_due'     => "DECIMAL(10,2) DEFAULT NULL",
                'settled_at'     => "DATETIME DEFAULT NULL",
            ]);
            if (isset($r['status']) && stripos($r['status']['Type'], "'missing'") === false) {
                $conn->query("ALTER TABLE rentals MODIFY `status` ENUM('active','returned','returned_damaged','missing') NOT NULL DEFAULT 'active'");
            }
            $conn->query("UPDATE rentals SET due_date = DATE_ADD(rent_date, INTERVAL " . RENT_DEFAULT_DAYS . " DAY) WHERE due_date IS NULL");
            $conn->query("UPDATE rentals r SET settled_at = COALESCE(return_date, NOW())
                           WHERE status = 'missing' AND settled_at IS NULL
                             AND EXISTS (SELECT 1 FROM sales s WHERE s.rental_id = r.rental_id AND s.type = 'damage')");
        }
        $r = $cols('reservations');
        if ($r) $add('reservations', $r, ['advance_days' => "INT NOT NULL DEFAULT 0", 'strike_waived' => "TINYINT(1) NOT NULL DEFAULT 0"]);
        $r = $cols('users');
        if ($r) $add('users', $r, ['banned_at' => "DATETIME DEFAULT NULL", 'ban_reason' => "VARCHAR(255) DEFAULT NULL", 'deleted_at' => "DATETIME DEFAULT NULL"]);

        try {
            $conn->query("UPDATE users SET role = 'admin' WHERE role = 'staff'");
            $ur = $cols('users');
            if ($ur && isset($ur['role']) && strpos($ur['role']['Type'], "'staff'") !== false)
                $conn->query("ALTER TABLE users MODIFY role ENUM('admin','user') NOT NULL DEFAULT 'user'");
        } catch (Throwable $e) {}

        $conn->query("CREATE TABLE IF NOT EXISTS cart_items (
            cart_id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            book_id INT NOT NULL,
            days INT NOT NULL DEFAULT 1,
            added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_cart (user_id, book_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $r = $cols('cart_items');
        if ($r) $add('cart_items', $r, ['days' => "INT NOT NULL DEFAULT 1"]);

        // Cash ledger: one row per cash movement across the counter. Names are
        // snapshotted and the keys are SET NULL, so the trail survives deletes.
        $conn->query("CREATE TABLE IF NOT EXISTS cash_ledger (
            entry_id    INT AUTO_INCREMENT PRIMARY KEY,
            rental_id   INT DEFAULT NULL,
            user_id     INT DEFAULT NULL,
            member_name VARCHAR(100) DEFAULT NULL,
            staff_id    INT DEFAULT NULL,
            staff_name  VARCHAR(100) DEFAULT NULL,
            kind        ENUM('sale_in','advance_in','rental_in','extra_in','refund_out','damage_in','balance_in') NOT NULL,
            amount      DECIMAL(10,2) NOT NULL,
            note        VARCHAR(255) DEFAULT NULL,
            created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_cl_rental (rental_id), KEY idx_cl_staff (staff_id), KEY idx_cl_created (created_at),
            CONSTRAINT fk_cl_rental FOREIGN KEY (rental_id) REFERENCES rentals (rental_id) ON DELETE SET NULL ON UPDATE CASCADE,
            CONSTRAINT fk_cl_user   FOREIGN KEY (user_id)   REFERENCES users (user_id)     ON DELETE SET NULL ON UPDATE CASCADE,
            CONSTRAINT fk_cl_staff  FOREIGN KEY (staff_id)  REFERENCES users (user_id)     ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        ensure_cash_only_schema($conn);
    }
}

// One-time (idempotent) upgrade from the old GCash / delivery / cart design.
// Safe to run on every request: each step checks whether it is still needed,
// so a restored old backup upgrades itself too.
if (!function_exists('ensure_cash_only_schema')) {
    function ensure_cash_only_schema($conn) {
        try {
            $exists = function ($t) use ($conn) { $q = $conn->query("SHOW TABLES LIKE '$t'"); return $q && $q->num_rows > 0; };
            $colsOf = function ($t) use ($conn) { $h = []; $q = $conn->query("SHOW COLUMNS FROM `$t`"); if ($q) while ($r = $q->fetch_assoc()) $h[$r['Field']] = $r; return $h; };

            if ($exists('reservations')) {
                $c = $colsOf('reservations');
                if (isset($c['status']) && (strpos($c['status']['Type'], "'auto_refunded'") !== false || strpos($c['status']['Type'], "'refunded'") !== false)) {
                    $conn->query("UPDATE books b JOIN (SELECT book_id, SUM(quantity) AS q FROM reservations
                                                         WHERE type = 'buy' AND status = 'pending_pickup' GROUP BY book_id) x ON x.book_id = b.book_id
                                     SET b.stock = b.stock + x.q");
                    $conn->query("ALTER TABLE reservations MODIFY `status` ENUM('pending_pickup','picked_up','refunded','auto_refunded','cancelled','expired') NOT NULL DEFAULT 'pending_pickup'");
                    $conn->query("UPDATE reservations SET status='cancelled' WHERE status='refunded' OR (type='buy' AND status='pending_pickup')");
                    $conn->query("UPDATE reservations SET status='expired', strike_waived=1 WHERE status='auto_refunded'");
                    $conn->query("ALTER TABLE reservations MODIFY `status` ENUM('pending_pickup','picked_up','cancelled','expired') NOT NULL DEFAULT 'pending_pickup'");
                    $c = $colsOf('reservations');
                }
                foreach (['gcash_ref', 'amount_paid', 'refunded_at'] as $col) {
                    if (isset($c[$col])) $conn->query("ALTER TABLE reservations DROP COLUMN `$col`");
                }
            }
            if ($exists('delivery_orders')) {
                $conn->query("UPDATE books b JOIN (SELECT book_id, SUM(quantity) AS q FROM delivery_orders
                                                     WHERE status IN ('processing','confirmed','out_for_delivery','refund_requested') GROUP BY book_id) x ON x.book_id = b.book_id
                                 SET b.stock = b.stock + x.q");
                $sc = $colsOf('sales');
                if (isset($sc['delivery_order_id'])) {
                    try { $conn->query("ALTER TABLE sales DROP FOREIGN KEY fk_sales_delivery_order"); } catch (Exception $e) {}
                    $conn->query("ALTER TABLE sales DROP COLUMN delivery_order_id");
                }
                $conn->query("DROP TABLE delivery_orders");
            }
            if ($exists('cash_ledger')) {
                $lc = $colsOf('cash_ledger');
                if (isset($lc['kind']) && strpos($lc['kind']['Type'], "'sale_in'") === false)
                    $conn->query("ALTER TABLE cash_ledger MODIFY `kind` ENUM('sale_in','advance_in','rental_in','extra_in','refund_out','damage_in','balance_in') NOT NULL");
            }
        } catch (Exception $e) { /* never block a page load on a migration hiccup */ }
    }
}

if (!function_exists('advance_total')) {
    function advance_total($rate_per_day, $days) { return round((float)$rate_per_day * (int)$days, 2); }
}

if (!function_exists('rental_days_used')) {
    function rental_days_used($rent_date, $until = null) {
        $until = $until ?? time();
        return max(1, (int)ceil((max($until, strtotime($rent_date)) - strtotime($rent_date)) / 86400));
    }
}

if (!function_exists('advance_settlement')) {
    function advance_settlement($rental, $at = null) {
        $at = $at ?? time();
        $used = rental_days_used($rental['rent_date'], $at);
        $pre  = (int)$rental['prepaid_days'];
        $rate = (float)$rental['rate_per_day'];
        $unused = max(0, $pre - $used);
        $extra  = max(0, $used - $pre);
        return [
            'days_used' => $used, 'prepaid_days' => $pre, 'unused_days' => $unused,
            'refund' => round($unused * $rate, 2),
            'extra_due' => round($extra * $rate, 2),
        ];
    }
}

// Ledger kinds: advance_in (prepaid days, at pickup) | rental_in (normal rental paid on
// return) | extra_in (advance rental returned late) | refund_out (unused days
// handed back) | damage_in (missing/damaged paid on the spot) | balance_in
// (missing balance paid later). Call INSIDE the same transaction as the action
// that moves the cash, so the record and the status change succeed or fail together.
if (!function_exists('cash_record')) {
    function cash_record($conn, $rental_id, $member_id, $staff_id, $kind, $amount, $note = '') {
        $amount = round((float)$amount, 2);
        if ($amount <= 0) return;
        $s = $conn->prepare("INSERT INTO cash_ledger (rental_id, user_id, member_name, staff_id, staff_name, kind, amount, note)
                             VALUES (?, ?, (SELECT username FROM users WHERE user_id = ?), ?, (SELECT username FROM users WHERE user_id = ?), ?, ?, ?)");
        $s->bind_param("iiiiisds", $rental_id, $member_id, $member_id, $staff_id, $staff_id, $kind, $amount, $note);
        $s->execute(); $s->close();
    }
}

// Missing / damaged: the member owes the book's full price MINUS whatever they
// already prepaid. Handles the cash, writes the revenue row, closes the debt.
// Returns the net cash taken (negative = cash handed back). Caller owns the transaction.
if (!function_exists('settle_missing_rental')) {
    function settle_missing_rental($conn, $rental_id, $staff_id) {
        $q = $conn->prepare("SELECT rental_id, book_id, user_id, amount_charged, prepaid_amount FROM rentals
                              WHERE rental_id = ? AND status = 'missing' AND settled_at IS NULL FOR UPDATE");
        $q->bind_param("i", $rental_id); $q->execute();
        $r = $q->get_result()->fetch_assoc(); $q->close();
        if (!$r) return null;
        $price = (float)$r['amount_charged'];
        $net = round($price - (float)$r['prepaid_amount'], 2);
        if ($net > 0)      cash_record($conn, $rental_id, $r['user_id'], $staff_id, 'damage_in', $net, 'Missing/damaged — full price less advance already paid');
        elseif ($net < 0)  cash_record($conn, $rental_id, $r['user_id'], $staff_id, 'refund_out', -$net, 'Advance exceeded the book price — excess handed back');
        $s = $conn->prepare("INSERT INTO sales (book_id, user_id, rental_id, quantity, total_price, type, sale_date) VALUES (?, ?, ?, 1, ?, 'damage', NOW())");
        $s->bind_param("iiid", $r['book_id'], $r['user_id'], $rental_id, $price); $s->execute(); $s->close();
        $u = $conn->prepare("UPDATE rentals SET settled_at = NOW() WHERE rental_id = ?");
        $u->bind_param("i", $rental_id); $u->execute(); $u->close();
        return $net;
    }
}

if (!function_exists('send_overdue_notice')) {
    // Emails the member and stamps notice_sent_at (the 7-day grace period
    // starts here, whether or not the email could be delivered — the notice
    // is also shown inside the member's account).
    function send_overdue_notice($conn, $rental_id, $manual = false) {
        $q = $conn->prepare("SELECT r.rental_id, r.user_id, r.due_date, r.notice_sent_at, bk.title, bk.price, u.username, u.email
                               FROM rentals r JOIN books bk ON bk.book_id=r.book_id JOIN users u ON u.user_id=r.user_id
                              WHERE r.rental_id=? AND r.status='active'");
        $q->bind_param("i", $rental_id); $q->execute();
        $r = $q->get_result()->fetch_assoc(); $q->close();
        if (!$r) return [false, 'Rental not found or already closed.'];
        if (strtotime($r['due_date']) > time()) return [false, 'This rental is not overdue yet.'];

        $deadline = date('F j, Y', time() + RENT_GRACE_DAYS * 86400);
        $subject = 'Overdue book notice from Local-On Bookstore: please return "' . $r['title'] . '"';
        $paras = [
            'Hello ' . $r['username'] . ',',
            'Your rental of "' . $r['title'] . '" was due on ' . date('F j, Y', strtotime($r['due_date'])) . ' and has not been returned.',
            'Please return it to the store within one week (by ' . $deadline . '). If it is not returned by then, it will be marked missing, you will owe the full price of the book (PHP ' . number_format($r['price'], 2) . ', payable in cash at the store), and your account will be banned.',
            'If you have already returned it or need help, please visit the store.',
        ];
        $html = mail_wrap('Overdue book notice', implode('', array_map(function ($t) { return '<p style="margin:0 0 12px">' . htmlspecialchars($t) . '</p>'; }, $paras)));
        $text = mail_text('Overdue book notice', $paras);
        [$ok, $msg] = send_mail($r['email'] ?? '', $subject, $html, $text, $conn);
        $result = substr(($ok ? 'Emailed' : 'Not emailed: ' . $msg), 0, 160);
        $u = $conn->prepare("UPDATE rentals SET notice_sent_at = NOW(), notice_result = ? WHERE rental_id = ?");
        $u->bind_param("si", $result, $rental_id); $u->execute(); $u->close();
        return [$ok, $ok ? 'Overdue notice emailed to ' . $r['username'] . '. The 7-day countdown has started.'
                         : 'Notice recorded in the member\'s account and the 7-day countdown has started — but the email was not sent: ' . $msg];
    }
}

if (!function_exists('run_rental_maintenance')) {
    function run_rental_maintenance($conn) {
        ensure_rental_schema($conn);
        $q = $conn->query("SELECT rental_id FROM rentals WHERE status='active' AND notice_sent_at IS NULL AND due_date IS NOT NULL AND due_date < NOW()");
        if ($q) { while ($r = $q->fetch_assoc()) send_overdue_notice($conn, (int)$r['rental_id']); }
        // 2) notified a week ago and still out -> missing + permanent ban
        $g = (int)RENT_GRACE_DAYS;
        $q = $conn->query("SELECT r.rental_id, r.book_id, r.user_id, bk.title, bk.price, u.username
                             FROM rentals r JOIN books bk ON bk.book_id=r.book_id JOIN users u ON u.user_id=r.user_id
                            WHERE r.status='active' AND r.notice_sent_at IS NOT NULL
                              AND r.notice_sent_at < (NOW() - INTERVAL $g DAY)");
        if (!$q) return;
        while ($r = $q->fetch_assoc()) {
            $conn->begin_transaction();
            try {
                $amt = (float)$r['price'];
                $s = $conn->prepare("UPDATE rentals SET status='missing', return_date=NOW(), amount_charged=? WHERE rental_id=? AND status='active'");
                $s->bind_param("di", $amt, $r['rental_id']); $s->execute(); $changed = $s->affected_rows; $s->close();
                if ($changed) {
                    // No sales/ledger row yet: no cash has changed hands. The balance is
                    // collected at the counter later (settle_missing_rental()).
                    $reason = "Book \"{$r['title']}\" was not returned within one week of the overdue notice. Full price ₱" . number_format($amt, 2) . " is owed in cash at the store.";
                    $s = $conn->prepare("UPDATE users SET banned_at = NOW(), ban_reason = ? WHERE user_id = ? AND banned_at IS NULL");
                    $s->bind_param("si", $reason, $r['user_id']); $s->execute(); $s->close();
                    $h = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'UPDATE', 'Rentals', ?, ?)");
                    $det = "AUTO: '{$r['title']}' marked MISSING (1 week after overdue notice) — {$r['username']} banned, ₱" . number_format($amt, 2) . " owed (unpaid)";
                    $h->bind_param("iis", $r['user_id'], $r['rental_id'], $det); $h->execute(); $h->close();
                }
                $conn->commit();
            } catch (Exception $e) { $conn->rollback(); }
        }
    }
}

// Things that must be settled BEFORE an account may be deleted. Deleting a member
// cascades their rentals away, so an unpaid balance or a book still out would
// otherwise just disappear (the copy is never restocked, the debt is forgotten).
// Returns a list of human-readable blockers; empty = safe to delete.
if (!function_exists('user_delete_blockers')) {
    function user_delete_blockers($conn, $user_id) {
        $uid = (int)$user_id; $n = [];
        $one = function ($sql) use ($conn) { $q = $conn->query($sql); return $q ? (int)$q->fetch_row()[0] : 0; };
        if ($c = $one("SELECT COUNT(*) FROM rentals WHERE user_id=$uid AND status='active'"))
            $n[] = "$c book" . ($c==1?'':'s') . " currently rented";
        if ($c = $one("SELECT COUNT(*) FROM reservations WHERE user_id=$uid AND status='pending_pickup'"))
            $n[] = "$c reservation" . ($c==1?'':'s') . " awaiting pickup";
        if ($c = $one("SELECT COUNT(*) FROM rentals WHERE user_id=$uid AND status='missing' AND settled_at IS NULL"))
            $n[] = "$c unpaid missing-book balance" . ($c==1?'':'s') . " (pay at the store first)";
        return $n;
    }
}

if (!function_exists('cart_book_ids')) {
    function cart_book_ids($conn, $user_id) {
        $ids = []; $uid = (int)$user_id;
        $q = $conn->query("SELECT book_id FROM cart_items WHERE user_id=$uid ORDER BY added_at");
        if ($q) while ($r = $q->fetch_row()) $ids[] = (int)$r[0];
        return $ids;
    }
}

// Soft delete: the account is deleted without losing its records.
// The user row is kept but turned into an inert "deleted account": it can't log in,
// its name/e-mail/personal data are scrubbed, and the username/e-mail become free
// to register again. Every rental, sale, reservation and history row stays attached
// to it until an admin purges it for good (purge_deleted_user()).
if (!function_exists('count_active_admins')) {
    function count_active_admins($conn, $exclude_uid = 0) {
        $ex = (int)$exclude_uid;
        $q = $conn->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND deleted_at IS NULL AND user_id <> $ex");
        return $q ? (int)$q->fetch_row()[0] : 0;
    }
}
if (!function_exists('soft_delete_user')) {
    function soft_delete_user($conn, $user_id) {
        $uid = (int)$user_id;
        $q = $conn->query("SELECT username, role FROM users WHERE user_id = $uid AND deleted_at IS NULL");
        $row = $q ? $q->fetch_assoc() : null;
        if (!$row) return false;
        // Never remove the last admin that can still sign in (last line of defence for every caller).
        if ($row['role'] === 'admin' && count_active_admins($conn, $uid) < 1) return false;
        $old = $row['username'];
        $new = substr('deleted_' . $uid . '_' . $old, 0, 50);
        $junk = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
        $conn->begin_transaction();
        try {
            $s = $conn->prepare("UPDATE users SET username = ?, email = NULL, password = ?, surname = NULL, middle_name = NULL, last_name = NULL,
                                        birthday = NULL, profile_picture = NULL, deleted_at = NOW() WHERE user_id = ?");
            $s->bind_param("ssi", $new, $junk, $uid); $s->execute(); $s->close();
            $conn->query("DELETE FROM cart_items WHERE user_id = $uid");
            $conn->commit();
            return true;
        } catch (Throwable $e) { $conn->rollback(); return false; }
    }
}
if (!function_exists('purge_deleted_user')) {
    function purge_deleted_user($conn, $user_id) {
        $uid = (int)$user_id;
        $s = $conn->prepare("DELETE FROM users WHERE user_id = ? AND deleted_at IS NOT NULL");
        $s->bind_param("i", $uid); $s->execute(); $n = $s->affected_rows; $s->close();
        return $n > 0;
    }
}
