<?php
include __DIR__ . '/_hr_tabs.php';
include __DIR__ . '/_flash.php';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$t = $dash['totals'];
$single = $from === $to;
$unit = $single ? '' : ' (days)';
$exportQuery = http_build_query(array_filter($filters) + ['from' => $from, 'to' => $to]);
$canReg = AttendanceAccess::can('regularization.approve');
$tiles = [
    ['Total Employees', $t['employees'], '', 'all', ''],
    ["Present{$unit}", $t['present'], 'is-success', 'present', ''],
    ["Absent{$unit}", $t['absent'], 'is-danger', 'absent', ''],
    ["On Leave{$unit}", $t['leave'], '', 'leave', ''],
    ["Half Day{$unit}", $t['half_day'], 'is-warning', 'half_day', ''],
    ['Late Logins', $t['late'], 'is-danger', 'late', ''],
    ['Early Logouts', $t['early'], 'is-warning', 'early', ''],
    ['Overtime', round($t['ot_minutes'] / 60, 1) . 'h', '', 'ot', ''],
    ['Pending Regularization', $t['pending'], 'is-warning', 'pending', $canReg ? 'index.php?route=regularization/approvals' : ''],
    ['Attendance', $t['percent'] . '%', 'is-success', 'all', ''],
];
?>
<?php if ($error): ?><div class="alert alert-warning"><?php echo $h($error); ?></div><?php endif; ?>
<div class="att-card mb-4">
    <form method="GET" class="row g-3 align-items-end">
        <input type="hidden" name="route" value="attendance/dashboard">
        <div class="col-6 col-md-2"><label class="att-label" for="d-from">From</label><input type="date" name="from" id="d-from" value="<?php echo $h($from); ?>" max="<?php echo date('Y-m-d'); ?>" class="form-control"></div>
        <div class="col-6 col-md-2"><label class="att-label" for="d-to">To</label><input type="date" name="to" id="d-to" value="<?php echo $h($to); ?>" max="<?php echo date('Y-m-d'); ?>" class="form-control"></div>
        <?php include __DIR__ . '/_people_filters.php'; ?>
        <div class="col-6 col-md-2"><label class="att-label" for="d-status">Status</label><select name="status" id="d-status" class="form-select"><option value="">All</option><?php foreach ($codes as $c => $l): ?><option value="<?php echo $h($c); ?>" <?php echo $filters['status'] === (string) $c ? 'selected' : ''; ?>><?php echo $h($l); ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="att-label" for="d-shift">Shift</label><select name="shift_id" id="d-shift" class="form-select"><option value="">All</option><?php foreach ($shifts as $s): ?><option value="<?php echo (int) $s->shift_id; ?>" <?php echo $filters['shift_id'] === (int) $s->shift_id ? 'selected' : ''; ?>><?php echo $h($s->name); ?></option><?php endforeach; ?></select></div>
        <div class="col-12 d-flex flex-wrap gap-2">
            <button class="btn btn-primary fw-semibold"><i class="fa-solid fa-filter me-1"></i>Apply</button>
            <a class="btn btn-outline-secondary" href="index.php?<?php echo $h(http_build_query(array_filter($filters) + ['route' => 'attendance/dashboard', 'from' => date('Y-m-01'), 'to' => date('Y-m-d')])); ?>">This month</a>
            <?php foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $f => $l): ?><a class="btn btn-outline-success fw-semibold" href="index.php?route=attendance/export/dashboard&amp;format=<?php echo $f . '&amp;' . $h($exportQuery); ?>"><?php echo $l; ?></a><?php endforeach; ?>
        </div>
    </form>
</div>
<div class="row row-cols-2 row-cols-md-5 g-3 mb-4" id="dash-tiles">
    <?php foreach ($tiles as [$label, $value, $class, $filterKey, $href]): ?>
        <div class="col">
            <?php if ($href !== ''): ?>
                <a href="<?php echo $h($href); ?>" class="att-tile d-block text-decoration-none" title="Open <?php echo $h($label); ?>">
                    <div class="att-tile-label"><?php echo $label; ?></div>
                    <div class="att-tile-value <?php echo $class; ?>"><?php echo $h($value); ?></div>
                </a>
            <?php else: ?>
                <div class="att-tile" role="button" tabindex="0" data-dash-filter="<?php echo $h($filterKey); ?>" data-dash-label="<?php echo $h($label); ?>">
                    <div class="att-tile-label"><?php echo $label; ?></div>
                    <div class="att-tile-value <?php echo $class; ?>"><?php echo $h($value); ?></div>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
<div class="att-card" id="dash-employee-card">
    <div class="att-section-head">
        <h5>By employee — <?php echo date('j M Y', strtotime($from)) . ($single ? '' : ' to ' . date('j M Y', strtotime($to))); ?> <span id="dash-filter-badge" class="badge bg-primary ms-2 d-none"></span></h5>
        <button type="button" id="dash-filter-reset" class="btn btn-outline-secondary btn-sm d-none">Show all</button>
    </div>
    <?php if (!$dash['rows']): ?><p class="attm-help mb-0">Nothing matches these filters.</p><?php else: ?>
    <div class="table-responsive"><table class="table att-table mb-0" id="dash-employee-table">
        <thead><tr><th>Employee</th><th>Department</th><th>Team</th><?php foreach (['Present', 'Half Day', 'Leave', 'Absent', 'Late', 'Early', 'OT'] as $l): ?><th class="att-num"><?php echo $l; ?></th><?php endforeach; ?></tr></thead>
        <tbody>
            <?php foreach ($dash['rows'] as $r): ?>
            <tr data-present="<?php echo $r['present'] > 0 ? 1 : 0; ?>"
                data-absent="<?php echo $r['absent'] > 0 ? 1 : 0; ?>"
                data-leave="<?php echo $r['leave'] > 0 ? 1 : 0; ?>"
                data-half_day="<?php echo $r['half_day'] > 0 ? 1 : 0; ?>"
                data-late="<?php echo $r['late'] > 0 ? 1 : 0; ?>"
                data-early="<?php echo $r['early'] > 0 ? 1 : 0; ?>"
                data-ot="<?php echo $r['ot_minutes'] > 0 ? 1 : 0; ?>">
                <td><strong><?php echo $h($r['employee']); ?></strong></td><td><?php echo $h($r['department'] ?: '—'); ?></td><td><?php echo $h($r['team'] ?: '—'); ?></td>
                <?php foreach (['present', 'half_day', 'leave', 'absent', 'late', 'early'] as $k): ?><td class="att-num <?php echo $k === 'absent' && $r[$k] ? 'att-lop' : ''; ?>"><?php echo $r[$k]; ?></td><?php endforeach; ?><td class="att-num"><?php echo round($r['ot_minutes'] / 60, 1); ?>h</td>
            </tr>
            <?php endforeach; ?>
            <tr id="dash-empty-row" class="d-none"><td colspan="10" class="text-center py-4 att-muted">No employees match this filter.</td></tr>
        </tbody></table></div>
    <?php endif; ?>
</div>
<script>
(function () {
    const tiles = document.querySelectorAll('#dash-tiles [data-dash-filter]');
    const rows = document.querySelectorAll('#dash-employee-table tbody tr[data-present]');
    const emptyRow = document.getElementById('dash-empty-row');
    const badge = document.getElementById('dash-filter-badge');
    const resetBtn = document.getElementById('dash-filter-reset');
    const card = document.getElementById('dash-employee-card');
    if (!tiles.length || !rows.length) return;

    function applyDashFilter(key, label, activeTile) {
        tiles.forEach(t => t.classList.remove('active'));
        if (activeTile) activeTile.classList.add('active');
        let shown = 0;
        rows.forEach(r => {
            const match = !key || key === 'all' || r.dataset[key] === '1';
            r.style.display = match ? '' : 'none';
            if (match) shown++;
        });
        if (emptyRow) emptyRow.classList.toggle('d-none', shown > 0);
        const isFiltered = key && key !== 'all';
        if (badge) {
            badge.textContent = isFiltered ? label + ' (' + shown + ')' : '';
            badge.classList.toggle('d-none', !isFiltered);
        }
        if (resetBtn) resetBtn.classList.toggle('d-none', !isFiltered);
        if (card) card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    tiles.forEach(tile => {
        const trigger = () => applyDashFilter(tile.dataset.dashFilter, tile.dataset.dashLabel, tile);
        tile.addEventListener('click', trigger);
        tile.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); trigger(); } });
    });
    if (resetBtn) resetBtn.addEventListener('click', () => applyDashFilter('all', '', null));
})();
</script>
