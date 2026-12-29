<?php include __DIR__ . '/_top.php';
$hero = $today_list[0] ?? $upcoming[0] ?? null; ?>
<?php if ($hero): ?>
<section class="fw-scene fw-banner" data-scene="<?php echo $h($hero->theme); ?>">
    <canvas aria-hidden="true"></canvas>
    <h2 class="fw-rise"><?php echo $h($hero->days === 0 ? $hero->greeting : $hero->name); ?></h2>
    <p class="fw-rise"><?php echo $h($whenText((int) $hero->days)) . ', ' . date('l j F Y', strtotime($hero->festival_date)) . ($hero->is_confirmed ? '' : '. Date not confirmed yet.'); ?></p>
    <?php if ($can_manage): ?><a class="btn btn-light" href="index.php?route=wishes/compose&amp;date=<?php echo (int) $hero->festival_date_id; ?>">Prepare a wish</a><?php endif; ?>
</section>
<?php endif; ?>
<?php if ($paused): ?><div class="alert alert-warning">All festival wishes are paused. Approved wishes stay in place but nothing is sent.</div><?php endif; ?>
<div class="fw-stats">
    <a href="index.php?route=wishes/festivals"><strong><?php echo (int) $counts['festivals']; ?></strong>Total festivals</a>
    <a href="#fw-upcoming"><strong><?php echo (int) $soon; ?></strong>Upcoming, next 30 days</a>
    <a href="#fw-upcoming"><strong><?php echo count($today_list); ?></strong>Today's celebrations</a>
    <a href="index.php?route=wishes/sent&amp;status=approved"><strong><?php echo (int) $counts['scheduled']; ?></strong>Scheduled wishes</a>
    <a href="index.php?route=wishes/sent&amp;status=draft"><strong><?php echo (int) $counts['pending']; ?></strong>Waiting for approval</a>
    <a href="index.php?route=wishes/sent&amp;status=sent"><strong><?php echo (int) $counts['sent']; ?></strong>Messages sent for <?php echo (int) $year; ?></a>
</div>
<div class="row g-4">
    <div class="col-lg-7">
        <section class="fw-card" id="fw-upcoming"><h3>Next 45 days</h3>
            <?php if ($unconfirmed): ?><p class="fw-help"><?php echo count($unconfirmed); ?> of these need their date confirmed before anything is shown or sent. <a href="index.php?route=wishes/festivals&amp;year=<?php echo (int) $unconfirmed[0]->year; ?>">Check dates</a></p><?php endif; ?>
            <?php if (!$upcoming): ?><p class="fw-help mb-0">No festivals in the next 45 days.</p><?php endif; ?>
            <ul class="fw-list"><?php foreach ($upcoming as $f): ?>
                <li><span class="fw-date"><strong><?php echo date('d', strtotime($f->festival_date)); ?></strong><span class="fw-sub"><?php echo date('M', strtotime($f->festival_date)); ?></span></span>
                    <span class="fw-grow"><?php echo $h($f->name); ?><span class="fw-sub"><?php echo $h($whenText((int) $f->days) . ' · ' . $f->region); ?></span></span>
                    <?php if (!$f->is_confirmed): ?><span class="fw-tag is-draft">Confirm date</span><?php elseif ($f->auto_send): ?><span class="fw-tag is-approved">Automatic</span><?php endif; ?>
                    <?php if ($can_manage): ?><a class="btn btn-outline-primary btn-sm" href="index.php?route=wishes/compose&amp;date=<?php echo (int) $f->festival_date_id; ?>" aria-label="Prepare a wish for <?php echo $h($f->name); ?>">Prepare</a><?php endif; ?></li>
            <?php endforeach; ?></ul>
        </section>
    </div>
    <div class="col-lg-5">
        <section class="fw-card"><h3>Latest wishes</h3>
            <?php if (!$wishes): ?><p class="fw-help mb-0">No wishes yet. Prepare one from the list of festivals.</p><?php endif; ?>
            <ul class="fw-list"><?php foreach ($wishes as $w): ?>
                <li><span class="fw-grow"><a href="index.php?route=wishes/show/<?php echo (int) $w->wish_id; ?>"><?php echo $h($w->festival_name); ?></a><span class="fw-sub"><?php echo date('j M Y, g:i A', strtotime($w->send_at)); ?></span></span><span class="fw-tag is-<?php echo $h($w->status); ?>"><?php echo $statusName[$w->status]; ?></span></li>
            <?php endforeach; ?></ul>
        </section>
        <?php if ($missing_next): ?><section class="fw-card"><h3>Plan <?php echo (int) $next_year; ?></h3><p class="fw-help"><?php echo (int) $missing_next; ?> festivals follow the moon or a regional calendar and need a <?php echo (int) $next_year; ?> date.</p><a class="btn btn-outline-primary btn-sm" href="index.php?route=wishes/festivals&amp;year=<?php echo (int) $next_year; ?>">Enter dates</a></section><?php endif; ?>
        <?php if ($can_approve): ?><section class="fw-card"><h3>Sending</h3><p class="fw-help"><?php echo $paused ? 'Resume to let approved wishes go out at their time.' : 'Stops every festival wish at once, including those being sent now.'; ?></p>
            <form method="POST" action="index.php?route=wishes/pause"><?php echo $csrf; ?><input type="hidden" name="paused" value="<?php echo $paused ? '' : '1'; ?>"><button class="btn btn-outline-<?php echo $paused ? 'primary' : 'danger'; ?> btn-sm"><?php echo $paused ? 'Resume sending' : 'Pause all wishes'; ?></button></form></section><?php endif; ?>
    </div>
</div>
