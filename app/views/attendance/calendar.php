<?php
if ($own_only): ?>
<link href="<?php echo URLROOT; ?>/assets/css/attendance-report.css?v=1.0.1" rel="stylesheet">
<link href="<?php echo URLROOT; ?>/assets/css/attendance-management.css?v=1.0.2" rel="stylesheet">
<?php else: include __DIR__ . '/_hr_tabs.php'; endif;
include __DIR__ . '/_flash.php';
require __DIR__ . '/_cell.php';

$base = array_filter($filters) + ['route' => 'attendance/calendar', 'view' => $cal_view, 'date' => $date];
$url = fn(array $over) => 'index.php?' . $h(http_build_query(array_merge($base, $over)));
$unit = ['month' => 'month', 'week' => 'week', 'day' => 'day'][$cal_view];
$anchor = $cal_view === 'month' ? $from : $date;
$prev = date('Y-m-d', strtotime("{$anchor} -1 {$unit}"));
$next = date('Y-m-d', strtotime("{$anchor} +1 {$unit}"));
$label = ['month' => date('F Y', strtotime($from)), 'week' => date('j M', strtotime($from)) . ' – ' . date('j M Y', strtotime($to)), 'day' => date('l, j F Y', strtotime($date))][$cal_view];
$one = count($users) === 1 ? $users[0] : null;
$time = fn($c) => ($c['row'] && $c['row']->login_at ? date('H:i', strtotime($c['row']->login_at)) . '–' . ($c['row']->logout_at ? date('H:i', strtotime($c['row']->logout_at)) : '…') : '');
?>
<div class="att-card mb-4">
    <?php if (!$own_only): ?>
    <form method="GET" class="row g-3 align-items-end mb-3">
        <input type="hidden" name="route" value="attendance/calendar"><input type="hidden" name="view" value="<?php echo $h($cal_view); ?>">
        <div class="col-6 col-md-2"><label class="att-label" for="c-date">Date</label><input type="date" name="date" id="c-date" value="<?php echo $h($date); ?>" class="form-control"></div>
        <?php include __DIR__ . '/_people_filters.php'; ?>
        <div class="col-12"><button class="btn btn-primary fw-semibold"><i class="fa-solid fa-filter me-1"></i>Apply</button></div>
    </form>
    <?php endif; ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex align-items-center gap-2">
            <a class="btn btn-outline-secondary btn-sm" href="<?php echo $url(['date' => $prev]); ?>" aria-label="Previous <?php echo $unit; ?>"><i class="fa-solid fa-chevron-left"></i></a>
            <strong><?php echo $h($label); ?></strong>
            <a class="btn btn-outline-secondary btn-sm" href="<?php echo $url(['date' => $next]); ?>" aria-label="Next <?php echo $unit; ?>"><i class="fa-solid fa-chevron-right"></i></a>
            <a class="btn btn-outline-secondary btn-sm" href="<?php echo $url(['date' => date('Y-m-d')]); ?>">Today</a>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if (!empty($can_copy_roster) && $cal_view === 'month'): ?>
            <form method="POST" action="index.php?route=roster/copyPreviousMonth" class="d-inline" data-confirm="Copy previous month's shift &amp; week-off roster into <?php echo $h($label); ?>?">
                <input type="hidden" name="csrf_token" value="<?php echo $h($_SESSION['csrf_token'] ?? ''); ?>">
                <input type="hidden" name="month" value="<?php echo $h(substr($from, 0, 7)); ?>">
                <input type="hidden" name="back" value="<?php echo $h(http_build_query($_GET)); ?>">
                <button type="submit" class="btn btn-outline-primary btn-sm fw-semibold"><i class="fa-solid fa-copy me-1"></i>Take from Previous Month Roster</button>
            </form>
            <?php endif; ?>
            <?php if (!empty($can_bulk_upload)): ?>
            <button type="button" class="btn btn-outline-success btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#attm-bulk-modal"><i class="fa-solid fa-file-excel me-1"></i>Bulk Upload (Excel)</button>
            <?php endif; ?>
            <div class="att-tabs mb-0"><?php foreach (['month' => 'Month', 'week' => 'Week', 'day' => 'Day'] as $v => $l): ?><a class="att-tab <?php echo $cal_view === $v ? 'active' : ''; ?>" href="<?php echo $url(['view' => $v]); ?>"><?php echo $l; ?></a><?php endforeach; ?></div>
        </div>
    </div>
    <?php if (!$own_only && !$locked): ?><div class="attm-help mt-2 mb-0">Click any cell to edit attendance, shift, or week-off manually.</div><?php endif; ?>
</div>

<div class="att-card">
<?php if (!$users): ?>
    <p class="attm-help mb-0">No employees match these filters.</p>
<?php elseif ($cal_view === 'day'): ?>
    <div class="table-responsive"><table class="table att-table mb-0">
        <thead><tr><th>Employee</th><th>Shift</th><th>Status</th><th>Login</th><th>Logout</th><th>Break</th><th>Worked</th><th>Late</th><th>Early</th><th>OT</th><th></th></tr></thead>
        <tbody><?php foreach ($users as $u): $c = $muster['cells'][(int) $u->user_id][$date]; $r = $c['row']; ?>
            <tr><td><strong><?php echo $h($u->employee_name); ?></strong><span class="attm-sub"><?php echo $h($u->team_name ?: $u->department ?: ''); ?></span></td>
            <td><?php echo $h($c['shift']); ?><span class="attm-sub"><?php echo $h($c['shift_time']); ?></span></td><td><?php echo $chip($c); ?> <span class="att-muted"><?php echo $h($c['label']); ?></span></td>
            <td><?php echo $r && $r->login_at ? date('h:i A', strtotime($r->login_at)) : '—'; ?></td><td><?php echo $r && $r->logout_at ? date('h:i A', strtotime($r->logout_at)) : '—'; ?></td>
            <td><?php echo $r ? $fmtMin($r->break_minutes) : '—'; ?></td><td><?php echo $r && $r->logout_at ? $fmtMin($r->worked_minutes) : '—'; ?></td>
            <td class="<?php echo $c['late'] ? 'att-lop' : ''; ?>"><?php echo $r && $r->is_late ? (int) $r->late_minutes . ' min' : '—'; ?></td><td><?php echo $r && $r->is_early_logout ? (int) $r->early_minutes . ' min' : '—'; ?></td><td><?php echo $c['ot'] ? $fmtMin($c['ot']) : '—'; ?></td>
            <td><button type="button" class="btn btn-outline-primary btn-sm" <?php echo $dayData($u, $date, $c); ?>>Open</button></td></tr>
        <?php endforeach; ?></tbody></table></div>
<?php elseif ($one): $uid = (int) $one->user_id; $s = $muster['summary'][$uid]; ?>
    <div class="att-section-head"><h5><?php echo $h($one->employee_name); ?></h5><span class="attm-help"><?php echo $fmtMin($s['worked_minutes']); ?> worked · <?php echo (int) $s['late_count']; ?> late · <?php echo (int) $s['early_logout_count']; ?> early · <?php echo $fmtMin($s['overtime_minutes']); ?> OT</span></div>
    <div class="attm-grid">
        <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $n): ?><div class="attm-grid-head"><?php echo $n; ?></div><?php endforeach; ?>
        <?php echo str_repeat('<div></div>', (int) date('N', strtotime($from)) - 1); ?>
        <?php foreach ($muster['cells'][$uid] as $d => $c): ?>
            <button type="button" class="attm-day <?php echo ($d === date('Y-m-d') ? 'is-today ' : '') . ($c['off'] ? 'is-off' : ''); ?>" <?php echo $dayData($one, $d, $c); ?>>
                <span class="attm-day-top"><span><?php echo date('j', strtotime($d)); ?></span><?php echo $c['code'] !== '' ? $chip($c) : ''; ?></span>
                <?php if ($c['off'] !== 'week_off'): ?><span class="attm-sub attm-hide-sm"><?php echo $h($c['off'] ? $c['label'] : $c['shift'] . ' ' . $c['shift_time']); ?></span><?php endif; ?>
                <?php if ($time($c)): ?><span class="d-block"><?php echo $time($c); ?></span><?php endif; ?>
                <?php if ($c['late']): ?><span class="attm-flag">Late <?php echo (int) $c['row']->late_minutes; ?>m</span><?php endif; ?>
                <?php if ($c['early']): ?><span class="attm-flag is-early">Early <?php echo (int) $c['row']->early_minutes; ?>m</span><?php endif; ?>
                <?php if ($c['ot']): ?><span class="attm-flag is-ot">OT <?php echo $fmtMin($c['ot']); ?></span><?php endif; ?>
            </button>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="attm-scroll"><table class="attm-matrix">
        <thead><tr><th class="attm-person">Employee</th><?php foreach ($muster['dates'] as $d): ?><th class="<?php echo $d === date('Y-m-d') ? 'is-today' : ''; ?>"><?php echo date($cal_view === 'week' ? 'D j' : 'j', strtotime($d)); ?><?php if ($cal_view === 'month'): ?><span class="attm-sub"><?php echo substr(date('D', strtotime($d)), 0, 2); ?></span><?php endif; ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach ($users as $u): $uid = (int) $u->user_id; ?>
            <tr><td class="attm-person"><a href="<?php echo $url(['user_id' => $uid]); ?>"><?php echo $h($u->employee_name); ?></a><span class="attm-sub"><?php echo $h($u->team_name ?: '—'); ?></span></td>
            <?php foreach ($muster['cells'][$uid] as $d => $c): ?><td><button type="button" class="attm-cell" aria-label="<?php echo $h($u->employee_name . ', ' . date('d M', strtotime($d)) . ': ' . ($c['label'] ?: 'not marked') . ', ' . $c['shift']); ?>" <?php echo $dayData($u, $d, $c); ?>><?php echo $chip($c); ?>
                <span class="attm-sub"><?php echo $h($cal_view === 'week' ? $c['shift'] : ($c['off'] ? '' : substr($c['shift_time'], 0, 5))); ?></span><?php if ($cal_view === 'week' && $time($c)): ?><span class="attm-sub"><?php echo $time($c); ?></span><?php endif; ?></button></td><?php endforeach; ?></tr>
        <?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</div>
<?php if (!empty($can_bulk_upload)):
    $tplUrl = 'index.php?' . $h(http_build_query(array_filter($filters) + ['route' => 'attendance/exportCalendarTemplate', 'date' => $date]));
    $sysCodes = array_merge(array_keys(AttendanceManagement::STATUS_CODES), array_values($leave_codes));
    $sysShifts = array_map(fn($s) => $s->name, $shifts);
?>
<div class="modal fade" id="attm-bulk-modal" tabindex="-1" aria-labelledby="attm-bulk-title" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="index.php?route=attendance/bulkUploadCalendar" enctype="multipart/form-data" class="modal-content">
            <input type="hidden" name="csrf_token" value="<?php echo $h($_SESSION['csrf_token'] ?? ''); ?>">
            <input type="hidden" name="back" value="<?php echo $h(http_build_query($_GET)); ?>">
            <div class="modal-header">
                <h5 class="modal-title" id="attm-bulk-title"><i class="fa-solid fa-file-excel text-success me-2"></i>Bulk Upload Calendar (Excel / CSV)</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 p-3 rounded border bg-light">
                    <div>
                        <div class="fw-semibold">Step 1: Download Excel Template</div>
                        <div class="small text-secondary">Pre-filled with your team for <?php echo $h(date('d M Y', strtotime($date))); ?>.</div>
                    </div>
                    <a href="<?php echo $tplUrl; ?>" class="btn btn-outline-success btn-sm fw-semibold"><i class="fa-solid fa-download me-1"></i>Download Template (.xlsx)</a>
                </div>
                <div class="mb-3">
                    <label class="att-label" for="attm-bulk-file">Step 2: Upload Filled Excel (.xlsx) or CSV (.csv)</label>
                    <input type="file" name="calendar_file" id="attm-bulk-file" accept=".xlsx,.csv" class="form-control" required>
                </div>
                <div class="small text-secondary p-3 rounded border">
                    <div class="fw-semibold text-dark mb-1">Allowed System Options Only (no new codes or shifts):</div>
                    <div><strong>Status Codes:</strong> <?php echo $h(implode(', ', $sysCodes)); ?></div>
                    <div><strong>Shifts:</strong> <?php echo $h(implode(', ', $sysShifts) ?: 'Default'); ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="fa-solid fa-upload me-1"></i>Upload &amp; Apply</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php include __DIR__ . '/_day_modal.php'; ?>
<script src="<?php echo URLROOT; ?>/assets/js/attendance-management.js?v=1.0.0"></script>
