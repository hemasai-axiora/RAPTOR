<?php
/** Weekly and monthly timesheet report, by employee or by project, with the daily task log behind it. */
require APPROOT . '/views/projects/_styles.php';
$trH = fn(int $m) => $m === 0 ? '—' : ProjectCostService::hours($m);
$trQs = fn(array $over) => 'index.php?' . http_build_query(array_filter(array_merge(['route' => 'timesheets/report', 'period' => $period, 'group' => $group, 'date' => $date, 'user' => $user, 'project' => $project], $over)));
$trLimit = 200;
?>
<div class="ts-card mb-4">
    <div class="ts-header flex-wrap">
        <i class="fa-solid fa-business-time"></i>
        <h4>Timesheet Reports</h4>
        <div class="ms-auto d-flex flex-wrap gap-2">
            <a href="index.php?route=timesheets/index" class="btn btn-sm btn-outline-primary">My Timesheet</a>
            <?php foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $trK => $trL): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($trQs(['format' => $trK])); ?>"><?php echo $trL; ?></a><?php endforeach; ?>
        </div>
    </div>
    <div class="ts-week-nav">
        <a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($trQs(['date' => $prev])); ?>" aria-label="Previous <?php echo $period; ?>"><i class="fa-solid fa-chevron-left"></i></a>
        <span class="ts-week-title"><?php echo $period === 'month' ? date('F Y', strtotime($from)) : date('M d', strtotime($from)) . ' – ' . date('M d, Y', strtotime($to)); ?></span>
        <a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($trQs(['date' => $next])); ?>" aria-label="Next <?php echo $period; ?>"><i class="fa-solid fa-chevron-right"></i></a>
    </div>
    <form method="GET" action="index.php" class="row g-2 align-items-end mb-4">
        <input type="hidden" name="route" value="timesheets/report">
        <div class="col-6 col-md-2"><label class="ts-label" for="tr-period">Period</label><select class="form-select form-select-sm" id="tr-period" name="period"><option value="week">Weekly</option><option value="month" <?php echo $period === 'month' ? 'selected' : ''; ?>>Monthly</option></select></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="tr-date">Any day in it</label><input type="date" class="form-control form-control-sm" id="tr-date" name="date" value="<?php echo htmlspecialchars($date); ?>"></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="tr-group">Group by</label><select class="form-select form-select-sm" id="tr-group" name="group"><option value="employee">Employee</option><option value="project" <?php echo $group === 'project' ? 'selected' : ''; ?>>Project</option></select></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="tr-user">Employee</label><select class="form-select form-select-sm" id="tr-user" name="user"><option value="0">Everyone</option><?php foreach ($people as $trId => $trName): ?><option value="<?php echo (int) $trId; ?>" <?php echo $trId === $user ? 'selected' : ''; ?>><?php echo htmlspecialchars($trName); ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="tr-project">Project</label><select class="form-select form-select-sm" id="tr-project" name="project"><option value="0">All projects</option><?php foreach ($projects as $trId => $trName): ?><option value="<?php echo (int) $trId; ?>" <?php echo $trId === $project ? 'selected' : ''; ?>><?php echo htmlspecialchars($trName); ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Show</button></div>
    </form>

    <?php if (!$table['groups']): ?>
        <div class="ts-empty">No hours recorded in this period.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0" data-paginated="1">
            <thead><tr><th><?php echo $group === 'project' ? 'Project / employee' : 'Employee / project'; ?></th><?php foreach ($columns as $trC): ?><th class="text-end text-nowrap"><?php echo $trC['label']; ?></th><?php endforeach; ?><th class="text-end">Total</th></tr></thead>
            <tbody>
            <?php foreach ($table['groups'] as $trG): ?>
                <tr class="fw-semibold"><td><?php echo htmlspecialchars($trG['name']); ?></td><?php foreach ($trG['cells'] as $trM): ?><td class="text-end"><?php echo $trH($trM); ?></td><?php endforeach; ?><td class="text-end"><?php echo $trH($trG['total']); ?></td></tr>
                <?php foreach ($trG['rows'] as $trR): ?>
                    <tr><td class="ps-4 text-secondary"><?php echo htmlspecialchars($trR['name']); ?></td><?php foreach ($trR['cells'] as $trM): ?><td class="text-end text-secondary"><?php echo $trH($trM); ?></td><?php endforeach; ?><td class="text-end text-secondary"><?php echo $trH($trR['total']); ?></td></tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr class="ts-total-row"><td>Total</td><?php foreach ($table['cells'] as $trM): ?><td class="text-end"><?php echo $trH($trM); ?></td><?php endforeach; ?><td class="text-end"><?php echo $trH($table['total']); ?></td></tr></tfoot>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php if ($lines): ?>
<div class="ts-card">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0">Daily task log</h6>
        <a class="btn btn-sm btn-outline-secondary ms-auto" href="<?php echo htmlspecialchars($trQs(['format' => 'xlsx', 'log' => 1])); ?>">Excel</a>
    </div>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead><tr><th>Date</th><th>Employee</th><th>Project</th><th>Task</th><th class="text-end">Hours</th><th>Timesheet</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($lines, 0, $trLimit) as $trL): ?>
                <tr><td class="text-nowrap"><?php echo date('D, M d', strtotime($trL->work_date)); ?></td><td><?php echo htmlspecialchars($trL->employee_name); ?></td><td><?php echo htmlspecialchars($trL->project_name); ?></td>
                    <td><?php echo htmlspecialchars($trL->task_title); ?><div class="ts-desc"><?php echo htmlspecialchars((string) $trL->details); ?></div></td>
                    <td class="text-end"><?php echo ProjectCostService::hours((int) $trL->minutes); ?></td><td><?php echo htmlspecialchars(ucfirst($trL->sheet_status)); ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if (count($lines) > $trLimit): ?><div class="pj-meta mt-2">Showing the latest <?php echo $trLimit; ?> of <?php echo count($lines); ?> entries. The Excel file has all of them.</div><?php endif; ?>
</div>
<?php endif; ?>
