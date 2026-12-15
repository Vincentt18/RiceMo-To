<?php
$adminRole = (string)($adminUser['role'] ?? '');
$adminSidebarItems = $adminRole === 'admin'
    ? [
        ['dashboard', '/admin/dashboard.php', 'Dashboard', '<path d="M3 3h7v7H3zM14 3h7v5h-7zM14 12h7v9h-7zM3 14h7v7H3z"/>'],
        ['reports', '/admin/reports.php', 'Reports', '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>'],
        ['kitchen', '/staff/kitchen-board.php', 'Kitchen', '<path d="M4 5h16M4 10h16M4 15h10M4 20h10"/><path d="m17 17 2 2 4-4"/>'],
        ['inventory', '/admin/inventory.php', 'Inventory', '<path d="M4 7.5 12 3l8 4.5v9L12 21l-8-4.5z"/><path d="m4.5 7.8 7.5 4.4 7.5-4.4M12 12.2V21"/>'],
        ['tables', '/admin/tables.php', 'Tables', '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v1M14 20h1M18 18h3v3h-3z"/>'],
        ['menu', '/admin/menu.php', 'Menu', '<path d="M4 4v7a3 3 0 0 0 6 0V4M7 4v16M17 4v16M17 4a4 4 0 0 1 4 4v4h-4"/>'],
        ['team', '/admin/users.php', 'Team', '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM20 8v6M23 11h-6"/>'],
        ['staff', '/admin/staff.php', 'Staff', '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'],
        ['settings', '/admin/settings.php', 'Settings', '<path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z"/><path d="m19.4 15 .1.1 1.4 1.1-1.4 2.4-1.7-.7a8 8 0 0 1-1.6.9l-.3 1.8h-2.8l-.3-1.8a8 8 0 0 1-1.6-.9l-1.7.7-1.4-2.4 1.4-1.1a7 7 0 0 1 0-1.9l-1.4-1.1 1.4-2.4 1.7.7a8 8 0 0 1 1.6-.9l.3-1.8h2.8l.3 1.8a8 8 0 0 1 1.6.9l1.7-.7 1.4 2.4-1.4 1.1a7 7 0 0 1-.1 1.8Z"/>'],
    ]
    : [['kitchen', '/staff/kitchen-board.php', 'Kitchen', '<path d="M4 5h16M4 10h16M4 15h10M4 20h10"/><path d="m17 17 2 2 4-4"/>']];
?>
<aside class="admin-sidebar" id="admin-sidebar" aria-label="Owner navigation">
  <a class="admin-sidebar-brand" href="/admin/dashboard.php">
    <img src="/assets/images/rice-moto-seal.png" alt="" aria-hidden="true">
    <span>Rice <b>Mo’To</b><small><?= $adminRole === 'admin' ? 'OWNER WORKSPACE' : 'KITCHEN WORKSPACE' ?></small></span>
  </a>
  <nav class="admin-side-nav" aria-label="Workspace">
    <span class="admin-nav-caption">Workspace</span>
    <?php foreach ($adminSidebarItems as [$key, $href, $label, $icon]): ?>
      <a class="admin-side-link<?= ($adminActivePage ?? '') === $key ? ' is-active' : '' ?>" href="<?= h($href) ?>"<?= ($adminActivePage ?? '') === $key ? ' aria-current="page"' : '' ?>>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $icon ?></svg>
        <span><?= h($label) ?></span>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="admin-sidebar-foot">
    <span class="admin-user-avatar" aria-hidden="true"><?= h(strtoupper(substr((string)($adminUser['name'] ?? 'U'), 0, 1))) ?></span>
    <span><b><?= h($adminUser['name'] ?? '') ?></b><small><?= h(StaffAccess::label((array)($adminUser ?? []))) ?></small></span>
  </div>
</aside>
