<?php
include APPROOT . '/views/attendance/_hr_tabs.php';
include APPROOT . '/views/attendance/_flash.php';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$csrf = '<input type="hidden" name="csrf_token" value="' . $h($_SESSION['csrf_token'] ?? '') . '">';
$back = fn(string $t) => '<input type="hidden" name="back" value="route=roster/index&amp;tab=' . $t . '">';
$dayNames = [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$offLabel = fn($csv) => $csv === null ? 'Organisation default' : (implode(', ', array_map(fn($d) => $dayNames[$d], RosterMap::parseDays($csv))) ?: 'None');
$active = array_filter($shifts, fn($s) => $s->active);
$shiftOptions = function () use ($active, $h) { foreach ($active as $s) { echo '<option value="' . (int) $s->shift_id . '">' . $h($s->name . ' ' . substr($s->start_time, 0, 5) . '–' . substr($s->end_time, 0, 5)) . '</option>'; } };
$picker = function (string $id) use ($options, $h) { ?>
    <div class="col-md-6"><label class="att-label" for="<?php echo $id; ?>-team">Whole team</label>
        <select name="team_id" id="<?php echo $id; ?>-team" class="form-select mb-2"><option value="">—</option><?php foreach ($options['teams'] as $tid => $n): ?><option value="<?php echo (int) $tid; ?>"><?php echo $h($n); ?></option><?php endforeach; ?></select>
        <label class="att-label" for="<?php echo $id; ?>-q">Or pick employees</label>
        <input type="search" id="<?php echo $id; ?>-q" class="form-control form-control-sm mb-2" placeholder="Search" data-attm-search="#<?php echo $id; ?>-list label">
        <div class="attm-check-list" id="<?php echo $id; ?>-list"><?php foreach ($options['employees'] as $e): if ((int) $e->user_id === (int) $_SESSION['user_id']) { continue; } ?>
            <label class="d-block"><input type="checkbox" class="form-check-input me-2" name="user_ids[]" value="<?php echo (int) $e->user_id; ?>"><?php echo $h($e->employee_name); ?> <span class="attm-help"><?php echo $h($e->team_name ?: $e->department); ?></span></label><?php endforeach; ?></div></div>
<?php };
$tabs = ['assign' => 'Assign shifts', 'shifts' => 'Shifts'] + ($is_hr ? ['holidays' => 'Holidays'] : []);
?>
<div class="att-tabs"><?php foreach ($tabs as $k => $l): ?><a class="att-tab <?php echo $tab === $k ? 'active' : ''; ?>" href="index.php?route=roster/index&amp;tab=<?php echo $k; ?>"><?php echo $l; ?></a><?php endforeach; ?></div>

<?php if ($tab === 'assign'): ?>
<div class="att-card mb-4">
    <div class="att-section-head"><h5>Assign a shift</h5></div>
    <form method="POST" action="index.php?route=roster/assign" class="row g-3">
        <?php echo $csrf . $back('assign'); $picker('as'); ?>
        <div class="col-md-6"><div class="row g-3">
            <div class="col-6"><label class="att-label" for="as-mode">Type</label><select name="mode" id="as-mode" class="form-select" data-attm-toggle><option value="fixed">Fixed shift</option><option value="rotate">Rotating shifts</option></select></div>
            <div class="col-6" data-attm-when="mode" data-value="rotate"><label class="att-label" for="as-weeks">Weeks on each shift</label><input type="number" name="weeks" id="as-weeks" min="1" max="12" value="1" class="form-control"></div>
            <div class="col-12"><label class="att-label" for="as-s1">Shift</label><select name="shift_ids[]" id="as-s1" class="form-select"><?php $shiftOptions(); ?></select></div>
            <?php foreach ([2, 3] as $n): ?><div class="col-12" data-attm-when="mode" data-value="rotate"><label class="att-label" for="as-s<?php echo $n; ?>">Then<?php echo $n === 3 ? ' (optional)' : ''; ?></label><select name="shift_ids[]" id="as-s<?php echo $n; ?>" class="form-select"><option value="">—</option><?php $shiftOptions(); ?></select></div><?php endforeach; ?>
            <div class="col-6"><label class="att-label" for="as-from">From</label><input type="date" name="from" id="as-from" value="<?php echo date('Y-m-d'); ?>" <?php echo $is_hr ? '' : 'min="' . date('Y-m-d') . '"'; ?> class="form-control" required></div>
            <div class="col-6"><label class="att-label" for="as-to">To (blank = ongoing)</label><input type="date" name="to" id="as-to" class="form-control"></div>
            <div class="col-12"><label class="att-label" for="as-reason">Reason</label><input type="text" name="reason" id="as-reason" maxlength="255" class="form-control"></div>
            <div class="col-12"><button class="btn btn-primary fw-semibold">Assign shift</button></div>
        </div></div>
    </form>
</div>
<div class="att-card"><div class="att-section-head"><h5>Assignment history</h5></div>
    <?php if (!$history): ?><p class="attm-help mb-0">No shifts assigned yet. Everyone follows their team, department or default shift.</p><?php else: ?>
    <div class="table-responsive"><table class="table att-table mb-0"><thead><tr><th>Employee</th><th>Shift</th><th>From</th><th>To</th><th>Type</th><th>Reason</th><th>Assigned by</th><th>On</th></tr></thead><tbody>
    <?php foreach ($history as $a): ?><tr><td><?php echo $h($a->employee_name); ?></td><td><?php echo $h($a->shift_name); ?></td><td><?php echo date('d M Y', strtotime($a->effective_from)); ?></td><td><?php echo $a->effective_to ? date('d M Y', strtotime($a->effective_to)) : 'Ongoing'; ?></td><td><?php echo ucfirst($h($a->source)); ?></td><td><?php echo $h($a->reason ?: '—'); ?></td><td><?php echo $h($a->assigned_by_name ?? '—'); ?></td><td><?php echo formatToLocalTime($a->created_at, 'd M Y, h:i A'); ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>

<?php elseif ($tab === 'shifts'): ?>
<div class="att-card">
    <div class="att-section-head"><h5>Shifts</h5><?php if ($can_manage_shifts): ?><button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#shift-0">Add shift</button><?php endif; ?></div>
    <p class="attm-help">An individual assignment comes first, then the team's shift, then the department's, then the default.</p>
    <div class="table-responsive"><table class="table att-table mb-0"><thead><tr><th>Shift</th><th>Time</th><th>Hours (min–max)</th><th>Break</th><th>Grace</th><th>Week off</th><th>Used by</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($shifts as $s): ?><tr><td><strong><?php echo $h($s->name); ?></strong><?php echo $s->is_default ? ' <span class="badge bg-primary">Default</span>' : ''; ?></td><td><?php echo substr($s->start_time, 0, 5) . '–' . substr($s->end_time, 0, 5) . ($s->end_time <= $s->start_time ? ' (next day)' : ''); ?></td><td><?php echo round($s->min_work_minutes / 60, 2) . '–' . round($s->max_work_minutes / 60, 2); ?></td><td><?php echo (int) $s->break_minutes; ?> min</td><td><?php echo (int) $s->grace_minutes; ?> min</td><td><?php echo $offLabel($s->week_off_days); ?></td><td><?php echo $h($s->team_name ?: $s->department ?: '—'); ?></td><td><?php echo $s->active ? 'Active' : 'Inactive'; ?></td>
        <td><?php if ($can_manage_shifts): ?><button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#shift-<?php echo (int) $s->shift_id; ?>">Change</button><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div>
</div>
<?php if ($can_manage_shifts):
    $blank = (object) ['shift_id' => 0, 'name' => '', 'start_time' => '09:00', 'end_time' => '18:00', 'min_work_minutes' => 540, 'max_work_minutes' => 660, 'break_minutes' => 60, 'grace_minutes' => 10, 'week_off_days' => null, 'department' => '', 'team_id' => 0, 'active' => 1, 'is_default' => 0];
    foreach ([$blank, ...$shifts] as $s): $i = 's' . (int) $s->shift_id; $off = RosterMap::parseDays((string) $s->week_off_days); ?>
<div class="modal fade" id="shift-<?php echo (int) $s->shift_id; ?>" tabindex="-1" aria-labelledby="<?php echo $i; ?>-t" aria-hidden="true"><div class="modal-dialog modal-lg"><form method="POST" action="index.php?route=roster/saveShift" class="modal-content">
    <?php echo $csrf; ?><input type="hidden" name="shift_id" value="<?php echo (int) $s->shift_id; ?>">
    <div class="modal-header"><h5 class="modal-title" id="<?php echo $i; ?>-t"><?php echo $s->shift_id ? 'Change ' . $h($s->name) : 'Add shift'; ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body row g-3">
        <div class="col-md-6"><label class="att-label" for="<?php echo $i; ?>-n">Name</label><input name="name" id="<?php echo $i; ?>-n" value="<?php echo $h($s->name); ?>" maxlength="100" class="form-control" required></div>
        <div class="col-6 col-md-3"><label class="att-label" for="<?php echo $i; ?>-st">Start</label><input type="time" name="start_time" id="<?php echo $i; ?>-st" value="<?php echo substr($s->start_time, 0, 5); ?>" class="form-control" required></div>
        <div class="col-6 col-md-3"><label class="att-label" for="<?php echo $i; ?>-en">End</label><input type="time" name="end_time" id="<?php echo $i; ?>-en" value="<?php echo substr($s->end_time, 0, 5); ?>" class="form-control" required></div>
        <?php foreach ([['min_hours', 'Min hours', $s->min_work_minutes / 60, '0.25'], ['max_hours', 'Max hours', $s->max_work_minutes / 60, '0.25'], ['break_minutes', 'Break (min)', $s->break_minutes, '1'], ['grace_minutes', 'Grace (min)', $s->grace_minutes, '1']] as [$n, $l, $v, $step]): ?><div class="col-6 col-md-3"><label class="att-label" for="<?php echo "{$i}-{$n}"; ?>"><?php echo $l; ?></label><input type="number" min="0" step="<?php echo $step; ?>" name="<?php echo $n; ?>" id="<?php echo "{$i}-{$n}"; ?>" value="<?php echo round($v, 2); ?>" class="form-control" required></div><?php endforeach; ?>
        <div class="col-md-6"><label class="att-label" for="<?php echo $i; ?>-tm">Default for team</label><select name="team_id" id="<?php echo $i; ?>-tm" class="form-select"><option value="">—</option><?php foreach ($teams as $t): ?><option value="<?php echo (int) $t->team_id; ?>" <?php echo (int) $s->team_id === (int) $t->team_id ? 'selected' : ''; ?>><?php echo $h($t->name); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-6"><label class="att-label" for="<?php echo $i; ?>-dp">Default for department</label><select name="department" id="<?php echo $i; ?>-dp" class="form-select"><option value="">—</option><?php foreach ($departments as $d): ?><option <?php echo $s->department === $d ? 'selected' : ''; ?>><?php echo $h($d); ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><label class="me-3"><input type="checkbox" class="form-check-input me-1" name="custom_week_off" value="1" <?php echo $s->week_off_days !== null ? 'checked' : ''; ?>>Own week off:</label><?php foreach ($dayNames as $n => $l): ?><label class="me-2"><input type="checkbox" class="form-check-input me-1" name="week_off_days[]" value="<?php echo $n; ?>" <?php echo in_array($n, $off, true) ? 'checked' : ''; ?>><?php echo $l; ?></label><?php endforeach; ?>
            <div class="attm-help">Changing this also changes past days in months whose payroll is open. To start from a date, use Week-offs instead.</div></div>
        <div class="col-12"><label><input type="checkbox" class="form-check-input me-1" name="active" value="1" <?php echo $s->active ? 'checked' : ''; ?>>Active</label></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save shift</button></div>
</form></div></div>
<?php endforeach; endif; ?>

<?php elseif ($tab === 'weekoffs'): ?>
<div class="att-card mb-4"><div class="att-section-head"><h5>Change week-offs</h5></div>
    <form method="POST" action="index.php?route=roster/weekOff" class="row g-3"><?php echo $csrf . $back('weekoffs'); $picker('wo'); ?>
        <div class="col-md-6"><div class="row g-3">
            <div class="col-12"><span class="att-label">Days off each week</span><?php foreach ($dayNames as $n => $l): ?><label class="me-3"><input type="checkbox" class="form-check-input me-1" name="days[]" value="<?php echo $n; ?>"><?php echo $l; ?></label><?php endforeach; ?></div>
            <div class="col-6"><label class="att-label" for="wo-from">From</label><input type="date" name="from" id="wo-from" value="<?php echo date('Y-m-d'); ?>" class="form-control" required></div>
            <div class="col-6"><label class="att-label" for="wo-to">To (blank = ongoing)</label><input type="date" name="to" id="wo-to" class="form-control"></div>
            <div class="col-12"><label class="att-label" for="wo-reason">Reason</label><input name="reason" id="wo-reason" maxlength="255" class="form-control"></div>
            <div class="col-12"><button class="btn btn-primary fw-semibold">Save week-offs</button><p class="attm-help mt-2 mb-0">To change a single day, open it in the <a href="index.php?route=attendance/calendar">calendar</a>.</p></div></div></div></form></div>
<div class="att-card"><div class="att-section-head"><h5>Week-off history</h5></div><?php if (!$week_offs): ?><p class="attm-help mb-0">No individual week-offs yet.</p><?php else: ?><div class="table-responsive"><table class="table att-table mb-0"><thead><tr><th>Employee</th><th>Days off</th><th>From</th><th>To</th><th>Reason</th><th>Changed by</th></tr></thead><tbody>
    <?php foreach ($week_offs as $w): ?><tr><td><?php echo $h($w->employee_name); ?></td><td><?php echo $offLabel($w->days); ?></td><td><?php echo date('d M Y', strtotime($w->effective_from)); ?></td><td><?php echo $w->effective_to ? date('d M Y', strtotime($w->effective_to)) : 'Ongoing'; ?></td><td><?php echo $h($w->reason ?: '—'); ?></td><td><?php echo $h($w->created_by_name ?? '—'); ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>

<?php else: ?>
<div class="att-card"><div class="att-section-head"><h5>Fixed holidays <?php echo $year; ?></h5><span><a class="btn btn-outline-secondary btn-sm" href="index.php?route=roster/index&amp;tab=holidays&amp;year=<?php echo $year - 1; ?>"><?php echo $year - 1; ?></a> <a class="btn btn-outline-secondary btn-sm" href="index.php?route=roster/index&amp;tab=holidays&amp;year=<?php echo $year + 1; ?>"><?php echo $year + 1; ?></a></span></div>
    <form method="POST" action="index.php?route=roster/saveHoliday" class="row g-3 align-items-end mb-4"><?php echo $csrf; ?>
        <div class="col-md-4"><label class="att-label" for="ho-d">Date</label><input type="date" name="holiday_date" id="ho-d" class="form-control" required></div><?php if ($optional_ready): ?><div class="col-md-3"><label class="att-label" for="ho-k">Type</label><select name="kind" id="ho-k" class="form-select"><option value="fixed">Fixed: everyone is off</option><option value="optional">Optional: employees choose</option></select></div><div class="col-md-5"><label><input type="checkbox" name="is_tentative" value="1" class="form-check-input me-1">Depends on the sighting of the moon</label></div><?php endif; ?><div class="col-md-5"><label class="att-label" for="ho-n">Name</label><input name="holiday_name" id="ho-n" maxlength="100" class="form-control" required></div><div class="col-md-3"><button class="btn btn-primary w-100">Save holiday</button></div></form>
    <?php if (!$holidays): ?><p class="attm-help mb-0">No holidays for <?php echo $year; ?>.</p><?php else: ?><div class="table-responsive"><table class="table att-table mb-0"><thead><tr><th>Date</th><th>Holiday</th><th></th></tr></thead><tbody><?php foreach ($holidays as $o): ?><tr><td><?php echo date('D, d M Y', strtotime($o->holiday_date)); ?></td><td><?php echo $h($o->holiday_name); ?><?php if (!empty($o->is_tentative)): ?><span class="attm-sub">Date may change with the moon</span><?php endif; ?></td><td class="text-end"><form method="POST" action="index.php?route=roster/deleteHoliday/<?php echo (int) $o->holiday_id; ?>" data-confirm="Delete this holiday? It becomes a normal working day."><?php echo $csrf; ?><button class="btn btn-outline-danger btn-sm">Delete</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<?php if ($optional_ready): ?>
<div class="att-card mt-4"><div class="att-section-head"><h5>Optional holidays <?php echo $year; ?></h5></div>
    <p class="attm-help">Normal working days unless an employee's optional holiday request is approved.</p>
    <?php if (!$optional_holidays): ?><p class="attm-help mb-0">No optional holidays for <?php echo $year; ?>.</p><?php else: ?><div class="table-responsive"><table class="table att-table mb-0"><thead><tr><th>Date</th><th>Holiday</th><th></th></tr></thead><tbody><?php foreach ($optional_holidays as $o): ?><tr><td><?php echo date('D, d M Y', strtotime($o->holiday_date)); ?></td><td><?php echo $h($o->holiday_name); ?><?php if ($o->is_tentative): ?><span class="attm-sub">Date may change with the moon</span><?php endif; ?></td><td class="text-end"><form method="POST" action="index.php?route=roster/deleteOptionalHoliday/<?php echo (int) $o->optional_holiday_id; ?>" data-confirm="Delete this optional holiday?"><?php echo $csrf; ?><input type="hidden" name="year" value="<?php echo (int) $year; ?>"><button class="btn btn-outline-danger btn-sm">Delete</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
<?php endif; ?>
<?php endif; ?>
<script src="<?php echo URLROOT; ?>/assets/js/attendance-management.js?v=1.0.0"></script>
