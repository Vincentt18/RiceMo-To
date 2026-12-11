<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs each script test (tests/*_test.php) in its own PHP process, as `php tests/x_test.php` would.
 * Separate processes keep their global helpers, constants and in-memory databases apart.
 * A script passes when it exits with 0 and prints its "... tests passed." line.
 */
final class ScriptTestsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function scripts(): iterable
    {
        $files = glob(__DIR__ . '/*_test.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            yield basename($file) => [$file];
        }
    }

    #[DataProvider('scripts')]
    public function testScriptPasses(string $file): void
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__)
        );
        self::assertIsResource($process, 'Could not start PHP for ' . basename($file));
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $report = "Exit code {$exitCode}\n--- output ---\n{$stdout}\n--- errors ---\n{$stderr}";
        self::assertSame(0, $exitCode, $report);
        self::assertMatchesRegularExpression('/tests passed\.\s*$/i', $stdout, $report);
    }
}
