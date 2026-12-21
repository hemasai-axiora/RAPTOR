<?php
// Quick roll-ups for the summary tiles
$totPresent = 0; $totLate = 0; $totEarly = 0; $totMins = 0;
if (!empty($rows)) {
    foreach ($rows as $r) {
        if (in_array($r->status, ['present', 'half_day', 'wfh'])) { $totPresent++; }
        if ($r->is_late) { $totLate++; }
        if ($r->is_early_logout) { $totEarly++; }
        $totMins += (int) $r->worked_minutes;
    }
}
$totHrs = round($totMins / 60, 1);
?>

<?php if (!empty($error)): ?>
    <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm mb-3" role="alert" style="background: rgba(239, 68, 68, 0.1); color: var(--danger);">
        <i class="fa-solid fa-triangle-exclamation me-2"></i> <?php echo htmlspecialchars($error); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>
<?php if (!empty($_SESSION['report_success'])): ?>
    <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm mb-3" role="alert" style="background: rgba(16, 185, 129, 0.12); color: #047857;">
        <i class="fa-solid fa-circle-check me-2"></i> <?php echo htmlspecialchars($_SESSION['report_success']); unset($_SESSION['report_success']); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>
<?php if (!empty($_SESSION['report_error'])): ?>
    <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm mb-3" role="alert" style="background: rgba(239, 68, 68, 0.1); color: var(--danger);">
        <i class="fa-solid fa-triangle-exclamation me-2"></i> <?php echo htmlspecialchars($_SESSION['report_error']); unset($_SESSION['report_error']); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- Filters (Theme-aware Card) -->
<div class="pulse-card mb-4" style="background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 14px; padding: 1.5rem; box-shadow: var(--shadow-soft);">
    <form method="GET" class="row g-3 align-items-end">
        <input type="hidden" name="route" value="attendance/report">
        <div class="col-6 col-md-2">
            <label class="form-label" style="display:block; font-size:0.76rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.4px; margin-bottom:0.35rem;">From Date</label>
            <input type="date" name="from" id="attendance_from" value="<?php echo htmlspecialchars($from); ?>" class="form-control" style="border-radius: 8px; border-color: var(--border-strong);">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label" style="display:block; font-size:0.76rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.4px; margin-bottom:0.35rem;">To Date</label>
            <input type="date" name="to" id="attendance_to" value="<?php echo htmlspecialchars($to); ?>" class="form-control" style="border-radius: 8px; border-color: var(--border-strong);">
        </div>
        <div class="col-12 col-md-3">
            <label class="form-label" for="att-report-search" style="display:block; font-size:0.76rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.4px; margin-bottom:0.35rem;">Search Employee / Team</label>
            <input type="search" id="att-report-search" class="form-control" placeholder="Search name, team, status..." style="border-radius: 8px; border-color: var(--border-strong);">
        </div>
        <div class="col-12 col-md-5 d-flex gap-2">
            <button type="submit" class="btn btn-primary px-4" style="background: var(--primary); border: none; border-radius: 8px; font-weight: 600;"
                    onmouseover="this.style.background='var(--primary-strong)'" onmouseout="this.style.background='var(--primary)'">
                <i class="fa-solid fa-filter me-2"></i>Apply Filter
            </button>
            <a class="btn btn-outline-success px-4" href="index.php?route=attendance/exportReport&from=<?php echo urlencode($from); ?>&to=<?php echo urlencode($to); ?>"
               style="border-color: var(--success); color: var(--success); border-radius: 8px; font-weight: 600;"
               onmouseover="this.style.background='var(--success)'; this.style.color='#fff';" onmouseout="this.style.background='transparent'; this.style.color='var(--success)';">
                <i class="fa-solid fa-file-excel me-2"></i>Export Excel
            </a>
        </div>
    </form>
</div>

<!-- Summary Tiles (Interactive / Clickable) -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md">
        <div class="pulse-card text-center att-stat-tile" data-att-filter="all" style="cursor:pointer; background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px; padding: 1.25rem; box-shadow: var(--shadow-soft); transition: border-color 0.15s, transform 0.15s;">
            <div class="card-title mb-1" style="font-size:0.75rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;">Total Records</div>
            <div class="fs-3 fw-bold" style="color: var(--text-primary); font-weight: 800;"><?php echo count($rows); ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="pulse-card text-center att-stat-tile" data-att-filter="late" style="cursor:pointer; background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px; padding: 1.25rem; box-shadow: var(--shadow-soft); transition: border-color 0.15s, transform 0.15s;">
            <div class="card-title mb-1" style="font-size:0.75rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;">Late Logins</div>
            <div class="fs-3 fw-bold text-danger" style="font-weight: 800;"><?php echo $totLate; ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="pulse-card text-center att-stat-tile" data-att-filter="early" style="cursor:pointer; background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px; padding: 1.25rem; box-shadow: var(--shadow-soft); transition: border-color 0.15s, transform 0.15s;">
            <div class="card-title mb-1" style="font-size:0.75rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;">Early Logouts</div>
            <div class="fs-3 fw-bold text-warning" style="font-weight: 800;"><?php echo $totEarly; ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="pulse-card text-center att-stat-tile" data-att-filter="pending" style="cursor:pointer; background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px; padding: 1.25rem; box-shadow: var(--shadow-soft); transition: border-color 0.15s, transform 0.15s;">
            <div class="card-title mb-1" style="font-size:0.75rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;">Pending Attendance</div>
            <div class="fs-3 fw-bold" style="color: #d97706; font-weight: 800;"><?php echo count($not_checked_in ?? []); ?></div>
        </div>
    </div>
    <div class="col-6 col-md">
        <div class="pulse-card text-center att-stat-tile" data-att-filter="all" style="cursor:pointer; background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 12px; padding: 1.25rem; box-shadow: var(--shadow-soft); transition: border-color 0.15s, transform 0.15s;">
            <div class="card-title mb-1" style="font-size:0.75rem; font-weight:700; color: var(--text-secondary); text-transform:uppercase; letter-spacing:0.5px;">Total Hours</div>
            <div class="fs-3 fw-bold" style="color: var(--text-primary); font-weight: 800;"><?php echo $totHrs; ?></div>
        </div>
    </div>
</div>

<!-- Table Container -->
<div class="pulse-card" id="attendance-logs-card" style="background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 14px; padding: 1.75rem; box-shadow: var(--shadow-soft);">
    
    <!-- Table Header Section -->
    <div style="display:flex; align-items:center; gap:0.6rem; background: var(--primary-soft); padding:0.85rem 1.1rem; border-radius:10px; border-left:4px solid var(--primary); margin-bottom:1.5rem;">
        <i class="fa-solid fa-list-check" style="color: var(--primary); font-size:1.05rem;"></i>
        <h5 style="margin:0; font-size:0.98rem; font-weight:700; color: var(--primary);">
            Attendance Logs (<?php echo htmlspecialchars($from); ?> &rarr; <?php echo htmlspecialchars($to); ?>)
        </h5>
    </div>

    <div class="table-responsive">
        <table class="table align-middle mb-0" id="attendance-report-table" style="border-collapse: separate; border-spacing: 0;">
            <thead>
                <tr style="background: var(--primary-soft);">
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Date</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Employee</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Team</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">In</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Out</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Worked</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Break</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Flags</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Selfie</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Location</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Status</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; letter-spacing:0.4px; padding:0.85rem 1rem; border-bottom:2px solid var(--border-color);">Approval</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($rows)): ?>
                <tr>
                    <td colspan="12" class="text-center py-5" style="color: var(--text-secondary);">
                        No attendance records for this date range.
                    </td>
                </tr>
            <?php else: foreach ($rows as $i => $r):
                $rowBg = ($i % 2 === 0) ? 'var(--panel-dark)' : 'var(--surface-soft)';
            ?>
                <tr data-late="<?php echo !empty($r->is_late) ? '1' : '0'; ?>" data-early="<?php echo !empty($r->is_early_logout) ? '1' : '0'; ?>" style="background: <?php echo $rowBg; ?>; border-bottom: 1px solid var(--border-color); transition: background 0.15s;"
                    onmouseover="this.style.background='var(--primary-soft)'" onmouseout="this.style.background='<?php echo $rowBg; ?>'">
                    <td style="padding:0.85rem 1rem; color: var(--text-secondary); font-size:0.88rem;">
                        <?php echo date('M d, Y', strtotime($r->work_date)); ?>
                    </td>
                    <td style="padding:0.85rem 1rem; font-weight:600; color: var(--text-primary); font-size:0.88rem;">
                        <?php echo htmlspecialchars($r->employee_name); ?>
                        <a class="text-primary small ms-1" title="View route details"
                           href="index.php?route=location/member/<?php echo (int)$r->user_id; ?>&date=<?php echo urlencode($r->work_date); ?>"
                           style="text-decoration: none;">
                            <i class="fa-solid fa-route"></i>
                        </a>
                    </td>
                    <td style="padding:0.85rem 1rem; color: var(--text-secondary); font-size:0.88rem;">
                        <?php echo htmlspecialchars($r->team_name ?? '—'); ?>
                    </td>
                    <td style="padding:0.85rem 1rem; color: var(--text-primary); font-size:0.88rem; font-weight: 500;">
                        <?php echo $r->login_at ? formatToLocalTime($r->login_at, 'h:i A') : '—'; ?>
                    </td>
                    <td style="padding:0.85rem 1rem; color: var(--text-primary); font-size:0.88rem; font-weight: 500;">
                        <?php echo $r->logout_at ? formatToLocalTime($r->logout_at, 'h:i A') : '—'; ?>
                    </td>
                    <td style="padding:0.85rem 1rem; color: var(--text-primary); font-size:0.88rem; font-weight: 600;">
                        <?php echo floor($r->worked_minutes / 60) . 'h ' . ($r->worked_minutes % 60) . 'm'; ?>
                    </td>
                    <td style="padding:0.85rem 1rem; color: var(--text-secondary); font-size:0.88rem;">
                        <?php echo (int)$r->break_minutes; ?>m
                    </td>
                    <td style="padding:0.85rem 1rem;">
                        <div class="d-flex gap-1 flex-wrap">
                            <?php if ($r->is_late): ?><span class="badge bg-danger-subtle text-danger" style="font-weight:700;">L</span> <?php endif; ?>
                            <?php if ($r->is_early_logout): ?><span class="badge bg-warning-subtle text-warning" style="font-weight:700;">E</span> <?php endif; ?>
                            <?php if ($r->geofence_ok === '0' || $r->geofence_ok === 0): ?><span class="badge bg-info-subtle text-info" style="font-weight:700;">G</span><?php endif; ?>
                        </div>
                    </td>
                    <td style="padding:0.85rem 1rem;">
                        <div class="d-flex gap-1 align-items-center">
                            <?php if (!empty($r->login_selfie_url)):
                                $inUrl = 'index.php?route=file/show&key=' . urlencode($r->login_selfie_url);
                            ?>
                                <a href="<?php echo $inUrl; ?>" target="_blank" title="Check-in Selfie">
                                    <img src="<?php echo $inUrl; ?>" alt="IN" style="width:36px; height:36px; object-fit:cover; border-radius:6px; border:1px solid var(--border-color);">
                                </a>
                            <?php endif; ?>
                            <?php if (!empty($r->logout_selfie_url)):
                                $outUrl = 'index.php?route=file/show&key=' . urlencode($r->logout_selfie_url);
                            ?>
                                <a href="<?php echo $outUrl; ?>" target="_blank" title="Check-out Selfie">
                                    <img src="<?php echo $outUrl; ?>" alt="OUT" style="width:36px; height:36px; object-fit:cover; border-radius:6px; border:1px solid var(--border-color);">
                                </a>
                            <?php endif; ?>
                            <?php if (empty($r->login_selfie_url) && empty($r->logout_selfie_url)): ?>
                                <span class="text-muted small">—</span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td style="padding:0.85rem 1rem; font-size:0.78rem;">
                        <div class="d-flex flex-column gap-1">
                            <?php if (!empty($r->login_lat) && !empty($r->login_lng)): ?>
                                <a href="https://www.google.com/maps?q=<?php echo urlencode($r->login_lat . ',' . $r->login_lng); ?>" target="_blank" class="text-decoration-none text-success" title="Check-in Location">
                                    <i class="fa-solid fa-location-dot me-1"></i>IN: <?php echo round((float)$r->login_lat, 4) . ', ' . round((float)$r->login_lng, 4); ?>
                                </a>
                            <?php endif; ?>
                            <?php if (!empty($r->logout_lat) && !empty($r->logout_lng)): ?>
                                <a href="https://www.google.com/maps?q=<?php echo urlencode($r->logout_lat . ',' . $r->logout_lng); ?>" target="_blank" class="text-decoration-none text-warning" title="Check-out Location">
                                    <i class="fa-solid fa-location-dot me-1"></i>OUT: <?php echo round((float)$r->logout_lat, 4) . ', ' . round((float)$r->logout_lng, 4); ?>
                                </a>
                            <?php endif; ?>
                            <?php if (empty($r->login_lat) && empty($r->logout_lat)): ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td style="padding:0.85rem 1rem;">
                        <?php
                            $statusClass = [
                                'present'  => 'success',
                                'half_day' => 'warning',
                                'wfh'      => 'info',
                                'absent'   => 'danger'
                            ][strtolower($r->status)] ?? 'secondary';
                        ?>
                        <span class="badge bg-<?php echo $statusClass; ?>-subtle text-<?php echo $statusClass; ?>" style="font-weight:700;">
                            <?php echo strtoupper($r->status); ?>
                        </span>
                    </td>
                    <td style="padding:0.85rem 1rem;">
                        <?php
                            $acClass = [
                                'Approved' => 'success',
                                'Pending'  => 'warning',
                                'Rejected' => 'danger'
                            ][$r->attendance_status] ?? 'secondary';
                        ?>
                        <span class="badge bg-<?php echo $acClass; ?>-subtle text-<?php echo $acClass; ?>" style="font-weight:700;">
                            <?php echo strtoupper($r->attendance_status ?? ''); ?>
                        </span>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <div style="border-top: 1px solid var(--border-color); margin-top: 1.5rem; padding-top: 1rem; color: var(--text-secondary); font-size: 0.8rem;">
        <strong>Flags Guide:</strong> <span class="badge bg-danger-subtle text-danger me-1">L</span> Late Login &middot; <span class="badge bg-warning-subtle text-warning me-1">E</span> Early Logout &middot; <span class="badge bg-info-subtle text-info">G</span> Outside Geofence Boundary
    </div>
</div>

<!-- Pending Attendance (Not Checked In on To Date) -->
<div class="pulse-card mt-4" id="attendance-pending-card" style="background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: 14px; padding: 1.75rem; box-shadow: var(--shadow-soft);">
    <div style="display:flex; align-items:center; justify-content:space-between; gap:0.6rem; background: rgba(245, 158, 11, 0.12); padding:0.85rem 1.1rem; border-radius:10px; border-left:4px solid #f59e0b; margin-bottom:1.25rem;">
        <div style="display:flex; align-items:center; gap:0.6rem;">
            <i class="fa-solid fa-user-clock" style="color: #d97706; font-size:1.05rem;"></i>
            <h5 style="margin:0; font-size:0.98rem; font-weight:700; color: #d97706;">
                Pending Attendance — Not Checked In (<?php echo htmlspecialchars($to); ?>)
            </h5>
        </div>
        <span class="badge bg-warning text-dark"><?php echo count($not_checked_in ?? []); ?> Pending</span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0" id="attendance-pending-table">
            <thead>
                <tr style="background: var(--primary-soft);">
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; padding:0.75rem 1rem;">Emp ID</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; padding:0.75rem 1rem;">Employee</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; padding:0.75rem 1rem;">Role</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; padding:0.75rem 1rem;">Team</th>
                    <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; padding:0.75rem 1rem;">Status</th>
                    <?php if (!empty($can_mark_pending)): ?>
                        <th style="background: var(--primary-soft); color: var(--text-secondary); font-size:0.77rem; font-weight:700; text-transform:uppercase; padding:0.75rem 1rem; text-align:right;">Action</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($not_checked_in)): ?>
                <tr>
                    <td colspan="<?php echo !empty($can_mark_pending) ? 6 : 5; ?>" class="text-center py-4 text-success fw-semibold">All active employees have checked in on <?php echo htmlspecialchars($to); ?>.</td>
                </tr>
            <?php else: foreach ($not_checked_in as $nc): ?>
                <tr>
                    <td class="font-monospace small" style="padding:0.75rem 1rem; color: var(--text-secondary);"><?php echo htmlspecialchars($nc->employee_code ?: '—'); ?></td>
                    <td class="fw-semibold" style="padding:0.75rem 1rem; color: var(--text-primary);"><?php echo htmlspecialchars($nc->employee_name); ?></td>
                    <td style="padding:0.75rem 1rem; color: var(--text-secondary);"><?php echo htmlspecialchars(strtoupper($nc->role_name ?? 'EMPLOYEE')); ?></td>
                    <td style="padding:0.75rem 1rem; color: var(--text-secondary);"><?php echo htmlspecialchars($nc->team_name ?? '—'); ?></td>
                    <td style="padding:0.75rem 1rem;"><span class="badge bg-warning-subtle text-warning border border-warning-subtle">NOT CHECKED IN</span></td>
                    <?php if (!empty($can_mark_pending)): ?>
                        <td style="padding:0.75rem 1rem; text-align:right; white-space:nowrap;">
                            <form method="POST" action="index.php?route=attendance/markPending" class="d-inline" onsubmit="return confirm('Mark <?php echo htmlspecialchars(addslashes($nc->employee_name)); ?> as Absent on <?php echo htmlspecialchars($to); ?>?');">
                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                <input type="hidden" name="user_id" value="<?php echo (int) $nc->user_id; ?>">
                                <input type="hidden" name="work_date" value="<?php echo htmlspecialchars($to); ?>">
                                <input type="hidden" name="from" value="<?php echo htmlspecialchars($from); ?>">
                                <input type="hidden" name="to" value="<?php echo htmlspecialchars($to); ?>">
                                <input type="hidden" name="mode" value="absent">
                                <button type="submit" class="btn btn-sm btn-outline-danger me-1">Mark Absent</button>
                            </form>
                            <form method="POST" action="index.php?route=attendance/markPending" class="d-inline" onsubmit="return confirm('Mark <?php echo htmlspecialchars(addslashes($nc->employee_name)); ?> as LOP (Loss of Pay) on <?php echo htmlspecialchars($to); ?>?');">
                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                <input type="hidden" name="user_id" value="<?php echo (int) $nc->user_id; ?>">
                                <input type="hidden" name="work_date" value="<?php echo htmlspecialchars($to); ?>">
                                <input type="hidden" name="from" value="<?php echo htmlspecialchars($from); ?>">
                                <input type="hidden" name="to" value="<?php echo htmlspecialchars($to); ?>">
                                <input type="hidden" name="mode" value="lop">
                                <button type="submit" class="btn btn-sm btn-danger">Mark LOP</button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var inp = document.getElementById('att-report-search');
    var activeFilter = 'all';

    function applyAttendanceFilters() {
        var q = inp ? (inp.value || '').toLowerCase().trim() : '';
        document.querySelectorAll('#attendance-report-table tbody tr').forEach(function (tr) {
            if (tr.querySelector('td[colspan]')) return;
            var matchSearch = (q === '' || (tr.textContent || '').toLowerCase().indexOf(q) !== -1);
            var matchTile = true;
            if (activeFilter === 'late') matchTile = tr.dataset.late === '1';
            else if (activeFilter === 'early') matchTile = tr.dataset.early === '1';
            tr.style.display = (matchSearch && matchTile) ? '' : 'none';
        });
        document.querySelectorAll('#attendance-pending-table tbody tr').forEach(function (tr) {
            if (tr.querySelector('td[colspan]')) return;
            tr.style.display = (q === '' || (tr.textContent || '').toLowerCase().indexOf(q) !== -1) ? '' : 'none';
        });
    }

    if (inp) {
        inp.addEventListener('input', applyAttendanceFilters);
    }

    document.querySelectorAll('.att-stat-tile').forEach(function (tile) {
        tile.addEventListener('click', function () {
            document.querySelectorAll('.att-stat-tile').forEach(function (t) {
                t.style.borderColor = 'var(--border-color)';
            });
            tile.style.borderColor = 'var(--primary)';
            var f = tile.dataset.attFilter || 'all';
            if (f === 'pending') {
                activeFilter = 'all';
                applyAttendanceFilters();
                var pendCard = document.getElementById('attendance-pending-card');
                if (pendCard) pendCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
            } else {
                activeFilter = f;
                applyAttendanceFilters();
                var logsCard = document.getElementById('attendance-logs-card');
                if (logsCard) logsCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });
});
</script>
