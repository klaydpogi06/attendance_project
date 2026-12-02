<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';
admin_guard_post('/admin/teachers.php');
$pdo = db();
$errorMessage = '';
$editId = admin_positive_int($_GET['edit'] ?? null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = admin_post_value('action', 20);
        if ($action === 'create') {
            $employeeNumber = admin_post_value('employee_number', 40);
            $firstName = admin_post_value('first_name', 80);
            $lastName = admin_post_value('last_name', 80);
            $contact = admin_post_value('contact_information', 150);
            $password = (string)($_POST['password'] ?? '');
            if ($employeeNumber === '' || $firstName === '' || $lastName === '') {
                throw new InvalidArgumentException('Employee number, first name, and last name are required.');
            }
            if (!admin_password_is_valid($password)) {
                throw new InvalidArgumentException('The initial password must contain 10 to 72 characters.');
            }
            $pdo->beginTransaction();
            $insertUser = $pdo->prepare("INSERT INTO users (username, password_hash, role, account_status) VALUES (:username, :password_hash, 'teacher', 'active')");
            $insertUser->execute(['username' => $employeeNumber, 'password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
            $newUserId = (int)$pdo->lastInsertId();
            $insertTeacher = $pdo->prepare(
                'INSERT INTO teachers (user_id, employee_number, first_name, last_name, contact_information)
                 VALUES (:user_id, :employee_number, :first_name, :last_name, :contact_information)'
            );
            $insertTeacher->execute([
                'user_id' => $newUserId,
                'employee_number' => $employeeNumber,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'contact_information' => $contact !== '' ? $contact : null,
            ]);
            $teacherId = (int)$pdo->lastInsertId();
            $pdo->commit();
            admin_audit((int)$user['user_id'], 'TEACHER_CREATED', 'teachers', $teacherId, 'Created instructor account ' . $employeeNumber . '.');
            admin_redirect('/admin/teachers.php', 'success', 'Instructor account created. Provide the employee number and initial password securely.');
        }

        if ($action === 'update') {
            $teacherId = admin_positive_int($_POST['teacher_id'] ?? null);
            $employeeNumber = admin_post_value('employee_number', 40);
            $firstName = admin_post_value('first_name', 80);
            $lastName = admin_post_value('last_name', 80);
            $contact = admin_post_value('contact_information', 150);
            $accountStatus = admin_post_value('account_status', 20);
            if (!$teacherId || $employeeNumber === '' || $firstName === '' || $lastName === '') {
                throw new InvalidArgumentException('Employee number, first name, and last name are required.');
            }
            if (!in_array($accountStatus, ['active', 'inactive', 'locked'], true)) {
                throw new InvalidArgumentException('Select a valid account status.');
            }
            $pdo->beginTransaction();
            $find = $pdo->prepare('SELECT teacher_id, user_id FROM teachers WHERE teacher_id=:teacher_id FOR UPDATE');
            $find->execute(['teacher_id' => $teacherId]);
            $existing = $find->fetch();
            if (!$existing) {
                throw new InvalidArgumentException('Instructor record not found.');
            }
            $pendingRequest = $pdo->prepare(
                "SELECT request_id FROM registration_requests
                 WHERE user_id = :user_id AND status = 'pending' LIMIT 1 FOR UPDATE"
            );
            $pendingRequest->execute(['user_id' => $existing['user_id']]);
            if ($pendingRequest->fetchColumn() && $accountStatus === 'active') {
                throw new InvalidArgumentException('This instructor has a pending signup request. Use Registration approvals to approve or reject the request.');
            }
            $update = $pdo->prepare(
                'UPDATE teachers SET employee_number=:employee_number, first_name=:first_name,
                    last_name=:last_name, contact_information=:contact_information WHERE teacher_id=:teacher_id'
            );
            $update->execute([
                'employee_number' => $employeeNumber,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'contact_information' => $contact !== '' ? $contact : null,
                'teacher_id' => $teacherId,
            ]);
            $updateUser = $pdo->prepare('UPDATE users SET username=:username, account_status=:account_status WHERE user_id=:user_id');
            $updateUser->execute(['username' => $employeeNumber, 'account_status' => $accountStatus, 'user_id' => $existing['user_id']]);
            $pdo->commit();
            admin_audit((int)$user['user_id'], 'TEACHER_UPDATED', 'teachers', $teacherId, 'Updated instructor account ' . $employeeNumber . '.');
            admin_redirect('/admin/teachers.php', 'success', 'Instructor information updated successfully.');
        }
        throw new InvalidArgumentException('Unsupported instructor action.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Instructor management error: ' . $exception->getMessage());
        $errorMessage = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'The instructor could not be saved. Check for a duplicate employee number and verify your database tables.';
    }
}

$editTeacher = null;
if ($editId) {
    $q = $pdo->prepare('SELECT t.*, u.account_status FROM teachers t INNER JOIN users u ON u.user_id=t.user_id WHERE t.teacher_id=:id');
    $q->execute(['id' => $editId]);
    $editTeacher = $q->fetch() ?: null;
}
$teachers = $pdo->query(
    'SELECT t.teacher_id, t.employee_number, t.first_name, t.last_name, t.contact_information,
            u.account_status, COUNT(DISTINCT ta.assignment_id) AS assignment_count
     FROM teachers t INNER JOIN users u ON u.user_id=t.user_id
     LEFT JOIN teacher_assignments ta ON ta.teacher_id=t.teacher_id
     GROUP BY t.teacher_id, t.employee_number, t.first_name, t.last_name, t.contact_information, u.account_status
     ORDER BY t.last_name, t.first_name'
)->fetchAll();
$pendingTeacherCount = (int)$pdo->query("SELECT COUNT(*) FROM registration_requests WHERE role = 'teacher' AND status = 'pending'")->fetchColumn();
$pageTitle = 'Instructor Management';
require __DIR__ . '/../includes/header.php';
$adminActive = 'teachers';
require __DIR__ . '/../includes/admin_nav.php';
?>
<div class="mb-4"><span class="eyebrow">SCHOOL MANAGEMENT</span><h1 class="h2 fw-bold mb-1">Instructor management</h1><p class="text-secondary mb-0">Create instructor login accounts and maintain staff information.</p></div>
<?= admin_flash_html() ?>
<?php if ($pendingTeacherCount > 0): ?><div class="alert alert-info"><strong><?= $pendingTeacherCount ?> instructor registration request(s) pending.</strong> Review and approve or reject these requests under <a href="<?= e(app_url('/admin/registrations.php')) ?>">Registration approvals</a>.</div><?php endif; ?>
<?php if ($errorMessage !== ''): ?><div class="alert alert-danger"><?= e($errorMessage) ?></div><?php endif; ?>
<div class="row g-4">
    <div class="col-xl-4"><div class="card dashboard-tile"><div class="card-body">
        <h2 class="h5 fw-bold mb-3"><?= $editTeacher ? 'Edit instructor' : 'Register instructor' ?></h2>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="<?= $editTeacher ? 'update' : 'create' ?>">
            <?php if ($editTeacher): ?><input type="hidden" name="teacher_id" value="<?= (int)$editTeacher['teacher_id'] ?>"><?php endif; ?>
            <div class="mb-3"><label class="form-label" for="employee_number">Employee / Instructor ID</label><input class="form-control" id="employee_number" name="employee_number" maxlength="40" required value="<?= e($editTeacher['employee_number'] ?? '') ?>"></div>
            <div class="mb-3"><label class="form-label" for="first_name">First name</label><input class="form-control" id="first_name" name="first_name" maxlength="80" required value="<?= e($editTeacher['first_name'] ?? '') ?>"></div>
            <div class="mb-3"><label class="form-label" for="last_name">Last name</label><input class="form-control" id="last_name" name="last_name" maxlength="80" required value="<?= e($editTeacher['last_name'] ?? '') ?>"></div>
            <div class="mb-3"><label class="form-label" for="contact_information">Contact information</label><input class="form-control" id="contact_information" name="contact_information" maxlength="150" value="<?= e($editTeacher['contact_information'] ?? '') ?>"></div>
            <?php if (!$editTeacher): ?>
                <div class="mb-3"><label class="form-label" for="password">Initial password</label><input class="form-control" type="password" id="password" name="password" minlength="10" maxlength="72" autocomplete="new-password" required><div class="form-text">At least 10 characters.</div></div>
            <?php else: ?>
                <div class="mb-3"><label class="form-label" for="account_status">Account status</label><select class="form-select" id="account_status" name="account_status"><?php foreach (['active','inactive','locked'] as $status): ?><option value="<?= e($status) ?>" <?= $editTeacher['account_status'] === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
            <?php endif; ?>
            <button class="btn btn-primary w-100" type="submit"><?= $editTeacher ? 'Save changes' : 'Create instructor account' ?></button>
            <?php if ($editTeacher): ?><a class="btn btn-outline-secondary w-100 mt-2" href="<?= e(app_url('/admin/teachers.php')) ?>">Cancel editing</a><?php endif; ?>
        </form>
    </div></div></div>
    <div class="col-xl-8"><div class="card dashboard-tile"><div class="card-body">
        <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Instructor</th><th>Contact</th><th>Assignments</th><th>Account</th><th></th></tr></thead><tbody>
        <?php foreach ($teachers as $teacher): ?><tr>
            <td><div class="fw-semibold"><?= e($teacher['first_name'] . ' ' . $teacher['last_name']) ?></div><div class="small text-secondary"><?= e($teacher['employee_number'] ?? 'No employee ID') ?></div></td>
            <td><?= e($teacher['contact_information'] ?? '—') ?></td><td><?= (int)$teacher['assignment_count'] ?></td>
            <td><span class="badge <?= $teacher['account_status'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= e(ucfirst($teacher['account_status'])) ?></span></td>
            <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/admin/teachers.php?edit=' . (int)$teacher['teacher_id'])) ?>">Edit</a></td>
        </tr><?php endforeach; ?>
        <?php if (!$teachers): ?><tr><td colspan="5" class="text-center text-secondary py-4">No instructor records found.</td></tr><?php endif; ?>
        </tbody></table></div>
        <p class="small text-secondary mb-0">Instructor accounts are deactivated rather than deleted so assignment and attendance history remains intact.</p>
    </div></div></div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
