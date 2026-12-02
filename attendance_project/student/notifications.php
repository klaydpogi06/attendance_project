<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('student');
require_once __DIR__ . '/../includes/student_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';
require_once __DIR__ . '/../includes/csrf.php';
$pdo = db();
$student = student_profile((int)$user['user_id']);
if (!$student) { http_response_code(404); exit('Student profile not found. Please contact the school administrator.'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) throw new RuntimeException('Your form token expired. Refresh and try again.');
        $action = (string)($_POST['action'] ?? 'read');
        if ($action === 'read_all') {
            $q = $pdo->prepare('UPDATE student_notifications SET is_read=1,read_at=NOW() WHERE user_id=:uid AND is_read=0 AND deleted_at IS NULL');
            $q->execute(['uid'=>(int)$user['user_id']]);
            $excuseReadAll = $pdo->prepare('UPDATE absence_excuse_notifications SET is_read=1,read_at=NOW() WHERE recipient_user_id=:uid AND is_read=0');
            $excuseReadAll->execute(['uid'=>(int)$user['user_id']]);
            $attendanceReadAll = $pdo->prepare('UPDATE attendance_checkin_notifications SET is_read=1,read_at=NOW() WHERE recipient_user_id=:uid AND is_read=0');
            $attendanceReadAll->execute(['uid'=>(int)$user['user_id']]);
            set_flash('success', 'All notifications marked as read.');
        } elseif ($action === 'excuse_read') {
            $id = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$id) throw new InvalidArgumentException('Choose a valid notification.');
            $q = $pdo->prepare('UPDATE absence_excuse_notifications SET is_read=1,read_at=NOW() WHERE id=:id AND recipient_user_id=:uid');
            $q->execute(['id'=>(int)$id,'uid'=>(int)$user['user_id']]);
            set_flash('success', 'Notification marked as read.');
        } elseif ($action === 'attendance_read') {
            $id = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$id) throw new InvalidArgumentException('Choose a valid notification.');
            $q = $pdo->prepare('UPDATE attendance_checkin_notifications SET is_read=1,read_at=NOW() WHERE notification_id=:id AND recipient_user_id=:uid');
            $q->execute(['id'=>(int)$id,'uid'=>(int)$user['user_id']]);
            set_flash('success', 'Attendance update marked as read.');
        } elseif ($action === 'read' || $action === 'dismiss') {
            $id = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            if (!$id) throw new InvalidArgumentException('Choose a valid notification.');
            if ($action === 'dismiss') {
                $q = $pdo->prepare('UPDATE student_notifications SET deleted_at=NOW() WHERE notification_id=:id AND user_id=:uid AND deleted_at IS NULL');
                $q->execute(['id'=>(int)$id,'uid'=>(int)$user['user_id']]);
                set_flash('success', 'Notification removed from your inbox.');
            } else {
                $q = $pdo->prepare('UPDATE student_notifications SET is_read=1,read_at=NOW() WHERE notification_id=:id AND user_id=:uid AND deleted_at IS NULL');
                $q->execute(['id'=>(int)$id,'uid'=>(int)$user['user_id']]);
                set_flash('success', 'Notification marked as read.');
            }
        } elseif ($action === 'report_schedule') {
            $notificationId = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $issueType = (string)($_POST['issue_type'] ?? 'other');
            $description = trim((string)($_POST['description'] ?? ''));
            $validTypes = ['incorrect_details','wrong_course','wrong_section','wrong_time','cancelled_class','other'];
            if (!$notificationId || !in_array($issueType, $validTypes, true) || mb_strlen($description) < 10 || mb_strlen($description) > 800) {
                throw new InvalidArgumentException('Choose an issue type and enter a description between 10 and 800 characters.');
            }
            $lookup = $pdo->prepare("SELECT sch.schedule_id,ta.teacher_id FROM student_notifications n JOIN schedules sch ON sch.schedule_id=n.related_schedule_id JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id WHERE n.notification_id=:nid AND n.user_id=:uid AND n.deleted_at IS NULL AND sch.is_cancelled=0 LIMIT 1");
            $lookup->execute(['nid'=>(int)$notificationId,'uid'=>(int)$user['user_id']]);
            $schedule = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$schedule) throw new RuntimeException('That class schedule is no longer available to report.');
            $dup = $pdo->prepare("SELECT issue_id FROM schedule_issue_reports WHERE schedule_id=:sid AND student_id=:student AND status IN ('pending','reviewed') LIMIT 1");
            $dup->execute(['sid'=>(int)$schedule['schedule_id'],'student'=>(int)$student['student_id']]);
            if ($dup->fetchColumn()) throw new RuntimeException('You already have an open report for this class schedule.');
            $insert = $pdo->prepare("INSERT INTO schedule_issue_reports (schedule_id,student_id,teacher_id,issue_type,description,status) VALUES (:sid,:student,:teacher,:type,:description,'pending')");
            $insert->execute(['sid'=>(int)$schedule['schedule_id'],'student'=>(int)$student['student_id'],'teacher'=>(int)$schedule['teacher_id'],'type'=>$issueType,'description'=>$description]);
            set_flash('success', 'Your schedule issue was sent to the instructor for review.');
        } else {
            throw new InvalidArgumentException('Unknown notification action.');
        }
    } catch (Throwable $e) {
        set_flash('danger', $e instanceof InvalidArgumentException || $e instanceof RuntimeException ? $e->getMessage() : 'The request could not be processed.');
    }
    redirect(app_url('/student/notifications.php'));
}

$settings = $pdo->query('SELECT timezone_name,gps_required,max_gps_accuracy_m FROM school_settings WHERE setting_id=1 LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
$timezone = new DateTimeZone((string)($settings['timezone_name'] ?? 'Asia/Manila'));
$now = new DateTimeImmutable('now', $timezone);
$today = $now->format('Y-m-d');
$nowText = $now->format('Y-m-d H:i:s');
attendance_finalize_expired_sessions($pdo, $now);
$gpsRequired = (int)($settings['gps_required'] ?? 1) === 1;
$gpsMaxAccuracyM = max(1, (int)($settings['max_gps_accuracy_m'] ?? 100));
$yearLabels = [1=>'First Year',2=>'Second Year',3=>'Third Year',4=>'Fourth Year'];

$noticeQuery = $pdo->prepare("SELECT n.notification_id,n.notification_type,n.title,n.message,n.created_at,n.is_read,
        sch.schedule_id,sch.class_name,sch.is_cancelled,sub.subject_code,sub.subject_name,sec.section_name,p.program_code,p.program_name,gl.sort_order AS year_level_order,
        ses.session_id,ses.session_status,ses.session_expires_at,att.status AS existing_status,att.time_in,att.marked_by_user_id AS attendance_marked_by_user_id,
        creq.status AS checkin_request_status,
        (SELECT sir.status FROM schedule_issue_reports sir WHERE sir.schedule_id=sch.schedule_id AND sir.student_id=:report_student_id ORDER BY sir.issue_id DESC LIMIT 1) AS issue_status
    FROM student_notifications n
    LEFT JOIN schedules sch ON sch.schedule_id=n.related_schedule_id
    LEFT JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id
    LEFT JOIN subjects sub ON sub.subject_id=ta.subject_id
    LEFT JOIN sections sec ON sec.section_id=ta.section_id
    LEFT JOIN academic_programs p ON p.program_id=sec.program_id
    LEFT JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id
    LEFT JOIN attendance_sessions ses ON ses.session_id = (
        SELECT ses2.session_id
        FROM attendance_sessions ses2
        WHERE ses2.schedule_id = sch.schedule_id
          AND ses2.session_type = 'subject'
        ORDER BY ses2.attendance_date DESC, ses2.session_id DESC
        LIMIT 1
    ) AND COALESCE(sch.is_cancelled,0)=0
    LEFT JOIN attendance att ON att.session_id=ses.session_id AND att.student_id=:attendance_student_id
    LEFT JOIN attendance_checkin_requests creq ON creq.session_id=ses.session_id AND creq.student_id=:request_student_id
    WHERE n.user_id=:user_id AND n.deleted_at IS NULL
    ORDER BY n.created_at DESC,n.notification_id DESC LIMIT 100");
$noticeQuery->execute([
    'report_student_id'=>(int)$student['student_id'],
    'attendance_student_id'=>(int)$student['student_id'],'request_student_id'=>(int)$student['student_id'],
    'user_id'=>(int)$user['user_id'],
]);
$notifications = $noticeQuery->fetchAll(PDO::FETCH_ASSOC);
$countQuery = $pdo->prepare('SELECT COUNT(*) FROM student_notifications WHERE user_id=:uid AND is_read=0 AND deleted_at IS NULL');
$countQuery->execute(['uid'=>(int)$user['user_id']]);
$unread = (int)$countQuery->fetchColumn();
$excuseUnreadQuery = $pdo->prepare('SELECT COUNT(*) FROM absence_excuse_notifications WHERE recipient_user_id=:uid AND is_read=0');
$excuseUnreadQuery->execute(['uid'=>(int)$user['user_id']]);
$unread += (int)$excuseUnreadQuery->fetchColumn();
$excuseNoticeQuery = $pdo->prepare(
    'SELECT id, request_id, notification_type, title, message, created_at, is_read
     FROM absence_excuse_notifications
     WHERE recipient_user_id = :user_id
     ORDER BY created_at DESC, id DESC
     LIMIT 100'
);
$excuseNoticeQuery->execute(['user_id' => (int)$user['user_id']]);
$excuseNotifications = $excuseNoticeQuery->fetchAll(PDO::FETCH_ASSOC);
$attendanceNoticeQuery = $pdo->prepare(
    'SELECT notification_id, notification_type, title, message, created_at, is_read
     FROM attendance_checkin_notifications
     WHERE recipient_user_id = :user_id
     ORDER BY created_at DESC, notification_id DESC
     LIMIT 100'
);
$attendanceNoticeQuery->execute(['user_id' => (int)$user['user_id']]);
$attendanceNotifications = $attendanceNoticeQuery->fetchAll(PDO::FETCH_ASSOC);
$attendanceUnreadQuery = $pdo->prepare('SELECT COUNT(*) FROM attendance_checkin_notifications WHERE recipient_user_id=:uid AND is_read=0');
$attendanceUnreadQuery->execute(['uid'=>(int)$user['user_id']]);
$unread += (int)$attendanceUnreadQuery->fetchColumn();
$pageTitle = 'Class Notifications';
require __DIR__ . '/../includes/header.php';
$studentActive = 'notifications';
require __DIR__ . '/../includes/student_nav.php';
?>
<div class="dashboard-heading mb-4"><span class="eyebrow">STUDENT PORTAL</span><h1 class="h2 fw-bold mb-1">Class notifications</h1><p class="text-secondary mb-0">Schedule updates, attendance check-in, and class issue reporting.</p></div>
<?= student_flash_html() ?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <span class="badge text-bg-success"><?= $unread ?> unread</span>
    <?php if ($unread): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="read_all"><button class="btn btn-sm btn-outline-primary">Mark all as read</button></form><?php endif; ?>
</div>
<?php if ($excuseNotifications): ?>
    <h2 class="h5 fw-bold mb-3">Absence excuse updates</h2>
    <div class="d-grid gap-3 mb-4">
        <?php foreach ($excuseNotifications as $notice): ?>
            <article class="card dashboard-tile"><div class="card-body d-flex justify-content-between align-items-center gap-3 flex-wrap">
                <div><div class="fw-bold"><?= e($notice['title']) ?><?php if (!(int)$notice['is_read']): ?> <span class="badge text-bg-warning">New</span><?php endif; ?></div>
                    <p class="mb-1 mt-2"><?= e($notice['message']) ?></p><div class="small text-secondary"><?= e(date('M j, Y g:i A', strtotime($notice['created_at']))) ?></div>
                    <a class="btn btn-sm btn-primary mt-2" href="<?= e(app_url(
                        $notice['notification_type'] === 'comment'
                            ? '/student/absence_excuse_comments.php?id=' . (int)$notice['request_id']
                            : '/student/absence_excuses.php'
                    )) ?>"><?= $notice['notification_type'] === 'comment' ? 'Open conversation &amp; reply' : 'View my excuse requests' ?></a></div>
                <?php if (!(int)$notice['is_read']): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="excuse_read"><input type="hidden" name="notification_id" value="<?= (int)$notice['id'] ?>"><button class="btn btn-sm btn-outline-success">Mark read</button></form><?php endif; ?>
            </div></article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php if ($attendanceNotifications): ?>
    <h2 class="h5 fw-bold mb-3">Attendance inspection updates</h2>
    <div class="d-grid gap-3 mb-4">
        <?php foreach ($attendanceNotifications as $notice): ?>
            <article class="card dashboard-tile"><div class="card-body d-flex justify-content-between align-items-center gap-3 flex-wrap">
                <div><div class="fw-bold"><?= e($notice['title']) ?><?php if (!(int)$notice['is_read']): ?> <span class="badge text-bg-warning">New</span><?php endif; ?></div>
                    <p class="mb-1 mt-2"><?= e($notice['message']) ?></p><div class="small text-secondary"><?= e(date('M j, Y g:i A', strtotime($notice['created_at']))) ?></div>
                    <a class="btn btn-sm btn-outline-primary mt-2" href="<?= e(app_url('/student/attendance.php')) ?>">View attendance history</a></div>
                <?php if (!(int)$notice['is_read']): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="attendance_read"><input type="hidden" name="notification_id" value="<?= (int)$notice['notification_id'] ?>"><button class="btn btn-sm btn-outline-success">Mark read</button></form><?php endif; ?>
            </div></article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<h2 class="h5 fw-bold mb-3">Class notifications</h2>
<div class="d-grid gap-3">
<?php foreach ($notifications as $notice): ?>
    <article class="card dashboard-tile border-0">
        <details class="student-notification-details">
            <summary class="card-body notification-summary">
                <div class="d-flex justify-content-between align-items-center gap-3">
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-bold">
                            <?= e($notice['title']) ?>
                            <?php if (!(int)$notice['is_read']): ?><span class="badge text-bg-success ms-1">New</span><?php endif; ?>
                        </div>
                        <p class="mb-1 mt-2"><?= e($notice['message']) ?></p>
                        <div class="small text-secondary"><?= e(date('M j, Y g:i A', strtotime($notice['created_at']))) ?></div>
                    </div>
                    <span class="notification-open-label">
                        View details <i class="bi bi-chevron-down ms-1 notification-chevron" aria-hidden="true"></i>
                    </span>
                </div>
                <span class="visually-hidden">Click to open this notification and view class attendance options.</span>
            </summary>

            <div class="card-body border-top pt-3">
                <?php if (($notice['notification_type'] ?? '') === 'schedule' && !empty($notice['schedule_id'])): ?>
                    <?php if ((int)$notice['is_cancelled'] === 1): ?>
                        <div class="alert alert-warning mt-2 mb-0"><strong>Schedule cancelled.</strong> This class is no longer available for attendance.</div>
                    <?php elseif (!empty($notice['existing_status'])): ?>
                        <div class="border rounded-3 p-3 mt-2">
                            <div class="fw-semibold"><?= e($notice['class_name'] ?: 'Scheduled class') ?></div>
                            <div class="small text-secondary"><?= e(($notice['subject_code'] ?? '') . ' · ' . ($notice['subject_name'] ?? '')) ?></div>
                            <div class="small text-secondary"><?= e(($notice['program_name'] ?? '') . ' / ' . ($yearLabels[(int)($notice['year_level_order'] ?? 0)] ?? 'Year not set') . ' / ' . ($notice['section_name'] ?? '')) ?></div>
                            <div class="mt-3" id="notification-attendance-<?= (int)$notice['notification_id'] ?>" data-checkin-container="1" data-notification-id="<?= (int)$notice['notification_id'] ?>">
                                <?php $statusLabels = ['present'=>'You are Present','late'=>'You are Present · Late','absent'=>'You are marked Absent','excused'=>'Marked Excused']; ?>
                                <button type="button" class="btn <?= $notice['existing_status'] === 'present' ? 'btn-success' : ($notice['existing_status'] === 'late' ? 'btn-warning' : ($notice['existing_status'] === 'absent' ? 'btn-danger' : 'btn-secondary')) ?>" disabled aria-disabled="true"><i class="bi bi-check-circle-fill me-1"></i><?= e($statusLabels[$notice['existing_status']] ?? 'Attendance Recorded') ?></button>
                                <div class="small text-secondary mt-1"><?php if (($notice['existing_status'] ?? '') === 'absent' && !empty($notice['attendance_marked_by_user_id'])): ?>Your instructor reviewed your check-in and marked you Absent. This decision is saved and the check-in button is disabled for this class session.<?php elseif (($notice['existing_status'] ?? '') === 'absent'): ?>Your attendance is saved as Absent. The check-in window is closed and this action cannot be submitted again.<?php else: ?>This check-in is complete and cannot be submitted again. Time in: <?= e($notice['time_in'] ? date('g:i A', strtotime($notice['time_in'])) : '—') ?><?php endif; ?></div>
                            </div>
                        </div>
                    <?php elseif (!empty($notice['session_id']) && $notice['session_status'] === 'open' && (string)$notice['session_expires_at'] > $nowText): ?>
                        <div class="border border-success rounded-3 p-3 mt-2">
                            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-2"><span class="badge text-bg-success"><i class="bi bi-broadcast me-1"></i>Attendance is open</span><span class="small text-secondary">Check in now</span></div>
                            <div class="fw-semibold"><?= e($notice['class_name'] ?: 'Scheduled class') ?></div>
                            <div class="small text-secondary"><?= e(($notice['subject_code'] ?? '') . ' · ' . ($notice['subject_name'] ?? '')) ?></div>
                            <div class="small text-secondary"><?= e(($notice['program_name'] ?? '') . ' / ' . ($yearLabels[(int)($notice['year_level_order'] ?? 0)] ?? 'Year not set') . ' / ' . ($notice['section_name'] ?? '')) ?></div>
                            <div class="mt-3" id="notification-attendance-<?= (int)$notice['notification_id'] ?>" data-checkin-container="1" data-notification-id="<?= (int)$notice['notification_id'] ?>">
                            <?php if (($notice['checkin_request_status'] ?? '') === 'pending'): ?>
                                <span class="badge text-bg-warning">Under Inspection</span>
                                <div class="small text-secondary mt-1">Your location check-in is waiting for instructor review. Attendance will be finalized after the instructor's decision.</div>
                            <?php else: ?>
                                <button type="button" class="btn btn-success mark-class-present" data-notification-id="<?= (int)$notice['notification_id'] ?>" data-session-id="<?= (int)$notice['session_id'] ?>" data-container-id="notification-attendance-<?= (int)$notice['notification_id'] ?>"><i class="bi bi-check-circle-fill me-1"></i>Mark Me Present</button>
                                <div class="small text-secondary mt-1">Press once to check in. After a successful check-in this button becomes inactive and says You are Present.</div>
                            <?php endif; ?>
                            </div>
                        </div>
                    <?php elseif (!empty($notice['session_id']) && ($notice['checkin_request_status'] ?? '') === 'pending'): ?>
                        <div class="border rounded-3 p-3 mt-2 notification-checkin-panel" id="notification-attendance-<?= (int)$notice['notification_id'] ?>" data-checkin-container="1" data-notification-id="<?= (int)$notice['notification_id'] ?>">
                            <span class="badge text-bg-warning">Under Inspection</span>
                            <div class="small text-secondary mt-1">Your GPS check-in for the previous session is waiting for review. A new Mark Me Present action will become available if your instructor starts another session.</div>
                            <button type="button" class="btn btn-outline-success mt-2 notification-checkin-waiting" data-notification-id="<?= (int)$notice['notification_id'] ?>" data-container-id="notification-attendance-<?= (int)$notice['notification_id'] ?>"><i class="bi bi-check-circle me-1"></i>Mark Me Present</button>
                        </div>
                    <?php elseif (!empty($notice['session_id'])): ?>
                        <div class="border rounded-3 p-3 mt-2 notification-checkin-panel" id="notification-attendance-<?= (int)$notice['notification_id'] ?>" data-checkin-container="1" data-notification-id="<?= (int)$notice['notification_id'] ?>">
                            <div class="d-flex align-items-center gap-2 mb-2"><span class="badge text-bg-secondary">Previous attendance window closed</span><span class="small text-secondary">Waiting for instructor to start another session</span></div>
                            <button type="button" class="btn btn-outline-success mt-1 notification-checkin-waiting" data-notification-id="<?= (int)$notice['notification_id'] ?>" data-container-id="notification-attendance-<?= (int)$notice['notification_id'] ?>"><i class="bi bi-check-circle me-1"></i>Mark Me Present</button>
                            <div class="small text-secondary mt-2 notification-checkin-feedback" role="status">This button will activate when your instructor starts attendance again.</div>
                        </div>
                    <?php else: ?>
                        <div class="border rounded-3 p-3 mt-2 notification-checkin-panel" id="notification-attendance-<?= (int)$notice['notification_id'] ?>" data-checkin-container="1" data-notification-id="<?= (int)$notice['notification_id'] ?>">
                            <div class="d-flex align-items-center gap-2 mb-2"><span class="badge text-bg-secondary">Schedule posted</span><span class="small text-secondary">Waiting for instructor to open attendance</span></div>
                            <button type="button" class="btn btn-outline-success mt-1 notification-checkin-waiting" data-notification-id="<?= (int)$notice['notification_id'] ?>" data-container-id="notification-attendance-<?= (int)$notice['notification_id'] ?>">
                                <i class="bi bi-check-circle me-1"></i>Mark Me Present
                            </button>
                            <div class="small text-secondary mt-2 notification-checkin-feedback" role="status">You can open this action now. The check-in will be submitted as soon as your instructor opens attendance for this class.</div>
                        </div>
                    <?php endif; ?>
                    <?php if (empty($notice['issue_status']) || in_array($notice['issue_status'], ['resolved','dismissed'], true)): ?>
                        <details class="mt-3"><summary class="small text-danger fw-semibold">Report an incorrect class schedule</summary>
                            <form method="post" class="border rounded-3 p-3 mt-2"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="report_schedule"><input type="hidden" name="notification_id" value="<?= (int)$notice['notification_id'] ?>">
                                <label class="form-label">What is wrong?</label><select name="issue_type" class="form-select mb-2" required><option value="">Choose issue</option><option value="incorrect_details">Incorrect class details</option><option value="wrong_course">Wrong course</option><option value="wrong_section">Wrong section</option><option value="wrong_time">Wrong day or time</option><option value="cancelled_class">Class was cancelled</option><option value="other">Other</option></select>
                                <textarea name="description" class="form-control mb-2" rows="2" minlength="10" maxlength="800" required placeholder="Explain the schedule problem..."></textarea><button class="btn btn-sm btn-outline-danger">Send report to instructor</button>
                            </form>
                        </details>
                    <?php else: ?><div class="small text-success mt-2">Schedule issue report: <?= e(ucfirst((string)$notice['issue_status'])) ?></div><?php endif; ?>
                <?php else: ?>
                    <p class="text-secondary small mb-0">This notification does not have a class attendance check-in action.</p>
                <?php endif; ?>

                <div class="d-flex flex-wrap gap-2 mt-3">
                    <?php if (!(int)$notice['is_read']): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="read"><input type="hidden" name="notification_id" value="<?= (int)$notice['notification_id'] ?>"><button class="btn btn-sm btn-outline-success">Mark read</button></form><?php endif; ?>
                    <form method="post" class="notification-dismiss-form"
                          data-confirm-title="Remove this message?"
                          data-confirm-message="Remove this message from your notification inbox?"
                          data-confirm-confirm-text="Remove message"
                          data-confirm-cancel-text="Cancel"
                          data-confirm-tone="danger"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="dismiss"><input type="hidden" name="notification_id" value="<?= (int)$notice['notification_id'] ?>"><button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Delete message</button></form>
                </div>
            </div>
        </details>
    </article>
<?php endforeach; ?>
<?php if (!$notifications): ?><div class="card dashboard-tile"><div class="card-body text-center py-5"><i class="bi bi-bell fs-1 text-success"></i><h2 class="h5 mt-3">No class notifications</h2><p class="text-secondary mb-0">New schedules and attendance updates for your enrolled classes will appear here.</p></div></div><?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/student_checkin_script.php'; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
