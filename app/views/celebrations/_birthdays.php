<?php /** Birthdays this month plus the next ones. Expects: $birthdays */
$celWhen = fn(int $days) => $days === 0 ? 'Today' : ($days === 1 ? 'Tomorrow' : ($days > 0 ? "In {$days} days" : 'Celebrated'));
$celInitials = fn(string $n) => mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2))));
?>
<section class="pulse-card cel-panel" aria-labelledby="cel-bd-title">
    <h2 class="cel-title" id="cel-bd-title"><i class="fa-solid fa-cake-candles cel-rose" aria-hidden="true"></i>Birthdays</h2>
    <?php if (empty($birthdays)): ?>
        <p class="cel-empty">No birthdays to show yet. Add your date of birth in <a href="index.php?route=hrms/profile">your profile</a>.</p>
    <?php else: ?>
    <ul class="cel-list">
        <?php foreach ($birthdays as $i => $b): ?>
        <li class="cel-item <?php echo $b->days < 0 ? 'cel-past' : ''; ?>" style="--cel-i: <?php echo min($i, 8); ?>">
            <span class="cel-avatar <?php echo $b->this_month && $b->days >= 0 ? 'cel-avatar-month' : ''; ?> <?php echo $b->days === 0 ? 'cel-avatar-today' : ''; ?>" aria-hidden="true">
                <span class="cel-face"><?php echo htmlspecialchars($celInitials($b->name)); ?><?php if ($b->photo !== ''): ?><img src="index.php?route=file/show&amp;key=<?php echo htmlspecialchars(urlencode($b->photo)); ?>" alt="" onerror="this.remove()"><?php endif; ?></span>
            </span>
            <span class="cel-text"><strong><?php echo htmlspecialchars($b->name); ?></strong><small><?php echo htmlspecialchars($b->job_title); ?></small></span>
            <span class="cel-when"><strong><?php echo date('d M', strtotime($b->date)); ?></strong><small><?php echo $celWhen($b->days); ?></small></span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
