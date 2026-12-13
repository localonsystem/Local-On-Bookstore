<?php
// Rules for cash-only renting. Nothing is paid online; an unclaimed reservation simply expires.

// How long a reservation holds a copy. Kept short so one member can't block a title.
if (!defined('PICKUP_WINDOW_DAYS')) {
    define('PICKUP_WINDOW_DAYS', 3);
}
// Most books one member may hold: active rentals plus reservations awaiting pickup.
if (!defined('RENT_MAX_BOOKS')) {
    define('RENT_MAX_BOOKS', 10);
}
// No-show strikes: an unclaimed reservation that expires is a strike, counted for NOSHOW_WINDOW_DAYS.
// At NOSHOW_LIMIT the member can't reserve for NOSHOW_BLOCK_DAYS (counter rentals still work). Admins can forgive strikes.
if (!defined('NOSHOW_WINDOW_DAYS')) define('NOSHOW_WINDOW_DAYS', 60);
if (!defined('NOSHOW_WARN'))        define('NOSHOW_WARN', 2);
if (!defined('NOSHOW_LIMIT'))       define('NOSHOW_LIMIT', 3);
if (!defined('NOSHOW_BLOCK_DAYS'))  define('NOSHOW_BLOCK_DAYS', 14);

if (!function_exists('daily_rate_for')) {
    // Daily rental rate: 2% of the book's price, ₱5 minimum.
    function daily_rate_for($price) {
        return max(5.0, round($price * 0.02));
    }
}

if (!function_exists('pickup_deadline_from_now')) {
    function pickup_deadline_from_now() {
        return (new DateTime())->modify('+' . PICKUP_WINDOW_DAYS . ' days')->format('Y-m-d H:i:s');
    }
}

if (!function_exists('pickup_days_left')) {
    function pickup_days_left($deadline) {
        $now = new DateTime();
        $dl  = new DateTime($deadline);
        $diff = $now->diff($dl);
        $days = (int)$diff->format('%a');
        return $dl < $now ? -$days : $days;
    }
}

if (!function_exists('pickup_warning_level')) {
    function pickup_warning_level($deadline) {
        $days = pickup_days_left($deadline);
        if ($days < 0) return 'none';
        return $days <= 1 ? 'urgent' : 'none';
    }
}

if (!function_exists('expire_overdue_reservations')) {
    // Lazy expiry (no cron): pending_pickup reservations past their deadline are expired and the copy goes back into stock.
    function expire_overdue_reservations($conn) {
        try {
            $res = $conn->query("SELECT reservation_id, book_id, quantity FROM reservations
                                  WHERE status = 'pending_pickup' AND pickup_deadline < NOW()");
            if (!$res) return;
            while ($row = $res->fetch_assoc()) {
                $conn->begin_transaction();
                try {
                    $s1 = $conn->prepare("UPDATE reservations SET status='expired' WHERE reservation_id=? AND status='pending_pickup'");
                    $s1->bind_param("i", $row['reservation_id']);
                    $s1->execute();
                    $changed = $s1->affected_rows;
                    $s1->close();
                    if ($changed) {
                        $s2 = $conn->prepare("UPDATE books SET stock = stock + ? WHERE book_id = ?");
                        $s2->bind_param("ii", $row['quantity'], $row['book_id']);
                        $s2->execute();
                        $s2->close();
                    }
                    $conn->commit();
                } catch (Exception $e) {
                    $conn->rollback();
                }
            }
        } catch (Exception $e) { }
    }
}

if (!function_exists('money')) {
    function money($amount) {
        return '₱' . number_format((float)$amount, 2);
    }
}

if (!function_exists('member_open_count')) {
    function member_open_count($conn, $user_id) {
        $uid = (int)$user_id;
        $q = $conn->query("SELECT (SELECT COUNT(*) FROM rentals WHERE user_id = $uid AND status = 'active')
                                + (SELECT COUNT(*) FROM reservations WHERE user_id = $uid AND status = 'pending_pickup')");
        return $q ? (int)$q->fetch_row()[0] : 0;
    }
}

if (!function_exists('noshow_info')) {
    function noshow_info($conn, $user_id) {
        $uid = (int)$user_id; $w = (int)NOSHOW_WINDOW_DAYS;
        $out = ['strikes' => 0, 'blocked' => false, 'blocked_until' => null, 'warn' => false];
        try {
            $q = $conn->query("SELECT COUNT(*), MAX(pickup_deadline) FROM reservations
                                WHERE user_id = $uid AND status = 'expired' AND strike_waived = 0
                                  AND pickup_deadline >= DATE_SUB(NOW(), INTERVAL $w DAY)");
            $r = $q ? $q->fetch_row() : null;
        } catch (Exception $e) { return $out; }
        if (!$r) return $out;
        $out['strikes'] = (int)$r[0];
        $out['warn'] = $out['strikes'] >= NOSHOW_WARN;
        if ($out['strikes'] >= NOSHOW_LIMIT && $r[1]) {
            $until = (new DateTime($r[1]))->modify('+' . NOSHOW_BLOCK_DAYS . ' days');
            if ($until > new DateTime()) { $out['blocked'] = true; $out['blocked_until'] = $until->format('Y-m-d H:i:s'); }
        }
        return $out;
    }
}

if (!function_exists('noshow_block_message')) {
    function noshow_block_message($info) {
        return 'Reservations are paused for you until ' . date('M j, Y', strtotime($info['blocked_until']))
             . ' because ' . (int)$info['strikes'] . ' reservations expired unclaimed. You can still rent at the counter.';
    }
}

if (!function_exists('user_rented_book_ids')) {
    // One rental per book per member, ever. Cancelled or expired reservations don't count.
    function user_rented_book_ids($conn, $user_id) {
        $ids = [];
        $uid = (int)$user_id;
        $q = $conn->query("SELECT book_id FROM rentals WHERE user_id = $uid
                           UNION
                           SELECT book_id FROM reservations
                            WHERE user_id = $uid AND type = 'rent' AND status IN ('pending_pickup','picked_up')");
        if ($q) { while ($r = $q->fetch_row()) $ids[] = (int)$r[0]; }
        return $ids;
    }
}
