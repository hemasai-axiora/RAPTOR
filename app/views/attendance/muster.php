<?php
include __DIR__ . '/_hr_tabs.php';
include __DIR__ . '/_flash.php';
require __DIR__ . '/_cell.php';
$exportQuery = http_build_query(array_filter($filters) + ['month' => $month]);
?>
<div class="att-card mb-4">
    <form method="GET" class="row g-3 align-items-end">
        <input type="hidden" name="route" value="attendance/muster">
        <div class="col-6 col-md-2"><label class="att-label" for="m-month">Month</label><input type="month" name="month" id="m-month" value="<?php echo $h($month); ?>" class="form-control"></div>
        <?php include __DIR__ . '/_people_filters.php'; ?>
        <div class="col-12 d-flex flex-wrap gap-2">
            <button class="btn btn-primary fw-semibold"><i class="fa-solid fa-filter me-1"></i>Apply</button>
            <?php foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $f => $l): ?><a class="btn btn-outline-success fw-semibold" href="index.php?route=attendance/export/muster&amp;format=<?php echo $f . '&amp;' . $h($exportQuery); ?>"><?php echo $l; ?></a><?php endforeach; ?>
        </div>
    </form>
</div>

<div class="att-card mb-4">
    <div class="att-section-head"><h5><i class="fa-solid fa-table-cells me-2"></i>Attendance Muster — <?php echo date('F Y', strtotime($month . '-01')); ?></h5><span class="badge bg-secondary"><?php echo count($users); ?> employees</span></div>
    <?php if ($locked): ?><div class="alert alert-info py-2">Payroll for this month is approved, so attendance is read-only.</div><?php endif; ?>
    <div class="attm-legend mb-3">
        <?php foreach (AttendanceManagement::STATUS_CODES as $code => [, $label]): ?><span><span class="attm-code is-<?php echo $code; ?>"><?php echo $code; ?></span> <?php echo $label; ?></span><?php endforeach; ?>
        <?php foreach ($leave_codes as $label => $code): if ($code === 'LOP') { continue; } ?><span><span class="attm-code is-leave"><?php echo $h($code); ?></span> <?php echo $h($label); ?></span><?php endforeach; ?>
        <span><span class="attm-code is-P is-late">P</span> Late</span><span><span class="attm-code is-P is-early">P</span> Early logout</span>
    </div>
    <?php if (!$users): ?><p class="attm-help mb-0">No employees match these filters.</p><?php else: ?>
    <div class="attm-scroll">
        <table class="attm-matrix">
            <thead><tr><th class="attm-person">Employee</th>
                <?php foreach ($muster['dates'] as $d): ?><th class="<?php echo $d === date('Y-m-d') ? 'is-today' : ''; ?>"><?php echo date('j', strtotime($d)); ?><span class="attm-sub"><?php echo substr(date('D', strtotime($d)), 0, 2); ?></span></th><?php endforeach; ?>
                <th>Present</th><th>Leave</th><th>LOP</th><th>Late</th><th>Early</th><th>OT</th><th>Hours</th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): $uid = (int) $u->user_id; $s = $muster['summary'][$uid]; ?>
                <tr><td class="attm-person" title="<?php echo $h($u->employee_name); ?>"><strong><?php echo $h($u->employee_name); ?></strong><span class="attm-sub"><?php echo $h($u->department ?: $u->team_name ?: '—'); ?></span></td>
                <?php foreach ($muster['cells'][$uid] as $d => $c): ?><td><button type="button" class="attm-cell" aria-label="<?php echo $h($u->employee_name . ', ' . date('d M', strtotime($d)) . ': ' . ($c['label'] ?: 'not marked')); ?>" <?php echo $dayData($u, $d, $c); ?>><?php echo $chip($c); ?></button></td><?php endforeach; ?>
                <td><?php echo $fmtDays($s['present_days']); ?></td><td><?php echo $fmtDays($s['paid_leave_days']); ?></td>
                <td class="<?php echo $s['lop_days'] > 0 ? 'att-lop' : ''; ?>" title="<?php echo $s['deduction_lop_days'] > 0 ? $fmtDays($s['deduction_lop_days']) . ' from late / early deductions' : ''; ?>"><?php echo $fmtDays($s['lop_days']); ?></td>
                <td><?php echo (int) $s['late_count']; ?></td><td><?php echo (int) $s['early_logout_count']; ?></td><td><?php echo $fmtMin($s['overtime_minutes']); ?></td><td><?php echo $fmtMin($s['worked_minutes']); ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<div class="att-card">
    <div class="att-section-head"><h5><i class="fa-solid fa-clock-rotate-left me-2"></i>Correction history</h5></div>
    <?php if (!$corrections): ?><p class="attm-help mb-0">No corrections this month.</p><?php else: ?>
    <div class="table-responsive"><table class="table att-table mb-0">
        <thead><tr><th>Changed</th><th>By</th><th>Employee</th><th>Date</th><th>From</th><th>To</th><th>Reason</th></tr></thead>
        <tbody><?php foreach ($corrections as $c): $status = fn($j) => ucwords(str_replace('_', ' ', json_decode($j ?? 'null', true)['status'] ?? 'unmarked')); ?>
            <tr><td class="text-nowrap"><?php echo formatToLocalTime($c->changed_at, 'd M Y, h:i A'); ?></td><td><?php echo $h($c->changed_by_name ?? 'System'); ?></td><td><?php echo $h($c->employee_name); ?></td>
            <td class="text-nowrap"><?php echo date('d M Y', strtotime($c->work_date)); ?></td><td><?php echo $h($status($c->before_json)); ?></td><td><?php echo $h($status($c->after_json)); ?></td><td><?php echo $h($c->reason); ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/_day_modal.php'; ?>
<script src="<?php echo URLROOT; ?>/assets/js/attendance-management.js?v=1.0.0"></script>
