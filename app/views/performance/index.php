<?php
// Performance Ranking View — role-based scoring profiles
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$bandLabel = fn($b) => strtoupper(str_replace('_', ' ', (string) $b));
$baseQuery = 'index.php?route=performance/index&period=' . urlencode($period) . '&start=' . urlencode($start) . '&end=' . urlencode($end);

// Top weighted components for a score row's profile (drives the "Key Breakdown" column).
$topComponents = function ($row, int $limit = 4) use ($profile_weights) {
    $weights = $profile_weights[(int) ($row->scoring_profile_id ?? 0)] ?? [];
    arsort($weights);
    return array_slice(array_keys(array_filter($weights, fn($w) => $w > 0)), 0, $limit);
};
$myTeam = ($my_score && !empty($my_score->team_id)) ? ($team_summaries[(int) $my_score->team_id] ?? null) : null;
?>
<link href="<?php echo URLROOT; ?>/assets/css/performance.css?v=1.0.0" rel="stylesheet">

<!-- Header -->
<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h3 class="perf-title mb-1">🏆 Employee Performance Ranking & Leaderboard</h3>
        <div class="perf-muted">
            <span class="fw-semibold text-uppercase"><?php echo $h($period); ?></span> evaluation period:
            <span class="perf-mono"><?php echo $h($start); ?></span> to <span class="perf-mono"><?php echo $h($end); ?></span>
            · <i class="fa-solid fa-eye"></i> <?php echo $h($scope_label); ?>
        </div>
    </div>
    <div class="d-flex gap-2">
        <?php if ($is_admin): ?>
            <a href="index.php?route=performance/settings" class="btn btn-outline-primary btn-sm px-3 py-2 fw-semibold">
                <i class="fa-solid fa-sliders me-2"></i>Scoring Profiles
            </a>
        <?php endif; ?>
        <?php if ($can_manage): ?>
            <form action="index.php?route=performance/recompute" method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <input type="hidden" name="period" value="<?php echo $h($period); ?>">
                <input type="hidden" name="start" value="<?php echo $h($start); ?>">
                <input type="hidden" name="end" value="<?php echo $h($end); ?>">
                <button type="submit" class="btn btn-primary btn-sm px-3 py-2 fw-semibold">
                    <i class="fa-solid fa-rotate me-2"></i>Recalculate Scores
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<!-- Filter Bar -->
<form class="perf-card mb-3" method="GET" action="index.php">
    <input type="hidden" name="route" value="performance/index">
    <input type="hidden" name="profile" value="<?php echo (int) $profile_id; ?>">
    <div class="row g-3 align-items-end">
        <div class="col-md-3">
            <label class="form-label perf-muted fw-semibold">Evaluation Period</label>
            <select name="period" class="form-select">
                <option value="daily" <?php echo $period === 'daily' ? 'selected' : ''; ?>>📅 Daily</option>
                <option value="weekly" <?php echo $period === 'weekly' ? 'selected' : ''; ?>>📆 Weekly</option>
                <option value="monthly" <?php echo $period === 'monthly' ? 'selected' : ''; ?>>🗓️ Monthly</option>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label perf-muted fw-semibold">Start Date</label>
            <input type="date" name="start" value="<?php echo $h($start); ?>" class="form-control">
        </div>
        <div class="col-md-3">
            <label class="form-label perf-muted fw-semibold">End Date</label>
            <input type="date" name="end" value="<?php echo $h($end); ?>" class="form-control">
        </div>
        <div class="col-md-3">
            <button type="submit" class="btn btn-outline-secondary w-100 fw-semibold">🎯 Apply Filter</button>
        </div>
    </div>
</form>

<!-- My rating + my team rating -->
<?php if ($my_score): ?>
<div class="row g-3 mb-4">
    <div class="col-md-6">
        <div class="perf-card h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="perf-muted fw-semibold">My Rating</div>
                    <div class="perf-mono perf-score-lg"><?php echo number_format((float) $my_score->overall_score, 1); ?> <span class="perf-muted">/ 100</span></div>
                    <span class="perf-badge perf-badge-profile"><?php echo $h($my_score->profile_name ?: 'Unassigned profile'); ?></span>
                    <span class="perf-badge perf-band-<?php echo $h($my_score->performance_band); ?>"><?php echo $bandLabel($my_score->performance_band); ?></span>
                </div>
                <div class="text-end perf-muted">
                    Rank in <?php echo $h($my_score->profile_name ?: 'profile'); ?>: <span class="perf-mono">#<?php echo $h($my_score->profile_rank ?: '-'); ?></span><br>
                    Rank in team: <span class="perf-mono">#<?php echo $h($my_score->team_rank ?: '-'); ?></span><br>
                    <a href="index.php?route=performance/profile/<?php echo (int) $my_score->user_id; ?>&period=<?php echo urlencode($period === 'monthly' ? 'monthly' : 'weekly'); ?>">View breakdown →</a>
                </div>
            </div>
            <div class="perf-bar <?php echo $h($my_score->performance_band); ?> mt-3"><span style="width: <?php echo min(100, (float) $my_score->overall_score); ?>%;"></span></div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="perf-card h-100">
            <div class="perf-muted fw-semibold">My Team Rating</div>
            <?php if ($myTeam): ?>
                <div class="perf-mono perf-score-lg"><?php echo number_format($myTeam->avg_score, 1); ?> <span class="perf-muted">/ 100 avg</span></div>
                <span class="perf-badge perf-badge-team">👥 <?php echo $h($myTeam->team_name); ?></span>
                <span class="perf-badge perf-band-<?php echo $h($myTeam->band); ?>"><?php echo $bandLabel($myTeam->band); ?></span>
                <span class="perf-muted ms-2"><?php echo (int) $myTeam->members; ?> member<?php echo $myTeam->members === 1 ? '' : 's'; ?> scored</span>
                <div class="perf-bar <?php echo $h($myTeam->band); ?> mt-3"><span style="width: <?php echo min(100, $myTeam->avg_score); ?>%;"></span></div>
            <?php else: ?>
                <div class="perf-muted mt-2">You are not assigned to a team yet, so there is no team rating.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Scoring profile tabs -->
<?php if (count($profiles) > 1): ?>
<div class="perf-tabs mb-4">
    <a class="perf-tab <?php echo !$profile_id ? 'active' : ''; ?>" href="<?php echo $h($baseQuery); ?>">All</a>
    <?php foreach ($profiles as $p): ?>
        <a class="perf-tab <?php echo (int) $profile_id === (int) $p->profile_id ? 'active' : ''; ?>"
           href="<?php echo $h($baseQuery . '&profile=' . (int) $p->profile_id); ?>" title="<?php echo $h($p->description); ?>">
            <?php echo $h($p->name); ?><?php if ((int) $p->is_manager === 1): ?><i class="fa-solid fa-lock perf-tab-lock" title="Visible to admins only"></i><?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Top 3 -->
<?php if (!empty($scores)): ?>
<div class="mb-4">
    <h5 class="perf-title mb-3">🌟 Top Performers<?php
        foreach ($profiles as $p) { if ((int) $p->profile_id === (int) $profile_id) { echo ' — ' . $h($p->name); } }
    ?></h5>
    <div class="row g-3">
        <?php foreach (array_slice($scores, 0, 3) as $i => $p): ?>
            <?php $medal = ['🥇 #1 TOP PERFORMER', '🥈 #2 RUNNER UP', '🥉 #3 THIRD PLACE'][$i]; ?>
            <div class="col-md-6 col-lg-4">
                <div class="perf-card perf-podium-<?php echo $i + 1; ?> h-100 d-flex flex-column justify-content-between">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <span class="fw-bold small"><?php echo $medal; ?></span>
                        <span class="perf-badge perf-band-<?php echo $h($p->performance_band); ?>"><?php echo $bandLabel($p->performance_band); ?></span>
                    </div>
                    <div class="my-2">
                        <div class="perf-title fs-5 mb-1"><?php echo $h($p->user_name); ?></div>
                        <span class="perf-badge perf-badge-team">👥 <?php echo $h($p->team_name ?: 'No Team'); ?></span>
                        <span class="perf-badge perf-badge-profile"><?php echo $h($p->profile_name ?: '—'); ?></span>
                    </div>
                    <div>
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="perf-muted fw-semibold">Overall Score</span>
                            <span class="perf-mono fs-4"><?php echo number_format((float) $p->overall_score, 1); ?> <span class="perf-muted">/ 100</span></span>
                        </div>
                        <div class="perf-bar <?php echo $h($p->performance_band); ?>"><span style="width: <?php echo min(100, (float) $p->overall_score); ?>%;"></span></div>
                        <div class="perf-breakdown mt-2">
                            <?php foreach ($topComponents($p, 3) as $key): [$label, $icon] = $component_meta[$key]; ?>
                                <span title="<?php echo $h($label); ?>"><?php echo $icon; ?> <?php echo $h($label); ?>: <strong><?php echo number_format((float) ($p->{$key . '_score'} ?? 0), 0); ?>%</strong></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="row g-4">
    <!-- Leaderboard -->
    <div class="col-xl-8">
        <div class="perf-card">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="perf-title mb-0">📊 Performance Leaderboard</h5>
                <span class="badge bg-secondary font-monospace">Total Evaluated: <?php echo count($scores); ?></span>
            </div>
            <div class="table-responsive">
                <table class="table table-dark table-hover align-middle mb-0">
                    <thead>
                        <tr class="perf-muted">
                            <th>Rank</th>
                            <th>Employee</th>
                            <th>Team</th>
                            <th>Scoring Profile</th>
                            <th>Overall</th>
                            <th>Band</th>
                            <th>Key Breakdown</th>
                            <th class="text-end">Profile</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($scores)): ?>
                        <tr><td colspan="8" class="text-center py-4 perf-muted">No performance scores for this period yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($scores as $i => $score): ?>
                            <?php $isMe = (int) $score->user_id === (int) $_SESSION['user_id']; ?>
                            <tr class="<?php echo $isMe ? 'perf-me-row' : ''; ?>">
                                <td><span class="badge bg-secondary font-monospace">#<?php echo $i + 1; ?></span></td>
                                <td class="fw-bold"><?php echo $h($score->user_name); ?><?php echo $isMe ? ' <span class="perf-muted">(you)</span>' : ''; ?></td>
                                <td><span class="perf-badge perf-badge-team"><?php echo $h($score->team_name ?: 'Unassigned'); ?></span></td>
                                <td><span class="perf-badge perf-badge-profile"><?php echo $h($score->profile_name ?: '—'); ?></span></td>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="perf-bar flex-grow-1 <?php echo $h($score->performance_band); ?>"><span style="width: <?php echo min(100, (float) $score->overall_score); ?>%;"></span></div>
                                        <span class="perf-mono"><?php echo number_format((float) $score->overall_score, 1); ?></span>
                                    </div>
                                </td>
                                <td><span class="perf-badge perf-band-<?php echo $h($score->performance_band); ?>"><?php echo $bandLabel($score->performance_band); ?></span></td>
                                <td>
                                    <div class="perf-breakdown">
                                        <?php foreach ($topComponents($score) as $key): [$label, $icon] = $component_meta[$key]; ?>
                                            <span title="<?php echo $h($label); ?>"><?php echo $icon; ?> <?php echo number_format((float) ($score->{$key . '_score'} ?? 0), 0); ?>%</span>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td class="text-end">
                                    <?php if ($is_admin || $isMe || ($can_manage && empty($score->profile_is_manager))): ?>
                                        <a class="btn btn-outline-info btn-sm" href="index.php?route=performance/profile/<?php echo (int) $score->user_id; ?>&period=<?php echo urlencode($period === 'monthly' ? 'monthly' : 'weekly'); ?>">
                                            <i class="fa-solid fa-eye me-1"></i>View
                                        </a>
                                    <?php else: ?>
                                        <span class="perf-muted">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Team ratings -->
    <div class="col-xl-4">
        <div class="perf-card">
            <h5 class="perf-title mb-1">👥 Team Ratings</h5>
            <p class="perf-muted mb-3">Average overall score of each team's members (managers excluded).</p>
            <?php if (empty($team_summaries)): ?>
                <div class="perf-muted text-center py-3">No team scores in this period.</div>
            <?php else: ?>
                <?php foreach ($team_summaries as $t): ?>
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="fw-semibold"><?php echo $h($t->team_name); ?> <span class="perf-muted">(<?php echo (int) $t->members; ?>)</span></span>
                            <span class="perf-mono"><?php echo number_format($t->avg_score, 1); ?></span>
                        </div>
                        <div class="perf-bar <?php echo $h($t->band); ?>"><span style="width: <?php echo min(100, $t->avg_score); ?>%;"></span></div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($is_admin): ?>
                <a href="index.php?route=performance/settings" class="btn btn-outline-primary btn-sm w-100 mt-2">
                    <i class="fa-solid fa-sliders me-1"></i> Configure scoring per role & team
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>
