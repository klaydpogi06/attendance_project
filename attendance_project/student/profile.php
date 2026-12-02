<?php
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('student');
require_once __DIR__ . '/../includes/student_helpers.php';

$student = student_profile((int)$user['user_id']);
if (!$student) {
    http_response_code(404);
    $pageTitle = 'Student profile not found';
    require __DIR__ . '/../includes/header.php';
    echo '<div class="alert alert-danger">Your student profile could not be found. Contact the school administrator.</div>';
    require __DIR__ . '/../includes/footer.php';
    exit;
}

$pageTitle = 'My Profile';
require __DIR__ . '/../includes/header.php';
$studentActive = 'profile';
require __DIR__ . '/../includes/student_nav.php';
?>
<div class="student-profile-page">
    <div class="dashboard-heading student-profile-heading mb-4">
        <span class="eyebrow">PERSONAL INFORMATION</span>
        <h1 class="h2 fw-bold mb-1">My profile</h1>
        <p class="text-secondary mb-0">Review your student information. Contact the school administrator if any details need correction.</p>
    </div>
    <div class="row g-4 student-profile-layout">
        <div class="col-lg-4">
            <section class="card dashboard-tile student-summary-card">
                <div class="card-body student-summary-body">
                    <div class="student-profile-avatar"><i class="bi bi-person-fill" aria-hidden="true"></i></div>
                    <h2 class="student-profile-name"><?= e(student_full_name($student)) ?></h2>
                    <p class="student-profile-id"><?= e($student['student_number']) ?></p>
                    <span class="badge text-bg-<?= $student['enrollment_status'] === 'enrolled' ? 'success' : 'secondary' ?>"><?= e(ucfirst($student['enrollment_status'])) ?></span>
                </div>
            </section>
        </div>
        <div class="col-lg-8">
            <section class="card dashboard-tile student-information-card">
                <div class="card-body student-information-body">
                    <h2 class="student-information-title">Student information</h2>
                    <div class="row g-3 student-profile-fields">
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">Student ID</div><div class="profile-field-value"><?= e($student['student_number']) ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">Login username</div><div class="profile-field-value"><?= e($student['username']) ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">First name</div><div class="profile-field-value"><?= e($student['first_name']) ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">Middle name</div><div class="profile-field-value"><?= e($student['middle_name'] ?: '—') ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">Last name</div><div class="profile-field-value"><?= e($student['last_name']) ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">Gender</div><div class="profile-field-value"><?= e($student['gender'] ? ucwords(str_replace('_', ' ', $student['gender'])) : '—') ?></div></div></div>
                        <div class="col-sm-12"><div class="profile-field"><div class="profile-field-label">College course</div><div class="profile-field-value"><?= e(($student['program_code'] ?? 'Not assigned') . ' — ' . ($student['program_name'] ?? 'Course not assigned')) ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">College year level</div><div class="profile-field-value"><?= e($student['college_year_level_name'] ?: ([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'][(int)$student['college_year_level']] ?? 'Not set')) ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">College enrollment start</div><div class="profile-field-value"><?= $student['section_start_date'] ? e(date('M j, Y', strtotime($student['section_start_date']))) : '—' ?></div></div></div>
                        <div class="col-sm-6"><div class="profile-field"><div class="profile-field-label">Account status</div><div class="profile-field-value"><?= e(ucfirst($student['account_status'])) ?></div></div></div>
                    </div>
                    <div class="alert alert-info student-profile-help">For student-record corrections, contact your school administrator. You can change your own password from the Change password page.</div>
                </div>
            </section>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
