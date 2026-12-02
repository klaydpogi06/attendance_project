<?php
/** Attendance correction helpers. All correction writes are transactional and audited. */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';

function correction_teacher_id(int $userId): ?int
{
    $query = db()->prepare('SELECT teacher_id FROM teachers WHERE user_id = :user_id LIMIT 1');
    $query->execute(['user_id' => $userId]);
    $value = $query->fetchColumn();
    return $value === false ? null : (int)$value;
}

function correction_scope_sql(?int $teacherId, array &$params): string
{
    if ($teacherId === null) {
        return '';
    }
    $params['scope_teacher_id'] = $teacherId;
    return " AND ses.session_type = 'subject' AND ses.teacher_id = :scope_teacher_id ";
}

function correction_fetch_record(int $attendanceId, ?int $teacherId = null, bool $forUpdate = false): ?array
{
    $params = ['attendance_id' => $attendanceId];
    $scope = correction_scope_sql($teacherId, $params);
    $sql = "SELECT att.attendance_id, att.student_id, att.session_id, att.time_in,
                   att.status, att.verification_status, att.marked_by_user_id,
                   ses.session_type, ses.attendance_date, ses.session_status,
                   st.student_number, st.first_name, st.middle_name, st.last_name,
                   CASE WHEN ses.session_type = 'daily' THEN 'Daily attendance' ELSE COALESCE(sub.subject_name, 'Unknown subject') END AS subject_name,
                   CASE WHEN ses.session_type = 'daily' THEN 'DAILY' ELSE COALESCE(sub.subject_code, '') END AS subject_code,
                   CASE WHEN ses.session_type = 'daily' THEN 'School administration' ELSE COALESCE(NULLIF(CONCAT_WS(' ', NULLIF(tch.first_name, ''), NULLIF(tch.last_name, '')), ''), 'Instructor') END AS teacher_name,
                   COALESCE(sec_subject.section_name, sec_daily.section_name) AS section_name,
                   COALESCE(p_subject.program_code, p_daily.program_code, gl_subject.grade_name, gl_daily.grade_name) AS program_code,
                   COALESCE(p_subject.program_name, p_daily.program_name, gl_subject.grade_name, gl_daily.grade_name) AS program_name,
                   ses.teacher_id
            FROM attendance att
            INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
            INNER JOIN students st ON st.student_id = att.student_id
            LEFT JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
            LEFT JOIN subjects sub ON sub.subject_id = ta.subject_id
            LEFT JOIN teachers tch ON tch.teacher_id = ses.teacher_id
            LEFT JOIN sections sec_subject ON sec_subject.section_id = ta.section_id
            LEFT JOIN grade_levels gl_subject ON gl_subject.grade_level_id = sec_subject.grade_level_id
            LEFT JOIN academic_programs p_subject ON p_subject.program_id = sec_subject.program_id
            LEFT JOIN student_section_enrollments en
              ON en.student_id = att.student_id
             AND ses.session_type = 'daily'
             AND en.start_date <= ses.attendance_date
             AND (en.end_date IS NULL OR en.end_date >= ses.attendance_date)
            LEFT JOIN sections sec_daily ON sec_daily.section_id = en.section_id
            LEFT JOIN grade_levels gl_daily ON gl_daily.grade_level_id = sec_daily.grade_level_id
            LEFT JOIN academic_programs p_daily ON p_daily.program_id = sec_daily.program_id
            WHERE att.attendance_id = :attendance_id {$scope}
            LIMIT 1";
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $query = db()->prepare($sql);
    $query->execute($params);
    $record = $query->fetch();
    return $record ?: null;
}

function correction_fetch_history(int $attendanceId): array
{
    $query = db()->prepare(
        'SELECT c.correction_id, c.previous_status, c.new_status, c.reason, c.created_at,
                u.username, u.role
         FROM attendance_corrections c
         INNER JOIN users u ON u.user_id = c.changed_by_user_id
         WHERE c.attendance_id = :attendance_id
         ORDER BY c.created_at DESC, c.correction_id DESC'
    );
    $query->execute(['attendance_id' => $attendanceId]);
    return $query->fetchAll();
}

function correction_apply(int $attendanceId, string $newStatus, string $reason, array $user): array
{
    $allowed = ['present', 'late', 'absent', 'excused'];
    $reason = trim($reason);
    if (!in_array($newStatus, $allowed, true)) {
        return ['success' => false, 'message' => 'Select a valid attendance status.'];
    }
    if (function_exists('mb_strlen')) {
        $reasonLength = mb_strlen($reason, 'UTF-8');
    } else {
        $reasonLength = strlen($reason);
    }
    if ($reasonLength < 10 || $reasonLength > 500) {
        return ['success' => false, 'message' => 'Enter a correction reason between 10 and 500 characters.'];
    }

    $teacherId = null;
    if (($user['role'] ?? '') === 'teacher') {
        $teacherId = correction_teacher_id((int)$user['user_id']);
        if ($teacherId === null) {
            return ['success' => false, 'message' => 'Your instructor profile could not be found.'];
        }
    } elseif (($user['role'] ?? '') !== 'admin') {
        return ['success' => false, 'message' => 'You are not authorized to correct attendance.'];
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $record = correction_fetch_record($attendanceId, $teacherId, true);
        if (!$record) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'The attendance record was not found or you are not authorized to modify it.'];
        }
        $previousStatus = (string)$record['status'];
        if ($previousStatus === $newStatus) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'The selected status is already recorded. No correction was made.'];
        }

        $update = $pdo->prepare(
            'UPDATE attendance
             SET status = :new_status,
                 verification_status = \'manual_override\',
                 marked_by_user_id = :changed_by_user_id
             WHERE attendance_id = :attendance_id'
        );
        $update->execute([
            'new_status' => $newStatus,
            'changed_by_user_id' => (int)$user['user_id'],
            'attendance_id' => $attendanceId,
        ]);

        $history = $pdo->prepare(
            'INSERT INTO attendance_corrections
                (attendance_id, changed_by_user_id, previous_status, new_status, reason)
             VALUES
                (:attendance_id, :changed_by_user_id, :previous_status, :new_status, :reason)'
        );
        $history->execute([
            'attendance_id' => $attendanceId,
            'changed_by_user_id' => (int)$user['user_id'],
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'reason' => $reason,
        ]);

        $description = 'Attendance #' . $attendanceId . ' changed from ' . $previousStatus . ' to ' . $newStatus . '. Reason: ' . $reason;
        $audit = $pdo->prepare(
            'INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, description, ip_address, user_agent)
             VALUES
                (:user_id, \'ATTENDANCE_CORRECTED\', \'attendance\', :entity_id, :description, :ip_address, :user_agent)'
        );
        $audit->execute([
            'user_id' => (int)$user['user_id'],
            'entity_id' => $attendanceId,
            'description' => $description,
            'ip_address' => client_ip_address(),
            'user_agent' => user_agent_string(),
        ]);

        $pdo->commit();
        return ['success' => true, 'message' => 'Attendance was corrected and the change was recorded in the correction history.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Attendance correction failed: ' . $exception->getMessage());
        return ['success' => false, 'message' => 'The attendance correction could not be saved. Please try again.'];
    }
}

function correction_valid_date(string $date): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $errors = DateTimeImmutable::getLastErrors();
    return $parsed !== false
        && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
        && $parsed->format('Y-m-d') === $date;
}

function correction_fetch_list(?int $teacherId, array $filters, int $limit = 250): array
{
    $where = ['1 = 1'];
    $params = [];
    if ($teacherId !== null) {
        $where[] = "ses.session_type = 'subject'";
        $where[] = 'ses.teacher_id = :teacher_id';
        $params['teacher_id'] = $teacherId;
    }
    if (($filters['from'] ?? '') !== '') {
        $where[] = 'ses.attendance_date >= :date_from';
        $params['date_from'] = $filters['from'];
    }
    if (($filters['to'] ?? '') !== '') {
        $where[] = 'ses.attendance_date <= :date_to';
        $params['date_to'] = $filters['to'];
    }
    if (($filters['status'] ?? '') !== '') {
        $where[] = 'att.status = :status';
        $params['status'] = $filters['status'];
    }
    $sql = "SELECT att.attendance_id, att.status, att.time_in, att.verification_status,
                   ses.attendance_date, ses.session_type, ses.session_id,
                   st.student_number, st.first_name, st.middle_name, st.last_name,
                   CASE WHEN ses.session_type = 'daily' THEN 'Daily attendance' ELSE COALESCE(sub.subject_name, 'Unknown subject') END AS subject_name,
                   CASE WHEN ses.session_type = 'daily' THEN 'DAILY' ELSE COALESCE(sub.subject_code, '') END AS subject_code,
                   COALESCE(sec_subject.section_name, sec_daily.section_name) AS section_name,
                   COALESCE(p_subject.program_code, p_daily.program_code, gl_subject.grade_name, gl_daily.grade_name) AS program_code,
                   COALESCE(p_subject.program_name, p_daily.program_name, gl_subject.grade_name, gl_daily.grade_name) AS program_name
            FROM attendance att
            INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
            INNER JOIN students st ON st.student_id = att.student_id
            LEFT JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
            LEFT JOIN subjects sub ON sub.subject_id = ta.subject_id
            LEFT JOIN sections sec_subject ON sec_subject.section_id = ta.section_id
            LEFT JOIN grade_levels gl_subject ON gl_subject.grade_level_id = sec_subject.grade_level_id
            LEFT JOIN academic_programs p_subject ON p_subject.program_id = sec_subject.program_id
            LEFT JOIN student_section_enrollments en
              ON en.student_id = att.student_id AND ses.session_type = 'daily'
             AND en.start_date <= ses.attendance_date
             AND (en.end_date IS NULL OR en.end_date >= ses.attendance_date)
            LEFT JOIN sections sec_daily ON sec_daily.section_id = en.section_id
            LEFT JOIN grade_levels gl_daily ON gl_daily.grade_level_id = sec_daily.grade_level_id
            LEFT JOIN academic_programs p_daily ON p_daily.program_id = sec_daily.program_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY ses.attendance_date DESC, att.attendance_id DESC
            LIMIT " . max(1, min(500, $limit));
    $query = db()->prepare($sql);
    $query->execute($params);
    return $query->fetchAll();
}
