<?php
// Sign-in timeout rules, enforced server side.
// An account is timed out after LOGIN_MAX_ATTEMPTS wrong passwords (minimum 20) inside a 15-minute window; a success resets the count.
// Empty submits and database/e-mail errors are not counted. While timed out, even the correct password is refused.
// A higher per-IP limit stops bots rotating usernames. Failures beyond the 5th are answered progressively slower (max 3 s).
require_once __DIR__ . '/config.php';

const LOGIN_WINDOW_SECONDS = 900;
function login_ip_limit() { return max(100, LOGIN_MAX_ATTEMPTS * 5); }

function login_lock_from_rows(array $rows, int $limit, int $window = LOGIN_WINDOW_SECONDS): int {
    $fails = [];
    foreach ($rows as $r) {
        if ($r['status'] === 'success') break;
        if ($r['n'] - $r['t'] > $window) break;
        $fails[] = $r['t'] + $window - $r['n'];
    }
    if (count($fails) < $limit) return 0;
    return max(1, $fails[$limit - 1]);
}

// Returns [secondsToWait, recentFailureCount]. Database trouble never locks anybody out.
function login_guard_state($conn, string $username, string $ip): array {
    $limit = LOGIN_MAX_ATTEMPTS; $recent = 0; $wait = 0;
    try {
        $lim = $limit + 2;
        $st = $conn->prepare("SELECT status, UNIX_TIMESTAMP(attempted_at) AS t, UNIX_TIMESTAMP(NOW()) AS n
                                FROM login_attempts WHERE username = ? ORDER BY attempted_at DESC, attempt_id DESC LIMIT $lim");
        $st->bind_param('s', $username); $st->execute();
        $rows = []; $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $rows[] = ['status' => $r['status'], 't' => (int)$r['t'], 'n' => (int)$r['n']];
        $st->close();
        $wait = login_lock_from_rows($rows, $limit);
        foreach ($rows as $r) { if ($r['status'] === 'success' || $r['n'] - $r['t'] > LOGIN_WINDOW_SECONDS) break; $recent++; }

        if ($wait === 0) {
            $ipl = login_ip_limit(); $lim2 = $ipl + 2;
            $st = $conn->prepare("SELECT status, UNIX_TIMESTAMP(attempted_at) AS t, UNIX_TIMESTAMP(NOW()) AS n
                                    FROM login_attempts WHERE ip_address = ? AND status = 'failed' ORDER BY attempted_at DESC, attempt_id DESC LIMIT $lim2");
            $st->bind_param('s', $ip); $st->execute();
            $rows = []; $res = $st->get_result();
            while ($r = $res->fetch_assoc()) $rows[] = ['status' => 'failed', 't' => (int)$r['t'], 'n' => (int)$r['n']];
            $st->close();
            $wait = login_lock_from_rows($rows, $ipl);
        }
    } catch (Throwable $e) {
        error_log('login guard: ' . $e->getMessage());
        return [0, 0];
    }
    return [$wait, $recent];
}

function login_delay_us(int $recentFailures): int {
    return (int)min(3000000, 250000 + max(0, $recentFailures - 5) * 250000);
}

// The visitor's address as the web server saw it. Forwarding headers can be forged, so they are ignored.
function login_client_ip(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}
