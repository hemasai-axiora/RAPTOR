<?php /** Birthday wishes, shown on the day itself. Expects: $birthdays_today */
if (empty($birthdays_today)) { return; }
$celMe = (int) ($_SESSION['user_id'] ?? 0);
$celMine = (bool) array_filter($birthdays_today, fn($b) => $b->user_id === $celMe);
$celOthers = array_map(fn($b) => $b->name, array_filter($birthdays_today, fn($b) => $b->user_id !== $celMe));
$celLast = count($celOthers) > 1 ? array_pop($celOthers) : null;
$celNames = htmlspecialchars(implode(', ', $celOthers) . ($celLast !== null ? " and {$celLast}" : ''));
?>
<link href="<?php echo URLROOT; ?>/assets/css/celebrations.css?v=1.0.0" rel="stylesheet">
<section class="cel-banner" aria-label="Birthday wishes">
    <?php for ($i = 0; $i < 14; $i++): ?><span class="cel-confetti" aria-hidden="true"></span><?php endfor; ?>
    <span class="cel-cake" aria-hidden="true"><i class="fa-solid fa-cake-candles"></i></span>
    <div>
        <?php if ($celMine): ?>
            <h2>Happy birthday, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'you'); ?>!</h2>
            <p>Wishing you a wonderful day and a great year ahead.<?php echo $celNames !== '' ? " You share it with {$celNames}." : ''; ?></p>
        <?php else: ?>
            <h2>Happy birthday, <?php echo $celNames; ?>!</h2>
            <p>Join us in wishing them a wonderful day and a great year ahead.</p>
        <?php endif; ?>
    </div>
</section>
