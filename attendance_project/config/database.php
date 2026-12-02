<?php
/**
 * PDO database connection for MySQL.
 * Local XAMPP settings for C:\xampp\htdocs\college-attendance.
 * For local MySQL defaults, DB_USER is root and DB_PASS is empty.
 */
require_once __DIR__ . '/app.php';

define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'database_project');
define('DB_USER', 'root');
define('DB_PASS', '');

/** Return one reusable PDO connection. */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        // Apply the configured school timezone to PHP and this MySQL connection.
        // Use a numeric offset so this does not depend on MySQL timezone tables.
        $timezoneStatement = $pdo->query('SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1');
        $schoolTimezone = $timezoneStatement->fetchColumn();
        if (is_string($schoolTimezone) && in_array($schoolTimezone, DateTimeZone::listIdentifiers(), true)) {
            $timezone = new DateTimeZone($schoolTimezone);
            date_default_timezone_set($schoolTimezone);
            $offset = (new DateTimeImmutable('now', $timezone))->format('P');
            $pdo->exec('SET time_zone = ' . $pdo->quote($offset));
        } else {
            $pdo->exec("SET time_zone = '+08:00'");
        }
        return $pdo;
    } catch (Throwable $exception) {
        error_log('Database connection error: ' . $exception->getMessage());
        throw new RuntimeException('The application cannot connect to its database.', 0, $exception);
    }
}
