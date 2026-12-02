<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('student');
require_once __DIR__ . '/../includes/student_helpers.php';
require_once __DIR__ . '/../includes/absence_excuse_helpers.php';
require_once __DIR__ . '/../includes/csrf.php';

$pdo = db();
$student = student_profile((int)$user['user_id']);
if (!$student) {
    http_response_code(404);
    exit('Student profile not found. Please contact the school administrator.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $storedFile = null;
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form token expired. Refresh the page and try again.');
        }
        $attendanceId = filter_var($_POST['attendance_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($attendanceId === false) {
            throw new InvalidArgumentException('Select a valid absent attendance record.');
        }
        $reasonInput = $_POST['reason'] ?? '';
        if (!is_string($reasonInput)) {
            throw new InvalidArgumentException('Enter a valid absence reason.');
        }
        $reason = trim($reasonInput);
        $reasonLength = function_exists('mb_strlen') ? mb_strlen($reason, 'UTF-8') : strlen($reason);
        if ($reasonLength < 10 || $reasonLength > 2000) {
            throw new InvalidArgumentException('Enter an absence reason between 10 and 2,000 characters.');
        }
        $upload = absence_excuse_validate_upload($_FILES['attachment'] ?? []);

        $pdo->beginTransaction();
        $attendanceQuery = $pdo->prepare(
            "SELECT att.attendance_id, ses.session_type, ta.subject_id, ses.teacher_id,
                    sub.subject_name, ses.attendance_date, tch.user_id AS instructor_user_id
             FROM attendance att
             INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
             INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
                 AND ta.teacher_id = ses.teacher_id AND ta.assignment_status = 'active'
             INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
             INNER JOIN teachers tch ON tch.teacher_id = ses.teacher_id
             WHERE att.attendance_id = :attendance_id
               AND att.student_id = :student_id
               AND att.status = 'absent'
               AND ses.session_type = 'subject'
             FOR UPDATE"
        );
        $attendanceQuery->execute([
            'attendance_id' => (int)$attendanceId,
            'student_id' => (int)$student['student_id'],
        ]);
        $attendanceRecord = $attendanceQuery->fetch(PDO::FETCH_ASSOC);
        if (!$attendanceRecord) {
            throw new InvalidArgumentException('That record is not an eligible absent subject attendance record.');
        }

        $duplicateQuery = $pdo->prepare(
            "SELECT id FROM absence_excuse_requests
             WHERE attendance_id = :attendance_id AND status IN ('pending', 'approved')
             LIMIT 1"
        );
        $duplicateQuery->execute(['attendance_id' => (int)$attendanceId]);
        if ($duplicateQuery->fetchColumn()) {
            throw new InvalidArgumentException('An excuse request for this attendance record is already pending or approved.');
        }

        $storedFile = absence_excuse_store_upload($_FILES['attachment'], $upload['extension']);
        $insert = $pdo->prepare(
            "INSERT INTO absence_excuse_requests
                (student_id, attendance_id, subject_id, instructor_id, reason, attachment_path,
                 attachment_original_name, attachment_mime, status)
             VALUES
                (:student_id, :attendance_id, :subject_id, :instructor_id, :reason, :attachment_path,
                 :attachment_original_name, :attachment_mime, 'pending')"
        );
        $insert->execute([
            'student_id' => (int)$student['student_id'],
            'attendance_id' => (int)$attendanceRecord['attendance_id'],
            'subject_id' => (int)$attendanceRecord['subject_id'],
            'instructor_id' => (int)$attendanceRecord['teacher_id'],
            'reason' => $reason,
            'attachment_path' => $storedFile,
            'attachment_original_name' => $upload['original_name'],
            'attachment_mime' => $upload['mime'],
        ]);
        $requestId = (int)$pdo->lastInsertId();
        $studentName = student_full_name($student);
        $notice = $pdo->prepare(
            "INSERT INTO absence_excuse_notifications
                (request_id, recipient_user_id, notification_type, title, message)
             VALUES (:request_id, :user_id, 'submitted', 'New absence excuse request', :message)"
        );
        $notice->execute([
            'request_id' => $requestId,
            'user_id' => (int)$attendanceRecord['instructor_user_id'],
            'message' => $studentName . ' submitted an excuse request for ' . $attendanceRecord['subject_name']
                . ' on ' . $attendanceRecord['attendance_date'] . '.',
        ]);
        $audit = $pdo->prepare(
            "INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
             VALUES (:user_id, 'ABSENCE_EXCUSE_SUBMITTED', 'absence_excuse_request', :entity_id, :description, :ip, :agent)"
        );
        $audit->execute([
            'user_id' => (int)$user['user_id'],
            'entity_id' => $requestId,
            'description' => 'Student submitted an absence excuse request for attendance #' . (int)$attendanceId . '.',
            'ip' => client_ip_address(),
            'agent' => user_agent_string(),
        ]);
        $pdo->commit();
        set_flash('success', 'Your excuse request was submitted to the assigned instructor.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($storedFile !== null) {
            $path = absence_excuse_attachment_file($storedFile);
            if ($path !== null) {
                unlink($path);
            }
        }
        if ($exception instanceof InvalidArgumentException) {
            set_flash('danger', $exception->getMessage());
        } elseif ($exception instanceof PDOException && (string)$exception->getCode() === '23000') {
            set_flash('danger', 'An active excuse request already exists for that attendance record.');
        } else {
            error_log('Absence excuse submission failed: ' . $exception->getMessage());
            set_flash('danger', 'The excuse request could not be saved. Please try again.');
        }
    }
    redirect(app_url('/student/absence_excuses.php'));
}

$summaryQuery = $pdo->prepare(
    "SELECT COUNT(*) AS total,
            SUM(status = 'pending') AS pending,
            SUM(status = 'approved') AS approved,
            SUM(status = 'rejected') AS rejected
     FROM absence_excuse_requests WHERE student_id = :student_id"
);
$summaryQuery->execute(['student_id' => (int)$student['student_id']]);
$summary = $summaryQuery->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0];

$absenceQuery = $pdo->prepare(
    "SELECT att.attendance_id, att.status, att.time_in, ses.attendance_date, sub.subject_code,
            sub.subject_name, tch.first_name AS instructor_first, tch.last_name AS instructor_last,
            latest.id AS request_id, latest.status AS request_status
     FROM attendance att
     INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
     LEFT JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
     LEFT JOIN subjects sub ON sub.subject_id = ta.subject_id
     LEFT JOIN teachers tch ON tch.teacher_id = ses.teacher_id
     LEFT JOIN absence_excuse_requests latest ON latest.id = (
         SELECT req.id FROM absence_excuse_requests req
         WHERE req.attendance_id = att.attendance_id
         ORDER BY req.id DESC LIMIT 1
     )
     WHERE att.student_id = :student_id AND att.status = 'absent'
     ORDER BY ses.attendance_date DESC, att.attendance_id DESC"
);
$absenceQuery->execute(['student_id' => (int)$student['student_id']]);
$absences = $absenceQuery->fetchAll(PDO::FETCH_ASSOC);
$eligibleAbsences = array_values(array_filter($absences, static fn(array $record): bool =>
    $record['subject_name'] !== null && !in_array($record['request_status'] ?? '', ['pending', 'approved'], true)
));

$requestQuery = $pdo->prepare(
    "SELECT req.id, req.reason, req.attachment_original_name, req.status,
            (SELECT COUNT(*) FROM absence_excuse_comments c WHERE c.request_id = req.id) AS comment_count,
            req.submitted_at, req.reviewed_at, ses.attendance_date, sub.subject_code, sub.subject_name,
            tch.first_name AS instructor_first, tch.last_name AS instructor_last
     FROM absence_excuse_requests req
     INNER JOIN attendance att ON att.attendance_id = req.attendance_id
     INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
     INNER JOIN subjects sub ON sub.subject_id = req.subject_id
     INNER JOIN teachers tch ON tch.teacher_id = req.instructor_id
     WHERE req.student_id = :student_id
     ORDER BY req.submitted_at DESC, req.id DESC"
);
$requestQuery->execute(['student_id' => (int)$student['student_id']]);
$requests = $requestQuery->fetchAll(PDO::FETCH_ASSOC);
$selectedAttendance = filter_var($_GET['attendance_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$pageTitle = 'Absence Excuse Requests';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/student_nav.php';
?>
<div class="mb-4">
    <span class="eyebrow">STUDENT PORTAL</span>
    <h1 class="h2 fw-bold mb-1">Absence excuse requests</h1>
    <p class="text-secondary mb-0">Submit supporting documents for an absent class record and track your instructor's decision.</p>
</div>
<?= student_flash_html() ?>
<div class="row g-3 mb-4">
    <?php foreach (['total' => ['Total requests', 'primary'], 'pending' => ['Pending', 'warning'], 'approved' => ['Approved', 'success'], 'rejected' => ['Rejected', 'danger']] as $key => [$label, $color]): ?>
        <div class="col-6 col-xl-3"><div class="card dashboard-tile h-100"><div class="card-body"><div class="small text-secondary"><?= e($label) ?></div><div class="h2 fw-bold mb-0 text-<?= e($color) ?>"><?= (int)$summary[$key] ?></div></div></div></div>
    <?php endforeach; ?>
</div>
<div class="card dashboard-tile mb-4" id="request-form"><div class="card-body">
    <h2 class="h5 fw-bold mb-1">Submit a request</h2>
    <p class="small text-secondary">Only absent records for assigned subjects can be selected. Attendance records are preserved unchanged.</p>
    <form method="post" enctype="multipart/form-data" class="row g-3">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="col-12"><label class="form-label" for="attendance_id">Absent attendance record</label>
            <select class="form-select" name="attendance_id" id="attendance_id" required>
                <option value="">Select an absent class record</option>
                <?php foreach ($eligibleAbsences as $record): ?>
                    <option value="<?= (int)$record['attendance_id'] ?>" <?= $selectedAttendance === (int)$record['attendance_id'] ? 'selected' : '' ?>>
                        <?= e(date('M j, Y', strtotime($record['attendance_date'])) . ' · ' . $record['subject_code'] . ' ' . $record['subject_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (!$eligibleAbsences): ?><div class="form-text">There are no absent subject records available for a new request.</div><?php endif; ?>
        </div>
        <div class="col-12"><label class="form-label" for="reason">Reason for absence</label><textarea class="form-control" id="reason" name="reason" rows="4" minlength="10" maxlength="2000" required></textarea><div class="form-text">10–2,000 characters.</div></div>
        <div class="col-12"><label class="form-label" for="attachment">Supporting document</label><input class="form-control" type="file" id="attachment" name="attachment" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><div class="form-text">PDF, JPEG, or PNG · maximum 5 MB.</div></div>
        <div class="col-12"><button class="btn btn-primary" type="submit" <?= !$eligibleAbsences ? 'disabled' : '' ?>><i class="bi bi-send me-1"></i>Submit excuse request</button></div>
    </form>
</div></div>
<div class="card dashboard-tile mb-4"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3"><h2 class="h5 fw-bold mb-0">Absent attendance history</h2><a class="btn btn-sm btn-outline-secondary" href="<?= e(app_url('/student/attendance.php')) ?>">View full attendance history</a></div>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Date</th><th>Subject</th><th>Instructor</th><th>Attendance</th><th>Excuse request</th><th></th></tr></thead><tbody>
    <?php foreach ($absences as $record): ?>
        <tr><td class="text-nowrap"><?= e(date('M j, Y', strtotime($record['attendance_date']))) ?></td>
            <td><?= e(trim((string)($record['subject_code'] ?? '') . ' · ' . (string)($record['subject_name'] ?? 'Daily attendance'), ' ·')) ?></td>
            <td><?= e(trim((string)($record['instructor_first'] ?? '') . ' ' . (string)($record['instructor_last'] ?? '')) ?: 'School administration') ?></td>
            <td><span class="badge text-bg-<?= !empty($record['request_status']) && $record['request_status'] === 'approved' ? 'secondary' : 'danger' ?>"><?= !empty($record['request_status']) && $record['request_status'] === 'approved' ? 'Absent - Excused' : 'Absent' ?></span></td>
            <td><?php if (!empty($record['request_status'])): ?><span class="badge <?= e(absence_excuse_status_badge($record['request_status'])) ?>"><?= e(ucfirst($record['request_status'])) ?></span>
                <?php else: ?><span class="text-secondary">None</span><?php endif; ?></td>
            <td><?php if ($record['subject_name'] !== null && !in_array($record['request_status'] ?? '', ['pending', 'approved'], true)): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/student/absence_excuses.php?attendance_id=' . (int)$record['attendance_id'] . '#request-form')) ?>">Request excuse</a><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$absences): ?><tr><td colspan="6" class="text-center text-secondary py-4">No absent attendance records found.</td></tr><?php endif; ?>
    </tbody></table></div>
</div></div>
<div class="card dashboard-tile"><div class="card-body">
    <h2 class="h5 fw-bold mb-3">Request history</h2>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Request</th><th>Student</th><th>Subject</th><th>Absence date</th><th>Instructor</th><th>Reason</th><th>Supporting document</th><th>Submitted</th><th>Status</th><th>Comments</th></tr></thead><tbody>
    <?php foreach ($requests as $request): ?>
        <tr><td>#<?= (int)$request['id'] ?></td>
            <td><?= e(student_full_name($student)) ?><div class="small text-secondary"><?= e($student['student_number']) ?></div></td>
            <td><?= e($request['subject_code'] . ' · ' . $request['subject_name']) ?></td>
            <td class="text-nowrap"><?= e(date('M j, Y', strtotime($request['attendance_date']))) ?></td>
            <td><?= e(trim($request['instructor_first'] . ' ' . $request['instructor_last'])) ?></td>
            <td><div class="request-reason"><?= e($request['reason']) ?></div></td>
            <td><a class="text-break" href="<?= e(app_url('/student/absence_excuse_attachment.php?id=' . (int)$request['id'])) ?>"><i class="bi bi-paperclip me-1"></i><?= e($request['attachment_original_name']) ?></a></td>
            <td class="text-nowrap"><?= e(date('M j, Y g:i A', strtotime($request['submitted_at']))) ?></td>
            <td><span class="badge <?= e(absence_excuse_status_badge($request['status'])) ?>"><?= e(ucfirst($request['status'])) ?></span>
                <?php if (!empty($request['reviewed_at'])): ?><div class="small text-secondary mt-1">Reviewed <?= e(date('M j, Y g:i A', strtotime($request['reviewed_at']))) ?></div><?php endif; ?></td>
            <td><a class="btn btn-sm btn-primary text-nowrap" href="<?= e(app_url('/student/absence_excuse_comments.php?id=' . (int)$request['id'])) ?>"><i class="bi bi-chat-dots me-1"></i>View &amp; reply (<?= (int)$request['comment_count'] ?>)</a></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$requests): ?><tr><td colspan="10" class="text-center text-secondary py-4">You have not submitted any excuse requests.</td></tr><?php endif; ?>
    </tbody></table></div>
</div></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
