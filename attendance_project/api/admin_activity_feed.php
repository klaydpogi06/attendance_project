<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/api_helpers.php';
require_once __DIR__ . '/../includes/admin_activity_helpers.php';

api_check_method('POST');
$user = api_require_role('admin');
$data = api_read_request_data();
api_check_csrf($data);

$afterId = filter_var($data['after_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($afterId === false) {
    api_json_response(422, ['success' => false, 'message' => 'The activity cursor is invalid. Refresh the dashboard and try again.']);
}

try {
    $pdo = db();
    $notificationsQuery = $pdo->prepare(
        'SELECT notification_id, activity_type, title, message, created_at
         FROM admin_activity_notifications
         WHERE recipient_user_id = :user_id AND notification_id > :after_id
         ORDER BY notification_id ASC
         LIMIT 25'
    );
    $notificationsQuery->execute([
        'user_id' => (int)$user['user_id'],
        'after_id' => (int)$afterId,
    ]);

    $timezoneName = $pdo->query(
        'SELECT timezone_name FROM school_settings WHERE setting_id = 1 LIMIT 1'
    )->fetchColumn();
    $timezone = new DateTimeZone(is_string($timezoneName) && $timezoneName !== '' ? $timezoneName : APP_TIMEZONE);
    $notifications = [];
    foreach ($notificationsQuery->fetchAll(PDO::FETCH_ASSOC) as $notification) {
        $createdAt = new DateTimeImmutable((string)$notification['created_at'], $timezone);
        $notifications[] = [
            'notification_id' => (int)$notification['notification_id'],
            'activity_type' => (string)$notification['activity_type'],
            'title' => (string)$notification['title'],
            'message' => (string)$notification['message'],
            'created_at' => $createdAt->format(DateTimeInterface::ATOM),
        ];
    }

    $unreadQuery = $pdo->prepare(
        'SELECT COUNT(*) FROM admin_activity_notifications
         WHERE recipient_user_id = :user_id AND is_read = 0'
    );
    $unreadQuery->execute(['user_id' => (int)$user['user_id']]);

    $now = new DateTimeImmutable('now', $timezone);
    api_json_response(200, [
        'success' => true,
        'notifications' => $notifications,
        'unread_count' => (int)$unreadQuery->fetchColumn(),
        'active_sessions' => admin_active_instructor_sessions($pdo, $now, $timezone),
    ]);
} catch (Throwable $exception) {
    api_error_response($exception, 'Administrator activity feed error');
}
