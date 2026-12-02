<?php
declare(strict_types=1);

/**
 * CLI-only maintenance task for scheduled-class attendance.
 *
 * Run it from Windows Task Scheduler every minute:
 *   C:\\xampp\\php\\php.exe C:\\xampp\\htdocs\\college-attendance\\cron\\finalize_expired_attendance_sessions.php
 *
 * The Instructor Schedules/Dashboard and student attendance APIs also sweep
 * expired sessions during normal page/API requests. This task ensures sessions
 * still finalize when nobody has the website open at each selected attendance deadline.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found.\n");
}

require_once __DIR__ . '/../includes/attendance_helpers.php';

try {
    $pdo = db();
    $settings = $pdo->query(
        'SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC) ?: [];

    $timezoneName = (string)($settings['timezone_name'] ?? 'Asia/Manila');
    if (!in_array($timezoneName, DateTimeZone::listIdentifiers(), true)) {
        $timezoneName = 'Asia/Manila';
    }

    $now = new DateTimeImmutable('now', new DateTimeZone($timezoneName));
    $expiredSessions = attendance_finalize_expired_sessions($pdo, $now);
    $absentTotal = array_sum(array_map(
        static fn(array $item): int => (int)($item['absent_count'] ?? 0),
        $expiredSessions
    ));

    echo json_encode([
        'success' => true,
        'checked_at' => $now->format(DateTimeInterface::ATOM),
        'expired_sessions' => count($expiredSessions),
        'students_marked_absent' => $absentTotal,
        'details' => $expiredSessions,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $exception) {
    error_log('Scheduled attendance expiry CLI error: ' . $exception->getMessage());
    fwrite(STDERR, 'Attendance expiry failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
