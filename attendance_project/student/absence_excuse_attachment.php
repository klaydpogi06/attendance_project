<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_login();
if (!in_array($user['role'], ['student', 'teacher'], true)) {
    http_response_code(403);
    exit('You do not have permission to access this document.');
}
require_once __DIR__ . '/../includes/absence_excuse_helpers.php';

$requestId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($requestId === false) {
    http_response_code(404);
    exit('Document not found.');
}
$query = db()->prepare(
    "SELECT req.id, req.student_id, req.subject_id, req.instructor_id, req.attachment_path,
            req.attachment_original_name, req.attachment_mime, st.user_id AS student_user_id
     FROM absence_excuse_requests req
     INNER JOIN students st ON st.student_id = req.student_id
     INNER JOIN attendance att ON att.attendance_id = req.attendance_id AND att.student_id = req.student_id
     INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id AND ses.teacher_id = req.instructor_id
     INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
         AND ta.teacher_id = req.instructor_id AND ta.subject_id = req.subject_id
     WHERE req.id = :request_id
     LIMIT 1"
);
$query->execute(['request_id' => (int)$requestId]);
$request = $query->fetch(PDO::FETCH_ASSOC);
$authorized = $request !== false
    && $user['role'] === 'student'
    && (int)$request['student_user_id'] === (int)$user['user_id'];

if ($request && $user['role'] === 'teacher') {
    $teacherQuery = db()->prepare('SELECT teacher_id FROM teachers WHERE user_id = :user_id LIMIT 1');
    $teacherQuery->execute(['user_id' => (int)$user['user_id']]);
    $teacherId = $teacherQuery->fetchColumn();
    if ($teacherId !== false) {
        $accessQuery = db()->prepare(
            "SELECT COUNT(*)
             FROM absence_excuse_requests req
             INNER JOIN attendance att ON att.attendance_id = req.attendance_id
             INNER JOIN attendance_sessions ses ON ses.session_id = att.session_id
             INNER JOIN teacher_assignments ta ON ta.assignment_id = ses.assignment_id
                 AND ta.teacher_id = req.instructor_id AND ta.subject_id = req.subject_id
                 AND ta.assignment_status = 'active'
             WHERE req.id = :request_id AND req.instructor_id = :teacher_id"
        );
        $accessQuery->execute(['request_id' => (int)$requestId, 'teacher_id' => (int)$teacherId]);
        $authorized = (int)$accessQuery->fetchColumn() === 1;
    }
}
if (!$authorized || !$request) {
    http_response_code(404);
    exit('Document not found.');
}

$filePath = absence_excuse_attachment_file((string)$request['attachment_path']);
if ($filePath === null) {
    error_log('Absence excuse attachment is missing for request #' . (int)$requestId);
    http_response_code(404);
    exit('Document not found.');
}
$finfo = new finfo(FILEINFO_MIME_TYPE);
$actualMime = $finfo->file($filePath);
if (!is_string($actualMime) || !hash_equals((string)$request['attachment_mime'], $actualMime)) {
    error_log('Absence excuse attachment MIME mismatch for request #' . (int)$requestId);
    http_response_code(404);
    exit('Document not found.');
}

$originalName = (string)$request['attachment_original_name'];
$fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName) ?: 'supporting-document';
$preview = (string)($_GET['preview'] ?? '') === '1' && in_array($actualMime, ['application/pdf', 'image/jpeg', 'image/png'], true);
header('Content-Type: ' . $actualMime);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . ($preview ? 'inline' : 'attachment')
    . '; filename="' . str_replace('"', '', $fallbackName) . '"; filename*=UTF-8\'\'' . rawurlencode($originalName));
header('Content-Length: ' . (string)filesize($filePath));
header('Cache-Control: private, no-store, max-age=0');
readfile($filePath);
exit;
