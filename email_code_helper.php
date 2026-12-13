<?php
// 6-digit e-mail codes for sign-up (purpose 'register') and password reset (purpose 'reset'); a code only works for its own purpose.
// Stored only as salted SHA-256 hashes. Single use, 10-minute expiry, 5 wrong tries, rate-limited per address and per IP.
// No fallback shows a code on screen: if the e-mail can't be sent, no code is issued.
require_once __DIR__ . '/mail_helper.php';

const EMAILCODE_TTL        = 600;
const EMAILCODE_MAX_TRY    = 5;
const EMAILCODE_COOLDOWN   = 60;
const EMAILCODE_PER_HOUR   = 5;
const EMAILCODE_IP_PER_HR  = 15;
const EMAILCODE_DIGITS     = 6;

const EMAILCODE_SEND_FAILED_PUBLIC = 'We could not send the e-mail right now. Please try again in a few minutes, or ask the store staff for help.';

function emailcode_ensure_table($conn) {
    static $done = false;
    if ($done) return;
    $conn->query("CREATE TABLE IF NOT EXISTS `email_verifications` (
        `verification_id` INT(11)      NOT NULL AUTO_INCREMENT,
        `purpose`         VARCHAR(20)  NOT NULL,
        `email`           VARCHAR(100) NOT NULL,
        `code_hash`       CHAR(64)     NOT NULL,
        `salt`            CHAR(16)     NOT NULL,
        `attempts`        TINYINT      NOT NULL DEFAULT 0,
        `expires_at`      DATETIME     NOT NULL,
        `used_at`         DATETIME     DEFAULT NULL,
        `ip_address`      VARCHAR(45)  DEFAULT NULL,
        `created_at`      DATETIME     NOT NULL,
        PRIMARY KEY (`verification_id`),
        KEY `idx_ev_lookup` (`purpose`, `email`, `created_at`),
        KEY `idx_ev_ip`     (`ip_address`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $done = true;
}

function emailcode_ip() { return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }   // never trust forwarded headers here

function emailcode_log($conn, $event, $message) {
    try {
        $ip = emailcode_ip(); $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);
        $st = $conn->prepare("INSERT INTO system_logs (event_type, event_message, ip_address, user_agent) VALUES (?, ?, ?, ?)");
        if ($st) { $message = mail_scrub($message);   // never record passwords, codes or long secrets
        $st->bind_param('ssss', $event, $message, $ip, $ua); $st->execute(); }
    } catch (Throwable $e) { error_log('emailcode_log: ' . $e->getMessage()); }
}

/** Returns [sent, message for the visitor, reason]; reason is sent, cooldown, limit, failed or unregistered. */
function emailcode_issue($conn, $purpose, $email, $subject, $heading, $intro, $username = '') {
    emailcode_ensure_table($conn);
    $email = strtolower(trim($email)); $now = time(); $ip = emailcode_ip();
    // Only the sign-up code may go to an address without an account.
    if ($purpose !== 'register' && !mail_recipient_is_registered($conn, $email)) return [false, EMAILCODE_SEND_FAILED_PUBLIC, 'unregistered'];
    $fmt = function ($t) { return date('Y-m-d H:i:s', $t); };

    $q = $conn->prepare("SELECT created_at FROM email_verifications WHERE purpose = ? AND email = ? AND created_at > ? ORDER BY created_at DESC");
    $since = $fmt($now - 3600); $q->bind_param('sss', $purpose, $email, $since); $q->execute();
    $res = $q->get_result(); $recent = []; while ($r = $res->fetch_assoc()) $recent[] = strtotime($r['created_at']); $q->close();
    if ($recent && $now - $recent[0] < EMAILCODE_COOLDOWN)
        return [false, 'A code was just sent. Please wait ' . (EMAILCODE_COOLDOWN - ($now - $recent[0])) . ' seconds before asking for another one.', 'cooldown'];
    if (count($recent) >= EMAILCODE_PER_HOUR)
        return [false, 'Too many codes were requested for this e-mail. Please try again in an hour.', 'limit'];
    $q = $conn->prepare("SELECT COUNT(*) AS c FROM email_verifications WHERE ip_address = ? AND created_at > ?");
    $q->bind_param('ss', $ip, $since); $q->execute(); $c = (int)($q->get_result()->fetch_assoc()['c'] ?? 0); $q->close();
    if ($c >= EMAILCODE_IP_PER_HR)
        return [false, 'Too many codes were requested from this device. Please try again later.', 'limit'];

    $code = str_pad((string)random_int(0, 10 ** EMAILCODE_DIGITS - 1), EMAILCODE_DIGITS, '0', STR_PAD_LEFT);
    $salt = bin2hex(random_bytes(8)); $hash = hash('sha256', $salt . $code);
    $exp = $fmt($now + EMAILCODE_TTL); $created = $fmt($now);
    $ins = $conn->prepare("INSERT INTO email_verifications (purpose, email, code_hash, salt, expires_at, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $ins->bind_param('sssssss', $purpose, $email, $hash, $salt, $exp, $ip, $created);
    if (!$ins->execute()) { emailcode_log($conn, 'EMAIL_ERROR', "Could not store a $purpose verification code (database error)."); return [false, EMAILCODE_SEND_FAILED_PUBLIC, 'failed']; }
    $id = (int)$ins->insert_id; $ins->close();

    $mins = EMAILCODE_TTL / 60;
    $hello = $username !== '' ? 'Hello ' . $username . ',' : 'Hello,';
    $l_code  = 'Your code:';
    $l_once  = "This code can be used once and expires in $mins minutes.";
    $l_share = 'Never share this code with anyone. Local-On Bookstore staff will never ask for it. If you did not request it, you can ignore this e-mail and nothing will change.';
    $html = mail_wrap($heading,
        '<p style="margin:0 0 12px">' . htmlspecialchars($hello) . '</p>'
      . '<p style="margin:0 0 12px">' . htmlspecialchars($intro) . '</p>'
      . '<p style="margin:0 0 6px">' . $l_code . '</p>'
      . '<p style="margin:0 0 20px;padding:14px 0;text-align:center;font-family:Consolas,Menlo,monospace;font-size:32px;font-weight:bold;letter-spacing:8px;background:#fbf6e9;border:1px dashed #b6883f">' . $code . '</p>'
      . '<p style="margin:0 0 8px">' . htmlspecialchars($l_once) . '</p>'
      . '<p style="margin:0;color:#6b5f4d;font-size:13px">' . htmlspecialchars($l_share) . '</p>');
    $text = mail_text($heading, [$hello, $intro, "$l_code $code", $l_once, $l_share]);
    [$ok, $why] = send_mail($email, $subject, $html, $text, $purpose === 'register' ? 'registration' : $conn);
    if (!$ok) {
        $d = $conn->prepare("DELETE FROM email_verifications WHERE verification_id = ?"); $d->bind_param('i', $id); $d->execute(); $d->close();
        emailcode_log($conn, 'EMAIL_SEND_FAILED', "$purpose code e-mail to $email was NOT delivered: $why");
        return [false, EMAILCODE_SEND_FAILED_PUBLIC, 'failed'];
    }
    $u = $conn->prepare("UPDATE email_verifications SET used_at = ? WHERE purpose = ? AND email = ? AND used_at IS NULL AND verification_id <> ?");
    $u->bind_param('sssi', $created, $purpose, $email, $id); $u->execute(); $u->close();
    emailcode_log($conn, 'EMAIL_SENT', "$purpose code e-mail accepted by the mail server for $email");
    return [true, 'Code sent.', 'sent'];
}

function emailcode_verify($conn, $purpose, $email, $entered) {
    emailcode_ensure_table($conn);
    $email = strtolower(trim($email)); $now = time(); $fmt = date('Y-m-d H:i:s', $now);
    $entered = preg_replace('/\D/', '', (string)$entered);
    if (strlen($entered) !== EMAILCODE_DIGITS) return 'Enter the ' . EMAILCODE_DIGITS . '-digit code from the e-mail.';

    $q = $conn->prepare("SELECT verification_id, code_hash, salt, attempts, expires_at, used_at FROM email_verifications WHERE purpose = ? AND email = ? ORDER BY verification_id DESC LIMIT 1");
    $q->bind_param('ss', $purpose, $email); $q->execute();
    $row = $q->get_result()->fetch_assoc(); $q->close();
    if (!$row) return 'There is no active code. Please ask for a new one.';
    $id = (int)$row['verification_id'];
    if ($row['used_at'] !== null) return 'That code was already used or replaced. Please ask for a new one.';
    if (strtotime($row['expires_at']) < $now) {
        $u = $conn->prepare("UPDATE email_verifications SET used_at = ? WHERE verification_id = ?"); $u->bind_param('si', $fmt, $id); $u->execute(); $u->close();
        return 'That code has expired. Please ask for a new one.';
    }
    if ((int)$row['attempts'] >= EMAILCODE_MAX_TRY) return 'Too many wrong tries. Please ask for a new code.';

    if (!hash_equals($row['code_hash'], hash('sha256', $row['salt'] . $entered))) {
        $u = $conn->prepare("UPDATE email_verifications SET attempts = attempts + 1 WHERE verification_id = ?"); $u->bind_param('i', $id); $u->execute(); $u->close();
        $left = EMAILCODE_MAX_TRY - (int)$row['attempts'] - 1;
        return $left <= 0 ? 'Too many wrong tries. Please ask for a new code.'
                          : "That code is not right. $left " . ($left === 1 ? 'try' : 'tries') . ' left.';
    }
    // correct — burn it (the WHERE used_at IS NULL makes two simultaneous submissions succeed only once)
    $u = $conn->prepare("UPDATE email_verifications SET used_at = ? WHERE verification_id = ? AND used_at IS NULL");
    $u->bind_param('si', $fmt, $id); $u->execute(); $won = $u->affected_rows; $u->close();
    return $won === 1 ? null : 'That code was already used. Please ask for a new one.';
}

function emailcode_cancel($conn, $purpose, $email) {
    emailcode_ensure_table($conn);
    $now = date('Y-m-d H:i:s'); $email = strtolower(trim($email));
    $u = $conn->prepare("UPDATE email_verifications SET used_at = ? WHERE purpose = ? AND email = ? AND used_at IS NULL");
    $u->bind_param('sss', $now, $purpose, $email); $u->execute(); $u->close();
}
