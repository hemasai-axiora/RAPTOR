<?php
// Performance Profile View
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h3 class="fw-bold mb-1" style="color: var(--text-primary, #0f172a);">
            👤 Employee Performance Profile
        </h3>
        <div class="text-secondary small">
            <?php echo $score ? htmlspecialchars($score->user_name . ' — ' . strtoupper($score->period) . ' Evaluation') : 'No evaluation data available'; ?>
        </div>
    </div>
    <a href="index.php?route=performance/index&period=<?php echo urlencode($period); ?>" class="btn btn-outline-secondary btn-sm px-3 py-2 fw-semibold" style="border-radius: 10px;">
        ← Back to Leaderboard
    </a>
</div>

<?php if (!$score): ?>
    <div class="pulse-card text-center py-5 text-secondary" style="background: var(--panel-dark, #ffffff); border-radius: 16px;">
        <i class="fa-solid fa-chart-line fs-1 text-secondary mb-3 d-block"></i>
        No performance score has been computed for this user yet.
    </div>
<?php else: ?>
<?php
// Only the metrics that count for this person's scoring profile, heaviest first.
$components = [];
$activeWeights = array_filter($weights ?? [], fn($w) => $w > 0);
arsort($activeWeights);
if (!$activeWeights) {
    // Legacy score without a profile: show the original sales metrics.
    $activeWeights = array_fill_keys(['attendance','punctuality','activity','target','lead','followup','conversion','revenue','meeting','demo'], 0);
}
foreach ($activeWeights as $key => $w) {
    [$label, $icon, $desc] = $component_meta[$key] ?? [$key, '📊', ''];
    $components[$label] = [
        'score' => $score->{$key . '_score'} ?? 0,
        'icon' => $icon,
        'desc' => $desc . ($w > 0 ? ' · weight ' . rtrim(rtrim(number_format($w, 2), '0'), '.') . '%' : ''),
    ];
}

$bandStyle = match($score->performance_band) {
    'excellent' => 'background: #10b981; color: #ffffff !important;',
    'good' => 'background: #06b6d4; color: #ffffff !important;',
    'average' => 'background: #f59e0b; color: #ffffff !important;',
    default => 'background: #ef4444; color: #ffffff !important;',
};
?>

<div class="row g-4">
    <div class="col-lg-8">
        <!-- Overview Card -->
        <div class="pulse-card p-4 mb-4 shadow-sm" style="background: var(--panel-dark, #ffffff); border-radius: 16px; border: 1px solid var(--border-color, #e2e8f0);">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span class="fs-4">👤</span>
                        <h4 class="fw-bold mb-0" style="color: var(--text-primary, #0f172a);"><?php echo htmlspecialchars($score->user_name); ?></h4>
                        <span class="badge" style="background: #2563eb; color: #ffffff !important; font-weight: 600; font-size: 0.85rem; padding: 0.35rem 0.65rem; border-radius: 6px;">
                            👥 <?php echo htmlspecialchars($score->team_name ?? 'Unassigned'); ?>
                        </span>
                    </div>
                    <?php if (!empty($score->profile_name)): ?>
                        <div class="small mb-1"><span class="badge bg-primary">Scored as: <?php echo htmlspecialchars($score->profile_name); ?></span></div>
                    <?php endif; ?>
                    <div class="text-secondary small">
                        Evaluation Window: <span class="font-monospace fw-semibold" style="color: var(--text-primary, #0f172a);"><?php echo htmlspecialchars($score->start_date . ' to ' . $score->end_date); ?></span>
                    </div>
                </div>
                <div class="text-end">
                    <div class="text-secondary small fw-semibold">Overall Rating</div>
                    <div class="display-6 fw-extrabold font-monospace my-1" style="color: var(--text-primary, #0f172a);">
                        <?php echo number_format((float)$score->overall_score, 1); ?> <small style="font-size:1rem;" class="text-secondary">/ 100</small>
                    </div>
                    <span class="badge px-3 py-1 fw-bold fs-6" style="<?php echo $bandStyle; ?> border-radius: 6px;">
                        <?php echo strtoupper(str_replace('_', ' ', $score->performance_band)); ?>
                    </span>
                    <div class="text-secondary small mt-2">
                        🏆 Team Rank <strong style="color: var(--text-primary, #0f172a);">#<?php echo htmlspecialchars($score->team_rank ?: '-'); ?></strong>
                        <?php if (!empty($score->profile_name)): ?>
                            · <?php echo htmlspecialchars($score->profile_name); ?> Rank <strong style="color: var(--text-primary, #0f172a);">#<?php echo htmlspecialchars($score->profile_rank ?: '-'); ?></strong>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Component Scores Grid -->
        <div class="pulse-card p-4 shadow-sm" style="background: var(--panel-dark, #ffffff); border-radius: 16px; border: 1px solid var(--border-color, #e2e8f0);">
            <h5 class="fw-bold mb-4 d-flex align-items-center gap-2" style="color: var(--text-primary, #0f172a);">
                📊 Detailed Performance Components
            </h5>
            <div class="row g-3">
                <?php foreach ($components as $label => $item): ?>
                    <?php
                        $val = (float) $item['score'];
                        $compTone = $val >= 85 ? 'success' : ($val >= 70 ? 'info' : ($val >= 50 ? 'warning' : 'danger'));
                    ?>
                    <div class="col-md-6">
                        <div class="p-3 rounded-3" style="background: rgba(255,255,255,0.03); border: 1px solid var(--border-color, #e2e8f0);">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="fw-semibold d-flex align-items-center gap-2" style="color: var(--text-primary, #0f172a);">
                                    <span><?php echo $item['icon']; ?></span> <?php echo htmlspecialchars($label); ?>
                                </span>
                                <span class="fw-bold font-monospace text-<?php echo $compTone; ?>">
                                    <?php echo number_format($val, 1); ?>%
                                </span>
                            </div>
                            <div class="text-secondary small mb-2" style="font-size: 0.76rem;"><?php echo htmlspecialchars($item['desc']); ?></div>
                            <div class="progress bg-dark" style="height: 8px; border-radius: 4px;">
                                <div class="progress-bar bg-<?php echo $compTone; ?>" style="width: <?php echo min(100, $val); ?>%;"></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- Manager Review & History Sidebar -->
    <div class="col-lg-4">
        <?php if ($can_review): ?>
        <div class="pulse-card p-3 mb-4 shadow-sm" style="background: var(--panel-dark, #ffffff); border-radius: 16px; border: 1px solid var(--border-color, #e2e8f0);">
            <h5 class="fw-bold mb-3 d-flex align-items-center gap-2" style="color: var(--text-primary, #0f172a);">
                ✍️ Add Manager Review
            </h5>
            <form action="index.php?route=performance/review/<?php echo $user_id; ?>" method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ''; ?>">
                <input type="hidden" name="period" value="<?php echo htmlspecialchars($score->period); ?>">
                <input type="hidden" name="start_date" value="<?php echo htmlspecialchars($score->start_date); ?>">
                <input type="hidden" name="end_date" value="<?php echo htmlspecialchars($score->end_date); ?>">
                <div class="mb-3">
                    <label class="form-label text-secondary small fw-semibold">Rating (1 to 5 Stars) *</label>
                    <select name="rating" class="form-select" required>
                        <option value="5">⭐⭐⭐⭐⭐ 5 - Exceptional</option>
                        <option value="4" selected>⭐⭐⭐⭐ 4 - Exceeds Expectations</option>
                        <option value="3">⭐⭐⭐ 3 - Meets Expectations</option>
                        <option value="2">⭐⭐ 2 - Needs Improvement</option>
                        <option value="1">⭐ 1 - Unsatisfactory</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label text-secondary small fw-semibold">Review Remarks / Feedback</label>
                    <textarea name="remarks" rows="3" class="form-control" placeholder="Write feedback or guidance for employee..."></textarea>
                </div>
                <button type="submit" class="btn btn-primary w-100 fw-semibold py-2" style="background: var(--primary, #2563eb); border: none; border-radius: 10px;">
                    💾 Save Manager Review
                </button>
            </form>
        </div>
        <?php endif; ?>

        <div class="pulse-card p-3 shadow-sm" style="background: var(--panel-dark, #ffffff); border-radius: 16px; border: 1px solid var(--border-color, #e2e8f0);">
            <h5 class="fw-bold mb-3 d-flex align-items-center gap-2" style="color: var(--text-primary, #0f172a);">
                📝 Review History
            </h5>
            <?php if (empty($reviews)): ?>
                <div class="text-secondary small text-center py-3">No manager reviews recorded yet.</div>
            <?php else: ?>
                <?php foreach ($reviews as $review): ?>
                    <div class="border-bottom border-secondary border-opacity-10 pb-3 mb-3">
                        <div class="d-flex justify-content-between align-items-center">
                            <span class="fw-semibold" style="color: var(--text-primary, #0f172a);">👤 <?php echo htmlspecialchars($review->reviewer_name); ?></span>
                            <?php if ($review->rating): ?>
                                <span class="badge bg-warning bg-opacity-20 text-warning">
                                    <?php echo str_repeat('⭐', (int)$review->rating); ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="text-secondary small" style="font-size:0.75rem;">
                            <?php echo htmlspecialchars(formatToLocalTime($review->created_at, 'M d, Y h:i A')); ?>
                        </div>
                        <p class="small mb-0 mt-2 p-2 rounded-2" style="background: rgba(255,255,255,0.03); color: var(--text-primary, #0f172a);">
                            <?php echo htmlspecialchars($review->remarks ?: 'No additional remarks provided.'); ?>
                        </p>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
