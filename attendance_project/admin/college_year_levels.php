<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');
$rows=db()->query("SELECT gl.grade_level_id,gl.grade_name,gl.sort_order,
    (SELECT COUNT(*) FROM students st INNER JOIN academic_programs ap ON ap.program_id=st.program_id AND ap.is_active=1 WHERE st.enrollment_status='enrolled' AND st.college_year_level=gl.sort_order) AS enrolled_students,
    (SELECT COUNT(*) FROM sections sec INNER JOIN academic_programs ap ON ap.program_id=sec.program_id AND ap.is_active=1 WHERE sec.grade_level_id=gl.grade_level_id AND sec.section_name LIKE '%Roster%') AS course_year_groups
    FROM grade_levels gl WHERE gl.sort_order BETWEEN 1 AND 4 ORDER BY gl.sort_order")->fetchAll();
$pageTitle='College Year Levels';require __DIR__.'/../includes/header.php';
?>
<div class="dashboard-heading mb-4"><span class="eyebrow">ACADEMIC ORGANIZATION</span><h1 class="h2 fw-bold mb-1">College year levels</h1><p class="text-secondary mb-0">Students are grouped by their selected college course and year level.</p></div>
<div class="row g-3"><?php foreach([1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'] as $level=>$label):$row=null;foreach($rows as $item){if((int)$item['sort_order']===$level){$row=$item;break;}}?><div class="col-sm-6 col-xl-3"><div class="card dashboard-tile h-100"><div class="card-body"><span class="eyebrow">COLLEGE LEVEL <?= $level ?></span><h2 class="h4 fw-bold mt-2"><?=e($label)?></h2><div class="display-6 fw-bold"><?=number_format((int)($row['enrolled_students']??0))?></div><div class="small text-secondary">Enrolled students</div><div class="small text-secondary mt-2"><?=number_format((int)($row['course_year_groups']??0))?> course/year groups</div></div></div></div><?php endforeach;?></div>
<div class="alert alert-info mt-4">Courses are organized into 1st Year through 4th Year for each active degree program. Legacy school-grade records remain hidden from the college interface.</div>
<?php require __DIR__.'/../includes/footer.php';?>
