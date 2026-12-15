<?php
// Shown (with HTTP 403) when a signed-in person opens a page their role can't use,
// e.g. a rider opening an admin page. Expects $forbiddenUser; $forbiddenReason (optional) replaces
// the generic explanation, e.g. a cook opening the POS (require_staff_ability).
$forbiddenRole = (string)($forbiddenUser['role'] ?? '');
$forbiddenHome = match ($forbiddenRole) {
    'admin' => ['/admin/dashboard.php', 'Go to the dashboard'],
    'staff' => ['/staff/kitchen-board.php', 'Go to the kitchen board'],
    'rider' => ['/rider/deliveries.php', 'Go to your deliveries'],
    default => ['/index.php', 'Go to the home page'],
};
$forbiddenRoleLabel = $forbiddenRole === 'staff' ? StaffAccess::label((array)($forbiddenUser ?? [])) : (['admin' => 'Admin', 'rider' => 'Rider', 'customer' => 'Customer'][$forbiddenRole] ?? 'User');
$forbiddenReason = $forbiddenReason ?? null;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <link rel="icon" type="image/png" href="/assets/images/rice-moto-seal.png">
  <title>No access — Rice Mo’To</title>
  <style nonce="<?= h(csp_nonce()) ?>">
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1.5rem; box-sizing: border-box;
      background: #f7f5ef; color: #202124; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
    main { width: min(100%, 28rem); padding: 2rem; border: 1px solid #e5e2db; border-radius: 1.25rem; background: #fff;
      box-shadow: 0 12px 32px rgb(32 33 36 / 6%); text-align: center; }
    img { width: 3.5rem; height: 3.5rem; border-radius: 50%; }
    p.eyebrow { margin: 1rem 0 0.25rem; color: #8a4c00; font-size: 0.72rem; font-weight: 800; letter-spacing: 0.12em; text-transform: uppercase; }
    h1 { margin: 0 0 0.75rem; font-size: 1.5rem; }
    p { margin: 0 0 1rem; color: #565b63; }
    b { color: #202124; }
    .actions { display: grid; gap: 0.6rem; margin-top: 1.5rem; }
    a, button { display: block; width: 100%; box-sizing: border-box; padding: 0.75rem 1rem; border-radius: 999px; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
    a { border: 1px solid #202124; background: #202124; color: #fff; }
    button { border: 1px solid #c9c3b8; background: #fff; color: #202124; }
    a:focus-visible, button:focus-visible { outline: 3px solid #f59e0b; outline-offset: 2px; }
    form { margin: 0; }
  </style>
</head>
<body>
  <main>
    <img src="/assets/images/rice-moto-seal.png" alt="">
    <p class="eyebrow">No access</p>
    <h1>This page isn’t available for your account</h1>
    <p>You’re signed in as <b><?= h((string)($forbiddenUser['name'] ?? '')) ?></b> (<?= h($forbiddenRoleLabel) ?>). <?= $forbiddenReason !== null ? h($forbiddenReason) : 'This page needs a different role.' ?></p>
    <p>If you’re the owner, sign out and sign in with your admin account.</p>
    <div class="actions">
      <a href="<?= h($forbiddenHome[0]) ?>"><?= h($forbiddenHome[1]) ?></a>
      <form method="post" action="/logout.php">
        <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
        <button type="submit">Sign out and use another account</button>
      </form>
    </div>
  </main>
</body>
</html>
