<?php
/** Public teacher self-registration. New accounts remain inactive until verified. */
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
$errorField = '';
$values = ['employee_number' => '', 'first_name' => '', 'last_name' => '', 'contact_information' => ''];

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
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{2,39}$/D', $values['employee_number'])) {
            throw new InvalidArgumentException('Instructor ID must be 3–40 characters and contain only letters, numbers, or hyphens.');
        }
        foreach (['first_name' => 'First name', 'last_name' => 'Last name'] as $field => $label) {
            if ($values[$field] === '' || registration_text_length($values[$field]) > 80) {
                throw new InvalidArgumentException($label . ' is required and must not exceed 80 characters.');
            }
        }
        if (registration_text_length($values['contact_information']) > 150) {
            throw new InvalidArgumentException('Contact information must not exceed 150 characters.');
        }
        if (strlen($password) < 10 || strlen($password) > 72) {
            throw new InvalidArgumentException('Password must contain at least 10 characters and no more than 72 bytes.');
        }
        if (!hash_equals($password, $confirmPassword)) {
            $errorField = 'confirm_password';
            throw new InvalidArgumentException('Password and confirmation do not match.');
        }

        $pdo = db();
        $pdo->beginTransaction();
        $createUser = $pdo->prepare(
            "INSERT INTO users (username, password_hash, role, account_status)
             VALUES (:username, :password_hash, 'teacher', 'inactive')"
        );
        $createUser->execute([
            'username' => $values['employee_number'],
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
        $userId = (int)$pdo->lastInsertId();

        $createTeacher = $pdo->prepare(
            'INSERT INTO teachers (user_id, employee_number, first_name, last_name, contact_information)
             VALUES (:user_id, :employee_number, :first_name, :last_name, :contact_information)'
        );
        $createTeacher->execute([
            'user_id' => $userId,
            'employee_number' => $values['employee_number'],
            'first_name' => $values['first_name'],
            'last_name' => $values['last_name'],
            'contact_information' => $values['contact_information'] !== '' ? $values['contact_information'] : null,
        ]);
        $teacherId = (int)$pdo->lastInsertId();

        $createRequest = $pdo->prepare(
            "INSERT INTO registration_requests (user_id, role, status)
             VALUES (:user_id, 'teacher', 'pending')"
        );
        $createRequest->execute(['user_id' => $userId]);

        $pdo->commit();

        try {
            $audit = db()->prepare(
                'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
                 VALUES (NULL, :action, :entity_type, :entity_id, :description, :ip, :agent)'
            );
            $audit->execute([
                'action' => 'TEACHER_SELF_REGISTERED',
                'entity_type' => 'teachers',
                'entity_id' => $teacherId,
                'description' => 'An instructor registration was submitted and is awaiting administrator approval.',
                'ip' => client_ip_address(),
                'agent' => user_agent_string(),
            ]);
        } catch (Throwable $auditException) {
            error_log('Instructor signup audit error: ' . $auditException->getMessage());
        }

        set_flash('success', 'Instructor registration received. Your account is pending administrator approval and verification by the school.');
        redirect(app_url('/authentication/login.php?registered=teacher'));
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
            $errorMessage = 'That Instructor ID is already registered. Check the ID or contact the school administrator.';
        } else {
            error_log('Instructor self-registration error: ' . $exception->getMessage());
            $errorMessage = 'Registration could not be completed. Please try again or contact the school administrator.';
        }
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Instructor self-registration error: ' . $exception->getMessage());
        $errorMessage = 'Registration could not be completed. Please try again or contact the school administrator.';
    }
}

$pageTitle = 'Instructor sign up';
require __DIR__ . '/../includes/header.php';
?>
<div class="row justify-content-center py-3">
    <div class="col-12 col-lg-10 col-xl-8">
        <div class="card login-card teacher-signup-card">
            <div class="card-body p-4 p-md-5">
                <div class="text-center mb-4">
                    <div class="login-icon"><i class="bi bi-person-workspace"></i></div>
                    <h1 class="h3 fw-bold mt-3 mb-1">Instructor sign up</h1>
                    <p class="text-secondary mb-0">Request an instructor portal account</p>
                </div>
                <?php if ($errorMessage === ''): ?><div class="signup-registration-note"><i class="bi bi-info-circle-fill" aria-hidden="true"></i><span>Your account will be activated after the school verifies and approves your registration.</span></div><?php endif; ?>
                <?php if ($errorMessage !== '' && $errorField !== 'confirm_password'): ?><div class="signup-error-summary" role="alert"><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i><span><?= e($errorMessage) ?></span></div><?php endif; ?>
                <form id="instructor-registration-form" method="post" action="<?= e(app_url('/authentication/register_teacher.php')) ?>" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <div class="mb-3"><label class="form-label" for="employee_number">Instructor / Employee ID</label><input class="form-control" id="employee_number" name="employee_number" maxlength="40" value="<?= e($values['employee_number']) ?>" required></div>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="first_name">First name</label><input class="form-control" id="first_name" name="first_name" maxlength="80" value="<?= e($values['first_name']) ?>" required></div>
                        <div class="col-md-6"><label class="form-label" for="last_name">Last name</label><input class="form-control" id="last_name" name="last_name" maxlength="80" value="<?= e($values['last_name']) ?>" required></div>
                        <div class="col-12"><label class="form-label" for="contact_information">Contact information (optional)</label><input class="form-control" id="contact_information" name="contact_information" maxlength="150" placeholder="Email address or phone number" value="<?= e($values['contact_information']) ?>"></div>
                        <div class="col-12">
                            <div class="row g-3 password-confirm-row">
                                <div class="col-md-6"><label class="form-label" for="password">Password</label><input class="form-control" type="password" id="password" name="password" minlength="10" maxlength="72" autocomplete="new-password" required></div>
                                <div class="col-md-6"><label class="form-label" for="confirm_password">Confirm password</label><input class="form-control<?= $errorField === 'confirm_password' ? ' is-invalid' : '' ?>" type="password" id="confirm_password" name="confirm_password" minlength="10" maxlength="72" autocomplete="new-password" aria-describedby="confirm-password-feedback" aria-invalid="<?= $errorField === 'confirm_password' ? 'true' : 'false' ?>" required><div class="signup-field-error" id="confirm-password-feedback" role="alert" aria-live="polite"<?= $errorField === 'confirm_password' ? '' : ' hidden' ?>><i class="bi bi-exclamation-circle-fill" aria-hidden="true"></i><span><?= $errorField === 'confirm_password' ? e($errorMessage) : 'Passwords must match.' ?></span></div></div>
                            </div>
                        </div>
                    </div>
                    <button class="btn btn-primary btn-lg w-100 mt-4" type="submit">Submit instructor registration</button>
                </form>
                <p class="small text-center text-secondary mt-4 mb-0">Already have an account? <a href="<?= e(app_url('/authentication/login.php')) ?>">Sign in</a></p>
                <p class="small text-center text-secondary mt-2 mb-0">Registering as a student? <a href="<?= e(app_url('/authentication/register_student.php')) ?>">Student sign up</a></p>
            </div>
        </div>
    </div>
</div>
<script>
(() => {
    const form = document.getElementById('instructor-registration-form');
    const password = document.getElementById('password');
    const confirmation = document.getElementById('confirm_password');
    const feedback = document.getElementById('confirm-password-feedback');
    const registrationNote = document.querySelector('.signup-registration-note');
    if (!form || !password || !confirmation || !feedback) return;

    function validatePasswords() {
        const mismatch = confirmation.value !== '' && password.value !== confirmation.value;
        confirmation.classList.toggle('is-invalid', mismatch);
        confirmation.setAttribute('aria-invalid', mismatch ? 'true' : 'false');
        feedback.hidden = !mismatch;
        if (registrationNote) registrationNote.hidden = mismatch;
        const message = feedback.querySelector('span');
        if (message) message.textContent = 'Passwords must match.';
        return !mismatch;
    }

    password.addEventListener('input', validatePasswords);
    confirmation.addEventListener('input', validatePasswords);
    form.addEventListener('submit', (event) => {
        if (!validatePasswords()) {
            event.preventDefault();
            confirmation.focus();
        }
    });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
