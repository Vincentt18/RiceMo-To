<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';
header('Cache-Control: no-store');
if (current_user()) {
    header('Location: /profile.php');
    exit;
}

$error = (string)($_SESSION['password_reset_error'] ?? '');
$notice = (string)($_SESSION['password_reset_notice'] ?? '');
unset($_SESSION['password_reset_error'], $_SESSION['password_reset_notice']);
$email = trim((string)($_POST['email'] ?? ($_SESSION['pending_password_reset_email'] ?? '')));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            throw new InvalidArgumentException('Your session expired. Please refresh the page and try again.');
        }

        $email = strtolower(trim($email));
        $code = trim((string)($_POST['code'] ?? ''));
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_account_email($email) || !preg_match('/^\d{6}$/', $code)) {
            throw new InvalidArgumentException('Enter the email address and 6-digit code, then try again.');
        }
        if (strlen($newPassword) < 10) {
            throw new InvalidArgumentException('Your new password must be at least 10 characters long.');
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            throw new InvalidArgumentException('The new passwords do not match.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        $limiter = new PasswordResetLimiter($pdo);
        $reset = $limiter->lock($email);
        $stmt = $pdo->prepare('SELECT id,is_active FROM users WHERE email=? FOR UPDATE');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        $storedHash = (string)($reset['code_hash'] ?? '');
        $expiresAt = $reset['expires_at'] ? strtotime((string)$reset['expires_at']) : false;
        $valid = $storedHash !== ''
            && hash_equals($storedHash, verification_code_hash($code))
            && $expiresAt !== false
            && $expiresAt >= time()
            && $user
            && (int)$user['is_active'];

        if (!$valid) {
            $limiter->recordFailure($email);
            $pdo->commit();
            throw new InvalidArgumentException('We could not verify that reset code. Request a new code and try again.');
        }

        $pdo->prepare('UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?')
            ->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int)$user['id']]);
        $limiter->invalidate($email);
        (new LoginAttemptLimiter($pdo))->clearEmail($email);
        $pdo->commit();
        unset($_SESSION['pending_password_reset_email']);
        $_SESSION['password_reset_success'] = true;
        header('Location: /login.php');
        exit;
    } catch (InvalidArgumentException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        report_error($e);
        $error = 'We could not reset your password right now. Please try again.';
    }
}

$pageTitle = 'Reset password — Rice Mo’To';
$loginPageStyles = true;
require __DIR__ . '/../src/includes/head.php';
?>
<body class="login-page recover-page">
<?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<main class="login-shell">
  <section class="login-showcase" aria-labelledby="reset-showcase-title">
    <div class="login-showcase-overlay" aria-hidden="true"></div>
    <a class="login-brand" href="/index.php" aria-label="Rice Mo’To home">
      <img src="/assets/images/rice-moto-seal.png" alt="">
      <span>Rice <strong>Mo’To</strong></span>
    </a>
    <div class="login-showcase-copy">
      <p class="login-showcase-kicker">Account recovery.</p>
      <h2 id="reset-showcase-title">Fresh start,<br><em>new password.</em></h2>
      <p>Enter the code from your email, choose a new password, and you’ll be signing in again in seconds.</p>
    </div>
    <a class="login-back-link" href="/index.php"><span aria-hidden="true">←</span> Back to homepage</a>
  </section>

  <section class="login-auth" aria-labelledby="reset-title">
    <div class="login-auth-ambient" aria-hidden="true"></div>
    <div class="login-card verify-card reset-card<?= $error !== '' ? ' has-error' : '' ?>">
      <div class="login-card-topline" aria-hidden="true"></div>
      <span class="verify-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 7.5-2"></path><path d="M12 14v2"></path></svg>
      </span>
      <p class="login-eyebrow">Account recovery</p>
      <h1 id="reset-title">Reset your password</h1>
      <p class="login-description">Enter the 6-digit code from your email and choose a new password. The code expires in 15 minutes.</p>

      <?php if ($notice !== ''): ?>
        <p class="login-feedback login-feedback-success" role="status"><?= h($notice) ?></p>
      <?php endif; ?>
      <?php if ($error !== ''): ?>
        <p class="login-feedback login-feedback-error" role="alert"><?= h($error) ?></p>
      <?php endif; ?>

      <form method="post" class="login-form verify-form" data-verification-form>
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <div class="verify-code-field">
          <div class="login-label-row">
            <span class="verify-code-label" id="otp-code-label">Reset code</span>
            <button class="verify-clear" type="button" data-otp-reset hidden>Clear</button>
          </div>
          <div class="otp-digit-row verify-otp-row" role="group" aria-labelledby="otp-code-label" data-otp-row hidden>
            <?php for ($digitIndex = 0; $digitIndex < 6; $digitIndex++): ?>
              <input
                type="text"
                class="otp-digit"
                inputmode="numeric"
                autocomplete="<?= $digitIndex === 0 ? 'one-time-code' : 'off' ?>"
                maxlength="6"
                aria-label="Digit <?= $digitIndex + 1 ?> of 6"
                data-otp-digit
                required
                disabled
              >
              <?php if ($digitIndex === 2): ?><span class="verify-otp-sep" aria-hidden="true"></span><?php endif; ?>
            <?php endfor; ?>
          </div>
          <input type="hidden" name="code" data-otp-value disabled>
          <noscript>
            <div class="login-input-wrap verify-noscript">
              <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="6-digit code" aria-label="Reset code" required>
            </div>
          </noscript>
        </div>
        <div class="form-field">
          <label for="email">Email address</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"></rect><path d="m4 7 8 6 8-6"></path></svg>
            <input id="email" name="email" type="email" autocomplete="email" autocapitalize="none" placeholder="name@example.com" required value="<?= h($email) ?>">
          </div>
        </div>
        <div class="form-field">
          <div class="login-label-row">
            <label for="new-password">New password</label>
            <span class="register-hint" id="new-password-hint">At least 10 characters</span>
          </div>
          <div class="signin-password-control login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg>
            <input id="new-password" name="new_password" type="password" minlength="10" autocomplete="new-password" placeholder="Create a new password" aria-describedby="new-password-hint" required>
            <button class="signin-password-toggle" type="button" data-password-toggle aria-controls="new-password" aria-pressed="false" aria-label="Show password">Show</button>
          </div>
        </div>
        <div class="form-field">
          <label for="confirm-password">Confirm new password</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path><path d="m9.5 15 1.8 1.8 3.2-3.3"></path></svg>
            <input id="confirm-password" name="confirm_password" type="password" minlength="10" autocomplete="new-password" placeholder="Type it again" required>
          </div>
        </div>
        <button class="login-submit" type="submit">
          <span>Reset password</span>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"></path></svg>
        </button>
      </form>

      <div class="login-divider"><span>Didn’t get a code?</span></div>
      <a class="login-secondary" href="/forgot-password.php">Send another code</a>
      <p class="login-legal">Remembered it? <a href="/login.php">Back to sign in</a>.</p>
      <a class="login-mobile-home" href="/index.php">← Back to homepage</a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
<script src="<?= h(asset_url('/assets/js/verify-email.js')) ?>" defer></script>
