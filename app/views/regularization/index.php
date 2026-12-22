<link href="<?php echo URLROOT; ?>/assets/css/attendance-report.css?v=1.0.1" rel="stylesheet">
<link href="<?php echo URLROOT; ?>/assets/css/attendance-management.css?v=1.0.2" rel="stylesheet">
<?php
include APPROOT . '/views/attendance/_flash.php';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$csrf = '<input type="hidden" name="csrf_token" value="' . $h($_SESSION['csrf_token'] ?? '') . '">';
$late = count(array_filter($days, fn($d) => $d->is_late && !$d->late_waived));
$early = count(array_filter($days, fn($d) => $d->is_early_logout));
$deducted = array_sum(array_map(fn($d) => (float) $d->days, $deductions));
$lop = array_sum(array_map(fn($d) => (float) $d->lop_days, $deductions));
?>
<div class="att-card mb-4"><form method="GET" class="row g-3 align-items-end"><input type="hidden" name="route" value="regularization/index">
    <div class="col-8 col-md-3"><label class="att-label" for="r-month">Month</label><input type="month" name="month" id="r-month" value="<?php echo $h($month); ?>" class="form-control"></div><div class="col-4 col-md-2"><button class="btn btn-primary w-100">Show</button></div></form></div>
<div class="row g-3 mb-4"><?php foreach ([['Late logins', $late], ['Early logouts used', $early . ' of ' . (int) $policy['early_allowed']], ['Days deducted', $deducted], ['Of which loss of pay', $lop]] as [$l, $v]): ?><div class="col-6 col-md-3"><div class="att-tile"><div class="att-tile-label"><?php echo $l; ?></div><div class="att-tile-value"><?php echo $h($v); ?></div></div></div><?php endforeach; ?></div>
<div class="att-card mb-4"><div class="att-section-head"><h5>Late logins and early logouts</h5></div>
    <?php if (!$days): ?><p class="attm-help mb-0">None this month.</p><?php else: ?><div class="table-responsive"><table class="table att-table mb-0"><thead><tr><th>Date</th><th>Shift</th><th>Login</th><th>Logout</th><th>Late</th><th>Early</th></tr></thead><tbody><?php foreach ($days as $d): ?><tr><td><?php echo date('D, d M Y', strtotime($d->work_date)); ?></td><td><?php echo $h($d->shift_name ?? '—'); ?></td><td><?php echo date('h:i A', strtotime($d->login_at)); ?></td><td><?php echo $d->logout_at ? date('h:i A', strtotime($d->logout_at)) : '—'; ?></td><td><?php echo $d->is_late ? (int) $d->late_minutes . ' min' . ($d->late_waived ? ' (regularized)' : '') : '—'; ?></td><td><?php echo $d->is_early_logout ? (int) $d->early_minutes . ' min' . ($d->early_waived ? ' (approved)' : '') : '—'; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<div class="att-card mb-4"><div class="att-section-head"><h5>New request</h5></div>
    <form method="POST" action="index.php?route=regularization/submit" enctype="multipart/form-data" class="row g-3"><?php echo $csrf; ?>
        <div class="col-md-3"><label class="att-label" for="r-type">Type</label><select name="type" id="r-type" class="form-select" data-attm-toggle><option value="late_login">Regularize a late login</option><option value="early_logout">Early logout</option></select></div>
        <div class="col-md-3"><label class="att-label" for="r-date">Date</label><input type="date" name="work_date" id="r-date" value="<?php echo date('Y-m-d'); ?>" class="form-control" required></div>
        <div class="col-md-3" data-attm-when="type" data-value="early_logout"><label class="att-label" for="r-min">Minutes early</label><input type="number" name="minutes" id="r-min" min="1" max="600" value="60" class="form-control"></div>
        <div class="col-md-3"><label class="att-label" for="r-doc">Document (optional)</label><input type="file" name="supporting_doc" id="r-doc" accept=".pdf,.png,.jpg,.jpeg" class="form-control"></div>
        <div class="col-12"><label class="att-label" for="r-reason">Reason</label><textarea name="reason" id="r-reason" rows="2" class="form-control" required></textarea></div>
        <div class="col-12"><button class="btn btn-primary fw-semibold">Submit request</button> <span class="attm-help">Allowed each month: <?php echo (int) $policy["early_allowed"]; ?> early logout(s) of up to <?php echo (int) $policy["early_max_minutes"]; ?> minutes. Requests go to your manager, then HR.</span></div></form></div>
<div class="att-card"><div class="att-section-head"><h5>My requests</h5></div><?php $list = $requests; $mode = 'own'; include __DIR__ . '/_request_rows.php'; ?></div>
<script src="<?php echo URLROOT; ?>/assets/js/attendance-management.js?v=1.0.0"></script>
