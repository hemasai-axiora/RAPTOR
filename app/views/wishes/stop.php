<?php $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES); $what = $m->channel === 'whatsapp' ? 'WhatsApp messages' : 'emails'; ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>Unsubscribe</title>
<link href="<?php echo URLROOT; ?>/assets/css/raptor-tokens.css?v=2.2.0" rel="stylesheet"><link href="<?php echo URLROOT; ?>/assets/css/wishes.css?v=1.0.1" rel="stylesheet"></head>
<body class="fw-body"><main class="fw-scene fw-full" data-scene="candles" style="align-content:center;padding-top:2rem"><section class="fw-message">
    <?php if ($m->channel === 'in_app'): ?><h1>In-app greeting</h1><p>This greeting was shown inside Raptor. There is nothing to unsubscribe from.</p>
    <?php elseif ($done): ?><h1>You are unsubscribed</h1><p><?php echo $h($m->address); ?> will not receive our marketing or festival <?php echo $what; ?> any more.</p>
    <?php else: ?><h1>Stop these <?php echo $what; ?>?</h1><p>We will stop marketing and festival <?php echo $what; ?> to <?php echo $h($m->address); ?>.</p><form method="POST" action="index.php?route=wishes/stop/<?php echo $h($token); ?>"><button>Unsubscribe</button></form><?php endif; ?>
</section></main></body></html>
