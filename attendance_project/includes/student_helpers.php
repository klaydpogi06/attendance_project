<?php
/** Student-only helper functions. */
require_once __DIR__ . '/auth.php';

/** Retrieve the student profile belonging to the authenticated user. */
function student_profile(int $userId): ?array
{
    $statement = db()->prepare(
        "SELECT st.student_id, st.user_id, st.program_id, st.student_number,
                p.program_code, p.program_name,
                st.first_name, st.middle_name, st.last_name,
                st.gender, st.enrollment_status, st.college_year_level, st.created_at,
                u.username, u.account_status,
                en.start_date AS section_start_date,
                sec.section_id, sec.section_name,
                CASE gl.sort_order WHEN 1 THEN 'First Year' WHEN 2 THEN 'Second Year' WHEN 3 THEN 'Third Year' WHEN 4 THEN 'Fourth Year' ELSE 'Year level not set' END AS college_year_level_name
         FROM students st
         INNER JOIN users u ON u.user_id = st.user_id
         LEFT JOIN academic_programs p ON p.program_id = st.program_id
         LEFT JOIN student_section_enrollments en
                ON en.student_id = st.student_id
               AND en.active_student_id = st.student_id
         LEFT JOIN sections sec ON sec.section_id = en.section_id
         LEFT JOIN grade_levels gl ON gl.grade_level_id = sec.grade_level_id
         WHERE st.user_id = :user_id
         LIMIT 1"
    );
    $statement->execute(['user_id' => $userId]);
    $profile = $statement->fetch();
    return $profile ?: null;
}

/** Format the current student's full name. */
function student_full_name(array $student): string
{
    return trim(implode(' ', array_filter([
        (string)($student['first_name'] ?? ''),
        (string)($student['middle_name'] ?? ''),
        (string)($student['last_name'] ?? ''),
    ], static fn(string $part): bool => trim($part) !== '')));
}

/** Return an attendance status badge class. */
function student_status_badge(string $status): string
{
    return match ($status) {
        'present' => 'success',
        'late' => 'warning',
        'absent' => 'danger',
        'absent_excused' => 'secondary',
        'excused' => 'secondary',
        default => 'light',
    };
}

/** Validate a calendar date without accepting normalized invalid dates. */
function student_is_valid_date(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $date->format('Y-m-d') === $value;
}

/** Render a student-area flash message safely. */
function student_flash_html(): string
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
