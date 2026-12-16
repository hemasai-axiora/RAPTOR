<?php
/** Timesheet Approvals — manager queue of submitted weeks + recently reviewed. */
require APPROOT . '/views/timesheets/_styles.php';
?>

<?php foreach (['success' => 'ok', 'error' => 'danger'] as $tsKey => $tsCls): ?>
    <?php if (!empty($_SESSION['timesheet_' . $tsKey])): ?>
        <div class="ts-notice ts-notice-<?php echo $tsCls; ?> alert alert-dismissible fade show" role="alert">
            <?php echo htmlspecialchars($_SESSION['timesheet_' . $tsKey]); unset($_SESSION['timesheet_' . $tsKey]); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
<?php endforeach; ?>

<div class="ts-card mb-4">
    <div class="ts-header">
        <i class="fa-solid fa-user-check"></i>
        <h4>Pending Timesheet Approvals (<?php echo count($pending); ?>)</h4>
        <a href="index.php?route=timesheets/index" class="btn btn-sm btn-outline-primary ms-auto"><i class="fa-solid fa-business-time me-1"></i>My Timesheet</a>
    </div>

    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead>
                <tr><th>Employee</th><th>Department</th><th>Week</th><th>Entries</th><th>Total</th><th>Submitted</th><th class="text-end">Action</th></tr>
            </thead>
            <tbody>
            <?php if (empty($pending)): ?>
                <tr><td colspan="7" class="ts-empty"><i class="fa-solid fa-circle-check fa-2x d-block mb-2 text-success"></i>No timesheets waiting for your approval.</td></tr>
            <?php else: ?>
                <?php foreach ($pending as $tsS): ?>
                <tr>
                    <td class="fw-semibold"><?php echo htmlspecialchars($tsS->employee_name); ?></td>
                    <td><?php echo htmlspecialchars($tsS->department ?? 'General'); ?></td>
                    <td class="text-nowrap"><?php echo date('M d', strtotime($tsS->week_start)); ?> – <?php echo date('M d, Y', strtotime($tsS->week_end)); ?></td>
                    <td><?php echo (int) $tsS->entry_count; ?></td>
                    <td class="fw-bold"><?php echo TimesheetService::formatMinutes((int) $tsS->total_minutes); ?></td>
                    <td class="ts-muted text-nowrap"><?php echo $tsS->submitted_at ? date('M d, h:i A', strtotime($tsS->submitted_at)) : '—'; ?></td>
                    <td class="text-end">
                        <a href="index.php?route=timesheets/review/<?php echo (int) $tsS->timesheet_id; ?>" class="btn btn-sm btn-primary">
                            <i class="fa-solid fa-gavel me-1"></i>Review
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="ts-card">
    <div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-3">
        <h6 class="fw-bold mb-0"><i class="fa-solid fa-clock-rotate-left me-2 text-primary"></i>Recently Reviewed</h6>
        <form method="GET" class="d-flex gap-2 align-items-end">
            <input type="hidden" name="route" value="timesheets/export">
            <div><label class="ts-label" for="ts-from">From</label><input type="date" id="ts-from" name="from" class="form-control form-control-sm" value="<?php echo date('Y-m-d', strtotime('-29 days')); ?>"></div>
            <div><label class="ts-label" for="ts-to">To</label><input type="date" id="ts-to" name="to" class="form-control form-control-sm" value="<?php echo date('Y-m-d'); ?>"></div>
            <button type="submit" class="btn btn-sm btn-outline-success"><i class="fa-solid fa-file-csv me-1"></i>Export CSV</button>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <thead>
                <tr><th>Employee</th><th>Week</th><th>Total</th><th>Status</th><th>Reviewed by</th><th>Reviewed</th><th class="text-end"></th></tr>
            </thead>
            <tbody>
            <?php if (empty($reviewed)): ?>
                <tr><td colspan="7" class="ts-empty">Nothing reviewed yet.</td></tr>
            <?php else: ?>
                <?php foreach ($reviewed as $tsS): ?>
                <tr>
                    <td class="fw-semibold"><?php echo htmlspecialchars($tsS->employee_name); ?></td>
                    <td class="text-nowrap"><?php echo date('M d', strtotime($tsS->week_start)); ?> – <?php echo date('M d, Y', strtotime($tsS->week_end)); ?></td>
                    <td><?php echo TimesheetService::formatMinutes((int) $tsS->total_minutes); ?></td>
                    <td><span class="ts-status ts-status-<?php echo htmlspecialchars($tsS->status); ?>"><?php echo htmlspecialchars($tsS->status); ?></span></td>
                    <td><?php echo htmlspecialchars($tsS->approver_name ?? '—'); ?></td>
                    <td class="ts-muted text-nowrap"><?php echo $tsS->reviewed_at ? date('M d, h:i A', strtotime($tsS->reviewed_at)) : '—'; ?></td>
                    <td class="text-end"><a href="index.php?route=timesheets/review/<?php echo (int) $tsS->timesheet_id; ?>" class="btn btn-sm btn-outline-secondary">View</a></td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
