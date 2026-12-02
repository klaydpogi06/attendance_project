<?php
/** Shared request, response, authorization and audit helpers for JSON APIs. */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';

function api_json_response(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function api_read_request_data(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function api_check_method(string $method = 'POST'): void
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== strtoupper($method)) {
        header('Allow: ' . strtoupper($method));
        api_json_response(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
}

function api_check_csrf(array $data): void
{
    if (!csrf_token_is_valid($data['csrf_token'] ?? null)) {
        api_json_response(419, ['success' => false, 'message' => 'Your security token expired. Refresh the page and try again.']);
    }
}

function api_require_role(string $role): array
{
    $user = require_login();
    if (($user['role'] ?? '') !== $role) {
        api_json_response(403, ['success' => false, 'message' => 'You do not have permission to perform this action.']);
    }
    return $user;
}


function api_write_audit_log(PDO $pdo, int $userId, string $action, string $entityType, int $entityId, string $description): void
{
    $statement = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
         VALUES (:user_id, :action, :entity_type, :entity_id, :description, :ip_address, :user_agent)'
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
}

function api_error_response(Throwable $exception, string $logLabel = 'API error'): never
{
    error_log($logLabel . ': ' . $exception->getMessage());
    api_json_response(500, ['success' => false, 'message' => 'The server could not complete this request. Please try again.']);
}
