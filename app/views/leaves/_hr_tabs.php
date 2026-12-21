<?php
$currentTab = $active_tab ?? '';
$userRole = $_SESSION['user_role'] ?? '';
$canViewBalances = in_array($userRole, ['admin', 'hr', 'manager'], true);
?>
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div style="display:inline-flex; flex-wrap:wrap; gap:6px; padding:5px; background:#F1F5F9; border:1px solid #E2E8F0; border-radius:12px;">
        <a href="index.php?route=leaves/approvals"
           style="display:inline-flex; align-items:center; gap:7px; padding:8px 16px; border-radius:8px; font-size:0.86rem; font-weight:600; text-decoration:none; transition:all 0.15s; <?php echo $currentTab === 'leave_approvals' ? 'background:#2563EB; color:#ffffff; box-shadow:0 1px 3px rgba(37,99,235,0.25);' : 'color:#475569;'; ?>">
            <i class="fa-solid fa-file-signature"></i>
            <span>Leave Approvals</span>
        </a>
        <?php if ($canViewBalances): ?>
        <a href="index.php?route=leaves/balances"
           style="display:inline-flex; align-items:center; gap:7px; padding:8px 16px; border-radius:8px; font-size:0.86rem; font-weight:600; text-decoration:none; transition:all 0.15s; <?php echo $currentTab === 'leave_balances' ? 'background:#2563EB; color:#ffffff; box-shadow:0 1px 3px rgba(37,99,235,0.25);' : 'color:#475569;'; ?>">
            <i class="fa-solid fa-scale-balanced"></i>
            <span>Leave Balances</span>
        </a>
        <?php endif; ?>
        <a href="index.php?route=leaves/calendar"
           style="display:inline-flex; align-items:center; gap:7px; padding:8px 16px; border-radius:8px; font-size:0.86rem; font-weight:600; text-decoration:none; transition:all 0.15s; <?php echo $currentTab === 'leaves_calendar' ? 'background:#2563EB; color:#ffffff; box-shadow:0 1px 3px rgba(37,99,235,0.25);' : 'color:#475569;'; ?>">
            <i class="fa-solid fa-calendar-check"></i>
            <span>Leave Calendar</span>
        </a>
    </div>
</div>
