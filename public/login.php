<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';
if (authenticated_user()) { header('Location: /index.php'); exit; }
$error = '';
$notice = '';
if (!empty($_SESSION['admin_setup_success'])) {
    $notice = 'Administrator created. Sign in with the account you just set up.';
    unset($_SESSION['admin_setup_success']);
} elseif (!empty($_SESSION['password_reset_success'])) {
    $notice = 'Your password has been reset. You can sign in with your new password.';
    unset($_SESSION['password_reset_success']);
} elseif (isset($_GET['verified']) && $_GET['verified'] === '1') {
    $notice = 'Your email address has been verified. You can sign in now.';
} elseif (isset($_GET['verify']) && $_GET['verify'] === 'sent') {
    $notice = 'Account created. Please check your email for your 6-digit verification code, then enter it on the verification page.';
} elseif (isset($_GET['verify']) && $_GET['verify'] === 'already') {
    $notice = 'Your email address is already verified. You can sign in.';
}
if (!empty($_SESSION['google_auth_error'])) {
    $error = (string)$_SESSION['google_auth_error'];
    unset($_SESSION['google_auth_error']);
}
$googleEnabled = google_auth_enabled();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            throw new InvalidArgumentException('Your session expired. Please refresh the page and try again.');
        }
        $email = filter_var(strtolower(trim((string)($_POST['email'] ?? ''))), FILTER_VALIDATE_EMAIL);
        $password = (string)($_POST['password'] ?? '');
        if (!$email || $password === '') throw new InvalidArgumentException('Enter a valid email and password.');
        $pdo = db();
        $attemptLimiter = new LoginAttemptLimiter($pdo);
        $ip = client_ip();
        if ($attemptLimiter->isBlocked($email, $ip)) {
            http_response_code(429);
            throw new InvalidArgumentException('Too many sign-in attempts. Please wait before trying again.');
        }
        $stmt = $pdo->prepare('SELECT id,name,email,phone,password_hash,role,is_active,email_verified_at,auth_version FROM users WHERE email=?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        $credentialsValid = $user
            && is_string($user['password_hash'])
            && password_verify($password, $user['password_hash'])
            && (int)$user['is_active'];
        if (!$credentialsValid) {
            $attemptLimiter->recordFailure($email, $ip);
            throw new InvalidArgumentException('Those sign-in details did not match an active account.');
        }
        $attemptLimiter->clearPair($email, $ip);
        if (empty($user['email_verified_at'])) {
            throw new InvalidArgumentException('Please verify your email address before signing in. Check your inbox for your 6-digit verification code.');
        }

        sign_in_and_redirect($user);
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    catch (Throwable $e) { report_error($e); $error = 'Sign-in is temporarily unavailable.'; }
}
$pageTitle = 'Sign in — Rice Mo’To';
$loginPageStyles = true;
require __DIR__ . '/../src/includes/head.php';
?>
<body class="login-page">
<?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<main class="login-shell">
  <section class="login-showcase" aria-labelledby="login-showcase-title">
    <div class="login-showcase-overlay" aria-hidden="true"></div>
    <a class="login-brand" href="/index.php" aria-label="Rice Mo’To home">
      <img src="/assets/images/rice-moto-seal.png" alt="">
      <span>Rice <strong>Mo’To</strong></span>
    </a>
    <div class="login-showcase-copy">
      <p class="login-showcase-kicker">Fresh meals. Faster rides.</p>
      <h2 id="login-showcase-title">Good food is<br><em>one sign-in away.</em></h2>
      <p>Order your favorites, track every delivery, and keep your next comfort meal within reach.</p>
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
          <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="8"></circle><path d="M12 7v5l3 2"></path></svg>
        </span>
        <span><strong>Fresh &amp; fast</strong><small>Prepared on order</small></span>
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
          <svg viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"></path></svg>
        </span>
        <span><strong>Easy ordering</strong><small>Your favorites saved</small></span>
      </div>
    </div>
    <a class="login-back-link" href="/index.php"><span aria-hidden="true">←</span> Back to homepage</a>
  </section>

  <section class="login-auth" aria-labelledby="login-title">
    <div class="login-auth-ambient" aria-hidden="true"></div>
    <div class="signin-card login-card">
      <div class="login-card-topline" aria-hidden="true"></div>
      <p class="login-eyebrow">Welcome back</p>
      <h1 id="login-title">Sign in to your account</h1>
      <p class="login-description">Pick up where you left off and get your next meal moving.</p>

      <?php if ($notice): ?>
        <p class="login-feedback login-feedback-success" role="status"><?= h($notice) ?></p>
      <?php endif; ?>
      <?php if ($error): ?>
        <p class="login-feedback login-feedback-error" role="alert"><?= h($error) ?></p>
      <?php endif; ?>

      <form method="post" class="login-form">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <div class="form-field">
          <label for="email">Email address</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="3"></rect><path d="m4 7 8 6 8-6"></path></svg>
            <input id="email" name="email" type="email" autocomplete="email" autocapitalize="none" placeholder="you@example.com" value="<?= h((string)($_POST['email'] ?? '')) ?>" required>
          </div>
        </div>
        <div class="form-field">
          <div class="login-label-row">
            <label for="password">Password</label>
            <a href="/forgot-password.php">Forgot password?</a>
          </div>
          <div class="signin-password-control login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg>
            <input id="password" name="password" type="password" autocomplete="current-password" placeholder="Enter your password" required>
            <button class="signin-password-toggle" type="button" data-password-toggle aria-controls="password" aria-pressed="false" aria-label="Show password">Show</button>
          </div>
        </div>
        <button class="login-submit" type="submit">
          <span>Sign in</span>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"></path></svg>
        </button>
      </form>
      <?php if ($googleEnabled): $googleButtonLabel = 'Continue with Google'; require __DIR__ . '/../src/includes/google-button.php'; endif; ?>

      <div class="login-divider"><span>New to Rice Mo’To?</span></div>
      <a class="login-secondary" href="/register.php">Create an account</a>
      <p class="login-legal">By signing in, you agree to our <a href="/terms.php">Terms</a> and <a href="/privacy.php">Privacy Policy</a>.</p>
      <a class="login-mobile-home" href="/index.php">← Back to homepage</a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/../src/includes/footer.php'; ?>

