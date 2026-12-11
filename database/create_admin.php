<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once __DIR__ . '/../src/includes/bootstrap.php';

function prompt(string $label, bool $allowEmpty = false): string
{
    fwrite(STDOUT, $label);
    $value = fgets(STDIN);
    if ($value === false) {
        return '';
    }
    $value = trim($value);
    if (!$allowEmpty && $value === '') {
        fwrite(STDERR, "A value is required.\n");
        exit(1);
    }
    return $value;
}

function parse_args(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$key, $value] = explode('=', substr($arg, 2), 2);
            $out[$key] = $value;
        } elseif (str_starts_with($arg, '--')) {
            $out[substr($arg, 2)] = true;
        }
    }
    return $out;
}

$args = parse_args($argv);
$name = trim((string)($args['name'] ?? ''));
$email = trim((string)($args['email'] ?? ''));
$phone = trim((string)($args['phone'] ?? ''));
$password = (string)($args['password'] ?? getenv('RICE_MOTO_ADMIN_PASSWORD') ?: '');

if ($name === '') {
    $name = prompt('Admin name: ');
}
if ($email === '') {
    $email = prompt('Admin email address: ');
}
if ($phone === '') {
    $phone = prompt('Phone number (optional, press Enter to skip): ', true);
}
if ($password === '') {
    fwrite(STDOUT, "Password (input may be visible; use a strong password): ");
    $password = (string)fgets(STDIN);
    $password = rtrim($password, "\r\n");
}

$emailValidated = filter_var($email, FILTER_VALIDATE_EMAIL);
if ($name === '' || strlen($name) > 120 || !$emailValidated || !is_account_email($email) || strlen($phone) > 32) {
    fwrite(STDERR, "Provide a valid name, email address, and phone number.\n");
    exit(1);
}
if (strlen($password) < 12
    || !preg_match('/[a-z]/', $password)
    || !preg_match('/[A-Z]/', $password)
    || !preg_match('/\d/', $password)
    || !preg_match('/[^A-Za-z0-9]/', $password)
) {
    fwrite(STDERR, "Password must be at least 12 characters and include uppercase, lowercase, number, and symbol characters.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);

if (!empty($args['sql'])) {
    // For hosts without shell access (e.g. InfinityFree): print SQL to run once in phpMyAdmin.
    $quote = static fn(?string $value): string => $value === null
        ? 'NULL'
        : "'" . str_replace(['\\', "'"], ['\\\\', "''"], $value) . "'";
    fwrite(STDOUT, "-- Run once in phpMyAdmin (SQL tab) on the app database. Do not save this output.\n");
    fwrite(STDOUT, sprintf(
        "INSERT INTO users (name, email, phone, password_hash, role, is_active, email_verified_at)\n"
        . "VALUES (%s, %s, %s, %s, 'admin', 1, NOW())\n"
        . "ON DUPLICATE KEY UPDATE name = VALUES(name), phone = VALUES(phone), password_hash = VALUES(password_hash),"
        . " role = 'admin', is_active = 1, auth_version = auth_version + 1, email_verified_at = NOW(),"
        . " verification_token_hash = NULL, verification_token_expires_at = NULL;\n",
        $quote($name),
        $quote((string)$emailValidated),
        $quote($phone !== '' ? $phone : null),
        $quote($hash)
    ));
    exit(0);
}

$pdo = db();

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? FOR UPDATE');
    $stmt->execute([$emailValidated]);
    $existingId = $stmt->fetchColumn();

    if ($existingId) {
        $update = $pdo->prepare('UPDATE users SET name = ?, phone = ?, password_hash = ?, role = \'admin\', is_active = 1, auth_version = auth_version + 1, email_verified_at = NOW(), verification_token_hash = NULL, verification_token_expires_at = NULL WHERE id = ?');
        $update->execute([$name, $phone !== '' ? $phone : null, $hash, (int)$existingId]);
        $userId = (int)$existingId;
        $action = 'updated';
    } else {
        $insert = $pdo->prepare("INSERT INTO users (name, email, phone, password_hash, role, is_active, email_verified_at) VALUES (?, ?, ?, ?, 'admin', 1, NOW())");
        $insert->execute([$name, $emailValidated, $phone !== '' ? $phone : null, $hash]);
        $userId = (int)$pdo->lastInsertId();
        $action = 'created';
    }

    $pdo->commit();
    fwrite(STDOUT, "Administrator account {$action} successfully (id: {$userId}, email: {$emailValidated}).\n");
    fwrite(STDOUT, "You can now sign in at /login.php with this account.\n");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Failed to create administrator: ' . $e->getMessage() . "\n");
    exit(1);
}
