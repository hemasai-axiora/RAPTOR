<?php
// Raptor CRM - Phase 3 Item 8: Scheduled Reports & Secure Shareable Links (Gated by analytics_v3_actions_enabled)
$rd = $reports_data ?? ['schedules' => [], 'runs' => [], 'shares' => [], 'share_logs' => []];
$schedules = $rd['schedules'] ?? [];
$runs = $rd['runs'] ?? [];
$shares = $rd['shares'] ?? [];
$shareLogs = $rd['share_logs'] ?? [];
$csrf = $_SESSION['csrf_token'] ?? ($csrf_token ?? '');
$selCid = (int)($campaign_id ?? 0);
$backCamp = $selCid > 0 ? ('&campaign_id=' . $selCid) : '';
?>
<div class="container-fluid px-0">
    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm mb-3">
            <?php echo htmlspecialchars((string)$_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm mb-3">
            <?php echo htmlspecialchars((string)$_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_share_url'])): ?>
        <div class="alert alert-info shadow-sm mb-3">
            <div class="fw-bold mb-1"><i class="fa-solid fa-link me-1"></i>One-Time Shareable Report URL (copy now — raw token is not stored in database):</div>
            <div class="input-group input-group-sm">
                <input type="text" class="form-control font-monospace" id="v3-once-share-url" readonly value="<?php echo htmlspecialchars((string)$_SESSION['flash_share_url']); ?>">
                <button type="button" class="btn btn-primary" onclick="const el=document.getElementById('v3-once-share-url');el.select();navigator.clipboard&&navigator.clipboard.writeText(el.value);">Copy</button>
            </div>
        </div>
        <?php unset($_SESSION['flash_share_url']); ?>
    <?php endif; ?>

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold mb-1"><i class="fa-solid fa-calendar-check text-primary me-2"></i>Scheduled Reports &amp; Secure Share Links</h3>
            <p class="text-secondary small mb-0">Generate CSV/PDF campaign comparison reports and read-only hashed share URLs (recipient PII strictly excluded; zero marketing emails triggered).</p>
        </div>
        <div class="d-flex gap-2">
            <form method="POST" action="index.php?route=email_campaigns/analyticsRunDueReports" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                <input type="hidden" name="campaign_id" value="<?php echo $selCid; ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary fw-semibold">
                    <i class="fa-solid fa-play me-1"></i>Run Due Schedules Now
                </button>
            </form>
            <a href="index.php?route=email_campaigns/analytics<?php echo $backCamp; ?>" class="btn btn-sm btn-outline-secondary">
                <i class="fa-solid fa-arrow-left me-1"></i>Back to Analytics
            </a>
        </div>
    </div>

    <div class="row g-4 mb-4">
        <!-- Generate Report Now -->
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3"><h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-file-export me-2"></i>Generate Aggregate Report Now</h6></div>
                <div class="card-body small">
                    <form method="POST" action="index.php?route=email_campaigns/analyticsGenerateManualReport" class="row g-2">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                        <input type="hidden" name="return_campaign_id" value="<?php echo $selCid; ?>">
                        <div class="col-md-8">
                            <label class="form-label fw-semibold">Report Title</label>
                            <input type="text" name="title" class="form-control form-control-sm" value="Campaign Performance Comparison Report" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Format</label>
                            <select name="format" class="form-select form-select-sm">
                                <option value="both">CSV &amp; PDF</option>
                                <option value="csv">CSV Only</option>
                                <option value="pdf">PDF Only</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Date Range</label>
                            <select name="date_range_mode" class="form-select form-select-sm">
                                <option value="last_30_days">Last 30 Days</option>
                                <option value="last_7_days">Last 7 Days</option>
                                <option value="last_24h">Last 24 Hours</option>
                                <option value="previous_month">Previous Month</option>
                                <option value="custom">Custom Range</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">From (Custom)</label>
                            <input type="date" name="date_from" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">To (Custom)</label>
                            <input type="date" name="date_to" class="form-control form-control-sm">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Select Specific Campaigns (optional — Ctrl/Cmd click multiple)</label>
                            <select name="campaign_ids[]" multiple class="form-select form-select-sm" size="3">
                                <?php foreach (($campaigns ?? []) as $camp): ?>
                                    <option value="<?php echo (int)$camp->campaign_id; ?>" <?php echo ($selCid === (int)$camp->campaign_id) ? 'selected' : ''; ?>>
                                        #<?php echo (int)$camp->campaign_id; ?> — <?php echo htmlspecialchars((string)$camp->name); ?> (<?php echo htmlspecialchars((string)$camp->status); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 mt-3">
                            <button type="submit" class="btn btn-sm btn-primary fw-semibold">Generate Report Snapshot</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Schedule Recurring Report -->
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3"><h6 class="fw-bold mb-0 text-success"><i class="fa-solid fa-clock me-2"></i>Schedule Recurring Report (Cron)</h6></div>
                <div class="card-body small">
                    <form method="POST" action="index.php?route=email_campaigns/analyticsCreateReportSchedule" class="row g-2">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                        <input type="hidden" name="return_campaign_id" value="<?php echo $selCid; ?>">
                        <div class="col-md-5">
                            <label class="form-label fw-semibold">Schedule Name</label>
                            <input type="text" name="name" class="form-control form-control-sm" placeholder="Weekly Executive Digest" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Frequency</label>
                            <select name="frequency" class="form-select form-select-sm">
                                <option value="daily">Daily</option>
                                <option value="weekly" selected>Weekly</option>
                                <option value="monthly">Monthly</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Format</label>
                            <select name="format" class="form-select form-select-sm">
                                <option value="both">CSV &amp; PDF</option>
                                <option value="csv">CSV</option>
                                <option value="pdf">PDF</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Date Range</label>
                            <select name="date_range_mode" class="form-select form-select-sm">
                                <option value="last_24h">Last 24 Hours</option>
                                <option value="last_7_days" selected>Last 7 Days</option>
                                <option value="last_30_days">Last 30 Days</option>
                                <option value="previous_month">Previous Month</option>
                                <option value="custom">Custom Dates</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Custom From</label>
                            <input type="date" name="custom_from_date" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Custom To</label>
                            <input type="date" name="custom_to_date" class="form-control form-control-sm">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Campaigns Included (optional)</label>
                            <select name="campaign_ids[]" multiple class="form-select form-select-sm" size="3">
                                <?php foreach (($campaigns ?? []) as $camp): ?>
                                    <option value="<?php echo (int)$camp->campaign_id; ?>">#<?php echo (int)$camp->campaign_id; ?> — <?php echo htmlspecialchars((string)$camp->name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 mt-3">
                            <button type="submit" class="btn btn-sm btn-success fw-semibold">Save Recurring Schedule</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Schedules & History -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3"><h6 class="fw-bold mb-0 text-primary">Configured Report Schedules (<?php echo count($schedules); ?>)</h6></div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0" style="font-size:0.82rem;">
                <thead class="table-light">
                    <tr><th>Name</th><th>Frequency</th><th>Date Mode</th><th>Format</th><th>Next Run (UTC)</th><th>Status</th><th class="text-end">Action</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($schedules)): ?>
                        <tr><td colspan="7" class="text-center py-3 text-muted">No recurring report schedules configured yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($schedules as $s): ?>
                            <tr>
                                <td class="fw-semibold"><?php echo htmlspecialchars((string)$s['name']); ?></td>
                                <td><span class="badge bg-light text-dark border text-uppercase"><?php echo htmlspecialchars((string)$s['frequency']); ?></span></td>
                                <td><?php echo htmlspecialchars((string)$s['date_range_mode']); ?></td>
                                <td class="text-uppercase"><?php echo htmlspecialchars((string)$s['format']); ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars((string)$s['next_run_at']); ?></td>
                                <td><?php echo !empty($s['is_active']) ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Paused</span>'; ?></td>
                                <td class="text-end">
                                    <form method="POST" action="index.php?route=email_campaigns/analyticsToggleReportSchedule" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                                        <input type="hidden" name="schedule_id" value="<?php echo (int)$s['schedule_id']; ?>">
                                        <input type="hidden" name="active" value="<?php echo !empty($s['is_active']) ? '0' : '1'; ?>">
                                        <input type="hidden" name="return_campaign_id" value="<?php echo $selCid; ?>">
                                        <button type="submit" class="btn btn-xs btn-outline-secondary py-0 px-2"><?php echo !empty($s['is_active']) ? 'Pause' : 'Resume'; ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Report Runs + Share Link Creation -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3"><h6 class="fw-bold mb-0 text-primary">Report Generation History (<?php echo count($runs); ?>)</h6></div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0" style="font-size:0.82rem;">
                <thead class="table-light">
                    <tr><th>Run</th><th>Title</th><th>Trigger</th><th>Date Range</th><th>Executed (UTC)</th><th>Status</th><th class="text-end">Exports &amp; Share</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($runs)): ?>
                        <tr><td colspan="7" class="text-center py-3 text-muted">No report runs generated yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($runs as $r): ?>
                            <tr>
                                <td class="font-monospace">#<?php echo (int)$r['run_id']; ?></td>
                                <td class="fw-semibold"><?php echo htmlspecialchars((string)$r['title']); ?></td>
                                <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)$r['trigger_type']); ?></span></td>
                                <td class="small text-muted"><?php echo htmlspecialchars((string)($r['date_from'] ?: 'All')); ?> .. <?php echo htmlspecialchars((string)($r['date_to'] ?: 'All')); ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars((string)$r['executed_at']); ?></td>
                                <td>
                                    <?php if ($r['status'] === 'completed'): ?>
                                        <span class="badge bg-success-subtle text-success border">Completed</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger">Failed</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <?php if ($r['status'] === 'completed'): ?>
                                        <a href="index.php?route=email_campaigns/analyticsDownloadReportRun&run_id=<?php echo (int)$r['run_id']; ?>&format=csv" class="btn btn-xs btn-outline-secondary py-0 px-2">CSV</a>
                                        <a href="index.php?route=email_campaigns/analyticsDownloadReportRun&run_id=<?php echo (int)$r['run_id']; ?>&format=pdf" class="btn btn-xs btn-outline-danger py-0 px-2">PDF</a>
                                        <form method="POST" action="index.php?route=email_campaigns/analyticsCreateShareLink" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                                            <input type="hidden" name="run_id" value="<?php echo (int)$r['run_id']; ?>">
                                            <input type="hidden" name="expires_in_hours" value="72">
                                            <input type="hidden" name="return_campaign_id" value="<?php echo $selCid; ?>">
                                            <button type="submit" class="btn btn-xs btn-outline-primary py-0 px-2">Share (72h)</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-danger small"><?php echo htmlspecialchars((string)($r['error_message'] ?? 'Error')); ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Active & Revoked Share Links -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3"><h6 class="fw-bold mb-0 text-primary">Shareable Links Ledger (<?php echo count($shares); ?>)</h6></div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0" style="font-size:0.82rem;">
                <thead class="table-light">
                    <tr><th>Token Prefix</th><th>Report</th><th>Expires (UTC)</th><th>Accessed</th><th>Last Access</th><th>State</th><th class="text-end">Action</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($shares)): ?>
                        <tr><td colspan="7" class="text-center py-3 text-muted">No shareable report links created yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($shares as $sh): ?>
                            <?php $isRevoked = !empty($sh['revoked_at']); ?>
                            <tr>
                                <td class="font-monospace"><?php echo htmlspecialchars((string)$sh['token_prefix']); ?>...</td>
                                <td><?php echo htmlspecialchars((string)($sh['label'] ?: $sh['report_title'] ?: ('Run #' . (int)$sh['run_id']))); ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars((string)$sh['expires_at']); ?></td>
                                <td><?php echo (int)$sh['access_count']; ?></td>
                                <td class="small text-muted"><?php echo htmlspecialchars((string)($sh['last_accessed_at'] ?: 'Never')); ?></td>
                                <td><?php echo $isRevoked ? '<span class="badge bg-danger">Revoked</span>' : '<span class="badge bg-success">Active</span>'; ?></td>
                                <td class="text-end">
                                    <?php if (!$isRevoked): ?>
                                        <form method="POST" action="index.php?route=email_campaigns/analyticsRevokeShareLink" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                                            <input type="hidden" name="share_id" value="<?php echo (int)$sh['share_id']; ?>">
                                            <input type="hidden" name="return_campaign_id" value="<?php echo $selCid; ?>">
                                            <button type="submit" class="btn btn-xs btn-outline-danger py-0 px-2">Revoke</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
