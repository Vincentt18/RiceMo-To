<?php
declare(strict_types=1);

/**
 * Starts the isolated test site for the browser tests (tests/e2e, run by Playwright): the same
 * TestEnvironment as the PHP API tests, with a customer, a kitchen (staff), a cook and an admin account and
 * the store open. Prints one JSON line with the address and accounts, then keeps the site running
 * until its standard input closes (Playwright closes it when the tests end).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    $env = TestEnvironment::get();
} catch (TestEnvironmentUnavailable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}
$env->reset();
$env->db->exec("UPDATE store_settings SET is_open=1, open_time='00:00:00', close_time='00:00:00' WHERE id=1");

$password = 'Correct-Horse-42';
$accounts = [];
$insert = $env->db->prepare('INSERT INTO users (name,email,phone,password_hash,role,staff_position,is_active,email_verified_at) VALUES (?,?,?,?,?,?,1,NOW())');
// Account key => [role, staff position, name]. "cook" is a staff account limited to the kitchen.
$people = [
    'customer' => ['customer', 'all', 'Juan Dela Cruz'],
    'staff' => ['staff', 'all', 'Kitchen Crew'],
    'cook' => ['staff', 'cook', 'Carla Cook'],
    'admin' => ['admin', 'all', 'Store Admin'],
];
foreach ($people as $key => [$role, $position, $name]) {
    $email = "{$key}@example.test";
    $insert->execute([$name, $email, '09171234567', password_hash($password, PASSWORD_DEFAULT), $role, $position]);
    $accounts[$key] = ['email' => $email, 'password' => $password, 'name' => $name];
}

// aiStateFile: the fake AI service (tests/Support/fake-ai.php); a test queues its reply there.
echo json_encode(['baseUrl' => $env->baseUrl, 'accounts' => $accounts, 'aiStateFile' => $env->aiStateFile]), "\n";
fflush(STDOUT);
while (!feof(STDIN)) {
    fgets(STDIN);
}
