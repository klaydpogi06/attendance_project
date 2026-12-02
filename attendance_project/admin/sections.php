<?php
/** Course and year-level overview for the college edition. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';

$rows = db()->query(
    "SELECT sec.section_id, sec.section_name, p.program_id, p.program_code, p.program_name,
            gl.grade_name, gl.sort_order AS year_level,
            COUNT(DISTINCT CASE
                WHEN en.active_student_id IS NOT NULL AND st.enrollment_status='enrolled'
                THEN st.student_id END) AS enrolled_students,
            COUNT(DISTINCT CASE WHEN ta.assignment_status='active' THEN ta.assignment_id END) AS active_subject_assignments
     FROM sections sec
     INNER JOIN academic_programs p ON p.program_id=sec.program_id AND p.is_active=1
     INNER JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id
     LEFT JOIN student_section_enrollments en ON en.section_id=sec.section_id
     LEFT JOIN students st ON st.student_id=en.student_id
     LEFT JOIN teacher_assignments ta ON ta.section_id=sec.section_id
     WHERE gl.sort_order BETWEEN 1 AND 4
     GROUP BY sec.section_id, sec.section_name, p.program_id, p.program_code, p.program_name, gl.grade_name, gl.sort_order
     ORDER BY FIELD(p.program_code,'IT','CS','BSBA','HM'), gl.sort_order, sec.section_name"
)->fetchAll(PDO::FETCH_ASSOC);

$yearLabels = [1 => 'First Year', 2 => 'Second Year', 3 => 'Third Year', 4 => 'Fourth Year'];
$pageTitle = 'Courses & Year Levels';
require __DIR__ . '/../includes/header.php';
?>
<div class="dashboard-heading mb-4">
    <span class="eyebrow">COLLEGE ACADEMIC STRUCTURE</span>
    <h1 class="h2 fw-bold mb-1">Courses &amp; year levels</h1>
    <p class="text-secondary mb-0">View enrolled students and assigned subjects separately for each college course and year level. Each active degree course is shown from First Year through Fourth Year.</p>
</div>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-outline-primary" href="<?= e(app_url('/admin/programs.php')) ?>">Manage college courses</a>
    <a class="btn btn-outline-primary" href="<?= e(app_url('/admin/students.php')) ?>">View student directory</a>
    <a class="btn btn-outline-primary" href="<?= e(app_url('/admin/assignments.php')) ?>">Manage instructor assignments</a>
</div>
<section class="card dashboard-tile">
    <div class="card-body p-3 p-md-4">
        <div class="table-responsive">
            <table class="table table-hover align-middle admin-responsive-table">
                <thead><tr><th>Course</th><th>Year level</th><th>Enrolled students</th><th>Assigned subjects</th><th>Action</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><strong><?= e($row['program_name']) ?></strong><div class="small text-secondary"><?= e($row['program_code']) ?></div></td>
                        <td><span class="badge text-bg-light"><?= e($yearLabels[(int)$row['year_level']] ?? $row['grade_name']) ?></span></td>
                        <td><?= number_format((int)$row['enrolled_students']) ?></td>
                        <td><?= number_format((int)$row['active_subject_assignments']) ?></td>
                        <td><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url('/admin/students.php?program_id=' . (int)$row['program_id'] . '&college_year_level=' . (int)$row['year_level'])) ?>">View students</a></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?><tr><td colspan="5" class="text-center text-secondary py-4">No courses and year levels are configured. Import the current college database schema or complete the course and year-level setup.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
