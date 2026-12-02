<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/csrf.php';

$pdo = db();
$errorMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        $errorMessage = 'Your security token expired. Refresh the page and try again.';
    } elseif (($_POST['action'] ?? '') === 'mark_all_read') {
        $markRead = $pdo->prepare(
            'UPDATE admin_activity_notifications
             SET is_read = 1, read_at = NOW()
             WHERE recipient_user_id = :user_id AND is_read = 0'
        );
        $markRead->execute(['user_id' => (int)$user['user_id']]);
        header('Location: ' . app_url('/admin/activity.php?read=1'));
        exit;
    } else {
        http_response_code(422);
        $errorMessage = 'Choose a valid activity action.';
    }
}

$activityQuery = $pdo->prepare(
    'SELECT n.notification_id, n.activity_type, n.title, n.message, n.is_read,
            n.related_schedule_id, n.related_session_id, n.created_at,
            u.username AS actor_username, t.first_name, t.last_name
     FROM admin_activity_notifications n
     LEFT JOIN users u ON u.user_id = n.actor_user_id
     LEFT JOIN teachers t ON t.user_id = n.actor_user_id
     WHERE n.recipient_user_id = :user_id
     ORDER BY n.notification_id DESC
     LIMIT 100'
);
$activityQuery->execute(['user_id' => (int)$user['user_id']]);
$activities = $activityQuery->fetchAll(PDO::FETCH_ASSOC);
$pageTitle = 'Instructor Activity';
require __DIR__ . '/../includes/header.php';
$adminActive = 'activity';
require __DIR__ . '/../includes/admin_nav.php';
?>
<div class="mb-4">
    <span class="eyebrow">SCHEDULES &amp; ATTENDANCE</span>
    <h1 class="h2 fw-bold mb-1">Instructor activity</h1>
    <p class="text-secondary mb-0">Review new class schedules and attendance sessions started by instructors.</p>
</div>
<?php if (isset($_GET['read'])): ?><div class="alert alert-success" role="status">All instructor activity notifications are marked as read.</div><?php endif; ?>
<?php if ($errorMessage !== ''): ?><div class="alert alert-danger" role="alert"><?= e($errorMessage) ?></div><?php endif; ?>
<section class="admin-activity-page card dashboard-tile" aria-label="Instructor activity notifications">
    <div class="card-body">
        <div class="admin-activity-page-heading">
            <div>
                <h2 class="h5 fw-bold mb-1">Activity notifications</h2>
                <p class="small text-secondary mb-0"><?= count($activities) ?> most recent notification(s)</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-outline-primary btn-sm" href="<?= e(app_url('/admin/dashboard.php#active-class-monitor')) ?>"><i class="bi bi-broadcast-pin me-1"></i>Monitor active classes</a>
                <?php if (array_filter($activities, static fn(array $activity): bool => (int)$activity['is_read'] === 0)): ?>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="mark_all_read">
                        <button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-check2-all me-1"></i>Mark all as read</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$activities): ?>
            <div class="admin-activity-empty"><i class="bi bi-bell-slash" aria-hidden="true"></i><p>No instructor activity yet. New schedules and started classes will appear here.</p></div>
        <?php else: ?>
            <div class="admin-activity-list">
                <?php foreach ($activities as $activity):
                    $actorName = trim((string)($activity['first_name'] ?? '') . ' ' . (string)($activity['last_name'] ?? ''));
                    if ($actorName === '') {
                        $actorName = (string)($activity['actor_username'] ?? 'Instructor');
                    }
                    $activityDate = new DateTimeImmutable((string)$activity['created_at'], new DateTimeZone(APP_TIMEZONE));
                    $activityHref = (string)$activity['activity_type'] === 'attendance_started'
                        ? app_url('/admin/dashboard.php#active-class-monitor')
                        : app_url('/admin/schedules.php');
                ?>
                    <article class="admin-activity-item<?= (int)$activity['is_read'] === 0 ? ' is-unread' : '' ?>">
                        <span class="admin-activity-icon"><i class="bi <?= (string)$activity['activity_type'] === 'attendance_started' ? 'bi-play-circle-fill' : 'bi-calendar-plus-fill' ?>"></i></span>
                        <div class="admin-activity-copy">
                            <div class="admin-activity-title-row">
                                <h3><?= e((string)$activity['title']) ?></h3>
                                <?php if ((int)$activity['is_read'] === 0): ?><span class="admin-activity-unread-label">New</span><?php endif; ?>
                            </div>
                            <p><?= e((string)$activity['message']) ?></p>
                            <small><?= e($actorName) ?> · <?= e($activityDate->format('M j, Y · g:i A')) ?></small>
                        </div>
                        <a class="admin-activity-open" href="<?= e($activityHref) ?>" aria-label="Review <?= e((string)$activity['title']) ?>"><i class="bi bi-arrow-up-right"></i></a>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
