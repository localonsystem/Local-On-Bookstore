<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once __DIR__ . "/validation_helper.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit();
}

$username = $_SESSION["username"];
$role     = $_SESSION["role"];
$user_id  = $_SESSION["user_id"];

require_once "audit_helper.php";
require_once "commerce_helper.php";
require_once __DIR__ . "/rental_helper.php";
expire_overdue_reservations($conn);
$success_message = $error_message = "";

audit_log($conn, $user_id, $username, 'MANAGE_BOOKS_VIEW', 'Viewed Manage Books page');

if ($_SERVER["REQUEST_METHOD"] === "POST" && $role === 'admin') {

    if (isset($_POST["add_book"])) {
        $dupe_check = true;
        $title       = v_clean($_POST["title"] ?? '');
        $author      = v_clean($_POST["author"] ?? '');
        $category_id = $_POST["category_id"] ?? '';
        $mood_ids    = isset($_POST["mood_ids"]) ? (array)$_POST["mood_ids"] : [];
        $price       = $_POST["price"] ?? '';
        $stock       = $_POST["stock"] ?? '';
        $synopsis    = v_clean_multiline($_POST['synopsis'] ?? '');
        $verr = v_book_title($title) ?? v_author($author)
             ?? ($category_id === '' ? "Please choose a category." : null)
             ?? v_price($price) ?? v_stock($stock)
             ?? v_text($synopsis, LIM_SYNOPSIS_MAX, "Synopsis");
        $price = (float)$price; $stock = (int)$stock;
        if (!$verr && $dupe_check) {
            $d = $conn->prepare("SELECT COUNT(*) FROM books WHERE LOWER(title)=LOWER(?) AND LOWER(author)=LOWER(?) AND book_id <> ?");
            $bid_ex = (int)($_POST["book_id"] ?? 0);
            $d->bind_param("ssi", $title, $author, $bid_ex); $d->execute();
            if ((int)$d->get_result()->fetch_row()[0] > 0) $verr = "That book (same title and author) already exists.";
            $d->close();
        }
        if ($verr) { $error_message = $verr; }
        elseif (true) {
            $stmt = $conn->prepare("INSERT INTO books (title, author, synopsis, category_id, price, stock, created_at) VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)");
            if ($stmt) {
                $stmt->bind_param("sssidi", $title, $author, $synopsis, $category_id, $price, $stock);
                if ($stmt->execute()) {
                    $new_book_id = $stmt->insert_id;
                    foreach ($mood_ids as $mid) {
                        $mid = intval($mid);
                        if ($mid > 0) {
                            $s2 = $conn->prepare("INSERT IGNORE INTO book_moods (book_id, mood_id) VALUES (?, ?)");
                            $s2->bind_param("ii", $new_book_id, $mid); $s2->execute(); $s2->close();
                        }
                    }
                    $success_message = "Book added successfully!";
                    audit_log($conn, $user_id, $username, 'BOOK_ADDED', "Added book: '$title' by $author (Price: $price, Stock: $stock)");
                } else { $error_message = "Error adding book: " . $stmt->error; }
                $stmt->close();
            } else { $error_message = "Prepare failed: " . $conn->error; }
        } else { $error_message = "All fields are required, and price/stock must be non-negative."; }
    }

    elseif (isset($_POST["update_book"])) {
        $book_id     = intval($_POST["book_id"]);
        $dupe_check = true;
        $title       = v_clean($_POST["title"] ?? '');
        $author      = v_clean($_POST["author"] ?? '');
        $category_id = $_POST["category_id"] ?? '';
        $mood_ids    = isset($_POST["mood_ids"]) ? (array)$_POST["mood_ids"] : [];
        $price       = $_POST["price"] ?? '';
        $stock       = $_POST["stock"] ?? '';
        $synopsis    = v_clean_multiline($_POST['synopsis'] ?? '');
        $verr = v_book_title($title) ?? v_author($author)
             ?? ($category_id === '' ? "Please choose a category." : null)
             ?? v_price($price) ?? v_stock($stock)
             ?? v_text($synopsis, LIM_SYNOPSIS_MAX, "Synopsis");
        $price = (float)$price; $stock = (int)$stock;
        if (!$verr && $dupe_check) {
            $d = $conn->prepare("SELECT COUNT(*) FROM books WHERE LOWER(title)=LOWER(?) AND LOWER(author)=LOWER(?) AND book_id <> ?");
            $bid_ex = (int)($_POST["book_id"] ?? 0);
            $d->bind_param("ssi", $title, $author, $bid_ex); $d->execute();
            if ((int)$d->get_result()->fetch_row()[0] > 0) $verr = "That book (same title and author) already exists.";
            $d->close();
        }
        if ($verr) { $error_message = $verr; }
        elseif (true) {
            $stmt = $conn->prepare("UPDATE books SET title=?, author=?, synopsis=?, category_id=?, price=?, stock=?, updated_at=CURRENT_TIMESTAMP WHERE book_id=?");
            if ($stmt) {
                $stmt->bind_param("sssidii", $title, $author, $synopsis, $category_id, $price, $stock, $book_id);
                if ($stmt->execute()) {
                    $conn->query("DELETE FROM book_moods WHERE book_id=$book_id");
                    foreach ($mood_ids as $mid) {
                        $mid = intval($mid);
                        if ($mid > 0) {
                            $s2 = $conn->prepare("INSERT IGNORE INTO book_moods (book_id, mood_id) VALUES (?, ?)");
                            $s2->bind_param("ii", $book_id, $mid); $s2->execute(); $s2->close();
                        }
                    }
                    $success_message = "Book updated successfully!";
                    audit_log($conn, $user_id, $username, 'BOOK_UPDATED', "Updated book ID $book_id: '$title' by $author");
                } else { $error_message = "Error updating book: " . $stmt->error; }
                $stmt->close();
            } else { $error_message = "Prepare failed: " . $conn->error; }
        } else { $error_message = "All fields are required."; }
    }

    elseif (isset($_POST["delete_book"])) {
        $book_id = intval($_POST["book_id"]);
        $stmt = $conn->prepare("SELECT COUNT(*) as cnt FROM rentals WHERE book_id=? AND status='active'");
        $stmt->bind_param("i", $book_id); $stmt->execute();
        $active_rentals = $stmt->get_result()->fetch_assoc()['cnt']; $stmt->close();

        $stmt = $conn->prepare("SELECT COUNT(*) as cnt FROM reservations WHERE book_id=? AND status='pending_pickup'");
        $stmt->bind_param("i", $book_id); $stmt->execute();
        $pending_reservations = $stmt->get_result()->fetch_assoc()['cnt']; $stmt->close();

        if ($active_rentals > 0) {
            $error_message = "Cannot delete: book is currently rented out.";
        } elseif ($pending_reservations > 0) {
            $error_message = "Cannot delete: book has a reservation awaiting pickup.";
        } else {
            $conn->query("DELETE FROM book_moods WHERE book_id=$book_id");
            $s2 = $conn->prepare("DELETE FROM books WHERE book_id=?");
            $s2->bind_param("i", $book_id);
            if ($s2->execute()) {
                $success_message = "Book deleted successfully!";
                audit_log($conn, $user_id, $username, 'BOOK_DELETED', "Deleted book ID: $book_id");
            } else {
                $error_message = "Error deleting book.";
            }
            $s2->close();
        }
    }

    elseif (isset($_POST["add_category"])) {
        $category_name = v_title_case(v_clean($_POST["category_name"] ?? ''));
        $verr = v_word($category_name, "Category name");
        if (!$verr) { $d = $conn->prepare("SELECT COUNT(*) FROM book_categories WHERE LOWER(category_name)=LOWER(?)"); $d->bind_param("s", $category_name); $d->execute(); if ((int)$d->get_result()->fetch_row()[0] > 0) $verr = "That category already exists."; $d->close(); }
        if ($verr) { $error_message = $verr; }
        elseif (true) {
            $stmt = $conn->prepare("INSERT INTO book_categories (category_name) VALUES (?)");
            if ($stmt) {
                $stmt->bind_param("s", $category_name);
                $success_message = $stmt->execute() ? "Category added!" : "Error: " . $stmt->error;
                $stmt->close();
            }
        } else { $error_message = "Category name is required."; }
    }

    elseif (isset($_POST["update_category"])) {
        $category_id   = intval($_POST["category_id"]);
        $category_name = v_title_case(v_clean($_POST["category_name"] ?? ''));
        $verr = v_word($category_name, "Category name");
        if (!$verr) { $d = $conn->prepare("SELECT COUNT(*) FROM book_categories WHERE LOWER(category_name)=LOWER(?) AND category_id<>?"); $d->bind_param("si", $category_name, $category_id); $d->execute(); if ((int)$d->get_result()->fetch_row()[0] > 0) $verr = "That category already exists."; $d->close(); }
        $add_books    = isset($_POST["add_books_to_cat"])    ? (array)$_POST["add_books_to_cat"]    : [];
        $remove_books = isset($_POST["remove_books_from_cat"]) ? (array)$_POST["remove_books_from_cat"] : [];

        if ($verr) { $error_message = $verr; }
        elseif (true) {
            $stmt = $conn->prepare("UPDATE book_categories SET category_name=? WHERE category_id=?");
            if ($stmt) {
                $stmt->bind_param("si", $category_name, $category_id);
                if ($stmt->execute()) {
                    foreach ($add_books as $bid) {
                        $bid = intval($bid);
                        if ($bid > 0) { $conn->query("UPDATE books SET category_id=$category_id WHERE book_id=$bid"); }
                    }
                    foreach ($remove_books as $bid) {
                        $bid = intval($bid);
                        if ($bid > 0) { $conn->query("UPDATE books SET category_id=NULL WHERE book_id=$bid AND category_id=$category_id"); }
                    }
                    $success_message = "Category updated!";
                } else { $error_message = "Error: " . $stmt->error; }
                $stmt->close();
            }
        } else { $error_message = "Category name is required."; }
    }

    elseif (isset($_POST["delete_category"])) {
        $category_id = intval($_POST["category_id"]);
        $stmt = $conn->prepare("SELECT COUNT(*) as cnt FROM books WHERE category_id=?");
        $stmt->bind_param("i", $category_id); $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if ($r['cnt'] == 0) {
            $s2 = $conn->prepare("DELETE FROM book_categories WHERE category_id=?");
            $s2->bind_param("i", $category_id);
            $success_message = $s2->execute() ? "Category deleted!" : "Error deleting.";
            $s2->close();
        } else { $error_message = "Cannot delete: category has books assigned."; }
    }

    elseif (isset($_POST["add_mood"])) {
        $mood_name = v_title_case(v_clean($_POST["mood_name"] ?? ''));
        $verr = v_word($mood_name, "Mood name");
        if (!$verr) { $d = $conn->prepare("SELECT COUNT(*) FROM moods WHERE LOWER(mood_name)=LOWER(?)"); $d->bind_param("s", $mood_name); $d->execute(); if ((int)$d->get_result()->fetch_row()[0] > 0) $verr = "That mood already exists."; $d->close(); }
        if ($verr) { $error_message = $verr; }
        elseif (true) {
            $stmt = $conn->prepare("INSERT INTO moods (mood_name) VALUES (?)");
            if ($stmt) {
                $stmt->bind_param("s", $mood_name);
                $success_message = $stmt->execute() ? "Mood added!" : "Error: " . $stmt->error;
                $stmt->close();
            }
        } else { $error_message = "Mood name is required."; }
    }

    elseif (isset($_POST["update_mood"])) {
        $mood_id   = intval($_POST["mood_id"]);
        $mood_name = v_title_case(v_clean($_POST["mood_name"] ?? ''));
        $verr = v_word($mood_name, "Mood name");
        if (!$verr) { $d = $conn->prepare("SELECT COUNT(*) FROM moods WHERE LOWER(mood_name)=LOWER(?) AND mood_id<>?"); $d->bind_param("si", $mood_name, $mood_id); $d->execute(); if ((int)$d->get_result()->fetch_row()[0] > 0) $verr = "That mood already exists."; $d->close(); }
        $add_books    = isset($_POST["add_books_to_mood"])      ? (array)$_POST["add_books_to_mood"]      : [];
        $remove_books = isset($_POST["remove_books_from_mood"]) ? (array)$_POST["remove_books_from_mood"] : [];

        if ($verr) { $error_message = $verr; }
        elseif (true) {
            $stmt = $conn->prepare("UPDATE moods SET mood_name=? WHERE mood_id=?");
            if ($stmt) {
                $stmt->bind_param("si", $mood_name, $mood_id);
                if ($stmt->execute()) {
                    foreach ($add_books as $bid) {
                        $bid = intval($bid); if ($bid <= 0) continue;
                        $s2 = $conn->prepare("INSERT IGNORE INTO book_moods (book_id, mood_id) VALUES (?,?)");
                        $s2->bind_param("ii", $bid, $mood_id); $s2->execute(); $s2->close();
                    }
                    foreach ($remove_books as $bid) {
                        $bid = intval($bid); if ($bid <= 0) continue;
                        $s2 = $conn->prepare("DELETE FROM book_moods WHERE book_id=? AND mood_id=?");
                        $s2->bind_param("ii", $bid, $mood_id); $s2->execute(); $s2->close();
                    }
                    $success_message = "Mood updated!";
                } else { $error_message = "Error: " . $stmt->error; }
                $stmt->close();
            }
        } else { $error_message = "Mood name is required."; }
    }

    elseif (isset($_POST["delete_mood"])) {
        $mood_id = intval($_POST["mood_id"]);
        $conn->query("DELETE FROM book_moods WHERE mood_id=$mood_id");
        $stmt = $conn->prepare("DELETE FROM moods WHERE mood_id=?");
        $stmt->bind_param("i", $mood_id);
        $success_message = $stmt->execute() ? "Mood deleted!" : "Error deleting.";
        $stmt->close();
    }
}

elseif ($_SERVER["REQUEST_METHOD"] === "GET" && $role === 'user' && isset($_GET["stock_poll"])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $out = [];
    $q = $conn->query("SELECT book_id, stock FROM books");
    if ($q) { while ($r = $q->fetch_assoc()) $out[(int)$r['book_id']] = (int)$r['stock']; }
    echo json_encode(['stock' => $out]);
    exit();
}

elseif ($_SERVER["REQUEST_METHOD"] === "GET" && $role === 'user' && isset($_GET["cart_get"])) {
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    $rented = user_rented_book_ids($conn, $user_id);
    $items = [];
    $q = $conn->prepare("SELECT b.book_id, b.title, b.author, b.price, b.stock, c.days FROM cart_items c JOIN books b ON b.book_id = c.book_id WHERE c.user_id = ? ORDER BY c.added_at");
    $q->bind_param("i", $user_id); $q->execute(); $res = $q->get_result();
    while ($r = $res->fetch_assoc()) {
        $items[] = ['id' => (int)$r['book_id'], 'title' => $r['title'], 'author' => $r['author'], 'rate' => daily_rate_for($r['price']),
                    'days' => max(1, min(RENT_ADVANCE_MAX_DAYS, (int)$r['days'])),
                    'stock' => (int)$r['stock'], 'rented' => in_array((int)$r['book_id'], $rented, true)];
    }
    $q->close();
    $ns = noshow_info($conn, $user_id);
    echo json_encode(['items' => $items, 'open' => member_open_count($conn, $user_id), 'max' => RENT_MAX_BOOKS, 'max_days' => RENT_ADVANCE_MAX_DAYS,
                      'pickup_days' => PICKUP_WINDOW_DAYS, 'noshow' => ['strikes' => $ns['strikes'], 'warn' => $ns['warn'], 'blocked' => $ns['blocked'],
                      'message' => $ns['blocked'] ? noshow_block_message($ns) : '']]); exit();
}

elseif ($_SERVER["REQUEST_METHOD"] === "POST" && $role === 'user' && isset($_POST["cart_op"])) {
    header('Content-Type: application/json');
    $op = $_POST["cart_op"]; $book_id = (int)($_POST["book_id"] ?? 0);
    if ($op === 'add') {
        $b = $conn->prepare("SELECT stock FROM books WHERE book_id = ?"); $b->bind_param("i", $book_id); $b->execute();
        $row = $b->get_result()->fetch_assoc(); $b->close();
        if (!$row) { echo json_encode(['success' => false, 'message' => 'Book not found.']); exit(); }
        if ((int)$row['stock'] <= 0) { echo json_encode(['success' => false, 'message' => 'This book is sold out.']); exit(); }
        if (in_array($book_id, user_rented_book_ids($conn, $user_id), true)) { echo json_encode(['success' => false, 'message' => 'You already have this title rented.']); exit(); }
        $s = $conn->prepare("INSERT IGNORE INTO cart_items (user_id, book_id, days) VALUES (?, ?, 1)"); $s->bind_param("ii", $user_id, $book_id); $s->execute();
        $added = $s->affected_rows > 0; $s->close();
    } elseif ($op === 'set_days') {
        $d = max(1, min(RENT_ADVANCE_MAX_DAYS, (int)($_POST["days"] ?? 1)));
        $s = $conn->prepare("UPDATE cart_items SET days = ? WHERE user_id = ? AND book_id = ?"); $s->bind_param("iii", $d, $user_id, $book_id); $s->execute(); $s->close();
    } elseif ($op === 'remove') {
        $s = $conn->prepare("DELETE FROM cart_items WHERE user_id = ? AND book_id = ?"); $s->bind_param("ii", $user_id, $book_id); $s->execute(); $s->close();
    } elseif ($op === 'remove_many') {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string)($_POST["ids"] ?? ''))), fn($v) => $v > 0));
        if ($ids) {
            $in = implode(',', $ids);
            $conn->query("DELETE FROM cart_items WHERE user_id = " . (int)$user_id . " AND book_id IN ($in)");
        }
    } elseif ($op === 'clear') {
        $s = $conn->prepare("DELETE FROM cart_items WHERE user_id = ?"); $s->bind_param("i", $user_id); $s->execute(); $s->close();
    }
    $ids = cart_book_ids($conn, $user_id);
    echo json_encode(['success' => true, 'ids' => $ids, 'count' => count($ids), 'already' => ($op === 'add' && empty($added))]); exit();
}

elseif ($_SERVER["REQUEST_METHOD"] === "POST" && $role === 'user' && isset($_POST["cart_checkout"])) {
    header('Content-Type: application/json');
    $ns = noshow_info($conn, $user_id);
    if ($ns['blocked']) { echo json_encode(['success' => false, 'message' => noshow_block_message($ns)]); exit(); }
    $rented = user_rented_book_ids($conn, $user_id);
    $q = $conn->prepare("SELECT b.book_id, b.title, b.price, b.stock, c.days FROM cart_items c JOIN books b ON b.book_id = c.book_id WHERE c.user_id = ? ORDER BY c.added_at");
    $q->bind_param("i", $user_id); $q->execute(); $res = $q->get_result();
    $rows = []; while ($r = $res->fetch_assoc()) $rows[] = $r; $q->close();
    $only_ids = (isset($_POST["ids"]) && $_POST["ids"] !== '') ? array_map('intval', explode(',', (string)$_POST["ids"])) : null;
    if ($only_ids !== null) $rows = array_values(array_filter($rows, fn($r) => in_array((int)$r['book_id'], $only_ids, true)));
    if (!$rows) { echo json_encode(['success' => false, 'message' => 'Your cart is empty.']); exit(); }

    $deadline = pickup_deadline_from_now();
    $slots = RENT_MAX_BOOKS - member_open_count($conn, $user_id);
    $eligible = array_filter($rows, fn($r) => (int)$r['stock'] > 0 && !in_array((int)$r['book_id'], $rented, true));
    if (count($eligible) > max(0, $slots)) {
        echo json_encode(['success' => false, 'message' => 'You can hold up to ' . RENT_MAX_BOOKS . ' books at a time and have room for ' . max(0, $slots) . ' more. Remove ' . (count($eligible) - max(0, $slots)) . ' from your cart to continue.']); exit();
    }
    $done = []; $done_ids = []; $skipped = []; $total = 0.0;
    $conn->begin_transaction();
    try {
        foreach ($rows as $b) {
            $bid = (int)$b['book_id'];
            if (in_array($bid, $rented, true)) { $skipped[] = $b['title'] . ' (already rented)'; continue; }
            $d = $conn->prepare("UPDATE books SET stock = stock - 1 WHERE book_id = ? AND stock >= 1");
            $d->bind_param("i", $bid); $d->execute(); $ok = $d->affected_rows > 0; $d->close();
            if (!$ok) { $skipped[] = $b['title'] . ' (sold out)'; continue; }
            $days = max(1, min(RENT_ADVANCE_MAX_DAYS, (int)$b['days']));
            $rate = daily_rate_for($b['price']);
            $fee = advance_total($rate, $days);
            $i = $conn->prepare("INSERT INTO reservations (book_id, user_id, type, quantity, rate_per_day, pickup_deadline, advance_days) VALUES (?, ?, 'rent', 1, ?, ?, ?)");
            $i->bind_param("iidsi", $bid, $user_id, $rate, $deadline, $days); $i->execute(); $rid = $i->insert_id; $i->close();
            $details = "Advance rental reserved (cart) for '{$b['title']}' — $days day(s), ₱" . number_format($fee, 2) . " payable in CASH at the store on pickup";
            $h = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'INSERT', 'Reservations', ?, ?)");
            $h->bind_param("iis", $user_id, $rid, $details); $h->execute(); $h->close();
            $total += $fee; $done[] = $b['title']; $done_ids[] = $bid;
        }
        if (!$done) { $conn->rollback(); echo json_encode(['success' => false, 'message' => 'Nothing in your cart could be reserved: ' . implode('; ', $skipped) . '.']); exit(); }
        $conn->query("DELETE FROM cart_items WHERE user_id = " . (int)$user_id . " AND book_id IN (" . implode(',', array_map('intval', $done_ids)) . ")");
        $conn->commit();
        audit_log($conn, $user_id, $username, 'CART_CHECKOUT', count($done) . " advance reservation(s), ₱" . number_format($total, 2) . " due in cash at pickup");
        echo json_encode(['success' => true, 'count' => count($done), 'titles' => $done, 'skipped' => $skipped, 'total' => $total, 'pickup_days' => PICKUP_WINDOW_DAYS]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Could not reserve your books. Please try again.']);
    }
    exit();
}

elseif ($_SERVER["REQUEST_METHOD"] === "POST" && $role === 'user' && isset($_POST["request_advance"])) {
    header('Content-Type: application/json');
    $book_id = (int)($_POST["book_id"] ?? 0);
    $days = (int)($_POST["days"] ?? 0);
    if ($days < 1 || $days > RENT_ADVANCE_MAX_DAYS) { echo json_encode(['success' => false, 'message' => 'Choose between 1 and ' . RENT_ADVANCE_MAX_DAYS . ' days.']); exit(); }
    $stmt = $conn->prepare("SELECT title, price, stock FROM books WHERE book_id = ?");
    $stmt->bind_param("i", $book_id); $stmt->execute();
    $book = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$book) { echo json_encode(['success' => false, 'message' => 'Book not found.']); exit(); }
    if (in_array($book_id, user_rented_book_ids($conn, $user_id), true)) { echo json_encode(['success' => false, 'message' => 'You have already rented this book. Each member can rent a title only once.']); exit(); }
    $ns = noshow_info($conn, $user_id);
    if ($ns['blocked']) { echo json_encode(['success' => false, 'message' => noshow_block_message($ns)]); exit(); }
    if (member_open_count($conn, $user_id) >= RENT_MAX_BOOKS) {
        echo json_encode(['success' => false, 'message' => 'You can hold at most ' . RENT_MAX_BOOKS . ' books at a time (rented + reserved). Return one or cancel a reservation first.']); exit();
    }
    $rate = daily_rate_for($book['price']);
    $total = advance_total($rate, $days);
    $deadline = pickup_deadline_from_now();
    $conn->begin_transaction();
    try {
        $d = $conn->prepare("UPDATE books SET stock = stock - 1 WHERE book_id = ? AND stock >= 1");
        $d->bind_param("i", $book_id); $d->execute(); $ok = $d->affected_rows > 0; $d->close();
        if (!$ok) { $conn->rollback(); echo json_encode(['success' => false, 'message' => 'Not enough stock available.']); exit(); }
        $i = $conn->prepare("INSERT INTO reservations (book_id, user_id, type, quantity, rate_per_day, pickup_deadline, advance_days) VALUES (?, ?, 'rent', 1, ?, ?, ?)");
        $i->bind_param("iidsi", $book_id, $user_id, $rate, $deadline, $days); $i->execute(); $rid = $i->insert_id; $i->close();
        $details = "Advance rental reserved for '{$book['title']}' — $days day(s), ₱" . number_format($total, 2) . " payable in CASH at the store on pickup";
        $h = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'INSERT', 'Reservations', ?, ?)");
        $h->bind_param("iis", $user_id, $rid, $details); $h->execute(); $h->close();
        $conn->commit();
        audit_log($conn, $user_id, $username, 'ADVANCE_RESERVED', $details);
        $d2 = $conn->prepare("DELETE FROM cart_items WHERE user_id = ? AND book_id = ?"); $d2->bind_param("ii", $user_id, $book_id); $d2->execute(); $d2->close();
        echo json_encode(['success' => true, 'days' => $days, 'total' => $total, 'rate_per_day' => $rate, 'pickup_days' => PICKUP_WINDOW_DAYS]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Could not reserve. Please try again.']);
    }
    exit();
}

// Post/Redirect/Get: after any admin action, redirect so a refresh or a
// double-click can never re-submit the form (this was duplicating added books).
if ($_SERVER["REQUEST_METHOD"] === "POST" && $role === 'admin') {
    $_SESSION['flash_success'] = $success_message;
    $_SESSION['flash_error']   = $error_message;
    header("Location: manage_books.php");
    exit();
}
if (isset($_SESSION['flash_success']) || isset($_SESSION['flash_error'])) {
    $success_message = $_SESSION['flash_success'] ?? '';
    $error_message   = $_SESSION['flash_error'] ?? '';
    unset($_SESSION['flash_success'], $_SESSION['flash_error']);
}

$books_result = $conn->query("
    SELECT b.book_id, b.title, b.author, b.synopsis, b.price, b.stock, b.created_at, b.updated_at,
           bc.category_name, bc.category_id
    FROM books b
    LEFT JOIN book_categories bc ON b.category_id = bc.category_id
    ORDER BY b.created_at DESC");

$categories_result = $conn->query("SELECT category_id, category_name FROM book_categories ORDER BY category_name");
$categories = [];
if ($categories_result) { while ($c = $categories_result->fetch_assoc()) $categories[] = $c; }

$moods_result = $conn->query("SELECT mood_id, mood_name FROM moods ORDER BY mood_name");
$moods = [];
if ($moods_result) { while ($m = $moods_result->fetch_assoc()) $moods[] = $m; }

$all_books_for_panel = $conn->query("SELECT book_id, title FROM books ORDER BY title");
$all_books = [];
if ($all_books_for_panel) { while ($b = $all_books_for_panel->fetch_assoc()) $all_books[] = $b; }

$book_moods_map = [];
$bm_res = $conn->query("SELECT book_id, mood_id FROM book_moods");
if ($bm_res) { while ($row = $bm_res->fetch_assoc()) $book_moods_map[$row['book_id']][] = (int)$row['mood_id']; }

$mood_books_map = [];
$mb_res = $conn->query("SELECT bm.mood_id, b.book_id, b.title FROM book_moods bm JOIN books b ON bm.book_id=b.book_id ORDER BY b.title");
if ($mb_res) { while ($row = $mb_res->fetch_assoc()) $mood_books_map[$row['mood_id']][] = $row; }

$cat_books_map = [];
$cb_res = $conn->query("SELECT category_id, book_id, title FROM books WHERE category_id IS NOT NULL ORDER BY title");
if ($cb_res) { while ($row = $cb_res->fetch_assoc()) $cat_books_map[$row['category_id']][] = $row; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Manage Books</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
body{font-family:'IBM Plex Sans', sans-serif;margin:0;background:#f1e8d6;color:#241d15;padding:20px}
.container{max-width:1920px;margin:0 auto}
.header{margin-bottom:30px}
.header h2{color:#1c1712;margin-bottom:10px}
.role-badge{background:#9c3b2e;color:white;padding:4px 12px;border-radius:0;font-size:var(--fs-base,0.875rem);display:inline-block}
.form-container,.books-table,.categories-table,.moods-table{background:#f7f1e3;padding:25px;border-radius:0;box-shadow:0 2px 10px rgba(0,0,0,.1);margin-bottom:25px}
.form-container h3,.books-table h3,.categories-table h3,.moods-table h3{margin-top:0;color:#1c1712;border-bottom:2px solid #f1e8d6;padding-bottom:10px}
.form-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:15px;margin-bottom:15px}
.form-group{display:flex;flex-direction:column}
.form-group label{margin-bottom:5px;font-weight:bold;color:#4a4034}
.form-container input,.form-container select{padding:10px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem)}
.form-container input:focus,.form-container select:focus{outline:none;border-color:#9c3b2e;box-shadow:0 0 5px rgba(156,59,46,.3)}
.btn{padding:10px 20px;border:none;border-radius:0;cursor:pointer;font-size:var(--fs-base,0.875rem);transition:all .3s}
.btn-primary{background:#9c3b2e;color:white}.btn-primary:hover{background:#7a2c22}
.bk-tabs{display:flex;gap:8px;margin:0 0 20px;flex-wrap:wrap}
.bk-tabs button{border:1px solid #1c1712;background:#f7f1e3;color:#4a4034;padding:11px 20px;font:inherit;font-size:var(--fs-base,1.0625rem);font-weight:700;cursor:pointer;display:flex;gap:9px;align-items:center;border-radius:0;transition:.15s}
.bk-tabs button:hover{background:#e8dcc0}
.bk-tabs button.on{background:#1c1712;color:#f7f1e3;border-color:#1c1712}
.bk-tabs .n{font-family:'IBM Plex Mono',monospace;font-size:var(--fs-xs,0.875rem);padding:1px 8px;background:#e8dcc0;color:#4a4034}
.bk-tabs button.on .n{background:#b6883f;color:#1c1712}
.bk-pane{display:none}.bk-pane.on{display:block}
.btn-edit{background:#9c3b2e;color:white;padding:6px 12px;font-size:var(--fs-xs,0.75rem)}.btn-edit:hover{background:#7a2c22}
.btn-delete{background:#b0392b;color:white;padding:6px 12px;font-size:var(--fs-xs,0.75rem)}.btn-delete:hover{background:#8f2d21}
.btn-cancel{background:#8a7d68;color:white;padding:6px 12px;font-size:var(--fs-xs,0.75rem)}.btn-cancel:hover{background:#6b5f4d}
table{width:100%;border-collapse:collapse;margin-top:15px}
table th,table td{padding:12px 15px;text-align:left;border-bottom:1px solid #e3d6b8}
table th{background:#2a2116;color:white;font-weight:600}
table tr:hover{background:#f1e8d6}
.message{padding:15px;margin-bottom:20px;border-radius:0;border-left:4px solid}
.success{background:#e0e8d2;color:#3d5f39;border-left-color:#4d7a4a}
.error{background:#efd5cf;color:#7a2c22;border-left-color:#b0392b}
.edit-form{display:none;background:#f1e8d6;padding:15px;border-radius:0;margin-top:10px;border-left:4px solid #9c3b2e}
.action-buttons{display:flex;gap:5px;flex-wrap:wrap;align-items:center}
.action-buttons form{margin:0;display:inline-flex}
.stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:20px;margin-bottom:30px}
.stat-card{background:#f7f1e3;padding:20px;border-radius:0;box-shadow:0 2px 10px rgba(0,0,0,.1);text-align:center}
.stat-number{font-size:2em;font-weight:bold;color:#9c3b2e;margin:10px 0}
.stat-label{color:#6b5f4d;font-size:var(--fs-base,0.875rem)}
.empty-state{text-align:center;padding:40px;color:#6b5f4d}
.empty-state i{font-size:3em;margin-bottom:15px;color:#b8aa8c}
.mood-check-grid{display:flex;flex-wrap:wrap;gap:8px;margin-top:6px}
.mood-check-label{display:flex;align-items:center;gap:5px;padding:5px 12px;border:1px solid #d8c9a8;border-radius:0;cursor:pointer;font-size:var(--fs-sm,0.8125rem);transition:.2s}
.mood-check-label:hover{border-color:#9c3b2e;background:#eef2e2}
.mood-check-label input:checked + span{color:#9c3b2e;font-weight:700}
.book-assign-panel{margin-top:14px}
.book-assign-panel h4{font-size:var(--fs-sm,0.8125rem);color:#4a4034;margin-bottom:6px}
.book-list-cols{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.book-list-box{background:#f7f1e3;border:1px solid #d8c9a8;border-radius:0;padding:10px;max-height:200px;overflow-y:auto}
.book-list-box p{font-size:var(--fs-xs,0.75rem);font-weight:600;color:#7d705b;margin:0 0 6px}
.book-item{display:flex;align-items:center;gap:7px;padding:4px 6px;border-radius:0;cursor:pointer;font-size:var(--fs-sm,0.8125rem);transition:.15s}
.book-item:hover{background:#f1e8d6}
.book-item input[type=checkbox]{cursor:pointer}
</style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script>
window.LO_BUSY = function () {
    var open = window.loEditIsOpen && window.loEditIsOpen();
    var m = document.getElementById('actionModal');
    return open || (m && m.style.display === 'flex');
};
</script>
<script>window.LO_LIVE = 'books,book_moods,book_categories,moods';</script>
<script src="localon.js" defer></script>
</head>
<body>
<div class="container">
    <div class="page-head">
        <h2 class="page-title"><i class="fa fa-book"></i> Manage Books, Categories &amp; Moods</h2>
        <div class="page-actions">
            <span class="role-badge"><?php echo htmlspecialchars($role); ?></span>
            <button type="button" class="page-back" onclick="window.parent.showContent('dashboard')"><i class="fas fa-arrow-left"></i> Back</button>
        </div>
    </div>


    <?php if ($success_message): ?>
        <div class="message success"><i class="fa fa-check-circle"></i> <?= htmlspecialchars($success_message) ?></div>
    <?php endif; ?>
    <?php if ($error_message): ?>
        <div class="message error"><i class="fa fa-exclamation-circle"></i> <?= htmlspecialchars($error_message) ?></div>
    <?php endif; ?>

    <?php if ($role === 'admin'): ?>
    <div class="bk-tabs" id="bkTabs">
        <button type="button" data-tab="books" onclick="showBkTab('books')"><i class="fa fa-book"></i> Books <span class="n"><?= count($all_books) ?></span></button>
        <button type="button" data-tab="cats" onclick="showBkTab('cats')"><i class="fa fa-tags"></i> Categories <span class="n"><?= count($categories) ?></span></button>
        <button type="button" data-tab="moods" onclick="showBkTab('moods')"><i class="fa fa-smile"></i> Moods <span class="n"><?= count($moods) ?></span></button>
    </div>
    <?php endif; ?>

    <?php
    $low_stock = 0;
    if ($books_result) {
        $books_result->data_seek(0);
        while ($b = $books_result->fetch_assoc()) { if ($b['stock'] < 5) $low_stock++; }
        $books_result->data_seek(0);
    }
    ?>


    <?php if ($role === 'admin'): ?>

    <div class="bk-pane" data-pane="cats">
    <div class="form-container">
        <h3><i class="fa fa-plus-circle"></i> Add New Category</h3>
        <form method="POST">
            <div class="form-grid">
                <div class="form-group">
                    <label>Category Name</label>
                    <input type="text" name="category_name" placeholder="Enter category name" required>
                </div>
            </div>
            <button type="submit" name="add_category" class="btn btn-primary"><i class="fa fa-plus"></i> Add Category</button>
        </form>
    </div>

    <div class="categories-table">
        <h3><i class="fa fa-tags"></i> Book Categories</h3>
        <?php if (!empty($categories)): ?>
        <table>
            <thead><tr><th>Category Name</th><th>Books</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($categories as $cat):
                $cat_book_list = $cat_books_map[$cat['category_id']] ?? [];
                $not_in_cat = array_filter($all_books, fn($b) => !in_array($b['book_id'], array_column($cat_book_list, 'book_id')));
            ?>
                <tr>
                    <td><?= htmlspecialchars($cat['category_name']) ?></td>
                    <td><span style="color:#6b5f4d;font-size:var(--fs-sm,0.8125rem);"><?= count($cat_book_list) ?> book(s)</span></td>
                    <td><div class="action-buttons">
                        <button class="btn btn-edit" onclick="toggleForm('cat-edit-<?= $cat['category_id'] ?>')"><i class="fa fa-edit"></i> Edit</button>
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="category_id" value="<?= $cat['category_id'] ?>">
                            <button type="submit" name="delete_category" class="btn btn-delete" onclick="return confirm('Delete this category?')"><i class="fa fa-trash"></i> Delete</button>
                        </form>
                    </div></td>
                </tr>
                <tr id="cat-edit-<?= $cat['category_id'] ?>" style="display:none">
                    <td colspan="3">
                        <div class="edit-form" style="display:block">
                            <form method="POST">
                                <input type="hidden" name="category_id" value="<?= $cat['category_id'] ?>">
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label>Category Name</label>
                                        <input type="text" name="category_name" value="<?= htmlspecialchars($cat['category_name']) ?>" required>
                                    </div>
                                </div>

                                <div class="book-assign-panel">
                                    <div class="book-list-cols">
                                        <div class="book-list-box">
                                            <p>📚 Books in this category (check to remove)</p>
                                            <input type="text" oninput="filterBookList(this, this.closest('.book-list-box'))" placeholder="Search…" style="width:100%;box-sizing:border-box;padding:5px 8px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-xs,0.75rem);margin-bottom:6px">
                                            <?php if (empty($cat_book_list)): ?>
                                                <div style="color:#a39679;font-size:var(--fs-xs,0.75rem);">No books assigned</div>
                                            <?php else: foreach ($cat_book_list as $b): ?>
                                                <label class="book-item">
                                                    <input type="checkbox" name="remove_books_from_cat[]" value="<?= $b['book_id'] ?>">
                                                    <span><?= htmlspecialchars($b['title']) ?></span>
                                                </label>
                                            <?php endforeach; endif; ?>
                                        </div>
                                        <div class="book-list-box">
                                            <p>➕ Other books (check to add)</p>
                                            <input type="text" oninput="filterBookList(this, this.closest('.book-list-box'))" placeholder="Search…" style="width:100%;box-sizing:border-box;padding:5px 8px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-xs,0.75rem);margin-bottom:6px">
                                            <?php if (empty($not_in_cat)): ?>
                                                <div style="color:#a39679;font-size:var(--fs-xs,0.75rem);">All books assigned</div>
                                            <?php else: foreach ($not_in_cat as $b): ?>
                                                <label class="book-item">
                                                    <input type="checkbox" name="add_books_to_cat[]" value="<?= $b['book_id'] ?>">
                                                    <span><?= htmlspecialchars($b['title']) ?></span>
                                                </label>
                                            <?php endforeach; endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <div style="margin-top:12px;display:flex;gap:8px">
                                    <button type="submit" name="update_category" class="btn btn-primary"><i class="fa fa-save"></i> Save</button>
                                    <button type="button" class="btn btn-cancel" onclick="toggleForm('cat-edit-<?= $cat['category_id'] ?>')"><i class="fa fa-times"></i> Cancel</button>
                                </div>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
            <div class="empty-state"><i class="fa fa-tags"></i><p>No categories yet.</p></div>
        <?php endif; ?>
    </div>

    </div>

    <div class="bk-pane" data-pane="moods">
    <div class="form-container">
        <h3><i class="fa fa-smile"></i> Add New Mood</h3>
        <form method="POST">
            <div class="form-grid">
                <div class="form-group">
                    <label>Mood Name</label>
                    <input type="text" name="mood_name" placeholder="e.g. Curious, Relaxed..." required>
                </div>
            </div>
            <button type="submit" name="add_mood" class="btn btn-primary"><i class="fa fa-plus"></i> Add Mood</button>
        </form>
    </div>

    <div class="moods-table">
        <h3><i class="fa fa-smile-wink"></i> Moods</h3>
        <?php if (!empty($moods)): ?>
        <table>
            <thead><tr><th>Mood Name</th><th>Books</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($moods as $mood):
                $mood_book_list = $mood_books_map[$mood['mood_id']] ?? [];
                $not_in_mood = array_filter($all_books, fn($b) => !in_array($b['book_id'], array_column($mood_book_list, 'book_id')));
            ?>
                <tr>
                    <td><?= htmlspecialchars($mood['mood_name']) ?></td>
                    <td><span style="color:#6b5f4d;font-size:var(--fs-sm,0.8125rem);"><?= count($mood_book_list) ?> book(s)</span></td>
                    <td><div class="action-buttons">
                        <button class="btn btn-edit" onclick="toggleForm('mood-edit-<?= $mood['mood_id'] ?>')"><i class="fa fa-edit"></i> Edit</button>
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="mood_id" value="<?= $mood['mood_id'] ?>">
                            <button type="submit" name="delete_mood" class="btn btn-delete" onclick="return confirm('Delete this mood?')"><i class="fa fa-trash"></i> Delete</button>
                        </form>
                    </div></td>
                </tr>
                <tr id="mood-edit-<?= $mood['mood_id'] ?>" style="display:none">
                    <td colspan="3">
                        <div class="edit-form" style="display:block">
                            <form method="POST">
                                <input type="hidden" name="mood_id" value="<?= $mood['mood_id'] ?>">
                                <div class="form-grid">
                                    <div class="form-group">
                                        <label>Mood Name</label>
                                        <input type="text" name="mood_name" value="<?= htmlspecialchars($mood['mood_name']) ?>" required>
                                    </div>
                                </div>

                                <div class="book-assign-panel">
                                    <div class="book-list-cols">
                                        <div class="book-list-box">
                                            <p>📚 Books in this mood (check to remove)</p>
                                            <input type="text" oninput="filterBookList(this, this.closest('.book-list-box'))" placeholder="Search…" style="width:100%;box-sizing:border-box;padding:5px 8px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-xs,0.75rem);margin-bottom:6px">
                                            <?php if (empty($mood_book_list)): ?>
                                                <div style="color:#a39679;font-size:var(--fs-xs,0.75rem);">No books assigned</div>
                                            <?php else: foreach ($mood_book_list as $b): ?>
                                                <label class="book-item">
                                                    <input type="checkbox" name="remove_books_from_mood[]" value="<?= $b['book_id'] ?>">
                                                    <span><?= htmlspecialchars($b['title']) ?></span>
                                                </label>
                                            <?php endforeach; endif; ?>
                                        </div>
                                        <div class="book-list-box">
                                            <p>➕ Other books (check to add)</p>
                                            <input type="text" oninput="filterBookList(this, this.closest('.book-list-box'))" placeholder="Search…" style="width:100%;box-sizing:border-box;padding:5px 8px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-xs,0.75rem);margin-bottom:6px">
                                            <?php if (empty($not_in_mood)): ?>
                                                <div style="color:#a39679;font-size:var(--fs-xs,0.75rem);">All books assigned</div>
                                            <?php else: foreach ($not_in_mood as $b): ?>
                                                <label class="book-item">
                                                    <input type="checkbox" name="add_books_to_mood[]" value="<?= $b['book_id'] ?>">
                                                    <span><?= htmlspecialchars($b['title']) ?></span>
                                                </label>
                                            <?php endforeach; endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <div style="margin-top:12px;display:flex;gap:8px">
                                    <button type="submit" name="update_mood" class="btn btn-primary"><i class="fa fa-save"></i> Save</button>
                                    <button type="button" class="btn btn-cancel" onclick="toggleForm('mood-edit-<?= $mood['mood_id'] ?>')"><i class="fa fa-times"></i> Cancel</button>
                                </div>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
            <div class="empty-state"><i class="fa fa-smile"></i><p>No moods yet. Add one above.</p></div>
        <?php endif; ?>
    </div>

    </div>

    <div class="bk-pane" data-pane="books">
    <div class="form-container">
        <h3><i class="fa fa-plus-circle"></i> Add New Book</h3>
        <style>
        #olBox.ol-box{border:1px dashed #b6883f;background:#fbf6e9;padding:28px 32px;margin:12px 0 36px;box-sizing:border-box}
        #olBox .ol-head{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;font-weight:700;color:#7a2c22;font-size:var(--fs-sm,0.8125rem);margin:0 0 20px}
        #olBox .ol-head em{font-weight:400;color:#6b5f4d;font-style:normal}
        #olBox .ol-link{background:none;border:0;box-shadow:none;padding:4px 0;color:#9c3b2e;text-decoration:underline;cursor:pointer;font:inherit;font-size:var(--fs-xs,0.75rem);width:auto}
        #olBox .ol-row{display:flex;gap:16px;align-items:stretch;margin:0}
        #olBox .ol-row input{flex:1 1 auto;width:auto;min-width:0;padding:14px 16px;border:1px solid #d8c9a8;border-radius:0;font:inherit;font-size:var(--fs-base,0.875rem);background:#fff}
        #olBox .ol-row .btn{flex:none;width:auto;padding:0 28px;white-space:nowrap;margin:0;display:inline-flex;flex-direction:row;align-items:center;justify-content:center;gap:8px}
        #olBox .ol-msg{font-size:var(--fs-xs,0.75rem);color:#6b5f4d;margin:16px 0 0;min-height:1.2em;line-height:1.5}
        #olBox .ol-msg.err{color:#b0392b}#olBox .ol-msg.ok{color:#3d5f39}
        #olResults{display:flex;flex-direction:column;gap:14px;margin-top:16px}
        #olBox .ol-item{display:flex;flex-direction:row;gap:20px;align-items:center;width:100%;box-sizing:border-box;text-align:left;background:#fff;border:1px solid #e0d5bb;padding:16px 20px;margin:0;cursor:pointer;font:inherit;box-shadow:none}
        #olBox .ol-item:hover{background:#f7f1e3;border-color:#b6883f}
        #olBox .ol-item img,#olBox .ol-item .nocov{width:48px;height:72px;max-width:48px;object-fit:cover;flex:none;background:#e8dcc0;margin:0}
        #olBox .ol-item .t{font-weight:700;color:#1c1712;font-size:var(--fs-sm,0.8125rem);margin-bottom:4px}
        #olBox .ol-item .m{color:#6b5f4d;font-size:var(--fs-xs,0.75rem)}
        #addBookForm{margin-top:8px}
        #addBookForm .form-actions{display:flex;gap:16px;align-items:center;flex-wrap:wrap;margin-top:8px}
        #addBookForm .btn-clear{background:transparent;color:#7a2c22;border:1px solid #b6883f;box-shadow:none;cursor:pointer}
        #addBookForm .btn-clear:hover{background:#f1e7cf}
        </style>
        <div class="ol-box" id="olBox">
            <div class="ol-head">
                <span><i class="fa fa-cloud-arrow-down"></i> Autofill from Open Library <em>(free book database)</em></span>
                <button type="button" class="ol-link" id="olTest" title="Check that MoodOut can reach Open Library">Test connection</button>
            </div>
            <div class="ol-row">
                <input type="text" id="olQuery" maxlength="100" placeholder="Search a title or author, e.g. Atomic Habits" autocomplete="off">
                <button type="button" class="btn btn-primary" id="olSearch"><i class="fa fa-magnifying-glass"></i> Search</button>
            </div>
            <div id="olMsg" class="ol-msg" aria-live="polite"></div>
            <div id="olResults"></div>
        </div>
        <form method="POST" id="addBookForm">
            <div class="form-grid">
                <div class="form-group"><label>Book Title</label><input type="text" name="title" placeholder="Enter book title" required></div>
                <div class="form-group"><label>Author</label><input type="text" name="author" placeholder="Enter author" required></div>
                <div class="form-group">
                    <label>Category</label>
                    <select name="category_id" required>
                        <option value="">Select Category</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= $c['category_id'] ?>"><?= htmlspecialchars($c['category_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group"><label>Price (₱)</label><input type="number" name="price" placeholder="1 – 20,000" step="0.01" min="1" max="20000" required></div>
                <div class="form-group"><label>Stock</label><input type="number" name="stock" placeholder="0" min="0" max="500" step="1" required></div>
            </div>
            <div class="form-group" style="margin-bottom:14px">
                <label>Moods (select all that apply)</label>
                <div class="mood-check-grid">
                    <?php foreach ($moods as $m): ?>
                        <label class="mood-check-label">
                            <input type="checkbox" name="mood_ids[]" value="<?= $m['mood_id'] ?>">
                            <span><?= htmlspecialchars($m['mood_name']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="form-group" style="margin-bottom:14px">
                <label>Synopsis</label>
                <textarea name="synopsis" placeholder="Brief description of the book…" rows="3" style="padding:10px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem);width:100%;box-sizing:border-box;resize:vertical"></textarea>
            </div>
            <div class="form-actions">
                <button type="submit" name="add_book" class="btn btn-primary"><i class="fa fa-plus"></i> Add Book</button>
                <button type="button" class="btn btn-clear" id="clearBookEntry" title="Empty every field of this form (nothing is saved)"><i class="fa fa-eraser"></i> Clear Entry</button>
            </div>
        </form>
    </div>

    <?php else: ?>
    <div class="bk-pane on" data-pane="books">
    <?php endif; ?>


    <div class="joined-card">
    <div class="form-container joined-top" id="browseFilterPanel">
        <h3><i class="fa fa-filter"></i> Browse & Filter Books</h3>
        <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end">
            <div class="form-group" style="flex:2;min-width:200px">
                <label>Search Title / Author</label>
                <input type="text" id="filterSearch" oninput="applyBrowseFilter()" placeholder="Type to search…" autocomplete="off" style="padding:10px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem);width:100%;box-sizing:border-box">
            </div>
            <div class="form-group" style="flex:1;min-width:160px">
                <label>Filter by Mood</label>
                <select id="filterMood" onchange="applyBrowseFilter()" style="padding:10px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem);width:100%;box-sizing:border-box">
                    <option value="">All Moods</option>
                    <?php foreach ($moods as $m): ?>
                        <option value="<?= $m['mood_id'] ?>"><?= htmlspecialchars($m['mood_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="flex:1;min-width:160px">
                <label>Filter by Category</label>
                <select id="filterCategory" onchange="applyBrowseFilter()" style="padding:10px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem);width:100%;box-sizing:border-box">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['category_id'] ?>"><?= htmlspecialchars($c['category_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>&nbsp;</label>
                <button type="button" class="btn" style="background:#8a7d68;color:white" onclick="clearBrowseFilter()"><i class="fa fa-times"></i> Clear</button>
            </div>
        </div>
        <div id="browseResultsInfo" style="margin-top:10px;font-size:var(--fs-sm,0.8125rem);color:#6b5f4d"></div>
    </div>

    <div class="books-table joined-bottom" id="booksTableContainer">
        <div style="display:flex;align-items:center;justify-content:space-between;border-bottom:2px solid #f1e8d6;padding-bottom:10px;margin-bottom:0;">
            <h3 style="margin:0;border:none;padding:0;"><i class="fa fa-book"></i> Books List</h3>
            <?php if ($role === 'admin'): ?>
            <label id="lowStockLabel" style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:var(--fs-base,0.875rem);font-weight:600;color:#b0392b;user-select:none;">
                <input type="checkbox" id="lowStockFilter" onchange="applyLowStockFilter()"
                    style="width:16px;height:16px;cursor:pointer;accent-color:#b0392b;">
                Low Stock Only
            </label>
            <?php endif; ?>
        </div>
        <?php if ($role === 'user' && $books_result && $books_result->num_rows > 0):
            $user_books = $books_result->fetch_all(MYSQLI_ASSOC);
            // Sold-out books go to the very bottom; usort is stable (PHP 8+), so
            // the original newest-first order is kept within each group.
            usort($user_books, fn($a, $b) => ((int)($a['stock'] <= 0)) <=> ((int)($b['stock'] <= 0)));
            $mood_name_by_id = array_column($moods, 'mood_name', 'mood_id');
        ?>
        <?php if ($role === 'user'): $my_ns = noshow_info($conn, $user_id); if ($my_ns['blocked'] || $my_ns['warn']): ?>
        <div class="message error" style="margin-bottom:14px"><i class="fa fa-user-clock"></i>
            <?php if ($my_ns['blocked']): ?><?= htmlspecialchars(noshow_block_message($my_ns)) ?>
            <?php else: ?>Heads up: <?= (int)$my_ns['strikes'] ?> of your reservations expired unclaimed. At <?= (int)NOSHOW_LIMIT ?>, reservations are paused for <?= (int)NOSHOW_BLOCK_DAYS ?> days — please pick up or cancel what you reserve.<?php endif; ?>
        </div>
        <?php endif; endif; ?>
        <div id="bookCardGrid" class="book-card-grid">
        <?php foreach ($user_books as $book):
            $sold_out = (int)$book['stock'] <= 0;
            $low      = !$sold_out && $book['stock'] < 5;
            $mnames   = array_filter(array_map(fn($mid) => $mood_name_by_id[$mid] ?? '', $book_moods_map[$book['book_id']] ?? []));
            $daily_rate = daily_rate_for($book['price']);
            $click = $sold_out ? '' : 'onclick="openCardModal(this)"';
            $mood_str_attr = htmlspecialchars(implode(', ', $mnames), ENT_QUOTES);
        ?>
            <div class="book-card<?= $sold_out ? ' sold-out' : '' ?>" data-book-id="<?= $book['book_id'] ?>" data-stock="<?= (int)$book['stock'] ?>"
                 data-title="<?= htmlspecialchars($book['title'], ENT_QUOTES) ?>" data-author="<?= htmlspecialchars($book['author'], ENT_QUOTES) ?>"
                 data-synopsis="<?= htmlspecialchars($book['synopsis'] ?? '', ENT_QUOTES) ?>" data-category="<?= htmlspecialchars($book['category_name'] ?? '—', ENT_QUOTES) ?>"
                 data-moods="<?= $mood_str_attr ?>" data-rate="<?= $daily_rate ?>" data-price="<?= $book['price'] ?>" <?= $click ?>>
                <div class="bc-title"><?= htmlspecialchars($book['title']) ?></div>
                <div class="bc-author">by <?= htmlspecialchars($book['author']) ?></div>
                <div class="bc-cat"><i class="fa fa-tag"></i> <?= htmlspecialchars($book['category_name'] ?? '—') ?></div>
                <?php if ($mnames): ?>
                <div class="bc-moods"><?php foreach ($mnames as $mn): ?><span><?= htmlspecialchars($mn) ?></span><?php endforeach; ?></div>
                <?php endif; ?>
                <div class="bc-foot">
                    <span class="bc-price">₱<?= number_format($book['price'], 2) ?></span>
                    <span class="bc-stock<?= $sold_out ? ' out' : ($low ? ' low' : '') ?>"><?= $sold_out ? 'Sold Out' : (int)$book['stock'] . ' in stock' ?></span>
                </div>
                <div class="bc-wait"<?= $sold_out ? '' : ' style="display:none"' ?>>Wait for Restock</div>
                <div class="bc-actions"<?= $sold_out ? ' style="display:none"' : '' ?>>
                    <button type="button" class="bc-btn bc-cart" onclick="event.stopPropagation();cartToggle(<?= (int)$book['book_id'] ?>, this)" title="Add to cart"><i class="fa fa-cart-plus"></i> <span>Add to cart</span></button>
                    <button type="button" class="bc-btn bc-rent" onclick="event.stopPropagation();quickReserve(this.closest('.book-card'))" title="Reserve this book — pay cash at the store"><i class="fa fa-calendar-check"></i> Reserve</button>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <style>
        .ol-strip{display:flex;gap:12px;align-items:flex-start;border-top:1px solid #e8dcc0;padding:10px 0 14px;margin:-6px 0 12px;font-size:var(--fs-xs,0.75rem);color:#6b5f4d}
        .ol-strip img{object-fit:cover;background:#e8dcc0;border:1px solid #d8c9a8;flex:none}
        .ol-strip a{color:#9c3b2e}
        .book-card-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:12px;margin-top:14px}
        .book-card{padding:12px 14px;border:1px solid #d8c9a8;background:#f7f1e3;cursor:pointer;transition:.15s;display:flex;flex-direction:column;gap:4px}
        .book-card:hover{border-color:#9c3b2e;background:#e8dcc0}
        .bc-title{font-weight:600;font-size:var(--fs-base,0.875rem);color:#1c1712;line-height:1.3}
        .bc-author{font-size:var(--fs-xs,0.75rem);color:#6b5f4d}
        .bc-cat{font-size:var(--fs-xs,0.75rem);color:#6b5f4d;margin-top:2px}
        .bc-cat i{color:#b6883f;font-size:var(--fs-xs,0.75rem)}
        .bc-moods{display:flex;flex-wrap:wrap;gap:4px;margin-top:2px}
        .bc-moods span{font-size:var(--fs-xs,0.75rem);padding:2px 8px;background:#e8dcc0;color:#7a2c22;border:1px solid #d8c9a8}
        .bc-foot{display:flex;justify-content:space-between;align-items:baseline;margin-top:auto;padding-top:8px;border-top:1px dashed #d8c9a8}
        .bc-price{font-size:var(--fs-sm,0.8125rem);font-weight:700;color:#9c3b2e}
        .bc-stock{font-size:var(--fs-xs,0.75rem);color:#4d7a4a}
        .bc-stock.low{color:#a8702a;font-weight:600}
        .bc-stock.out{color:#9c3b2e;font-weight:700}
        .bc-wait{font-size:var(--fs-xs,0.75rem);font-style:italic;color:#6b5f4d}
        .bc-actions{display:flex;gap:6px;margin-top:8px}
        .bc-btn{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:7px 8px;font:inherit;font-size:var(--fs-xs,0.75rem);font-weight:600;cursor:pointer;border:1px solid #9c3b2e;background:#f7f1e3;color:#9c3b2e;transition:.15s}
        .bc-btn:hover{background:#e8dcc0}
        .bc-btn.is-held,.bc-btn:disabled{background:#e4ddcc;border-color:#cfc5ae;color:#9a8f7a;cursor:not-allowed}
        .bc-btn.is-held:hover,.bc-btn:disabled:hover{background:#e4ddcc}
        .bc-btn.in-cart{background:#e8dcc0;border-color:#4d7a4a;color:#4d7a4a}
        .bc-btn.bc-rent{background:#9c3b2e;color:#fff}
        .bc-btn.bc-rent:hover{background:#7a2c22}
                .bc-btn:disabled{opacity:.5;cursor:not-allowed}
        .book-card.sold-out{cursor:not-allowed;opacity:.6;background:#e9e0cb}
        .book-card.sold-out:hover{border-color:#d8c9a8;background:#e9e0cb}
        </style>
        <?php elseif ($books_result && $books_result->num_rows > 0): ?>
        <table>
            <thead>
                <tr>
                    <th>Title</th><th>Author</th><th>Category</th><th>Moods</th><th>Price</th><th>Stock</th><th>Updated</th>
                    <?php if ($role === 'admin'): ?><th>Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody id="booksTableBody">
            <?php while ($book = $books_result->fetch_assoc()):
                $low  = $book['stock'] < 5;
                $zero = $book['stock'] == 0;
                $book_mood_ids = $book_moods_map[$book['book_id']] ?? [];
                $book_mood_names = array_map(fn($mid) => htmlspecialchars(array_column($moods,'mood_name','mood_id')[$mid] ?? ''), $book_mood_ids);
            ?>
                <?php
                    $book_mood_str = implode(', ', array_map('htmlspecialchars_decode', $book_mood_names));
                    $daily_rate    = daily_rate_for($book['price']);
                    if ($role === 'user') {
                        // JSON-encode every text value, then HTML-escape the whole handler: quotes in a title can't break out.
                        $js_args = json_encode([(int)$book['book_id'], $book['title'], $book['author'], $book['synopsis'] ?? '', $book['category_name'] ?? '—', $book_mood_str, (int)$book['stock'], (float)$daily_rate, (float)$book['price']], JSON_UNESCAPED_UNICODE);
                        $click_attr = 'onclick="openActionModal.apply(null, ' . htmlspecialchars($js_args, ENT_QUOTES) . ')"';
                    } else {
                        $click_attr = '';
                    }
                    $row_cursor  = ($role === 'user') ? 'pointer' : 'default';
                ?>
                <tr data-book-id="<?= $book['book_id'] ?>" data-stock="<?= (int)$book['stock'] ?>" style="cursor:<?= $row_cursor ?>" <?= $click_attr ?>>
                    <td>
                        <?= htmlspecialchars($book['title']) ?>
                        <?php if ($zero): ?><span style="color:#b0392b;font-size:var(--fs-xs,0.75rem);margin-left:5px">(Out of Stock)</span>
                        <?php elseif ($low): ?><span style="color:#a8702a;font-size:var(--fs-xs,0.75rem);margin-left:5px">(Low Stock)</span><?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($book['author']) ?></td>
                    <td><?= htmlspecialchars($book['category_name'] ?? '—') ?></td>
                    <td style="font-size:var(--fs-xs,0.75rem);color:#6b5f4d"><?= implode(', ', $book_mood_names) ?: '—' ?></td>
                    <td>₱<?= number_format($book['price'], 2) ?></td>
                    <td><span style="color:<?= $zero ? '#b0392b' : ($low ? '#a8702a' : '#4d7a4a') ?>;font-weight:bold"><?= $book['stock'] ?></span></td>
                    <td><?= $book['updated_at'] ? date('M j, Y', strtotime($book['updated_at'])) : 'Never' ?></td>
                    <?php if ($role === 'admin'): ?>
                    <td><div class="action-buttons">
                        <button class="btn btn-edit" onclick="toggleForm('book-edit-<?= $book['book_id'] ?>')"><i class="fa fa-edit"></i> Edit</button>
                        <form method="POST" style="display:inline">
                            <input type="hidden" name="book_id" value="<?= $book['book_id'] ?>">
                            <button type="submit" name="delete_book" class="btn btn-delete" onclick="return confirm('Delete this book?')"><i class="fa fa-trash"></i> Delete</button>
                        </form>
                    </div></td>
                    <?php endif; ?>
                </tr>
                <?php if ($role === 'admin'): ?>
                <tr id="book-edit-<?= $book['book_id'] ?>" style="display:none">
                    <td colspan="8">
                        <div class="edit-form" style="display:block">
                            <form method="POST">
                                <input type="hidden" name="book_id" value="<?= $book['book_id'] ?>">
                                <div class="form-grid">
                                    <div class="form-group"><label>Title</label><input type="text" name="title" value="<?= htmlspecialchars($book['title']) ?>" required></div>
                                    <div class="form-group"><label>Author</label><input type="text" name="author" value="<?= htmlspecialchars($book['author']) ?>" required></div>
                                    <div class="form-group">
                                        <label>Category</label>
                                        <select name="category_id" required>
                                            <?php foreach ($categories as $c):
                                                $sel = $c['category_id'] == $book['category_id'] ? 'selected' : ''; ?>
                                                <option value="<?= $c['category_id'] ?>" <?= $sel ?>><?= htmlspecialchars($c['category_name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group"><label>Price (₱)</label><input type="number" name="price" value="<?= $book['price'] ?>" step="0.01" min="1" max="20000" required></div>
                                    <div class="form-group"><label>Stock</label><input type="number" name="stock" value="<?= $book['stock'] ?>" min="0" max="500" step="1" required></div>
                                </div>
                                <div class="form-group" style="margin-bottom:14px">
                                    <label>Synopsis</label>
                                    <textarea name="synopsis" rows="3" style="padding:10px;border:1px solid #d8c9a8;border-radius:0;font-size:var(--fs-base,0.875rem);width:100%;box-sizing:border-box;resize:vertical"><?= htmlspecialchars($book['synopsis'] ?? '') ?></textarea>
                                </div>
                                <div class="form-group" style="margin-bottom:14px">
                                    <label>Moods</label>
                                    <div class="mood-check-grid">
                                        <?php foreach ($moods as $m):
                                            $checked = in_array($m['mood_id'], $book_mood_ids) ? 'checked' : ''; ?>
                                            <label class="mood-check-label">
                                                <input type="checkbox" name="mood_ids[]" value="<?= $m['mood_id'] ?>" <?= $checked ?>>
                                                <span><?= htmlspecialchars($m['mood_name']) ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div style="display:flex;gap:8px">
                                    <button type="submit" name="update_book" class="btn btn-primary"><i class="fa fa-save"></i> Update Book</button>
                                    <button type="button" class="btn btn-cancel" onclick="toggleForm('book-edit-<?= $book['book_id'] ?>')"><i class="fa fa-times"></i> Cancel</button>
                                </div>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endif; ?>
            <?php endwhile; ?>
            </tbody>
        </table>
        <?php else: ?>
            <div class="empty-state"><i class="fa fa-book"></i><p>No books found.</p></div>
        <?php endif; ?>
    </div>
    </div>
    </div>
</div>


<?php if ($role === 'user'): ?>
<style>
#actionModal { display:none; position:fixed; inset:0; background:rgba(28,23,18,.62); z-index:9999; justify-content:center; align-items:center; }
#actionModalBox { position:relative; background:#f7f1e3; width:94%; max-width:660px; height:min(660px,92vh); display:flex; flex-direction:column; border-radius:0; box-shadow:0 24px 60px rgba(0,0,0,.4); overflow:hidden; }
#amHeader { flex:none; background:#1c1712; border-bottom:3px solid #b6883f; color:#ece3d0; padding:24px 126px 20px 32px; position:relative; }
#amKicker { font-family:'IBM Plex Mono',monospace; font-size:var(--fs-xs,0.75rem); letter-spacing:2px; text-transform:uppercase; color:#b6883f; margin-bottom:8px; }
#amHeader h3 { margin:0 0 4px; font-size:var(--fs-xl,1.375rem); line-height:1.3; font-weight:600; }
#amHeader p { margin:0; font-size:var(--fs-base,0.875rem); color:#b8aa8c; }
#amClose { position:absolute; top:16px; right:18px; width:40px; height:40px; border:1px solid #4a4034; background:transparent; color:#ece3d0; font-size:var(--fs-2xl,1.75rem); line-height:1; cursor:pointer; display:flex; align-items:center; justify-content:center; padding:0; border-radius:0; }
#amBack { position:absolute; top:16px; right:66px; width:40px; height:40px; border:1px solid #4a4034; background:transparent; color:#ece3d0; font-size:var(--fs-md,1rem); cursor:pointer; display:flex; align-items:center; justify-content:center; padding:0; border-radius:0; }
#amBack:hover { background:#b6883f; border-color:#b6883f; color:#1c1712; }
#amClose:hover:not(:disabled) { background:#9c3b2e; border-color:#9c3b2e; }
#amClose:disabled { opacity:.3; cursor:not-allowed; }
#actionBody { flex:1; min-height:0; overflow-y:auto; }
.am-panel { display:none; padding:28px 32px; box-sizing:border-box; }
.am-center { min-height:100%; }
.am-center { text-align:center; flex-direction:column; align-items:center; justify-content:center; }
.am-label { margin:0 0 6px; font-size:var(--fs-xs,0.75rem); font-weight:700; color:#8a7d68; text-transform:uppercase; letter-spacing:1px; }
.am-tile { flex:1; background:#e8dcc0; padding:14px 16px; }
.am-tile .k { font-size:var(--fs-xs,0.75rem); color:#6b5f4d; font-weight:600; }
.am-tile .v { font-size:var(--fs-xl,1.375rem); font-weight:700; color:#9c3b2e; margin-top:2px; }
.am-sum { background:#e8dcc0; padding:18px; margin-bottom:18px; }
.am-sum .row { display:flex; justify-content:space-between; font-size:var(--fs-base,0.875rem); color:#4a4034; margin-bottom:8px; }
.am-sum .tot { border-top:1px dashed #c8b998; margin-top:10px; padding-top:12px; display:flex; justify-content:space-between; font-size:var(--fs-lg,1.125rem); font-weight:700; color:#1c1712; }
.am-list { margin:0 0 22px; padding-left:20px; font-size:var(--fs-base,0.875rem); color:#6b5f4d; line-height:1.75; }
.am-btn { width:100%; padding:14px; border:none; border-radius:0; background:#9c3b2e; color:#fff; font-weight:700; cursor:pointer; font-size:var(--fs-base,0.875rem); letter-spacing:.3px; }
.am-btn:hover { background:#7a2c22; }
.am-btn-ghost { background:#f7f1e3; color:#9c3b2e; border:2px solid #9c3b2e; }
.am-btn-ghost:hover { background:#e8dcc0; }
.am-btn:disabled { opacity:.5; cursor:not-allowed; }
.am-stepbtn { width:36px; height:36px; border:1px solid #d8c9a8; background:#f7f1e3; cursor:pointer; font-weight:700; font-size:var(--fs-md,1rem); border-radius:0; }
</style>
<div id="actionModal">
    <div id="actionModalBox">

        <div id="amHeader">
            <div id="amKicker">Book Details</div>
            <h3><i class="fa fa-book" style="color:#b6883f;margin-right:9px"></i><span id="dTitle"></span></h3>
            <p>by <span id="dAuthor"></span></p>
            <button id="amBack" onclick="amGoBack()" title="Back" aria-label="Back" style="display:none"><i class="fa fa-arrow-left"></i></button>
            <button id="amClose" onclick="closeActionModal()" title="Close" aria-label="Close">&times;</button>
        </div>

        <div id="actionBody">

        <div id="panelDetails" class="am-panel">
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:18px">
                <span id="dCategory" style="background:#e8dcc0;color:#7a2c22;padding:5px 14px;font-size:var(--fs-sm,0.8125rem);font-weight:600"></span>
                <span id="dMoods" style="background:#f4ead0;color:#a8702a;padding:5px 14px;font-size:var(--fs-sm,0.8125rem);font-weight:600"></span>
            </div>
            <p class="am-label">Synopsis</p>
            <p id="dSynopsis" style="margin:0 0 20px;font-size:var(--fs-base,0.875rem);color:#4a4034;line-height:1.7;max-height:150px;overflow-y:auto"></p>
            <div id="dOL" class="ol-strip" style="display:none">
                <img id="dOLCover" alt="Book cover" width="64" height="96" style="display:none">
                <div class="ol-strip-txt">
                    <div id="dOLMeta"></div>
                    <a id="dOLLink" href="#" target="_blank" rel="noopener noreferrer">More on Open Library</a>
                </div>
            </div>
            <div style="display:flex;gap:12px;margin-bottom:12px">
                <div class="am-tile"><div class="k"><i class="fa fa-tag" style="color:#9c3b2e"></i> Rent</div><div id="dRate" class="v"></div></div>
                <div class="am-tile"><div class="k"><i class="fa fa-peso-sign" style="color:#9c3b2e"></i> Replacement price (if lost)</div><div id="dPrice" class="v"></div></div>
            </div>
            <p id="dStock" style="margin:0 0 22px;font-size:var(--fs-sm,0.8125rem);color:#6b5f4d"></p>
            <div style="display:flex;gap:12px">
                <button id="dCartBtn" class="am-btn am-btn-ghost" onclick="cartToggle(currentBook.id, this)"><i class="fa fa-cart-plus"></i> <span>Add to cart</span></button>
                <button id="dAdvBtn" class="am-btn" onclick="startAdvanceFlow()"><i class="fa fa-calendar-check"></i> Reserve now</button>
            </div>
            <p style="margin:14px 0 0;font-size:var(--fs-sm,0.8125rem);color:#6b5f4d;line-height:1.6">Walking in? Just ask the clerk to rent it to you — normal rentals are billed per day and paid in cash when you return the book.</p>
        </div>

        <div id="panelAdvance" class="am-panel">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:18px">
                <span style="font-size:var(--fs-base,0.875rem);color:#4a4034;font-weight:600">How many days?</span>
                <div style="display:flex;align-items:center;gap:12px">
                    <button class="am-stepbtn" onclick="changeAdvDays(-1)">&minus;</button>
                    <span id="advDays" style="min-width:48px;text-align:center;font-weight:700;font-size:var(--fs-md,1rem)">7</span>
                    <button class="am-stepbtn" id="advPlus" onclick="changeAdvDays(1)">+</button>
                </div>
            </div>
            <div class="am-sum">
                <div class="row"><span><span id="advDaysEcho">7</span> day(s) &times; <span id="advRate"></span></span><span id="advSubtotal" style="font-weight:700"></span></div>
                <div class="tot"><span>Cash due at pickup</span><span id="advTotal"></span></div>
            </div>
            <ul class="am-list">
                <li>Nothing is charged online. You pay the store clerk <strong>cash, in person</strong>, when you arrive to pick the book up.</li>
                <li>The copy is held for you now — pick it up within <strong><?= (int)PICKUP_WINDOW_DAYS ?> days</strong> or the hold is released.</li>
                <li>Your chosen days are fully prepaid: <strong>no daily rate</strong> is charged during them.</li>
                <li>Returning early? The clerk hands back the unused days in cash.</li>
                <li>Not back by the end of your time frame? You get a 1-week notice, then the book is marked <strong>missing</strong>, you owe its full price and the account is banned.</li>
            </ul>
            <button class="am-btn" onclick="confirmAdvance()"><i class="fa fa-calendar-check"></i> Reserve this schedule</button>
        </div>

        <div id="panelProcessing" class="am-panel am-center">
            <div style="font-size:var(--fs-lg,1.125rem);font-weight:700;color:#1c1712;margin-bottom:22px">Reserving your copy…</div>
            <div style="font-size:var(--fs-sm,0.8125rem);color:#8a7d68;margin-top:8px">Please wait — do not close this window.</div>
        </div>

        <div id="panelSuccess" class="am-panel am-center">
            <div style="width:64px;height:64px;border-radius:50%;background:#1c1712;color:#b6883f;font-size:var(--fs-2xl,1.75rem);display:flex;align-items:center;justify-content:center;margin:0 auto 18px"><i class="fa fa-check"></i></div>
            <div style="font-size:var(--fs-xl,1.375rem);font-weight:700;color:#1c1712;margin-bottom:10px">Reservation Confirmed!</div>
            <p id="successMsg" style="margin:0 0 26px;font-size:var(--fs-base,0.875rem);color:#6b5f4d;line-height:1.7;max-width:460px"></p>
            <button class="am-btn" onclick="closeActionModal()">Done</button>
        </div>

        </div>
    </div>
</div>
<div id="rentToast" style="display:none;position:fixed;bottom:30px;right:30px;background:#9c3b2e;color:white;padding:14px 22px;border-radius:0;font-weight:600;font-size:var(--fs-base,0.875rem);box-shadow:0 8px 24px rgba(0,0,0,.25);z-index:99999;animation:slideInRight .3s ease">
    <i class="fa fa-check-circle"></i> <span id="rentToastMsg"></span>
</div>
<style>
@keyframes slideInRight { from{opacity:0;transform:translateX(40px)} to{opacity:1;transform:translateX(0)} }
</style>
<?php endif; ?>

<script>
function showBkTab(name) {
    document.querySelectorAll('.bk-pane').forEach(p => p.classList.toggle('on', p.dataset.pane === name));
    document.querySelectorAll('#bkTabs button').forEach(b => b.classList.toggle('on', b.dataset.tab === name));
    try { sessionStorage.setItem('bkTab', name); } catch (e) {}
}
(function () {
    if (!document.getElementById('bkTabs')) return;
    let t = 'books'; try { t = sessionStorage.getItem('bkTab') || 'books'; } catch (e) {}
    if (!document.querySelector('.bk-pane[data-pane="' + t + '"]')) t = 'books';
    showBkTab(t);
})();

function toggleForm(id) {
    const row = document.getElementById(id);
    if (!row) return;
    const q = n => { const e = row.querySelector('[name="' + n + '"]'); return e ? e.value : ''; };
    let meta;
    if (id.indexOf('book-edit-') === 0)      meta = { wide: true, kicker: 'Edit Book', icon: 'fa-book', title: q('title'), sub: q('author') ? 'by ' + q('author') : '' };
    else if (id.indexOf('cat-edit-') === 0)  meta = { wide: true, kicker: 'Edit Category', icon: 'fa-tags', title: q('category_name'), sub: '' };
    else                                     meta = { wide: true, kicker: 'Edit Mood', icon: 'fa-smile', title: q('mood_name'), sub: '' };
    loEditToggle(row, meta);
}
setTimeout(() => {
    document.querySelectorAll('.message').forEach(m => m.style.display = 'none');
}, 7000);


    function filterBookList(inputEl, boxEl) {
        const q = inputEl.value.toLowerCase();
        (typeof boxEl === 'string' ? document.getElementById(boxEl) : boxEl)
            .querySelectorAll('.book-item').forEach(item => {
                item.style.display = item.textContent.toLowerCase().includes(q) ? '' : 'none';
            });
    }
    const bookMoodMap  = <?= json_encode($book_moods_map) ?>;
    const bookCatMap   = {};
    <?php if ($books_result) { $books_result->data_seek(0); while ($b = $books_result->fetch_assoc()): ?>
    bookCatMap[<?= $b['book_id'] ?>] = <?= $b['category_id'] ?? 'null' ?>;
    <?php endwhile; $books_result->data_seek(0); } ?>

    function applyBrowseFilter() {
        const selMood = document.getElementById('filterMood').value;
        const selCat  = document.getElementById('filterCategory').value;
        const srch    = (document.getElementById('filterSearch')?.value || '').toLowerCase();
        const rows = document.querySelectorAll('#booksTableBody tr[data-book-id], #bookCardGrid .book-card[data-book-id]');
        let visible = 0;
        rows.forEach(row => {
            const bid  = row.getAttribute('data-book-id');
            const moodOk = !selMood || (bookMoodMap[bid] && bookMoodMap[bid].includes(parseInt(selMood)));
            const catOk  = !selCat  || bookCatMap[bid] == parseInt(selCat);
            const rowText = row.textContent.toLowerCase();
            const searchOk = !srch || rowText.includes(srch);
            const show = moodOk && catOk && searchOk;
            row.style.display = show ? '' : 'none';
            const editRow = document.getElementById('book-edit-' + bid);
            if (editRow) editRow.style.display = 'none';
            if (show) visible++;
        });
        const info = document.getElementById('browseResultsInfo');
        if (info) {
            if (selMood || selCat) {
                info.textContent = `Showing ${visible} book(s) matching your filter.`;
            } else {
                info.textContent = '';
            }
        }
    }

    function clearBrowseFilter() {
        document.getElementById('filterMood').value = '';
        document.getElementById('filterCategory').value = '';
        const s = document.getElementById('filterSearch');
        if (s) s.value = '';
        applyBrowseFilter();
    }

        (function () {
            const btn = document.getElementById('clearBookEntry');
            if (!btn) return;
            btn.addEventListener('click', () => {
                const f = document.getElementById('addBookForm');
                const dirty = Array.from(f.elements).some(el =>
                    (el.type === 'checkbox' ? el.checked : (el.type !== 'submit' && el.type !== 'button' && el.value !== '' && el.value !== el.defaultValue)));
                if (dirty && !confirm('Clear everything typed in this form?')) return;
                f.reset();
                const q = document.getElementById('olQuery'), r = document.getElementById('olResults'), m = document.getElementById('olMsg');
                if (q) q.value = '';
                if (r) r.innerHTML = '';
                if (m) { m.textContent = 'Form cleared.'; m.className = 'ol-msg ok'; }
                const t = f.querySelector('[name=title]'); if (t) t.focus();
            });
        })();
    const OL_CAT_STOP = new Set(['fiction','general','books','book']);
    function olSay(el, text, cls) { el.textContent = text; el.className = 'ol-msg' + (cls ? ' ' + cls : ''); }
    async function olCall(qs) {
        const r = await fetch('book_lookup.php?' + qs, { cache: 'no-store' });
        let j = null; try { j = await r.json(); } catch (e) {}
        if (!j) throw new Error('bad response');
        return j;
    }
    (function adminAutofill() {
        const box = document.getElementById('olBox'); if (!box) return;
        const q = document.getElementById('olQuery'), msg = document.getElementById('olMsg'), list = document.getElementById('olResults');
        const form = document.getElementById('addBookForm');
        let busy = false;
        async function search() {
            const term = q.value.trim();
            if (term.length < 2) { olSay(msg, 'Type at least 2 characters.', 'err'); return; }
            if (busy) return; busy = true; list.innerHTML = ''; olSay(msg, 'Searching Open Library…');
            try {
                const j = await olCall('action=search&q=' + encodeURIComponent(term));
                if (!j.success) { olSay(msg, j.message || 'Search failed.', 'err'); }
                else if (!j.results.length) { olSay(msg, 'No books found. Try another spelling, or type the details yourself.'); }
                else {
                    olSay(msg, j.results.length + ' result(s) — click one to fill the form.' + (j.stale ? ' (offline copy)' : ''));
                    j.results.forEach(b => {
                        const btn = document.createElement('button'); btn.type = 'button'; btn.className = 'ol-item';
                        let cov;
                        if (b.cover_url) { cov = document.createElement('img'); cov.src = b.cover_url; cov.alt = ''; cov.loading = 'lazy'; cov.onerror = () => { cov.style.visibility = 'hidden'; }; }
                        else { cov = document.createElement('div'); cov.className = 'nocov'; }
                        const t = document.createElement('div');
                        const a = document.createElement('div'); a.className = 't'; a.textContent = b.title;
                        const m = document.createElement('div'); m.className = 'm'; m.textContent = [b.author || 'Unknown author', b.year || ''].filter(Boolean).join(' · ');
                        t.append(a, m); btn.append(cov, t);
                        btn.addEventListener('click', () => pick(b));
                        list.appendChild(btn);
                    });
                }
            } catch (e) { olSay(msg, 'Could not reach Open Library right now. You can still type the details yourself.', 'err'); }
            busy = false;
        }
        async function pick(b) {
            form.elements['title'].value = b.title.slice(0, 120);
            form.elements['author'].value = (b.author || '').slice(0, 60);
            const sel = form.elements['category_id']; let hit = false;
            const subs = (b.subjects || []).map(s => s.toLowerCase());
            for (const opt of sel.options) {
                const name = opt.text.trim().toLowerCase(); if (!opt.value || name.length < 4 || OL_CAT_STOP.has(name)) continue;
                if (subs.some(s => s.includes(name) || (s.length >= 4 && name.includes(s)))) { sel.value = opt.value; hit = true; break; }
            }
            list.innerHTML = ''; olSay(msg, 'Filled in “' + b.title + '”. Fetching synopsis…', 'ok');
            try {
                const j = await olCall('action=info&title=' + encodeURIComponent(b.title) + '&author=' + encodeURIComponent(b.author || ''));
                if (j.success && j.found && j.description) form.elements['synopsis'].value = j.description.slice(0, 1000);
                olSay(msg, 'Filled from Open Library — now check it' + (hit ? '' : ', choose a category') + ', then set price, stock and moods.', 'ok');
            } catch (e) { olSay(msg, 'Title and author filled. Synopsis could not be fetched — type it yourself.', 'ok'); }
            form.elements['price'].focus();
        }
        document.getElementById('olSearch').addEventListener('click', search);
        q.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); search(); } });
        document.getElementById('olTest').addEventListener('click', async () => {
            olSay(msg, 'Testing connection…');
            try { const j = await olCall('action=status'); olSay(msg, j.message, j.success ? 'ok' : 'err'); }
            catch (e) { olSay(msg, 'Test failed — MoodOut could not run the check.', 'err'); }
        });
    })();

    <?php if ($role === 'user'): ?>
    let currentBook = null;

    const rentedBookIds = new Set(<?= json_encode($role === 'user' ? user_rented_book_ids($conn, $user_id) : []) ?>);
    const reservedBookIds = new Set(<?php
        $__res = [];
        if ($role === 'user') { $__q = $conn->query("SELECT book_id FROM reservations WHERE user_id = " . (int)$user_id . " AND type = 'rent' AND status = 'pending_pickup'"); if ($__q) while ($__r = $__q->fetch_row()) $__res[] = (int)$__r[0]; }
        echo json_encode($__res); ?>);

    function openCardModal(el) {
        const d = el.dataset;
        openActionModal(parseInt(d.bookId), d.title, d.author, d.synopsis, d.category, d.moods, parseInt(d.stock), d.rate, d.price);
    }

    function applyStockToCard(card, stock) {
        if (parseInt(card.dataset.stock) === stock && card.classList.contains('sold-out') === (stock <= 0)) return;
        card.dataset.stock = stock;
        const st = card.querySelector('.bc-stock');
        const wait = card.querySelector('.bc-wait');
        const acts = card.querySelector('.bc-actions');
        const grid = card.parentElement;
        if (stock <= 0) {
            card.classList.add('sold-out');
            card.removeAttribute('onclick');
            st.className = 'bc-stock out'; st.textContent = 'Sold Out';
            if (wait) wait.style.display = '';
            if (acts) acts.style.display = 'none';
            grid.appendChild(card);
        } else {
            const wasSold = card.classList.contains('sold-out');
            card.classList.remove('sold-out');
            card.setAttribute('onclick', 'openCardModal(this)');
            st.className = 'bc-stock' + (stock < 5 ? ' low' : ''); st.textContent = stock + ' in stock';
            if (wait) wait.style.display = 'none';
            if (acts) acts.style.display = '';
            if (wasSold) {
                const firstSold = grid.querySelector('.book-card.sold-out');
                if (firstSold && firstSold !== card) grid.insertBefore(card, firstSold);
            }
        }
    }
    function applyStockMap(map) {
        document.querySelectorAll('#bookCardGrid .book-card').forEach(card => {
            const s = map[card.dataset.bookId];
            if (s !== undefined) applyStockToCard(card, parseInt(s));
        });
    }
    async function pollStock() {
        if (amProcessing) return;
        try {
            const r = await fetch('manage_books.php?stock_poll=1', { cache: 'no-store' });
            const j = await r.json();
            if (j && j.stock) applyStockMap(j.stock);
        } catch (e) {}
    }
    if (document.getElementById('bookCardGrid')) {
        setInterval(pollStock, 8000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) pollStock(); });
    }

    function amGoBack() { showPanel('panelDetails'); }

    function openActionModal(bookId, title, author, synopsis, category, moods, stock, rate, price) {
        currentBook = { id: bookId, title, author, stock, rate: Number(rate), price: Number(price) };
        document.getElementById('dTitle').textContent = title;
        document.getElementById('dAuthor').textContent = author;
        document.getElementById('dSynopsis').textContent = synopsis || 'No synopsis available.';
        loadOpenLibraryInfo(title, author, !!synopsis);
        document.getElementById('dRate').textContent = '₱' + Number(rate).toFixed(2) + '/day';
        document.getElementById('dPrice').textContent = '₱' + Number(price).toFixed(2);
        const catEl = document.getElementById('dCategory');
        catEl.textContent = category ? '📚 ' + category : '';
        catEl.style.display = category ? '' : 'none';
        const moodEl = document.getElementById('dMoods');
        moodEl.textContent = moods ? '🌟 ' + moods : '';
        moodEl.style.display = moods ? '' : 'none';
        const stockEl = document.getElementById('dStock');
        const advBtn = document.getElementById('dAdvBtn'), cartBtn = document.getElementById('dCartBtn');
        const already = rentedBookIds.has(bookId);
        if (stock <= 0) {
            stockEl.textContent = '⚠️ This book is currently out of stock.';
            stockEl.style.color = '#b0392b';
        } else {
            stockEl.textContent = '✅ ' + stock + ' cop' + (stock===1?'y':'ies') + ' available' + (already ? ' · You already have this title rented or reserved (one per member).' : '');
            stockEl.style.color = '#4d7a4a';
        }
        const blocked = stock <= 0 || already;
        advBtn.disabled = blocked; advBtn.style.opacity = blocked ? '0.5' : '1';
        cartBtn.disabled = blocked; cartBtn.style.opacity = blocked ? '0.5' : '1';
        paintCartBtn(cartBtn, cartIds.has(bookId), bookId);
        showPanel('panelDetails');
        document.getElementById('actionModal').style.display = 'flex';
    }
    let amProcessing = false;
    function closeActionModal() {
        if (amProcessing) return;
        document.getElementById('actionModal').style.display = 'none';
        currentBook = null;
    }
    const PANEL_KICKERS = {
        panelDetails: 'Book Details', panelAdvance: 'Reserve · Pay Cash at Store', panelProcessing: 'Reserving', panelSuccess: 'Reserved'
    };
    function showPanel(id) {
        ['panelDetails','panelAdvance','panelProcessing','panelSuccess'].forEach(p => {
            const el = document.getElementById(p);
            el.style.display = (p === id) ? (el.classList.contains('am-center') ? 'flex' : 'block') : 'none';
        });
        document.getElementById('amKicker').textContent = PANEL_KICKERS[id] || '';
        document.getElementById('amClose').disabled = (id === 'panelProcessing');
        document.getElementById('amBack').style.display = ['panelAdvance'].includes(id) ? 'flex' : 'none';
        document.getElementById('actionBody').scrollTop = 0;
    }

    function quickReserve(card) {
        if (!card || card.classList.contains('sold-out')) return;
        const d = card.dataset, id = parseInt(d.bookId);
        openActionModal(id, d.title, d.author, d.synopsis, d.category, d.moods, parseInt(d.stock), d.rate, d.price);
        if (!rentedBookIds.has(id)) startAdvanceFlow();
    }
    function openBookById(id) {
        const card = document.querySelector('#bookCardGrid .book-card[data-book-id="' + id + '"]');
        if (card) openCardModal(card);
    }
    window.addEventListener('message', function (e) {
        if (!e.data) return;
        if (e.data.action === 'cartChanged' && !amProcessing) location.reload();
        if (e.data.action === 'openBook') { try { window.parent.__pendingBook = null; } catch (x) {} openBookById(parseInt(e.data.id)); }
    });
    (function () {
        const go = () => { let id = null; try { id = window.parent.__pendingBook; window.parent.__pendingBook = null; } catch (x) {} if (id) openBookById(parseInt(id)); };
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
    })();

    const cartIds = new Set(<?= json_encode($role === 'user' ? cart_book_ids($conn, $user_id) : []) ?>);
    function paintCartBtn(btn, inCart, bookId) {
        if (!btn) return;
        const lbl = btn.querySelector('span'), ic = btn.querySelector('i');
        if (bookId != null && rentedBookIds.has(bookId)) {
            const resv = reservedBookIds.has(bookId);
            btn.classList.remove('in-cart'); btn.classList.add('is-held');
            btn.disabled = true; btn.title = resv ? 'You have this title reserved' : 'You have already rented this title';
            if (lbl) lbl.textContent = resv ? 'Reserved' : 'Rented';
            if (ic) ic.className = 'fa ' + (resv ? 'fa-bookmark' : 'fa-book-reader');
            return;
        }
        btn.classList.remove('is-held');
        btn.classList.toggle('in-cart', inCart);
        if (lbl) lbl.textContent = inCart ? 'In cart' : 'Add to cart';
        if (ic) ic.className = 'fa ' + (inCart ? 'fa-check' : 'fa-cart-plus');
    }
    function paintAllCartBtns() {
        document.querySelectorAll('#bookCardGrid .book-card').forEach(c => {
            const id = parseInt(c.dataset.bookId);
            paintCartBtn(c.querySelector('.bc-cart'), cartIds.has(id), id);
            const rb = c.querySelector('.bc-rent');
            if (rb) { const held = rentedBookIds.has(id); rb.disabled = held; rb.classList.toggle('is-held', held); }
        });
        if (currentBook) paintCartBtn(document.getElementById('dCartBtn'), cartIds.has(currentBook.id), currentBook.id);
    }
    function tellDashboardCart(count) {
        try { window.parent.postMessage({ action: 'cartCount', count }, '*'); } catch (e) {}
    }
    async function cartToggle(bookId, btn) {
        const removing = cartIds.has(bookId);
        if (btn) btn.disabled = true;
        try {
            const r = await fetch('manage_books.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'},
                body: 'cart_op=' + (removing ? 'remove' : 'add') + '&book_id=' + bookId });
            const j = await r.json();
            if (!j.success) { showRentToast(j.message || 'Could not update your cart.', false); }
            else {
                cartIds.clear(); j.ids.forEach(i => cartIds.add(i));
                tellDashboardCart(j.count);
                showRentToast(removing ? 'Removed from your cart.' : 'Added to your cart.', true);
            }
        } catch (e) { showRentToast('Network error. Please try again.', false); }
        if (btn) btn.disabled = false;
        paintAllCartBtns();
    }
    (function(){ const go = () => { paintAllCartBtns(); tellDashboardCart(cartIds.size); }; if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go(); })();


    let olToken = 0;
    function loadOpenLibraryInfo(title, author, hasSynopsis) {
        const strip = document.getElementById('dOL'), img = document.getElementById('dOLCover');
        const meta = document.getElementById('dOLMeta'), link = document.getElementById('dOLLink');
        const mine = ++olToken; strip.style.display = 'none'; img.style.display = 'none'; img.removeAttribute('src');
        olCall('action=info&title=' + encodeURIComponent(title) + '&author=' + encodeURIComponent(author || '')).then(j => {
            if (mine !== olToken || !j.success || !j.found) return;
            const bits = [];
            if (j.year) bits.push('First published ' + j.year);
            if (j.pages) bits.push(j.pages + ' pages');
            if (j.subjects && j.subjects.length) bits.push('Topics: ' + j.subjects.join(', '));
            if (!bits.length && !j.cover_url && !j.description) return;
            meta.textContent = bits.join(' · ') || 'Book info';
            if (j.source_url) { link.href = j.source_url; link.style.display = ''; } else link.style.display = 'none';
            if (j.cover_url) { img.onerror = () => { img.style.display = 'none'; }; img.src = j.cover_url; img.style.display = ''; }
            if (!hasSynopsis && j.description) {
                document.getElementById('dSynopsis').textContent = j.description + '  (from Open Library)';
            }
            strip.style.display = 'flex';
        }).catch(() => {});
    }

    let advDays = 7;
    function startAdvanceFlow() {
        if (!currentBook) return;
        advDays = 7; updateAdv(); showPanel('panelAdvance');
    }
    function changeAdvDays(d) {
        const n = advDays + d;
        if (n < 1 || n > <?= (int)RENT_ADVANCE_MAX_DAYS ?>) return;
        advDays = n; updateAdv();
    }
    function updateAdv() {
        const t = currentBook.rate * advDays;
        document.getElementById('advDays').textContent = advDays + (advDays === 1 ? ' day' : ' days');
        document.getElementById('advDaysEcho').textContent = advDays;
        document.getElementById('advRate').textContent = '₱' + currentBook.rate.toFixed(2);
        document.getElementById('advSubtotal').textContent = '₱' + t.toFixed(2);
        document.getElementById('advTotal').textContent = '₱' + t.toFixed(2);
        const plus = document.getElementById('advPlus'), atMax = advDays >= <?= (int)RENT_ADVANCE_MAX_DAYS ?>;
        plus.textContent = atMax ? 'MAX' : '+';
        plus.disabled = atMax;
        plus.style.cssText = atMax ? 'width:auto;min-width:48px;padding:0 8px;font-size:var(--fs-xs,0.875rem);letter-spacing:1px;opacity:.55;cursor:not-allowed' : '';
    }
    async function confirmAdvance() {
        const book = currentBook, days = advDays;
        amProcessing = true; showPanel('panelProcessing');
        try {
            const r = await fetch('manage_books.php', { method: 'POST', headers: {'Content-Type':'application/x-www-form-urlencoded'},
                body: 'request_advance=1&ajax=1&book_id=' + book.id + '&days=' + days });
            const j = await r.json();
            amProcessing = false;
            if (!j.success) { showPanel('panelDetails'); showRentToast(j.message || 'Could not reserve.', false); pollStock(); return; }
            rentedBookIds.add(book.id); cartIds.delete(book.id); paintAllCartBtns(); tellDashboardCart(cartIds.size);
            showStockDrop(book.id, 1);
            document.dispatchEvent(new CustomEvent('book:rented', { detail: { bookId: book.id, bookTitle: book.title, username: <?php echo json_encode($username); ?>, status: 'pending_pickup', ratePerDay: j.rate_per_day, timestamp: new Date().toLocaleString() } }));
            document.getElementById('successMsg').textContent = '"' + book.title + '" is held for you for ' + days + ' day(s). Come to the store within ' + j.pickup_days + ' days and pay ₱' + j.total.toFixed(2) + ' in cash at the counter — your time frame starts at pickup. Track it under "My Rentals".';
            showPanel('panelSuccess');
        } catch (e) {
            amProcessing = false; showPanel('panelDetails'); showRentToast('Network error. Please try again.', false);
        }
    }

    function showStockDrop(bookId, qty) {
        const card = document.querySelector('#bookCardGrid .book-card[data-book-id="' + bookId + '"]');
        if (card) { applyStockToCard(card, Math.max(0, parseInt(card.dataset.stock) - qty)); return; }
        const row = document.querySelector('tr[data-book-id="' + bookId + '"]');
        if (!row) return;
        const cells = row.querySelectorAll('td');
        if (cells.length < 6) return;
        const stockCell = cells[5];
        const cur = parseInt(stockCell.querySelector('span')?.textContent ?? stockCell.textContent) || 0;
        const nw = Math.max(0, cur - qty);
        const color = nw === 0 ? '#b0392b' : nw < 5 ? '#a8702a' : '#4d7a4a';
        stockCell.innerHTML = '<span style="color:' + color + ';font-weight:bold">' + nw + '</span>';
    }

    function showRentToast(msg, success) {
        const toast = document.getElementById('rentToast');
        const msgEl = document.getElementById('rentToastMsg');
        msgEl.textContent = msg;
        toast.style.background = success ? '#9c3b2e' : '#b0392b';
        toast.style.display = 'block';
        setTimeout(() => { toast.style.display = 'none'; }, 6000);
    }

    function updateStockDisplayHandler(e) {
        showStockDrop(e.detail.bookId, 1);
        console.log('Handler 1 (updateStockDisplayHandler): stock row updated for book #' + e.detail.bookId);
    }
    function showConfirmationToastHandler(e) {
        const { bookTitle, ratePerDay } = e.detail;
        showRentToast('Reserved "' + bookTitle + '" — ₱' + Number(ratePerDay).toFixed(2) + '/day once picked up!', true);
        console.log('Handler 2 (showConfirmationToastHandler): toast displayed for "' + bookTitle + '"');
    }
    function recordActivityLogHandler(e) {
        const d = e.detail;
        console.log('Handler 3 (recordActivityLogHandler): ' + d.username + ' reserved "' + d.bookTitle +
            '" (Book ID: ' + d.bookId + ', Status: ' + d.status + ', Rate: ₱' + d.ratePerDay + '/day) at ' + d.timestamp);
    }
    document.addEventListener('book:rented', (e) => {
        console.log('Lambda handler: new rental reservation detected! 📚', e.detail);
    });
    document.addEventListener('book:rented', updateStockDisplayHandler);
    document.addEventListener('book:rented', showConfirmationToastHandler);
    document.addEventListener('book:rented', recordActivityLogHandler);
    <?php endif; ?>

    document.addEventListener('submit', function (e) {
        const f = e.target;
        if (f.dataset.submitted) { e.preventDefault(); return; }
        f.dataset.submitted = '1';
        setTimeout(() => f.querySelectorAll('button[type="submit"]').forEach(b => b.disabled = true), 0);
    });

    function applyLowStockFilter() {
        const checked = document.getElementById('lowStockFilter').checked;
        const tbody   = document.getElementById('booksTableBody');
        if (!tbody) return;
        const allRows = Array.from(tbody.querySelectorAll('tr[data-stock]'));
        allRows.forEach((row, i) => { if (row.dataset.origIdx === undefined) row.dataset.origIdx = i; });

        if (checked) {
            allRows.sort((a, b) => parseInt(a.dataset.stock) - parseInt(b.dataset.stock));
            allRows.forEach(row => tbody.appendChild(row));

            allRows.forEach(row => {
                const stock   = parseInt(row.dataset.stock);
                const bookId  = row.dataset.bookId;
                const editRow = document.getElementById('book-edit-' + bookId);
                if (stock >= 5) {
                    row.style.display = 'none';
                    if (editRow) editRow.style.display = 'none';
                } else {
                    row.style.display = '';
                }
            });
        } else {
            allRows.sort((a, b) => a.dataset.origIdx - b.dataset.origIdx);
            allRows.forEach(row => {
                tbody.appendChild(row);
                const edit = document.getElementById('book-edit-' + row.dataset.bookId);
                if (edit) tbody.appendChild(edit);
                row.style.display = '';
            });
            if (typeof applyBrowseFilter === 'function') applyBrowseFilter();
        }
    }

    window.addEventListener('message', function (e) {
        if (e.data && e.data.action === 'activateLowStock') {
            const cb = document.getElementById('lowStockFilter');
            if (cb) {
                cb.checked = true;
                applyLowStockFilter();
                const container = document.getElementById('booksTableContainer');
                if (container) container.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        if (window.location.hash === '#lowstock') {
            const cb = document.getElementById('lowStockFilter');
            if (cb) {
                cb.checked = true;
                applyLowStockFilter();
                const container = document.getElementById('booksTableContainer');
                if (container) container.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }

        const form = document.getElementById('browseFilterForm');
        if (!form) return;
        let t;
        form.querySelectorAll('select').forEach(el => el.addEventListener('change', () => form.submit()));
        form.querySelectorAll('input[type="text"]').forEach(el => {
            el.addEventListener('input', () => { clearTimeout(t); t = setTimeout(() => form.submit(), 420); });
        });
    });

</script>
</body>
</html>
