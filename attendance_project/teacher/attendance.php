<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';

$user = require_role('teacher');
$teacher = teacher_profile((int)$user['user_id']);

// The three URLs share one secure query/view implementation:
// attendance.php = all records, present.php = present + late, absent.php = absent.
$attendanceView = isset($teacherAttendanceView) && in_array($teacherAttendanceView, ['present', 'absent'], true)
    ? $teacherAttendanceView
    : 'all';
$viewConfig = [
    'all' => [
        'title' => 'Attendance history',
        'eyebrow' => 'CLASS RECORDS',
        'description' => 'Review all attendance records for your assigned college subjects.',
        'empty' => 'No attendance records match the selected filters.',
    ],
    'present' => [
        'title' => 'Present students',
        'eyebrow' => 'PRESENT RECORDS',
        'description' => 'Students who checked in to your classes. Late check-ins are included and remain labeled Late.',
        'empty' => 'No students have checked in for the selected classes or dates.',
    ],
    'absent' => [
        'title' => 'Absent students',
        'eyebrow' => 'ABSENT RECORDS',
        'description' => 'Students who did not check in before the attendance window closed or were absent when you finalized attendance.',
        'empty' => 'No students have been marked absent for the selected classes or dates.',
    ],
];
$pageTitle = $viewConfig[$attendanceView]['title'];

// Finalize overdue subject sessions whenever an instructor opens any attendance
// history view. This ensures absence rows exist even if no one visited Schedules
// at the exact expiry time (the scheduled cron task remains the primary automation).
if ($teacher) {
    try {
        $settings = db()->query('SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $timezoneName = (string)($settings['timezone_name'] ?? 'Asia/Manila');
        if (!in_array($timezoneName, DateTimeZone::listIdentifiers(), true)) {
            $timezoneName = 'Asia/Manila';
        }
        attendance_finalize_expired_sessions(
            db(),
            new DateTimeImmutable('now', new DateTimeZone($timezoneName)),
            (int)$teacher['teacher_id']
        );
    } catch (Throwable $expiryError) {
        error_log('Instructor attendance history expiry sweep failed: ' . $expiryError->getMessage());
    }
}

require __DIR__ . '/../includes/header.php';
$teacherActive = 'attendance';
require __DIR__ . '/../includes/teacher_nav.php';
?>
<?php if (!$teacher): ?>
    <div class="alert alert-danger">Your instructor profile could not be found. Contact the administrator.</div>
<?php else: ?>
    <?php
    $teacherId = (int)$teacher['teacher_id'];
    $assignmentRowsQuery = db()->prepare(
        "SELECT ta.assignment_id, ta.assignment_status, s.subject_code, s.subject_name,
                COALESCE(p.program_code, gl.grade_name) AS program_code,
                COALESCE(p.program_name, gl.grade_name) AS program_name, sec.section_name
         FROM teacher_assignments ta
         INNER JOIN subjects s ON s.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id
         WHERE ta.teacher_id = :teacher_id
         ORDER BY ta.assignment_status = 'active' DESC,
                  COALESCE(p.program_code, gl.grade_name), sec.section_name, s.subject_name"
    );
    $assignmentRowsQuery->execute(['teacher_id' => $teacherId]);
    $assignmentRows = $assignmentRowsQuery->fetchAll(PDO::FETCH_ASSOC);

    $assignmentId = filter_var($_GET['assignment_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($assignmentId !== false && $assignmentId !== null) {
        $owned = teacher_owned_assignment($teacherId, (int)$assignmentId);
        if (!$owned) {
            http_response_code(403);
            echo '<div class="alert alert-danger">You are not assigned to the selected class.</div>';
            require __DIR__ . '/../includes/footer.php';
            exit;
        }
    } else {
        $assignmentId = null;
    }

    $fromDate = trim((string)($_GET['from'] ?? ''));
    $toDate = trim((string)($_GET['to'] ?? ''));
    $status = trim((string)($_GET['status'] ?? ''));
    $datePattern = '/^\d{4}-\d{2}-\d{2}$/';
    $filterError = '';
    foreach (['from' => $fromDate, 'to' => $toDate] as $label => $dateValue) {
        if ($dateValue !== '' && (!preg_match($datePattern, $dateValue) || !strtotime($dateValue))) {
            $filterError = 'Enter valid dates using the YYYY-MM-DD format.';
        }
    }
    if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
        $filterError = 'The start date must not be later than the end date.';
    }
    $allowedStatuses = ['present', 'late', 'absent', 'excused'];
    if ($status !== '' && !in_array($status, $allowedStatuses, true)) {
        $status = '';
    }
    if ($attendanceView !== 'all') {
        $status = '';
    }

    // Summary counts ignore the selected view's status so all three page tabs
    // display comparable counts for the same class/date filters.
    $summaryConditions = ['ses.teacher_id = :teacher_id'];
    $parameters = ['teacher_id' => $teacherId];
    if ($assignmentId) {
        $summaryConditions[] = 'ses.assignment_id = :assignment_id';
        $parameters['assignment_id'] = (int)$assignmentId;
    }
    if ($fromDate !== '' && !$filterError) {
        $summaryConditions[] = 'ses.attendance_date >= :from_date';
        $parameters['from_date'] = $fromDate;
    }
    if ($toDate !== '' && !$filterError) {
        $summaryConditions[] = 'ses.attendance_date <= :to_date';
        $parameters['to_date'] = $toDate;
    }

    $totals = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
    $records = [];
    if ($filterError === '') {
        $summarySql =
            "SELECT att.status, COUNT(*) AS total
             FROM attendance att
             INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
             WHERE " . implode(' AND ', $summaryConditions) . "
             GROUP BY att.status";
        $summaryQuery = db()->prepare($summarySql);
        $summaryQuery->execute($parameters);
        foreach ($summaryQuery->fetchAll(PDO::FETCH_ASSOC) as $summaryRow) {
            if (array_key_exists((string)$summaryRow['status'], $totals)) {
                $totals[(string)$summaryRow['status']] = (int)$summaryRow['total'];
            }
        }

        $conditions = $summaryConditions;
        $recordParameters = $parameters;
        if ($attendanceView === 'present') {
            $conditions[] = "att.status IN ('present', 'late')";
        } elseif ($attendanceView === 'absent') {
            $conditions[] = "att.status = 'absent'";
        } elseif ($status !== '') {
            $conditions[] = 'att.status = :attendance_status';
            $recordParameters['attendance_status'] = $status;
        }

        $sql =
            "SELECT att.attendance_id, att.status,
                    CASE WHEN att.status = 'absent' AND excuse.status = 'approved' THEN 'absent_excused' ELSE att.status END AS display_status,
                    att.time_in, att.verification_status,
                    ses.session_id, ses.attendance_date, ses.session_status,
                    st.student_number, st.first_name, st.middle_name, st.last_name,
                    s.subject_code, s.subject_name, sec.section_name,
                    COALESCE(p.program_code, gl.grade_name) AS program_code,
                    COALESCE(p.program_name, gl.grade_name) AS program_name
             FROM attendance att
             INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
             INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
             INNER JOIN students st ON st.student_id = att.student_id
             INNER JOIN subjects s ON s.subject_id = ta.subject_id
             INNER JOIN sections sec ON sec.section_id = ta.section_id
             INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
             LEFT JOIN academic_programs p ON p.program_id = sec.program_id
             LEFT JOIN absence_excuse_requests excuse ON excuse.id = (
                 SELECT req.id FROM absence_excuse_requests req
                 WHERE req.attendance_id = att.attendance_id AND req.status = 'approved'
                 LIMIT 1
             )
             WHERE " . implode(' AND ', $conditions) . "
             ORDER BY ses.attendance_date DESC, s.subject_name, st.last_name, st.first_name
             LIMIT 1000";
        $recordQuery = db()->prepare($sql);
        $recordQuery->execute($recordParameters);
        $records = $recordQuery->fetchAll(PDO::FETCH_ASSOC);
    }

    $queryFilters = [];
    if ($assignmentId) $queryFilters['assignment_id'] = (int)$assignmentId;
    if ($fromDate !== '') $queryFilters['from'] = $fromDate;
    if ($toDate !== '') $queryFilters['to'] = $toDate;
    $filterQuery = $queryFilters ? '&' . http_build_query($queryFilters) : '';
    $allUrl = app_url('/teacher/attendance.php') . ($filterQuery ? '?' . ltrim($filterQuery, '&') : '');
    $presentUrl = app_url('/teacher/present.php') . ($filterQuery ? '?' . ltrim($filterQuery, '&') : '');
    $absentUrl = app_url('/teacher/absent.php') . ($filterQuery ? '?' . ltrim($filterQuery, '&') : '');
    $allCount = array_sum($totals);
    $presentCount = $totals['present'] + $totals['late'];
    ?>

    <div class="mb-4">
        <span class="eyebrow"><?= e($viewConfig[$attendanceView]['eyebrow']) ?></span>
        <h1 class="h2 fw-bold mb-1"><?= e($viewConfig[$attendanceView]['title']) ?></h1>
        <p class="text-secondary mb-0"><?= e($viewConfig[$attendanceView]['description']) ?></p>
    </div>

    <nav class="attendance-view-switch mb-4" aria-label="Attendance record views">
        <a class="attendance-view-link<?= $attendanceView === 'all' ? ' active' : '' ?>" href="<?= e($allUrl) ?>"<?= $attendanceView === 'all' ? ' aria-current="page"' : '' ?>>
            <i class="bi bi-list-ul"></i><span>All records</span><span class="attendance-view-count"><?= $allCount ?></span>
        </a>
        <a class="attendance-view-link<?= $attendanceView === 'present' ? ' active' : '' ?>" href="<?= e($presentUrl) ?>"<?= $attendanceView === 'present' ? ' aria-current="page"' : '' ?>>
            <i class="bi bi-person-check-fill"></i><span>Present</span><span class="attendance-view-count"><?= $presentCount ?></span>
        </a>
        <a class="attendance-view-link<?= $attendanceView === 'absent' ? ' active' : '' ?>" href="<?= e($absentUrl) ?>"<?= $attendanceView === 'absent' ? ' aria-current="page"' : '' ?>>
            <i class="bi bi-person-x-fill"></i><span>Absent</span><span class="attendance-view-count"><?= $totals['absent'] ?></span>
        </a>
    </nav>

    <div class="card dashboard-tile mb-4">
        <div class="card-body">
            <h2 class="h5 fw-bold mb-3">Filter attendance</h2>
            <form method="get" class="row g-3 align-items-end">
                <div class="col-lg-4">
                    <label class="form-label" for="assignment_id">Class</label>
                    <select class="form-select" id="assignment_id" name="assignment_id">
                        <option value="">All my classes</option>
                        <?php foreach ($assignmentRows as $assignment): ?>
                            <option value="<?= (int)$assignment['assignment_id'] ?>" <?= ((int)($assignmentId ?? 0) === (int)$assignment['assignment_id']) ? 'selected' : '' ?>>
                                <?= e($assignment['program_code'] . ' / ' . $assignment['section_name'] . ' · ' . $assignment['subject_code'] . ($assignment['assignment_status'] === 'inactive' ? ' · Archived' : '')) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-lg-3"><label class="form-label" for="from">From</label><input class="form-control" type="date" id="from" name="from" value="<?= e($fromDate) ?>"></div>
                <div class="col-sm-6 col-lg-3"><label class="form-label" for="to">To</label><input class="form-control" type="date" id="to" name="to" value="<?= e($toDate) ?>"></div>
                <?php if ($attendanceView === 'all'): ?>
                    <div class="col-sm-6 col-lg-2"><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option><?php foreach ($allowedStatuses as $item): ?><option value="<?= e($item) ?>" <?= $status === $item ? 'selected' : '' ?>><?= e(ucfirst($item)) ?></option><?php endforeach; ?></select></div>
                <?php endif; ?>
                <div class="col-sm-6 col-lg-2 d-grid"><button class="btn btn-primary">Apply filters</button></div>
            </form>
        </div>
    </div>

    <?php if ($filterError !== ''): ?><div class="alert alert-danger"><?= e($filterError) ?></div><?php endif; ?>

    <div class="row g-3 mb-4">
        <?php foreach (['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'excused' => 'Excused'] as $key => $label): ?>
            <div class="col-6 col-xl-3"><div class="card dashboard-tile h-100"><div class="card-body"><div class="text-secondary small"><?= e($label) ?></div><div class="h2 fw-bold mb-0"><?= (int)$totals[$key] ?></div></div></div></div>
        <?php endforeach; ?>
    </div>

    <div class="card dashboard-tile">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <h2 class="h5 fw-bold mb-0"><?= $attendanceView === 'present' ? 'Present students' : ($attendanceView === 'absent' ? 'Absent students' : 'Attendance records') ?></h2>
                <span class="small text-secondary">Showing up to 1,000 records</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>Date</th><th>Student</th><th>Class / subject</th><th>Time in</th><th>Status</th><th>Verification</th></tr></thead>
                    <tbody>
                    <?php foreach ($records as $record): ?>
                        <tr>
                            <td class="text-nowrap"><?= e(date('M j, Y', strtotime($record['attendance_date']))) ?></td>
                            <td><?= e(trim($record['first_name'] . ' ' . ($record['middle_name'] ?? '') . ' ' . $record['last_name'])) ?><div class="small text-secondary"><?= e($record['student_number']) ?></div></td>
                            <td><?= e($record['subject_code'] . ' · ' . $record['subject_name']) ?><div class="small text-secondary"><?= e($record['program_code'] . ' / ' . $record['section_name']) ?><div class="small text-secondary"><?= e($record['program_name']) ?></div></td>
                            <td><?= $record['time_in'] ? e(date('g:i A', strtotime($record['time_in']))) : '—' ?></td>
                            <td><span class="badge text-bg-<?= ['present' => 'success', 'late' => 'warning', 'absent' => 'danger', 'absent_excused' => 'secondary', 'excused' => 'secondary'][$record['display_status']] ?>"><?= e($record['display_status'] === 'absent_excused' ? 'Absent - Excused' : ucfirst($record['display_status'])) ?></span></td>
                            <td><?= e(str_replace('_', ' ', ucfirst($record['verification_status']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$records): ?>
                        <tr><td colspan="6" class="text-center text-secondary py-4">
                            <?= e($viewConfig[$attendanceView]['empty']) ?>
                            <?php if ($attendanceView === 'absent'): ?><div class="small mt-1">Absent entries are recorded when the attendance countdown expires or the instructor finalizes the session.</div><?php endif; ?>
                        </td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
