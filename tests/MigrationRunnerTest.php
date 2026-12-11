<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MigrationRunnerTest extends TestCase
{
    private PDO $pdo;
    private string $dir;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rm_migrations_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function addMigration(string $name, string $sql): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . $name, $sql);
    }

    private function runner(): MigrationRunner
    {
        return new MigrationRunner($this->pdo, $this->dir);
    }

    public function testAppliesPendingFilesInNameOrderAndRecordsThem(): void
    {
        $this->addMigration('20260102_add_column.sql', "ALTER TABLE things ADD COLUMN size INTEGER NOT NULL DEFAULT 0;\nUPDATE things SET size = 3;");
        $this->addMigration('20260101_create.sql', "-- first; this comment has a semicolon\nCREATE TABLE things (id INTEGER PRIMARY KEY, name TEXT);\nINSERT INTO things (name) VALUES ('a;b');");

        $applied = $this->runner()->migrate();

        self::assertSame(['20260101_create.sql', '20260102_add_column.sql'], $applied);
        self::assertSame(['20260101_create.sql', '20260102_add_column.sql'], $this->runner()->applied());
        self::assertSame([], $this->runner()->pending());
        self::assertSame(['name' => 'a;b', 'size' => 3], $this->pdo->query('SELECT name, size FROM things')->fetch(PDO::FETCH_ASSOC));
    }

    public function testRunningAgainAppliesOnlyNewFiles(): void
    {
        $this->addMigration('20260101_create.sql', 'CREATE TABLE things (id INTEGER PRIMARY KEY);');
        $this->runner()->migrate();

        self::assertSame([], $this->runner()->migrate(), 'An applied file must never run twice');

        $this->addMigration('20260105_more.sql', 'CREATE TABLE more_things (id INTEGER PRIMARY KEY);');
        self::assertSame(['20260105_more.sql'], $this->runner()->migrate());
    }

    public function testUntrackedDatabaseWithTablesMustBeBaselinedFirst(): void
    {
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $this->addMigration('20260101_alter.sql', 'ALTER TABLE users ADD COLUMN name TEXT;');

        try {
            $this->runner()->migrate();
            self::fail('Migrating an untracked database must be refused');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('--baseline', $e->getMessage());
        }
        self::assertFalse($this->runner()->isTracked(), 'Nothing may change when refused');
    }

    public function testBaselineRecordsFilesWithoutRunningThem(): void
    {
        $this->pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->addMigration('20260101_alter.sql', 'ALTER TABLE users ADD COLUMN name TEXT;'); // would fail if run

        self::assertSame(1, $this->runner()->baseline());
        self::assertSame(0, $this->runner()->baseline(), 'Baselining twice records nothing new');
        self::assertSame([], $this->runner()->pending());

        $this->addMigration('20260201_new.sql', 'ALTER TABLE users ADD COLUMN email TEXT;');
        self::assertSame(['20260201_new.sql'], $this->runner()->migrate());
    }

    public function testFailedMigrationIsNotRecordedAndStopsTheRun(): void
    {
        $this->addMigration('20260101_ok.sql', 'CREATE TABLE things (id INTEGER PRIMARY KEY);');
        $this->addMigration('20260102_broken.sql', 'CREATE TABLE things (id INTEGER PRIMARY KEY);');
        $this->addMigration('20260103_later.sql', 'CREATE TABLE later (id INTEGER PRIMARY KEY);');

        try {
            $this->runner()->migrate();
            self::fail('A failing statement must stop the run');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('20260102_broken.sql failed at statement 1', $e->getMessage());
        }
        self::assertSame(['20260101_ok.sql'], $this->runner()->applied());
        self::assertSame(['20260102_broken.sql', '20260103_later.sql'], $this->runner()->pending());
    }

    public function testSplitSqlKeepsQuotedAndCommentedSemicolons(): void
    {
        $sql = "-- a comment; with a semicolon\n"
            . "INSERT INTO t VALUES ('it''s; fine', \"x;y\", 'back\\'slash;');\n"
            . "/* block; comment */ UPDATE `odd;name` SET a = 1;\n"
            . "# hash comment;\n"
            . "DELETE FROM t";

        self::assertSame([
            "INSERT INTO t VALUES ('it''s; fine', \"x;y\", 'back\\'slash;')",
            'UPDATE `odd;name` SET a = 1',
            'DELETE FROM t',
        ], MigrationRunner::splitSql($sql));
    }

    public function testEveryRealMigrationFileSplitsIntoStatements(): void
    {
        $files = glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: [];
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $statements = MigrationRunner::splitSql((string)file_get_contents($file));
            self::assertNotEmpty($statements, basename($file) . ' has no statements');
            foreach ($statements as $statement) {
                self::assertMatchesRegularExpression('/^(ALTER|CREATE|UPDATE|INSERT|DELETE|DROP)\b/i', $statement, basename($file));
            }
        }
    }
}
