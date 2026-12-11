<?php
declare(strict_types=1);

/**
 * Applies the SQL files in database/migrations, in file-name (date) order, and records each one in
 * the schema_migrations table so it never runs twice.
 *
 * Migrations are not written to be repeatable (most are plain ALTER TABLE ... ADD COLUMN), so a
 * database made before this table existed must be "baselined" once: every file is recorded as
 * applied without running it. Do that only when the database already has every migration, e.g.
 * straight after importing the current schema.sql.
 *
 * MySQL commits DDL immediately, so a failing file can be left half-applied. It is then NOT
 * recorded: fix the database by hand (or edit the file), and run the migrations again.
 *
 * This class has no dependencies, so the shared-hosting installer can load it without the app.
 */
final class MigrationRunner
{
    public const TABLE = 'schema_migrations';

    public function __construct(private PDO $pdo, private string $directory)
    {
    }

    /** True once the schema_migrations table exists in this database. */
    public function isTracked(): bool
    {
        try {
            $this->pdo->query('SELECT 1 FROM ' . self::TABLE . ' LIMIT 1');
            return true;
        } catch (PDOException) {
            return false;
        }
    }

    /** True when the database already has the application's tables (made before tracking). */
    public function hasApplicationTables(): bool
    {
        try {
            $this->pdo->query('SELECT 1 FROM users LIMIT 1');
            return true;
        } catch (PDOException) {
            return false;
        }
    }

    public function ensureTable(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
            migration VARCHAR(190) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL
        )');
    }

    /** @return list<string> Migration file names, oldest first. */
    public function files(): array
    {
        $paths = glob(rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        $names = array_map('basename', $paths);
        sort($names, SORT_STRING);
        return $names;
    }

    /** @return list<string> Recorded migration names, oldest first (empty while untracked). */
    public function applied(): array
    {
        if (!$this->isTracked()) {
            return [];
        }
        $names = $this->pdo->query('SELECT migration FROM ' . self::TABLE . ' ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_map('strval', $names));
    }

    /** @return list<string> Files not yet recorded, oldest first. */
    public function pending(): array
    {
        return array_values(array_diff($this->files(), $this->applied()));
    }

    /**
     * Records every migration file as applied without running it.
     * @return int How many files were newly recorded.
     */
    public function baseline(): int
    {
        $this->ensureTable();
        $count = 0;
        foreach ($this->pending() as $name) {
            $this->record($name);
            $count++;
        }
        return $count;
    }

    /**
     * Runs every pending migration in order and records it.
     * @param null|callable(string):void $log Called with each file name before it runs.
     * @return list<string> The files that were applied.
     */
    public function migrate(?callable $log = null): array
    {
        if (!$this->isTracked() && $this->hasApplicationTables()) {
            throw new RuntimeException('This database was made before migrations were tracked. If it already has every file in database/migrations, baseline it first (php scripts/migrate.php --baseline).');
        }
        $this->ensureTable();
        $done = [];
        foreach ($this->pending() as $name) {
            if ($log !== null) {
                $log($name);
            }
            $sql = file_get_contents(rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $name);
            if ($sql === false) {
                throw new RuntimeException("Could not read migration {$name}.");
            }
            foreach (self::splitSql($sql) as $index => $statement) {
                try {
                    $this->pdo->exec($statement);
                } catch (PDOException $e) {
                    throw new RuntimeException(sprintf('Migration %s failed at statement %d (%s). Nothing after it ran, and the file is not recorded as applied.', $name, $index + 1, $e->getMessage()), 0, $e);
                }
            }
            $this->record($name);
            $done[] = $name;
        }
        return $done;
    }

    private function record(string $name): void
    {
        $this->pdo->prepare('INSERT INTO ' . self::TABLE . ' (migration, applied_at) VALUES (?, ?)')
            ->execute([$name, date('Y-m-d H:i:s')]);
    }

    /**
     * Splits an SQL script into statements, ignoring semicolons inside quotes and comments
     * (-- , # and /* *\/). Does not support DELIMITER (stored routines).
     * @return list<string>
     */
    public static function splitSql(string $sql): array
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
                if ($char === '#') {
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
}
