<?php
/** Logout is POST-only and protected by a CSRF token. */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(app_url('/index.php'));
}

$user = require_login();
if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid request token. Return to the dashboard and try again.');
}

try {
    $statement = db()->prepare(
        'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
         VALUES (:user_id, :action, :entity_type, :entity_id, :description, :ip, :agent)'
    );
    $statement->execute([
        'user_id' => $user['user_id'],
        'action' => 'USER_LOGOUT',
        'entity_type' => 'users',
        'entity_id' => $user['user_id'],
        'description' => 'User signed out.',
        'ip' => client_ip_address(),
        'agent' => user_agent_string(),
    ]);
} catch (Throwable $exception) {
    // Logging failure must not prevent the user from ending their session.
    error_log('Logout audit logging error: ' . $exception->getMessage());
}

destroy_user_session(true);
set_flash('success', 'You have been logged out successfully.');
session_write_close();
redirect(app_url('/authentication/login.php'));
