<?php
$navUser = current_user();
$currentPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$isProfilePage = $currentPath === '/profile.php';
$isOrdersPage = $currentPath === '/customer/orders.php';
$activeOrderCount = 0;
$activeOrderCountAvailable = false;
$storeOpen = null;
$storeSettingsForNav = null;
try {
    $storeSettingsForNav = db()->query('SELECT is_open, open_time, close_time, business_hours FROM store_settings WHERE id=1')->fetch();
    $storeOpen = $storeSettingsForNav ? store_is_effectively_open($storeSettingsForNav) : null;
} catch (Throwable $e) {
    report_error($e);
}
if ($navUser && ($navUser['role'] ?? '') === 'customer') {
    try {
        $activeOrders = db()->prepare("SELECT COUNT(*) FROM orders WHERE user_id=? AND status IN ('pending','confirmed','preparing','ready','out_for_delivery')");
        $activeOrders->execute([(int)$navUser['id']]);
        $activeOrderCount = (int)$activeOrders->fetchColumn();
        $activeOrderCountAvailable = true;
    } catch (Throwable $e) {
        report_error($e);
    }
}
$portal = $navUser ? [
    'customer' => ['/customer/orders.php','My orders'],
    'staff' => ['/staff/kitchen-board.php','Kitchen board'],
    'rider' => ['/rider/deliveries.php','Deliveries'],
    'admin' => ['/admin/dashboard.php','Owner dashboard'],
][$navUser['role'] ?? 'customer'] : null;
$trackUrl = $navUser && ($navUser['role'] ?? '') === 'rider' ? '/rider/deliveries.php' : ($navUser && in_array($navUser['role'] ?? '', ['staff','admin'], true) ? '/staff/kitchen-board.php' : ($navUser ? '/customer/orders.php' : '/login.php'));
?>
<header class="site-nav">
  <nav class="mx-auto flex max-w-7xl items-center justify-between px-5 py-4 lg:px-8" aria-label="Main navigation">
    <a class="brand" href="/index.php"><img class="brand-mark brand-seal-image" src="/assets/images/rice-moto-seal.png" alt="" aria-hidden="true"><span>Rice <b>Mo’To</b></span></a>
    <div class="nav-actions">
      <?php if (!$navUser): ?><a class="nav-signin" href="/login.php">Sign in</a><?php endif; ?>
      <?php if ($navUser && ($navUser['role'] ?? '') === 'customer'): ?>
        <div class="account-menu customer-desktop-account-wrapper">
          <details class="customer-account-dropdown customer-desktop-account" data-customer-account>
            <summary aria-haspopup="menu" aria-expanded="false" aria-controls="customer-account-menu">
              <span class="customer-avatar" aria-hidden="true"><?= h(strtoupper(substr((string)$navUser['name'], 0, 1))) ?></span>
              <span><?= h($navUser['name']) ?></span>
            </summary>
            <div class="customer-account-menu" id="customer-account-menu" role="menu" aria-label="Customer account">
              <div class="customer-account-menu-heading" role="presentation">
                <strong><?= h($navUser['name']) ?></strong>
                <span><?= h($navUser['email']) ?></span>
              </div>
              <a role="menuitem" href="/profile.php"<?= $isProfilePage ? ' aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="3.5"></circle><path d="M5 20a7 7 0 0 1 14 0"></path></svg><span>Profile</span>
              </a>
              <a role="menuitem" href="/customer/orders.php"<?= $isOrdersPage ? ' aria-current="page"' : '' ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h14v16H5z"></path><path d="M8 8h8M8 12h8M8 16h5"></path></svg><span>My orders</span>
                <?php if ($activeOrderCountAvailable && $activeOrderCount > 0): ?><span class="account-order-badge" aria-label="<?= $activeOrderCount ?> active <?= $activeOrderCount === 1 ? 'order' : 'orders' ?>"><?= $activeOrderCount ?></span><?php endif; ?>
              </a>
              <form method="post" action="/logout.php" class="customer-signout" role="presentation">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <button type="submit" role="menuitem"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17l5-5-5-5M15 12H3"></path><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"></path></svg><span>Sign out</span></button>
              </form>
            </div>
          </details>
        </div>
      <?php endif; ?>
      <button class="cart-link" type="button" data-cart-open aria-label="Open cart, 0 items">Cart <span data-cart-count hidden>0</span></button>
      <button class="mobile-menu-button" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="site-navigation-menu" data-menu-toggle>☰</button>
    </div>
    <div class="nav-links" id="site-navigation-menu" data-menu>
      <?php if ($navUser && ($navUser['role'] ?? '') === 'customer'): ?>
        <div class="mobile-account-identity">
          <span class="customer-avatar" aria-hidden="true"><?= h(strtoupper(substr((string)$navUser['name'], 0, 1))) ?></span>
          <span><strong><?= h($navUser['name']) ?></strong><small><?= h($navUser['email']) ?></small></span>
        </div>
      <?php endif; ?>
      <div class="nav-tabs" data-nav-tabs>
        <span class="nav-tabs-indicator" data-nav-indicator aria-hidden="true"></span>
        <a href="/index.php" data-nav-tab>Home</a>
        <a href="/index.php#about" data-nav-tab>About Us</a>
        <a href="/index.php#menu" data-nav-tab>Menu</a>
        <a href="/index.php#services" data-nav-tab>Services</a>
        <a href="/index.php#visit" data-nav-tab>Contact</a>
      </div>
      <?php if ($navUser && ($navUser['role'] ?? '') !== 'customer'): ?>
        <div class="account-menu">
          <?php if (($navUser['role'] ?? '') === 'admin'): ?>
            <details class="owner-nav-dropdown">
              <summary><?= h($portal[1]) ?></summary>
              <div class="owner-nav-menu">
                <a href="/admin/dashboard.php">Dashboard</a>
                <a href="/admin/inventory.php">Inventory</a>
                <a href="/admin/menu.php">Menu</a>
                <a href="/admin/settings.php">Settings &amp; logs</a>
                <a href="/admin/users.php">Users</a>
                <a href="/profile.php">Profile</a>
                <a href="/staff/kitchen-board.php">Kitchen</a>
              </div>
            </details>
          <?php else: ?>
            <a href="<?= h($portal[0]) ?>"><?= h($portal[1]) ?></a>
            <a href="/profile.php">Profile</a>
          <?php endif; ?>
          <span><?= h($navUser['name']) ?></span>
          <form method="post" action="/logout.php"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><button class="text-amber-800" type="submit">Sign out</button></form>
        </div>
      <?php endif; ?>
      <?php if ($navUser && ($navUser['role'] ?? '') === 'customer'): ?>
        <div class="mobile-account-links" aria-label="Account links">
          <a href="/profile.php"<?= $isProfilePage ? ' aria-current="page"' : '' ?>><span class="mobile-account-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.5"></circle><path d="M5 20a7 7 0 0 1 14 0"></path></svg></span>Profile</a>
          <a href="/customer/orders.php"<?= $isOrdersPage ? ' aria-current="page"' : '' ?>><span class="mobile-account-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 4h14v16H5z"></path><path d="M8 8h8M8 12h8M8 16h5"></path></svg></span>My orders<?php if ($activeOrderCountAvailable && $activeOrderCount > 0): ?><span class="account-order-badge" aria-label="<?= $activeOrderCount ?> active <?= $activeOrderCount === 1 ? 'order' : 'orders' ?>"><?= $activeOrderCount ?></span><?php endif; ?></a>
          <form method="post" action="/logout.php"><input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>"><button type="submit"><span class="mobile-account-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 17l5-5-5-5M15 12H3"></path><path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"></path></svg></span>Sign out</button></form>
        </div>
      <?php endif; ?>
    </div>
  </nav>
</header>
<?php require __DIR__ . '/signout-dialog.php'; ?>
