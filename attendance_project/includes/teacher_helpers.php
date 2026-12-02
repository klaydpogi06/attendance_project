<?php
/** Shared read-only helpers for teacher pages. */
require_once __DIR__ . '/auth.php';

function teacher_profile(int $userId): ?array
{
    $statement = db()->prepare(
        'SELECT teacher_id, user_id, employee_number, first_name, last_name, contact_information
         FROM teachers
         WHERE user_id = :user_id
         LIMIT 1'
    );
    $statement->execute(['user_id' => $userId]);
    $teacher = $statement->fetch();
    return $teacher ?: null;
}

/** Return an assignment only when it belongs to the signed-in teacher. */
function teacher_owned_assignment(int $teacherId, int $assignmentId): ?array
{
    $statement = db()->prepare(
        'SELECT ta.assignment_id, ta.teacher_id, ta.subject_id, ta.section_id,
                ta.assignment_status, s.subject_code, s.subject_name,
                sec.section_id, sec.section_name, gl.grade_name, p.program_code, p.program_name
         FROM teacher_assignments ta
         INNER JOIN subjects s ON s.subject_id = ta.subject_id
         INNER JOIN sections sec ON sec.section_id = ta.section_id
         INNER JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         LEFT JOIN academic_programs p ON p.program_id = sec.program_id
         WHERE ta.assignment_id = :assignment_id
           AND ta.teacher_id = :teacher_id
         LIMIT 1'
    );
    $statement->execute([
        'assignment_id' => $assignmentId,
        'teacher_id' => $teacherId,
    ]);
    $assignment = $statement->fetch();
    return $assignment ?: null;
}

function teacher_day_name(int $dayNumber): string
{
    $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    return $days[$dayNumber] ?? 'Unknown';
}

function teacher_flash_html(): string
{
    $flash = get_flash();
    if (!$flash) {
        return '';
    }

    $allowed = ['success', 'danger', 'warning', 'info', 'primary', 'secondary'];
    $type = in_array($flash['type'] ?? '', $allowed, true) ? $flash['type'] : 'info';
    return '<div class="alert alert-' . e($type) . ' alert-dismissible fade show" role="alert">'
        . e((string)($flash['message'] ?? ''))
        . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
}
