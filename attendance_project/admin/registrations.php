<?php
/** Administrator review queue for public student and instructor self-registration. */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';

$pdo = db();
$errorMessage = '';
$allowedFilters = ['pending', 'approved', 'rejected', 'all'];
$statusFilter = (string)($_GET['status'] ?? 'pending');
if (!in_array($statusFilter, $allowedFilters, true)) {
    $statusFilter = 'pending';
}

function registration_request_audit(PDO $pdo, int $adminId, string $action, int $requestId, string $description): void
{
    $audit = $pdo->prepare(
        'INSERT INTO audit_logs
            (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
         VALUES
            (:user_id, :action, :entity_type, :entity_id, :description, :ip_address, :user_agent)'
    );
    $audit->execute([
        'user_id' => $adminId,
        'action' => $action,
        'entity_type' => 'registration_requests',
        'entity_id' => $requestId,
        'description' => $description,
        'ip_address' => client_ip_address(),
        'user_agent' => user_agent_string(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form security token expired. Refresh the page and try again.');
        }

        $requestId = admin_positive_int($_POST['request_id'] ?? null);
        $decision = admin_post_value('decision', 20);
        $rejectionReason = admin_post_value('rejection_reason', 500);

        if (!$requestId || !in_array($decision, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('The registration action is invalid. Refresh the page and try again.');
        }
        if ($decision === 'reject' && (strlen($rejectionReason) < 10 || strlen($rejectionReason) > 500)) {
            throw new InvalidArgumentException('Enter a rejection reason between 10 and 500 characters.');
        }

        $pdo->beginTransaction();
        $requestQuery = $pdo->prepare(
            'SELECT rr.request_id, rr.user_id, rr.role, rr.status,
                    u.username, u.role AS account_role, u.account_status
             FROM registration_requests rr
             INNER JOIN users u ON u.user_id = rr.user_id
             WHERE rr.request_id = :request_id
             LIMIT 1 FOR UPDATE'
        );
        $requestQuery->execute(['request_id' => $requestId]);
        $request = $requestQuery->fetch();

        if (!$request) {
            throw new InvalidArgumentException('Registration request not found. It may have already been removed.');
        }
        if ($request['status'] !== 'pending') {
            throw new InvalidArgumentException('This registration request has already been reviewed.');
        }
        if ($request['role'] !== $request['account_role'] || !in_array($request['role'], ['student', 'teacher'], true)) {
            throw new RuntimeException('The request role does not match the user account. No changes were made.');
        }
        if ($request['account_status'] !== 'inactive') {
            throw new InvalidArgumentException('This account is no longer inactive. Review its account status before processing the request.');
        }

        $userId = (int)$request['user_id'];
        $role = (string)$request['role'];
        $roleLabel = $role === 'teacher' ? 'Instructor' : 'Student';

        if ($decision === 'approve') {
            if ($role === 'student') {
                $studentQuery = $pdo->prepare(
                    'SELECT student_id, student_number, enrollment_status, program_id, college_year_level
                     FROM students WHERE user_id = :user_id LIMIT 1 FOR UPDATE'
                );
                $studentQuery->execute(['user_id' => $userId]);
                $student = $studentQuery->fetch();
                if (!$student || $student['student_number'] !== $request['username']) {
                    throw new RuntimeException('The student profile is missing or its Student ID does not match the login ID.');
                }

                $studentProgramId = (int)($student['program_id'] ?? 0);
                if ($studentProgramId < 1) {
                    $studentProgramId = admin_positive_int($_POST['program_id'] ?? null) ?? 0;
                    if ($studentProgramId < 1) {
                        throw new InvalidArgumentException('Choose the college program for this student before approval.');
                    }
                    $programCheck = $pdo->prepare('SELECT program_id FROM academic_programs WHERE program_id = :program_id AND is_active = 1 LIMIT 1');
                    $programCheck->execute(['program_id' => $studentProgramId]);
                    if (!$programCheck->fetchColumn()) {
                        throw new InvalidArgumentException('The selected college program is not active.');
                    }
                    $saveProgram = $pdo->prepare('UPDATE students SET program_id = :program_id WHERE student_id = :student_id');
                    $saveProgram->execute(['program_id' => $studentProgramId, 'student_id' => (int)$student['student_id']]);
                }
                $yearLevel = (int)($student['college_year_level'] ?? 1);
                if ($yearLevel < 1 || $yearLevel > 4) {
                    throw new RuntimeException("The student's college year level is invalid. Update the student record before approval.");
                }
                $sectionQuery = $pdo->prepare(
                    "SELECT sec.section_id
                     FROM sections sec
                     INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
                     WHERE sec.program_id = :program_id AND gl.sort_order = :year_level
                     ORDER BY CASE WHEN sec.section_name LIKE '%Roster%' THEN 0 ELSE 1 END, sec.section_id
                     LIMIT 1"
                );
                $sectionQuery->execute(['program_id' => $studentProgramId, 'year_level' => $yearLevel]);
                $sectionId = (int)$sectionQuery->fetchColumn();
                if ($sectionId < 1) {
                    throw new RuntimeException('The default course and year-level assignment for this program is missing. Run the college database setup or ask the administrator to restore the academic setup.');
                }

                $activeEnrollmentQuery = $pdo->prepare(
                    'SELECT enrollment_id FROM student_section_enrollments
                     WHERE active_student_id = :student_id LIMIT 1 FOR UPDATE'
                );
                $activeEnrollmentQuery->execute(['student_id' => $student['student_id']]);
                if ($activeEnrollmentQuery->fetchColumn()) {
                    throw new InvalidArgumentException('This student already has an active section enrollment. Review the student record before approving.');
                }

                $activateStudent = $pdo->prepare(
                    "UPDATE students SET enrollment_status = 'enrolled' WHERE student_id = :student_id"
                );
                $activateStudent->execute(['student_id' => $student['student_id']]);

                $createEnrollment = $pdo->prepare(
                    'INSERT INTO student_section_enrollments
                        (student_id, section_id, start_date, end_date, active_student_id, created_by_user_id)
                     VALUES (:student_id, :section_id, CURDATE(), NULL, :active_student_id, :created_by_user_id)'
                );
                $createEnrollment->execute([
                    'student_id' => $student['student_id'],
                    'section_id' => $sectionId,
                    'active_student_id' => $student['student_id'],
                    'created_by_user_id' => (int)$admin['user_id'],
                ]);
            } else {
                $teacherQuery = $pdo->prepare(
                    'SELECT teacher_id, employee_number
                     FROM teachers WHERE user_id = :user_id LIMIT 1 FOR UPDATE'
                );
                $teacherQuery->execute(['user_id' => $userId]);
                $teacher = $teacherQuery->fetch();
                if (!$teacher || $teacher['employee_number'] !== $request['username']) {
                    throw new RuntimeException('The instructor profile is missing or its Employee ID does not match the login ID.');
                }
            }

            $activateUser = $pdo->prepare("UPDATE users SET account_status = 'active', failed_login_attempts = 0, locked_until = NULL WHERE user_id = :user_id");
            $activateUser->execute(['user_id' => $userId]);

            $approveRequest = $pdo->prepare(
                "UPDATE registration_requests
                 SET status = 'approved', reviewed_by_user_id = :reviewer, reviewed_at = NOW(), rejection_reason = NULL
                 WHERE request_id = :request_id AND status = 'pending'"
            );
            $approveRequest->execute(['reviewer' => (int)$admin['user_id'], 'request_id' => $requestId]);
            if ($approveRequest->rowCount() !== 1) {
                throw new RuntimeException('The request changed while it was being reviewed. Refresh and try again.');
            }

            $displayId = (string)$request['username'];
            registration_request_audit(
                $pdo,
                (int)$admin['user_id'],
                strtoupper($role) . '_REGISTRATION_APPROVED',
                $requestId,
                $roleLabel . ' registration approved for ' . $displayId
                    . ($role === 'student' ? ' and assigned to the selected college course and year level.' : '. The administrator can now review classes created by the instructor.')
            );
            $pdo->commit();
            admin_redirect('/admin/registrations.php?status=pending', 'success', $roleLabel . ' registration approved. The account is now active.');
        }

        // Rejection leaves the account inactive and preserves its profile and request history.
        $rejectRequest = $pdo->prepare(
            "UPDATE registration_requests
             SET status = 'rejected', reviewed_by_user_id = :reviewer, reviewed_at = NOW(), rejection_reason = :reason
             WHERE request_id = :request_id AND status = 'pending'"
        );
        $rejectRequest->execute([
            'reviewer' => (int)$admin['user_id'],
            'reason' => $rejectionReason,
            'request_id' => $requestId,
        ]);
        if ($rejectRequest->rowCount() !== 1) {
            throw new RuntimeException('The request changed while it was being reviewed. Refresh and try again.');
        }

        registration_request_audit(
            $pdo,
            (int)$admin['user_id'],
            strtoupper($role) . '_REGISTRATION_REJECTED',
            $requestId,
            $roleLabel . ' registration rejected for ' . (string)$request['username'] . '. Reason: ' . $rejectionReason
        );
        $pdo->commit();
        admin_redirect('/admin/registrations.php?status=pending', 'success', $roleLabel . ' registration rejected. The account remains inactive.');
    } catch (InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $errorMessage = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Registration approval error: ' . $exception->getMessage());
        $errorMessage = 'The registration could not be processed. Check the database error log and try again.';
    }
}

$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
$countRows = $pdo->query('SELECT status, COUNT(*) AS total FROM registration_requests GROUP BY status')->fetchAll();
foreach ($countRows as $countRow) {
    $counts[$countRow['status']] = (int)$countRow['total'];
}

$programs = $pdo->query("SELECT program_id, program_code, program_name FROM academic_programs WHERE is_active = 1 ORDER BY FIELD(program_code,'IT','CS','BSBA','HM')")->fetchAll();

$sql = 'SELECT rr.request_id, rr.user_id, rr.role, rr.status, rr.submitted_at,
               rr.reviewed_at, rr.rejection_reason, u.username, u.account_status,
               st.student_id, st.student_number, st.first_name AS student_first_name,
               st.middle_name AS student_middle_name, st.last_name AS student_last_name,
               st.gender, st.enrollment_status, st.program_id, st.college_year_level, p.program_code, p.program_name,
               t.teacher_id, t.employee_number, t.first_name AS teacher_first_name,
               t.last_name AS teacher_last_name, t.contact_information,
               reviewer.username AS reviewer_username
        FROM registration_requests rr
        INNER JOIN users u ON u.user_id = rr.user_id
        LEFT JOIN students st ON st.user_id = u.user_id
        LEFT JOIN academic_programs p ON p.program_id = st.program_id
        LEFT JOIN teachers t ON t.user_id = u.user_id
        LEFT JOIN users reviewer ON reviewer.user_id = rr.reviewed_by_user_id';
$params = [];
if ($statusFilter !== 'all') {
    $sql .= ' WHERE rr.status = :status';
    $params['status'] = $statusFilter;
}
$sql .= " ORDER BY CASE rr.status WHEN 'pending' THEN 0 WHEN 'rejected' THEN 1 ELSE 2 END,
          rr.submitted_at DESC, rr.request_id DESC LIMIT 200";
$requestQuery = $pdo->prepare($sql);
$requestQuery->execute($params);
$requests = $requestQuery->fetchAll();

$pageTitle = 'Registration approvals';
require __DIR__ . '/../includes/header.php';
?>
<div class="dashboard-heading mb-4">
    <span class="eyebrow">SCHOOL MANAGEMENT</span>
    <h1 class="h2 fw-bold mb-1">Registration approvals</h1>
    <p class="text-secondary mb-0">Review student and instructor signup requests before allowing access to the college attendance system.</p>
</div>
<?= admin_flash_html() ?>
<?php if ($errorMessage !== ''): ?><div class="alert alert-danger" role="alert"><?= e($errorMessage) ?></div><?php endif; ?>
<div class="row g-3 mb-4">
    <?php foreach ([['Pending', 'pending', 'bi-hourglass-split'], ['Approved', 'approved', 'bi-check-circle'], ['Rejected', 'rejected', 'bi-x-circle']] as [$label, $key, $icon]): ?>
        <div class="col-6 col-lg-4"><a class="card dashboard-tile text-decoration-none h-100" href="<?= e(app_url('/admin/registrations.php?status=' . $key)) ?>"><div class="card-body"><div class="d-flex justify-content-between align-items-center"><span class="text-secondary small fw-semibold"><?= e($label) ?></span><i class="bi <?= e($icon) ?> text-success fs-5"></i></div><div class="registration-count display-6 fw-bold mt-2"><?= number_format($counts[$key]) ?></div><div class="small text-secondary">Registration requests</div></div></a></div>
    <?php endforeach; ?>
</div>
<div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All requests'] as $key => $label): ?>
        <a class="btn btn-sm <?= $statusFilter === $key ? 'btn-primary' : 'btn-outline-secondary' ?>" href="<?= e(app_url('/admin/registrations.php?status=' . $key)) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
</div>
<?php if (!$requests): ?>
    <div class="card dashboard-tile"><div class="card-body text-center py-5"><i class="bi bi-inbox fs-1 text-success"></i><h2 class="h5 mt-3">No registration requests</h2><p class="text-secondary mb-0">There are no requests in this view.</p></div></div>
<?php else: ?>
    <div class="d-grid gap-3">
        <?php foreach ($requests as $request): ?>
            <?php
            $isStudent = $request['role'] === 'student';
            $fullName = $isStudent
                ? trim((string)$request['student_first_name'] . ' ' . (string)($request['student_middle_name'] ?? '') . ' ' . (string)$request['student_last_name'])
                : trim((string)$request['teacher_first_name'] . ' ' . (string)$request['teacher_last_name']);
            $identifier = $isStudent ? (string)$request['student_number'] : (string)$request['employee_number'];
            $statusClass = $request['status'] === 'approved' ? 'text-bg-success' : ($request['status'] === 'rejected' ? 'text-bg-danger' : 'text-bg-warning');
            ?>
            <article class="registration-request-card p-3 p-lg-4">
                <div class="d-flex flex-column flex-lg-row justify-content-between gap-3">
                    <div class="flex-grow-1">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <span class="badge <?= $isStudent ? 'text-bg-info' : 'text-bg-primary' ?>"><?= $isStudent ? 'Student' : 'Instructor' ?></span>
                            <span class="badge <?= e($statusClass) ?>"><?= e(ucfirst($request['status'])) ?></span>
                            <span class="registration-request-meta">Request #<?= (int)$request['request_id'] ?></span>
                        </div>
                        <h2 class="h5 fw-bold mb-1"><?= e($fullName !== '' ? $fullName : 'Profile details unavailable') ?></h2>
                        <div class="text-secondary small mb-2"><?= $isStudent ? 'Student ID' : 'Instructor ID' ?>: <strong><?= e($identifier !== '' ? $identifier : $request['username']) ?></strong></div>
                        <?php if ($isStudent): ?><div class="small text-success fw-semibold mb-2"><i class="bi bi-mortarboard me-1"></i><?= e(($request['program_code'] ?? 'UNASSIGNED') . ' — ' . ($request['program_name'] ?? 'Course not selected')) ?></div><div class="small text-secondary mb-2">College year level: <strong><?= e([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'][(int)($request['college_year_level'] ?? 1)] ?? 'Not set') ?></strong></div><?php endif; ?>
                        <div class="registration-request-meta d-flex flex-wrap gap-3">
                            <span><i class="bi bi-calendar3 me-1"></i>Submitted <?= e($request['submitted_at']) ?></span>
                            <?php if ($isStudent && $request['gender']): ?><span><i class="bi bi-person me-1"></i><?= e(ucfirst($request['gender'])) ?></span><?php endif; ?>
                            <?php if (!$isStudent && $request['contact_information']): ?><span><i class="bi bi-telephone me-1"></i><?= e($request['contact_information']) ?></span><?php endif; ?>
                            <span><i class="bi bi-shield-check me-1"></i>Account: <?= e($request['account_status']) ?></span>
                        </div>
                        <?php if ($request['status'] !== 'pending'): ?>
                            <div class="small text-secondary mt-2">Reviewed <?= e($request['reviewed_at'] ?? '—') ?> by <?= e($request['reviewer_username'] ?? 'Unknown administrator') ?></div>
                        <?php endif; ?>
                        <?php if ($request['status'] === 'rejected' && $request['rejection_reason']): ?>
                            <div class="alert alert-light border mt-3 mb-0"><strong>Rejection reason:</strong> <?= e($request['rejection_reason']) ?></div>
                        <?php endif; ?>
                    </div>
                    <?php if ($request['status'] === 'pending'): ?>
                        <div class="registration-actions">
                            <form method="post" class="registration-approve-form mb-3"
                                  data-confirm-title="Approve registration?"
                                  data-confirm-message="<?= e('Approve this ' . ($isStudent ? 'student' : 'instructor') . ' registration?') ?>"
                                  data-confirm-confirm-text="Approve registration"
                                  data-confirm-tone="primary">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">
                                <input type="hidden" name="decision" value="approve">
                                <?php if ($isStudent): ?>
                                    <?php if (empty($request['program_id'])): ?>
                                        <label class="form-label small fw-semibold" for="program_<?= (int)$request['request_id'] ?>">Assign college program</label>
                                        <select class="form-select form-select-sm mb-2" id="program_<?= (int)$request['request_id'] ?>" name="program_id" required>
                                            <option value="">Choose program</option>
                                            <?php foreach ($programs as $program): ?><option value="<?= (int)$program['program_id'] ?>"><?= e($program['program_code'] . ' — ' . $program['program_name']) ?></option><?php endforeach; ?>
                                        </select>
                                    <?php else: ?>
                                        <div class="small text-secondary mb-2">Course selected by applicant: <strong><?= e(($request['program_code'] ?? 'UNASSIGNED') . ' — ' . ($request['program_name'] ?? 'Program not selected')) ?></strong>. Approval will place the student under the selected course and year level.</div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <div class="small text-secondary mb-2">After approval, the administrator assigns the instructor to a subject and college program. The instructor then adds the day and time schedule.</div>
                                <?php endif; ?>
                                <button class="btn btn-primary w-100" type="submit"><i class="bi bi-check-lg me-1"></i>Approve registration</button>
                            </form>
                            <form method="post"
                                  data-confirm-title="Reject registration?"
                                  data-confirm-message="Reject this registration? The account will remain inactive."
                                  data-confirm-confirm-text="Reject registration"
                                  data-confirm-tone="danger">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="request_id" value="<?= (int)$request['request_id'] ?>">
                                <input type="hidden" name="decision" value="reject">
                                <label class="form-label small fw-semibold" for="reason_<?= (int)$request['request_id'] ?>">Reason for rejection</label>
                                <textarea class="form-control mb-2" id="reason_<?= (int)$request['request_id'] ?>" name="rejection_reason" rows="2" minlength="10" maxlength="500" placeholder="Explain why this request is rejected" required></textarea>
                                <button class="btn btn-outline-danger w-100" type="submit"><i class="bi bi-x-lg me-1"></i>Reject registration</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php if (count($requests) === 200): ?><p class="small text-secondary mt-3">Showing the latest 200 requests. Use a status filter to narrow the list.</p><?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
