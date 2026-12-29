<?php $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES); ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
<title><?php echo $h($m->greeting . ' from ' . $company); ?></title>
<link href="<?php echo URLROOT; ?>/assets/css/raptor-tokens.css?v=2.2.0" rel="stylesheet"><link href="<?php echo URLROOT; ?>/assets/css/wishes.css?v=1.0.1" rel="stylesheet">
<script src="<?php echo URLROOT; ?>/assets/js/festival-scenes.js?v=1.0.1" defer></script></head>
<body class="fw-body"><main class="fw-scene fw-full" data-scene="<?php echo $h($m->theme); ?>" data-focus="top"><canvas aria-hidden="true"></canvas>
    <article class="fw-message fw-rise"><h1><?php echo $h($m->greeting); ?></h1>
        <?php if ($m->poster_key): ?><img src="index.php?route=wishes/poster/<?php echo $h($token); ?>" alt="<?php echo $h($m->greeting); ?>"><?php endif; ?>
        <p>Dear <?php echo $h($m->recipient_name); ?>,</p><p><?php echo $h($message); ?></p><p>Warm regards,<br><?php echo $h($company); ?></p>
        <?php if ($m->audience !== 'employees'): ?><small><a href="index.php?route=wishes/stop/<?php echo $h($token); ?>">Unsubscribe</a></small><?php endif; ?></article></main></body></html>
