<?php
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/teacher_helpers.php';

$teacher = teacher_profile((int)$user['user_id']);
$assignmentId = filter_var($_GET['assignment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$teacher || !$assignmentId) {
    http_response_code(404);
    $pageTitle = 'Class not found';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-warning">The requested class could not be found.</div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$class = teacher_owned_assignment((int)$teacher['teacher_id'], (int)$assignmentId);
if (!$class) {
    http_response_code(403);
    $pageTitle = 'Access denied';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-danger">You are not assigned to this class.</div>';
    echo '<a class="btn btn-primary" href="' . e(app_url('/teacher/classes.php')) . '">Return to my classes</a>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$rosterQuery = db()->prepare(
    "SELECT st.student_id, st.student_number, st.first_name, st.middle_name, st.last_name
     FROM student_section_enrollments en
     INNER JOIN students st ON st.student_id = en.student_id
     INNER JOIN users u ON u.user_id = st.user_id
     WHERE en.section_id = :section_id
       AND en.active_student_id IS NOT NULL
       AND st.enrollment_status = 'enrolled'
       AND u.account_status = 'active'
     ORDER BY st.last_name, st.first_name, st.student_number"
);
$rosterQuery->execute(['section_id' => (int)$class['section_id']]);
$students = $rosterQuery->fetchAll();

$scheduleQuery = db()->prepare(
    'SELECT schedule_id, day_of_week, start_time, end_time, room
     FROM schedules WHERE assignment_id = :assignment_id
     ORDER BY day_of_week, start_time'
);
$scheduleQuery->execute(['assignment_id' => (int)$assignmentId]);
$schedules = $scheduleQuery->fetchAll();

$historyQuery = db()->prepare(
    "SELECT ses.session_id, ses.attendance_date, ses.session_status,
            COUNT(att.attendance_id) AS record_count,
            SUM(CASE WHEN att.status = 'present' THEN 1 ELSE 0 END) AS present_count,
            SUM(CASE WHEN att.status = 'late' THEN 1 ELSE 0 END) AS late_count,
            SUM(CASE WHEN att.status = 'absent' THEN 1 ELSE 0 END) AS absent_count,
            SUM(CASE WHEN att.status = 'excused' THEN 1 ELSE 0 END) AS excused_count
     FROM attendance_sessions ses
     LEFT JOIN attendance att ON att.session_id = ses.session_id
     WHERE ses.assignment_id = :assignment_id AND ses.teacher_id = :teacher_id
     GROUP BY ses.session_id, ses.attendance_date, ses.session_status
     ORDER BY ses.attendance_date DESC, ses.start_time DESC
     LIMIT 10"
);
$historyQuery->execute(['assignment_id' => (int)$assignmentId, 'teacher_id' => (int)$teacher['teacher_id']]);
$history = $historyQuery->fetchAll();

$pageTitle = 'Class Details';
require __DIR__ . '/../includes/header.php';
$teacherActive = 'classes';
require __DIR__ . '/../includes/teacher_nav.php';
?>
<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-4"><div><span class="eyebrow">CLASS DETAILS</span><h1 class="h2 fw-bold mb-1"><?= e($class['subject_name']) ?></h1><p class="text-secondary mb-0"><?= e(($class['program_code'] ?? $class['grade_name']) . ' — ' . ($class['program_name'] ?? $class['grade_name']) . ' · ' . $class['section_name'] . ' · ' . $class['subject_code'] . ' · ' . trim((string)($displayName ?? 'Instructor'))) ?></p></div><a href="<?= e(app_url('/teacher/classes.php')) ?>" class="btn btn-outline-secondary">Back to classes</a></div>
<?php if ($class['assignment_status'] !== 'active'): ?><div class="alert alert-warning">This assignment is currently inactive. You can view its history, but it is not counted as an active class.</div><?php endif; ?>
<div class="row g-3 mb-4"><div class="col-sm-4"><div class="card dashboard-tile"><div class="card-body"><div class="text-secondary small">Current students</div><div class="display-6 fw-bold"><?= count($students) ?></div></div></div></div><div class="col-sm-4"><div class="card dashboard-tile"><div class="card-body"><div class="text-secondary small">Weekly schedule entries</div><div class="display-6 fw-bold"><?= count($schedules) ?></div></div></div></div><div class="col-sm-4"><div class="card dashboard-tile"><div class="card-body"><div class="text-secondary small">Attendance sessions</div><div class="display-6 fw-bold"><?= count($history) ?></div><div class="small text-secondary">Most recent 10</div></div></div></div></div>
<div class="row g-4">
    <div class="col-xl-7"><div class="card dashboard-tile"><div class="card-body"><h2 class="h5 fw-bold mb-3">Enrolled student roster</h2><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>#</th><th>Student ID</th><th>Student name</th></tr></thead><tbody>
    <?php foreach ($students as $index => $student): ?><tr><td><?= $index + 1 ?></td><td class="text-nowrap"><?= e($student['student_number']) ?></td><td><?= e(trim($student['first_name'] . ' ' . ($student['middle_name'] ?? '') . ' ' . $student['last_name'])) ?></td></tr><?php endforeach; ?>
    <?php if (!$students): ?><tr><td colspan="3" class="text-center text-secondary py-4">There are no currently enrolled students in this section.</td></tr><?php endif; ?>
    </tbody></table></div></div></div></div>
    <div class="col-xl-5"><div class="card dashboard-tile mb-4"><div class="card-body"><h2 class="h5 fw-bold mb-3">Class schedule</h2><?php foreach ($schedules as $schedule): ?><div class="d-flex justify-content-between gap-2 py-2 border-bottom"><div><div class="fw-semibold"><?= e(teacher_day_name((int)$schedule['day_of_week'])) ?></div><div class="small text-secondary"><?= e(substr($schedule['start_time'],0,5) . '–' . substr($schedule['end_time'],0,5)) ?></div></div><div class="text-end small"><?= e($schedule['room'] ?: 'Room not set') ?></div></div><?php endforeach; ?><?php if (!$schedules): ?><p class="text-secondary mb-0">No schedule has been created.</p><?php endif; ?></div></div>
    <div class="card dashboard-tile"><div class="card-body"><div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 fw-bold mb-0">Recent sessions</h2><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/teacher/attendance.php?assignment_id=' . (int)$assignmentId)) ?>">All records</a></div><?php foreach ($history as $session): ?><div class="py-2 border-bottom"><div class="d-flex justify-content-between"><strong><?= e(date('M j, Y', strtotime($session['attendance_date']))) ?></strong><span class="badge text-bg-<?= $session['session_status'] === 'open' ? 'success' : 'secondary' ?>"><?= e(ucfirst($session['session_status'])) ?></span></div><div class="small text-secondary">Present <?= (int)$session['present_count'] ?> · Late <?= (int)$session['late_count'] ?> · Absent <?= (int)$session['absent_count'] ?> · Excused <?= (int)$session['excused_count'] ?></div></div><?php endforeach; ?><?php if (!$history): ?><p class="text-secondary mb-0">No attendance sessions have been created for this class.</p><?php endif; ?></div></div></div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
