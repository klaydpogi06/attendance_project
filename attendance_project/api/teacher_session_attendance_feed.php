<?php
/** Live attendance feed for the signed-in instructor's own class session. */
declare(strict_types=1);

require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';

api_check_method('POST');
$user = api_require_role('teacher');
$data = api_read_request_data();
api_check_csrf($data);

$sessionId = filter_var($data['session_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$afterId = filter_var($data['after_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($sessionId === false || $sessionId === null || $afterId === false || $afterId === null) {
    api_json_response(422, ['success' => false, 'message' => 'A valid attendance session is required.']);
}

$teacher = teacher_profile((int)$user['user_id']);
if (!$teacher) {
    api_json_response(403, ['success' => false, 'message' => 'Your instructor profile could not be found.']);
}

try {
    $pdo = db();
    $settings = $pdo->query(
        'SELECT timezone_name, school_latitude, school_longitude, max_gps_accuracy_m
         FROM school_settings WHERE setting_id = 1 LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    $timezone = new DateTimeZone((string)($settings['timezone_name'] ?? 'Asia/Manila'));
    $campusLatitude = attendance_numeric_value($settings['school_latitude'] ?? null);
    $campusLongitude = attendance_numeric_value($settings['school_longitude'] ?? null);
    if ($campusLatitude === null || $campusLatitude < -90 || $campusLatitude > 90
        || $campusLongitude === null || $campusLongitude < -180 || $campusLongitude > 180) {
        $campusLatitude = null;
        $campusLongitude = null;
    }
    attendance_finalize_expired_sessions($pdo, new DateTimeImmutable('now', $timezone), (int)$teacher['teacher_id']);

    // Ownership check is performed on every poll. A teacher cannot request
    // another instructor's session by changing the session ID in the browser.
    $sessionQuery = $pdo->prepare(
        "SELECT ses.session_id, ses.session_status, ses.attendance_date,
                sub.subject_code, sub.subject_name, p.program_code,
                sec.section_name, sch.class_name
         FROM attendance_sessions ses
         INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         LEFT JOIN schedules sch ON sch.schedule_id = ses.schedule_id
         LEFT JOIN academic_programs p ON p.program_id = sec.program_id
         WHERE ses.session_id = :session_id
           AND ses.teacher_id = :teacher_id
         LIMIT 1"
    );
    $sessionQuery->execute([
        'session_id' => (int)$sessionId,
        'teacher_id' => (int)$teacher['teacher_id'],
    ]);
    $session = $sessionQuery->fetch(PDO::FETCH_ASSOC);
    if (!$session) {
        api_json_response(404, ['success' => false, 'message' => 'This attendance session was not found in your assigned classes.']);
    }

    $recordsQuery = $pdo->prepare(
        "SELECT att.attendance_id, att.status, att.time_in, att.verification_status,
                att.latitude, att.longitude, att.location_accuracy_m,
                st.student_number, st.first_name, st.middle_name, st.last_name
         FROM attendance att
         INNER JOIN students st ON st.student_id = att.student_id
         WHERE att.session_id = :session_id
         ORDER BY att.attendance_id DESC
         LIMIT 30"
    );
    $recordsQuery->execute(['session_id' => (int)$sessionId]);
    $records = array_reverse($recordsQuery->fetchAll(PDO::FETCH_ASSOC));

    $newQuery = $pdo->prepare(
        "SELECT att.attendance_id, att.status, att.time_in, att.verification_status,
                att.latitude, att.longitude, att.location_accuracy_m,
                st.student_number, st.first_name, st.middle_name, st.last_name
         FROM attendance att
         INNER JOIN students st ON st.student_id = att.student_id
         WHERE att.session_id = :session_id
           AND att.attendance_id > :after_id
         ORDER BY att.attendance_id ASC
         LIMIT 100"
    );
    $newQuery->execute([
        'session_id' => (int)$sessionId,
        'after_id' => (int)$afterId,
    ]);
    $newRecords = $newQuery->fetchAll(PDO::FETCH_ASSOC);

    $countQuery = $pdo->prepare('SELECT COUNT(*) FROM attendance WHERE session_id = :session_id');
    $countQuery->execute(['session_id' => (int)$sessionId]);

    $formatRecord = static function (array $record) use ($campusLatitude, $campusLongitude, $settings): array {
        $latitude = attendance_numeric_value($record['latitude'] ?? null);
        $longitude = attendance_numeric_value($record['longitude'] ?? null);
        if ($latitude === null || $latitude < -90 || $latitude > 90
            || $longitude === null || $longitude < -180 || $longitude > 180) {
            $latitude = null;
            $longitude = null;
        }
        $accuracy = attendance_numeric_value($record['location_accuracy_m'] ?? null);
        $verificationStatus = (string)($record['verification_status'] ?? 'not_required');
        if ($verificationStatus === 'not_required') {
            $locationStatus = 'not_required';
        } elseif ($latitude === null || $longitude === null) {
            $locationStatus = 'location_unavailable';
        } elseif ($verificationStatus === 'manual_override') {
            $locationStatus = 'manual_override';
        } elseif ($verificationStatus === 'verified'
            && $accuracy !== null
            && $accuracy <= (float)($settings['max_gps_accuracy_m'] ?? 0)) {
            $locationStatus = 'gps_verified';
        } else {
            $locationStatus = 'poor_accuracy';
        }
        $campusDistance = $latitude !== null && $longitude !== null
            && $campusLatitude !== null && $campusLongitude !== null
            ? attendance_distance_between_points_m($campusLatitude, $campusLongitude, $latitude, $longitude)
            : null;
        return [
            'attendance_id' => (int)$record['attendance_id'],
            'student_number' => (string)$record['student_number'],
            'student_name' => trim((string)$record['first_name'] . ' ' . (string)($record['middle_name'] ?? '') . ' ' . (string)$record['last_name']),
            'status' => (string)$record['status'],
            'verification_status' => $verificationStatus,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'location_accuracy_m' => $accuracy,
            'campus_distance_m' => $campusDistance,
            'location_status' => $locationStatus,
            'time_in' => $record['time_in'] ? date('g:i:s A', strtotime((string)$record['time_in'])) : '—',
        ];
    };
    foreach ($newRecords as $record) {
        attendance_gps_diagnostic_log('teacher_live_feed_retrieved_attendance', [
            'attendance_id' => (int)$record['attendance_id'],
            'session_id' => (int)$sessionId,
            'latitude' => attendance_numeric_value($record['latitude'] ?? null),
            'longitude' => attendance_numeric_value($record['longitude'] ?? null),
            'accuracy_m' => attendance_numeric_value($record['location_accuracy_m'] ?? null),
            'verification_status' => (string)($record['verification_status'] ?? 'not_required'),
        ]);
    }

    $latestId = 0;
    foreach ($records as $record) {
        $latestId = max($latestId, (int)$record['attendance_id']);
    }

    api_json_response(200, [
        'success' => true,
        'session' => [
            'session_id' => (int)$session['session_id'],
            'session_status' => (string)$session['session_status'],
            'subject' => trim((string)$session['subject_code'] . ' · ' . (string)$session['subject_name']),
            'class_name' => trim((string)($session['class_name'] ?? '') !== '' ? (string)$session['class_name'] : ((string)($session['program_code'] ?? '') . ' / ' . (string)$session['section_name']), ' /'),
        ],
        'total_count' => (int)$countQuery->fetchColumn(),
        'latest_attendance_id' => $latestId,
        'records' => array_map($formatRecord, $records),
        'new_records' => array_map($formatRecord, $newRecords),
    ]);
} catch (Throwable $exception) {
    api_error_response($exception, 'Teacher live attendance feed error');
}
