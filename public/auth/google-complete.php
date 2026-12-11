<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Last step of "Sign up with Google": name, mobile number and policy consent.
if (authenticated_user()) { header('Location: /index.php'); exit; }
$signup = $_SESSION['google_signup'] ?? null;
if (!is_array($signup) || (int)($signup['expires'] ?? 0) < time()) {
    unset($_SESSION['google_signup']);
    $_SESSION['google_auth_error'] = 'Your Google sign-up expired. Please continue with Google again.';
    header('Location: /login.php');
    exit;
}

$error = '';
$name = (string)($signup['name'] ?? '');
$phone = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            throw new InvalidArgumentException('Your session expired. Please refresh the page and try again.');
        }
        $name = trim((string)($_POST['name'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Enter your name (up to 120 characters).');
        }
        if ($phone === '') {
            throw new InvalidArgumentException('Enter your mobile number so the rider can reach you.');
        }
        $phone = CheckoutQuoteService::normalizePhilippinePhone($phone);
        if (($_POST['accept_policies'] ?? '') !== '1') {
            throw new InvalidArgumentException('Please read and accept the Privacy Notice and Terms to create an account.');
        }

        $pdo = db();
        // Someone may have signed up with this email in the meantime: link instead of duplicating.
        $user = GoogleAuthService::findAccount($pdo, $signup);
        if (!$user) {
            $pdo->beginTransaction();
            $user = GoogleAuthService::createAccount($pdo, $signup, $name, $phone);
            record_policy_acceptance($pdo, (int)$user['id'], 'registration');
            $pdo->commit();
        }
        unset($_SESSION['google_signup']);
        sign_in_and_redirect($user);
    } catch (InvalidArgumentException $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    } catch (GoogleAuthException $e) {
        unset($_SESSION['google_signup']);
        $_SESSION['google_auth_error'] = $e->getMessage();
        header('Location: /login.php');
        exit;
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException && $e->getCode() === '23000') {
            $error = 'An account with this email already exists. Please sign in instead.';
        } else {
            report_error($e);
            $error = 'Registration is temporarily unavailable. Please try again.';
        }
    }
}

$pageTitle = 'Finish signing up — Rice Mo’To';
$loginPageStyles = true;
require __DIR__ . '/../../src/includes/head.php';
?>
<body class="login-page register-page">
<?php require __DIR__ . '/../../src/includes/navbar.php'; ?>
<main class="login-shell login-shell-single">
  <section class="login-auth" aria-labelledby="google-complete-title">
    <div class="login-card register-card">
      <p class="login-eyebrow">Almost there</p>
      <h1 id="google-complete-title">Finish creating your account</h1>
      <p class="login-description">You’re signing up with Google as <strong><?= h((string)$signup['email']) ?></strong>.</p>

      <?php if ($error): ?>
        <p class="login-feedback login-feedback-error" role="alert"><?= h($error) ?></p>
      <?php endif; ?>

      <form method="post" class="login-form">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <div class="form-field">
          <label for="name">Name</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"></circle><path d="M4 20c1.5-4 5-5.5 8-5.5s6.5 1.5 8 5.5"></path></svg>
            <input id="name" name="name" autocomplete="name" maxlength="120" required value="<?= h($name) ?>">
          </div>
        </div>
        <div class="form-field">
          <label for="phone">Mobile number</label>
          <div class="login-input-wrap">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="3" width="10" height="18" rx="2.5"></rect><path d="M11 17.5h2"></path></svg>
            <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="09XX XXX XXXX" maxlength="32" required value="<?= h($phone) ?>">
          </div>
        </div>
        <div class="legal-consent register-consent">
          <input id="google-policy-acceptance" name="accept_policies" type="checkbox" value="1" required aria-labelledby="google-policy-copy" <?= (($_POST['accept_policies'] ?? '') === '1') ? 'checked' : '' ?>>
          <span id="google-policy-copy">I have read and agree to the <a href="/privacy.php">Privacy Notice</a> and <a href="/terms.php">Terms</a>.</span>
        </div>
        <button class="login-submit" type="submit">
          <span>Create account</span>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M14 7l5 5-5 5"></path></svg>
        </button>
      </form>

      <div class="login-divider"><span>Not you?</span></div>
      <a class="login-secondary" href="/auth/google.php">Use a different Google account</a>
    </div>
  </section>
</main>
<?php require __DIR__ . '/../../src/includes/footer.php'; ?>
