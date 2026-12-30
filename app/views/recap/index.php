<?php
/** Monthly Recap story. Data: RecapController::index(). Animation only counts up to the values printed here. */
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$initials = fn(string $n) => mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2))));
$photo = fn($key) => $key ? 'index.php?route=file/show&key=' . urlencode((string) $key) : '';
$int = fn($v) => $v === null ? '—' : number_format((int) $v);
$hm = fn($m) => $m === null ? '—' : intdiv((int) $m, 60) . 'h ' . str_pad((string) ((int) $m % 60), 2, '0', STR_PAD_LEFT) . 'm';
$clock = fn($t) => $t ? date('g:i A', strtotime($t)) : '—';
$plural = fn($n, string $one, ?string $many = null) => (float) $n === 1.0 ? $one : ($many ?? $one . 's');
$dec = fn($v) => $v === null ? '—' : (fmod((float) $v, 1.0) === 0.0 ? number_format((float) $v) : number_format((float) $v, 1));
$prevSpan = $prev_label . ($period['is_running'] ? ' 1–' . (int) substr($period['prev_end'], 8, 2) : '');

/** Change against the previous month; nothing when there is nothing to compare. */
$delta = function ($cur, $old, callable $fmt) use ($prev, $prevSpan, $h): string {
    if (!$prev || $cur === null || $old === null) { return ''; }
    $d = $cur - $old;
    [$cls, $icon, $text] = $d > 0 ? ['is-up', 'fa-arrow-up', $fmt($d) . ' more than '] : ($d < 0 ? ['is-down', 'fa-arrow-down', $fmt(-$d) . ' less than '] : ['', 'fa-equals', 'Same as ']);
    return '<div class="rc-delta ' . $cls . '"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i> ' . $h($text . $prevSpan) . '</div>';
};
$sum = $now['summary'];
$firstName = strtok((string) $me->name, ' ') ?: $me->name;

// Slides without any data are left out instead of showing a row of zeros.
$slides = ['hello', 'numbers'];
if ($now['logins'] || $now['working_days']) { $slides[] = 'calendar'; }
if ($now['logins']) { $slides[] = 'rhythm'; }
if ($week_data['busiest']) { $slides[] = 'weeks'; }
if ($now['tasks_completed'] || $projects) { $slides[] = 'work'; }
if ($standing) { $slides[] = 'rank'; }
if ($components) { $slides[] = 'score'; }
if ($people) { $slides[] = 'people'; }
$slides[] = 'finale';
// Nothing recorded at all (e.g. before the employee started using Raptor): say so.
$empty = !$now['logins'] && !$now['tasks_completed'] && !$now['timesheet_minutes'] && !$now['checkins'] && !$now['meetings']
    && !$sum['absent_days'] && !$sum['paid_leave_days'] && !$sum['unpaid_leave_days'];
if ($empty) { $slides = ['hello']; }
$names = ['hello' => 'Welcome', 'numbers' => 'In numbers', 'calendar' => 'Day by day', 'rhythm' => 'Your rhythm', 'weeks' => 'Busiest week', 'work' => 'Work delivered', 'rank' => 'Your standing', 'score' => 'Score breakdown', 'people' => 'Your people', 'finale' => 'Wrap-up'];
$open = function (string $key, string $class = '') use ($slides, $names, $h) {
    $i = array_search($key, $slides, true);
    echo '<section class="rc-slide rc-slide--' . $key . ' ' . $class . ($i === 0 ? ' is-active' : '') . '" data-slide="' . $key . '" aria-label="' . $h($names[$key]) . '">';
};
$next = function (string $key) use ($slides, $names, $h) {
    $to = $slides[array_search($key, $slides, true) + 1] ?? null;
    if ($to) { echo '<button type="button" class="rc-next rc-in" data-rc-next>Next: ' . $h($names[$to]) . ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>'; }
};
$has = fn(string $key) => in_array($key, $slides, true);
?>
<link href="<?php echo URLROOT; ?>/assets/css/recap.css?v=2.0.0" rel="stylesheet">

<div class="rc-shell" id="rc-deck" data-theme="dark" tabindex="-1">
    <div class="rc-sky" aria-hidden="true"><span></span><span></span><span></span></div>
    <canvas class="rc-confetti" id="rc-confetti" aria-hidden="true"></canvas>

    <div class="rc-progress" role="group" aria-label="Recap slides">
        <?php foreach ($slides as $i => $key): ?>
        <button type="button" class="rc-seg" data-rc-go="<?php echo $i; ?>" aria-label="<?php echo $h(($i + 1) . '. ' . $names[$key]); ?>"><span></span></button>
        <?php endforeach; ?>
    </div>

    <div class="rc-topbar">
        <form method="GET" action="index.php">
            <input type="hidden" name="route" value="recap/index">
            <label class="visually-hidden" for="rc-month">Month</label>
            <input type="month" id="rc-month" name="month" value="<?php echo $h($period['month']); ?>" max="<?php echo $h(substr($today, 0, 7)); ?>" class="form-control form-control-sm rc-month" onchange="if (this.value) this.form.submit()">
        </form>
        <div class="rc-controls">
            <button type="button" class="rc-icon" id="rc-play" aria-pressed="false" aria-label="Autoplay" title="Autoplay"><i class="fa-solid fa-play" aria-hidden="true"></i></button>
            <button type="button" class="rc-icon" id="rc-prev" aria-label="Previous slide" title="Previous"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i></button>
            <button type="button" class="rc-icon" id="rc-next" aria-label="Next slide" title="Next"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i></button>
            <a href="index.php?route=attendance/index" class="rc-icon" aria-label="Back to My Attendance" title="Back to My Attendance"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
    </div>

    <div class="rc-stage">
    <?php $open('hello', 'rc-center'); ?>
        <p class="rc-lead rc-in"><?php echo $h($month_label); ?></p>
        <h1 class="rc-title rc-title--xl rc-in">Hello, <span class="rc-accent"><?php echo $h($me->name); ?></span></h1>
        <div class="rc-stack rc-in">
            <i class="rc-sheet rc-sheet--1"></i><i class="rc-sheet rc-sheet--2"></i><i class="rc-sheet rc-sheet--3"></i>
            <div class="rc-photo"><span><?php echo $h($initials((string) $me->name)); ?></span><?php if ($me->photo): ?><img src="<?php echo $h($photo($me->photo)); ?>" alt="" onerror="this.remove()"><?php endif; ?></div>
        </div>
        <p class="rc-lead rc-in"><?php echo $empty ? 'Nothing was recorded for you in ' . $h($month_label) . '. Pick another month above.' : ($period['is_running'] ? 'Your month so far, up to ' . $h(date('j F', strtotime($period['end']))) . '.' : 'Here is how your month went.'); ?></p>
        <?php if (!$empty): ?><button type="button" class="rc-cta rc-in" data-rc-next>Rewind <?php echo $h($short_month); ?></button><?php endif; ?>
    </section>

    <?php if ($has('numbers')): $open('numbers'); ?>
        <h2 class="rc-title rc-in">Your month in numbers</h2>
        <div class="rc-cards">
            <div class="rc-card rc-card--rose rc-flip"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i>
                <div class="rc-val" data-count><?php echo $dec($now['present_days']); ?></div>
                <div class="rc-cap">of <?php echo (int) $now['working_days']; ?> working <?php echo $plural($now['working_days'], 'day'); ?> present</div>
                <?php echo $delta($now['present_days'], $prev['present_days'] ?? null, $dec); ?></div>
            <div class="rc-card rc-card--blue rc-flip"><i class="fa-solid fa-clock" aria-hidden="true"></i>
                <div class="rc-val" data-count><?php echo $hm($now['worked_minutes']); ?></div>
                <div class="rc-cap">clocked, breaks excluded</div>
                <?php echo $delta($now['worked_minutes'], $prev['worked_minutes'] ?? null, $hm); ?></div>
            <div class="rc-card rc-card--indigo rc-flip"><i class="fa-solid fa-list-check" aria-hidden="true"></i>
                <div class="rc-val" data-count><?php echo $hm($now['timesheet_minutes']); ?></div>
                <div class="rc-cap">logged on timesheets</div>
                <?php echo $delta($now['timesheet_minutes'], $prev['timesheet_minutes'] ?? null, $hm); ?></div>
            <div class="rc-card rc-card--amber rc-flip"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                <div class="rc-val" data-count><?php echo $int($now['tasks_completed']); ?></div>
                <div class="rc-cap"><?php echo $plural($now['tasks_completed'], 'task'); ?> completed</div>
                <?php echo $delta($now['tasks_completed'], $prev['tasks_completed'] ?? null, $int); ?></div>
            <div class="rc-card rc-card--green rc-flip"><i class="fa-solid fa-bolt" aria-hidden="true"></i>
                <div class="rc-val" data-count><?php echo $int($now['checkins']); ?></div>
                <div class="rc-cap">hourly <?php echo $plural($now['checkins'], 'update'); ?></div>
                <?php echo $delta($now['checkins'], $prev['checkins'] ?? null, $int); ?></div>
            <div class="rc-card rc-card--slate rc-flip"><i class="fa-solid fa-handshake" aria-hidden="true"></i>
                <div class="rc-val" data-count><?php echo $int($now['meetings']); ?></div>
                <div class="rc-cap"><?php echo $plural($now['meetings'], 'meeting'); ?> completed</div>
                <?php echo $delta($now['meetings'], $prev['meetings'] ?? null, $int); ?></div>
        </div>
        <?php if ($sum['missed_logout_count']): ?>
        <p class="rc-note rc-in"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> <?php echo (int) $sum['missed_logout_count']; ?> <?php echo $plural($sum['missed_logout_count'], 'day has', 'days have'); ?> no check-out, so those hours are not in the clocked total.</p>
        <?php endif; ?>
        <?php $next('numbers'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('calendar')): $open('calendar'); ?>
        <div class="rc-split">
            <div>
                <h2 class="rc-title rc-in">Day by day</h2>
                <p class="rc-lead rc-in">You were present for <b><?php echo $dec($now['present_days']); ?></b> of <b><?php echo (int) $now['working_days']; ?></b> working days<?php echo $period['is_running'] ? ' so far' : ''; ?>.</p>
                <ul class="rc-facts rc-in">
                    <?php foreach ([
                        ['half', $sum['half_days'], 'half day'], ['leave', $sum['paid_leave_days'] + $sum['unpaid_leave_days'], 'leave day'],
                        ['absent', $sum['absent_days'], 'absent day'], ['late', $now['late'], 'late mark'],
                        ['present', count(array_filter($calendar, fn($c) => $c['extra'])), 'login on a day off', 'logins on days off'],
                    ] as $fact): [$cls, $n, $text] = $fact; if ($n > 0): ?>
                    <li><i class="rc-key rc-key--<?php echo $cls; ?>"></i><?php echo $dec($n) . ' ' . $plural($n, $text, $fact[3] ?? null); ?></li>
                    <?php endif; endforeach; ?>
                </ul>
            </div>
            <div class="rc-cal rc-in">
                <?php foreach (['M', 'T', 'W', 'T', 'F', 'S', 'S'] as $d): ?><b aria-hidden="true"><?php echo $d; ?></b><?php endforeach; ?>
                <?php
                $words = ['present' => 'Present', 'half' => 'Half day', 'leave' => 'Leave', 'absent' => 'Absent', 'holiday' => 'Holiday', 'off' => 'Day off', 'unmarked' => 'Not marked', 'upcoming' => 'Upcoming', 'na' => 'Before joining'];
                $i = 0;
                foreach ($calendar as $d => $c):
                    $tip = date('D j M', strtotime($d)) . ': ' . $words[$c['state']] . ($c['state'] === 'holiday' && $c['holiday'] ? " ({$c['holiday']})" : '') . ($c['minutes'] ? ', ' . $hm($c['minutes']) : '') . ($c['late'] ? ', late' : ''); ?>
                <span class="rc-day rc-day--<?php echo $c['state']; ?><?php echo $c['late'] ? ' is-late' : ''; ?>" style="--n:<?php echo $i; ?><?php echo $i === 0 ? ';grid-column-start:' . date('N', strtotime($d)) : ''; ?>" title="<?php echo $h($tip); ?>" role="img" aria-label="<?php echo $h($tip); ?>"><?php echo (int) substr($d, 8, 2); ?></span>
                <?php $i++; endforeach; ?>
                <div class="rc-legend"><span><i class="rc-key rc-key--present"></i>Present</span><span><i class="rc-key rc-key--holiday"></i>Holiday</span><span><i class="rc-key rc-key--off"></i>Day off</span></div>
            </div>
        </div>
        <?php $next('calendar'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('rhythm')): $open('rhythm'); ?>
        <h2 class="rc-title rc-in">Your daily rhythm</h2>
        <div class="rc-split">
            <div class="rc-gauge rc-in" style="--p:<?php echo (int) $now['on_time_percent']; ?>">
                <svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52"/><circle class="rc-arc" cx="60" cy="60" r="52" pathLength="100"/></svg>
                <div><div class="rc-val" data-count><?php echo (int) $now['on_time_percent']; ?>%</div><div class="rc-cap">on-time logins</div></div>
            </div>
            <div class="rc-tiles">
                <div class="rc-tile rc-in"><span>Average check-in</span><b><?php echo $h($clock($sum['avg_login'])); ?></b></div>
                <div class="rc-tile rc-in"><span>Average check-out</span><b><?php echo $h($clock($sum['avg_logout'])); ?></b></div>
                <div class="rc-tile rc-in"><span>Longest on-time run</span><b data-count><?php echo (int) $now['streak'] . ' ' . $plural($now['streak'], 'login'); ?></b></div>
                <div class="rc-tile rc-in"><span>Late marks</span><b data-count><?php echo (int) $now['late']; ?></b></div>
                <?php if ($sum['overtime_minutes']): ?><div class="rc-tile rc-in"><span>Approved overtime</span><b data-count><?php echo $hm($sum['overtime_minutes']); ?></b></div><?php endif; ?>
            </div>
        </div>
        <?php $next('rhythm'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('weeks')): $open('weeks'); $b = $week_data['weeks'][$week_data['busiest']]; $max = max(array_column($week_data['weeks'], 'minutes')); ?>
        <div class="rc-split">
            <div>
                <h2 class="rc-title rc-in">Your busiest week was <span class="rc-accent"><?php echo $h(substr($short_month, 0, 3) . ' ' . $b['from'] . '–' . $b['to']); ?></span></h2>
                <p class="rc-lead rc-in"><?php echo $hm($b['minutes']); ?> clocked over <?php echo (int) $b['days']; ?> <?php echo $plural($b['days'], 'day'); ?>.</p>
                <?php if ($now['longest_day']): ?><p class="rc-lead rc-in">Your longest day was <?php echo $h(date('l j F', strtotime($now['longest_day']['date']))); ?>, at <?php echo $hm($now['longest_day']['minutes']); ?>.</p><?php endif; ?>
            </div>
            <div class="rc-bars rc-in">
                <?php foreach ($week_data['weeks'] as $n => $w): ?>
                <div class="rc-col"><span><?php echo $hm($w['minutes']); ?></span>
                    <div class="rc-track"><i class="rc-bar<?php echo $n === $week_data['busiest'] ? ' is-peak' : ''; ?>" style="--v:<?php echo round($w['minutes'] / $max, 4); ?>;--n:<?php echo $n; ?>"></i></div>
                    <span><?php echo $w['from'] === $w['to'] ? $w['from'] : $w['from'] . '–' . $w['to']; ?></span></div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php $next('weeks'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('work')): $open('work'); ?>
        <h2 class="rc-title rc-in">What you delivered</h2>
        <div class="rc-split">
            <div class="rc-tiles">
                <div class="rc-tile rc-in"><span>Tasks completed</span><b data-count><?php echo $int($now['tasks_completed']); ?></b></div>
                <?php if ($now['tasks_completed']): ?>
                <div class="rc-tile rc-in"><span>Finished by the deadline</span><b data-count><?php echo (int) $now['tasks_on_time'] . ' of ' . (int) $now['tasks_completed']; ?></b></div>
                <div class="rc-tile rc-in"><span>High priority</span><b data-count><?php echo (int) $now['tasks_high']; ?></b></div>
                <?php endif; ?>
            </div>
            <?php if ($projects): ?>
            <div class="rc-hbars">
                <h3 class="rc-in">Where your timesheet hours went</h3>
                <?php $all = max(1, (int) $now['timesheet_minutes']); foreach ($projects as $n => $pr): ?>
                <div class="rc-hbar rc-in"><div><span><?php echo $h($pr->name); ?></span><b><?php echo $hm($pr->minutes); ?></b></div>
                    <div class="rc-line"><i style="--v:<?php echo round(min(1, $pr->minutes / $all), 4); ?>;--n:<?php echo $n; ?>"></i></div></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php $next('work'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('rank')): $open('rank', 'rc-center'); ?>
        <h2 class="rc-title rc-in">Where you stand</h2>
        <div class="rc-rank rc-pop"><small>Rank</small><b data-count>#<?php echo (int) $standing['rank']; ?></b><small>of <?php echo (int) $standing['total']; ?> scored</small></div>
        <?php if ($standing['total'] > 1): ?>
        <div class="rc-road rc-in" style="--v:<?php echo round($standing['position'] / 100, 4); ?>"><i></i><em></em></div>
        <div class="rc-road-ends rc-in"><span>#<?php echo (int) $standing['total']; ?></span><span>#1</span></div>
        <?php endif; ?>
        <div class="rc-tiles rc-tiles--row">
            <div class="rc-tile rc-in"><span>Your score</span><b data-count><?php echo number_format($standing['score'], 1); ?>%</b></div>
            <div class="rc-tile rc-in"><span>Average score</span><b data-count><?php echo number_format($standing['average'], 1); ?>%</b></div>
            <div class="rc-tile rc-in"><span>Top score</span><b data-count><?php echo number_format($standing['top'], 1); ?>%</b></div>
            <?php if ($standing['profile_name'] !== '' && $standing['profile_total'] > 1 && $standing['profile_total'] < $standing['total']): ?>
            <div class="rc-tile rc-in"><span>In <?php echo $h($standing['profile_name']); ?></span><b data-count>#<?php echo (int) $standing['profile_rank']; ?> of <?php echo (int) $standing['profile_total']; ?></b></div>
            <?php endif; ?>
        </div>
        <?php $next('rank'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('score')): $open('score'); ?>
        <h2 class="rc-title rc-in">What made up your score</h2>
        <div class="rc-split">
            <div class="rc-gauge rc-in" style="--p:<?php echo round($standing['score'], 1); ?>">
                <svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52"/><circle class="rc-arc" cx="60" cy="60" r="52" pathLength="100"/></svg>
                <div><div class="rc-val" data-count><?php echo number_format($standing['score'], 1); ?>%</div><div class="rc-cap">overall score</div></div>
            </div>
            <div class="rc-hbars">
                <?php foreach ($components as $n => $c): ?>
                <div class="rc-hbar rc-in" title="<?php echo $h($c['hint']); ?>"><div><span><?php echo $h($c['label']); ?> <small>weight <?php echo $dec($c['weight']); ?>%</small></span><b><?php echo $dec($c['score']); ?>%</b></div>
                    <div class="rc-line"><i style="--v:<?php echo round(min(100, $c['score']) / 100, 4); ?>;--n:<?php echo $n; ?>"></i></div></div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php $next('score'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('people')): $open('people', 'rc-center'); ?>
        <h2 class="rc-title rc-in"><?php echo $collaborated ? 'You built it together' : 'Your team'; ?></h2>
        <p class="rc-lead rc-in"><?php echo $collaborated ? 'They logged work on the same projects as you this month.' : $h($me->team_name ?: 'The people on your team') . ''; ?></p>
        <div class="rc-people">
            <?php foreach ($people as $b): ?>
            <div class="rc-person rc-flip">
                <div class="rc-face"><span><?php echo $h($initials((string) $b->name)); ?></span><?php if ($b->photo): ?><img src="<?php echo $h($photo($b->photo)); ?>" alt="" onerror="this.remove()"><?php endif; ?></div>
                <b><?php echo $h($b->name); ?></b><span><?php echo $h($b->job_title ?? ''); ?></span>
                <?php if ($collaborated): ?><small><?php echo (int) $b->shared_projects . ' shared ' . $plural($b->shared_projects, 'project'); ?></small><?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php $next('people'); ?>
    </section>
    <?php endif; ?>

    <?php if ($has('finale')): $open('finale', 'rc-center'); ?>
        <h2 class="rc-title rc-title--xl rc-in"><?php echo $period['is_running'] ? 'Keep going, ' : 'That was ' . $h($short_month) . ', '; ?><span class="rc-accent"><?php echo $h($firstName); ?></span></h2>
        <?php if ($badges): ?>
        <div class="rc-badges">
            <?php foreach ($badges as [$icon, $name, $why]): ?>
            <div class="rc-badge rc-pop"><i class="fa-solid <?php echo $h($icon); ?>" aria-hidden="true"></i><b><?php echo $h($name); ?></b><span><?php echo $h($why); ?></span></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <p class="rc-lead rc-in"><?php echo $dec($now['present_days']); ?> <?php echo $plural($now['present_days'], 'day'); ?> present, <?php echo $hm($now['worked_minutes']); ?> clocked, <?php echo $int($now['tasks_completed']); ?> <?php echo $plural($now['tasks_completed'], 'task'); ?> completed.</p>
        <div class="rc-actions rc-in"><button type="button" class="rc-cta" data-rc-go="0">Replay</button><a class="rc-cta rc-cta--ghost" href="index.php?route=attendance/index">Done</a></div>
    </section>
    <?php endif; ?>
    </div>
    <div class="visually-hidden" aria-live="polite" id="rc-live"></div>
</div>
<script src="<?php echo URLROOT; ?>/assets/js/recap.js?v=2.0.0"></script>
