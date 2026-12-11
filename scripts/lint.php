<?php
declare(strict_types=1);

/**
 * Syntax-checks every PHP file of the project with the PHP that runs this script
 * (php scripts/lint.php). CI also runs it on the oldest PHP the site supports (8.1).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$failed = [];
$count = 0;
foreach (['public', 'src', 'scripts', 'deploy', 'database', 'tests'] as $folder) {
    if (!is_dir($root . '/' . $folder)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $count++;
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -n -l ' . escapeshellarg($file->getPathname()) . ' 2>&1', $output, $exitCode);
        if ($exitCode !== 0) {
            $failed[] = implode("\n", $output);
        }
    }
}

if ($failed) {
    fwrite(STDERR, implode("\n", $failed) . "\n" . count($failed) . " of {$count} PHP files have syntax errors (PHP " . PHP_VERSION . ").\n");
    exit(1);
}
echo "{$count} PHP files checked: no syntax errors (PHP " . PHP_VERSION . ").\n";
