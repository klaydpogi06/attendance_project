<?php
/** Shared helpers for administrator-only management pages. */
declare(strict_types=1);

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/auth.php';

function admin_guard_post(string $redirectPath): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Your form security token expired. Go back, refresh the page, and try again.');
    }
}

function admin_audit(int $userId, string $action, string $entityType, ?int $entityId, string $description): void
{
    try {
        $statement = db()->prepare(
            'INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
             VALUES
                (:user_id, :action, :entity_type, :entity_id, :description, :ip_address, :user_agent)'
        );
        $statement->execute([
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'description' => $description,
            'ip_address' => client_ip_address(),
            'user_agent' => user_agent_string(),
        ]);
    } catch (Throwable $exception) {
        error_log('Administrator audit logging failed: ' . $exception->getMessage());
    }
}

function admin_redirect(string $path, string $type, string $message): never
{
    set_flash($type, $message);
    redirect(app_url($path));
}

function admin_flash_html(): string
{
    $flash = get_flash();
    if (!$flash) {
        return '';
    }

    $allowed = ['success', 'danger', 'warning', 'info', 'primary', 'secondary'];
    $type = in_array($flash['type'] ?? '', $allowed, true) ? $flash['type'] : 'info';
    return '<div class="alert alert-' . e($type) . ' alert-dismissible fade show" role="alert">'
        . e((string)($flash['message'] ?? ''))
        . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
}

function admin_post_value(string $key, int $maxLength = 255): string
{
    $value = trim((string)($_POST[$key] ?? ''));
    return function_exists('mb_substr')
        ? mb_substr($value, 0, $maxLength, 'UTF-8')
        : substr($value, 0, $maxLength);
}

function admin_positive_int(mixed $value): ?int
{
    $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $validated === false ? null : (int)$validated;
}

function admin_password_is_valid(string $password): bool
{
    return strlen($password) >= 10 && strlen($password) <= 72;
}

