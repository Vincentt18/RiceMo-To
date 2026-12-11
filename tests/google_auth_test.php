<?php
declare(strict_types=1);

// Run: C:\xampp\php\php.exe tests\google_auth_test.php
// "Continue with Google": the sign-in URL (PKCE), state checks, ID token checks, and how a
// Google profile is matched to an account (linking by email, taking over unverified sign-ups).
require_once __DIR__ . '/../src/config/database.php';
require_once __DIR__ . '/../src/middleware/auth_guard.php';
require_once __DIR__ . '/../src/includes/http_client.php';
require_once __DIR__ . '/../src/services/Money.php';
require_once __DIR__ . '/../src/services/OrderStatusRules.php';
require_once __DIR__ . '/../src/services/OrderNotificationService.php';
require_once __DIR__ . '/../src/services/PayMongoService.php';
require_once __DIR__ . '/../src/includes/service_helpers.php';
require_once __DIR__ . '/../src/services/GoogleAuthService.php';

$assertSame = static function (mixed $expected, mixed $actual, string $message): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
};
$expectFailure = static function (callable $action, string $message): void {
    try {
        $action();
    } catch (GoogleAuthException) {
        return;
    }
    throw new RuntimeException($message);
};

// ---- Sign-in URL ------------------------------------------------------------------------------
// base64url(SHA-256(verifier)), cross-checked with .NET's SHA256.
$assertSame('9zJUArbcJEBdLGfN5pEePigdmAmKPm_EpnLSlYqv1JM',GoogleAuthService::codeChallenge('dBjftJeZ4CVP-mJ92K9KRtQyqzEFwRQEuqWnDSvLOyE'), 'PKCE S256 challenge');
$url = GoogleAuthService::authorizationUrl('st', 'no', 'dBjftJeZ4CVP-mJ92K9KRtQyqzEFwRQEuqWnDSvLOyE', '123-abc.apps.googleusercontent.com', 'https://ricemoto.example/auth/google-callback.php');
parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
$assertSame('https://accounts.google.com/o/oauth2/v2/auth', strtok($url, '?'), 'Google authorization endpoint');
$assertSame('code', $query['response_type'], 'Authorization-code flow');
$assertSame('openid email profile', $query['scope'], 'Only name and email are requested');
$assertSame('https://ricemoto.example/auth/google-callback.php', $query['redirect_uri'], 'Redirect URI');
$assertSame('S256', $query['code_challenge_method'], 'PKCE method');
$assertSame('st', $query['state'], 'State sent');
$assertSame('no', $query['nonce'], 'Nonce sent');

// ---- State ------------------------------------------------------------------------------------
$session = [];
$_SERVER['HTTP_HOST'] = 'ricemoto.example';
putenv('GOOGLE_CLIENT_ID=123-abc.apps.googleusercontent.com');
GoogleAuthService::begin($session);
$state = $session['google_oauth']['state'];
$flow = GoogleAuthService::takeFlow($session, $state, time());
$assertSame($state, $flow['state'], 'Matching state accepted');
$assertSame(false, isset($session['google_oauth']), 'A state works only once');
$expectFailure(fn () => GoogleAuthService::takeFlow($session, $state, time()), 'Reused state accepted');
GoogleAuthService::begin($session);
$expectFailure(fn () => GoogleAuthService::takeFlow($session, 'forged', time()), 'Wrong state accepted');
GoogleAuthService::begin($session);
$state = $session['google_oauth']['state'];
$expectFailure(fn () => GoogleAuthService::takeFlow($session, $state, time() + 700), 'Expired state accepted');

// ---- ID token claims --------------------------------------------------------------------------
$now = 1_800_000_000;
$client = '123-abc.apps.googleusercontent.com';
$claims = ['iss' => 'https://accounts.google.com', 'aud' => $client, 'sub' => '1098765', 'email' => 'Ana.Cruz@Gmail.com',
    'email_verified' => true, 'name' => '  Ana   Cruz ', 'nonce' => 'n1', 'iat' => $now - 5, 'exp' => $now + 3600];
$profile = GoogleAuthService::validateClaims($claims, $client, 'n1', $now);
$assertSame(['sub' => '1098765', 'email' => 'ana.cruz@gmail.com', 'name' => 'Ana Cruz'], $profile, 'Profile from a good token');
$token = 'x.' . rtrim(strtr(base64_encode((string)json_encode($claims)), '+/', '-_'), '=') . '.y';
$assertSame('1098765', GoogleAuthService::decodeIdToken($token)['sub'], 'Token payload decoded');
$expectFailure(fn () => GoogleAuthService::decodeIdToken('not-a-token'), 'Malformed token accepted');
$expectFailure(fn () => GoogleAuthService::validateClaims(['aud' => 'other-client'] + $claims, $client, 'n1', $now), 'Token for another site accepted');
$expectFailure(fn () => GoogleAuthService::validateClaims(['iss' => 'https://evil.example'] + $claims, $client, 'n1', $now), 'Wrong issuer accepted');
$expectFailure(fn () => GoogleAuthService::validateClaims($claims, $client, 'other-nonce', $now), 'Wrong nonce accepted');
$expectFailure(fn () => GoogleAuthService::validateClaims(['exp' => $now - 120] + $claims, $client, 'n1', $now), 'Expired token accepted');
$expectFailure(fn () => GoogleAuthService::validateClaims(['email_verified' => false] + $claims, $client, 'n1', $now), 'Unverified Google email accepted');
$expectFailure(fn () => GoogleAuthService::validateClaims(['email' => 'nobody'] + $claims, $client, 'n1', $now), 'Bad email accepted');
$expectFailure(fn () => GoogleAuthService::validateClaims($claims, '', 'n1', $now), 'Accepted with no client ID configured');
$assertSame('1098765', GoogleAuthService::validateClaims(['email_verified' => 'true'] + $claims, $client, 'n1', $now)['sub'], 'String "true" email_verified');

// ---- Matching a profile to an account ---------------------------------------------------------
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, phone TEXT NULL,
    password_hash TEXT NULL, role TEXT NOT NULL DEFAULT 'customer', is_active INTEGER NOT NULL DEFAULT 1, auth_version INTEGER NOT NULL DEFAULT 0,
    email_verified_at TEXT NULL, verification_token_hash TEXT NULL, verification_token_expires_at TEXT NULL, google_sub TEXT NULL UNIQUE)");
$add = $pdo->prepare('INSERT INTO users (name,email,password_hash,role,is_active,email_verified_at,google_sub) VALUES (?,?,?,?,?,?,?)');
$add->execute(['Ben Staff', 'Ben@Example.com', 'hash-ben', 'staff', 1, '2026-01-01 00:00:00', null]);
$add->execute(['Squatter', 'cara@example.com', 'hash-squatter', 'customer', 1, null, null]);
$add->execute(['Dan', 'dan@example.com', 'hash-dan', 'customer', 1, '2026-01-01 00:00:00', 'g-other']);
$add->execute(['Eve', 'eve@example.com', 'hash-eve', 'customer', 0, '2026-01-01 00:00:00', null]);
$row = static fn (string $email) => $pdo->query("SELECT * FROM users WHERE LOWER(email)='{$email}'")->fetch();

$assertSame(null, GoogleAuthService::findAccount($pdo, ['sub' => 'g-new', 'email' => 'new@example.com', 'name' => 'New']), 'Unknown person must sign up');

$ben = GoogleAuthService::findAccount($pdo, ['sub' => 'g-ben', 'email' => 'ben@example.com', 'name' => 'Ben']);
$assertSame('staff', $ben['role'], 'Existing verified account linked by email, any letter case and role');
$assertSame('g-ben', $row('ben@example.com')['google_sub'], 'Google id saved on the account');
$assertSame('hash-ben', $row('ben@example.com')['password_hash'], 'Verified account keeps its password');
$assertSame((int)$ben['id'], (int)GoogleAuthService::findAccount($pdo, ['sub' => 'g-ben', 'email' => 'ben-renamed@gmail.com', 'name' => 'Ben'])['id'], 'Found by Google id even if the Gmail address changed');

$cara = GoogleAuthService::findAccount($pdo, ['sub' => 'g-cara', 'email' => 'cara@example.com', 'name' => 'Cara']);
$caraRow = $row('cara@example.com');
$assertSame(null, $caraRow['password_hash'], 'Unverified sign-up loses the password someone else may have set');
$assertSame(true, $caraRow['email_verified_at'] !== null, 'Email now verified through Google');
$assertSame(1, (int)$caraRow['auth_version'], 'Old sessions of the unverified account are ended');
$assertSame(1, $cara['auth_version'], 'New session uses the new auth version');

$expectFailure(fn () => GoogleAuthService::findAccount($pdo, ['sub' => 'g-intruder', 'email' => 'dan@example.com', 'name' => 'X']), 'Email linked to another Google account was taken over');
$expectFailure(fn () => GoogleAuthService::findAccount($pdo, ['sub' => 'g-eve', 'email' => 'eve@example.com', 'name' => 'Eve']), 'Inactive account signed in');
$assertSame(false, $pdo->inTransaction(), 'No transaction left open after a refusal');

$pdo->beginTransaction();
$new = GoogleAuthService::createAccount($pdo, ['sub' => 'g-new', 'email' => 'new@example.com', 'name' => 'New'], 'New Person', '+639171234567');
$pdo->commit();
$newRow = $row('new@example.com');
$assertSame(['customer', null, 'g-new', '+639171234567'], [$newRow['role'], $newRow['password_hash'], $newRow['google_sub'], $newRow['phone']], 'Google sign-up makes a customer without a password');
$assertSame(true, $newRow['email_verified_at'] !== null, 'Google sign-up is verified');
$assertSame((int)$newRow['id'], (int)GoogleAuthService::findAccount($pdo, ['sub' => 'g-new', 'email' => 'new@example.com', 'name' => 'New'])['id'], 'Signs in next time');
$assertSame($new['id'], (int)$newRow['id'], 'Created session user matches');

echo "Google sign-in tests passed.\n";
