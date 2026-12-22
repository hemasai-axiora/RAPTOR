<?php
include __DIR__ . '/_hr_tabs.php';
include __DIR__ . '/_flash.php';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$fmtMin = fn($m) => intdiv((int) $m, 60) . 'h ' . str_pad((string) ((int) $m % 60), 2, '0', STR_PAD_LEFT) . 'm';
$q = $h(http_build_query(array_filter($filters) + ['month' => $month]));
$canDecide = fn(int $uid) => $uid !== (int) $_SESSION['user_id'] && ($approve_scope === null || in_array($uid, $approve_scope, true));
?>
<div class="att-card mb-4"><form method="GET" class="row g-3 align-items-end">
    <input type="hidden" name="route" value="attendance/overtime">
    <div class="col-6 col-md-2"><label class="att-label" for="o-month">Month</label><input type="month" name="month" id="o-month" value="<?php echo $h($month); ?>" class="form-control"></div>
    <?php include __DIR__ . '/_people_filters.php'; ?>
    <div class="col-12"><button class="btn btn-primary fw-semibold"><i class="fa-solid fa-filter me-1"></i>Apply</button></div>
</form></div>
<div class="row g-4 mb-4">
<?php foreach (['employee' => ['By employee', $by_employee], 'team' => ['By team', $by_team]] as $group => [$title, $list]): ?>
    <div class="col-lg-6"><div class="att-card h-100">
        <div class="att-section-head"><h5><?php echo $title; ?></h5><span><?php foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $f => $l): ?><a class="btn btn-outline-success btn-sm ms-1" href="index.php?route=attendance/export/overtime&amp;group=<?php echo "{$group}&amp;format={$f}&amp;{$q}"; ?>"><?php echo $l; ?></a><?php endforeach; ?></span></div>
        <?php if (!$list): ?><p class="attm-help mb-0">No overtime this month.</p><?php else: ?>
        <div class="table-responsive"><table class="table att-table mb-0"><thead><tr><th><?php echo ucfirst($group); ?></th><th class="att-num">Days</th><th class="att-num">Approved</th><th class="att-num">Pending</th></tr></thead>
            <tbody><?php foreach ($list as $r): ?><tr><td><?php echo $h($r['name']); ?></td><td class="att-num"><?php echo $r['days']; ?></td><td class="att-num"><?php echo $fmtMin($r['approved']); ?></td><td class="att-num"><?php echo $fmtMin($r['pending']); ?></td></tr><?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </div></div>
<?php endforeach; ?>
</div>
<div class="att-card">
    <div class="att-section-head"><h5>Overtime days</h5></div>
    <?php if (!$rows): ?><p class="attm-help mb-0">No overtime this month.</p><?php else: ?>
    <div class="table-responsive"><table class="table att-table mb-0">
        <thead><tr><th>Employee</th><th>Date</th><th>Login</th><th>Logout</th><th>Elapsed</th><th>Break</th><th>Worked</th><th>Overtime</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($rows as $r): ?><tr><td><?php echo $h($r->employee_name); ?><span class="attm-sub"><?php echo $h($r->team_name); ?></span></td><td class="text-nowrap"><?php echo date('D, d M', strtotime($r->work_date)); ?></td>
            <td><?php echo date('h:i A', strtotime($r->login_at)); ?></td><td><?php echo date('h:i A', strtotime($r->logout_at)); ?></td><td><?php echo $fmtMin($r->elapsed_minutes); ?></td><td><?php echo $fmtMin($r->break_minutes); ?></td><td><?php echo $fmtMin($r->worked_minutes); ?></td><td><strong><?php echo $fmtMin($r->overtime_minutes); ?></strong></td>
            <td><?php if ($r->ot_status === 'pending' && $canDecide((int) $r->user_id)): ?>
                <form method="POST" action="index.php?route=attendance/decideOvertime/<?php echo (int) $r->attendance_id; ?>" class="d-flex gap-1">
                    <input type="hidden" name="csrf_token" value="<?php echo $h($_SESSION['csrf_token'] ?? ''); ?>"><input type="hidden" name="back" value="<?php echo $h(http_build_query($_GET)); ?>">
                    <button name="decision" value="approve" class="btn btn-success btn-sm">Approve</button><button name="decision" value="reject" class="btn btn-outline-danger btn-sm">Reject</button></form>
            <?php else: echo ucfirst($h($r->ot_status)); endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
    <?php endif; ?>
</div>
