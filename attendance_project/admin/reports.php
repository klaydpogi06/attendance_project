<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/report_helpers.php';

$filters = report_parse_filters($_GET);
$filterError = $filters['error'];
$parts = report_query_parts($filters, null);
if (($_GET['format'] ?? '') === 'csv' && $filterError === '') {
    report_send_csv($parts, 'school-attendance-report-' . date('Ymd-His') . '.csv');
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
$programs = db()->query('SELECT program_id, program_code, program_name FROM academic_programs WHERE is_active = 1 ORDER BY program_id')->fetchAll();
$sections = db()->query('SELECT sec.section_id, sec.section_name, gl.grade_name, COALESCE(p.program_code, gl.grade_name) AS program_code, COALESCE(p.program_name, gl.grade_name) AS program_name FROM sections sec INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id LEFT JOIN academic_programs p ON p.program_id = sec.program_id ORDER BY COALESCE(p.program_code, gl.grade_name), sec.section_name')->fetchAll();
$subjects = db()->query('SELECT subject_id, subject_code, subject_name FROM subjects ORDER BY subject_name')->fetchAll();
$teachers = db()->query("SELECT tch.teacher_id, CONCAT_WS(' ', tch.first_name, tch.last_name) AS teacher_name FROM teachers tch INNER JOIN users u ON u.user_id = tch.user_id WHERE u.account_status = 'active' ORDER BY tch.employee_number, tch.teacher_id")->fetchAll();
$pageTitle = 'Attendance Reports';
require __DIR__ . '/../includes/header.php';
$adminActive = 'reports';
require __DIR__ . '/../includes/admin_nav.php';
$reportRole = 'admin';
require __DIR__ . '/../includes/reports_view.php';
require __DIR__ . '/../includes/footer.php';
