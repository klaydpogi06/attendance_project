<?php
/** Instructor teaching-load overview. Schedule creation and attendance live on schedules.php. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/csrf.php';

$pdo = db();
$teacher = teacher_profile((int)$user['user_id']);
$yearLabels = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year', 4 => 'Fourth Year'];
$classes = [];
$error = '';
$success = !empty($_GET['removed']) ? 'Class assignment removed. Its schedules were cancelled, students were notified, and attendance history was preserved.' : '';

// Remove an assignment without deleting linked schedules, notifications, or attendance history.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_assignment') {
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException('Security token expired. Refresh the page and try again.');
        }
        $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$assignmentId) {
            throw new InvalidArgumentException('Choose a valid class assignment.');
        }
        if (!$teacher) {
            throw new RuntimeException('Instructor profile not found.');
        }

        $pdo->beginTransaction();
        $lock = $pdo->prepare(
            "SELECT ta.assignment_id, sub.subject_name, p.program_name, gl.grade_name
             FROM teacher_assignments ta
             INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
             INNER JOIN sections sec ON sec.section_id = ta.section_id
             INNER JOIN academic_programs p ON p.program_id = sec.program_id
             INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
             WHERE ta.assignment_id = :assignment_id
               AND ta.teacher_id = :teacher_id
               AND ta.assignment_status = 'active'
             LIMIT 1 FOR UPDATE"
        );
        $lock->execute(['assignment_id' => (int)$assignmentId, 'teacher_id' => (int)$teacher['teacher_id']]);
        $assignment = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$assignment) {
            throw new RuntimeException('That class assignment was not found in your active teaching load.');
        }

        $open = $pdo->prepare(
            "SELECT COUNT(*) FROM attendance_sessions
             WHERE assignment_id = :assignment_id AND session_status = 'open'"
        );
        $open->execute(['assignment_id' => (int)$assignmentId]);
        if ((int)$open->fetchColumn() > 0) {
            throw new RuntimeException('You cannot remove this class while attendance is open. Finalize its attendance session first.');
        }

        $message = 'The instructor removed the class assignment for ' . $assignment['subject_name'] . ' (' . $assignment['program_name'] . ', ' . $assignment['grade_name'] . '). This class is no longer available for attendance.';
        $cancelSchedules = $pdo->prepare(
            "UPDATE schedules
             SET is_cancelled = 1,
                 active_slot_key = NULL,
                 cancelled_at = COALESCE(cancelled_at, NOW()),
                 cancelled_by_user_id = :user_id,
                 cancellation_reason = 'Teaching assignment removed by instructor'
             WHERE assignment_id = :assignment_id AND COALESCE(is_cancelled, 0) = 0"
        );
        $cancelSchedules->execute(['user_id' => (int)$user['user_id'], 'assignment_id' => (int)$assignmentId]);

        $notify = $pdo->prepare(
            "UPDATE student_notifications n
             INNER JOIN schedules sch ON sch.schedule_id = n.related_schedule_id
             SET n.title = 'Class assignment removed',
                 n.message = :message,
                 n.is_read = 0,
                 n.read_at = NULL,
                 n.deleted_at = NULL
             WHERE sch.assignment_id = :assignment_id"
        );
        $notify->execute(['message' => $message, 'assignment_id' => (int)$assignmentId]);

        $deactivate = $pdo->prepare(
            "UPDATE teacher_assignments
             SET assignment_status = 'inactive'
             WHERE assignment_id = :assignment_id AND teacher_id = :teacher_id"
        );
        $deactivate->execute(['assignment_id' => (int)$assignmentId, 'teacher_id' => (int)$teacher['teacher_id']]);

        $audit = $pdo->prepare(
            "INSERT INTO audit_logs (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
             VALUES (:user_id, 'TEACHER_CLASS_ASSIGNMENT_REMOVED', 'teacher_assignments', :entity_id, :description, :ip, :ua)"
        );
        $audit->execute([
            'user_id' => (int)$user['user_id'],
            'entity_id' => (int)$assignmentId,
            'description' => 'Instructor removed ' . $assignment['subject_name'] . ' — ' . $assignment['program_name'] . ' / ' . $assignment['grade_name'] . '. Linked schedule and attendance history were preserved.',
            'ip' => client_ip_address(),
            'ua' => user_agent_string(),
        ]);

        $pdo->commit();
        header('Location: ' . app_url('/teacher/classes.php?removed=1'), true, 303);
        exit;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Instructor class assignment removal error: ' . $exception->getMessage());
        $error = ($exception instanceof InvalidArgumentException || $exception instanceof RuntimeException)
            ? $exception->getMessage()
            : 'The class assignment could not be removed. Please try again.';
    }
}
if ($teacher) {
    $classQuery = $pdo->prepare(
        "SELECT ta.assignment_id, sub.subject_code, sub.subject_name,
                gl.sort_order AS year_level_order, p.program_name,
                sec.section_name,
                (SELECT COUNT(*)
                 FROM student_section_enrollments en
                 INNER JOIN students st ON st.student_id = en.student_id
                 WHERE en.section_id = ta.section_id
                   AND en.active_student_id = en.student_id
                   AND st.enrollment_status = 'enrolled'
                   AND en.start_date <= CURRENT_DATE
                   AND (en.end_date IS NULL OR en.end_date >= CURRENT_DATE)) AS student_count,
                (SELECT COUNT(*) FROM schedules sch
                 WHERE sch.assignment_id = ta.assignment_id AND COALESCE(sch.is_cancelled, 0) = 0) AS schedule_count
         FROM teacher_assignments ta
         INNER JOIN subjects sub ON sub.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         INNER JOIN academic_programs p ON p.program_id = sec.program_id
         WHERE ta.teacher_id = :teacher_id
           AND ta.assignment_status = 'active'
           AND p.is_active = 1
           AND p.program_code IN ('IT', 'CS', 'BSBA', 'HM')
         ORDER BY FIELD(p.program_code, 'IT', 'CS', 'BSBA', 'HM'), gl.sort_order, sub.subject_name"
    );
    $classQuery->execute(['teacher_id' => (int)$teacher['teacher_id']]);
    $classes = $classQuery->fetchAll(PDO::FETCH_ASSOC);
}

$pageTitle = 'My Classes';
require __DIR__ . '/../includes/header.php';
$teacherActive = 'classes';
require __DIR__ . '/../includes/teacher_nav.php';
?>
<div class="dashboard-heading mb-4">
    <span class="eyebrow">INSTRUCTOR WORKSPACE</span>
    <h1 class="h2 fw-bold mb-1">My Classes</h1>
    <p class="text-secondary mb-0">View your assigned subjects, college courses, year levels, and enrolled students. Create schedules and manage attendance from Class Schedules &amp; Attendance.</p>
</div>
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if (!$teacher): ?>
    <div class="alert alert-danger">Your instructor profile is missing. Contact the administrator.</div>
<?php else: ?>
    <div class="card dashboard-tile"><div class="card-body">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div><h2 class="h5 fw-bold mb-1">Assigned Classes</h2><p class="small text-secondary mb-0">Your current teaching assignments and roster counts.</p></div>
            <span class="badge text-bg-light"><?= count($classes) ?> class assignment(s)</span>
        </div>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>College Course</th><th>Year Level</th><th>Subject</th><th>Section / Roster</th><th>Students</th><th>Schedules</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($classes as $class): ?>
                <tr>
                    <td><?= e($class['program_name']) ?></td>
                    <td><?= e($yearLabels[(int)$class['year_level_order']] ?? 'Year not set') ?></td>
                    <td><strong><?= e($class['subject_name']) ?></strong><div class="small text-secondary"><?= e($class['subject_code']) ?></div></td>
                    <td><?= e($class['section_name']) ?></td>
                    <td><?= (int)$class['student_count'] ?></td>
                    <td><?= (int)$class['schedule_count'] ?></td>
                    <td>
                        <div class="d-flex flex-wrap gap-2">
                            <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/teacher/class.php?assignment_id=' . (int)$class['assignment_id'])) ?>">Open Class</a>
                            <form method="post" class="class-assignment-remove-form"
                                  data-confirm-title="Remove this class assignment?"
                                  data-confirm-message="<?= e('Remove ' . $class['subject_name'] . ' — ' . $class['program_name'] . ' / ' . ($yearLabels[(int)$class['year_level_order']] ?? 'Year not set') . '? Its schedules will be cancelled. Linked attendance history will be preserved, and students will be notified.') ?>"
                                  data-confirm-confirm-text="Remove class"
                                  data-confirm-cancel-text="Keep class"
                                  data-confirm-tone="danger">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="remove_assignment">
                                <input type="hidden" name="assignment_id" value="<?= (int)$class['assignment_id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Delete</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$classes): ?><tr><td colspan="7" class="text-center text-secondary py-4">No active class assignments yet. Class assignments will appear here when they are created.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div></div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
