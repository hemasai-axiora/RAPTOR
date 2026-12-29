<?php
/** Monthly Task Completion Calendar (Admin/Manager team completion % + day drill-down). */
$firstTs     = strtotime($month_start);
$firstSunDow = (int) date('w', $firstTs); // 0=Sun .. 6=Sat
$daysInMonth = (int) date('t', $firstTs);
$prevDays    = (int) date('t', strtotime($month_start . ' -1 month'));
$todayYmd    = date('Y-m-d');
$curMonthYmd = date('Y-m');

$byDate = [];
$monthTotal = 0;
$monthDone  = 0;
$monthProg  = 0;
$monthOver  = 0;

foreach ($tasks as $t) {
    $dStr = !empty($t->deadline) ? substr((string)$t->deadline, 0, 10) : (!empty($t->start_date) ? substr((string)$t->start_date, 0, 10) : '');
    if ($dStr !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dStr)) {
        $byDate[$dStr][] = $t;
        $st = strtolower((string)($t->status ?? 'pending'));
        $monthTotal++;
        if ($st === 'completed') {
            $monthDone++;
        } elseif ($dStr < $todayYmd) {
            $monthOver++;
        } elseif ($st === 'in_progress') {
            $monthProg++;
        }
    }
}
$monthPct = $monthTotal > 0 ? (int) round(($monthDone / $monthTotal) * 100) : 0;

$filterQs = '&assigned_to_user_id=' . urlencode((string)($filters['assigned_to_user_id'] ?? ''))
          . '&team_id=' . urlencode((string)($filters['team_id'] ?? ''))
          . '&' . http_build_query(['project_id' => $filters['project_id'], 'priority' => $filters['priority'], 'status' => $filters['status']]);

$milestonesByDate = [];
foreach ($milestones as $ms) { $milestonesByDate[$ms->due_date][] = $ms; }

$dayPayloads = [];
?>

<style>
.tc-shell {
    background: var(--panel-dark, #ffffff);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 16px;
    padding: 1.25rem;
    box-shadow: 0 4px 20px rgba(15, 23, 42, 0.04);
}
.tc-milestone { display: block; margin-top: .25rem; padding: .05rem .35rem; border-radius: 6px; font-size: .68rem; font-weight: 700; text-decoration: none; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; background: var(--primary-soft); color: var(--primary); }
.tc-milestone.is-late { background: rgba(239, 68, 68, .12); color: var(--danger); }
.tc-milestone.is-done { background: rgba(16, 185, 129, .12); color: var(--success); }
.tc-header-bar {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
    margin-bottom: 1rem;
}
.tc-nav-group {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
.tc-nav-btn {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    border: 1px solid var(--border-color, #e2e8f0);
    background: var(--panel-dark, #ffffff);
    color: var(--text-primary, #0f172a);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    transition: background 0.15s ease, border-color 0.15s ease;
}
.tc-nav-btn:hover {
    background: var(--surface-soft, #f1f5f9);
    border-color: #cbd5e1;
}
.tc-month-title {
    font-size: 1.25rem;
    font-weight: 800;
    color: var(--text-primary, #0f172a);
    margin: 0 0.5rem;
    letter-spacing: -0.01em;
}
.tc-legend {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 1rem;
    font-size: 0.82rem;
    font-weight: 600;
    color: var(--text-secondary, #475569);
}
.tc-legend-item {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.tc-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    display: inline-block;
}
.tc-dot-completed { background: #16a34a; }
.tc-dot-progress  { background: #2563eb; }
.tc-dot-overdue   { background: #dc2626; }
.tc-dot-planned   { background: #94a3b8; }

.tc-kpi-strip {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 0.75rem;
    margin-bottom: 1rem;
}
.tc-kpi-box {
    background: var(--surface-soft, #f8fafc);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 12px;
    padding: 0.65rem 0.9rem;
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.tc-kpi-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-secondary, #64748b); }
.tc-kpi-val { font-size: 1.15rem; font-weight: 800; color: var(--text-primary, #0f172a); }

.tc-grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 12px;
    overflow: hidden;
}
.tc-dow {
    background: var(--surface-soft, #f8fafc);
    color: var(--text-primary, #334155);
    font-size: 0.74rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    padding: 0.65rem 0.5rem;
    text-align: center;
    border-right: 1px solid var(--border-color, #e2e8f0);
    border-bottom: 1px solid var(--border-color, #e2e8f0);
}
.tc-dow:nth-child(7n) { border-right: none; }
.tc-dow.tc-sun { color: #dc2626; }
.tc-dow.tc-sat { color: #2563eb; }

.tc-cell {
    min-height: 112px;
    padding: 0.55rem 0.6rem;
    border-right: 1px solid var(--border-color, #e2e8f0);
    border-bottom: 1px solid var(--border-color, #e2e8f0);
    background: var(--panel-dark, #ffffff);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    transition: background 0.15s ease, transform 0.12s ease;
}
.tc-cell:nth-child(7n) { border-right: none; }
.tc-cell.tc-has-tasks { cursor: pointer; }
.tc-cell.tc-has-tasks:hover {
    background: rgba(37, 99, 235, 0.04);
}
.tc-cell.tc-muted {
    background: var(--surface-soft, #f8fafc);
    color: #94a3b8;
    opacity: 0.65;
}
.tc-cell.tc-today {
    background: rgba(37, 99, 235, 0.07);
    box-shadow: inset 0 0 0 2px #2563eb;
}
.tc-cell-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 0.35rem;
}
.tc-day-num {
    font-size: 0.88rem;
    font-weight: 700;
    color: var(--text-primary, #1e293b);
}
.tc-day-num.tc-sun-num { color: #dc2626; }
.tc-day-num.tc-sat-num { color: #2563eb; }
.tc-today-badge {
    font-size: 0.68rem;
    font-weight: 700;
    background: #2563eb;
    color: #ffffff;
    padding: 2px 8px;
    border-radius: 999px;
}

.tc-cell-body {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 6px;
    margin: auto 0;
}
.tc-pct-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 0.86rem;
    font-weight: 800;
    line-height: 1.2;
}
.tc-pct-full     { background: #dcfce7; color: #15803d; }
.tc-pct-high     { background: #dcfce7; color: #15803d; }
.tc-pct-mid      { background: #dbeafe; color: #1d4ed8; }
.tc-pct-warn     { background: #fef3c7; color: #b45309; }
.tc-pct-zero-bad { background: #fee2e2; color: #b91c1c; }
.tc-pct-planned  { background: #f1f5f9; color: #475569; }

.tc-fraction {
    font-size: 0.74rem;
    font-weight: 600;
    padding: 2px 9px;
    border-radius: 8px;
    background: var(--surface-soft, #f1f5f9);
    color: var(--text-secondary, #475569);
    white-space: nowrap;
}
.tc-fraction-done {
    background: #ecfdf5;
    color: #047857;
}
.tc-ring {
    width: 20px;
    height: 20px;
    transform: rotate(-90deg);
    flex-shrink: 0;
}
.tc-ring-bg {
    fill: none;
    stroke: rgba(148, 163, 184, 0.3);
    stroke-width: 3.2;
}
.tc-ring-fg {
    fill: none;
    stroke-width: 3.2;
    stroke-linecap: round;
}

[data-theme="dark"] .tc-pct-full,
[data-theme="dark"] .tc-pct-high { background: rgba(22, 163, 74, 0.2); color: #86efac; }
[data-theme="dark"] .tc-pct-mid  { background: rgba(37, 99, 235, 0.22); color: #93c5fd; }
[data-theme="dark"] .tc-pct-warn { background: rgba(245, 158, 11, 0.2); color: #fcd34d; }
[data-theme="dark"] .tc-pct-zero-bad { background: rgba(220, 38, 38, 0.22); color: #fca5a5; }
[data-theme="dark"] .tc-pct-planned  { background: rgba(148, 163, 184, 0.16); color: #cbd5e1; }
[data-theme="dark"] .tc-fraction-done { background: rgba(16, 185, 129, 0.16); color: #6ee7b7; }

.tc-emp-row {
    background: var(--surface-soft, #f8fafc);
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 10px;
    padding: 0.55rem 0.75rem;
}
.tc-task-row {
    border: 1px solid var(--border-color, #e2e8f0);
    border-radius: 10px;
    padding: 0.65rem 0.85rem;
    background: var(--panel-dark, #ffffff);
}

@media (max-width: 992px) {
    .tc-kpi-strip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 768px) {
    .tc-grid { grid-template-columns: repeat(1, 1fr); }
    .tc-dow, .tc-cell.tc-muted { display: none; }
    .tc-cell { min-height: 82px; }
}
</style>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
    <div>
        <h4 class="mb-0 fw-bold" style="color: var(--text-primary);"><i class="fa-solid fa-calendar-check me-2 text-primary"></i>Task Completion Calendar</h4>
        <div class="text-secondary small">Daily team task completion percentages &amp; employee breakdown. Click any active day to inspect tasks.</div>
    </div>
    <div class="d-flex gap-2">
        <a href="index.php?route=board/index" class="btn btn-sm btn-primary">
            <i class="fa-solid fa-table-columns me-1"></i>Work Board
        </a>
        <a href="index.php?route=tasks/index&amp;view=deadlines" class="btn btn-sm btn-outline-primary ms-1">
            <i class="fa-solid fa-hourglass-half me-1"></i>Deadlines
        </a>
    </div>
</div>

<!-- Filter Bar -->
<div class="pulse-card mb-3" style="background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px; padding: 0.9rem 1rem;">
    <form method="GET" action="index.php" class="row g-2 align-items-end">
        <input type="hidden" name="route" value="tasks/calendar">
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">Month</label>
            <input type="month" name="month" class="form-control form-control-sm" value="<?php echo htmlspecialchars($month); ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">Employee</label>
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
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1">Project</label>
            <select name="project_id" class="form-select form-select-sm">
                <option value="">All Projects</option>
                <?php foreach ($projects as $fpP): ?>
                    <option value="<?php echo (int) $fpP->project_id; ?>" <?php echo (int) $filters['project_id'] === (int) $fpP->project_id ? 'selected' : ''; ?>><?php echo htmlspecialchars($fpP->name); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php foreach ([
            'priority' => ['Priority', 'All Priorities', ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low']],
            'status'   => ['Status', 'All Statuses', ['pending' => 'Pending', 'in_progress' => 'In progress', 'completed' => 'Completed']],
        ] as $fpK => [$fpL, $fpAll, $fpOpts]): ?>
        <div class="col-6 col-md-3">
            <label class="form-label small fw-semibold mb-1"><?php echo $fpL; ?></label>
            <select name="<?php echo $fpK; ?>" class="form-select form-select-sm">
                <option value=""><?php echo $fpAll; ?></option>
                <?php foreach ($fpOpts as $fpV => $fpT): ?><option value="<?php echo $fpV; ?>" <?php echo $filters[$fpK] === $fpV ? 'selected' : ''; ?>><?php echo $fpT; ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php endforeach; ?>
        <div class="col-md-3 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary flex-fill">Apply</button>
            <a href="index.php?route=tasks/calendar" class="btn btn-sm btn-outline-secondary">Reset</a>
        </div>
    </form>
</div>

<!-- Monthly KPI Strip -->
<div class="tc-kpi-strip">
    <div class="tc-kpi-box">
        <div>
            <div class="tc-kpi-label">Month Rate</div>
            <div class="tc-kpi-val text-success"><?php echo $monthPct; ?>%</div>
        </div>
        <i class="fa-solid fa-chart-pie text-success opacity-75 fs-5"></i>
    </div>
    <div class="tc-kpi-box">
        <div>
            <div class="tc-kpi-label">Total Tasks</div>
            <div class="tc-kpi-val"><?php echo $monthTotal; ?></div>
        </div>
        <i class="fa-solid fa-list-check text-primary opacity-75 fs-5"></i>
    </div>
    <div class="tc-kpi-box">
        <div>
            <div class="tc-kpi-label">Completed</div>
            <div class="tc-kpi-val text-success"><?php echo $monthDone; ?></div>
        </div>
        <i class="fa-solid fa-circle-check text-success opacity-75 fs-5"></i>
    </div>
    <div class="tc-kpi-box">
        <div>
            <div class="tc-kpi-label">In Progress</div>
            <div class="tc-kpi-val text-primary"><?php echo $monthProg; ?></div>
        </div>
        <i class="fa-solid fa-spinner text-primary opacity-75 fs-5"></i>
    </div>
    <div class="tc-kpi-box">
        <div>
            <div class="tc-kpi-label">Overdue</div>
            <div class="tc-kpi-val text-danger"><?php echo $monthOver; ?></div>
        </div>
        <i class="fa-solid fa-triangle-exclamation text-danger opacity-75 fs-5"></i>
    </div>
</div>

<!-- Calendar Card -->
<div class="tc-shell">
    <div class="tc-header-bar">
        <div class="tc-nav-group">
            <a class="tc-nav-btn" title="Previous Month" href="index.php?route=tasks/calendar&month=<?php echo urlencode($prev_month) . $filterQs; ?>">
                <i class="fa-solid fa-chevron-left"></i>
            </a>
            <a class="tc-nav-btn" title="Next Month" href="index.php?route=tasks/calendar&month=<?php echo urlencode($next_month) . $filterQs; ?>">
                <i class="fa-solid fa-chevron-right"></i>
            </a>
            <h5 class="tc-month-title"><?php echo date('F Y', $firstTs); ?></h5>
            <?php if ($month !== $curMonthYmd): ?>
                <a class="btn btn-xs btn-sm btn-outline-primary rounded-pill px-3" href="index.php?route=tasks/calendar&month=<?php echo urlencode($curMonthYmd) . $filterQs; ?>">Today</a>
            <?php endif; ?>
        </div>

        <div class="tc-legend">
            <span class="tc-legend-item"><span class="tc-dot tc-dot-completed"></span>Completed</span>
            <span class="tc-legend-item"><span class="tc-dot tc-dot-progress"></span>In Progress</span>
            <span class="tc-legend-item"><span class="tc-dot tc-dot-overdue"></span>Overdue</span>
            <span class="tc-legend-item"><span class="tc-dot tc-dot-planned"></span>Planned</span>
            <span class="tc-legend-item"><i class="fa-solid fa-flag text-primary"></i>Milestone</span>
        </div>
    </div>

    <div class="tc-grid">
        <?php foreach (['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'] as $idx => $dow):
            $dowCls = $idx === 0 ? 'tc-sun' : ($idx === 6 ? 'tc-sat' : '');
        ?>
            <div class="tc-dow <?php echo $dowCls; ?>"><?php echo $dow; ?></div>
        <?php endforeach; ?>

        <?php for ($b = $firstSunDow - 1; $b >= 0; $b--):
            $prevDayNum = $prevDays - $b;
        ?>
            <div class="tc-cell tc-muted">
                <div class="tc-cell-top">
                    <span class="tc-day-num"><?php echo $prevDayNum; ?></span>
                </div>
            </div>
        <?php endfor; ?>

        <?php for ($day = 1; $day <= $daysInMonth; $day++):
            $ymd = sprintf('%s-%02d', $month, $day);
            $dowIdx = ($firstSunDow + $day - 1) % 7;
            $dayTasks = $byDate[$ymd] ?? [];
            $total = count($dayTasks);
            $isToday = ($ymd === $todayYmd);

            $done = 0;
            $inProg = 0;
            $overdue = 0;
            $pending = 0;
            $empMap = [];
            $taskRows = [];

            foreach ($dayTasks as $dt) {
                $st = strtolower((string)($dt->status ?? 'pending'));
                $isOver = ($st !== 'completed' && $ymd < $todayYmd);
                if ($st === 'completed') {
                    $done++;
                } elseif ($isOver) {
                    $overdue++;
                } elseif ($st === 'in_progress') {
                    $inProg++;
                } else {
                    $pending++;
                }

                $who = trim((string)($dt->assignee_name ?? ($dt->team_name ?? 'Unassigned')));
                if ($who === '') { $who = 'Unassigned'; }
                if (!isset($empMap[$who])) {
                    $empMap[$who] = ['name' => $who, 'done' => 0, 'total' => 0];
                }
                $empMap[$who]['total']++;
                if ($st === 'completed') {
                    $empMap[$who]['done']++;
                }

                $taskRows[] = [
                    'title'    => (string)($dt->title ?? ''),
                    'assignee' => $who,
                    'team'     => (string)($dt->team_name ?? ''),
                    'status'   => $isOver ? 'overdue' : $st,
                    'priority' => strtoupper((string)($dt->priority ?? 'medium')),
                    'due_time' => !empty($dt->deadline) ? date('h:i A', strtotime((string)$dt->deadline)) : '',
                    'desc'     => (string)($dt->description ?? ''),
                    'progress' => (int)($dt->progress_percent ?? 0),
                ];
            }

            $pct = $total > 0 ? (int) round(($done / $total) * 100) : 0;
            $dayPayloads[$ymd] = [
                'dateLabel' => date('D, M j, Y', strtotime($ymd)),
                'pct'       => $pct,
                'done'      => $done,
                'total'     => $total,
                'inProg'    => $inProg,
                'overdue'   => $overdue,
                'pending'   => $pending,
                'employees' => array_values($empMap),
                'tasks'     => $taskRows,
            ];

            $numCls = $dowIdx === 0 ? 'tc-sun-num' : ($dowIdx === 6 ? 'tc-sat-num' : '');
            $r = 7.5;
            $circ = 2 * M_PI * $r;
            $dashOffset = $circ * (1 - ($pct / 100));

            if ($pct === 100) {
                $pillCls = 'tc-pct-full';
                $ringColor = '#16a34a';
            } elseif ($pct >= 75) {
                $pillCls = 'tc-pct-high';
                $ringColor = '#16a34a';
            } elseif ($pct >= 50) {
                $pillCls = 'tc-pct-mid';
                $ringColor = '#2563eb';
            } elseif ($pct > 0) {
                $pillCls = 'tc-pct-warn';
                $ringColor = '#d97706';
            } elseif ($overdue > 0 || $ymd <= $todayYmd) {
                $pillCls = 'tc-pct-zero-bad';
                $ringColor = '#dc2626';
            } else {
                $pillCls = 'tc-pct-planned';
                $ringColor = '#94a3b8';
            }
        ?>
            <div class="tc-cell <?php echo $isToday ? 'tc-today' : ''; ?> <?php echo $total > 0 ? 'tc-has-tasks' : ''; ?>"
                 <?php if ($total > 0): ?>data-ymd="<?php echo htmlspecialchars($ymd); ?>"<?php endif; ?>>
                <div class="tc-cell-top">
                    <span class="tc-day-num <?php echo $numCls; ?>"><?php echo $day; ?></span>
                    <?php if ($isToday): ?>
                        <span class="tc-today-badge">Today</span>
                    <?php endif; ?>
                </div>

                <?php if ($total > 0): ?>
                    <div class="tc-cell-body">
                        <span class="tc-pct-pill <?php echo $pillCls; ?>">
                            <?php if ($pct === 100): ?>
                                <i class="fa-solid fa-circle-check"></i>
                            <?php elseif ($pct > 0): ?>
                                <svg class="tc-ring" viewBox="0 0 20 20" aria-hidden="true">
                                    <circle class="tc-ring-bg" cx="10" cy="10" r="<?php echo $r; ?>"></circle>
                                    <circle class="tc-ring-fg" cx="10" cy="10" r="<?php echo $r; ?>"
                                            stroke="<?php echo $ringColor; ?>"
                                            stroke-dasharray="<?php echo number_format($circ, 2); ?>"
                                            stroke-dashoffset="<?php echo number_format($dashOffset, 2); ?>"></circle>
                                </svg>
                            <?php endif; ?>
                            <span><?php echo $pct; ?>%</span>
                        </span>

                        <span class="tc-fraction <?php echo $done > 0 ? 'tc-fraction-done' : ''; ?>">
                            <?php echo $done > 0 ? '✓ ' : '— '; ?><?php echo $done . '/' . $total; ?> Tasks
                        </span>
                    </div>
                <?php endif; ?>
                <?php foreach ($milestonesByDate[$ymd] ?? [] as $ms): ?>
                    <a class="tc-milestone <?php echo $ms->completed_at ? 'is-done' : ($ymd < $todayYmd ? 'is-late' : ''); ?>" href="index.php?route=projects/show/<?php echo (int) $ms->project_id; ?>#milestones" onclick="event.stopPropagation()"
                       title="<?php echo htmlspecialchars('Milestone: ' . $ms->title . ' (' . $ms->project_name . ')'); ?>"><i class="fa-solid fa-flag"></i> <span><?php echo htmlspecialchars($ms->title); ?></span></a>
                <?php endforeach; ?>
            </div>
        <?php endfor; ?>

        <?php
            $totalCells = $firstSunDow + $daysInMonth;
            $rem = (7 - ($totalCells % 7)) % 7;
            for ($n = 1; $n <= $rem; $n++):
        ?>
            <div class="tc-cell tc-muted">
                <div class="tc-cell-top">
                    <span class="tc-day-num"><?php echo $n; ?></span>
                </div>
            </div>
        <?php endfor; ?>
    </div>
</div>

<!-- Day Breakdown Modal (Employee Completion % & Tasks) -->
<div class="modal fade" id="tcDayModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content" style="background: var(--panel-dark); color: var(--text-primary); border: 1px solid var(--border-color); border-radius: 14px;">
            <div class="modal-header border-secondary">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="tc-d-title">Day Summary</h5>
                    <div class="small text-secondary" id="tc-d-subtitle"></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap gap-2 mb-3" id="tc-d-badges"></div>

                <h6 class="fw-bold small text-uppercase text-secondary mb-2">Employee Completion Breakdown</h6>
                <div class="row g-2 mb-4" id="tc-d-employees"></div>

                <h6 class="fw-bold small text-uppercase text-secondary mb-2">Tasks Due</h6>
                <div class="d-flex flex-column gap-2" id="tc-d-tasks"></div>
            </div>
            <div class="modal-footer border-secondary">
                <a href="index.php?route=board/index" class="btn btn-sm btn-primary">Open Work Board</a>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var payloads = <?php echo json_encode($dayPayloads, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE); ?>;
    document.addEventListener('DOMContentLoaded', function () {
        var modalEl = document.getElementById('tcDayModal');
        var modal = modalEl ? new bootstrap.Modal(modalEl) : null;

        function badge(text, cls) {
            var s = document.createElement('span');
            s.className = 'badge ' + cls;
            s.textContent = text;
            return s;
        }

        document.querySelectorAll('.tc-cell.tc-has-tasks').forEach(function (cell) {
            cell.addEventListener('click', function () {
                var d = payloads[cell.dataset.ymd];
                if (!d || !modal) return;

                document.getElementById('tc-d-title').textContent = d.dateLabel;
                document.getElementById('tc-d-subtitle').textContent = d.done + ' of ' + d.total + ' tasks completed (' + d.pct + '%)';

                var badgesEl = document.getElementById('tc-d-badges');
                badgesEl.innerHTML = '';
                badgesEl.appendChild(badge('Completed: ' + d.done, 'bg-success'));
                badgesEl.appendChild(badge('In Progress: ' + d.inProg, 'bg-primary'));
                badgesEl.appendChild(badge('Overdue: ' + d.overdue, 'bg-danger'));
                badgesEl.appendChild(badge('Planned: ' + d.pending, 'bg-secondary'));

                var empEl = document.getElementById('tc-d-employees');
                empEl.innerHTML = '';
                d.employees.forEach(function (emp) {
                    var epct = emp.total > 0 ? Math.round((emp.done / emp.total) * 100) : 0;
                    var col = document.createElement('div');
                    col.className = 'col-md-6';

                    var box = document.createElement('div');
                    box.className = 'tc-emp-row';

                    var top = document.createElement('div');
                    top.className = 'd-flex justify-content-between align-items-center mb-1';
                    var nm = document.createElement('span');
                    nm.className = 'fw-semibold small';
                    nm.textContent = emp.name;
                    var stat = document.createElement('span');
                    stat.className = 'small fw-bold ' + (epct === 100 ? 'text-success' : (epct > 0 ? 'text-primary' : 'text-danger'));
                    stat.textContent = emp.done + '/' + emp.total + ' (' + epct + '%)';
                    top.appendChild(nm);
                    top.appendChild(stat);

                    var prog = document.createElement('div');
                    prog.className = 'progress';
                    prog.style.height = '6px';
                    var bar = document.createElement('div');
                    bar.className = 'progress-bar ' + (epct === 100 ? 'bg-success' : (epct > 0 ? 'bg-primary' : 'bg-danger'));
                    bar.style.width = epct + '%';
                    prog.appendChild(bar);

                    box.appendChild(top);
                    box.appendChild(prog);
                    col.appendChild(box);
                    empEl.appendChild(col);
                });

                var tasksEl = document.getElementById('tc-d-tasks');
                tasksEl.innerHTML = '';
                d.tasks.forEach(function (t) {
                    var row = document.createElement('div');
                    row.className = 'tc-task-row';

                    var hdr = document.createElement('div');
                    hdr.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2';

                    var left = document.createElement('div');
                    left.className = 'fw-bold';
                    left.textContent = t.title;

                    var right = document.createElement('div');
                    right.className = 'd-flex align-items-center gap-1';
                    var stCls = t.status === 'completed' ? 'bg-success' : (t.status === 'overdue' ? 'bg-danger' : (t.status === 'in_progress' ? 'bg-primary' : 'bg-secondary'));
                    right.appendChild(badge(t.status.replace('_', ' ').toUpperCase(), stCls));
                    right.appendChild(badge(t.priority, 'bg-light text-dark border'));

                    hdr.appendChild(left);
                    hdr.appendChild(right);

                    var meta = document.createElement('div');
                    meta.className = 'small text-secondary mt-1';
                    meta.textContent = 'Assignee: ' + t.assignee + (t.team ? ' · Team: ' + t.team : '') + (t.due_time ? ' · Due ' + t.due_time : '') + ' · Progress ' + t.progress + '%';

                    row.appendChild(hdr);
                    row.appendChild(meta);

                    if (t.desc) {
                        var desc = document.createElement('div');
                        desc.className = 'small text-secondary mt-1';
                        desc.textContent = t.desc;
                        row.appendChild(desc);
                    }
                    tasksEl.appendChild(row);
                });

                modal.show();
            });
        });
    });
})();
</script>
