<?php
// Server-side proxy to the Open Library API; the browser never calls Open Library directly.
require_once __DIR__ . '/session_boot.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function ol_reply(array $a, int $http = 200): void { http_response_code($http); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit(); }

if (!isset($_SESSION['user_id'])) ol_reply(['success' => false, 'message' => 'Please sign in first.'], 401);
$role   = $_SESSION['role'] ?? '';
$action = $_GET['action'] ?? '';

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/audit_helper.php';
require_once __DIR__ . '/openlibrary_client.php';

// Rate limit: 40 lookups per minute per session.
$now = time();
$win = $_SESSION['ol_window'] ?? ['start' => $now, 'n' => 0];
if ($now - (int)$win['start'] >= 60) $win = ['start' => $now, 'n' => 0];
if (++$win['n'] > 40) { $_SESSION['ol_window'] = $win; ol_reply(['success' => false, 'message' => 'Too many lookups — please wait a minute.'], 429); }
$_SESSION['ol_window'] = $win;
session_write_close();   // release the session lock before the slow network call

$down = 'Open Library could not be reached right now. You can still fill in the details by hand.';

if ($action === 'search') {
    if ($role !== 'admin') ol_reply(['success' => false, 'message' => 'Admins only.'], 403);
    $q = trim((string)($_GET['q'] ?? ''));
    $len = mb_strlen($q);
    if ($len < 2 || $len > 100) ol_reply(['success' => false, 'message' => 'Type 2–100 characters to search.'], 400);
    $r = ol_search($q);
    audit_log($conn, (int)$_SESSION['user_id'], (string)($_SESSION['username'] ?? ''), 'API_BOOK_SEARCH',
              'Open Library search: "' . mb_substr($q, 0, 100) . '" → ' . ($r['ok'] ? count($r['results']) . ' result(s)' . ($r['stale'] ? ' (offline cache)' : ($r['cached'] ? ' (cache)' : '')) : 'FAILED'));
    if (!$r['ok']) ol_reply(['success' => false, 'message' => $down]);
    ol_reply(['success' => true, 'results' => $r['results'], 'cached' => $r['cached'], 'stale' => $r['stale']]);
}

if ($action === 'info') {
    $title  = trim((string)($_GET['title']  ?? ''));
    $author = trim((string)($_GET['author'] ?? ''));
    if ($title === '' || mb_strlen($title) > 255 || mb_strlen($author) > 255) ol_reply(['success' => false, 'message' => 'Invalid book.'], 400);
    $r = ol_search_title($title, $author);
    if (!$r['ok']) ol_reply(['success' => false, 'message' => 'Extra book info is unavailable right now.']);
    $m = ol_best_match($r['results'], $title);
    if (!$m) ol_reply(['success' => true, 'found' => false]);
    $desc = $m['work'] ? ol_work_description($m['work']) : '';
    ol_reply(['success' => true, 'found' => true, 'stale' => $r['stale'],
              'cover_url' => $m['cover_url'], 'year' => $m['year'], 'pages' => $m['pages'],
              'subjects' => array_slice($m['subjects'], 0, 5), 'description' => $desc,
              'source_url' => $m['work'] ? 'https://openlibrary.org/works/' . $m['work'] : null]);
}

if ($action === 'status') {
    if ($role !== 'admin') ol_reply(['success' => false, 'message' => 'Admins only.'], 403);
    $t0 = microtime(true);
    [$ok, $body, $code] = ol_http_get(OPENLIBRARY_BASE . '/search.json?' . http_build_query(['q' => 'the alchemist', 'limit' => 1, 'fields' => 'key,title']));
    $ms = (int)round((microtime(true) - $t0) * 1000);
    $valid = false;
    if ($ok) { $j = json_decode($body, true); $valid = is_array($j) && isset($j['docs']) && is_array($j['docs']); }
    audit_log($conn, (int)$_SESSION['user_id'], (string)($_SESSION['username'] ?? ''), 'API_STATUS_CHECK',
              'Open Library connection test: ' . ($ok && $valid ? "OK ({$ms} ms)" : 'FAILED (' . $body . ')'));
    ol_reply(['success' => $ok && $valid, 'ms' => $ms, 'http' => $code,
              'message' => ($ok && $valid) ? "Connected to Open Library ({$ms} ms)." : $down]);
}

ol_reply(['success' => false, 'message' => 'Unknown action.'], 400);
