<?php /** The next three company holidays. Expects: $upcoming_holidays */ ?>
<section class="pulse-card cel-panel" aria-labelledby="cel-ho-title">
    <h2 class="cel-title" id="cel-ho-title"><i class="fa-solid fa-umbrella-beach cel-amber" aria-hidden="true"></i>Upcoming holidays</h2>
    <?php if (empty($upcoming_holidays)): ?>
        <p class="cel-empty">No upcoming holidays.</p>
    <?php else: ?>
    <ul class="cel-list">
        <?php foreach ($upcoming_holidays as $i => $o): $ts = strtotime($o->holiday_date); ?>
        <li class="cel-item" style="--cel-i: <?php echo (int) $i; ?>">
            <span class="cel-date <?php echo $i === 0 ? 'cel-date-next' : ''; ?>"><strong><?php echo date('d', $ts); ?></strong><small><?php echo date('M', $ts); ?></small></span>
            <span class="cel-text"><strong><?php echo htmlspecialchars($o->holiday_name); ?></strong><small><?php echo date('l, Y', $ts); ?><?php echo !empty($o->is_tentative) ? ' · date may change' : ''; ?></small></span>
            <span class="cel-when"><small><?php echo $o->days === 0 ? 'Today' : ($o->days === 1 ? 'Tomorrow' : "In {$o->days} days"); ?></small></span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
