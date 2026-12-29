<?php /** Styles, tabs and messages shared by every page in this module. Expects: $tab, $can_manage */
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$json = fn($v) => $h(json_encode($v, JSON_UNESCAPED_UNICODE));
$csrf = '<input type="hidden" name="csrf_token" value="' . $h($_SESSION['csrf_token'] ?? '') . '">';
$labels = fn(string $list, array $names) => implode(', ', array_map(fn($k) => $names[$k] ?? $k, array_filter(explode(',', $list))));
$statusName = ['draft' => 'Waiting for approval', 'approved' => 'Scheduled', 'sending' => 'Sending', 'sent' => 'Sent', 'missed' => 'Missed', 'cancelled' => 'Cancelled'];
$whenText = fn(int $d) => $d === 0 ? 'Today' : ($d === 1 ? 'Tomorrow' : "In {$d} days");
?>
<link href="<?php echo URLROOT; ?>/assets/css/wishes.css?v=1.0.1" rel="stylesheet">
<script src="<?php echo URLROOT; ?>/assets/js/festival-scenes.js?v=1.0.1" defer></script>
<script src="<?php echo URLROOT; ?>/assets/js/wishes.js?v=1.0.1" defer></script>
<nav class="fw-tabs" aria-label="Festival and wishes">
    <?php foreach (['index' => 'Overview', 'festivals' => 'Festivals', 'sent' => 'Wishes', 'automatic' => 'Automate Wishes', 'templates' => 'Templates', 'posters' => 'Posters', 'animations' => 'Animations'] as $k => $l): ?>
    <a href="index.php?route=wishes/<?php echo $k; ?>" <?php echo $tab === $k ? 'class="active" aria-current="page"' : ''; ?>><?php echo $l; ?></a>
    <?php endforeach; ?>
    <?php if ($can_manage): ?><a class="btn btn-primary fw-new" href="index.php?route=wishes/compose">New wish</a><?php endif; ?>
</nav>
<?php include APPROOT . '/views/attendance/_flash.php'; ?>
