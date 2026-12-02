<?php
declare(strict_types=1);

/** Small reusable helpers used throughout the application. */

require_once __DIR__ . '/session.php';

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app_url(string $path = ''): string
{
    return rtrim(BASE_URL, '/') . '/' . ltrim($path, '/');
}

function registration_text_length(string $value): int
{
    if (function_exists('mb_strlen')) {
        return mb_strlen($value, 'UTF-8');
    }

    $count = preg_match_all('/./us', $value);

    return $count === false ? strlen($value) : $count;
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function client_ip_address(): ?string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
}

function user_agent_string(): ?string
{
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

    return $agent === '' ? null : substr($agent, 0, 255);
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash_message'] = [
        'type' => $type,
        'message' => $message
    ];
}

function get_flash(): ?array
{
    if (!isset($_SESSION['flash_message'])) {
        return null;
    }

    $flash = $_SESSION['flash_message'];
    unset($_SESSION['flash_message']);

    return is_array($flash) ? $flash : null;
}
