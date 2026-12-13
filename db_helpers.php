<?php
// Helpers for corruption recovery and restore. Must stay free of top-level side effects (no connection checks, no redirects):
// db_corrupt.php includes it mid-restore, and db_connect.php would redirect back before the restore ran.

function _ml_rebuild_from_backup(): bool {
    $backup_dir = __DIR__ . '/backups/';
    require_once __DIR__ . '/config.php';
    $mysql_bin  = MYSQL_BIN;
    $db_host    = DB_HOST;
    $db_user    = DB_USER;
    $db_pass    = DB_PASS;
    $db_name    = DB_NAME;

    $root = @new mysqli($db_host, $db_user, $db_pass);
    if ($root->connect_error) {
        die("MySQL server is unavailable: " . $root->connect_error);
    }

    $root->query("CREATE DATABASE IF NOT EXISTS `$db_name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $root->select_db($db_name);

    $restored = false;
    if (is_dir($backup_dir)) {
        $sql_files = glob($backup_dir . '*.sql') ?: [];
        if ($sql_files) {
            $extract_ts = function(string $path): string {
                $name = basename($path, '.sql');
                if (preg_match('/(\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2})/', $name, $m)) return $m[1];
                if (preg_match('/(\d{4}-\d{2}-\d{2})/', $name, $m)) return $m[1];
                return '0000-00-00';
            };
            usort($sql_files, fn($a, $b) => strcmp($extract_ts($b), $extract_ts($a)));
            $latest = $sql_files[0];

            if (file_exists($mysql_bin)) {
                $pass_arg = $db_pass !== '' ? '-p' . escapeshellarg($db_pass) : '--password=';
                $head = file_get_contents($latest, false, null, 0, 8192);
                $self_contained = (stripos($head, 'CREATE DATABASE') !== false || stripos($head, 'DROP DATABASE') !== false);
                if ($self_contained) {
                    $cmd = '"' . $mysql_bin . '" -h ' . escapeshellarg($db_host)
                         . ' -u ' . escapeshellarg($db_user) . ' ' . $pass_arg
                         . ' < "' . $latest . '" 2>&1';
                } else {
                    $cmd = '"' . $mysql_bin . '" -h ' . escapeshellarg($db_host)
                         . ' -u ' . escapeshellarg($db_user) . ' ' . $pass_arg
                         . ' ' . escapeshellarg($db_name) . ' < "' . $latest . '" 2>&1';
                }
                exec($cmd, $out, $rc);
                $out_str = implode("\n", $out);
                $has_err = $rc !== 0 || stripos($out_str, 'error') !== false || stripos($out_str, 'access denied') !== false;
                if (!$has_err) $restored = true;
            }

            if (!$restored) {
                $sql_content = file_get_contents($latest);
                if ($sql_content !== false && strlen($sql_content) > 100) {
                    $restored = _ml_exec_sql_string($root, $sql_content);
                }
            }
        }
    }

    if (!$restored) {
        _ml_create_schema($root);
    }

    $root->close();

    $flat_log = __DIR__ . '/backups/corruption_events.log';
    @file_put_contents(
        $flat_log,
        date('Y-m-d H:i:s') . " [DATABASE_DROPPED] Full database was missing. "
            . ($restored ? "Auto-recovered from backup." : "Rebuilt empty schema.")
            . " | IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . "\n",
        FILE_APPEND | LOCK_EX
    );

    return $restored;
}

function _ml_exec_sql_string(mysqli $conn, string $sql): bool {
    $sql = str_replace("\r\n", "\n", $sql);
    $sql = str_replace("\r", "\n", $sql);
    $len = strlen($sql); $i = 0; $stmt = '';
    $in_quote = false; $in_cond = false; $escaped = false;
    $conn->query("SET FOREIGN_KEY_CHECKS = 0");
    $conn->query("SET AUTOCOMMIT = 0");

    while ($i < $len) {
        $ch = $sql[$i];
        if ($in_quote !== false) {
            if ($escaped) { $escaped = false; }
            elseif ($ch === '\\') { $escaped = true; }
            elseif ($ch === $in_quote) {
                if (isset($sql[$i + 1]) && $sql[$i + 1] === $in_quote) { $stmt .= $ch; $i++; }
                else { $in_quote = false; }
            }
            $stmt .= $ch; $i++; continue;
        }
        if ($in_cond) {
            if ($ch === '*' && isset($sql[$i + 1]) && $sql[$i + 1] === '/') {
                $stmt .= '*/'; $i += 2; $in_cond = false;
            } else { $stmt .= $ch; $i++; }
            continue;
        }
        if ($ch === '/' && isset($sql[$i + 1]) && $sql[$i + 1] === '*' && isset($sql[$i + 2]) && $sql[$i + 2] === '!') {
            $in_cond = true; $stmt .= '/*!'; $i += 3; continue;
        }
        if ($ch === '/' && isset($sql[$i + 1]) && $sql[$i + 1] === '*') {
            $end = strpos($sql, '*/', $i + 2);
            if ($end === false) break;
            $i = $end + 2; continue;
        }
        if ($ch === '-' && isset($sql[$i + 1]) && $sql[$i + 1] === '-') {
            $eol = strpos($sql, "\n", $i);
            $i = ($eol === false) ? $len : $eol + 1; continue;
        }
        if ($ch === "'" || $ch === '"') { $in_quote = $ch; $stmt .= $ch; $i++; continue; }
        if ($ch === ';') {
            $trimmed = trim($stmt);
            if ($trimmed !== '') $conn->query($trimmed);
            $stmt = ''; $i++; continue;
        }
        $stmt .= $ch; $i++;
    }
    $trimmed = trim($stmt);
    if ($trimmed !== '') $conn->query($trimmed);
    $conn->query("COMMIT");
    $conn->query("SET FOREIGN_KEY_CHECKS = 1");
    $conn->query("SET AUTOCOMMIT = 1");
    return true;
}

function _ml_create_schema(mysqli $conn): void {
    $conn->query("SET FOREIGN_KEY_CHECKS = 0");
    $ddl_statements = [
        "DROP TABLE IF EXISTS `audit_logs`",
        "DROP TABLE IF EXISTS `system_logs`",
        "DROP TABLE IF EXISTS `login_attempts`",
        "DROP TABLE IF EXISTS `history`",
        "DROP TABLE IF EXISTS `cash_ledger`",
        "DROP TABLE IF EXISTS `sales`",
        "DROP TABLE IF EXISTS `delivery_orders`",
        "DROP TABLE IF EXISTS `cart_items`",
        "DROP TABLE IF EXISTS `reservations`",
        "DROP TABLE IF EXISTS `rentals`",
        "DROP TABLE IF EXISTS `book_moods`",
        "DROP TABLE IF EXISTS `books`",
        "DROP TABLE IF EXISTS `moods`",
        "DROP TABLE IF EXISTS `book_categories`",
        "DROP TABLE IF EXISTS `users`",
        "CREATE TABLE `users` (
          `user_id` INT(11) NOT NULL AUTO_INCREMENT,
          `username` VARCHAR(100) NOT NULL,
          `password` VARCHAR(255) NOT NULL,
          `role` ENUM('admin','user') NOT NULL DEFAULT 'user',
          `email` VARCHAR(150) DEFAULT NULL,
          `surname` VARCHAR(100) DEFAULT NULL,
          `middle_name` VARCHAR(100) DEFAULT NULL,
          `last_name` VARCHAR(100) DEFAULT NULL,
          `birthday` DATE DEFAULT NULL,
          `gender` ENUM('Male','Female','Other') DEFAULT NULL,
          `profile_picture` VARCHAR(255) DEFAULT NULL,
          `agreement_accepted` TINYINT(1) NOT NULL DEFAULT 0,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`user_id`),
          UNIQUE KEY `uq_username` (`username`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `book_categories` (
          `category_id` INT(11) NOT NULL AUTO_INCREMENT,
          `category_name` VARCHAR(150) NOT NULL,
          PRIMARY KEY (`category_id`),
          UNIQUE KEY `uq_book_cat_name` (`category_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `moods` (
          `mood_id` INT(11) NOT NULL AUTO_INCREMENT,
          `mood_name` VARCHAR(100) NOT NULL,
          PRIMARY KEY (`mood_id`),
          UNIQUE KEY `uq_mood_name` (`mood_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `books` (
          `book_id` INT(11) NOT NULL AUTO_INCREMENT,
          `title` VARCHAR(255) NOT NULL,
          `author` VARCHAR(255) NOT NULL,
          `synopsis` TEXT DEFAULT NULL,
          `category_id` INT(11) DEFAULT NULL,
          `price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
          `stock` INT(11) NOT NULL DEFAULT 0,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`book_id`),
          KEY `idx_books_category` (`category_id`),
          KEY `idx_books_title` (`title`),
          CONSTRAINT `fk_books_category`
            FOREIGN KEY (`category_id`) REFERENCES `book_categories` (`category_id`)
            ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `book_moods` (
          `id` INT(11) NOT NULL AUTO_INCREMENT,
          `book_id` INT(11) NOT NULL,
          `mood_id` INT(11) NOT NULL,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uq_book_mood` (`book_id`, `mood_id`),
          CONSTRAINT `fk_bm_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`book_id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_bm_mood` FOREIGN KEY (`mood_id`) REFERENCES `moods` (`mood_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `rentals` (
          `rental_id` INT(11) NOT NULL AUTO_INCREMENT,
          `book_id` INT(11) NOT NULL,
          `user_id` INT(11) NOT NULL,
          `rate_per_day` DECIMAL(10,2) NOT NULL,
          `rent_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `return_date` DATETIME DEFAULT NULL,
          `status` ENUM('active','returned','returned_damaged') NOT NULL DEFAULT 'active',
          `amount_charged` DECIMAL(10,2) DEFAULT NULL,
          PRIMARY KEY (`rental_id`),
          CONSTRAINT `fk_rentals_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`book_id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_rentals_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `reservations` (
          `reservation_id` INT(11) NOT NULL AUTO_INCREMENT,
          `book_id` INT(11) NOT NULL,
          `user_id` INT(11) NOT NULL,
          `type` ENUM('rent','buy') NOT NULL DEFAULT 'rent',
          `quantity` INT(11) NOT NULL DEFAULT 1,
          `rate_per_day` DECIMAL(10,2) DEFAULT NULL,
          `advance_days` INT NOT NULL DEFAULT 0,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `pickup_deadline` DATETIME NOT NULL,
          `status` ENUM('pending_pickup','picked_up','cancelled','expired') NOT NULL DEFAULT 'pending_pickup',
          `picked_up_at` DATETIME DEFAULT NULL,
          PRIMARY KEY (`reservation_id`),
          CONSTRAINT `fk_reservations_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`book_id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_reservations_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `sales` (
          `sale_id` INT(11) NOT NULL AUTO_INCREMENT,
          `book_id` INT(11) NOT NULL,
          `user_id` INT(11) NOT NULL,
          `rental_id` INT(11) DEFAULT NULL,
          `quantity` INT(11) NOT NULL DEFAULT 1,
          `total_price` DECIMAL(10,2) NOT NULL,
          `type` ENUM('purchase','rental','damage') NOT NULL DEFAULT 'purchase',
          `sale_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`sale_id`),
          CONSTRAINT `fk_sales_book` FOREIGN KEY (`book_id`) REFERENCES `books` (`book_id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_sales_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
          CONSTRAINT `fk_sales_rental` FOREIGN KEY (`rental_id`) REFERENCES `rentals` (`rental_id`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `history` (
          `history_id` INT(11) NOT NULL AUTO_INCREMENT,
          `user_id` INT(11) NOT NULL,
          `action_type` VARCHAR(50) NOT NULL,
          `entity` VARCHAR(100) NOT NULL,
          `entity_id` INT(11) DEFAULT NULL,
          `details` TEXT DEFAULT NULL,
          `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`history_id`),
          CONSTRAINT `fk_history_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `login_attempts` (
          `attempt_id` INT(11) NOT NULL AUTO_INCREMENT,
          `user_id` INT(11) DEFAULT NULL,
          `username` VARCHAR(100) NOT NULL,
          `ip_address` VARCHAR(45) DEFAULT NULL,
          `status` ENUM('success','failed') NOT NULL DEFAULT 'failed',
          `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`attempt_id`),
          CONSTRAINT `fk_login_attempts_user`
            FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `system_logs` (
          `log_id` INT(11) NOT NULL AUTO_INCREMENT,
          `event_type` VARCHAR(100) NOT NULL,
          `event_message` TEXT DEFAULT NULL,
          `ip_address` VARCHAR(45) DEFAULT NULL,
          `user_agent` VARCHAR(500) DEFAULT NULL,
          `user_id` INT(11) DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`log_id`),
          CONSTRAINT `fk_system_logs_user`
            FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        "CREATE TABLE `audit_logs` (
          `log_id` INT(11) NOT NULL AUTO_INCREMENT,
          `user_id` INT(11) DEFAULT NULL,
          `username` VARCHAR(100) NOT NULL,
          `action` VARCHAR(100) NOT NULL,
          `details` TEXT DEFAULT NULL,
          `ip_address` VARCHAR(45) DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`log_id`),
          CONSTRAINT `fk_audit_logs_user`
            FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
    ];
    foreach ($ddl_statements as $sql) $conn->query($sql);
    $conn->query("SET FOREIGN_KEY_CHECKS = 1");
}
