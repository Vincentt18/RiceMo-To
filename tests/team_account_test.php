<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\team_account_test.php
// Team accounts made by an admin: input checks and temporary passwords.
require_once __DIR__ . '/../src/services/CheckoutQuoteService.php';
require_once __DIR__ . '/../src/services/TeamAccountService.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$rejects = static function (callable $call, string $message): void {
    try {
        $call();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException("Not rejected: $message");
};

[$name, $email, $phone, $role] = TeamAccountService::validate('  Ana   Cruz ', ' Ana.Cruz@Example.COM ', '0917 123 4567', 'rider');
$assertSame('Ana Cruz', $name, 'Name is tidied');
$assertSame('ana.cruz@example.com', $email, 'Email is lower-cased (any provider, not only Gmail)');
$assertSame('rider', $role, 'Role');
$assertSame(true, is_string($phone) && str_contains($phone, '917'), 'Phone is normalized');
$assertSame(null, TeamAccountService::validate('Ben', 'ben@example.com', '', 'staff')[2], 'Phone is optional');
$assertSame('admin', TeamAccountService::validate('Owner', 'o@example.com', '', 'admin')[3], 'Admins can be added');

$rejects(fn() => TeamAccountService::validate('', 'a@example.com', '', 'staff'), 'empty name');
$rejects(fn() => TeamAccountService::validate(str_repeat('x', 121), 'a@example.com', '', 'staff'), 'long name');
$rejects(fn() => TeamAccountService::validate('Ana', 'not-an-email', '', 'staff'), 'bad email');
$rejects(fn() => TeamAccountService::validate('Ana', 'a@example.com', '12345', 'staff'), 'bad phone');
$rejects(fn() => TeamAccountService::validate('Ana', 'a@example.com', '', 'customer'), 'customer role');
$rejects(fn() => TeamAccountService::validate('Ana', 'a@example.com', '', 'owner'), 'unknown role');

$seen = [];
for ($i = 0; $i < 200; $i++) {
    $password = TeamAccountService::temporaryPassword();
    $assertSame(1, preg_match('/^[A-HJ-NP-Za-hj-km-np-z2-9]{4}-[A-HJ-NP-Za-hj-km-np-z2-9]{4}-[A-HJ-NP-Za-hj-km-np-z2-9]{4}$/', $password), "Format: $password");
    $assertSame(0, preg_match('/[0O1lIi]/', $password), "No look-alike characters: $password");
    $seen[$password] = true;
}
$assertSame(200, count($seen), 'Passwords are random');
$assertSame(true, strlen(TeamAccountService::temporaryPassword()) >= 10, 'Meets the 10-character password rule');

echo "Team account tests passed.\n";
