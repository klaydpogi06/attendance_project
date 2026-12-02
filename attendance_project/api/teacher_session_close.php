<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';

api_check_method('POST');
$user = api_require_role('teacher');
$data = api_read_request_data();
api_check_csrf($data);
$sessionId = filter_var($data['session_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($sessionId === false || $sessionId === null) {
    api_json_response(422, ['success' => false, 'message' => 'Invalid attendance session.']);
}
$teacher = teacher_profile((int)$user['user_id']);
if (!$teacher) {
    api_json_response(403, ['success' => false, 'message' => 'Instructor profile not found.']);
}

try {
    $pdo = db();
    $pdo->beginTransaction();
    $query = $pdo->prepare(
        'SELECT ses.session_id, ses.session_status, ses.session_type,
                ses.attendance_date, ses.assignment_id, ta.section_id
         FROM attendance_sessions ses
         LEFT JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         WHERE ses.session_id = :session_id AND ses.teacher_id = :teacher_id
         LIMIT 1 FOR UPDATE'
    );
    $query->execute(['session_id' => (int)$sessionId, 'teacher_id' => (int)$teacher['teacher_id']]);
    $session = $query->fetch();
    if (!$session) {
        $pdo->rollBack();
        api_json_response(404, ['success' => false, 'message' => 'Attendance session not found or not owned by your account.']);
    }
    if (!in_array($session['session_status'], ['open', 'expired'], true)) {
        $pdo->rollBack();
        api_json_response(409, ['success' => false, 'message' => 'This attendance session is already closed or cancelled.']);
    }

    // Close the session while holding its row lock. Attendance submissions
    // lock the same session row, so no student can submit after this point.
    $update = $pdo->prepare(
        "UPDATE attendance_sessions
         SET session_status = 'closed', closed_at = NOW(), qr_expires_at = NOW()
         WHERE session_id = :session_id AND teacher_id = :teacher_id AND session_status IN ('open', 'expired')"
    );
    $update->execute(['session_id' => (int)$sessionId, 'teacher_id' => (int)$teacher['teacher_id']]);

    $absentCount = 0;
    if ($session['session_type'] === 'subject' && $session['section_id'] !== null) {
        // Use enrollment date ranges, not only the current-section marker, so
        // a transfer does not rewrite who belonged to the section on this date.
        $rosterQuery = $pdo->prepare(
            'SELECT DISTINCT en.student_id
             FROM student_section_enrollments en
             WHERE en.section_id = :section_id
               AND en.start_date <= :attendance_start_date
               AND (en.end_date IS NULL OR en.end_date >= :attendance_end_date)'
        );
        $rosterQuery->execute([
            'section_id' => (int)$session['section_id'],
            'attendance_start_date' => (string)$session['attendance_date'],
            'attendance_end_date' => (string)$session['attendance_date'],
        ]);
        $roster = $rosterQuery->fetchAll(PDO::FETCH_COLUMN);

        $existingQuery = $pdo->prepare(
            'SELECT attendance_id FROM attendance
             WHERE student_id = :student_id AND session_id = :session_id LIMIT 1'
        );
        $insertAbsent = $pdo->prepare(
            "INSERT INTO attendance (
                student_id, session_id, time_in, status,
                latitude, longitude, location_accuracy_m,
                verification_status, marked_by_user_id
             ) VALUES (
                :student_id, :session_id, NULL, 'absent',
                NULL, NULL, NULL, 'not_required', :marked_by_user_id
             )"
        );

        foreach ($roster as $rosterStudentId) {
            $existingQuery->execute([
                'student_id' => (int)$rosterStudentId,
                'session_id' => (int)$sessionId,
            ]);
            if ($existingQuery->fetchColumn()) {
                continue; // Never overwrite a present, late, or excused record.
            }

            $insertAbsent->execute([
                'student_id' => (int)$rosterStudentId,
                'session_id' => (int)$sessionId,
                'marked_by_user_id' => (int)$user['user_id'],
            ]);
            $absentCount += $insertAbsent->rowCount();
        }
    }

    api_write_audit_log($pdo, (int)$user['user_id'], 'attendance_session_closed', 'attendance_session', (int)$sessionId,
        'Teacher closed attendance session #' . (int)$sessionId . '. Automatically marked ' . $absentCount . ' unrecorded enrolled student(s) absent.');
    $pdo->commit();

    api_json_response(200, [
        'success' => true,
        'message' => 'Attendance session closed. ' . $absentCount . ' student(s) without an attendance submission were marked Absent.',
        'absent_count' => $absentCount,
    ]);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    api_error_response($exception, 'Close attendance session error');
}
