<?php
include APPROOT . '/views/attendance/_hr_tabs.php';
include APPROOT . '/views/attendance/_flash.php';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$csrf = '<input type="hidden" name="csrf_token" value="' . $h($_SESSION['csrf_token'] ?? '') . '">';
?>
<div class="att-card mb-4"><div class="att-section-head"><h5>Waiting for you</h5><span class="badge bg-secondary"><?php echo count($pending); ?></span></div>
    <p class="attm-help"><?php echo $is_final ? 'Your approval is final and updates attendance and deductions at once.' : 'Requests you approve go to HR for the final decision.'; ?></p>
    <?php $list = $pending; $mode = 'review'; include __DIR__ . '/_request_rows.php'; ?></div>
<div class="att-card"><div class="att-section-head"><h5>Request history</h5></div><?php $list = $history; $mode = 'log'; include __DIR__ . '/_request_rows.php'; ?></div>
