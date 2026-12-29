<?php
/** Hourly cost rates per employee. Only for people with pay_rates.manage. */
require APPROOT . '/views/projects/_styles.php';
require APPROOT . '/views/projects/_flash.php';
?>
<div class="ts-card mb-4">
    <div class="ts-header flex-wrap">
        <i class="fa-solid fa-user-clock"></i>
        <h4>Hourly Cost Rates</h4>
        <a href="index.php?route=projects/profitability" class="btn btn-sm btn-outline-secondary ms-auto"><i class="fa-solid fa-arrow-left me-1"></i>Profitability</a>
    </div>
    <p class="ts-muted">Employee cost on a project is recorded hours × this rate. Without a rate set here, it is the monthly salary divided by the paid hours in a month. A new rate applies from its start date, so earlier work keeps its cost.</p>
    <form method="POST" action="index.php?route=projects/rates" class="row g-2 align-items-end mb-4">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <div class="col-7 col-md-3"><label class="ts-label" for="rt-hours">Paid hours in a month</label><input class="form-control form-control-sm" id="rt-hours" name="monthly_hours" inputmode="decimal" required value="<?php echo rtrim(rtrim(number_format($monthly_hours, 2, '.', ''), '0'), '.'); ?>"></div>
        <div class="col-5 col-md-2"><button class="btn btn-sm btn-outline-primary w-100" type="submit">Save hours</button></div>
    </form>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead><tr><th>Employee</th><th class="text-end">Rate today</th><th>Based on</th><th>Set a rate</th></tr></thead>
            <tbody>
            <?php foreach ($people as $rtU): ?>
                <tr>
                    <td><div class="fw-semibold"><?php echo htmlspecialchars($rtU->name); ?></div><div class="pj-meta"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $rtU->role_name))); ?></div></td>
                    <td class="text-end text-nowrap"><?php echo $rtU->rate === null ? '—' : ProjectCostService::money($rtU->rate) . '/h'; ?></td>
                    <td>
                        <?php if ($rtU->source === 'missing'): ?><span class="pj-overdue">No rate or salary</span>
                        <?php elseif ($rtU->source === 'set'): ?>Set from <?php echo date('M d, Y', strtotime($rtU->set_from)); ?>
                        <?php else: ?>Salary<?php endif; ?>
                        <?php if ($rtU->next_from): ?><div class="pj-meta">Changes on <?php echo date('M d, Y', strtotime($rtU->next_from)); ?></div><?php endif; ?>
                    </td>
                    <td>
                        <form method="POST" action="index.php?route=projects/rates" class="d-flex flex-nowrap gap-2">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="user_id" value="<?php echo (int) $rtU->user_id; ?>">
                            <input class="form-control form-control-sm pj-rate-input" name="hourly_rate" inputmode="decimal" required placeholder="₹ per hour" aria-label="Hourly rate for <?php echo htmlspecialchars($rtU->name); ?>">
                            <input type="date" class="form-control form-control-sm pj-rate-input" name="effective_from" required value="<?php echo date('Y-m-01'); ?>" aria-label="Starts on">
                            <button class="btn btn-sm btn-primary" type="submit">Set</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
