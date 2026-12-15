<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';

// Admin → Tables: QR table ordering (TableService). Turn the feature on or off, add and rename
// tables, stop a table taking orders, replace a table's QR code and print the QR codes.
$adminUser = require_role(['admin']);
$pdo = db();
$tables = new TableService($pdo);
$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf();
        $actorId = (int)$adminUser['id'];
        $tableId = (int)filter_var($_POST['table_id'] ?? 0, FILTER_VALIDATE_INT);
        $notice = match ((string)($_POST['action'] ?? '')) {
            'set_qr' => $tables->setQrEnabled($actorId, ($_POST['enabled'] ?? '') === '1'),
            'create' => $tables->create($actorId, (string)($_POST['label'] ?? '')),
            'rename' => $tables->rename($actorId, $tableId, (string)($_POST['label'] ?? '')),
            'set_active' => $tables->setActive($actorId, $tableId, ($_POST['active'] ?? '') === '1'),
            'new_code' => $tables->regenerateCode($actorId, $tableId),
            default => throw new InvalidArgumentException('Choose a valid action.'),
        };
    } catch (InvalidArgumentException | DomainException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        report_error($e);
        $error = 'Unable to update the tables.';
    }
}
$qrEnabled = $tables->qrEnabled();
$list = $tables->all();
$csrf = csrf_token();
$pageTitle = 'Tables — Rice Mo’To';
$showAdminConfirm = true;
$adminActivePage = 'tables';
$adminPageEyebrow = 'Dine-in';
$adminPageTitle = 'Tables & QR ordering';
$adminPageDescription = 'Let diners order from their table by scanning a QR code, and pay at the counter.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="mx-auto max-w-5xl">
<?php if ($error || $notice): ?><p role="<?= $error ? 'alert' : 'status' ?>" class="admin-flash <?= $error ? 'is-error' : 'is-success' ?>"><?= h($error ?: $notice) ?></p><?php endif; ?>

<section class="admin-settings-card admin-tables-card" aria-labelledby="qr-ordering-heading">
  <div class="admin-settings-panel-heading">
    <h2 id="qr-ordering-heading">QR table ordering is <?= $qrEnabled ? 'on' : 'off' ?></h2>
    <p>
      Diners scan the QR code on their table, enter their name and order. A phone’s first order waits in
      <b>New</b> on the kitchen board until staff accept it; its later orders go straight to the kitchen. The table
      pays at the counter when it leaves: <b>Quick POS → Open tables → Settle</b>.
    </p>
    <?php if (!$qrEnabled): ?>
      <p class="admin-tables-warning">
        Before turning this on, update the Privacy Notice to cover table orders (a diner’s name and a cookie
        that recognises their phone) and have it reviewed. See <code>docs/qr-ordering-privacy-draft.md</code>.
      </p>
    <?php endif; ?>
  </div>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="set_qr">
    <input type="hidden" name="enabled" value="<?= $qrEnabled ? '0' : '1' ?>">
    <button class="<?= $qrEnabled ? 'admin-outline-button' : 'primary-button' ?>"><?= $qrEnabled ? 'Turn QR ordering off' : 'Turn QR ordering on' ?></button>
  </form>
</section>

<section class="admin-settings-card admin-tables-card" aria-labelledby="tables-heading">
  <div class="admin-settings-panel-heading admin-tables-heading">
    <div><h2 id="tables-heading">Tables</h2><p>Each table has its own secret QR code. Print it and stick it on the table.</p></div>
    <?php if ($list): ?><a class="admin-outline-button" href="/admin/table-qr.php" target="_blank" rel="noopener">Print all QR codes</a><?php endif; ?>
  </div>
  <form method="post" class="admin-tables-add">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="create">
    <div class="form-field"><label for="table-label">New table</label><input id="table-label" name="label" maxlength="40" placeholder="1, 2, Patio 3…" required></div>
    <button class="primary-button">Add table</button>
  </form>
  <?php if (!$list): ?>
    <p class="admin-muted-row">No tables yet. Add one above.</p>
  <?php else: ?>
    <div class="admin-table-scroll mt-5">
      <table class="admin-table">
        <thead><tr><th scope="col">Table</th><th scope="col">QR orders</th><th scope="col">Bill</th><th scope="col">Actions</th></tr></thead>
        <tbody>
          <?php foreach ($list as $row): $active = (int)$row['is_active'] === 1; ?>
            <tr>
              <td data-label="Table">
                <form method="post" class="admin-tables-rename">
                  <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="rename"><input type="hidden" name="table_id" value="<?= (int)$row['id'] ?>">
                  <label class="sr-only" for="table-name-<?= (int)$row['id'] ?>">Table name</label>
                  <input id="table-name-<?= (int)$row['id'] ?>" name="label" maxlength="40" value="<?= h($row['label']) ?>" required>
                  <button class="admin-outline-button">Rename</button>
                </form>
              </td>
              <td data-label="QR orders"><span class="admin-badge <?= $active ? 'is-active' : 'is-inactive' ?>"><?= $active ? 'Taking orders' : 'Off' ?></span></td>
              <td data-label="Bill"><?= $row['open_session_id'] ? 'Open bill' : '—' ?></td>
              <td data-label="Actions"><div class="admin-inline-actions">
                <a class="admin-outline-button" href="/admin/table-qr.php?table=<?= (int)$row['id'] ?>" target="_blank" rel="noopener">Print QR</a>
                <a class="admin-outline-button" href="/table.php?t=<?= h(rawurlencode((string)$row['code'])) ?>" target="_blank" rel="noopener" data-table-page-link="<?= h($row['label']) ?>">Open page</a>
                <form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="set_active"><input type="hidden" name="table_id" value="<?= (int)$row['id'] ?>"><input type="hidden" name="active" value="<?= $active ? '0' : '1' ?>"><button class="admin-outline-button"><?= $active ? 'Stop orders' : 'Take orders' ?></button></form>
                <form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="new_code"><input type="hidden" name="table_id" value="<?= (int)$row['id'] ?>"><button type="button" class="admin-danger-text-button" data-delete-trigger data-delete-title="Replace this QR code?" data-delete-message="<?= h('Table ' . $row['label'] . '’s printed QR code will stop working. Print the new one and replace it on the table.') ?>">New QR code</button></form>
              </div></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
</main>
<dialog class="admin-delete-dialog" data-delete-dialog aria-labelledby="delete-dialog-title" aria-describedby="delete-dialog-message">
  <h2 id="delete-dialog-title">Replace this QR code?</h2>
  <p id="delete-dialog-message">The printed QR code will stop working.</p>
  <div class="admin-delete-actions">
    <button class="admin-delete-cancel" type="button" data-delete-cancel autofocus>Cancel</button>
    <button class="admin-delete-continue" type="button" data-delete-confirm>Continue</button>
  </div>
</dialog>
<script src="<?= h(asset_url('/assets/js/admin-confirm.js')) ?>" defer></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
