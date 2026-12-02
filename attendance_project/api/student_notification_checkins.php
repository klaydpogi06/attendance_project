<?php
/** Returns durable check-in state for each schedule notification of the signed-in student. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/student_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';

api_check_method('POST');
$user = api_require_role('student');
$data = api_read_request_data();
api_check_csrf($data);

$student = student_profile((int)$user['user_id']);
if (!$student || ($student['enrollment_status'] ?? '') !== 'enrolled') {
    api_json_response(403, ['success' => false, 'message' => 'Your student enrollment is not active.']);
}

try {
    $pdo = db();
    $settings = $pdo->query('SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    $timezone = new DateTimeZone((string)($settings['timezone_name'] ?? 'Asia/Manila'));
    $now = new DateTimeImmutable('now', $timezone);
    attendance_finalize_expired_sessions($pdo, $now);
    $today = $now->format('Y-m-d');

    // Do not filter out expired sessions here: their attendance row is precisely
    // what lets the browser restore the one-time disabled PRESENT/LATE/ABSENT state.
    $query = $pdo->prepare(
        "SELECT n.notification_id,
                ses.session_id, ses.session_status, ses.session_expires_at,
                att.status AS existing_status, att.time_in, att.marked_by_user_id AS attendance_marked_by_user_id,
                att.latitude AS attendance_latitude, att.longitude AS attendance_longitude,
                att.location_accuracy_m AS attendance_accuracy_m, att.verification_status,
                creq.status AS request_status, creq.latitude AS request_latitude,
                creq.longitude AS request_longitude, creq.location_accuracy_m AS request_accuracy_m,
                creq.request_reason
         FROM student_notifications n
         INNER JOIN schedules sch ON sch.schedule_id = n.related_schedule_id
         INNER JOIN teacher_assignments ta ON ta.assignment_id = sch.assignment_id
         LEFT JOIN student_section_enrollments en
            ON en.section_id = ta.section_id
           AND en.student_id = :enrollment_student_id
           AND en.active_student_id = :active_student_id
           AND en.start_date <= :enrollment_start_date
           AND (en.end_date IS NULL OR en.end_date >= :enrollment_end_date)
         LEFT JOIN attendance_sessions ses ON ses.session_id = (
            SELECT ses2.session_id
            FROM attendance_sessions ses2
            WHERE ses2.schedule_id = sch.schedule_id
              AND ses2.session_type = 'subject'
            ORDER BY ses2.attendance_date DESC, ses2.session_id DESC
            LIMIT 1
         )
         LEFT JOIN attendance att
            ON att.session_id = ses.session_id
           AND att.student_id = :attendance_student_id
         LEFT JOIN attendance_checkin_requests creq
            ON creq.session_id = ses.session_id
           AND creq.student_id = :request_student_id
         WHERE n.user_id = :notification_user_id
           AND n.notification_type = 'schedule'
           AND n.deleted_at IS NULL
           AND COALESCE(sch.is_cancelled, 0) = 0
           AND ta.assignment_status = 'active'
           AND (en.enrollment_id IS NOT NULL OR att.attendance_id IS NOT NULL OR creq.request_id IS NOT NULL)
         ORDER BY n.notification_id DESC"
    );
    $studentId = (int)$student['student_id'];
    $query->execute([
        'enrollment_student_id' => $studentId,
        'active_student_id' => $studentId,
        'enrollment_start_date' => $today,
        'enrollment_end_date' => $today,
        'attendance_student_id' => $studentId,
        'request_student_id' => $studentId,
        'notification_user_id' => (int)$user['user_id'],
    ]);

    $notifications = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $isAttendanceRecord = $row['existing_status'] !== null;
        $latitude = attendance_numeric_value($isAttendanceRecord
            ? ($row['attendance_latitude'] ?? null)
            : ($row['request_latitude'] ?? null));
        $longitude = attendance_numeric_value($isAttendanceRecord
            ? ($row['attendance_longitude'] ?? null)
            : ($row['request_longitude'] ?? null));
        if ($latitude === null || $latitude < -90 || $latitude > 90
            || $longitude === null || $longitude < -180 || $longitude > 180) {
            $latitude = null;
            $longitude = null;
        }
        $accuracy = attendance_numeric_value($isAttendanceRecord
            ? ($row['attendance_accuracy_m'] ?? null)
            : ($row['request_accuracy_m'] ?? null));
        $locationStatus = $isAttendanceRecord
            ? match ((string)($row['verification_status'] ?? 'not_required')) {
                'verified' => 'gps_verified',
                'manual_override' => 'manual_override',
                default => 'not_required',
            }
            : match ((string)($row['request_reason'] ?? '')) {
                'low_accuracy' => 'poor_accuracy',
                'outside_radius' => 'outside_boundary',
                default => 'location_unavailable',
            };
        $notifications[] = [
            'notification_id' => (int)$row['notification_id'],
            'session_id' => $row['session_id'] !== null ? (int)$row['session_id'] : null,
            'session_status' => $row['session_status'] !== null ? (string)$row['session_status'] : null,
            'session_expires_at' => $row['session_expires_at'] !== null ? (new DateTimeImmutable((string)$row['session_expires_at'], $timezone))->format(DateTimeInterface::ATOM) : null,
            'existing_status' => $row['existing_status'] !== null ? (string)$row['existing_status'] : null,
            'time_in' => $row['time_in'] ? date('g:i A', strtotime((string)$row['time_in'])) : null,
            'attendance_marked_by_teacher' => !empty($row['attendance_marked_by_user_id']),
            'request_status' => $row['request_status'] !== null ? (string)$row['request_status'] : null,
            'location' => [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'accuracy_m' => $accuracy,
                'status' => $locationStatus,
            ],
        ];
    }

    api_json_response(200, ['success' => true, 'notifications' => $notifications, 'server_now' => $now->format(DateTimeInterface::ATOM)]);
} catch (Throwable $exception) {
    api_error_response($exception, 'Student notification check-in state error');
}
