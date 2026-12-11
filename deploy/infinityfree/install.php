<?php
/**
 * Rice Mo'To — one-time installer for InfinityFree (and similar shared hosts).
 *
 * The build script copies this file to public/install-<random key>.php. The
 * random file name is the secret: only someone who knows the URL can use it.
 * It never loads the application bootstrap, so it keeps working even when the
 * site itself shows "Temporarily unavailable".
 *
 * It can: check PHP requirements, test the database login (showing the exact
 * MySQL error), import the tables, write the server .env, and show diagnostics.
 * DELETE IT FROM THE SERVER WHEN THE SITE WORKS (there is a button for that).
 */
declare(strict_types=1);

const INSTALL_KEY = '__INSTALL_KEY__';

if (strlen(INSTALL_KEY) < 32 || str_contains(INSTALL_KEY, '__')) {
    http_response_code(404);
    exit('Not found');
}

@ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/html; charset=utf-8');

$root = dirname(__DIR__);
$envPath = $root . '/.env';
$lockPath = $root . '/var/install.lock';
$sqlPath = $root . '/database/infinityfree_import.sql';
$logPath = $root . '/var/log/php-errors.log';

session_name('ricemoto_installer');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['installer_csrf'])) {
    $_SESSION['installer_csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['installer_csrf'];

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function read_env_file(string $path): array
{
    $values = [];
    if (!is_readable($path)) {
        return $values;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim((string)preg_replace('/^\xEF\xBB\xBF/', '', $line));
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
            $value = substr($value, 1, -1);
        }
        $values[trim($key)] = $value;
    }
    return $values;
}

function env_line(string $key, string $value): string
{
    $value = str_replace(["\r", "\n"], '', $value);
    if ($value === '') {
        return $key . '=';
    }
    if (!str_contains($value, '"')) {
        return $key . '="' . $value . '"';
    }
    if (!str_contains($value, "'")) {
        return $key . "='" . $value . "'";
    }
    return $key . '=' . $value;
}

function mask(string $value): string
{
    if ($value === '') {
        return '(empty)';
    }
    $length = strlen($value);
    return $length <= 4 ? str_repeat('•', $length) : substr($value, 0, 2) . str_repeat('•', min($length - 4, 12)) . substr($value, -2) . " ({$length} chars)";
}

function connect(array $c): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['DB_HOST'], (int)($c['DB_PORT'] ?: 3306), $c['DB_NAME']);
    return new PDO($dsn, $c['DB_USER'], $c['DB_PASS'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 10,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function explain_pdo_error(PDOException $error): string
{
    $code = (int)($error->errorInfo[1] ?? 0);
    $message = $error->getMessage();
    if ($code === 1045 || str_contains($message, '1045')) {
        return 'Wrong MySQL username or password. In the InfinityFree control panel open "MySQL Databases" and copy the exact MySQL Username (if0_…) and the MySQL Password from "Account details" (this is your hosting account password, NOT your InfinityFree login password).';
    }
    if ($code === 1044 || $code === 1049 || str_contains($message, '1049') || str_contains($message, '1044')) {
        return 'The database name is wrong or the database does not exist yet. Create it under "MySQL Databases" and use the full name including the prefix, e.g. if0_12345678_ricemoto.';
    }
    if ($code === 2002 || $code === 2005 || str_contains($message, '2002') || str_contains($message, 'getaddrinfo')) {
        return 'The MySQL host name is wrong. InfinityFree does NOT use "localhost": copy the "MySQL Hostname" (e.g. sql123.infinityfree.com) from the control panel.';
    }
    return 'See the MySQL error above.';
}

/** Splits an SQL file into statements, respecting quotes and comments. */
function split_sql(string $sql): array
{
    $statements = [];
    $buffer = '';
    $quote = null;
    $length = strlen($sql);
    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $sql[$i + 1] ?? '';
        if ($quote === null) {
            if ($char === '-' && $next === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                $buffer .= "\n";
                continue;
            }
            if ($char === '#' ) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 1;
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === ';') {
                if (trim($buffer) !== '') {
                    $statements[] = trim($buffer);
                }
                $buffer = '';
                continue;
            }
        } elseif ($char === '\\' && $quote !== '`') {
            $buffer .= $char . $next;
            $i++;
            continue;
        } elseif ($char === $quote) {
            if ($next === $quote) {
                $buffer .= $char . $next;
                $i++;
                continue;
            }
            $quote = null;
        }
        $buffer .= $char;
    }
    if (trim($buffer) !== '') {
        $statements[] = trim($buffer);
    }
    return $statements;
}

$requiredTables = ['users', 'login_attempts', 'api_rate_limits', 'email_verification_limits', 'password_reset_codes',
    'store_settings', 'categories', 'menu_items', 'addons', 'ingredients', 'recipes', 'addon_recipes', 'promos',
    'orders', 'order_items', 'order_status_history', 'inventory_logs', 'delivery_proofs', 'activity_logs'];

$existing = read_env_file($envPath);
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
$detectedUrl = ($isHttps ? 'https://' : 'http://') . preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));

$fields = [
    'DB_HOST' => '', 'DB_PORT' => '3306', 'DB_NAME' => '', 'DB_USER' => '', 'DB_PASS' => '',
    'APP_URL' => $detectedUrl, 'SMTP_HOST' => 'smtp.gmail.com', 'SMTP_PORT' => '587', 'SMTP_ENCRYPTION' => 'tls',
    'SMTP_USER' => '', 'SMTP_PASS' => '', 'MAIL_FROM_ADDRESS' => '', 'MAIL_FROM_NAME' => "Rice Mo'To",
    'MAIL_REPLY_TO_ADDRESS' => '', 'MAIL_REPLY_TO_NAME' => "Rice Mo'To", 'MAIL_LOGO_URL' => '', 'UPTIME_ALERT_EMAIL' => '', 'ERROR_ALERT_EMAIL' => '',
    // Optional map providers (see DEPLOY.md). Blank = the free OpenStreetMap services.
    'ORS_API_KEY' => '', 'MAPTILER_API_KEY' => '',
    // Optional online payments with PayMongo (GCash, Maya, cards). Blank = cash only.
    'PAYMONGO_SECRET_KEY' => '', 'PAYMONGO_WEBHOOK_SECRET' => '',
    // Optional "Continue with Google" sign-in. Blank = email and password only.
    'GOOGLE_CLIENT_ID' => '', 'GOOGLE_CLIENT_SECRET' => '',
];
$form = [];
foreach ($fields as $key => $default) {
    $form[$key] = $existing[$key] ?? $default;
}

$messages = [];   // [type, html]
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
if ($action !== '' && !hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
    $messages[] = ['error', 'Your session expired. Reload the page and try again.'];
    $action = '';
}

if ($action === 'delete') {
    if (@unlink(__FILE__)) {
        session_destroy();
        exit('<!doctype html><meta charset="utf-8"><title>Installer removed</title><body style="font-family:system-ui;max-width:40rem;margin:4rem auto;padding:0 1rem"><h1>Installer deleted ✔</h1><p>This installer file has been removed from the server. <a href="/">Open the website</a>.</p>');
    }
    $messages[] = ['error', 'Could not delete this file automatically. Delete <code>htdocs/public/' . e(basename(__FILE__)) . '</code> in the InfinityFree File Manager.'];
}

if ($action === 'install') {
    foreach ($fields as $key => $default) {
        $value = trim((string)($_POST[$key] ?? ''));
        if (in_array($key, ['DB_PASS', 'SMTP_PASS', 'ORS_API_KEY', 'PAYMONGO_SECRET_KEY', 'PAYMONGO_WEBHOOK_SECRET', 'GOOGLE_CLIENT_SECRET'], true) && $value === '' && isset($existing[$key])) {
            $value = $existing[$key];   // blank password field = keep the saved one
        }
        if (in_array($key, ['ORS_API_KEY', 'MAPTILER_API_KEY', 'PAYMONGO_SECRET_KEY', 'PAYMONGO_WEBHOOK_SECRET', 'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET'], true) && strtolower($value) === 'none') {
            $value = '';   // "none" removes a saved key
        }
        if ($value === '' && in_array($key, ['DB_PORT', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_ENCRYPTION', 'MAIL_FROM_NAME', 'MAIL_REPLY_TO_NAME'], true)) {
            $value = $default;
        }
        $form[$key] = $value;
    }
    $form['SMTP_PASS'] = str_replace(' ', '', $form['SMTP_PASS']); // Gmail shows app passwords with spaces
    $form['APP_URL'] = rtrim($form['APP_URL'], '/');
    if ($form['MAIL_FROM_ADDRESS'] === '') {
        $form['MAIL_FROM_ADDRESS'] = $form['SMTP_USER'];
    }

    $problems = [];
    if ($form['DB_HOST'] === '') {
        $problems[] = 'Enter the MySQL Hostname.';
    }
    foreach (['DB_NAME' => 'database name', 'DB_USER' => 'MySQL username', 'DB_PASS' => 'MySQL password'] as $key => $label) {
        if ($form[$key] === '') {
            $problems[] = "Enter the {$label}.";
        }
    }
    foreach (['UPTIME_ALERT_EMAIL' => 'downtime alert email', 'ERROR_ALERT_EMAIL' => 'error alert email'] as $key => $label) {
        if ($form[$key] !== '' && filter_var($form[$key], FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = "The {$label} isn't a valid email address (or leave it empty).";
        }
    }
    if (strtolower($form['DB_USER']) === 'root') {
        $problems[] = 'The app refuses the MySQL "root" account. Use your if0_… username.';
    }
    if (!ctype_digit($form['DB_PORT'])) {
        $problems[] = 'The MySQL port must be a number (normally 3306).';
    }
    if (!filter_var($form['APP_URL'], FILTER_VALIDATE_URL)) {
        $problems[] = 'Enter the website address, e.g. https://yoursite.free.nf';
    }
    if ($form['PAYMONGO_SECRET_KEY'] !== '' && !preg_match('/^sk_(test|live)_[A-Za-z0-9]+$/', $form['PAYMONGO_SECRET_KEY'])) {
        $problems[] = 'The PayMongo secret key starts with sk_test_ or sk_live_ (Developers → API keys in the PayMongo dashboard).';
    }
    if ($form['PAYMONGO_WEBHOOK_SECRET'] !== '' && !preg_match('/^whsk_[A-Za-z0-9]+$/', $form['PAYMONGO_WEBHOOK_SECRET'])) {
        $problems[] = 'The PayMongo webhook secret starts with whsk_ (shown when you create the webhook).';
    }
    if ($form['GOOGLE_CLIENT_ID'] !== '' && !preg_match('/^[0-9]+-[a-z0-9]+\.apps\.googleusercontent\.com$/', $form['GOOGLE_CLIENT_ID'])) {
        $problems[] = 'The Google client ID ends with .apps.googleusercontent.com (Google Cloud Console → APIs & Services → Credentials).';
    }
    if (($form['GOOGLE_CLIENT_ID'] === '') !== ($form['GOOGLE_CLIENT_SECRET'] === '')) {
        $problems[] = 'Google sign-in needs both the client ID and the client secret (or neither).';
    }

    if ($problems) {
        $messages[] = ['error', implode('<br>', array_map('e', $problems))];
    } else {
        try {
            $pdo = connect($form);
            $messages[] = ['ok', 'Connected to MySQL ' . e((string)$pdo->query('SELECT VERSION()')->fetchColumn()) . ' as <b>' . e($form['DB_USER']) . '</b>.'];

            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            $missing = array_values(array_diff($requiredTables, $tables));
            if ($missing) {
                if (!is_readable($sqlPath)) {
                    throw new RuntimeException('database/infinityfree_import.sql is missing from the upload. Re-upload the package.');
                }
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                $count = 0;
                foreach (split_sql((string)file_get_contents($sqlPath)) as $statement) {
                    $pdo->exec($statement);
                    $count++;
                }
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
                $stillMissing = array_values(array_diff($requiredTables, $tables));
                if ($stillMissing) {
                    throw new RuntimeException('Import finished but these tables are still missing: ' . implode(', ', $stillMissing));
                }
                $messages[] = ['ok', "Imported the database ({$count} SQL statements, " . count($requiredTables) . ' tables).'];
            } else {
                $messages[] = ['ok', 'All ' . count($requiredTables) . ' tables already exist — nothing imported, your data was kept.'];
            }

            // Upgrades for databases created by an older package (safe to repeat).
            $upgrades = [
                ['users', 'rider_online', 'ALTER TABLE users ADD COLUMN rider_online TINYINT(1) NOT NULL DEFAULT 1 AFTER is_active'],
                ['users', 'rider_break_until', 'ALTER TABLE users ADD COLUMN rider_break_until DATETIME NULL AFTER rider_online'],
                ['orders', 'delivery_route_json', 'ALTER TABLE orders ADD COLUMN delivery_route_json TEXT NULL AFTER delivery_distance_km'],
                ['users', 'must_change_password', 'ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER auth_version'],
                // Online payments and order update emails (added 2026-12-10).
                ['users', 'order_emails', 'ALTER TABLE users ADD COLUMN order_emails TINYINT(1) NOT NULL DEFAULT 1 AFTER must_change_password'],
                ['orders', 'payment_reference', 'ALTER TABLE orders ADD COLUMN payment_reference VARCHAR(64) NULL AFTER payment_status, ADD INDEX idx_orders_payment_reference (payment_reference)'],
                ['orders', 'paid_via', 'ALTER TABLE orders ADD COLUMN paid_via VARCHAR(20) NULL AFTER payment_reference'],
                ['orders', 'paid_at', 'ALTER TABLE orders ADD COLUMN paid_at DATETIME NULL AFTER paid_via'],
                // Sign in with Google (added 2026-12-10).
                ['users', 'google_sub', 'ALTER TABLE users ADD COLUMN google_sub VARCHAR(64) NULL AFTER verification_token_expires_at, ADD UNIQUE KEY uq_users_google_sub (google_sub)'],
            ];
            foreach ($upgrades as [$table, $column, $sql]) {
                $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
                $check->execute([$table, $column]);
                if ((int)$check->fetchColumn() === 0) {
                    $pdo->exec($sql);
                    $messages[] = ['ok', 'Upgraded the database: added ' . e($table . '.' . $column) . '.'];
                }
            }

            // "Pay online" orders (PayMongo) need the 'online' payment method (added 2026-12-10).
            $methodType = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='orders' AND COLUMN_NAME='payment_method'")->fetchColumn();
            if ($methodType !== '' && !str_contains($methodType, "'online'")) {
                $pdo->exec("ALTER TABLE orders MODIFY payment_method ENUM('cod','sandbox','online') NOT NULL DEFAULT 'cod'");
                $messages[] = ['ok', 'Upgraded the database: orders can now be paid online.'];
            }

            // Staff time in / time out (added 2026-12-06). New databases get it from the import above.
            if (!in_array('staff_shifts', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true)) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS staff_shifts (
                  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                  user_id BIGINT UNSIGNED NOT NULL,
                  clock_in_at DATETIME NOT NULL,
                  clock_out_at DATETIME NULL,
                  clock_in_by BIGINT UNSIGNED NULL,
                  clock_out_by BIGINT UNSIGNED NULL,
                  edited_by BIGINT UNSIGNED NULL,
                  edited_at DATETIME NULL,
                  edit_reason VARCHAR(255) NULL,
                  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  CONSTRAINT fk_shift_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                  CONSTRAINT fk_shift_in_by FOREIGN KEY (clock_in_by) REFERENCES users(id) ON DELETE SET NULL,
                  CONSTRAINT fk_shift_out_by FOREIGN KEY (clock_out_by) REFERENCES users(id) ON DELETE SET NULL,
                  CONSTRAINT fk_shift_edited_by FOREIGN KEY (edited_by) REFERENCES users(id) ON DELETE SET NULL,
                  INDEX idx_shift_user_in (user_id, clock_in_at),
                  INDEX idx_shift_in (clock_in_at),
                  INDEX idx_shift_open (clock_out_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $messages[] = ['ok', 'Upgraded the database: added the staff time in / time out table.'];
            }

            // Customer order ratings (added 2026-12-09). New databases get it from the import above.
            if (!in_array('order_ratings', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true)) {
                $pdo->exec("CREATE TABLE IF NOT EXISTS order_ratings (
                  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                  order_id BIGINT UNSIGNED NOT NULL,
                  user_id BIGINT UNSIGNED NULL,
                  rating TINYINT UNSIGNED NOT NULL,
                  comment VARCHAR(500) NULL,
                  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  CONSTRAINT fk_rating_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
                  CONSTRAINT fk_rating_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
                  CONSTRAINT chk_rating_range CHECK (rating BETWEEN 1 AND 5),
                  UNIQUE KEY uq_rating_order (order_id),
                  INDEX idx_rating_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $messages[] = ['ok', 'Upgraded the database: added customer order ratings.'];
            }

            // Text must be utf8mb4 (₱, ñ, ’, emoji). Hosts like InfinityFree create databases as latin1, and older
            // packages didn't name a character set, so their tables became latin1: convert them (added 2026-12-10).
            try {
                $pdo->exec('ALTER DATABASE `' . str_replace('`', '``', $form['DB_NAME']) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            } catch (PDOException) {
                // No right to change the database default: the converted tables below are what matter.
            }
            $oldTables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_COLLATION NOT LIKE 'utf8mb4%'")->fetchAll(PDO::FETCH_COLUMN);
            $oldColumns = $pdo->query("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND CHARACTER_SET_NAME IS NOT NULL AND CHARACTER_SET_NAME<>'utf8mb4'")->fetchAll(PDO::FETCH_COLUMN);
            $toConvert = array_values(array_unique(array_merge($oldTables, $oldColumns)));
            if ($toConvert) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                try {
                    foreach ($toConvert as $table) {
                        $pdo->exec('ALTER TABLE `' . str_replace('`', '``', (string)$table) . '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                    }
                } finally {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
                }
                $messages[] = ['ok', 'Upgraded the database: ' . count($toConvert) . ' table(s) now store text as utf8mb4 (fixes ₱, ñ and “Illegal mix of collations” errors).'];
            }

            // A delivery proof is removed together with its order (older packages blocked deleting the order).
            $proofRule = $pdo->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='delivery_proofs' AND CONSTRAINT_NAME='fk_proof_order'")->fetchColumn();
            if ($proofRule !== false && $proofRule !== 'CASCADE') {
                $pdo->exec('ALTER TABLE delivery_proofs DROP FOREIGN KEY fk_proof_order');
                $pdo->exec('ALTER TABLE delivery_proofs ADD CONSTRAINT fk_proof_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE');
                $messages[] = ['ok', 'Upgraded the database: delivery proofs now follow their order.'];
            }
            // Takeout / dine-in cash orders completed at the counter used to stay "unpaid" and were missing from revenue.
            $fixedPayments = $pdo->exec("UPDATE orders SET payment_status='paid' WHERE status='completed' AND order_type<>'delivery' AND payment_method='cod' AND payment_status<>'paid'");
            if ($fixedPayments) {
                $messages[] = ['ok', 'Fixed ' . (int)$fixedPayments . ' completed counter order(s) that were wrongly marked unpaid.'];
            }

            // Write .env (keep secrets that already exist so codes/tokens stay valid).
            $hmac = $existing['VERIFICATION_CODE_HMAC_KEY'] ?? '';
            if (strlen($hmac) < 32 || str_starts_with($hmac, 'replace-')) {
                $hmac = bin2hex(random_bytes(32));
            }
            $cronToken = $existing['CRON_TOKEN'] ?? '';
            if (strlen($cronToken) < 32) {
                $cronToken = bin2hex(random_bytes(24));
            }
            $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
            $bootstrap = $existing['ADMIN_BOOTSTRAP_TOKEN'] ?? '';
            if ($adminCount > 0) {
                $bootstrap = '';
            } elseif (strlen($bootstrap) < 32) {
                $bootstrap = bin2hex(random_bytes(24));
            }

            $lines = [
                '# Generated by the Rice Mo\'To installer on ' . date('Y-m-d H:i:s') . '. Keep this file private.',
                env_line('APP_ENV', 'production'),
                env_line('APP_URL', $form['APP_URL']),
                env_line('APP_HTTPS', str_starts_with($form['APP_URL'], 'https://') && $isHttps ? 'true' : 'false'),
                '',
                env_line('DB_HOST', $form['DB_HOST']),
                env_line('DB_PORT', $form['DB_PORT']),
                env_line('DB_NAME', $form['DB_NAME']),
                env_line('DB_USER', $form['DB_USER']),
                env_line('DB_PASS', $form['DB_PASS']),
                '',
                env_line('SMTP_HOST', $form['SMTP_HOST']),
                env_line('SMTP_PORT', $form['SMTP_PORT']),
                env_line('SMTP_ENCRYPTION', $form['SMTP_ENCRYPTION']),
                env_line('SMTP_USER', $form['SMTP_USER']),
                env_line('SMTP_PASS', $form['SMTP_PASS']),
                env_line('MAIL_FROM_ADDRESS', $form['MAIL_FROM_ADDRESS']),
                env_line('MAIL_FROM_NAME', $form['MAIL_FROM_NAME']),
                env_line('MAIL_REPLY_TO_ADDRESS', $form['MAIL_REPLY_TO_ADDRESS']),
                env_line('MAIL_REPLY_TO_NAME', $form['MAIL_REPLY_TO_NAME']),
                env_line('MAIL_LOGO_URL', $form['MAIL_LOGO_URL']),
                env_line('VERIFICATION_CODE_HMAC_KEY', $hmac),
                env_line('UPTIME_ALERT_EMAIL', $form['UPTIME_ALERT_EMAIL']),
                env_line('ERROR_ALERT_EMAIL', $form['ERROR_ALERT_EMAIL']),
                '',
                '# Map providers. Blank = free OpenStreetMap demo services.',
                env_line('ORS_API_KEY', $form['ORS_API_KEY']),
                env_line('MAPTILER_API_KEY', $form['MAPTILER_API_KEY']),
                env_line('OSRM_URL', $existing['OSRM_URL'] ?? ''),
                env_line('MAP_TILE_URL', $existing['MAP_TILE_URL'] ?? ''),
                env_line('MAP_TILE_ATTRIBUTION', $existing['MAP_TILE_ATTRIBUTION'] ?? ''),
                '',
                '# Online payments (PayMongo: GCash, Maya, cards). Blank = cash only.',
                env_line('PAYMONGO_SECRET_KEY', $form['PAYMONGO_SECRET_KEY']),
                env_line('PAYMONGO_WEBHOOK_SECRET', $form['PAYMONGO_WEBHOOK_SECRET']),
                '# Secret for the scheduled clean-up address /api/cron/expire-unpaid.php?token=… (see DEPLOY.md).',
                env_line('CRON_TOKEN', $cronToken),
                '',
                '# Continue with Google (sign-in and sign-up). Blank = email and password only.',
                env_line('GOOGLE_CLIENT_ID', $form['GOOGLE_CLIENT_ID']),
                env_line('GOOGLE_CLIENT_SECRET', $form['GOOGLE_CLIENT_SECRET']),
                '',
                '# One-time secret for /setup-admin.php. Removed when the installer is re-run after an admin exists.',
                env_line('ADMIN_BOOTSTRAP_TOKEN', $bootstrap),
                env_line('TRUSTED_PROXIES', $existing['TRUSTED_PROXIES'] ?? ''),
                '',
            ];
            if (file_put_contents($envPath, implode("\n", $lines), LOCK_EX) === false) {
                throw new RuntimeException('Could not write htdocs/.env. Check that the htdocs folder is writable.');
            }
            @chmod($envPath, 0600);
            $existing = read_env_file($envPath);
            foreach (['var/log', 'var/sessions', 'src/storage/delivery-proofs'] as $dir) {
                if (!is_dir($root . '/' . $dir)) {
                    @mkdir($root . '/' . $dir, 0750, true);
                }
            }
            @file_put_contents($lockPath, date(DATE_ATOM));
            @unlink($root . '/var/log/uptime-state.txt'); // forget any old "database down" state
            $messages[] = ['ok', 'Saved the server configuration to <code>htdocs/.env</code>.'];
            if (($existing['PAYMONGO_SECRET_KEY'] ?? '') !== '') {
                $cronUrl = rtrim($form['APP_URL'], '/') . '/api/cron/expire-unpaid.php?token=' . $cronToken;
                $messages[] = ['next', '<b>Recommended: schedule the unpaid-order clean-up.</b> Have a free scheduler such as cron-job.org open this address every 5 minutes (keep it private):<br><code class="secret">' . e($cronUrl) . '</code>'];
            }

            if ($bootstrap !== '') {
                $messages[] = ['next', '<b>Next: create your administrator.</b><br>Open <a href="/setup-admin.php" target="_blank">/setup-admin.php</a> and paste this setup secret:<br><code class="secret">' . e($bootstrap) . '</code><br>Then come back here and click <b>Delete installer</b>.'];
            } else {
                $messages[] = ['next', 'An administrator already exists. <a href="/" target="_blank">Open the website</a>, sign in, then click <b>Delete installer</b> below.'];
            }
        } catch (PDOException $error) {
            $messages[] = ['error', '<b>MySQL error:</b> ' . e($error->getMessage()) . '<br><br><b>What to do:</b> ' . e(explain_pdo_error($error))];
        } catch (Throwable $error) {
            $messages[] = ['error', e($error->getMessage())];
        }
    }
}

// ---------- environment checks ----------
$checks = [];
$checks[] = ['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1.0', '>='), 'PHP ' . PHP_VERSION . '. Change it in the control panel under "PHP Version" if lower.'];
foreach (['pdo_mysql' => 'MySQL (PDO)', 'mbstring' => 'mbstring', 'json' => 'JSON', 'openssl' => 'OpenSSL (SMTP TLS)', 'fileinfo' => 'fileinfo (photo uploads)'] as $ext => $label) {
    $checks[] = [$label, extension_loaded($ext), extension_loaded($ext) ? 'loaded' : 'missing'];
}
$checks[] = ['Outbound HTTP (maps/routing)', function_exists('curl_init') || (bool)ini_get('allow_url_fopen'), function_exists('curl_init') ? 'cURL available' : (ini_get('allow_url_fopen') ? 'allow_url_fopen on' : 'neither cURL nor allow_url_fopen')];
$checks[] = ['PHPMailer installed (vendor/)', is_file($root . '/vendor/autoload.php'), is_file($root . '/vendor/autoload.php') ? 'found' : 'vendor/ folder missing — re-upload the package'];
$checks[] = ['Import SQL present', is_readable($sqlPath), is_readable($sqlPath) ? 'found' : 'database/infinityfree_import.sql missing'];
$checks[] = ['htdocs writable (.env)', is_file($envPath) ? is_writable($envPath) : is_writable($root), is_file($envPath) ? '.env exists' : '.env will be created'];
$checks[] = ['var/log writable', is_dir($root . '/var/log') ? is_writable($root . '/var/log') : is_writable($root . '/var'), 'error log + uptime state'];
$checks[] = ['var/sessions writable', is_dir($root . '/var/sessions') ? is_writable($root . '/var/sessions') : is_writable($root . '/var'), 'sign-ins (kitchen and rider stay signed in for a shift)'];
$checks[] = ['Root .htaccess present', is_file($root . '/.htaccess'), is_file($root . '/.htaccess') ? 'found' : 'missing — hidden files may not have been uploaded'];
$checks[] = ['Uploaded to htdocs root', is_dir($root . '/public') && is_dir($root . '/src') && basename(__DIR__) === 'public', 'files must be at htdocs/public, htdocs/src … not htdocs/rice-moto/…'];

// ---------- diagnostics of the saved configuration ----------
$diag = [];
if ($existing) {
    foreach (['APP_URL', 'APP_HTTPS', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER'] as $key) {
        $diag[$key] = e($existing[$key] ?? '(not set)');
    }
    $diag['DB_PASS'] = e(mask($existing['DB_PASS'] ?? ''));
    $diag['SMTP_USER'] = e($existing['SMTP_USER'] ?? '(not set)');
    $diag['SMTP_PASS'] = e(mask($existing['SMTP_PASS'] ?? ''));
    $diag['ORS_API_KEY'] = ($existing['ORS_API_KEY'] ?? '') !== '' ? e(mask($existing['ORS_API_KEY'])) : 'not set (free OSRM demo server)';
    $diag['PAYMONGO_SECRET_KEY'] = ($existing['PAYMONGO_SECRET_KEY'] ?? '') !== '' ? e(mask($existing['PAYMONGO_SECRET_KEY'])) : 'not set (cash only)';
    $diag['GOOGLE_CLIENT_ID'] = ($existing['GOOGLE_CLIENT_ID'] ?? '') !== '' ? e($existing['GOOGLE_CLIENT_ID']) : 'not set (no Google sign-in)';
    $diag['MAPTILER_API_KEY'] = ($existing['MAPTILER_API_KEY'] ?? '') !== '' ? e(mask($existing['MAPTILER_API_KEY'])) : 'not set (OpenStreetMap tiles)';
    $diag['VERIFICATION_CODE_HMAC_KEY'] = strlen($existing['VERIFICATION_CODE_HMAC_KEY'] ?? '') >= 32 ? 'set' : '<b class="bad">missing</b>';
    if ($action !== 'install') {
        try {
            $pdo = connect(array_merge(['DB_PORT' => '3306'], $existing));
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            $missing = array_diff($requiredTables, $tables);
            $admins = in_array('users', $tables, true) ? (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn() : 0;
            $diag['Database connection'] = '<b class="good">OK</b>';
            $diag['Tables'] = $missing ? '<b class="bad">missing: ' . e(implode(', ', $missing)) . '</b>' : '<b class="good">all ' . count($requiredTables) . ' present</b>';
            $diag['Active admins'] = (string)$admins;
        } catch (Throwable $error) {
            $diag['Database connection'] = '<b class="bad">FAILED</b> — ' . e($error->getMessage()) . ($error instanceof PDOException ? '<br>' . e(explain_pdo_error($error)) : '');
        }
    }
}
$logTail = '';
if (is_readable($logPath)) {
    $lines = file($logPath, FILE_IGNORE_NEW_LINES) ?: [];
    $logTail = implode("\n", array_slice($lines, -25));
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Rice Mo'To installer</title>
<style>
  :root { color-scheme: light; --ink:#1c1917; --muted:#57534e; --line:#e7e5e4; --accent:#b45309; }
  * { box-sizing: border-box; }
  body { margin:0; font:15px/1.55 system-ui,-apple-system,Segoe UI,Roboto,sans-serif; color:var(--ink); background:#fafaf9; }
  main { max-width: 52rem; margin: 0 auto; padding: 2rem 1rem 4rem; }
  h1 { margin:0 0 .25rem; font-size:1.7rem; } h2 { margin:2rem 0 .75rem; font-size:1.15rem; }
  p.lead { color:var(--muted); margin:0 0 1.5rem; }
  .card { background:#fff; border:1px solid var(--line); border-radius:12px; padding:1.25rem; }
  .msg { border-radius:10px; padding:.85rem 1rem; margin:.6rem 0; border:1px solid; }
  .msg.ok { background:#f0fdf4; border-color:#bbf7d0; } .msg.error { background:#fef2f2; border-color:#fecaca; }
  .msg.next { background:#fffbeb; border-color:#fde68a; }
  code { background:#f5f5f4; padding:.1rem .35rem; border-radius:5px; font-size:.9em; word-break:break-all; }
  code.secret { display:inline-block; margin:.4rem 0; padding:.45rem .6rem; font-size:1rem; user-select:all; }
  table { width:100%; border-collapse:collapse; } td { padding:.45rem .5rem; border-bottom:1px solid var(--line); vertical-align:top; }
  td:first-child { width:40%; font-weight:600; }
  .good { color:#15803d; } .bad { color:#b91c1c; }
  fieldset { border:1px solid var(--line); border-radius:10px; margin:0 0 1rem; padding:1rem; }
  legend { font-weight:700; padding:0 .35rem; }
  label { display:block; font-weight:600; margin:.6rem 0 .2rem; } small { display:block; color:var(--muted); font-weight:400; }
  input, select { width:100%; padding:.55rem .65rem; border:1px solid #d6d3d1; border-radius:8px; font:inherit; }
  .grid { display:grid; grid-template-columns:1fr 1fr; gap:0 1rem; } @media (max-width:640px){ .grid{ grid-template-columns:1fr; } }
  button { font:inherit; font-weight:700; border:0; border-radius:9px; padding:.7rem 1.2rem; cursor:pointer; background:var(--accent); color:#fff; }
  button.danger { background:#b91c1c; } pre { background:#1c1917; color:#e7e5e4; padding:1rem; border-radius:10px; overflow:auto; font-size:12px; max-height:22rem; }
</style>
</head>
<body>
<main>
  <h1>Rice Mo'To installer</h1>
  <p class="lead">Fills in the server settings, creates the database tables, and checks everything works. Safe to run again — existing data is never deleted.</p>

  <?php foreach ($messages as [$type, $html]): ?>
    <div class="msg <?= e($type) ?>"><?= $html ?></div>
  <?php endforeach; ?>

  <h2>1. Server check</h2>
  <div class="card"><table>
    <?php foreach ($checks as [$label, $ok, $detail]): ?>
      <tr><td><?= e($label) ?></td><td><b class="<?= $ok ? 'good' : 'bad' ?>"><?= $ok ? '✔' : '✘' ?></b> <?= e($detail) ?></td></tr>
    <?php endforeach; ?>
  </table></div>

  <?php if ($diag): ?>
  <h2>Current configuration (htdocs/.env)</h2>
  <div class="card"><table>
    <?php foreach ($diag as $label => $html): ?>
      <tr><td><?= e($label) ?></td><td><?= $html ?></td></tr>
    <?php endforeach; ?>
  </table></div>
  <?php endif; ?>

  <h2>2. Settings</h2>
  <form method="post" class="card" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="install">
    <fieldset>
      <legend>MySQL database</legend>
      <small>InfinityFree control panel → <b>MySQL Databases</b>. Create a database first, then copy the values shown there.</small>
      <div class="grid">
        <div><label>MySQL Hostname <small>e.g. sql123.infinityfree.com (not localhost)</small></label><input name="DB_HOST" value="<?= e($form['DB_HOST']) ?>" required></div>
        <div><label>Port <small>normally 3306</small></label><input name="DB_PORT" value="<?= e($form['DB_PORT']) ?>" required></div>
        <div><label>Database name <small>e.g. if0_12345678_ricemoto</small></label><input name="DB_NAME" value="<?= e($form['DB_NAME']) ?>" required></div>
        <div><label>MySQL Username <small>e.g. if0_12345678</small></label><input name="DB_USER" value="<?= e($form['DB_USER']) ?>" required></div>
      </div>
      <label>MySQL Password <small>Your hosting account password (control panel → Account details → "Show"). <?= isset($existing['DB_PASS']) ? 'Leave blank to keep the saved one.' : '' ?></small></label>
      <input type="password" name="DB_PASS" value="" <?= isset($existing['DB_PASS']) ? '' : 'required' ?>>
    </fieldset>
    <fieldset>
      <legend>Website</legend>
      <label>Website address <small>Detected: <?= e($detectedUrl) ?>. Use https:// only once SSL works for your domain.</small></label>
      <input name="APP_URL" value="<?= e($form['APP_URL']) ?>" required>
    </fieldset>
    <fieldset>
      <legend>Email (Gmail SMTP — needed for account verification)</legend>
      <small>Customers cannot sign in until they verify their email, so set this up. Use a Gmail <b>App Password</b> (Google Account → Security → 2-Step Verification → App passwords).</small>
      <div class="grid">
        <div><label>Gmail address</label><input name="SMTP_USER" value="<?= e($form['SMTP_USER']) ?>"></div>
        <div><label>Gmail App Password <small><?= isset($existing['SMTP_PASS']) && $existing['SMTP_PASS'] !== '' ? 'Leave blank to keep the saved one.' : '16 letters' ?></small></label><input type="password" name="SMTP_PASS" value=""></div>
        <div><label>SMTP host</label><input name="SMTP_HOST" value="<?= e($form['SMTP_HOST']) ?>"></div>
        <div><label>SMTP port / encryption</label>
          <div class="grid" style="grid-template-columns:1fr 1fr"><input name="SMTP_PORT" value="<?= e($form['SMTP_PORT']) ?>">
          <select name="SMTP_ENCRYPTION"><?php foreach (['tls', 'ssl'] as $opt): ?><option <?= $form['SMTP_ENCRYPTION'] === $opt ? 'selected' : '' ?>><?= $opt ?></option><?php endforeach; ?></select></div></div>
        <div><label>From name</label><input name="MAIL_FROM_NAME" value="<?= e($form['MAIL_FROM_NAME']) ?>"></div>
        <div><label>From address <small>blank = Gmail address</small></label><input name="MAIL_FROM_ADDRESS" value="<?= e($form['MAIL_FROM_ADDRESS']) ?>"></div>
        <div><label>Reply-to address <small>optional</small></label><input name="MAIL_REPLY_TO_ADDRESS" value="<?= e($form['MAIL_REPLY_TO_ADDRESS']) ?>"></div>
        <div><label>Downtime alert email <small>optional</small></label><input name="UPTIME_ALERT_EMAIL" value="<?= e($form['UPTIME_ALERT_EMAIL']) ?>"></div>
        <div><label>Error alert email <small>optional · server errors, at most one email per 15 min · blank = same as downtime</small></label><input name="ERROR_ALERT_EMAIL" value="<?= e($form['ERROR_ALERT_EMAIL']) ?>"></div>
      </div>
      <input type="hidden" name="MAIL_REPLY_TO_NAME" value="<?= e($form['MAIL_REPLY_TO_NAME']) ?>">
      <input type="hidden" name="MAIL_LOGO_URL" value="<?= e($form['MAIL_LOGO_URL']) ?>">
    </fieldset>
    <fieldset>
      <legend>Maps (optional)</legend>
      <small>Without keys the site uses the free OpenStreetMap demo services, which are fine for testing but have no uptime promise. Both providers have free plans; see DEPLOY.md. Type <b>none</b> to remove a saved key.</small>
      <div class="grid">
        <div><label>OpenRouteService API key <small><?= ($existing['ORS_API_KEY'] ?? '') !== '' ? 'Leave blank to keep the saved one.' : 'for delivery distances' ?></small></label><input type="password" name="ORS_API_KEY" value="" autocomplete="off"></div>
        <div><label>MapTiler API key <small>for the map images</small></label><input name="MAPTILER_API_KEY" value="<?= e($form['MAPTILER_API_KEY']) ?>" autocomplete="off"></div>
      </div>
    </fieldset>
    <fieldset>
      <legend>Online payments (optional)</legend>
      <small>Let customers pay with GCash, Maya or a card through <b>PayMongo</b>. Leave blank for cash only. Start with your <b>test</b> key (sk_test_…), try an order, then switch to the live key. See DEPLOY.md. Type <b>none</b> to remove a saved key.</small>
      <div class="grid">
        <div><label>PayMongo secret key <small><?= ($existing['PAYMONGO_SECRET_KEY'] ?? '') !== '' ? 'Leave blank to keep the saved one.' : 'sk_test_… or sk_live_…' ?></small></label><input type="password" name="PAYMONGO_SECRET_KEY" value="" autocomplete="off"></div>
        <div><label>PayMongo webhook secret <small><?= ($existing['PAYMONGO_WEBHOOK_SECRET'] ?? '') !== '' ? 'Leave blank to keep the saved one.' : 'optional, whsk_…' ?></small></label><input type="password" name="PAYMONGO_WEBHOOK_SECRET" value="" autocomplete="off"></div>
      </div>
    </fieldset>
    <fieldset>
      <legend>Continue with Google (optional)</legend>
      <small>Adds a <b>Continue with Google</b> button to Sign in and Create account. In Google Cloud Console create an OAuth client (Web application) with this redirect URI: <code><?= e(rtrim($form['APP_URL'], '/')) ?>/auth/google-callback.php</code>. See DEPLOY.md. Type <b>none</b> to remove.</small>
      <div class="grid">
        <div><label>Google client ID <small>…apps.googleusercontent.com</small></label><input name="GOOGLE_CLIENT_ID" value="<?= e($form['GOOGLE_CLIENT_ID']) ?>" autocomplete="off"></div>
        <div><label>Google client secret <small><?= ($existing['GOOGLE_CLIENT_SECRET'] ?? '') !== '' ? 'Leave blank to keep the saved one.' : 'GOCSPX-…' ?></small></label><input type="password" name="GOOGLE_CLIENT_SECRET" value="" autocomplete="off"></div>
      </div>
    </fieldset>
    <button type="submit">Test connection, import database &amp; save</button>
  </form>

  <?php if ($logTail !== ''): ?>
  <h2>Latest PHP errors (var/log/php-errors.log)</h2>
  <pre><?= e($logTail) ?></pre>
  <?php endif; ?>

  <h2>3. Finish</h2>
  <form method="post" class="card" onsubmit="return confirm('Delete the installer from the server now?');">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="delete">
    <p style="margin-top:0">When the website opens and you can sign in as admin, remove this installer so nobody else can use it.</p>
    <button type="submit" class="danger">Delete installer</button>
  </form>
</main>
</body>
</html>
