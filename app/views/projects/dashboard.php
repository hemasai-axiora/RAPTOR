<?php
/**
 * Task Management Dashboard.
 * Charts are plain HTML/CSS (no library) so they follow the theme tokens exactly:
 *  - stat tiles for headline numbers
 *  - segmented bar for task status (order completed → in progress → pending → blocked keeps
 *    green and red apart for colour-blind readers; every segment is also labelled with a count)
 *  - single-series bar chart for hours per day, with hover/focus tooltip and a table view
 *  - ranked bars for workload, meters for project progress and budget burn
 */
$s = $summary;
$tdbStatus = [
    ['key' => 'completed',   'label' => 'Completed',   'icon' => 'fa-circle-check',       'value' => $s['completed_all']],
    ['key' => 'in_progress', 'label' => 'In progress', 'icon' => 'fa-spinner',            'value' => $s['in_progress']],
    ['key' => 'pending',     'label' => 'Not started', 'icon' => 'fa-hourglass-start',    'value' => $s['pending']],
    ['key' => 'blocked',     'label' => 'Blocked',     'icon' => 'fa-hand',               'value' => $s['blocked']],
];
$tdbStatusTotal = array_sum(array_column($tdbStatus, 'value'));
$tdbMaxMin = max(60, max($per_day ?: [0]));
$tdbMaxH = (int) ceil($tdbMaxMin / 60);                  // axis top in whole hours
$tdbTopMin = max(60, $tdbMaxH * 60);
$tdbTotalH = round($s['logged_minutes'] / 60, 1);
$tdbLabelEvery = count($per_day) > 14 ? 5 : (count($per_day) > 7 ? 2 : 1);
$tdbMaxLoad = 1;
foreach ($workload as $w) { $tdbMaxLoad = max($tdbMaxLoad, (int) $w->open_tasks); }
$tdbScope = $is_personal ? 'Your tasks' : (in_array($_SESSION['user_role'] ?? '', ['manager', 'team_leader'], true) ? 'Your team & projects' : 'All teams & projects');
$tdbHour = (int) date('G');
$tdbGreeting = $tdbHour < 12 ? 'Good morning' : ($tdbHour < 17 ? 'Good afternoon' : 'Good evening');
$tdbFirstName = explode(' ', trim($_SESSION['user_name'] ?? ''))[0] ?? '';
$tdbHealth = [
    'on_track'  => ['label' => 'On track',  'icon' => 'fa-circle-check'],
    'at_risk'   => ['label' => 'At risk',   'icon' => 'fa-triangle-exclamation'],
    'off_track' => ['label' => 'Off track', 'icon' => 'fa-circle-xmark'],
];
$tdbMoney = fn($v) => ProjectCostService::money($v);
$tdbN = fn(int $n, string $word) => $n . ' ' . $word . ($n === 1 ? '' : 's');
$tdbDue = $s['due_week'] + $kpi['milestones'] + $kpi['ends'];
$tdbTaskHref = fn(string $q) => 'index.php?route=tasks/index&' . $q . ($project_id ? '&project_id=' . $project_id : '');
$tdbReport = 'index.php?route=projects/profitability';
// Each tile: extra class, icon, label, value, small print, link. Money tiles exist only when the controller sent the figures.
$tdbKpi = [['', 'fa-diagram-project', 'Total projects', $kpi['projects'], $kpi['active'] . ' active', 'index.php?route=projects/index']];
if ($money) {
    $tdbKpi[] = ['', 'fa-wallet', 'Total project budget', $tdbMoney($money['budget']), $money['without_budget'] ? $tdbN($money['without_budget'], 'project') . ' without a budget' : 'All projects budgeted', $tdbReport];
    $tdbKpi[] = ['', 'fa-coins', 'Total actual project cost', $tdbMoney($money['actual_cost']), $tdbMoney($money['labour']) . ' people + ' . $tdbMoney($money['expenses']) . ' expenses', $tdbReport];
}
$tdbKpi[] = ['', 'fa-user-clock', 'Total man-hours', ProjectCostService::hours($kpi['minutes']), 'Recorded on projects, all time', 'index.php?route=timesheets/report&group=project'];
if ($opex) {
    $tdbKpi[] = ['', 'fa-building', 'Total OPEX', $tdbMoney($opex['total']), 'Whole company · ' . $tdbMoney($opex['month']) . ' this month', 'index.php?route=opex/index'];
}
if ($money) {
    $tdbKpi[] = [$money['estimated_profit'] < 0 ? 'crit' : 'good', 'fa-arrow-trend-up', 'Estimated project profit', $tdbMoney($money['estimated_profit']), $money['without_estimate'] ? $tdbN($money['without_estimate'], 'project') . ' not priced yet' : 'All projects priced', $tdbReport];
    $tdbKpi[] = [$money['utilization'] === null ? '' : ($money['utilization'] > 100 ? 'crit hot' : ($money['utilization'] > 90 ? 'warn' : 'good')), 'fa-gauge-high', 'Budget utilization', ProjectCostService::percent($money['utilization']), $money['utilization'] === null ? 'No budgets set' : 'Actual cost against budget', $tdbReport];
}
$tdbKpi[] = ['crit' . ($s['overdue'] > 0 ? ' hot' : ''), 'fa-calendar-xmark', 'Overdue tasks', $s['overdue'], $s['overdue'] > 0 ? 'Past deadline, still open' : 'Nothing late', $tdbTaskHref('view=deadlines&due=overdue')];
$tdbKpi[] = ['warn', 'fa-clock', 'Upcoming deadlines', $tdbDue, 'Next 7 days: ' . $tdbN($s['due_week'], 'task') . ', ' . $tdbN($kpi['milestones'], 'milestone') . ', ' . $tdbN($kpi['ends'], 'project end'), $tdbTaskHref('view=deadlines&due=upcoming')];
$tdbKpi[] = [$s['high_pending'] > 0 ? 'crit' : 'good', 'fa-fire', 'High-priority pending', $s['high_pending'], 'Open tasks marked high', $tdbTaskHref('view=deadlines&priority=high')];
$tdbQs = fn(array $over) => 'index.php?' . http_build_query(array_merge(['route' => 'projects/dashboard', 'days' => $days, 'project' => $project_id ?: null], $over));
?>
<style>
.tdb {
    --tdb-s1: #257de0;            /* series / accent */
    --tdb-good: #0aac23;
    --tdb-warn: #fbb315;
    --tdb-crit: #dc3c3d;
    --tdb-neutral: #94a3b8;
    --tdb-grid: rgba(100, 116, 139, .16);
    --tdb-hero-a: #2563EB;
    --tdb-hero-b: #4F46E5;
    color: var(--text-primary);
}
[data-theme="dark"] .tdb {
    --tdb-s1: #338ced;
    --tdb-neutral: #64748b;
    --tdb-grid: rgba(255, 255, 255, .08);
    --tdb-hero-a: #1D4ED8;
    --tdb-hero-b: #4338CA;
}
.tdb-hero { position: relative; overflow: hidden; border-radius: var(--raptor-radius-xl, 16px); padding: 1.5rem 1.6rem; margin-bottom: 1.25rem;
    background: linear-gradient(120deg, var(--tdb-hero-a), var(--tdb-hero-b)); color: #fff; box-shadow: var(--shadow-hover); }
.tdb-hero::after { content: ""; position: absolute; right: -60px; top: -80px; width: 280px; height: 280px; border-radius: 50%; background: rgba(255, 255, 255, .08); }
.tdb-hero::before { content: ""; position: absolute; right: 120px; bottom: -120px; width: 220px; height: 220px; border-radius: 50%; background: rgba(255, 255, 255, .06); }
.tdb-hero h3 { margin: 0; font-weight: 800; font-size: 1.45rem; letter-spacing: -.2px; }
.tdb-hero p { margin: .25rem 0 0; opacity: .88; font-size: .9rem; }
.tdb-hero .tdb-filters { position: relative; z-index: 1; display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; }
.tdb-seg { display: inline-flex; background: rgba(255, 255, 255, .14); border-radius: var(--raptor-radius-full, 9999px); padding: 3px; }
.tdb-seg a { color: #fff; text-decoration: none; font-size: .8rem; font-weight: 700; padding: .3rem .8rem; border-radius: var(--raptor-radius-full, 9999px); opacity: .85; }
.tdb-seg a.on { background: #fff; color: var(--tdb-hero-a); opacity: 1; }
.tdb-hero select { background-color: rgba(255, 255, 255, .14); color: #fff; border: 1px solid rgba(255, 255, 255, .3); border-radius: var(--raptor-radius-full, 9999px); font-size: .8rem; font-weight: 600; padding: .32rem 2rem .32rem .9rem; }
.tdb-hero select option { color: #1E293B; }
.tdb-hero .btn-light { border-radius: var(--raptor-radius-full, 9999px); font-size: .8rem; font-weight: 700; }

.tdb-tiles { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: .85rem; margin-bottom: 1.25rem; }
@media (max-width: 1199px) { .tdb-tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 575px)  { .tdb-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.tdb-tiles.tdb-kpi { grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); }
.tdb-tiles.tdb-four { grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); }
.tdb-kpi .tdb-tile .val { font-size: 1.35rem; overflow-wrap: anywhere; }
@media (max-width: 575px) { .tdb-tiles.tdb-kpi, .tdb-tiles.tdb-four { grid-template-columns: repeat(2, minmax(0, 1fr)); } .tdb-kpi .tdb-tile .val { font-size: 1.1rem; } }
.tdb-tile { background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: var(--raptor-radius-xl, 16px); padding: 1rem 1.05rem; box-shadow: var(--shadow-soft);
    transition: transform var(--raptor-transition-base, 180ms ease), box-shadow var(--raptor-transition-base, 180ms ease); text-decoration: none; display: block; color: inherit; }
a.tdb-tile:hover { transform: translateY(-2px); box-shadow: var(--shadow-hover); color: inherit; }
.tdb-tile .ic { width: 34px; height: 34px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; background: var(--primary-soft); color: var(--tdb-s1); margin-bottom: .55rem; }
.tdb-tile.crit .ic { background: rgba(220, 60, 61, .12); color: var(--tdb-crit); }
.tdb-tile.good .ic { background: rgba(10, 172, 35, .12); color: var(--tdb-good); }
.tdb-tile.warn .ic { background: rgba(251, 179, 21, .16); color: #b7791f; }
.tdb-tile .lbl { font-size: .74rem; font-weight: 700; color: var(--text-secondary); }
.tdb-tile .val { font-size: 1.75rem; font-weight: 800; line-height: 1.15; color: var(--text-primary); font-variant-numeric: proportional-nums; }
.tdb-tile .sub { font-size: .74rem; color: var(--text-muted); }
.tdb-tile.crit.hot { border-color: rgba(220, 60, 61, .45); }

.tdb-card { background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: var(--raptor-radius-xl, 16px); padding: 1.15rem 1.25rem; box-shadow: var(--shadow-soft); height: 100%; }
.tdb-card h6 { font-weight: 800; font-size: .92rem; margin: 0; color: var(--text-primary); }
.tdb-card .hint { font-size: .75rem; color: var(--text-secondary); }
.tdb-card-head { display: flex; align-items: baseline; justify-content: space-between; gap: .5rem; margin-bottom: .9rem; }
.tdb-link { font-size: .76rem; font-weight: 700; color: var(--primary); text-decoration: none; }

/* Hours-per-day bar chart */
.tdb-chart { position: relative; display: grid; grid-template-columns: 34px 1fr; gap: .4rem; }
.tdb-yaxis { position: relative; height: 210px; font-size: .7rem; color: var(--text-secondary); }
.tdb-yaxis span { position: absolute; right: 0; transform: translateY(50%); }
.tdb-plot { position: relative; height: 210px; border-bottom: 1px solid var(--border-strong); }
.tdb-gridline { position: absolute; left: 0; right: 0; border-top: 1px dashed var(--tdb-grid); }
.tdb-bars { position: absolute; inset: 0; display: flex; align-items: flex-end; gap: 2px; }
.tdb-col { flex: 1 1 0; height: 100%; display: flex; align-items: flex-end; justify-content: center; cursor: default; outline: none; border-radius: 6px; }
.tdb-col:hover, .tdb-col:focus-visible { background: var(--primary-glow); }
.tdb-bar { width: 72%; max-width: 30px; min-height: 0; background: var(--tdb-s1); border-radius: 4px 4px 0 0; transition: height var(--raptor-transition-slow, 300ms ease); }
.tdb-col.zero .tdb-bar { min-height: 2px; background: var(--border-strong); }
.tdb-col.today .tdb-bar { box-shadow: 0 0 0 2px var(--panel-dark), 0 0 0 3px var(--tdb-s1); }
.tdb-xaxis { grid-column: 2; display: flex; gap: 2px; font-size: .68rem; color: var(--text-secondary); margin-top: .35rem; }
.tdb-xaxis span { flex: 1 1 0; text-align: center; white-space: nowrap; overflow: visible; }
.tdb-tip { position: absolute; pointer-events: none; z-index: 5; background: var(--text-primary); color: var(--panel-dark); font-size: .75rem; padding: .4rem .6rem; border-radius: 8px; white-space: nowrap; transform: translate(-50%, -110%); opacity: 0; transition: opacity 120ms ease; box-shadow: var(--shadow-hover); }
.tdb-tip strong { display: block; font-size: .85rem; }
.tdb-tip.show { opacity: 1; }
.tdb-table-toggle summary { font-size: .76rem; font-weight: 700; color: var(--primary); cursor: pointer; margin-top: .75rem; }
.tdb-table-toggle table { font-size: .8rem; margin-top: .5rem; }

/* Status segmented bar */
.tdb-segbar { display: flex; gap: 2px; height: 14px; border-radius: var(--raptor-radius-full, 9999px); overflow: hidden; background: var(--surface-soft); margin: .25rem 0 1rem; }
.tdb-segbar span { display: block; height: 100%; }
.tdb-k-completed   { background: var(--tdb-good); }
.tdb-k-in_progress { background: var(--tdb-s1); }
.tdb-k-pending     { background: var(--tdb-neutral); }
.tdb-k-blocked     { background: var(--tdb-crit); }
.tdb-legend { list-style: none; padding: 0; margin: 0; }
.tdb-legend li { display: flex; align-items: center; gap: .6rem; padding: .45rem 0; border-bottom: 1px solid var(--border-color); font-size: .85rem; }
.tdb-legend li:last-child { border-bottom: 0; }
.tdb-legend .sw { width: 10px; height: 10px; border-radius: 3px; flex: 0 0 auto; }
.tdb-legend .nm { flex: 1; color: var(--text-primary); }
.tdb-legend .nm i { color: var(--text-secondary); width: 16px; }
.tdb-legend .ct { font-weight: 800; color: var(--text-primary); }
.tdb-legend .pc { width: 42px; text-align: right; color: var(--text-secondary); font-size: .78rem; }
.tdb-callout { display: flex; gap: .6rem; align-items: flex-start; background: rgba(220, 60, 61, .08); border: 1px solid rgba(220, 60, 61, .25); border-radius: 12px; padding: .65rem .75rem; font-size: .8rem; color: var(--text-primary); margin-top: .85rem; }
.tdb-callout i { color: var(--tdb-crit); margin-top: .15rem; }

/* Workload ranked bars */
.tdb-load { display: grid; grid-template-columns: minmax(90px, 150px) 1fr auto; gap: .55rem .75rem; align-items: center; font-size: .83rem; }
.tdb-load .who { font-weight: 700; color: var(--text-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.tdb-load .track { height: 10px; background: var(--surface-soft); border-radius: var(--raptor-radius-full, 9999px); position: relative; }
.tdb-load .fill { position: absolute; left: 0; top: 0; bottom: 0; background: var(--tdb-s1); border-radius: 0 4px 4px 0; min-width: 4px; }
.tdb-load .meta { white-space: nowrap; color: var(--text-secondary); font-size: .76rem; text-align: right; }
.tdb-load .meta b { color: var(--text-primary); }
.tdb-load .od { color: var(--tdb-crit); font-weight: 700; margin-left: .35rem; }

/* Project health */
.tdb-proj { padding: .7rem 0; border-bottom: 1px solid var(--border-color); }
.tdb-proj:last-child { border-bottom: 0; }
.tdb-proj a { font-weight: 700; color: var(--text-primary); text-decoration: none; }
.tdb-proj a:hover { color: var(--primary); }
.tdb-pill { display: inline-flex; align-items: center; gap: .3rem; font-size: .72rem; font-weight: 700; padding: .12rem .55rem; border-radius: var(--raptor-radius-full, 9999px); }
.tdb-pill.on_track  { background: rgba(10, 172, 35, .12); color: var(--tdb-good); }
.tdb-pill.at_risk   { background: rgba(251, 179, 21, .16); color: #b7791f; }
.tdb-pill.off_track { background: rgba(220, 60, 61, .12); color: var(--tdb-crit); }
[data-theme="dark"] .tdb-pill.at_risk, [data-theme="dark"] .tdb-tile.warn .ic { color: var(--tdb-warn); }
.tdb-meter { height: 6px; background: var(--surface-soft); border-radius: var(--raptor-radius-full, 9999px); overflow: hidden; }
.tdb-meter span { display: block; height: 100%; background: var(--tdb-s1); border-radius: 0 4px 4px 0; }
.tdb-meter.warn span { background: var(--tdb-warn); }
.tdb-meter.crit span { background: var(--tdb-crit); }
.tdb-mlbl { display: flex; justify-content: space-between; font-size: .72rem; color: var(--text-secondary); margin: .35rem 0 .2rem; }

/* Task lists & activity */
.tdb-list { list-style: none; margin: 0; padding: 0; }
.tdb-list li { display: flex; gap: .65rem; align-items: flex-start; padding: .55rem 0; border-bottom: 1px solid var(--border-color); }
.tdb-list li:last-child { border-bottom: 0; }
.tdb-list .t { font-weight: 700; font-size: .84rem; color: var(--text-primary); line-height: 1.25; }
.tdb-list .m { font-size: .74rem; color: var(--text-secondary); }
.tdb-list .when { margin-left: auto; font-size: .74rem; font-weight: 700; white-space: nowrap; color: var(--text-secondary); text-align: right; }
.tdb-list .when.late { color: var(--tdb-crit); }
.tdb-dot { width: 8px; height: 8px; border-radius: 50%; margin-top: .38rem; flex: 0 0 auto; background: var(--tdb-s1); }
.tdb-dot.high { background: var(--tdb-crit); }
.tdb-dot.medium { background: var(--tdb-warn); }
.tdb-dot.low { background: var(--tdb-neutral); }
.tdb-avatar { width: 30px; height: 30px; border-radius: 50%; flex: 0 0 auto; display: inline-flex; align-items: center; justify-content: center; font-size: .72rem; font-weight: 800; color: #fff; background: linear-gradient(135deg, var(--tdb-hero-a), var(--tdb-hero-b)); }
.tdb-tag { display: inline-flex; align-items: center; gap: .25rem; font-size: .68rem; font-weight: 700; padding: .05rem .45rem; border-radius: 6px; }
.tdb-tag.in_progress { background: var(--primary-soft); color: var(--tdb-s1); }
.tdb-tag.blocked { background: rgba(220, 60, 61, .12); color: var(--tdb-crit); }
.tdb-tag.completed { background: rgba(10, 172, 35, .12); color: var(--tdb-good); }
.tdb-feed { max-height: 380px; overflow-y: auto; padding-right: .25rem; }
.tdb-empty { text-align: center; color: var(--text-secondary); font-size: .84rem; padding: 1.5rem .5rem; }
.tdb-empty i { display: block; font-size: 1.5rem; margin-bottom: .4rem; color: var(--tdb-good); }
</style>

<div class="tdb">
    <!-- Hero + filters -->
    <div class="tdb-hero d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div class="position-relative" style="z-index:1">
            <h3><?php echo htmlspecialchars($tdbGreeting . ($tdbFirstName !== '' ? ', ' . $tdbFirstName : '')); ?></h3>
            <p><i class="fa-solid fa-layer-group me-1"></i><?php echo $tdbScope; ?> · last <?php echo (int) $days; ?> days
               · <?php echo (int) $s['open_tasks']; ?> open task<?php echo $s['open_tasks'] === 1 ? '' : 's'; ?>, <?php echo (int) $s['updates']; ?> hourly update<?php echo $s['updates'] === 1 ? '' : 's'; ?></p>
        </div>
        <div class="tdb-filters">
            <div class="tdb-seg" role="group" aria-label="Time range">
                <?php foreach ([7, 14, 30] as $d): ?>
                    <a href="<?php echo htmlspecialchars($tdbQs(['days' => $d])); ?>" class="<?php echo $days === $d ? 'on' : ''; ?>"><?php echo $d; ?>d</a>
                <?php endforeach; ?>
            </div>
            <form method="GET" class="m-0">
                <input type="hidden" name="route" value="projects/dashboard">
                <input type="hidden" name="days" value="<?php echo (int) $days; ?>">
                <select name="project" class="form-select form-select-sm" onchange="this.form.submit()" aria-label="Project">
                    <option value="0">All projects</option>
                    <?php foreach ($projects as $tdbP): ?>
                        <option value="<?php echo (int) $tdbP->project_id; ?>" <?php echo (int) $tdbP->project_id === $project_id ? 'selected' : ''; ?>><?php echo htmlspecialchars($tdbP->name); ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <a href="index.php?route=checkins/index" class="btn btn-light btn-sm"><i class="fa-solid fa-paper-plane me-1"></i>Send update</a>
        </div>
    </div>

    <!-- Workboard figures -->
    <div class="tdb-tiles tdb-kpi">
        <?php foreach ($tdbKpi as [$tdbCls, $tdbIcon, $tdbLbl, $tdbVal, $tdbSub, $tdbHref]): ?>
        <<?php echo $tdbHref ? 'a href="' . htmlspecialchars($tdbHref) . '"' : 'div'; ?> class="tdb-tile <?php echo $tdbCls; ?>">
            <span class="ic"><i class="fa-solid <?php echo $tdbIcon; ?>"></i></span>
            <div class="lbl"><?php echo $tdbLbl; ?></div>
            <div class="val"><?php echo htmlspecialchars((string) $tdbVal); ?></div>
            <div class="sub"><?php echo htmlspecialchars($tdbSub); ?></div>
        </<?php echo $tdbHref ? 'a' : 'div'; ?>>
        <?php endforeach; ?>
    </div>

    <!-- Task activity -->
    <div class="tdb-tiles tdb-four">
        <a class="tdb-tile" href="index.php?route=checkins/index">
            <span class="ic"><i class="fa-solid fa-list-check"></i></span>
            <div class="lbl">Open tasks</div>
            <div class="val"><?php echo (int) $s['open_tasks']; ?></div>
            <div class="sub"><?php echo (int) $s['in_progress']; ?> in progress · <?php echo (int) $s['pending']; ?> not started</div>
        </a>
        <div class="tdb-tile good">
            <span class="ic"><i class="fa-solid fa-circle-check"></i></span>
            <div class="lbl">Completed</div>
            <div class="val"><?php echo (int) $s['completed_period']; ?></div>
            <div class="sub">In the last <?php echo (int) $days; ?> days</div>
        </div>
        <div class="tdb-tile">
            <span class="ic"><i class="fa-solid fa-stopwatch"></i></span>
            <div class="lbl">Hours logged</div>
            <div class="val"><?php echo rtrim(rtrim(number_format($tdbTotalH, 1), '0'), '.'); ?>h</div>
            <div class="sub">From hourly updates</div>
        </div>
        <div class="tdb-tile good">
            <span class="ic"><i class="fa-solid fa-bullseye"></i></span>
            <div class="lbl">On-time rate</div>
            <div class="val"><?php echo $s['on_time_pct'] === null ? '—' : $s['on_time_pct'] . '%'; ?></div>
            <div class="sub"><?php echo $s['on_time_pct'] === null ? 'No completions yet' : $s['on_time_period'] . ' of ' . $s['completed_period'] . ' before deadline'; ?></div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <!-- Hours per day -->
        <div class="col-xl-8">
            <div class="tdb-card">
                <div class="tdb-card-head">
                    <div><h6>Hours logged per day</h6><div class="hint">From hourly task updates · <?php echo date('M d', strtotime($from)); ?> – today</div></div>
                    <div class="hint"><b><?php echo rtrim(rtrim(number_format($tdbTotalH, 1), '0'), '.'); ?>h</b> total</div>
                </div>
                <div class="tdb-chart" id="tdb-hours">
                    <div class="tdb-yaxis" aria-hidden="true">
                        <span style="bottom: 0%">0</span>
                        <span style="bottom: 50%"><?php echo rtrim(rtrim(number_format($tdbMaxH / 2, 1), '0'), '.'); ?>h</span>
                        <span style="bottom: 100%"><?php echo $tdbMaxH; ?>h</span>
                    </div>
                    <div class="tdb-plot">
                        <div class="tdb-gridline" style="bottom: 50%"></div>
                        <div class="tdb-gridline" style="bottom: 100%"></div>
                        <div class="tdb-bars" role="list">
                            <?php foreach ($per_day as $tdbD => $tdbM): ?>
                                <?php $tdbPct = $tdbTopMin > 0 ? round($tdbM / $tdbTopMin * 100, 1) : 0; ?>
                                <div class="tdb-col <?php echo $tdbM === 0 ? 'zero' : ''; ?> <?php echo $tdbD === date('Y-m-d') ? 'today' : ''; ?>" role="listitem" tabindex="0"
                                     data-day="<?php echo date('D, M d', strtotime($tdbD)); ?>" data-val="<?php echo htmlspecialchars(TimesheetService::formatMinutes($tdbM)); ?>"
                                     aria-label="<?php echo date('D, M d', strtotime($tdbD)) . ': ' . TimesheetService::formatMinutes($tdbM); ?>">
                                    <div class="tdb-bar" style="height: <?php echo $tdbPct; ?>%"></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="tdb-tip" id="tdb-tip"></div>
                    </div>
                    <div class="tdb-xaxis" aria-hidden="true">
                        <?php $tdbI = 0; foreach ($per_day as $tdbD => $tdbM): ?>
                            <span><?php echo ($tdbI % $tdbLabelEvery === 0 || $tdbD === date('Y-m-d')) ? ($tdbD === date('Y-m-d') ? 'Today' : date('M j', strtotime($tdbD))) : ''; ?></span>
                        <?php $tdbI++; endforeach; ?>
                    </div>
                </div>
                <details class="tdb-table-toggle">
                    <summary>View as table</summary>
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Day</th><th class="text-end">Logged</th></tr></thead>
                        <tbody>
                        <?php foreach (array_reverse($per_day, true) as $tdbD => $tdbM): ?>
                            <tr><td><?php echo date('D, M d', strtotime($tdbD)); ?></td><td class="text-end"><?php echo TimesheetService::formatMinutes($tdbM); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            </div>
        </div>

        <!-- Status breakdown -->
        <div class="col-xl-4">
            <div class="tdb-card">
                <div class="tdb-card-head">
                    <div><h6>Task status</h6><div class="hint"><?php echo $tdbStatusTotal; ?> task<?php echo $tdbStatusTotal === 1 ? '' : 's'; ?> in scope</div></div>
                </div>
                <?php if ($tdbStatusTotal === 0): ?>
                    <div class="tdb-empty"><i class="fa-regular fa-folder-open"></i>No tasks yet. Create a project and assign tasks to see progress here.</div>
                <?php else: ?>
                    <div class="tdb-segbar" role="img" aria-label="<?php echo htmlspecialchars(implode(', ', array_map(fn($x) => $x['label'] . ' ' . $x['value'], $tdbStatus))); ?>">
                        <?php foreach ($tdbStatus as $tdbS): ?>
                            <?php if ($tdbS['value'] > 0): ?><span class="tdb-k-<?php echo $tdbS['key']; ?>" style="flex: <?php echo (int) $tdbS['value']; ?>" title="<?php echo $tdbS['label'] . ': ' . $tdbS['value']; ?>"></span><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <ul class="tdb-legend">
                        <?php foreach ($tdbStatus as $tdbS): ?>
                            <li>
                                <span class="sw tdb-k-<?php echo $tdbS['key']; ?>"></span>
                                <span class="nm"><i class="fa-solid <?php echo $tdbS['icon']; ?>"></i> <?php echo $tdbS['label']; ?></span>
                                <span class="ct"><?php echo (int) $tdbS['value']; ?></span>
                                <span class="pc"><?php echo CheckinService::percent($tdbS['value'], $tdbStatusTotal); ?>%</span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($s['blocked'] > 0): ?>
                        <div class="tdb-callout"><i class="fa-solid fa-hand"></i><div><b><?php echo (int) $s['blocked']; ?> task<?php echo $s['blocked'] === 1 ? ' is' : 's are'; ?> blocked.</b> See the Blocked list below and help unblock.</div></div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <!-- Workload -->
        <div class="col-xl-6">
            <div class="tdb-card">
                <div class="tdb-card-head">
                    <div><h6><?php echo $is_personal ? 'My workload' : 'Team workload'; ?></h6><div class="hint">Open tasks per person · hours from updates in the last <?php echo (int) $days; ?> days</div></div>
                </div>
                <?php if (empty($workload)): ?>
                    <div class="tdb-empty"><i class="fa-solid fa-mug-hot"></i>No assigned tasks in this view.</div>
                <?php else: ?>
                    <div class="tdb-load">
                        <?php foreach ($workload as $w): ?>
                            <div class="who" title="<?php echo htmlspecialchars($w->name); ?>"><?php echo htmlspecialchars($w->name); ?></div>
                            <div class="track" title="<?php echo (int) $w->open_tasks; ?> open"><div class="fill" style="width: <?php echo round(((int) $w->open_tasks) / $tdbMaxLoad * 100, 1); ?>%"></div></div>
                            <div class="meta"><b><?php echo (int) $w->open_tasks; ?></b> open
                                <?php if ((int) $w->overdue > 0): ?><span class="od"><i class="fa-solid fa-calendar-xmark"></i> <?php echo (int) $w->overdue; ?> late</span><?php endif; ?>
                                · <?php echo TimesheetService::formatMinutes((int) $w->minutes_period); ?> · <?php echo (int) $w->completed_period; ?> done
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Project health -->
        <div class="col-xl-6">
            <div class="tdb-card">
                <div class="tdb-card-head">
                    <div><h6>Project health</h6><div class="hint">Active projects, most at-risk first</div></div>
                    <a class="tdb-link" href="index.php?route=projects/index">All projects →</a>
                </div>
                <?php if (empty($health)): ?>
                    <div class="tdb-empty"><i class="fa-solid fa-diagram-project"></i>No active projects.</div>
                <?php else: ?>
                    <?php foreach ($health as $tdbP): ?>
                        <?php $tdbH = $tdbHealth[$tdbP->health]; $tdbBudget = (float) ($tdbP->budget_hours ?? 0); ?>
                        <div class="tdb-proj">
                            <div class="d-flex justify-content-between align-items-center gap-2">
                                <a href="index.php?route=projects/show/<?php echo (int) $tdbP->project_id; ?>"><?php echo htmlspecialchars($tdbP->name); ?></a>
                                <span class="tdb-pill <?php echo $tdbP->health; ?>"><i class="fa-solid <?php echo $tdbH['icon']; ?>"></i><?php echo $tdbH['label']; ?></span>
                            </div>
                            <div class="row g-3">
                                <div class="col-6">
                                    <div class="tdb-mlbl"><span>Tasks <?php echo (int) $tdbP->task_done; ?>/<?php echo (int) $tdbP->task_total; ?></span><span><?php echo $tdbP->task_pct; ?>%</span></div>
                                    <div class="tdb-meter"><span style="width: <?php echo $tdbP->task_pct; ?>%"></span></div>
                                </div>
                                <div class="col-6">
                                    <?php if ($tdbBudget > 0): ?>
                                        <div class="tdb-mlbl"><span><?php echo round($tdbP->hours, 1); ?>h of <?php echo rtrim(rtrim(number_format($tdbBudget, 1), '0'), '.'); ?>h</span><span><?php echo $tdbP->burn_pct; ?>%</span></div>
                                        <div class="tdb-meter <?php echo $tdbP->burn_pct > 100 ? 'crit' : ($tdbP->burn_pct > 90 ? 'warn' : ''); ?>"><span style="width: <?php echo min(100, $tdbP->burn_pct); ?>%"></span></div>
                                    <?php else: ?>
                                        <div class="tdb-mlbl"><span><?php echo round($tdbP->hours, 1); ?>h logged</span><span>no budget</span></div>
                                        <div class="tdb-meter"></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="tdb-mlbl mb-0">
                                <span><i class="fa-solid fa-user-tie me-1"></i><?php echo htmlspecialchars($tdbP->manager_name ?? '—'); ?></span>
                                <span>
                                    <?php if ($tdbP->overdue_tasks > 0): ?><span class="text-danger fw-bold"><?php echo (int) $tdbP->overdue_tasks; ?> overdue</span> · <?php endif; ?>
                                    <?php echo $tdbP->end_date ? 'Due ' . date('M d', strtotime($tdbP->end_date)) : 'No end date'; ?>
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($milestones): ?>
    <div class="tdb-card h-auto mb-3">
        <div class="tdb-card-head"><div><h6>Project milestones</h6><div class="hint">Overdue and due in the next 30 days</div></div></div>
        <ul class="tdb-list">
            <?php foreach (array_slice($milestones, 0, 10) as $tdbM): ?>
                <?php $tdbLate = $tdbM->due_date < date('Y-m-d'); ?>
                <li>
                    <span class="tdb-dot <?php echo $tdbLate ? 'high' : ''; ?>"></span>
                    <div><a class="t text-decoration-none" href="index.php?route=projects/show/<?php echo (int) $tdbM->project_id; ?>#milestones"><?php echo htmlspecialchars($tdbM->title); ?></a><div class="m"><?php echo htmlspecialchars($tdbM->project_name); ?></div></div>
                    <span class="when <?php echo $tdbLate ? 'late' : ''; ?>"><?php echo date('D, M j', strtotime($tdbM->due_date)) . ($tdbLate ? ' · overdue' : ''); ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <div class="row g-3">
        <?php
        $tdbLists = [
            ['title' => 'Overdue',          'hint' => 'Open tasks past their deadline', 'rows' => $overdue,  'empty' => 'Nothing overdue — nice work.', 'late' => true],
            ['title' => 'Due this week',    'hint' => 'Next 7 days',                     'rows' => $upcoming, 'empty' => 'No deadlines in the next 7 days.', 'late' => false],
            ['title' => 'Blocked',          'hint' => 'Latest update says blocked',      'rows' => $blocked,  'empty' => 'Nobody is blocked.', 'late' => false],
        ];
        ?>
        <?php foreach ($tdbLists as $tdbL): ?>
        <div class="col-md-6 col-xl-3">
            <div class="tdb-card">
                <div class="tdb-card-head"><div><h6><?php echo $tdbL['title']; ?></h6><div class="hint"><?php echo $tdbL['hint']; ?></div></div></div>
                <?php if (empty($tdbL['rows'])): ?>
                    <div class="tdb-empty"><i class="fa-solid fa-circle-check"></i><?php echo $tdbL['empty']; ?></div>
                <?php else: ?>
                    <ul class="tdb-list">
                        <?php foreach ($tdbL['rows'] as $tdbT): ?>
                            <?php
                                $tdbDiff = strtotime($tdbT->deadline) - time();
                                $tdbWhen = $tdbDiff < 0
                                    ? (abs($tdbDiff) >= 86400 ? floor(abs($tdbDiff) / 86400) . 'd late' : floor(abs($tdbDiff) / 3600) . 'h late')
                                    : ($tdbDiff >= 86400 ? date('D M j', strtotime($tdbT->deadline)) : 'in ' . max(1, (int) floor($tdbDiff / 3600)) . 'h');
                                $tdbHref = $tdbT->project_id ? 'index.php?route=projects/show/' . (int) $tdbT->project_id : 'index.php?route=tasks/index';
                            ?>
                            <li>
                                <span class="tdb-dot <?php echo htmlspecialchars($tdbT->priority); ?>" title="<?php echo ucfirst($tdbT->priority); ?> priority"></span>
                                <div>
                                    <a class="t text-decoration-none" href="<?php echo $tdbHref; ?>"><?php echo htmlspecialchars($tdbT->title); ?></a>
                                    <div class="m"><?php echo htmlspecialchars($tdbT->assignee_name ?? 'Unassigned'); ?> · <?php echo htmlspecialchars($tdbT->project_name ?? 'General'); ?> · <?php echo (int) $tdbT->progress_percent; ?>%</div>
                                </div>
                                <span class="when <?php echo $tdbDiff < 0 ? 'late' : ''; ?>"><?php echo $tdbWhen; ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>

        <!-- Activity -->
        <div class="col-md-6 col-xl-3">
            <div class="tdb-card">
                <div class="tdb-card-head"><div><h6>Live activity</h6><div class="hint">Latest hourly updates</div></div></div>
                <?php if (empty($activity)): ?>
                    <div class="tdb-empty"><i class="fa-regular fa-comment-dots"></i>No updates yet.</div>
                <?php else: ?>
                    <ul class="tdb-list tdb-feed">
                        <?php foreach ($activity as $tdbA): ?>
                            <?php
                                $tdbInit = strtoupper(implode('', array_map(fn($p) => mb_substr($p, 0, 1), array_slice(preg_split('/\s+/', trim($tdbA->user_name)), 0, 2))));
                                $tdbAgo = time() - strtotime($tdbA->created_at);
                                $tdbAgoTxt = $tdbAgo < 3600 ? max(1, (int) floor($tdbAgo / 60)) . 'm ago' : ($tdbAgo < 86400 ? floor($tdbAgo / 3600) . 'h ago' : date('M j', strtotime($tdbA->created_at)));
                            ?>
                            <li>
                                <span class="tdb-avatar" aria-hidden="true"><?php echo htmlspecialchars($tdbInit); ?></span>
                                <div>
                                    <div class="t"><?php echo htmlspecialchars($tdbA->user_name); ?>
                                        <span class="tdb-tag <?php echo htmlspecialchars($tdbA->work_status); ?>"><?php echo str_replace('_', ' ', $tdbA->work_status); ?></span>
                                    </div>
                                    <div class="m"><?php echo htmlspecialchars($tdbA->task_title); ?> · <?php echo (int) $tdbA->progress_percent; ?>% · <?php echo TimesheetService::formatMinutes((int) $tdbA->minutes); ?></div>
                                    <div class="m"><?php echo htmlspecialchars(mb_strimwidth($tdbA->note, 0, 90, '…')); ?></div>
                                </div>
                                <span class="when"><?php echo $tdbAgoTxt; ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var chart = document.getElementById('tdb-hours');
    var tip = document.getElementById('tdb-tip');
    if (!chart || !tip) { return; }
    var plot = chart.querySelector('.tdb-plot');
    function show(col) {
        tip.innerHTML = '<strong>' + col.dataset.val + '</strong>' + col.dataset.day;
        var pr = plot.getBoundingClientRect(), cr = col.getBoundingClientRect();
        var bar = col.querySelector('.tdb-bar');
        var top = Math.min(bar.getBoundingClientRect().top, cr.bottom - 4) - pr.top;
        var x = cr.left + cr.width / 2 - pr.left;
        x = Math.max(60, Math.min(pr.width - 60, x));
        tip.style.left = x + 'px';
        tip.style.top = Math.max(top, 40) + 'px';
        tip.classList.add('show');
    }
    function hide() { tip.classList.remove('show'); }
    chart.querySelectorAll('.tdb-col').forEach(function (col) {
        col.addEventListener('mouseenter', function () { show(col); });
        col.addEventListener('focus', function () { show(col); });
        col.addEventListener('mouseleave', hide);
        col.addEventListener('blur', hide);
    });
})();
</script>
