<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/attendance_helpers.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';

api_check_method('POST');
$user = api_require_role('teacher');
$data = api_read_request_data();
api_check_csrf($data);

try {
    $teacher = teacher_profile((int)$user['user_id']);
    if (!$teacher) {
        api_json_response(403, ['success' => false, 'message' => 'Instructor profile not found.']);
    }
    $pdo = db();
    $settings = $pdo->query('SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    $timezone = new DateTimeZone((string)($settings['timezone_name'] ?? 'Asia/Manila'));
    $now = new DateTimeImmutable('now', $timezone);
    $expiredSessions = attendance_finalize_expired_sessions($pdo, $now, (int)$teacher['teacher_id']);
    $absentTotal = array_sum(array_column($expiredSessions, 'absent_count'));
    api_json_response(200, [
        'success' => true,
        'expired_count' => count($expiredSessions),
        'absent_count' => $absentTotal,
        'expired_sessions' => $expiredSessions,
    ]);
} catch (Throwable $exception) {
    api_error_response($exception, 'Automatic scheduled attendance expiry error');
}
