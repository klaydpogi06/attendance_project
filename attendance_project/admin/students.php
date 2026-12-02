<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';

$pdo = db();
$errorMessage = '';
$editId = admin_positive_int($_GET['edit'] ?? null);
$search = trim((string)($_GET['q'] ?? ''));
$filterProgram = admin_positive_int($_GET['program_id'] ?? null);
$filterYearLevel = admin_positive_int($_GET['college_year_level'] ?? null);
if ($filterYearLevel !== null && ($filterYearLevel < 1 || $filterYearLevel > 4)) $filterYearLevel = null;
$programs = $pdo->query("SELECT program_id, program_code, program_name FROM academic_programs WHERE is_active = 1 ORDER BY FIELD(program_code,'IT','CS','BSBA','HM')")->fetchAll();

function student_default_section(PDO $pdo, int $programId, int $yearLevel): int
{
    $q = $pdo->prepare("SELECT sec.section_id FROM sections sec INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id WHERE sec.program_id=:program_id AND gl.sort_order=:year_level ORDER BY CASE WHEN sec.section_name LIKE '%Roster%' THEN 0 ELSE 1 END, sec.section_id LIMIT 1");
    $q->execute(['program_id' => $programId, 'year_level' => $yearLevel]);
    return (int)$q->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form security token expired. Refresh and try again.');
        }
        $action = admin_post_value('action', 20);
        $studentNumber = admin_post_value('student_number', 40);
        $firstName = admin_post_value('first_name', 80);
        $middleName = admin_post_value('middle_name', 80);
        $lastName = admin_post_value('last_name', 80);
        $gender = admin_post_value('gender', 30);
        $programId = admin_positive_int($_POST['program_id'] ?? null);
        $collegeYearLevel = admin_positive_int($_POST['college_year_level'] ?? null);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{2,39}$/D', $studentNumber)) {
            throw new InvalidArgumentException('Enter a valid Student ID (3–40 letters, numbers, or hyphens).');
        }
        if ($firstName === '' || $lastName === '') {
            throw new InvalidArgumentException('First name and last name are required.');
        }
        if (!in_array($gender, ['', 'female', 'male', 'other', 'prefer_not_to_say'], true)) {
            throw new InvalidArgumentException('Select a valid gender.');
        }
        if (!$programId) {
            throw new InvalidArgumentException('Choose one of the four college courses.');
        }
        if (!$collegeYearLevel || $collegeYearLevel > 4) {
            throw new InvalidArgumentException('Choose a college year level from 1st Year to 4th Year.');
        }
        $programCheck = $pdo->prepare('SELECT program_id FROM academic_programs WHERE program_id = :id AND is_active=1 LIMIT 1');
        $programCheck->execute(['id' => $programId]);
        if (!$programCheck->fetchColumn()) {
            throw new InvalidArgumentException('The selected college program does not exist.');
        }
        $sectionId = student_default_section($pdo, $programId, $collegeYearLevel);
        if ($sectionId < 1) {
            throw new RuntimeException('The selected course does not have its default year-level group. Run the college database setup.');
        }

        $pdo->beginTransaction();
        if ($action === 'create') {
            $password = (string)($_POST['password'] ?? '');
            if (strlen($password) < 10 || strlen($password) > 72) {
                throw new InvalidArgumentException('Initial password must be 10–72 characters.');
            }
            $createUser = $pdo->prepare("INSERT INTO users (username, password_hash, role, account_status) VALUES (:username, :hash, 'student', 'active')");
            $createUser->execute(['username' => $studentNumber, 'hash' => password_hash($password, PASSWORD_DEFAULT)]);
            $userId = (int)$pdo->lastInsertId();
            $createStudent = $pdo->prepare("INSERT INTO students (user_id, program_id, college_year_level, student_number, first_name, middle_name, last_name, gender, enrollment_status) VALUES (:user_id, :program_id, :college_year_level, :number, :first, :middle, :last, :gender, 'enrolled')");
            $createStudent->execute([
                'user_id' => $userId, 'program_id' => $programId, 'college_year_level' => $collegeYearLevel, 'number' => $studentNumber,
                'first' => $firstName, 'middle' => $middleName !== '' ? $middleName : null,
                'last' => $lastName, 'gender' => $gender !== '' ? $gender : null,
            ]);
            $studentId = (int)$pdo->lastInsertId();
            $enroll = $pdo->prepare('INSERT INTO student_section_enrollments (student_id, section_id, start_date, active_student_id, created_by_user_id) VALUES (:student_id, :section_id, CURDATE(), :active_student_id, :created_by)');
            $enroll->execute(['student_id' => $studentId, 'section_id' => $sectionId, 'active_student_id' => $studentId, 'created_by' => (int)$admin['user_id']]);
            admin_audit((int)$admin['user_id'], 'STUDENT_CREATED', 'students', $studentId, 'Created student ' . $studentNumber . ' in program ID ' . $programId . '.');
            $pdo->commit();
            admin_redirect('/admin/students.php?program_id=' . $programId, 'success', 'Student account created and enrolled in the selected college program.');
        }

        if ($action === 'update') {
            $studentId = admin_positive_int($_POST['student_id'] ?? null);
            if (!$studentId) throw new InvalidArgumentException('Invalid student record.');
            $enrollmentStatus = admin_post_value('enrollment_status', 30);
            $accountStatus = admin_post_value('account_status', 30);
            if (!in_array($enrollmentStatus, ['enrolled', 'transferred', 'graduated', 'withdrawn', 'inactive'], true)
                || !in_array($accountStatus, ['active', 'inactive', 'locked'], true)) {
                throw new InvalidArgumentException('Choose valid account and enrollment statuses.');
            }
            $pendingCheck = $pdo->prepare("SELECT COUNT(*) FROM registration_requests rr INNER JOIN students st ON st.user_id=rr.user_id WHERE st.student_id=:student_id AND rr.status='pending'");
            $pendingCheck->execute(['student_id' => $studentId]);
            if ((int)$pendingCheck->fetchColumn() > 0) {
                throw new InvalidArgumentException('This student has a pending signup request. Process it under Registration Approvals first.');
            }
            $studentQuery = $pdo->prepare('SELECT student_id, user_id, program_id, college_year_level FROM students WHERE student_id=:id LIMIT 1 FOR UPDATE');
            $studentQuery->execute(['id' => $studentId]);
            $existing = $studentQuery->fetch();
            if (!$existing) throw new InvalidArgumentException('Student not found.');
            $updateStudent = $pdo->prepare('UPDATE students SET program_id=:program_id, college_year_level=:college_year_level, student_number=:number, first_name=:first, middle_name=:middle, last_name=:last, gender=:gender, enrollment_status=:enrollment_status WHERE student_id=:id');
            $updateStudent->execute([
                'program_id' => $programId, 'college_year_level' => $collegeYearLevel, 'number' => $studentNumber, 'first' => $firstName,
                'middle' => $middleName !== '' ? $middleName : null, 'last' => $lastName,
                'gender' => $gender !== '' ? $gender : null, 'enrollment_status' => $enrollmentStatus, 'id' => $studentId,
            ]);
            $updateUser = $pdo->prepare('UPDATE users SET username=:username, account_status=:status WHERE user_id=:user_id');
            $updateUser->execute(['username' => $studentNumber, 'status' => $accountStatus, 'user_id' => (int)$existing['user_id']]);

            $activeEnrollmentQuery = $pdo->prepare('SELECT enrollment_id, section_id FROM student_section_enrollments WHERE active_student_id=:student_id LIMIT 1 FOR UPDATE');
            $activeEnrollmentQuery->execute(['student_id' => $studentId]);
            $activeEnrollment = $activeEnrollmentQuery->fetch();
            if ($enrollmentStatus === 'enrolled') {
                if (!$activeEnrollment) {
                    $enroll = $pdo->prepare('INSERT INTO student_section_enrollments (student_id, section_id, start_date, active_student_id, created_by_user_id) VALUES (:student_id, :section_id, CURDATE(), :active_student_id, :created_by)');
                    $enroll->execute(['student_id' => $studentId, 'section_id' => $sectionId, 'active_student_id' => $studentId, 'created_by' => (int)$admin['user_id']]);
                } elseif ((int)$activeEnrollment['section_id'] !== $sectionId) {
                    $close = $pdo->prepare('UPDATE student_section_enrollments SET end_date=DATE_SUB(CURDATE(), INTERVAL 1 DAY), active_student_id=NULL WHERE enrollment_id=:id');
                    $close->execute(['id' => (int)$activeEnrollment['enrollment_id']]);
                    $enroll = $pdo->prepare('INSERT INTO student_section_enrollments (student_id, section_id, start_date, active_student_id, created_by_user_id) VALUES (:student_id, :section_id, CURDATE(), :active_student_id, :created_by)');
                    $enroll->execute(['student_id' => $studentId, 'section_id' => $sectionId, 'active_student_id' => $studentId, 'created_by' => (int)$admin['user_id']]);
                }
            } elseif ($activeEnrollment) {
                $close = $pdo->prepare('UPDATE student_section_enrollments SET end_date=CURDATE(), active_student_id=NULL WHERE enrollment_id=:id');
                $close->execute(['id' => (int)$activeEnrollment['enrollment_id']]);
            }
            admin_audit((int)$admin['user_id'], 'STUDENT_UPDATED', 'students', $studentId, 'Updated student ' . $studentNumber . ' program/status.');
            $pdo->commit();
            admin_redirect('/admin/students.php?program_id=' . $programId, 'success', 'Student record updated. Course and year-level history was preserved.');
        }
        throw new InvalidArgumentException('Unsupported student action.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errorMessage = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('College student management error: ' . $exception->getMessage());
        $errorMessage = 'Student record could not be saved. Check the error log for details.';
    }
}

$editStudent = null;
if ($editId) {
    $q = $pdo->prepare('SELECT s.*, u.account_status FROM students s INNER JOIN users u ON u.user_id=s.user_id WHERE s.student_id=:id LIMIT 1');
    $q->execute(['id' => $editId]);
    $editStudent = $q->fetch() ?: null;
}
$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(s.student_number LIKE :search OR s.first_name LIKE :search_first OR s.last_name LIKE :search_last OR CONCAT(s.first_name, " ", s.last_name) LIKE :search_full)';
    $like = '%' . $search . '%';
    $params += ['search' => $like, 'search_first' => $like, 'search_last' => $like, 'search_full' => $like];
}
if ($filterProgram) { $where[] = 's.program_id = :program_id'; $params['program_id'] = $filterProgram; }
if ($filterYearLevel) { $where[] = 's.college_year_level = :college_year_level'; $params['college_year_level'] = $filterYearLevel; }
$sql = 'SELECT s.student_id, s.student_number, s.first_name, s.middle_name, s.last_name, s.college_year_level, s.enrollment_status, p.program_id, p.program_code, p.program_name, u.account_status FROM students s INNER JOIN users u ON u.user_id=s.user_id LEFT JOIN academic_programs p ON p.program_id=s.program_id';
if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
$sql .= ' ORDER BY p.program_id, s.last_name, s.first_name LIMIT 500';
$list = $pdo->prepare($sql);
$list->execute($params);
$students = $list->fetchAll();
$pendingStudentCount = (int)$pdo->query("SELECT COUNT(*) FROM registration_requests WHERE role='student' AND status='pending'")->fetchColumn();
$pageTitle = 'College Students';
require __DIR__ . '/../includes/header.php';
$adminActive = 'students';
?>
<div class="dashboard-heading mb-4"><span class="eyebrow">COLLEGE STUDENT RECORDS</span><h1 class="h2 fw-bold mb-1">Students by college course</h1><p class="text-secondary mb-0">Manage student accounts and keep every student under the correct bachelor's degree program.</p></div>
<?= admin_flash_html() ?>
<?php if ($errorMessage !== ''): ?><div class="alert alert-danger"><?= e($errorMessage) ?></div><?php endif; ?>
<?php if ($pendingStudentCount): ?><div class="alert alert-info"><?= (int)$pendingStudentCount ?> student signup request(s) are waiting for review. <a href="<?= e(app_url('/admin/registrations.php?role=student')) ?>">Review student registrations</a>.</div><?php endif; ?>
<div class="card dashboard-tile mb-4"><div class="card-body"><form method="get" class="row g-2 align-items-end"><div class="col-md-5"><label class="form-label" for="program_id">Filter college course</label><select class="form-select" name="program_id" id="program_id"><option value="">All programs</option><?php foreach ($programs as $program): ?><option value="<?= (int)$program['program_id'] ?>" <?= $filterProgram === (int)$program['program_id'] ? 'selected' : '' ?>><?= e($program['program_code'] . ' — ' . $program['program_name']) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><label class="form-label" for="college_year_level">College year level</label><select class="form-select" name="college_year_level" id="college_year_level"><option value="">All years</option><?php foreach ([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'] as $yv=>$yl): ?><option value="<?= $yv ?>" <?= $filterYearLevel === $yv ? 'selected' : '' ?>><?= e($yl) ?></option><?php endforeach; ?></select></div><div class="col-md-4"><label class="form-label" for="q">Search student</label><input class="form-control" name="q" id="q" value="<?= e($search) ?>" placeholder="Student ID or name"></div><div class="col-md-2"><button class="btn btn-primary w-100">Filter</button></div></form></div></div>
<div class="row g-4">
<div class="col-xl-4"><div class="card dashboard-tile"><div class="card-body"><h2 class="h5 fw-bold mb-3"><?= $editStudent ? 'Edit student' : 'Add student' ?></h2>
<form method="post" class="vstack gap-3"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="<?= $editStudent ? 'update' : 'create' ?>"><?php if ($editStudent): ?><input type="hidden" name="student_id" value="<?= (int)$editStudent['student_id'] ?>"><?php endif; ?>
<div><label class="form-label" for="student_number">Student ID</label><input class="form-control" id="student_number" name="student_number" maxlength="40" required value="<?= e($editStudent['student_number'] ?? '') ?>"></div>
<div class="row g-2"><div class="col-6"><label class="form-label" for="first_name">First name</label><input class="form-control" id="first_name" name="first_name" maxlength="80" required value="<?= e($editStudent['first_name'] ?? '') ?>"></div><div class="col-6"><label class="form-label" for="middle_name">Middle name</label><input class="form-control" id="middle_name" name="middle_name" maxlength="80" value="<?= e($editStudent['middle_name'] ?? '') ?>"></div></div>
<div><label class="form-label" for="last_name">Last name</label><input class="form-control" id="last_name" name="last_name" maxlength="80" required value="<?= e($editStudent['last_name'] ?? '') ?>"></div>
<div><label class="form-label" for="program_id_form">College course</label><select class="form-select" id="program_id_form" name="program_id" required><option value="">Choose program</option><?php foreach ($programs as $program): ?><option value="<?= (int)$program['program_id'] ?>" <?= (int)($editStudent['program_id'] ?? 0) === (int)$program['program_id'] ? 'selected' : '' ?>><?= e($program['program_code'] . ' — ' . $program['program_name']) ?></option><?php endforeach; ?></select></div>
<div><label class="form-label" for="college_year_level">College year level</label><select class="form-select" id="college_year_level" name="college_year_level" required><?php foreach ([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'] as $yv=>$yl): ?><option value="<?= $yv ?>" <?= (int)($editStudent['college_year_level'] ?? 1) === $yv ? 'selected' : '' ?>><?= e($yl) ?></option><?php endforeach; ?></select></div>
<div><label class="form-label" for="gender">Gender (optional)</label><select class="form-select" name="gender" id="gender"><option value="">Not specified</option><?php foreach (['female'=>'Female','male'=>'Male','other'=>'Other','prefer_not_to_say'=>'Prefer not to say'] as $v=>$label): ?><option value="<?= e($v) ?>" <?= ($editStudent['gender'] ?? '') === $v ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
<?php if ($editStudent): ?><div><label class="form-label" for="enrollment_status">Enrollment status</label><select class="form-select" name="enrollment_status" id="enrollment_status"><?php foreach (['enrolled','transferred','graduated','withdrawn','inactive'] as $v): ?><option value="<?= e($v) ?>" <?= $editStudent['enrollment_status'] === $v ? 'selected' : '' ?>><?= e(ucfirst($v)) ?></option><?php endforeach; ?></select></div><div><label class="form-label" for="account_status">Login account</label><select class="form-select" name="account_status" id="account_status"><?php foreach (['active','inactive','locked'] as $v): ?><option value="<?= e($v) ?>" <?= $editStudent['account_status'] === $v ? 'selected' : '' ?>><?= e(ucfirst($v)) ?></option><?php endforeach; ?></select></div><?php else: ?><div><label class="form-label" for="password">Initial password</label><input class="form-control" type="password" name="password" id="password" minlength="10" maxlength="72" required></div><?php endif; ?>
<button class="btn btn-primary w-100" type="submit"><?= $editStudent ? 'Save student changes' : 'Create student account' ?></button><?php if ($editStudent): ?><a class="btn btn-outline-secondary w-100" href="<?= e(app_url('/admin/students.php')) ?>">Cancel</a><?php endif; ?></form></div></div></div>
<div class="col-xl-8"><div class="card dashboard-tile"><div class="card-body"><div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 fw-bold mb-0">Student directory</h2><span class="badge text-bg-light"><?= count($students) ?> shown</span></div><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Student</th><th>College course / year</th><th>Enrollment</th><th>Account</th><th></th></tr></thead><tbody>
<?php foreach ($students as $student): ?><tr><td><strong><?= e(trim($student['first_name'] . ' ' . ($student['middle_name'] ?? '') . ' ' . $student['last_name'])) ?></strong><div class="small text-secondary"><?= e($student['student_number']) ?></div></td><td><span class="badge text-bg-success"><?= e($student['program_code'] ?? 'Unassigned') ?></span><div class="small text-secondary"><?= e($student['program_name'] ?? 'Select a course') ?></div><div class="small text-secondary"><?= e([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'][(int)$student['college_year_level']] ?? 'Year not set') ?></div></td><td><?= e(ucfirst($student['enrollment_status'])) ?></td><td><?= e(ucfirst($student['account_status'])) ?></td><td><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/admin/students.php?edit=' . (int)$student['student_id'])) ?>">Edit</a></td></tr><?php endforeach; ?>
<?php if (!$students): ?><tr><td colspan="5" class="text-center text-secondary py-4">No students match this filter.</td></tr><?php endif; ?></tbody></table></div></div></div></div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
