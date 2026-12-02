<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/correction_helpers.php';

$filters = [
    'from' => trim((string)($_GET['from'] ?? '')),
    'to' => trim((string)($_GET['to'] ?? '')),
    'status' => trim((string)($_GET['status'] ?? '')),
    'error' => '',
];
if ($filters['from'] !== '' && !correction_valid_date($filters['from'])) $filters['error'] = 'Enter a valid start date.';
if ($filters['to'] !== '' && !correction_valid_date($filters['to'])) $filters['error'] = 'Enter a valid end date.';
if ($filters['from'] !== '' && $filters['to'] !== '' && $filters['from'] > $filters['to']) $filters['error'] = 'The start date must not be later than the end date.';
if (!in_array($filters['status'], ['', 'present', 'late', 'absent', 'excused'], true)) $filters['status'] = '';
$rows = $filters['error'] === '' ? correction_fetch_list(null, $filters, 250) : [];
$pageTitle = 'Attendance Corrections';
require __DIR__ . '/../includes/header.php';
$adminActive = 'corrections';
require __DIR__ . '/../includes/admin_nav.php';
$correctionRows = $rows;
$correctionBasePath = '/admin/correct_attendance.php';
$correctionRoleLabel = 'Administrators can review and correct any school attendance record.';
$correctionFilters = $filters;
require __DIR__ . '/../includes/correction_list_view.php';
require __DIR__ . '/../includes/footer.php';
