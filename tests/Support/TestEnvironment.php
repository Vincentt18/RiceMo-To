<?php
declare(strict_types=1);

/**
 * The isolated world the API tests run in, set up once per test run:
 *
 * - a MySQL/MariaDB database TEST_DB_NAME (default rice_moto_test; the name must end in "_test"),
 *   rebuilt from database/schema.sql + seed.sql, and an app account that can use only it;
 * - the site itself on PHP's built-in server, with its own settings file (APP_ENV=testing) and its
 *   own runtime folder, so it never reads the real .env, never writes to var/ and never sends email
 *   (emails are captured to a file);
 * - a fake PayMongo (tests/Support/fake-paymongo.php) that the site's PayMongo calls go to.
 *
 * Connection settings (environment variables, all optional for a default XAMPP):
 *   TEST_DB_HOST (127.0.0.1)  TEST_DB_PORT (3306)  TEST_DB_NAME (rice_moto_test)
 *   TEST_DB_ADMIN_USER (root) TEST_DB_ADMIN_PASS ("")   an account that may create databases and users
 * Without a reachable database the API tests are skipped, or fail when REQUIRE_DB_TESTS=1 (CI).
 */
final class TestEnvironment
{
    public const APP_DB_USER = 'rice_moto_test';
    // Not a real key. Split so secret scanners don't mistake it for one.
    public const PAYMONGO_SECRET_KEY = 'sk_' . 'test_' . 'fakeKeyForAutomatedTests';
    public const PAYMONGO_WEBHOOK_SECRET = 'whsk_fakeSecretForAutomatedTests';
    public const AI_API_KEY = 'fake-ai-key-for-automated-tests';
    public const AI_MODEL = 'fake-chef';

    private static ?self $instance = null;
    private static ?string $unavailable = null;

    public readonly PDO $db;
    public readonly string $baseUrl;
    public readonly string $payMongoUrl;
    public readonly string $dir;
    public readonly string $mailFile;
    public readonly string $payMongoStateFile;
    public readonly string $aiStateFile;
    public readonly string $errorLog;
    private readonly string $databaseName;
    /** @var list<string> INSERTs from schema.sql and seed.sql, re-run after each reset */
    private array $dataStatements = [];
    /** @var list<resource> */
    private array $servers = [];

    /** The shared environment. Throws TestEnvironmentUnavailable when no test database can be used. */
    public static function get(): self
    {
        if (self::$unavailable !== null) {
            throw new TestEnvironmentUnavailable(self::$unavailable);
        }
        if (self::$instance === null) {
            try {
                self::$instance = new self();
            } catch (TestEnvironmentUnavailable $e) {
                self::$unavailable = $e->getMessage();
                throw $e;
            }
        }
        return self::$instance;
    }

    private function __construct()
    {
        $root = dirname(__DIR__, 2);
        $setting = static fn (string $key, string $default): string => ($value = getenv($key)) !== false && $value !== '' ? $value : $default;
        $host = $setting('TEST_DB_HOST', '127.0.0.1');
        $port = $setting('TEST_DB_PORT', '3306');
        $this->databaseName = $setting('TEST_DB_NAME', 'rice_moto_test');
        if (preg_match('/^[A-Za-z0-9_]+_test$/', $this->databaseName) !== 1) {
            throw new RuntimeException('TEST_DB_NAME must end in "_test" (it is dropped and re-created on every test run).');
        }

        try {
            $admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $setting('TEST_DB_ADMIN_USER', 'root'), (string)getenv('TEST_DB_ADMIN_PASS'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 3,
            ]);
        } catch (PDOException $e) {
            throw new TestEnvironmentUnavailable("No test database server at {$host}:{$port} ({$e->getMessage()}). Set TEST_DB_* (see README, Tests and checks).");
        }

        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rice-moto-tests-' . getmypid() . '-' . bin2hex(random_bytes(4));
        foreach (['', '/var/log', '/var/sessions'] as $sub) {
            if (!is_dir($this->dir . $sub) && !mkdir($this->dir . $sub, 0700, true)) {
                throw new RuntimeException('Could not create ' . $this->dir . $sub);
            }
        }
        $this->mailFile = $this->dir . DIRECTORY_SEPARATOR . 'mail.jsonl';
        $this->payMongoStateFile = $this->dir . DIRECTORY_SEPARATOR . 'paymongo.json';
        $this->aiStateFile = $this->dir . DIRECTORY_SEPARATOR . 'ai.json';
        $this->errorLog = $this->dir . '/var/log/php-errors.log';

        $appPassword = bin2hex(random_bytes(12));
        $this->createDatabase($admin, $root, $appPassword);
        $this->db = $admin;

        $appPort = self::freePort();
        $payMongoPort = self::freePort();
        $aiPort = self::freePort();
        $this->baseUrl = "http://127.0.0.1:{$appPort}";
        $this->payMongoUrl = "http://127.0.0.1:{$payMongoPort}";

        $settings = [
            'APP_ENV' => 'testing',
            'APP_URL' => $this->baseUrl,
            'APP_HTTPS' => 'false',
            'DB_HOST' => $host,
            'DB_PORT' => $port,
            'DB_NAME' => $this->databaseName,
            'DB_USER' => self::APP_DB_USER,
            'DB_PASS' => $appPassword,
            'MAIL_CAPTURE_FILE' => $this->mailFile,
            'PAYMONGO_SECRET_KEY' => self::PAYMONGO_SECRET_KEY,
            'PAYMONGO_WEBHOOK_SECRET' => self::PAYMONGO_WEBHOOK_SECRET,
            'PAYMONGO_API_URL' => $this->payMongoUrl . '/v1',
            // AI suggestions go to the fake AI service (tests/Support/fake-ai.php).
            'AI_BASE_URL' => "http://127.0.0.1:{$aiPort}/v1", 'AI_MODEL' => self::AI_MODEL, 'AI_API_KEY' => self::AI_API_KEY,
            'AI_TIMEOUT_SECONDS' => '10', 'AI_JSON_MODE' => 'schema',
            // Anything that would reach a real outside service is switched off.
            'GOOGLE_CLIENT_ID' => '', 'GOOGLE_CLIENT_SECRET' => '', 'ORS_API_KEY' => '', 'MAPTILER_API_KEY' => '',
            'OSRM_URL' => 'http://127.0.0.1:9', 'UPTIME_ALERT_EMAIL' => '', 'ERROR_ALERT_EMAIL' => '',
            'TRUSTED_PROXIES' => '', 'PAYMENT_SANDBOX_ENABLED' => 'false', 'CRON_TOKEN' => '',
            'VERIFICATION_CODE_HMAC_KEY' => bin2hex(random_bytes(32)),
        ];
        $envFile = $this->dir . DIRECTORY_SEPARATOR . 'test.env';
        $lines = array_map(static fn (string $key, string $value): string => $key . '=' . $value, array_keys($settings), $settings);
        file_put_contents($envFile, implode("\n", $lines) . "\n");

        // Real environment variables beat .env files in the app, so the test settings are also set
        // as variables: nothing from this computer's environment can leak into the test site.
        $environment = array_merge(getenv(), $settings, [
            'RICE_MOTO_ENV_FILE' => $envFile,
            'RICE_MOTO_VAR_DIR' => $this->dir . DIRECTORY_SEPARATOR . 'var',
            'FAKE_PAYMONGO_STATE' => $this->payMongoStateFile,
            'FAKE_AI_STATE' => $this->aiStateFile,
        ]);
        file_put_contents($this->aiStateFile, json_encode(['replies' => [], 'requests' => []]));
        $this->startServer([PHP_BINARY, '-S', "127.0.0.1:{$aiPort}", $root . '/tests/Support/fake-ai.php'], $aiPort, $environment, 'ai');
        $this->startServer([PHP_BINARY, '-S', "127.0.0.1:{$payMongoPort}", $root . '/tests/Support/fake-paymongo.php'], $payMongoPort, $environment, 'paymongo');
        $this->startServer([PHP_BINARY, '-S', "127.0.0.1:{$appPort}", '-t', $root . '/public'], $appPort, $environment, 'app');
        register_shutdown_function([$this, 'shutdown']);
    }

    private function createDatabase(PDO $admin, string $root, string $appPassword): void
    {
        $name = $this->databaseName;
        $admin->exec("DROP DATABASE IF EXISTS `{$name}`");
        $admin->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $admin->exec("USE `{$name}`");
        if ($admin->query('SELECT DATABASE()')->fetchColumn() !== $name) {
            throw new RuntimeException('Could not switch to the test database.');
        }
        foreach (['database/schema.sql', 'database/seed.sql'] as $file) {
            $sql = (string)file_get_contents($root . '/' . $file);
            // The files name the real database (CREATE DATABASE / USE rice_moto): never follow them.
            $sql = (string)preg_replace('/^\s*(CREATE\s+DATABASE|USE)\b[^;]*;/im', '', $sql);
            foreach (MigrationRunner::splitSql($sql) as $statement) {
                if (preg_match('/^\s*(USE|CREATE\s+DATABASE|DROP\s+DATABASE)\b/i', $statement) === 1) {
                    throw new RuntimeException("{$file} has a statement that would leave the test database: {$statement}");
                }
                $admin->exec($statement);
                if (preg_match('/^\s*INSERT\b/i', $statement) === 1) {
                    $this->dataStatements[] = $statement;
                }
            }
        }
        if ($admin->query('SELECT DATABASE()')->fetchColumn() !== $name) {
            throw new RuntimeException('Loading the schema left the test database.');
        }
        // The app refuses root and needs a password, so it gets its own account for the test database only.
        foreach (['localhost', '127.0.0.1', '%'] as $userHost) {
            $account = "'" . self::APP_DB_USER . "'@'{$userHost}'";
            $admin->exec("CREATE USER IF NOT EXISTS {$account} IDENTIFIED BY " . $admin->quote($appPassword));
            $admin->exec("ALTER USER {$account} IDENTIFIED BY " . $admin->quote($appPassword));
            $admin->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `{$name}`.* TO {$account}");
        }
    }

    /** Empties every table and reloads the seed data, captured emails and fake PayMongo. */
    public function reset(): void
    {
        $tables = $this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $this->db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) {
            $this->db->exec('TRUNCATE TABLE `' . str_replace('`', '``', (string)$table) . '`');
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS=1');
        foreach ($this->dataStatements as $statement) {
            $this->db->exec($statement);
        }
        file_put_contents($this->mailFile, '');
        file_put_contents($this->payMongoStateFile, json_encode(['sessions' => [], 'refunds' => [], 'fail_refunds' => false, 'requests' => []]));
        file_put_contents($this->aiStateFile, json_encode(['replies' => [], 'requests' => []]));
        file_put_contents($this->errorLog, '');
    }

    /** @return list<array{to:string, name:string, subject:string, text:string}> */
    public function capturedEmails(): array
    {
        $lines = array_filter(explode("\n", (string)@file_get_contents($this->mailFile)));
        return array_values(array_map(static fn (string $line): array => json_decode($line, true), $lines));
    }

    /** The site's PHP error log for this test (shown when a test fails). */
    public function errors(): string
    {
        return trim((string)@file_get_contents($this->errorLog));
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     */
    private function startServer(array $command, int $port, array $environment, string $label): void
    {
        $log = $this->dir . DIRECTORY_SEPARATOR . $label . '-server.log';
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2), $environment);
        if (!is_resource($process)) {
            throw new RuntimeException("Could not start the {$label} test server.");
        }
        $this->servers[] = $process;
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(100000);
        }
        throw new RuntimeException("The {$label} test server did not start:\n" . @file_get_contents($log));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($socket === false) {
            throw new RuntimeException('No free port: ' . $errorMessage);
        }
        $name = (string)stream_socket_get_name($socket, false);
        fclose($socket);
        return (int)substr($name, (int)strrpos($name, ':') + 1);
    }

    /** @internal Stops the servers and removes the temporary folder at the end of the run. */
    public function shutdown(): void
    {
        foreach ($this->servers as $process) {
            @proc_terminate($process);
            @proc_close($process);
        }
        $this->servers = [];
        if (getenv('KEEP_TEST_FILES') === false) {
            self::removeTree($this->dir);
        }
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . DIRECTORY_SEPARATOR . $entry);
            }
        }
        @rmdir($path);
    }
}

final class TestEnvironmentUnavailable extends RuntimeException
{
}
