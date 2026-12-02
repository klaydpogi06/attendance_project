<?php
// Requires: $correctionRows, $correctionBasePath, $correctionRoleLabel, $correctionFilters
?>
<div class="mb-4">
    <span class="eyebrow">ATTENDANCE CONTROL</span>
    <h1 class="h2 fw-bold mb-1">Attendance corrections</h1>
    <p class="text-secondary mb-0"><?= e($correctionRoleLabel) ?> can correct an existing attendance record. Every change requires a reason and is permanently added to the correction history.</p>
</div>
<?php if ($flash = get_flash()): ?>
    <div class="alert alert-<?= e(in_array($flash['type'] ?? '', ['success','danger','warning','info'], true) ? $flash['type'] : 'info') ?>"><?= e((string)($flash['message'] ?? '')) ?></div>
<?php endif; ?>
<div class="card dashboard-tile mb-4"><div class="card-body">
    <form method="get" class="row g-3 align-items-end">
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="from">From</label><input class="form-control" type="date" id="from" name="from" value="<?= e($correctionFilters['from']) ?>"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="to">To</label><input class="form-control" type="date" id="to" name="to" value="<?= e($correctionFilters['to']) ?>"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option><?php foreach (['present','late','absent','excused'] as $status): ?><option value="<?= e($status) ?>" <?= $correctionFilters['status'] === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option><?php endforeach; ?></select></div>
        <div class="col-sm-6 col-lg-3 d-grid"><button class="btn btn-primary">Apply filters</button></div>
    </form>
    <?php if ($correctionFilters['error'] !== ''): ?><div class="alert alert-danger mt-3 mb-0"><?= e($correctionFilters['error']) ?></div><?php endif; ?>
</div></div>
<div class="card dashboard-tile"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3"><h2 class="h5 fw-bold mb-0">Attendance records</h2><span class="small text-secondary">Showing up to 250 records</span></div>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Date</th><th>Student</th><th>Class / subject</th><th>Status</th><th>Verification</th><th>Action</th></tr></thead><tbody>
    <?php if (!$correctionRows): ?><tr><td colspan="6" class="text-center text-secondary py-4">No attendance records match these filters.</td></tr><?php endif; ?>
    <?php foreach ($correctionRows as $row): ?>
        <tr>
            <td class="text-nowrap"><?= e(date('M j, Y', strtotime((string)$row['attendance_date']))) ?><div class="small text-secondary">Session #<?= (int)$row['session_id'] ?></div></td>
            <td><?= e(trim($row['first_name'] . ' ' . ($row['middle_name'] ?? '') . ' ' . $row['last_name'])) ?><div class="small text-secondary"><?= e($row['student_number']) ?></div></td>
            <td><?= e($row['subject_code'] . ' · ' . $row['subject_name']) ?><div class="small text-secondary"><?= e(($row['program_code'] ?? 'No program') . ' / ' . ($row['section_name'] ?? 'No roster')) ?><div class="small text-secondary"><?= e($row['program_name'] ?? '') ?></div></div></td>
            <td><span class="badge text-bg-<?= ['present'=>'success','late'=>'warning','absent'=>'danger','excused'=>'secondary'][$row['status']] ?? 'light' ?>"><?= e(ucfirst($row['status'])) ?></span></td>
            <td><span class="small"><?= e(str_replace('_', ' ', (string)$row['verification_status'])) ?></span></td>
            <td><a class="btn btn-sm btn-outline-primary" href="<?= e(app_url($correctionBasePath . '?attendance_id=' . (int)$row['attendance_id'])) ?>">Review / correct</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div></div>
