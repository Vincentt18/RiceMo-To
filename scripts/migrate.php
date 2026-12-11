<?php
declare(strict_types=1);

/**
 * Applies pending database migrations (database/migrations/*.sql) and records them in schema_migrations.
 *
 *   php scripts/migrate.php             apply every pending migration
 *   php scripts/migrate.php --status    list applied and pending migrations (changes nothing)
 *   php scripts/migrate.php --baseline  record every migration as applied WITHOUT running it
 *
 * Use --baseline once on a database that already has every migration: one created from the
 * current database/schema.sql, or one you kept up to date by hand before tracking existed.
 *
 * The app's own account (DB_USER) normally has no ALTER/CREATE rights. Put an account that does
 * in MIGRATE_DB_USER / MIGRATE_DB_PASS in .env; without them DB_USER / DB_PASS are used.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/config/database.php';
require_once $root . '/src/services/MigrationRunner.php';

$options = array_slice($argv, 1);
$unknown = array_diff($options, ['--status', '--baseline', '--help', '-h']);
if ($unknown || in_array('--help', $options, true) || in_array('-h', $options, true) || count($options) > 1) {
    fwrite($unknown ? STDERR : STDOUT, "Usage: php scripts/migrate.php [--status | --baseline]\n");
    exit($unknown ? 2 : 0);
}
$mode = $options[0] ?? '--apply';

load_project_env();
$setting = static fn (string $key, string $default = ''): string => trim((string)(env_value($key) ?: $default));
$migrateUser = $setting('MIGRATE_DB_USER');
$user = $migrateUser !== '' ? $migrateUser : $setting('DB_USER');
$pass = $migrateUser !== '' ? (string)env_value('MIGRATE_DB_PASS') : (string)env_value('DB_PASS');
$port = $setting('DB_PORT', '3306');
if ($user === '' || !ctype_digit($port)) {
    fwrite(STDERR, "Set DB_USER (or MIGRATE_DB_USER) and DB_PORT in .env first.\n");
    exit(1);
}

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $setting('DB_HOST', '127.0.0.1'), (int)$port, $setting('DB_NAME', 'rice_moto')),
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    fwrite(STDERR, 'Could not connect to the database as ' . $user . ': ' . $e->getMessage() . "\n");
    exit(1);
}

$runner = new MigrationRunner($pdo, $root . '/database/migrations');

try {
    if ($mode === '--status') {
        if (!$runner->isTracked()) {
            echo $runner->hasApplicationTables()
                ? "Not tracked yet. If this database already has every migration, run: php scripts/migrate.php --baseline\n"
                : "Empty database. Import database/schema.sql (and seed.sql), then run: php scripts/migrate.php --baseline\n";
            exit(0);
        }
        $applied = $runner->applied();
        foreach ($runner->files() as $file) {
            echo (in_array($file, $applied, true) ? '  applied  ' : '  PENDING  ') . $file . "\n";
        }
        $pending = count($runner->pending());
        echo $pending === 0 ? "Up to date.\n" : "{$pending} pending. Run: php scripts/migrate.php\n";
        exit(0);
    }

    if ($mode === '--baseline') {
        if (!$runner->hasApplicationTables()) {
            fwrite(STDERR, "The database has no tables. Import database/schema.sql first.\n");
            exit(1);
        }
        $count = $runner->baseline();
        echo "Recorded {$count} migration(s) as already applied.\n";
        exit(0);
    }

    $done = $runner->migrate(static function (string $name): void {
        echo "Applying {$name}\n";
    });
    echo $done ? "Applied " . count($done) . " migration(s).\n" : "Nothing to apply: the database is up to date.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "\n" . $e->getMessage() . "\n");
    exit(1);
}
