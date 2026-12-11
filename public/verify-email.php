<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';
if (current_user()) { header('Location: /index.php'); exit; }

$error = (string)($_SESSION['pending_verification_error'] ?? '');
$notice = (string)($_SESSION['pending_verification_notice'] ?? '');
unset($_SESSION['pending_verification_notice']);
unset($_SESSION['pending_verification_error']);
$resendWait = max(0, (int)($_SESSION['verification_resend_available_at'] ?? 0) - time());

$email = filter_var(trim((string)($_GET['email'] ?? ($_POST['email'] ?? ($_SESSION['pending_verification_email'] ?? '')))), FILTER_VALIDATE_EMAIL) ?: '';
if ($email !== '') {
    $_SESSION['pending_verification_email'] = $email;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            throw new InvalidArgumentException('Your session expired. Please refresh the page and try again.');
        }

        $emailInput = trim((string)($_POST['email'] ?? ''));
        $email = filter_var($emailInput, FILTER_VALIDATE_EMAIL) ?: '';
        $code = preg_replace('/\s+/', '', trim((string)($_POST['code'] ?? ''))) ?? '';
        if (!$email || !is_account_email($email) || !preg_match('/^\d{6}$/', $code)) {
            throw new InvalidArgumentException('Enter your email address and the 6-digit verification code.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT id, name, email, is_active, email_verified_at, verification_token_hash, verification_token_expires_at FROM users WHERE email = ? FOR UPDATE');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        $verificationLimiter = new EmailVerificationLimiter($pdo);

        if (!$user) {
            $verificationLimiter->recordFailure($email);
            $pdo->commit();
            throw new InvalidArgumentException('We could not verify those details. Check the email and code, or register again.');
        }

        if (!empty($user['email_verified_at'])) {
            $clear = $pdo->prepare('UPDATE users SET verification_token_hash = NULL, verification_token_expires_at = NULL WHERE id = ?');
            $clear->execute([(int)$user['id']]);
            $pdo->commit();
            unset($_SESSION['pending_verification_code'], $_SESSION['pending_verification_email'], $_SESSION['verification_resend_available_at']);
            header('Location: /login.php?verify=already');
            exit;
        }

        if (!(int)$user['is_active']) {
            $verificationLimiter->recordFailure($email);
            $pdo->commit();
            throw new InvalidArgumentException('We could not verify those details. Check the email and code, or register again.');
        }

        $hash = verification_code_hash($code);
        $expiresAt = $user['verification_token_expires_at'] ? strtotime((string)$user['verification_token_expires_at']) : false;
        $storedHash = (string)($user['verification_token_hash'] ?? '');
        $validHash = $storedHash !== ''
            && (hash_equals($storedHash, $hash) || hash_equals($storedHash, hash('sha256', $code)));

        if (!$validHash || $expiresAt === false || $expiresAt < time()) {
            $attempts = $verificationLimiter->recordFailure($email);
            if ($attempts >= 5) {
                $clear = $pdo->prepare('UPDATE users SET verification_token_hash = NULL, verification_token_expires_at = NULL WHERE id = ?');
                $clear->execute([(int)$user['id']]);
            }
            $pdo->commit();
            throw new InvalidArgumentException('We could not verify those details. Check the email and code, or register again.');
        }

        $update = $pdo->prepare('UPDATE users SET email_verified_at = NOW(), verification_token_hash = NULL, verification_token_expires_at = NULL WHERE id = ?');
        $update->execute([(int)$user['id']]);
        $verificationLimiter->clearFailures($email);
        $pdo->commit();
        try {
            send_account_verified_email($user, $pdo);
        } catch (Throwable $mailError) {
            error_log('Account verification confirmation email failed: ' . $mailError->getMessage());
        }
        unset($_SESSION['pending_verification_code'], $_SESSION['pending_verification_email'], $_SESSION['verification_resend_available_at']);
        header('Location: /login.php?verified=1');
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
        $error = 'We could not verify your email right now. Please try again in a moment.';
    }
}

$pageTitle = 'Verify email — Rice Mo’To';
$loginPageStyles = true;
require __DIR__ . '/../src/includes/head.php';
?>
<body class="login-page verify-page">
<?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<main class="login-shell">
  <section class="login-showcase" aria-labelledby="verify-showcase-title">
    <div class="login-showcase-overlay" aria-hidden="true"></div>
    <a class="login-brand" href="/index.php" aria-label="Rice Mo’To home">
      <img src="/assets/images/rice-moto-seal.png" alt="">
      <span>Rice <strong>Mo’To</strong></span>
    </a>
    <div class="login-showcase-copy">
      <p class="login-showcase-kicker">One last step.</p>
      <h2 id="verify-showcase-title">Almost ready<br><em>to order.</em></h2>
      <p>Confirm your email address to activate your account, then sign in and get your first meal on its way.</p>
    </div>
    <div class="login-visual" aria-hidden="true">
      <div class="login-orbit login-orbit-one"></div>
      <div class="login-orbit login-orbit-two"></div>
      <div class="login-food-glow"></div>
      <div class="login-emblem">
        <span class="login-emblem-wave"></span>
        <span class="login-emblem-wave login-emblem-wave-2"></span>
        <span class="login-emblem-wave login-emblem-wave-3"></span>
        <span class="login-emblem-orbit"><i></i></span>
        <span class="login-emblem-core">
          <img src="/assets/images/rice-moto-seal.png" alt="" width="160" height="160">
        </span>
      </div>
      <div class="login-float-card login-float-card-time verify-step is-done">
        <span class="login-float-icon"><svg viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"></path></svg></span>
        <span><strong>Account created</strong><small>Step 1 · Done</small></span>
      </div>
      <div class="login-float-card login-float-card-favorites verify-step is-current">
        <span class="login-float-icon"><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"></rect><path d="m4 7 8 6 8-6"></path></svg></span>
        <span><strong>Verify your email</strong><small>Step 2 · In progress</small></span>
      </div>
      <div class="login-float-card login-float-card-order verify-step">
        <span class="login-float-icon"><svg viewBox="0 0 24 24"><path d="M6 8h12l-1 12H7z"></path><path d="M9 8V6a3 3 0 0 1 6 0v2"></path></svg></span>
        <span><strong>Start ordering</strong><small>Step 3 · Up next</small></span>
      </div>
    </div>
    <a class="login-back-link" href="/index.php"><span aria-hidden="true">←</span> Back to homepage</a>
  </section>

  <section class="login-auth" aria-labelledby="verification-title">
    <div class="login-auth-ambient" aria-hidden="true"></div>
    <div class="login-card verify-card<?= $error ? ' has-error' : '' ?>">
      <div class="login-card-topline" aria-hidden="true"></div>
      <span class="verify-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"></rect><path d="m4 7 8 6 8-6"></path><circle cx="18.5" cy="6.5" r="3.5" class="verify-icon-dot"></circle></svg>
      </span>
      <p class="login-eyebrow">Account verification</p>
      <h1 id="verification-title">Check your email</h1>
      <p class="login-description">Enter the 6-digit code we sent to <strong class="verify-email-sent"><?= h($email) ?></strong>. It expires in 15 minutes.</p>

      <?php if ($notice): ?>
        <p class="login-feedback login-feedback-success" role="status"><?= h($notice) ?></p>
      <?php endif; ?>
      <?php if ($error): ?>
        <p class="login-feedback login-feedback-error" role="alert"><?= h($error) ?></p>
      <?php endif; ?>

      <form method="post" class="login-form verify-form" data-verification-form>
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <div class="verify-code-field">
          <div class="login-label-row">
            <span class="verify-code-label" id="otp-code-label">Verification code</span>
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
              <input id="code-fallback" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="6-digit code" aria-label="Enter your 6-digit code" required>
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
        <button class="login-submit" type="submit">
          <span>Verify account</span>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"></path></svg>
        </button>
        <div class="login-divider"><span>Didn’t get it?</span></div>
        <button
          class="login-secondary verify-resend"
          type="submit"
          formaction="/resend-verification.php"
          formnovalidate
          data-resend-button
          data-resend-seconds="<?= $resendWait ?>"
          <?= $resendWait > 0 ? 'disabled' : '' ?>
        >Resend code</button>
        <p class="verify-countdown" role="status" aria-live="polite" data-resend-countdown></p>
      </form>
      <p class="login-legal">Used the wrong email? <a href="/register.php">Create your account again</a>.</p>
      <a class="login-mobile-home" href="/index.php">← Back to homepage</a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
<script src="<?= h(asset_url('/assets/js/verify-email.js')) ?>" defer></script>
