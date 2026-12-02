<?php
/** Login page for administrators, instructors, and students. */
declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';

// An authenticated user who visits the login page should always be sent to
// the correct role dashboard instead of seeing the login form again.
if (!empty($_SESSION['user_id'])) {
    $existingUser = require_login();
    redirect(dashboard_url($existingUser['role']));
}

$errorMessage = '';
$identifier = '';

// A valid bcrypt hash reduces timing differences for unknown usernames.
const DUMMY_PASSWORD_HASH = '$2y$12$QCTKj.FKIqN9gvaUbkPUfe589nyoreMbmBX4wu8xKRZ6QIa713Gha';

/** Record a login event without making authentication depend on audit storage. */
function record_login_event(string $identifier, ?string $ipAddress, bool $successful, ?int $userId = null, ?string $userAgent = null): void
{
    try {
        $pdo = db();
        $attempt = $pdo->prepare(
            'INSERT INTO login_attempts (username_attempted, ip_address, was_successful)
             VALUES (:username, :ip, :successful)'
        );
        $attempt->execute([
            'username' => $identifier,
            'ip' => $ipAddress,
            'successful' => $successful ? 1 : 0,
        ]);

        if ($successful && $userId !== null) {
            $audit = $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
                 VALUES (:user_id, :action, :entity_type, :entity_id, :description, :ip, :agent)'
            );
            $audit->execute([
                'user_id' => $userId,
                'action' => 'USER_LOGIN',
                'entity_type' => 'users',
                'entity_id' => $userId,
                'description' => 'User signed in successfully.',
                'ip' => $ipAddress,
                'agent' => $userAgent,
            ]);
        }
    } catch (Throwable $exception) {
        // Login remains successful if the separate activity log insert fails.
        error_log('Login activity logging error: ' . $exception->getMessage());
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawIdentifier = $_POST['identifier'] ?? '';
    $rawPassword = $_POST['password'] ?? '';
    $identifier = is_string($rawIdentifier) ? trim($rawIdentifier) : '';
    $password = is_string($rawPassword) ? $rawPassword : '';

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        $errorMessage = 'Your form session has expired. Refresh the page and try again.';
    } elseif ($identifier === '' || $password === '') {
        $errorMessage = 'Enter your ID or username and password.';
    } elseif (strlen($identifier) > 100 || strlen($password) > 4096) {
        $errorMessage = 'The submitted login details are not valid.';
    } else {
        $pdo = null;
        $stage = 'connect_to_database';
        $ipAddress = client_ip_address();
        $userAgent = user_agent_string();

        try {
            $pdo = db();
            $stage = 'begin_login_transaction';
            $pdo->beginTransaction();

            // Limit repeated failed attempts from a single IP address.
            if ($ipAddress !== null) {
                $stage = 'check_ip_rate_limit';
                $ipCheck = $pdo->prepare(
                    'SELECT COUNT(*) FROM login_attempts
                     WHERE ip_address = :ip
                       AND was_successful = 0
                       AND attempted_at >= (NOW() - INTERVAL ' . LOGIN_WINDOW_MINUTES . ' MINUTE)'
                );
                $ipCheck->execute(['ip' => $ipAddress]);
                $recentIpFailures = (int)$ipCheck->fetchColumn();

                if ($recentIpFailures >= IP_MAX_FAILED_ATTEMPTS) {
                    $pdo->rollBack();
                    $errorMessage = 'Too many login attempts from this network. Please try again later.';
                }
            }

            if ($errorMessage === '') {
                $stage = 'find_account';
                $userQuery = $pdo->prepare(
                    'SELECT user_id, username, password_hash, role, account_status,
                            failed_login_attempts, locked_until,
                            (locked_until IS NOT NULL AND locked_until > NOW()) AS is_temporarily_locked
                     FROM users
                     WHERE username = :username
                     LIMIT 1
                     FOR UPDATE'
                );
                $userQuery->execute(['username' => $identifier]);
                $user = $userQuery->fetch();

                $stage = 'verify_password';
                $passwordMatches = password_verify($password, $user ? (string)$user['password_hash'] : DUMMY_PASSWORD_HASH);
                $temporarilyLocked = $user && (int)$user['is_temporarily_locked'] === 1;

                if ($user && !empty($user['locked_until']) && !$temporarilyLocked) {
                    $stage = 'clear_expired_lock';
                    $resetExpiredLock = $pdo->prepare(
                        'UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE user_id = :user_id'
                    );
                    $resetExpiredLock->execute(['user_id' => $user['user_id']]);
                    $user['failed_login_attempts'] = 0;
                    $user['locked_until'] = null;
                }

                $isActive = $user && $user['account_status'] === 'active';

                if (!$user || !$passwordMatches || !$isActive || $temporarilyLocked) {
                    if ($user && $isActive && !$temporarilyLocked && !$passwordMatches) {
                        $newFailureCount = (int)$user['failed_login_attempts'] + 1;
                        $stage = 'update_failed_login_counter';
                        if ($newFailureCount >= LOGIN_MAX_FAILED_ATTEMPTS) {
                            $lockAccount = $pdo->prepare(
                                'UPDATE users
                                 SET failed_login_attempts = :failure_count,
                                     locked_until = DATE_ADD(NOW(), INTERVAL ' . LOGIN_LOCK_MINUTES . ' MINUTE)
                                 WHERE user_id = :user_id'
                            );
                            $lockAccount->execute([
                                'failure_count' => LOGIN_MAX_FAILED_ATTEMPTS,
                                'user_id' => $user['user_id'],
                            ]);
                        } else {
                            $updateFailures = $pdo->prepare(
                                'UPDATE users SET failed_login_attempts = :failure_count WHERE user_id = :user_id'
                            );
                            $updateFailures->execute([
                                'failure_count' => $newFailureCount,
                                'user_id' => $user['user_id'],
                            ]);
                        }
                    }

                    $stage = 'commit_failed_login';
                    $pdo->commit();
                    record_login_event($identifier, $ipAddress, false);

                    if ($user && $passwordMatches && $user['account_status'] === 'inactive') {
                        $errorMessage = 'This account is inactive. New registrations require administrator approval; otherwise contact the school administrator.';
                    } elseif ($temporarilyLocked || ($user && $user['account_status'] === 'locked')) {
                        $errorMessage = 'This account is temporarily unavailable. Please contact the school administrator.';
                    } elseif ($user && $passwordMatches && !$isActive) {
                        $errorMessage = 'This account is not active. Contact the school administrator.';
                    } else {
                        $errorMessage = 'Invalid ID or username, or password. Check your details and try again.';
                    }
                } else {
                    // Load the profile name before committing authentication.
                    $displayName = 'Administrator';
                    $profileIdentifier = (string)$user['username'];

                    if ($user['role'] === 'student') {
                        $stage = 'load_student_profile';
                        $profileQuery = $pdo->prepare(
                            'SELECT first_name, middle_name, last_name, student_number
                             FROM students WHERE user_id = :user_id LIMIT 1'
                        );
                        $profileQuery->execute(['user_id' => $user['user_id']]);
                        $profile = $profileQuery->fetch();
                        if (!$profile || $profile['student_number'] !== $user['username']) {
                            throw new RuntimeException('Student account is missing a matching student profile.');
                        }
                        $displayName = trim($profile['first_name'] . ' ' . ($profile['middle_name'] ?? '') . ' ' . $profile['last_name']);
                        $profileIdentifier = (string)$profile['student_number'];
                    } elseif ($user['role'] === 'teacher') {
                        $stage = 'load_teacher_profile';
                        $profileQuery = $pdo->prepare(
                            'SELECT first_name, last_name, employee_number
                             FROM teachers WHERE user_id = :user_id LIMIT 1'
                        );
                        $profileQuery->execute(['user_id' => $user['user_id']]);
                        $profile = $profileQuery->fetch();
                        if (!$profile) {
                            throw new RuntimeException('Instructor account is missing an instructor profile.');
                        }
                        $displayName = trim($profile['first_name'] . ' ' . $profile['last_name']);
                        $profileIdentifier = (string)$user['username'];
                    } elseif ($user['role'] !== 'admin') {
                        throw new RuntimeException('The user role is not supported.');
                    }

                    $newPasswordHash = (string)$user['password_hash'];
                    if (password_needs_rehash($newPasswordHash, PASSWORD_DEFAULT)) {
                        $newPasswordHash = password_hash($password, PASSWORD_DEFAULT);
                    }

                    $stage = 'update_last_login';
                    $updateLogin = $pdo->prepare(
                        'UPDATE users
                         SET password_hash = :password_hash,
                             failed_login_attempts = 0, locked_until = NULL, last_login_at = NOW()
                         WHERE user_id = :user_id'
                    );
                    $updateLogin->execute([
                        'password_hash' => $newPasswordHash,
                        'user_id' => $user['user_id'],
                    ]);

                    $stage = 'commit_successful_login';
                    $pdo->commit();

                    $stage = 'regenerate_session';
                    if (!session_regenerate_id(true)) {
                        throw new RuntimeException('PHP could not regenerate the authenticated session ID.');
                    }

                    $_SESSION = [
                        'user_id' => (int)$user['user_id'],
                        'username' => (string)$user['username'],
                        'role' => (string)$user['role'],
                        'display_name' => $displayName,
                        'profile_identifier' => $profileIdentifier,
                        'last_activity' => time(),
                        'last_regeneration' => time(),
                        'csrf_token' => bin2hex(random_bytes(32)),
                    ];

                    // Persist the authenticated session before sending the browser away.
                    session_write_close();
                    record_login_event($identifier, $ipAddress, true, (int)$user['user_id'], $userAgent);

                    header('Location: ' . dashboard_url((string)$user['role']), true, 303);
                    exit;
                }
            }
        } catch (Throwable $exception) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[LOGIN FAILURE] stage=' . $stage . '; identifier=' . $identifier . '; exception=' . $exception->getMessage());
            $errorMessage = 'Login could not be processed. Please try again. If the problem continues, contact the system administrator.';
        }
    }
}

$pageTitle = 'Login';
require __DIR__ . '/../includes/header.php';
$flash = get_flash();
?>
<div class="row justify-content-center align-items-center login-row">
    <div class="col-12 col-md-8 col-lg-5 col-xl-4">
        <div class="card login-card">
            <div class="card-body p-4 p-md-5">
                <div class="text-center mb-4 login-card-heading">
                    <div class="login-icon"><i class="bi bi-mortarboard-fill"></i></div>
                    <h1 class="h3 fw-bold mt-3 mb-1">Welcome back</h1>
                    <p class="text-secondary mb-0">Sign in to your school account</p>
                </div>

                <?php if (isset($_GET['expired'])): ?>
                    <div class="alert alert-warning" role="alert">Your session expired due to inactivity. Please sign in again.</div>
                <?php endif; ?>
                <?php if (isset($_GET['disabled'])): ?>
                    <div class="alert alert-danger" role="alert">This account is unavailable. Contact your administrator.</div>
                <?php endif; ?>
                <?php if ($flash): ?>
                    <div class="alert alert-<?= e($flash['type']) ?>" role="alert"><?= e($flash['message']) ?></div>
                <?php endif; ?>
                <?php if ($errorMessage !== ''): ?>
                    <div class="alert alert-danger" role="alert"><?= e($errorMessage) ?></div>
                <?php endif; ?>

                <form method="post" action="<?= e(app_url('/authentication/login.php')) ?>" autocomplete="on">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                    <div class="mb-3">
                        <label for="identifier" class="form-label fw-semibold">Account ID or username</label>
                        <input type="text" class="form-control form-control-lg" id="identifier" name="identifier"
                               value="<?= e($identifier) ?>" maxlength="100" autocomplete="username"
                               placeholder="Enter your account ID" required autofocus>
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label fw-semibold">Password</label>
                        <input type="password" class="form-control form-control-lg" id="password" name="password"
                               autocomplete="current-password" placeholder="Enter your password" required>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg w-100 mt-2 login-submit-button">
                        <i class="bi bi-box-arrow-in-right me-2"></i>Sign In
                    </button>
                </form>

                <div class="login-registration">
                    <p class="small text-secondary login-register-prompt">New to the attendance system?</p>
                    <div class="login-registration-links">
                        <a class="btn btn-outline-primary btn-sm" href="<?= e(app_url('/authentication/register_student.php')) ?>">Student sign up</a>
                        <a class="btn btn-outline-primary btn-sm" href="<?= e(app_url('/authentication/register_teacher.php')) ?>">Instructor sign up</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
