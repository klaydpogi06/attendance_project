<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/attendance_helpers.php';
require_once __DIR__ . '/../includes/student_helpers.php';

api_check_method('POST');
$user = api_require_role('student');
$data = api_read_request_data();
api_check_csrf($data);
$sessionId = filter_var($data['session_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$sessionId) {
    api_json_response(422, ['success' => false, 'message' => 'Choose a valid class attendance session.']);
}
$student = student_profile((int)$user['user_id']);
if (!$student || ($student['enrollment_status'] ?? '') !== 'enrolled') {
    api_json_response(403, ['success' => false, 'message' => 'Your student enrollment is not active.']);
}

$pdo = null;
try {
    $pdo = db();
    $settings = $pdo->query(
        'SELECT timezone_name, school_latitude, school_longitude, allowed_radius_m,
                max_gps_accuracy_m, gps_required
         FROM school_settings WHERE setting_id = 1 LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!$settings) {
        api_json_response(500, ['success' => false, 'message' => 'Campus settings are not available. Ask your administrator to configure School Settings before checking in.']);
    }
    $timezone = new DateTimeZone((string)($settings['timezone_name'] ?: 'Asia/Manila'));
    $now = new DateTimeImmutable('now', $timezone);
    // A student action also sweeps any timed-out sessions so the selected attendance
    // deadline is enforced even when the instructor page is not open.
    attendance_finalize_expired_sessions($pdo, $now);
    $today = $now->format('Y-m-d');

    $pdo->beginTransaction();
    $sessionQuery = $pdo->prepare(
        "SELECT ses.session_id, ses.assignment_id, ses.teacher_id, ses.schedule_id,
                ses.attendance_date, ses.start_time, ses.late_cutoff_at,
                ses.session_expires_at, ses.session_status,
                sch.class_name, sch.is_cancelled, ta.section_id, ta.assignment_status,
                sub.subject_code, sub.subject_name, sec.section_name,
                p.program_code, p.program_name, gl.grade_name
         FROM attendance_sessions ses
         INNER JOIN schedules sch ON sch.schedule_id = ses.schedule_id
         INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id
         WHERE ses.session_id = :session_id AND ses.session_type = 'subject'
         LIMIT 1 FOR UPDATE"
    );
    $sessionQuery->execute(['session_id' => (int)$sessionId]);
    $session = $sessionQuery->fetch(PDO::FETCH_ASSOC);

    if (!$session) {
        $pdo->rollBack();
        api_json_response(404, ['success' => false, 'message' => 'This class attendance is not available.']);
    }
    if ((int)$session['is_cancelled'] === 1) {
        $pdo->rollBack();
        api_json_response(410, ['success' => false, 'message' => 'This class schedule has been cancelled.']);
    }
    if ($session['session_status'] !== 'open'
        || (string)$session['attendance_date'] !== $today
        || new DateTimeImmutable((string)$session['session_expires_at'], $timezone) <= $now) {
        $pdo->rollBack();
        api_json_response(410, ['success' => false, 'message' => 'Your instructor has not started this class, or the attendance window has ended.']);
    }
    if (new DateTimeImmutable((string)$session['start_time'], $timezone) > $now) {
        $pdo->rollBack();
        api_json_response(409, ['success' => false, 'message' => 'The class attendance session has not started yet.']);
    }
    if ($session['assignment_status'] !== 'active') {
        $pdo->rollBack();
        api_json_response(403, ['success' => false, 'message' => 'This class assignment is inactive.']);
    }

    $enrollmentQuery = $pdo->prepare(
        'SELECT enrollment_id
         FROM student_section_enrollments
         WHERE student_id = :student_id
           AND section_id = :section_id
           AND active_student_id = :active_student_id
           AND start_date <= :start_date
           AND (end_date IS NULL OR end_date >= :end_date)
         LIMIT 1 FOR UPDATE'
    );
    $studentId = (int)$student['student_id'];
    $enrollmentQuery->execute([
        'student_id' => $studentId,
        'section_id' => (int)$session['section_id'],
        'active_student_id' => $studentId,
        'start_date' => $today,
        'end_date' => $today,
    ]);
    if (!$enrollmentQuery->fetch()) {
        $pdo->rollBack();
        api_json_response(403, ['success' => false, 'message' => 'You are not enrolled in this class section.']);
    }

    $existingAttendanceQuery = $pdo->prepare(
        'SELECT attendance_id, status, time_in, marked_by_user_id,
                latitude, longitude, location_accuracy_m, verification_status
         FROM attendance
         WHERE student_id = :student_id AND session_id = :session_id
         LIMIT 1 FOR UPDATE'
    );
    $existingAttendanceQuery->execute(['student_id' => $studentId, 'session_id' => (int)$sessionId]);
    $existingAttendance = $existingAttendanceQuery->fetch(PDO::FETCH_ASSOC);
    if ($existingAttendance) {
        $pdo->rollBack();
        $existingStatus = (string)$existingAttendance['status'];
        $existingAccuracy = attendance_numeric_value($existingAttendance['location_accuracy_m'] ?? null);
        $existingLocationStatus = match ((string)($existingAttendance['verification_status'] ?? 'not_required')) {
            'verified' => 'gps_verified',
            'manual_override' => 'manual_override',
            default => 'not_required',
        };
        $existingLatitude = attendance_numeric_value($existingAttendance['latitude'] ?? null);
        $existingLongitude = attendance_numeric_value($existingAttendance['longitude'] ?? null);
        if ($existingLatitude === null || $existingLatitude < -90 || $existingLatitude > 90
            || $existingLongitude === null || $existingLongitude < -180 || $existingLongitude > 180) {
            $existingLatitude = null;
            $existingLongitude = null;
        }
        api_json_response(409, [
            'success' => false,
            'already_recorded' => true,
            'message' => 'Your attendance for this class is already recorded as ' . strtoupper($existingStatus) . '. This one-time check-in cannot be submitted again.',
            'attendance' => [
                'status' => $existingStatus,
                'time_in' => $existingAttendance['time_in'] ? date('g:i:s A', strtotime((string)$existingAttendance['time_in'])) : '—',
                'attendance_marked_by_teacher' => !empty($existingAttendance['marked_by_user_id']),
            ],
            'location' => [
                'latitude' => $existingLatitude,
                'longitude' => $existingLongitude,
                'accuracy_m' => $existingAccuracy,
                'status' => $existingLocationStatus,
            ],
        ]);
    }

    $pendingRequestQuery = $pdo->prepare(
        "SELECT request_id
         FROM attendance_checkin_requests
         WHERE student_id = :student_id AND session_id = :session_id AND status = 'pending'
         LIMIT 1 FOR UPDATE"
    );
    $pendingRequestQuery->execute(['student_id' => $studentId, 'session_id' => (int)$sessionId]);
    if ($pendingRequestQuery->fetchColumn()) {
        $pdo->rollBack();
        api_json_response(409, [
            'success' => false,
            'review_required' => true,
            'message' => 'Your attendance is already under inspection. Wait for your instructor to review it.',
        ]);
    }

    $latitude = attendance_numeric_value($data['latitude'] ?? null);
    $longitude = attendance_numeric_value($data['longitude'] ?? null);
    $accuracy = attendance_numeric_value($data['accuracy'] ?? null);
    $positionTimestamp = attendance_numeric_value($data['position_timestamp'] ?? null);
    $locationRecordedAt = $now;
    $clientLocationStatus = $data['location_status'] ?? null;
    if (!is_string($clientLocationStatus)
        || !in_array($clientLocationStatus, ['acquired', 'permission_denied', 'position_unavailable', 'timeout', 'unsupported', 'invalid_fix', 'not_required'], true)) {
        $clientLocationStatus = null;
    }
    $locationErrorCode = filter_var($data['location_error_code'] ?? null, FILTER_VALIDATE_INT);
    if ($locationErrorCode === false || !in_array($locationErrorCode, [1, 2, 3], true)) {
        $locationErrorCode = null;
    }
    attendance_gps_diagnostic_log('browser_payload_received', [
        'session_id' => (int)$session['session_id'],
        'student_id' => $studentId,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'accuracy_m' => $accuracy,
        'position_timestamp' => $positionTimestamp,
        'acquisition_status' => $clientLocationStatus,
        'geolocation_error_code' => $locationErrorCode,
    ]);

    $buildLocationPayload = static function (?array $record, string $status, ?string $acquisitionStatus = null): array {
        $savedLatitude = attendance_numeric_value($record['latitude'] ?? null);
        $savedLongitude = attendance_numeric_value($record['longitude'] ?? null);
        if ($savedLatitude === null || $savedLatitude < -90 || $savedLatitude > 90
            || $savedLongitude === null || $savedLongitude < -180 || $savedLongitude > 180) {
            $savedLatitude = null;
            $savedLongitude = null;
        }
        return [
            'latitude' => $savedLatitude,
            'longitude' => $savedLongitude,
            'accuracy_m' => attendance_numeric_value($record['location_accuracy_m'] ?? null),
            'status' => $status,
            'acquisition_status' => $acquisitionStatus,
        ];
    };
    $gpsRequired = (int)$settings['gps_required'] === 1;
    $verificationStatus = 'not_required';
    $distance = null;
    if ($gpsRequired && $positionTimestamp !== null) {
        $timestampSeconds = $positionTimestamp / 1000;
        if (!is_finite($timestampSeconds) || abs($timestampSeconds - (float)$now->format('U')) > 300) {
            $pdo->rollBack();
            api_json_response(422, ['success' => false, 'message' => 'The GPS reading timestamp is invalid or too old. Turn location services on and try again.']);
        }
        $locationRecordedAt = (new DateTimeImmutable('@' . (string)(int)floor($timestampSeconds)))->setTimezone($timezone);
    }

    // Keep out-of-radius and low-accuracy fixes under instructor review instead
    // of marking them Present from a client-side location result.
    $requestInstructorReview = static function (string $reason, ?float $lat, ?float $lon, ?float $acc, ?float $metersAway) use (
        $pdo, $session, $studentId, $user, $now, $locationRecordedAt, $positionTimestamp, $clientLocationStatus,
        $locationErrorCode, $buildLocationPayload
    ): never {
        $request = $pdo->prepare(
            "INSERT INTO attendance_checkin_requests
                (session_id, student_id, latitude, longitude, location_accuracy_m,
                 distance_from_school_m, location_recorded_at, request_reason, status, created_at)
             VALUES
                (:session_id, :student_id, :latitude, :longitude, :accuracy,
                 :distance_m, :location_recorded_at, :reason, 'pending', :created_at)
             ON DUPLICATE KEY UPDATE
                latitude = VALUES(latitude), longitude = VALUES(longitude),
                location_accuracy_m = VALUES(location_accuracy_m),
                distance_from_school_m = VALUES(distance_from_school_m),
                location_recorded_at = VALUES(location_recorded_at),
                request_reason = VALUES(request_reason), status = 'pending',
                instructor_response = NULL, reviewed_by_user_id = NULL,
                reviewed_at = NULL, created_at = VALUES(created_at)"
        );
        $request->execute([
            'session_id' => (int)$session['session_id'],
            'student_id' => $studentId,
            'latitude' => $lat,
            'longitude' => $lon,
            'accuracy' => $acc,
            'distance_m' => $metersAway,
            'location_recorded_at' => $lat !== null && $lon !== null ? $locationRecordedAt->format('Y-m-d H:i:s') : null,
            'reason' => $reason,
            'created_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $idQuery = $pdo->prepare(
            'SELECT request_id, latitude, longitude, location_accuracy_m, location_recorded_at
             FROM attendance_checkin_requests
             WHERE session_id = :session_id AND student_id = :student_id LIMIT 1'
        );
        $idQuery->execute(['session_id' => (int)$session['session_id'], 'student_id' => $studentId]);
        $savedRequest = $idQuery->fetch(PDO::FETCH_ASSOC);
        if (!$savedRequest) {
            throw new RuntimeException('The saved GPS review request could not be read back.');
        }
        $requestId = (int)$savedRequest['request_id'];
        $locationStatus = match ($reason) {
            'low_accuracy' => 'poor_accuracy',
            'outside_radius' => 'outside_boundary',
            default => 'location_unavailable',
        };
        $savedLocation = $buildLocationPayload($savedRequest, $locationStatus, $clientLocationStatus);
        api_write_audit_log(
            $pdo,
            (int)$user['user_id'],
            'checkin_review_requested',
            'attendance_checkin_requests',
            $requestId,
            'Student requested instructor review for class ' . (string)$session['class_name'] . '; reason: ' . $reason . '.'
        );
        $pdo->commit();
        attendance_gps_diagnostic_log('database_saved_request', [
            'request_id' => $requestId,
            'session_id' => (int)$session['session_id'],
            'latitude' => $savedLocation['latitude'],
            'longitude' => $savedLocation['longitude'],
            'accuracy_m' => $savedLocation['accuracy_m'],
            'status' => $locationStatus,
            'acquisition_status' => $clientLocationStatus,
            'geolocation_error_code' => $locationErrorCode,
            'position_timestamp' => $positionTimestamp,
        ]);
        $reasonMessage = match ($reason) {
            'outside_radius' => 'Your location is outside the campus area. Your attendance is now under inspection.',
            'low_accuracy' => 'Your location accuracy is not sufficient for automatic verification. Your attendance is now under inspection.',
            default => 'Your device could not provide a usable GPS location.',
        };
        api_json_response(202, [
            'success' => true,
            'review_required' => true,
            'request_id' => $requestId,
            'message' => $reasonMessage,
            'distance_m' => $metersAway !== null ? round($metersAway, 1) : null,
            'location' => $savedLocation,
        ]);
    };

    if ($gpsRequired) {
        $campusLatitude = attendance_numeric_value($settings['school_latitude'] ?? null);
        $campusLongitude = attendance_numeric_value($settings['school_longitude'] ?? null);
        $campusRadius = filter_var($settings['allowed_radius_m'] ?? null, FILTER_VALIDATE_INT);
        if ($campusLatitude === null || $campusLatitude < -90 || $campusLatitude > 90
            || $campusLongitude === null || $campusLongitude < -180 || $campusLongitude > 180
            || $campusRadius === false || $campusRadius < 1) {
            $pdo->rollBack();
            api_json_response(503, ['success' => false, 'message' => 'Campus coordinates and a valid geofence radius are required. Ask the administrator to configure School Settings before checking in.']);
        }
        $requestReason = (string)($data['request_reason'] ?? '');
        if ($requestReason === 'location_unavailable' || $latitude === null || $longitude === null || $accuracy === null) {
            $pdo->rollBack();
            api_json_response(422, ['success' => false, 'message' => 'Location access is required to mark attendance. Enable location services, allow access in your browser, and try again.']);
        }
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180
            || $accuracy <= 0 || $accuracy > 999999.99) {
            $pdo->rollBack();
            api_json_response(422, ['success' => false, 'message' => 'The device returned invalid GPS coordinates. Turn location services on and retry.']);
        }
        if ($positionTimestamp === null) {
            $pdo->rollBack();
            api_json_response(422, ['success' => false, 'message' => 'The device did not return a valid location timestamp. Try again.']);
        }
        $distance = attendance_distance_between_points_m($campusLatitude, $campusLongitude, $latitude, $longitude);
        $maxAccuracy = (float)$settings['max_gps_accuracy_m'];
        if ($accuracy > $maxAccuracy) {
            $requestInstructorReview('low_accuracy', $latitude, $longitude, $accuracy, $distance);
        }
        if ($distance > $campusRadius) {
            $requestInstructorReview('outside_radius', $latitude, $longitude, $accuracy, $distance);
        }
        $verificationStatus = 'verified';
    }

    $status = attendance_status_for_time($now, $session['late_cutoff_at'] !== null ? (string)$session['late_cutoff_at'] : null);
    $timeIn = $now->format('Y-m-d H:i:s');
    $insertAttendance = $pdo->prepare(
        'INSERT INTO attendance
            (student_id, session_id, time_in, status, latitude, longitude,
             location_accuracy_m, distance_from_school_m, location_recorded_at,
             verification_status, marked_by_user_id)
         VALUES
            (:student_id, :session_id, :time_in, :status, :latitude, :longitude,
             :accuracy, :distance_m, :location_recorded_at, :verification_status, NULL)'
    );
    $insertAttendance->execute([
        'student_id' => $studentId,
        'session_id' => (int)$session['session_id'],
        'time_in' => $timeIn,
        'status' => $status,
        'latitude' => $gpsRequired ? $latitude : null,
        'longitude' => $gpsRequired ? $longitude : null,
        'accuracy' => $gpsRequired ? $accuracy : null,
        'distance_m' => $gpsRequired ? $distance : null,
        'location_recorded_at' => $gpsRequired ? $locationRecordedAt->format('Y-m-d H:i:s') : null,
        'verification_status' => $verificationStatus,
    ]);
    $attendanceId = (int)$pdo->lastInsertId();
    $savedAttendanceQuery = $pdo->prepare(
        'SELECT latitude, longitude, location_accuracy_m, verification_status
         FROM attendance WHERE attendance_id = :attendance_id LIMIT 1'
    );
    $savedAttendanceQuery->execute(['attendance_id' => $attendanceId]);
    $savedAttendance = $savedAttendanceQuery->fetch(PDO::FETCH_ASSOC);
    if (!$savedAttendance) {
        throw new RuntimeException('The saved attendance GPS coordinates could not be read back.');
    }
    $savedLatitude = attendance_numeric_value($savedAttendance['latitude'] ?? null);
    $savedLongitude = attendance_numeric_value($savedAttendance['longitude'] ?? null);
    $savedAccuracy = attendance_numeric_value($savedAttendance['location_accuracy_m'] ?? null);
    $savedLocationStatus = $gpsRequired ? 'gps_verified' : 'not_required';
    $savedLocation = $buildLocationPayload($savedAttendance, $savedLocationStatus, $clientLocationStatus);
    api_write_audit_log(
        $pdo,
        (int)$user['user_id'],
        'student_marked_present',
        'attendance',
        $attendanceId,
        'Student marked ' . $status . ' for ' . $session['class_name'] . ' / ' . $session['subject_name'] . '.'
    );
    $pdo->commit();
    attendance_gps_diagnostic_log('database_saved_attendance', [
        'attendance_id' => $attendanceId,
        'session_id' => (int)$session['session_id'],
        'student_id' => $studentId,
        'latitude' => $savedLatitude,
        'longitude' => $savedLongitude,
        'accuracy_m' => $savedAccuracy,
        'verification_status' => (string)$savedAttendance['verification_status'],
        'position_timestamp' => $positionTimestamp,
    ]);

    api_json_response(201, [
        'success' => true,
        'message' => $status === 'late'
            ? 'Your attendance has been recorded as Late.'
            : 'Your attendance has been successfully recorded as Present.',
        'attendance' => ['status' => $status, 'time_in' => $now->format('g:i:s A')],
        'location' => $savedLocation,
        'class' => [
            'class_name' => $session['class_name'],
            'subject' => $session['subject_code'] . ' · ' . $session['subject_name'],
            'program' => $session['program_name'],
            'year_level' => $session['grade_name'],
            'section' => $session['section_name'],
        ],
    ]);
} catch (PDOException $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($exception->getCode() === '23000') {
        $existingQuery = $pdo instanceof PDO ? $pdo->prepare('SELECT status,time_in,marked_by_user_id FROM attendance WHERE student_id=:duplicate_student_id AND session_id=:duplicate_session_id LIMIT 1') : null;
        if ($existingQuery) {
            $existingQuery->execute(['duplicate_student_id' => (int)$student['student_id'], 'duplicate_session_id' => (int)$sessionId]);
            $duplicateRecord = $existingQuery->fetch(PDO::FETCH_ASSOC);
            if ($duplicateRecord) {
                api_json_response(409, [
                    'success' => false,
                    'already_recorded' => true,
                    'message' => 'Your attendance for this class is already recorded. This one-time check-in cannot be submitted again.',
                    'attendance' => [
                        'status' => (string)$duplicateRecord['status'],
                        'time_in' => $duplicateRecord['time_in'] ? date('g:i:s A', strtotime((string)$duplicateRecord['time_in'])) : '—',
                        'attendance_marked_by_teacher' => !empty($duplicateRecord['marked_by_user_id']),
                    ],
                ]);
            }
        }
        api_json_response(409, ['success' => false, 'message' => 'This class check-in has already been submitted. Refresh your notifications to see the saved status.']);
    }
    api_error_response($exception, 'Student schedule attendance database error');
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    api_error_response($exception, 'Student schedule attendance error');
}
