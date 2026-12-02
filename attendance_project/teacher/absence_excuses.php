<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/absence_excuse_helpers.php';
require_once __DIR__ . '/../includes/csrf.php';

$pdo = db();
$teacher = teacher_profile((int)$user['user_id']);
if (!$teacher) {
    http_response_code(404);
    exit('Instructor profile not found. Please contact the administrator.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form token expired. Refresh the page and try again.');
        }
        $requestId = filter_var($_POST['request_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $decision = $_POST['decision'] ?? '';
        if (!is_string($decision)) {
            throw new InvalidArgumentException('Choose a valid decision.');
        }
        if ($requestId === false || !in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Choose a valid request and decision.');
        }

        $pdo->beginTransaction();
        $requestQuery = $pdo->prepare(
            "SELECT req.id, req.student_id, req.status, req.attendance_id, req.subject_id,
                    req.instructor_id, ses.attendance_date, sub.subject_name, st.user_id AS student_user_id,
                    CONCAT_WS(' ', st.first_name, NULLIF(st.middle_name, ''), st.last_name) AS student_name
             FROM absence_excuse_requests req
             INNER JOIN attendance att ON att.attendance_id = req.attendance_id
             INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
             INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
                 AND ta.teacher_id = req.instructor_id AND ta.assignment_status = 'active'
             INNER JOIN subjects sub ON sub.subject_id = ta.subject_id AND sub.subject_id = req.subject_id
             INNER JOIN students st ON st.student_id = req.student_id AND st.student_id = att.student_id
             WHERE req.id = :request_id
               AND req.instructor_id = :teacher_id
               AND ses.session_type = 'subject'
             FOR UPDATE"
        );
        $requestQuery->execute(['request_id' => (int)$requestId, 'teacher_id' => (int)$teacher['teacher_id']]);
        $request = $requestQuery->fetch(PDO::FETCH_ASSOC);
        if (!$request) {
            throw new InvalidArgumentException('This request is not assigned to you or the class assignment is no longer active.');
        }
        if ((int)$request['student_user_id'] === (int)$user['user_id']) {
            throw new InvalidArgumentException('You cannot review your own absence excuse request.');
        }
        if ($request['status'] !== 'pending') {
            throw new InvalidArgumentException('This request has already been reviewed.');
        }

        $update = $pdo->prepare(
            "UPDATE absence_excuse_requests
             SET status = :status, reviewed_by = :reviewed_by, reviewed_at = NOW()
             WHERE id = :id AND status = 'pending'"
        );
        $update->execute([
            'status' => $decision,
            'reviewed_by' => (int)$user['user_id'],
            'id' => (int)$requestId,
        ]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('The request changed while it was being reviewed. Refresh and try again.');
        }
        $title = $decision === 'approved' ? 'Absence excuse approved' : 'Absence excuse rejected';
        $message = 'Your absence excuse for ' . $request['subject_name'] . ' on ' . $request['attendance_date']
            . ' was ' . $decision . '.';
        $notice = $pdo->prepare(
            'INSERT INTO absence_excuse_notifications
                (request_id, recipient_user_id, notification_type, title, message)
             VALUES (:request_id, :user_id, :type, :title, :message)'
        );
        $notice->execute([
            'request_id' => (int)$requestId,
            'user_id' => (int)$request['student_user_id'],
            'type' => $decision,
            'title' => $title,
            'message' => $message,
        ]);
        $audit = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
             VALUES (:user_id, :action, \'absence_excuse_request\', :entity_id, :description, :ip, :agent)'
        );
        $audit->execute([
            'user_id' => (int)$user['user_id'],
            'action' => $decision === 'approved' ? 'ABSENCE_EXCUSE_APPROVED' : 'ABSENCE_EXCUSE_REJECTED',
            'entity_id' => (int)$requestId,
            'description' => 'Instructor ' . $decision . ' request #' . (int)$requestId
                . ' for ' . $request['student_name'] . ' (attendance #' . (int)$request['attendance_id'] . ').',
            'ip' => client_ip_address(),
            'agent' => user_agent_string(),
        ]);
        $pdo->commit();
        set_flash('success', 'The excuse request was ' . $decision . '. The original attendance record was not changed.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof InvalidArgumentException) {
            set_flash('danger', $exception->getMessage());
        } elseif ($exception instanceof PDOException) {
            error_log('Absence excuse review database failure: ' . $exception->getMessage());
            set_flash('danger', 'The request could not be processed. Please try again.');
        } elseif ($exception instanceof RuntimeException) {
            set_flash('danger', $exception->getMessage());
        } else {
            error_log('Absence excuse review failed: ' . $exception->getMessage());
            set_flash('danger', 'The request could not be processed. Please try again.');
        }
    }
    redirect(app_url('/teacher/absence_excuses.php'));
}

$status = trim((string)($_GET['status'] ?? ''));
if (!in_array($status, ['', 'pending', 'approved', 'rejected'], true)) {
    $status = '';
}
$summaryQuery = $pdo->prepare(
    "SELECT COUNT(*) AS total,
            SUM(req.status = 'pending') AS pending,
            SUM(req.status = 'approved') AS approved,
            SUM(req.status = 'rejected') AS rejected
     FROM absence_excuse_requests req
     WHERE req.instructor_id = :teacher_id
       AND EXISTS (
           SELECT 1 FROM attendance att
           INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
           INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
               AND ta.teacher_id = req.instructor_id AND ta.subject_id = req.subject_id
               AND ta.assignment_status = 'active'
           WHERE att.attendance_id = req.attendance_id
       )"
);
$summaryQuery->execute(['teacher_id' => (int)$teacher['teacher_id']]);
$summary = $summaryQuery->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];

$requestSql =
    "SELECT req.id, req.student_id, req.attendance_id, req.reason, req.attachment_original_name,
            req.attachment_mime, req.status, req.submitted_at, req.reviewed_at,
            (SELECT COUNT(*) FROM absence_excuse_comments c WHERE c.request_id = req.id) AS comment_count,
            (SELECT COUNT(*) FROM absence_excuse_notifications n
             WHERE n.request_id = req.id
               AND n.recipient_user_id = :teacher_user_id
               AND n.notification_type = 'comment'
               AND n.is_read = 0) AS unread_comment_count,
            st.student_number, CONCAT_WS(' ', st.first_name, NULLIF(st.middle_name, ''), st.last_name) AS student_name,
            sub.subject_code, sub.subject_name, ses.attendance_date, att.time_in
     FROM absence_excuse_requests req
     INNER JOIN attendance att ON att.attendance_id = req.attendance_id AND att.student_id = req.student_id
     INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id AND ses.teacher_id = req.instructor_id
     INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         AND ta.teacher_id = req.instructor_id AND ta.assignment_status = 'active'
     INNER JOIN subjects sub ON sub.subject_id = ta.subject_id AND sub.subject_id = req.subject_id
     INNER JOIN students st ON st.student_id = req.student_id
     WHERE req.instructor_id = :teacher_id";
$params = [
    'teacher_id' => (int)$teacher['teacher_id'],
    'teacher_user_id' => (int)$user['user_id'],
];
if ($status !== '') {
    $requestSql .= ' AND req.status = :status';
    $params['status'] = $status;
}
$requestSql .= ' ORDER BY CASE req.status WHEN \'pending\' THEN 0 ELSE 1 END, req.submitted_at DESC LIMIT 300';
$requestQuery = $pdo->prepare($requestSql);
$requestQuery->execute($params);
$requests = $requestQuery->fetchAll(PDO::FETCH_ASSOC);
$pageTitle = 'Absence Excuse Requests';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/teacher_nav.php';
?>
<div class="mb-4">
    <span class="eyebrow">CLASS RECORDS</span>
    <h1 class="h2 fw-bold mb-1">Absence excuse requests</h1>
    <p class="text-secondary mb-0">Review requests only for your currently assigned subjects. Approved excuses do not change attendance history.</p>
</div>
<?= teacher_flash_html() ?>
<div class="row g-3 mb-4">
    <?php foreach (['total' => ['Total requests', 'primary'], 'pending' => ['Pending', 'warning'], 'approved' => ['Approved', 'success'], 'rejected' => ['Rejected', 'danger']] as $key => [$label, $color]): ?>
        <div class="col-6 col-xl-3"><div class="card dashboard-tile h-100"><div class="card-body"><div class="small text-secondary"><?= e($label) ?></div><div class="h2 fw-bold mb-0 text-<?= e($color) ?>"><?= (int)$summary[$key] ?></div></div></div></div>
    <?php endforeach; ?>
</div>
<div class="card dashboard-tile"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
        <h2 class="h5 fw-bold mb-0">Requests</h2>
        <form method="get" class="d-flex gap-2"><label class="visually-hidden" for="status">Filter by status</label><select class="form-select form-select-sm" id="status" name="status"><option value="">All statuses</option><?php foreach (['pending', 'approved', 'rejected'] as $option): ?><option value="<?= e($option) ?>" <?= $status === $option ? 'selected' : '' ?>><?= e(ucfirst($option)) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-primary">Filter</button></form>
    </div>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Request</th><th>Student</th><th>Subject</th><th>Absence date</th><th>Reason</th><th>Supporting document</th><th>Submitted</th><th>Status</th><th>Comments</th><th>Review</th></tr></thead><tbody>
    <?php foreach ($requests as $request): ?>
        <tr><td>#<?= (int)$request['id'] ?></td>
            <td><div class="fw-semibold"><?= e($request['student_name']) ?></div><div class="small text-secondary">Student ID: <?= e($request['student_number']) ?></div></td>
            <td><?= e($request['subject_code'] . ' · ' . $request['subject_name']) ?></td>
            <td><?= e(date('M j, Y', strtotime($request['attendance_date']))) ?><div class="small text-secondary"><?= $request['time_in'] ? e(date('g:i A', strtotime($request['time_in']))) : 'No check-in' ?></div></td>
            <td><div class="request-reason"><?= e($request['reason']) ?></div></td>
            <td><div class="d-flex gap-2 flex-wrap"><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="<?= e(app_url('/student/absence_excuse_attachment.php?id=' . (int)$request['id'] . '&preview=1')) ?>"><i class="bi bi-eye me-1"></i>Preview</a><a class="btn btn-sm btn-outline-secondary" href="<?= e(app_url('/student/absence_excuse_attachment.php?id=' . (int)$request['id'])) ?>"><i class="bi bi-download me-1"></i>Download</a></div><div class="small text-secondary mt-1 text-break"><?= e($request['attachment_original_name']) ?></div></td>
            <td class="text-nowrap"><?= e(date('M j, Y g:i A', strtotime($request['submitted_at']))) ?></td>
            <td><span class="badge <?= e(absence_excuse_status_badge($request['status'])) ?>"><?= e(ucfirst($request['status'])) ?></span>
                <?php if (!empty($request['reviewed_at'])): ?><div class="small text-secondary mt-1">Reviewed <?= e(date('M j, Y g:i A', strtotime($request['reviewed_at']))) ?></div><?php endif; ?></td>
            <td><a class="btn btn-sm btn-outline-primary text-nowrap" href="<?= e(app_url('/student/absence_excuse_comments.php?id=' . (int)$request['id'])) ?>"><i class="bi bi-chat-dots me-1"></i>Comments (<?= (int)$request['comment_count'] ?>)<?php if ((int)$request['unread_comment_count'] > 0): ?> <span class="badge text-bg-warning ms-1">New reply</span><?php endif; ?></a></td>
            <td><?php if ($request['status'] === 'pending'): ?>
                <form method="post" class="d-grid gap-2">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request_id" value="<?= (int)$request['id'] ?>">
                    <button class="btn btn-sm btn-success" name="decision" value="approved" data-confirm-message="Approve this excuse request? The attendance will remain Absent and be designated Absent - Excused." data-confirm-title="Approve absence excuse" data-confirm-confirm-text="Approve" data-confirm-tone="primary"><i class="bi bi-check-lg me-1"></i>Approve</button>
                    <button class="btn btn-sm btn-outline-danger" name="decision" value="rejected" data-confirm-message="Reject this excuse request?" data-confirm-title="Reject absence excuse" data-confirm-confirm-text="Reject" data-confirm-tone="danger"><i class="bi bi-x-lg me-1"></i>Reject</button>
                </form>
            <?php else: ?><span class="small text-secondary">Reviewed</span><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$requests): ?><tr><td colspan="10" class="text-center text-secondary py-4">No excuse requests match this filter.</td></tr><?php endif; ?>
    </tbody></table></div>
</div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
