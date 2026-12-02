<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/admin_activity_helpers.php';

$selectedDate = (string)($_GET['date'] ?? date('Y-m-d'));
$dateObject = DateTime::createFromFormat('Y-m-d', $selectedDate);
if (!$dateObject || $dateObject->format('Y-m-d') !== $selectedDate) {
    $selectedDate = date('Y-m-d');
}
$programId = filter_var($_GET['program_id'] ?? '0', FILTER_VALIDATE_INT);
$programId = ($programId !== false && $programId > 0) ? (int)$programId : 0;

$programs = db()->query("SELECT program_id, program_code, program_name FROM academic_programs WHERE is_active=1 ORDER BY FIELD(program_code,'IT','CS','BSBA','HM')")->fetchAll();
$collegeYearLevel = filter_var($_GET['college_year_level'] ?? '0', FILTER_VALIDATE_INT);
$collegeYearLevel = ($collegeYearLevel !== false && $collegeYearLevel >= 1 && $collegeYearLevel <= 4) ? (int)$collegeYearLevel : 0;
$collegeYearLevels = [1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'];
$studentCountSql = "SELECT COUNT(*) FROM students WHERE enrollment_status='enrolled'";
$studentCountParams = [];
if ($programId > 0) { $studentCountSql .= ' AND program_id = :program_id'; $studentCountParams['program_id'] = $programId; }
if ($collegeYearLevel > 0) { $studentCountSql .= ' AND college_year_level = :college_year_level'; $studentCountParams['college_year_level'] = $collegeYearLevel; }
$studentCountQuery = db()->prepare($studentCountSql);
$studentCountQuery->execute($studentCountParams);
$studentCount = (int)$studentCountQuery->fetchColumn();
$teacherCount = (int)db()->query('SELECT COUNT(*) FROM teachers t INNER JOIN users u ON u.user_id=t.user_id WHERE u.account_status = \'active\'')->fetchColumn();
$sectionCount = (int)db()->query("SELECT COUNT(*) FROM sections sec INNER JOIN academic_programs p ON p.program_id=sec.program_id AND p.is_active=1 INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id WHERE gl.sort_order BETWEEN 1 AND 4 AND sec.section_name LIKE '%Roster%'")->fetchColumn();

$registrationSummary = ['pending' => 0, 'students' => 0, 'teachers' => 0];
$registrationSummaryQuery = db()->query(
    "SELECT COUNT(*) AS pending_total,
            SUM(CASE WHEN role = 'student' THEN 1 ELSE 0 END) AS pending_students,
            SUM(CASE WHEN role = 'teacher' THEN 1 ELSE 0 END) AS pending_teachers
     FROM registration_requests WHERE status = 'pending'"
)->fetch();
if ($registrationSummaryQuery) {
    $registrationSummary = [
        'pending' => (int)$registrationSummaryQuery['pending_total'],
        'students' => (int)$registrationSummaryQuery['pending_students'],
        'teachers' => (int)$registrationSummaryQuery['pending_teachers'],
    ];
}

$sql = "SELECT a.status, COUNT(*) AS total
        FROM attendance a
        INNER JOIN attendance_sessions s ON s.session_id = a.session_id
        LEFT JOIN teacher_assignments ta ON ta.assignment_id = s.assignment_id
        LEFT JOIN sections sec ON sec.section_id = ta.section_id
        LEFT JOIN grade_levels subject_gl ON subject_gl.grade_level_id = sec.grade_level_id
        LEFT JOIN student_section_enrollments en
          ON en.student_id = a.student_id
         AND s.session_type = 'daily'
         AND en.start_date <= s.attendance_date
         AND (en.end_date IS NULL OR en.end_date >= s.attendance_date)
        LEFT JOIN sections daily_sec ON daily_sec.section_id = en.section_id
        LEFT JOIN grade_levels daily_gl ON daily_gl.grade_level_id = daily_sec.grade_level_id
        WHERE s.attendance_date = :attendance_date";
$params = ['attendance_date' => $selectedDate];
if ($programId > 0) {
    $sql .= " AND ((s.session_type = 'subject' AND sec.program_id = :program_subject) OR (s.session_type = 'daily' AND daily_sec.program_id = :program_daily))";
    $params['program_subject'] = $programId;
    $params['program_daily'] = $programId;
}
if ($collegeYearLevel > 0) {
    $sql .= " AND ((s.session_type = 'subject' AND subject_gl.sort_order = :year_subject) OR (s.session_type = 'daily' AND daily_gl.sort_order = :year_daily))";
    $params['year_subject'] = $collegeYearLevel;
    $params['year_daily'] = $collegeYearLevel;
}
$sql .= ' GROUP BY a.status';
$attendanceQuery = db()->prepare($sql);
$attendanceQuery->execute($params);
$attendanceCounts = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
foreach ($attendanceQuery->fetchAll() as $row) {
    $attendanceCounts[$row['status']] = (int)$row['total'];
}
$denominator = $attendanceCounts['present'] + $attendanceCounts['late'] + $attendanceCounts['absent'];
$attendancePercentage = $denominator > 0
    ? round((($attendanceCounts['present'] + $attendanceCounts['late']) / $denominator) * 100, 1)
    : 0.0;

$recentActivity = db()->query(
    'SELECT al.action, al.description, al.created_at, u.username
     FROM audit_logs al
     LEFT JOIN users u ON u.user_id = al.user_id
     ORDER BY al.created_at DESC, al.log_id DESC
     LIMIT 8'
)->fetchAll();

$dashboardTimezoneName = db()->query(
    'SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1'
)->fetchColumn();
$dashboardTimezone = new DateTimeZone(
    is_string($dashboardTimezoneName) && $dashboardTimezoneName !== '' ? $dashboardTimezoneName : APP_TIMEZONE
);
$adminActiveInstructorSessions = admin_active_instructor_sessions(
    db(),
    new DateTimeImmutable('now', $dashboardTimezone),
    $dashboardTimezone
);
$adminUnreadActivityQuery = db()->prepare(
    'SELECT notification_id, title, message
     FROM admin_activity_notifications
     WHERE recipient_user_id = :user_id AND is_read = 0
     ORDER BY notification_id DESC
     LIMIT 3'
);
$adminUnreadActivityQuery->execute(['user_id' => (int)$user['user_id']]);
$adminDashboardUnreadActivity = $adminUnreadActivityQuery->fetchAll(PDO::FETCH_ASSOC);
$adminActivityMaxIdQuery = db()->prepare(
    'SELECT COALESCE(MAX(notification_id), 0)
     FROM admin_activity_notifications
     WHERE recipient_user_id = :user_id'
);
$adminActivityMaxIdQuery->execute(['user_id' => (int)$user['user_id']]);
$adminActivityMaxId = (int)$adminActivityMaxIdQuery->fetchColumn();

$programOverviewRows = db()->query(
    "SELECT p.program_id, p.program_code, p.program_name, s.college_year_level,
            COUNT(DISTINCT CASE WHEN s.enrollment_status='enrolled' THEN s.student_id END) AS students
     FROM academic_programs p
     LEFT JOIN students s ON s.program_id=p.program_id
     WHERE p.is_active=1
     GROUP BY p.program_id,p.program_code,p.program_name,s.college_year_level
     ORDER BY FIELD(p.program_code,'IT','CS','BSBA','HM'),s.college_year_level"
)->fetchAll();
$programOverview = [];
foreach ($programOverviewRows as $row) {
    $pid=(int)$row['program_id'];
    if (!isset($programOverview[$pid])) $programOverview[$pid]=['program_id'=>$pid,'program_code'=>$row['program_code'],'program_name'=>$row['program_name'],'years'=>[1=>0,2=>0,3=>0,4=>0]];
    $yr=(int)($row['college_year_level'] ?? 1);
    if ($yr>=1 && $yr<=4) $programOverview[$pid]['years'][$yr]=(int)$row['students'];
}


// Seven-day attendance trend ending on the selected dashboard date.
$trendEnd = new DateTimeImmutable($selectedDate, new DateTimeZone(APP_TIMEZONE));
$trendStart = $trendEnd->modify('-6 days');
$trendQuery = db()->prepare(
    "SELECT s.attendance_date, COUNT(DISTINCT a.attendance_id) AS total
     FROM attendance_sessions s
     INNER JOIN attendance a ON a.session_id = s.session_id
     WHERE s.attendance_date BETWEEN :trend_start AND :trend_end
     GROUP BY s.attendance_date
     ORDER BY s.attendance_date"
);
$trendQuery->execute([
    'trend_start' => $trendStart->format('Y-m-d'),
    'trend_end' => $trendEnd->format('Y-m-d'),
]);
$trendMap = [];
$trendCursor = $trendStart;
for ($dayIndex = 0; $dayIndex < 7; $dayIndex++) {
    $trendMap[$trendCursor->format('Y-m-d')] = 0;
    $trendCursor = $trendCursor->modify('+1 day');
}
foreach ($trendQuery->fetchAll() as $trendRow) {
    $trendDate = (string)$trendRow['attendance_date'];
    if (array_key_exists($trendDate, $trendMap)) {
        $trendMap[$trendDate] = (int)$trendRow['total'];
    }
}
$trendValues = array_values($trendMap);
$trendPeak = max($trendValues ?: [0]);
$trendTickStep = max(1, (int)ceil($trendPeak / 4));
$trendMax = max(1, (int)(ceil($trendPeak / $trendTickStep) * $trendTickStep));
$trendGridIntervals = max(1, (int)ceil($trendMax / $trendTickStep));

// Attendance by course for the selected date. Daily sessions use each
// student's enrollment on that date; subject sessions use the assigned course.
$courseSql =
    "SELECT p.program_id, p.program_code, p.program_name,
            COUNT(DISTINCT a.attendance_id) AS total_records,
            COUNT(DISTINCT CASE WHEN a.status = 'present' THEN a.attendance_id END) AS present_records,
            COUNT(DISTINCT CASE WHEN a.status = 'late' THEN a.attendance_id END) AS late_records,
            COUNT(DISTINCT CASE WHEN a.status = 'absent' THEN a.attendance_id END) AS absent_records,
            COUNT(DISTINCT CASE WHEN a.status = 'excused' THEN a.attendance_id END) AS excused_records
     FROM attendance_sessions s
     INNER JOIN attendance a ON a.session_id = s.session_id
     LEFT JOIN teacher_assignments ta ON ta.assignment_id = s.assignment_id AND s.session_type = 'subject'
     LEFT JOIN sections subject_sec ON subject_sec.section_id = ta.section_id
     LEFT JOIN grade_levels subject_gl ON subject_gl.grade_level_id = subject_sec.grade_level_id
     LEFT JOIN student_section_enrollments en
       ON s.session_type = 'daily'
      AND en.student_id = a.student_id
      AND en.start_date <= s.attendance_date
      AND (en.end_date IS NULL OR en.end_date >= s.attendance_date)
     LEFT JOIN sections daily_sec ON daily_sec.section_id = en.section_id
     LEFT JOIN grade_levels daily_gl ON daily_gl.grade_level_id = daily_sec.grade_level_id
     INNER JOIN academic_programs p
       ON p.program_id = CASE WHEN s.session_type = 'subject' THEN subject_sec.program_id ELSE daily_sec.program_id END
     WHERE s.attendance_date = :course_date";
$courseParams = ['course_date' => $selectedDate];
if ($programId > 0) {
    $courseSql .= ' AND p.program_id = :course_program';
    $courseParams['course_program'] = $programId;
}
if ($collegeYearLevel > 0) {
    $courseSql .= " AND ((s.session_type = 'subject' AND subject_gl.sort_order = :course_subject_year)
                       OR (s.session_type = 'daily' AND daily_gl.sort_order = :course_daily_year))";
    $courseParams['course_subject_year'] = $collegeYearLevel;
    $courseParams['course_daily_year'] = $collegeYearLevel;
}
$courseSql .= ' GROUP BY p.program_id, p.program_code, p.program_name ORDER BY FIELD(p.program_code,\'IT\',\'CS\',\'BSBA\',\'HM\')';
$courseQuery = db()->prepare($courseSql);
$courseQuery->execute($courseParams);
$courseAttendanceByProgram = [];
foreach ($programs as $program) {
    $currentProgramId = (int)$program['program_id'];
    if ($programId > 0 && $programId !== $currentProgramId) {
        continue;
    }
    $courseAttendanceByProgram[$currentProgramId] = [
        'program_id' => $currentProgramId,
        'program_code' => (string)$program['program_code'],
        'program_name' => (string)$program['program_name'],
        'total_records' => 0,
        'present_records' => 0,
        'late_records' => 0,
        'absent_records' => 0,
        'excused_records' => 0,
    ];
}
foreach ($courseQuery->fetchAll(PDO::FETCH_ASSOC) as $courseRow) {
    $currentProgramId = (int)$courseRow['program_id'];
    if (!isset($courseAttendanceByProgram[$currentProgramId])) {
        continue;
    }
    foreach (['total_records', 'present_records', 'late_records', 'absent_records', 'excused_records'] as $countKey) {
        $courseAttendanceByProgram[$currentProgramId][$countKey] = (int)$courseRow[$countKey];
    }
}
$courseAttendanceRows = array_values($courseAttendanceByProgram);

// Gender totals are based on successful attendance only (Present + Late).
$genderSql =
    "SELECT SUM(CASE WHEN st.gender = 'male' THEN 1 ELSE 0 END) AS boys,
            SUM(CASE WHEN st.gender = 'female' THEN 1 ELSE 0 END) AS girls
     FROM attendance a
     INNER JOIN attendance_sessions s ON s.session_id = a.session_id
     INNER JOIN students st ON st.student_id = a.student_id
     WHERE s.attendance_date = :gender_date
       AND a.status IN ('present','late')";
$genderParams = ['gender_date' => $selectedDate];
if ($programId > 0) {
    $genderSql .= ' AND st.program_id = :gender_program';
    $genderParams['gender_program'] = $programId;
}
if ($collegeYearLevel > 0) {
    $genderSql .= ' AND st.college_year_level = :gender_year';
    $genderParams['gender_year'] = $collegeYearLevel;
}
$genderQuery = db()->prepare($genderSql);
$genderQuery->execute($genderParams);
$genderCounts = $genderQuery->fetch() ?: ['boys' => 0, 'girls' => 0];
$boysAttendance = (int)($genderCounts['boys'] ?? 0);
$girlsAttendance = (int)($genderCounts['girls'] ?? 0);
$totalCheckedIn = $attendanceCounts['present'] + $attendanceCounts['late'];
$selectedDateDisplay = $trendEnd->format('m-d-Y');

$schoolName = 'CampusPulse';

// Calendar navigation is independent from the selected attendance date.
$calendarTimezone = new DateTimeZone(APP_TIMEZONE);
$todayDate = (new DateTimeImmutable('now', $calendarTimezone))->format('Y-m-d');
$calendarMonthInput = $_GET['calendar_month'] ?? null;
$calendarMonthValue = is_string($calendarMonthInput) ? $calendarMonthInput : $trendEnd->format('Y-m');
$calendarMonthCandidate = DateTimeImmutable::createFromFormat('!Y-m-d', $calendarMonthValue . '-01', $calendarTimezone);
$calendarMonth = $calendarMonthCandidate && $calendarMonthCandidate->format('Y-m') === $calendarMonthValue
    ? $calendarMonthCandidate
    : $trendEnd->modify('first day of this month');
$previousCalendarMonth = $calendarMonth->modify('-1 month');
$nextCalendarMonth = $calendarMonth->modify('+1 month');
$calendarDays = array_fill(0, (int)$calendarMonth->format('N') - 1, null);
$calendarDayCount = (int)$calendarMonth->format('t');
for ($calendarDay = 1; $calendarDay <= $calendarDayCount; $calendarDay++) {
    $calendarDays[] = $calendarDay;
}
$calendarWeeks = array_chunk($calendarDays, 7);
while (count(end($calendarWeeks) ?: []) < 7) {
    $lastWeekIndex = array_key_last($calendarWeeks);
    $calendarWeeks[$lastWeekIndex][] = null;
}
$calendarQueryBase = ['program_id' => $programId, 'college_year_level' => $collegeYearLevel];
$calendarQueryBase = array_filter($calendarQueryBase, static fn($value) => (int)$value > 0);
$calendarNavigationBase = array_merge($calendarQueryBase, ['date' => $selectedDate]);
$previousCalendarHref = app_url('/admin/dashboard.php?' . http_build_query(array_merge($calendarNavigationBase, ['calendar_month' => $previousCalendarMonth->format('Y-m')])));
$nextCalendarHref = app_url('/admin/dashboard.php?' . http_build_query(array_merge($calendarNavigationBase, ['calendar_month' => $nextCalendarMonth->format('Y-m')])));

$programStudentTotals = [];
foreach ($programOverview as $programOverviewItem) {
    $programStudentTotals[(int)$programOverviewItem['program_id']] = array_sum($programOverviewItem['years']);
}

// Generate a compact, responsive SVG line chart without an external chart package.
$chartBaseWidth = 800;
$chartLeft = 56;
$chartRight = 736;
$chartTop = 22;
$chartBottom = 198;
$chartPlotWidth = $chartRight - $chartLeft;
$chartPlotHeight = $chartBottom - $chartTop;
$chartPoints = [];
$trendIndex = 0;
foreach ($trendMap as $trendDate => $trendValue) {
    $x = $chartLeft + ($trendIndex * ($chartPlotWidth / 6));
    $y = $chartBottom - (((int)$trendValue / $trendMax) * $chartPlotHeight);
    $chartPoints[] = [
        'x' => round($x, 2),
        'y' => round($y, 2),
        'value' => (int)$trendValue,
        'label' => (new DateTimeImmutable($trendDate, new DateTimeZone(APP_TIMEZONE)))->format('M j'),
        'full_label' => (new DateTimeImmutable($trendDate, new DateTimeZone(APP_TIMEZONE)))->format('F j, Y'),
    ];
    $trendIndex++;
}
$linePath = '';
foreach ($chartPoints as $pointIndex => $point) {
    $linePath .= ($pointIndex === 0 ? 'M ' : ' L ') . $point['x'] . ' ' . $point['y'];
}

$pageTitle = 'Administrator Dashboard';
require __DIR__ . '/../includes/header.php';
$adminActive = 'dashboard';
require __DIR__ . '/../includes/admin_nav.php';
?>
<div class="sjit-reference-dashboard">
    <section class="sjit-dashboard-center">
        <header class="sjit-dashboard-heading">
            <div>
                <span class="eyebrow">STUDENT ATTENDANCE</span>
                <h1>Dashboard</h1>
                <p><?= e($schoolName) ?> <span aria-hidden="true">·</span> <?= e($selectedDateDisplay) ?></p>
            </div>
            <div class="sjit-dashboard-heading-meta">
                <span class="sjit-meta-label">Total enrolled students</span>
                <strong><?= number_format($studentCount) ?></strong>
                <span class="sjit-rate-pill"><i class="bi bi-graph-up-arrow"></i> <?= number_format($attendancePercentage, 1) ?>% attendance</span>
            </div>
        </header>

        <?= admin_flash_html() ?>

        <?php if ($registrationSummary['pending'] > 0): ?>
            <section class="sjit-registration-banner" aria-label="Pending registration requests">
                <span class="sjit-banner-icon"><i class="bi bi-person-check-fill"></i></span>
                <div class="sjit-banner-copy">
                    <strong><?= number_format($registrationSummary['pending']) ?> registration request(s) need review</strong>
                    <span><?= number_format($registrationSummary['students']) ?> student(s) · <?= number_format($registrationSummary['teachers']) ?> instructor(s)</span>
                </div>
                <a href="<?= e(app_url('/admin/registrations.php')) ?>" class="sjit-text-link">Review <i class="bi bi-arrow-up-right"></i></a>
            </section>
        <?php endif; ?>

        <?php if ($adminDashboardUnreadActivity): ?>
            <section class="admin-instructor-activity-banner" aria-label="Unread instructor activity">
                <span class="admin-instructor-activity-banner-icon"><i class="bi bi-bell-fill" aria-hidden="true"></i></span>
                <div class="admin-instructor-activity-banner-copy">
                    <strong><span id="admin-dashboard-unread-count"><?= number_format((int)$adminUnreadActivity) ?></span> unread instructor activity notification(s)</strong>
                    <span><?= e((string)$adminDashboardUnreadActivity[0]['title']) ?> — <?= e((string)$adminDashboardUnreadActivity[0]['message']) ?></span>
                </div>
                <a href="<?= e(app_url('/admin/activity.php')) ?>">Review activity <i class="bi bi-arrow-up-right"></i></a>
            </section>
        <?php endif; ?>

        <form method="get" class="sjit-dashboard-filter">
            <label class="sjit-filter-field">
                <span><i class="bi bi-calendar3"></i> Attendance date</span>
                <input type="date" name="date" value="<?= e($selectedDate) ?>">
            </label>
            <label class="sjit-filter-field">
                <span><i class="bi bi-mortarboard"></i> College course</span>
                <select name="program_id">
                    <option value="0">All courses</option>
                    <?php foreach ($programs as $program): ?>
                        <option value="<?= (int)$program['program_id'] ?>" <?= $programId === (int)$program['program_id'] ? 'selected' : '' ?>><?= e($program['program_code'] . ' — ' . $program['program_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="sjit-filter-field">
                <span><i class="bi bi-layers"></i> Year level</span>
                <select name="college_year_level">
                    <option value="0">All year levels</option>
                    <?php foreach ($collegeYearLevels as $yearKey => $yearLabel): ?>
                        <option value="<?= $yearKey ?>" <?= $collegeYearLevel === $yearKey ? 'selected' : '' ?>><?= e($yearLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit" class="sjit-filter-button"><i class="bi bi-funnel"></i><span>Apply</span></button>
        </form>

        <section class="sjit-summary-card" aria-label="Attendance summary">
            <div class="sjit-summary-heading">
                <div class="sjit-summary-tabs">
                    <span class="sjit-summary-tab is-active"><?= $selectedDate === date('Y-m-d') ? "Today's attendance" : 'Selected date attendance' ?></span>
                    <a class="sjit-summary-tab" href="<?= e(app_url('/admin/dashboard.php?' . http_build_query(array_merge($calendarQueryBase, ['date' => $trendEnd->modify('-1 day')->format('Y-m-d')])))) ?>">Previous day</a>
                </div>
                <span class="sjit-summary-total">Total students: <?= number_format($studentCount) ?></span>
            </div>
            <div class="sjit-summary-metrics">
                <div class="sjit-summary-metric">
                    <span class="sjit-metric-number"><?= number_format($totalCheckedIn) ?></span>
                    <span class="sjit-metric-label">Today's attendance</span>
                    <span class="sjit-metric-note"><i class="bi bi-check-circle-fill"></i> Present + late</span>
                </div>
                <div class="sjit-summary-metric">
                    <span class="sjit-metric-number"><?= number_format($boysAttendance) ?></span>
                    <span class="sjit-metric-label">Male attendance</span>
                    <span class="sjit-metric-note">Verified check-ins</span>
                </div>
                <div class="sjit-summary-metric">
                    <span class="sjit-metric-number"><?= number_format($girlsAttendance) ?></span>
                    <span class="sjit-metric-label">Female attendance</span>
                    <span class="sjit-metric-note">Verified check-ins</span>
                </div>
                <div class="sjit-summary-metric is-absence">
                    <span class="sjit-metric-number"><?= number_format($attendanceCounts['absent']) ?></span>
                    <span class="sjit-metric-label">Total absence</span>
                    <span class="sjit-metric-note"><i class="bi bi-exclamation-circle-fill"></i> Absent records</span>
                </div>
            </div>
        </section>

        <section class="sjit-chart-panel sjit-attendance-trend-panel">
            <div class="sjit-panel-heading">
                <div>
                    <h2>Attendance Overview</h2>
                    <p>All-program attendance records across the last seven days.</p>
                </div>
                <span class="sjit-panel-icon"><i class="bi bi-activity"></i></span>
            </div>
            <div class="sjit-line-chart-wrap" data-attendance-chart>
                <span class="sjit-chart-axis-label">Attendance records</span>
                <div class="sjit-chart-plot">
                    <svg class="sjit-line-chart" viewBox="0 0 <?= $chartBaseWidth ?> 260" data-chart-base-width="<?= $chartBaseWidth ?>" data-chart-base-height="260" role="img" aria-label="Attendance records over seven days">
                        <g data-chart-geometry>
                            <?php for ($gridIndex = 0; $gridIndex <= $trendGridIntervals; $gridIndex++):
                                $gridY = $chartTop + ($chartPlotHeight * $gridIndex / $trendGridIntervals);
                                $gridValue = $trendMax - ($trendTickStep * $gridIndex);
                            ?>
                                <line x1="<?= $chartLeft ?>" y1="<?= round($gridY, 2) ?>" x2="<?= $chartRight ?>" y2="<?= round($gridY, 2) ?>" class="sjit-chart-gridline"/>
                                <text x="<?= $chartLeft - 10 ?>" y="<?= round($gridY + 4, 2) ?>" text-anchor="end" class="sjit-chart-y-label" data-chart-label><?= number_format($gridValue) ?></text>
                            <?php endfor; ?>
                            <?php if ($linePath !== ''): ?><path d="<?= e($linePath) ?>" class="sjit-chart-line" fill="none"/><?php endif; ?>
                            <?php foreach ($chartPoints as $point):
                                $pointLabel = $point['full_label'] . ': ' . number_format($point['value']) . ' attendance record(s)';
                            ?>
                                <circle
                                    cx="<?= $point['x'] ?>"
                                    cy="<?= $point['y'] ?>"
                                    r="4.5"
                                    class="sjit-chart-point"
                                    data-attendance-point
                                    data-chart-point-marker
                                    data-chart-date="<?= e($point['full_label']) ?>"
                                    data-chart-count="<?= $point['value'] ?>"
                                    tabindex="0"
                                    role="img"
                                    aria-describedby="attendanceTrendTooltip"
                                    aria-label="<?= e($pointLabel) ?>"
                                ><title><?= e($pointLabel) ?></title></circle>
                                <text x="<?= $point['x'] ?>" y="230" text-anchor="middle" class="sjit-chart-x-label" data-chart-label><?= e($point['label']) ?></text>
                            <?php endforeach; ?>
                        </g>
                    </svg>
                    <div class="sjit-chart-tooltip" id="attendanceTrendTooltip" role="tooltip" aria-hidden="true" hidden></div>
                </div>
            </div>
            <div class="sjit-chart-footer">
                <span>Last seven days</span>
                <strong><?= e($trendStart->format('M j')) ?> – <?= e($trendEnd->format('M j, Y')) ?></strong>
            </div>
        </section>

        <section class="sjit-chart-panel sjit-course-panel">
            <div class="sjit-panel-heading">
                <div>
                    <h2>Attendance by Course</h2>
                    <p>Present, late, absent and excused attendance records grouped by college program.</p>
                    <span class="sjit-course-date">Selected date: <?= e($trendEnd->format('M j, Y')) ?></span>
                </div>
                <a class="sjit-small-link" href="<?= e(app_url('/admin/reports.php')) ?>">View Reports <i class="bi bi-arrow-up-right"></i></a>
            </div>
            <?php if (!$courseAttendanceRows): ?>
                <div class="sjit-empty-chart"><i class="bi bi-mortarboard"></i><span>No courses match the current selection.</span></div>
            <?php else: ?>
                <div class="sjit-course-grid">
                    <?php foreach ($courseAttendanceRows as $courseRow): ?>
                        <article class="sjit-course-attendance-card">
                            <div class="sjit-course-card-heading">
                                <span class="sjit-course-code"><?= e($courseRow['program_code']) ?></span>
                                <h3><?= e($courseRow['program_name']) ?></h3>
                            </div>
                            <div class="sjit-course-stat-grid">
                                <div class="sjit-course-stat is-present">
                                    <span>Present</span><strong><?= number_format((int)$courseRow['present_records']) ?></strong>
                                </div>
                                <div class="sjit-course-stat is-late">
                                    <span>Late</span><strong><?= number_format((int)$courseRow['late_records']) ?></strong>
                                </div>
                                <div class="sjit-course-stat is-absent">
                                    <span>Absent</span><strong><?= number_format((int)$courseRow['absent_records']) ?></strong>
                                </div>
                                <div class="sjit-course-stat is-excused">
                                    <span>Excused</span><strong><?= number_format((int)$courseRow['excused_records']) ?></strong>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

    <section class="sjit-chart-panel admin-live-monitor-panel" id="active-class-monitor" aria-labelledby="admin-live-monitor-title">
        <div class="sjit-panel-heading">
            <div>
                <h2 id="admin-live-monitor-title">Live instructor classes</h2>
                <p>Monitor scheduled attendance sessions that are currently open.</p>
            </div>
            <span class="admin-live-monitor-status" id="admin-monitor-status" aria-live="polite">Live updates every 12 seconds</span>
        </div>
        <div class="admin-active-session-list" id="admin-active-session-list" aria-live="polite">
            <?php foreach ($adminActiveInstructorSessions as $activeSession): ?>
                <article class="admin-active-session-card" data-admin-session-id="<?= (int)$activeSession['session_id'] ?>" data-expires-at="<?= e((string)$activeSession['expires_at']) ?>">
                    <div class="admin-active-session-heading">
                        <div>
                            <span class="admin-active-session-label"><span class="admin-session-live-dot"></span>IN PROGRESS</span>
                            <h3><?= e((string)$activeSession['class_name']) ?></h3>
                        </div>
                        <span class="admin-active-checkins"><?= (int)$activeSession['checkin_count'] ?> checked in</span>
                    </div>
                    <p><?= e((string)$activeSession['subject']) ?> · <?= e((string)$activeSession['program_name']) ?> / <?= e((string)$activeSession['year_level']) ?> / <?= e((string)$activeSession['section_name']) ?></p>
                    <div class="admin-active-session-footer">
                        <span><i class="bi bi-person-badge me-1"></i><?= e((string)$activeSession['instructor_name']) ?></span>
                        <span class="admin-session-countdown" data-expires-at="<?= e((string)$activeSession['expires_at']) ?>">Calculating remaining time…</span>
                    </div>
                </article>
            <?php endforeach; ?>
            <?php if (!$adminActiveInstructorSessions): ?>
                <p class="admin-active-session-empty" id="admin-no-active-sessions">No instructor class is open right now.</p>
            <?php endif; ?>
        </div>
    </section>

    <section class="sjit-dashboard-information" aria-label="Dashboard information">
        <section class="sjit-dashboard-info-card sjit-calendar-section">
            <header class="sjit-info-card-heading sjit-calendar-heading">
                <h2>Calendar</h2>
                <div class="sjit-calendar-month-controls">
                    <a href="<?= e($previousCalendarHref) ?>" aria-label="Previous month: <?= e($previousCalendarMonth->format('F Y')) ?>"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
                    <strong><?= e($calendarMonth->format('F Y')) ?></strong>
                    <a href="<?= e($nextCalendarHref) ?>" aria-label="Next month: <?= e($nextCalendarMonth->format('F Y')) ?>"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                </div>
            </header>
            <div class="sjit-calendar-grid" role="group" aria-label="Select attendance date">
                <?php foreach (['Mon','Tue','Wed','Thu','Fri','Sat','Sun'] as $weekday): ?>
                    <span class="sjit-calendar-weekday"><?= e($weekday) ?></span>
                <?php endforeach; ?>
                <?php foreach ($calendarWeeks as $week): foreach ($week as $calendarDay): ?>
                    <?php if ($calendarDay === null): ?>
                        <span class="sjit-calendar-empty" aria-hidden="true"></span>
                    <?php else:
                        $calendarDateValue = $calendarMonth->setDate((int)$calendarMonth->format('Y'), (int)$calendarMonth->format('n'), (int)$calendarDay)->format('Y-m-d');
                        $calendarIsSelected = $calendarDateValue === $selectedDate;
                        $calendarIsToday = $calendarDateValue === $todayDate;
                        $calendarHref = app_url('/admin/dashboard.php?' . http_build_query(array_merge($calendarQueryBase, ['date' => $calendarDateValue])));
                    ?>
                        <a class="sjit-calendar-day<?= $calendarIsToday ? ' is-today' : '' ?><?= $calendarIsSelected ? ' is-selected' : '' ?>" href="<?= e($calendarHref) ?>" aria-label="<?= e((new DateTimeImmutable($calendarDateValue))->format('F j, Y')) ?>"<?= $calendarIsToday ? ' aria-current="date"' : '' ?>><?= (int)$calendarDay ?></a>
                    <?php endif; ?>
                <?php endforeach; endforeach; ?>
            </div>
            <a class="sjit-calendar-today" href="<?= e(app_url('/admin/dashboard.php?' . http_build_query(array_merge($calendarQueryBase, ['date' => $todayDate])))) ?>">Go to Today <i class="bi bi-arrow-right"></i></a>
        </section>

        <section class="sjit-dashboard-info-card sjit-activity-section">
            <header class="sjit-info-card-heading">
                <h2>Recent Activities</h2>
                <span>Latest</span>
            </header>
            <?php if (!$recentActivity): ?>
                <p class="sjit-aside-empty">No activities have been recorded yet.</p>
            <?php else: ?>
                <div class="sjit-activity-list">
                    <?php foreach ($recentActivity as $activity):
                        try { $activityDate = new DateTimeImmutable((string)$activity['created_at'], new DateTimeZone(APP_TIMEZONE)); $activityTimeLabel = $activityDate->format('H:i'); $activityDateLabel = $activityDate->format('m-d-Y'); }
                        catch (Throwable $activityDateError) { $activityTimeLabel = ''; $activityDateLabel = ''; }
                    ?>
                        <article class="sjit-activity-item">
                            <span class="sjit-activity-time"><?= e($activityTimeLabel) ?></span>
                            <div class="sjit-activity-marker"><i class="bi bi-dot"></i></div>
                            <div class="sjit-activity-copy">
                                <strong><?= e((string)$activity['action']) ?></strong>
                                <p><?= e((string)$activity['description']) ?></p>
                                <small><?= e((string)($activity['username'] ?? 'System')) ?> · <?= e($activityDateLabel) ?></small>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <a class="sjit-aside-view-all" href="<?= e(app_url('/admin/audit_logs.php')) ?>">View Activity Log <i class="bi bi-arrow-up-right"></i></a>
        </section>

        <section class="sjit-dashboard-info-card sjit-course-overview-section">
            <header class="sjit-info-card-heading">
                <h2>Course Overview</h2>
                <span>Enrolled</span>
            </header>
            <div class="sjit-program-list">
                <?php foreach ($programOverview as $program):
                    $programTotal = (int)($programStudentTotals[(int)$program['program_id']] ?? 0);
                ?>
                    <a class="sjit-program-item" href="<?= e(app_url('/admin/students.php?program_id=' . (int)$program['program_id'])) ?>">
                        <span class="sjit-program-code"><?= e($program['program_code']) ?></span>
                        <span class="sjit-program-detail"><strong><?= e($program['program_name']) ?></strong><span><?= number_format($programTotal) ?> enrolled student(s)</span></span>
                    </a>
                <?php endforeach; ?>
                <?php if (!$programOverview): ?><p class="sjit-aside-empty">No active courses configured.</p><?php endif; ?>
            </div>
        </section>
    </section>
    </section>
</div>
<div class="admin-activity-toast-region" id="admin-activity-toast-region" aria-live="polite" aria-atomic="false"></div>
<script>
(() => {
    const chart = document.querySelector('[data-attendance-chart]');
    const plot = chart?.querySelector('.sjit-chart-plot');
    const tooltip = plot?.querySelector('.sjit-chart-tooltip');
    const svg = plot?.querySelector('.sjit-line-chart');
    const geometry = svg?.querySelector('[data-chart-geometry]');
    if (!chart || !plot || !tooltip || !svg || !geometry) return;

    const baseWidth = Number(svg.dataset.chartBaseWidth);
    const baseHeight = Number(svg.dataset.chartBaseHeight);

    function resizeChart() {
        const plotWidth = plot.clientWidth;
        if (!plotWidth || !baseWidth || !baseHeight) return;

        const chartHeight = Math.max(240, Math.min(360, plotWidth * 0.34));
        const viewBoxWidth = (plotWidth / chartHeight) * baseHeight;
        const horizontalScale = viewBoxWidth / baseWidth;
        svg.setAttribute('viewBox', `0 0 ${viewBoxWidth.toFixed(2)} ${baseHeight}`);
        svg.style.height = `${chartHeight.toFixed(0)}px`;
        geometry.setAttribute('transform', `scale(${horizontalScale} 1)`);

        geometry.querySelectorAll('[data-chart-label]').forEach((label) => {
            const x = Number(label.getAttribute('x'));
            label.setAttribute('transform', `translate(${x} 0) scale(${1 / horizontalScale} 1) translate(${-x} 0)`);
        });
        geometry.querySelectorAll('[data-chart-point-marker]').forEach((marker) => {
            const x = Number(marker.getAttribute('cx'));
            const y = Number(marker.getAttribute('cy'));
            marker.setAttribute('transform', `translate(${x} ${y}) scale(${1 / horizontalScale} 1) translate(${-x} ${-y})`);
        });
    }

    let chartResizeFrame = 0;
    function scheduleChartResize() {
        if (chartResizeFrame) cancelAnimationFrame(chartResizeFrame);
        chartResizeFrame = requestAnimationFrame(() => {
            chartResizeFrame = 0;
            resizeChart();
        });
    }

    resizeChart();
    if (window.ResizeObserver) {
        chart.attendanceResizeObserver = new ResizeObserver(scheduleChartResize);
        chart.attendanceResizeObserver.observe(plot);
    }
    window.addEventListener('resize', scheduleChartResize);

    function hideTooltip() {
        tooltip.hidden = true;
        tooltip.setAttribute('aria-hidden', 'true');
    }

    function showTooltip(point) {
        const count = Number(point.dataset.chartCount);
        const date = point.dataset.chartDate || '';
        tooltip.textContent = `${date}: ${count.toLocaleString()} attendance record${count === 1 ? '' : 's'}`;
        tooltip.hidden = false;
        tooltip.setAttribute('aria-hidden', 'false');

        const pointRect = point.getBoundingClientRect();
        const plotRect = plot.getBoundingClientRect();
        const halfTooltip = tooltip.offsetWidth / 2;
        const centerX = pointRect.left + pointRect.width / 2 - plotRect.left;
        const centerY = pointRect.top + pointRect.height / 2 - plotRect.top;
        const left = Math.min(plot.clientWidth - halfTooltip - 6, Math.max(halfTooltip + 6, centerX));
        tooltip.style.left = `${left}px`;
        tooltip.style.top = `${Math.max(tooltip.offsetHeight + 6, centerY - 8)}px`;
    }

    chart.querySelectorAll('[data-attendance-point]').forEach((point) => {
        point.addEventListener('pointerenter', () => showTooltip(point));
        point.addEventListener('pointerleave', hideTooltip);
        point.addEventListener('focus', () => showTooltip(point));
        point.addEventListener('blur', hideTooltip);
    });
})();
</script>
<script>
(() => {
    const csrfToken = <?= json_encode(csrf_token()) ?>;
    const feedEndpoint = <?= json_encode(app_url('/api/admin_activity_feed.php')) ?>;
    const activityPage = <?= json_encode(app_url('/admin/activity.php')) ?>;
    const sessionHost = document.getElementById('admin-active-session-list');
    const status = document.getElementById('admin-monitor-status');
    const toastRegion = document.getElementById('admin-activity-toast-region');
    const sidebarBadge = document.getElementById('admin-activity-sidebar-badge');
    const sidebarActivityLink = document.getElementById('admin-activity-sidebar-link');
    const topbarDot = document.getElementById('admin-activity-topbar-dot');
    const topbarLink = document.getElementById('admin-activity-topbar-link');
    const dashboardUnread = document.getElementById('admin-dashboard-unread-count');
    const activityBanner = document.querySelector('.admin-instructor-activity-banner');
    let lastActivityId = <?= (int)$adminActivityMaxId ?>;
    let requestInFlight = false;

    function updateUnreadCount(count) {
        const unreadCount = Math.max(0, Number(count) || 0);
        if (sidebarBadge) {
            sidebarBadge.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
            sidebarBadge.hidden = unreadCount === 0;
            sidebarBadge.setAttribute('aria-label', `${unreadCount} unread instructor activity notifications`);
        }
        if (sidebarActivityLink) sidebarActivityLink.classList.toggle('has-sidebar-activity', unreadCount > 0);
        if (topbarDot) topbarDot.hidden = unreadCount === 0;
        if (activityBanner && unreadCount === 0) activityBanner.hidden = true;
        if (topbarLink) {
            topbarLink.setAttribute('aria-label', `Instructor activity${unreadCount > 0 ? `, ${unreadCount} unread` : ''}`);
        }
        if (dashboardUnread) dashboardUnread.textContent = unreadCount.toLocaleString();
    }

    function showActivityToast(notification) {
        if (!toastRegion) return;
        const toast = document.createElement('article');
        toast.className = 'admin-activity-toast';
        toast.setAttribute('role', 'status');
        const icon = document.createElement('span');
        icon.className = 'admin-activity-toast-icon';
        const glyph = document.createElement('i');
        glyph.className = `bi ${notification.activity_type === 'attendance_started' ? 'bi-play-circle-fill' : 'bi-calendar-plus-fill'}`;
        glyph.setAttribute('aria-hidden', 'true');
        icon.appendChild(glyph);
        const copy = document.createElement('div');
        copy.className = 'admin-activity-toast-copy';
        const title = document.createElement('strong');
        title.textContent = notification.title;
        const message = document.createElement('span');
        message.textContent = notification.message;
        const link = document.createElement('a');
        link.href = activityPage;
        link.textContent = 'Review activity';
        copy.append(title, message, link);
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'admin-activity-toast-close';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '×';
        close.addEventListener('click', () => toast.remove());
        toast.append(icon, copy, close);
        toastRegion.appendChild(toast);
        window.setTimeout(() => toast.remove(), 10000);
    }

    function renderActiveSessions(sessions) {
        if (!sessionHost) return;
        sessionHost.replaceChildren();
        if (!Array.isArray(sessions) || sessions.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'admin-active-session-empty';
            empty.id = 'admin-no-active-sessions';
            empty.textContent = 'No instructor class is open right now.';
            sessionHost.appendChild(empty);
            return;
        }

        for (const session of sessions) {
            const card = document.createElement('article');
            card.className = 'admin-active-session-card';
            card.dataset.adminSessionId = String(session.session_id);
            card.dataset.expiresAt = String(session.expires_at);

            const heading = document.createElement('div');
            heading.className = 'admin-active-session-heading';
            const titleGroup = document.createElement('div');
            const label = document.createElement('span');
            label.className = 'admin-active-session-label';
            const dot = document.createElement('span');
            dot.className = 'admin-session-live-dot';
            label.append(dot, document.createTextNode('IN PROGRESS'));
            const title = document.createElement('h3');
            title.textContent = session.class_name;
            titleGroup.append(label, title);
            const count = document.createElement('span');
            count.className = 'admin-active-checkins';
            count.textContent = `${Number(session.checkin_count) || 0} checked in`;
            heading.append(titleGroup, count);

            const details = document.createElement('p');
            details.textContent = `${session.subject} · ${session.program_name} / ${session.year_level} / ${session.section_name}`;
            const footer = document.createElement('div');
            footer.className = 'admin-active-session-footer';
            const instructor = document.createElement('span');
            instructor.textContent = `Instructor: ${session.instructor_name}`;
            const countdown = document.createElement('span');
            countdown.className = 'admin-session-countdown';
            countdown.dataset.expiresAt = String(session.expires_at);
            footer.append(instructor, countdown);
            card.append(heading, details, footer);
            sessionHost.appendChild(card);
        }
        updateSessionCountdowns();
    }

    function updateSessionCountdowns() {
        document.querySelectorAll('.admin-session-countdown[data-expires-at]').forEach((timer) => {
            const expiry = Date.parse(timer.dataset.expiresAt || '');
            if (!Number.isFinite(expiry)) {
                timer.textContent = 'Time unavailable';
                return;
            }
            const seconds = Math.max(0, Math.ceil((expiry - Date.now()) / 1000));
            const minutes = String(Math.floor(seconds / 60)).padStart(2, '0');
            const remainder = String(seconds % 60).padStart(2, '0');
            timer.textContent = seconds > 0 ? `${minutes}:${remainder} remaining` : 'Attendance window ending';
        });
    }

    async function pollActivity() {
        if (requestInFlight) return;
        requestInFlight = true;
        try {
            const response = await fetch(feedEndpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
                body: JSON.stringify({csrf_token: csrfToken, after_id: lastActivityId})
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || `Live activity returned HTTP ${response.status}.`);
            }
            for (const notification of (result.notifications || [])) {
                lastActivityId = Math.max(lastActivityId, Number(notification.notification_id) || 0);
                showActivityToast(notification);
            }
            updateUnreadCount(result.unread_count);
            renderActiveSessions(result.active_sessions);
            if (status) status.textContent = `Updated ${new Date().toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'})}`;
        } catch (error) {
            if (status) status.textContent = 'Live updates paused; refresh the dashboard to reconnect.';
        } finally {
            requestInFlight = false;
        }
    }

    updateSessionCountdowns();
    window.setInterval(updateSessionCountdowns, 1000);
    pollActivity();
    window.setInterval(pollActivity, 12000);
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
