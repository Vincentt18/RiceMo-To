<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';
if (current_user()) { header('Location: /index.php'); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            throw new InvalidArgumentException('Your session expired. Please refresh the page and try again.');
        }
        if (($_POST['accept_policies'] ?? '') !== '1') {
            throw new InvalidArgumentException('Please read and accept the Privacy Notice and Terms to create an account.');
        }
        $name = trim((string)($_POST['name'] ?? ''));
        $emailInput = trim((string)($_POST['email'] ?? ''));
        $email = filter_var($emailInput, FILTER_VALIDATE_EMAIL);
        $phone = trim((string)($_POST['phone'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ($name === '' || strlen($name) > 120 || !$email || !is_account_email($email) || strlen($phone) > 32 || strlen($password) < 10) {
            throw new InvalidArgumentException('Enter your name, a valid email address, and a password of at least 10 characters.');
        }

        $pdo = db();
        $pdo->beginTransaction();

        $stmt = $pdo->prepare('SELECT id, email_verified_at FROM users WHERE email = ? FOR UPDATE');
        $stmt->execute([$email]);
        $existing = $stmt->fetch();

        if ($existing && !empty($existing['email_verified_at'])) {
            $pdo->rollBack();
            throw new InvalidArgumentException('We could not complete registration with those details. Please check them or sign in.');
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($existing) {
            $userId = (int)$existing['id'];
            $update = $pdo->prepare("UPDATE users SET name = ?, phone = ?, password_hash = ?, role = CASE WHEN role = 'admin' THEN 'admin' ELSE 'customer' END, is_active = 1, auth_version = auth_version + 1, email_verified_at = NULL, verification_token_hash = NULL, verification_token_expires_at = NULL WHERE id = ?");
            $update->execute([$name, $phone !== '' ? $phone : null, $passwordHash, $userId]);
        } else {
            $insert = $pdo->prepare("INSERT INTO users (name, email, phone, password_hash, role, is_active, email_verified_at) VALUES (?, ?, ?, ?, 'customer', 1, NULL)");
            $insert->execute([$name, $email, $phone !== '' ? $phone : null, $passwordHash]);
            $userId = (int)$pdo->lastInsertId();
        }

        $user = ['id' => $userId, 'name' => $name, 'email' => $email];
        record_policy_acceptance($pdo, $userId, 'registration');
        (new EmailVerificationLimiter($pdo))->reserveSend($email);
        $code = create_email_verification($user, $pdo);

        try {
            if (!smtp_is_configured()) {
                throw new RuntimeException('SMTP is not configured.');
            }
            send_account_verification_email($user, $code, $pdo);
            $pdo->commit();
            unset($_SESSION['pending_verification_code'], $_SESSION['pending_verification_email'], $_SESSION['pending_verification_notice']);
            $_SESSION['pending_verification_email'] = $email;
            $_SESSION['pending_verification_notice'] = 'Your account is created. Check your inbox (and spam folder) for the code.';
            $_SESSION['verification_resend_available_at'] = time() + 60;
            header('Location: /verify-email.php');
            exit;
        } catch (Throwable $mailError) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Verification email failed: ' . $mailError->getMessage());
            $error = "We couldn't send the code. Please try again in a moment.";
        }
    } catch (EmailVerificationRateLimitException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = "We couldn't send the code. Please try again in a moment.";
    } catch (InvalidArgumentException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e->getCode() === '23000') {
            $error = 'We could not complete registration with those details. Please check them or sign in.';
        } else {
            report_error($e);
            $error = 'Registration is temporarily unavailable. Please try again.';
        }
    } catch (RuntimeException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        report_error($e);
        $error = 'Registration is temporarily unavailable. Please try again.';
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        report_error($e);
        $error = 'Registration is temporarily unavailable. Please try again.';
    }
}
$pageTitle = 'Create account — Rice Mo’To';
$loginPageStyles = true;
require __DIR__ . '/../src/includes/head.php';
?>
<body class="login-page register-page">
<?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<main class="login-shell">
  <section class="login-showcase" aria-labelledby="register-showcase-title">
    <div class="login-showcase-overlay" aria-hidden="true"></div>
    <a class="login-brand" href="/index.php" aria-label="Rice Mo’To home">
      <img src="/assets/images/rice-moto-seal.png" alt="">
      <span>Rice <strong>Mo’To</strong></span>
    </a>
    <div class="login-showcase-copy">
      <p class="login-showcase-kicker">Join the table.</p>
      <h2 id="register-showcase-title">Your next favorite<br><em>starts right here.</em></h2>
      <p>Create an account to order faster, keep your go-to meals close, and follow every delivery to your door.</p>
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
      <div class="login-float-card login-float-card-time">
        <span class="login-float-icon">
          <svg viewBox="0 0 24 24"><path d="M12 21s-6-5.5-6-10a6 6 0 0 1 12 0c0 4.5-6 10-6 10z"></path><circle cx="12" cy="11" r="2.2"></circle></svg>
        </span>
        <span><strong>Track every order</strong><small>From kitchen to door</small></span>
      </div>
      <div class="login-float-card login-float-card-favorites">
        <span class="login-float-icon login-float-icon-3d">
          <svg viewBox="0 0 64 64" aria-hidden="true" focusable="false">
            <defs>
              <radialGradient id="lb3d-top" cx="35%" cy="25%" r="80%">
                <stop offset="0" stop-color="#ffd27a"></stop>
                <stop offset=".45" stop-color="#e98a1c"></stop>
                <stop offset="1" stop-color="#9a4a10"></stop>
              </radialGradient>
              <linearGradient id="lb3d-bottom" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#f2a443"></stop>
                <stop offset="1" stop-color="#a5561a"></stop>
              </linearGradient>
              <linearGradient id="lb3d-patty" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#8a4720"></stop>
                <stop offset="1" stop-color="#3b1c0b"></stop>
              </linearGradient>
              <linearGradient id="lb3d-cheese" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#ffe066"></stop>
                <stop offset="1" stop-color="#f59e0b"></stop>
              </linearGradient>
              <linearGradient id="lb3d-tomato" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#ff6b4a"></stop>
                <stop offset="1" stop-color="#c22d18"></stop>
              </linearGradient>
              <linearGradient id="lb3d-lettuce" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stop-color="#8be05a"></stop>
                <stop offset="1" stop-color="#3f9a26"></stop>
              </linearGradient>
            </defs>
            <ellipse cx="32" cy="58.5" rx="21" ry="3" fill="#000" opacity=".35"></ellipse>
            <path d="M10 44h44v3a8 8 0 0 1-8 8H18a8 8 0 0 1-8-8z" fill="url(#lb3d-bottom)"></path>
            <path d="M15 50.5h34" stroke="#ffd9a0" stroke-width="1.2" stroke-linecap="round" opacity=".35"></path>
            <rect x="8" y="36" width="48" height="9.5" rx="4.75" fill="url(#lb3d-patty)"></rect>
            <path d="M12 39.5h40" stroke="#b5683a" stroke-width="1" stroke-linecap="round" opacity=".5"></path>
            <path d="M9 34h46l-4 5-4-2-5 6-5-5-6 4-5-5-5 3-4-3z" fill="url(#lb3d-cheese)"></path>
            <rect x="9" y="31" width="46" height="5" rx="2.5" fill="url(#lb3d-tomato)"></rect>
            <path d="M7 31q3.5-3.5 7 0t7 0 7 0 7 0 7 0 7 0 7 0v3.5H7z" fill="url(#lb3d-lettuce)"></path>
            <path d="M8 28C8 15 19 8 32 8s24 7 24 20a3 3 0 0 1-3 3H11a3 3 0 0 1-3-3z" fill="url(#lb3d-top)"></path>
            <ellipse cx="23" cy="15.5" rx="8" ry="3.2" fill="#fff" opacity=".35" transform="rotate(-18 23 15.5)"></ellipse>
            <g fill="#fff6dc">
              <ellipse cx="30" cy="13" rx="1.7" ry="1" transform="rotate(-20 30 13)"></ellipse>
              <ellipse cx="39" cy="16" rx="1.7" ry="1" transform="rotate(25 39 16)"></ellipse>
              <ellipse cx="22" cy="21" rx="1.7" ry="1" transform="rotate(-30 22 21)"></ellipse>
              <ellipse cx="33" cy="21.5" rx="1.7" ry="1" transform="rotate(10 33 21.5)"></ellipse>
              <ellipse cx="45" cy="23" rx="1.7" ry="1" transform="rotate(35 45 23)"></ellipse>
              <ellipse cx="15" cy="25.5" rx="1.7" ry="1" transform="rotate(-40 15 25.5)"></ellipse>
            </g>
          </svg>
        </span>
        <span><strong>Crowd favorites</strong><small>Burgers &amp; rice bowls</small></span>
      </div>
      <div class="login-float-card login-float-card-order">
        <span class="login-float-icon">
          <svg viewBox="0 0 24 24"><path d="M12 3 5 6v5c0 4.5 3 8 7 10 4-2 7-5.5 7-10V6z"></path><path d="m9 12 2 2 4-4"></path></svg>
        </span>
        <span><strong>Verified sign-up</strong><small>Secured with an email code</small></span>
      </div>
    </div>
    <a class="login-back-link" href="/index.php"><span aria-hidden="true">←</span> Back to homepage</a>
  </section>

  <section class="login-auth" aria-labelledby="register-title">
    <div class="login-auth-ambient" aria-hidden="true"></div>
    <div class="login-card register-card">
      <div class="login-card-topline" aria-hidden="true"></div>
      <p class="login-eyebrow">Start with something tasty</p>
      <h1 id="register-title">Create your account</h1>
      <p class="login-description">We’ll email a 6-digit code to verify your email address.</p>

      <?php if ($error): ?>
        <p class="login-feedback login-feedback-error" role="alert" data-registration-error tabindex="-1"><?= h($error) ?></p>
      <?php endif; ?>

      <form method="post" class="login-form" data-registration-form>
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <div class="form-field">
          <label for="name">Name</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"></circle><path d="M4 20c1.5-4 5-5.5 8-5.5s6.5 1.5 8 5.5"></path></svg>
            <input id="name" name="name" autocomplete="name" placeholder="Juan Dela Cruz" maxlength="120" required value="<?= h((string)($_POST['name'] ?? '')) ?>">
          </div>
        </div>
        <div class="form-field">
          <label for="phone">Mobile number</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="3" width="10" height="18" rx="2.5"></rect><path d="M11 17.5h2"></path></svg>
            <input id="phone" name="phone" type="tel" autocomplete="tel" placeholder="09XX XXX XXXX" maxlength="32" required value="<?= h((string)($_POST['phone'] ?? '')) ?>">
          </div>
        </div>
        <div class="form-field">
          <label for="email">Email address</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"></rect><path d="m4 7 8 6 8-6"></path></svg>
            <input id="email" name="email" type="email" autocomplete="email" autocapitalize="none" placeholder="name@example.com" required value="<?= h((string)($_POST['email'] ?? '')) ?>">
          </div>
        </div>
        <div class="form-field">
          <div class="login-label-row">
            <label for="password">Password</label>
            <span class="register-hint" id="password-hint">At least 10 characters</span>
          </div>
          <div class="signin-password-control login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg>
            <input id="password" name="password" type="password" minlength="10" autocomplete="new-password" placeholder="Create a password" aria-describedby="password-hint" required>
            <button class="signin-password-toggle" type="button" data-password-toggle aria-controls="password" aria-pressed="false" aria-label="Show password">Show</button>
          </div>
        </div>
        <div class="legal-consent register-consent">
          <input id="registration-policy-acceptance" name="accept_policies" type="checkbox" value="1" required aria-labelledby="registration-policy-copy" <?= (($_POST['accept_policies'] ?? '') === '1') ? 'checked' : '' ?>>
          <span id="registration-policy-copy">I have read and agree to the <a href="/privacy.php">Privacy Notice</a> and <a href="/terms.php">Terms</a>.</span>
        </div>
        <button class="login-submit" type="submit">
          <span>Create account</span>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"></path></svg>
        </button>
      </form>
      <?php if (google_auth_enabled()): $googleButtonLabel = 'Sign up with Google'; require __DIR__ . '/../src/includes/google-button.php'; endif; ?>

      <div class="login-divider"><span>Already have an account?</span></div>
      <a class="login-secondary" href="/login.php">Sign in instead</a>
      <a class="login-mobile-home" href="/index.php">← Back to homepage</a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>
