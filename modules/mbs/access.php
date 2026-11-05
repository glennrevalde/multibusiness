<?php
declare(strict_types=1);

/**
 * Staff Business Access: which businesses each user works with. Page rights come from the user's role (Users & Roles);
 * this narrows them to businesses: a carwash manager sees carwash jobs, invoices, stock and reports only. A user with
 * no business ticked works with all of them; administrators always do.
 */
$pageKey = 'mbs.access';
ops_actions(['save' => function () use ($pageKey) {
    Access::require($pageKey, 'edit');
    $uid = pint('user_id');
    $u = DB::row('SELECT * FROM users WHERE id = :id', ['id' => $uid]);
    if (!$u) {
        fail('User not found.');
    }
    $before = DB::column('SELECT business FROM mb_user_scopes WHERE user_id = :u', ['u' => $uid]);
    $new = array_values(array_intersect(array_keys(MB::businesses()), (array)($_POST['biz'] ?? [])));
    DB::tx(function () use ($uid, $new) {
        DB::run('DELETE FROM mb_user_scopes WHERE user_id = :u', ['u' => $uid]);
        foreach ($new as $b) {
            DB::insert('mb_user_scopes', ['user_id' => $uid, 'business' => $b, 'branch_id' => MB::defaultBranch(), 'created_by' => Auth::id()]);
        }
    });
    Audit::log('update', 'mbs', 'user_scope', $uid, $u['username'], ['page_key' => $pageKey, 'changes' => [['field' => 'businesses', 'old' => implode(',', $before) ?: 'all', 'new' => implode(',', $new) ?: 'all']]]);
    return $u['full_name'] . ($new ? ' now works with ' . implode(', ', array_map(fn($b) => MB::name($b), $new)) . '.' : ' now works with every business.');
}]);
$users = DB::all("SELECT u.id, u.username, u.full_name, u.status, GROUP_CONCAT(DISTINCT r.name SEPARATOR ', ') AS roles, MAX(r.is_admin) AS is_admin
                    FROM users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id WHERE u.is_platform = 0 GROUP BY u.id, u.username, u.full_name, u.status ORDER BY u.full_name");
$scopes = [];
foreach (DB::all('SELECT user_id, business FROM mb_user_scopes') as $s) {
    $scopes[$s['user_id']][] = $s['business'];
}
$edit = Access::can($pageKey, 'edit');
layout_start('Staff Business Access', ['subtitle' => 'Which businesses each user works with', 'actions' => page_btn('admin.users', [], 'Users & roles', 'btn-outline-secondary', 'people')]);
?>
<div class="card"><div class="table-responsive"><table class="table align-middle">
  <thead><tr><th>User</th><th>Role</th><th>Businesses</th><th></th></tr></thead><tbody>
  <?php foreach ($users as $u): $mine = $scopes[$u['id']] ?? []; ?><tr class="<?= $u['status'] !== 'active' ? 'text-muted' : '' ?>">
    <td><strong><?= h($u['full_name']) ?></strong><div class="small text-muted"><?= h($u['username']) ?></div></td><td class="small"><?= h($u['roles'] ?? '') ?></td>
    <td><?php if ((int)$u['is_admin']): ?><span class="muted">Administrator: every business</span><?php elseif ($edit): ?>
      <form method="post" class="d-flex flex-wrap align-items-center gap-2"><?= csrf_field() ?><input type="hidden" name="act" value="save"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
        <div class="check-keys"><?php foreach (MB::businesses() as $c => $b): ?><label><input type="checkbox" name="biz[]" value="<?= h($c) ?>" <?= in_array($c, $mine, true) ? 'checked' : '' ?>><span><?= h($b['name']) ?></span></label><?php endforeach; ?></div>
        <button class="btn btn-sm btn-outline-primary">Save</button><?php if (!$mine): ?><span class="small text-muted">none ticked: every business</span><?php endif; ?></form>
    <?php else: ?><?= $mine ? implode(' ', array_map(fn($b) => MB::bizLabel($b), $mine)) : '<span class="muted">Every business</span>' ?><?php endif; ?></td><td></td></tr><?php endforeach; ?>
  </tbody></table></div></div>
<?php
layout_end();
