<?php
// Keep PHP errors in the server log rather than exposing details to dashboard visitors.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/teacher_helpers.php';

$pdo = db();
$teacher = teacher_profile((int) $user['user_id']);
$pageTitle = 'Instructor Dashboard';
require __DIR__ . '/../includes/header.php';
$teacherActive = 'dashboard';
require __DIR__ . '/../includes/teacher_nav.php';
?>

<?php if (!$teacher): ?>
    <div class="alert alert-danger">
        <h1 class="h5">Instructor profile not found</h1>
        Your login account does not have a matching instructor profile. Ask the administrator to check the instructor account setup.
    </div>
<?php else: ?>
    <?php
    $teacherId = (int) $teacher['teacher_id'];
    $yearLabels = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year', 4 => 'Fourth Year'];

    $excuseSummaryQuery = $pdo->prepare(
        "SELECT COUNT(*) AS total,
                SUM(req.status = 'pending') AS pending,
                SUM(req.status = 'approved') AS approved,
                SUM(req.status = 'rejected') AS rejected
         FROM absence_excuse_requests req
         WHERE req.instructor_id = :teacher_id
           AND EXISTS (
               SELECT 1
               FROM attendance att
               INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
               INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
                   AND ta.teacher_id = req.instructor_id
                   AND ta.subject_id = req.subject_id
                   AND ta.assignment_status = 'active'
               WHERE att.attendance_id = req.attendance_id
           )"
    );
    $excuseSummaryQuery->execute(['teacher_id' => $teacherId]);
    $excuseSummary = $excuseSummaryQuery->fetch(PDO::FETCH_ASSOC) ?: [
        'total' => 0,
        'pending' => 0,
        'approved' => 0,
        'rejected' => 0,
    ];

    $clockSettings = $pdo->query(
        "SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC) ?: [];
    $timezoneName = (string) ($clockSettings['timezone_name'] ?? 'Asia/Manila');
    try {
        $schoolTimezone = new DateTimeZone($timezoneName);
    } catch (Throwable $exception) {
        $schoolTimezone = new DateTimeZone('Asia/Manila');
    }
    $schoolNow = new DateTimeImmutable('now', $schoolTimezone);
    $schoolNowText = $schoolNow->format('Y-m-d H:i:s');
    $todayNumber = (int) $schoolNow->format('N');

    $classCountQuery = $pdo->prepare(
        "SELECT COUNT(*)
         FROM teacher_assignments ta
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id AND p.is_active = 1
         WHERE ta.teacher_id = :teacher_id
           AND ta.assignment_status = 'active'"
    );
    $classCountQuery->execute(['teacher_id' => $teacherId]);
    $classCount = (int) $classCountQuery->fetchColumn();

    $studentCountQuery = $pdo->prepare(
        "SELECT COUNT(DISTINCT en.student_id)
         FROM teacher_assignments ta
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id AND p.is_active = 1
         INNER JOIN student_section_enrollments en ON en.section_id = ta.section_id AND en.active_student_id IS NOT NULL
         INNER JOIN students st ON st.student_id = en.student_id
         WHERE ta.teacher_id = :teacher_id
           AND ta.assignment_status = 'active'
           AND st.enrollment_status = 'enrolled'"
    );
    $studentCountQuery->execute(['teacher_id' => $teacherId]);
    $studentCount = (int) $studentCountQuery->fetchColumn();

    $todayCountQuery = $pdo->prepare(
        "SELECT COUNT(*)
         FROM schedules sch
         INNER JOIN teacher_assignments ta ON ta.assignment_id = sch.assignment_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id AND p.is_active = 1
         WHERE ta.teacher_id = :teacher_id
           AND ta.assignment_status = 'active'
           AND sch.day_of_week = :day_number
           AND sch.is_cancelled = 0"
    );
    $todayCountQuery->execute([
        'teacher_id' => $teacherId,
        'day_number' => $todayNumber,
    ]);
    $todayScheduleCount = (int) $todayCountQuery->fetchColumn();

    $openSessionQuery = $pdo->prepare(
        "SELECT COUNT(*)
         FROM attendance_sessions
         WHERE teacher_id = :teacher_id
           AND session_status = 'open'
           AND session_expires_at >= :school_now"
    );
    $openSessionQuery->execute([
        'teacher_id' => $teacherId,
        'school_now' => $schoolNowText,
    ]);
    $openSessionCount = (int) $openSessionQuery->fetchColumn();

    $todayScheduleQuery = $pdo->prepare(
        "SELECT sch.schedule_id, sch.start_time, sch.end_time, sch.room,
                s.subject_code, s.subject_name, sec.section_name,
                gl.sort_order AS year_level_order, p.program_code, p.program_name,
                ta.assignment_id, ta.assignment_status
         FROM schedules sch
         INNER JOIN teacher_assignments ta ON ta.assignment_id = sch.assignment_id
         INNER JOIN subjects s ON s.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id AND p.is_active = 1
         WHERE ta.teacher_id = :teacher_id
           AND ta.assignment_status = 'active'
           AND sch.day_of_week = :day_number
           AND sch.is_cancelled = 0
         ORDER BY sch.start_time, gl.sort_order, sec.section_name"
    );
    $todayScheduleQuery->execute([
        'teacher_id' => $teacherId,
        'day_number' => $todayNumber,
    ]);
    $todaySchedules = $todayScheduleQuery->fetchAll(PDO::FETCH_ASSOC);

    $liveSessionsQuery = $pdo->prepare(
        "SELECT ses.session_id, sch.class_name, sub.subject_code, sub.subject_name,
                sec.section_name, p.program_code, p.program_name,
                gl.sort_order AS year_level_order,
                COUNT(att.attendance_id) AS attendance_count
         FROM attendance_sessions ses
         INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         INNER JOIN schedules sch ON sch.schedule_id = ses.schedule_id
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id AND p.is_active = 1
         LEFT JOIN attendance att ON att.session_id = ses.session_id
         WHERE ses.teacher_id = :teacher_id
           AND ses.session_type = 'subject'
           AND ses.session_status = 'open'
           AND ses.session_expires_at > :school_now
           AND sch.is_cancelled = 0
         GROUP BY ses.session_id, sch.class_name, sub.subject_code, sub.subject_name,
                  sec.section_name, p.program_code, p.program_name, gl.sort_order
         ORDER BY ses.start_time DESC"
    );
    $liveSessionsQuery->execute([
        'teacher_id' => $teacherId,
        'school_now' => $schoolNowText,
    ]);
    $liveSessions = $liveSessionsQuery->fetchAll(PDO::FETCH_ASSOC);

    $recentQuery = $pdo->prepare(
        "SELECT ses.session_id, ses.attendance_date, ses.session_status,
                s.subject_code, s.subject_name, sec.section_name,
                gl.sort_order AS year_level_order, p.program_code, p.program_name,
                COUNT(att.attendance_id) AS records_count,
                SUM(CASE WHEN att.status = 'present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN att.status = 'late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN att.status = 'absent' THEN 1 ELSE 0 END) AS absent_count
         FROM attendance_sessions ses
         INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         INNER JOIN subjects s ON s.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id AND p.is_active = 1
         LEFT JOIN attendance att ON att.session_id = ses.session_id
         WHERE ses.teacher_id = :teacher_id
           AND ta.assignment_status = 'active'
         GROUP BY ses.session_id, ses.attendance_date, ses.session_status,
                  s.subject_code, s.subject_name, sec.section_name,
                  gl.sort_order, p.program_code, p.program_name
         ORDER BY ses.attendance_date DESC, ses.start_time DESC
         LIMIT 5"
    );
    $recentQuery->execute(['teacher_id' => $teacherId]);
    $recentSessions = $recentQuery->fetchAll(PDO::FETCH_ASSOC);

    $teacherGpsDiagnosticsEnabled = defined('GPS_DIAGNOSTICS_ENABLED')
        ? (bool) constant('GPS_DIAGNOSTICS_ENABLED')
        : false;
    ?>

    <div class="dashboard-heading mb-4">
        <span class="eyebrow">INSTRUCTOR WORKSPACE</span>
        <h1 class="h2 fw-bold mb-1">
            Welcome, <?= e(trim((string) $teacher['first_name'] . ' ' . (string) $teacher['last_name'])) ?>
        </h1>
        <p class="text-secondary mb-0">Here is an overview of your assigned classes and teaching schedule.</p>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3">
            <div class="card dashboard-tile h-100"><div class="card-body">
                <div class="text-secondary small">Active classes</div>
                <div class="display-6 fw-bold"><?= $classCount ?></div>
                <div class="small text-secondary">Assigned to you</div>
            </div></div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card dashboard-tile h-100"><div class="card-body">
                <div class="text-secondary small">Enrolled students</div>
                <div class="display-6 fw-bold"><?= $studentCount ?></div>
                <div class="small text-secondary">Across active classes</div>
            </div></div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card dashboard-tile h-100"><div class="card-body">
                <div class="text-secondary small">Today's classes</div>
                <div class="display-6 fw-bold"><?= $todayScheduleCount ?></div>
                <div class="small text-secondary"><?= e($schoolNow->format('l, F j, Y')) ?></div>
            </div></div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card dashboard-tile h-100"><div class="card-body">
                <div class="text-secondary small">Open sessions</div>
                <div class="display-6 fw-bold"><?= $openSessionCount ?></div>
                <div class="small text-secondary">Not yet expired</div>
            </div></div>
        </div>
        <div class="col-12 col-xl-4">
            <a class="card dashboard-tile h-100 text-decoration-none" href="<?= e(app_url('/teacher/absence_excuses.php')) ?>">
                <div class="card-body">
                    <div class="text-secondary small">Absence excuse requests</div>
                    <div class="display-6 fw-bold"><?= number_format((int) $excuseSummary['total']) ?></div>
                    <div class="small">
                        <span class="text-warning"><?= number_format((int) $excuseSummary['pending']) ?> pending</span>
                        · <span class="text-success"><?= number_format((int) $excuseSummary['approved']) ?> approved</span>
                        · <span class="text-danger"><?= number_format((int) $excuseSummary['rejected']) ?> rejected</span>
                    </div>
                </div>
            </a>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-xl-7">
            <div class="card dashboard-tile h-100"><div class="card-body">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <h2 class="h5 fw-bold mb-0">Today's schedule</h2>
                    <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/teacher/schedules.php')) ?>">Full schedule</a>
                </div>
                <?php if (!$todaySchedules): ?>
                    <div class="text-center text-secondary py-4">
                        <i class="bi bi-calendar2-check fs-2 d-block mb-2"></i>
                        No classes are scheduled for today.
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead><tr><th>Time</th><th>Subject / class</th><th>Room</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($todaySchedules as $schedule): ?>
                                <tr>
                                    <td class="text-nowrap">
                                        <strong><?= e(substr((string) $schedule['start_time'], 0, 5)) ?></strong>
                                        <div class="small text-secondary"><?= e(substr((string) $schedule['end_time'], 0, 5)) ?></div>
                                    </td>
                                    <td>
                                        <?= e($schedule['subject_code'] . ' · ' . $schedule['subject_name']) ?>
                                        <div class="small text-secondary">
                                            <?= e(($schedule['program_name'] ?? 'Course not set') . ' / ' . ($yearLabels[(int) $schedule['year_level_order']] ?? 'Year not set') . ' / ' . $schedule['section_name']) ?>
                                        </div>
                                    </td>
                                    <td><?= e($schedule['room'] ?: '—') ?></td>
                                    <td>
                                        <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/teacher/class.php?assignment_id=' . (int) $schedule['assignment_id'])) ?>">View</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div></div>
        </div>

        <div class="col-xl-5">
            <div class="card dashboard-tile h-100"><div class="card-body">
                <h2 class="h5 fw-bold mb-3">Quick access</h2>
                <div class="d-grid gap-2">
                    <a class="btn btn-outline-primary text-start" href="<?= e(app_url('/teacher/classes.php')) ?>"><i class="bi bi-people me-2"></i>View my classes</a>
                    <a class="btn btn-outline-primary text-start" href="<?= e(app_url('/teacher/schedules.php')) ?>"><i class="bi bi-calendar-week me-2"></i>View teaching schedule</a>
                    <a class="btn btn-outline-primary text-start" href="<?= e(app_url('/teacher/attendance.php')) ?>"><i class="bi bi-clipboard-check me-2"></i>View attendance history</a>
                    <a class="btn btn-outline-primary text-start" href="<?= e(app_url('/teacher/schedules.php')) ?>"><i class="bi bi-calendar-check me-2"></i>Create class schedule / start attendance</a>
                </div>
                <div class="alert alert-info small mt-3 mb-0">
                    Create a named class schedule for one of your assigned subjects. Students receive an in-portal notification. When class begins, open attendance so students can press Mark Present from their portal.
                </div>
            </div></div>
        </div>
    </div>

    <div class="card dashboard-tile mt-4"><div class="card-body">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Live class attendance</h2>
                <p class="small text-secondary mb-0">Students who press Mark Me Present in their portal appear here automatically.</p>
            </div>
            <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/teacher/schedules.php')) ?>">Manage schedules</a>
        </div>
        <div class="alert alert-light border mb-3" id="teacher-no-live-sessions" <?= $liveSessions ? 'hidden' : '' ?>>
            No attendance session is currently open. Start attendance from your teaching schedule when class begins.
        </div>
        <div class="row g-3" id="teacher-dashboard-live-sessions">
            <?php foreach ($liveSessions as $live): ?>
                <div class="col-lg-6">
                    <div class="border rounded-3 p-3 h-100 teacher-live-session" data-session-id="<?= (int) $live['session_id'] ?>">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <div class="fw-bold"><?= e($live['class_name']) ?></div>
                                <div class="small text-secondary"><?= e($live['subject_code'] . ' · ' . $live['subject_name']) ?></div>
                                <div class="small text-secondary"><?= e($live['program_name'] . ' / ' . ($yearLabels[(int) $live['year_level_order']] ?? 'Year not set') . ' / ' . $live['section_name']) ?></div>
                            </div>
                            <span class="badge text-bg-success">Attendance open</span>
                        </div>
                        <div class="mt-2"><span class="badge text-bg-success live-count"><?= (int) $live['attendance_count'] ?> check-in(s)</span></div>
                        <div class="small mt-2 teacher-live-records" aria-live="polite">Loading student check-ins…</div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div></div>

    <div class="card dashboard-tile mt-4" id="teacher-checkin-review-card">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <div>
                    <h2 class="h5 fw-bold mb-1">Attendance inspections</h2>
                    <p class="small text-secondary mb-0">Review student check-ins outside the configured campus radius or with GPS accuracy too low for automatic verification.</p>
                </div>
                <span class="badge text-bg-warning" id="teacher-checkin-review-count">Loading…</span>
            </div>
            <div id="teacher-checkin-review-list" aria-live="polite"><div class="small text-secondary">Loading review requests…</div></div>
            <p class="small text-secondary mt-3 mb-0">
                Approve only after confirming the student is physically in class. An approved request is recorded as a MANUAL OVERRIDE and added to the attendance correction history.
            </p>
        </div>
    </div>

    <div id="teacher-attendance-toast-region" aria-live="polite" aria-atomic="false"></div>

    <style>
        /* Compact, readable notifications that stay below the dashboard header. */
        #teacher-attendance-toast-region {
            position: fixed;
            top: 5.25rem;
            right: 1rem;
            left: auto;
            z-index: 1095;
            width: min(410px, calc(100vw - 2rem));
            max-height: calc(100vh - 6.25rem);
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: .65rem;
            padding: 0;
            pointer-events: none;
        }
        .campuspulse-toast {
            display: grid;
            grid-template-columns: 32px minmax(0, 1fr) 28px;
            align-items: start;
            gap: .75rem;
            width: 100%;
            box-sizing: border-box;
            padding: .9rem 1rem;
            color: #f8fafc;
            background: rgba(31, 41, 36, .98);
            border: 1px solid rgba(148, 163, 184, .26);
            border-left: 4px solid #35a66b;
            border-radius: 13px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, .32);
            backdrop-filter: blur(12px);
            pointer-events: auto;
            opacity: 0;
            transform: translateY(-8px);
            transition: opacity .18s ease, transform .18s ease;
        }
        .campuspulse-toast.is-visible {
            opacity: 1;
            transform: translateY(0);
        }
        .campuspulse-toast.is-hiding {
            opacity: 0;
            transform: translateY(-6px);
        }
        .campuspulse-toast--warning {
            border-left-color: #e0a52b;
        }
        .campuspulse-toast--danger {
            border-left-color: #dc6262;
        }
        .campuspulse-toast-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 30px;
            height: 30px;
            margin-top: 1px;
            border-radius: 50%;
            color: #baf3ce;
            background: rgba(53, 166, 107, .18);
            font-size: 16px;
            font-weight: 800;
        }
        .campuspulse-toast--warning .campuspulse-toast-icon {
            color: #ffe2a3;
            background: rgba(224, 165, 43, .18);
        }
        .campuspulse-toast--danger .campuspulse-toast-icon {
            color: #ffc5c5;
            background: rgba(220, 98, 98, .18);
        }
        .campuspulse-toast-content { min-width: 0; }
        .campuspulse-toast-title {
            margin: 0 0 .2rem;
            color: #fff;
            font-size: .9rem;
            font-weight: 700;
            line-height: 1.35;
            overflow-wrap: anywhere;
        }
        .campuspulse-toast-detail {
            margin: 0;
            color: #e2e8f0;
            font-size: .82rem;
            line-height: 1.45;
            overflow-wrap: anywhere;
        }
        .campuspulse-toast-meta {
            display: block;
            margin-top: .3rem;
            color: #aebdb3;
            font-size: .74rem;
            line-height: 1.4;
            overflow-wrap: anywhere;
        }
        .campuspulse-toast-close {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 26px;
            height: 26px;
            padding: 0;
            border: 0;
            border-radius: 7px;
            color: #cbd5e1;
            background: transparent;
            font-size: 1.2rem;
            line-height: 1;
            cursor: pointer;
        }
        .campuspulse-toast-close:hover {
            color: #fff;
            background: rgba(255, 255, 255, .1);
        }
        @media (max-width: 575.98px) {
            #teacher-attendance-toast-region {
                top: 5rem;
                right: .75rem;
                width: calc(100vw - 1.5rem);
                max-height: calc(100vh - 5.75rem);
            }
        }

        .teacher-checkin-leaflet-map {
            width: 100%;
            height: 360px;
            min-height: 280px;
            border-radius: 10px;
            z-index: 1;
        }
        .campuspulse-leaflet-control {
            background: #fff;
            color: #212529;
            border-radius: 7px;
            padding: 8px 10px;
            box-shadow: 0 1px 5px rgba(0, 0, 0, .25);
            font-size: 12px;
            line-height: 1.5;
        }
        .campuspulse-leaflet-control button {
            white-space: nowrap;
        }
        .teacher-checkin-map-status {
            padding: 10px;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            background: #f8f9fa;
        }
    </style>

    <script>
    (() => {
        'use strict';

        const csrf = <?= json_encode(csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const attendanceFeedEndpoint = <?= json_encode(app_url('/api/teacher_session_attendance_feed.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const sessionsEndpoint = <?= json_encode(app_url('/api/teacher_live_sessions.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const reviewFeedEndpoint = <?= json_encode(app_url('/api/teacher_checkin_requests.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const reviewActionEndpoint = <?= json_encode(app_url('/api/teacher_checkin_request_review.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const gpsDiagnosticsEnabled = <?= json_encode($teacherGpsDiagnosticsEnabled) ?>;

        const sessionsContainer = document.getElementById('teacher-dashboard-live-sessions');
        const noSessionsMessage = document.getElementById('teacher-no-live-sessions');
        const reviewList = document.getElementById('teacher-checkin-review-list');
        const reviewCount = document.getElementById('teacher-checkin-review-count');
        const gpsReviewSidebarLink = document.getElementById('teacher-gps-review-sidebar-link');
        const gpsReviewSidebarBadge = document.getElementById('teacher-gps-review-sidebar-badge');
        const toastRegion = document.getElementById('teacher-attendance-toast-region');

        const lastSeenBySession = new Map();
        const initializedSessions = new Set();
        let reviewActionBusy = false;
        let lastRenderedCheckinSnapshot = null;
        let leafletLoadPromise = null;
        let attendanceRefreshBusy = false;
        let checkinRefreshBusy = false;

        async function readJsonResponse(response) {
            const rawText = await response.text();
            let data;
            try {
                data = rawText ? JSON.parse(rawText) : {};
            } catch (error) {
                throw new Error('The server returned an invalid response (HTTP ' + response.status + '). Check the PHP error log.');
            }
            if (!response.ok || data.success === false) {
                throw new Error(data.message || ('Request failed with HTTP ' + response.status + '.'));
            }
            return data;
        }

        function makeToast(titleText, detailText, tone = 'success', metaText = '') {
            if (!toastRegion) return;

            const safeTone = ['success', 'warning', 'danger'].includes(tone) ? tone : 'success';
            const toast = document.createElement('div');
            toast.className = 'campuspulse-toast campuspulse-toast--' + safeTone;
            toast.setAttribute('role', 'status');

            const icon = document.createElement('span');
            icon.className = 'campuspulse-toast-icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = safeTone === 'warning' ? '!' : (safeTone === 'danger' ? '×' : '✓');

            const content = document.createElement('div');
            content.className = 'campuspulse-toast-content';

            const title = document.createElement('div');
            title.className = 'campuspulse-toast-title';
            title.textContent = String(titleText || 'CampusPulse notification');

            const detail = document.createElement('p');
            detail.className = 'campuspulse-toast-detail';
            detail.textContent = String(detailText || 'Your attendance has been updated.');
            content.append(title, detail);

            const metaValue = String(metaText || '').trim();
            if (metaValue) {
                const meta = document.createElement('span');
                meta.className = 'campuspulse-toast-meta';
                meta.textContent = metaValue;
                content.appendChild(meta);
            }

            const close = document.createElement('button');
            close.type = 'button';
            close.className = 'campuspulse-toast-close';
            close.setAttribute('aria-label', 'Dismiss notification');
            close.textContent = '×';

            let removed = false;
            const removeToast = () => {
                if (removed) return;
                removed = true;
                toast.classList.add('is-hiding');
                window.setTimeout(() => toast.remove(), 220);
            };

            close.addEventListener('click', removeToast);
            toast.append(icon, content, close);
            toastRegion.appendChild(toast);
            window.requestAnimationFrame(() => toast.classList.add('is-visible'));

            // Keep the notification brief and prevent a long stack from covering the page.
            while (toastRegion.children.length > 3) {
                toastRegion.firstElementChild?.remove();
            }
            window.setTimeout(removeToast, 6500);
        }

        function showAttendanceToast(record) {
            // Teacher approvals/rejections have their own confirmation toast below.
            // Skipping this feed event avoids showing two notifications for one review action.
            if (String(record.verification_status || '').toLowerCase() === 'manual_override') {
                return;
            }

            const rawStatus = String(record.status || 'present').trim().toLowerCase();
            const status = rawStatus === 'absent' ? 'ABSENT' : (rawStatus === 'late' ? 'LATE' : 'PRESENT');
            const studentName = String(record.student_name || 'Student').trim();
            const studentNumber = String(record.student_number || '').trim();
            const studentLabel = studentNumber ? studentName + ' · ' + studentNumber : studentName;

            const rawTime = String(record.time_in || record.recorded_at || '').trim();
            const timeIn = /^(?:—|-|n\/a|null|undefined)$/i.test(rawTime) ? '' : rawTime;
            const proof = String(record.verification_status || '').toLowerCase() === 'verified'
                ? 'GPS verified'
                : 'Location check recorded';
            const metaParts = [];
            if (timeIn) metaParts.push('Recorded at ' + timeIn);
            metaParts.push(proof);

            const title = status === 'ABSENT'
                ? 'Attendance marked absent'
                : (status === 'LATE' ? 'Late attendance recorded' : 'Attendance received');
            const tone = status === 'ABSENT' ? 'warning' : 'success';
            makeToast(title, studentLabel, tone, metaParts.join(' · '));
        }

        function createLiveSessionCard(session) {
            const col = document.createElement('div');
            col.className = 'col-lg-6';

            const card = document.createElement('div');
            card.className = 'border rounded-3 p-3 h-100 teacher-live-session';
            card.dataset.sessionId = String(session.session_id);

            const header = document.createElement('div');
            header.className = 'd-flex justify-content-between align-items-start gap-2';

            const info = document.createElement('div');
            const title = document.createElement('div');
            title.className = 'fw-bold';
            title.textContent = String(session.class_name || 'Class session');

            const subject = document.createElement('div');
            subject.className = 'small text-secondary';
            subject.textContent = String(session.subject || '');

            const course = document.createElement('div');
            course.className = 'small text-secondary';
            course.textContent = [session.course, session.year_level, session.section].filter(Boolean).join(' / ');
            info.append(title, subject, course);

            const openBadge = document.createElement('span');
            openBadge.className = 'badge text-bg-success';
            openBadge.textContent = 'Attendance open';
            header.append(info, openBadge);

            const count = document.createElement('div');
            count.className = 'mt-2';
            const countBadge = document.createElement('span');
            countBadge.className = 'badge text-bg-success live-count';
            countBadge.textContent = String(Number(session.attendance_count || 0)) + ' check-in(s)';
            count.appendChild(countBadge);

            const records = document.createElement('div');
            records.className = 'small mt-2 teacher-live-records';
            records.setAttribute('aria-live', 'polite');
            records.textContent = 'Loading student check-ins…';

            card.append(header, count, records);
            col.appendChild(card);
            return col;
        }

        async function syncLiveSessions() {
            if (!sessionsContainer) return;

            const response = await fetch(sessionsEndpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({csrf_token: csrf})
            });
            const data = await readJsonResponse(response);
            const sessions = Array.isArray(data.sessions) ? data.sessions : [];
            const activeIds = new Set(sessions.map(session => String(session.session_id)));

            for (const card of sessionsContainer.querySelectorAll('.teacher-live-session')) {
                if (!activeIds.has(card.dataset.sessionId)) {
                    const removedId = Number(card.dataset.sessionId);
                    lastSeenBySession.delete(removedId);
                    initializedSessions.delete(removedId);
                    card.closest('.col-lg-6')?.remove();
                }
            }

            const existingIds = new Set(
                Array.from(sessionsContainer.querySelectorAll('.teacher-live-session'))
                    .map(card => card.dataset.sessionId)
            );

            for (const session of sessions) {
                if (!existingIds.has(String(session.session_id))) {
                    sessionsContainer.appendChild(createLiveSessionCard(session));
                }
            }

            if (noSessionsMessage) {
                noSessionsMessage.hidden = sessions.length > 0;
            }
        }

        async function refreshLiveAttendance() {
            if (!sessionsContainer) return;

            const cards = Array.from(sessionsContainer.querySelectorAll('.teacher-live-session'));
            for (const card of cards) {
                const sessionId = Number(card.dataset.sessionId);
                const target = card.querySelector('.teacher-live-records');
                const countBadge = card.querySelector('.live-count');
                if (!Number.isInteger(sessionId) || sessionId <= 0) continue;

                try {
                    const afterId = lastSeenBySession.get(sessionId) || 0;
                    const response = await fetch(attendanceFeedEndpoint, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({
                            csrf_token: csrf,
                            session_id: sessionId,
                            after_id: afterId
                        })
                    });
                    const data = await readJsonResponse(response);
                    const records = Array.isArray(data.records) ? data.records : [];
                    const newRecords = Array.isArray(data.new_records) ? data.new_records : [];

                    if (countBadge) {
                        countBadge.textContent = String(Number(data.total_count || 0)) + ' check-in(s)';
                    }
                    if (target) {
                        target.replaceChildren();
                        if (!records.length) {
                            target.textContent = 'Waiting for students to mark present…';
                        } else {
                            const list = document.createElement('div');
                            list.className = 'list-group list-group-flush mt-2';

                            for (const record of records) {
                                const row = document.createElement('div');
                                row.className = 'list-group-item px-0 d-flex justify-content-between align-items-center gap-2';
                                row.dataset.attendanceId = String(record.attendance_id);

                                const name = document.createElement('span');
                                name.textContent = String(record.student_name || 'Student') +
                                    ' (' + String(record.student_number || '') + ') · ' +
                                    String(record.time_in || 'Time unavailable');

                                const statusWrap = document.createElement('div');
                                // Keep the approval label, coordinates, and distance left-aligned.
                                statusWrap.className = 'd-flex flex-column align-items-start gap-1';
                                statusWrap.style.textAlign = 'left';

                                const status = document.createElement('span');
                                const recordStatus = String(record.status || '').toLowerCase();
                                status.className = 'badge text-bg-' + (
                                    recordStatus === 'late' ? 'warning' :
                                    (recordStatus === 'present' ? 'success' : 'secondary')
                                );
                                status.textContent = recordStatus.toUpperCase() || 'UNKNOWN';

                                const proof = document.createElement('span');
                                proof.className = 'small ' + (record.verification_status === 'verified' ? 'text-success' : 'text-secondary');
                                proof.textContent = record.verification_status === 'verified'
                                    ? 'GPS verified'
                                    : (record.verification_status === 'manual_override' ? 'Teacher-approved check-in' : 'Location not required');

                                if (record.verification_status === 'verified' && record.location_accuracy_m !== null && record.location_accuracy_m !== undefined) {
                                    const accuracy = Number(record.location_accuracy_m);
                                    if (Number.isFinite(accuracy)) proof.textContent += ' · GPS accuracy ±' + Math.round(accuracy) + ' m';
                                }

                                // Display the student's GPS coordinates and campus distance on two simple lines.
                                const locationDetail = document.createElement('div');
                                locationDetail.className = 'small text-secondary';
                                locationDetail.style.textAlign = 'left';
                                locationDetail.style.width = '100%';

                                if (record.latitude !== null && record.latitude !== undefined &&
                                    record.longitude !== null && record.longitude !== undefined) {
                                    const lat = Number(record.latitude);
                                    const lng = Number(record.longitude);

                                    if (Number.isFinite(lat) && lat >= -90 && lat <= 90 &&
                                        Number.isFinite(lng) && lng >= -180 && lng <= 180) {
                                        const coordinateLine = document.createElement('div');
                                        coordinateLine.textContent = 'Latitude: ' + lat.toFixed(7) + ' · Longitude: ' + lng.toFixed(7);
                                        locationDetail.appendChild(coordinateLine);

                                        if (record.campus_distance_m !== null && record.campus_distance_m !== undefined) {
                                            const distance = Number(record.campus_distance_m);
                                            if (Number.isFinite(distance) && distance >= 0) {
                                                const distanceLine = document.createElement('div');
                                                distanceLine.textContent = 'Distance from campus: ' + Math.round(distance) + ' meters';
                                                locationDetail.appendChild(distanceLine);
                                            }
                                        }
                                    } else {
                                        locationDetail.textContent = 'GPS coordinates are invalid';
                                    }
                                } else {
                                    locationDetail.textContent = record.location_status === 'not_required'
                                        ? 'Device location was not required'
                                        : 'GPS coordinates unavailable';
                                }

                                statusWrap.append(status, proof, locationDetail);
                                row.append(name, statusWrap);
                                list.appendChild(row);
                            }
                            target.appendChild(list);
                        }
                    }

                    // Do not highlight old records on the first page load.
                    if (initializedSessions.has(sessionId) && newRecords.length) {
                        const newIds = new Set(newRecords.map(record => String(record.attendance_id)));
                        if (target) {
                            for (const row of target.querySelectorAll('[data-attendance-id]')) {
                                if (newIds.has(row.dataset.attendanceId)) row.classList.add('is-new-checkin');
                            }
                        }
                        card.classList.remove('has-new-checkin');
                        void card.offsetWidth;
                        card.classList.add('has-new-checkin');
                        window.setTimeout(() => card.classList.remove('has-new-checkin'), 5200);
                        for (const record of newRecords) showAttendanceToast(record);
                    }

                    initializedSessions.add(sessionId);
                    lastSeenBySession.set(
                        sessionId,
                        Math.max(afterId, Number(data.latest_attendance_id || 0))
                    );
                } catch (error) {
                    console.error('[CampusPulse] Attendance feed error:', error);
                    if (target) target.textContent = 'Unable to load student check-ins: ' + error.message;
                }
            }
        }

        // Always use the tested Leaflet 1.9.4 API. Do not accidentally reuse
        // an older/different window.L object loaded by another page component.
        function loadLeaflet() {
            const requiredVersion = '1.9.4';
            const existingLeaflet = window.L;
            if (existingLeaflet && existingLeaflet.version === requiredVersion && typeof existingLeaflet.map === 'function') {
                return Promise.resolve(existingLeaflet);
            }
            if (leafletLoadPromise) return leafletLoadPromise;

            leafletLoadPromise = new Promise((resolve, reject) => {
                let css = document.getElementById('campuspulse-leaflet-css');

                const loadScript = () => {
                    const script = document.createElement('script');
                    script.src = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js';
                    script.async = true;
                    script.onload = () => {
                        const loadedLeaflet = window.L;
                        if (loadedLeaflet && loadedLeaflet.version === requiredVersion && typeof loadedLeaflet.map === 'function') {
                            resolve(loadedLeaflet);
                        } else {
                            reject(new Error('Leaflet 1.9.4 did not load correctly. Reload the page and try again.'));
                        }
                    };
                    script.onerror = () => reject(new Error('Could not load Leaflet JavaScript. Check your internet connection or content blocker.'));
                    document.head.appendChild(script);
                };

                if (css && css.sheet) {
                    loadScript();
                    return;
                }
                if (css) {
                    css.addEventListener('load', loadScript, {once: true});
                    css.addEventListener('error', () => reject(new Error('Could not load Leaflet CSS. Check your internet connection.')), {once: true});
                    return;
                }

                css = document.createElement('link');
                css.id = 'campuspulse-leaflet-css';
                css.rel = 'stylesheet';
                css.href = 'https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css';
                css.onload = loadScript;
                css.onerror = () => reject(new Error('Could not load Leaflet CSS. Check your internet connection.'));
                document.head.appendChild(css);
            }).catch(error => {
                leafletLoadPromise = null;
                throw error;
            });

            return leafletLoadPromise;
        }

        function createMapInfo(titleText, rows) {
            const container = document.createElement('div');
            const title = document.createElement('strong');
            title.textContent = titleText;
            container.appendChild(title);
            for (const rowText of rows) {
                const row = document.createElement('div');
                row.textContent = rowText;
                container.appendChild(row);
            }
            return container;
        }

        function createCheckinLocationMap(request, campusRadiusM, campusLocation) {
            const latitude = Number(request.latitude);
            const longitude = Number(request.longitude);
            if (request.latitude === null || request.latitude === undefined ||
                request.longitude === null || request.longitude === undefined ||
                !Number.isFinite(latitude) || latitude < -90 || latitude > 90 ||
                !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
                return null;
            }

            const campusLatitude = Number(campusLocation?.latitude);
            const campusLongitude = Number(campusLocation?.longitude);
            const hasCampusLocation = Number.isFinite(campusLatitude) && campusLatitude >= -90 && campusLatitude <= 90 &&
                Number.isFinite(campusLongitude) && campusLongitude >= -180 && campusLongitude <= 180;
            const radiusM = Number(campusRadiusM);
            const hasGeofence = hasCampusLocation && Number.isFinite(radiusM) && radiusM > 0;
            const studentPosition = [latitude, longitude];
            const campusPosition = hasCampusLocation ? [campusLatitude, campusLongitude] : null;

            const frame = document.createElement('div');
            frame.className = 'teacher-checkin-map-frame';
            const mapHost = document.createElement('div');
            mapHost.className = 'teacher-checkin-leaflet-map';
            mapHost.setAttribute('role', 'application');
            mapHost.setAttribute('aria-label', 'OpenStreetMap showing campus and student check-in locations');
            const mapStatus = document.createElement('div');
            mapStatus.className = 'teacher-checkin-map-status small text-warning mt-2';
            mapStatus.setAttribute('role', 'status');
            mapStatus.hidden = true;
            frame.append(mapHost, mapStatus);

            let map = null;
            let mapBounds = null;
            let mapPromise = null;

            const showMapError = message => {
                mapStatus.textContent = message;
                mapStatus.hidden = false;
            };

            frame.loadMap = () => {
                if (map) {
                    window.requestAnimationFrame(() => map && map.invalidateSize());
                    return Promise.resolve(map);
                }
                if (mapPromise) return mapPromise;

                mapPromise = loadLeaflet().then(L => {
                    map = L.map(mapHost, {
                        zoomControl: true,
                        scrollWheelZoom: false
                    });

                    const tileLayer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        maxZoom: 19,
                        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors'
                    }).addTo(map);
                    tileLayer.on('tileerror', () => {
                        showMapError('Some map tiles could not be loaded. Check your internet connection or try again later.');
                    });

                    mapBounds = L.latLngBounds([studentPosition]);
                    const accuracyValue = request.accuracy_m === null || request.accuracy_m === undefined
                        ? NaN
                        : Number(request.accuracy_m);
                    const recordedAt = String(request.location_recorded_at || request.created_at || 'Time unavailable');
                    const studentDetails = [
                        'Latitude: ' + latitude.toFixed(7),
                        'Longitude: ' + longitude.toFixed(7),
                        'GPS accuracy: ' + (Number.isFinite(accuracyValue) ? '±' + Math.round(accuracyValue) + ' m' : 'Unavailable'),
                        'Recorded: ' + recordedAt
                    ];

                    const studentMarker = L.circleMarker(studentPosition, {
                        radius: 9,
                        color: '#ffffff',
                        weight: 3,
                        fillColor: '#d93025',
                        fillOpacity: 1
                    }).addTo(map);
                    studentMarker.bindPopup(createMapInfo('Student Location', studentDetails));

                    if (hasCampusLocation) {
                        const campusMarker = L.circleMarker(campusPosition, {
                            radius: 9,
                            color: '#ffffff',
                            weight: 3,
                            fillColor: '#188038',
                            fillOpacity: 1
                        }).addTo(map);
                        campusMarker.bindPopup(createMapInfo('Campus Location', [
                            'Latitude: ' + campusLatitude.toFixed(7),
                            'Longitude: ' + campusLongitude.toFixed(7),
                            'Geofence radius: ' + (hasGeofence ? Math.round(radiusM) + ' m' : 'Not configured')
                        ]));
                        mapBounds.extend(campusPosition);

                        if (hasGeofence) {
                            // Draw the geofence circle, but do not call getBounds() on it.
                            // Fitting to the campus and student coordinates below is sufficient
                            // and avoids a Leaflet circle-bounds compatibility failure.
                            L.circle(campusPosition, {
                                radius: radiusM,
                                color: '#188038',
                                opacity: 0.9,
                                weight: 2,
                                fillColor: '#34a853',
                                fillOpacity: 0.16
                            }).addTo(map);
                        }
                    } else {
                        showMapError('Campus coordinates are not configured. The student location is still shown.');
                    }

                    if (request.campus_distance_m !== null && request.campus_distance_m !== undefined) {
                        const distance = Number(request.campus_distance_m);
                        if (Number.isFinite(distance)) {
                            const distanceControl = L.control({position: 'bottomleft'});
                            distanceControl.onAdd = () => {
                                const element = L.DomUtil.create('div', 'campuspulse-leaflet-control');
                                element.textContent = 'Distance from campus: ' + Math.round(distance) + ' m';
                                return element;
                            };
                            distanceControl.addTo(map);
                        }
                    }

                    const legend = L.control({position: 'bottomright'});
                    legend.onAdd = () => {
                        const element = L.DomUtil.create('div', 'campuspulse-leaflet-control');
                        const campusLine = document.createElement('div');
                        const campusDot = document.createElement('span');
                        campusDot.textContent = '● ';
                        campusDot.style.color = '#188038';
                        campusLine.append(campusDot, document.createTextNode('Campus'));
                        const studentLine = document.createElement('div');
                        const studentDot = document.createElement('span');
                        studentDot.textContent = '● ';
                        studentDot.style.color = '#d93025';
                        studentLine.append(studentDot, document.createTextNode('Student'));
                        element.append(campusLine, studentLine);
                        return element;
                    };
                    legend.addTo(map);

                    const controls = L.control({position: 'topleft'});
                    controls.onAdd = () => {
                        const panel = L.DomUtil.create('div', 'campuspulse-leaflet-control');
                        panel.style.display = 'flex';
                        panel.style.flexWrap = 'wrap';
                        panel.style.gap = '5px';

                        const addButton = (label, action) => {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.className = 'btn btn-light btn-sm';
                            button.textContent = label;
                            button.addEventListener('click', action);
                            panel.appendChild(button);
                        };

                        addButton('Reset View', () => {
                            if (map && mapBounds && mapBounds.isValid()) {
                                map.fitBounds(mapBounds, {padding: [25, 25], maxZoom: 17});
                            }
                        });
                        if (hasCampusLocation) {
                            addButton('Center on Campus', () => map && map.setView(campusPosition, 17));
                        }
                        addButton('Center on Student', () => map && map.setView(studentPosition, 17));
                        L.DomEvent.disableClickPropagation(panel);
                        return panel;
                    };
                    controls.addTo(map);

                    if (hasCampusLocation && mapBounds.isValid()) {
                        map.fitBounds(mapBounds, {padding: [25, 25], maxZoom: 17});
                    } else {
                        map.setView(studentPosition, 16);
                    }

                    window.requestAnimationFrame(() => map && map.invalidateSize());
                    return map;
                }).catch(error => {
                    if (map) {
                        map.remove();
                        map = null;
                    }
                    mapPromise = null;
                    showMapError(error.message || 'OpenStreetMap could not be loaded.');
                    console.error('[CampusPulse] Leaflet map error:', error);
                    throw error;
                });

                return mapPromise;
            };

            frame.invalidateMapSize = () => {
                if (map) window.requestAnimationFrame(() => map && map.invalidateSize());
            };

            frame.destroyMap = () => {
                if (map) {
                    map.remove();
                    map = null;
                }
                mapBounds = null;
                mapPromise = null;
            };

            return frame;
        }

        function renderCheckinRequests(requests, campusRadiusM, campusLocation) {
            if (!reviewList || !reviewCount) return;

            const safeRequests = Array.isArray(requests) ? requests : [];
            reviewCount.textContent = safeRequests.length + ' under inspection';
            reviewCount.className = 'badge ' + (safeRequests.length ? 'text-bg-warning' : 'text-bg-success');

            if (gpsReviewSidebarBadge) {
                gpsReviewSidebarBadge.textContent = safeRequests.length > 99 ? '99+' : String(safeRequests.length);
                gpsReviewSidebarBadge.hidden = safeRequests.length === 0;
                gpsReviewSidebarBadge.setAttribute('aria-label', safeRequests.length + ' pending GPS review requests');
            }
            gpsReviewSidebarLink?.classList.toggle('has-sidebar-activity', safeRequests.length > 0);

            const snapshot = JSON.stringify([safeRequests, campusRadiusM, campusLocation]);
            if (snapshot === lastRenderedCheckinSnapshot) return;
            lastRenderedCheckinSnapshot = snapshot;

            if (gpsDiagnosticsEnabled) {
                for (const request of safeRequests) {
                    console.info('[GPS_DIAGNOSTIC][teacher_dashboard_received]', {
                        request_id: request.request_id,
                        latitude: request.latitude,
                        longitude: request.longitude,
                        accuracy_m: request.accuracy_m,
                        campus_distance_m: request.campus_distance_m,
                        location_status: request.location_status
                    });
                }
            }

            reviewList.querySelectorAll('.teacher-checkin-map-frame').forEach(mapFrame => {
                if (typeof mapFrame.destroyMap === 'function') mapFrame.destroyMap();
            });
            reviewList.replaceChildren();

            if (!safeRequests.length) {
                const empty = document.createElement('div');
                empty.className = 'small text-secondary py-2';
                empty.textContent = 'No attendance check-ins are currently under inspection.';
                reviewList.appendChild(empty);
                return;
            }

            const stack = document.createElement('div');
            stack.className = 'd-grid gap-2';

            for (const request of safeRequests) {
                const card = document.createElement('div');
                card.className = 'border rounded-3 p-3 teacher-checkin-review-item';

                const top = document.createElement('div');
                top.className = 'd-flex justify-content-between align-items-start flex-wrap gap-2';

                const who = document.createElement('div');
                const name = document.createElement('div');
                name.className = 'fw-bold teacher-checkin-student-name';
                name.textContent = String(request.student_name || 'Student') + ' (' + String(request.student_number || '') + ')';

                const classLine = document.createElement('div');
                classLine.className = 'small text-secondary';
                classLine.textContent = [request.class_name, request.subject].filter(Boolean).join(' · ');

                const courseLine = document.createElement('div');
                courseLine.className = 'small text-secondary';
                courseLine.textContent = [request.course, request.year_level, request.section].filter(Boolean).join(' / ');
                who.append(name, classLine, courseLine);

                const tag = document.createElement('span');
                tag.className = 'badge text-bg-warning';
                tag.textContent = 'Under Inspection';
                top.append(who, tag);

                const reason = document.createElement('div');
                reason.className = 'small mt-2';
                const reasonLabels = {
                    outside_radius: 'Device location is outside the configured campus radius.',
                    low_accuracy: 'Device location accuracy was too low for automatic verification.',
                    location_unavailable: 'Student device could not provide a usable GPS location.'
                };
                reason.textContent = reasonLabels[request.reason] || 'Student requested location check-in review.';

                const metrics = document.createElement('div');
                metrics.className = 'small text-secondary mt-1';
                const metricParts = [];
                const hasCoordinates = request.latitude !== null && request.latitude !== undefined &&
                    request.longitude !== null && request.longitude !== undefined;
                if (hasCoordinates) {
                    const lat = Number(request.latitude);
                    const lng = Number(request.longitude);
                    if (Number.isFinite(lat) && Number.isFinite(lng)) {
                        metricParts.push('Latitude: ' + lat.toFixed(7));
                        metricParts.push('Longitude: ' + lng.toFixed(7));
                    }
                }
                if (request.campus_distance_m !== null && request.campus_distance_m !== undefined) {
                    const distance = Number(request.campus_distance_m);
                    if (Number.isFinite(distance)) metricParts.push('Distance from campus: ' + Math.round(distance) + ' m');
                }
                if (campusRadiusM !== null && campusRadiusM !== undefined) {
                    const radius = Number(campusRadiusM);
                    if (Number.isFinite(radius)) metricParts.push('Campus radius: ' + Math.round(radius) + ' m');
                }
                if (request.accuracy_m !== null && request.accuracy_m !== undefined) {
                    const accuracy = Number(request.accuracy_m);
                    if (Number.isFinite(accuracy)) metricParts.push('GPS accuracy: ±' + Math.round(accuracy) + ' m');
                }
                if (request.created_at) metricParts.push('Requested: ' + String(request.created_at));
                if (request.location_recorded_at) metricParts.push('Location recorded: ' + String(request.location_recorded_at));
                metrics.textContent = metricParts.join(' · ');

                const locationStatus = document.createElement('div');
                locationStatus.className = 'small mt-1 ' + (request.location_status === 'poor_accuracy' ? 'text-warning' : 'text-secondary');
                const locationStatusLabels = {
                    gps_available: 'GPS fix acquired',
                    poor_accuracy: 'Poor GPS accuracy; this location may be substantially wrong',
                    outside_boundary: 'GPS fix is outside the campus boundary',
                    location_unavailable: 'GPS coordinates unavailable'
                };
                locationStatus.textContent = 'Location status: ' + (locationStatusLabels[request.location_status] || 'Unknown');

                const locationDetails = document.createElement('div');
                locationDetails.className = 'border rounded-3 p-3 mt-3';
                const locationHeading = document.createElement('div');
                locationHeading.className = 'small fw-semibold mb-1';
                locationHeading.textContent = 'Location details';
                locationDetails.appendChild(locationHeading);

                if (hasCoordinates) {
                    const locationMap = createCheckinLocationMap(request, campusRadiusM, campusLocation);
                    if (locationMap) {
                        const viewLocation = document.createElement('button');
                        viewLocation.type = 'button';
                        viewLocation.className = 'btn btn-sm btn-outline-primary checkin-view-location mt-2';
                        viewLocation.textContent = 'View Location';

                        const mapHolder = document.createElement('div');
                        mapHolder.className = 'mt-2';
                        mapHolder.hidden = true;
                        mapHolder.appendChild(locationMap);
                        locationDetails.append(viewLocation, mapHolder);

                        const legendText = document.createElement('div');
                        legendText.className = 'small text-secondary mt-2';
                        legendText.textContent = 'Green: campus and geofence · Red: student location';
                        locationDetails.appendChild(legendText);
                    } else {
                        const invalid = document.createElement('div');
                        invalid.className = 'small text-secondary mt-1';
                        invalid.textContent = 'The saved student GPS coordinates are invalid, so this location cannot be mapped.';
                        locationDetails.appendChild(invalid);
                    }
                } else {
                    const unavailable = document.createElement('div');
                    unavailable.className = 'small text-secondary';
                    unavailable.textContent = 'The device did not provide GPS coordinates, so the exact location cannot be shown.';
                    locationDetails.appendChild(unavailable);
                }

                const actions = document.createElement('div');
                actions.className = 'd-flex gap-2 flex-wrap mt-3';

                const approve = document.createElement('button');
                approve.type = 'button';
                approve.className = 'btn btn-sm btn-success checkin-review-action';
                approve.dataset.requestId = String(request.request_id);
                approve.dataset.decision = 'approve';
                approve.textContent = 'Approve as Present';

                const reject = document.createElement('button');
                reject.type = 'button';
                reject.className = 'btn btn-sm btn-outline-danger checkin-review-action';
                reject.dataset.requestId = String(request.request_id);
                reject.dataset.decision = 'reject';
                reject.textContent = 'Mark as Absent';
                actions.append(approve, reject);

                card.append(top, reason, metrics, locationStatus, locationDetails, actions);
                stack.appendChild(card);
            }

            reviewList.appendChild(stack);
        }

        async function refreshCheckinRequests() {
            if (!reviewList || checkinRefreshBusy) return;
            checkinRefreshBusy = true;
            try {
                const response = await fetch(reviewFeedEndpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({csrf_token: csrf})
                });
                const data = await readJsonResponse(response);
                renderCheckinRequests(
                    Array.isArray(data.requests) ? data.requests : [],
                    data.campus_radius_m ?? null,
                    data.campus_location ?? null
                );
            } catch (error) {
                console.error('[CampusPulse] GPS review feed error:', error);
                lastRenderedCheckinSnapshot = null;
                if (reviewCount) {
                    reviewCount.textContent = 'Unavailable';
                    reviewCount.className = 'badge text-bg-secondary';
                }
                reviewList.textContent = 'Could not load review requests: ' + error.message + ' Confirm that the GPS/check-in review database upgrade has been imported.';
            } finally {
                checkinRefreshBusy = false;
            }
        }

        reviewList?.addEventListener('click', async event => {
            const clickedElement = event.target instanceof Element ? event.target : null;
            if (!clickedElement) return;

            const viewButton = clickedElement.closest('.checkin-view-location');
            if (viewButton) {
                const mapHolder = viewButton.nextElementSibling;
                if (mapHolder) {
                    mapHolder.hidden = !mapHolder.hidden;
                    viewButton.textContent = mapHolder.hidden ? 'View Location' : 'Hide Location';
                    if (!mapHolder.hidden) {
                        const mapFrame = mapHolder.querySelector('.teacher-checkin-map-frame');
                        if (mapFrame) {
                            try {
                                await mapFrame.loadMap?.();
                                mapFrame.invalidateMapSize?.();
                            } catch (error) {
                                console.error('[CampusPulse] Could not open student map:', error);
                            }
                        }
                    }
                }
                return;
            }

            const button = clickedElement.closest('.checkin-review-action');
            if (!button || reviewActionBusy) return;

            const isApprove = button.dataset.decision === 'approve';
            const requestCard = button.closest('.teacher-checkin-review-item');
            const reviewedStudentName = requestCard?.querySelector('.teacher-checkin-student-name')?.textContent.trim() || 'Student';
            const confirmText = isApprove
                ? 'Confirm that you verified this student is physically in class. This will record a manual attendance override.'
                : 'Mark this student ABSENT for this class session? The decision will be saved in attendance history and the student check-in button will be disabled.';

            let confirmed = false;
            try {
                if (window.CampusPulseDialog && typeof window.CampusPulseDialog.confirm === 'function') {
                    confirmed = await window.CampusPulseDialog.confirm(confirmText, {
                        title: isApprove ? 'Approve check-in request?' : 'Mark student Absent?',
                        confirmText: isApprove ? 'Approve as Present' : 'Mark as Absent',
                        cancelText: 'Cancel',
                        tone: isApprove ? 'primary' : 'danger'
                    });
                } else {
                    confirmed = window.confirm(confirmText);
                }
            } catch (error) {
                console.error('[CampusPulse] Confirmation dialog error:', error);
                confirmed = window.confirm(confirmText);
            }
            if (!confirmed) return;

            reviewActionBusy = true;
            button.disabled = true;
            try {
                const response = await fetch(reviewActionEndpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({
                        csrf_token: csrf,
                        request_id: Number(button.dataset.requestId),
                        decision: button.dataset.decision
                    })
                });
                await readJsonResponse(response);
                await refreshCheckinRequests();
                await refreshDashboardAttendance();

                if (isApprove) {
                    makeToast(
                        'Attendance approved',
                        reviewedStudentName + ' has been marked PRESENT.',
                        'success',
                        'Instructor override saved successfully'
                    );
                } else {
                    makeToast(
                        'Student marked absent',
                        reviewedStudentName + ' has been marked ABSENT.',
                        'warning',
                        'The check-in is now locked for this class session'
                    );
                }
            } catch (error) {
                console.error('[CampusPulse] GPS review action error:', error);
                window.alert(error.message || 'Could not review the request.');
                button.disabled = false;
            } finally {
                reviewActionBusy = false;
            }
        });

        async function refreshDashboardAttendance() {
            if (attendanceRefreshBusy) return;
            attendanceRefreshBusy = true;
            try {
                await syncLiveSessions();
                await refreshLiveAttendance();
            } catch (error) {
                console.error('[CampusPulse] Live sessions error:', error);
                if (noSessionsMessage) {
                    noSessionsMessage.hidden = false;
                    noSessionsMessage.textContent = 'Unable to load live sessions: ' + error.message;
                }
            } finally {
                attendanceRefreshBusy = false;
            }
        }

        refreshDashboardAttendance();
        refreshCheckinRequests();
        window.setInterval(refreshDashboardAttendance, 4000);
        window.setInterval(refreshCheckinRequests, 6000);
    })();
    </script>

    <div class="card dashboard-tile mt-4"><div class="card-body">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <h2 class="h5 fw-bold mb-0">Recent attendance sessions</h2>
            <a href="<?= e(app_url('/teacher/attendance.php')) ?>" class="btn btn-sm btn-outline-primary">View history</a>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th>Date</th><th>Subject / class</th><th>Recorded</th><th>Present</th><th>Late</th><th>Absent</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($recentSessions as $session): ?>
                    <tr>
                        <td><?= e(date('M j, Y', strtotime((string) $session['attendance_date']))) ?></td>
                        <td>
                            <?= e($session['subject_code'] . ' · ' . $session['subject_name']) ?>
                            <div class="small text-secondary">
                                <?= e(($session['program_name'] ?? 'Course not set') . ' / ' . ($yearLabels[(int) ($session['year_level_order'] ?? 0)] ?? 'Year not set') . ' / ' . $session['section_name']) ?>
                            </div>
                        </td>
                        <td><?= (int) $session['records_count'] ?></td>
                        <td><?= (int) $session['present_count'] ?></td>
                        <td><?= (int) $session['late_count'] ?></td>
                        <td><?= (int) $session['absent_count'] ?></td>
                        <td><span class="badge text-bg-<?= $session['session_status'] === 'open' ? 'success' : 'secondary' ?>"><?= e(ucfirst((string) $session['session_status'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$recentSessions): ?>
                    <tr><td colspan="7" class="text-center text-secondary py-4">No attendance sessions have been recorded for your classes yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div></div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
