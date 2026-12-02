<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('student', 'teacher');
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/absence_excuse_helpers.php';

$pdo = db();
$profileId = null;
if ($user['role'] === 'student') {
    require_once __DIR__ . '/../includes/student_helpers.php';
    $profile = student_profile((int)$user['user_id']);
    $profileId = $profile ? (int)$profile['student_id'] : null;
} else {
    require_once __DIR__ . '/../includes/teacher_helpers.php';
    $profile = teacher_profile((int)$user['user_id']);
    $profileId = $profile ? (int)$profile['teacher_id'] : null;
}
if ($profileId === null) {
    http_response_code(404);
    exit('Your school profile could not be found.');
}

$requestId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($requestId === false) {
    http_response_code(404);
    exit('Absence excuse request not found.');
}

$requestQuery = $pdo->prepare(
    "SELECT req.id, req.student_id, req.instructor_id, req.reason, req.attachment_original_name,
            req.status, ses.attendance_date, sub.subject_code, sub.subject_name,
            st.student_number, st.user_id AS student_user_id,
            CONCAT_WS(' ', st.first_name, NULLIF(st.middle_name, ''), st.last_name) AS student_name,
            tch.user_id AS instructor_user_id,
            COALESCE(NULLIF(CONCAT_WS(' ', NULLIF(tch.first_name, ''), NULLIF(tch.last_name, '')), ''), 'Instructor') AS instructor_name
     FROM absence_excuse_requests req
     INNER JOIN attendance att ON att.attendance_id = req.attendance_id AND att.student_id = req.student_id
     INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
     INNER JOIN subjects sub ON sub.subject_id = req.subject_id
     INNER JOIN students st ON st.student_id = req.student_id
     INNER JOIN teachers tch ON tch.teacher_id = req.instructor_id
     WHERE req.id = :request_id
     LIMIT 1"
);
$requestQuery->execute(['request_id' => (int)$requestId]);
$request = $requestQuery->fetch(PDO::FETCH_ASSOC);
$isParticipant = $request && (
    ($user['role'] === 'student' && (int)$request['student_id'] === $profileId)
    || ($user['role'] === 'teacher' && (int)$request['instructor_id'] === $profileId)
);
if (!$isParticipant) {
    http_response_code(404);
    exit('Absence excuse request not found.');
}

if (in_array($user['role'], ['student', 'teacher'], true)) {
    $markCommentNotificationsRead = $pdo->prepare(
        "UPDATE absence_excuse_notifications
         SET is_read = 1, read_at = NOW()
         WHERE request_id = :request_id
           AND recipient_user_id = :recipient_user_id
           AND notification_type = 'comment'
           AND is_read = 0"
    );
    $markCommentNotificationsRead->execute([
        'request_id' => (int)$request['id'],
        'recipient_user_id' => (int)$user['user_id'],
    ]);
}

$returnUrl = app_url('/student/absence_excuse_comments.php?id=' . (int)$request['id']);
$isAjaxRequest = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $responseMessage = '';
    $responseType = 'danger';
    $responseStatus = 422;
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form token expired. Refresh the page and try again.');
        }
        $commentInput = $_POST['comment'] ?? '';
        if (!is_string($commentInput)) {
            throw new InvalidArgumentException('Enter a valid comment.');
        }
        $comment = trim($commentInput);
        $commentLength = function_exists('mb_strlen') ? mb_strlen($comment, 'UTF-8') : strlen($comment);
        if ($commentLength < 1 || $commentLength > 2000) {
            throw new InvalidArgumentException('Comments must be between 1 and 2,000 characters.');
        }

        $pdo->beginTransaction();
        $insertComment = $pdo->prepare(
            'INSERT INTO absence_excuse_comments (request_id, author_user_id, comment_text)
             VALUES (:request_id, :author_user_id, :comment_text)'
        );
        $insertComment->execute([
            'request_id' => (int)$request['id'],
            'author_user_id' => (int)$user['user_id'],
            'comment_text' => $comment,
        ]);
        $recipientUserId = $user['role'] === 'teacher'
            ? (int)$request['student_user_id']
            : (int)$request['instructor_user_id'];
        $noticeTitle = $user['role'] === 'teacher' ? 'New instructor comment' : 'New student reply';
        $noticeMessage = $user['role'] === 'teacher'
            ? 'Your instructor commented on absence excuse request #' . (int)$request['id'] . '. Open the request to read and reply.'
            : 'A student replied to absence excuse request #' . (int)$request['id'] . '. Open the request to read and reply.';
        $notifyParticipant = $pdo->prepare(
            "INSERT INTO absence_excuse_notifications
                (request_id, recipient_user_id, notification_type, title, message)
             VALUES
                (:request_id, :recipient_user_id, 'comment', :title, :message)
             ON DUPLICATE KEY UPDATE
                title = VALUES(title),
                message = VALUES(message),
                is_read = 0,
                read_at = NULL,
                created_at = NOW()"
        );
        $notifyParticipant->execute([
            'request_id' => (int)$request['id'],
            'recipient_user_id' => $recipientUserId,
            'title' => $noticeTitle,
            'message' => $noticeMessage,
        ]);
        $pdo->commit();
        $responseType = 'success';
        $responseStatus = 200;
        $responseMessage = $user['role'] === 'teacher'
            ? 'Your comment was sent to the student.'
            : 'Your reply was sent to the instructor.';
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $responseMessage = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Absence excuse comment failed: ' . $exception->getMessage());
        $responseStatus = 500;
        $responseMessage = 'Your comment could not be saved. Please try again.';
    }
    if ($isAjaxRequest) {
        http_response_code($responseStatus);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'ok' => $responseType === 'success',
            'message' => $responseMessage,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        exit;
    }
    set_flash($responseType, $responseMessage);
    redirect($returnUrl);
}

$messagesAction = ($_GET['action'] ?? '') === 'messages';
if ($messagesAction) {
    $afterCommentId = filter_var($_GET['after_id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($afterCommentId === false) {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Invalid comment cursor.']);
        exit;
    }
}
$commentsQuery = $pdo->prepare(
    "SELECT c.id, c.comment_text, c.created_at, author.role, author.username,
            CONCAT_WS(' ', st.first_name, NULLIF(st.middle_name, ''), st.last_name) AS student_name,
            COALESCE(NULLIF(CONCAT_WS(' ', NULLIF(tch.first_name, ''), NULLIF(tch.last_name, '')), ''), 'Instructor') AS instructor_name
     FROM absence_excuse_comments c
     INNER JOIN users author ON author.user_id = c.author_user_id
     LEFT JOIN students st ON st.user_id = author.user_id
     LEFT JOIN teachers tch ON tch.user_id = author.user_id
     WHERE c.request_id = :request_id
       AND c.id > :after_id
     ORDER BY c.id ASC"
);
$commentsQuery->execute([
    'request_id' => (int)$request['id'],
    'after_id' => $messagesAction ? (int)$afterCommentId : 0,
]);
$comments = $commentsQuery->fetchAll(PDO::FETCH_ASSOC);
if ($messagesAction) {
    $messages = array_map(static function (array $comment): array {
        $role = (string)$comment['role'];
        $senderName = $role === 'student'
            ? (string)$comment['student_name']
            : ($role === 'teacher' ? (string)$comment['instructor_name'] : '');
        if ($senderName === '') {
            $senderName = (string)$comment['username'];
        }
        $createdAt = new DateTimeImmutable((string)$comment['created_at']);

        return [
            'id' => (int)$comment['id'],
            'text' => (string)$comment['comment_text'],
            'role' => $role,
            'role_label' => $role === 'teacher' ? 'Instructor' : ucfirst($role),
            'sender_name' => $senderName,
            'created_at' => $createdAt->format(DATE_ATOM),
            'created_label' => $createdAt->format('M j, Y g:i A'),
        ];
    }, $comments);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['messages' => $messages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}
$lastCommentId = $comments ? max(array_map(static fn(array $comment): int => (int)$comment['id'], $comments)) : 0;

$pageTitle = 'Request comments';
require __DIR__ . '/../includes/header.php';
?>
<div class="mb-4">
    <span class="eyebrow">ABSENCE EXCUSE REQUEST</span>
    <h1 class="h2 fw-bold mb-1">Request #<?= (int)$request['id'] ?> Comments</h1>
    <p class="text-secondary mb-0">A private conversation between the student and assigned instructor.</p>
</div>
<?= $user['role'] === 'student' ? student_flash_html() : teacher_flash_html() ?>
<div class="card dashboard-tile mb-4"><div class="card-body">
    <div class="d-flex justify-content-between align-items-start gap-3 flex-wrap mb-3">
        <div>
            <h2 class="h5 fw-bold mb-1"><?= e($request['subject_code'] . ' · ' . $request['subject_name']) ?></h2>
            <div class="text-secondary"><?= e(date('M j, Y', strtotime($request['attendance_date']))) ?> · <?= e($request['student_name']) ?> · Instructor: <?= e($request['instructor_name']) ?></div>
        </div>
        <span class="badge <?= e(absence_excuse_status_badge($request['status'])) ?>"><?= e(ucfirst($request['status'])) ?></span>
    </div>
    <h3 class="h6 fw-semibold">Reason for absence</h3>
    <p class="request-reason"><?= e($request['reason']) ?></p>
    <a class="text-break" href="<?= e(app_url('/student/absence_excuse_attachment.php?id=' . (int)$request['id'])) ?>"><i class="bi bi-paperclip me-1"></i><?= e($request['attachment_original_name']) ?></a>
</div></div>
<section class="card dashboard-tile absence-excuse-conversation mb-4" aria-labelledby="discussion-heading">
    <div class="card-body">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
        <h2 class="h5 fw-bold mb-0" id="discussion-heading">Comments and discussion</h2>
        <span class="badge text-bg-secondary" id="comment-count" data-count="<?= count($comments) ?>"><?= count($comments) ?> <?= count($comments) === 1 ? 'message' : 'messages' ?></span>
    </div>
    <div
        class="absence-excuse-message-thread mb-4"
        id="absence-excuse-thread"
        data-current-role="<?= e((string)$user['role']) ?>"
        data-last-id="<?= $lastCommentId ?>"
        data-poll-url="<?= e(app_url('/student/absence_excuse_comments.php?id=' . (int)$request['id'] . '&action=messages')) ?>"
        aria-live="polite"
    >
        <?php foreach ($comments as $comment): ?>
            <?php
            $isStudentMessage = $comment['role'] === 'student';
            $authorName = $comment['role'] === 'student'
                ? (string)$comment['student_name']
                : ($comment['role'] === 'teacher' ? (string)$comment['instructor_name'] : '');
            if ($authorName === '') {
                $authorName = (string)$comment['username'];
            }
            ?>
            <article class="absence-excuse-message-row <?= $isStudentMessage ? 'is-student' : 'is-instructor' ?>" data-comment-id="<?= (int)$comment['id'] ?>">
                <div class="absence-excuse-message">
                    <div class="d-flex justify-content-between align-items-baseline gap-3 flex-wrap mb-2">
                        <strong><?= e($authorName) ?> <span class="text-secondary fw-normal">(<?= e($comment['role'] === 'teacher' ? 'Instructor' : ucfirst((string)$comment['role'])) ?>)</span></strong>
                        <time class="small text-secondary" datetime="<?= e(date(DATE_ATOM, strtotime($comment['created_at']))) ?>"><?= e(date('M j, Y g:i A', strtotime($comment['created_at']))) ?></time>
                    </div>
                    <p class="mb-0 absence-excuse-message-text"><?= e($comment['comment_text']) ?></p>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <p class="absence-excuse-empty-state mb-4" id="comment-empty-state"<?= $comments ? ' hidden' : '' ?>>No comments yet. Start the conversation below.</p>
    <div class="small text-secondary" id="conversation-status" role="status" aria-live="polite" hidden></div>
    <form method="post" class="absence-excuse-composer" id="absence-excuse-composer">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <label class="form-label fw-semibold" for="comment"><?= $user['role'] === 'student' ? 'Write a reply' : 'Write a comment' ?></label>
        <textarea class="form-control" id="comment" name="comment" rows="3" maxlength="2000" placeholder="<?= $user['role'] === 'student' ? 'Ask a question or add information about your excuse request.' : 'Share feedback or ask the student for clarification.' ?>" required></textarea>
        <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
            <button class="btn btn-primary" type="submit" id="send-comment-button"><i class="bi bi-send me-1"></i><?= $user['role'] === 'student' ? 'Send Reply' : 'Send Comment' ?></button>
        </div>
    </form>
</div>
</section>
<a class="btn btn-outline-secondary mb-4" href="<?= e(app_url($user['role'] === 'student' ? '/student/absence_excuses.php' : '/teacher/absence_excuses.php')) ?>"><i class="bi bi-arrow-left me-1"></i>Back to absence excuses</a>
<script>
(() => {
    const thread = document.getElementById('absence-excuse-thread');
    const form = document.getElementById('absence-excuse-composer');
    const status = document.getElementById('conversation-status');
    const countBadge = document.getElementById('comment-count');
    const emptyState = document.getElementById('comment-empty-state');
    const sendButton = document.getElementById('send-comment-button');
    const commentInput = document.getElementById('comment');
    if (!thread || !form || !status || !countBadge || !emptyState || !sendButton || !commentInput) return;

    function showStatus(message) {
        status.textContent = message;
        status.hidden = false;
    }

    function hideStatus() {
        status.textContent = '';
        status.hidden = true;
    }

    let lastCommentId = Number(thread.dataset.lastId || 0);
    let messageCount = Number(countBadge.dataset.count || 0);
    let polling = false;
    let sending = false;

    function appendMessage(message) {
        const id = Number(message.id);
        if (!Number.isSafeInteger(id) || id <= lastCommentId) return;

        const isStudent = message.role === 'student';
        const row = document.createElement('article');
        row.className = `absence-excuse-message-row ${isStudent ? 'is-student' : 'is-instructor'}`;
        row.dataset.commentId = String(id);

        const bubble = document.createElement('div');
        bubble.className = 'absence-excuse-message';
        const metadata = document.createElement('div');
        metadata.className = 'd-flex justify-content-between align-items-baseline gap-3 flex-wrap mb-2';
        const sender = document.createElement('strong');
        sender.append(document.createTextNode(`${message.sender_name} `));
        const role = document.createElement('span');
        role.className = 'text-secondary fw-normal';
        role.textContent = `(${message.role_label})`;
        sender.append(role);

        const time = document.createElement('time');
        time.className = 'small text-secondary';
        time.dateTime = message.created_at;
        time.textContent = message.created_label;
        metadata.append(sender, time);

        const text = document.createElement('p');
        text.className = 'mb-0 absence-excuse-message-text';
        text.textContent = message.text;
        bubble.append(metadata, text);
        row.append(bubble);
        thread.append(row);

        lastCommentId = id;
        thread.dataset.lastId = String(id);
        messageCount += 1;
        countBadge.dataset.count = String(messageCount);
        countBadge.textContent = `${messageCount} ${messageCount === 1 ? 'message' : 'messages'}`;
        emptyState.hidden = true;
        row.scrollIntoView({behavior: 'smooth', block: 'nearest'});
    }

    async function pollMessages() {
        if (document.hidden || polling) return;
        polling = true;
        try {
            const pollUrl = new URL(thread.dataset.pollUrl, window.location.href);
            pollUrl.searchParams.set('after_id', String(lastCommentId));
            const response = await fetch(pollUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {'Accept': 'application/json'}
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.error || 'Could not load new messages.');
            result.messages.forEach(appendMessage);
            hideStatus();
        } catch (error) {
            console.error('Absence excuse conversation update failed:', error);
            showStatus('Connection interrupted. Retrying…');
        } finally {
            polling = false;
        }
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (sending) return;
        sending = true;
        sendButton.disabled = true;
        showStatus('Sending message…');
        try {
            const response = await fetch(form.action || window.location.href, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.message || 'Your message could not be sent.');
            commentInput.value = '';
            hideStatus();
            await pollMessages();
        } catch (error) {
            console.error('Absence excuse message send failed:', error);
            showStatus(error.message || 'Your message could not be sent. Please try again.');
        } finally {
            sending = false;
            sendButton.disabled = false;
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) pollMessages();
    });
    pollMessages();
    window.setInterval(pollMessages, 3000);
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
