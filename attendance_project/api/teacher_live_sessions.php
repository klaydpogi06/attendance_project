<?php
/** Lists open attendance sessions owned by the signed-in instructor. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';

api_check_method('POST');
$user = api_require_role('teacher');
$data = api_read_request_data();
api_check_csrf($data);
$teacher = teacher_profile((int)$user['user_id']);
if (!$teacher) api_json_response(403, ['success'=>false, 'message'=>'Instructor profile not found.']);

try {
    $pdo = db();
    $query = $pdo->prepare(
        "SELECT ses.session_id, sch.class_name, sub.subject_code, sub.subject_name,
                p.program_code, p.program_name, gl.sort_order AS year_level_order,
                sec.section_name, COUNT(att.attendance_id) AS attendance_count
         FROM attendance_sessions ses
         INNER JOIN schedules sch ON sch.schedule_id = ses.schedule_id
         INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id
         LEFT JOIN attendance att ON att.session_id = ses.session_id
         WHERE ses.teacher_id = :teacher_id
           AND ta.assignment_status = 'active'
           AND ses.session_type = 'subject'
           AND ses.attendance_date = CURDATE()
           AND ses.session_status = 'open'
           AND ses.session_expires_at > NOW()
           AND sch.is_cancelled = 0
         GROUP BY ses.session_id, sch.class_name, sub.subject_code, sub.subject_name,
                  p.program_code, p.program_name, gl.sort_order, sec.section_name
         ORDER BY ses.start_time DESC"
    );
    $query->execute(['teacher_id'=>(int)$teacher['teacher_id']]);
    $yearLabels = [1=>'First Year',2=>'Second Year',3=>'Third Year',4=>'Fourth Year'];
    $sessions = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sessions[] = [
            'session_id' => (int)$row['session_id'],
            'class_name' => (string)$row['class_name'],
            'subject' => trim((string)$row['subject_code'].' · '.(string)$row['subject_name']),
            'course' => (string)$row['program_name'],
            'course_code' => (string)$row['program_code'],
            'year_level' => $yearLabels[(int)$row['year_level_order']] ?? 'Year not set',
            'section' => (string)$row['section_name'],
            'attendance_count' => (int)$row['attendance_count'],
        ];
    }
    api_json_response(200, ['success'=>true, 'sessions'=>$sessions]);
} catch (Throwable $exception) {
    api_error_response($exception, 'Instructor active attendance sessions error');
}
