<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';

$programs = db()->query(
    "SELECT p.program_id, p.program_code, p.program_name, p.is_active,
            COUNT(DISTINCT s.student_id) AS total_students,
            COUNT(DISTINCT CASE WHEN s.enrollment_status='enrolled' THEN s.student_id END) AS enrolled_students,
            COUNT(DISTINCT ta.assignment_id) AS active_classes
     FROM academic_programs p
     LEFT JOIN students s ON s.program_id=p.program_id
     LEFT JOIN sections sec ON sec.program_id=p.program_id
     LEFT JOIN teacher_assignments ta ON ta.section_id=sec.section_id AND ta.assignment_status='active'
     WHERE p.is_active=1
     GROUP BY p.program_id,p.program_code,p.program_name,p.is_active
     ORDER BY FIELD(p.program_code,'IT','CS','BSBA','HM')"
)->fetchAll();
$pageTitle = 'College Programs';
require __DIR__ . '/../includes/header.php';
$adminActive = 'programs';
?>
<div class="programs-page">
    <div class="dashboard-heading programs-heading">
        <span class="eyebrow">ACADEMIC ORGANIZATION</span>
        <h1 class="h2 fw-bold mb-1">College courses</h1>
        <p class="text-secondary mb-0">Active college courses: Bachelor of Science in Information Technology, Bachelor of Science in Computer Science, Bachelor of Science in Business Administration, and Bachelor of Science in Hospitality Management. Students are grouped by selected course and college year level.</p>
    </div>

    <section class="program-course-grid" aria-label="Active college programs">
        <?php foreach ($programs as $program): ?>
            <article class="program-course-card">
                <div class="program-course-heading">
                    <span class="program-code-badge"><?= e($program['program_code']) ?></span>
                    <i class="bi bi-mortarboard-fill" aria-hidden="true"></i>
                </div>
                <h2 class="program-course-title"><?= e($program['program_name']) ?></h2>
                <div class="program-course-stats">
                    <div class="program-stat">
                        <span>Enrolled</span>
                        <strong><?= (int)$program['enrolled_students'] ?></strong>
                    </div>
                    <div class="program-stat">
                        <span>Classes</span>
                        <strong><?= (int)$program['active_classes'] ?></strong>
                    </div>
                </div>
                <p class="program-student-records">Total student records: <strong><?= (int)$program['total_students'] ?></strong></p>
                <a class="program-course-action" href="<?= e(app_url('/admin/students.php?program_id=' . (int)$program['program_id'])) ?>">
                    <span>View students</span><i class="bi bi-arrow-right" aria-hidden="true"></i>
                </a>
            </article>
        <?php endforeach; ?>
    </section>

    <aside class="programs-attendance-note">
        <strong>Course- and college-year-level attendance</strong>
        <p>Students are grouped by course and year level. When an instructor creates a class schedule, enrolled students in the selected course and year level receive an in-portal notification.</p>
    </aside>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
