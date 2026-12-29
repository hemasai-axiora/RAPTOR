<?php include __DIR__ . '/_top.php'; ?>
<p class="fw-help">Each festival uses one of these. Open one to see it full screen, or change a festival's animation on the Festivals page.</p>
<div class="fw-gallery"><?php foreach (Festival::THEMES as $k => [$l]): $names = $used[$k] ?? []; ?>
    <figure><button type="button" class="fw-scene" data-scene="<?php echo $k; ?>" data-focus="centre" aria-label="Show <?php echo $h($l); ?> full screen"><canvas aria-hidden="true"></canvas></button>
        <figcaption><strong><?php echo $h($l); ?></strong><span class="fw-sub"><?php echo $names ? $h(implode(', ', array_slice($names, 0, 4)) . (count($names) > 4 ? ' and ' . (count($names) - 4) . ' more' : '')) : 'Not used yet'; ?></span></figcaption></figure><?php endforeach; ?>
</div>
