<?php
require_once __DIR__ . '/session_boot.php';
require_once "db_connect.php";
require_once __DIR__ . "/validation_helper.php";

if (!isset($_SESSION["user_id"]) || $_SESSION["role"] !== "admin") {
    header("Location: login.php");
    exit();
}

$username = $_SESSION["username"];
$role = $_SESSION["role"];

// UTF-8-safe truncation without requiring the mbstring extension (which isn't
// guaranteed to be enabled everywhere) — splits on PCRE's UTF-8 mode instead,
// so a multi-byte character (like ₱) never gets cut in half mid-byte.
function utf8_truncate($str, $maxChars) {
    $chars = preg_split('//u', $str, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) {
        return strlen($str) > $maxChars ? substr($str, 0, $maxChars) . '...' : $str;
    }
    return count($chars) > $maxChars ? implode('', array_slice($chars, 0, $maxChars)) . '...' : $str;
}

$user_id_filter = isset($_GET["user_id"]) ? (int)$_GET["user_id"] : "";
$entity_filter = isset($_GET["entity"]) ? $_GET["entity"] : "";
$action_filter = isset($_GET["action_type"]) ? $_GET["action_type"] : "";
$date_filter = v_filter_date($_GET["date"] ?? "");

$query = "
    SELECT h.history_id, h.user_id, u.username, h.action_type, h.entity, h.entity_id, h.details, h.timestamp
    FROM history h
    LEFT JOIN users u ON h.user_id = u.user_id
    WHERE 1=1";
$params = [];
$types = "";

if ($user_id_filter) {
    $query .= " AND h.user_id = ?";
    $params[] = $user_id_filter;
    $types .= "i";
}
if ($entity_filter) {
    $query .= " AND h.entity = ?";
    $params[] = $entity_filter;
    $types .= "s";
}
if ($action_filter) {
    $query .= " AND h.action_type = ?";
    $params[] = $action_filter;
    $types .= "s";
}
if ($date_filter) {
    $query .= " AND DATE(h.timestamp) = ?";
    $params[] = $date_filter;
    $types .= "s";
}

$query .= " ORDER BY h.timestamp DESC";
$stmt = $conn->prepare($query);
if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$history_result = $stmt->get_result();

$total_count = $history_result->num_rows;

$users_query = "SELECT user_id, username FROM users ORDER BY username";
$users_result = $conn->query($users_query);

$action_stats_query = "
    SELECT action_type, COUNT(*) as count 
    FROM history 
    WHERE DATE(timestamp) = CURDATE() 
    GROUP BY action_type";
$action_stats_result = $conn->query($action_stats_query);
$today_actions = 0;
while ($stat = $action_stats_result->fetch_assoc()) {
    $today_actions += $stat['count'];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>View History</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        body {
            font-family:'IBM Plex Sans', sans-serif;
            margin: 0;
            background: #f1e8d6;
            color: #241d15;
            padding: 20px;
        }
        .container {
            max-width: 1920px;
            margin: 0 auto;
        }
        .header {
            margin-bottom: 30px;
        }
        .header h2 {
            color: #1c1712;
            margin-bottom: 10px;
        }
        .role-badge {
            background: #9c3b2e;
            color: white;
            padding: 4px 12px;
            border-radius: 0;
            font-size: var(--fs-base,0.875rem);
            display: inline-block;
        }
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: #f7f1e3;
            padding: 20px;
            border-radius: 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            text-align: center;
        }
        .stat-number {
            font-size: 2em;
            font-weight: bold;
            color: #9c3b2e;
            margin: 10px 0;
        }
        .stat-label {
            color: #6b5f4d;
            font-size: var(--fs-base,0.875rem);
        }
        .filter-container, .history-table {
            background: #f7f1e3;
            padding: 25px;
            border-radius: 0;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
            margin-bottom: 25px;
        }
        .filter-container h3, .history-table h3 {
            margin-top: 0;
            color: #1c1712;
            border-bottom: 2px solid #f1e8d6;
            padding-bottom: 10px;
        }
        .filter-form {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            align-items: end;
        }
        .form-group {
            display: flex;
            flex-direction: column;
        }
        .form-group label {
            margin-bottom: 5px;
            font-weight: bold;
            color: #4a4034;
            font-size: var(--fs-base,0.875rem);
        }
        .filter-container select, .filter-container input {
            padding: 10px;
            border: 1px solid #d8c9a8;
            border-radius: 0;
            font-size: var(--fs-base,0.875rem);
        }
        .filter-container select:focus, .filter-container input:focus {
            outline: none;
            border-color: #9c3b2e;
            box-shadow: 0 0 5px rgba(156,59,46, 0.3);
        }
        .btn {
            padding: 10px 20px;
            border: none;
            border-radius: 0;
            cursor: pointer;
            font-size: var(--fs-base,0.875rem);
            transition: all 0.3s;
        }
        .btn-primary {
            background: #9c3b2e;
            color: white;
        }
        .btn-primary:hover {
            background: #7a2c22;
        }
        .btn-secondary {
            background: #8a7d68;
            color: white;
        }
        .btn-secondary:hover {
            background: #6b5f4d;
        }
        .btn-group {
            display: flex;
            gap: 10px;
            margin-top: 10px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
        }
        table th, table td {
            padding: 12px 15px;
            text-align: left;
            border-bottom: 1px solid #e3d6b8;
        }
        table th {
            background: #2a2116;
            color: white;
            font-weight: 600;
            position: sticky;
            top: 0;
        }
        table tr:hover {
            background: #f1e8d6;
        }
        .action-badge {
            padding: 4px 8px;
            border-radius: 0;
            font-size: var(--fs-xs,0.75rem);
            font-weight: bold;
        }
        .action-insert { background: #e0e8d2; color: #3d5f39; }
        .action-update { background: #efe0b8; color: #7a5a1c; }
        .action-delete { background: #efd5cf; color: #7a2c22; }
        .action-login { background: #e8dcc0; color: #7a2c22; }
        .action-logout { background: #d8c9a8; color: #383d41; }
        .action-rent { background: #e8dcc0; color: #7a2c22; }
        .action-sale { background: #e0e8d2; color: #3d5f39; }
        .entity-badge {
            padding: 4px 8px;
            border-radius: 0;
            font-size: var(--fs-xs,0.75rem);
            background: #e8dcc0;
            color: #495057;
        }
        .empty-state {
            text-align: center;
            padding: 40px;
            color: #6b5f4d;
        }
        .empty-state i {
            font-size: 3em;
            margin-bottom: 15px;
            color: #b8aa8c;
        }
        .pagination {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 20px;
            padding: 15px 0;
            border-top: 1px solid #e3d6b8;
        }
        .export-btn {
            background: #4d7a4a;
            color: white;
            padding: 8px 15px;
            border: none;
            border-radius: 0;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: var(--fs-base,0.875rem);
        }
        .export-btn:hover {
            background: #3d6339;
        }
        .timestamp {
            font-size: var(--fs-xs,0.75rem);
            color: #6b5f4d;
        }
        .user-cell {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .system-user {
            color: #6b5f4d;
            font-style: italic;
        }
    </style>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=IBM+Plex+Sans:wght@400;500;600;700&family=Newsreader:ital,opsz,wght@0,6..72,400;0,6..72,500;0,6..72,600;1,6..72,500;1,6..72,600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="localon.css">
<script>window.LO_LIVE = 'history';</script>
<script src="localon.js" defer></script>
</head>
<body>
    <div class="container">
        <div class="page-head">
            <h2 class="page-title"><i class="fa fa-history"></i> Activity History</h2>
            <div class="page-actions">
                <span class="role-badge"><?php echo htmlspecialchars($role); ?></span>
                <button type="button" class="page-back" onclick="window.parent.showContent('dashboard')"><i class="fas fa-arrow-left"></i> Back</button>
            </div>
        </div>


        <div class="stats-grid">
            <div class="stat-card">
                <i class="fa fa-database fa-2x" style="color: #9c3b2e;"></i>
                <div class="stat-number"><?php echo $total_count; ?></div>
                <div class="stat-label">Total Logs</div>
            </div>
            <div class="stat-card">
                <i class="fa fa-calendar-day fa-2x" style="color: #b6883f;"></i>
                <div class="stat-number"><?php echo $today_actions; ?></div>
                <div class="stat-label">Today's Actions</div>
            </div>
            <div class="stat-card">
                <i class="fa fa-users fa-2x" style="color: #b0392b;"></i>
                <div class="stat-number"><?php echo $users_result->num_rows; ?></div>
                <div class="stat-label">Total Users</div>
            </div>
            <div class="stat-card">
                <i class="fa fa-filter fa-2x" style="color: #b6883f;"></i>
                <div class="stat-number">
                    <?php 
                    $active_filters = 0;
                    if ($user_id_filter) $active_filters++;
                    if ($entity_filter) $active_filters++;
                    if ($action_filter) $active_filters++;
                    if ($date_filter) $active_filters++;
                    echo $active_filters;
                    ?>
                </div>
                <div class="stat-label">Active Filters</div>
            </div>
        </div>

        <div class="joined-card">
        <div class="filter-container joined-top">
            <h3><i class="fa fa-filter"></i> Filter History</h3>
            <form method="GET" class="filter-form">
                <div class="form-group">
                    <label for="user_id">User</label>
                    <select id="user_id" name="user_id">
                        <option value="">All Users</option>
                        <?php 
                        $users_result->data_seek(0);
                        while ($user = $users_result->fetch_assoc()) { ?>
                            <option value="<?php echo $user['user_id']; ?>" <?php echo $user_id_filter == $user['user_id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($user['username']); ?>
                            </option>
                        <?php } ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label for="entity">Entity</label>
                    <select id="entity" name="entity">
                        <option value="">All Entities</option>
                        <?php
                        $entities = ['Books', 'BookCategories', 'Users', 'Rentals', 'Sales'];
                        foreach ($entities as $entity) {
                            $selected = $entity_filter === $entity ? 'selected' : '';
                            echo "<option value='$entity' $selected>$entity</option>";
                        }
                        ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label for="action_type">Action Type</label>
                    <select id="action_type" name="action_type">
                        <option value="">All Actions</option>
                        <?php
                        $actions = ['INSERT', 'UPDATE', 'DELETE', 'LOGIN', 'LOGOUT', 'RENT', 'SALE'];
                        foreach ($actions as $action) {
                            $selected = $action_filter === $action ? 'selected' : '';
                            echo "<option value='$action' $selected>$action</option>";
                        }
                        ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label for="date">Date</label>
                    <input type="date" id="date" name="date" value="<?php echo htmlspecialchars($date_filter); ?>">
                </div>
                
                <div class="form-group">
                    <div class="btn-group">
                        <button type="submit" class="btn btn-primary">
                            <i class="fa fa-search"></i> Apply Filters
                        </button>
                        <a href="view_history.php" class="btn btn-secondary">
                            <i class="fa fa-refresh"></i> Clear
                        </a>
                    </div>
                </div>
            </form>
        </div>

        <div class="history-table joined-bottom">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                <h3><i class="fa fa-list"></i> History Log</h3>
                <a href="#" class="export-btn" onclick="exportToCSV()">
                    <i class="fa fa-download"></i> Export CSV
                </a>
            </div>
            
            <?php if ($history_result->num_rows > 0) { ?>
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>User</th>
                                <th>Action</th>
                                <th>Entity</th>
                                <th>Entity ID</th>
                                <th>Details</th>
                                <th>Timestamp</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php while ($log = $history_result->fetch_assoc()) { 
                                $action_class = 'action-' . strtolower($log['action_type']);
                            ?>
                                <tr>
                                    <td><?php echo $log['history_id']; ?></td>
                                    <td class="user-cell">
                                        <?php if ($log['user_id']) { ?>
                                            <i class="fa fa-user"></i>
                                            <?php echo htmlspecialchars($log['username']); ?>
                                        <?php } else { ?>
                                            <span class="system-user">
                                                <i class="fa fa-cog"></i> System
                                            </span>
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <span class="action-badge <?php echo $action_class; ?>">
                                            <?php echo htmlspecialchars($log['action_type']); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span class="entity-badge">
                                            <?php echo htmlspecialchars($log['entity']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $log['entity_id'] ?: 'N/A'; ?></td>
                                    <td title="<?php echo htmlspecialchars($log['details']); ?>">
                                        <?php
                                        // Truncate the RAW string first, then escape — escaping first and
                                        // truncating after can cut an HTML entity in half (e.g. "&#039;")
                                        // and silently break the cell's rendering.
                                        echo htmlspecialchars(utf8_truncate($log['details'], 50));
                                        ?>
                                    </td>
                                    <td class="timestamp">
                                        <?php echo date('M j, Y g:i A', strtotime($log['timestamp'])); ?>
                                    </td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                
                <div class="pagination">
                    <div>
                        Showing <strong><?php echo $total_count; ?></strong> log entries
                    </div>
                    <div>
                        <button class="btn btn-secondary" onclick="scrollToTop()">
                            <i class="fa fa-arrow-up"></i> Back to Top
                        </button>
                    </div>
                </div>
            <?php } else { ?>
                <div class="empty-state">
                    <i class="fa fa-history"></i>
                    <p>No history logs found matching your criteria.</p>
                    <?php if ($user_id_filter || $entity_filter || $action_filter || $date_filter) { ?>
                        <a href="view_history.php" class="btn btn-primary" style="margin-top: 10px;">
                            <i class="fa fa-refresh"></i> Clear Filters
                        </a>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>
        </div>
    </div>

    <script>
        function scrollToTop() {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        function exportToCSV() {
            let csv = [];
            let rows = document.querySelectorAll("table tr");
            
            for (let i = 0; i < rows.length; i++) {
                let row = [], cols = rows[i].querySelectorAll("td, th");
                
                for (let j = 0; j < cols.length; j++) {
                    let text = cols[j].innerText.replace(/,/g, ';');
                    row.push(text);
                }
                
                csv.push(row.join(","));        
            }

            let csvFile = new Blob([csv.join("\n")], {type: "text/csv"});
            let downloadLink = document.createElement("a");
            downloadLink.download = "history_log_<?php echo date('Y-m-d'); ?>.csv";
            downloadLink.href = window.URL.createObjectURL(csvFile);
            downloadLink.style.display = "none";
            document.body.appendChild(downloadLink);
            downloadLink.click();
            document.body.removeChild(downloadLink);
            
            alert('CSV export started!');
        }

        setTimeout(function() {
            if (!document.hidden) {
                window.location.reload();
            }
        }, 30000);

        document.addEventListener('DOMContentLoaded', function() {
            const activeFilters = <?php echo $active_filters; ?>;
            if (activeFilters > 0) {
                document.title = `(${activeFilters}) View History - Motivational Library`;
            }
        });
    </script>
</body>
</html>