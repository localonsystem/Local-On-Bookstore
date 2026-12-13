<?php
// Dependency-free SMTP sender (Gmail ready). Settings come only from .env.
// send_mail($to, $subject, $html, $text, $policy) returns [bool ok, string message].
// $policy is required: a DB connection (recipient must be a registered account) or 'registration'.
require_once __DIR__ . '/config.php';

if (!function_exists('mail_config_load')) {
    // The ONLY place SMTP settings are read: the .env file (see .env.example). Nothing is hardcoded.
    function mail_config_load() {
        $user = trim((string)lo_env('SMTP_USERNAME', ''));
        $cfg = [
            'host'        => trim((string)lo_env('SMTP_HOST', 'smtp.gmail.com')),
            'port'        => (int)lo_env('SMTP_PORT', 587),
            'secure'      => strtolower(trim((string)lo_env('SMTP_SECURE', 'tls'))),
            'username'    => $user,
            'password'    => (string)lo_env('SMTP_PASSWORD', ''),
            // The sender is ALWAYS the authenticated Gmail account itself (no other address or domain is ever used)
            // and the display name is always "Local-On Bookstore".
            'from_email'  => $user,
            'from_name'   => 'Local-On Bookstore',
            'verify_peer' => !in_array(strtolower((string)lo_env('SMTP_VERIFY_PEER', 'true')), ['false', '0', 'no', 'off'], true),
        ];
        $cfg['enabled'] = empty(mail_diagnose($cfg));
        return $cfg;
    }
}
if (!function_exists('mail_diagnose')) {
    function mail_diagnose($cfg = null) {
        $cfg = $cfg ?? mail_config_load();
        $p = [];
        $placeholder = function ($v) { return $v === '' || stripos($v, 'your_') === 0 || stripos($v, 'yourstore') === 0 || stripos($v, 'xxxx') === 0; };
        if ($placeholder($cfg['username'])) $p[] = 'SMTP_USERNAME in the .env file is empty or still the placeholder (put the Gmail address that will send the e-mails).';
        elseif (!filter_var($cfg['username'], FILTER_VALIDATE_EMAIL)) $p[] = 'SMTP_USERNAME in the .env file is not a valid e-mail address.';
        if ($placeholder($cfg['password'])) $p[] = 'SMTP_PASSWORD in the .env file is empty or still the placeholder (put the 16-character Google App Password).';
        if ($cfg['host'] === '' || $cfg['port'] < 1) $p[] = 'SMTP_HOST / SMTP_PORT in the .env file are missing.';
        if (!in_array($cfg['secure'], ['ssl', 'tls', 'none'], true)) $p[] = "SMTP_SECURE must be 'ssl', 'tls' or 'none'.";
        if (!is_file(__DIR__ . '/.env')) array_unshift($p, 'The .env file does not exist. Copy .env.example to a new file named .env.');
        return $p;
    }
}
if (!function_exists('mail_recipient_is_registered')) {
    // True only when the address belongs to an existing account (deleted accounts have their e-mail cleared, so they never match).
    function mail_recipient_is_registered($conn, $email) {
        $email = strtolower(trim((string)$email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        try {
            $q = $conn->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
            $q->bind_param('s', $email); $q->execute();
            $found = $q->get_result()->num_rows > 0; $q->close();
            return $found;
        } catch (Throwable $e) { error_log('mail recipient check: ' . $e->getMessage()); return false; }
    }
}
if (!function_exists('mail_configured')) {
    function mail_configured() { return empty(mail_diagnose()); }
}
if (!function_exists('mail_wrap')) {
    // $preheader is ignored on purpose: hidden preview text is a spam-filter red flag.
    function mail_wrap($title, $inner, $preheader = '') {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . htmlspecialchars($title) . '</title></head>'
             . '<body style="margin:0;padding:0;background:#f3ecda">'
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3ecda"><tr><td align="center" style="padding:24px 12px">'
             . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border:1px solid #d8c9a8;font-family:Arial,Helvetica,sans-serif;color:#1c1712">'
             . '<tr><td style="background:#1c1712;color:#f3ecda;padding:18px 24px;font-size:20px;font-weight:bold;letter-spacing:1px">Local-On Bookstore</td></tr>'
             . '<tr><td style="padding:28px 24px;font-size:15px;line-height:1.6"><h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;color:#7a2c22">' . htmlspecialchars($title) . '</h1>' . $inner . '</td></tr>'
             . '<tr><td style="padding:14px 24px;border-top:1px solid #e0d5bb;font-size:12px;line-height:1.5;color:#6b5f4d">' . htmlspecialchars(MAIL_FOOTER) . '</td></tr>'
             . '</table></td></tr></table></body></html>';
    }
}
if (!defined('MAIL_FOOTER')) define('MAIL_FOOTER', 'This is an automatic message from Local-On Bookstore. Please do not reply to it.');
if (!function_exists('mail_text')) {
    function mail_text($title, array $lines) {
        return "Local-On Bookstore\n\n" . $title . "\n\n" . implode("\n\n", $lines) . "\n\n" . MAIL_FOOTER . "\n";
    }
}
if (!function_exists('mail_scrub')) {
    // Makes a text safe for the administrator log: no App Password, no 6-digit codes, no long secrets.
    function mail_scrub($t) {
        $t = (string)$t;
        $pw = (string)lo_env('SMTP_PASSWORD', '');
        foreach (array_filter([$pw, str_replace(' ', '', $pw)]) as $secret) $t = str_ireplace($secret, '[hidden]', $t);
        $t = preg_replace('/\b\d{6}\b/', '[number]', $t);
        $t = preg_replace('/[A-Za-z0-9+\/=]{24,}/', '[hidden]', $t);
        return substr($t, 0, 300);
    }
}
if (!function_exists('send_mail')) {
    function send_mail($to, $subject, $html, $text = null, $policy = null) {
        // Recipients must be registered accounts; only the sign-up code is exempt.
        if ($policy !== 'registration') {
            if (!($policy instanceof mysqli) && !(is_object($policy) && method_exists($policy, 'prepare')))
                return [false, 'Internal rule: send_mail() needs a recipient policy.'];
            if (!mail_recipient_is_registered($policy, $to))
                return [false, 'The recipient is not a registered account, so nothing was sent.'];
        }
        $cfg = mail_config_load();
        $problems = mail_diagnose($cfg);
        if ($problems) return [false, 'E-mail is not configured: ' . $problems[0]];
        $to = trim((string)$to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return [false, 'There is no valid email address on file.'];
        $subject = preg_replace('/[\r\n]+/', ' ', (string)$subject);
        $to = preg_replace('/[\r\n<>,;]+/', '', $to);

        $secure = strtolower($cfg['secure'] ?? 'ssl');
        if (($secure === 'ssl' || $secure === 'tls') && !extension_loaded('openssl'))
            return [false, 'PHP\'s openssl extension is off. In XAMPP open php.ini and enable extension=openssl, then restart Apache.'];
        $host = $cfg['host']; $port = (int)$cfg['port'];
        $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $cfg['verify_peer'] ?? true,
            'verify_peer_name' => $cfg['verify_peer'] ?? true,
            'SNI_enabled' => true, 'peer_name' => $host,
        ]]);
        $errno = 0; $errstr = '';
        $fp = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            $hint = (stripos($errstr, 'certificate') !== false || stripos($errstr, 'SSL') !== false)
                ? ' (If you are on XAMPP and this is a certificate error, set SMTP_VERIFY_PEER=false in the .env file for local testing only.)' : '';
            return [false, "Could not connect to the mail server $host:$port ($errstr)." . $hint];
        }
        stream_set_timeout($fp, 15);

        $read = function () use ($fp) {
            $out = '';
            while (($line = fgets($fp, 1024)) !== false) {
                $out .= $line;
                if (strlen($line) < 4 || $line[3] === ' ') break;
            }
            return $out;
        };
        $cmd = function ($c, $expect) use ($fp, $read) {
            if ($c !== null) fwrite($fp, $c . "\r\n");
            $r = $read();
            return [strpos($r, (string)$expect) === 0, $r];
        };
        $fail = function ($why) use ($fp) { @fwrite($fp, "QUIT\r\n"); @fclose($fp); return [false, $why]; };
        $me = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)gethostname()) ?: 'localhost';
        $ehlo = function () use ($cmd, $me) { return $cmd('EHLO ' . $me, '250'); };

        [$ok, $r] = $cmd(null, '220');                       if (!$ok) return $fail('The mail server did not greet us properly.');
        [$ok, $caps] = $ehlo();                              if (!$ok) return $fail('The mail server rejected EHLO.');
        if ($secure === 'tls') {
            [$ok, $r] = $cmd('STARTTLS', '220');             if (!$ok) return $fail('The mail server refused STARTTLS.');
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return $fail('TLS handshake failed.');
            [$ok, $caps] = $ehlo();                          if (!$ok) return $fail('EHLO after TLS was rejected.');
        }
        $pass = str_replace(' ', '', (string)$cfg['password']);
        if (stripos($caps, 'AUTH') !== false && stripos($caps, 'LOGIN') === false && stripos($caps, 'PLAIN') !== false) {
            [$ok, $r] = $cmd('AUTH PLAIN ' . base64_encode("\0" . $cfg['username'] . "\0" . $pass), '235');
            if (!$ok) return $fail('The mail server rejected the username/password (check SMTP_PASSWORD in the .env file).');
        } else {
            [$ok, $r] = $cmd('AUTH LOGIN', '334');           if (!$ok) return $fail('The mail server does not accept AUTH LOGIN.');
            [$ok, $r] = $cmd(base64_encode($cfg['username']), '334'); if (!$ok) return $fail('The mail server rejected the username.');
            [$ok, $r] = $cmd(base64_encode($pass), '235');
            if (!$ok) return $fail('Gmail rejected the login — use a 16-character App Password (not your normal password) and make sure 2-Step Verification is on.');
        }
        $from = $cfg['from_email'] ?? $cfg['username'];
        [$ok, $r] = $cmd('MAIL FROM:<' . $from . '>', '250'); if (!$ok) return $fail('The sender address was rejected.');
        [$ok, $r] = $cmd('RCPT TO:<' . $to . '>', '250');     if (!$ok) return $fail('The recipient address was rejected by the mail server.');
        [$ok, $r] = $cmd('DATA', '354');                      if (!$ok) return $fail('The mail server refused the message body.');

        $name = 'Local-On Bookstore';
        // Encoded-words are only for non-ASCII text; plain ASCII subjects stay plain (encoding them needlessly is a spam trait).
        $enc = function ($v) { return preg_match('/[^\x20-\x7E]/', $v) ? '=?UTF-8?B?' . base64_encode($v) . '?=' : $v; };
        $qp  = function ($v) { return quoted_printable_encode(str_replace(["\r\n", "\r"], "\n", $v)); };
        $headers = [
            'From: ' . $name . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . $enc($subject),
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000', // explicit UTC: independent of PHP/XAMPP time-zone settings
            // No Message-ID on purpose: the mail server (Gmail) assigns a correct one. A made-up ID would have to name a domain we do not control.
            'Auto-Submitted: auto-generated',               // RFC 3834: machine-generated notice
            'MIME-Version: 1.0',
        ];
        if ($html === null) {
            $text = (string)$text;
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: quoted-printable';
            $body = $qp($text) . "\r\n";
        } else {
            $text = $text ?? trim(html_entity_decode(strip_tags(preg_replace(['#<(head|style|title)[^>]*>.*?</\1>#is', '#<br\s*/?>#i', '#</(p|div|h1|h2|tr)>#i'], [' ', "\n", "\n\n"], $html))));
            $b = 'b' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $b . '"';
            $body  = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $qp($text) . "\r\n";
            $body .= "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $qp($html) . "\r\n";
            $body .= "--$b--\r\n";
        }
        $data = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        $data = preg_replace('/^\./m', '..', $data);        // dot-stuffing
        fwrite($fp, $data . "\r\n.\r\n");
        $r = $read();
        $sent = strpos($r, '250') === 0;
        @fwrite($fp, "QUIT\r\n"); @fclose($fp);
        return $sent ? [true, 'Email sent.'] : [false, 'The mail server did not accept the message (' . trim(substr($r, 0, 120)) . ').'];
    }
}
