<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';
header('Cache-Control: no-store');
if (current_user()) {
    header('Location: /profile.php');
    exit;
}

$error = '';
$notice = (string)($_SESSION['password_reset_notice'] ?? '');
unset($_SESSION['password_reset_notice']);
$email = trim((string)($_POST['email'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            throw new InvalidArgumentException('Your session expired. Please refresh the page and try again.');
        }

        $email = strtolower($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_account_email($email)) {
            throw new InvalidArgumentException('Enter a valid email address.');
        }

        $pdo = db();
        $user = null;
        $code = null;
        $pdo->beginTransaction();
        $limiter = new PasswordResetLimiter($pdo);
        $limiter->reserveSend($email);

        $stmt = $pdo->prepare('SELECT id,name,email,is_active FROM users WHERE email=? FOR UPDATE');
        $stmt->execute([$email]);
        $candidate = $stmt->fetch();
        if ($candidate && (int)$candidate['is_active']) {
            $user = $candidate;
            $code = (string)random_int(100000, 999999);
            $limiter->storeCode(
                $email,
                verification_code_hash($code),
                new DateTimeImmutable('+15 minutes')
            );
        }
        $pdo->commit();

        if ($user && $code !== null) {
            try {
                if (!smtp_is_configured()) {
                    throw new RuntimeException('SMTP is not configured.');
                }
                send_password_reset_email($user, $code, $pdo);
            } catch (Throwable $mailError) {
                error_log('Password reset email failed: ' . $mailError->getMessage());
                try {
                    $pdo->beginTransaction();
                    $limiter->invalidate($email, false);
                    $pdo->commit();
                } catch (Throwable $cleanupError) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('Could not invalidate unsent password reset code: ' . $cleanupError->getMessage());
                }
            }
        }

        $_SESSION['pending_password_reset_email'] = $email;
        $_SESSION['password_reset_notice'] = 'If an active account matches that email, a reset code will be sent. Check your inbox and spam folder.';
        header('Location: /reset-password.php');
        exit;
    } catch (InvalidArgumentException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    } catch (PasswordResetRateLimitException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['pending_password_reset_email'] = $email;
        $_SESSION['password_reset_notice'] = 'If an active account matches that email, a reset code will be sent. Check your inbox and spam folder.';
        header('Location: /reset-password.php');
        exit;
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        report_error($e);
        $error = 'We could not process that request right now. Please try again.';
    }
}

$pageTitle = 'Forgot password — Rice Mo’To';
$loginPageStyles = true;
require __DIR__ . '/../src/includes/head.php';
?>
<body class="login-page recover-page">
<?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<main class="login-shell">
  <section class="login-showcase" aria-labelledby="recover-showcase-title">
    <div class="login-showcase-overlay" aria-hidden="true"></div>
    <a class="login-brand" href="/index.php" aria-label="Rice Mo’To home">
      <img src="/assets/images/rice-moto-seal.png" alt="">
      <span>Rice <strong>Mo’To</strong></span>
    </a>
    <div class="login-showcase-copy">
      <p class="login-showcase-kicker">Account recovery.</p>
      <h2 id="recover-showcase-title">Locked out?<br><em>We’ve got you.</em></h2>
      <p>Reset your password in two quick steps and get back to your favorite meals.</p>
    </div>
    <a class="login-back-link" href="/index.php"><span aria-hidden="true">←</span> Back to homepage</a>
  </section>

  <section class="login-auth" aria-labelledby="recover-title">
    <div class="login-auth-ambient" aria-hidden="true"></div>
    <div class="login-card recover-card">
      <div class="login-card-topline" aria-hidden="true"></div>
      <span class="verify-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24"><circle cx="8" cy="15" r="4"></circle><path d="m10.8 12.2 8.7-8.7M16 7l2.5 2.5M13.5 9.5 16 12"></path></svg>
      </span>
      <p class="login-eyebrow">Account recovery</p>
      <h1 id="recover-title">Forgot your password?</h1>
      <p class="login-description">Enter the email address on your account. If it matches an active account, we’ll email you a 6-digit reset code.</p>

      <?php if ($notice !== ''): ?>
        <p class="login-feedback login-feedback-success" role="status"><?= h($notice) ?></p>
      <?php endif; ?>
      <?php if ($error !== ''): ?>
        <p class="login-feedback login-feedback-error" role="alert"><?= h($error) ?></p>
      <?php endif; ?>

      <form method="post" class="login-form">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <div class="form-field">
          <label for="email">Email address</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"></rect><path d="m4 7 8 6 8-6"></path></svg>
            <input id="email" name="email" type="email" autocomplete="email" autocapitalize="none" placeholder="name@example.com" required value="<?= h($email) ?>">
          </div>
        </div>
        <button class="login-submit" type="submit">
          <span>Send reset code</span>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"></path></svg>
        </button>
      </form>

      <ol class="recover-steps" aria-label="How password reset works">
        <li><span>1</span>Get a 6-digit code by email</li>
        <li><span>2</span>Enter it and choose a new password</li>
      </ol>

      <div class="login-divider"><span>Remembered it?</span></div>
      <a class="login-secondary" href="/login.php">Back to sign in</a>
      <a class="login-mobile-home" href="/index.php">← Back to homepage</a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
