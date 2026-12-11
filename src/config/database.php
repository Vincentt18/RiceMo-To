<?php
declare(strict_types=1);

final class DatabaseUnavailableException extends RuntimeException {}

/**
 * Reads a configuration value from the real environment or the loaded .env file.
 * Works on shared hosts (e.g. InfinityFree) where putenv() is disabled.
 */
function env_value(string $key): string|false
{
    $value = function_exists('getenv') ? getenv($key) : false;
    if ($value !== false) {
        return $value;
    }
    if (array_key_exists($key, $_ENV) && is_scalar($_ENV[$key])) {
        return (string)$_ENV[$key];
    }
    if (array_key_exists($key, $_SERVER) && is_string($_SERVER[$key])) {
        return $_SERVER[$key];
    }
    return false;
}

/**
 * A setting from the real process environment only (never from .env). The test runner uses these to
 * give its server a separate settings file and runtime folder; a live site never sets them.
 */
function process_env(string $key): string
{
    $value = function_exists('getenv') ? getenv($key) : false;
    return is_string($value) ? trim($value) : '';
}

/** Folder for logs, sessions and alert state: var/ (RICE_MOTO_VAR_DIR for the test server). */
function app_var_dir(): string
{
    $override = process_env('RICE_MOTO_VAR_DIR');
    return $override !== '' ? rtrim($override, '/\\') : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'var';
}

/** True while the automated tests run the site (APP_ENV=testing): emails are captured, not sent. */
function app_is_testing(): bool
{
    load_project_env();
    return strtolower(trim((string)env_value('APP_ENV'))) === 'testing';
}

function load_project_env(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $envFile = process_env('RICE_MOTO_ENV_FILE') ?: dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
    if (!is_readable($envFile)) {
        return;
    }

    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        // Strip a UTF-8 BOM (added by Windows Notepad) and Windows line endings.
        $line = trim((string)preg_replace('/^\xEF\xBB\xBF/', '', $line));
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        if ($key === '' || env_value($key) !== false) {
            continue;
        }
        $value = trim($value);
        if (strlen($value) >= 2) {
            $quote = $value[0];
            if (($quote === '"' || $quote === "'") && str_ends_with($value, $quote)) {
                $value = substr($value, 1, -1);
            }
        }
        if (function_exists('putenv')) {
            @putenv($key . '=' . $value);
        }
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
}

function configure_php_error_logging(): void
{
    @ini_set('display_errors', '0');
    @ini_set('log_errors', '1');

    // Logging problems must never take the site down: shared hosts such as
    // InfinityFree can deny ini_set('error_log'), flock() or mkdir(). On any
    // failure keep the host's default error log instead of throwing.
    try {
        $logDirectory = app_var_dir() . DIRECTORY_SEPARATOR . 'log';
        if (!is_dir($logDirectory) && !@mkdir($logDirectory, 0750, true) && !is_dir($logDirectory)) {
            return;
        }
        if (!is_writable($logDirectory)) {
            return;
        }
        $logPath = $logDirectory . DIRECTORY_SEPARATOR . 'php-errors.log';
        $rotationLock = @fopen($logPath . '.rotate.lock', 'c');
        if ($rotationLock !== false) {
            if (@flock($rotationLock, LOCK_EX)) {
                try {
                    rotate_php_error_log($logPath);
                } finally {
                    flock($rotationLock, LOCK_UN);
                }
            }
            fclose($rotationLock);
        }
        @ini_set('error_log', $logPath);
    } catch (Throwable) {
        // Fall back to the default PHP error log.
    }
}

function rotate_php_error_log(string $path, int $maxBytes = 5242880, int $backups = 5): void
{
    $size = is_file($path) ? filesize($path) : false;
    if ($size === false || $size < $maxBytes) {
        return;
    }

    $oldest = $path . '.' . $backups;
    if (is_file($oldest) && !unlink($oldest)) {
        throw new RuntimeException('Unable to remove the oldest PHP error log backup.');
    }
    for ($index = $backups - 1; $index >= 1; $index--) {
        $source = $path . '.' . $index;
        if (is_file($source) && !rename($source, $path . '.' . ($index + 1))) {
            throw new RuntimeException('Unable to rotate a PHP error log backup.');
        }
    }
    if (!rename($path, $path . '.1')) {
        throw new RuntimeException('Unable to rotate the PHP error log.');
    }
}

function database_unavailable(string $message, ?Throwable $previous = null): DatabaseUnavailableException
{
    if (class_exists('UptimeAlertService')) {
        UptimeAlertService::databaseUnavailable();
    }
    return new DatabaseUnavailableException($message, 0, $previous);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    load_project_env();
    $host = env_value('DB_HOST');
    $name = env_value('DB_NAME');
    $user = env_value('DB_USER');
    $pass = env_value('DB_PASS');

    $host = $host === false || trim($host) === '' ? '127.0.0.1' : trim($host);
    $name = $name === false || trim($name) === '' ? 'rice_moto' : trim($name);
    if ($user === false || trim($user) === '' || strtolower(trim($user)) === 'root') {
        throw database_unavailable('Database configuration is unavailable.');
    }
    if ($pass === false || $pass === '') {
        throw database_unavailable('Database configuration is unavailable.');
    }
    $user = trim($user);
    $pass = (string)$pass;
    $port = trim((string)env_value('DB_PORT')) ?: '3306';
    if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
        throw database_unavailable('Database configuration is unavailable.');
    }

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, (int)$port, $name);
    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // Strict mode: out-of-range numbers and too-long text are refused instead of silently
        // changed, and the site behaves the same on XAMPP and on the live host.
        $pdo->exec("SET time_zone = '+08:00', SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION'");
    } catch (PDOException $e) {
        throw database_unavailable('Database connection is unavailable.', $e);
    }
    if (class_exists('UptimeAlertService')) {
        UptimeAlertService::databaseAvailable();
    }
    return $pdo;
}
