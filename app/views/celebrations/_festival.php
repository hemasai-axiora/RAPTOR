<?php /** Today's festival, animated, for every employee. Expects: $festivals_today, optional $upcoming_holidays */
if (empty($festivals_today)) { return; }
$fest = $festivals_today[0];
$festAlso = array_map(fn($f) => $f->name, array_slice($festivals_today, 1));
$festHoliday = (bool) array_filter($upcoming_holidays ?? [], fn($o) => (int) $o->days === 0);
?>
<link href="<?php echo URLROOT; ?>/assets/css/wishes.css?v=1.0.1" rel="stylesheet">
<script src="<?php echo URLROOT; ?>/assets/js/festival-scenes.js?v=1.0.1" defer></script>
<section class="fw-scene fw-banner" data-scene="<?php echo htmlspecialchars($fest->theme, ENT_QUOTES); ?>" aria-label="Today's festival">
    <canvas aria-hidden="true"></canvas>
    <h2 class="fw-rise"><?php echo htmlspecialchars($fest->greeting); ?></h2>
    <p class="fw-rise"><?php echo htmlspecialchars($fest->message); ?></p>
    <?php if ($festAlso || $festHoliday): ?><p class="fw-rise"><?php echo htmlspecialchars(trim(($festHoliday ? 'Today is a company holiday. ' : '') . ($festAlso ? 'Also today: ' . implode(', ', $festAlso) . '.' : ''))); ?></p><?php endif; ?>
</section>
