<?php
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('student');
require_once __DIR__ . '/../includes/student_helpers.php';
require_once __DIR__ . '/../includes/absence_excuse_helpers.php';

$student = student_profile((int)$user['user_id']);
if (!$student) {
    http_response_code(404);
    $pageTitle = 'Student profile not found';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-danger">Your student profile could not be found. Contact the school administrator.</div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$fromDate = trim((string)($_GET['from'] ?? ''));
$toDate = trim((string)($_GET['to'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$allowedStatuses = ['present', 'late', 'absent', 'absent_excused', 'excused'];
$filterError = '';
if ($fromDate !== '' && !student_is_valid_date($fromDate)) {
    $filterError = 'Enter a valid start date.';
}
if ($toDate !== '' && !student_is_valid_date($toDate)) {
    $filterError = 'Enter a valid end date.';
}
if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    $filterError = 'The start date must not be later than the end date.';
}
if ($status !== '' && !in_array($status, $allowedStatuses, true)) {
    $status = '';
}

$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$page = $page === false ? 1 : (int)$page;
$perPage = 20;
$conditions = ['att.student_id = :student_id'];
$parameters = ['student_id' => (int)$student['student_id']];
if ($fromDate !== '' && $filterError === '') {
    $conditions[] = 'ses.attendance_date >= :from_date';
    $parameters['from_date'] = $fromDate;
}
if ($toDate !== '' && $filterError === '') {
    $conditions[] = 'ses.attendance_date <= :to_date';
    $parameters['to_date'] = $toDate;
}
if ($status !== '') {
    if ($status === 'absent_excused') {
        $conditions[] = "att.status = 'absent' AND EXISTS (
            SELECT 1 FROM absence_excuse_requests req
            WHERE req.attendance_id = att.attendance_id AND req.status = 'approved'
        )";
    } else {
        $conditions[] = 'att.status = :status';
        $parameters['status'] = $status;
    }
}
$whereSql = implode(' AND ', $conditions);
$totalRows = 0;
$totalPages = 1;
$records = [];

if ($filterError === '') {
    $countQuery = db()->prepare(
        'SELECT COUNT(*)
         FROM attendance att
         INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
         WHERE ' . $whereSql
    );
    $countQuery->execute($parameters);
    $totalRows = (int)$countQuery->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $recordQuery = db()->prepare(
        "SELECT att.attendance_id, att.status, excuse.status AS excuse_status,
                CASE WHEN att.status = 'absent' AND excuse.status = 'approved' THEN 'absent_excused' ELSE att.status END AS display_status,
                att.time_in, att.verification_status,
                ses.attendance_date, ses.session_type,
                CONCAT_WS(' ', NULLIF(tch.first_name, ''), NULLIF(tch.last_name, '')) AS instructor_name,
                sub.subject_code, sub.subject_name,
                sec.section_name,
                COALESCE(p.program_code, gl.grade_name) AS program_code,
                COALESCE(p.program_name, gl.grade_name) AS program_name
         FROM attendance att
         INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
         LEFT JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         LEFT JOIN teachers tch ON tch.teacher_id = ses.teacher_id
         LEFT JOIN subjects sub ON sub.subject_id = ta.subject_id
         LEFT JOIN sections sec ON sec.section_id = ta.section_id
         LEFT JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         LEFT JOIN academic_programs p ON p.program_id = sec.program_id
         LEFT JOIN absence_excuse_requests excuse ON excuse.id = (
             SELECT req.id FROM absence_excuse_requests req
             WHERE req.attendance_id = att.attendance_id
             ORDER BY req.id DESC LIMIT 1
         )
         WHERE " . $whereSql . "
         ORDER BY ses.attendance_date DESC, COALESCE(att.time_in, ses.start_time) DESC, att.attendance_id DESC
         LIMIT " . (int)$perPage . " OFFSET " . (int)$offset
    );
    $recordQuery->execute($parameters);
    $records = $recordQuery->fetchAll();
}

$queryParameters = [];
if ($fromDate !== '') $queryParameters['from'] = $fromDate;
if ($toDate !== '') $queryParameters['to'] = $toDate;
if ($status !== '') $queryParameters['status'] = $status;
$pageTitle = 'My Attendance History';
require __DIR__ . '/../includes/header.php';
$studentActive = 'attendance';
require __DIR__ . '/../includes/student_nav.php';
?>
<div class="mb-4"><span class="eyebrow">PERSONAL RECORDS</span><h1 class="h2 fw-bold mb-1">My attendance history</h1><p class="text-secondary mb-0">Only your own attendance records are displayed here.</p></div>
<?= student_flash_html() ?>
<?php if ($filterError !== ''): ?><div class="alert alert-danger"><?= e($filterError) ?></div><?php endif; ?>
<div class="card dashboard-tile mb-4"><div class="card-body">
    <h2 class="h5 fw-bold mb-3">Filter records</h2>
    <form method="get" class="row g-3 align-items-end">
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="from">From date</label><input class="form-control" type="date" id="from" name="from" value="<?= e($fromDate) ?>"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="to">To date</label><input class="form-control" type="date" id="to" name="to" value="<?= e($toDate) ?>"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="status">Attendance status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option><?php foreach ($allowedStatuses as $item): ?><option value="<?= e($item) ?>" <?= $status === $item ? 'selected' : '' ?>><?= e($item === 'absent_excused' ? 'Absent - Excused' : ucfirst($item)) ?></option><?php endforeach; ?></select></div>
        <div class="col-sm-6 col-lg-3 d-grid"><button class="btn btn-primary" type="submit"><i class="bi bi-funnel me-1"></i>Apply filters</button></div>
    </form>
</div></div>
<div class="card dashboard-tile"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h2 class="h5 fw-bold mb-0">Attendance records</h2><span class="small text-secondary"><?= number_format($totalRows) ?> matching record(s)</span></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Date</th><th>Class / subject</th><th>Instructor</th><th>Time in</th><th>Status</th><th>Verification</th><th>Excuse request</th></tr></thead><tbody>
        <?php foreach ($records as $record): ?>
            <tr>
                <td class="text-nowrap"><?= e(date('M j, Y', strtotime($record['attendance_date']))) ?></td>
                <td><?= $record['session_type'] === 'daily' ? 'Daily attendance' : e(trim(($record['subject_code'] ?? '') . ' · ' . ($record['subject_name'] ?? 'Subject session'), ' ·')) ?><?php if (!empty($record['program_code']) || !empty($record['section_name'])): ?><div class="small text-secondary"><?= e(trim(($record['program_code'] ?? '') . ' / ' . ($record['section_name'] ?? ''), ' /')) ?><div class="small text-secondary"><?= e($record['program_name'] ?? '') ?></div></div><?php endif; ?></td>
                <td><?= $record['session_type'] === 'daily' ? 'School administration' : e(trim((string)($record['instructor_name'] ?? 'Instructor')) ?: 'Instructor') ?></td>
                <td><?= $record['time_in'] ? e(date('g:i A', strtotime($record['time_in']))) : '—' ?></td>
                <td><span class="badge text-bg-<?= e(student_status_badge($record['display_status'])) ?>"><?= e($record['display_status'] === 'absent_excused' ? 'Absent - Excused' : ucfirst($record['display_status'])) ?></span></td>
                <td><span class="small text-secondary"><?= e(ucwords(str_replace('_', ' ', $record['verification_status']))) ?></span></td>
                <td><?php if ($record['status'] === 'absent' && $record['session_type'] === 'subject'): ?>
                    <?php if (in_array($record['excuse_status'] ?? '', ['pending', 'approved'], true)): ?><span class="badge <?= e(absence_excuse_status_badge($record['excuse_status'])) ?>"><?= e(ucfirst($record['excuse_status'])) ?></span>
                    <?php else: ?><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/student/absence_excuses.php?attendance_id=' . (int)$record['attendance_id'] . '#request-form')) ?>">Request excuse</a><?php endif; ?>
                <?php else: ?><span class="text-secondary">—</span><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$records): ?><tr><td colspan="7" class="text-center text-secondary py-4">No attendance records match your filters.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php if ($totalPages > 1): ?>
        <nav aria-label="Attendance history pages" class="mt-3"><ul class="pagination pagination-sm justify-content-end mb-0">
            <?php if ($page > 1): ?><li class="page-item"><a class="page-link" href="?<?= e(http_build_query($queryParameters + ['page' => $page - 1])) ?>">Previous</a></li><?php else: ?><li class="page-item disabled"><span class="page-link">Previous</span></li><?php endif; ?>
            <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= $totalPages ?></span></li>
            <?php if ($page < $totalPages): ?><li class="page-item"><a class="page-link" href="?<?= e(http_build_query($queryParameters + ['page' => $page + 1])) ?>">Next</a></li><?php else: ?><li class="page-item disabled"><span class="page-link">Next</span></li><?php endif; ?>
        </ul></nav>
    <?php endif; ?>
</div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
