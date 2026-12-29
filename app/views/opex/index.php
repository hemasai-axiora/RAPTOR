<?php
/** Operational expenses: ledger, monthly and yearly report, recurring schedules. */
require APPROOT . '/views/projects/_styles.php';
require APPROOT . '/views/projects/_flash.php';
$oxM = fn($v) => ProjectCostService::money((float) $v);
$oxCats = ProjectCostService::CATEGORIES;
$oxQs = fn(array $over) => 'index.php?' . http_build_query(array_filter(array_merge(['route' => 'opex/index', 'tab' => $tab, 'year' => $year, 'month' => $month, 'category' => $category, 'project' => $project], $over)));
$oxProjectSelect = function (string $id, $selected) use ($assignable) { ?>
    <label class="ts-label" for="<?php echo $id; ?>">Assign to</label>
    <select class="form-select form-select-sm" id="<?php echo $id; ?>" name="project_id">
        <option value="0">Company operations</option>
        <?php foreach ($assignable as $oxId => $oxName): ?><option value="<?php echo (int) $oxId; ?>" <?php echo (int) $selected === (int) $oxId ? 'selected' : ''; ?>>Project: <?php echo htmlspecialchars($oxName); ?></option><?php endforeach; ?>
    </select>
<?php };
$oxYears = array_unique([(int) date('Y'), $year, ...array_map(fn($y) => (int) $y->y, $years)]);
rsort($oxYears);
$oxMax = max(1, max(array_map(fn($k) => $report['totals'][$k], array_keys($oxCats))));
?>
<div class="ts-card mb-4">
    <div class="ts-header flex-wrap">
        <i class="fa-solid fa-building"></i>
        <h4>Operational Expenses</h4>
    </div>
    <div class="row g-3 mb-3">
        <?php foreach (['month' => 'OPEX in ' . date('F'), 'year' => 'OPEX in ' . date('Y'), 'all' => 'Total OPEX', 'committed' => 'Recurring per month'] as $oxK => $oxL): ?>
            <div class="col-6 col-md-3 pj-stat"><div class="v"><?php echo $oxM($tiles[$oxK]); ?></div><div class="l"><?php echo $oxL; ?></div></div>
        <?php endforeach; ?>
    </div>
    <p class="ts-muted mb-3">OPEX is what the company spends outside projects. An expense assigned to a project counts as that project's cost instead, never as both. <?php echo implode(' · ', array_map(fn($k) => "{$oxCats[$k]}: " . ProjectCostService::CATEGORY_HINTS[$k], array_keys($oxCats))); ?>.</p>
    <ul class="nav nav-pills gap-2">
        <?php foreach (['expenses' => 'Expenses', 'report' => 'Monthly and yearly', 'recurring' => 'Recurring'] as $oxK => $oxL): ?>
            <li class="nav-item"><a class="btn btn-sm <?php echo $tab === $oxK ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="<?php echo htmlspecialchars($oxQs(['tab' => $oxK])); ?>"><?php echo $oxL; ?></a></li>
        <?php endforeach; ?>
    </ul>
</div>

<?php if ($tab === 'expenses'): ?>
<?php if ($can_manage): ?>
<div class="ts-card mb-4">
    <h6 class="fw-bold mb-3"><?php echo $editing ? 'Change expense' : 'Add an expense'; ?></h6>
    <form method="POST" action="index.php?route=opex/save" class="row g-2 align-items-end">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <input type="hidden" name="expense_id" value="<?php echo (int) ($editing->expense_id ?? 0); ?>">
        <?php $exId = 'ox'; $exRow = $editing; require APPROOT . '/views/projects/_expense_fields.php'; ?>
        <div class="col-6 col-md-3"><?php $oxProjectSelect('ox-project', $editing->project_id ?? 0); ?></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="ox-date">Date</label><input type="date" class="form-control form-control-sm" id="ox-date" name="expense_date" required max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($editing->expense_date ?? date('Y-m-d')); ?>"></div>
        <div class="col-md-4"><label class="ts-label" for="ox-notes">Notes</label><input class="form-control form-control-sm" id="ox-notes" name="notes" maxlength="500" value="<?php echo htmlspecialchars($editing->notes ?? ''); ?>"></div>
        <div class="col-md-3 d-flex gap-2"><button class="btn btn-sm btn-primary flex-fill" type="submit"><?php echo $editing ? 'Save changes' : 'Add expense'; ?></button><?php if ($editing): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($oxQs([])); ?>">Cancel</a><?php endif; ?></div>
    </form>
</div>
<?php endif; ?>

<div class="ts-card">
    <form method="GET" action="index.php" class="row g-2 align-items-end mb-3">
        <input type="hidden" name="route" value="opex/index">
        <div class="col-6 col-md-2"><label class="ts-label" for="oxf-year">Year</label><select class="form-select form-select-sm" id="oxf-year" name="year"><?php foreach ($oxYears as $oxY): ?><option <?php echo $oxY === $year ? 'selected' : ''; ?>><?php echo $oxY; ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="oxf-month">Month</label><select class="form-select form-select-sm" id="oxf-month" name="month"><option value="0">All months</option><?php for ($oxI = 1; $oxI <= 12; $oxI++): ?><option value="<?php echo $oxI; ?>" <?php echo $oxI === $month ? 'selected' : ''; ?>><?php echo date('F', mktime(0, 0, 0, $oxI, 1)); ?></option><?php endfor; ?></select></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="oxf-cat">Category</label><select class="form-select form-select-sm" id="oxf-cat" name="category"><option value="">All categories</option><?php foreach ($oxCats as $oxK => $oxL): ?><option value="<?php echo $oxK; ?>" <?php echo $oxK === $category ? 'selected' : ''; ?>><?php echo $oxL; ?></option><?php endforeach; ?></select></div>
        <?php if ($projects): ?>
        <div class="col-6 col-md-3"><label class="ts-label" for="oxf-project">Assigned to</label><select class="form-select form-select-sm" id="oxf-project" name="project"><option value="0">Everything</option><option value="-1" <?php echo $project === -1 ? 'selected' : ''; ?>>Company operations (OPEX)</option><?php foreach ($projects as $oxId => $oxName): ?><option value="<?php echo (int) $oxId; ?>" <?php echo (int) $oxId === $project ? 'selected' : ''; ?>><?php echo htmlspecialchars($oxName); ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div class="col-12 col-md-3 d-flex gap-2"><button class="btn btn-sm btn-primary" type="submit">Filter</button><?php foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $oxK => $oxL): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($oxQs(['format' => $oxK])); ?>"><?php echo $oxL; ?></a><?php endforeach; ?></div>
    </form>
    <?php if (empty($rows)): ?>
        <div class="ts-empty">No expenses for this period.</div>
    <?php else: ?>
    <?php
        $oxOpex = array_sum(array_map(fn($e) => $e->project_id === null ? (float) $e->amount : 0, $rows));
        $oxProj = array_sum(array_map(fn($e) => $e->project_id !== null ? (float) $e->amount : 0, $rows));
    ?>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead><tr><th>Date</th><th>Expense</th><th>Category</th><th>Assigned to</th><th class="text-end">Amount</th><?php if ($can_manage): ?><th></th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $oxE): ?>
                <tr>
                    <td class="text-nowrap"><?php echo date('M d, Y', strtotime($oxE->expense_date)); ?></td>
                    <td><?php echo htmlspecialchars($oxE->title); ?><?php if ($oxE->recurring_id): ?> <i class="fa-solid fa-repeat text-primary small" title="Posted by a recurring expense"></i><?php endif; ?><div class="ts-desc"><?php echo htmlspecialchars(implode(' · ', array_filter([$oxE->vendor, $oxE->notes]))); ?></div></td>
                    <td><?php echo $oxCats[$oxE->category]; ?></td>
                    <td><?php echo $oxE->project_id === null ? 'Company operations' : htmlspecialchars((string) $oxE->project_name); ?></td>
                    <td class="text-end text-nowrap"><?php echo $oxM($oxE->amount); ?></td>
                    <?php if ($can_manage): ?>
                    <td class="text-end text-nowrap"><?php if ($oxE->project_id === null || isset($assignable[(int) $oxE->project_id])): ?>
                        <a class="btn btn-sm btn-outline-primary" href="<?php echo htmlspecialchars($oxQs(['expense' => (int) $oxE->expense_id])); ?>" title="Change" aria-label="Change expense"><i class="fa-solid fa-pen"></i></a>
                        <form method="POST" action="index.php?route=opex/void" class="d-inline" onsubmit="return confirm('Remove this expense from all totals?');">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="expense_id" value="<?php echo (int) $oxE->expense_id; ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit" title="Remove" aria-label="Remove expense"><i class="fa-solid fa-trash"></i></button>
                        </form>
                    <?php endif; ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="ts-total-row"><td colspan="4">OPEX shown</td><td class="text-end"><?php echo $oxM($oxOpex); ?></td><?php if ($can_manage): ?><td></td><?php endif; ?></tr>
                <?php if ($oxProj > 0): ?><tr class="ts-total-row"><td colspan="4">Project expenses shown (not OPEX)</td><td class="text-end"><?php echo $oxM($oxProj); ?></td><?php if ($can_manage): ?><td></td><?php endif; ?></tr><?php endif; ?>
            </tfoot>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php elseif ($tab === 'report'): ?>
<div class="ts-card mb-4">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0">OPEX by month, <?php echo $year; ?></h6>
        <div class="ms-auto d-flex flex-wrap gap-2">
            <?php foreach ($oxYears as $oxY): ?><a class="btn btn-sm <?php echo $oxY === $year ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="<?php echo htmlspecialchars($oxQs(['year' => $oxY])); ?>"><?php echo $oxY; ?></a><?php endforeach; ?>
            <?php foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $oxK => $oxL): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($oxQs(['format' => $oxK])); ?>"><?php echo $oxL; ?></a><?php endforeach; ?>
        </div>
    </div>
    <div class="row g-3 mb-4">
        <?php foreach ($oxCats as $oxK => $oxL): ?>
        <div class="col-md">
            <div class="pj-meta d-flex justify-content-between"><span><?php echo $oxL; ?></span><span><?php echo $oxM($report['totals'][$oxK]); ?></span></div>
            <div class="pj-bar"><span style="width: <?php echo round($report['totals'][$oxK] / $oxMax * 100); ?>%"></span></div>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0" data-paginated="1">
            <thead><tr><th>Month</th><?php foreach ($oxCats as $oxL): ?><th class="text-end"><?php echo $oxL; ?></th><?php endforeach; ?><th class="text-end">Total OPEX</th><?php if ($show_projects): ?><th class="text-end">Project expenses</th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($report['months'] as $oxI => $oxR): ?>
                <tr><td><a href="<?php echo htmlspecialchars($oxQs(['tab' => 'expenses', 'month' => $oxI])); ?>"><?php echo date('F', mktime(0, 0, 0, $oxI, 1)); ?></a></td>
                    <?php foreach ($oxCats as $oxK => $oxL): ?><td class="text-end"><?php echo $oxR[$oxK] ? $oxM($oxR[$oxK]) : '—'; ?></td><?php endforeach; ?>
                    <td class="text-end fw-semibold"><?php echo $oxM($oxR['opex']); ?></td><?php if ($show_projects): ?><td class="text-end"><?php echo $oxR['project'] ? $oxM($oxR['project']) : '—'; ?></td><?php endif; ?></tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr class="ts-total-row"><td><?php echo $year; ?></td><?php foreach ($oxCats as $oxK => $oxL): ?><td class="text-end"><?php echo $oxM($report['totals'][$oxK]); ?></td><?php endforeach; ?><td class="text-end"><?php echo $oxM($report['totals']['opex']); ?></td><?php if ($show_projects): ?><td class="text-end"><?php echo $oxM($report['totals']['project']); ?></td><?php endif; ?></tr></tfoot>
        </table>
    </div>
</div>
<div class="ts-card">
    <h6 class="fw-bold mb-3">Year by year</h6>
    <?php if (empty($years)): ?><div class="ts-muted">No expenses yet.</div><?php else: ?>
    <div class="table-responsive"><table class="table ts-table mb-0">
        <thead><tr><th>Year</th><th class="text-end">Total OPEX</th><?php if ($show_projects): ?><th class="text-end">Project expenses</th><?php endif; ?></tr></thead>
        <tbody><?php foreach ($years as $oxY): ?><tr><td><?php echo (int) $oxY->y; ?></td><td class="text-end"><?php echo $oxM($oxY->opex); ?></td><?php if ($show_projects): ?><td class="text-end"><?php echo $oxM($oxY->project); ?></td><?php endif; ?></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>

<?php else: ?>
<?php if ($can_manage): $oxS = $editing_schedule; ?>
<div class="ts-card mb-4">
    <h6 class="fw-bold mb-3"><?php echo $oxS ? 'Change recurring expense' : 'Add a recurring expense'; ?></h6>
    <form method="POST" action="index.php?route=opex/saveRecurring" class="row g-2 align-items-end">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <input type="hidden" name="recurring_id" value="<?php echo (int) ($oxS->recurring_id ?? 0); ?>">
        <?php $exId = 'or'; $exRow = $oxS; require APPROOT . '/views/projects/_expense_fields.php'; ?>
        <div class="col-6 col-md-3"><?php $oxProjectSelect('or-project', $oxS->project_id ?? 0); ?></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="or-freq">Repeats</label><select class="form-select form-select-sm" id="or-freq" name="frequency" <?php echo $oxS ? 'disabled' : ''; ?>><?php foreach (array_keys(ProjectCostService::FREQUENCIES) as $oxF): ?><option value="<?php echo $oxF; ?>" <?php echo ($oxS->frequency ?? '') === $oxF ? 'selected' : ''; ?>><?php echo ucfirst($oxF); ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="or-start">First date</label><input type="date" class="form-control form-control-sm" id="or-start" name="start_date" required <?php echo $oxS ? 'disabled' : ''; ?> value="<?php echo htmlspecialchars($oxS->start_date ?? date('Y-m-01')); ?>"></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="or-end">Last date</label><input type="date" class="form-control form-control-sm" id="or-end" name="end_date" value="<?php echo htmlspecialchars($oxS->end_date ?? ''); ?>"></div>
        <div class="col-md-3 d-flex gap-2"><button class="btn btn-sm btn-primary flex-fill" type="submit"><?php echo $oxS ? 'Save changes' : 'Add recurring expense'; ?></button><?php if ($oxS): ?><a class="btn btn-sm btn-outline-secondary" href="<?php echo htmlspecialchars($oxQs([])); ?>">Cancel</a><?php endif; ?></div>
    </form>
    <div class="pj-meta mt-2"><?php echo $oxS ? 'Changes apply to expenses added from now on. Those already in the list stay as they are.' : 'Dates that have already passed are added straight away; later ones are added on their day. Leave the last date empty to keep going.'; ?></div>
</div>
<?php endif; ?>
<div class="ts-card">
    <?php if (empty($recurring)): ?>
        <div class="ts-empty">No recurring expenses yet.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead><tr><th>Expense</th><th>Category</th><th>Assigned to</th><th>Repeats</th><th>Last added</th><th class="text-end">Amount</th><th>Status</th><?php if ($can_manage): ?><th></th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($recurring as $oxR): ?>
                <?php $oxEnded = $oxR->end_date && $oxR->end_date < date('Y-m-d'); ?>
                <tr>
                    <td><?php echo htmlspecialchars($oxR->title); ?><div class="ts-desc"><?php echo htmlspecialchars((string) $oxR->vendor); ?></div></td>
                    <td><?php echo $oxCats[$oxR->category]; ?></td>
                    <td><?php echo $oxR->project_id === null ? 'Company operations' : htmlspecialchars((string) $oxR->project_name); ?></td>
                    <td><?php echo ucfirst($oxR->frequency); ?><div class="pj-meta text-nowrap">from <?php echo date('M d, Y', strtotime($oxR->start_date)); ?><?php echo $oxR->end_date ? ' to ' . date('M d, Y', strtotime($oxR->end_date)) : ''; ?></div></td>
                    <td class="text-nowrap"><?php echo $oxR->last_posted ? date('M d, Y', strtotime($oxR->last_posted)) : '—'; ?></td>
                    <td class="text-end text-nowrap"><?php echo $oxM($oxR->amount); ?></td>
                    <td><span class="ts-status ts-status-<?php echo $oxEnded ? 'draft' : ($oxR->is_active ? 'approved' : 'submitted'); ?>"><?php echo $oxEnded ? 'Ended' : ($oxR->is_active ? 'Active' : 'Paused'); ?></span></td>
                    <?php if ($can_manage): ?>
                    <td class="text-end text-nowrap"><?php if ($oxR->project_id === null || isset($assignable[(int) $oxR->project_id])): ?>
                        <a class="btn btn-sm btn-outline-primary" href="<?php echo htmlspecialchars($oxQs(['schedule' => (int) $oxR->recurring_id])); ?>" title="Change" aria-label="Change recurring expense"><i class="fa-solid fa-pen"></i></a>
                        <form method="POST" action="index.php?route=opex/toggleRecurring" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="recurring_id" value="<?php echo (int) $oxR->recurring_id; ?>">
                            <button class="btn btn-sm btn-outline-secondary" type="submit"><?php echo $oxR->is_active ? 'Pause' : 'Resume'; ?></button>
                        </form>
                    <?php endif; ?></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>
