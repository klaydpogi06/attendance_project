<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/api_helpers.php';

api_check_method('POST');
$user = api_require_role('admin');
$data = api_read_request_data();
api_check_csrf($data);
$sessionId = filter_var($data['session_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($sessionId === false || $sessionId === null) {
    api_json_response(422, ['success' => false, 'message' => 'Select a valid daily attendance session.']);
}
$pdo = null;
try {
    $pdo = db();
    $pdo->beginTransaction();
    $query = $pdo->prepare(
        "SELECT session_id, session_status, attendance_date
         FROM attendance_sessions
         WHERE session_id = :session_id AND session_type = 'daily'
         LIMIT 1 FOR UPDATE"
    );
    $query->execute(['session_id' => (int)$sessionId]);
    $session = $query->fetch();
    if (!$session) {
        $pdo->rollBack();
        api_json_response(404, ['success' => false, 'message' => 'Daily attendance session not found.']);
    }
    if (!in_array($session['session_status'], ['open', 'expired'], true)) {
        $pdo->rollBack();
        api_json_response(409, ['success' => false, 'message' => 'This daily attendance session is already closed or cancelled.']);
    }

    $close = $pdo->prepare(
        "UPDATE attendance_sessions
         SET session_status = 'closed', closed_at = NOW(), qr_expires_at = NOW()
         WHERE session_id = :session_id"
    );
    $close->execute(['session_id' => (int)$sessionId]);

    // Every actively enrolled student with an enrollment covering the daily
    // session date receives Absent only when no record exists for this session.
    $insertAbsent = $pdo->prepare(
        "INSERT INTO attendance (
            student_id, session_id, time_in, status,
            latitude, longitude, location_accuracy_m,
            verification_status, marked_by_user_id
         )
         SELECT DISTINCT st.student_id, :session_id, NULL, 'absent',
                NULL, NULL, NULL, 'not_required', :marked_by_user_id
         FROM students st
         INNER JOIN student_section_enrollments en ON en.student_id = st.student_id
         WHERE st.enrollment_status = 'enrolled'
           AND en.start_date <= :date_start
           AND (en.end_date IS NULL OR en.end_date >= :date_end)
           AND NOT EXISTS (
               SELECT 1 FROM attendance att
               WHERE att.student_id = st.student_id AND att.session_id = :session_check
           )"
    );
    $insertAbsent->execute([
        'session_id' => (int)$sessionId,
        'marked_by_user_id' => (int)$user['user_id'],
        'date_start' => (string)$session['attendance_date'],
        'date_end' => (string)$session['attendance_date'],
        'session_check' => (int)$sessionId,
    ]);
    $absentCount = $insertAbsent->rowCount();
    api_write_audit_log($pdo, (int)$user['user_id'], 'daily_attendance_session_closed', 'attendance_session', (int)$sessionId,
        'Administrator finalized daily attendance for ' . (string)$session['attendance_date'] . '; marked ' . $absentCount . ' unsubmitted enrolled student(s) absent.');
    $pdo->commit();
    api_json_response(200, [
        'success' => true,
        'message' => 'Daily attendance finalized. ' . $absentCount . ' unsubmitted student(s) were marked Absent.',
        'absent_count' => $absentCount,
    ]);
} catch (PDOException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    if ($exception->getCode() === '23000') {
        api_json_response(409, ['success' => false, 'message' => 'A conflicting attendance record was detected. Refresh the page and review the session.']);
    }
    api_error_response($exception, 'Close daily attendance session error');
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    api_error_response($exception, 'Close daily attendance session error');
}
