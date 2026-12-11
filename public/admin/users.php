<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/includes/bootstrap.php';
$current=require_role(['admin']);$pdo=db();$error='';$notice='';
// New team accounts and password resets: the temporary password is shown once, on this response only.
$credentials=null;$addForm=['name'=>'','email'=>'','phone'=>'','role'=>'staff'];$openAddDialog=false;
if($_SERVER['REQUEST_METHOD']==='POST'&&in_array($_POST['action']??'',['create_member','reset_password'],true)){
    verify_csrf();
    $teamAccounts=new TeamAccountService($pdo);
    try{
        if($_POST['action']==='create_member'){
            foreach(array_keys($addForm) as $key){$addForm[$key]=is_string($_POST[$key]??null)?mb_substr((string)$_POST[$key],0,200):'';}
            $credentials=$teamAccounts->create((int)$current['id'],$addForm['name'],$addForm['email'],$addForm['phone'],$addForm['role'])+['reset'=>false];
            $notice='Account created for '.$credentials['name'].'.';
        }else{
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!$id)throw new InvalidArgumentException('Choose an account.');
            $credentials=$teamAccounts->resetPassword((int)$current['id'],$id)+['reset'=>true];
            $notice='New temporary password made for '.$credentials['name'].'.';
        }
        header('Cache-Control: no-store');
    }catch(InvalidArgumentException|DomainException $e){$error=$e->getMessage();$openAddDialog=$_POST['action']==='create_member';}
    catch(Throwable $e){report_error($e);$error='That could not be saved. Please try again.';$openAddDialog=$_POST['action']==='create_member';}
}elseif($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        verify_csrf();$id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);$role=(string)($_POST['role']??'');$active=isset($_POST['is_active'])?1:0;
        if(!$id||!in_array($role,['customer','staff','rider','admin'],true))throw new InvalidArgumentException('Select a valid account and role.');
        if($id===(int)$current['id']&&($role!=='admin'||!$active))throw new DomainException('You cannot remove your own administrator access.');
        $pdo->beginTransaction();
        $stmt=$pdo->prepare('SELECT role,is_active FROM users WHERE id=? FOR UPDATE');$stmt->execute([$id]);$existing=$stmt->fetch();
        if(!$existing)throw new DomainException('Account not found.');
        if($existing['role']==='admin'&&(!(int)$existing['is_active']||$role!=='admin'||!$active)){
            $admins=$pdo->query("SELECT id FROM users WHERE role='admin' AND is_active=1 FOR UPDATE")->fetchAll();
            if(count($admins)<=1)throw new DomainException('At least one active administrator must remain.');
        }
        // A rider carrying deliveries must hand them over first, or those orders could never be completed.
        if($existing['role']==='rider'&&($role!=='rider'||!$active)){
            $carrying=$pdo->prepare("SELECT COUNT(*) FROM orders WHERE rider_id=? AND status='out_for_delivery'");$carrying->execute([$id]);$carryingCount=(int)$carrying->fetchColumn();
            if($carryingCount>0)throw new DomainException('This rider is carrying '.$carryingCount.' '.($carryingCount===1?'delivery':'deliveries').'. Reassign '.($carryingCount===1?'it':'them').' on the kitchen board first, then try again.');
        }
        $pdo->prepare('UPDATE users SET role=?,is_active=?,auth_version=auth_version+1 WHERE id=?')->execute([$role,$active,$id]);
        $pdo->prepare("INSERT INTO activity_logs (user_id,action,entity_type,entity_id,details_json) VALUES (?,'user_updated','user',?,JSON_OBJECT('role',?,'active',?))")->execute([$current['id'],$id,$role,$active]);
        $pdo->commit();
        $notice='Account updated.';
    }catch(InvalidArgumentException|DomainException $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e->getMessage();}
    catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();report_error($e);$error='Could not update that account.';}
}
// Search and role filter run in the database, with pages, so every account stays reachable
// however many customers sign up. Team members are listed before customers.
$teamSearch=mb_substr(trim((string)($_GET['q']??'')),0,100);
$teamRole=(string)($_GET['role']??'all');
if(!in_array($teamRole,['all','admin','staff','rider','customer'],true))$teamRole='all';
$teamPerPage=50;
$where=[];$params=[];
if($teamRole!=='all'){$where[]='role=?';$params[]=$teamRole;}
if($teamSearch!==''){
    $like='%'.addcslashes($teamSearch,'%_\\').'%';
    $where[]='(name LIKE ? OR email LIKE ? OR phone LIKE ?)';array_push($params,$like,$like,$like);
}
$whereSql=$where?'WHERE '.implode(' AND ',$where):'';
$countStmt=$pdo->prepare("SELECT COUNT(*) FROM users $whereSql");$countStmt->execute($params);$teamTotal=(int)$countStmt->fetchColumn();
$teamPages=max(1,(int)ceil($teamTotal/$teamPerPage));
$teamPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1;
$teamPage=min($teamPage,$teamPages);
$usersStmt=$pdo->prepare("SELECT id,name,email,phone,role,is_active,created_at FROM users $whereSql ORDER BY FIELD(role,'admin','staff','rider','customer'),name,id LIMIT $teamPerPage OFFSET ".(($teamPage-1)*$teamPerPage));
$usersStmt->execute($params);$users=$usersStmt->fetchAll();
$teamPageUrl=static fn(int $page):string=>'/admin/users.php?'.http_build_query(array_filter(['q'=>$teamSearch,'role'=>$teamRole!=='all'?$teamRole:null,'page'=>$page>1?$page:null],static fn($v)=>$v!==null&&$v!==''));
$pageTitle='User management — Rice Mo’To';
$adminUser = $current;
$adminActivePage = 'team';
$adminPageEyebrow = 'People & access';
$adminPageTitle = 'Team & accounts';
$adminPageDescription = 'Manage team roles and account access.';
require __DIR__ . '/../../src/includes/admin-layout-start.php';
?>
<main class="mx-auto max-w-7xl">
<?php if($error||($notice && !$credentials)): /* the credentials panel already says what happened */ ?><p role="<?= $error ? 'alert' : 'status' ?>" class="admin-flash <?= $error ? 'is-error' : 'is-success' ?>"><?= h($error?:$notice) ?></p><?php endif; ?>
<section class="admin-card admin-team-card" aria-labelledby="team-table-heading">
  <?php if ($credentials): ?>
    <section class="team-credentials" aria-labelledby="team-credentials-title">
      <h2 id="team-credentials-title"><?= $credentials['reset'] ? 'New temporary password for ' . h($credentials['name']) : 'Account created for ' . h($credentials['name']) ?></h2>
      <p>Give these sign-in details to <?= h(explode(' ', $credentials['name'])[0]) ?> privately, in person or by text. They’ll choose their own password the first time they sign in. <b>This password is shown only once.</b><?= $credentials['reset'] ? ' They have been signed out of every device.' : '' ?></p>
      <dl>
        <div><dt>Sign-in page</dt><dd><?= h(rtrim((string)(env_value('APP_URL') ?: ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost'))), '/') . '/login.php') ?></dd></div>
        <div><dt>Email</dt><dd><?= h($credentials['email']) ?></dd></div>
        <div><dt>Role</dt><dd><?= h(TeamAccountService::ROLES[$credentials['role']] ?? ucfirst($credentials['role'])) ?></dd></div>
        <div><dt>Temporary password</dt><dd><code data-temp-password><?= h($credentials['password']) ?></code> <button class="admin-outline-button" type="button" data-copy-password>Copy</button></dd></div>
      </dl>
    </section>
  <?php endif; ?>
  <div class="admin-team-toolbar">
    <div class="team-title-row">
      <h2 id="team-table-heading">Accounts <span><?= $teamTotal ?></span></h2>
      <button class="primary-button team-add-button" type="button" data-team-add>＋ Add team member</button>
    </div>
    <form method="get" action="/admin/users.php" class="admin-filter-bar" role="search" data-team-filter-form>
      <label class="admin-search-field">Search accounts<input type="search" name="q" value="<?= h($teamSearch) ?>" maxlength="100" data-team-search placeholder="Name, email, or phone"></label>
      <label class="admin-filter-field">Role<select name="role" data-team-role-filter><?php foreach (['all'=>'All roles','admin'=>'Admin','staff'=>'Staff','rider'=>'Rider','customer'=>'Customer'] as $value=>$label): ?><option value="<?= h($value) ?>" <?= $teamRole === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
      <button class="admin-outline-button admin-team-search-button" type="submit">Search</button>
    </form>
  </div>
  <div class="admin-table-scroll">
    <table class="admin-table team-table">
      <thead><tr><th scope="col">Account</th><th scope="col">Phone</th><th scope="col">Role</th><th scope="col">Account status</th></tr></thead>
      <tbody>
        <?php foreach ($users as $account): ?>
          <tr data-team-row data-name="<?= h(mb_strtolower($account['name'] . ' ' . $account['email'] . ' ' . ($account['phone'] ?? ''))) ?>" data-role="<?= h($account['role']) ?>">
            <td data-label="Account"><div class="admin-account-cell"><span class="admin-user-avatar" aria-hidden="true"><?= h(strtoupper(substr((string)$account['name'], 0, 1))) ?></span><span><b data-account-name><?= h($account['name']) ?></b><small><?= h($account['email']) ?></small>
              <?php if (isset(TeamAccountService::ROLES[$account['role']]) && (int)$account['id'] !== (int)$current['id']): ?>
                <form method="post" class="team-reset-form">
                  <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                  <input type="hidden" name="action" value="reset_password">
                  <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                  <button class="team-reset-button" type="submit" data-team-confirm="<?= h('Make a new temporary password for ' . $account['name'] . '? Their current password stops working and they are signed out everywhere.') ?>">Reset password</button>
                </form>
              <?php endif; ?>
            </span></div></td>
            <td data-label="Phone"><?= h($account['phone'] ?? '—') ?></td>
            <td data-label="Role">
              <form method="post" id="user-form-<?= (int)$account['id'] ?>" class="admin-team-form" data-user-form data-original-role="<?= h($account['role']) ?>" data-original-active="<?= (int)$account['is_active'] ?>">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                <span class="admin-badge is-<?= h($account['role']) ?>" data-user-role-badge><?= h(ucfirst($account['role'])) ?></span>
                <label class="sr-only" for="user-role-<?= (int)$account['id'] ?>">Change role for <?= h($account['name']) ?></label>
                <select id="user-role-<?= (int)$account['id'] ?>" name="role" data-user-role>
                  <?php foreach (['customer','staff','rider','admin'] as $role): ?><option value="<?= h($role) ?>" <?= $account['role'] === $role ? 'selected' : '' ?>><?= h(ucfirst($role)) ?></option><?php endforeach; ?>
                </select>
                <noscript><button class="admin-outline-button" type="submit">Save role</button></noscript>
              </form>
            </td>
            <td data-label="Account status">
              <label class="admin-switch-label">
                <span><?= (int)$account['is_active'] ? 'Active' : 'Inactive' ?></span>
                <input form="user-form-<?= (int)$account['id'] ?>" type="checkbox" name="is_active" role="switch" aria-label="<?= h('Account active status for ' . $account['name']) ?>" data-user-active <?= $account['is_active'] ? 'checked' : '' ?>>
                <span class="admin-switch" aria-hidden="true"></span>
              </label>
              <span class="admin-user-status sr-only" aria-live="polite"></span>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$users): ?><tr><td colspan="4"><div class="admin-empty-state"><div><strong>No accounts found</strong><?= ($teamSearch !== '' || $teamRole !== 'all') ? 'No accounts match this search. Try another name or role.' : 'Accounts will appear here when created.' ?></div></div></td></tr><?php endif; ?>
      </tbody>
    </table>
    <p class="admin-filter-empty" data-team-empty hidden>No accounts on this page match. Press Enter or Search to look through every account.</p>
  </div>
  <?php if ($teamPages > 1): ?>
    <nav class="admin-pagination" aria-label="Account pages">
      <?php if ($teamPage > 1): ?><a class="admin-outline-button" href="<?= h($teamPageUrl($teamPage - 1)) ?>" rel="prev">← Previous</a><?php else: ?><span class="admin-outline-button is-disabled" aria-disabled="true">← Previous</span><?php endif; ?>
      <span>Page <?= $teamPage ?> of <?= $teamPages ?> · showing <?= ($teamPage - 1) * $teamPerPage + 1 ?>–<?= min($teamTotal, $teamPage * $teamPerPage) ?> of <?= $teamTotal ?></span>
      <?php if ($teamPage < $teamPages): ?><a class="admin-outline-button" href="<?= h($teamPageUrl($teamPage + 1)) ?>" rel="next">Next →</a><?php else: ?><span class="admin-outline-button is-disabled" aria-disabled="true">Next →</span><?php endif; ?>
    </nav>
  <?php endif; ?>
</section>
<dialog class="admin-modal-dialog team-add-dialog" data-team-add-dialog aria-labelledby="team-add-title" data-open="<?= $openAddDialog ? '1' : '0' ?>">
  <form class="admin-modal-panel" method="post" action="/admin/users.php" data-team-add-form>
    <header class="admin-modal-heading"><div><p>Team</p><h2 id="team-add-title">Add team member</h2></div></header>
    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="action" value="create_member">
    <?php if ($openAddDialog && $error !== ''): ?><p class="admin-flash is-error" role="alert"><?= h($error) ?></p><?php endif; ?>
    <div class="admin-modal-form-grid">
      <div class="form-field admin-field-full"><label for="team-add-name">Name</label><input id="team-add-name" name="name" required maxlength="120" autocomplete="off" value="<?= h($addForm['name']) ?>"></div>
      <div class="form-field"><label for="team-add-email">Email</label><input id="team-add-email" name="email" type="email" required maxlength="190" autocomplete="off" value="<?= h($addForm['email']) ?>"><small class="admin-field-hint">They sign in with this.</small></div>
      <div class="form-field"><label for="team-add-phone">Mobile (optional)</label><input id="team-add-phone" name="phone" type="tel" inputmode="tel" maxlength="20" placeholder="0917 123 4567" value="<?= h($addForm['phone']) ?>"></div>
      <div class="form-field admin-field-full"><label for="team-add-role">Role</label>
        <select id="team-add-role" name="role" data-team-add-role>
          <?php foreach (TeamAccountService::ROLES as $value => $label): ?><option value="<?= h($value) ?>" <?= $addForm['role'] === $value ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
        </select>
        <small class="admin-field-hint">Staff use the kitchen board, riders the delivery app, admins everything.</small>
      </div>
    </div>
    <p class="admin-field-hint">You’ll see a temporary password once. They choose their own password when they first sign in.</p>
    <div class="admin-modal-actions">
      <button class="admin-outline-button" type="button" data-team-add-cancel>Cancel</button>
      <button class="primary-button" type="submit">Create account</button>
    </div>
  </form>
</dialog>
<dialog class="admin-modal-dialog admin-confirm-role-dialog" data-role-confirm-dialog aria-labelledby="role-confirm-title" aria-describedby="role-confirm-message">
  <div class="admin-modal-panel">
    <header class="admin-modal-heading"><div><p>Access confirmation</p><h2 id="role-confirm-title">Confirm administrator change</h2></div></header>
    <p id="role-confirm-message" data-role-confirm-message></p>
    <div class="admin-modal-actions">
      <button class="admin-outline-button" type="button" data-role-cancel>Cancel</button>
      <button class="primary-button" type="button" data-role-confirm>Confirm change</button>
    </div>
  </div>
</dialog>
</main>
<script src="/assets/js/admin-users.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/js/admin-users.js') ?>"></script>
<?php require __DIR__ . '/../../src/includes/admin-layout-end.php'; ?>
