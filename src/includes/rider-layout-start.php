<?php
$riderUser = $riderUser ?? current_user();
$riderActivePage = $riderActivePage ?? 'deliveries';
$riderPageTitle = $riderPageTitle ?? 'Rider portal';
$riderPageDescription = $riderPageDescription ?? '';
require_once __DIR__ . '/rider_availability.php';
// Online / On break / Offline is saved on the server and decides who the kitchen can assign.
$riderAvailability = ['state' => 'online', 'break_seconds_left' => 0, 'active_deliveries' => 0];
try {
    $riderAvailability = rider_availability(db(), (int)($riderUser['id'] ?? 0));
} catch (Throwable $e) {
    error_log('Rider availability unavailable: ' . $e->getMessage());
}
$riderState = $riderAvailability['state'];
$riderBreakLeft = (int)$riderAvailability['break_seconds_left'];
$riderStateLabel = match ($riderState) {
    'break' => sprintf('On break · %d:%02d', intdiv($riderBreakLeft, 60), $riderBreakLeft % 60),
    'offline' => 'Offline',
    default => 'Online',
};
$riderStateNote = match ($riderState) {
    'break' => 'Back at ' . date('g:i A', time() + $riderBreakLeft),
    'offline' => 'Not taking orders',
    default => 'Taking orders',
};
$riderAssetVersion = static fn(string $path): int => (int)@filemtime(__DIR__ . '/../../public' . $path);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#202124">
  <link rel="icon" type="image/png" href="/assets/images/rice-moto-seal.png">
  <link rel="manifest" href="/rider/manifest.webmanifest">
  <link rel="apple-touch-icon" href="/assets/icons/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="MoTo Rider">
  <script src="/assets/js/pwa.js?v=<?= (int)@filemtime(__DIR__ . '/../../public/assets/js/pwa.js') ?>" defer></script>
  <title><?= h($riderPageTitle) ?> — Rice Mo’To</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/tailwind.css')) ?>">
  <link rel="stylesheet" href="<?= h(asset_url('/assets/css/app.css')) ?>">
  <?php if (!empty($riderUseMap)): ?>
  <?= map_styles() ?>
  <?php endif; ?>
  <link rel="stylesheet" href="/assets/css/rider.css?v=<?= $riderAssetVersion('/assets/css/rider.css') ?>">
</head>
<body class="rider-body">
<script src="/assets/js/rider-layout.js?v=<?= $riderAssetVersion('/assets/js/rider-layout.js') ?>" defer></script>
<div class="rider-app">
  <header class="rider-topbar">
    <a class="rider-brand" href="/rider/deliveries.php" aria-label="Rice Mo’To rider portal home">
      <img src="/assets/images/rice-moto-seal.png" alt="" aria-hidden="true">
      <span>Rice <b>Mo’To</b></span>
    </a>
    <div class="rider-topbar-tools">
      <button class="rider-install-button" type="button" data-pwa-install hidden>Install app</button>
      <span class="rider-name" title="<?= h($riderUser['name'] ?? 'Rider') ?>"><?= h($riderUser['name'] ?? 'Rider') ?></span>
      <div class="rider-availability-group" data-rider-availability-root data-csrf="<?= h(csrf_token()) ?>" data-state="<?= h($riderState) ?>" data-break-seconds="<?= $riderBreakLeft ?>">
        <button class="rider-availability" type="button" role="switch" aria-checked="<?= $riderState === 'online' ? 'true' : 'false' ?>" aria-label="Available for new deliveries" data-rider-availability>
          <span class="rider-availability-dot" aria-hidden="true"></span>
          <span data-rider-availability-label><?= h($riderStateLabel) ?></span>
        </button>
        <button class="rider-break-button" type="button" data-rider-break-toggle aria-haspopup="dialog" aria-label="<?= $riderState === 'break' ? 'End break now' : 'Take a break' ?>" <?= $riderState === 'offline' ? 'hidden' : '' ?>>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 9h11v5a5 5 0 0 1-5 5h-1a5 5 0 0 1-5-5V9ZM16 10h1.5a2.5 2.5 0 0 1 0 5H16M8 3v3M11 3v3M14 3v3"/></svg>
          <span data-rider-break-label><?= $riderState === 'break' ? 'End break' : 'Break' ?></span>
        </button>
      </div>
      <span class="rider-local-note" data-rider-availability-note><?= h($riderStateNote) ?></span>
    </div>
  </header>
  <dialog class="rider-modal rider-break-dialog" data-rider-break-dialog aria-labelledby="rider-break-title" aria-describedby="rider-break-message">
    <div class="rider-modal-content">
      <h2 id="rider-break-title">Take a break</h2>
      <p id="rider-break-message">The kitchen can’t assign you new deliveries during your break. You’ll be Online again automatically when the timer ends. Any delivery you’re already carrying stays yours.</p>
      <div class="rider-break-options" role="group" aria-label="Break length">
        <?php foreach (RIDER_BREAK_MINUTES as $breakMinutes): ?>
          <button class="rider-break-option" type="button" data-break-minutes="<?= (int)$breakMinutes ?>"><strong><?= (int)$breakMinutes ?></strong><span>minutes</span></button>
        <?php endforeach; ?>
      </div>
      <div class="rider-modal-actions">
        <button class="rider-button" type="button" data-rider-break-cancel>Cancel</button>
      </div>
    </div>
  </dialog>
  <nav class="rider-tabbar" aria-label="Rider portal navigation">
    <a href="/rider/deliveries.php" <?= $riderActivePage === 'deliveries' ? 'aria-current="page"' : '' ?>>
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7.5h11v10H3zM14 11h4l3 3v3h-7zM7 17.5a1.5 1.5 0 1 0 0 .01M18 17.5a1.5 1.5 0 1 0 0 .01"/></svg>
      <span>Deliveries</span>
    </a>
    <a href="/rider/deliveries.php#history" <?= $riderActivePage === 'history' ? 'aria-current="page"' : '' ?>>
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12a8 8 0 1 0 2.3-5.6L4 8.5M4 4.5v4h4M12 7v5l3 2"/></svg>
      <span>History</span>
    </a>
    <a href="/profile.php" <?= $riderActivePage === 'profile' ? 'aria-current="page"' : '' ?>>
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 21a8 8 0 0 0-16 0M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"/></svg>
      <span>Profile</span>
    </a>
  </nav>
  <div class="rider-content-wrap">
    <?php $shiftBarUser = $riderUser; require __DIR__ . '/shift-bar.php'; ?>
    <header class="rider-page-heading">
      <p class="rider-eyebrow">Rider portal</p>
      <h1><?= h($riderPageTitle) ?></h1>
      <p><?= h($riderPageDescription) ?></p>
    </header>
    <main class="rider-main" id="main-content">
