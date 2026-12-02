<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/report_helpers.php';
$teacher = teacher_profile((int)$user['user_id']);
if (!$teacher) {
    http_response_code(403);
    exit('Instructor profile not found. Contact the administrator.');
}
$teacherId = (int)$teacher['teacher_id'];
$filters = report_parse_filters($_GET);
$filterError = $filters['error'];
$parts = report_query_parts($filters, $teacherId);
if (($_GET['format'] ?? '') === 'csv' && $filterError === '') {
    report_send_csv($parts, 'teacher-attendance-report-' . date('Ymd-His') . '.csv');
}
$summary = ['present'=>0,'late'=>0,'absent'=>0,'excused'=>0,'total'=>0,'percentage'=>0.0];
$rows = [];
$moreRows = false;
if ($filterError === '') {
    $summary = report_fetch_summary($parts);
    $fetched = report_fetch_rows($parts, 501);
    $moreRows = count($fetched) > 500;
    $rows = array_slice($fetched, 0, 500);
}
$baseParams = ['teacher_id' => $teacherId];
$programsQuery = db()->prepare("SELECT DISTINCT p.program_id, p.program_code, p.program_name FROM teacher_assignments ta INNER JOIN sections sec ON sec.section_id=ta.section_id INNER JOIN academic_programs p ON p.program_id=sec.program_id AND p.is_active=1 INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id WHERE ta.teacher_id=:teacher_id AND ta.assignment_status='active' ORDER BY FIELD(p.program_code,'IT','CS','BSBA','HM')");
$programsQuery->execute($baseParams); $programs = $programsQuery->fetchAll();
$sectionsQuery = db()->prepare("SELECT DISTINCT sec.section_id, sec.section_name, gl.grade_name, COALESCE(p.program_code, gl.grade_name) AS program_code, COALESCE(p.program_name, gl.grade_name) AS program_name FROM teacher_assignments ta INNER JOIN sections sec ON sec.section_id=ta.section_id INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id INNER JOIN academic_programs p ON p.program_id=sec.program_id AND p.is_active=1 WHERE ta.teacher_id=:teacher_id AND ta.assignment_status='active' ORDER BY COALESCE(p.program_code, gl.grade_name), sec.section_name");
$sectionsQuery->execute($baseParams); $sections = $sectionsQuery->fetchAll();
$subjectsQuery = db()->prepare("SELECT DISTINCT sub.subject_id, sub.subject_code, sub.subject_name FROM teacher_assignments ta INNER JOIN subjects sub ON sub.subject_id=ta.subject_id WHERE ta.teacher_id=:teacher_id AND ta.assignment_status='active' ORDER BY sub.subject_name");
$subjectsQuery->execute($baseParams); $subjects = $subjectsQuery->fetchAll();
$teachers = [];
$pageTitle = 'My Attendance Reports';
require __DIR__ . '/../includes/header.php';
$teacherActive = 'reports';
require __DIR__ . '/../includes/teacher_nav.php';
$reportRole = 'teacher';
require __DIR__ . '/../includes/reports_view.php';
require __DIR__ . '/../includes/footer.php';
