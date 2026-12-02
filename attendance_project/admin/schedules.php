<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/notification_helpers.php';

admin_guard_post('/admin/schedules.php');
$pdo = db();
$errorMessage = '';
$editId = admin_positive_int($_GET['edit'] ?? null);
$days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
$yearLevels = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year', 4 => 'Fourth Year'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action = admin_post_value('action', 20);
        if ($action === 'save') {
            $scheduleId = admin_positive_int($_POST['schedule_id'] ?? null);
            $teacherId = admin_positive_int($_POST['teacher_id'] ?? null);
            $programId = admin_positive_int($_POST['program_id'] ?? null);
            $yearLevel = (int)($_POST['year_level'] ?? 0);
            $subjectId = admin_positive_int($_POST['subject_id'] ?? null);
            $day = (int)($_POST['day_of_week'] ?? 0);
            $start = admin_post_value('start_time', 8);
            $end = admin_post_value('end_time', 8);
            $room = admin_post_value('room', 50);
            $className = admin_post_value('class_name', 120);

            if (!$teacherId || !$programId || !$subjectId || !isset($yearLevels[$yearLevel])) {
                throw new InvalidArgumentException('Choose an instructor, course, year level, and subject.');
            }
            if (!isset($days[$day]) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)
                || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) || $end <= $start) {
                throw new InvalidArgumentException('Choose a valid class day and time. End time must be later than start time.');
            }

            $pdo->beginTransaction();

            $teacherQuery = $pdo->prepare(
                "SELECT t.teacher_id FROM teachers t
                 INNER JOIN users u ON u.user_id=t.user_id
                 WHERE t.teacher_id=:teacher_id AND u.role='teacher' AND u.account_status='active' LIMIT 1"
            );
            $teacherQuery->execute(['teacher_id' => $teacherId]);
            if (!$teacherQuery->fetchColumn()) {
                throw new InvalidArgumentException('The selected instructor account is not active.');
            }

            $programQuery = $pdo->prepare('SELECT program_id FROM academic_programs WHERE program_id=:program_id AND is_active=1 LIMIT 1');
            $programQuery->execute(['program_id' => $programId]);
            if (!$programQuery->fetchColumn()) {
                throw new InvalidArgumentException('Choose an active college course.');
            }

            $subjectQuery = $pdo->prepare('SELECT subject_id, subject_name FROM subjects WHERE subject_id=:subject_id LIMIT 1');
            $subjectQuery->execute(['subject_id' => $subjectId]);
            $subject = $subjectQuery->fetch(PDO::FETCH_ASSOC);
            if (!$subject) {
                throw new InvalidArgumentException('Choose a valid subject. Add the subject first under Subjects if it is not listed.');
            }

            // Each course/year combination has one default roster. This connects
            // a schedule to the exact students who should receive its notification.
            $sectionQuery = $pdo->prepare(
                "SELECT sec.section_id
                 FROM sections sec
                 INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id
                 WHERE sec.program_id=:program_id AND gl.sort_order=:year_level
                   AND gl.sort_order BETWEEN 1 AND 4
                 ORDER BY CASE WHEN sec.section_name LIKE '%Roster%' THEN 0 ELSE 1 END, sec.section_id
                 LIMIT 1"
            );
            $sectionQuery->execute(['program_id' => $programId, 'year_level' => $yearLevel]);
            $sectionId = (int)$sectionQuery->fetchColumn();
            if ($sectionId < 1) {
                throw new InvalidArgumentException('The selected course and year level are not configured yet. Open Courses & Year Levels and complete the course/year setup first.');
            }

            // Reuse an existing assignment, or create one from the four separate
            // admin selections. This avoids requiring the admin to pre-build it.
            $assignmentQuery = $pdo->prepare(
                'SELECT assignment_id, assignment_status FROM teacher_assignments
                 WHERE teacher_id=:teacher_id AND subject_id=:subject_id AND section_id=:section_id LIMIT 1'
            );
            $assignmentQuery->execute(['teacher_id' => $teacherId, 'subject_id' => $subjectId, 'section_id' => $sectionId]);
            $assignment = $assignmentQuery->fetch(PDO::FETCH_ASSOC);
            if ($assignment) {
                $assignmentId = (int)$assignment['assignment_id'];
                if ($assignment['assignment_status'] !== 'active') {
                    $activate = $pdo->prepare("UPDATE teacher_assignments SET assignment_status='active' WHERE assignment_id=:id");
                    $activate->execute(['id' => $assignmentId]);
                }
            } else {
                $createAssignment = $pdo->prepare(
                    "INSERT INTO teacher_assignments (teacher_id, subject_id, section_id, assignment_status)
                     VALUES (:teacher_id, :subject_id, :section_id, 'active')"
                );
                $createAssignment->execute(['teacher_id' => $teacherId, 'subject_id' => $subjectId, 'section_id' => $sectionId]);
                $assignmentId = (int)$pdo->lastInsertId();
            }

            $finalClassName = $className !== '' ? $className : (string)$subject['subject_name'];
            if ($scheduleId) {
                $currentQuery = $pdo->prepare('SELECT assignment_id FROM schedules WHERE schedule_id=:id LIMIT 1');
                $currentQuery->execute(['id' => $scheduleId]);
                $currentAssignmentId = (int)$currentQuery->fetchColumn();
                if ($currentAssignmentId < 1) {
                    throw new InvalidArgumentException('The schedule you are editing no longer exists.');
                }
                $historyQuery = $pdo->prepare('SELECT COUNT(*) FROM attendance_sessions WHERE schedule_id=:schedule_id');
                $historyQuery->execute(['schedule_id' => $scheduleId]);
                if ((int)$historyQuery->fetchColumn() > 0 && $currentAssignmentId !== $assignmentId) {
                    throw new InvalidArgumentException('This schedule already has attendance history. Its instructor, course, year, and subject cannot be changed. Create a new schedule instead.');
                }
                $save = $pdo->prepare(
                    'UPDATE schedules SET assignment_id=:assignment_id, class_name=:class_name,
                     day_of_week=:day, start_time=:start_time, end_time=:end_time, room=:room
                     WHERE schedule_id=:schedule_id'
                );
                $save->execute([
                    'assignment_id' => $assignmentId,
                    'class_name' => $finalClassName,
                    'day' => $day,
                    'start_time' => $start . ':00',
                    'end_time' => $end . ':00',
                    'room' => $room !== '' ? $room : null,
                    'schedule_id' => $scheduleId,
                ]);
                $savedScheduleId = $scheduleId;
                $event = 'updated';
            } else {
                $save = $pdo->prepare(
                    'INSERT INTO schedules (assignment_id, class_name, day_of_week, start_time, end_time, room)
                     VALUES (:assignment_id, :class_name, :day, :start_time, :end_time, :room)'
                );
                $save->execute([
                    'assignment_id' => $assignmentId,
                    'class_name' => $finalClassName,
                    'day' => $day,
                    'start_time' => $start . ':00',
                    'end_time' => $end . ':00',
                    'room' => $room !== '' ? $room : null,
                ]);
                $savedScheduleId = (int)$pdo->lastInsertId();
                $event = 'created';
            }

            $pdo->commit();
            $notificationFailed = false;
            try {
                notify_schedule_students($pdo, $savedScheduleId, $event);
            } catch (Throwable $notificationException) {
                $notificationFailed = true;
                error_log('Schedule saved but student notifications could not be sent: ' . $notificationException->getMessage());
            }
            admin_audit((int)$user['user_id'], $scheduleId ? 'SCHEDULE_UPDATED' : 'SCHEDULE_CREATED', 'schedules', $savedScheduleId, 'Saved a class schedule using separate instructor, course, year-level, and subject selections.');
            $successMessage = $notificationFailed
                ? 'Class schedule saved, but student notifications could not be sent. Check the PHP error log.'
                : 'Class schedule saved. Enrolled students in the selected course and year level have been notified.';
            admin_redirect('/admin/schedules.php', $notificationFailed ? 'warning' : 'success', $successMessage);
        }

        if ($action === 'delete') {
            $id = admin_positive_int($_POST['schedule_id'] ?? null);
            if (!$id) {
                throw new InvalidArgumentException('Invalid schedule.');
            }
            $delete = $pdo->prepare('DELETE FROM schedules WHERE schedule_id=:id');
            $delete->execute(['id' => $id]);
            admin_audit((int)$user['user_id'], 'SCHEDULE_DELETED', 'schedules', $id, 'Deleted a class schedule.');
            admin_redirect('/admin/schedules.php', 'success', 'Schedule deleted.');
        }
        throw new InvalidArgumentException('Unsupported action.');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Admin schedule management error: ' . $exception->getMessage());
        $errorMessage = $exception instanceof InvalidArgumentException
            ? $exception->getMessage()
            : 'Could not save this class schedule. Check for a duplicate start time or an attendance session that already uses this schedule.';
    }
}

$teachers = $pdo->query(
    "SELECT t.teacher_id, t.employee_number, t.first_name, t.last_name
     FROM teachers t INNER JOIN users u ON u.user_id=t.user_id
     WHERE u.role='teacher' AND u.account_status='active'
     ORDER BY t.employee_number, t.teacher_id"
)->fetchAll(PDO::FETCH_ASSOC);
$programs = $pdo->query(
    "SELECT program_id, program_code, program_name FROM academic_programs
     WHERE is_active=1 ORDER BY FIELD(program_code,'IT','CS','BSBA','HM'), program_name"
)->fetchAll(PDO::FETCH_ASSOC);
$subjects = $pdo->query('SELECT subject_id, subject_code, subject_name FROM subjects ORDER BY subject_name, subject_code')->fetchAll(PDO::FETCH_ASSOC);

$edit = null;
$editId = admin_positive_int($_GET['edit'] ?? null);
if ($editId) {
    $editQuery = $pdo->prepare(
        "SELECT sch.*, ta.teacher_id, ta.subject_id, sec.program_id, gl.sort_order AS year_level
         FROM schedules sch
         INNER JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id
         INNER JOIN sections sec ON sec.section_id=ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id
         WHERE sch.schedule_id=:id LIMIT 1"
    );
    $editQuery->execute(['id' => $editId]);
    $edit = $editQuery->fetch(PDO::FETCH_ASSOC) ?: null;
}

$rows = $pdo->query(
    "SELECT sch.schedule_id, sch.class_name, sch.day_of_week, sch.start_time, sch.end_time, sch.room,
            ta.teacher_id, t.employee_number, t.first_name, t.last_name, sub.subject_code, sub.subject_name,
            gl.grade_name, gl.sort_order AS year_level, sec.section_name,
            p.program_code, p.program_name
     FROM schedules sch
     INNER JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id
     INNER JOIN teachers t ON t.teacher_id=ta.teacher_id
     INNER JOIN subjects sub ON sub.subject_id=ta.subject_id
     INNER JOIN sections sec ON sec.section_id=ta.section_id
     INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id
     INNER JOIN academic_programs p ON p.program_id=sec.program_id
     WHERE p.is_active=1 AND gl.sort_order BETWEEN 1 AND 4
     ORDER BY sch.day_of_week, sch.start_time, p.program_name, gl.sort_order, sub.subject_name"
)->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'Class Schedules';
require __DIR__ . '/../includes/header.php';
require __DIR__ . '/../includes/admin_nav.php';
?>
<div class="dashboard-heading mb-4">
    <span class="eyebrow">ACADEMIC STRUCTURE</span>
    <h1 class="h2 fw-bold mb-1">Class schedules</h1>
    <p class="text-secondary mb-0">Choose the instructor, course, year level, and subject separately, then enter the class timetable.</p>
</div>
<?= admin_flash_html() ?>
<?php if ($errorMessage !== ''): ?><div class="alert alert-danger" role="alert"><?= e($errorMessage) ?></div><?php endif; ?>

<div class="row g-4 align-items-start">
    <div class="col-12 col-xl-4">
        <section class="card dashboard-tile h-100">
            <div class="card-body p-3 p-md-4">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h2 class="h5 fw-bold mb-1"><?= $edit ? 'Edit schedule' : 'Add class schedule' ?></h2>
                        <p class="small text-secondary mb-0">Each selection is stored as a teaching assignment.</p>
                    </div>
                    <a class="btn btn-sm btn-outline-primary flex-shrink-0" href="<?= e(app_url('/admin/subjects.php')) ?>">Manage subjects</a>
                </div>
                <form method="post" class="admin-schedule-form" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save">
                    <?php if ($edit): ?><input type="hidden" name="schedule_id" value="<?= (int)$edit['schedule_id'] ?>"><?php endif; ?>

                    <div class="mb-3">
                        <label class="form-label" for="teacher_id">Choose Instructor</label>
                        <select class="form-select" id="teacher_id" name="teacher_id" required>
                            <option value="">Choose instructor</option>
                            <?php foreach ($teachers as $teacher): ?>
                                <option value="<?= (int)$teacher['teacher_id'] ?>" <?= (int)($edit['teacher_id'] ?? 0) === (int)$teacher['teacher_id'] ? 'selected' : '' ?>>
                                    <?= e(trim((string)$teacher['first_name'] . ' ' . (string)$teacher['last_name']) . (!empty($teacher['employee_number']) ? ' · ' . $teacher['employee_number'] : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="program_id">Courses</label>
                        <select class="form-select" id="program_id" name="program_id" required>
                            <option value="">Choose course</option>
                            <?php foreach ($programs as $program): ?>
                                <option value="<?= (int)$program['program_id'] ?>" <?= (int)($edit['program_id'] ?? 0) === (int)$program['program_id'] ? 'selected' : '' ?>>
                                    <?= e($program['program_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="year_level">Year</label>
                        <select class="form-select" id="year_level" name="year_level" required>
                            <option value="">Choose year level</option>
                            <?php foreach ($yearLevels as $value => $label): ?>
                                <option value="<?= $value ?>" <?= (int)($edit['year_level'] ?? 0) === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="subject_id">Subject</label>
                        <select class="form-select" id="subject_id" name="subject_id" required>
                            <option value="">Choose subject</option>
                            <?php foreach ($subjects as $subject): ?>
                                <option value="<?= (int)$subject['subject_id'] ?>" <?= (int)($edit['subject_id'] ?? 0) === (int)$subject['subject_id'] ? 'selected' : '' ?>>
                                    <?= e($subject['subject_code'] . ' — ' . $subject['subject_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">Add a new subject code and name from the Subjects page if it is not listed.</div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="class_name">Class title <span class="fw-normal text-secondary">(optional)</span></label>
                        <input class="form-control" id="class_name" name="class_name" maxlength="120" value="<?= e($edit['class_name'] ?? '') ?>" placeholder="Leave blank to use the subject name">
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="day_of_week">Class day</label>
                        <select class="form-select" id="day_of_week" name="day_of_week" required>
                            <option value="">Choose day</option>
                            <?php foreach ($days as $value => $label): ?>
                                <option value="<?= $value ?>" <?= (int)($edit['day_of_week'] ?? 0) === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="row g-2">
                        <div class="col-6 mb-3">
                            <label class="form-label" for="start_time">Start time</label>
                            <input class="form-control" type="time" id="start_time" name="start_time" required value="<?= e(isset($edit['start_time']) ? substr((string)$edit['start_time'], 0, 5) : '08:00') ?>">
                        </div>
                        <div class="col-6 mb-3">
                            <label class="form-label" for="end_time">End time</label>
                            <input class="form-control" type="time" id="end_time" name="end_time" required value="<?= e(isset($edit['end_time']) ? substr((string)$edit['end_time'], 0, 5) : '09:00') ?>">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="room">Room / venue <span class="fw-normal text-secondary">(optional)</span></label>
                        <input class="form-control" id="room" name="room" maxlength="50" value="<?= e($edit['room'] ?? '') ?>" autocomplete="off">
                    </div>
                    <button class="btn btn-primary w-100" type="submit" <?= (!$teachers || !$programs || !$subjects) ? 'disabled' : '' ?>><?= $edit ? 'Update schedule' : 'Save schedule' ?></button>
                    <?php if ($edit): ?><a class="btn btn-outline-secondary w-100 mt-2" href="<?= e(app_url('/admin/schedules.php')) ?>">Cancel editing</a><?php endif; ?>
                    <?php if (!$teachers || !$programs || !$subjects): ?><p class="form-text mt-2 mb-0">Add an active instructor, course, and subject before creating a schedule.</p><?php endif; ?>
                </form>
            </div>
        </section>
    </div>

    <div class="col-12 col-xl-8">
        <section class="card dashboard-tile">
            <div class="card-body p-3 p-md-4">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h2 class="h5 fw-bold mb-0">Scheduled classes</h2>
                    <span class="badge text-bg-light"><?= number_format(count($rows)) ?> schedules</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle admin-responsive-table">
                        <thead><tr><th>Day / time</th><th>Subject</th><th>Course</th><th>Year</th><th>Instructor</th><th>Room</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><strong><?= e($days[(int)$row['day_of_week']] ?? 'Unknown') ?></strong><div class="small text-secondary text-nowrap"><?= e(substr((string)$row['start_time'], 0, 5) . '–' . substr((string)$row['end_time'], 0, 5)) ?></div></td>
                                <td><strong><?= e($row['subject_name']) ?></strong><div class="small text-secondary"><?= e($row['subject_code']) ?></div></td>
                                <td><?= e($row['program_name']) ?></td>
                                <td><?= e($yearLevels[(int)$row['year_level']] ?? (string)$row['grade_name']) ?></td>
                                <td><?= e(trim((string)$row['first_name'] . ' ' . (string)$row['last_name'])) ?><div class="small text-secondary"><?= e($row['employee_number'] ?? '') ?></div></td>
                                <td><?= e($row['room'] ?: '—') ?></td>
                                <td class="text-nowrap">
                                    <div class="d-flex flex-wrap gap-1">
                                        <a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/admin/schedules.php?edit=' . (int)$row['schedule_id'])) ?>">Edit</a>
                                        <form method="post" class="d-inline"
                                              data-confirm-title="Delete this schedule?"
                                              data-confirm-message="Delete this schedule? A schedule referenced by attendance history cannot be deleted."
                                              data-confirm-confirm-text="Delete schedule"
                                              data-confirm-tone="danger">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="schedule_id" value="<?= (int)$row['schedule_id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$rows): ?><tr><td colspan="7" class="text-center text-secondary py-4">No class schedules have been created yet.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <p class="small text-secondary mt-3 mb-0">Students in the selected course and year level receive a notification when a schedule is saved. Duplicate instructor, subject, course/year, day, and start-time combinations are prevented by the database.</p>
            </div>
        </section>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
