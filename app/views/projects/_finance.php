<?php
/** Financial section of a project. The controller includes the figures only for people with project_finance.view. */
$f = $finance;
$fM = fn($v) => ProjectCostService::money($v);
$fP = fn($v) => ProjectCostService::percent($v);
$fTone = fn($v) => $v === null ? '' : ($v < 0 ? 'text-danger' : 'text-success');
$fInput = fn($v) => $v === null ? '' : rtrim(rtrim((string) $v, '0'), '.');
$fDiff = $f['estimated_margin'] !== null && $f['actual_margin'] !== null ? round($f['actual_margin'] - $f['estimated_margin'], 1) : null;
$fRevenueNote = $f['agreed_price'] !== null ? 'agreed price' : 'quoted price';
?>
<div class="ts-card mb-4" id="finance">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="fa-solid fa-coins me-2 text-primary"></i>Budget, man-hours, cost and profit</h6>
        <?php
            $fBadges = [
                'exceeding' => ['Exceeding Limit', 'bg-danger-subtle text-danger'],
                'near'      => ['Near Limit', 'bg-warning-subtle text-warning-emphasis'],
                'within'    => ['Running Within Limit', 'bg-success-subtle text-success'],
                'unset'     => ['No Limit Set', 'bg-secondary-subtle text-secondary'],
            ];
            [$fBLabel, $fBCls] = $fBadges[$f['limit_status'] ?? 'unset'];
        ?>
        <span class="badge <?php echo $fBCls; ?>"><?php echo $fBLabel; ?></span>
        <?php if ($can_edit_finance): ?>
            <button class="btn btn-sm btn-outline-primary ms-auto" type="button" data-bs-toggle="collapse" data-bs-target="#pj-finance-form"><i class="fa-solid fa-pen me-1"></i>Budget and pricing</button>
        <?php endif; ?>
    </div>

    <?php if ($can_edit_finance): ?>
    <form method="POST" action="index.php?route=projects/saveFinance/<?php echo $pjId; ?>" class="row g-2 align-items-end mb-4 collapse" id="pj-finance-form">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <div class="col-6 col-md-2"><label class="ts-label" for="fin-budget">Initial budget (₹)</label><input class="form-control form-control-sm" id="fin-budget" name="budget" inputmode="decimal" value="<?php echo $fInput($project->budget_amount); ?>"></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="fin-hours">Est. man-hours</label><input class="form-control form-control-sm" id="fin-hours" name="budget_hours" inputmode="decimal" value="<?php echo $fInput($project->budget_hours); ?>"></div>
        <div class="col-6 col-md-3"><label class="ts-label" for="fin-est">Estimated cost (₹)</label><input class="form-control form-control-sm" id="fin-est" name="estimated_cost" inputmode="decimal" placeholder="Same as budget" value="<?php echo $fInput($project->estimated_cost); ?>"></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="fin-mk">Markup (%)</label><input class="form-control form-control-sm" id="fin-mk" name="markup" inputmode="decimal" value="<?php echo $fInput($project->markup_percent); ?>"></div>
        <div class="col-6 col-md-2"><label class="ts-label" for="fin-price">Agreed price (₹)</label><input class="form-control form-control-sm" id="fin-price" name="agreed_price" inputmode="decimal" placeholder="Same as quoted price" value="<?php echo $fInput($project->agreed_price); ?>"></div>
        <div class="col-md-1"><button class="btn btn-sm btn-success w-100" type="submit">Save</button></div>
    </form>
    <?php endif; ?>

    <?php if ($f['unrated_minutes'] > 0): ?>
        <div class="ts-notice ts-notice-danger"><i class="fa-solid fa-triangle-exclamation me-2"></i><?php echo ProjectCostService::hours($f['unrated_minutes']); ?> of work has no hourly rate, so it is not in the cost below.<?php if ($can_see_rates): ?> <a href="index.php?route=projects/rates">Set hourly rates</a><?php endif; ?></div>
    <?php endif; ?>

    <div class="row g-3 mb-2">
        <div class="col-6 col-md-3 pj-stat"><div class="v"><?php echo $fM($f['budget']); ?></div><div class="l">Budget</div></div>
        <div class="col-6 col-md-3 pj-stat"><div class="v"><?php echo $fM($f['actual_cost']); ?></div><div class="l">Total project cost (Salaries + Expenses)</div></div>
        <div class="col-6 col-md-3 pj-stat"><div class="v <?php echo $f['over_budget'] ? 'pj-overdue' : ''; ?>"><?php echo $fM($f['remaining']); ?></div><div class="l">Remaining budget</div></div>
        <div class="col-6 col-md-3 pj-stat"><div class="v <?php echo !empty($f['over_hours']) ? 'pj-overdue' : ''; ?>"><?php echo ProjectCostService::hours($f['minutes']); ?><?php echo $f['budget_hours'] !== null ? ' / ' . round($f['budget_hours'], 1) . 'h' : ''; ?></div><div class="l">Man-hours<?php echo $f['hours_utilization'] !== null ? ' (' . $fP($f['hours_utilization']) . ' used)' : ''; ?></div></div>
    </div>
    <?php if ($f['utilization'] !== null): ?><div class="pj-bar pj-bar-hours mb-3 <?php echo $f['over_budget'] ? 'pj-bar-over' : ''; ?>"><span style="width: <?php echo min(100, $f['utilization']); ?>%"></span></div><?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-7">
            <div class="table-responsive">
                <table class="table ts-table align-middle mb-1">
                    <thead><tr><th></th><th class="text-end">Estimated</th><th class="text-end">Actual</th><th class="text-end">Difference</th></tr></thead>
                    <tbody>
                        <tr><td>Cost</td><td class="text-end"><?php echo $fM($f['estimated_cost']); ?></td><td class="text-end"><?php echo $fM($f['actual_cost']); ?></td><td class="text-end <?php echo $f['cost_variance'] === null ? '' : $fTone(-$f['cost_variance']); ?>"><?php echo $fM($f['cost_variance']); ?></td></tr>
                        <tr><td>Selling price</td><td class="text-end"><?php echo $fM($f['estimated_price']); ?></td><td class="text-end"><?php echo $fM($f['revenue']); ?></td><td class="text-end"><?php echo $fM($f['revenue'] !== null && $f['estimated_price'] !== null ? $f['revenue'] - $f['estimated_price'] : null); ?></td></tr>
                        <tr class="ts-total-row"><td>Profit</td><td class="text-end"><?php echo $fM($f['estimated_profit']); ?></td><td class="text-end <?php echo $fTone($f['actual_profit']); ?>"><?php echo $fM($f['actual_profit']); ?></td><td class="text-end <?php echo $fTone($f['profit_variance']); ?>"><?php echo $fM($f['profit_variance']); ?></td></tr>
                        <tr><td>Profit margin</td><td class="text-end"><?php echo $fP($f['estimated_margin']); ?></td><td class="text-end <?php echo $fTone($f['actual_margin']); ?>"><?php echo $fP($f['actual_margin']); ?></td><td class="text-end"><?php echo $fDiff === null ? '—' : $fP($fDiff); ?></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pj-meta">
                <?php if ($f['revenue'] === null): ?>Set a markup or an agreed price to see the profit.
                <?php else: ?>Actual profit = <?php echo $fRevenueNote; ?> − cost recorded so far<?php echo $project->status !== 'completed' ? ', so it falls as work continues' : ''; ?>.<?php endif; ?>
                <?php if ($f['price_at_actual'] !== null): ?> At <?php echo $fP($f['markup']); ?> markup, today's cost would sell for <?php echo $fM($f['price_at_actual']); ?>.<?php endif; ?>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="table-responsive">
                <table class="table ts-table align-middle mb-0">
                    <thead><tr><th>Where the cost comes from</th><th class="text-end">Hours</th><th class="text-end">Cost</th></tr></thead>
                    <tbody>
                        <?php if ($can_see_rates): ?>
                            <?php foreach ($f['people'] as $fPerson): ?>
                                <tr><td><?php echo htmlspecialchars($fPerson['name']); ?></td><td class="text-end"><?php echo ProjectCostService::hours($fPerson['minutes']); ?></td>
                                    <td class="text-end"><?php echo $fPerson['unrated_minutes'] === $fPerson['minutes'] ? '<span class="pj-overdue">No rate</span>' : $fM($fPerson['cost']); ?></td></tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        <tr class="fw-semibold"><td>Employee cost</td><td class="text-end"><?php echo ProjectCostService::hours($f['minutes']); ?></td><td class="text-end"><?php echo $fM($f['labour']); ?></td></tr>
                        <tr class="fw-semibold"><td>Project expenses</td><td></td><td class="text-end"><?php echo $fM($f['expenses']); ?></td></tr>
                        <tr class="ts-total-row"><td>Total project cost</td><td></td><td class="text-end"><?php echo $fM($f['actual_cost']); ?></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <h6 class="fw-bold mt-4 mb-3"><i class="fa-solid fa-receipt me-2 text-primary"></i>Project expenses</h6>
    <?php if ($can_edit_finance): ?>
    <form method="POST" action="index.php?route=projects/addExpense/<?php echo $pjId; ?>" class="row g-2 align-items-end mb-3">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <?php $exId = 'pe'; $exRow = null; require APPROOT . '/views/projects/_expense_fields.php'; ?>
        <div class="col-6 col-md-3"><label class="ts-label" for="pe-date">Date</label><input type="date" class="form-control form-control-sm" id="pe-date" name="expense_date" required max="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>"></div>
        <div class="col-md-6"><label class="ts-label" for="pe-notes">Notes</label><input class="form-control form-control-sm" id="pe-notes" name="notes" maxlength="500"></div>
        <div class="col-6 col-md-3"><button class="btn btn-sm btn-primary w-100" type="submit"><i class="fa-solid fa-plus me-1"></i>Add expense</button></div>
    </form>
    <?php endif; ?>
    <?php if (empty($project_expenses)): ?>
        <div class="ts-muted">No expenses assigned to this project.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead><tr><th>Date</th><th>Expense</th><th>Category</th><th class="text-end">Amount</th><?php if ($can_edit_finance): ?><th></th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($project_expenses as $fE): ?>
                <tr>
                    <td class="text-nowrap"><?php echo date('M d, Y', strtotime($fE->expense_date)); ?></td>
                    <td><?php echo htmlspecialchars($fE->title); ?><?php if ($fE->recurring_id): ?> <i class="fa-solid fa-repeat text-primary small" title="Posted by a recurring expense"></i><?php endif; ?>
                        <div class="ts-desc"><?php echo htmlspecialchars(implode(' · ', array_filter([$fE->vendor, $fE->notes]))); ?></div></td>
                    <td><?php echo ProjectCostService::CATEGORIES[$fE->category]; ?></td>
                    <td class="text-end text-nowrap"><?php echo $fM((float) $fE->amount); ?></td>
                    <?php if ($can_edit_finance): ?>
                    <td class="text-end"><form method="POST" action="index.php?route=projects/voidExpense/<?php echo $pjId; ?>" onsubmit="return confirm('Remove this expense from the project cost?');">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="expense_id" value="<?php echo (int) $fE->expense_id; ?>">
                        <button class="btn btn-sm btn-outline-danger" type="submit" title="Remove" aria-label="Remove expense"><i class="fa-solid fa-trash"></i></button>
                    </form></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
