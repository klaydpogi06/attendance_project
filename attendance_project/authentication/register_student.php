<?php
/** Public student self-registration. New accounts remain inactive until approved. */
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

if (!empty($_SESSION['user_id'])) {
    $current = require_login();
    redirect(dashboard_url($current['role']));
}

$errorMessage = '';
$programs = db()->query("SELECT program_id, program_code, program_name FROM academic_programs WHERE is_active = 1 ORDER BY FIELD(program_code,'IT','CS','BSBA','HM')")->fetchAll();
$values = [
    'student_number' => '', 'first_name' => '', 'middle_name' => '',
    'last_name' => '', 'gender' => '', 'program_id' => '', 'college_year_level' => '1',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($values as $key => $_) {
        $values[$key] = is_string($_POST[$key] ?? null) ? trim((string)$_POST[$key]) : '';
    }
    $password = is_string($_POST['password'] ?? null) ? (string)$_POST['password'] : '';
    $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? (string)$_POST['confirm_password'] : '';

    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form expired. Refresh the page and submit again.');
        }
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{2,39}$/D', $values['student_number'])) {
            throw new InvalidArgumentException('Student ID must be 3–40 characters and contain only letters, numbers, or hyphens.');
        }
        foreach (['first_name' => 'First name', 'last_name' => 'Last name'] as $field => $label) {
            if ($values[$field] === '' || registration_text_length($values[$field]) > 80) {
                throw new InvalidArgumentException($label . ' is required and must not exceed 80 characters.');
            }
        }
        if (registration_text_length($values['middle_name']) > 80) {
            throw new InvalidArgumentException('Middle name must not exceed 80 characters.');
        }
        if (!in_array($values['gender'], ['', 'female', 'male', 'other', 'prefer_not_to_say'], true)) {
            throw new InvalidArgumentException('Select a valid gender option.');
        }
        $programId = filter_var($values['program_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($programId === false || $programId === null) {
            throw new InvalidArgumentException('Choose your college program.');
        }
        $programCheck = db()->prepare('SELECT program_id FROM academic_programs WHERE program_id = :program_id AND is_active = 1 LIMIT 1');
        $programCheck->execute(['program_id' => (int)$programId]);
        if (!$programCheck->fetchColumn()) {
            throw new InvalidArgumentException('The selected college program is unavailable. Choose another program.');
        }
        $yearLevel = filter_var($values['college_year_level'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4]]);
        if ($yearLevel === false || $yearLevel === null) {
            throw new InvalidArgumentException('Choose a valid college year level (1st Year to 4th Year).');
        }
        if (strlen($password) < 10 || strlen($password) > 72) {
            throw new InvalidArgumentException('Password must contain at least 10 characters and no more than 72 bytes.');
        }
        if (!hash_equals($password, $confirmPassword)) {
            throw new InvalidArgumentException('Password and confirmation do not match.');
        }

        $pdo = db();
        $pdo->beginTransaction();

        $createUser = $pdo->prepare(
            "INSERT INTO users (username, password_hash, role, account_status)
             VALUES (:username, :password_hash, 'student', 'inactive')"
        );
        $createUser->execute([
            'username' => $values['student_number'],
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $userId = (int)$pdo->lastInsertId();

        $createStudent = $pdo->prepare(
            "INSERT INTO students
                (user_id, program_id, college_year_level, student_number, first_name, middle_name, last_name, gender, enrollment_status)
             VALUES
                (:user_id, :program_id, :college_year_level, :student_number, :first_name, :middle_name, :last_name, :gender, 'inactive')"
        );
        $createStudent->execute([
            'user_id' => $userId,
            'program_id' => (int)$programId,
            'college_year_level' => (int)$yearLevel,
            'student_number' => $values['student_number'],
            'first_name' => $values['first_name'],
            'middle_name' => $values['middle_name'] !== '' ? $values['middle_name'] : null,
            'last_name' => $values['last_name'],
            'gender' => $values['gender'] !== '' ? $values['gender'] : null,
        ]);
        $studentId = (int)$pdo->lastInsertId();

        $createRequest = $pdo->prepare(
            "INSERT INTO registration_requests (user_id, role, status)
             VALUES (:user_id, 'student', 'pending')"
        );
        $createRequest->execute(['user_id' => $userId]);

        $pdo->commit();
        try {
            $audit = db()->prepare(
                'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
                 VALUES (NULL, :action, :entity_type, :entity_id, :description, :ip, :agent)'
            );
            $audit->execute([
                'action' => 'STUDENT_SELF_REGISTERED',
                'entity_type' => 'students',
                'entity_id' => $studentId,
                'description' => 'A student registration was submitted and is awaiting administrator approval.',
                'ip' => client_ip_address(),
                'agent' => user_agent_string(),
            ]);
        } catch (Throwable $auditException) {
            error_log('Student signup audit error: ' . $auditException->getMessage());
        }

        set_flash('success', 'Student registration received. Your selected college course and year level are saved. Your account will remain pending until the administrator verifies and approves it.');
        redirect(app_url('/authentication/login.php?registered=student'));
    } catch (InvalidArgumentException $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMessage = $exception->getMessage();
    } catch (PDOException $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception->getCode() === '23000') {
            $errorMessage = 'That Student ID is already registered. Check the ID or contact the school administrator.';
        } else {
            error_log('Student self-registration error: ' . $exception->getMessage());
            $errorMessage = 'Registration could not be completed. Please try again or contact the school administrator.';
        }
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Student self-registration error: ' . $exception->getMessage());
        $errorMessage = 'Registration could not be completed. Please try again or contact the school administrator.';
    }
}

$pageTitle = 'Student sign up';
require __DIR__ . '/../includes/header.php';
?>
<div class="row justify-content-center py-3">
    <div class="col-12 col-lg-10 col-xl-8">
        <div class="card login-card student-signup-card">
            <div class="card-body p-4 p-md-5">
                <div class="text-center mb-4">
                    <div class="login-icon"><i class="bi bi-person-plus-fill"></i></div>
                    <h1 class="h3 fw-bold mt-3 mb-1">Student sign up</h1>
                    <p class="text-secondary mb-0">Create your student portal account</p>
                </div>
                <div class="alert alert-info">Choose your college course and year level carefully. Your account will remain pending until the administrator verifies and approves your registration.</div>
                <?php if ($errorMessage !== ''): ?><div class="alert alert-danger" role="alert"><?= e($errorMessage) ?></div><?php endif; ?>
                <?php if (!$programs): ?><div class="alert alert-warning" role="alert">No college courses are available for registration yet. Please contact the school administrator.</div><?php endif; ?>
                <form method="post" action="<?= e(app_url('/authentication/register_student.php')) ?>" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="student_number">Student ID</label><input class="form-control" id="student_number" name="student_number" maxlength="40" value="<?= e($values['student_number']) ?>" required></div>
                        <div class="col-12"><label class="form-label" for="program_id">College course</label><select class="form-select" id="program_id" name="program_id" required><option value="">Choose your program</option><?php foreach ($programs as $program): ?><option value="<?= (int)$program['program_id'] ?>" <?= $values['program_id'] === (string)$program['program_id'] ? 'selected' : '' ?>><?= e(preg_replace('/^Bachelor of Science in\s+/i', '', (string)$program['program_name'])) ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-6"><label class="form-label" for="college_year_level">College year level</label><select class="form-select" id="college_year_level" name="college_year_level" required><option value="">Choose year level</option><?php foreach ([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'] as $yearValue=>$yearLabel): ?><option value="<?= $yearValue ?>" <?= $values['college_year_level'] === (string)$yearValue ? 'selected' : '' ?>><?= e($yearLabel) ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-6"><label class="form-label" for="first_name">First name</label><input class="form-control" id="first_name" name="first_name" maxlength="80" value="<?= e($values['first_name']) ?>" required></div>
                        <div class="col-md-6"><label class="form-label" for="middle_name">Middle name (optional)</label><input class="form-control" id="middle_name" name="middle_name" maxlength="80" value="<?= e($values['middle_name']) ?>"></div>
                        <div class="col-md-6"><label class="form-label" for="last_name">Last name</label><input class="form-control" id="last_name" name="last_name" maxlength="80" value="<?= e($values['last_name']) ?>" required></div>
                        <div class="col-md-6"><label class="form-label" for="gender">Gender (optional)</label><select class="form-select" id="gender" name="gender"><option value="">Prefer not to specify</option><?php foreach (['female'=>'Female','male'=>'Male','other'=>'Other','prefer_not_to_say'=>'Prefer not to say'] as $value=>$label): ?><option value="<?= e($value) ?>" <?= $values['gender'] === $value ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
                        <div class="col-12">
                            <div class="row g-3 password-confirm-row">
                                <div class="col-md-6"><label class="form-label" for="password">Password</label><input class="form-control" type="password" id="password" name="password" minlength="10" maxlength="72" autocomplete="new-password" required></div>
                                <div class="col-md-6"><label class="form-label" for="confirm_password">Confirm password</label><input class="form-control" type="password" id="confirm_password" name="confirm_password" minlength="10" maxlength="72" autocomplete="new-password" required></div>
                            </div>
                        </div>
                    </div>
                    <button class="btn btn-primary btn-lg w-100 mt-4" type="submit">Submit student registration</button>
                </form>
                <p class="small text-center text-secondary mt-4 mb-0">Already have an account? <a href="<?= e(app_url('/authentication/login.php')) ?>">Sign in</a></p>
                <p class="small text-center text-secondary mt-2 mb-0">Registering as an instructor? <a href="<?= e(app_url('/authentication/register_teacher.php')) ?>">Instructor sign up</a></p>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
