<?php
/**
 * Shared application layout.
 * The active sidebar item is inferred from the current request path so pages
 * do not need to coordinate navigation state with this header.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';

$user = current_user();
$pageTitle = isset($pageTitle) ? (string)$pageTitle : APP_NAME;

$requestPath = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$basePath = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
if ($basePath !== '' && str_starts_with($requestPath, $basePath)) {
    $routePath = substr($requestPath, strlen($basePath));
} else {
    $routePath = $requestPath;
}
$routePath = '/' . ltrim($routePath, '/');
if ($routePath === '//') {
    $routePath = '/';
}
$isAdminDashboard = $user && $user['role'] === 'admin' && $routePath === '/admin/dashboard.php';

$navigationGroups = [];
$studentUnreadNotifications = 0;
$teacherPendingScheduleIssues = 0;
$teacherPendingGpsReviews = 0;
$teacherPendingAbsenceExcuses = 0;
$teacherUnreadExcuseComments = 0;
$adminUnreadActivity = 0;
$adminPendingRegistrations = 0;
if ($user && $user['role'] === 'student') {
    try {
        $notificationQuery = db()->prepare(
            'SELECT
                (SELECT COUNT(*) FROM student_notifications
                 WHERE user_id = :student_user_id AND is_read = 0 AND deleted_at IS NULL)
                +
                (SELECT COUNT(*) FROM absence_excuse_notifications
                 WHERE recipient_user_id = :excuse_user_id AND is_read = 0)
                +
                (SELECT COUNT(*) FROM attendance_checkin_notifications
                 WHERE recipient_user_id = :attendance_notice_user_id AND is_read = 0)'
        );
        $notificationQuery->execute([
            'student_user_id' => (int)$user['user_id'],
            'excuse_user_id' => (int)$user['user_id'],
            'attendance_notice_user_id' => (int)$user['user_id'],
        ]);
        $studentUnreadNotifications = (int)$notificationQuery->fetchColumn();
    } catch (Throwable $e) {
        error_log('Student notification count unavailable: ' . $e->getMessage());
    }
} elseif ($user && $user['role'] === 'teacher') {
    try {
        $issueCountQuery = db()->prepare(
            "SELECT COUNT(*)
             FROM schedule_issue_reports sir
             INNER JOIN teachers t ON t.teacher_id = sir.teacher_id
             WHERE t.user_id = :user_id AND sir.status = 'pending'"
        );
        $issueCountQuery->execute(['user_id' => (int)$user['user_id']]);
        $teacherPendingScheduleIssues = (int)$issueCountQuery->fetchColumn();
        $excuseCountQuery = db()->prepare(
            "SELECT COUNT(*)
             FROM absence_excuse_requests req
             INNER JOIN teachers t ON t.teacher_id = req.instructor_id
             WHERE t.user_id = :user_id AND req.status = 'pending'
               AND EXISTS (
                   SELECT 1 FROM attendance att
                   INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
                   INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
                       AND ta.teacher_id = req.instructor_id AND ta.subject_id = req.subject_id
                       AND ta.assignment_status = 'active'
                   WHERE att.attendance_id = req.attendance_id
               )"
        );
        $excuseCountQuery->execute(['user_id' => (int)$user['user_id']]);
        $teacherPendingAbsenceExcuses = (int)$excuseCountQuery->fetchColumn();
        $excuseCommentCountQuery = db()->prepare(
            "SELECT COUNT(*)
             FROM absence_excuse_notifications
             WHERE recipient_user_id = :user_id
               AND notification_type = 'comment'
               AND is_read = 0"
        );
        $excuseCommentCountQuery->execute(['user_id' => (int)$user['user_id']]);
        $teacherUnreadExcuseComments = (int)$excuseCommentCountQuery->fetchColumn();
    } catch (Throwable $e) {
        // Older installations may not have schedule issue reporting enabled.
        error_log('Instructor notification count unavailable: ' . $e->getMessage());
    }
}
if ($user && $user['role'] === 'teacher') {
    try {
        $gpsReviewCountQuery = db()->prepare(
            "SELECT COUNT(*)
             FROM attendance_checkin_requests req
             INNER JOIN attendance_sessions ses ON ses.session_id = req.session_id
             INNER JOIN teachers t ON t.teacher_id = ses.teacher_id
             WHERE t.user_id = :user_id AND req.status = 'pending'"
        );
        $gpsReviewCountQuery->execute(['user_id' => (int)$user['user_id']]);
        $teacherPendingGpsReviews = (int)$gpsReviewCountQuery->fetchColumn();
    } catch (Throwable $e) {
        error_log('Instructor GPS review count unavailable: ' . $e->getMessage());
    }
}
if ($user && $user['role'] === 'admin') {
    try {
        $adminActivityCountQuery = db()->prepare(
            'SELECT COUNT(*) FROM admin_activity_notifications
             WHERE recipient_user_id = :user_id AND is_read = 0'
        );
        $adminActivityCountQuery->execute(['user_id' => (int)$user['user_id']]);
        $adminUnreadActivity = (int)$adminActivityCountQuery->fetchColumn();
    } catch (Throwable $e) {
        error_log('Administrator activity count unavailable: ' . $e->getMessage());
    }
    try {
        $adminRegistrationCountQuery = db()->query(
            "SELECT COUNT(*) FROM registration_requests WHERE status = 'pending'"
        );
        $adminPendingRegistrations = (int)$adminRegistrationCountQuery->fetchColumn();
    } catch (Throwable $e) {
        error_log('Administrator registration count unavailable: ' . $e->getMessage());
    }

    $navigationGroups = [
        ['title' => 'MENU', 'items' => [
            ['label' => 'Dashboard', 'path' => '/admin/dashboard.php', 'icon' => 'bi-grid-1x2-fill'],
            ['label' => 'College courses', 'path' => '/admin/programs.php', 'icon' => 'bi-mortarboard-fill'],
            ['label' => 'Students', 'path' => '/admin/students.php', 'icon' => 'bi-people-fill'],
            ['label' => 'Instructors', 'path' => '/admin/teachers.php', 'icon' => 'bi-person-badge-fill'],
            ['label' => 'Registration approvals', 'path' => '/admin/registrations.php', 'icon' => 'bi-person-check-fill'],
            ['label' => 'Courses & year levels', 'path' => '/admin/sections.php', 'icon' => 'bi-calendar2-range'],
            ['label' => 'Subjects', 'path' => '/admin/subjects.php', 'icon' => 'bi-journal-bookmark-fill'],
            ['label' => 'Instructor assignments', 'path' => '/admin/assignments.php', 'icon' => 'bi-person-workspace'],
            ['label' => 'Schedules', 'path' => '/admin/schedules.php', 'icon' => 'bi-calendar-week-fill'],
            ['label' => 'Daily attendance', 'path' => '/admin/daily_attendance.php', 'icon' => 'bi-calendar-check-fill'],
            ['label' => 'Reports', 'path' => '/admin/reports.php', 'icon' => 'bi-bar-chart-fill'],
            ['label' => 'Corrections', 'path' => '/admin/corrections.php', 'icon' => 'bi-pencil-square'],
        ]],
        ['title' => 'GENERAL', 'items' => [
            ['label' => 'Instructor activity', 'path' => '/admin/activity.php', 'icon' => 'bi-bell-fill'],
            ['label' => 'Audit log', 'path' => '/admin/audit_logs.php', 'icon' => 'bi-journal-text'],
            ['label' => 'Account security', 'path' => '/admin/account_security.php', 'icon' => 'bi-shield-lock-fill'],
            ['label' => 'School settings', 'path' => '/admin/settings.php', 'icon' => 'bi-gear-fill'],
        ]],
    ];
} elseif ($user && $user['role'] === 'teacher') {
    $navigationGroups = [
        ['title' => 'MENU', 'items' => [
            ['label' => 'Dashboard', 'path' => '/teacher/dashboard.php', 'icon' => 'bi-grid-1x2-fill'],
            ['label' => 'My classes', 'path' => '/teacher/classes.php', 'icon' => 'bi-people-fill'],
            ['label' => 'Schedules', 'path' => '/teacher/schedules.php', 'icon' => 'bi-calendar-week-fill'],
            ['label' => 'Attendance history', 'path' => '/teacher/attendance.php', 'icon' => 'bi-clipboard-check-fill'],
            ['label' => 'Present students', 'path' => '/teacher/present.php', 'icon' => 'bi-person-check-fill'],
            ['label' => 'Absent students', 'path' => '/teacher/absent.php', 'icon' => 'bi-person-x-fill'],
            ['label' => 'Absence excuses', 'path' => '/teacher/absence_excuses.php', 'icon' => 'bi-file-earmark-medical'],
            ['label' => 'Reports', 'path' => '/teacher/reports.php', 'icon' => 'bi-bar-chart-fill'],
        ]],
        ['title' => 'GENERAL', 'items' => [
            ['label' => 'Attendance corrections', 'path' => '/teacher/corrections.php', 'icon' => 'bi-pencil-square'],
        ]],
    ];
} elseif ($user && $user['role'] === 'student') {
    $navigationGroups = [
        ['title' => 'MENU', 'items' => [
            ['label' => 'Dashboard', 'path' => '/student/dashboard.php', 'icon' => 'bi-grid-1x2-fill', 'student_nav' => 'dashboard'],
            ['label' => 'Available attendance', 'path' => '/student/dashboard.php', 'fragment' => 'available-attendance', 'icon' => 'bi-check-circle-fill', 'student_nav' => 'available-attendance'],
            ['label' => 'Class notifications', 'path' => '/student/notifications.php', 'icon' => 'bi-bell-fill'],
            ['label' => 'Attendance history', 'path' => '/student/attendance.php', 'icon' => 'bi-clipboard-check-fill'],
            ['label' => 'Absence excuses', 'path' => '/student/absence_excuses.php', 'icon' => 'bi-file-earmark-medical'],
            ['label' => 'My profile', 'path' => '/student/profile.php', 'icon' => 'bi-person-circle'],
        ]],
        ['title' => 'GENERAL', 'items' => [
            ['label' => 'Change password', 'path' => '/student/change_password.php', 'icon' => 'bi-shield-lock-fill'],
        ]],
    ];
}

$displayName = trim((string)($user['display_name'] ?? ''));
// Always prefer the currently registered profile name over a stale session label.
// The original sample T-001 account used the placeholder name "CBIT Instructor".
// Until that sample profile is edited with a real name, show its actual account ID.
if ($user && $user['role'] === 'teacher') {
    $teacherAccountId = trim((string)($user['username'] ?? ''));
    $displayName = $teacherAccountId !== '' ? $teacherAccountId : 'Instructor';
    try {
        $nameQuery = db()->prepare('SELECT first_name, last_name FROM teachers WHERE user_id = :user_id LIMIT 1');
        $nameQuery->execute(['user_id' => (int)$user['user_id']]);
        $registeredName = $nameQuery->fetch(PDO::FETCH_ASSOC);
        if ($registeredName) {
            $registeredDisplayName = trim((string)$registeredName['first_name'] . ' ' . (string)$registeredName['last_name']);
            $isLegacySampleName = strcasecmp(preg_replace('/\s+/', ' ', $registeredDisplayName), 'CBIT Instructor') === 0
                && strcasecmp($teacherAccountId, 'T-001') === 0;
            if ($registeredDisplayName !== '' && !$isLegacySampleName) {
                $displayName = $registeredDisplayName;
            }
        }
    } catch (Throwable $nameError) {
        error_log('Instructor display name lookup failed: ' . $nameError->getMessage());
    }
} elseif ($user && $user['role'] === 'student') {
    try {
        $nameQuery = db()->prepare('SELECT first_name, middle_name, last_name FROM students WHERE user_id = :user_id LIMIT 1');
        $nameQuery->execute(['user_id' => (int)$user['user_id']]);
        $registeredName = $nameQuery->fetch(PDO::FETCH_ASSOC);
        if ($registeredName) {
            $registeredDisplayName = trim(implode(' ', array_filter([
                (string)($registeredName['first_name'] ?? ''),
                (string)($registeredName['middle_name'] ?? ''),
                (string)($registeredName['last_name'] ?? ''),
            ], static fn(string $part): bool => trim($part) !== '')));
            if ($registeredDisplayName !== '') {
                $displayName = $registeredDisplayName;
            }
        }
    } catch (Throwable $nameError) {
        error_log('Student display name lookup failed: ' . $nameError->getMessage());
    }
}
if ($displayName === '') {
    $displayName = (string)($user['username'] ?? 'Account');
}
$avatarInitial = 'U';
if ($displayName !== '') {
    $firstCharacter = function_exists('mb_substr') ? mb_substr($displayName, 0, 1, 'UTF-8') : substr($displayName, 0, 1);
    $avatarInitial = function_exists('mb_strtoupper') ? mb_strtoupper($firstCharacter, 'UTF-8') : strtoupper($firstCharacter);
}
$roleLabel = !$user ? '' : ($user['role'] === 'teacher' ? 'Instructor' : ucfirst((string)$user['role']));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#131313">
    <title><?= e($pageTitle) ?> | <?= e(APP_NAME) ?></title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= e(app_url('/assets/css/style.css?v=20261201-google-maps-v81')) ?>" rel="stylesheet">
</head>
<body class="<?= $user ? 'app-body app-role-' . e((string)$user['role']) . ($isAdminDashboard ? ' app-admin-dashboard' : '') : 'auth-body' ?>">
<?php if ($user): ?>
<div class="app-shell">
    <aside class="app-sidebar" id="appSidebar" aria-label="Main navigation">
        <a class="brand-lockup" href="<?= e(dashboard_url($user['role'])) ?>">
            <span class="brand-mark"><i class="bi bi-mortarboard-fill"></i></span>
            <span class="brand-copy"><strong>CampusPulse</strong><small>CAMPUS ATTENDANCE</small></span>
        </a>

        <div class="sidebar-navigation">
            <?php foreach ($navigationGroups as $group): ?>
                <div class="sidebar-section-title"><?= e($group['title']) ?></div>
                <nav class="sidebar-nav">
                    <?php foreach ($group['items'] as $item): ?>
                        <?php
                        $activeAliases = [
                            '/teacher/classes.php' => ['/teacher/class.php'],
                            '/teacher/corrections.php' => ['/teacher/correct_attendance.php'],
                            '/admin/corrections.php' => ['/admin/correct_attendance.php'],
                            '/teacher/absence_excuses.php' => ['/student/absence_excuse_comments.php'],
                            '/student/absence_excuses.php' => ['/student/absence_excuse_comments.php'],
                        ];
                        $isActive = $routePath === $item['path'] || in_array($routePath, $activeAliases[$item['path']] ?? [], true);
                        if (($item['student_nav'] ?? '') === 'available-attendance') {
                            $isActive = false;
                        }
                        $itemHref = app_url($item['path']);
                        if (!empty($item['fragment'])) {
                            $itemHref .= '#' . rawurlencode((string)$item['fragment']);
                        }
                        $studentNavAttribute = !empty($item['student_nav']) ? ' data-student-nav="' . e((string)$item['student_nav']) . '"' : '';
                        $sidebarActivityCount = 0;
                        if ($user['role'] === 'student' && $item['path'] === '/student/notifications.php') {
                            $sidebarActivityCount = $studentUnreadNotifications;
                        } elseif ($user['role'] === 'teacher' && $item['path'] === '/teacher/dashboard.php') {
                            $sidebarActivityCount = $teacherPendingGpsReviews;
                        } elseif ($user['role'] === 'teacher' && $item['path'] === '/teacher/schedules.php') {
                            $sidebarActivityCount = $teacherPendingScheduleIssues;
                        } elseif ($user['role'] === 'teacher' && $item['path'] === '/teacher/absence_excuses.php') {
                            $sidebarActivityCount = $teacherPendingAbsenceExcuses + $teacherUnreadExcuseComments;
                        } elseif ($user['role'] === 'admin' && $item['path'] === '/admin/activity.php') {
                            $sidebarActivityCount = $adminUnreadActivity;
                        } elseif ($user['role'] === 'admin' && $item['path'] === '/admin/registrations.php') {
                            $sidebarActivityCount = $adminPendingRegistrations;
                        }
                        $adminActivityLinkId = $user['role'] === 'admin' && $item['path'] === '/admin/activity.php'
                            ? ' id="admin-activity-sidebar-link"'
                            : '';
                        $teacherGpsReviewLinkId = $user['role'] === 'teacher' && $item['path'] === '/teacher/dashboard.php'
                            ? ' id="teacher-gps-review-sidebar-link"'
                            : '';
                        ?>
                        <a class="sidebar-link<?= $isActive ? ' active' : '' ?><?= $sidebarActivityCount > 0 ? ' has-sidebar-activity' : '' ?>"<?= $adminActivityLinkId ?><?= $teacherGpsReviewLinkId ?> data-nav-item<?= $studentNavAttribute ?> href="<?= e($itemHref) ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
                            <i class="bi <?= e($item['icon']) ?>"></i>
                            <span><?= e($item['label']) ?></span>
                            <?php if ($user['role'] === 'student' && $item['path'] === '/student/notifications.php' && $studentUnreadNotifications > 0): ?>
                                <span class="sidebar-unread-badge" aria-label="<?= (int)$studentUnreadNotifications ?> unread notifications"><?= (int)$studentUnreadNotifications > 99 ? '99+' : (int)$studentUnreadNotifications ?></span>
                            <?php endif; ?>
                            <?php if ($user['role'] === 'teacher' && $item['path'] === '/teacher/absence_excuses.php' && ($teacherPendingAbsenceExcuses + $teacherUnreadExcuseComments) > 0): ?>
                                <?php $teacherAbsenceNoticeCount = $teacherPendingAbsenceExcuses + $teacherUnreadExcuseComments; ?>
                                <span class="sidebar-unread-badge" aria-label="<?= (int)$teacherPendingAbsenceExcuses ?> pending absence excuse requests and <?= (int)$teacherUnreadExcuseComments ?> unread comments"><?= $teacherAbsenceNoticeCount > 99 ? '99+' : $teacherAbsenceNoticeCount ?></span>
                            <?php endif; ?>
                            <?php if ($user['role'] === 'teacher' && $item['path'] === '/teacher/schedules.php' && $teacherPendingScheduleIssues > 0): ?>
                                <span class="sidebar-unread-badge" aria-label="<?= (int)$teacherPendingScheduleIssues ?> pending schedule reports"><?= $teacherPendingScheduleIssues > 99 ? '99+' : (int)$teacherPendingScheduleIssues ?></span>
                            <?php endif; ?>
                            <?php if ($user['role'] === 'teacher' && $item['path'] === '/teacher/dashboard.php'): ?>
                                <span class="sidebar-unread-badge" id="teacher-gps-review-sidebar-badge" aria-label="<?= (int)$teacherPendingGpsReviews ?> pending GPS review requests"<?= $teacherPendingGpsReviews < 1 ? ' hidden' : '' ?>><?= $teacherPendingGpsReviews > 99 ? '99+' : (int)$teacherPendingGpsReviews ?></span>
                            <?php endif; ?>
                            <?php if ($user['role'] === 'admin' && $item['path'] === '/admin/activity.php'): ?>
                                <span class="sidebar-unread-badge" id="admin-activity-sidebar-badge" aria-label="<?= (int)$adminUnreadActivity ?> unread instructor activity notifications"<?= $adminUnreadActivity < 1 ? ' hidden' : '' ?>><?= $adminUnreadActivity > 99 ? '99+' : (int)$adminUnreadActivity ?></span>
                            <?php endif; ?>
                            <?php if ($user['role'] === 'admin' && $item['path'] === '/admin/registrations.php' && $adminPendingRegistrations > 0): ?>
                                <span class="sidebar-unread-badge" aria-label="<?= (int)$adminPendingRegistrations ?> pending registration requests"><?= $adminPendingRegistrations > 99 ? '99+' : (int)$adminPendingRegistrations ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            <?php endforeach; ?>
        </div>

        <div class="sidebar-footer">
            <div class="sidebar-bottom-note">
                <span class="online-dot"></span>
                <span>School workspace</span>
            </div>
            <form method="post" action="<?= e(app_url('/authentication/logout.php')) ?>" class="sidebar-logout-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button class="logout-button sidebar-logout-button" type="submit">
                    <i class="bi bi-box-arrow-right"></i><span>Logout</span>
                </button>
            </form>
        </div>
    </aside>

    <div class="app-main">
        <header class="topbar<?= $isAdminDashboard ? ' topbar-dashboard' : '' ?>">
            <button class="sidebar-toggle" id="sidebarToggle" type="button" aria-label="Toggle navigation" aria-controls="appSidebar" aria-expanded="false">
                <i class="bi bi-list"></i>
            </button>
            <?php if ($isAdminDashboard): ?>
                <div class="topbar-dashboard-title">
                    <span>Student Attendance</span>
                    <strong>Dashboard</strong>
                </div>
            <?php endif; ?>
            <div class="topbar-search">
                <i class="bi bi-search"></i>
                <input type="search" id="sidebarSearch" placeholder="Search menu" aria-label="Search menu items" autocomplete="off">
            </div>
            <div class="topbar-spacer"></div>
            <?php if ($user['role'] === 'admin'): ?>
                <a class="topbar-notification-link topbar-admin-notification" id="admin-activity-topbar-link" href="<?= e(app_url('/admin/activity.php')) ?>" aria-label="Instructor activity<?= $adminUnreadActivity > 0 ? ', ' . (int)$adminUnreadActivity . ' unread' : '' ?>" title="Instructor activity">
                    <i class="bi bi-bell"></i>
                    <span class="topbar-notification-dot" id="admin-activity-topbar-dot"<?= $adminUnreadActivity < 1 ? ' hidden' : '' ?>></span>
                </a>
            <?php elseif ($user['role'] === 'student'): ?>
                <div class="topbar-profile topbar-student-profile" aria-label="Signed-in student">
                    <span class="avatar avatar-topbar"><?= e($avatarInitial) ?></span>
                    <span class="topbar-profile-copy">
                        <strong><?= e($displayName) ?></strong>
                        <small>Student · <?= e((string)$user['username']) ?></small>
                    </span>
                </div>
                <a class="topbar-notification-link" href="<?= e(app_url('/student/notifications.php')) ?>" aria-label="Class notifications<?= $studentUnreadNotifications > 0 ? ', ' . (int)$studentUnreadNotifications . ' unread' : '' ?>" title="Class notifications">
                    <i class="bi bi-bell"></i>
                    <?php if ($studentUnreadNotifications > 0): ?><span class="topbar-notification-dot"></span><?php endif; ?>
                </a>
            <?php elseif ($user['role'] === 'teacher'): ?>
                <div class="topbar-profile topbar-student-profile" aria-label="Signed-in instructor">
                    <span class="avatar avatar-topbar"><?= e($avatarInitial) ?></span>
                    <span class="topbar-profile-copy">
                        <strong><?= e($displayName) ?></strong>
                        <small>Instructor · <?= e((string)$user['username']) ?></small>
                    </span>
                </div>
                <a class="topbar-notification-link" href="<?= e(app_url('/teacher/schedules.php#schedule-issues')) ?>"
                   aria-label="Class schedule reports<?= $teacherPendingScheduleIssues > 0 ? ', ' . $teacherPendingScheduleIssues . ' pending' : '' ?>"
                   title="Class schedule reports">
                    <i class="bi bi-bell"></i>
                    <?php if ($teacherPendingScheduleIssues > 0): ?><span class="topbar-notification-dot"></span><?php endif; ?>
                </a>
            <?php endif; ?>
        </header>
        <main class="app-content">
<?php else: ?>
<div class="auth-shell">
    <header class="auth-topbar">
        <a class="brand-lockup" href="<?= e(app_url('/index.php')) ?>">
            <span class="brand-mark"><i class="bi bi-mortarboard-fill"></i></span>
            <span class="brand-copy"><strong>CampusPulse</strong><small>CAMPUS ATTENDANCE</small></span>
        </a>
        <span class="auth-topbar-note"><i class="bi bi-shield-check me-1"></i>Authorized school access</span>
    </header>
    <main class="auth-content container py-4">
<?php endif; ?>
