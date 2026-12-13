<?php
// Starts the session inside the project folder: XAMPP's default session folder (C:\xampp\tmp) is sometimes unreadable
// for the current Windows user, which causes "session_start(): open(...) failed: Permission denied".
if (session_status() === PHP_SESSION_NONE) {
    // Session cookie hardening: not readable by JavaScript, not sent on cross-site requests.
    @ini_set('session.use_only_cookies', '1');
    @session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    // Candidate folders, best first. A folder only counts if we can really
    // create AND re-open a file in it (is_writable() lies on some Windows
    // setups, which is what caused "Permission denied" on sess_* files).
    $candidates = [
        __DIR__ . DIRECTORY_SEPARATOR . 'sessions',
        rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'moodout_sessions',
    ];
    $usable = function ($dir) {
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        if (!is_dir($dir)) return false;
        $probe = $dir . DIRECTORY_SEPARATOR . 'probe_' . bin2hex(random_bytes(4));
        $ok = @file_put_contents($probe, 'x') !== false && @file_get_contents($probe) === 'x';
        @unlink($probe);
        return $ok;
    };
    $started = false;
    foreach ($candidates as $dir) {
        if (!$usable($dir)) continue;
        session_save_path($dir);
        if (@session_start()) { $started = true; break; }
        if (session_status() === PHP_SESSION_NONE) {
            session_id(bin2hex(random_bytes(16)));
            if (@session_start()) { $started = true; break; }
        }
    }
    if (!$started && session_status() === PHP_SESSION_NONE) {
        session_save_path('');
        session_id(bin2hex(random_bytes(16)));
        session_start();
    }
}


if (!function_exists('avatar_path')) {
    function avatar_path($path) {
        $default = 'assets/default-avatar.jpg';
        if (empty($path)) return $default;
        if (preg_match('#^https?://#i', $path)) return $path;
        return file_exists(__DIR__ . DIRECTORY_SEPARATOR . $path) ? $path : $default;
    }
}
