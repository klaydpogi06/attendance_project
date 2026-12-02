<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/correction_helpers.php';
$id = filter_var($_GET['attendance_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) { http_response_code(400); exit('A valid attendance_id is required.'); }
$teacherId = correction_teacher_id((int)$user['user_id']);
$error = '';
$success = '';
if ($teacherId === null) { http_response_code(403); exit('Instructor profile not found.'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        $error = 'Your form security token expired. Refresh the page and try again.';
    } else {
        $result = correction_apply((int)$id, (string)($_POST['new_status'] ?? ''), (string)($_POST['reason'] ?? ''), $user);
        if ($result['success']) $success = $result['message']; else $error = $result['message'];
    }
}
$record = correction_fetch_record((int)$id, $teacherId);
$history = $record ? correction_fetch_history((int)$id) : [];
$pageTitle = 'Correct Attendance';
require __DIR__ . '/../includes/header.php';
$teacherActive = 'corrections';
require __DIR__ . '/../includes/teacher_nav.php';
$correctionRecord = $record;
$correctionHistory = $history;
$correctionActionPath = '/teacher/correct_attendance.php';
$correctionListPath = '/teacher/corrections.php';
$correctionError = $error;
$correctionSuccess = $success;
require __DIR__ . '/../includes/correction_editor_view.php';
require __DIR__ . '/../includes/footer.php';
