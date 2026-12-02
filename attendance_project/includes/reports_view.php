<?php
/** Shared HTML for attendance reports. Expected variables: $reportRole, $filters, $filterError, $summary, $rows, $moreRows, $programs, $sections, $subjects, $teachers, $pageTitle. */
$isAdminReport = ($reportRole ?? 'admin') === 'admin';
$reportPath = $isAdminReport ? '/admin/reports.php' : '/teacher/reports.php';
$reportNavKey = 'reports';
?>
<style>
@media print {
    .navbar, .admin-nav-wrap, .student-nav-wrap, .no-print, footer { display: none !important; }
    body { background: #fff !important; }
    .container { max-width: 100% !important; width: 100% !important; }
    .card { border: 1px solid #bbb !important; box-shadow: none !important; break-inside: avoid; }
    a { color: #000 !important; text-decoration: none !important; }
}
</style>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <span class="eyebrow">ATTENDANCE ANALYTICS</span>
        <h1 class="h2 fw-bold mb-1">Attendance reports</h1>
        <p class="text-secondary mb-0"><?= $isAdminReport ? 'School-wide records and performance summaries.' : 'Attendance reports limited to your assigned classes.' ?></p>
    </div>
    <div class="d-flex gap-2 no-print">
        <button class="btn btn-outline-secondary" type="button" onclick="window.print()"><i class="bi bi-file-earmark-pdf me-1"></i>Print / Save PDF</button>
        <a class="btn btn-primary" href="<?= e(app_url($reportPath . '?' . http_build_query(array_merge($filters, ['format' => 'csv']))) ) ?>"><i class="bi bi-filetype-csv me-1"></i>Export CSV</a>
    </div>
</div>
<?php if (!empty($filterError)): ?>
    <div class="alert alert-danger"><?= e($filterError) ?></div>
<?php endif; ?>
<div class="card dashboard-tile mb-4 no-print"><div class="card-body">
    <form method="get" action="<?= e(app_url($reportPath)) ?>" class="row g-3 align-items-end">
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="from">From</label><input class="form-control" type="date" id="from" name="from" value="<?= e($filters['from']) ?>"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="to">To</label><input class="form-control" type="date" id="to" name="to" value="<?= e($filters['to']) ?>"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="session_type">Attendance mode</label><select class="form-select" id="session_type" name="session_type"><option value="">All modes</option><?php if ($isAdminReport): ?><option value="daily" <?= $filters['session_type'] === 'daily' ? 'selected' : '' ?>>Daily</option><?php endif; ?><option value="subject" <?= $filters['session_type'] === 'subject' ? 'selected' : '' ?>>Per subject</option></select></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option><?php foreach (['present','late','absent','absent_excused','excused'] as $statusOption): ?><option value="<?= e($statusOption) ?>" <?= $filters['status'] === $statusOption ? 'selected' : '' ?>><?= e($statusOption === 'absent_excused' ? 'Absent - Excused' : ucfirst($statusOption)) ?></option><?php endforeach; ?></select></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="program_id">College program</label><select class="form-select" id="program_id" name="program_id"><option value="0">All programs</option><?php foreach ($programs as $program): ?><option value="<?= (int)$program['program_id'] ?>" <?= $filters['program_id'] === (int)$program['program_id'] ? 'selected' : '' ?>><?= e($program['program_code'] . ' — ' . $program['program_name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="section_id">Course and year level</label><select class="form-select" id="section_id" name="section_id"><option value="0">All courses and year levels</option><?php foreach ($sections as $section): ?><option value="<?= (int)$section['section_id'] ?>" <?= $filters['section_id'] === (int)$section['section_id'] ? 'selected' : '' ?>><?= e($section['program_name'] . ' / ' . $section['grade_name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label" for="subject_id">Subject</label><select class="form-select" id="subject_id" name="subject_id"><option value="0">All subjects</option><?php foreach ($subjects as $subject): ?><option value="<?= (int)$subject['subject_id'] ?>" <?= $filters['subject_id'] === (int)$subject['subject_id'] ? 'selected' : '' ?>><?= e($subject['subject_code'] . ' · ' . $subject['subject_name']) ?></option><?php endforeach; ?></select></div>
        <?php if ($isAdminReport): ?><div class="col-sm-6 col-lg-3"><label class="form-label" for="teacher_id">Instructor</label><select class="form-select" id="teacher_id" name="teacher_id"><option value="0">All instructors</option><?php foreach ($teachers as $teacherOption): ?><option value="<?= (int)$teacherOption['teacher_id'] ?>" <?= $filters['teacher_id'] === (int)$teacherOption['teacher_id'] ? 'selected' : '' ?>><?= e($teacherOption['teacher_name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit"><i class="bi bi-funnel me-1"></i>Apply filters</button><a class="btn btn-outline-secondary" href="<?= e(app_url($reportPath)) ?>">Reset</a></div>
    </form>
</div></div>
<div class="row g-3 mb-4">
    <?php
    $tiles = [
        ['Total records', $summary['total'], 'bi-clipboard-data', 'primary'],
        ['Present', $summary['present'], 'bi-check-circle', 'success'],
        ['Late', $summary['late'], 'bi-clock', 'warning'],
        ['Absent', $summary['absent'], 'bi-x-circle', 'danger'],
        ['Excused', $summary['excused'], 'bi-emoji-neutral', 'secondary'],
    ];
    foreach ($tiles as [$label, $value, $icon, $color]):
    ?>
    <div class="col-6 col-md"><div class="card dashboard-tile h-100"><div class="card-body"><div class="small text-secondary fw-semibold"><?= e($label) ?></div><div class="h2 fw-bold mb-0 mt-2"><?= number_format((int)$value) ?></div><i class="bi <?= e($icon) ?> text-<?= e($color) ?>"></i></div></div></div>
    <?php endforeach; ?>
</div>
<div class="card dashboard-tile mb-4"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center gap-3"><div><div class="small text-secondary fw-semibold">ATTENDANCE RATE</div><div class="display-6 fw-bold"><?= number_format((float)$summary['percentage'], 1) ?>%</div></div><div class="text-end small text-secondary">(Present + Late) ÷ (Present + Late + Absent)<br>Excused records are excluded.</div></div>
    <div class="progress mt-3" role="progressbar" aria-label="Attendance percentage" aria-valuenow="<?= (int)$summary['percentage'] ?>" aria-valuemin="0" aria-valuemax="100" style="height: 10px"><div class="progress-bar" style="width: <?= min(100, max(0, (float)$summary['percentage'])) ?>%"></div></div>
</div></div>
<div class="card dashboard-tile"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><div><h2 class="h5 fw-bold mb-1">Attendance records</h2><p class="small text-secondary mb-0">Filtered college attendance records are used for both CSV export and print/PDF output.</p></div><span class="badge text-bg-light">Showing <?= number_format(count($rows)) ?> records</span></div>
    <?php if (!$rows): ?><div class="alert alert-info mb-0">No attendance records match these filters. Try a wider date range or remove some filters.</div>
    <?php else: ?><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Student ID</th><th>Student name</th><th>Course and year level</th><th>Subject</th><th>Instructor</th><th>Date</th><th>Time-in</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($rows as $row): ?><tr>
            <td class="text-nowrap"><?= e($row['student_number']) ?></td>
            <td><?= e($row['student_name']) ?></td>
            <td><?= e((string)($row['program_name'] ?? '—')) ?><div class="small text-secondary"><?= e($row['year_level_name'] ?? 'Year level not set') ?></div></td>
            <td><span class="small"><?= e($row['subject_name']) ?></span><br><span class="text-secondary small"><?= e(strtoupper($row['session_type'])) ?></span></td>
            <td><?= e($row['teacher_name']) ?></td>
            <td class="text-nowrap"><?= e($row['attendance_date']) ?></td>
            <td class="text-nowrap"><?= e($row['time_in'] ?? '—') ?></td>
            <td><span class="badge text-bg-<?= e(report_status_badge((string)$row['status'])) ?>"><?= e($row['status'] === 'absent_excused' ? 'Absent - Excused' : ucfirst($row['status'])) ?></span></td>
        </tr><?php endforeach; ?></tbody></table></div>
        <?php if ($moreRows): ?><div class="alert alert-warning small mt-3 mb-0">Only the first 500 matching records are shown on this page. CSV export includes all matching records.</div><?php endif; ?>
    <?php endif; ?>
</div></div>
