<?php
/** Review a single timesheet (manager) or view it read-only (owner). */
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

<div class="row g-4">
    <div class="col-xl-9">
        <div class="ts-card">
            <div class="ts-header">
                <i class="fa-solid fa-file-signature"></i>
                <h4><?php echo htmlspecialchars($sheet->employee_name); ?> — <?php echo date('M d', strtotime($sheet->week_start)); ?> to <?php echo date('M d, Y', strtotime($sheet->week_end)); ?></h4>
                <a href="index.php?route=timesheets/<?php echo $active_tab === 'timesheets' ? 'index&week=' . urlencode($sheet->week_start) : 'approvals'; ?>" class="btn btn-sm btn-outline-primary ms-auto">
                    <i class="fa-solid fa-arrow-left me-1"></i>Back
                </a>
            </div>

            <div class="d-flex flex-wrap gap-4 mb-3">
                <div><span class="ts-label">Status</span><span class="ts-status ts-status-<?php echo htmlspecialchars($sheet->status); ?>"><?php echo htmlspecialchars($sheet->status); ?></span></div>
                <div><span class="ts-label">Total logged</span><strong><?php echo TimesheetService::formatMinutes((int) $sheet->total_minutes); ?></strong></div>
                <div><span class="ts-label">Total clocked</span><strong><?php echo TimesheetService::formatMinutes(array_sum($attendance)); ?></strong></div>
                <div><span class="ts-label">Department</span><?php echo htmlspecialchars($sheet->department ?? 'General'); ?></div>
                <?php if ($sheet->submitted_at): ?>
                    <div><span class="ts-label">Submitted</span><?php echo date('M d, h:i A', strtotime($sheet->submitted_at)); ?></div>
                <?php endif; ?>
            </div>

            <?php if (!empty($sheet->employee_notes)): ?>
                <div class="ts-notice ts-notice-info"><i class="fa-solid fa-comment me-2"></i><strong>Employee note:</strong> <?php echo htmlspecialchars($sheet->employee_notes); ?></div>
            <?php endif; ?>

            <?php require APPROOT . '/views/timesheets/_week_summary.php'; ?>

            <div class="table-responsive">
                <table class="table ts-table align-middle mb-0">
                    <thead><tr><th>Date</th><th>Project</th><th>Task &amp; Details</th><th>Billable</th><th class="text-end">Time</th></tr></thead>
                    <tbody>
                    <?php if (empty($entries)): ?>
                        <tr><td colspan="5" class="ts-empty">No entries.</td></tr>
                    <?php else: ?>
                        <?php foreach ($entries as $tsE): ?>
                        <tr>
                            <td class="text-nowrap"><?php echo date('D, M d', strtotime($tsE->work_date)); ?></td>
                            <td><?php echo htmlspecialchars($tsE->project); ?></td>
                            <td>
                                <div class="fw-semibold"><?php echo htmlspecialchars($tsE->task); ?><?php if (!empty($tsE->is_auto)): ?> <span class="ts-tag ts-tag-leave" title="Written automatically from hourly task updates"><i class="fa-solid fa-robot me-1"></i>From updates</span><?php endif; ?></div>
                                <?php if (!empty($tsE->description)): ?><div class="ts-desc"><?php echo htmlspecialchars($tsE->description); ?></div><?php endif; ?>
                            </td>
                            <td><?php echo $tsE->billable ? '<i class="fa-solid fa-check text-success"></i>' : '<span class="ts-muted">—</span>'; ?></td>
                            <td class="text-end fw-bold text-nowrap"><?php echo TimesheetService::formatMinutes((int) $tsE->minutes); ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="ts-total-row"><td colspan="4">Week total</td><td class="text-end"><?php echo TimesheetService::formatMinutes((int) $sheet->total_minutes); ?></td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($can_review): ?>
            <form method="POST" id="ts-review-form" class="mt-4">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <label class="ts-label" for="ts-comments">Comments (required when rejecting)</label>
                <textarea class="form-control mb-3" id="ts-comments" name="comments" rows="3" maxlength="1000" placeholder="Feedback for the employee…"></textarea>
                <div class="d-flex justify-content-end gap-2">
                    <button type="submit" class="btn btn-outline-danger" id="ts-reject-btn"
                            formaction="index.php?route=timesheets/reject/<?php echo (int) $sheet->timesheet_id; ?>">
                        <i class="fa-solid fa-rotate-left me-1"></i>Reject &amp; Send Back
                    </button>
                    <button type="submit" class="btn btn-success"
                            formaction="index.php?route=timesheets/approve/<?php echo (int) $sheet->timesheet_id; ?>">
                        <i class="fa-solid fa-circle-check me-1"></i>Approve
                    </button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-xl-3">
        <div class="ts-card">
            <h6 class="fw-bold mb-3"><i class="fa-solid fa-clock-rotate-left me-2 text-primary"></i>Approval History</h6>
            <?php if (empty($history)): ?>
                <div class="ts-muted">No activity yet.</div>
            <?php else: ?>
                <ul class="ts-history">
                    <?php foreach ($history as $tsH): ?>
                        <li class="ts-h-<?php echo htmlspecialchars($tsH->action); ?>">
                            <strong><?php echo htmlspecialchars(ucfirst($tsH->action)); ?></strong> by <?php echo htmlspecialchars($tsH->actor_name); ?>
                            <div class="ts-muted"><?php echo date('M d, h:i A', strtotime($tsH->created_at)); ?></div>
                            <?php if (!empty($tsH->comments)): ?><div class="ts-desc">“<?php echo htmlspecialchars($tsH->comments); ?>”</div><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var rejectBtn = document.getElementById('ts-reject-btn');
    if (!rejectBtn) { return; }
    rejectBtn.addEventListener('click', function (e) {
        var c = document.getElementById('ts-comments');
        if (!c.value.trim()) {
            e.preventDefault();
            c.classList.add('is-invalid');
            c.focus();
        }
    });
});
</script>
