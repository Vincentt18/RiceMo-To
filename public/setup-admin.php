<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
load_project_env();

$pdo = db();
$setupToken = trim((string)env_value('ADMIN_BOOTSTRAP_TOKEN'));
$activeAdminCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn();
if (strlen($setupToken) < 32 || $activeAdminCount > 0) {
    // Setup is closed. Explain why instead of a bare "Not found", which looked like a missing file.
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    if ($activeAdminCount > 0) {
        $title = 'An administrator already exists';
        $body = 'Administrator setup only works once, on a fresh database. This database already has an active admin account '
            . '(for example, one imported from your local phpMyAdmin export). <a href="/login.php">Sign in</a> with that account, '
            . 'or use <a href="/forgot-password.php">Forgot password</a> if you don&rsquo;t know its password.';
    } else {
        $title = 'Administrator setup is not enabled';
        $body = 'No setup secret was found in <code>htdocs/.env</code>. Open your private installer '
            . '(<code>/install-&hellip;.php</code>, see <code>INSTALLER-URL.txt</code>), submit the form, '
            . 'and it will show a setup secret and a link back to this page.';
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($title) . '</title></head><body style="font:16px/1.6 system-ui,sans-serif;max-width:36rem;margin:4rem auto;padding:0 1.25rem;color:#18181b">'
        . '<h1 style="font-size:1.5rem">' . h($title) . '</h1><p>' . $body . '</p></body></html>';
    exit;
}

$error = '';
$name = '';
$email = '';
$phone = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $setupAttempts = (int)($_SESSION['admin_bootstrap_attempts'] ?? 0);
    if ($setupAttempts >= 5) {
        http_response_code(429);
        $error = 'Too many setup attempts. Close this browser session and verify the setup secret before trying again.';
    } else {
        try {
            $csrf = (string)($_POST['csrf_token'] ?? '');
            $sessionCsrf = (string)($_SESSION['csrf_token'] ?? '');
            if ($csrf === '' || $sessionCsrf === '' || !hash_equals($sessionCsrf, $csrf)) {
                throw new InvalidArgumentException('Your session expired. Refresh the page and try again.');
            }

            $providedToken = (string)($_POST['setup_token'] ?? '');
            if ($providedToken === '' || !hash_equals($setupToken, $providedToken)) {
                $_SESSION['admin_bootstrap_attempts'] = $setupAttempts + 1;
                throw new InvalidArgumentException('The setup secret is not valid.');
            }

            $name = trim((string)($_POST['name'] ?? ''));
            $emailInput = strtolower(trim((string)($_POST['email'] ?? '')));
            $email = $emailInput;
            $phone = trim((string)($_POST['phone'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $passwordConfirmation = (string)($_POST['password_confirmation'] ?? '');
            $validatedEmail = filter_var($emailInput, FILTER_VALIDATE_EMAIL);
            if ($name === '' || strlen($name) > 120 || !$validatedEmail || !is_account_email($emailInput) || strlen($phone) > 32) {
                throw new InvalidArgumentException('Enter a valid name, email address, and phone number.');
            }
            if (!hash_equals($password, $passwordConfirmation)) {
                throw new InvalidArgumentException('The password confirmation does not match.');
            }
            if (strlen($password) < 12
                || !preg_match('/[a-z]/', $password)
                || !preg_match('/[A-Z]/', $password)
                || !preg_match('/\d/', $password)
                || !preg_match('/[^A-Za-z0-9]/', $password)) {
                throw new InvalidArgumentException('Use at least 12 characters with uppercase, lowercase, number, and symbol characters.');
            }

            $pdo->beginTransaction();
            $lock = $pdo->query("SELECT GET_LOCK('rice_moto_admin_bootstrap', 10)")->fetchColumn();
            if ((int)$lock !== 1) {
                throw new RuntimeException('Another setup request is already in progress.');
            }
            try {
                $stillAvailable = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1")->fetchColumn() === 0;
                if (!$stillAvailable) {
                    throw new DomainException('Administrator setup is no longer available.');
                }

                $hash = password_hash($password, PASSWORD_DEFAULT);
                $existing = $pdo->prepare('SELECT id FROM users WHERE email=? FOR UPDATE');
                $existing->execute([$validatedEmail]);
                $existingId = $existing->fetchColumn();
                if ($existingId) {
                    $update = $pdo->prepare("UPDATE users SET name=?,phone=?,password_hash=?,role='admin',is_active=1,auth_version=auth_version+1,email_verified_at=NOW(),verification_token_hash=NULL,verification_token_expires_at=NULL WHERE id=?");
                    $update->execute([$name, $phone !== '' ? $phone : null, $hash, (int)$existingId]);
                } else {
                    $insert = $pdo->prepare("INSERT INTO users (name,email,phone,password_hash,role,is_active,email_verified_at) VALUES (?,?,?,?,'admin',1,NOW())");
                    $insert->execute([$name, $validatedEmail, $phone !== '' ? $phone : null, $hash]);
                }
                $pdo->commit();
                unset($_SESSION['admin_bootstrap_attempts']);
                $_SESSION['admin_setup_success'] = true;
                header('Location: /login.php');
                exit;
            } finally {
                $pdo->query("SELECT RELEASE_LOCK('rice_moto_admin_bootstrap')")->fetchColumn();
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }
        } catch (InvalidArgumentException|DomainException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Administrator bootstrap failed: ' . (string)$e);
            $error = 'Administrator setup could not be completed. Check the server log and try again.';
        }
    }
}

$pageTitle = 'Set up administrator — Rice Mo’To';
$accountPageStyles = true;
require __DIR__ . '/../src/includes/head.php';
?>
<body>
<main class="mx-auto max-w-md px-5 py-16">
  <div class="signin-card rounded-3xl border border-zinc-200 bg-white p-7 shadow-sm">
    <p class="text-sm font-bold uppercase tracking-widest text-amber-700">One-time setup</p>
    <h1 class="mt-2 font-display text-3xl font-extrabold">Create the first administrator</h1>
    <p class="mt-3 text-sm text-zinc-600">This page is disabled automatically after the first active administrator is created. Remove <code>ADMIN_BOOTSTRAP_TOKEN</code> from the environment after setup.</p>
    <?php if ($error !== ''): ?><p role="alert" class="mt-5 rounded-xl bg-red-50 p-3 text-sm text-red-800"><?= h($error) ?></p><?php endif; ?>
    <form method="post" class="mt-7">
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <div class="form-field"><label for="setup-token">Setup secret</label><input id="setup-token" name="setup_token" type="password" autocomplete="off" required></div>
      <div class="form-field"><label for="name">Admin name</label><input id="name" name="name" autocomplete="name" maxlength="120" required value="<?= h($name) ?>"></div>
      <div class="form-field"><label for="email">Email address</label><input id="email" name="email" type="email" autocomplete="email" required value="<?= h($email) ?>"></div>
      <div class="form-field"><label for="phone">Mobile number <span>(optional)</span></label><input id="phone" name="phone" type="tel" autocomplete="tel" maxlength="32" value="<?= h($phone) ?>"></div>
      <div class="form-field"><label for="password">Password</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="12" required><p class="mt-2 text-xs text-zinc-500">At least 12 characters with uppercase, lowercase, number, and symbol.</p></div>
      <div class="form-field"><label for="password-confirmation">Confirm password</label><input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required></div>
      <button class="primary-button mt-2 w-full" type="submit">Create administrator</button>
    </form>
  </div>
</main>
</body>
</html>
