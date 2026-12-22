<?php
// Attendance Report — Daily log (login/logout), Employee summary (leaves + LOP), Team summary.
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$fmtDays = fn($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
$fmtMin = fn($m) => intdiv((int) $m, 60) . 'h ' . str_pad((string) ((int) $m % 60), 2, '0', STR_PAD_LEFT) . 'm';
$pctClass = fn($p) => $p >= 90 ? 'good' : ($p >= 75 ? 'mid' : 'low');

$baseParams = array_filter([
    'route' => 'attendance/report', 'from' => $from, 'to' => $to, 'month' => $month,
    'team_id' => $team_id, 'user_id' => $user_id,
]);
$tabUrl = fn($v) => 'index.php?' . http_build_query($baseParams + ['view' => $v]);
$exportUrl = 'index.php?' . http_build_query(array_merge($baseParams, ['route' => 'attendance/exportReport', 'view' => $report_view]));

// Range totals (from the employee summary, so they match the Employee / Team tabs and the export)
$isSingleDay = ($from === $to);
$staffCount = count($summary);
$isMultiStaffRange = (!$isSingleDay && $staffCount > 1);
$tot = ['working' => 0, 'present' => 0.0, 'leave' => 0.0, 'lop' => 0.0, 'late' => 0, 'early' => 0, 'minutes' => 0, 'unmarked' => 0];
foreach ($summary as $s) {
    $tot['working'] = max($tot['working'], (int) $s['working_days']);
    $tot['present'] += $s['present_days'];
    $tot['leave'] += $s['paid_leave_days'];
    $tot['lop'] += $s['lop_days'];
    $tot['late'] += $s['late_count'];
    $tot['early'] += $s['early_logout_count'];
    $tot['minutes'] += $s['worked_minutes'];
    $tot['unmarked'] += $s['unmarked_days'];
}
$rangeLabel = $month ? date('F Y', strtotime($month . '-01')) . ($to < date('Y-m-t', strtotime($month . '-01')) ? ' (to ' . date('j M', strtotime($to)) . ')' : '') : ($from === $to ? date('j M Y', strtotime($from)) : date('j M Y', strtotime($from)) . ' → ' . date('j M Y', strtotime($to)));
?>
<link href="<?php echo URLROOT; ?>/assets/css/attendance-report.css?v=1.0.1" rel="stylesheet">
<?php include __DIR__ . '/_hr_tabs.php'; ?>

<?php foreach (['error' => $error, 'report_error' => $_SESSION['report_error'] ?? '', 'report_success' => $_SESSION['report_success'] ?? ''] as $kind => $msg): if (!$msg) { continue; } ?>
    <div class="alert <?php echo $kind === 'report_success' ? 'alert-success' : 'alert-danger'; ?> alert-dismissible fade show border-0 shadow-sm mb-3" role="alert">
        <i class="fa-solid <?php echo $kind === 'report_success' ? 'fa-circle-check' : 'fa-triangle-exclamation'; ?> me-2"></i><?php echo $h($msg); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endforeach; unset($_SESSION['report_error'], $_SESSION['report_success']); ?>

<!-- Filters -->
<div class="att-card mb-4">
    <form method="GET" class="row g-3 align-items-end" id="att-report-form">
        <input type="hidden" name="route" value="attendance/report">
        <input type="hidden" name="view" value="<?php echo $h($report_view); ?>">
        <div class="col-6 col-md-2">
            <label class="att-label" for="att-month">Month</label>
            <input type="month" name="month" id="att-month" value="<?php echo $h($month); ?>" max="<?php echo date('Y-m'); ?>" class="form-control">
        </div>
        <div class="col-6 col-md-2">
            <label class="att-label" for="attendance_from">From Date</label>
            <input type="date" name="from" id="attendance_from" value="<?php echo $h($from); ?>" max="<?php echo date('Y-m-d'); ?>" class="form-control">
        </div>
        <div class="col-6 col-md-2">
            <label class="att-label" for="attendance_to">To Date</label>
            <input type="date" name="to" id="attendance_to" value="<?php echo $h($to); ?>" max="<?php echo date('Y-m-d'); ?>" class="form-control">
        </div>
        <div class="col-6 col-md-2">
            <label class="att-label" for="att-team">Team</label>
            <select name="team_id" id="att-team" class="form-select">
                <option value="">All Teams</option>
                <?php foreach ($teams as $t): ?>
                    <option value="<?php echo (int) $t->team_id; ?>" <?php echo (int) $team_id === (int) $t->team_id ? 'selected' : ''; ?>><?php echo $h($t->name); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="att-label" for="att-user">Employee</label>
            <select name="user_id" id="att-user" class="form-select">
                <option value="">All Employees</option>
                <?php foreach ($employees as $e): ?>
                    <option value="<?php echo (int) $e->user_id; ?>" <?php echo (int) $user_id === (int) $e->user_id ? 'selected' : ''; ?>><?php echo $h($e->employee_name); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-primary flex-fill fw-semibold"><i class="fa-solid fa-filter me-1"></i>Apply</button>
            <a class="btn btn-outline-success fw-semibold" href="<?php echo $h($exportUrl); ?>" title="Export Excel (Daily Log, Employee Summary, Team Summary)"><i class="fa-solid fa-file-excel"></i></a>
        </div>
        <div class="col-12">
            <input type="search" id="att-report-search" class="form-control form-control-sm" placeholder="Quick search in the table below: name, team, status…">
        </div>
    </form>
</div>

<!-- Summary tiles -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="all"><div class="att-tile-label">Working Days</div><div class="att-tile-value"><?php echo (int) $tot['working']; ?></div><?php if ($isMultiStaffRange): ?><div class="att-tile-sub"><?php echo $staffCount; ?> Staff</div><?php endif; ?></div></div>
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="all"><div class="att-tile-label"><?php echo $isSingleDay ? 'Present' : ($isMultiStaffRange ? 'Present (Emp-Days)' : 'Present Days'); ?></div><div class="att-tile-value is-success"><?php echo $fmtDays($tot['present']); ?></div></div></div>
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="all"><div class="att-tile-label"><?php echo $isSingleDay ? 'On Leave' : ($isMultiStaffRange ? 'Leave (Emp-Days)' : 'Leave Days'); ?></div><div class="att-tile-value"><?php echo $fmtDays($tot['leave']); ?></div></div></div>
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="lop"><div class="att-tile-label"><?php echo $isSingleDay ? 'LOP' : ($isMultiStaffRange ? 'LOP (Emp-Days)' : 'LOP Days'); ?></div><div class="att-tile-value is-danger"><?php echo $fmtDays($tot['lop']); ?></div></div></div>
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="late"><div class="att-tile-label">Late Logins</div><div class="att-tile-value is-danger"><?php echo (int) $tot['late']; ?></div></div></div>
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="early"><div class="att-tile-label">Early Logouts</div><div class="att-tile-value is-warning"><?php echo (int) $tot['early']; ?></div></div></div>
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="pending"><div class="att-tile-label">Not Checked In</div><div class="att-tile-value is-warning"><?php echo count($not_checked_in); ?></div></div></div>
    <div class="col-6 col-md"><div class="att-tile" data-att-filter="all"><div class="att-tile-label">Total Hours</div><div class="att-tile-value"><?php echo round($tot['minutes'] / 60, 1); ?>h</div></div></div>
</div>

<!-- Tabs -->
<div class="att-tabs">
    <a class="att-tab <?php echo $report_view === 'logs' ? 'active' : ''; ?>" href="<?php echo $h($tabUrl('logs')); ?>"><i class="fa-solid fa-list-check me-1"></i>Daily Log (In / Out)</a>
    <a class="att-tab <?php echo $report_view === 'employees' ? 'active' : ''; ?>" href="<?php echo $h($tabUrl('employees')); ?>"><i class="fa-solid fa-user me-1"></i>Employee Summary (Leaves &amp; LOP)</a>
    <a class="att-tab <?php echo $report_view === 'teams' ? 'active' : ''; ?>" href="<?php echo $h($tabUrl('teams')); ?>"><i class="fa-solid fa-users me-1"></i>Team Summary</a>
</div>

<?php if ($report_view === 'employees'): ?>
<!-- Employee summary -->
<div class="att-card" id="attendance-logs-card">
    <div class="att-section-head"><h5><i class="fa-solid fa-user me-2"></i>Employee Attendance, Leaves &amp; LOP — <?php echo $h($rangeLabel); ?></h5><span class="badge bg-secondary"><?php echo count($summary); ?> employees</span></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 att-table" id="attendance-report-table">
            <thead><tr>
                <th>Emp ID</th><th>Employee</th><th>Team</th>
                <th class="att-num">Working Days</th><th class="att-num">Present</th><th class="att-num">WFH</th><th class="att-num">Half Days</th>
                <th class="att-num">Paid Leave</th><th class="att-num">Unpaid Leave</th><th class="att-num">Absent</th><th class="att-num">LOP Days</th>
                <th class="att-num">Unmarked</th><th class="att-num">Late</th><th class="att-num">Early Out</th><th class="att-num">Missed Logout</th>
                <th class="att-num">Avg In</th><th class="att-num">Avg Out</th><th class="att-num">Worked</th><th class="att-num">Attendance %</th>
            </tr></thead>
            <tbody>
            <?php if (empty($summary)): ?>
                <tr><td colspan="19" class="text-center py-5 att-muted">No employees match these filters.</td></tr>
            <?php else: foreach ($summary as $s): ?>
                <tr data-late="<?php echo $s['late_count'] > 0 ? 1 : 0; ?>" data-early="<?php echo $s['early_logout_count'] > 0 ? 1 : 0; ?>" data-lop="<?php echo $s['lop_days'] > 0 ? 1 : 0; ?>">
                    <td class="att-muted font-monospace small"><?php echo $h($s['employee_code'] ?: '—'); ?></td>
                    <td class="fw-semibold"><a href="<?php echo $h('index.php?' . http_build_query($baseParams + ['view' => 'logs', 'user_id' => $s['user_id']])); ?>" class="text-decoration-none" title="Show this employee's daily log"><?php echo $h($s['employee_name']); ?></a></td>
                    <td class="att-muted"><?php echo $h($s['team_name'] ?: '—'); ?></td>
                    <td class="att-num"><?php echo (int) $s['working_days']; ?></td>
                    <td class="att-num"><?php echo $fmtDays($s['present_days']); ?></td>
                    <td class="att-num"><?php echo (int) $s['wfh_days']; ?></td>
                    <td class="att-num"><?php echo (int) $s['half_days']; ?></td>
                    <td class="att-num" title="<?php echo $h(implode(', ', array_map(fn($k, $v) => $k . ': ' . $fmtDays($v), array_keys($s['leave_by_type']), $s['leave_by_type']))); ?>"><?php echo $fmtDays($s['paid_leave_days']); ?></td>
                    <td class="att-num"><?php echo $fmtDays($s['unpaid_leave_days']); ?></td>
                    <td class="att-num"><?php echo (int) $s['absent_days']; ?></td>
                    <td class="att-num <?php echo $s['lop_days'] > 0 ? 'att-lop' : ''; ?>"><?php echo $fmtDays($s['lop_days']); ?></td>
                    <td class="att-num att-muted"><?php echo (int) $s['unmarked_days']; ?></td>
                    <td class="att-num"><?php echo (int) $s['late_count']; ?></td>
                    <td class="att-num"><?php echo (int) $s['early_logout_count']; ?></td>
                    <td class="att-num"><?php echo (int) $s['missed_logout_count']; ?></td>
                    <td class="att-num"><?php echo $h($s['avg_login'] ?? '—'); ?></td>
                    <td class="att-num"><?php echo $h($s['avg_logout'] ?? '—'); ?></td>
                    <td class="att-num"><?php echo $fmtMin($s['worked_minutes']); ?></td>
                    <td class="att-num"><span class="att-pct <?php echo $pctClass($s['attendance_percent']); ?>"><?php echo $s['attendance_percent']; ?>%</span></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <div class="att-footnote">
        <strong>How it's counted:</strong> working days exclude weekly offs, holidays and days before joining.
        <strong>LOP</strong> = absent days + ½ per half day + approved unpaid/LOP leave (+ ½ for a half-day leave with no login).
        <strong>Unmarked</strong> = past working days with no login and no leave that haven't been auto-marked yet (today is never auto-marked).
        <strong>Attendance %</strong> = (present + paid leave) ÷ working days. Hover Paid Leave for the leave-type breakdown.
    </div>
</div>

<?php elseif ($report_view === 'teams'): ?>
<!-- Team summary -->
<div class="att-card" id="attendance-logs-card">
    <div class="att-section-head"><h5><i class="fa-solid fa-users me-2"></i>Team Attendance, Leaves &amp; LOP — <?php echo $h($rangeLabel); ?></h5><span class="badge bg-secondary"><?php echo count($team_summary); ?> teams</span></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 att-table" id="attendance-report-table">
            <thead><tr>
                <th>Team</th><th class="att-num">Members</th><th class="att-num">Working Days</th><th class="att-num">Present</th><th class="att-num">WFH</th>
                <th class="att-num">Half Days</th><th class="att-num">Paid Leave</th><th class="att-num">Unpaid Leave</th><th class="att-num">Absent</th>
                <th class="att-num">LOP Days</th><th class="att-num">Late</th><th class="att-num">Early Out</th><th class="att-num">Worked</th><th class="att-num">Attendance %</th>
            </tr></thead>
            <tbody>
            <?php if (empty($team_summary)): ?>
                <tr><td colspan="14" class="text-center py-5 att-muted">No teams match these filters.</td></tr>
            <?php else: foreach ($team_summary as $t): ?>
                <tr data-late="<?php echo $t['late_count'] > 0 ? 1 : 0; ?>" data-early="<?php echo $t['early_logout_count'] > 0 ? 1 : 0; ?>" data-lop="<?php echo $t['lop_days'] > 0 ? 1 : 0; ?>">
                    <td class="fw-semibold">
                        <?php if ($t['team_id']): ?>
                            <a href="<?php echo $h('index.php?' . http_build_query(array_merge($baseParams, ['view' => 'employees', 'team_id' => $t['team_id']]))); ?>" class="text-decoration-none" title="Show this team's employees"><?php echo $h($t['team_name']); ?></a>
                        <?php else: echo $h($t['team_name']); endif; ?>
                    </td>
                    <td class="att-num"><?php echo (int) $t['members']; ?></td>
                    <td class="att-num"><?php echo (int) $t['working_days']; ?></td>
                    <td class="att-num"><?php echo $fmtDays($t['present_days']); ?></td>
                    <td class="att-num"><?php echo (int) $t['wfh_days']; ?></td>
                    <td class="att-num"><?php echo (int) $t['half_days']; ?></td>
                    <td class="att-num"><?php echo $fmtDays($t['paid_leave_days']); ?></td>
                    <td class="att-num"><?php echo $fmtDays($t['unpaid_leave_days']); ?></td>
                    <td class="att-num"><?php echo (int) $t['absent_days']; ?></td>
                    <td class="att-num <?php echo $t['lop_days'] > 0 ? 'att-lop' : ''; ?>"><?php echo $fmtDays($t['lop_days']); ?></td>
                    <td class="att-num"><?php echo (int) $t['late_count']; ?></td>
                    <td class="att-num"><?php echo (int) $t['early_logout_count']; ?></td>
                    <td class="att-num"><?php echo $fmtMin($t['worked_minutes']); ?></td>
                    <td class="att-num"><span class="att-pct <?php echo $pctClass($t['attendance_percent']); ?>"><?php echo $t['attendance_percent']; ?>%</span></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
            <?php if (!empty($team_summary)): ?>
            <tfoot><tr>
                <td>All Teams</td>
                <td class="att-num"><?php echo count($summary); ?></td>
                <td class="att-num"><?php echo (int) $tot['working']; ?></td>
                <td class="att-num"><?php echo $fmtDays($tot['present']); ?></td>
                <td class="att-num">—</td><td class="att-num">—</td>
                <td class="att-num"><?php echo $fmtDays($tot['leave']); ?></td>
                <td class="att-num">—</td><td class="att-num">—</td>
                <td class="att-num att-lop"><?php echo $fmtDays($tot['lop']); ?></td>
                <td class="att-num"><?php echo (int) $tot['late']; ?></td>
                <td class="att-num"><?php echo (int) $tot['early']; ?></td>
                <td class="att-num"><?php echo $fmtMin($tot['minutes']); ?></td>
                <td class="att-num"><?php $p = $tot['working'] ? round(($tot['present'] + $tot['leave']) / $tot['working'] * 100, 1) : 0; ?><span class="att-pct <?php echo $pctClass($p); ?>"><?php echo $p; ?>%</span></td>
            </tr></tfoot>
            <?php endif; ?>
        </table>
    </div>
    <div class="att-footnote">Team figures are the sum of their members' days. Click a team to see its employees.</div>
</div>

<?php else: ?>
<!-- Daily log: login / logout -->
<div class="att-card" id="attendance-logs-card">
    <div class="att-section-head"><h5><i class="fa-solid fa-list-check me-2"></i>Attendance Logs — <?php echo $h($rangeLabel); ?></h5><span class="badge bg-secondary"><?php echo count($rows); ?> records</span></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 att-table" id="attendance-report-table">
            <thead><tr>
                <th>Date</th><th>Employee</th><th>Team</th><th>In</th><th>Out</th><th>Worked</th><th>Break</th>
                <th>Flags</th><th>Selfie</th><th>Location</th><th>Status</th><th>Approval</th>
            </tr></thead>
            <tbody>
            <?php if (empty($rows)): ?>
                <tr><td colspan="12" class="text-center py-5 att-muted">No attendance records for this date range.</td></tr>
            <?php else: foreach ($rows as $r):
                $status = strtolower((string) $r->status);
                $statusClass = ['present' => 'success', 'half_day' => 'warning', 'wfh' => 'info', 'absent' => 'danger', 'leave' => 'primary'][$status] ?? 'secondary';
                $acClass = ['Approved' => 'success', 'Pending' => 'warning', 'Rejected' => 'danger'][$r->attendance_status ?? ''] ?? 'secondary';
                $missedOut = !empty($r->login_at) && empty($r->logout_at) && $r->work_date < date('Y-m-d');
            ?>
                <tr data-late="<?php echo !empty($r->is_late) ? 1 : 0; ?>" data-early="<?php echo !empty($r->is_early_logout) ? 1 : 0; ?>" data-lop="<?php echo in_array($status, ['absent', 'half_day'], true) ? 1 : 0; ?>">
                    <td class="att-muted"><?php echo date('D, M d, Y', strtotime($r->work_date)); ?></td>
                    <td class="fw-semibold">
                        <?php echo $h($r->employee_name); ?>
                        <a class="text-primary small ms-1 text-decoration-none" title="View route details" href="index.php?route=location/member/<?php echo (int) $r->user_id; ?>&date=<?php echo urlencode($r->work_date); ?>"><i class="fa-solid fa-route"></i></a>
                    </td>
                    <td class="att-muted"><?php echo $h($r->team_name ?? '—'); ?></td>
                    <td><?php echo $r->login_at ? formatToLocalTime($r->login_at, 'h:i A') : '—'; ?></td>
                    <td><?php echo $r->logout_at ? formatToLocalTime($r->logout_at, 'h:i A') : ($missedOut ? '<span class="badge bg-danger-subtle text-danger" title="Logged in but never logged out">MISSED</span>' : '—'); ?></td>
                    <td class="fw-semibold"><?php echo $fmtMin($r->worked_minutes); ?></td>
                    <td class="att-muted"><?php echo (int) $r->break_minutes; ?>m</td>
                    <td>
                        <?php if ($r->is_late): ?><span class="badge bg-danger-subtle text-danger">L</span><?php endif; ?>
                        <?php if ($r->is_early_logout): ?><span class="badge bg-warning-subtle text-warning">E</span><?php endif; ?>
                        <?php if ($r->geofence_ok === '0' || $r->geofence_ok === 0): ?><span class="badge bg-info-subtle text-info">G</span><?php endif; ?>
                    </td>
                    <td>
                        <?php foreach (['login_selfie_url' => 'IN', 'logout_selfie_url' => 'OUT'] as $col => $alt): if (empty($r->$col)) { continue; } $u = 'index.php?route=file/show&key=' . urlencode($r->$col); ?>
                            <a href="<?php echo $h($u); ?>" target="_blank" title="<?php echo $alt; ?> selfie"><img src="<?php echo $h($u); ?>" alt="<?php echo $alt; ?>" class="att-selfie"></a>
                        <?php endforeach; ?>
                        <?php if (empty($r->login_selfie_url) && empty($r->logout_selfie_url)): ?><span class="att-muted">—</span><?php endif; ?>
                    </td>
                    <td class="small">
                        <?php if (!empty($r->login_lat) && !empty($r->login_lng)): ?>
                            <a href="https://www.google.com/maps?q=<?php echo urlencode($r->login_lat . ',' . $r->login_lng); ?>" target="_blank" class="text-decoration-none text-success d-block"><i class="fa-solid fa-location-dot me-1"></i>IN: <?php echo round((float) $r->login_lat, 4) . ', ' . round((float) $r->login_lng, 4); ?></a>
                        <?php endif; ?>
                        <?php if (!empty($r->logout_lat) && !empty($r->logout_lng)): ?>
                            <a href="https://www.google.com/maps?q=<?php echo urlencode($r->logout_lat . ',' . $r->logout_lng); ?>" target="_blank" class="text-decoration-none text-warning d-block"><i class="fa-solid fa-location-dot me-1"></i>OUT: <?php echo round((float) $r->logout_lat, 4) . ', ' . round((float) $r->logout_lng, 4); ?></a>
                        <?php endif; ?>
                        <?php if (empty($r->login_lat) && empty($r->logout_lat)): ?><span class="att-muted">—</span><?php endif; ?>
                    </td>
                    <td><span class="badge bg-<?php echo $statusClass; ?>-subtle text-<?php echo $statusClass; ?>"><?php echo strtoupper(str_replace('_', ' ', $status)); ?></span></td>
                    <td><span class="badge bg-<?php echo $acClass; ?>-subtle text-<?php echo $acClass; ?>"><?php echo strtoupper($r->attendance_status ?? ''); ?></span></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <div class="att-footnote">
        <strong>Flags:</strong> <span class="badge bg-danger-subtle text-danger">L</span> Late login · <span class="badge bg-warning-subtle text-warning">E</span> Early logout · <span class="badge bg-info-subtle text-info">G</span> Outside geofence · <span class="badge bg-danger-subtle text-danger">MISSED</span> No logout recorded.
        Approved leave days are listed in the Employee Summary tab.
    </div>
</div>
<?php endif; ?>

<!-- Not checked in on the To date -->
<div class="att-card mt-4" id="attendance-pending-card">
    <div class="att-section-head is-warning">
        <h5><i class="fa-solid fa-user-clock me-2"></i>Not Checked In — <?php echo $h(date('D, j M Y', strtotime($to))); ?></h5>
        <span class="badge bg-warning text-dark"><?php echo count($not_checked_in); ?> pending</span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 att-table" id="attendance-pending-table">
            <thead><tr><th>Emp ID</th><th>Employee</th><th>Role</th><th>Team</th><th>Status</th></tr></thead>
            <tbody>
            <?php if (empty($not_checked_in)): ?>
                <tr><td colspan="5" class="text-center py-4 text-success fw-semibold">Everyone expected to work on <?php echo $h($to); ?> has checked in (weekly offs, holidays and approved leave are excluded).</td></tr>
            <?php else: foreach ($not_checked_in as $nc): ?>
                <tr>
                    <td class="font-monospace small att-muted"><?php echo $h($nc->employee_code ?: '—'); ?></td>
                    <td class="fw-semibold"><?php echo $h($nc->employee_name); ?></td>
                    <td class="att-muted"><?php echo $h(strtoupper($nc->role_name ?? 'EMPLOYEE')); ?></td>
                    <td class="att-muted"><?php echo $h($nc->team_name ?? '—'); ?></td>
                    <td><span class="badge bg-warning-subtle text-warning border border-warning-subtle">NOT CHECKED IN</span></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('att-report-form');
    var month = document.getElementById('att-month');
    var from = document.getElementById('attendance_from');
    var to = document.getElementById('attendance_to');
    // Month and From/To are alternatives: picking one clears the other.
    if (month) {
        month.addEventListener('change', function () { if (month.value) { from.value = ''; to.value = ''; form.submit(); } });
    }
    [from, to].forEach(function (el) { el && el.addEventListener('change', function () { if (month) month.value = ''; }); });
    var team = document.getElementById('att-team');
    if (team) { team.addEventListener('change', function () { var u = document.getElementById('att-user'); if (u) u.value = ''; }); }

    var inp = document.getElementById('att-report-search');
    var activeFilter = 'all';
    function applyAttendanceFilters() {
        var q = inp ? (inp.value || '').toLowerCase().trim() : '';
        document.querySelectorAll('#attendance-report-table tbody tr').forEach(function (tr) {
            if (tr.querySelector('td[colspan]')) return;
            var matchSearch = (q === '' || (tr.textContent || '').toLowerCase().indexOf(q) !== -1);
            var matchTile = activeFilter === 'all' || tr.dataset[activeFilter] === '1';
            tr.style.display = (matchSearch && matchTile) ? '' : 'none';
        });
        document.querySelectorAll('#attendance-pending-table tbody tr').forEach(function (tr) {
            if (tr.querySelector('td[colspan]')) return;
            tr.style.display = (q === '' || (tr.textContent || '').toLowerCase().indexOf(q) !== -1) ? '' : 'none';
        });
    }
    if (inp) { inp.addEventListener('input', applyAttendanceFilters); }

    document.querySelectorAll('.att-tile').forEach(function (tile) {
        tile.addEventListener('click', function () {
            document.querySelectorAll('.att-tile').forEach(function (t) { t.classList.remove('active'); });
            tile.classList.add('active');
            var f = tile.dataset.attFilter || 'all';
            var target = 'attendance-logs-card';
            if (f === 'pending') { activeFilter = 'all'; target = 'attendance-pending-card'; } else { activeFilter = f; }
            applyAttendanceFilters();
            var card = document.getElementById(target);
            if (card) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });
});
</script>
