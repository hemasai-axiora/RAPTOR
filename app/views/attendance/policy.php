<?php
include __DIR__ . '/_hr_tabs.php';
include __DIR__ . '/_flash.php';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$tiers = array_pad($policy['late_tiers'], max(4, count($policy['late_tiers']) + 1), ['count' => '', 'days' => '']);
$order = array_merge($policy['deduct_order'], array_diff($leave_types, $policy['deduct_order']));
?>
<form method="POST" action="index.php?route=attendance/policy" class="att-card">
    <input type="hidden" name="csrf_token" value="<?php echo $h($_SESSION['csrf_token'] ?? ''); ?>">
    <div class="att-section-head"><h5>When deductions apply</h5></div>
    <div class="row g-3 mb-4"><div class="col-md-4"><label class="att-label" for="p-from">First month with deductions</label><input type="month" name="effective_from" id="p-from" value="<?php echo $h($policy['effective_from']); ?>" class="form-control"></div>
        <div class="col-md-8 attm-help align-self-end">Leave this empty to count late logins and early logouts without deducting anything. Saving recalculates every month from here whose payroll is not approved.</div></div>

    <div class="att-section-head"><h5>Late login</h5></div>
    <p class="attm-help">Each row is the <strong>total</strong> deduction for the month once that count is reached, not an extra one. With 2 = half day and 4 = full day, two or three late logins cost half a day and four cost one day in total. Regularized late logins are not counted.</p>
    <div class="row g-3 mb-4"><?php foreach ($tiers as $i => $t): ?><div class="col-6 col-md-3"><div class="input-group">
        <input type="number" min="1" max="31" name="tier_count[]" value="<?php echo $h($t['count']); ?>" class="form-control" placeholder="Count" aria-label="Late logins, rule <?php echo $i + 1; ?>"><span class="input-group-text">late =</span>
        <input type="number" min="0" max="31" step="0.5" name="tier_days[]" value="<?php echo $h($t['days']); ?>" class="form-control" placeholder="Days" aria-label="Days deducted, rule <?php echo $i + 1; ?>"></div></div><?php endforeach; ?></div>

    <div class="att-section-head"><h5>Early logout</h5></div>
    <div class="row g-3 mb-4">
        <div class="col-md-4"><label class="att-label" for="p-ea">Allowed per month</label><input type="number" min="0" max="31" name="early_allowed" id="p-ea" value="<?php echo (int) $policy['early_allowed']; ?>" class="form-control"></div>
        <div class="col-md-4"><label class="att-label" for="p-em">Longest allowed (minutes)</label><input type="number" min="0" max="600" name="early_max_minutes" id="p-em" value="<?php echo (int) $policy['early_max_minutes']; ?>" class="form-control"></div>
        <div class="col-md-4"><label class="att-label" for="p-ed">Deduction for each one beyond that</label><select name="early_excess_days" id="p-ed" class="form-select"><?php foreach (['0' => 'None', '0.5' => 'Half day', '1' => 'Full day'] as $v => $l): ?><option value="<?php echo $v; ?>" <?php echo (float) $policy['early_excess_days'] === (float) $v ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
    </div>

    <div class="att-section-head"><h5>Where deductions come from</h5></div>
    <p class="attm-help">Leave is used in this order. Anything left over becomes loss of pay. Choose “None” everywhere to always use loss of pay.</p>
    <div class="row g-3 mb-4"><?php for ($i = 0; $i < min(4, count($order)); $i++): ?><div class="col-6 col-md-3"><label class="att-label" for="p-o<?php echo $i; ?>"><?php echo ['First', 'Second', 'Third', 'Fourth'][$i]; ?></label>
        <select name="deduct_order[]" id="p-o<?php echo $i; ?>" class="form-select"><option value="">None</option><?php foreach ($leave_types as $l): ?><option <?php echo ($policy['deduct_order'][$i] ?? '') === $l ? 'selected' : ''; ?>><?php echo $h($l); ?></option><?php endforeach; ?></select></div><?php endfor; ?></div>

    <div class="att-section-head"><h5>Working hours and overtime</h5></div>
    <div class="row g-3 mb-4">
        <div class="col-md-4"><label class="att-label" for="p-ob">Overtime is measured on</label><select name="ot_basis" id="p-ob" class="form-select"><option value="elapsed">Login to logout, including breaks</option><option value="net" <?php echo $policy['ot_basis'] === 'net' ? 'selected' : ''; ?>>Working time, excluding breaks</option></select></div>
        <div class="col-md-4"><label class="att-label" for="p-oa">Overtime approval</label><select name="ot_approval" id="p-oa" class="form-select"><option value="0">Counted automatically</option><option value="1" <?php echo $policy['ot_approval'] ? 'selected' : ''; ?>>Needs manager or HR approval</option></select></div>
        <div class="col-md-4"><label class="att-label" for="p-sh">Below the shift's minimum hours</label><select name="short_hours_action" id="p-sh" class="form-select"><option value="none">Report only</option><option value="half_day" <?php echo $policy['short_hours_action'] === 'half_day' ? 'selected' : ''; ?>>Mark as half day</option></select></div>
        <div class="col-12 attm-help">Minimum, maximum and break times are set on each shift in <a href="index.php?route=roster/index&amp;tab=shifts">Shift Roster</a>.</div>
    </div>
    <button class="btn btn-primary fw-semibold"><i class="fa-solid fa-floppy-disk me-1"></i>Save policy</button>
</form>
