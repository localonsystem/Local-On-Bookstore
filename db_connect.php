<?php
require_once __DIR__ . '/config.php';

// CSRF defence: reject any state-changing request whose Origin/Referer is not this site.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $___src = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($___src !== '' && $___src !== 'null') {
        $___h = parse_url($___src, PHP_URL_HOST); $___p = parse_url($___src, PHP_URL_PORT);
        $___mine = $_SERVER['HTTP_HOST'] ?? '';
        $___theirs = $___h . ($___p ? ':' . $___p : '');
        if (!$___h || strcasecmp($___theirs, $___mine) !== 0) {
            http_response_code(403);
            die('Blocked: this request did not come from MoodOut (possible cross-site request).');
        }
    } elseif ($___src === 'null') {
        http_response_code(403);
        die('Blocked: this request did not come from MoodOut (possible cross-site request).');
    }
}
$servername = DB_HOST;
$username   = DB_USER;
$password   = DB_PASS;
$dbname     = DB_NAME;

require_once __DIR__ . '/db_helpers.php';
$_test = @new mysqli($servername, $username, $password);
$_db_missing = false;

if ($_test->connect_error) {
    die("MySQL server is unavailable: " . $_test->connect_error);
}

$_res = $_test->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$dbname'");
if (!$_res || $_res->num_rows === 0) {
    $_db_missing = true;
}
$_test->close();

if ($_db_missing) {
    _ml_rebuild_from_backup();
    $_SESSION['_db_auto_recovered'] = true;
}

$conn = new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

$_critical_tables = ['users', 'books', 'rentals', 'sales', 'reservations', 'audit_logs', 'login_attempts'];
$_missing_tables  = [];
foreach ($_critical_tables as $_tbl) {
    $_r = $conn->query("SHOW TABLES LIKE '$_tbl'");
    if (!$_r || $_r->num_rows === 0) $_missing_tables[] = $_tbl;
}

if (!empty($_missing_tables)) {
    $corrupt_log = __DIR__ . '/backups/corruption_events.log';
    @file_put_contents(
        $corrupt_log,
        date('Y-m-d H:i:s') . " [CORRUPTION_DETECTED] Missing tables: "
            . implode(', ', $_missing_tables)
            . " | IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
            . " | Script: " . ($_SERVER['SCRIPT_NAME'] ?? 'unknown') . "\n",
        FILE_APPEND | LOCK_EX
    );

    $missing_encoded = urlencode(implode(', ', $_missing_tables));
    if (!headers_sent()) {
        header("Location: db_corrupt.php?missing=" . $missing_encoded . "&return=" . urlencode($_SERVER['REQUEST_URI'] ?? ''));
        exit();
    }
    echo '<script>window.location.replace("db_corrupt.php?missing=' . $missing_encoded . '&return=' . urlencode($_SERVER['REQUEST_URI'] ?? '') . '");</script>';
    exit();
}

// Schema upgrades and ban enforcement run on every request, so a banned member can't reach any page.
require_once __DIR__ . '/rental_helper.php';
ensure_rental_schema($conn);
// A deleted account can't keep a live session (its records stay, but it is locked out).
if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id'])) {
    $_dq = $conn->prepare("SELECT deleted_at FROM users WHERE user_id = ?");
    if ($_dq) {
        $_dq->bind_param("i", $_SESSION['user_id']); $_dq->execute();
        $_drow = $_dq->get_result()->fetch_assoc(); $_dq->close();
        if ($_drow && !empty($_drow['deleted_at'])) {
            $_SESSION = []; 
            if (!in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['login.php', 'logout.php'], true)) { header("Location: login.php"); exit(); }
        }
    }
}
if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'user') {
    $_bq = $conn->prepare("SELECT banned_at, ban_reason FROM users WHERE user_id = ?");
    if ($_bq) {
        $_bq->bind_param("i", $_SESSION['user_id']); $_bq->execute();
        $_brow = $_bq->get_result()->fetch_assoc(); $_bq->close();
        if ($_brow && !empty($_brow['banned_at'])) {
            $_ban_uid = (int)$_SESSION['user_id']; $_ban_name = $_SESSION['username'] ?? '';
            foreach (['user_id','username','role','email','profile_picture','login_time','csrf_token'] as $_k) unset($_SESSION[$_k]);
            $_SESSION['banned_user_id'] = $_ban_uid; $_SESSION['banned_username'] = $_ban_name;
            if (!in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['banned.php', 'login.php', 'logout.php'], true)) {
                header("Location: banned.php"); exit();
            }
        }
    }
}
