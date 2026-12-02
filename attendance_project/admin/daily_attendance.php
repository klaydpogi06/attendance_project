<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/admin_helpers.php';

$pdo = db();
$schoolTimezone = new DateTimeZone(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Asia/Manila');
$todayObject = new DateTimeImmutable('now', $schoolTimezone);
$today = $todayObject->format('Y-m-d');
$todayDisplay = $todayObject->format('m-d-Y');

$pendingQuery = $pdo->prepare(
    "SELECT ses.session_id, ses.attendance_date, ses.session_status,
            ses.session_expires_at, COUNT(att.attendance_id) AS record_count
     FROM attendance_sessions ses
     LEFT JOIN attendance att ON att.session_id = ses.session_id
     WHERE ses.session_type = 'daily'
       AND ses.attendance_date < :today_date
       AND ses.session_status IN ('open', 'expired')
     GROUP BY ses.session_id, ses.attendance_date, ses.session_status, ses.session_expires_at
     ORDER BY ses.attendance_date DESC LIMIT 10"
);
$pendingQuery->execute(['today_date' => $today]);
$pendingSessions = $pendingQuery->fetchAll(PDO::FETCH_ASSOC);

$sessionQuery = $pdo->prepare(
    "SELECT session_id, attendance_date, start_time, late_cutoff_at,
            session_expires_at, closed_at, session_status
     FROM attendance_sessions
     WHERE session_type = 'daily' AND daily_session_date = :daily_date
     ORDER BY session_id DESC LIMIT 1"
);
$sessionQuery->execute(['daily_date' => $today]);
$session = $sessionQuery->fetch(PDO::FETCH_ASSOC) ?: null;

$counts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
if ($session) {
    $countQuery = $pdo->prepare('SELECT status, COUNT(*) AS total FROM attendance WHERE session_id = :session_id GROUP BY status');
    $countQuery->execute(['session_id' => (int)$session['session_id']]);
    foreach ($countQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (array_key_exists($row['status'], $counts)) $counts[$row['status']] = (int)$row['total'];
    }
}

$enrolledCountQuery = $pdo->prepare(
    "SELECT COUNT(DISTINCT st.student_id)
     FROM students st
     INNER JOIN student_section_enrollments en
       ON en.student_id = st.student_id AND en.active_student_id = st.student_id
     WHERE st.enrollment_status = 'enrolled'
       AND en.start_date <= :enrollment_start
       AND (en.end_date IS NULL OR en.end_date >= :enrollment_end)"
);
$enrolledCountQuery->execute(['enrollment_start' => $today, 'enrollment_end' => $today]);
$enrolledCount = (int)$enrolledCountQuery->fetchColumn();

$studentRegisterQuery = $pdo->prepare(
    "SELECT st.student_id, st.student_number, st.first_name, st.middle_name, st.last_name,
            st.gender, st.enrollment_status, st.college_year_level,
            u.username AS login_id, u.account_status,
            p.program_code, p.program_name, sec.section_name,
            COALESCE(history.daily_present_total, 0) AS daily_present_total,
            COALESCE(history.daily_late_total, 0) AS daily_late_total,
            COALESCE(history.daily_absent_total, 0) AS daily_absent_total,
            COALESCE(history.daily_excused_total, 0) AS daily_excused_total,
            att.status AS attendance_status, att.time_in, att.verification_status,
            att.location_accuracy_m
     FROM students st
     INNER JOIN users u ON u.user_id = st.user_id
     INNER JOIN student_section_enrollments en
       ON en.student_id = st.student_id AND en.active_student_id = st.student_id
     INNER JOIN sections sec ON sec.section_id = en.section_id
     INNER JOIN academic_programs p ON p.program_id = st.program_id
     LEFT JOIN (
       SELECT ha.student_id,
              COUNT(CASE WHEN ha.status = 'present' THEN 1 END) AS daily_present_total,
              COUNT(CASE WHEN ha.status = 'late' THEN 1 END) AS daily_late_total,
              COUNT(CASE WHEN ha.status = 'absent' THEN 1 END) AS daily_absent_total,
              COUNT(CASE WHEN ha.status = 'excused' THEN 1 END) AS daily_excused_total
       FROM attendance ha
       INNER JOIN attendance_sessions hs ON hs.session_id = ha.session_id
       WHERE hs.session_type = 'daily'
       GROUP BY ha.student_id
     ) history ON history.student_id = st.student_id
     LEFT JOIN attendance att ON att.student_id = st.student_id AND att.session_id = :today_session_id
     WHERE st.enrollment_status = 'enrolled'
       AND en.start_date <= :roster_start
       AND (en.end_date IS NULL OR en.end_date >= :roster_end)
     ORDER BY p.program_name, st.college_year_level, st.last_name, st.first_name, st.student_number"
);
$studentRegisterQuery->execute([
    'today_session_id' => (int)($session['session_id'] ?? 0),
    'roster_start' => $today,
    'roster_end' => $today,
]);
$studentRegister = $studentRegisterQuery->fetchAll(PDO::FETCH_ASSOC);
$yearLabels = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year', 4 => 'Fourth Year'];
$sessionNeedsFinalize = $session && in_array($session['session_status'], ['open', 'expired'], true);

$pageTitle = 'Daily Attendance';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/admin_nav.php';
?>
<div class="dashboard-heading d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <span class="eyebrow">SCHOOL-WIDE RECORDS</span>
        <h1 class="h2 fw-bold mb-1">Daily attendance</h1>
        <p class="text-secondary mb-0">Campus attendance records · <?=e($todayDisplay)?></p>
    </div>
    <span class="badge text-bg-light">Date: <?=e($todayDisplay)?></span>
</div>
<?=admin_flash_html()?>
<p class="daily-page-note mb-4">Daily records are based on attendance opened from instructor class schedules.</p>
<div class="row g-3 mb-4">
    <?php foreach ([['Enrolled students', $enrolledCount, 'bi-people', 'primary'], ['Present', $counts['present'], 'bi-check-circle', 'success'], ['Late', $counts['late'], 'bi-clock', 'warning'], ['Absent', $counts['absent'], 'bi-x-circle', 'danger'], ['Excused', $counts['excused'], 'bi-emoji-neutral', 'secondary']] as [$label, $value, $icon, $color]): ?>
    <div class="col-6 col-md"><div class="card dashboard-tile h-100"><div class="card-body"><div class="small text-secondary fw-semibold"><?=e($label)?></div><div class="h2 fw-bold mb-0 mt-2"><?=number_format((int)$value)?></div><i class="bi <?=e($icon)?> text-<?=e($color)?>"></i></div></div></div>
    <?php endforeach; ?>
</div>
<div class="row g-3 mb-4">
    <div class="col-lg-7">
        <section class="card dashboard-tile h-100"><div class="card-body p-4">
            <h2 class="h5 fw-bold mb-2">Today's attendance</h2>
            <?php if ($session): ?>
                <?php $isExpired = $session['session_status'] === 'open' && strtotime((string)$session['session_expires_at']) <= time(); ?>
                <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                    <span class="badge text-bg-<?=($session['session_status'] === 'closed' ? 'secondary' : ($isExpired || $session['session_status'] === 'expired' ? 'warning' : 'success'))?>"><?=e($isExpired ? 'Expired — finalize' : ucfirst((string)$session['session_status']))?></span>
                    <span class="small text-secondary">Session #<?= (int)$session['session_id'] ?></span>
                </div>
                <dl class="row small mb-3">
                    <dt class="col-5">Started</dt><dd class="col-7"><?=e((new DateTimeImmutable((string)$session['start_time'], $schoolTimezone))->format('m-d-Y h:i A'))?></dd>
                    <dt class="col-5">Session expiry</dt><dd class="col-7"><?=e((new DateTimeImmutable((string)$session['session_expires_at'], $schoolTimezone))->format('m-d-Y h:i A'))?></dd>
                    <dt class="col-5">Attendance records</dt><dd class="col-7"><?=number_format(array_sum($counts))?></dd>
                </dl>
                <?php if ($sessionNeedsFinalize): ?>
                    <button class="btn btn-outline-danger js-close-daily" type="button" data-session-id="<?= (int)$session['session_id'] ?>">Finalize and mark missing records Absent</button>
                <?php else: ?>
                    <p class="alert alert-success small mb-0">This historical daily session has been finalized.</p>
                <?php endif; ?>
            <?php else: ?>
                <div class="daily-session-empty py-3 px-3" role="status">
                    <p class="daily-session-empty-title fw-semibold mb-1">No attendance has been recorded today.</p>
                    <p class="daily-session-empty-copy small mb-0">Instructors open attendance from their class schedules.</p>
                </div>
            <?php endif; ?>
            <div id="daily-feedback" class="mt-3" aria-live="polite"></div>
        </div></section>
    </div>
    <div class="col-lg-5">
        <section class="card dashboard-tile h-100"><div class="card-body p-4">
            <h2 class="h5 fw-bold mb-2">Attendance method</h2>
            <p class="text-secondary mb-3">Students check in from their class notification or the Available Attendance section after the instructor starts the class.</p>
            <a class="btn btn-primary" href="<?=e(app_url('/admin/schedules.php'))?>"><i class="bi bi-calendar-week me-1"></i>View class schedules</a>
        </div></section>
    </div>
</div>
<?php if ($pendingSessions): ?>
<section class="card dashboard-tile mb-4"><div class="card-body p-3 p-md-4">
    <h2 class="h5 fw-bold mb-1">Previous daily sessions awaiting finalization</h2>
    <p class="small text-secondary">Finalize an older session to create missing Absent records. Existing attendance records are preserved.</p>
    <div class="table-responsive"><table class="table table-hover align-middle admin-responsive-table"><thead><tr><th>Date</th><th>Session</th><th>Records</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach ($pendingSessions as $pending): ?><tr>
        <td><?=e((new DateTimeImmutable((string)$pending['attendance_date'], $schoolTimezone))->format('m-d-Y'))?></td>
        <td>#<?= (int)$pending['session_id'] ?></td>
        <td><?=number_format((int)$pending['record_count'])?></td>
        <td><span class="badge text-bg-warning">Awaiting finalization</span></td>
        <td><button class="btn btn-outline-danger js-close-daily" type="button" data-session-id="<?= (int)$pending['session_id'] ?>">Finalize absences</button></td>
    </tr><?php endforeach; ?></tbody></table></div>
</div></section>
<?php endif; ?>
<section class="card dashboard-tile" aria-labelledby="daily-student-register-title">
    <div class="card-body p-3 p-md-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div><h2 class="h5 fw-bold mb-1" id="daily-student-register-title">Student daily attendance register</h2>
                <p class="small text-secondary mb-0">Student identity, course/year, current daily status and historical attendance totals for <?=e($todayDisplay)?>.</p></div>
            <span class="badge text-bg-light"><?=number_format(count($studentRegister))?> enrolled students</span>
        </div>
        <div class="table-responsive"><table class="table table-hover align-middle admin-responsive-table daily-attendance-table">
            <thead><tr><th>Student ID</th><th>Student name</th><th>Login ID</th><th>Course</th><th>Year</th><th>Section</th><th>Gender</th><th>Enrollment</th><th>Today's status</th><th>Time in</th><th>Present</th><th>Late</th><th>Absent</th><th>Excused</th><th>GPS verification</th></tr></thead>
            <tbody>
            <?php foreach ($studentRegister as $student): ?>
                <?php
                $status = (string)($student['attendance_status'] ?? '');
                if ($status === '') {
                    $statusLabel = !$session ? 'No daily session' : ($session['session_status'] === 'closed' ? 'Absent' : 'Awaiting finalization');
                    $statusColor = !$session ? 'secondary' : ($session['session_status'] === 'closed' ? 'danger' : 'warning');
                } else {
                    $statusLabel = ucfirst($status);
                    $statusColor = match ($status) { 'present' => 'success', 'late' => 'warning', 'absent' => 'danger', 'excused' => 'info', default => 'secondary' };
                }
                $fullName = trim(implode(' ', array_filter([(string)$student['first_name'], (string)($student['middle_name'] ?? ''), (string)$student['last_name']], static fn($part) => trim($part) !== '')));
                $accuracy = $student['location_accuracy_m'] !== null ? number_format((float)$student['location_accuracy_m'], 1) . ' m accuracy' : 'Not available';
                ?>
                <tr>
                    <td class="text-nowrap fw-semibold"><?=e((string)$student['student_number'])?></td>
                    <td><strong><?=e($fullName)?></strong><div class="small text-secondary">Student #<?= (int)$student['student_id'] ?></div></td>
                    <td><?=e((string)$student['login_id'])?></td>
                    <td><strong><?=e((string)$student['program_code'])?></strong><div class="small text-secondary"><?=e((string)$student['program_name'])?></div></td>
                    <td><?=e($yearLabels[(int)$student['college_year_level']] ?? 'Not set')?></td>
                    <td><?=e((string)$student['section_name'])?></td>
                    <td><?=e(ucwords(str_replace('_', ' ', (string)($student['gender'] ?? 'Not specified'))))?></td>
                    <td><span class="badge text-bg-success"><?=e(ucfirst((string)$student['enrollment_status']))?></span><div class="small text-secondary">Account: <?=e(ucfirst((string)$student['account_status']))?></div></td>
                    <td><span class="badge text-bg-<?=e($statusColor)?>"><?=e($statusLabel)?></span></td>
                    <td class="text-nowrap"><?=e($student['time_in'] ? (new DateTimeImmutable((string)$student['time_in'], $schoolTimezone))->format('h:i A') : '—')?></td>
                    <td><?=number_format((int)$student['daily_present_total'])?></td><td><?=number_format((int)$student['daily_late_total'])?></td>
                    <td><span class="badge text-bg-danger"><?=number_format((int)$student['daily_absent_total'])?></span></td>
                    <td><?=number_format((int)$student['daily_excused_total'])?></td>
                    <td><span class="small"><?=e($student['verification_status'] ? ucwords(str_replace('_', ' ', (string)$student['verification_status'])) : 'Not checked in')?></span><div class="small text-secondary"><?=e($accuracy)?></div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$studentRegister): ?><tr><td colspan="15" class="text-center text-secondary py-4">No currently enrolled students were found for the selected courses and year levels.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
</section>
<script>
(() => {
    const baseUrl = <?=json_encode(BASE_URL, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    const csrfToken = <?=json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?>;
    const feedback = document.getElementById('daily-feedback');
    function message(text, type = 'info') {
        if (!feedback) return;
        feedback.innerHTML = '';
        const box = document.createElement('div');
        box.className = `alert alert-${type} small mb-0`;
        box.textContent = text;
        feedback.appendChild(box);
    }
    document.querySelectorAll('.js-close-daily').forEach((button) => {
        button.addEventListener('click', async () => {
            if (!await window.CampusPulseDialog.confirm('Finalize this daily session and mark enrolled students without an attendance record Absent?', {title: 'Finalize daily attendance?', confirmText: 'Finalize attendance', cancelText: 'Keep session open', tone: 'warning'})) return;
            button.disabled = true;
            try {
                const response = await fetch(`${baseUrl}/api/admin_daily_session_close.php`, {
                    method: 'POST', credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: JSON.stringify({session_id: button.dataset.sessionId, csrf_token: csrfToken})
                });
                const result = await response.json();
                if (!response.ok || !result.success) throw new Error(result.message || 'Could not finalize this session.');
                message(result.message || 'Daily session finalized.', 'success');
                window.setTimeout(() => window.location.reload(), 650);
            } catch (error) {
                message(error.message || 'Could not finalize this session.', 'danger');
                button.disabled = false;
            }
        });
    });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
