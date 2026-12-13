<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once "audit_helper.php";
require_once "commerce_helper.php";
require_once __DIR__ . "/rental_helper.php";
require_once __DIR__ . "/validation_helper.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit();
}

$username = $_SESSION["username"];
$role = $_SESSION["role"];
$user_id = $_SESSION["user_id"];

audit_log($conn, $user_id, $username, 'MANAGE_RENTING_VIEW', 'Viewed Manage Renting page');

expire_overdue_reservations($conn);
run_rental_maintenance($conn);

$success_message = $error_message = "";
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (isset($_POST["rent_book"]) && $role === 'admin') {
        $book_id = (int)$_POST["book_id"];
        $renter_id = (int)$_POST["renter_id"];
        $adv_days = max(0, min(RENT_ADVANCE_MAX_DAYS, (int)($_POST["advance_days"] ?? 0)));
        $term_days = $adv_days > 0 ? $adv_days : RENT_DEFAULT_DAYS;

        $stmt = $conn->prepare("SELECT title, price, stock FROM books WHERE book_id = ?");
        $stmt->bind_param("i", $book_id);
        $stmt->execute();
        $book = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $chk = $conn->prepare("SELECT banned_at FROM users WHERE user_id = ? AND role = 'user'");
        $chk->bind_param("i", $renter_id); $chk->execute(); $renter = $chk->get_result()->fetch_assoc(); $chk->close();
        if (!$renter) {
            $error_message = "Please pick a valid member.";
        } elseif (!empty($renter['banned_at'])) {
            $error_message = "This member is banned and cannot rent.";
        } elseif (member_open_count($conn, $renter_id) >= RENT_MAX_BOOKS) {
            $error_message = "This member already holds the maximum of " . RENT_MAX_BOOKS . " books (rented + reserved).";
        } elseif ($book && $book['stock'] > 0) {
            $stmt = $conn->prepare("SELECT COUNT(*) as count FROM rentals WHERE book_id = ? AND user_id = ? AND status = 'active'");
            $stmt->bind_param("ii", $book_id, $renter_id);
            $stmt->execute();
            $result = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (in_array($book_id, user_rented_book_ids($conn, $renter_id), true)) {
                $error_message = "This member has already rented this book — each member can rent a title only once.";
            } elseif ($result['count'] == 0) {
                $conn->begin_transaction();
                try {
                    $rate = daily_rate_for($book['price']);
                    $prepaid = $adv_days > 0 ? advance_total($rate, $adv_days) : 0.00;
                    $stmt = $conn->prepare("INSERT INTO rentals (book_id, user_id, rate_per_day, rent_date, due_date, prepaid_days, prepaid_amount, status) VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY), ?, ?, 'active')");
                    $stmt->bind_param("iidiid", $book_id, $renter_id, $rate, $term_days, $adv_days, $prepaid);
                    $stmt->execute();
                    $rental_id = $stmt->insert_id;
                    $stmt->close();

                    // guarded decrement: two clerks renting the last copy can't both win
                    $stmt = $conn->prepare("UPDATE books SET stock = stock - 1 WHERE book_id = ? AND stock >= 1");
                    $stmt->bind_param("i", $book_id);
                    $stmt->execute();
                    if ($stmt->affected_rows < 1) { $stmt->close(); throw new Exception("Last copy was just taken."); }
                    $stmt->close();
                    if ($adv_days > 0) cash_record($conn, $rental_id, $renter_id, $user_id, 'advance_in', $prepaid, "Advance rental, $adv_days day(s), paid in cash at the counter");

                    $details = "Rented '{$book['title']}' to user ID: $renter_id at ₱" . number_format($rate, 2) . "/day" . ($adv_days > 0 ? " — advance $adv_days day(s), ₱" . number_format($prepaid, 2) . " cash collected" : "");
                    $stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'RENT', 'Rentals', ?, ?)");
                    $stmt->bind_param("iis", $user_id, $rental_id, $details);
                    $stmt->execute();
                    $stmt->close();

                    $conn->commit();
                    $success_message = $adv_days > 0
                        ? "Advance rental started for {$adv_days} day" . ($adv_days==1?'':'s') . " — collect ₱" . number_format($prepaid, 2) . " CASH from the member now (recorded in the cash ledger)."
                        : "Book rented successfully at ₱" . number_format($rate, 2) . "/day — due back in " . RENT_DEFAULT_DAYS . " days.";
                    audit_log($conn, $user_id, $username, 'BOOK_RENTED', $details);
                } catch (Exception $e) {
                    $conn->rollback();
                    $error_message = "Error processing rental: " . $e->getMessage();
                }
            } else {
                $error_message = "This member already has this book rented.";
            }
        } else {
            $error_message = "Book is not available to rent.";
        }
    }

    // Return a book in good condition (admin). Handles normal rentals
    // (billed per day used) and advance rentals (paid up front: the clerk
    // hands back the unused days, or collects the extra days if it was late).
    elseif (isset($_POST["return_good"]) && $role === 'admin') {
        $rental_id = (int)$_POST["rental_id"];

        $stmt = $conn->prepare("SELECT r.rental_id, r.book_id, r.user_id, r.rate_per_day, r.rent_date, r.prepaid_days, r.prepaid_amount, bk.title
                                 FROM rentals r JOIN books bk ON r.book_id = bk.book_id WHERE r.rental_id = ? AND r.status = 'active'");
        $stmt->bind_param("i", $rental_id);
        $stmt->execute();
        $rental = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($rental) {
            $conn->begin_transaction();
            try {
                $days = rental_days_used($rental['rent_date']);
                $amount = round($days * $rental['rate_per_day'], 2);
                $refund = null; $extra = 0.0;
                if ((int)$rental['prepaid_days'] > 0) {
                    $st = advance_settlement($rental);
                    $refund = $st['refund']; $extra = $st['extra_due'];
                }

                $stmt = $conn->prepare("UPDATE rentals SET return_date = NOW(), status = 'returned', amount_charged = ?, refund_due = ?, settled_at = NOW() WHERE rental_id = ? AND status = 'active'");
                $stmt->bind_param("ddi", $amount, $refund, $rental_id);
                $stmt->execute();
                if ($stmt->affected_rows < 1) { $stmt->close(); throw new Exception("Rental was already closed."); }
                $stmt->close();

                $stmt = $conn->prepare("UPDATE books SET stock = stock + 1 WHERE book_id = ?");
                $stmt->bind_param("i", $rental['book_id']);
                $stmt->execute();
                $stmt->close();

                // cash movement: normal rental pays the whole bill now; advance rental
                // pays only the extra late days, or gets the unused days handed back
                if ($refund === null)       cash_record($conn, $rental_id, $rental['user_id'], $user_id, 'rental_in', $amount, "Rental, $days day(s), paid in cash on return");
                elseif ($refund > 0)        cash_record($conn, $rental_id, $rental['user_id'], $user_id, 'refund_out', $refund, 'Early return — unused advance days handed back');
                elseif ($extra > 0)         cash_record($conn, $rental_id, $rental['user_id'], $user_id, 'extra_in', $extra, 'Returned late — extra days paid in cash');

                $stmt = $conn->prepare("INSERT INTO sales (book_id, user_id, rental_id, quantity, total_price, type, sale_date) VALUES (?, ?, ?, 1, ?, 'rental', CURRENT_TIMESTAMP)");
                $stmt->bind_param("iiid", $rental['book_id'], $rental['user_id'], $rental_id, $amount);
                $stmt->execute();
                $stmt->close();

                $details = "Returned '{$rental['title']}' ({$days} day" . ($days == 1 ? '' : 's') . ") for user ID: {$rental['user_id']} — rental cost ₱" . number_format($amount, 2)
                         . ($refund !== null ? " (advance ₱" . number_format($rental['prepaid_amount'], 2) . ", refund ₱" . number_format($refund, 2) . ", extra due ₱" . number_format($extra, 2) . ")" : "");
                $stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'UPDATE', 'Rentals', ?, ?)");
                $stmt->bind_param("iis", $user_id, $rental_id, $details);
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                if ($refund !== null) {
                    if ($refund > 0)      $success_message = "Early return — GIVE THE MEMBER ₱" . number_format($refund, 2) . " back (" . $st['unused_days'] . " unused day" . ($st['unused_days']==1?'':'s') . ").";
                    elseif ($extra > 0)   $success_message = "Returned late — COLLECT ₱" . number_format($extra, 2) . " more from the member (" . ($st['days_used'] - $st['prepaid_days']) . " extra day" . (($st['days_used'] - $st['prepaid_days'])==1?'':'s') . ").";
                    else                  $success_message = "Returned on time — the advance payment covers everything. Nothing to give back or collect.";
                } else {
                    $success_message = "Book returned — COLLECT ₱" . number_format($amount, 2) . " CASH from the member for {$days} day" . ($days == 1 ? '' : 's') . ".";
                }
                audit_log($conn, $user_id, $username, 'RENTAL_RETURNED', $details);
            } catch (Exception $e) {
                $conn->rollback();
                $error_message = "Error processing return: " . $e->getMessage();
            }
        } else {
            $error_message = "Rental record not found or already closed.";
        }
    }

    elseif (isset($_POST["send_notice"]) && $role === 'admin') {
        [$ok, $msg] = send_overdue_notice($conn, (int)$_POST["rental_id"], true);
        if ($ok) { $success_message = $msg; } else { $error_message = $msg; }
        audit_log($conn, $user_id, $username, 'OVERDUE_NOTICE', "Manual overdue notice for rental #" . (int)$_POST["rental_id"] . ": $msg");
    }

    // Missing OR damaged — one button, one outcome: the member pays the full
    // price and the copy is not restocked. (Manual, so no ban: only the automatic
    // one-week-after-notice rule bans.)
    elseif (isset($_POST["return_damaged"]) && $role === 'admin') {
        $rental_id = (int)$_POST["rental_id"];

        $stmt = $conn->prepare("SELECT r.rental_id, r.book_id, r.user_id, bk.title, bk.price
                                 FROM rentals r JOIN books bk ON r.book_id = bk.book_id WHERE r.rental_id = ? AND r.status = 'active'");
        $stmt->bind_param("i", $rental_id);
        $stmt->execute();
        $rental = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($rental) {
            $conn->begin_transaction();
            try {
                $amount = (float)$rental['price'];

                $stmt = $conn->prepare("UPDATE rentals SET return_date = CURRENT_TIMESTAMP, status = 'missing', amount_charged = ? WHERE rental_id = ? AND status = 'active'");
                $stmt->bind_param("di", $amount, $rental_id);
                $stmt->execute();
                if ($stmt->affected_rows < 1) { $stmt->close(); throw new Exception("Rental was already closed."); }
                $stmt->close();
                // Stock is NOT restored — the copy is lost/damaged and the member pays
                // for it. Cash is taken NOW (full price less any advance already paid).
                $net = settle_missing_rental($conn, $rental_id, $user_id);

                $details = "'{$rental['title']}' marked missing/damaged for user ID: {$rental['user_id']} — full price ₱" . number_format($amount, 2) . " settled in cash";
                $stmt = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'UPDATE', 'Rentals', ?, ?)");
                $stmt->bind_param("iis", $user_id, $rental_id, $details);
                $stmt->execute();
                $stmt->close();

                $conn->commit();
                $success_message = $net >= 0
                    ? "Marked missing / damaged — COLLECT ₱" . number_format($net, 2) . " CASH (full price ₱" . number_format($amount, 2) . " less any advance already paid)."
                    : "Marked missing / damaged — advance exceeded the price: GIVE BACK ₱" . number_format(-$net, 2) . ".";
                audit_log($conn, $user_id, $username, 'RENTAL_RETURNED_DAMAGED', $details);
            } catch (Exception $e) {
                $conn->rollback();
                $error_message = "Error processing damaged return: " . $e->getMessage();
            }
        } else {
            $error_message = "Rental record not found.";
        }
    }

    elseif (isset($_POST["collect_balance"]) && $role === 'admin') {
        $rental_id = (int)$_POST["rental_id"];
        $conn->begin_transaction();
        try {
            $net = settle_missing_rental($conn, $rental_id, $user_id);
            if ($net === null) { $conn->rollback(); $error_message = "Nothing to collect on this rental."; }
            else {
                $conn->commit();
                $success_message = $net >= 0 ? "Balance recorded — COLLECT ₱" . number_format($net, 2) . " CASH from the member." : "Advance exceeded the price: GIVE BACK ₱" . number_format(-$net, 2) . ".";
                audit_log($conn, $user_id, $username, 'MISSING_BALANCE_COLLECTED', "Rental #$rental_id settled, net cash ₱" . number_format($net, 2));
            }
        } catch (Exception $e) { $conn->rollback(); $error_message = "Error recording payment: " . $e->getMessage(); }
    }

    // Remove a rental record. Records that carry cash, or an unpaid balance,
    // can NOT be removed — otherwise money could vanish from the books.
    elseif (isset($_POST["delete_rental"]) && $role === 'admin') {
        $rental_id = (int)$_POST["rental_id"];
        $stmt = $conn->prepare("SELECT rental_id, book_id, status, settled_at FROM rentals WHERE rental_id = ?");
        $stmt->bind_param("i", $rental_id);
        $stmt->execute();
        $rec = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $cq = $conn->query("SELECT COUNT(*) FROM cash_ledger WHERE rental_id = " . (int)$rental_id);
        $has_cash = $cq && (int)$cq->fetch_row()[0] > 0;
        if (!$rec) { $error_message = "Record not found."; }
        elseif ($has_cash) { $error_message = "This rental has cash recorded against it and can't be removed. Finish it with Return / Missing instead."; }
        elseif ($rec['status'] === 'missing' && empty($rec['settled_at'])) { $error_message = "This rental has an unpaid balance and can't be removed."; }
        else {
            $conn->begin_transaction();
            try {
                if ($rec['status'] === 'active') {
                    $s2 = $conn->prepare("UPDATE books SET stock = stock + 1 WHERE book_id = ?");
                    $s2->bind_param("i", $rec['book_id']); $s2->execute(); $s2->close();
                }
                $s3 = $conn->prepare("DELETE FROM rentals WHERE rental_id = ?");
                $s3->bind_param("i", $rental_id); $s3->execute(); $s3->close();
                $conn->commit();
                $success_message = "Rental record removed.";
                audit_log($conn, $user_id, $username, 'RENTAL_REMOVED', "Removed rental #$rental_id (status {$rec['status']})");
            } catch (Exception $e) {
                $conn->rollback();
                $error_message = "Error removing record: " . $e->getMessage();
            }
        }
    }

    // Confirming pickup starts the rental clock: rent_date is now, not the payment date.
    elseif (isset($_POST["confirm_pickup"]) && $role === 'admin') {
        $reservation_id = (int)$_POST["reservation_id"];
        $stmt = $conn->prepare("SELECT r.*, bk.title FROM reservations r JOIN books bk ON r.book_id = bk.book_id
                                 WHERE r.reservation_id = ? AND r.type = 'rent' AND r.status = 'pending_pickup'");
        $stmt->bind_param("i", $reservation_id);
        $stmt->execute();
        $resv = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($resv) {
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("UPDATE reservations SET status='picked_up', picked_up_at=NOW() WHERE reservation_id=? AND status='pending_pickup'");
                $stmt->bind_param("i", $reservation_id);
                $stmt->execute();
                if ($stmt->affected_rows < 1) { $stmt->close(); throw new Exception("Reservation was already handled."); }
                $stmt->close();

                $adv = (int)($resv['advance_days'] ?? 0);
                $term = $adv > 0 ? $adv : RENT_DEFAULT_DAYS;
                $prepaid = $adv > 0 ? advance_total($resv['rate_per_day'], $adv) : 0.00;
                $stmt = $conn->prepare("INSERT INTO rentals (book_id, user_id, rate_per_day, rent_date, due_date, prepaid_days, prepaid_amount, status) VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? DAY), ?, ?, 'active')");
                $stmt->bind_param("iidiid", $resv['book_id'], $resv['user_id'], $resv['rate_per_day'], $term, $adv, $prepaid);
                $stmt->execute();
                $new_rental_id = $stmt->insert_id;
                $stmt->close();
                if ($adv > 0) cash_record($conn, $new_rental_id, $resv['user_id'], $user_id, 'advance_in', $prepaid, "Advance rental, $adv day(s), paid in cash at pickup (reservation #$reservation_id)");
                $h = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'RENT', 'Rentals', ?, ?)");
                $hd = "Pickup confirmed for '{$resv['title']}' (reservation #$reservation_id)" . ($adv > 0 ? " — ₱" . number_format($prepaid, 2) . " cash collected" : "");
                $h->bind_param("iis", $user_id, $new_rental_id, $hd); $h->execute(); $h->close();

                $conn->commit();
                $success_message = $adv > 0
                    ? "Pickup confirmed — advance rental of {$adv} day" . ($adv==1?'':'s') . " for \"{$resv['title']}\" started. COLLECT ₱" . number_format($prepaid, 2) . " CASH from the member (recorded in the cash ledger)."
                    : "Pickup confirmed — rental for \"{$resv['title']}\" is now active, due back in " . RENT_DEFAULT_DAYS . " days.";
                audit_log($conn, $user_id, $username, 'PICKUP_CONFIRMED', "Confirmed pickup of '{$resv['title']}' (reservation #$reservation_id) for user ID {$resv['user_id']}");
            } catch (Exception $e) {
                $conn->rollback();
                $error_message = "Error confirming pickup: " . $e->getMessage();
            }
        } else {
            $error_message = "Reservation not found or already handled.";
        }
    }

    elseif (isset($_POST["cancel_reservation"]) && $role === 'user') {
        $reservation_id = (int)$_POST["reservation_id"];
        $stmt = $conn->prepare("SELECT * FROM reservations WHERE reservation_id = ? AND user_id = ? AND type = 'rent' AND status = 'pending_pickup'");
        $stmt->bind_param("ii", $reservation_id, $user_id);
        $stmt->execute();
        $resv = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($resv) {
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("UPDATE reservations SET status='cancelled' WHERE reservation_id=? AND status='pending_pickup'");
                $stmt->bind_param("i", $reservation_id);
                $stmt->execute();
                $ch = $stmt->affected_rows;
                $stmt->close();
                if ($ch) {
                    $stmt = $conn->prepare("UPDATE books SET stock = stock + ? WHERE book_id = ?");
                    $stmt->bind_param("ii", $resv['quantity'], $resv['book_id']);
                    $stmt->execute();
                    $stmt->close();
                }
                $conn->commit();
                $success_message = "Reservation cancelled.";
                audit_log($conn, $user_id, $username, 'RESERVATION_CANCELLED', "Cancelled reservation #$reservation_id");
            } catch (Exception $e) {
                $conn->rollback();
                $error_message = "Error cancelling reservation: " . $e->getMessage();
            }
        } else {
            $error_message = "Reservation not found.";
        }
    }
}

$status_filter = isset($_GET["status"]) ? $_GET["status"] : "";
$user_filter   = isset($_GET["user_id"])  ? (int)$_GET["user_id"]  : "";
$mood_filter   = isset($_GET["mood_id"])  ? (int)$_GET["mood_id"]  : "";
$search_filter = isset($_GET["search"])   ? trim($_GET["search"])   : "";

$rentals_query = "
    SELECT r.rental_id, r.book_id, bk.title, bk.author, bk.price, r.user_id, u.username,
           r.rate_per_day, r.rent_date, r.return_date, r.status, r.amount_charged,
           r.due_date, r.prepaid_days, r.prepaid_amount, r.notice_sent_at, r.notice_result, r.refund_due, r.settled_at,
           DATEDIFF(CURRENT_DATE, r.rent_date) as days_active
    FROM rentals r
    JOIN books bk ON r.book_id = bk.book_id
    JOIN users u ON r.user_id = u.user_id
    WHERE 1=1";

$params = [];
$types = "";

if ($status_filter === 'overdue') {
    $rentals_query .= " AND r.status = 'active' AND r.due_date < NOW()";
} elseif ($status_filter === 'unpaid') {
    $rentals_query .= " AND r.status = 'missing' AND r.settled_at IS NULL";
} elseif ($status_filter) {
    $rentals_query .= " AND r.status = ?";
    $params[] = $status_filter;
    $types .= "s";
}

if ($user_filter) {
    $rentals_query .= " AND r.user_id = ?";
    $params[] = $user_filter;
    $types .= "i";
}

if ($mood_filter) {
    $rentals_query .= " AND EXISTS (SELECT 1 FROM book_moods bm WHERE bm.book_id = r.book_id AND bm.mood_id = ?)";
    $params[] = $mood_filter;
    $types .= "i";
}

if ($search_filter) {
    $rentals_query .= " AND (bk.title LIKE ? OR bk.author LIKE ? OR u.username LIKE ?)";
    $search_like = "%$search_filter%";
    $params[] = $search_like;
    $params[] = $search_like;
    $params[] = $search_like;
    $types .= "sss";
}

if ($role === 'user') {
    $rentals_query .= " AND r.user_id = ?";
    $params[] = $user_id;
    $types .= "i";
}

$rentals_query .= " ORDER BY r.rent_date DESC";

$stmt = $conn->prepare($rentals_query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$rentals_result = $stmt->get_result();

$available_books_query = "SELECT book_id, title, author, price, stock FROM books WHERE stock > 0 ORDER BY title";
$moods_query_rent = "SELECT mood_id, mood_name FROM moods ORDER BY mood_name";
$moods_result_rent = $conn->query($moods_query_rent);
$available_books_result = $conn->query($available_books_query);

$users_query = "SELECT user_id, username FROM users WHERE role = 'user' AND deleted_at IS NULL ORDER BY username";
$users_result = $conn->query($users_query);

$popular_books_query = "
    SELECT b.title, COUNT(r.rental_id) as rent_count
    FROM rentals r
    JOIN books b ON r.book_id = b.book_id
    GROUP BY b.book_id, b.title
    ORDER BY rent_count DESC
    LIMIT 5";
$popular_books_result = $conn->query($popular_books_query);

$pending_resv_query = "
    SELECT res.reservation_id, res.book_id, bk.title, bk.author, res.user_id, u.username,
           res.rate_per_day, res.created_at, res.pickup_deadline, res.advance_days
    FROM reservations res
    JOIN books bk ON res.book_id = bk.book_id
    JOIN users u ON res.user_id = u.user_id
    WHERE res.type = 'rent' AND res.status = 'pending_pickup'";
if ($role === 'user') { $pending_resv_query .= " AND res.user_id = " . (int)$user_id; }
$pending_resv_query .= " ORDER BY res.pickup_deadline ASC";
$pending_reservations = $conn->query($pending_resv_query);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Renting</title>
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
        .form-container, .rental-table, .popular-books {
            background: #f7f1e3;
            padding: 25px;
            border-radius: 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 25px;
        }
        .form-container h3, .rental-table h3, .popular-books h3 {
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
        .btn-success {
            background: #4d7a4a;
            color: white;
            padding: 6px 12px;
            font-size: var(--fs-xs,0.75rem);
        }
        .btn-success:hover {
            background: #3d6339;
        }
        .btn-warning {
            background: #b6883f;
            color: white;
            padding: 6px 12px;
            font-size: var(--fs-xs,0.75rem);
        }
        .btn-warning:hover {
            background: #a8702a;
        }
        .btn-secondary {
            background: #9c3b2e;
            color: white;
        }
        .btn-secondary:hover {
            background: #7a2c22;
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
        .status-badge {
            padding: 4px 8px;
            border-radius: 0;
            font-size: var(--fs-xs,0.75rem);
            font-weight: bold;
        }
        .status-active { background: #efe0b8; color: #7a5a1c; }
        .status-returned { background: #e0e8d2; color: #3d5f39; }
        .status-missing { background: #efd5cf; color: #7a2c22; }
        .status-returned_damaged { background: #efd5cf; color: #7a2c22; }
        .status-overdue { background: #efd5cf; color: #7a2c22; }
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
        .popular-books.pb-split { display: grid; grid-template-columns: minmax(0,1fr) minmax(0,1fr); gap: 0 30px; align-items: start; }
        .popular-books.pb-split > h3 { grid-column: 1 / -1; }
        .popular-books.pb-split > .pb-guide { margin-top: 0 !important; }
        @media (max-width: 900px) { .popular-books.pb-split { grid-template-columns: 1fr; } }
        .rental-table td .btn, .rental-table td button { white-space: nowrap; }
        .act-grid { display: grid; grid-template-columns: repeat(2, minmax(max-content, 1fr)); gap: 8px; min-width: 330px; }
        .act-grid > form { display: block !important; margin: 0; }
        .act-grid .btn { width: 100%; height: 42px; padding: 0 16px !important; font-size: var(--fs-sm,1rem) !important;
                         display: inline-flex; align-items: center; justify-content: center; gap: 8px; box-sizing: border-box; }
        .act-grid > *:last-child:nth-child(odd) { grid-column: 1 / -1; }
        .btn-remove { background: #8a7d68; color: #fff; }
        .btn-remove:hover { background: #6b5f4d; }
        .popular-books-list {
            display: grid;
            gap: 10px;
        }
        .popular-book-item {
            display: flex;
            justify-content: space-between;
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
        .overdue-warning {
            color: #b0392b;
            font-weight: bold;
            animation: pulse 2s infinite;
        }
        @keyframes pulse {
            0% { opacity: 1; }
            50% { opacity: 0.5; }
            100% { opacity: 1; }
        }
        .running-total { color: #8a7d68; font-style: italic; font-size: var(--fs-sm,0.8125rem); }
    </style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script>window.LO_BUSY=function(){var m=document.getElementById('advReturnModal');return !!(m&&m.style.display==='flex')};</script>
<script>window.LO_LIVE = 'rentals,reservations,books,cash_ledger';</script>
<script src="localon.js" defer></script>
</head>
<body>
    <div class="container">
        <div class="page-head">
            <h2 class="page-title"><i class="fa fa-book-reader"></i> Manage Book Renting</h2>
            <div class="page-actions">
                <span class="role-badge"><?php echo htmlspecialchars($role); ?></span>
                <button type="button" class="page-back" onclick="window.parent.showContent('dashboard')"><i class="fas fa-arrow-left"></i> Back</button>
            </div>
        </div>


        <?php if ($success_message) { ?>
            <div class="message success">
                <i class="fa fa-check-circle"></i> <?php echo htmlspecialchars($success_message); ?>
            </div>
        <?php } ?>
        <?php if ($error_message) { ?>
            <div class="message error">
                <i class="fa fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_message); ?>
            </div>
        <?php } ?>

        <?php if ($role === 'user'):
            $ov = $conn->prepare("SELECT r.rental_id, b.title, r.due_date, r.notice_sent_at, r.rate_per_day, b.price FROM rentals r JOIN books b ON b.book_id = r.book_id
                                  WHERE r.user_id = ? AND r.status = 'active' AND r.due_date < NOW() ORDER BY r.due_date");
            $ov->bind_param("i", $user_id); $ov->execute(); $ov_rows = $ov->get_result()->fetch_all(MYSQLI_ASSOC); $ov->close();
            foreach ($ov_rows as $o):
                $final = strtotime($o['notice_sent_at'] ?: $o['due_date']) + RENT_GRACE_DAYS * 86400;
        ?>
            <div class="message error" style="display:block;line-height:1.55">
                <i class="fa fa-exclamation-triangle"></i>
                <strong>Overdue notice — “<?php echo htmlspecialchars($o['title']); ?>”</strong> was due <?php echo date('M j, Y', strtotime($o['due_date'])); ?>.
                Please return it to the store by <strong><?php echo date('M j, Y', $final); ?></strong>. After that date it is marked
                <strong>missing</strong>, you must pay its full price (₱<?php echo number_format($o['price'], 2); ?>) in cash at the store and your account is <strong>banned</strong>.
            </div>
        <?php endforeach; endif; ?>

        <?php if ($pending_reservations && $pending_reservations->num_rows > 0): ?>
        <div class="form-container">
            <?php
                $resv_total = 0.0; $resv_n = 0;
                while ($__pr = $pending_reservations->fetch_assoc()) { $resv_total += advance_total($__pr['rate_per_day'], max(1, (int)($__pr['advance_days'] ?? 0))); $resv_n++; }
                $pending_reservations->data_seek(0);
            ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:6px">
                <h3 style="margin:0"><i class="fa fa-clock"></i> Reservations — Pay Cash on Arrival</h3>
                <div style="text-align:right;line-height:1.3" title="Cash to be collected for every book still waiting for pickup">
                    <div style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d">Total to pay for <?php echo $resv_n; ?> book<?php echo $resv_n === 1 ? '' : 's'; ?> awaiting pickup</div>
                    <div style="font-size:var(--fs-lg,1.125rem);font-weight:700;color:#9c3b2e">₱<?php echo number_format($resv_total, 2); ?></div>
                </div>
            </div>
            <div style="overflow-x:auto">
                <table>
                    <thead>
                        <tr>
                            <th>Book</th>
                            <?php if ($role === 'admin'): ?><th>Member</th><?php endif; ?>
                            <th>Rate/Day</th>
                            <th>Cash Due at Pickup</th>
                            <th>Pickup By</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($pr = $pending_reservations->fetch_assoc()):
                            $level = pickup_warning_level($pr['pickup_deadline']);
                            $days_left = pickup_days_left($pr['pickup_deadline']);
                        ?>
                        <tr>
                            <td>
                                <div class="book-info">
                                    <span class="book-title"><?php echo htmlspecialchars($pr['title']); ?></span>
                                    <span class="book-author">by <?php echo htmlspecialchars($pr['author']); ?></span>
                                </div>
                            </td>
                            <?php if ($role === 'admin'): ?><td><?php echo htmlspecialchars($pr['username']); ?></td><?php endif; ?>
                            <td>₱<?php echo number_format($pr['rate_per_day'], 2); ?></td>
                            <?php $adv_p = (int)($pr['advance_days'] ?? 0); $adv_amt = advance_total($pr['rate_per_day'], max(1, $adv_p)); ?>
                            <td>
                                <span class="status-badge status-active"><i class="fa fa-calendar-check"></i> Advance <?php echo $adv_p; ?> day<?php echo $adv_p==1?'':'s'; ?></span>
                                <div style="margin-top:4px;font-size:var(--fs-xs,0.75rem);color:#9c3b2e;font-weight:700">₱<?php echo number_format($adv_amt, 2); ?> cash at the counter</div>
                            </td>
                            <td>
                                <?php echo date('M j, Y', strtotime($pr['pickup_deadline'])); ?>
                                <?php if ($level === 'urgent'): ?>
                                    <div class="overdue-warning" style="font-size:var(--fs-xs,0.75rem)"><i class="fa fa-exclamation-triangle"></i> <?php echo $days_left; ?> day<?php echo $days_left===1?'':'s'; ?> left!</div>
                                <?php elseif ($level === 'notice'): ?>
                                    <div style="font-size:var(--fs-xs,0.75rem);color:#b6883f"><i class="fa fa-bell"></i> <?php echo $days_left; ?> days left</div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($role === 'admin'): ?>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Confirm you have collected ₱<?php echo number_format($adv_amt, 2); ?> in CASH and the member took this book?')">
                                        <input type="hidden" name="reservation_id" value="<?php echo $pr['reservation_id']; ?>">
                                        <button type="submit" name="confirm_pickup" class="btn btn-success"><i class="fa fa-check"></i> Confirm Pickup</button>
                                    </form>
                                <?php else: ?>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Cancel this reservation? The copy goes back on the shelf.')">
                                        <input type="hidden" name="reservation_id" value="<?php echo $pr['reservation_id']; ?>">
                                        <button type="submit" name="cancel_reservation" class="btn" style="background:#8a7d68;color:white;padding:6px 12px;font-size:var(--fs-xs,0.75rem)"><i class="fa fa-times"></i> Cancel</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($role === 'admin'): ?>
        <div class="form-container">
            <h3><i class="fa fa-hand-holding"></i> Rent Book for Member</h3>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-bottom:16px">
                <div>
                    <label style="font-weight:700;color:#4a4034;font-size:var(--fs-sm,0.8125rem);display:block;margin-bottom:6px"><i class="fa fa-user"></i> Search Member</label>
                    <input type="text" id="staffUserSearch" placeholder="Type username…" oninput="filterStaffUsers()"
                        autocomplete="off"
                        style="width:100%;padding:9px 12px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-sm,0.8125rem);box-sizing:border-box">
                    <div id="staffUserCards" style="margin-top:10px;display:grid;grid-template-columns:1fr 1fr;gap:8px;max-height:220px;overflow-y:auto"></div>
                    <div id="staffSelectedUser" style="margin-top:8px;display:none;padding:8px 12px;background:#e8dcc0;border:1px solid #9c3b2e;border-radius:0;font-size:var(--fs-sm,0.8125rem);color:#1c1712;font-weight:600">
                        <div style="display:flex;justify-content:space-between;align-items:center">
                            <div><i class="fa fa-user-check" style="color:#9c3b2e"></i> <span id="staffSelectedUserName"></span></div>
                            <button type="button" onclick="clearStaffUser()" title="Unselect"
                                style="background:#b0392b;color:white;border:none;border-radius:0;padding:4px 10px;cursor:pointer;font-size:var(--fs-xs,0.75rem);font-weight:600;margin-left:10px;flex-shrink:0">
                                <i class="fa fa-times"></i> Unselect
                            </button>
                        </div>
                        <input type="hidden" id="staffSelectedUserId">
                    </div>
                </div>
                <div>
                    <label style="font-weight:700;color:#4a4034;font-size:var(--fs-sm,0.8125rem);display:block;margin-bottom:6px"><i class="fa fa-book"></i> Search Book</label>
                    <input type="text" id="staffBookSearch" placeholder="Type title or author…" oninput="filterStaffBooks()"
                        autocomplete="off"
                        style="width:100%;padding:9px 12px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-sm,0.8125rem);box-sizing:border-box">
                    <div id="staffBookCards" style="margin-top:10px;display:grid;grid-template-columns:1fr;gap:8px;max-height:220px;overflow-y:auto"></div>
                    <div id="staffSelectedBook" style="margin-top:8px;display:none;padding:8px 12px;background:#e8dcc0;border:1px solid #9c3b2e;border-radius:0;font-size:var(--fs-sm,0.8125rem);color:#1c1712;font-weight:600">
                        <div style="display:flex;justify-content:space-between;align-items:center">
                            <div><i class="fa fa-book" style="color:#9c3b2e"></i> <span id="staffSelectedBookName"></span></div>
                            <button type="button" onclick="clearStaffBook()" title="Unselect"
                                style="background:#b0392b;color:white;border:none;border-radius:0;padding:4px 10px;cursor:pointer;font-size:var(--fs-xs,0.75rem);font-weight:600;margin-left:10px;flex-shrink:0">
                                <i class="fa fa-times"></i> Unselect
                            </button>
                        </div>
                        <input type="hidden" id="staffSelectedBookId">
                    </div>
                </div>
            </div>
            <form method="POST" id="staffRentForm">
                <input type="hidden" name="renter_id" id="renter_id_hidden">
                <input type="hidden" name="book_id" id="book_id_hidden">
                <div style="margin-bottom:12px;max-width:340px">
                    <label style="font-weight:700;color:#4a4034;font-size:var(--fs-sm,0.8125rem);display:block;margin-bottom:6px"><i class="fa fa-calendar-check"></i> Advance days (optional — cash up front)</label>
                    <input type="number" name="advance_days" id="advanceDays" min="0" max="<?php echo RENT_ADVANCE_MAX_DAYS; ?>" step="1" value="0"
                        style="width:100%;padding:9px 12px;border:1px solid #d8c9a8;border-radius:0;box-sizing:border-box">
                    <div style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d;margin-top:4px">0 = normal rental, due back in <?php echo RENT_DEFAULT_DAYS; ?> days, billed per day used. 1–<?php echo RENT_ADVANCE_MAX_DAYS; ?> = the member pays all those days now in CASH at the counter; unused days are handed back in cash on early return.</div>
                </div>
                <button type="submit" name="rent_book" class="btn btn-primary" id="staffRentBtn" disabled style="opacity:.5" onclick="var d=parseInt(document.getElementById('advanceDays').value||0);return d>0?confirm('Confirm you have collected the advance payment in CASH from the member?'):true;">
                    <i class="fa fa-hand-holding"></i> Process Rental
                </button>
            </form>
        </div>

        <script>
        const staffUsers = <?php
            $uq = $conn->query("SELECT user_id, username FROM users WHERE role='user' AND deleted_at IS NULL ORDER BY username");
            $ua = [];
            if($uq) while($u=$uq->fetch_assoc()) $ua[]=$u;
            echo json_encode($ua);
        ?>;
        const staffBooks = <?php
            $bq = $conn->query("SELECT book_id, title, author, price, stock FROM books WHERE stock>0 ORDER BY title");
            $ba = [];
            if($bq) while($b=$bq->fetch_assoc()) { $b['rate'] = daily_rate_for($b['price']); $ba[]=$b; }
            echo json_encode($ba);
        ?>;

        let selUserId=null, selBookId=null;

        function escAttr(str) {
            return String(str)
                .replace(/\\/g, '\\\\')
                .replace(/'/g, "\\'")
                .replace(/"/g, '&quot;');
        }

        function filterStaffUsers() {
            const q = document.getElementById('staffUserSearch').value.toLowerCase();
            const pool = staffUsers.filter(u=>String(u.user_id)!==String(selUserId));
            const filtered = q ? pool.filter(u=>u.username.toLowerCase().includes(q)) : pool.slice(0,12);
            const box = document.getElementById('staffUserCards');
            box.innerHTML = filtered.slice(0,20).map(u=>`
                <div onclick="selectStaffUser(${u.user_id},'${escAttr(u.username)}')"
                    style="padding:8px 10px;border:1px solid #d8c9a8;border-radius:0;cursor:pointer;font-size:var(--fs-xs,0.75rem);font-weight:600;background:#f7f1e3;transition:.15s"
                    onmouseover="this.style.borderColor='#9c3b2e';this.style.background='#e8dcc0'"
                    onmouseout="this.style.borderColor='#d8c9a8';this.style.background='#f7f1e3'">
                    <i class="fa fa-user" style="color:#9c3b2e;margin-right:5px"></i>${u.username}
                </div>`).join('');
        }
        function selectStaffUser(id, name) {
            selUserId=id;
            document.getElementById('renter_id_hidden').value=id;
            document.getElementById('staffSelectedUserId').value=id;
            document.getElementById('staffSelectedUserName').textContent=name;
            document.getElementById('staffSelectedUser').style.display='block';
            document.getElementById('staffUserCards').innerHTML='';
            document.getElementById('staffUserSearch').value='';
            updateStaffRentBtn();
        }
        function filterStaffBooks() {
            const q = document.getElementById('staffBookSearch').value.toLowerCase();
            const pool = staffBooks.filter(b=>String(b.book_id)!==String(selBookId));
            const filtered = q ? pool.filter(b=>b.title.toLowerCase().includes(q)||b.author.toLowerCase().includes(q)) : pool.slice(0,10);
            const box = document.getElementById('staffBookCards');
            box.innerHTML = filtered.slice(0,20).map(b=>`
                <div onclick="selectStaffBook(${b.book_id},'${escAttr(b.title)}')"
                    style="padding:8px 10px;border:1px solid #d8c9a8;border-radius:0;cursor:pointer;font-size:var(--fs-xs,0.75rem);background:#f7f1e3;transition:.15s"
                    onmouseover="this.style.borderColor='#9c3b2e';this.style.background='#e8dcc0'"
                    onmouseout="this.style.borderColor='#d8c9a8';this.style.background='#f7f1e3'">
                    <div style="font-weight:600">${b.title}</div>
                    <div style="color:#6b5f4d;font-size:var(--fs-xs,0.75rem)">by ${b.author} &nbsp;·&nbsp; ${b.stock} avail. &nbsp;·&nbsp; <strong style="color:#9c3b2e">₱${b.rate.toFixed(2)}/day</strong></div>
                </div>`).join('');
        }
        function selectStaffBook(id, title) {
            selBookId=id;
            document.getElementById('book_id_hidden').value=id;
            document.getElementById('staffSelectedBookId').value=id;
            document.getElementById('staffSelectedBookName').textContent=title;
            document.getElementById('staffSelectedBook').style.display='block';
            document.getElementById('staffBookCards').innerHTML='';
            document.getElementById('staffBookSearch').value='';
            updateStaffRentBtn();
        }
        function updateStaffRentBtn() {
            const btn=document.getElementById('staffRentBtn');
            const ok = selUserId && selBookId;
            btn.disabled=!ok;
            btn.style.opacity=ok?'1':'.5';
        }
        function clearStaffUser() {
            selUserId = null;
            document.getElementById('renter_id_hidden').value = '';
            document.getElementById('staffSelectedUserId').value = '';
            document.getElementById('staffSelectedUser').style.display = 'none';
            document.getElementById('staffUserSearch').value = '';
            filterStaffUsers();
            updateStaffRentBtn();
        }
        function clearStaffBook() {
            selBookId = null;
            document.getElementById('book_id_hidden').value = '';
            document.getElementById('staffSelectedBookId').value = '';
            document.getElementById('staffSelectedBook').style.display = 'none';
            document.getElementById('staffBookSearch').value = '';
            filterStaffBooks();
            updateStaffRentBtn();
        }
        filterStaffUsers(); filterStaffBooks();
        </script>
        <?php endif; ?>

        

        <div style="display: grid; grid-template-columns: 1fr; gap: 25px;">
            <div class="rental-table">
                <div class="joined-top">
            <h3><i class="fa fa-filter"></i> Filter Rentals</h3>
            <form method="GET" id="rentFilterForm" class="filter-form">
                <div class="form-group">
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="">All Status</option>
                        <option value="active" <?php echo $status_filter === 'active' ? 'selected' : ''; ?>>Active</option>
                        <option value="returned" <?php echo $status_filter === 'returned' ? 'selected' : ''; ?>>Returned</option>
                        <option value="returned_damaged" <?php echo $status_filter === 'returned_damaged' ? 'selected' : ''; ?>>Returned Damaged (old)</option>
                        <option value="overdue" <?php echo $status_filter === 'overdue' ? 'selected' : ''; ?>>Overdue</option>
                        <option value="missing" <?php echo $status_filter === 'missing' ? 'selected' : ''; ?>>Missing / Damaged</option>
                        <option value="unpaid" <?php echo $status_filter === 'unpaid' ? 'selected' : ''; ?>>Unpaid balance</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Search</label>
                    <input type="text" name="search" id="bf_search" placeholder="Title, author, username…" value="<?php echo htmlspecialchars($search_filter); ?>">
                </div>
                <div class="form-group" style="align-self:flex-end">
                    <a href="manage_renting.php" class="btn" style="background:#8a7d68;color:white;text-decoration:none;padding:10px 20px;border-radius:0;display:inline-block">
                        <i class="fa fa-redo"></i> Clear
                    </a>
                </div>
            </form>
            <script>
            (function(){
                let t;
                const form = document.getElementById('rentFilterForm');
                form.querySelectorAll('select').forEach(el => el.addEventListener('change', () => form.submit()));
                form.querySelectorAll('input[type="text"]').forEach(el => {
                    el.addEventListener('input', () => { clearTimeout(t); t = setTimeout(() => form.submit(), 500); });
                });
            })();
            </script>
        </div>
                <h3><i class="fa fa-list"></i> Rental History</h3>
                <?php if ($rentals_result->num_rows > 0) { ?>
                    <div style="overflow-x: auto;">
                        <table>
                            <thead>
                                <tr>
                                    <th>Rental ID</th>
                                    <th>Book</th>
                                    <?php if ($role === 'admin') { ?>
                                        <th>Member</th>
                                    <?php } ?>
                                    <th>Rate/Day</th>
                                    <th>Rented</th>
                                    <th>Due</th>
                                    <th>Returned</th>
                                    <th>Status</th>
                                    <th>Days</th>
                                    <th>Amount</th>
                                    <?php if ($role === 'admin') { ?>
                                        <th>Actions</th>
                                    <?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($r = $rentals_result->fetch_assoc()) {
                                    $due_ts = $r['due_date'] ? strtotime($r['due_date']) : null;
                                    $is_overdue = $r['status'] === 'active' && $due_ts && $due_ts < time();
                                    $is_adv = (int)$r['prepaid_days'] > 0;
                                    $status_class = $is_overdue ? 'status-overdue' : ($r['status'] === 'missing' ? 'status-returned_damaged' : 'status-' . $r['status']);
                                    $status_label = $r['status'] === 'returned_damaged' ? 'Returned (Damaged)' : ($r['status'] === 'missing' ? 'Missing / Damaged' : ucfirst($r['status']));
                                    $is_unpaid = $r['status'] === 'missing' && empty($r['settled_at']);
                                    $owed_now = $is_unpaid ? round((float)$r['amount_charged'] - (float)$r['prepaid_amount'], 2) : 0;
                                    $missing_ts = ($is_overdue && $r['notice_sent_at']) ? strtotime($r['notice_sent_at']) + RENT_GRACE_DAYS * 86400 : null;
                                ?>
                                    <tr>
                                        <td>#<?php echo $r['rental_id']; ?></td>
                                        <td>
                                            <div class="book-info">
                                                <span class="book-title"><?php echo htmlspecialchars($r['title']); ?></span>
                                                <span class="book-author">by <?php echo htmlspecialchars($r['author']); ?></span>
                                            </div>
                                        </td>
                                        <?php if ($role === 'admin') { ?>
                                            <td><?php echo htmlspecialchars($r['username']); ?></td>
                                        <?php } ?>
                                        <td>₱<?php echo number_format($r['rate_per_day'], 2); ?></td>
                                        <td class="timestamp"><?php echo date('M j, Y', strtotime($r['rent_date'])); ?></td>
                                        <td class="timestamp">
                                            <?php echo $due_ts ? date('M j, Y', $due_ts) : '—'; ?>
                                            <?php if ($is_adv): ?><div style="font-size:var(--fs-xs,0.75rem);color:#4d7a4a;font-weight:700"><i class="fa fa-calendar-check"></i> Advance <?php echo (int)$r['prepaid_days']; ?>d · ₱<?php echo number_format($r['prepaid_amount'], 2); ?> paid</div><?php endif; ?>
                                        </td>
                                        <td class="timestamp"><?php echo $r['return_date'] ? date('M j, Y', strtotime($r['return_date'])) : 'Not returned'; ?></td>
                                        <td>
                                            <span class="status-badge <?php echo $status_class; ?>">
                                                <?php echo $status_label; ?>
                                                <?php if ($is_overdue) echo ' ⚠️'; ?>
                                            </span>
                                            <?php if ($is_overdue): ?>
                                                <div style="font-size:var(--fs-xs,0.75rem);color:#7a2c22;margin-top:4px">
                                                <?php if ($missing_ts): ?>
                                                    Notice sent — becomes <strong>missing + ban</strong> on <?php echo date('M j', $missing_ts); ?>
                                                <?php else: ?>Notice pending<?php endif; ?>
                                                </div>
                                            <?php elseif ($is_unpaid): ?>
                                                <div style="font-size:var(--fs-xs,0.75rem);color:#7a2c22;margin-top:4px;font-weight:700">UNPAID — ₱<?php echo number_format(max(0, $owed_now), 2); ?> due in cash</div>
                                            <?php elseif ($r['status'] === 'returned' && $r['refund_due'] !== null && (float)$r['refund_due'] > 0): ?>
                                                <div style="font-size:var(--fs-xs,0.75rem);color:#4d7a4a;margin-top:4px">Handed back ₱<?php echo number_format($r['refund_due'], 2); ?> cash (early return)</div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($r['status'] === 'active') { ?>
                                                <span class="<?php echo $is_overdue ? 'overdue-warning' : ''; ?>"><?php echo $r['days_active']; ?> days</span>
                                            <?php } else {
                                                $return_days = $r['return_date'] ? max(1, round((strtotime($r['return_date']) - strtotime($r['rent_date'])) / 86400)) : 0;
                                                echo $return_days;
                                            } ?>
                                        </td>
                                        <td>
                                            <?php if ($r['status'] === 'active') {
                                                $running = max(1, $r['days_active']) * $r['rate_per_day'];
                                            ?>
                                                <span class="running-total">₱<?php echo number_format($running, 2); ?> so far</span>
                                            <?php } else { ?>
                                                ₱<?php echo number_format($r['amount_charged'], 2); ?>
                                            <?php } ?>
                                        </td>
                                        <?php if ($role === 'admin') { ?>
                                            <td>
                                                <div class="act-grid">
                                                <?php if ($r['status'] === 'active') {
                                                    $rt = strtotime($r['rent_date']);
                                                ?>
                                                <?php if ($is_adv): ?>
                                                <button type="button" class="btn btn-success"
                                                    data-rental="<?php echo (int)$r['rental_id']; ?>" data-title="<?php echo htmlspecialchars($r['title'], ENT_QUOTES); ?>"
                                                    data-rent="<?php echo $rt; ?>" data-pre="<?php echo (int)$r['prepaid_days']; ?>"
                                                    data-rate="<?php echo (float)$r['rate_per_day']; ?>" data-paid="<?php echo (float)$r['prepaid_amount']; ?>"
                                                    onclick="openAdvanceReturn(this)">
                                                    <i class="fa fa-undo"></i> Early Return
                                                </button>
                                                <?php else: ?>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('Return this book and collect ₱<?php echo number_format(max(1, $r['days_active']) * $r['rate_per_day'], 2); ?> CASH (final amount is calculated on submit)?')">
                                                    <input type="hidden" name="rental_id" value="<?php echo $r['rental_id']; ?>">
                                                    <button type="submit" name="return_good" class="btn btn-success">
                                                        <i class="fa fa-undo"></i> Return
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                                <form method="POST" style="display:inline;"
                                                      onsubmit="return confirm('Mark as MISSING / DAMAGED? Collect the book\'s full price (₱<?php echo number_format($r['price'] ?? 0, 2); ?>, less any advance already paid) in CASH now. The copy will not go back into stock.')">
                                                    <input type="hidden" name="rental_id" value="<?php echo $r['rental_id']; ?>">
                                                    <button type="submit" name="return_damaged" class="btn btn-danger">
                                                        <i class="fa fa-exclamation-triangle"></i> Missing / Damaged
                                                    </button>
                                                </form>
                                                <?php if ($is_overdue): ?>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('Email the overdue notice now? The member then has 7 days before the book is marked missing and the account is banned.')">
                                                    <input type="hidden" name="rental_id" value="<?php echo $r['rental_id']; ?>">
                                                    <button type="submit" name="send_notice" class="btn btn-warning">
                                                        <i class="fa fa-envelope"></i> <?php echo $r['notice_sent_at'] ? 'Resend Notice' : 'Send Notice'; ?>
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                                <?php } ?>
                                                <?php if ($is_unpaid): ?>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('Confirm you have collected ₱<?php echo number_format(max(0,$owed_now), 2); ?> in CASH for this missing book?')">
                                                    <input type="hidden" name="rental_id" value="<?php echo $r['rental_id']; ?>">
                                                    <button type="submit" name="collect_balance" class="btn btn-success"><i class="fa fa-coins"></i> Collect ₱<?php echo number_format(max(0,$owed_now), 2); ?></button>
                                                </form>
                                                <?php endif; ?>
                                                <form method="POST" style="display:inline;"
                                                      onsubmit="return confirm('Remove this rental record? <?php echo $r['status']==='active' ? 'Stock will be restored.' : ''; ?>')">
                                                    <input type="hidden" name="rental_id" value="<?php echo $r['rental_id']; ?>">
                                                    <button type="submit" name="delete_rental" class="btn btn-remove">
                                                        <i class="fa fa-times"></i> Remove
                                                    </button>
                                                </form>
                                                </div>
                                            </td>
                                        <?php } ?>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                <?php } else { ?>
                    <div class="empty-state">
                        <i class="fa fa-book-reader"></i>
                        <p>No rental records found.</p>
                        <?php if ($status_filter || $user_filter || $mood_filter || $search_filter) { ?>
                            <a href="manage_renting.php" class="btn btn-primary" style="margin-top: 10px;">
                                <i class="fa fa-refresh"></i> Clear Filters
                            </a>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>

            <div class="popular-books pb-split">
                <h3><i class="fa fa-chart-line"></i> Most Rented Books</h3>
                <?php if ($popular_books_result->num_rows > 0) { ?>
                    <div class="popular-books-list">
                        <?php
                        $rank = 1;
                        while ($book = $popular_books_result->fetch_assoc()) { ?>
                            <div class="popular-book-item">
                                <div style="display: flex; align-items: center; gap: 10px; flex: 1;">
                                    <div class="book-rank"><?php echo $rank++; ?></div>
                                    <div>
                                        <div style="font-weight: bold; font-size: var(--fs-base,0.875rem);"><?php echo htmlspecialchars($book['title']); ?></div>
                                        <div style="font-size: var(--fs-xs,0.75rem); color: #6b5f4d;">
                                            Rented <?php echo $book['rent_count']; ?> times
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                <?php } else { ?>
                    <div class="empty-state">
                        <i class="fa fa-chart-bar"></i>
                        <p>No rental data available for ranking.</p>
                    </div>
                <?php } ?>

                <div class="pb-guide" style="margin-top: 20px; padding: 15px; background: #e8dcc0; border-radius: 0;">
                    <h4 style="margin-top: 0; color: #9c3b2e;"><i class="fa fa-info-circle"></i> Rental Guidelines</h4>
                    <ul style="margin: 10px 0; padding-left: 20px; font-size: var(--fs-sm,0.8125rem);">
                        <li><strong>Everything is cash at the counter</strong> — no online payments of any kind</li>
                        <li>Daily rate: 2% of a book's price per day (₱5 minimum)</li>
                        <li>Normal rental: due back in <?php echo RENT_DEFAULT_DAYS; ?> days, billed per day used, paid in cash when the book is returned</li>
                        <li>Advance rental: member reserves online (free), then pays all 1–<?php echo RENT_ADVANCE_MAX_DAYS; ?> days in cash on arrival; reservations are held <?php echo PICKUP_WINDOW_DAYS; ?> days, max <?php echo RENT_MAX_BOOKS; ?> at a time; early return = unused days handed back in cash</li>
                        <li>Overdue: member is emailed (automatically, or with "Send Notice") and has 7 days to return it</li>
                        <li>Still not back after that: marked <strong>missing</strong>, full price (less any advance) owed in cash, account banned</li>
                        <li>Missing or damaged (one button): full price collected in cash, copy not restocked</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <div class="lo-modal" id="advReturnModal" style="display:none">
        <div class="lo-modal-box">
            <h4><i class="fa fa-calendar-check" style="color:#4d7a4a"></i> Advance rental return</h4>
            <p id="advTitle" style="font-weight:600;margin-bottom:10px"></p>
            <table style="width:100%;font-size:var(--fs-sm,0.8125rem);margin-bottom:14px">
                <tr><td>Paid in advance</td><td style="text-align:right" id="advPaid"></td></tr>
                <tr><td>Days booked</td><td style="text-align:right" id="advPre"></td></tr>
                <tr><td>Days actually used</td><td style="text-align:right" id="advUsed"></td></tr>
                <tr><td>Unused days</td><td style="text-align:right" id="advUnused"></td></tr>
            </table>
            <div id="advResult" style="padding:14px;text-align:center;font-weight:700;font-size:var(--fs-lg,1.125rem);margin-bottom:16px"></div>
            <form method="POST" style="display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap">
                <input type="hidden" name="rental_id" id="advRentalId">
                <button type="button" class="btn btn-cancel" onclick="document.getElementById('advReturnModal').style.display='none'">Cancel</button>
                <button type="submit" name="return_good" class="btn btn-success"><i class="fa fa-check"></i> Confirm return</button>
            </form>
        </div>
    </div>
    <script>
        function openAdvanceReturn(btn) {
            var d = btn.dataset, rate = parseFloat(d.rate), pre = parseInt(d.pre), paid = parseFloat(d.paid);
            var used = Math.max(1, Math.ceil((Date.now()/1000 - parseInt(d.rent)) / 86400));
            var unused = Math.max(0, pre - used), extra = Math.max(0, used - pre);
            var money = function (n) { return '₱' + n.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
            document.getElementById('advRentalId').value = d.rental;
            document.getElementById('advTitle').textContent = d.title;
            document.getElementById('advPaid').textContent = money(paid);
            document.getElementById('advPre').textContent = pre;
            document.getElementById('advUsed').textContent = used;
            document.getElementById('advUnused').textContent = unused;
            var r = document.getElementById('advResult');
            if (unused > 0) { r.style.background = '#dbe5cf'; r.style.color = '#2f4d2c'; r.textContent = 'GIVE BACK ' + money(unused * rate) + ' (' + unused + ' unused day' + (unused === 1 ? '' : 's') + ')'; }
            else if (extra > 0) { r.style.background = '#efd5cf'; r.style.color = '#7a2c22'; r.textContent = 'COLLECT ' + money(extra * rate) + ' more (' + extra + ' extra day' + (extra === 1 ? '' : 's') + ')'; }
            else { r.style.background = '#e8dcc0'; r.style.color = '#1c1712'; r.textContent = 'Nothing to give back or collect'; }
            document.getElementById('advReturnModal').style.display = 'flex';
        }
    </script>
    <script>
        setTimeout(function() {
            const messages = document.querySelectorAll('.message');
            messages.forEach(function(message) {
                message.style.display = 'none';
            });
        }, 7000);

        document.addEventListener('DOMContentLoaded', function() {
            const overdueCells = document.querySelectorAll('.overdue-warning');
            overdueCells.forEach(function(cell) {
                const row = cell.closest('tr');
                if (row) {
                    row.style.background = '#f6e6e1';
                }
            });
        });
    </script>
</body>
</html>
