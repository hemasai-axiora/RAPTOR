<?php
require_once APPROOT . '/models/Roster.php';
require_once APPROOT . '/services/AttendanceAccess.php';
$currentTab = $active_tab ?? '';
$leaveTabs = array_filter([
    ['leave_approvals', 'leaves/approvals', 'fa-file-signature', 'Leave Approvals', true],
    ['leave_balances', 'leaves/balances', 'fa-scale-balanced', 'Leave Balances', in_array($_SESSION['user_role'] ?? '', ['admin', 'hr', 'manager'], true)],
    ['leaves_calendar', 'leaves/calendar', 'fa-calendar-check', 'Leave Calendar', true],
    ['leave_setup', 'leave_setup/index', 'fa-sliders', 'Leave Setup', AttendanceAccess::can('leave_setup.manage')],
], fn($t) => $t[4]);
?>
<link href="<?php echo URLROOT; ?>/assets/css/attendance-management.css?v=1.0.2" rel="stylesheet">
<nav class="attm-tabs" aria-label="Leave Management">
    <?php foreach ($leaveTabs as [$key, $route, $icon, $label]): ?>
        <a class="attm-tab <?php echo $currentTab === $key ? 'active' : ''; ?>" href="index.php?route=<?php echo $route; ?>"><i class="fa-solid <?php echo $icon; ?>"></i><span><?php echo $label; ?></span></a>
    <?php endforeach; ?>
</nav>
