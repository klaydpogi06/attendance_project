<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/correction_helpers.php';

$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$action = trim((string)($_GET['action'] ?? ''));
$username = trim((string)($_GET['username'] ?? ''));
$error = '';
if ($from !== '' && !correction_valid_date($from)) $error = 'Enter a valid start date.';
if ($to !== '' && !correction_valid_date($to)) $error = 'Enter a valid end date.';
if ($from !== '' && $to !== '' && $from > $to) $error = 'The start date must not be later than the end date.';
$conditions = ['1 = 1'];
$params = [];
if ($from !== '') { $conditions[] = 'al.created_at >= :date_from'; $params['date_from'] = $from . ' 00:00:00'; }
if ($to !== '') { $conditions[] = 'al.created_at < :date_to_exclusive'; $params['date_to_exclusive'] = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'); }
if ($action !== '') { $conditions[] = 'al.action LIKE :action'; $params['action'] = '%' . substr($action, 0, 100) . '%'; }
if ($username !== '') { $conditions[] = 'u.username LIKE :username'; $params['username'] = '%' . substr($username, 0, 100) . '%'; }
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $page === false ? 1 : (int)$page;
$perPage = 50;
$count = 0;
$rows = [];
if ($error === '') {
    $where = implode(' AND ', $conditions);
    $countQuery = db()->prepare('SELECT COUNT(*) FROM audit_logs al LEFT JOIN users u ON u.user_id = al.user_id WHERE ' . $where);
    $countQuery->execute($params);
    $count = (int)$countQuery->fetchColumn();
    $maxPage = max(1, (int)ceil($count / $perPage));
    $page = min($page, $maxPage);
    $offset = ($page - 1) * $perPage;
    $query = db()->prepare(
        'SELECT al.log_id, al.user_id, al.action, al.entity_type, al.entity_id,
                al.description, al.ip_address, al.user_agent, al.created_at,
                COALESCE(u.username, \'Deleted / unavailable account\') AS username,
                u.role
         FROM audit_logs al LEFT JOIN users u ON u.user_id = al.user_id
         WHERE ' . $where . '
         ORDER BY al.created_at DESC, al.log_id DESC
         LIMIT ' . $perPage . ' OFFSET ' . $offset
    );
    $query->execute($params);
    $rows = $query->fetchAll();
    $maxPage = max(1, (int)ceil($count / $perPage));
} else {
    $maxPage = 1;
}
$pageTitle = 'Audit Logs';
require __DIR__ . '/../includes/header.php';
$adminActive = 'audit';
require __DIR__ . '/../includes/admin_nav.php';
?>
<div class="mb-4"><span class="eyebrow">SECURITY & ACCOUNTABILITY</span><h1 class="h2 fw-bold mb-1">Audit log</h1><p class="text-secondary mb-0">Review recorded account and system actions. Entries are read-only in this interface.</p></div>
<?php if ($error !== ''): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<div class="card dashboard-tile mb-4"><div class="card-body"><form method="get" class="row g-3 align-items-end">
    <div class="col-sm-6 col-lg-2"><label class="form-label" for="from">From</label><input class="form-control" type="date" name="from" id="from" value="<?= e($from) ?>"></div>
    <div class="col-sm-6 col-lg-2"><label class="form-label" for="to">To</label><input class="form-control" type="date" name="to" id="to" value="<?= e($to) ?>"></div>
    <div class="col-sm-6 col-lg-3"><label class="form-label" for="action">Action</label><input class="form-control" type="text" name="action" id="action" maxlength="100" value="<?= e($action) ?>" placeholder="e.g. ATTENDANCE_CORRECTED"></div>
    <div class="col-sm-6 col-lg-3"><label class="form-label" for="username">Username</label><input class="form-control" type="text" name="username" id="username" maxlength="100" value="<?= e($username) ?>"></div>
    <div class="col-lg-2 d-grid"><button class="btn btn-primary">Filter logs</button></div>
</form></div></div>
<div class="card dashboard-tile"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h2 class="h5 fw-bold mb-0">Recorded events</h2><span class="small text-secondary"><?= number_format($count) ?> matching entries · page <?= $page ?> of <?= $maxPage ?></span></div>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Time</th><th>User</th><th>Action</th><th>Description</th><th>IP address</th><th>Entity</th></tr></thead><tbody>
    <?php if (!$rows): ?><tr><td colspan="6" class="text-center text-secondary py-4">No audit entries found.</td></tr><?php endif; ?>
    <?php foreach ($rows as $row): ?><tr>
        <td class="text-nowrap"><?= e(date('M j, Y g:i:s A', strtotime($row['created_at']))) ?></td>
        <td><?= e($row['username']) ?><div class="small text-secondary"><?= e(!$row['role'] ? 'System / unavailable' : ($row['role'] === 'teacher' ? 'Instructor' : ucfirst($row['role']))) ?></div></td>
        <td><code><?= e($row['action']) ?></code></td>
        <td class="audit-description"><?= e($row['description']) ?><div class="small text-secondary mt-1" title="<?= e($row['user_agent'] ?? '') ?>"><?= e(substr((string)($row['user_agent'] ?? ''), 0, 90)) ?></div></td>
        <td><?= e($row['ip_address'] ?? '—') ?></td>
        <td><?= e($row['entity_type'] ?? '—') ?><?= $row['entity_id'] ? ' #' . (int)$row['entity_id'] : '' ?></td>
    </tr><?php endforeach; ?>
    </tbody></table></div>
    <?php if ($maxPage > 1): ?><nav aria-label="Audit log pages"><ul class="pagination mb-0">
        <?php for ($p = 1; $p <= $maxPage; $p++): $queryArgs = $_GET; $queryArgs['page'] = $p; ?><li class="page-item <?= $p === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= e(http_build_query($queryArgs)) ?>"><?= $p ?></a></li><?php endfor; ?>
    </ul></nav><?php endif; ?>
</div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
