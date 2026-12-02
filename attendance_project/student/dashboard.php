<?php
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('student');
require_once __DIR__ . '/../includes/student_helpers.php';
require_once __DIR__ . '/../includes/csrf.php';

$student = student_profile((int)$user['user_id']);
$noticeQuery = db()->prepare('SELECT notification_id, title, message, created_at, is_read FROM student_notifications WHERE user_id=:user_id AND deleted_at IS NULL ORDER BY created_at DESC, notification_id DESC LIMIT 6');
$noticeQuery->execute(['user_id'=>(int)$user['user_id']]);
$scheduleNotices = $noticeQuery->fetchAll();
$unreadNoticeCount = 0; foreach ($scheduleNotices as $noticeRow) { if (!(int)$noticeRow['is_read']) $unreadNoticeCount++; }
if (!$student) {
    http_response_code(404);
    $pageTitle = 'Student profile not found';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-danger">Your student profile could not be found. Please contact the school administrator.</div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}


$portalSettings = db()->query('SELECT timezone_name, gps_required, max_gps_accuracy_m FROM school_settings WHERE setting_id=1 LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
$gpsRequired = (int)($portalSettings['gps_required'] ?? 1) === 1;
$gpsMaxAccuracyM = max(1, (int)($portalSettings['max_gps_accuracy_m'] ?? 100));
$yearLabels = [1=>'First Year',2=>'Second Year',3=>'Third Year',4=>'Fourth Year'];
$portalTimezone = new DateTimeZone((string)($portalSettings['timezone_name'] ?? 'Asia/Manila'));
$portalNow = new DateTimeImmutable('now', $portalTimezone);
$portalDate = $portalNow->format('Y-m-d');
$portalDateTime = $portalNow->format('Y-m-d H:i:s');
// Show only the latest attendance session for each scheduled class on this date.
// Join saved attendance AND check-in review requests so refreshing the dashboard
// restores a permanent disabled state instead of re-enabling Mark Present.
$activeClassesQuery = db()->prepare("SELECT
        ses.session_id, ses.start_time, ses.session_expires_at, ses.late_cutoff_at,
        sch.class_name, sch.room, sub.subject_code, sub.subject_name,
        sec.section_name, p.program_code, p.program_name,
        gl.sort_order AS year_level_order,
        att.attendance_id, att.status AS existing_status, att.time_in, att.marked_by_user_id AS attendance_marked_by_user_id,
        creq.request_id, creq.status AS request_status, creq.request_reason
    FROM attendance_sessions ses
    INNER JOIN schedules sch ON sch.schedule_id = ses.schedule_id
    INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
    INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
    INNER JOIN sections sec ON sec.section_id = ta.section_id
    INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
    INNER JOIN academic_programs p ON p.program_id = sec.program_id
    LEFT JOIN student_section_enrollments en
        ON en.section_id = sec.section_id
       AND en.student_id = :enrollment_student_id
       AND en.active_student_id = :active_student_id
       AND en.start_date <= :enrollment_start_date
       AND (en.end_date IS NULL OR en.end_date >= :enrollment_end_date)
    LEFT JOIN attendance att
        ON att.session_id = ses.session_id
       AND att.student_id = :attendance_student_id
    LEFT JOIN attendance_checkin_requests creq
        ON creq.session_id = ses.session_id
       AND creq.student_id = :request_student_id
    WHERE ses.session_type = 'subject'
      AND ses.session_id = (
          SELECT ses2.session_id
          FROM attendance_sessions ses2
          WHERE ses2.schedule_id = sch.schedule_id
            AND ses2.session_type = 'subject'
            AND ses2.attendance_date = :latest_session_date
          ORDER BY ses2.session_id DESC
          LIMIT 1
      )
      AND ses.attendance_date = :active_session_date
      AND ses.session_status = 'open'
      AND ses.session_expires_at > :active_session_now
      AND COALESCE(sch.is_cancelled, 0) = 0
      AND ta.assignment_status = 'active'
      AND (en.enrollment_id IS NOT NULL OR att.attendance_id IS NOT NULL OR creq.request_id IS NOT NULL)
    ORDER BY ses.start_time DESC, ses.session_id DESC");
$studentId = (int)$student['student_id'];
$activeClassesQuery->execute([
    'enrollment_student_id' => $studentId,
    'active_student_id' => $studentId,
    'enrollment_start_date' => $portalDate,
    'enrollment_end_date' => $portalDate,
    'attendance_student_id' => $studentId,
    'request_student_id' => $studentId,
    'latest_session_date' => $portalDate,
    'active_session_date' => $portalDate,
    'active_session_now' => $portalDateTime,
]);
$activeClasses = $activeClassesQuery->fetchAll(PDO::FETCH_ASSOC);

$summaryQuery = db()->prepare(
    'SELECT status, COUNT(*) AS total
     FROM attendance
     WHERE student_id = :student_id
     GROUP BY status'
);
$summaryQuery->execute(['student_id' => (int)$student['student_id']]);
$summary = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
foreach ($summaryQuery->fetchAll() as $row) {
    if (array_key_exists($row['status'], $summary)) {
        $summary[$row['status']] = (int)$row['total'];
    }
}
$excuseSummaryQuery = db()->prepare(
    "SELECT COUNT(*) AS total,
            SUM(status = 'pending') AS pending,
            SUM(status = 'approved') AS approved,
            SUM(status = 'rejected') AS rejected
     FROM absence_excuse_requests WHERE student_id = :student_id"
);
$excuseSummaryQuery->execute(['student_id' => (int)$student['student_id']]);
$excuseSummary = $excuseSummaryQuery->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];
$totalRecords = array_sum($summary);
$assessedRecords = $summary['present'] + $summary['late'] + $summary['absent'];
$attendancePercentage = $assessedRecords > 0
    ? round((($summary['present'] + $summary['late']) / $assessedRecords) * 100, 1)
    : 0.0;

$recentQuery = db()->prepare(
    "SELECT att.attendance_id, att.status,
            CASE WHEN att.status = 'absent' AND excuse.status = 'approved' THEN 'absent_excused' ELSE att.status END AS display_status,
            att.time_in,
            ses.attendance_date, ses.session_type,
            sub.subject_code, sub.subject_name,
            sec.section_name,
            COALESCE(p.program_code, gl.grade_name) AS program_code,
            COALESCE(p.program_name, gl.grade_name) AS program_name,
            CASE WHEN ses.session_type = 'daily' THEN 'School administration' ELSE COALESCE(NULLIF(CONCAT_WS(' ', NULLIF(tch.first_name, ''), NULLIF(tch.last_name, '')), ''), 'Instructor') END AS teacher_display_name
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
         WHERE req.attendance_id = att.attendance_id AND req.status = 'approved'
         LIMIT 1
     )
     WHERE att.student_id = :student_id
     ORDER BY ses.attendance_date DESC, COALESCE(att.time_in, ses.start_time) DESC, att.attendance_id DESC
     LIMIT 8"
);
$recentQuery->execute(['student_id' => (int)$student['student_id']]);
$recentRecords = $recentQuery->fetchAll();

$pageTitle = 'Student Dashboard';
require __DIR__ . '/../includes/header.php';
$studentActive = 'dashboard';
require __DIR__ . '/../includes/student_nav.php';
?>
<div class="dashboard-heading mb-4">
    <span class="eyebrow">STUDENT PORTAL</span>
    <h1 class="h2 fw-bold mb-1">Welcome, <?= e(student_full_name($student)) ?></h1>
    <p class="text-secondary mb-0">Review your school information and personal attendance records.</p>
</div>

<?= student_flash_html() ?>
<div id="available-attendance" class="card dashboard-tile border-0 mb-4"><div class="card-body"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><div><span class="eyebrow">CLASS CHECK-IN</span><h2 class="h5 fw-bold mb-1">Available attendance</h2><p class="small text-secondary mb-0">Your instructor creates the schedule and opens attendance. Sign in here and press Mark Present when your class is active.</p></div><span class="badge text-bg-success"><?=count($activeClasses)?> open class(es)</span></div>
<?php if($activeClasses): ?><div class="row g-3"><?php foreach($activeClasses as $class): ?><div class="col-lg-6"><div class="border rounded-3 p-3 h-100 student-available-attendance-card"><div class="fw-bold"><?=e($class['class_name'])?></div><div class="text-secondary small"><?=e($class['subject_code'].' · '.$class['subject_name'])?></div><div class="small mt-2"><?=e($class['program_name'].' / '.($yearLabels[(int)$class['year_level_order']] ?? 'Year not set').' / '.$class['section_name'])?><?=!empty($class['room'])?' · '.e($class['room']):''?></div><div class="small text-secondary mt-1">Attendance closes <?=e(date('g:i A',strtotime($class['session_expires_at'])))?></div><div class="mt-3" id="class-attendance-<?= (int)$class['session_id'] ?>"><?php if(!empty($class['existing_status'])): ?><button type="button" class="btn <?= $class['existing_status']==='present'?'btn-success':($class['existing_status']==='late'?'btn-warning':($class['existing_status']==='absent'?'btn-danger':'btn-secondary')) ?>" disabled aria-disabled="true"><i class="bi bi-check-circle-fill me-1"></i><?php $statusLabels = ['present'=>'You are Present','late'=>'You are Present · Late','absent'=>'You are marked Absent','excused'=>'Marked Excused']; echo e($statusLabels[$class['existing_status']] ?? 'Attendance Recorded'); ?></button><div class="small text-secondary mt-1"><?php if (($class['existing_status'] ?? '') === 'absent' && !empty($class['attendance_marked_by_user_id'])): ?>Your instructor reviewed your check-in and marked you Absent. This decision is saved and the check-in button is disabled for this class session.<?php elseif (($class['existing_status'] ?? '') === 'absent'): ?>The attendance window closed before you checked in. Your Absent status is saved and this action cannot be submitted again.<?php else: ?>This check-in is saved and cannot be submitted again. Time in: <?=!empty($class['time_in'])?e(date('g:i A',strtotime($class['time_in']))):'—'?><?php endif; ?></div><?php elseif(($class['request_status'] ?? '') === 'pending'): ?><button type="button" class="btn btn-outline-warning" disabled aria-disabled="true"><i class="bi bi-hourglass-split me-1"></i>Under Inspection</button><div class="small text-secondary mt-1">Your location check-in is saved and waiting for instructor review. Attendance cannot be changed while it is under inspection.</div><?php else: ?><button type="button" class="btn btn-success mark-class-present" data-session-id="<?= (int)$class['session_id'] ?>"><i class="bi bi-check-circle me-1"></i>Mark Present</button><div class="small text-secondary mt-1"><?php if(($class['request_status'] ?? '') === 'rejected'): ?>Your previous request was declined. You may retry while attendance is open.<?php else: ?>Your location will be checked when you submit.<?php endif; ?></div><?php endif; ?></div></div></div><?php endforeach; ?></div><?php else: ?><div class="alert alert-light border mb-0">No instructor has opened attendance for your classes right now. Check your class notifications for your schedule.</div><?php endif; ?></div></div>
<?php require __DIR__ . '/../includes/student_checkin_script.php'; ?>


<?php if ($scheduleNotices): ?>
<div class="card dashboard-tile border-0 mb-4"><div class="card-body">
  <div class="d-flex align-items-center justify-content-between gap-2 mb-3"><div><span class="eyebrow">CLASS UPDATES</span><h2 class="h5 fw-bold mb-0">Schedule notifications</h2></div><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/student/notifications.php')) ?>">View all <?php if ($unreadNoticeCount): ?><span class="badge text-bg-success"><?= $unreadNoticeCount ?></span><?php endif; ?></a></div>
  <?php foreach ($scheduleNotices as $notice): ?><div class="alert student-dashboard-notice <?= (int)$notice['is_read'] ? 'alert-light border' : 'alert-success' ?> mb-2"><div class="fw-bold"><?= e($notice['title']) ?><?php if (!(int)$notice['is_read']): ?> <span class="badge text-bg-success">New</span><?php endif; ?></div><div><?= e($notice['message']) ?></div><div class="small text-secondary mt-1"><?= e(date('M j, Y g:i A', strtotime($notice['created_at']))) ?></div></div><?php endforeach; ?>
</div></div>
<?php endif; ?>
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3"><div class="card dashboard-tile student-stat-card h-100"><div class="card-body"><div class="text-secondary small">Present sessions</div><div class="display-6 fw-bold text-success"><?= number_format($summary['present']) ?></div></div></div></div>
    <div class="col-6 col-xl-3"><div class="card dashboard-tile student-stat-card h-100"><div class="card-body"><div class="text-secondary small">Late sessions</div><div class="display-6 fw-bold text-warning"><?= number_format($summary['late']) ?></div></div></div></div>
    <div class="col-6 col-xl-3"><div class="card dashboard-tile student-stat-card h-100"><div class="card-body"><div class="text-secondary small">Absent sessions</div><div class="display-6 fw-bold text-danger"><?= number_format($summary['absent']) ?></div></div></div></div>
    <div class="col-6 col-xl-3"><div class="card dashboard-tile student-stat-card h-100"><div class="card-body"><div class="text-secondary small">Excused sessions</div><div class="display-6 fw-bold"><?= number_format($summary['excused']) ?></div></div></div></div>
    <div class="col-6 col-xl-3"><a class="card dashboard-tile student-stat-card h-100 text-decoration-none" href="<?= e(app_url('/student/absence_excuses.php')) ?>"><div class="card-body"><div class="text-secondary small">Absence excuse requests</div><div class="display-6 fw-bold"><?= number_format((int)$excuseSummary['total']) ?></div><div class="small text-warning"><?= number_format((int)$excuseSummary['pending']) ?> pending · manage requests</div></div></a></div>
</div>
<div class="row g-4 mb-4">
    <div class="col-lg-5">
        <div class="card dashboard-tile h-100 student-school-information-card"><div class="card-body">
            <div class="d-flex justify-content-between align-items-start gap-3"><div><div class="text-secondary small">Attendance percentage</div><div class="display-5 fw-bold mt-1"><?= number_format($attendancePercentage, 1) ?>%</div></div><div class="student-score-icon"><i class="bi bi-clipboard2-check"></i></div></div>
            <div class="progress mt-3" role="progressbar" aria-label="Attendance percentage" aria-valuenow="<?= (int)$attendancePercentage ?>" aria-valuemin="0" aria-valuemax="100" style="height:10px"><div class="progress-bar" style="width: <?= min(100, max(0, $attendancePercentage)) ?>%"></div></div>
            <p class="small text-secondary mt-2 mb-0">Calculated from attendance records: (Present + Late) ÷ (Present + Late + Absent). Excused records are excluded.</p>
            <div class="small text-secondary mt-2">Total recorded sessions: <?= number_format($totalRecords) ?></div>
        </div></div>
    </div>
    <div class="col-lg-7">
        <div class="card dashboard-tile h-100"><div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 fw-bold mb-0">My school information</h2><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/student/profile.php')) ?>">View profile</a></div>
            <div class="row g-3">
                <div class="col-sm-6"><div class="text-secondary small">Student ID</div><div class="fw-semibold student-school-information-value"><?= e($student['student_number']) ?></div></div>
                <div class="col-sm-6"><div class="text-secondary small">Enrollment status</div><div><span class="badge text-bg-<?= $student['enrollment_status'] === 'enrolled' ? 'success' : 'secondary' ?>"><?= e(ucfirst($student['enrollment_status'])) ?></span></div></div>
                <div class="col-sm-6"><div class="text-secondary small">College course</div><div class="fw-semibold student-school-information-value"><?= e(($student['program_code'] ?? 'Unassigned') . ' — ' . ($student['program_name'] ?? 'Course not assigned')) ?></div></div>
                <div class="col-sm-6"><div class="text-secondary small">College year level</div><div class="fw-semibold student-school-information-value"><?= e($student['college_year_level_name'] ?: ([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'][(int)$student['college_year_level']] ?? 'Not set')) ?></div></div>

            </div>
        </div></div>
    </div>
</div>
<div class="card dashboard-tile"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><div><h2 class="h5 fw-bold mb-1">Recent attendance</h2><p class="text-secondary small mb-0">Your latest eight recorded sessions.</p></div><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/student/attendance.php')) ?>">View full history</a></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Date</th><th>Class / subject</th><th>Time in</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($recentRecords as $record): ?>
            <tr>
                <td class="text-nowrap"><?= e(date('M j, Y', strtotime($record['attendance_date']))) ?></td>
                <td><?= $record['session_type'] === 'daily' ? 'Daily attendance' : e(trim(($record['subject_code'] ?? '') . ' · ' . ($record['subject_name'] ?? 'Subject session'), ' ·')) ?><?php if (!empty($record['program_code']) || !empty($record['section_name'])): ?><div class="small text-secondary"><?= e(trim(($record['program_code'] ?? '') . ' / ' . ($record['section_name'] ?? ''), ' /')) ?><div class="small text-secondary"><?= e($record['program_name'] ?? '') ?></div></div><?php endif; ?></td>
                <td><?= $record['time_in'] ? e(date('g:i A', strtotime($record['time_in']))) : '—' ?></td>
                <td><span class="badge text-bg-<?= e(student_status_badge($record['display_status'])) ?>"><?= e($record['display_status'] === 'absent_excused' ? 'Absent - Excused' : ucfirst($record['display_status'])) ?></span></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$recentRecords): ?><tr><td colspan="4" class="text-center text-secondary py-4">You do not have attendance records yet.</td></tr><?php endif; ?>
    </tbody></table></div>
</div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
