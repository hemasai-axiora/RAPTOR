<?php
/** Monthly calendar view of all assigned tasks. */
$firstDow = (int) date('N', strtotime($month_start)); // 1=Mon .. 7=Sun
$daysInMonth = (int) date('t', strtotime($month_start));
$todayYmd = date('Y-m-d');

$byDate = [];
$unscheduled = [];
foreach ($tasks as $t) {
    $dStr = !empty($t->deadline) ? substr((string)$t->deadline, 0, 10) : (!empty($t->start_date) ? substr((string)$t->start_date, 0, 10) : '');
    if ($dStr !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dStr)) {
        $byDate[$dStr][] = $t;
    } else {
        $unscheduled[] = $t;
    }
}
?>

<style>
.tc-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); border-top: 1px solid var(--border-color); border-left: 1px solid var(--border-color); }
.tc-dow { background: var(--primary-soft); color: var(--text-secondary); font-size: 0.75rem; font-weight: 700; text-transform: uppercase; padding: 0.6rem; text-align: center; border-right: 1px solid var(--border-color); border-bottom: 1px solid var(--border-color); }
.tc-cell { min-height: 115px; padding: 0.45rem; border-right: 1px solid var(--border-color); border-bottom: 1px solid var(--border-color); background: var(--panel-dark); display: flex; flex-direction: column; gap: 4px; }
.tc-cell.tc-muted { background: var(--surface-soft); opacity: 0.55; }
.tc-cell.tc-today { outline: 2px solid var(--primary); outline-offset: -2px; }
.tc-day-num { font-size: 0.78rem; font-weight: 700; color: var(--text-secondary); margin-bottom: 2px; }
.tc-pill { display: block; font-size: 0.72rem; line-height: 1.25; padding: 3px 6px; border-radius: 6px; text-decoration: none; cursor: pointer; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; border-left: 3px solid transparent; }
.tc-pill-pending { background: rgba(245, 158, 11, 0.14); color: #b45309; border-left-color: #f59e0b; }
.tc-pill-in_progress { background: rgba(37, 99, 235, 0.14); color: #1d4ed8; border-left-color: #2563eb; }
.tc-pill-completed { background: rgba(16, 185, 129, 0.14); color: #047857; border-left-color: #10b981; }
.tc-pill-overdue { background: rgba(239, 68, 68, 0.15); color: #b91c1c; border-left-color: #ef4444; }
[data-theme="dark"] .tc-pill-pending { color: #fcd34d; }
[data-theme="dark"] .tc-pill-in_progress { color: #93c5fd; }
[data-theme="dark"] .tc-pill-completed { color: #6ee7b7; }
[data-theme="dark"] .tc-pill-overdue { color: #fca5a5; }
@media (max-width: 768px) { .tc-grid { grid-template-columns: repeat(1, 1fr); } .tc-dow { display: none; } .tc-cell.tc-muted { display: none; } }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
    <div>
        <h4 class="mb-0 fw-bold" style="color: var(--text-primary);"><i class="fa-solid fa-calendar-week me-2 text-primary"></i>Assigned Tasks Calendar</h4>
        <div class="text-secondary small">Monthly overview of every assigned task by due date.</div>
    </div>
    <div class="d-flex gap-2">
        <a href="index.php?route=tasks/index" class="btn btn-sm btn-outline-primary">
            <i class="fa-solid fa-table-columns me-1"></i>Task Board
        </a>
    </div>
</div>

<div class="pulse-card mb-3" style="background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px; padding: 1rem;">
    <form method="GET" action="index.php" class="row g-2 align-items-end">
        <input type="hidden" name="route" value="tasks/calendar">
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">Month</label>
            <input type="month" name="month" class="form-control form-control-sm" value="<?php echo htmlspecialchars($month); ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">Assignee</label>
            <select name="assigned_to_user_id" class="form-select form-select-sm">
                <option value="">All Employees</option>
                <?php foreach ($assignees as $a): ?>
                    <option value="<?php echo (int)$a->user_id; ?>" <?php echo ((string)$filters['assigned_to_user_id'] === (string)$a->user_id) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($a->name); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">Team</label>
            <select name="team_id" class="form-select form-select-sm">
                <option value="">All Teams</option>
                <?php foreach ($teams as $tm): ?>
                    <option value="<?php echo (int)$tm->team_id; ?>" <?php echo ((string)$filters['team_id'] === (string)$tm->team_id) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($tm->name); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary flex-fill">Apply</button>
            <a href="index.php?route=tasks/calendar" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>

<div class="pulse-card" style="background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 14px; padding: 1.25rem;">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <a class="btn btn-sm btn-outline-secondary" href="index.php?route=tasks/calendar&month=<?php echo urlencode($prev_month); ?>&assigned_to_user_id=<?php echo urlencode((string)$filters['assigned_to_user_id']); ?>&team_id=<?php echo urlencode((string)$filters['team_id']); ?>">
            <i class="fa-solid fa-chevron-left me-1"></i><?php echo date('M Y', strtotime($prev_month . '-01')); ?>
        </a>
        <h5 class="mb-0 fw-bold" style="color: var(--text-primary);"><?php echo date('F Y', strtotime($month_start)); ?></h5>
        <a class="btn btn-sm btn-outline-secondary" href="index.php?route=tasks/calendar&month=<?php echo urlencode($next_month); ?>&assigned_to_user_id=<?php echo urlencode((string)$filters['assigned_to_user_id']); ?>&team_id=<?php echo urlencode((string)$filters['team_id']); ?>">
            <?php echo date('M Y', strtotime($next_month . '-01')); ?><i class="fa-solid fa-chevron-right ms-1"></i>
        </a>
    </div>

    <div class="tc-grid">
        <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $dow): ?>
            <div class="tc-dow"><?php echo $dow; ?></div>
        <?php endforeach; ?>

        <?php for ($blank = 1; $blank < $firstDow; $blank++): ?>
            <div class="tc-cell tc-muted"></div>
        <?php endfor; ?>

        <?php for ($day = 1; $day <= $daysInMonth; $day++):
            $ymd = sprintf('%s-%02d', $month, $day);
            $dayTasks = $byDate[$ymd] ?? [];
            $isToday = ($ymd === $todayYmd);
        ?>
            <div class="tc-cell <?php echo $isToday ? 'tc-today' : ''; ?>">
                <div class="tc-day-num d-flex justify-content-between">
                    <span><?php echo $day; ?></span>
                    <?php if (!empty($dayTasks)): ?>
                        <span class="badge bg-primary-subtle text-primary rounded-pill"><?php echo count($dayTasks); ?></span>
                    <?php endif; ?>
                </div>
                <?php foreach ($dayTasks as $dt):
                    $st = strtolower((string)($dt->status ?? 'pending'));
                    $isOverdue = ($st !== 'completed' && $ymd < $todayYmd);
                    $cls = $isOverdue ? 'overdue' : (in_array($st, ['pending', 'in_progress', 'completed'], true) ? $st : 'pending');
                    $who = $dt->assigned_to_name ?? ($dt->team_name ?? 'Unassigned');
                ?>
                    <a href="javascript:void(0)"
                       class="tc-pill tc-pill-<?php echo $cls; ?> tc-task-item"
                       data-title="<?php echo htmlspecialchars($dt->title); ?>"
                       data-assignee="<?php echo htmlspecialchars($who); ?>"
                       data-status="<?php echo htmlspecialchars(strtoupper(str_replace('_', ' ', $st))); ?>"
                       data-priority="<?php echo htmlspecialchars(strtoupper((string)($dt->priority ?? 'normal'))); ?>"
                       data-deadline="<?php echo htmlspecialchars($ymd); ?>"
                       data-desc="<?php echo htmlspecialchars((string)($dt->description ?? '')); ?>"
                       title="<?php echo htmlspecialchars($dt->title . ' — ' . $who); ?>">
                        <strong><?php echo htmlspecialchars($who); ?>:</strong> <?php echo htmlspecialchars($dt->title); ?>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endfor; ?>

        <?php
            $totalCells = ($firstDow - 1) + $daysInMonth;
            $rem = (7 - ($totalCells % 7)) % 7;
            for ($b = 0; $b < $rem; $b++):
        ?>
            <div class="tc-cell tc-muted"></div>
        <?php endfor; ?>
    </div>

    <div class="d-flex flex-wrap gap-3 mt-3 small text-secondary">
        <span><span class="tc-pill tc-pill-pending d-inline-block">Pending</span></span>
        <span><span class="tc-pill tc-pill-in_progress d-inline-block">In Progress</span></span>
        <span><span class="tc-pill tc-pill-completed d-inline-block">Completed</span></span>
        <span><span class="tc-pill tc-pill-overdue d-inline-block">Overdue</span></span>
    </div>
</div>

<!-- Task Detail Modal -->
<div class="modal fade" id="tcDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="background: var(--panel-dark); color: var(--text-primary); border: 1px solid var(--border-color);">
            <div class="modal-header border-secondary">
                <h5 class="modal-title fw-bold" id="tc-m-title">Task Details</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2"><strong>Assigned To:</strong> <span id="tc-m-assignee"></span></div>
                <div class="mb-2"><strong>Status:</strong> <span id="tc-m-status"></span> &middot; <strong>Priority:</strong> <span id="tc-m-priority"></span></div>
                <div class="mb-2"><strong>Due Date:</strong> <span id="tc-m-deadline"></span></div>
                <div class="mt-3"><strong>Description:</strong><p class="text-secondary mt-1 mb-0" id="tc-m-desc"></p></div>
            </div>
            <div class="modal-footer border-secondary">
                <a href="index.php?route=tasks/index" class="btn btn-sm btn-primary">Open Task Board</a>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var modalEl = document.getElementById('tcDetailModal');
    var modal = modalEl ? new bootstrap.Modal(modalEl) : null;
    document.querySelectorAll('.tc-task-item').forEach(function (el) {
        el.addEventListener('click', function () {
            document.getElementById('tc-m-title').textContent = el.dataset.title || '';
            document.getElementById('tc-m-assignee').textContent = el.dataset.assignee || '';
            document.getElementById('tc-m-status').textContent = el.dataset.status || '';
            document.getElementById('tc-m-priority').textContent = el.dataset.priority || '';
            document.getElementById('tc-m-deadline').textContent = el.dataset.deadline || '';
            document.getElementById('tc-m-desc').textContent = el.dataset.desc || 'No description provided.';
            if (modal) modal.show();
        });
    });
});
</script>
