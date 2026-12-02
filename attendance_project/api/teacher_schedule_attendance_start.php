<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/notification_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';
require_once __DIR__ . '/../includes/admin_activity_helpers.php';

api_check_method('POST');
$user = api_require_role('teacher');
$data = api_read_request_data();
api_check_csrf($data);
$scheduleId = filter_var($data['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$durationInput = $data['duration_minutes'] ?? 20;
$durationMinutes = filter_var($durationInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
if (!$scheduleId) {
    api_json_response(422, ['success' => false, 'message' => 'Select a valid class schedule.']);
}
if ($durationMinutes === false) {
    api_json_response(422, ['success' => false, 'message' => 'Choose an attendance window between 1 and 30 minutes.']);
}

$pdo = null;
try {
    $teacher = teacher_profile((int)$user['user_id']);
    if (!$teacher) {
        api_json_response(403, ['success' => false, 'message' => 'Instructor profile not found.']);
    }

    $pdo = db();
    $settings = $pdo->query(
        'SELECT timezone_name, late_grace_minutes, attendance_mode
         FROM school_settings WHERE setting_id = 1 LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!$settings) {
        api_json_response(409, ['success' => false, 'message' => 'Attendance is paused until an administrator saves School Settings. Your class schedule is saved; please try again after setup is complete.']);
    }
    if (($settings['attendance_mode'] ?? 'per_subject') === 'daily') {
        api_json_response(409, ['success' => false, 'message' => 'The school is configured for daily attendance only. Change Attendance Mode to Per-subject or Both in Admin → School Settings.']);
    }

    $timezoneName = (string)($settings['timezone_name'] ?: 'Asia/Manila');
    $timezone = new DateTimeZone($timezoneName);
    $now = new DateTimeImmutable('now', $timezone);
    // Expire any overdue session first so its unrecorded roster is marked absent.
    attendance_finalize_expired_sessions($pdo, $now, (int)$teacher['teacher_id']);
    $date = $now->format('Y-m-d');

    $pdo->beginTransaction();
    $scheduleQuery = $pdo->prepare(
        "SELECT sch.schedule_id, sch.class_name, sch.is_cancelled,
                ta.assignment_id, ta.teacher_id, ta.assignment_status,
                sub.subject_code, sub.subject_name, sec.section_name,
                gl.grade_name, p.program_code, p.program_name
         FROM schedules sch
         INNER JOIN teacher_assignments ta ON ta.assignment_id = sch.assignment_id
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id
         WHERE sch.schedule_id = :schedule_id AND ta.teacher_id = :teacher_id
         LIMIT 1 FOR UPDATE"
    );
    $scheduleQuery->execute([
        'schedule_id' => (int)$scheduleId,
        'teacher_id' => (int)$teacher['teacher_id'],
    ]);
    $schedule = $scheduleQuery->fetch(PDO::FETCH_ASSOC);

    if (!$schedule || $schedule['assignment_status'] !== 'active' || (int)$schedule['is_cancelled'] === 1) {
        $pdo->rollBack();
        api_json_response(403, ['success' => false, 'message' => 'This schedule is not part of your active teaching assignments, or it has been cancelled.']);
    }

    // Starting a class is an explicit instructor action. It supports make-up classes
    // even when the current weekday differs from the weekly timetable.
    // Reuse only a currently open session. Once a countdown expires, the same
    // weekly schedule can be started again later that day as a new session.
    // The schema migration replaces the old unique schedule/date key with a
    // non-unique lookup index so historical sessions remain intact.
    $existingQuery = $pdo->prepare(
        "SELECT session_id, session_status, start_time, session_expires_at
         FROM attendance_sessions
         WHERE schedule_id = :schedule_id
           AND scheduled_subject_date = :attendance_date
           AND session_status = 'open'
           AND session_expires_at > :existing_now
         ORDER BY session_id DESC
         LIMIT 1 FOR UPDATE"
    );
    $existingQuery->execute([
        'schedule_id' => (int)$scheduleId,
        'attendance_date' => $date,
        'existing_now' => $now->format('Y-m-d H:i:s'),
    ]);
    $existing = $existingQuery->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        $pdo->commit();
        $sessionId = (int)$existing['session_id'];
        $expiryResponse = new DateTimeImmutable((string)$existing['session_expires_at'], $timezone);
        $existingStart = new DateTimeImmutable((string)$existing['start_time'], $timezone);
        $actualDurationMinutes = max(1, (int)ceil(($expiryResponse->getTimestamp() - $existingStart->getTimestamp()) / 60));
        $alreadyOpen = true;
    } else {
        $start = $now;
        $expiry = $now->modify('+' . (int)$durationMinutes . ' minutes');
        $expiryResponse = $expiry;
        $actualDurationMinutes = (int)$durationMinutes;
        $lateCutoff = $start->modify('+' . max(0, (int)$settings['late_grace_minutes']) . ' minutes');
        // Unique placeholders are required by PDO native prepared statements.
        $insert = $pdo->prepare(
            "INSERT INTO attendance_sessions (
                assignment_id, teacher_id, schedule_id, created_by_user_id,
                session_type, attendance_date, start_time, late_cutoff_at,
                qr_expires_at, session_expires_at, qr_token_hash, qr_version,
                session_status, daily_session_date, scheduled_subject_date
            ) VALUES (
                :assignment_id, :teacher_id, :schedule_id, :created_by,
                'subject', :attendance_date, :start_time, :late_cutoff,
                :qr_expires_at, :session_expires_at, :token_hash, 1,
                'open', NULL, :scheduled_subject_date
            )"
        );
        $expiryValue = $expiry->format('Y-m-d H:i:s');
        $insert->execute([
            'assignment_id' => (int)$schedule['assignment_id'],
            'teacher_id' => (int)$teacher['teacher_id'],
            'schedule_id' => (int)$scheduleId,
            'created_by' => (int)$user['user_id'],
            'attendance_date' => $date,
            'start_time' => $start->format('Y-m-d H:i:s'),
            'late_cutoff' => $lateCutoff->format('Y-m-d H:i:s'),
            'qr_expires_at' => $expiryValue,
            'session_expires_at' => $expiryValue,
            'token_hash' => hash('sha256', random_bytes(32)),
            'scheduled_subject_date' => $date,
        ]);
        $sessionId = (int)$pdo->lastInsertId();
        $pdo->commit();
        $alreadyOpen = false;
    }

    // The attendance session is committed before notifications are sent. A
    // notification-table problem must not silently roll back the instructor's
    // Start Class action or leave the session unopened.
    $notifiedStudents = 0;
    $notificationWarning = null;
    try {
        $notifiedStudents = notify_schedule_students($pdo, (int)$scheduleId, 'attendance_opened');
    } catch (Throwable $notificationError) {
        error_log('Start Class notification refresh error: ' . $notificationError->getMessage());
        $notificationWarning = ' Attendance opened, but schedule notifications could not be refreshed. Check student_notifications and run the latest database upgrade.';
    }

    try {
        api_write_audit_log(
            $pdo,
            (int)$user['user_id'],
            'scheduled_attendance_opened',
            'attendance_session',
            $sessionId,
            'Opened attendance for ' . $schedule['class_name'] . ' / ' . $schedule['subject_name'] . '. Student notifications refreshed: ' . $notifiedStudents . '.'
        );
    } catch (Throwable $auditError) {
        error_log('Start Class audit log error: ' . $auditError->getMessage());
    }

    $adminActivityWarning = null;
    try {
        $instructorName = trim((string)$teacher['first_name'] . ' ' . (string)$teacher['last_name']);
        $activityMessage = $instructorName . ' started attendance for ' . $schedule['class_name'] . ' — ' . $schedule['subject_name'] . '. The current session is available on the administrator dashboard.';
        if (function_exists('mb_substr')) {
            $activityMessage = mb_substr($activityMessage, 0, 500, 'UTF-8');
        } else {
            $activityMessage = substr($activityMessage, 0, 500);
        }
        notify_admins_of_instructor_activity(
            $pdo,
            (int)$user['user_id'],
            'attendance-started-' . $sessionId,
            'attendance_started',
            'Instructor started class attendance',
            $activityMessage,
            (int)$scheduleId,
            $sessionId
        );
    } catch (Throwable $activityError) {
        error_log('Start Class administrator activity notification error: ' . $activityError->getMessage());
        $adminActivityWarning = ' Administrator activity notification could not be saved; check the database upgrade.';
    }

    $message = $alreadyOpen
        ? 'Attendance is already open for this class.'
        : 'Class started. The ' . $actualDurationMinutes . '-minute attendance window is now open.';
    $message .= ' ' . $notifiedStudents . ' enrolled student notification(s) refreshed.';
    if ($notificationWarning !== null) {
        $message .= $notificationWarning;
    }
    if ($adminActivityWarning !== null) {
        $message .= $adminActivityWarning;
    }
    api_json_response(200, [
        'success' => true,
        'message' => $message,
        'session_id' => $sessionId,
        'already_open' => $alreadyOpen,
        'duration_minutes' => $actualDurationMinutes,
        'notified_students' => $notifiedStudents,
        'class_name' => (string)$schedule['class_name'],
        'subject' => (string)$schedule['subject_code'] . ' · ' . (string)$schedule['subject_name'],
        'expires_at' => $expiryResponse->format(DateTimeInterface::ATOM),
    ]);
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Open scheduled attendance error: ' . $exception->getMessage());
    $payload = [
        'success' => false,
        'message' => 'Start Class could not be completed. Check the PHP/Apache error log and confirm the latest database schema is imported.',
    ];
    // XAMPP-only diagnostic: details are shown only to loopback requests, never
    // to remote users of a deployed system.
    if (in_array((string)($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) {
        $payload['diagnostic'] = $exception->getMessage();
    }
    api_json_response(500, $payload);
}
