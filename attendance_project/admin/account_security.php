<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/admin_helpers.php';
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        $error = 'Your form security token expired. Refresh the page and try again.';
    } else {
        $targetUserId = admin_positive_int($_POST['user_id'] ?? null);
        if (!$targetUserId) {
            $error = 'Select a valid account.';
        } else {
            try {
                $pdo = db();
                $pdo->beginTransaction();
                $lock = $pdo->prepare('SELECT user_id, username, role, account_status, locked_until FROM users WHERE user_id = :user_id FOR UPDATE');
                $lock->execute(['user_id' => $targetUserId]);
                $target = $lock->fetch();
                if (!$target || !in_array($target['role'], ['student', 'teacher'], true)) {
                    $pdo->rollBack();
                    $error = 'Only student and instructor accounts can be cleared from this screen.';
                } elseif ($target['account_status'] !== 'active' || $target['locked_until'] === null) {
                    $pdo->rollBack();
                    $error = 'This account is not under a temporary login lock. Use Student or Instructor Management for account-status changes.';
                } else {
                    $update = $pdo->prepare('UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE user_id = :user_id');
                    $update->execute(['user_id' => $targetUserId]);
                    $audit = $pdo->prepare(
                        'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
                         VALUES (:user_id, \'ACCOUNT_TEMPORARY_LOCK_CLEARED\', \'users\', :entity_id, :description, :ip, :agent)'
                    );
                    $audit->execute([
                        'user_id' => (int)$user['user_id'], 'entity_id' => $targetUserId,
                        'description' => 'Administrator cleared the temporary login lock for account ' . $target['username'] . '.',
                        'ip' => client_ip_address(), 'agent' => user_agent_string(),
                    ]);
                    $pdo->commit();
                    set_flash('success', 'The temporary login lock was cleared for ' . $target['username'] . '.');
                    redirect(app_url('/admin/account_security.php'));
                }
            } catch (Throwable $exception) {
                if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
                error_log('Account security action failed: ' . $exception->getMessage());
                $error = 'The account action could not be completed. Please try again.';
            }
        }
    }
}
$accounts = db()->query(
    "SELECT user_id, username, role, account_status, failed_login_attempts, locked_until, last_login_at
     FROM users WHERE role IN ('student','teacher')
     ORDER BY CASE WHEN locked_until IS NOT NULL THEN 0 ELSE 1 END, role, username"
)->fetchAll();
$pageTitle = 'Account Security';
require __DIR__ . '/../includes/header.php';
$adminActive = 'security';
require __DIR__ . '/../includes/admin_nav.php';
?>
<div class="mb-4"><span class="eyebrow">SECURITY MANAGEMENT</span><h1 class="h2 fw-bold mb-1">Account security</h1><p class="text-secondary mb-0">Review failed login counters and temporary login locks for student and instructor accounts. Permanent account status remains managed in Student and Instructor Management.</p></div>
<?php if ($flash = get_flash()): ?><div class="alert alert-<?= e($flash['type'] ?? 'info') ?>"><?= e($flash['message'] ?? '') ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<div class="card dashboard-tile"><div class="card-body"><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Account</th><th>Role</th><th>Status</th><th>Failed attempts</th><th>Temporary lock until</th><th>Last login</th><th>Action</th></tr></thead><tbody>
<?php foreach ($accounts as $account): $temporarilyLocked = $account['locked_until'] !== null && strtotime($account['locked_until']) > time(); ?>
<tr>
    <td><?= e($account['username']) ?><div class="small text-secondary">User #<?= (int)$account['user_id'] ?></div></td>
    <td><?= e($account['role'] === 'teacher' ? 'Instructor' : ucfirst($account['role'])) ?></td>
    <td><span class="badge text-bg-<?= $account['account_status'] === 'active' ? 'success' : 'secondary' ?>"><?= e(ucfirst($account['account_status'])) ?></span></td>
    <td><?= (int)$account['failed_login_attempts'] ?></td>
    <td><?= $account['locked_until'] ? e($account['locked_until']) : '—' ?><?php if ($temporarilyLocked): ?><div class="small text-danger">Temporarily locked</div><?php endif; ?></td>
    <td><?= $account['last_login_at'] ? e($account['last_login_at']) : 'Never' ?></td>
    <td><?php if ($account['account_status'] === 'active' && $account['locked_until'] !== null): ?><form method="post"
        data-confirm-title="Clear temporary login lock?"
        data-confirm-message="Clear the temporary login lock for this account?"
        data-confirm-confirm-text="Clear lock"
        data-confirm-tone="warning"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="user_id" value="<?= (int)$account['user_id'] ?>"><button class="btn btn-sm btn-outline-primary" type="submit">Clear lock</button></form><?php else: ?><span class="small text-secondary">No temporary lock</span><?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div></div></div>
<div class="alert alert-info mt-4">This page does not change account roles, passwords, or permanent active/inactive/locked status. Those controls remain in the existing student and instructor management pages. Administrator accounts are intentionally excluded to reduce the risk of administrator lockout.</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
