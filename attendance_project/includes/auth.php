<?php
/** Authentication guards and role-based access control. */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../config/database.php';

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    return [
        'user_id'      => (int)$_SESSION['user_id'],
        'username'     => (string)($_SESSION['username'] ?? ''),
        'role'         => (string)($_SESSION['role'] ?? ''),
        'display_name' => (string)($_SESSION['display_name'] ?? ''),
    ];
}

/**
 * Require an authenticated, active account.
 * The database is checked on protected requests so disabled accounts lose access.
 */
function require_login(): array
{
    if (empty($_SESSION['user_id'])) {
        redirect(app_url('/authentication/login.php'));
    }

    $lastActivity = (int)($_SESSION['last_activity'] ?? 0);
    if ($lastActivity > 0 && (time() - $lastActivity) > SESSION_IDLE_TIMEOUT) {
        destroy_user_session();
        redirect(app_url('/authentication/login.php?expired=1'));
    }

    $statement = db()->prepare(
        'SELECT user_id, username, role, account_status
         FROM users
         WHERE user_id = :user_id
         LIMIT 1'
    );
    $statement->execute(['user_id' => (int)$_SESSION['user_id']]);
    $databaseUser = $statement->fetch();

    if (!$databaseUser || $databaseUser['account_status'] !== 'active') {
        destroy_user_session();
        redirect(app_url('/authentication/login.php?disabled=1'));
    }

    // Refresh role and username in case an administrator changed the account.
    $_SESSION['username'] = $databaseUser['username'];
    $_SESSION['role'] = $databaseUser['role'];
    $_SESSION['last_activity'] = time();

    $lastRegeneration = (int)($_SESSION['last_regeneration'] ?? time());
    if ((time() - $lastRegeneration) >= SESSION_REGENERATE_INTERVAL) {
        session_regenerate_id(true);
        $_SESSION['last_regeneration'] = time();
    }

    return current_user() ?? [];
}

function require_role(string ...$allowedRoles): array
{
    $user = require_login();

    if (!in_array($user['role'], $allowedRoles, true)) {
        http_response_code(403);
        $pageTitle = 'Access denied';
        require __DIR__ . '/header.php';
        echo '<div class="alert alert-danger">You do not have permission to access this page.</div>';
        echo '<a class="btn btn-primary" href="' . e(dashboard_url($user['role'])) . '">Return to your dashboard</a>';
        require __DIR__ . '/footer.php';
        exit;
    }

    return $user;
}

function dashboard_url(string $role): string
{
    return match ($role) {
        'admin'   => app_url('/admin/dashboard.php'),
        'teacher' => app_url('/teacher/dashboard.php'),
        'student' => app_url('/student/dashboard.php'),
        default   => app_url('/authentication/login.php'),
    };
}

function destroy_user_session(bool $preserveAnonymousSession = false): void
{
    $_SESSION = [];

    // A normal logout needs a new, unauthenticated session for its one-time
    // confirmation message. Rotate the session ID to prevent session fixation.
    // Idle-timeout and disabled-account paths continue to destroy the session.
    if ($preserveAnonymousSession && session_status() === PHP_SESSION_ACTIVE) {
        if (session_regenerate_id(true)) {
            return;
        }
    }

    if (ini_get('session.use_cookies')) {
        $parameters = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $parameters['path'],
            'domain'   => $parameters['domain'],
            'secure'   => $parameters['secure'],
            'httponly' => $parameters['httponly'],
            'samesite' => $parameters['samesite'] ?? 'Lax',
        ]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
