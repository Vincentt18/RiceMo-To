<?php
// "Time in / Time out" bar for staff (kitchen workspace) and riders.
// Expects $shiftBarUser (the signed-in user). Shows nothing for other roles, and the page
// keeps working without it if the shift record can't be read.
$shiftBarUser = $shiftBarUser ?? null;
if (!is_array($shiftBarUser) || !in_array($shiftBarUser['role'] ?? '', ShiftService::TRACKED_ROLES, true)) {
    return;
}
try {
    $shiftBarStatus = (new ShiftService(db()))->status((int)$shiftBarUser['id']);
} catch (Throwable $e) {
    error_log('Shift status unavailable: ' . $e->getMessage());
    return;
}
$shiftBarOn = $shiftBarStatus['on_shift'];
$shiftBarSince = $shiftBarStatus['since'] !== null ? new DateTimeImmutable($shiftBarStatus['since']) : null;
$shiftBarSinceLabel = '';
if ($shiftBarSince !== null) {
    $shiftBarSinceLabel = $shiftBarSince->format('Y-m-d') === date('Y-m-d') ? $shiftBarSince->format('g:i A') : $shiftBarSince->format('M j, g:i A');
}
$shiftBarVersion = static fn(string $path): int => (int)@filemtime(__DIR__ . '/../../public' . $path);
?>
<link rel="stylesheet" href="/assets/css/shift-bar.css?v=<?= $shiftBarVersion('/assets/css/shift-bar.css') ?>">
<section class="shift-bar<?= $shiftBarOn ? ' is-on' : '' ?><?= $shiftBarStatus['long'] ? ' is-long' : '' ?>" aria-label="Your shift" data-shift-bar
  data-csrf="<?= h(csrf_token()) ?>" data-role="<?= h((string)$shiftBarUser['role']) ?>"
  data-on-shift="<?= $shiftBarOn ? '1' : '0' ?>" data-since="<?= h((string)$shiftBarStatus['since']) ?>"
  data-seconds="<?= (int)$shiftBarStatus['seconds'] ?>" data-today-seconds="<?= (int)$shiftBarStatus['today_seconds'] ?>"
  data-long-hours="<?= ShiftService::LONG_SHIFT_HOURS ?>">
  <span class="shift-bar-dot" aria-hidden="true"></span>
  <p class="shift-bar-text" aria-live="polite">
    <b data-shift-title><?= $shiftBarOn ? h('On shift since ' . $shiftBarSinceLabel) : 'You’re not timed in' ?></b>
    <small data-shift-detail><?php
      if ($shiftBarOn) {
          echo h(ShiftService::formatDuration($shiftBarStatus['seconds']) . ' so far · today ' . ShiftService::formatDuration($shiftBarStatus['today_seconds']));
      } elseif ($shiftBarStatus['today_seconds'] > 0) {
          echo h('Worked today: ' . ShiftService::formatDuration($shiftBarStatus['today_seconds']));
      } else {
          echo 'Tap Time in when you start work.';
      }
    ?></small>
  </p>
  <button class="shift-bar-button" type="button" data-shift-toggle><?= $shiftBarOn ? 'Time out' : 'Time in' ?></button>
</section>
<script src="/assets/js/shift-clock.js?v=<?= $shiftBarVersion('/assets/js/shift-clock.js') ?>" defer></script>
