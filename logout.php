
<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";

if (isset($_SESSION["user_id"])) {
    $user_id = $_SESSION["user_id"];
    $username = $_SESSION["username"];

    require_once "audit_helper.php";
    audit_log($conn, $user_id, $username, 'LOGOUT', "User logged out from IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));

    $details = "User logged out: " . $username;
    $stmtHist = $conn->prepare("INSERT INTO history (user_id, action_type, entity, entity_id, details) VALUES (?, 'LOGOUT', 'Users', ?, ?)");
    $stmtHist->bind_param("iis", $user_id, $user_id, $details);
    $stmtHist->execute();
    $stmtHist->close();
}

session_unset();
session_destroy();

header("Location: login.php");
exit();
?>

