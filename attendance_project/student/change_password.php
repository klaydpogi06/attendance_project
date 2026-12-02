<?php
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('student');
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/student_helpers.php';

$student = student_profile((int)$user['user_id']);
if (!$student) {
    http_response_code(404);
    $pageTitle = 'Student profile not found';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-danger">Your student profile could not be found. Contact the school administrator.</div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$errorMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        $errorMessage = 'Your form security token expired. Refresh the page and try again.';
    } else {
        $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

        if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
            $errorMessage = 'Complete all password fields.';
        } elseif (strlen($newPassword) < 10 || strlen($newPassword) > 72) {
            $errorMessage = 'Your new password must contain 10 to 72 characters.';
        } elseif (!hash_equals($newPassword, $confirmPassword)) {
            $errorMessage = 'The new password and confirmation do not match.';
        } elseif (hash_equals($currentPassword, $newPassword)) {
            $errorMessage = 'Your new password must be different from your current password.';
        } else {
            $pdo = db();
            try {
                $pdo->beginTransaction();
                $passwordQuery = $pdo->prepare(
                    'SELECT password_hash FROM users
                     WHERE user_id = :user_id AND role = \'student\' AND account_status = \'active\'
                     LIMIT 1 FOR UPDATE'
                );
                $passwordQuery->execute(['user_id' => (int)$user['user_id']]);
                $storedHash = $passwordQuery->fetchColumn();

                if (!is_string($storedHash) || !password_verify($currentPassword, $storedHash)) {
                    $pdo->rollBack();
                    $errorMessage = 'Your current password is incorrect.';
                } else {
                    $updatePassword = $pdo->prepare(
                        'UPDATE users SET password_hash = :password_hash,
                            failed_login_attempts = 0, locked_until = NULL
                         WHERE user_id = :user_id AND role = \'student\''
                    );
                    $updatePassword->execute([
                        'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                        'user_id' => (int)$user['user_id'],
                    ]);

                    $audit = $pdo->prepare(
                        'INSERT INTO audit_logs
                            (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
                         VALUES
                            (:user_id, \'STUDENT_PASSWORD_CHANGED\', \'users\', :entity_id,
                             \'Student changed their account password.\', :ip_address, :user_agent)'
                    );
                    $audit->execute([
                        'user_id' => (int)$user['user_id'],
                        'entity_id' => (int)$user['user_id'],
                        'ip_address' => client_ip_address(),
                        'user_agent' => user_agent_string(),
                    ]);

                    $pdo->commit();
                    session_regenerate_id(true);
                    $_SESSION['last_regeneration'] = time();
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    set_flash('success', 'Your password was changed successfully. Use your new password the next time you sign in.');
                    redirect(app_url('/student/change_password.php'));
                }
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Student password change failed: ' . $exception->getMessage());
                $errorMessage = 'Your password could not be changed. Please try again or contact the administrator.';
            }
        }
    }
}

$pageTitle = 'Change Password';
require __DIR__ . '/../includes/header.php';
$studentActive = 'password';
require __DIR__ . '/../includes/student_nav.php';
?>
<div class="mb-4"><span class="eyebrow">ACCOUNT SECURITY</span><h1 class="h2 fw-bold mb-1">Change password</h1><p class="text-secondary mb-0">Choose a password that only you know. Never share it with other students.</p></div>
<?= student_flash_html() ?>
<?php if ($errorMessage !== ''): ?><div class="alert alert-danger" role="alert"><?= e($errorMessage) ?></div><?php endif; ?>
<div class="row justify-content-center"><div class="col-lg-7 col-xl-6"><div class="card dashboard-tile"><div class="card-body p-4">
    <form method="post" action="<?= e(app_url('/student/change_password.php')) ?>" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="mb-3"><label class="form-label" for="current_password">Current password</label><input class="form-control" type="password" id="current_password" name="current_password" required autocomplete="current-password"></div>
        <div class="mb-3"><label class="form-label" for="new_password">New password</label><input class="form-control" type="password" id="new_password" name="new_password" minlength="10" maxlength="72" required autocomplete="new-password"><div class="form-text">Use 10 to 72 characters.</div></div>
        <div class="mb-4"><label class="form-label" for="confirm_password">Confirm new password</label><input class="form-control" type="password" id="confirm_password" name="confirm_password" minlength="10" maxlength="72" required autocomplete="new-password"></div>
        <button class="btn btn-primary w-100" type="submit"><i class="bi bi-shield-lock me-1"></i>Update password</button>
    </form>
</div></div></div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
