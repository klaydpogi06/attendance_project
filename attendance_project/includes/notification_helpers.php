<?php
/** Notify active, enrolled students when a schedule is created or updated. */
declare(strict_types=1);
function notify_schedule_students(PDO $pdo, int $scheduleId, string $event = 'created'): int
{
    $q=$pdo->prepare("SELECT sch.schedule_id,sch.class_name,sch.day_of_week,sch.start_time,sch.end_time,sch.room,sub.subject_name,p.program_code,p.program_name,gl.sort_order AS year_level_order
      FROM schedules sch JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id JOIN subjects sub ON sub.subject_id=ta.subject_id
      JOIN sections sec ON sec.section_id=ta.section_id JOIN academic_programs p ON p.program_id=sec.program_id JOIN grade_levels gl ON gl.grade_level_id=sec.grade_level_id
      WHERE sch.schedule_id=:id AND COALESCE(sch.is_cancelled,0)=0 LIMIT 1");
    $q->execute(['id'=>$scheduleId]); $schedule=$q->fetch(PDO::FETCH_ASSOC); if(!$schedule)return 0;
    $days=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
    $day=$days[(int)$schedule['day_of_week']]??'Scheduled day';
    $time=date('g:i A',strtotime($schedule['start_time'])).'–'.date('g:i A',strtotime($schedule['end_time']));
    $room=$schedule['room']?' Room: '.$schedule['room'].'.':'';
    $title = match ($event) {
        'updated' => 'Class schedule updated',
        'attendance_opened' => 'Attendance is now open — mark present',
        default => 'New class schedule posted',
    };
    $className=trim((string)($schedule['class_name']??'')); if($className===''){$className=(string)$schedule['subject_name'];}
    $yearLabels = [1=>'First Year',2=>'Second Year',3=>'Third Year',4=>'Fourth Year'];
    $yearLabel = $yearLabels[(int)$schedule['year_level_order']] ?? 'Year level not set';
    $classDetails = $className.' — '.$schedule['subject_name'].' ('.$schedule['program_name'].', '.$yearLabel.')';
    if ($event === 'attendance_opened') {
        $message = $classDetails.' is now OPEN for attendance. Sign in to your student portal, open this notification, and press Mark Present now.'.$room;
    } else {
        $message = $classDetails.' is scheduled every '.$day.' from '.$time.'.'.$room.' Sign in to your student portal when the instructor opens attendance and press Mark Present.';
    }
    $r=$pdo->prepare("SELECT DISTINCT u.user_id FROM schedules sch JOIN teacher_assignments ta ON ta.assignment_id=sch.assignment_id
      JOIN student_section_enrollments en ON en.section_id=ta.section_id AND en.active_student_id=en.student_id
        AND en.start_date<=CURRENT_DATE AND (en.end_date IS NULL OR en.end_date>=CURRENT_DATE)
      JOIN students st ON st.student_id=en.student_id AND st.enrollment_status='enrolled'
      JOIN users u ON u.user_id=st.user_id AND u.account_status='active' WHERE sch.schedule_id=:id AND COALESCE(sch.is_cancelled,0)=0");
    $r->execute(['id'=>$scheduleId]);
    $ins=$pdo->prepare("INSERT INTO student_notifications (user_id,notification_type,title,message,related_schedule_id,is_read,created_at)
      VALUES (:user_id,'schedule',:title,:message,:schedule_id,0,NOW())
      ON DUPLICATE KEY UPDATE title=VALUES(title),message=VALUES(message),is_read=0,read_at=NULL,deleted_at=NULL,created_at=NOW()");
    $count=0; foreach($r->fetchAll(PDO::FETCH_COLUMN) as $userId){$ins->execute(['user_id'=>(int)$userId,'title'=>$title,'message'=>$message,'schedule_id'=>$scheduleId]);$count++;}
    return $count;
}
