<?php /** Top 3 performers widget for My Attendance right column. Expects: $top_performers */
$tpInitials = fn(string $n) => mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2))));
$tpMedals = ['#F59E0B', '#94A3B8', '#D97706'];
?>
<section class="pulse-card cel-panel" aria-labelledby="cel-tp-title">
    <h2 class="cel-title" id="cel-tp-title"><i class="fa-solid fa-trophy text-warning" aria-hidden="true"></i>Top 3 Performance</h2>
    <?php if (empty($top_performers)): ?>
        <p class="cel-empty">No performance scores recorded yet.</p>
    <?php else: ?>
    <ul class="cel-list">
        <?php foreach ($top_performers as $i => $tp):
            $rank = $i + 1;
            $color = $tpMedals[$i] ?? '#64748B';
            $photo = (string) ($tp->photo ?? '');
        ?>
        <li class="cel-item" style="--cel-i: <?php echo min($i, 8); ?>">
            <span class="cel-avatar" aria-hidden="true">
                <span class="cel-face"><?php echo htmlspecialchars($tpInitials((string) $tp->name)); ?><?php if ($photo !== ''): ?><img src="index.php?route=file/show&amp;key=<?php echo htmlspecialchars(urlencode($photo)); ?>" alt="" onerror="this.remove()"><?php endif; ?></span>
            </span>
            <span class="cel-text">
                <strong><?php echo htmlspecialchars((string) $tp->name); ?></strong>
                <small><?php echo htmlspecialchars((string) ($tp->job_title ?: ($tp->team_name ?: 'Employee'))); ?></small>
            </span>
            <span class="cel-when">
                <strong style="color: <?php echo $color; ?>;">#<?php echo $rank; ?> · <?php echo number_format((float) $tp->overall_score, 1); ?>%</strong>
                <small>This week</small>
            </span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
