<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';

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
    $settings = $pdo->query(
        'SELECT school_latitude, school_longitude, allowed_radius_m, max_gps_accuracy_m
         FROM school_settings WHERE setting_id = 1 LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    $campusLatitude = attendance_numeric_value($settings['school_latitude'] ?? null);
    $campusLongitude = attendance_numeric_value($settings['school_longitude'] ?? null);
    $campusLocation = $campusLatitude !== null && $campusLatitude >= -90 && $campusLatitude <= 90
        && $campusLongitude !== null && $campusLongitude >= -180 && $campusLongitude <= 180
        ? ['latitude' => $campusLatitude, 'longitude' => $campusLongitude]
        : null;
    $campusRadius = max(1, (int)($settings['allowed_radius_m'] ?? 0));
    $query = $pdo->prepare(
        "SELECT req.request_id, req.request_reason, req.distance_from_school_m,
                req.latitude, req.longitude, req.location_accuracy_m, req.location_recorded_at,
                req.created_at, req.status,
                ses.session_id, ses.session_status,
                st.student_number, st.first_name, st.middle_name, st.last_name,
                sch.class_name, sub.subject_code, sub.subject_name,
                p.program_name, gl.sort_order AS year_level_order, sec.section_name
         FROM attendance_checkin_requests req
         INNER JOIN attendance_sessions ses ON ses.session_id = req.session_id
         INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         INNER JOIN students st ON st.student_id = req.student_id
         INNER JOIN schedules sch ON sch.schedule_id = ses.schedule_id
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id
         WHERE ses.teacher_id = :teacher_id
           AND req.status = 'pending'
         ORDER BY req.created_at ASC
         LIMIT 100"
    );
    $query->execute(['teacher_id' => (int)$teacher['teacher_id']]);
    $yearLabels = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year', 4 => 'Fourth Year'];
    $requests = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $latitude = attendance_numeric_value($row['latitude'] ?? null);
        $longitude = attendance_numeric_value($row['longitude'] ?? null);
        if ($latitude === null || $latitude < -90 || $latitude > 90
            || $longitude === null || $longitude < -180 || $longitude > 180) {
            $latitude = null;
            $longitude = null;
        }
        $accuracy = attendance_numeric_value($row['location_accuracy_m'] ?? null);
        $campusDistance = $campusLocation !== null && $latitude !== null && $longitude !== null
            ? attendance_distance_between_points_m(
                $campusLocation['latitude'],
                $campusLocation['longitude'],
                $latitude,
                $longitude
            )
            : null;
        if ($latitude === null || $longitude === null) {
            $locationStatus = 'location_unavailable';
        } elseif ((string)$row['request_reason'] === 'low_accuracy'
            || $accuracy === null
            || $accuracy > (float)($settings['max_gps_accuracy_m'] ?? 0)) {
            $locationStatus = 'poor_accuracy';
        } elseif ((string)$row['request_reason'] === 'outside_radius') {
            $locationStatus = 'outside_boundary';
        } else {
            $locationStatus = 'gps_available';
        }
        $requests[] = [
            'request_id' => (int)$row['request_id'],
            'session_id' => (int)$row['session_id'],
            'session_status' => (string)$row['session_status'],
            'student_number' => (string)$row['student_number'],
            'student_name' => trim((string)$row['first_name'] . ' ' . (string)($row['middle_name'] ?? '') . ' ' . (string)$row['last_name']),
            'class_name' => (string)$row['class_name'],
            'subject' => trim((string)$row['subject_code'] . ' · ' . (string)$row['subject_name']),
            'course' => (string)$row['program_name'],
            'year_level' => $yearLabels[(int)$row['year_level_order']] ?? 'Year not set',
            'section' => (string)$row['section_name'],
            'reason' => (string)$row['request_reason'],
            'latitude' => $latitude,
            'longitude' => $longitude,
            'distance_m' => $row['distance_from_school_m'] !== null ? (float)$row['distance_from_school_m'] : null,
            'campus_distance_m' => $campusDistance,
            'location_recorded_at' => $row['location_recorded_at'] !== null
                ? date('M j, Y g:i:s A', strtotime((string)$row['location_recorded_at']))
                : null,
            'accuracy_m' => $accuracy,
            'location_status' => $locationStatus,
            'created_at' => date('M j, Y g:i A', strtotime((string)$row['created_at'])),
        ];
    }
    api_json_response(200, [
        'success' => true,
        'campus_location' => $campusLocation,
        'campus_radius_m' => $campusRadius,
        'requests' => $requests,
    ]);
} catch (Throwable $exception) {
    api_error_response($exception, 'Instructor check-in request feed error');
}
