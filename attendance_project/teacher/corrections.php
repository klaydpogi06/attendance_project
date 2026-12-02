<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/correction_helpers.php';
$teacherId = correction_teacher_id((int)$user['user_id']);
$filters = [
    'from' => trim((string)($_GET['from'] ?? '')),
    'to' => trim((string)($_GET['to'] ?? '')),
    'status' => trim((string)($_GET['status'] ?? '')),
    'error' => '',
];
if ($teacherId === null) $filters['error'] = 'Your instructor profile could not be found.';
if ($filters['from'] !== '' && !correction_valid_date($filters['from'])) $filters['error'] = 'Enter a valid start date.';
if ($filters['to'] !== '' && !correction_valid_date($filters['to'])) $filters['error'] = 'Enter a valid end date.';
if ($filters['from'] !== '' && $filters['to'] !== '' && $filters['from'] > $filters['to']) $filters['error'] = 'The start date must not be later than the end date.';
if (!in_array($filters['status'], ['', 'present', 'late', 'absent', 'excused'], true)) $filters['status'] = '';
$rows = $filters['error'] === '' ? correction_fetch_list($teacherId, $filters, 250) : [];
$pageTitle = 'Attendance Corrections';
require __DIR__ . '/../includes/header.php';
$teacherActive = 'corrections';
require __DIR__ . '/../includes/teacher_nav.php';
$correctionRows = $rows;
$correctionBasePath = '/teacher/correct_attendance.php';
$correctionRoleLabel = 'Instructors can correct attendance only for their own subject assignments. Daily school-wide records are administrator-managed.';
$correctionFilters = $filters;
require __DIR__ . '/../includes/correction_list_view.php';
require __DIR__ . '/../includes/footer.php';
