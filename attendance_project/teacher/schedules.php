<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('teacher');
require_once __DIR__ . '/../includes/teacher_helpers.php';
require_once __DIR__ . '/../includes/notification_helpers.php';
require_once __DIR__ . '/../includes/admin_activity_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';
require_once __DIR__ . '/../includes/csrf.php';
$pdo = db();
$teacher = teacher_profile((int)$user['user_id']);
$error = '';
$success = '';
$days = [1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
$yearLabels = [1=>'First Year',2=>'Second Year',3=>'Third Year',4=>'Fourth Year'];
$formValues = ['subject_name'=>'','program_id'=>'','college_year_level'=>'','day_of_week'=>'1','start_time'=>'08:00','end_time'=>'09:00','room'=>''];
if (!$teacher) { http_response_code(403); exit('Instructor profile not found.'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) throw new RuntimeException('Security token expired. Refresh and try again.');
        $action = (string)($_POST['action'] ?? 'create');
        if ($action === 'create') {
            foreach ($formValues as $key => $_) {
                $formValues[$key] = is_string($_POST[$key] ?? null) ? trim((string)$_POST[$key]) : '';
            }
            $subjectName = preg_replace('/\s+/u', ' ', trim($formValues['subject_name'])) ?? trim($formValues['subject_name']);
            $subjectLength = function_exists('mb_strlen') ? mb_strlen($subjectName, 'UTF-8') : strlen($subjectName);
            $programId = filter_var($formValues['program_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $yearLevel = filter_var($formValues['college_year_level'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>4]]);
            $day = filter_var($formValues['day_of_week'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>7]]);
            $start = $formValues['start_time'];
            $end = $formValues['end_time'];
            $room = trim($formValues['room']);
            if ($subjectName === '' || $subjectLength > 120 || preg_match('/[\x00-\x1F\x7F]/u', $subjectName)) {
                throw new InvalidArgumentException('Enter a valid subject name using no more than 120 characters.');
            }
            if ($programId === false || $programId === null || $yearLevel === false || $yearLevel === null || $day === false || $day === null) {
                throw new InvalidArgumentException('Choose a valid college course, year level, and class day.');
            }
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end) || $end <= $start) {
                throw new InvalidArgumentException('Enter a valid start time and an end time later than the start time.');
            }
            if (strlen($room) > 50) {
                throw new InvalidArgumentException('Room or venue must not exceed 50 characters.');
            }

            $programQuery = $pdo->prepare(
                "SELECT program_id, program_code, program_name
                 FROM academic_programs
                 WHERE program_id = :program_id AND is_active = 1
                   AND program_code IN ('IT','CS','BSBA','HM')
                 LIMIT 1"
            );
            $programQuery->execute(['program_id'=>(int)$programId]);
            $program = $programQuery->fetch(PDO::FETCH_ASSOC);
            if (!$program) throw new InvalidArgumentException('Choose one of the four active CBIT college courses.');

            $gradeQuery = $pdo->prepare(
                'SELECT grade_level_id FROM grade_levels WHERE sort_order = :year_level AND sort_order BETWEEN 1 AND 4 LIMIT 1'
            );
            $gradeQuery->execute(['year_level'=>(int)$yearLevel]);
            $gradeLevelId = (int)$gradeQuery->fetchColumn();
            if ($gradeLevelId < 1) throw new RuntimeException('The four college year levels are not configured in the database.');

            $pdo->beginTransaction();

            // Reuse existing subject titles; create a subject record for new titles.
            $subjectQuery = $pdo->prepare('SELECT subject_id FROM subjects WHERE subject_name = :subject_name LIMIT 1');
            $subjectQuery->execute(['subject_name'=>$subjectName]);
            $subjectId = (int)($subjectQuery->fetchColumn() ?: 0);
            if ($subjectId < 1) {
                $createSubject = $pdo->prepare('INSERT INTO subjects (subject_code, subject_name) VALUES (:subject_code, :subject_name)');
                $createSubject->execute(['subject_code'=>'SUB-'.strtoupper(bin2hex(random_bytes(6))), 'subject_name'=>$subjectName]);
                $subjectId = (int)$pdo->lastInsertId();
            }

            // Resolve the standard roster for the selected course and year level.
            $sectionQuery = $pdo->prepare(
                "SELECT section_id FROM sections
                 WHERE program_id = :program_id AND grade_level_id = :grade_level_id
                   AND section_name LIKE '%Roster'
                 ORDER BY section_id LIMIT 1"
            );
            $sectionQuery->execute(['program_id'=>(int)$program['program_id'], 'grade_level_id'=>$gradeLevelId]);
            $sectionId = (int)($sectionQuery->fetchColumn() ?: 0);
            if ($sectionId < 1) {
                $sectionName = $program['program_code'].' - '.$yearLabels[(int)$yearLevel].' Roster';
                $createSection = $pdo->prepare('INSERT INTO sections (program_id, grade_level_id, section_name) VALUES (:program_id,:grade_level_id,:section_name)');
                $createSection->execute(['program_id'=>(int)$program['program_id'], 'grade_level_id'=>$gradeLevelId, 'section_name'=>$sectionName]);
                $sectionId = (int)$pdo->lastInsertId();
            }

            // Create or reactivate this instructor's subject/course/year assignment.
            $assignmentUpsert = $pdo->prepare(
                "INSERT INTO teacher_assignments (teacher_id,subject_id,section_id,assignment_status)
                 VALUES (:teacher_id,:subject_id,:section_id,'active')
                 ON DUPLICATE KEY UPDATE assignment_status='active'"
            );
            $assignmentUpsert->execute([
                'teacher_id'=>(int)$teacher['teacher_id'], 'subject_id'=>$subjectId, 'section_id'=>$sectionId,
            ]);
            $assignmentLookup = $pdo->prepare(
                'SELECT assignment_id FROM teacher_assignments WHERE teacher_id=:teacher_id AND subject_id=:subject_id AND section_id=:section_id LIMIT 1'
            );
            $assignmentLookup->execute([
                'teacher_id'=>(int)$teacher['teacher_id'], 'subject_id'=>$subjectId, 'section_id'=>$sectionId,
            ]);
            $assignmentId = (int)$assignmentLookup->fetchColumn();
            if ($assignmentId < 1) throw new RuntimeException('The class could not be linked to your instructor account.');

            // A teacher cannot be scheduled for overlapping classes on the same day.
            $overlap = $pdo->prepare(
                "SELECT COUNT(*) FROM schedules sch
                 INNER JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id
                 WHERE ta.teacher_id=:teacher_id AND ta.assignment_status='active'
                   AND sch.day_of_week=:day AND COALESCE(sch.is_cancelled,0)=0
                   AND sch.start_time < :new_end AND sch.end_time > :new_start"
            );
            $overlap->execute([
                'teacher_id'=>(int)$teacher['teacher_id'], 'day'=>(int)$day,
                'new_end'=>$end.':00', 'new_start'=>$start.':00',
            ]);
            if ((int)$overlap->fetchColumn() > 0) {
                throw new InvalidArgumentException('You already have another class during that time. Choose a different time.');
            }

            $className = substr($subjectName.' — '.$program['program_code'].' / '.$yearLabels[(int)$yearLevel], 0, 120);
            $insert = $pdo->prepare(
                'INSERT INTO schedules (assignment_id,class_name,day_of_week,start_time,end_time,room,is_cancelled)
                 VALUES (:assignment_id,:class_name,:day,:start_time,:end_time,:room,0)'
            );
            $insert->execute([
                'assignment_id'=>$assignmentId, 'class_name'=>$className, 'day'=>(int)$day,
                'start_time'=>$start.':00', 'end_time'=>$end.':00', 'room'=>$room !== '' ? $room : null,
            ]);
            $scheduleId = (int)$pdo->lastInsertId();
            $notified = notify_schedule_students($pdo, $scheduleId, 'created');
            $adminActivityWarning = '';
            try {
                $attendanceMode = $pdo->query(
                    'SELECT attendance_mode FROM school_settings WHERE setting_id = 1 LIMIT 1'
                )->fetchColumn();
                if ($attendanceMode === false) {
                    $setupNote = ' Campus settings are not saved, so attendance cannot start until School Settings are reviewed.';
                } elseif ($attendanceMode === 'daily') {
                    $setupNote = ' School Settings currently allow daily attendance only; enable per-subject or both to start scheduled classes.';
                } else {
                    $setupNote = ' The instructor can start attendance when class is ready.';
                }
                $instructorName = trim((string)$teacher['first_name'] . ' ' . (string)$teacher['last_name']);
                $activityMessage = $instructorName . ' scheduled ' . $className . ' — ' . $program['program_name'] . ' / ' . $yearLabels[(int)$yearLevel] . '.' . $setupNote;
                if (function_exists('mb_substr')) {
                    $activityMessage = mb_substr($activityMessage, 0, 500, 'UTF-8');
                } else {
                    $activityMessage = substr($activityMessage, 0, 500);
                }
                notify_admins_of_instructor_activity(
                    $pdo,
                    (int)$user['user_id'],
                    'schedule-created-' . $scheduleId,
                    'schedule_created',
                    'New instructor class scheduled',
                    $activityMessage,
                    $scheduleId
                );
            } catch (Throwable $activityError) {
                error_log('Instructor schedule admin notification error: ' . $activityError->getMessage());
                $adminActivityWarning = ' Administrator activity notification could not be saved; ask an administrator to review the database upgrade.';
            }
            $audit = $pdo->prepare(
                "INSERT INTO audit_logs (user_id,action,entity_type,entity_id,description,ip_address,user_agent)
                 VALUES (:uid,'TEACHER_SCHEDULE_CREATED','schedules',:eid,:description,:ip,:ua)"
            );
            $audit->execute([
                'uid'=>(int)$user['user_id'], 'eid'=>$scheduleId,
                'description'=>'Instructor created '.$subjectName.' for '.$program['program_name'].' ('.$yearLabels[(int)$yearLevel].'); student notifications sent: '.$notified,
                'ip'=>client_ip_address(), 'ua'=>user_agent_string(),
            ]);
            $pdo->commit();
            $success = 'Class schedule created. '.$notified.' enrolled student notification(s) sent.'.$adminActivityWarning;
        } elseif ($action === 'cancel_schedule') {
            $scheduleId = filter_var($_POST['schedule_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $reason = trim((string)($_POST['cancellation_reason'] ?? ''));
            if (!$scheduleId || mb_strlen($reason) < 10 || mb_strlen($reason) > 500) throw new InvalidArgumentException('Choose a schedule and enter a cancellation reason of 10–500 characters.');
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT sch.schedule_id,sch.class_name FROM schedules sch JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id WHERE sch.schedule_id=:sid AND ta.teacher_id=:tid AND ta.assignment_status='active' AND sch.is_cancelled=0 FOR UPDATE");
            $q->execute(['sid'=>(int)$scheduleId,'tid'=>(int)$teacher['teacher_id']]);
            $schedule = $q->fetch(PDO::FETCH_ASSOC);
            if (!$schedule) throw new RuntimeException('This schedule was not found in your active teaching assignments.');
            $open = $pdo->prepare("SELECT COUNT(*) FROM attendance_sessions WHERE schedule_id=:sid AND session_status='open'");
            $open->execute(['sid'=>(int)$scheduleId]);
            if ((int)$open->fetchColumn() > 0) throw new RuntimeException('Finalize the open attendance session before cancelling this schedule.');
            $u = $pdo->prepare('UPDATE schedules SET is_cancelled=1,active_slot_key=NULL,cancelled_at=NOW(),cancelled_by_user_id=:uid,cancellation_reason=:reason WHERE schedule_id=:sid AND is_cancelled=0');
            $u->execute(['uid'=>(int)$user['user_id'],'reason'=>$reason,'sid'=>(int)$scheduleId]);
            $msg = mb_substr('The class schedule "'.$schedule['class_name'].'" was cancelled by the instructor. Reason: '.$reason, 0, 500);
            $n = $pdo->prepare("UPDATE student_notifications SET title='Class schedule cancelled',message=:message,is_read=0,read_at=NULL,deleted_at=NULL WHERE related_schedule_id=:sid");
            $n->execute(['message'=>$msg,'sid'=>(int)$scheduleId]);
            $audit = $pdo->prepare("INSERT INTO audit_logs (user_id,action,entity_type,entity_id,description,ip_address,user_agent) VALUES (:uid,'TEACHER_SCHEDULE_CANCELLED','schedules',:eid,:description,:ip,:ua)");
            $audit->execute(['uid'=>(int)$user['user_id'],'eid'=>(int)$scheduleId,'description'=>'Cancelled schedule: '.$reason,'ip'=>client_ip_address(),'ua'=>user_agent_string()]);
            $pdo->commit();
            $success = 'Schedule cancelled. Students have been notified. Historical attendance records were preserved.';
        } elseif ($action === 'resolve_issue') {
            $issueId = filter_var($_POST['issue_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
            $responseText = trim((string)($_POST['instructor_response'] ?? ''));
            $newStatus = (string)($_POST['resolution'] ?? 'resolved');
            if (!$issueId || !in_array($newStatus, ['resolved','dismissed'], true) || mb_strlen($responseText) < 5 || mb_strlen($responseText) > 500) throw new InvalidArgumentException('Enter a response of 5–500 characters and choose a valid resolution.');
            $q = $pdo->prepare('SELECT issue_id FROM schedule_issue_reports WHERE issue_id=:iid AND teacher_id=:tid AND status IN (\'pending\',\'reviewed\') LIMIT 1');
            $q->execute(['iid'=>(int)$issueId,'tid'=>(int)$teacher['teacher_id']]);
            if (!$q->fetchColumn()) throw new RuntimeException('This issue report is not assigned to your classes or is already closed.');
            $u = $pdo->prepare('UPDATE schedule_issue_reports SET status=:status,instructor_response=:response,reviewed_by_user_id=:uid,reviewed_at=NOW() WHERE issue_id=:iid AND teacher_id=:tid');
            $u->execute(['status'=>$newStatus,'response'=>$responseText,'uid'=>(int)$user['user_id'],'iid'=>(int)$issueId,'tid'=>(int)$teacher['teacher_id']]);
            $audit = $pdo->prepare("INSERT INTO audit_logs (user_id,action,entity_type,entity_id,description,ip_address,user_agent) VALUES (:uid,'SCHEDULE_ISSUE_REVIEWED','schedule_issue_reports',:eid,:description,:ip,:ua)");
            $audit->execute(['uid'=>(int)$user['user_id'],'eid'=>(int)$issueId,'description'=>'Schedule issue '.$newStatus.': '.$responseText,'ip'=>client_ip_address(),'ua'=>user_agent_string()]);
            $success = 'Schedule issue report updated.';
        } else {
            throw new InvalidArgumentException('Unknown schedule action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Instructor schedule action error: '.$e->getMessage());
        $error = $e instanceof PDOException && $e->getCode()==='23000' ? 'A schedule already exists at that day and starting time. Edit the existing schedule or choose another time.' : (($e instanceof InvalidArgumentException || $e instanceof RuntimeException) ? $e->getMessage() : 'The schedule action could not be completed.');
    }
}

$programQuery = $pdo->query("SELECT program_id,program_code,program_name FROM academic_programs WHERE is_active=1 AND program_code IN ('IT','CS','BSBA','HM') ORDER BY FIELD(program_code,'IT','CS','BSBA','HM')");
$programs = $programQuery->fetchAll(PDO::FETCH_ASSOC);
$programSetupComplete = count(array_unique(array_column($programs, 'program_code'))) === 4;
$scheduleQuery=$pdo->prepare("SELECT sch.schedule_id,sch.class_name,sch.day_of_week,sch.start_time,sch.end_time,sch.room,ta.assignment_id,sub.subject_code,sub.subject_name,sec.section_name,p.program_code,p.program_name,gl.sort_order AS year_level_order FROM schedules sch JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id JOIN subjects sub ON sub.subject_id=ta.subject_id JOIN sections sec ON sec.section_id=ta.section_id JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id JOIN academic_programs p ON p.program_id=sec.program_id WHERE ta.teacher_id=:teacher_id AND ta.assignment_status='active' AND sch.is_cancelled=0 ORDER BY sch.day_of_week,sch.start_time");
$scheduleQuery->execute(['teacher_id'=>(int)$teacher['teacher_id']]);
$schedules=$scheduleQuery->fetchAll(PDO::FETCH_ASSOC);
$cancelledQuery=$pdo->prepare("SELECT sch.schedule_id,sch.class_name,sch.day_of_week,sch.start_time,sch.end_time,sch.cancellation_reason FROM schedules sch JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id WHERE ta.teacher_id=:teacher_id AND sch.is_cancelled=1 ORDER BY sch.cancelled_at DESC LIMIT 20");
$cancelledQuery->execute(['teacher_id'=>(int)$teacher['teacher_id']]);
$cancelledSchedules=$cancelledQuery->fetchAll(PDO::FETCH_ASSOC);
$issuesQuery=$pdo->prepare("SELECT sir.issue_id,sir.issue_type,sir.description,sir.status,sir.created_at,st.student_number,st.first_name,st.last_name,sch.class_name,sub.subject_name,sec.section_name FROM schedule_issue_reports sir JOIN schedules sch ON sch.schedule_id=sir.schedule_id JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id JOIN students st ON st.student_id=sir.student_id JOIN subjects sub ON sub.subject_id=ta.subject_id JOIN sections sec ON sec.section_id=ta.section_id WHERE sir.teacher_id=:teacher_id AND sir.status IN ('pending','reviewed') ORDER BY sir.created_at DESC LIMIT 50");
$issuesQuery->execute(['teacher_id'=>(int)$teacher['teacher_id']]);
$issueReports=$issuesQuery->fetchAll(PDO::FETCH_ASSOC);
$clockSettings=$pdo->query("SELECT timezone_name,attendance_mode FROM school_settings WHERE setting_id=1 LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$attendanceSettingsReady = isset($clockSettings['attendance_mode']);
$scheduledAttendanceEnabled = $attendanceSettingsReady && in_array((string)$clockSettings['attendance_mode'], ['per_subject', 'both'], true);
$attendanceSetupMessage = !$attendanceSettingsReady
    ? 'Attendance is paused until an administrator saves School Settings. Your class schedule is saved; Start Class will unlock after setup.'
    : ((string)$clockSettings['attendance_mode'] === 'daily'
        ? 'This school is set to daily attendance. An administrator must enable Per-subject or Both to start scheduled classes.'
        : '');
$schoolTimezone=new DateTimeZone((string)($clockSettings['timezone_name']??'Asia/Manila'));
$schoolNow=new DateTimeImmutable('now',$schoolTimezone);
$schoolDate=$schoolNow->format('Y-m-d');
$schoolNowText=$schoolNow->format('Y-m-d H:i:s');
attendance_finalize_expired_sessions($pdo, $schoolNow, (int)$teacher['teacher_id']);
$activeQuery=$pdo->prepare("SELECT ses.session_id,ses.schedule_id,ses.attendance_date,ses.session_expires_at,sch.class_name,sub.subject_code,sub.subject_name,sec.section_name,p.program_code,p.program_name,gl.sort_order AS year_level_order,COUNT(att.attendance_id) AS present_count FROM attendance_sessions ses JOIN schedules sch ON sch.schedule_id=ses.schedule_id JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id JOIN subjects sub ON sub.subject_id=ta.subject_id JOIN sections sec ON sec.section_id=ta.section_id JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id JOIN academic_programs p ON p.program_id=sec.program_id LEFT JOIN attendance att ON att.session_id=ses.session_id WHERE ses.teacher_id=:teacher_id AND ses.session_type='subject' AND ses.attendance_date=:attendance_date AND ses.session_status='open' AND ses.session_expires_at>:now_text AND sch.is_cancelled=0 GROUP BY ses.session_id,ses.schedule_id,ses.attendance_date,ses.session_expires_at,sch.class_name,sub.subject_code,sub.subject_name,sec.section_name,p.program_code,p.program_name,gl.sort_order ORDER BY ses.start_time DESC");
$activeQuery->execute(['teacher_id'=>(int)$teacher['teacher_id'],'attendance_date'=>$schoolDate,'now_text'=>$schoolNowText]);
$activeSessions=$activeQuery->fetchAll(PDO::FETCH_ASSOC);
$activeSessionsBySchedule=[];
foreach($activeSessions as $activeSession){$activeSessionsBySchedule[(int)$activeSession['schedule_id']]=$activeSession;}
$pageTitle='Class Schedules';
require __DIR__ . '/../includes/header.php';
?>
<div class="dashboard-heading mb-4"><span class="eyebrow">CLASS PLANNER</span><h1 class="h2 fw-bold mb-1">Class schedules & attendance</h1><p class="text-secondary mb-0">Manage schedules, review student reports, and monitor check-ins.</p></div>
<?php if($error):?><div class="alert alert-danger"><?=e($error)?></div><?php endif;?>
<?php if($attendanceSetupMessage !== ''): ?><div class="alert alert-warning attendance-setup-notice" role="status"><i class="bi bi-info-circle me-2" aria-hidden="true"></i><?= e($attendanceSetupMessage) ?></div><?php endif; ?>
<?php if($success):?><div class="alert alert-success"><?=e($success)?></div><?php endif;?>
<div id="class-start-result" aria-live="polite"></div>
<div class="row g-4 mb-4">
<div class="col-xl-4">
    <div class="card dashboard-tile"><div class="card-body">
        <h2 class="h5 fw-bold mb-3">Create Class Schedule</h2>
        <?php if (!$programSetupComplete): ?>
            <div class="alert alert-warning mb-0">The four CBIT college programs are not fully configured. Back up the database, then run the current fresh-install SQL or the instructor class setup migration.</div>
        <?php else: ?>
            <form method="post" class="vstack gap-3">
                <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
                <input type="hidden" name="action" value="create">
                <div>
                    <label class="form-label" for="subject_name">Subject</label>
                    <input class="form-control" id="subject_name" name="subject_name" maxlength="120" required autocomplete="off" value="<?=e($formValues['subject_name'])?>" placeholder="Enter subject title">
                    <div class="form-text">Enter the official subject name. Existing matching subjects will be reused.</div>
                </div>
                <div>
                    <label class="form-label" for="program_id">College Course</label>
                    <select class="form-select" id="program_id" name="program_id" required>
                        <option value="">Select College Course</option>
                        <?php foreach ($programs as $program): ?>
                            <option value="<?= (int)$program['program_id'] ?>" <?= $formValues['program_id'] === (string)$program['program_id'] ? 'selected' : '' ?>><?=e($program['program_name'])?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="college_year_level">College Year Level</label>
                    <select class="form-select" id="college_year_level" name="college_year_level" required>
                        <option value="">Select College Year Level</option>
                        <?php foreach ($yearLabels as $yearValue => $yearLabel): ?>
                            <option value="<?=$yearValue?>" <?= $formValues['college_year_level'] === (string)$yearValue ? 'selected' : '' ?>><?=e($yearLabel)?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="border-top pt-3">
                    <h3 class="h6 fw-bold mb-3">Schedule Details</h3>
                    <div class="mb-3"><label class="form-label" for="day_of_week">Class Day</label><select class="form-select" id="day_of_week" name="day_of_week" required><?php foreach ($days as $number => $dayName): ?><option value="<?=$number?>" <?= $formValues['day_of_week'] === (string)$number ? 'selected' : '' ?>><?=e($dayName)?></option><?php endforeach; ?></select></div>
                    <div class="row g-2"><div class="col-6"><label class="form-label" for="start_time">Start Time</label><input class="form-control" type="time" id="start_time" name="start_time" required value="<?=e($formValues['start_time'])?>"></div><div class="col-6"><label class="form-label" for="end_time">End Time</label><input class="form-control" type="time" id="end_time" name="end_time" required value="<?=e($formValues['end_time'])?>"></div></div>
                    <div class="mt-3"><label class="form-label" for="room">Room / Venue <span class="text-secondary fw-normal">(Optional)</span></label><input class="form-control" id="room" name="room" maxlength="50" value="<?=e($formValues['room'])?>" placeholder="e.g. Computer Laboratory 1"></div>
                </div>
                <button class="btn btn-primary w-100" type="submit"><i class="bi bi-calendar-check me-1"></i>Save Schedule &amp; Notify Students</button>
            </form>
            <p class="small text-secondary mt-3 mb-0">Saving creates or reuses the subject and links it to the selected college course/year roster. Enrolled students in that roster receive a notification.</p>
        <?php endif; ?>
    </div></div>
</div>
<div class="col-xl-8 teacher-weekly-schedule-column">
  <div class="card dashboard-tile"><div class="card-body">
    <h2 class="h5 fw-bold mb-1">My weekly schedule</h2>
    <p class="small text-secondary mb-3">Choose an attendance window from 1 to 30 minutes before clicking <strong>Start Class</strong>. The Start Class button is hidden while the countdown is running and returns when the window ends.</p>
    <div class="teacher-schedule-list">
      <?php foreach($schedules as $s): $activeForSchedule=$activeSessionsBySchedule[(int)$s['schedule_id']]??null; $activeExpiry=$activeForSchedule?(new DateTimeImmutable((string)$activeForSchedule['session_expires_at'],$schoolTimezone))->format(DateTimeInterface::ATOM):''; ?>
        <article class="teacher-schedule-card">
          <header class="schedule-card-header">
            <div>
              <span class="schedule-day"><?=e($days[(int)$s['day_of_week']]??'')?></span>
              <span class="schedule-time"><?=e(substr($s['start_time'],0,5).'–'.substr($s['end_time'],0,5))?></span>
            </div>
            <span class="schedule-room"><i class="bi bi-geo-alt"></i><?=e($s['room']?:'No room assigned')?></span>
          </header>
          <div class="schedule-card-grid">
            <div class="schedule-class-info">
              <span class="schedule-section-label">Class Session</span>
              <strong class="schedule-class-name"><?=e($s['class_name'])?></strong>
              <div class="schedule-subject"><?=e($s['subject_code'].' · '.$s['subject_name'])?></div>
              <div class="schedule-roster"><?=e($s['program_name'].' / '.($yearLabels[(int)$s['year_level_order']] ?? 'Year not set').' / '.$s['section_name'])?></div>
            </div>

            <div class="schedule-attendance-controls" data-schedule-id="<?=(int)$s['schedule_id']?>">
              <span class="schedule-section-label">Attendance</span>
              <label class="form-label schedule-control-label" for="attendance-duration-<?=(int)$s['schedule_id']?>">Attendance timer</label>
              <select class="form-select attendance-duration" id="attendance-duration-<?=(int)$s['schedule_id']?>" aria-label="Attendance duration for <?=e($s['class_name'])?>" <?=$activeForSchedule?'disabled':''?>>
                <?php for($durationOption=1;$durationOption<=30;$durationOption++):?><option value="<?=$durationOption?>" <?=$durationOption===20?'selected':''?>><?=$durationOption?> minute<?=$durationOption===1?'':'s'?></option><?php endfor;?>
              </select>
              <button type="button" class="btn btn-success start-attendance" <?=$activeForSchedule?'hidden':''?><?= $scheduledAttendanceEnabled ? '' : ' disabled' ?> data-attendance-allowed="<?= $scheduledAttendanceEnabled ? '1' : '0' ?>" title="<?= $scheduledAttendanceEnabled ? 'Start attendance for this class' : 'Scheduled attendance is unavailable until an administrator completes School Settings' ?>" data-duration-select-id="attendance-duration-<?=(int)$s['schedule_id']?>" data-schedule-id="<?=(int)$s['schedule_id']?>" data-class-name="<?=e($s['class_name'])?>" data-subject="<?=e($s['subject_name'])?>" data-course="<?=e($s['program_name'])?>" data-year-level="<?=e($yearLabels[(int)$s['year_level_order']] ?? 'Year not set')?>" data-section="<?=e($s['section_name'])?>"><i class="bi bi-play-fill"></i>Start Class</button>
              <div class="schedule-active-status <?=$activeForSchedule?'':'d-none'?>" <?=$activeForSchedule?'data-session-id="'.(int)$activeForSchedule['session_id'].'" data-expires-at="'.e($activeExpiry).'"':''?>>
                <div class="schedule-status-title"><span class="schedule-status-dot"></span>Attendance in progress</div>
                <span class="schedule-session-countdown">--:-- remaining</span>
              </div>
            </div>

            <form class="schedule-cancel-form" method="post"
                  data-confirm-title="Cancel this schedule?"
                  data-confirm-message="Cancel this schedule? Students will be notified. Historical attendance is preserved."
                  data-confirm-confirm-text="Cancel schedule"
                  data-confirm-cancel-text="Keep schedule"
                  data-confirm-tone="danger">
              <input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>">
              <input type="hidden" name="action" value="cancel_schedule">
              <input type="hidden" name="schedule_id" value="<?=(int)$s['schedule_id']?>">
              <span class="schedule-section-label">Schedule action</span>
              <label class="form-label schedule-control-label" for="cancel-reason-<?=(int)$s['schedule_id']?>">Cancellation reason</label>
              <input id="cancel-reason-<?=(int)$s['schedule_id']?>" type="text" class="form-control" name="cancellation_reason" minlength="10" maxlength="500" placeholder="Enter reason" required>
              <button class="btn btn-outline-danger cancel-schedule-button" type="submit"><i class="bi bi-x-circle"></i>Cancel schedule</button>
            </form>
          </div>
        </article>
      <?php endforeach;?>
      <?php if(!$schedules):?><div class="schedule-empty-state">No active schedules. Create your first class schedule.</div><?php endif;?>
    </div>
  </div></div>
</div>
<section id="schedule-issues" class="card dashboard-tile mb-4" aria-labelledby="schedule-issues-title">
  <div class="card-body">
    <h2 id="schedule-issues-title" class="h5 fw-bold mb-3">Student reports about class schedules</h2>
    <?php if ($issueReports): ?>
      <div class="d-grid gap-3">
        <?php foreach ($issueReports as $issue): ?>
          <div class="border rounded-3 p-3">
            <div class="d-flex justify-content-between flex-wrap gap-2">
              <strong><?= e($issue['class_name'] . ' · ' . $issue['subject_name']) ?></strong>
              <span class="badge text-bg-warning"><?= e(ucfirst($issue['status'])) ?></span>
            </div>
            <div class="small text-secondary">From <?= e($issue['first_name'] . ' ' . $issue['last_name'] . ' (' . $issue['student_number'] . ')') ?> · <?= e(str_replace('_', ' ', $issue['issue_type'])) ?></div>
            <p class="my-2"><?= e($issue['description']) ?></p>
            <form method="post" class="row g-2">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="resolve_issue">
              <input type="hidden" name="issue_id" value="<?= (int)$issue['issue_id'] ?>">
              <div class="col-md-8"><input class="form-control form-control-sm" name="instructor_response" minlength="5" maxlength="500" placeholder="Response to student" required></div>
              <div class="col-md-2"><select class="form-select form-select-sm" name="resolution"><option value="resolved">Resolve</option><option value="dismissed">Dismiss</option></select></div>
              <div class="col-md-2"><button class="btn btn-sm btn-success w-100" type="submit">Submit</button></div>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <p class="text-secondary small mb-0">There are no pending class schedule reports.</p>
    <?php endif; ?>
  </div>
</section>
<?php if($cancelledSchedules):?><div class="card dashboard-tile mb-4"><div class="card-body"><h2 class="h5 fw-bold mb-3">Cancelled schedules</h2><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Class</th><th>Day / time</th><th>Reason</th></tr></thead><tbody><?php foreach($cancelledSchedules as $s):?><tr><td><?=e($s['class_name'])?></td><td><?=e(($days[(int)$s['day_of_week']]??'').' '.substr($s['start_time'],0,5).'–'.substr($s['end_time'],0,5))?></td><td><?=e($s['cancellation_reason']??'—')?></td></tr><?php endforeach;?></tbody></table></div></div></div><?php endif;?>
<div id="teacher-attendance-toasts" class="toast-container position-fixed top-0 end-0 p-3" style="z-index:1080" aria-live="polite" aria-atomic="true"></div>
<div class="card dashboard-tile mb-4"><div class="card-body"><h2 class="h5 fw-bold mb-3">Live class attendance</h2><p class="small text-secondary">The countdown uses the duration selected beside Start Class (1–30 minutes). Students without an attendance record are automatically marked Absent when the timer reaches zero. Pending GPS review requests remain available for instructor review.</p><div id="live-sessions" class="row g-3"><?php foreach($activeSessions as $session): $sessionExpiry=(new DateTimeImmutable((string)$session['session_expires_at'],$schoolTimezone))->format(DateTimeInterface::ATOM);?><div class="col-lg-6"><div class="border rounded-3 p-3 live-session" data-session-id="<?=(int)$session['session_id']?>" data-expires-at="<?=e($sessionExpiry)?>"><div class="fw-bold"><?=e($session['class_name'])?></div><div class="small text-secondary"><?=e($session['subject_code'].' · '.$session['subject_name'].' — '.$session['program_name'].' / '.($yearLabels[(int)$session['year_level_order']] ?? 'Year not set').' / '.$session['section_name'])?></div><div class="mt-2 d-flex align-items-center gap-2 flex-wrap"><span class="badge text-bg-success live-count"><?= (int)$session['present_count']?> attendance records</span><span class="badge text-bg-warning session-countdown">--:-- remaining</span><button type="button" class="btn btn-sm btn-outline-danger close-attendance" data-session-id="<?=(int)$session['session_id']?>">Finalize now</button></div><div class="small mt-2 live-records" aria-live="polite">Loading attendance…</div></div></div><?php endforeach;?></div><?php if(!$activeSessions):?><div class="text-secondary small" id="no-live-sessions">No attendance session has been opened today.</div><?php endif;?></div></div>
<script>
(()=>{
 const csrf=<?=json_encode(csrf_token())?>;
 const startEndpoint=<?=json_encode(app_url('/api/teacher_schedule_attendance_start.php'))?>;
 const closeEndpoint=<?=json_encode(app_url('/api/teacher_session_close.php'))?>;
 const feedEndpoint=<?=json_encode(app_url('/api/teacher_session_attendance_feed.php'))?>;
 const expireEndpoint=<?=json_encode(app_url('/api/teacher_expire_attendance_sessions.php'))?>;
 const initialized=new Set();
 const lastSeen=new Map();
 const toastRegion=document.getElementById('teacher-attendance-toasts');
 const feedback=document.getElementById('class-start-result');
 const liveHost=document.getElementById('live-sessions');

 function showAlert(kind,message){
  if(!feedback)return;
  const alert=document.createElement('div');
  alert.className='alert alert-'+kind+' alert-dismissible fade show';
  alert.setAttribute('role','status');
  alert.textContent=message;
  feedback.replaceChildren(alert);
  window.scrollTo({top:0,behavior:'smooth'});
 }
 function showAttendanceToast(rec){
  if(!toastRegion)return;
  const toast=document.createElement('div');toast.className='toast show border-0 shadow mb-2';toast.setAttribute('role','status');
  const body=document.createElement('div');body.className='toast-body';
  const heading=document.createElement('div');heading.className='fw-bold text-success';heading.textContent='New student attendance';
  const detail=document.createElement('div');
  const proof=rec.verification_status==='verified'?'GPS verified':(rec.verification_status==='manual_override'?'Instructor-approved check-in':'Attendance recorded');
  detail.textContent=`${rec.student_name} (${rec.student_number}) marked ${rec.status.toUpperCase()} at ${rec.time_in}. ${proof}.`;
  body.append(heading,detail);toast.appendChild(body);toastRegion.appendChild(toast);window.setTimeout(()=>toast.remove(),7000);
 }
 function addLiveSessionCard(button,sessionId,expiresAt){
  if(!liveHost || liveHost.querySelector(`.live-session[data-session-id="${sessionId}"]`))return;
  document.getElementById('no-live-sessions')?.remove();
  const col=document.createElement('div');col.className='col-lg-6';
  const card=document.createElement('div');card.className='border rounded-3 p-3 live-session';card.dataset.sessionId=String(sessionId);card.dataset.expiresAt=expiresAt||'';
  const title=document.createElement('div');title.className='fw-bold';title.textContent=button.dataset.className||'Class attendance';
  const details=document.createElement('div');details.className='small text-secondary';
  details.textContent=[button.dataset.subject,button.dataset.course,button.dataset.yearLevel,button.dataset.section].filter(Boolean).join(' — ');
  const actions=document.createElement('div');actions.className='mt-2 d-flex align-items-center gap-2 flex-wrap';
  const count=document.createElement('span');count.className='badge text-bg-success live-count';count.textContent='0 attendance records';
  const countdown=document.createElement('span');countdown.className='badge text-bg-warning session-countdown';countdown.textContent='--:-- remaining';
  const finalize=document.createElement('button');finalize.type='button';finalize.className='btn btn-sm btn-outline-danger close-attendance';finalize.dataset.sessionId=String(sessionId);finalize.textContent='Finalize now';
  actions.append(count,countdown,finalize);
  const records=document.createElement('div');records.className='small mt-2 live-records';records.setAttribute('aria-live','polite');records.textContent='Attendance is open. Waiting for students to check in…';
  card.append(title,details,actions,records);col.appendChild(card);liveHost.prepend(col);
 }
 function restoreScheduleStartControl(sessionId){
  const activeStatus=document.querySelector('.schedule-active-status[data-session-id="'+Number(sessionId)+'"]');
  if(!activeStatus)return;
  const controls=activeStatus.closest('.schedule-attendance-controls');
  activeStatus.classList.add('d-none');
  delete activeStatus.dataset.sessionId;
  delete activeStatus.dataset.expiresAt;
  const select=controls?.querySelector('.attendance-duration');if(select)select.disabled=false;
  const startButton=controls?.querySelector('.start-attendance');
  if(startButton){startButton.hidden=false;startButton.disabled=startButton.dataset.attendanceAllowed==='0';startButton.innerHTML='<i class="bi bi-play-fill me-1"></i>Start Class';}
 }
 function updateScheduleCountdowns(){
  const now=Date.now();
  for(const status of document.querySelectorAll('.schedule-active-status[data-expires-at]')){
   const timer=status.querySelector('.schedule-session-countdown');
   const expiry=Date.parse(status.dataset.expiresAt||'');
   if(!timer||!Number.isFinite(expiry))continue;
   const seconds=Math.max(0,Math.ceil((expiry-now)/1000));
   const minutes=String(Math.floor(seconds/60)).padStart(2,'0');
   const remainder=String(seconds%60).padStart(2,'0');
   timer.textContent=seconds>0?`${minutes}:${remainder} remaining`:'Time is up · finalizing attendance…';
   timer.className='badge '+(seconds>0?'text-bg-warning':'text-bg-danger')+' schedule-session-countdown';
  }
 }
 async function readJsonResponse(response){
  const raw=await response.text();
  try{return JSON.parse(raw);}catch(_){throw new Error('The server returned an unreadable response (HTTP '+response.status+'). Check the XAMPP Apache/PHP error log.');}
 }
 document.addEventListener('click',async(event)=>{
  const button=event.target.closest('.start-attendance');
  if(!button)return;
  if(button.disabled)return;
  const original=button.innerHTML;
  button.disabled=true;
  button.innerHTML='<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Starting class…';
  try{
   const response=await fetch(startEndpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-Requested-With':'XMLHttpRequest'},body:JSON.stringify({csrf_token:csrf,schedule_id:Number(button.dataset.scheduleId),duration_minutes:Number(document.getElementById(button.dataset.durationSelectId)?.value||20)})});
   const result=await readJsonResponse(response);
   if(!response.ok||!result.success){const diagnostic=result.diagnostic?' Technical detail: '+result.diagnostic:'';throw Object.assign(new Error((result.message||'Could not open attendance.')+diagnostic),{status:response.status});}
   const durationSelect=document.getElementById(button.dataset.durationSelectId);
   const controls=button.closest('.schedule-attendance-controls');
   const activeStatus=controls?.querySelector('.schedule-active-status');
   button.hidden=true;
   button.disabled=false;
   if(durationSelect){durationSelect.disabled=true;durationSelect.value=String(result.duration_minutes||durationSelect.value||20);}
   if(activeStatus){
    activeStatus.classList.remove('d-none');
    activeStatus.dataset.sessionId=String(result.session_id);
    activeStatus.dataset.expiresAt=result.expires_at||'';
    const timer=activeStatus.querySelector('.schedule-session-countdown');if(timer){timer.textContent='--:-- remaining';timer.className='badge text-bg-warning schedule-session-countdown';}
   }
   addLiveSessionCard(button,Number(result.session_id),result.expires_at);
   updateCountdowns();
   initialized.add(Number(result.session_id));
   lastSeen.set(Number(result.session_id),0);
   showAlert('success',(result.message||'Class started. Attendance is now open.')+' Students can now press Mark Me Present in their notifications.');
   await poll();
  }catch(error){
   showAlert(error.status===409?'warning':'danger',error.message||'Start Class could not be completed.');
   button.disabled=false;button.innerHTML=original;
   const durationSelect=document.getElementById(button.dataset.durationSelectId);if(durationSelect)durationSelect.disabled=false;
  }
 });
 document.addEventListener('click',async(event)=>{
  const button=event.target.closest('.close-attendance');
  if(!button)return;
  if (!await window.CampusPulseDialog.confirm('Finalize this attendance and mark students without a submission as Absent?', {title: 'Finalize attendance?', confirmText: 'Finalize attendance', cancelText: 'Keep attendance open', tone: 'warning'})) return;
  button.disabled=true;
  try{
   const response=await fetch(closeEndpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({csrf_token:csrf,session_id:Number(button.dataset.sessionId)})});
   const result=await readJsonResponse(response);
   if(!response.ok||!result.success)throw new Error(result.message||'Could not finalize attendance.');
   showAlert('success',result.message||'Attendance finalized. Students without an approved attendance record were marked absent.');
   window.setTimeout(()=>location.reload(),1200);
  }catch(error){showAlert('danger',error.message);button.disabled=false;}
 });
 let expiryRequestInFlight=false;
 async function expireOverdueSessions(){
  if(expiryRequestInFlight)return;
  expiryRequestInFlight=true;
  try{
   const response=await fetch(expireEndpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({csrf_token:csrf})});
   const result=await readJsonResponse(response);
   if(!response.ok||!result.success)return;
   for(const expired of (result.expired_sessions||[])){
    const sessionId=Number(expired.session_id);
    const card=liveHost?.querySelector(`.live-session[data-session-id="${sessionId}"]`);
    if(card){
     const countdown=card.querySelector('.session-countdown');
     if(countdown){countdown.className='badge text-bg-secondary session-countdown';countdown.dataset.closed='1';countdown.textContent='Window closed · '+Number(expired.absent_count||0)+' marked Absent';}
     card.querySelector('.close-attendance')?.remove();
     card.classList.add('border-secondary');
     const note=document.createElement('div');note.className='small text-secondary mt-2';note.textContent='The attendance check-in window has ended. Pending location requests can still be reviewed.';
     card.appendChild(note);
    }
    restoreScheduleStartControl(sessionId);
    showAlert('warning','Attendance window ended. '+Number(expired.absent_count||0)+' student(s) without a check-in were marked Absent. Start Class is available again.');
   }
  }catch(error){/* The server retries the expiry sweep on the next poll. */}
  finally{expiryRequestInFlight=false;}
 }
 function updateCountdowns(){
  const now=Date.now();
  for(const card of document.querySelectorAll('.live-session[data-expires-at]')){
   const countdown=card.querySelector('.session-countdown');
   if(!countdown||countdown.dataset.closed==='1')continue;
   const expiry=Date.parse(card.dataset.expiresAt||'');
   if(!Number.isFinite(expiry))continue;
   const seconds=Math.max(0,Math.ceil((expiry-now)/1000));
   const minutes=String(Math.floor(seconds/60)).padStart(2,'0');
   const remainder=String(seconds%60).padStart(2,'0');
   countdown.textContent=seconds>0?`${minutes}:${remainder} remaining`:'Time is up · marking absentees…';
   if(seconds===0)countdown.className='badge text-bg-danger session-countdown';
  }
 }

 async function poll(){
  await expireOverdueSessions();
  for(const card of document.querySelectorAll('.live-session')){
   const sessionId=Number(card.dataset.sessionId);
   try{
    const afterId=lastSeen.get(sessionId)||0;
    const response=await fetch(feedEndpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({csrf_token:csrf,session_id:sessionId,after_id:afterId})});
    const data=await readJsonResponse(response);
    if(!response.ok||!data.success)continue;
    card.querySelector('.live-count').textContent=`${data.total_count} attendance record(s)`;
    const target=card.querySelector('.live-records');target.replaceChildren();
    if(!data.records.length){target.textContent='Waiting for students to mark present…';}
    else{
     const table=document.createElement('table');table.className='table table-sm mb-0';const body=document.createElement('tbody');
     for(const rec of data.records){const row=document.createElement('tr');
      for(const value of [rec.student_name,rec.student_number,rec.time_in,rec.status.toUpperCase()]){const cell=document.createElement('td');cell.textContent=value;row.appendChild(cell);}
      const proof=document.createElement('td');const verified=rec.verification_status==='verified';proof.textContent=verified?'GPS verified':(rec.verification_status==='manual_override'?'Instructor override':'Recorded');proof.className='small '+(verified?'text-success':'text-secondary');
      if(verified&&rec.location_accuracy_m!==null)proof.textContent+=' · ±'+Math.round(Number(rec.location_accuracy_m))+' m';
      row.appendChild(proof);body.appendChild(row);
     }
     table.appendChild(body);target.appendChild(table);
    }
    if(initialized.has(sessionId)){for(const rec of (data.new_records||[])){if(['present','late'].includes(String(rec.status).toLowerCase()))showAttendanceToast(rec);}}
    initialized.add(sessionId);lastSeen.set(sessionId,Math.max(afterId,Number(data.latest_attendance_id||0)));
   }catch(error){/* Retry at the next poll; visible Start Class result remains on screen. */}
  }
 }
 updateCountdowns();updateScheduleCountdowns();window.setInterval(updateCountdowns,250);window.setInterval(updateScheduleCountdowns,250);
 poll();window.setInterval(poll,4000);
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
