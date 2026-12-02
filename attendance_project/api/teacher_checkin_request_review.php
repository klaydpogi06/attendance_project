<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/attendance_helpers.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';

api_check_method('POST');
$user = api_require_role('teacher');
$data = api_read_request_data();
api_check_csrf($data);

$requestId = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$decision = (string)($data['decision'] ?? '');
$responseText = trim((string)($data['instructor_response'] ?? ''));
if (!$requestId || !in_array($decision, ['approve', 'reject'], true)) {
    api_json_response(422, ['success' => false, 'message' => 'Choose a valid check-in request and decision.']);
}
if ($responseText === '') {
    $responseText = $decision === 'approve'
        ? 'Instructor verified the student and approved the attendance check-in.'
        : 'Instructor reviewed your location check-in and marked you Absent. The decision is saved for this class session.';
}
if (strlen($responseText) > 500) {
    api_json_response(422, ['success' => false, 'message' => 'Instructor response must not exceed 500 characters.']);
}

$pdo = null;
try {
    $teacher = teacher_profile((int)$user['user_id']);
    if (!$teacher) {
        api_json_response(403, ['success' => false, 'message' => 'Instructor profile not found.']);
    }
    $pdo = db();
    $settings = $pdo->query('SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    $timezone = new DateTimeZone((string)($settings['timezone_name'] ?? 'Asia/Manila'));
    $now = new DateTimeImmutable('now', $timezone);

    $pdo->beginTransaction();
    $requestQuery = $pdo->prepare(
        "SELECT req.*, ses.teacher_id, ses.session_status, ses.session_type,
                ses.late_cutoff_at, ses.attendance_date, ses.schedule_id,
                sch.is_cancelled, ta.assignment_status, st.user_id AS student_user_id
         FROM attendance_checkin_requests req
         INNER JOIN attendance_sessions ses ON ses.session_id = req.session_id
         INNER JOIN schedules sch ON sch.schedule_id = ses.schedule_id
         INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         INNER JOIN students st ON st.student_id = req.student_id
         WHERE req.request_id = :request_id AND ses.teacher_id = :teacher_id
           AND ta.teacher_id = ses.teacher_id
         LIMIT 1 FOR UPDATE"
    );
    $requestQuery->execute([
        'request_id' => (int)$requestId,
        'teacher_id' => (int)$teacher['teacher_id'],
    ]);
    $request = $requestQuery->fetch(PDO::FETCH_ASSOC);
    if (!$request || $request['status'] !== 'pending') {
        $pdo->rollBack();
        api_json_response(404, ['success' => false, 'message' => 'This pending check-in request was not found. It may already have been reviewed.']);
    }
    if ((int)$request['is_cancelled'] === 1 || $request['session_type'] !== 'subject') {
        $pdo->rollBack();
        api_json_response(409, ['success' => false, 'message' => 'This class schedule is cancelled or unavailable.']);
    }

    if ($decision === 'approve') {
        $attemptedAt = new DateTimeImmutable((string)$request['created_at'], $timezone);
        $attendanceStatus = attendance_status_for_time($attemptedAt, $request['late_cutoff_at'] !== null ? (string)$request['late_cutoff_at'] : null);
        $existingQuery = $pdo->prepare(
            'SELECT attendance_id, status FROM attendance
             WHERE session_id = :session_id AND student_id = :student_id
             LIMIT 1 FOR UPDATE'
        );
        $existingQuery->execute([
            'session_id' => (int)$request['session_id'],
            'student_id' => (int)$request['student_id'],
        ]);
        $existing = $existingQuery->fetch(PDO::FETCH_ASSOC);

        if ($existing && in_array($existing['status'], ['present', 'late'], true)) {
            // The student already completed a regular check-in; approve the review
            // request without creating a duplicate attendance record.
            $attendanceId = (int)$existing['attendance_id'];
        } elseif ($existing && $existing['status'] === 'excused') {
            $pdo->rollBack();
            api_json_response(409, ['success' => false, 'message' => 'This student already has an excused attendance record. Review that record before approving this request.']);
        } elseif ($existing) {
            $attendanceId = (int)$existing['attendance_id'];
            $update = $pdo->prepare(
                "UPDATE attendance
                 SET time_in = :time_in, status = :new_status,
                     latitude = :latitude, longitude = :longitude,
                     location_accuracy_m = :accuracy,
                     distance_from_school_m = :distance_m,
                     location_recorded_at = :location_recorded_at,
                     verification_status = 'manual_override',
                     marked_by_user_id = :reviewer_id
                 WHERE attendance_id = :attendance_id AND status = 'absent'"
            );
            $update->execute([
                'time_in' => (string)$request['created_at'],
                'new_status' => $attendanceStatus,
                'latitude' => $request['latitude'],
                'longitude' => $request['longitude'],
                'accuracy' => $request['location_accuracy_m'],
                'distance_m' => $request['distance_from_school_m'],
                'location_recorded_at' => $request['location_recorded_at'],
                'reviewer_id' => (int)$user['user_id'],
                'attendance_id' => $attendanceId,
            ]);
            if ($update->rowCount() > 0) {
                $correction = $pdo->prepare(
                    'INSERT INTO attendance_corrections
                     (attendance_id, changed_by_user_id, previous_status, new_status, reason)
                     VALUES (:attendance_id, :changed_by, \'absent\', :new_status, :reason)'
                );
                $correction->execute([
                    'attendance_id' => $attendanceId,
                    'changed_by' => (int)$user['user_id'],
                    'new_status' => $attendanceStatus,
                    'reason' => 'Instructor approved GPS/location check-in request #' . (int)$requestId . '. ' . $responseText,
                ]);
            }
        } else {
            $insert = $pdo->prepare(
                "INSERT INTO attendance
                 (student_id, session_id, time_in, status, latitude, longitude,
                  location_accuracy_m, distance_from_school_m, location_recorded_at,
                  verification_status, marked_by_user_id)
                 VALUES (:student_id, :session_id, :time_in, :status, :latitude,
                         :longitude, :accuracy, :distance_m, :location_recorded_at,
                         'manual_override', :reviewer_id)"
            );
            $insert->execute([
                'student_id' => (int)$request['student_id'],
                'session_id' => (int)$request['session_id'],
                'time_in' => (string)$request['created_at'],
                'status' => $attendanceStatus,
                'latitude' => $request['latitude'],
                'longitude' => $request['longitude'],
                'accuracy' => $request['location_accuracy_m'],
                'distance_m' => $request['distance_from_school_m'],
                'location_recorded_at' => $request['location_recorded_at'],
                'reviewer_id' => (int)$user['user_id'],
            ]);
            $attendanceId = (int)$pdo->lastInsertId();
        }

        $newRequestStatus = 'approved';
        $message = 'Check-in request approved. Attendance is recorded as ' . strtoupper($attendanceStatus) . ' with instructor override.';
        api_write_audit_log(
            $pdo,
            (int)$user['user_id'],
            'checkin_request_approved',
            'attendance',
            $attendanceId,
            'Approved student check-in request #' . (int)$requestId . ' as ' . $attendanceStatus . ' (manual override).'
        );
    } else {
        // Rejecting a GPS/location review is the instructor's final decision that
        // this student did not qualify for a check-in. Persist an ABSENT row so
        // reports include the decision and the student portal can lock the action.
        $existingQuery = $pdo->prepare(
            'SELECT attendance_id, status FROM attendance
             WHERE session_id = :session_id AND student_id = :student_id
             LIMIT 1 FOR UPDATE'
        );
        $existingQuery->execute([
            'session_id' => (int)$request['session_id'],
            'student_id' => (int)$request['student_id'],
        ]);
        $existing = $existingQuery->fetch(PDO::FETCH_ASSOC);
        $attendanceId = null;
        $finalStatus = $existing ? (string)$existing['status'] : 'absent';

        // Never overwrite a previously completed Present/Late or Excused record.
        if (in_array($finalStatus, ['present', 'late', 'excused'], true)) {
            $message = 'The GPS check-in request was rejected. The existing ' . strtoupper($finalStatus) . ' attendance record was preserved.';
        } elseif ($existing) {
            $attendanceId = (int)$existing['attendance_id'];
            $markAbsent = $pdo->prepare(
                "UPDATE attendance
                 SET status = 'absent', time_in = NULL,
                     latitude = COALESCE(latitude, :latitude),
                     longitude = COALESCE(longitude, :longitude),
                     location_accuracy_m = COALESCE(location_accuracy_m, :accuracy),
                     distance_from_school_m = COALESCE(distance_from_school_m, :distance_m),
                     location_recorded_at = COALESCE(location_recorded_at, :location_recorded_at),
                     verification_status = 'manual_override',
                     marked_by_user_id = :reviewer_id
                 WHERE attendance_id = :attendance_id AND status = 'absent'"
            );
            $markAbsent->execute([
                'latitude' => $request['latitude'],
                'longitude' => $request['longitude'],
                'accuracy' => $request['location_accuracy_m'],
                'distance_m' => $request['distance_from_school_m'],
                'location_recorded_at' => $request['location_recorded_at'],
                'reviewer_id' => (int)$user['user_id'],
                'attendance_id' => $attendanceId,
            ]);
            $message = 'The student has been marked ABSENT. The decision is saved and their check-in is now locked for this class session.';
        } else {
            $insertAbsent = $pdo->prepare(
                "INSERT INTO attendance
                 (student_id, session_id, time_in, status, latitude, longitude,
                  location_accuracy_m, distance_from_school_m, location_recorded_at,
                  verification_status, marked_by_user_id)
                 VALUES (:student_id, :session_id, NULL, 'absent', :latitude, :longitude,
                         :accuracy, :distance_m, :location_recorded_at,
                         'manual_override', :reviewer_id)"
            );
            $insertAbsent->execute([
                'student_id' => (int)$request['student_id'],
                'session_id' => (int)$request['session_id'],
                'latitude' => $request['latitude'],
                'longitude' => $request['longitude'],
                'accuracy' => $request['location_accuracy_m'],
                'distance_m' => $request['distance_from_school_m'],
                'location_recorded_at' => $request['location_recorded_at'],
                'reviewer_id' => (int)$user['user_id'],
            ]);
            $attendanceId = (int)$pdo->lastInsertId();
            $message = 'The student has been marked ABSENT. The decision is saved and their check-in is now locked for this class session.';
        }

        $newRequestStatus = 'rejected';
        api_write_audit_log(
            $pdo,
            (int)$user['user_id'],
            'checkin_request_rejected',
            $attendanceId ? 'attendance' : 'attendance_checkin_requests',
            $attendanceId ?: (int)$requestId,
            'Rejected check-in request #' . (int)$requestId . '; final attendance status: ' . strtoupper($finalStatus) . '. ' . $responseText
        );
    }

    $updateRequest = $pdo->prepare(
        'UPDATE attendance_checkin_requests
         SET status = :status, instructor_response = :response,
             reviewed_by_user_id = :reviewer_id, reviewed_at = :reviewed_at
         WHERE request_id = :request_id AND status = \'pending\''
    );
    $updateRequest->execute([
        'status' => $newRequestStatus,
        'response' => $responseText,
        'reviewer_id' => (int)$user['user_id'],
        'reviewed_at' => $now->format('Y-m-d H:i:s'),
        'request_id' => (int)$requestId,
    ]);
    $noticeType = $newRequestStatus === 'approved' ? 'approved' : 'rejected';
    $noticeTitle = $noticeType === 'approved' ? 'Attendance review approved' : 'Attendance review completed';
    $noticeMessage = $noticeType === 'approved'
        ? 'Your instructor approved your location check-in. ' . $message
        : 'Your instructor reviewed your location check-in. ' . $message;
    $notifyStudent = $pdo->prepare(
        'INSERT INTO attendance_checkin_notifications
            (request_id, recipient_user_id, notification_type, title, message)
         VALUES (:request_id, :recipient_user_id, :notification_type, :title, :message)
         ON DUPLICATE KEY UPDATE title = VALUES(title), message = VALUES(message),
            is_read = 0, read_at = NULL, created_at = NOW()'
    );
    $notifyStudent->execute([
        'request_id' => (int)$requestId,
        'recipient_user_id' => (int)$request['student_user_id'],
        'notification_type' => $noticeType,
        'title' => $noticeTitle,
        'message' => $noticeMessage,
    ]);
    $pdo->commit();
    api_json_response(200, ['success' => true, 'message' => $message, 'status' => $newRequestStatus]);
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    api_error_response($exception, 'Instructor check-in request review error');
}
