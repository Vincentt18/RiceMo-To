<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Staff & attendance: who is working now, and everyone's time in / time out.
$admin = require_role(['admin']);
$adminId = (int)$admin['id'];
$pdo = db();
$shifts = new ShiftService($pdo);

/** Rebuilds a page address from known filters only (also used to return after a change). */
$cleanQuery = static function (array $input): array {
    $query = [];
    if (is_string($input['range'] ?? null) && isset(ReportPeriod::PRESETS[$input['range']])) $query['range'] = $input['range'];
    foreach (['from', 'to'] as $key) {
        if (is_string($input[$key] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $input[$key]) === 1) $query[$key] = $input[$key];
    }
    $person = filter_var($input['person'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($person) $query['person'] = $person;
    return $query;
};

// ---------- Changes (time someone in/out, correct, add, delete) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    parse_str((string)($_POST['return_query'] ?? ''), $returnInput);
    $returnQuery = $cleanQuery($returnInput);
    $nameOf = static function (?int $userId) use ($pdo): string {
        if (!$userId) return '';
        $stmt = $pdo->prepare('SELECT name FROM users WHERE id=?');
        $stmt->execute([$userId]);
        return (string)($stmt->fetchColumn() ?: '');
    };
    try {
        $action = (string)($_POST['action'] ?? '');
        $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $shiftId = filter_var($_POST['shift_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        switch ($action) {
            case 'clock_in':
                if (!$userId) throw new InvalidArgumentException('Choose who to time in.');
                $shifts->clockIn($userId, $adminId);
                $notice = $nameOf($userId) . ' is timed in.';
                break;
            case 'clock_out':
                if (!$userId) throw new InvalidArgumentException('Choose who to time out.');
                $shifts->clockOut($userId, $adminId);
                $notice = $nameOf($userId) . ' is timed out.';
                break;
            case 'save_entry':
                if (!$shiftId && !$userId) throw new InvalidArgumentException('Choose a staff member or rider.');
                $shifts->saveEntry($adminId, $shiftId, (int)$userId, (string)($_POST['clock_in'] ?? ''), (string)($_POST['clock_out'] ?? ''),
                    (string)($_POST['reason'] ?? ''), new DateTimeImmutable());
                $notice = $shiftId ? 'Entry corrected.' : 'Entry added for ' . $nameOf($userId) . '.';
                break;
            case 'delete_entry':
                if (!$shiftId) throw new InvalidArgumentException('Choose an entry to delete.');
                $shifts->deleteEntry($adminId, $shiftId, (string)($_POST['reason'] ?? ''));
                $notice = 'Entry deleted.';
                break;
            default:
                throw new InvalidArgumentException('Unknown action.');
        }
        $_SESSION['staff_flash'] = ['success', $notice];
    } catch (InvalidArgumentException | DomainException $e) {
        $_SESSION['staff_flash'] = ['error', $e->getMessage()];
    } catch (Throwable $e) {
        report_error($e);
        $_SESSION['staff_flash'] = ['error', 'That change could not be saved. Please try again.'];
    }
    header('Location: /admin/staff.php' . ($returnQuery ? '?' . http_build_query($returnQuery) : ''), true, 303);
    exit;
}

$period = ReportPeriod::fromRequest($_GET, new DateTimeImmutable('today'));
$personFilter = $cleanQuery($_GET)['person'] ?? null;
$pageQuery = $period->query() + ($personFilter ? ['person' => $personFilter] : []);

// ---------- Timesheet export (Excel opens CSV directly) ----------
if (($_GET['export'] ?? null) === 'timesheet') {
    try {
        $rows = array_reverse($shifts->timesheet($period, $personFilter));
        $csv = [['Person', 'Role', 'Date', 'Time in', 'Time out', 'Hours', 'Status', 'Note']];
        foreach ($rows as $row) {
            $in = new DateTimeImmutable((string)$row['clock_in_at']);
            $out = $row['open'] ? null : new DateTimeImmutable((string)$row['clock_out_at']);
            $csv[] = [$row['name'], ucfirst((string)$row['role']), $in->format('Y-m-d'), $in->format('H:i'),
                $out ? ($out->format('Y-m-d') === $in->format('Y-m-d') ? $out->format('H:i') : $out->format('Y-m-d H:i')) : '',
                ShiftService::hoursDecimal($row['seconds']), $row['open'] ? 'On shift (counted until now)' : 'Complete',
                $row['edit_reason'] !== null ? 'Changed by ' . ($row['edited_by_name'] ?? 'an admin') . ': ' . $row['edit_reason'] : ''];
        }
        $csv[] = [];
        $csv[] = ['Person', 'Role', 'Days worked', 'Shifts', 'Total hours', 'Average hours per day', 'Still open'];
        foreach (ShiftService::summarize($rows) as $person) {
            $csv[] = [$person['name'], ucfirst($person['role']), $person['days'], $person['shifts'], ShiftService::hoursDecimal($person['seconds']),
                ShiftService::hoursDecimal($person['average']), $person['open']];
        }
        $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,'timesheet_exported','report',NULL,JSON_OBJECT('from',?,'to',?,'person',?))")
            ->execute([$adminId, $period->from->format('Y-m-d'), $period->to->format('Y-m-d'), $personFilter]);
    } catch (Throwable $e) {
        report_error($e);
        http_response_code(500);
        exit('The timesheet could not be created. Please try again.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . sprintf('rice-moto-timesheet-%s-to-%s.csv', $period->from->format('Y-m-d'), $period->to->format('Y-m-d')) . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    foreach ($csv as $line) {
        fputcsv($out, array_map([ReportService::class, 'csvCell'], $line), ',', '"', '');
    }
    fclose($out);
    exit;
}

// ---------- Page data ----------
$loadError = '';
try {
    $team = $shifts->team();
    $people = $shifts->people();
    $rows = $shifts->timesheet($period, $personFilter);
} catch (Throwable $e) {
    report_error($e);
    $loadError = 'Staff time records could not be loaded. If you just updated the site, run the installer again to add the time records table.';
    $team = $people = $rows = [];
}
$summary = ShiftService::summarize($rows);
$flash = $_SESSION['staff_flash'] ?? null;
unset($_SESSION['staff_flash']);

$onShift = array_values(array_filter($team, static fn(array $p): bool => $p['shift_id'] !== null));
$longOpen = count(array_filter($onShift, static fn(array $p): bool => ShiftService::isLong($p['open_seconds'])));
$todayTotal = array_sum(array_column($team, 'today_seconds'));
$periodTotal = array_sum(array_column($rows, 'seconds'));
$filteredName = '';
foreach ($people as $person) {
    if ((int)$person['id'] === $personFilter) $filteredName = (string)$person['name'];
}

$now = new DateTimeImmutable();
$today = $now->format('Y-m-d');
$yesterday = $now->modify('-1 day')->format('Y-m-d');
$dt = static fn(?string $value): ?DateTimeImmutable => $value === null ? null : new DateTimeImmutable($value);
$when = static function (DateTimeImmutable $time) use ($today, $yesterday): string {
    $day = $time->format('Y-m-d');
    if ($day === $today) return 'today ' . $time->format('g:i A');
    if ($day === $yesterday) return 'yesterday ' . $time->format('g:i A');
    return $time->format('M j, g:i A');
};
$duration = [ShiftService::class, 'formatDuration'];
$returnQuery = http_build_query($pageQuery);
$exportUrl = '/admin/staff.php?' . http_build_query($pageQuery + ['export' => 'timesheet']);
$nowLocal = $now->format('Y-m-d\TH:i');

$pageTitle = 'Staff & attendance — Rice Mo’To';
$adminUser = $admin;
$adminActivePage = 'staff';
$adminPageEyebrow = 'People';
$adminPageTitle = 'Staff & attendance';
$adminPageDescription = 'See who’s working now, and everyone’s time in and time out.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="reports-page staff-page">
  <?php if ($flash): ?><p class="admin-flash <?= $flash[0] === 'error' ? 'is-error' : 'is-success' ?>" role="<?= $flash[0] === 'error' ? 'alert' : 'status' ?>"><?= h($flash[1]) ?></p><?php endif; ?>
  <?php if ($loadError !== ''): ?><p class="admin-flash is-error" role="alert"><?= h($loadError) ?></p><?php endif; ?>

  <section class="admin-kpi-grid reports-kpis staff-kpis" aria-label="Attendance at a glance">
    <article class="kpi-card"><span>On shift now</span><strong><?= count($onShift) ?></strong><small><?= count($team) ?> staff and riders in total</small></article>
    <article class="kpi-card"><span>Hours worked today</span><strong><?= h($duration($todayTotal)) ?></strong><small>Everyone, including shifts still open</small></article>
    <article class="kpi-card"><span>Open too long</span><strong><?= $longOpen ?></strong><small><?= $longOpen ? 'Over ' . ShiftService::LONG_SHIFT_HOURS . ' hours: forgot to time out?' : 'No forgotten time-outs' ?></small></article>
  </section>

  <!-- Working now -->
  <section class="admin-panel reports-panel" aria-labelledby="now-heading">
    <div class="admin-panel-heading"><div><h2 id="now-heading">Working now</h2><p>Staff and riders time in and out from their own screens. You can do it for them if they forget.</p></div></div>
    <?php if (!$team): ?>
      <div class="admin-empty-state"><div><strong>No staff or riders yet</strong>Give someone the Staff or Rider role on the <a href="/admin/users.php">Team page</a>, and they’ll appear here.</div></div>
    <?php else: ?>
      <ul class="staff-team-grid">
        <?php foreach ($team as $person):
            $isOn = $person['shift_id'] !== null;
            $isLong = $isOn && ShiftService::isLong($person['open_seconds']);
            $since = $dt($person['since']);
            $lastOut = $dt($person['last_out']);
        ?>
          <li class="staff-card<?= $isOn ? ' is-on' : '' ?><?= $isLong ? ' is-long' : '' ?>">
            <div class="staff-card-head">
              <span class="admin-user-avatar" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($person['name'], 0, 1))) ?></span>
              <span class="staff-card-name"><b><?= h($person['name']) ?></b><span class="admin-badge is-<?= h($person['role']) ?>"><?= h(ucfirst($person['role'])) ?></span><?php if (!$person['is_active']): ?> <span class="admin-badge is-inactive">Inactive</span><?php endif; ?></span>
            </div>
            <p class="staff-card-status">
              <span class="staff-dot" aria-hidden="true"></span>
              <?php if ($isOn): ?>
                <span><b>On shift</b> since <?= h($when($since)) ?> · <?= h($duration($person['open_seconds'])) ?></span>
              <?php elseif ($lastOut): ?>
                <span><b>Off</b> · last time out <?= h($when($lastOut)) ?></span>
              <?php else: ?>
                <span><b>Off</b> · hasn’t timed in yet</span>
              <?php endif; ?>
            </p>
            <?php if ($isLong): ?><p class="staff-card-warning">Open for <?= h($duration($person['open_seconds'])) ?>. Did they forget to time out? Time them out, then correct the time in the timesheet.</p><?php endif; ?>
            <div class="staff-card-foot">
              <small>Today: <b><?= h($duration($person['today_seconds'])) ?></b></small>
              <form method="post" action="/admin/staff.php">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="return_query" value="<?= h($returnQuery) ?>">
                <input type="hidden" name="user_id" value="<?= (int)$person['id'] ?>">
                <?php if ($isOn): ?>
                  <input type="hidden" name="action" value="clock_out">
                  <button class="admin-outline-button" type="submit" data-staff-confirm="<?= h('Time out ' . $person['name'] . ' now?' . ($person['role'] === 'rider' ? ' They will be Offline for new deliveries.' : '')) ?>">Time out</button>
                <?php elseif ($person['is_active'] && in_array($person['role'], ShiftService::TRACKED_ROLES, true)): ?>
                  <input type="hidden" name="action" value="clock_in">
                  <button class="admin-outline-button" type="submit" data-staff-confirm="<?= h('Time in ' . $person['name'] . ' now? Use this only if they can’t do it themselves.') ?>">Time in</button>
                <?php endif; ?>
              </form>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <p class="reports-note">Roles and account access are managed on the <a href="/admin/users.php">Team page</a>.</p>
  </section>

  <!-- Timesheet -->
  <section class="admin-panel reports-panel" aria-labelledby="timesheet-heading">
    <div class="admin-panel-heading"><div><h2 id="timesheet-heading">Timesheet</h2><p>Time in and time out for <?= h($filteredName !== '' ? $filteredName : 'everyone') ?> · <?= h($period->label()) ?></p></div></div>

    <form class="reports-toolbar staff-toolbar" method="get" action="/admin/staff.php" data-report-form>
      <label class="admin-filter-field">Period
        <select name="range" data-report-range>
          <?php foreach (ReportPeriod::PRESETS as $key => $label): ?>
            <option value="<?= h($key) ?>" <?= $period->preset === $key ? 'selected' : '' ?>><?= h($label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="reports-custom-dates" data-report-custom>
        <label class="admin-filter-field">From<input type="date" name="from" value="<?= h($period->from->format('Y-m-d')) ?>" max="<?= h($today) ?>"></label>
        <label class="admin-filter-field">To<input type="date" name="to" value="<?= h($period->to->format('Y-m-d')) ?>" max="<?= h($today) ?>"></label>
      </div>
      <label class="admin-filter-field">Person
        <select name="person" data-staff-person-filter>
          <option value="">Everyone</option>
          <?php foreach ($people as $person): ?>
            <option value="<?= (int)$person['id'] ?>" <?= (int)$person['id'] === $personFilter ? 'selected' : '' ?>><?= h($person['name'] . ' (' . ucfirst((string)$person['role']) . ($person['is_active'] ? '' : ', inactive') . ')') ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <button class="admin-outline-button" type="submit">Show</button>
      <div class="reports-actions">
        <button class="admin-outline-button" type="button" data-staff-add <?= $people ? '' : 'disabled' ?>>Add missed entry</button>
        <a class="admin-outline-button" href="<?= h($exportUrl) ?>">Export to Excel (CSV)</a>
      </div>
    </form>
    <?php if ($period->error !== ''): ?><p class="admin-flash is-error" role="alert"><?= h($period->error) ?> Showing the last 7 days instead.</p><?php endif; ?>

    <?php if (!$rows): ?>
      <div class="admin-empty-state"><div><strong>No time records in this period</strong>Entries appear here when staff and riders time in.</div></div>
    <?php else: ?>
      <h3 class="reports-subheading">Totals per person</h3>
      <div class="admin-table-scroll"><table class="admin-table reports-table">
        <thead><tr><th scope="col">Person</th><th scope="col">Role</th><th scope="col" class="is-number">Days worked</th><th scope="col" class="is-number">Shifts</th><th scope="col" class="is-number">Total time</th><th scope="col" class="is-number">Average per day</th></tr></thead>
        <tbody>
          <?php foreach ($summary as $person): ?>
            <tr>
              <td><b><?= h($person['name']) ?></b><?php if ($person['open']): ?> <span class="admin-badge is-active">On shift</span><?php endif; ?></td>
              <td><?= h(ucfirst($person['role'])) ?></td>
              <td class="is-number"><?= (int)$person['days'] ?></td>
              <td class="is-number"><?= (int)$person['shifts'] ?></td>
              <td class="is-number"><?= h($duration($person['seconds'])) ?></td>
              <td class="is-number"><?= h($duration($person['average'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <?php if (count($summary) > 1): ?><tfoot><tr><td colspan="4"><b>Everyone</b></td><td class="is-number"><b><?= h($duration($periodTotal)) ?></b></td><td></td></tr></tfoot><?php endif; ?>
      </table></div>

      <h3 class="reports-subheading">Entries</h3>
      <div class="admin-table-scroll"><table class="admin-table reports-table staff-entries">
        <thead><tr><th scope="col">Date</th><th scope="col">Person</th><th scope="col">Time in</th><th scope="col">Time out</th><th scope="col" class="is-number">Hours</th><th scope="col">Note</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>
          <?php foreach ($rows as $row):
              $in = new DateTimeImmutable((string)$row['clock_in_at']);
              $out = $dt($row['clock_out_at']);
              $notes = [];
              if ($row['edit_reason'] !== null) {
                  $notes[] = 'Changed by ' . ($row['edited_by_name'] ?? 'an admin') . ': “' . $row['edit_reason'] . '”';
              } else {
                  if ($row['clock_in_by'] !== null && (int)$row['clock_in_by'] !== $row['user_id']) $notes[] = 'Timed in by ' . ($row['in_by_name'] ?? 'an admin');
                  if ($row['clock_out_by'] !== null && (int)$row['clock_out_by'] !== $row['user_id']) $notes[] = 'Timed out by ' . ($row['out_by_name'] ?? 'an admin');
              }
          ?>
            <tr>
              <td class="reports-nowrap"><?= h($in->format('D, M j')) ?></td>
              <td><b><?= h($row['name']) ?></b> <small class="reports-muted"><?= h(ucfirst((string)$row['role'])) ?></small></td>
              <td class="reports-nowrap"><?= h($in->format('g:i A')) ?></td>
              <td class="reports-nowrap">
                <?php if ($out === null): ?>
                  <span class="admin-badge <?= ShiftService::isLong($row['seconds']) ? 'is-critical' : 'is-active' ?>"><?= ShiftService::isLong($row['seconds']) ? 'Still open' : 'On shift' ?></span>
                <?php else: ?>
                  <?= h($out->format('Y-m-d') === $in->format('Y-m-d') ? $out->format('g:i A') : $out->format('M j, g:i A')) ?>
                <?php endif; ?>
              </td>
              <td class="is-number"><?= h($duration($row['seconds'])) ?><?= $out === null ? '<span class="sr-only"> so far</span>' : '' ?></td>
              <td class="staff-note"><?= h(implode(' · ', $notes)) ?></td>
              <td class="reports-nowrap">
                <button class="admin-outline-button staff-edit-button" type="button" data-staff-edit
                  data-shift-id="<?= $row['id'] ?>" data-user-id="<?= $row['user_id'] ?>" data-name="<?= h($row['name']) ?>"
                  data-in="<?= h($in->format('Y-m-d\TH:i')) ?>" data-out="<?= h($out ? $out->format('Y-m-d\TH:i') : '') ?>"
                  aria-label="<?= h('Correct ' . $row['name'] . '’s entry on ' . $in->format('M j')) ?>">Correct</button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php if (count($rows) >= ShiftService::ROW_LIMIT): ?><p class="reports-note">Showing the latest <?= ShiftService::ROW_LIMIT ?> entries. Choose a shorter period to see the rest.</p><?php endif; ?>
      <p class="reports-note">A shift counts on the day it started. Shifts still open are counted up to now.</p>
    <?php endif; ?>
  </section>
</main>

<dialog class="admin-modal-dialog staff-entry-dialog" data-staff-dialog aria-labelledby="staff-dialog-title">
  <form class="admin-modal-panel" method="post" action="/admin/staff.php" data-staff-form>
    <header class="admin-modal-heading"><div><p>Timesheet</p><h2 id="staff-dialog-title" data-staff-dialog-title>Add missed entry</h2></div></header>
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="return_query" value="<?= h($returnQuery) ?>">
    <input type="hidden" name="action" value="save_entry" data-staff-action>
    <input type="hidden" name="shift_id" value="" data-staff-shift-id>
    <div class="admin-modal-form-grid">
      <div class="form-field admin-field-full" data-staff-person-field>
        <label for="staff-entry-person">Person</label>
        <select id="staff-entry-person" name="user_id" required data-staff-person>
          <option value="">Choose…</option>
          <?php foreach ($people as $person): ?>
            <option value="<?= (int)$person['id'] ?>"><?= h($person['name'] . ' (' . ucfirst((string)$person['role']) . ')') ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <p class="admin-field-full staff-dialog-person" data-staff-person-name hidden></p>
      <div class="form-field">
        <label for="staff-entry-in">Time in</label>
        <input id="staff-entry-in" name="clock_in" type="datetime-local" required max="<?= h($nowLocal) ?>" data-staff-in>
      </div>
      <div class="form-field">
        <label for="staff-entry-out">Time out</label>
        <input id="staff-entry-out" name="clock_out" type="datetime-local" max="<?= h($nowLocal) ?>" data-staff-out>
        <small class="admin-field-hint">Leave empty if they’re still working.</small>
      </div>
      <div class="form-field admin-field-full">
        <label for="staff-entry-reason">Reason for the change</label>
        <input id="staff-entry-reason" name="reason" type="text" required minlength="3" maxlength="<?= ShiftService::REASON_MAX ?>" placeholder="e.g. forgot to time out" data-staff-reason>
        <small class="admin-field-hint">Saved with the entry and in the audit log.</small>
      </div>
    </div>
    <div class="admin-modal-actions staff-dialog-actions">
      <button class="admin-danger-text-button" type="button" data-staff-delete hidden>Delete entry</button>
      <button class="admin-outline-button" type="button" data-staff-cancel>Cancel</button>
      <button class="primary-button" type="submit">Save</button>
    </div>
  </form>
</dialog>
<script src="/assets/js/reports.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/reports.js') ?>" defer></script>
<script src="/assets/js/staff.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/staff.js') ?>" defer></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
