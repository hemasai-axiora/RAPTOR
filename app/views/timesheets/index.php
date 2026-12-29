<?php
/** My Timesheet — weekly work log with submit-for-approval. */
require APPROOT . '/views/timesheets/_styles.php';

$tsStatus  = $sheet->status ?? 'draft';
$tsTotal   = (int) ($sheet->total_minutes ?? 0);
$tsToday   = date('Y-m-d');
$tsDefault = ($tsToday >= $week_start && $tsToday <= $week_end) ? $tsToday : $week_start;
?>

<?php foreach (['success' => 'ok', 'error' => 'danger'] as $tsKey => $tsCls): ?>
    <?php if (!empty($_SESSION['timesheet_' . $tsKey])): ?>
        <div class="ts-notice ts-notice-<?php echo $tsCls; ?> alert alert-dismissible fade show" role="alert">
            <i class="fa-solid <?php echo $tsKey === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation'; ?> me-2"></i>
            <?php echo htmlspecialchars($_SESSION['timesheet_' . $tsKey]); unset($_SESSION['timesheet_' . $tsKey]); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
<?php endforeach; ?>

<div class="row g-4">
    <div class="col-xl-9">
        <div class="ts-card">
            <div class="ts-header">
                <i class="fa-solid fa-business-time"></i>
                <h4>My Timesheet</h4>
                <div class="ms-auto d-flex gap-2">
                    <a href="index.php?route=timesheets/history" class="btn btn-sm btn-outline-secondary">
                        <i class="fa-solid fa-clock-rotate-left me-1"></i>My Timesheet History
                    </a>
                    <?php if ($is_reviewer): ?>
                        <a href="index.php?route=timesheets/approvals" class="btn btn-sm btn-outline-primary">
                            <i class="fa-solid fa-user-check me-1"></i>Team Approvals
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Week navigation -->
            <div class="ts-week-nav">
                <a class="btn btn-sm btn-outline-secondary" href="index.php?route=timesheets/index&week=<?php echo urlencode($prev_week); ?>">
                    <i class="fa-solid fa-chevron-left me-1"></i>Previous
                </a>
                <div class="text-center">
                    <div class="ts-week-title">
                        <?php echo date('M d', strtotime($week_start)); ?> – <?php echo date('M d, Y', strtotime($week_end)); ?>
                    </div>
                    <span class="ts-status ts-status-<?php echo htmlspecialchars($tsStatus); ?>"><?php echo htmlspecialchars($tsStatus); ?></span>
                    <span class="ts-muted ms-2">Total: <strong><?php echo TimesheetService::formatMinutes($tsTotal); ?></strong></span>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" class="d-flex gap-1">
                        <input type="hidden" name="route" value="timesheets/index">
                        <input type="date" name="week" class="form-control form-control-sm" value="<?php echo htmlspecialchars($week_start); ?>" aria-label="Jump to week">
                        <button class="btn btn-sm btn-outline-secondary" type="submit" title="Go"><i class="fa-solid fa-arrow-right"></i></button>
                    </form>
                    <?php if (!$is_future_week): ?>
                    <a class="btn btn-sm btn-outline-secondary" href="index.php?route=timesheets/index&week=<?php echo urlencode($next_week); ?>">
                        Next<i class="fa-solid fa-chevron-right ms-1"></i>
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($is_future_week): ?>
                <div class="ts-notice ts-notice-info"><i class="fa-solid fa-circle-info me-2"></i>This week hasn't started yet — you can log work once it begins.</div>
            <?php elseif ($tsStatus === 'rejected'): ?>
                <div class="ts-notice ts-notice-danger">
                    <i class="fa-solid fa-rotate-left me-2"></i><strong>Sent back by <?php echo htmlspecialchars($sheet->approver_name ?? 'your manager'); ?>:</strong>
                    <?php echo htmlspecialchars($sheet->manager_comments ?? ''); ?> — update your entries and submit again.
                </div>
            <?php elseif ($tsStatus === 'submitted'): ?>
                <div class="ts-notice ts-notice-info d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span><i class="fa-solid fa-hourglass-half me-2"></i>Submitted on <?php echo date('M d, h:i A', strtotime($sheet->submitted_at)); ?> — waiting for manager approval.</span>
                    <form method="POST" action="index.php?route=timesheets/reopen" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="timesheet_id" value="<?php echo (int) $sheet->timesheet_id; ?>">
                        <input type="hidden" name="week_start" value="<?php echo htmlspecialchars($week_start); ?>">
                        <button type="submit" class="btn btn-sm btn-outline-primary">
                            <i class="fa-solid fa-plus me-1"></i>Add More Works (Reopen)
                        </button>
                    </form>
                </div>
            <?php elseif ($tsStatus === 'approved'): ?>
                <div class="ts-notice ts-notice-ok d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span><i class="fa-solid fa-circle-check me-2"></i>Approved by <?php echo htmlspecialchars($sheet->approver_name ?? 'manager'); ?> on <?php echo date('M d, Y', strtotime($sheet->reviewed_at)); ?>.<?php if (!empty($sheet->manager_comments)): ?> “<?php echo htmlspecialchars($sheet->manager_comments); ?>”<?php endif; ?></span>
                    <form method="POST" action="index.php?route=timesheets/reopen" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                        <input type="hidden" name="timesheet_id" value="<?php echo (int) $sheet->timesheet_id; ?>">
                        <input type="hidden" name="week_start" value="<?php echo htmlspecialchars($week_start); ?>">
                        <button type="submit" class="btn btn-sm btn-outline-primary">
                            <i class="fa-solid fa-plus me-1"></i>Add More Works (Reopen)
                        </button>
                    </form>
                </div>
            <?php endif; ?>

            <?php require APPROOT . '/views/timesheets/_week_summary.php'; ?>

            <!-- Log Hours (Manual Timesheet Entry) -->
            <?php if ($editable && !$is_future_week): ?>
            <div class="row g-3 mb-4">
                <div class="col-lg-6">
                    <div class="p-3 rounded-3 border h-100" style="border-color: var(--border-color); background: var(--surface-muted);">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <h6 class="fw-bold mb-0 text-primary"><i class="fa-regular fa-calendar-plus me-2"></i>Log Hours Form</h6>
                            <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="ts-cancel-edit">Cancel Edit</button>
                        </div>
                        <form method="POST" action="index.php?route=timesheets/saveEntry" id="ts-entry-form" class="row g-2">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="week_start" value="<?php echo htmlspecialchars($week_start); ?>">
                            <input type="hidden" name="entry_id" id="ts-entry-id" value="">
                            <input type="hidden" name="task_id" id="ts-task-id" value="">

                            <div class="col-12">
                                <label class="ts-label" for="ts-date">Select Date</label>
                                <input type="date" class="form-control form-control-sm" id="ts-date" name="work_date" required
                                       min="<?php echo htmlspecialchars($week_start); ?>" max="<?php echo htmlspecialchars(min($week_end, $tsToday)); ?>"
                                       value="<?php echo htmlspecialchars($tsDefault); ?>">
                            </div>

                            <div class="col-12">
                                <label class="ts-label" for="ts-assoc-task">Associated Task (Optional)</label>
                                <select class="form-select form-select-sm" id="ts-assoc-task">
                                    <option value="">-- No Specific Task / General Work --</option>
                                    <?php foreach (($user_tasks ?? []) as $ut): ?>
                                        <option value="<?php echo htmlspecialchars($ut->title); ?>"
                                                data-id="<?php echo (int) $ut->task_id; ?>"
                                                data-project="<?php echo htmlspecialchars($ut->project_name ?: 'General Work'); ?>">
                                            <?php echo htmlspecialchars($ut->title . (!empty($ut->project_name) ? ' (' . $ut->project_name . ')' : '')); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-sm-6">
                                <label class="ts-label" for="ts-project">Project / Client</label>
                                <input type="text" class="form-control form-control-sm" id="ts-project" name="project" maxlength="150" required list="ts-project-list" placeholder="e.g. General Work">
                            </div>
                            <div class="col-sm-6">
                                <label class="ts-label" for="ts-task">Task Title</label>
                                <input type="text" class="form-control form-control-sm" id="ts-task" name="task" maxlength="200" required list="ts-task-list" placeholder="What did you work on?">
                            </div>

                            <div class="col-sm-7">
                                <label class="ts-label" for="ts-duration">Worked Duration (Hours)</label>
                                <input type="text" class="form-control form-control-sm" id="ts-duration" name="duration" required placeholder="e.g. 8.5 or 1:30" title="Use 8.5, 2:30, or 2h 30m">
                            </div>
                            <div class="col-sm-5 d-flex align-items-end">
                                <div class="form-check mb-1">
                                    <input class="form-check-input" type="checkbox" id="ts-billable" name="billable" value="1">
                                    <label class="form-check-label ts-muted" for="ts-billable">Billable</label>
                                </div>
                            </div>

                            <div class="col-12">
                                <label class="ts-label" for="ts-desc">Description of Work</label>
                                <textarea class="form-control form-control-sm" id="ts-desc" name="description" rows="3" maxlength="2000" placeholder="Briefly describe what you worked on..."></textarea>
                            </div>

                            <div class="col-12 d-none" id="ts-extra-rows"></div>

                            <div class="col-12 d-flex gap-2 mt-2">
                                <button type="submit" class="btn btn-sm btn-primary flex-grow-1 fw-semibold" id="ts-save-btn">
                                    <i class="fa-solid fa-plus me-1"></i>Log Hours
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="ts-add-work-row" title="Add another work row">
                                    <i class="fa-solid fa-layer-group me-1"></i>+ Row
                                </button>
                            </div>

                            <datalist id="ts-project-list">
                                <option value="General Work">
                                <?php foreach (array_unique([...array_map(fn($p) => $p->name, $projects), ...array_map(fn($e) => $e->project, $entries)]) as $tsP): ?>
                                    <option value="<?php echo htmlspecialchars($tsP); ?>">
                                <?php endforeach; ?>
                            </datalist>
                            <datalist id="ts-task-list">
                                <?php foreach (($user_tasks ?? []) as $ut): ?>
                                    <option value="<?php echo htmlspecialchars($ut->title); ?>">
                                <?php endforeach; ?>
                            </datalist>
                        </form>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="p-3 rounded-3 border h-100 d-flex flex-column" style="border-color: var(--border-color); background: var(--surface-muted);">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <h6 class="fw-bold mb-0 text-primary"><i class="fa-regular fa-clock me-2"></i>Selected Day's Entries (Editable)</h6>
                            <span class="badge bg-primary-subtle text-primary rounded-pill" id="ts-day-badge"><?php echo htmlspecialchars($tsDefault); ?></span>
                        </div>
                        <div id="ts-day-entries" class="flex-grow-1 d-flex flex-column gap-2"></div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Entries table -->
            <div class="table-responsive">
                <table class="table ts-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Date</th><th>Project</th><th>Task &amp; Details</th><th>Billable</th><th class="text-end">Time</th>
                            <?php if ($editable): ?><th class="text-end">Actions</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($entries)): ?>
                        <tr><td colspan="<?php echo $editable ? 6 : 5; ?>" class="ts-empty">
                            <i class="fa-regular fa-clock fa-2x d-block mb-2"></i>No work logged for this week yet.
                        </td></tr>
                    <?php else: ?>
                        <?php foreach ($entries as $tsE):
                            $isLockedApproved = !empty($last_approved_at) && strtotime((string) ($tsE->updated_at ?? $tsE->created_at)) <= strtotime((string) $last_approved_at);
                        ?>
                        <tr>
                            <td class="text-nowrap"><?php echo date('D, M d', strtotime($tsE->work_date)); ?></td>
                            <td><?php echo htmlspecialchars($tsE->project); ?><?php if (!empty($tsE->project_id)): ?> <i class="fa-solid fa-link text-primary small" title="Counted in the man-hours of this project"></i><?php endif; ?></td>
                            <td>
                                <div class="fw-semibold"><?php echo htmlspecialchars($tsE->task); ?><?php if (!empty($tsE->is_auto)): ?> <span class="ts-tag ts-tag-leave" title="Written automatically from hourly task updates"><i class="fa-solid fa-robot me-1"></i>From updates</span><?php endif; ?></div>
                                <?php if (!empty($tsE->description)): ?><div class="ts-desc"><?php echo htmlspecialchars($tsE->description); ?></div><?php endif; ?>
                            </td>
                            <td><?php echo $tsE->billable ? '<i class="fa-solid fa-check text-success"></i>' : '<span class="ts-muted">—</span>'; ?></td>
                            <td class="text-end fw-bold text-nowrap"><?php echo TimesheetService::formatMinutes((int) $tsE->minutes); ?></td>
                            <?php if ($editable): ?>
                            <td class="text-end text-nowrap">
                                <?php if (!$isLockedApproved): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary ts-edit-btn"
                                            data-id="<?php echo (int) $tsE->entry_id; ?>"
                                            data-date="<?php echo htmlspecialchars($tsE->work_date); ?>"
                                            data-project="<?php echo htmlspecialchars($tsE->project); ?>"
                                            data-task="<?php echo htmlspecialchars($tsE->task); ?>"
                                            data-desc="<?php echo htmlspecialchars($tsE->description ?? ''); ?>"
                                            data-duration="<?php echo intdiv((int) $tsE->minutes, 60) . ':' . str_pad((string) ((int) $tsE->minutes % 60), 2, '0', STR_PAD_LEFT); ?>"
                                            data-billable="<?php echo (int) $tsE->billable; ?>" title="Edit">
                                        <i class="fa-solid fa-pen"></i>
                                    </button>
                                <?php else: ?>
                                    <span class="badge bg-success-subtle text-success" title="Already approved"><i class="fa-solid fa-lock me-1"></i>Approved</span>
                                <?php endif; ?>
                                <?php if (!empty($is_admin)): ?>
                                    <form method="POST" action="index.php?route=timesheets/deleteEntry/<?php echo (int) $tsE->entry_id; ?>" class="d-inline" onsubmit="return confirm('Delete this entry?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="ts-total-row">
                            <td colspan="4">Week total</td>
                            <td class="text-end"><?php echo TimesheetService::formatMinutes($tsTotal); ?></td>
                            <?php if ($editable): ?><td></td><?php endif; ?>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Submit -->
            <?php if ($editable && !empty($entries) && $sheet): ?>
            <form method="POST" action="index.php?route=timesheets/submit/<?php echo (int) $sheet->timesheet_id; ?>" class="mt-4 row g-2 align-items-end"
                  onsubmit="return confirm('Submit this week for approval? Entries will be locked until your manager reviews them.');">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <div class="col-md-9">
                    <label class="ts-label" for="ts-notes">Note to manager (optional)</label>
                    <input type="text" class="form-control form-control-sm" id="ts-notes" name="employee_notes" maxlength="1000" value="<?php echo htmlspecialchars($sheet->employee_notes ?? ''); ?>">
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-success w-100"><i class="fa-solid fa-paper-plane me-1"></i><?php echo $tsStatus === 'rejected' ? 'Re-submit' : 'Submit for Approval'; ?></button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Sidebar: history + recent weeks -->
    <div class="col-xl-3">
        <div class="ts-card mb-4">
            <h6 class="fw-bold mb-3"><i class="fa-solid fa-clock-rotate-left me-2 text-primary"></i>Approval History</h6>
            <?php if (empty($history)): ?>
                <div class="ts-muted">No activity for this week yet.</div>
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
        <div class="ts-card ts-recent">
            <h6 class="fw-bold mb-3"><i class="fa-solid fa-calendar-week me-2 text-primary"></i>Recent Weeks</h6>
            <?php if (empty($recent)): ?>
                <div class="ts-muted">No timesheets yet.</div>
            <?php else: ?>
                <?php foreach ($recent as $tsR): ?>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <a href="index.php?route=timesheets/index&week=<?php echo urlencode($tsR->week_start); ?>">
                            <?php echo date('M d', strtotime($tsR->week_start)); ?> – <?php echo date('M d', strtotime($tsR->week_end)); ?>
                            <div class="ts-muted"><?php echo TimesheetService::formatMinutes((int) $tsR->total_minutes); ?></div>
                        </a>
                        <span class="ts-status ts-status-<?php echo htmlspecialchars($tsR->status); ?>"><?php echo htmlspecialchars($tsR->status); ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('ts-entry-form');
    if (!form) { return; }
    var idField = document.getElementById('ts-entry-id');
    var saveBtn = document.getElementById('ts-save-btn');
    var cancelBtn = document.getElementById('ts-cancel-edit');
    var dateField = document.getElementById('ts-date');
    var assocSel = document.getElementById('ts-assoc-task');
    var projField = document.getElementById('ts-project');
    var taskField = document.getElementById('ts-task');
    var taskIdField = document.getElementById('ts-task-id');
    var dayBadge = document.getElementById('ts-day-badge');
    var dayWrap = document.getElementById('ts-day-entries');
    var defaults = { date: dateField.value };

    var allEntries = <?php echo json_encode(array_map(fn($e) => [
        'id'       => (int) $e->entry_id,
        'date'     => (string) $e->work_date,
        'project'  => (string) $e->project,
        'task'     => (string) $e->task,
        'desc'     => (string) ($e->description ?? ''),
        'time'     => TimesheetService::formatMinutes((int) $e->minutes),
        'duration' => intdiv((int) $e->minutes, 60) . ':' . str_pad((string) ((int) $e->minutes % 60), 2, '0', STR_PAD_LEFT),
        'billable' => !empty($e->billable),
        'locked'   => !empty($last_approved_at) && strtotime((string) ($e->updated_at ?? $e->created_at)) <= strtotime((string) $last_approved_at),
    ], $entries), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;

    function renderDayEntries() {
        if (!dayWrap) { return; }
        var d = dateField.value;
        if (dayBadge) { dayBadge.textContent = d; }
        var items = allEntries.filter(function (x) { return x.date === d; });
        dayWrap.innerHTML = '';
        if (!items.length) {
            dayWrap.innerHTML = '<div class="text-center text-secondary py-4 my-auto"><i class="fa-regular fa-calendar-xmark fa-2x mb-2 d-block opacity-50"></i><div class="small">You have not logged any hours for this date.</div></div>';
            return;
        }
        items.forEach(function (it) {
            var card = document.createElement('div');
            card.className = 'p-2 rounded border d-flex justify-content-between align-items-start gap-2';
            card.style.borderColor = 'var(--border-color)';
            card.style.background = 'var(--panel-dark)';

            var left = document.createElement('div');
            var ttl = document.createElement('div');
            ttl.className = 'fw-semibold small';
            ttl.textContent = it.task + ' · ' + it.project;
            var meta = document.createElement('div');
            meta.className = 'small text-secondary';
            meta.textContent = it.time + (it.desc ? ' — ' + it.desc : '');
            left.appendChild(ttl);
            left.appendChild(meta);

            card.appendChild(left);
            if (!it.locked) {
                var editBtn = document.createElement('button');
                editBtn.type = 'button';
                editBtn.className = 'btn btn-xs btn-sm btn-outline-primary';
                editBtn.innerHTML = '<i class="fa-solid fa-pen"></i>';
                editBtn.title = 'Edit entry';
                editBtn.addEventListener('click', function () {
                    var tableBtn = document.querySelector('.ts-edit-btn[data-id="' + it.id + '"]');
                    if (tableBtn) { tableBtn.click(); }
                });
                card.appendChild(editBtn);
            } else {
                var lockSpan = document.createElement('span');
                lockSpan.className = 'badge bg-success-subtle text-success';
                lockSpan.textContent = 'Approved';
                card.appendChild(lockSpan);
            }
            dayWrap.appendChild(card);
        });
    }

    if (assocSel) {
        assocSel.addEventListener('change', function () {
            var opt = assocSel.options[assocSel.selectedIndex];
            taskIdField.value = assocSel.value && opt ? opt.dataset.id : '';
            if (assocSel.value) {
                taskField.value = assocSel.value;
                projField.value = (opt && opt.dataset.project) ? opt.dataset.project : 'General Work';
            } else {
                if (!projField.value.trim()) { projField.value = 'General Work'; }
                taskField.value = '';
            }
        });
    }
    dateField.addEventListener('change', renderDayEntries);
    renderDayEntries();

    document.querySelectorAll('.ts-edit-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            idField.value = btn.dataset.id;
            taskIdField.value = '';
            dateField.value = btn.dataset.date;
            projField.value = btn.dataset.project;
            taskField.value = btn.dataset.task;
            document.getElementById('ts-desc').value = btn.dataset.desc;
            document.getElementById('ts-duration').value = btn.dataset.duration;
            document.getElementById('ts-billable').checked = btn.dataset.billable === '1';
            saveBtn.innerHTML = '<i class="fa-solid fa-floppy-disk me-1"></i>Save Changes';
            cancelBtn.classList.remove('d-none');
            renderDayEntries();
            form.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    });

    cancelBtn.addEventListener('click', function () {
        form.reset();
        idField.value = '';
        taskIdField.value = '';
        dateField.value = defaults.date;
        saveBtn.innerHTML = '<i class="fa-solid fa-plus me-1"></i>Log Hours';
        cancelBtn.classList.add('d-none');
        renderDayEntries();
    });

    var extraWrap = document.getElementById('ts-extra-rows');
    var addRowBtn = document.getElementById('ts-add-work-row');
    var extraIdx = 0;
    if (addRowBtn && extraWrap) {
        addRowBtn.addEventListener('click', function () {
            var idx = extraIdx++;
            var curDate = document.getElementById('ts-date').value || '<?php echo htmlspecialchars($tsDefault); ?>';
            extraWrap.classList.remove('d-none');
            var row = document.createElement('div');
            row.className = 'row g-2 align-items-end p-2 mb-2 rounded border';
            row.style.borderColor = 'var(--border-color)';
            row.innerHTML =
                '<div class="col-6 col-md-2"><label class="ts-label">Date</label><input type="date" class="form-control form-control-sm" name="extra_entries[' + idx + '][work_date]" min="<?php echo htmlspecialchars($week_start); ?>" max="<?php echo htmlspecialchars(min($week_end, $tsToday)); ?>" value="' + curDate + '" required></div>' +
                '<div class="col-6 col-md-2"><label class="ts-label">Project / Client</label><input type="text" class="form-control form-control-sm" name="extra_entries[' + idx + '][project]" maxlength="150" required list="ts-project-list" placeholder="e.g. Raptor CRM"></div>' +
                '<div class="col-12 col-md-3"><label class="ts-label">Task</label><input type="text" class="form-control form-control-sm" name="extra_entries[' + idx + '][task]" maxlength="200" required list="ts-task-list" placeholder="What did you work on?"></div>' +
                '<div class="col-6 col-md-2"><label class="ts-label">Time</label><input type="text" class="form-control form-control-sm" name="extra_entries[' + idx + '][duration]" required placeholder="2:30"></div>' +
                '<div class="col-4 col-md-2"><div class="form-check mt-3"><input class="form-check-input" type="checkbox" name="extra_entries[' + idx + '][billable]" value="1" id="ex-bill-' + idx + '"><label class="form-check-label ts-muted" for="ex-bill-' + idx + '">Billable</label></div></div>' +
                '<div class="col-2 col-md-1 text-end"><button type="button" class="btn btn-sm btn-outline-danger ts-remove-extra" title="Remove row"><i class="fa-solid fa-xmark"></i></button></div>' +
                '<div class="col-12"><input type="text" class="form-control form-control-sm" name="extra_entries[' + idx + '][description]" maxlength="2000" placeholder="Work details (optional)"></div>';
            row.querySelector('.ts-remove-extra').addEventListener('click', function () {
                row.remove();
                if (!extraWrap.children.length) extraWrap.classList.add('d-none');
            });
            extraWrap.appendChild(row);
        });
    }
});
</script>
