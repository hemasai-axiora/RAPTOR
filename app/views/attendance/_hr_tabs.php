<?php
$currentTab = $active_tab ?? '';
?>
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div style="display:inline-flex; flex-wrap:wrap; gap:6px; padding:5px; background:#F1F5F9; border:1px solid #E2E8F0; border-radius:12px;">
        <a href="index.php?route=attendance/approvals"
           style="display:inline-flex; align-items:center; gap:7px; padding:8px 16px; border-radius:8px; font-size:0.86rem; font-weight:600; text-decoration:none; transition:all 0.15s; <?php echo $currentTab === 'attendance_approvals' ? 'background:#2563EB; color:#ffffff; box-shadow:0 1px 3px rgba(37,99,235,0.25);' : 'color:#475569;'; ?>">
            <i class="fa-solid fa-user-check"></i>
            <span>Attendance Approvals</span>
        </a>
        <a href="index.php?route=attendance/report"
           style="display:inline-flex; align-items:center; gap:7px; padding:8px 16px; border-radius:8px; font-size:0.86rem; font-weight:600; text-decoration:none; transition:all 0.15s; <?php echo $currentTab === 'attendance_report' ? 'background:#2563EB; color:#ffffff; box-shadow:0 1px 3px rgba(37,99,235,0.25);' : 'color:#475569;'; ?>">
            <i class="fa-solid fa-clipboard-user"></i>
            <span>Attendance Report</span>
        </a>
    </div>
</div>
