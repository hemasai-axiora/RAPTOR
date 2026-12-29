<?php
/** Deadline view of the Task Board: tasks and project milestones by when they are due. */
$dlToday = date('Y-m-d');
$dlWeek = date('Y-m-d', strtotime('+7 days'));
$dlGroups = [
    'overdue' => ['Overdue', 'text-danger', []],
    'today'   => ['Due today', 'text-warning', []],
    'week'    => ['Next 7 days', 'text-primary', []],
    'later'   => ['Later', 'text-secondary', []],
    'done'    => ['Completed', 'text-success', []],
];
foreach ($tasks as $dlT) {
    $dlDay = substr($dlT->deadline, 0, 10);
    $dlKey = $dlT->status === 'completed' ? 'done' : (strtotime($dlT->deadline) < time() ? 'overdue' : ($dlDay === $dlToday ? 'today' : ($dlDay <= $dlWeek ? 'week' : 'later')));
    $dlGroups[$dlKey][2][] = ['at' => $dlT->deadline, 'task' => $dlT];
}
foreach ($milestones as $dlM) {
    $dlKey = $dlM->due_date < $dlToday ? 'overdue' : ($dlM->due_date === $dlToday ? 'today' : ($dlM->due_date <= $dlWeek ? 'week' : 'later'));
    $dlGroups[$dlKey][2][] = ['at' => $dlM->due_date . ' 23:59:59', 'milestone' => $dlM];
}
$dlDone = count($dlGroups['done'][2]);
$dlPct = count($tasks) ? (int) round($dlDone / count($tasks) * 100) : 0;
$dlPrio = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary'];
$dlLimit = 100;
?>
<style>
.dl-card { background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: var(--raptor-radius-xl, 16px); padding: 1.1rem 1.25rem; }
.dl-row { display: grid; grid-template-columns: minmax(0, 1fr) 110px 130px 150px; gap: .75rem; align-items: center; padding: .6rem 0; border-top: 1px solid var(--border-color); color: var(--text-primary); font-size: .88rem; }
.dl-row.is-overdue { box-shadow: inset 3px 0 0 var(--danger); padding-left: .75rem; }
.dl-sub { color: var(--text-secondary); font-size: .78rem; }
.dl-when { text-align: right; font-weight: 600; }
@media (max-width: 767px) { .dl-row { grid-template-columns: minmax(0, 1fr) auto; } .dl-row .dl-first { grid-column: 1 / -1; } .dl-when { grid-column: 1 / -1; text-align: left; } }
</style>

<div class="dl-card mb-3">
    <div class="d-flex justify-content-between mb-1"><span class="fw-semibold">Task completion</span><span class="fw-bold"><?php echo $dlPct; ?>%</span></div>
    <div class="task-progress-track"><div class="task-progress-fill bg-success" style="width: <?php echo $dlPct; ?>%"></div></div>
    <div class="dl-sub mt-1"><?php echo $dlDone; ?> of <?php echo count($tasks); ?> tasks completed with these filters</div>
</div>

<?php foreach ($dlGroups as $dlKey => [$dlLabel, $dlTone, $dlItems]): ?>
    <?php if (!$dlItems) { continue; } ?>
    <?php
        usort($dlItems, fn($a, $b) => $dlKey === 'done' ? strcmp($b['at'], $a['at']) : strcmp($a['at'], $b['at']));
        $dlFold = $dlKey === 'done' && $filters['status'] !== 'completed';
    ?>
    <details class="dl-card mb-3" <?php echo $dlFold ? '' : 'open'; ?>>
        <summary class="fw-bold <?php echo $dlTone; ?>"><?php echo $dlLabel; ?> (<?php echo count($dlItems); ?>)</summary>
        <div class="mt-2">
        <?php foreach (array_slice($dlItems, 0, $dlLimit) as $dlItem): ?>
            <?php if (isset($dlItem['milestone'])): $dlM = $dlItem['milestone']; ?>
                <div class="dl-row <?php echo $dlKey === 'overdue' ? 'is-overdue' : ''; ?>">
                    <div class="dl-first"><i class="fa-solid fa-flag text-primary me-1"></i><a class="fw-semibold text-decoration-none" href="index.php?route=projects/show/<?php echo (int) $dlM->project_id; ?>#milestones"><?php echo htmlspecialchars($dlM->title); ?></a><div class="dl-sub"><?php echo htmlspecialchars($dlM->project_name); ?></div></div>
                    <div class="dl-sub">Milestone</div><div></div>
                    <div class="dl-when <?php echo $dlKey === 'overdue' ? 'task-overdue' : ''; ?>"><?php echo date('D, M j', strtotime($dlM->due_date)); ?></div>
                </div>
            <?php else: $dlT = $dlItem['task']; ?>
                <div class="dl-row <?php echo $dlKey === 'overdue' ? 'is-overdue' : ''; ?>">
                    <div class="dl-first"><a class="fw-semibold text-decoration-none" href="index.php?route=board/index&amp;task=<?php echo (int) $dlT->task_id; ?>"><?php echo htmlspecialchars($dlT->title); ?></a>
                        <div class="dl-sub"><?php echo htmlspecialchars(implode(' · ', array_filter([$dlT->project_name, $dlT->assignee_name ?? $dlT->team_name ?? 'Unassigned']))); ?></div></div>
                    <div><span class="badge bg-<?php echo $dlPrio[$dlT->priority] ?? 'secondary'; ?>-subtle text-<?php echo $dlPrio[$dlT->priority] ?? 'secondary'; ?>-emphasis"><?php echo ucfirst($dlT->priority); ?></span></div>
                    <div><div class="task-progress-track"><div class="task-progress-fill bg-primary" style="width: <?php echo (int) $dlT->progress_percent; ?>%"></div></div><span class="dl-sub"><?php echo (int) $dlT->progress_percent; ?>% · <?php echo str_replace('_', ' ', $dlT->status); ?></span></div>
                    <div class="dl-when <?php echo $dlKey === 'overdue' ? 'task-overdue' : ''; ?>"><?php echo date('D, M j, h:i A', strtotime($dlT->deadline)); ?></div>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if (count($dlItems) > $dlLimit): ?><div class="dl-sub pt-2">Showing the first <?php echo $dlLimit; ?>. Use the filters to narrow the list.</div><?php endif; ?>
        </div>
    </details>
<?php endforeach; ?>
<?php if (!$tasks && !$milestones): ?><div class="empty-kanban-state mb-4">No tasks or milestones match these filters.</div><?php endif; ?>
