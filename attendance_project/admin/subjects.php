<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
$user = require_role('admin');
require_once __DIR__ . '/../includes/admin_helpers.php';
admin_guard_post('/admin/subjects.php');
$pdo=db(); $errorMessage=''; $editId=admin_positive_int($_GET['edit']??null);
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        $action=admin_post_value('action',20);
        if($action==='save'){
            $id=admin_positive_int($_POST['subject_id']??null); $code=admin_post_value('subject_code',30); $name=admin_post_value('subject_name',120);
            if($code===''||$name==='') throw new InvalidArgumentException('Subject code and subject name are required.');
            if($id){$q=$pdo->prepare('UPDATE subjects SET subject_code=:code,subject_name=:name WHERE subject_id=:id');$q->execute(['code'=>$code,'name'=>$name,'id'=>$id]);admin_audit((int)$user['user_id'],'SUBJECT_UPDATED','subjects',$id,'Updated subject '.$code.' - '.$name.'.');}
            else{$q=$pdo->prepare('INSERT INTO subjects (subject_code,subject_name) VALUES (:code,:name)');$q->execute(['code'=>$code,'name'=>$name]);$id=(int)$pdo->lastInsertId();admin_audit((int)$user['user_id'],'SUBJECT_CREATED','subjects',$id,'Created subject '.$code.' - '.$name.'.');}
            admin_redirect('/admin/subjects.php','success','Subject saved successfully.');
        }
        if($action==='delete'){$id=admin_positive_int($_POST['subject_id']??null);if(!$id)throw new InvalidArgumentException('Invalid subject.');$q=$pdo->prepare('DELETE FROM subjects WHERE subject_id=:id');$q->execute(['id'=>$id]);admin_audit((int)$user['user_id'],'SUBJECT_DELETED','subjects',$id,'Deleted unused subject.');admin_redirect('/admin/subjects.php','success','Subject deleted.');}
        throw new InvalidArgumentException('Unsupported action.');
    }catch(Throwable $exception){error_log('Subject management error: '.$exception->getMessage());$errorMessage=$exception instanceof InvalidArgumentException?$exception->getMessage():'Could not save or delete the subject. Its code or name may already exist, or assignments still reference it.';}
}
$edit=null;if($editId){$q=$pdo->prepare('SELECT * FROM subjects WHERE subject_id=:id');$q->execute(['id'=>$editId]);$edit=$q->fetch()?:null;}
$rows=$pdo->query('SELECT s.subject_id,s.subject_code,s.subject_name,COUNT(ta.assignment_id) AS assignment_count FROM subjects s LEFT JOIN teacher_assignments ta ON ta.subject_id=s.subject_id GROUP BY s.subject_id,s.subject_code,s.subject_name ORDER BY s.subject_name')->fetchAll();
$pageTitle='Subjects';require __DIR__.'/../includes/header.php';$adminActive='subjects';require __DIR__.'/../includes/admin_nav.php';
?>
<div class="mb-4"><span class="eyebrow">ACADEMIC STRUCTURE</span><h1 class="h2 fw-bold mb-1">Subjects</h1><p class="text-secondary mb-0">Maintain the subjects that can be assigned to instructors and sections.</p></div>
<?=admin_flash_html()?><?php if($errorMessage!==''):?><div class="alert alert-danger"><?=e($errorMessage)?></div><?php endif;?>
<div class="row g-4"><div class="col-lg-4"><div class="card dashboard-tile"><div class="card-body"><h2 class="h5 fw-bold mb-3"><?=$edit?'Edit subject':'Add subject'?></h2><form method="post"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="save"><?php if($edit):?><input type="hidden" name="subject_id" value="<?=(int)$edit['subject_id']?>"><?php endif;?>
<div class="mb-3"><label class="form-label" for="subject_code">Subject code</label><input class="form-control" id="subject_code" name="subject_code" maxlength="30" required value="<?=e($edit['subject_code']??'')?>" autocomplete="off"></div>
<div class="mb-3"><label class="form-label" for="subject_name">Subject name</label><input class="form-control" id="subject_name" name="subject_name" maxlength="120" required value="<?=e($edit['subject_name']??'')?>" autocomplete="off"></div>
<button class="btn btn-primary w-100">Save subject</button><?php if($edit):?><a class="btn btn-outline-secondary w-100 mt-2" href="<?=e(app_url('/admin/subjects.php'))?>">Cancel</a><?php endif;?></form></div></div></div>
<div class="col-lg-8"><div class="card dashboard-tile"><div class="card-body"><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Subject code</th><th>Subject name</th><th>Assignments</th><th></th></tr></thead><tbody><?php foreach($rows as $row):?><tr><td><span class="badge text-bg-light"><?=e($row['subject_code'])?></span></td><td class="fw-semibold"><?=e($row['subject_name'])?></td><td><?=(int)$row['assignment_count']?></td><td class="text-end text-nowrap"><a class="btn btn-sm btn-outline-primary" href="<?=e(app_url('/admin/subjects.php?edit='.(int)$row['subject_id']))?>">Edit</a> <form method="post" class="d-inline"
 data-confirm-title="Delete this subject?"
 data-confirm-message="Delete this subject? It cannot be deleted while assignments reference it."
 data-confirm-confirm-text="Delete subject"
 data-confirm-tone="danger"><input type="hidden" name="csrf_token" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="subject_id" value="<?=(int)$row['subject_id']?>"><button class="btn btn-sm btn-outline-danger">Delete</button></form></td></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="4" class="text-center text-secondary">No subjects configured.</td></tr><?php endif;?></tbody></table></div></div></div></div></div>
<?php require __DIR__.'/../includes/footer.php';?>
