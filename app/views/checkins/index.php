<?php
/** My Tasks — open assigned tasks with an update form, plus the last 7 days of updates. */
require APPROOT . '/views/projects/_styles.php';
require APPROOT . '/views/projects/_flash.php';
$ciSuggest = intdiv($suggested, 60) . ':' . str_pad((string) ($suggested % 60), 2, '0', STR_PAD_LEFT);
?>

<div class="row g-4">
    <div class="col-xl-8">
        <div class="ts-card">
            <div class="ts-header">
                <i class="fa-solid fa-list-check"></i>
                <h4>My Tasks</h4>
                <div class="ms-auto d-flex gap-2">
                    <a href="index.php?route=timesheets/index&week=<?php echo urlencode($week_start); ?>" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-business-time me-1"></i>My Timesheet</a>
                    <a href="index.php?route=projects/index" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-diagram-project me-1"></i>Projects</a>
                </div>
            </div>

            <div class="ts-notice ts-notice-info">
                <i class="fa-solid fa-bell me-2"></i>
                While you're checked in, you'll be asked every hour what you worked on. Each update moves the task forward and is
                <strong>added to your timesheet automatically</strong>.
                <?php if ($last_checkin): ?>Last update: <?php echo date('h:i A', strtotime($last_checkin)); ?>.<?php endif; ?>
                <?php if (!$checked_in): ?><br><span class="pj-overdue">You're not checked in right now, so hourly reminders are paused.</span><?php endif; ?>
            </div>

            <?php if (empty($tasks)): ?>
                <div class="ts-empty"><i class="fa-solid fa-mug-hot fa-2x d-block mb-2"></i>No open tasks assigned to you.</div>
            <?php else: ?>
                <?php foreach ($tasks as $ciT): ?>
                    <?php $ciLate = strtotime($ciT->deadline) < time(); ?>
                    <div class="pj-card mb-3">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <div class="fw-bold"><?php echo htmlspecialchars($ciT->title); ?></div>
                                <div class="pj-meta">
                                    <i class="fa-solid fa-diagram-project me-1"></i><?php echo htmlspecialchars($ciT->project_name ?? 'General'); ?>
                                    · <span class="pj-prio-<?php echo htmlspecialchars($ciT->priority); ?>"><?php echo ucfirst($ciT->priority); ?></span>
                                    · <span class="<?php echo $ciLate ? 'pj-overdue' : ''; ?>">Due <?php echo date('M d, h:i A', strtotime($ciT->deadline)); ?></span>
                                </div>
                            </div>
                            <span class="ts-status ts-status-<?php echo htmlspecialchars($ciT->status); ?>"><?php echo str_replace('_', ' ', $ciT->status); ?></span>
                        </div>
                        <div class="pj-bar"><span style="width: <?php echo (int) $ciT->progress_percent; ?>%"></span></div>

                        <form method="POST" action="index.php?route=checkins/submit" class="row g-2 align-items-end mt-1">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="task_id" value="<?php echo (int) $ciT->task_id; ?>">
                            <input type="hidden" name="source" value="manual">
                            <div class="col-6 col-md-3">
                                <label class="ts-label">Status</label>
                                <select class="form-select form-select-sm ci-status" name="work_status">
                                    <option value="in_progress">In progress</option>
                                    <option value="blocked">Blocked</option>
                                    <option value="completed">Completed</option>
                                </select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="ts-label">Progress %</label>
                                <input type="number" class="form-control form-control-sm ci-progress" name="progress" min="0" max="100" value="<?php echo (int) $ciT->progress_percent; ?>" required>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="ts-label">Time spent</label>
                                <input type="text" class="form-control form-control-sm" name="duration" value="<?php echo $ciSuggest; ?>" required title="1:00, 1.5 or 45m">
                            </div>
                            <div class="col-12 col-md-5">
                                <label class="ts-label">What did you do?</label>
                                <input type="text" class="form-control form-control-sm" name="note" maxlength="2000" required placeholder="e.g. Finished the login API, started tests">
                            </div>
                            <div class="col-12 text-end"><button type="submit" class="btn btn-sm btn-primary"><i class="fa-solid fa-paper-plane me-1"></i>Send Update</button></div>
                        </form>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-xl-4">
        <div class="ts-card">
            <h6 class="fw-bold mb-3"><i class="fa-solid fa-clock-rotate-left me-2 text-primary"></i>My Updates (last 7 days)</h6>
            <?php if (empty($recent)): ?>
                <div class="ts-muted">No updates yet.</div>
            <?php else: ?>
                <ul class="pj-feed">
                    <?php foreach ($recent as $ciC): ?>
                        <li class="pj-f-<?php echo htmlspecialchars($ciC->work_status); ?>">
                            <strong><?php echo htmlspecialchars($ciC->task_title); ?></strong>
                            <div class="pj-meta"><?php echo htmlspecialchars($ciC->project_name ?? 'General'); ?> · <?php echo (int) $ciC->progress_percent; ?>% · <?php echo TimesheetService::formatMinutes((int) $ciC->minutes); ?>
                                <?php if ($ciC->timesheet_entry_id): ?> · <i class="fa-solid fa-check text-success" title="Added to timesheet"></i> timesheet<?php endif; ?>
                            </div>
                            <div class="ts-desc"><?php echo htmlspecialchars($ciC->note); ?></div>
                            <div class="pj-meta"><?php echo date('D M d, h:i A', strtotime($ciC->created_at)); ?></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('.ci-status').forEach(function (sel) {
    sel.addEventListener('change', function () {
        var p = sel.closest('form').querySelector('.ci-progress');
        if (sel.value === 'completed') { p.value = 100; }
    });
});
</script>
