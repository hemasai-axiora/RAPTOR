<?php
/** My Timesheet History — searchable log of all worked hours. */
require APPROOT . '/views/timesheets/_styles.php';
$totalHrs = round(((int)($total_minutes ?? 0)) / 60, 1);
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="mb-0 fw-bold" style="color: var(--text-primary);">My Timesheet History</h4>
        <div class="ts-muted">Browse and search all your logged hours.</div>
    </div>
    <div class="d-flex gap-2">
        <?php if (!empty($is_reviewer)): ?>
            <a href="index.php?route=timesheets/approvals" class="btn btn-sm btn-outline-secondary">
                <i class="fa-solid fa-user-check me-1"></i>Team Approvals
            </a>
        <?php endif; ?>
        <a href="index.php?route=timesheets/index" class="btn btn-sm btn-primary">
            <i class="fa-solid fa-calendar-plus me-1"></i>Log Hours
        </a>
    </div>
</div>

<div class="row g-3 mb-4 align-items-stretch">
    <div class="col-lg-8">
        <div class="ts-card h-100 d-flex align-items-center">
            <form method="GET" action="index.php" class="row g-2 w-100 align-items-end">
                <input type="hidden" name="route" value="timesheets/history">
                <div class="col-md-5">
                    <label class="ts-label" for="ts-hist-q">Search Details</label>
                    <input type="text" id="ts-hist-q" name="q" class="form-control form-control-sm"
                           placeholder="Search in description, project, or task..." value="<?php echo htmlspecialchars($q ?? ''); ?>">
                </div>
                <div class="col-md-4">
                    <label class="ts-label" for="ts-hist-month">Filter Month</label>
                    <input type="month" id="ts-hist-month" name="month" class="form-control form-control-sm"
                           value="<?php echo htmlspecialchars($month ?? ''); ?>">
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-secondary flex-fill">Filter</button>
                    <a href="index.php?route=timesheets/history" class="btn btn-sm btn-outline-secondary">Reset</a>
                </div>
            </form>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="ts-card h-100 text-center d-flex flex-column justify-content-center" style="background: rgba(16, 185, 129, 0.08); border-color: rgba(16, 185, 129, 0.25);">
            <div class="ts-label mb-1" style="color: #059669;">TOTAL WORKED HOURS</div>
            <div class="fs-3 fw-bold" style="color: #059669;"><?php echo number_format($totalHrs, 1); ?> hrs</div>
            <div class="ts-muted">Based on active filters</div>
        </div>
    </div>
</div>

<div class="ts-card">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr class="ts-label">
                    <th>Date</th>
                    <th>Project / Task</th>
                    <th>Worked Hours</th>
                    <th>Description</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($entries)): ?>
                <tr>
                    <td colspan="5" class="text-center py-4 ts-muted">No timesheet entries found for the selected filter.</td>
                </tr>
            <?php else: foreach ($entries as $e):
                $hrs = round(((int)$e->minutes) / 60, 1);
                $st = $e->sheet_status ?? 'draft';
            ?>
                <tr>
                    <td class="text-nowrap fw-semibold"><?php echo htmlspecialchars($e->work_date); ?></td>
                    <td>
                        <div class="fw-semibold"><?php echo htmlspecialchars($e->project); ?></div>
                        <?php if (!empty($e->task)): ?>
                            <div class="ts-muted"><?php echo htmlspecialchars($e->task); ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1">
                            <?php echo number_format($hrs, 1); ?> hrs
                        </span>
                    </td>
                    <td style="max-width: 420px;"><?php echo htmlspecialchars($e->description); ?></td>
                    <td>
                        <span class="ts-status ts-status-<?php echo htmlspecialchars($st); ?>">
                            <?php echo htmlspecialchars(ucfirst($st)); ?>
                        </span>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
