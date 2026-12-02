<?php
/** Shared reporting helpers for administrator and teacher report pages. */
require_once __DIR__ . '/auth.php';

function report_valid_date(string $value): bool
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

function report_parse_filters(array $input): array
{
    $today = new DateTimeImmutable('today');
    $firstDay = $today->modify('first day of this month')->format('Y-m-d');
    $from = trim((string)($input['from'] ?? $firstDay));
    $to = trim((string)($input['to'] ?? $today->format('Y-m-d')));
    $error = '';

    if ($from !== '' && !report_valid_date($from)) {
        $error = 'Enter a valid start date using YYYY-MM-DD.';
    }
    if ($to !== '' && !report_valid_date($to)) {
        $error = 'Enter a valid end date using YYYY-MM-DD.';
    }
    if ($from !== '' && $to !== '' && $from > $to) {
        $error = 'The start date must not be later than the end date.';
    }

    $integerFilter = static function (mixed $value): int {
        $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $validated === false ? 0 : (int)$validated;
    };
    $status = trim((string)($input['status'] ?? ''));
    if (!in_array($status, ['', 'present', 'late', 'absent', 'absent_excused', 'excused'], true)) {
        $status = '';
    }
    $sessionType = trim((string)($input['session_type'] ?? ''));
    if (!in_array($sessionType, ['', 'daily', 'subject'], true)) {
        $sessionType = '';
    }

    return [
        'from' => $from,
        'to' => $to,
        'program_id' => $integerFilter($input['program_id'] ?? $input['grade_level_id'] ?? 0),
        // Kept as an alias for old report URLs; new college UI submits program_id.
        'grade_level_id' => $integerFilter($input['program_id'] ?? $input['grade_level_id'] ?? 0),
        'section_id' => $integerFilter($input['section_id'] ?? 0),
        'subject_id' => $integerFilter($input['subject_id'] ?? 0),
        'teacher_id' => $integerFilter($input['teacher_id'] ?? 0),
        'status' => $status,
        'session_type' => $sessionType,
        'error' => $error,
    ];
}

/**
 * Build a report query over actual attendance records. Daily reports resolve
 * the student's section from enrollment dates; subject reports use the
 * section fixed to the teacher assignment for that session.
 */
function report_query_parts(array $filters, ?int $teacherScopeId = null): array
{
    $where = ['1 = 1'];
    $params = [];

    if ($teacherScopeId !== null) {
        $where[] = 'ses.session_type = \'subject\'';
        $where[] = 'ses.teacher_id = :scope_teacher_id';
        $params['scope_teacher_id'] = $teacherScopeId;
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 'ses.attendance_date >= :filter_from';
        $params['filter_from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 'ses.attendance_date <= :filter_to';
        $params['filter_to'] = $filters['to'];
    }
    if (($filters['status'] ?? '') !== '') {
        if ($filters['status'] === 'absent_excused') {
            $where[] = "att.status = 'absent' AND excuse.status = 'approved'";
        } else {
            $where[] = 'att.status = :filter_status';
            $params['filter_status'] = $filters['status'];
        }
    }
    if (($filters['session_type'] ?? '') !== '') {
        $where[] = 'ses.session_type = :filter_session_type';
        $params['filter_session_type'] = $filters['session_type'];
    }
    if (!empty($filters['program_id'])) {
        $where[] = "((ses.session_type = 'subject' AND sec_subject.program_id = :program_subject)
                    OR (ses.session_type = 'daily' AND sec_daily.program_id = :program_daily))";
        $params['program_subject'] = (int)$filters['program_id'];
        $params['program_daily'] = (int)$filters['program_id'];
    }
    if (!empty($filters['section_id'])) {
        $where[] = "((ses.session_type = 'subject' AND sec_subject.section_id = :section_subject)
                    OR (ses.session_type = 'daily' AND sec_daily.section_id = :section_daily))";
        $params['section_subject'] = (int)$filters['section_id'];
        $params['section_daily'] = (int)$filters['section_id'];
    }
    if (!empty($filters['subject_id'])) {
        $where[] = 'ta.subject_id = :filter_subject_id';
        $params['filter_subject_id'] = (int)$filters['subject_id'];
    }
    if ($teacherScopeId === null && !empty($filters['teacher_id'])) {
        $where[] = "ses.session_type = 'subject' AND ses.teacher_id = :filter_teacher_id";
        $params['filter_teacher_id'] = (int)$filters['teacher_id'];
    }

    $fromSql = "
        FROM attendance att
        INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
        INNER JOIN students st ON st.student_id = att.student_id
        LEFT JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
        LEFT JOIN subjects sub ON sub.subject_id = ta.subject_id
        LEFT JOIN teachers tch ON tch.teacher_id = ses.teacher_id
        LEFT JOIN absence_excuse_requests excuse ON excuse.id = (
            SELECT req.id FROM absence_excuse_requests req
            WHERE req.attendance_id = att.attendance_id AND req.status = 'approved'
            LIMIT 1
        )
        LEFT JOIN sections sec_subject ON sec_subject.section_id = ta.section_id
        LEFT JOIN grade_levels gl_subject ON gl_subject.grade_level_id = sec_subject.grade_level_id
        LEFT JOIN academic_programs program_subject ON program_subject.program_id = sec_subject.program_id
        LEFT JOIN student_section_enrollments en
            ON en.student_id = att.student_id
           AND ses.session_type = 'daily'
           AND en.start_date <= ses.attendance_date
           AND (en.end_date IS NULL OR en.end_date >= ses.attendance_date)
        LEFT JOIN sections sec_daily ON sec_daily.section_id = en.section_id
        LEFT JOIN grade_levels gl_daily ON gl_daily.grade_level_id = sec_daily.grade_level_id
        LEFT JOIN academic_programs program_daily ON program_daily.program_id = sec_daily.program_id
    ";

    $selectSql = "
        SELECT att.attendance_id, st.student_number,
               CONCAT_WS(' ', st.first_name, NULLIF(st.middle_name, ''), st.last_name) AS student_name,
               CASE WHEN ses.session_type = 'daily' THEN COALESCE(program_daily.program_code, gl_daily.grade_name) ELSE COALESCE(program_subject.program_code, gl_subject.grade_name) END AS program_code,
               CASE WHEN ses.session_type = 'daily' THEN COALESCE(program_daily.program_name, gl_daily.grade_name) ELSE COALESCE(program_subject.program_name, gl_subject.grade_name) END AS program_name,
               CASE WHEN ses.session_type = 'daily' THEN gl_daily.grade_name ELSE gl_subject.grade_name END AS year_level_name,
               CASE WHEN ses.session_type = 'daily' THEN sec_daily.section_name ELSE sec_subject.section_name END AS section_name,
               CASE WHEN ses.session_type = 'daily' THEN 'DAILY' ELSE COALESCE(sub.subject_code, '') END AS subject_code,
               CASE WHEN ses.session_type = 'daily' THEN 'Daily attendance' ELSE COALESCE(sub.subject_name, 'Unknown subject') END AS subject_name,
               CASE WHEN ses.session_type = 'daily' THEN 'School administration' ELSE COALESCE(NULLIF(CONCAT_WS(' ', NULLIF(tch.first_name, ''), NULLIF(tch.last_name, '')), ''), 'Instructor') END AS teacher_name,
               ses.session_type, ses.attendance_date, att.time_in,
               CASE WHEN att.status = 'absent' AND excuse.status = 'approved' THEN 'absent_excused' ELSE att.status END AS status,
               att.verification_status, att.location_accuracy_m
    ";

    return [
        'select' => $selectSql,
        'from' => $fromSql,
        'where' => ' WHERE ' . implode(' AND ', $where),
        'params' => $params,
    ];
}

function report_fetch_rows(array $parts, ?int $limit = 500): array
{
    $sql = $parts['select'] . $parts['from'] . $parts['where']
        . ' ORDER BY ses.attendance_date DESC, st.last_name, st.first_name, att.attendance_id DESC';
    if ($limit !== null) {
        $sql .= ' LIMIT ' . max(1, min(5000, $limit));
    }
    $statement = db()->prepare($sql);
    $statement->execute($parts['params']);
    return $statement->fetchAll();
}

function report_fetch_summary(array $parts): array
{
    $statement = db()->prepare(
        'SELECT att.status, COUNT(*) AS total ' . $parts['from'] . $parts['where'] . ' GROUP BY att.status'
    );
    $statement->execute($parts['params']);
    $summary = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
    foreach ($statement->fetchAll() as $row) {
        $summary[(string)$row['status']] = (int)$row['total'];
    }
    $denominator = $summary['present'] + $summary['late'] + $summary['absent'];
    $summary['total'] = array_sum($summary);
    $summary['percentage'] = $denominator > 0
        ? round((($summary['present'] + $summary['late']) / $denominator) * 100, 1)
        : 0.0;
    return $summary;
}

function report_csv_cell(mixed $value): string
{
    $text = $value === null ? '' : (string)$value;
    // Prevent spreadsheet formula execution for text exported from user-entered fields.
    if ($text !== '' && preg_match('/^[\s\x00-\x1F]*[=+@-]/u', $text)) {
        return "'" . $text;
    }
    return $text;
}

function report_send_csv(array $parts, string $filename): never
{
    $sql = $parts['select'] . $parts['from'] . $parts['where']
        . ' ORDER BY ses.attendance_date DESC, st.last_name, st.first_name, att.attendance_id DESC';
    $statement = db()->prepare($sql);
    $statement->execute($parts['params']);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) . '"');
    header('Cache-Control: no-store');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        exit;
    }
    // UTF-8 BOM helps Microsoft Excel display non-ASCII names correctly.
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Student ID', 'Student Name', 'College Course', 'Year Level', 'Subject', 'Instructor', 'Session Type', 'Date', 'Time In', 'Status', 'Verification', 'GPS Accuracy (m)']);
    while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($output, array_map('report_csv_cell', [
            $row['student_number'], $row['student_name'], trim((string)($row['program_code'] ?? '') . ' — ' . (string)($row['program_name'] ?? '')), $row['year_level_name'] ?? '',
            $row['subject_name'], $row['teacher_name'], $row['session_type'], $row['attendance_date'],
            $row['time_in'], $row['status'] === 'absent_excused' ? 'Absent - Excused' : $row['status'],
            $row['verification_status'], $row['location_accuracy_m'],
        ]));
    }
    fclose($output);
    exit;
}

function report_status_badge(string $status): string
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
