<?php
$adminUser = $adminUser ?? current_user();
$adminPageEyebrow = $adminPageEyebrow ?? 'Owner workspace';
$adminPageTitle = $adminPageTitle ?? 'Workspace';
$adminPageDescription = $adminPageDescription ?? 'Manage your store operations.';
$adminActivePage = $adminActivePage ?? '';
require_once __DIR__ . '/admin_notifications.php';
try {
    $adminNotificationData = admin_notifications(db(), (string)($adminUser['role'] ?? ''));
} catch (Throwable $e) {
    report_error($e);
    $adminNotificationData = ['alerts' => [], 'badge' => 0];
}
$adminNotifications = $adminNotificationData['alerts'];
$adminNotificationBadge = (int)$adminNotificationData['badge'];
$adminNotificationLabel = $adminNotificationBadge > 0 ? "Notifications, {$adminNotificationBadge} need attention" : 'Notifications';
require __DIR__ . '/admin-head.php';
?>
<body class="admin-app">
  <div class="admin-frame">
    <?php require __DIR__ . '/admin-sidebar.php'; ?>
    <div class="admin-workspace">
      <header class="admin-topbar">
        <button class="admin-menu-toggle" type="button" aria-label="Open workspace navigation" aria-expanded="false" aria-controls="admin-sidebar" data-admin-menu-toggle>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
        </button>
        <a class="admin-topbar-brand" href="<?= ($adminUser['role'] ?? '') === 'admin' ? '/admin/dashboard.php' : '/staff/kitchen-board.php' ?>">
          <img src="/assets/images/rice-moto-seal.png" alt="" aria-hidden="true"><span>Rice <b>Mo’To</b></span>
        </a>
        <div class="admin-topbar-actions">
          <?php if (($adminUser['role'] ?? '') === 'admin'): ?>
            <a class="admin-view-site" href="/index.php" target="_blank" rel="noopener noreferrer" aria-label="Open storefront in a new tab" title="Open storefront in a new tab">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9"/><path d="M18 13v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h5"/></svg>
              <span class="admin-view-site-label">View site</span>
            </a>
          <?php endif; ?>
          <details class="admin-notifications" data-admin-notifications>
            <summary aria-label="<?= h($adminNotificationLabel) ?>" title="Notifications" data-notification-summary>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 9a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
              <span class="admin-notification-badge" data-notification-badge aria-hidden="true"<?= $adminNotificationBadge > 0 ? '' : ' hidden' ?>><?= $adminNotificationBadge > 99 ? '99+' : $adminNotificationBadge ?></span>
            </summary>
            <div class="admin-popover admin-notification-panel">
              <div class="admin-notification-head"><b>Notifications</b><small data-notification-updated>Updates every 30 seconds</small></div>
              <ul class="admin-notification-list" data-notification-list<?= $adminNotifications ? '' : ' hidden' ?>>
                <?php foreach ($adminNotifications as $alert): ?>
                  <li data-alert-key="<?= h((string)$alert['key']) ?>" data-alert-count="<?= (int)$alert['count'] ?>"><a class="admin-notification-item is-<?= h($alert['level']) ?>" href="<?= h($alert['href']) ?>"><span class="admin-notification-dot" aria-hidden="true"></span><span><b><?= h($alert['title']) ?></b><small><?= h($alert['detail']) ?></small></span></a></li>
                <?php endforeach; ?>
              </ul>
              <p class="admin-notification-empty" data-notification-empty<?= $adminNotifications ? ' hidden' : '' ?>>You’re all caught up. New orders and alerts will appear here.</p>
              <div class="admin-notification-settings" aria-label="Alert settings">
                <button type="button" aria-pressed="true" data-notification-sound>Sound on</button>
                <button type="button" data-notification-popups hidden>Turn on pop-ups</button>
              </div>
              <a class="admin-notification-footer" href="/staff/kitchen-board.php">Open kitchen board</a>
            </div>
          </details>
          <?php if (StaffAccess::can((array)($adminUser ?? []), StaffAccess::COUNTER)): ?><a class="admin-walkin-button" href="/staff/pos.php"><span aria-hidden="true">＋</span> Walk-in order</a><?php endif; ?>
          <details class="admin-profile-menu">
            <summary>
              <span class="admin-user-avatar" aria-hidden="true"><?= h(strtoupper(substr((string)($adminUser['name'] ?? 'U'), 0, 1))) ?></span>
              <span class="admin-profile-name"><?= h($adminUser['name'] ?? '') ?></span>
              <svg class="admin-chevron" viewBox="0 0 16 16" aria-hidden="true"><path d="m4 6 4 4 4-4"/></svg>
            </summary>
            <div class="admin-popover">
              <a href="/profile.php">Profile</a>
              <form method="post" action="/logout.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <button type="submit">Sign out</button>
              </form>
            </div>
          </details>
        </div>
      </header>
      <div class="admin-page-heading">
        <p><?= h($adminPageEyebrow) ?></p>
        <h1><?= h($adminPageTitle) ?></h1>
        <div><?= h($adminPageDescription) ?></div>
      </div>
      <div class="admin-main-content">
        <?php $shiftBarUser = $adminUser; require __DIR__ . '/shift-bar.php'; ?>
