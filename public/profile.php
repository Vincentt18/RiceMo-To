<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/bootstrap.php';

$user = authenticated_user();
if (!$user) {
    $_SESSION['auth_return_to'] = '/profile.php';
    header('Location: /login.php');
    exit;
}
$user = require_role(['customer', 'staff', 'rider', 'admin']);
$adminWorkspace = in_array($user['role'], ['admin', 'staff'], true);
$fieldErrors = [];
$generalError = '';
$notice = '';
$profileName = (string)$user['name'];
$profilePhone = (string)($user['phone'] ?? '');
// Team members made by an admin start on a temporary password and are sent here to replace it.
$firstPasswordSet = false;
$homeForRole = ['admin' => ['/admin/dashboard.php', 'Go to the dashboard'], 'staff' => ['/staff/kitchen-board.php', 'Go to the kitchen board'], 'rider' => ['/rider/deliveries.php', 'Go to your deliveries']][$user['role']] ?? ['/index.php', 'Go to the menu'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formAction = (string)($_POST['form_action'] ?? '');
    try {
        $postedToken = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['csrf_token'] ?? '');
        if ($sessionToken === '' || $postedToken === '' || !hash_equals($sessionToken, $postedToken)) {
            throw new InvalidArgumentException('Your session expired. Please refresh the page and try again.');
        }

        if ($formAction === 'profile') {
            $profileName = trim((string)($_POST['name'] ?? ''));
            $profilePhone = trim((string)($_POST['phone'] ?? ''));
            if ($profileName === '') {
                $fieldErrors['name'] = 'Enter your name.';
            } elseif (strlen($profileName) > 120) {
                $fieldErrors['name'] = 'Your name must be 120 characters or fewer.';
            }
            if ($profilePhone !== '') {
                try {
                    $profilePhone = CheckoutQuoteService::normalizePhilippinePhone($profilePhone);
                } catch (InvalidArgumentException $e) {
                    $fieldErrors['phone'] = $e->getMessage();
                }
            }
            if (!$fieldErrors) {
                $pdo = db();
                $pdo->prepare('UPDATE users SET name=?,phone=? WHERE id=?')
                    ->execute([$profileName, $profilePhone !== '' ? $profilePhone : null, (int)$user['id']]);
                $user['name'] = $profileName;
                $user['phone'] = $profilePhone !== '' ? $profilePhone : null;
                $_SESSION['user'] = $user;
                $notice = 'Profile updated.';
            }
        } elseif ($formAction === 'notifications' && $user['role'] === 'customer') {
            $wantsEmails = ($_POST['order_emails'] ?? '') === '1' ? 1 : 0;
            try {
                db()->prepare('UPDATE users SET order_emails=? WHERE id=?')->execute([$wantsEmails, (int)$user['id']]);
            } catch (PDOException $e) {
                if ($e->getCode() !== '42S22') throw $e;
                throw new InvalidArgumentException('This setting will be available after the site’s next update.');
            }
            $notice = $wantsEmails ? 'Order update emails are on.' : 'Order update emails are off. You’ll still get the email codes you need to sign in.';
        } elseif ($formAction === 'password') {
            $currentPassword = (string)($_POST['current_password'] ?? '');
            $newPassword = (string)($_POST['new_password'] ?? '');
            $confirmPassword = (string)($_POST['confirm_password'] ?? '');
            if ($currentPassword === '') {
                $fieldErrors['current_password'] = 'Enter your current password.';
            }
            if (preg_match_all('/./us', $newPassword) < 10) {
                $fieldErrors['new_password'] = 'Use at least 10 characters.';
            }
            if (!hash_equals($newPassword, $confirmPassword)) {
                $fieldErrors['confirm_password'] = 'The new passwords do not match.';
            }

            if (!$fieldErrors) {
                $pdo = db();
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT password_hash,is_active FROM users WHERE id=? FOR UPDATE');
                $stmt->execute([(int)$user['id']]);
                $account = $stmt->fetch();
                if (!$account || !(int)$account['is_active'] || !is_string($account['password_hash']) || !password_verify($currentPassword, $account['password_hash'])) {
                    $fieldErrors['current_password'] = 'Your current password is incorrect.';
                    $pdo->rollBack();
                } elseif (password_verify($newPassword, $account['password_hash'])) {
                    $fieldErrors['new_password'] = 'Choose a new password that is different from your current one.';
                    $pdo->rollBack();
                } else {
                    $update = $pdo->prepare('UPDATE users SET password_hash=?,auth_version=auth_version+1 WHERE id=?');
                    $update->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int)$user['id']]);
                    if (must_change_password($user)) {
                        $pdo->prepare('UPDATE users SET must_change_password=0 WHERE id=?')->execute([(int)$user['id']]);
                        $user['must_change_password'] = 0;
                        $firstPasswordSet = true;
                    }
                    $pdo->commit();
                    session_regenerate_id(true);
                    $user['auth_version'] = (int)$user['auth_version'] + 1;
                    $_SESSION['user'] = $user;
                    $_SESSION['last_activity_at'] = time();
                    $notice = $firstPasswordSet ? 'Your password is saved. You’re all set.' : 'Password updated.';
                }
            }
        } else {
            throw new InvalidArgumentException('Choose a profile action and try again.');
        }
    } catch (InvalidArgumentException $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $generalError = $e->getMessage();
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        report_error($e);
        $generalError = 'We could not save your changes right now. Please try again.';
    }
}

// Accounts made with "Continue with Google" have no password until they set one with "Forgot password".
$hasPassword = true;
try {
    $stmt = db()->prepare('SELECT password_hash IS NOT NULL FROM users WHERE id=?');
    $stmt->execute([(int)$user['id']]);
    $hasPassword = (bool)$stmt->fetchColumn();
} catch (Throwable) {
    $hasPassword = true;
}

// Order update emails (customers): on unless turned off. Older databases without the column: on.
$orderEmails = true;
if ($user['role'] === 'customer') {
    try {
        $stmt = db()->prepare('SELECT order_emails FROM users WHERE id=?');
        $stmt->execute([(int)$user['id']]);
        $orderEmails = (int)$stmt->fetchColumn() === 1;
    } catch (Throwable) {
        $orderEmails = true;
    }
}

$pageTitle = 'Profile — Rice Mo’To';
$profilePasswordPage = true;
$accountPageStyles = true;
if ($adminWorkspace) {
    $adminUser = $user;
    $adminPageEyebrow = 'Account';
    $adminPageTitle = 'Your profile';
    $adminPageDescription = 'Keep your account details current and your password up to date.';
    require __DIR__ . '/../src/includes/admin-layout-start.php';
} else {
    require __DIR__ . '/../src/includes/head.php';
}
?>
<?php if (!$adminWorkspace): ?>
<body class="account-layout"><?php require __DIR__ . '/../src/includes/navbar.php'; ?>
<?php endif; ?>
<main class="profile-page account-page account-page-container mx-auto w-full px-5 py-8 sm:py-10">
  <?php if (!$adminWorkspace): ?>
    <a class="account-back-link" href="/index.php">← Back to Rice Mo’To</a>
    <header class="account-page-heading">
      <p class="account-eyebrow">Your account</p>
      <h1 class="account-title">Your profile</h1>
      <p>Manage your details and keep your password up to date.</p>
    </header>
  <?php endif; ?>

  <?php if ($notice !== ''): ?><p class="account-feedback is-success" role="status" aria-live="polite"><?= h($notice) ?></p><?php endif; ?>
  <?php if ($generalError !== ''): ?><p class="account-feedback is-error" role="alert"><?= h($generalError) ?></p><?php endif; ?>
  <?php if (must_change_password($user)): ?>
    <section class="account-card profile-welcome" aria-labelledby="welcome-title">
      <h2 id="welcome-title">Welcome to Rice Mo’To, <?= h(explode(' ', trim((string)$user['name']))[0]) ?>!</h2>
      <p>An admin made your account with a temporary password. Choose your own password below to continue. Nobody else will know it.</p>
      <a class="primary-button" href="#change-password-title">Choose my password</a>
    </section>
  <?php elseif ($firstPasswordSet): ?>
    <p class="account-continue"><a class="primary-button" href="<?= h($homeForRole[0]) ?>"><?= h($homeForRole[1]) ?> →</a></p>
  <?php endif; ?>

  <section class="account-card profile-card" aria-labelledby="profile-details-title">
    <header class="account-card-heading">
      <h2 id="profile-details-title">Account details</h2>
      <p>Keep your contact details current for a smoother checkout.</p>
    </header>
    <form method="post" class="account-form" data-account-form>
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="form_action" value="profile">
      <div class="form-field">
        <label for="profile-name">Name</label>
        <input id="profile-name" name="name" autocomplete="name" maxlength="120" value="<?= h($profileName) ?>" required aria-describedby="profile-name-error"<?= isset($fieldErrors['name']) ? ' aria-invalid="true"' : '' ?>>
        <p class="account-field-error" id="profile-name-error" role="alert"<?= isset($fieldErrors['name']) ? '' : ' hidden' ?>><?= h($fieldErrors['name'] ?? '') ?></p>
      </div>
      <div class="form-field">
        <label for="profile-email">Email address</label>
        <input id="profile-email" type="email" value="<?= h($user['email']) ?>" readonly aria-describedby="profile-email-help">
        <p class="account-field-help" id="profile-email-help">Your verified sign-in email can’t be changed here.</p>
      </div>
      <div class="form-field">
        <label for="profile-phone">Mobile number <span>(optional)</span></label>
        <input id="profile-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="0917 123 4567 or +63 917 123 4567" value="<?= h($profilePhone) ?>" aria-describedby="profile-phone-help profile-phone-error"<?= isset($fieldErrors['phone']) ? ' aria-invalid="true"' : '' ?>>
        <p class="account-field-help" id="profile-phone-help">Use a Philippine mobile number in 09 or +63 format.</p>
        <p class="account-field-error" id="profile-phone-error" role="alert"<?= isset($fieldErrors['phone']) ? '' : ' hidden' ?>><?= h($fieldErrors['phone'] ?? '') ?></p>
      </div>
      <?php if ($adminWorkspace): ?><p class="account-field-help">Account type: <?= h(str_replace('_', ' ', (string)$user['role'])) ?></p><?php endif; ?>
      <div class="account-form-actions"><button class="primary-button" type="submit">Save profile</button></div>
    </form>
  </section>

  <?php if ($user['role'] === 'customer'): ?>
    <section class="account-card profile-card" aria-labelledby="notifications-title">
      <header class="account-card-heading">
        <h2 id="notifications-title">Order updates</h2>
        <p>We email you when your order is confirmed, ready or on the way, and when it arrives.</p>
      </header>
      <form method="post" class="account-form">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="form_action" value="notifications">
        <label class="profile-toggle">
          <input type="checkbox" name="order_emails" value="1"<?= $orderEmails ? ' checked' : '' ?>>
          <span>Email me order updates at <strong><?= h($user['email']) ?></strong></span>
        </label>
        <p class="account-field-help">For alerts on your phone, open <a href="/customer/orders.php">Your orders</a> and tap “Notify me when my order moves”.</p>
        <div class="account-form-actions"><button class="primary-button" type="submit">Save</button></div>
      </form>
    </section>
  <?php endif; ?>

  <?php if (!$adminWorkspace): ?>
    <section class="account-card profile-card" aria-labelledby="saved-addresses-title">
      <header class="account-card-heading">
        <h2 id="saved-addresses-title">Saved addresses</h2>
        <p>Keep your favorite delivery locations handy.</p>
      </header>
      <p class="account-coming-soon">Coming soon. Saved addresses aren’t available yet.</p>
    </section>
  <?php endif; ?>

  <?php if (!$hasPassword): ?>
  <section class="account-card profile-card" aria-labelledby="google-password-title">
    <header class="account-card-heading">
      <h2 id="google-password-title">Password</h2>
      <p>You sign in with Google, so this account doesn’t have a password.</p>
    </header>
    <p class="account-field-help">Want to sign in with your email and a password too? <a href="/forgot-password.php">Set a password</a>. We’ll email a 6-digit code to <strong><?= h($user['email']) ?></strong>.</p>
  </section>
  <?php else: ?>
  <section class="account-card profile-card" aria-labelledby="change-password-title">
    <header class="account-card-heading">
      <h2 id="change-password-title">Change password</h2>
      <p>Choose at least 10 characters and enter your current password to confirm the change.</p>
    </header>
    <form method="post" class="account-form" data-account-form>
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="form_action" value="password">
      <?php /* Lets password managers save the new password under the right account. Not submitted. */ ?>
      <input type="email" autocomplete="username" value="<?= h($user['email']) ?>" readonly hidden aria-hidden="true" tabindex="-1">
      <div class="form-field">
        <label for="current-password"><?= must_change_password($user) ? 'Temporary password (from your admin)' : 'Current password' ?></label>
        <div class="admin-password-field">
          <input id="current-password" name="current_password" type="password" autocomplete="current-password" required aria-describedby="current-password-error"<?= isset($fieldErrors['current_password']) ? ' aria-invalid="true"' : '' ?>>
          <button type="button" data-password-visibility aria-controls="current-password" aria-label="Show current password" aria-pressed="false">Show</button>
        </div>
        <p class="account-field-error" id="current-password-error" role="alert"<?= isset($fieldErrors['current_password']) ? '' : ' hidden' ?>><?= h($fieldErrors['current_password'] ?? '') ?></p>
      </div>
      <div class="form-field">
        <label for="new-password">New password</label>
        <div class="admin-password-field">
          <input id="new-password" name="new_password" type="password" autocomplete="new-password" required aria-describedby="password-rules password-strength-label password-strength-hint new-password-error"<?= isset($fieldErrors['new_password']) ? ' aria-invalid="true"' : '' ?>>
          <button type="button" data-password-visibility aria-controls="new-password" aria-label="Show new password" aria-pressed="false">Show</button>
        </div>
        <ul class="password-checklist" id="password-rules" aria-live="polite">
          <li data-password-rule="length"><span aria-hidden="true">○</span> At least 10 characters</li>
          <li data-password-rule="different"><span aria-hidden="true">○</span> Different from your current password</li>
        </ul>
        <p class="account-field-error" id="new-password-error" role="alert"<?= isset($fieldErrors['new_password']) ? '' : ' hidden' ?>><?= h($fieldErrors['new_password'] ?? '') ?></p>
        <div class="password-strength">
          <span id="password-strength-label">Password strength</span>
          <div class="password-strength-track" role="meter" aria-label="Password strength" aria-valuemin="0" aria-valuemax="4" aria-valuenow="0" data-password-strength>
            <span data-password-strength-bar></span>
          </div>
          <span class="password-strength-value" data-password-strength-value>Not entered</span>
        </div>
        <p class="account-field-help" id="password-strength-hint">Only the listed password requirements are enforced.</p>
      </div>
      <div class="form-field">
        <label for="confirm-password">Confirm new password</label>
        <div class="admin-password-field">
          <input id="confirm-password" name="confirm_password" type="password" autocomplete="new-password" required aria-describedby="confirm-password-match confirm-password-error"<?= isset($fieldErrors['confirm_password']) ? ' aria-invalid="true"' : '' ?>>
          <button type="button" data-password-visibility aria-label="Show password confirmation" aria-controls="confirm-password" aria-pressed="false">Show</button>
        </div>
        <p class="password-match" id="confirm-password-match" data-password-match aria-live="polite">Enter the new password again to confirm.</p>
        <p class="account-field-error" id="confirm-password-error" role="alert"<?= isset($fieldErrors['confirm_password']) ? '' : ' hidden' ?>><?= h($fieldErrors['confirm_password'] ?? '') ?></p>
      </div>
      <div class="account-form-actions"><button class="primary-button" type="submit">Update password</button></div>
    </form>
  </section>
  <?php endif; ?>
</main>
<script src="<?= h(asset_url('/assets/js/profile-password.js')) ?>"></script>
<?php if ($adminWorkspace): ?>
  <?php require __DIR__ . '/../src/includes/admin-layout-end.php'; ?>
<?php else: ?>
  <?php require __DIR__ . '/../src/includes/footer.php'; ?>
<?php endif; ?>
