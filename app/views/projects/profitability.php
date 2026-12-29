<?php
/** Profitability of every visible project, estimated against actual. */
require APPROOT . '/views/projects/_styles.php';
require APPROOT . '/views/projects/_flash.php';
$pfM = fn($v) => ProjectCostService::money($v);
$pfP = fn($v) => ProjectCostService::percent($v);
$pfTone = fn($v) => $v === null ? '' : ($v < 0 ? 'text-danger' : 'text-success');
$pfQs = 'index.php?route=projects/profitability' . ($status !== '' ? '&status=' . $status : '');
$pfNet = $opex !== null ? $totals['actual_profit'] - $opex : null;
$pfUnrated = array_sum(array_column($figures, 'unrated_minutes'));
?>
<div class="ts-card mb-4">
    <div class="ts-header flex-wrap">
        <i class="fa-solid fa-scale-balanced"></i>
        <h4>Project Profitability</h4>
        <div class="ms-auto d-flex flex-wrap gap-2">
            <?php if (PermissionService::can('pay_rates', 'manage')): ?><a href="index.php?route=projects/rates" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-user-clock me-1"></i>Hourly rates</a><?php endif; ?>
            <?php foreach (['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $pfK => $pfL): ?><a href="<?php echo htmlspecialchars("{$pfQs}&format={$pfK}"); ?>" class="btn btn-sm btn-outline-secondary"><?php echo $pfL; ?></a><?php endforeach; ?>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <?php foreach (['', ...CheckinService::PROJECT_STATUSES] as $pfS): ?>
            <a href="index.php?route=projects/profitability<?php echo $pfS !== '' ? '&amp;status=' . $pfS : ''; ?>" class="btn btn-sm <?php echo $status === $pfS ? 'btn-primary' : 'btn-outline-secondary'; ?>"><?php echo $pfS === '' ? 'All' : ucfirst(str_replace('_', ' ', $pfS)); ?></a>
        <?php endforeach; ?>
    </div>
    <?php if ($pfUnrated > 0): ?>
        <div class="ts-notice ts-notice-danger"><i class="fa-solid fa-triangle-exclamation me-2"></i><?php echo ProjectCostService::hours($pfUnrated); ?> of work has no hourly rate and is missing from these costs.</div>
    <?php endif; ?>
    <?php if (empty($projects)): ?>
        <div class="ts-empty">No projects to report on.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead><tr><th>Project</th><th class="text-end">Est. Hours</th><th class="text-end">Actual Hours</th><th>Limit Status</th><th class="text-end">Budget</th><th class="text-end">Salaries Cost</th><th class="text-end">Expenses</th><th class="text-end">Total Cost</th><th class="text-end">Budget Used</th><th class="text-end">Markup</th><th class="text-end">Revenue</th><th class="text-end">Est. Profit</th><th class="text-end">Actual Profit</th><th class="text-end">Margin</th></tr></thead>
            <tbody>
            <?php
                $pfBadges = [
                    'exceeding' => ['Exceeding limit', 'bg-danger-subtle text-danger'],
                    'near'      => ['Near limit', 'bg-warning-subtle text-warning-emphasis'],
                    'within'    => ['Within limit', 'bg-success-subtle text-success'],
                    'unset'     => ['No limit set', 'bg-secondary-subtle text-secondary'],
                ];
                foreach ($projects as $pfProject): $pfF = $figures[(int) $pfProject->project_id]; [$pfBLabel, $pfBCls] = $pfBadges[$pfF['limit_status'] ?? 'unset'];
            ?>
                <tr>
                    <td><a href="index.php?route=projects/show/<?php echo (int) $pfProject->project_id; ?>#finance"><?php echo htmlspecialchars($pfProject->name); ?></a><div class="pj-meta"><?php echo htmlspecialchars(str_replace('_', ' ', $pfProject->status)); ?></div></td>
                    <td class="text-end"><?php echo $pfF['budget_hours'] !== null ? round($pfF['budget_hours'], 1) . 'h' : '—'; ?></td>
                    <td class="text-end <?php echo !empty($pfF['over_hours']) ? 'pj-overdue' : ''; ?>"><?php echo ProjectCostService::hours($pfF['minutes']); ?></td>
                    <td><span class="badge <?php echo $pfBCls; ?>"><?php echo $pfBLabel; ?></span></td>
                    <td class="text-end"><?php echo $pfM($pfF['budget']); ?></td>
                    <td class="text-end"><?php echo $pfM($pfF['labour']); ?></td>
                    <td class="text-end"><?php echo $pfM($pfF['expenses']); ?></td>
                    <td class="text-end fw-semibold"><?php echo $pfM($pfF['actual_cost']); ?></td>
                    <td class="text-end <?php echo $pfF['over_budget'] ? 'pj-overdue' : ''; ?>"><?php echo $pfP($pfF['utilization']); ?></td>
                    <td class="text-end"><?php echo $pfP($pfF['markup']); ?></td>
                    <td class="text-end"><?php echo $pfM($pfF['revenue']); ?></td>
                    <td class="text-end"><?php echo $pfM($pfF['estimated_profit']); ?></td>
                    <td class="text-end fw-semibold <?php echo $pfTone($pfF['actual_profit']); ?>"><?php echo $pfM($pfF['actual_profit']); ?></td>
                    <td class="text-end"><?php echo $pfP($pfF['actual_margin']); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="ts-total-row"><td>Total</td><td></td><td class="text-end"><?php echo ProjectCostService::hours(array_sum(array_column($figures, 'minutes'))); ?></td><td></td><td class="text-end"><?php echo $pfM($totals['budget']); ?></td><td class="text-end"><?php echo $pfM($totals['labour']); ?></td><td class="text-end"><?php echo $pfM($totals['expenses']); ?></td><td class="text-end"><?php echo $pfM($totals['actual_cost']); ?></td><td class="text-end"><?php echo $pfP($totals['utilization']); ?></td><td></td><td></td><td class="text-end"><?php echo $pfM($totals['estimated_profit']); ?></td><td class="text-end"><?php echo $pfM($totals['actual_profit']); ?></td><td></td></tr>
                <?php if ($opex !== null): ?>
                <tr><td colspan="12">Company operations (OPEX), not assigned to any project</td><td class="text-end"><?php echo $pfM(-$opex); ?></td><td></td></tr>
                <tr class="ts-total-row"><td colspan="12">Profit after OPEX</td><td class="text-end <?php echo $pfTone($pfNet); ?>"><?php echo $pfM($pfNet); ?></td><td></td></tr>
                <?php endif; ?>
            </tfoot>
        </table>
    </div>
    <div class="pj-meta mt-3">
        Total cost = recorded hours × hourly rate + expenses assigned to the project. Revenue is the agreed price or, without one, the estimated cost plus markup. A dash means the figure cannot be calculated yet.
        <?php if ($totals['without_revenue']): ?><?php echo (int) $totals['without_revenue']; ?> project<?php echo $totals['without_revenue'] === 1 ? ' has' : 's have'; ?> no price yet and <?php echo $totals['without_revenue'] === 1 ? 'is' : 'are'; ?> left out of the profit totals.<?php endif; ?>
    </div>
    <?php endif; ?>
</div>
