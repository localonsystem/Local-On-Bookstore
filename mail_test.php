<?php
// Admin-only JSON endpoint: GET reports whether e-mail is configured, POST sends a test message.
require_once __DIR__ . '/session_boot.php';
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/audit_helper.php';
require_once __DIR__ . '/mail_helper.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (empty($_SESSION['user_id']))               { http_response_code(401); echo json_encode(['ok' => false, 'message' => 'Please sign in.']); exit; }
if (($_SESSION['role'] ?? '') !== 'admin')     { http_response_code(403); echo json_encode(['ok' => false, 'message' => 'Admins only.']); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $issues = mail_diagnose();
    echo json_encode(['ok' => true, 'configured' => !$issues, 'issues' => $issues]);
    exit;
}
if (!mail_configured()) {
    echo json_encode(['ok' => false, 'configured' => false, 'message' => 'E-mail is not set up: ' . implode(' ', mail_diagnose())]);
    exit;
}
$to = trim($_POST['to'] ?? '');
if ($to === '') {
    $q = $conn->prepare("SELECT email FROM users WHERE user_id = ?");
    $uid = (int)$_SESSION['user_id']; $q->bind_param('i', $uid); $q->execute();
    $to = (string)($q->get_result()->fetch_assoc()['email'] ?? '');
    $q->close();
}
if (!mail_recipient_is_registered($conn, $to)) {
    echo json_encode(['ok' => false, 'configured' => true, 'message' => 'Test e-mails can only go to the e-mail address of a registered account (your own admin e-mail is used when you leave the box empty).']);
    exit;
}
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['ok' => false, 'configured' => true, 'message' => 'Your admin account has no e-mail address. Type an address to send the test to.']);
    exit;
}
$hello = 'Hello ' . ($_SESSION['username'] ?? 'admin') . ',';
$l1 = 'If you can read this, Local-On Bookstore can send e-mail: verification codes, password resets and overdue notices will reach members.';
$l2 = 'Sent ' . gmdate('F j, Y, g:i A') . ' UTC.';
[$ok, $why] = send_mail($to, 'Local-On Bookstore e-mail test',
    mail_wrap('E-mail is working', '<p style="margin:0 0 12px">' . htmlspecialchars($hello) . '</p><p style="margin:0 0 12px">' . $l1 . '</p><p style="margin:0">' . $l2 . '</p>'),
    mail_text('E-mail is working', [$hello, $l1, $l2]), $conn);
audit_log($conn, $_SESSION['user_id'], $_SESSION['username'] ?? '', 'MAIL_TEST', $ok ? 'Test e-mail sent' : 'Test e-mail failed: ' . $why);
echo json_encode(['ok' => $ok, 'configured' => true, 'message' => $ok ? 'Test e-mail sent to ' . $to . '. Check the inbox (and spam folder).' : $why]);
