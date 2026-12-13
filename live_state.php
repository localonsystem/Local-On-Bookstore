<?php
// Checksum of the requested tables, so pages can refresh when their data changes.
// Log tables are not allowed for pages that write to them on every view, or those pages would refresh forever; view_history opts in knowingly.
require_once __DIR__ . '/session_boot.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if (!isset($_SESSION['user_id'])) { echo json_encode(['v' => null]); exit(); }
require_once __DIR__ . '/db_connect.php';

$allowed = ['users','books','book_moods','book_categories','moods','sales','rentals',
            'reservations','cash_ledger','history'];
$want = array_values(array_intersect($allowed, array_filter(explode(',', $_GET['t'] ?? ''))));
if (!$want) { echo json_encode(['v' => null]); exit(); }

$parts = [];
$q = $conn->query('CHECKSUM TABLE `' . implode('`, `', $want) . '`');
if ($q) { while ($r = $q->fetch_assoc()) $parts[] = $r['Table'] . ':' . $r['Checksum']; }
echo json_encode(['v' => md5(implode('|', $parts))]);
