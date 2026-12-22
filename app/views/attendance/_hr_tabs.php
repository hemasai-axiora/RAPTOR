<?php
// Attendance Management tabs. Each one is shown only to people the server lets in.
require_once APPROOT . '/models/Roster.php';
require_once APPROOT . '/services/AttendanceAccess.php';
$currentTab = $active_tab ?? '';
$canView = AttendanceAccess::can('attendance_muster.view');
$hrTabs = array_filter([
    ['attendance_dashboard', 'attendance/dashboard', 'fa-gauge-high', 'Dashboard', $canView],
    ['attendance_muster', 'attendance/muster', 'fa-table-cells', 'Muster', $canView],
    ['attendance_calendar', 'attendance/calendar', 'fa-calendar-days', 'Calendar', $canView],
    ['attendance_approvals', 'attendance/approvals', 'fa-user-check', 'Attendance Approvals', true],
    ['regularization_approvals', 'regularization/approvals', 'fa-clock-rotate-left', 'Regularization', AttendanceAccess::can('regularization.approve')],
    ['shift_roster', 'roster/index', 'fa-people-arrows', 'Shift Roster', AttendanceAccess::can('shift_roster.assign')],
    ['attendance_overtime', 'attendance/overtime', 'fa-business-time', 'Overtime', $canView],
    ['attendance_report', 'attendance/report', 'fa-clipboard-user', 'Attendance Report', true],
    ['attendance_policy', 'attendance/policy', 'fa-sliders', 'Policy', AttendanceAccess::can('attendance_policy.manage')],
], fn($t) => $t[4]);
?>
<link href="<?php echo URLROOT; ?>/assets/css/attendance-report.css?v=1.0.1" rel="stylesheet">
<link href="<?php echo URLROOT; ?>/assets/css/attendance-management.css?v=1.0.2" rel="stylesheet">
<nav class="attm-tabs" aria-label="Attendance Management">
    <?php foreach ($hrTabs as [$key, $route, $icon, $label]): ?>
        <a class="attm-tab <?php echo $currentTab === $key ? 'active' : ''; ?>" href="index.php?route=<?php echo $route; ?>"><i class="fa-solid <?php echo $icon; ?>"></i><span><?php echo $label; ?></span></a>
    <?php endforeach; ?>
</nav>
