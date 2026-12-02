<?php
// Requires: $correctionRecord, $correctionHistory, $correctionActionPath, $correctionListPath, $correctionError, $correctionSuccess
?>
<div class="mb-4">
    <span class="eyebrow">ATTENDANCE CONTROL</span>
    <h1 class="h2 fw-bold mb-1">Review attendance record</h1>
    <p class="text-secondary mb-0">Correct the status only when there is a legitimate reason. Every change is recorded with your account and timestamp.</p>
</div>
<?php if ($correctionSuccess !== ''): ?><div class="alert alert-success"><?= e($correctionSuccess) ?></div><?php endif; ?>
<?php if ($correctionError !== ''): ?><div class="alert alert-danger"><?= e($correctionError) ?></div><?php endif; ?>
<?php if (!$correctionRecord): ?>
    <div class="alert alert-danger">The attendance record was not found or you do not have permission to access it.</div>
    <a class="btn btn-outline-secondary" href="<?= e(app_url($correctionListPath)) ?>">Back to attendance corrections</a>
<?php else: ?>
    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card dashboard-tile h-100"><div class="card-body">
                <h2 class="h5 fw-bold mb-3">Attendance details</h2>
                <dl class="row mb-0">
                    <dt class="col-5">Student</dt><dd class="col-7"><?= e(trim($correctionRecord['first_name'] . ' ' . ($correctionRecord['middle_name'] ?? '') . ' ' . $correctionRecord['last_name'])) ?></dd>
                    <dt class="col-5">Student ID</dt><dd class="col-7"><?= e($correctionRecord['student_number']) ?></dd>
                    <dt class="col-5">Date</dt><dd class="col-7"><?= e(date('M j, Y', strtotime((string)$correctionRecord['attendance_date']))) ?></dd>
                    <dt class="col-5">College program</dt><dd class="col-7"><?= e($correctionRecord['program_name'] ?? '—') ?><div class="small text-secondary"><?= e(($correctionRecord['program_code'] ?? '—') . ' / ' . ($correctionRecord['section_name'] ?? '—')) ?></div></dd>
                    <dt class="col-5">Subject</dt><dd class="col-7"><?= e($correctionRecord['subject_name']) ?></dd>
                    <dt class="col-5">Instructor</dt><dd class="col-7"><?= e($correctionRecord['teacher_name']) ?></dd>
                    <dt class="col-5">Time-in</dt><dd class="col-7"><?= $correctionRecord['time_in'] ? e(date('g:i A', strtotime($correctionRecord['time_in']))) : 'Not recorded' ?></dd>
                    <dt class="col-5">Current status</dt><dd class="col-7"><span class="badge text-bg-<?= ['present'=>'success','late'=>'warning','absent'=>'danger','excused'=>'secondary'][$correctionRecord['status']] ?? 'light' ?>"><?= e(ucfirst($correctionRecord['status'])) ?></span></dd>
                    <dt class="col-5">Verification</dt><dd class="col-7"><?= e(str_replace('_', ' ', $correctionRecord['verification_status'])) ?></dd>
                </dl>
            </div></div>
        </div>
        <div class="col-lg-7">
            <div class="card dashboard-tile mb-4"><div class="card-body">
                <h2 class="h5 fw-bold mb-3">Correct attendance status</h2>
                <form method="post" action="<?= e(app_url($correctionActionPath . '?attendance_id=' . (int)$correctionRecord['attendance_id'])) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <div class="mb-3"><label class="form-label" for="new_status">New status</label><select class="form-select" id="new_status" name="new_status" required><?php foreach (['present','late','absent','excused'] as $status): ?><option value="<?= e($status) ?>" <?= $correctionRecord['status'] === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
                    <div class="mb-3"><label class="form-label" for="reason">Reason for correction</label><textarea class="form-control" id="reason" name="reason" rows="4" minlength="10" maxlength="500" required placeholder="Explain why this attendance status needs to be corrected."></textarea><div class="form-text">Required: 10–500 characters. The reason will be retained in the correction history.</div></div>
                    <div class="alert alert-warning small">This action changes the current attendance status and creates a permanent correction-history entry. It does not rewrite the original time-in or GPS data.</div>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-save me-1"></i>Save correction</button>
                    <a class="btn btn-outline-secondary" href="<?= e(app_url($correctionListPath)) ?>">Back</a>
                </form>
            </div></div>
            <div class="card dashboard-tile"><div class="card-body">
                <h2 class="h5 fw-bold mb-3">Correction history</h2>
                <?php if (!$correctionHistory): ?><p class="text-secondary mb-0">No corrections have been made to this record.</p><?php else: ?>
                    <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Changed</th><th>By</th><th>Change</th><th>Reason</th></tr></thead><tbody>
                    <?php foreach ($correctionHistory as $item): ?><tr><td class="text-nowrap"><?= e(date('M j, Y g:i A', strtotime($item['created_at']))) ?></td><td><?= e($item['username']) ?><div class="small text-secondary"><?= e($item['role'] === 'teacher' ? 'Instructor' : ucfirst($item['role'])) ?></div></td><td><?= e(ucfirst($item['previous_status'])) ?> → <strong><?= e(ucfirst($item['new_status'])) ?></strong></td><td><?= e($item['reason']) ?></td></tr><?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            </div></div>
        </div>
    </div>
<?php endif; ?>
