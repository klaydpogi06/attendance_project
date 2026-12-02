<?php
/** Create idempotent instructor-activity notifications for active administrators. */
declare(strict_types=1);

function notify_admins_of_instructor_activity(
    PDO $pdo,
    int $actorUserId,
    string $eventKey,
    string $activityType,
    string $title,
    string $message,
    ?int $scheduleId = null,
    ?int $sessionId = null
): int {
    $titleLength = function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title);
    $messageLength = function_exists('mb_strlen') ? mb_strlen($message, 'UTF-8') : strlen($message);
    if (!in_array($activityType, ['schedule_created', 'attendance_started'], true)) {
        throw new InvalidArgumentException('Unsupported administrator activity type.');
    }
    if ($actorUserId < 1 || trim($eventKey) === '' || strlen($eventKey) > 120
        || trim($title) === '' || $titleLength > 150
        || trim($message) === '' || $messageLength > 500) {
        throw new InvalidArgumentException('Administrator activity notification data is invalid.');
    }

    $administrators = $pdo->query(
        "SELECT user_id FROM users WHERE role = 'admin' AND account_status = 'active'"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (!$administrators) {
        return 0;
    }

    $insert = $pdo->prepare(
        'INSERT INTO admin_activity_notifications (
            recipient_user_id, actor_user_id, event_key, activity_type, title, message,
            related_schedule_id, related_session_id
         ) VALUES (
            :recipient_user_id, :actor_user_id, :event_key, :activity_type, :title, :message,
            :schedule_id, :session_id
         )
         ON DUPLICATE KEY UPDATE notification_id = notification_id'
    );

    $created = 0;
    foreach ($administrators as $administratorId) {
        $insert->execute([
            'recipient_user_id' => (int)$administratorId,
            'actor_user_id' => $actorUserId,
            'event_key' => $eventKey,
            'activity_type' => $activityType,
            'title' => $title,
            'message' => $message,
            'schedule_id' => $scheduleId,
            'session_id' => $sessionId,
        ]);
        if ($insert->rowCount() === 1) {
            $created++;
        }
    }

    return $created;
}

function admin_active_instructor_sessions(
    PDO $pdo,
    DateTimeImmutable $now,
    DateTimeZone $timezone
): array {
    $query = $pdo->prepare(
        "SELECT ses.session_id, ses.session_expires_at, sch.class_name,
                sub.subject_code, sub.subject_name, p.program_name, sec.section_name,
                gl.sort_order AS year_level_order, t.first_name, t.last_name,
                COUNT(DISTINCT CASE WHEN att.status IN ('present', 'late') THEN att.attendance_id END) AS checkin_count
         FROM attendance_sessions ses
         INNER JOIN schedules sch ON sch.schedule_id = ses.schedule_id
         INNER JOIN teacher_assignments ta ON ta.assignment_id = sch.assignment_id
         INNER JOIN teachers t ON t.teacher_id = ta.teacher_id
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id
         LEFT JOIN attendance att ON att.session_id = ses.session_id
         WHERE ses.session_type = 'subject'
           AND ses.session_status = 'open'
           AND ses.session_expires_at > :now_text
           AND sch.is_cancelled = 0
         GROUP BY ses.session_id, ses.session_expires_at, sch.class_name,
                  sub.subject_code, sub.subject_name, p.program_name, sec.section_name,
                  gl.sort_order, t.first_name, t.last_name
         ORDER BY ses.start_time DESC, ses.session_id DESC
         LIMIT 50"
    );
    $query->execute(['now_text' => $now->format('Y-m-d H:i:s')]);
    $sessions = [];
    $yearLabels = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year', 4 => 'Fourth Year'];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $session) {
        $sessionId = (int)$session['session_id'];
        $sessions[] = [
            'session_id' => $sessionId,
            'class_name' => (string)$session['class_name'],
            'subject' => trim((string)$session['subject_code'] . ' · ' . (string)$session['subject_name']),
            'program_name' => (string)$session['program_name'],
            'section_name' => (string)$session['section_name'],
            'year_level' => $yearLabels[(int)$session['year_level_order']] ?? 'Year level not set',
            'instructor_name' => trim((string)$session['first_name'] . ' ' . (string)$session['last_name']),
            'checkin_count' => (int)$session['checkin_count'],
            'expires_at' => (new DateTimeImmutable((string)$session['session_expires_at'], $timezone))->format(DateTimeInterface::ATOM),
        ];
    }

    return $sessions;
}
