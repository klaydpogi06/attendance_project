
<?php
/**
 * CampusPulse application-wide configuration.
 * Supports InfinityFree and local XAMPP.
 */

// Application name.
if (!defined('APP_NAME')) {
    define('APP_NAME', 'CampusPulse Attendance System');
}

// Detect the hosting environment.
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));

if (!defined('BASE_URL')) {
    if (
        $host === 'campuspulse.xo.je' ||
        $host === 'www.campuspulse.xo.je'
    ) {
        define('BASE_URL', 'https://campuspulse.xo.je');
    } else {
        define('BASE_URL', '/attendance_project');
    }
}

// Google Maps is no longer used by the Leaflet map.
// Keep an empty constant for compatibility with any remaining references.
if (!defined('GOOGLE_MAPS_API_KEY')) {
    define('GOOGLE_MAPS_API_KEY', '');
}

// GPS diagnostics.
if (!defined('GPS_DIAGNOSTICS_ENABLED')) {
    define('GPS_DIAGNOSTICS_ENABLED', false);
}

// Application timezone.
if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', 'Asia/Manila');
}

// Session configuration.
if (!defined('SESSION_NAME')) {
    define('SESSION_NAME', 'SAMS_SESSION');
}

if (!defined('SESSION_IDLE_TIMEOUT')) {
    define('SESSION_IDLE_TIMEOUT', 1800);
}

if (!defined('SESSION_REGENERATE_INTERVAL')) {
    define('SESSION_REGENERATE_INTERVAL', 900);
}

// Login security.
if (!defined('LOGIN_MAX_FAILED_ATTEMPTS')) {
    define('LOGIN_MAX_FAILED_ATTEMPTS', 5);
}

if (!defined('LOGIN_LOCK_MINUTES')) {
    define('LOGIN_LOCK_MINUTES', 15);
}

if (!defined('LOGIN_WINDOW_MINUTES')) {
    define('LOGIN_WINDOW_MINUTES', 15);
}

if (!defined('IP_MAX_FAILED_ATTEMPTS')) {
    define('IP_MAX_FAILED_ATTEMPTS', 20);
}

// Set the application timezone.
date_default_timezone_set(APP_TIMEZONE);
