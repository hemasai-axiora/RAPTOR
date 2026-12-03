<?php
// Raptor CRM - Phase 3 Item 7: Campaign Alerts Center & Threshold Settings (Gated by analytics_v3_actions_enabled)
$f = $filters ?? [];
$ad = $alerts_data ?? ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
$rows = $ad['rows'] ?? [];
$cnt = $counts ?? ['critical' => 0, 'warning' => 0, 'informational' => 0, 'unread' => 0, 'resolved' => 0, 'total' => 0];
$cfg = $alert_settings ?? [];
$csrf = $_SESSION['csrf_token'] ?? ($csrf_token ?? '');
$backCamp = !empty($f['campaign_id']) ? ('&campaign_id=' . (int)$f['campaign_id']) : '';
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

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold mb-1"><i class="fa-solid fa-bell text-warning me-2"></i>Campaign Alerts &amp; Notifications</h3>
            <p class="text-secondary small mb-0">Deduplicated campaign health alerts (read-only on delivery queues; never auto-resumes or dispatches marketing emails).</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <form method="POST" action="index.php?route=email_campaigns/analyticsRunAlertCheck" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                <input type="hidden" name="campaign_id" value="<?php echo (int)($f['campaign_id'] ?? 0); ?>">
                <button type="submit" class="btn btn-sm btn-primary fw-semibold">
                    <i class="fa-solid fa-magnifying-glass-chart me-1"></i>Run Alert Scan Now
                </button>
            </form>
            <?php if ((int)($cnt['unread'] ?? 0) > 0): ?>
                <form method="POST" action="index.php?route=email_campaigns/analyticsCampaignAlertAction" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                    <input type="hidden" name="op" value="mark_all_read">
                    <input type="hidden" name="campaign_id" value="<?php echo (int)($f['campaign_id'] ?? 0); ?>">
                    <button type="submit" class="btn btn-sm btn-outline-success">
                        <i class="fa-solid fa-check-double me-1"></i>Mark All Read
                    </button>
                </form>
            <?php endif; ?>
            <button type="button" class="btn btn-sm btn-outline-dark" data-bs-toggle="collapse" data-bs-target="#v3AlertSettingsCollapse">
                <i class="fa-solid fa-sliders me-1"></i>Alert Settings
            </button>
            <a href="index.php?route=email_campaigns/analytics<?php echo $backCamp; ?>" class="btn btn-sm btn-outline-secondary">
                <i class="fa-solid fa-arrow-left me-1"></i>Back to Analytics
            </a>
        </div>
    </div>

    <!-- Severity Summary Cards -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <a href="index.php?route=email_campaigns/analyticsAlerts&severity=critical<?php echo $backCamp; ?>" class="card border-0 shadow-sm text-decoration-none border-start border-4 border-danger">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold text-uppercase">Critical (Active)</div>
                    <h3 class="fw-bold text-danger mb-0"><?php echo number_format((int)($cnt['critical'] ?? 0)); ?></h3>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a href="index.php?route=email_campaigns/analyticsAlerts&severity=warning<?php echo $backCamp; ?>" class="card border-0 shadow-sm text-decoration-none border-start border-4 border-warning">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold text-uppercase">Warning (Active)</div>
                    <h3 class="fw-bold text-warning-emphasis mb-0"><?php echo number_format((int)($cnt['warning'] ?? 0)); ?></h3>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a href="index.php?route=email_campaigns/analyticsAlerts&severity=informational<?php echo $backCamp; ?>" class="card border-0 shadow-sm text-decoration-none border-start border-4 border-info">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold text-uppercase">Informational</div>
                    <h3 class="fw-bold text-info-emphasis mb-0"><?php echo number_format((int)($cnt['informational'] ?? 0)); ?></h3>
                </div>
            </a>
        </div>
        <div class="col-6 col-md-3">
            <a href="index.php?route=email_campaigns/analyticsAlerts<?php echo !empty($f['campaign_id']) ? ('&campaign_id=' . (int)$f['campaign_id']) : ''; ?>" class="card border-0 shadow-sm text-decoration-none border-start border-4 border-secondary">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold text-uppercase">Unread / Resolved</div>
                    <h3 class="fw-bold text-dark mb-0"><?php echo number_format((int)($cnt['unread'] ?? 0)); ?> <span class="fs-6 text-muted">/ <?php echo number_format((int)($cnt['resolved'] ?? 0)); ?></span></h3>
                </div>
            </a>
        </div>
    </div>

    <!-- Collapsible Threshold & Notification Settings -->
    <div class="collapse mb-4" id="v3AlertSettingsCollapse">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-2.5">
                <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-sliders me-2"></i>Campaign Alert Thresholds &amp; Admin Notifications</h6>
            </div>
            <div class="card-body small">
                <form method="POST" action="index.php?route=email_campaigns/analyticsSaveAlertSettings" class="row g-3">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                    <input type="hidden" name="campaign_id" value="<?php echo (int)($f['campaign_id'] ?? 0); ?>">
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Bounce Warning (%)</label>
                        <input type="number" step="0.1" name="bounce_warning_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['bounce_warning_pct'] ?? 1.5)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Bounce Critical (%)</label>
                        <input type="number" step="0.1" name="bounce_critical_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['bounce_critical_pct'] ?? 2.0)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Complaint Warning (%)</label>
                        <input type="number" step="0.01" name="complaint_warning_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['complaint_warning_pct'] ?? 0.08)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Complaint Critical (%)</label>
                        <input type="number" step="0.01" name="complaint_critical_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['complaint_critical_pct'] ?? 0.10)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Delivery Failure Warn (%)</label>
                        <input type="number" step="0.5" name="delivery_failure_warning_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['delivery_failure_warning_pct'] ?? 5.0)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Delivery Failure Crit (%)</label>
                        <input type="number" step="0.5" name="delivery_failure_critical_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['delivery_failure_critical_pct'] ?? 10.0)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">SES Quota Warn (%)</label>
                        <input type="number" step="1" name="ses_quota_warning_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['ses_quota_warning_pct'] ?? 80.0)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">SES Quota Crit (%)</label>
                        <input type="number" step="1" name="ses_quota_critical_pct" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($cfg['ses_quota_critical_pct'] ?? 95.0)); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label fw-semibold">Min Sample Size (sent)</label>
                        <input type="number" min="1" name="min_sample_size" class="form-control form-control-sm" value="<?php echo (int)($cfg['min_sample_size'] ?? 20); ?>" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label fw-semibold">Alert Digest Email Recipients (comma-separated)</label>
                        <input type="text" name="notify_email_recipients" class="form-control form-control-sm" placeholder="ops@company.com, lead@company.com" value="<?php echo htmlspecialchars((string)($cfg['notify_email_recipients'] ?? '')); ?>">
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" name="notify_in_app" value="1" id="v3-as-inapp" <?php echo !empty($cfg['notify_in_app']) ? 'checked' : ''; ?>>
                            <label class="form-check-label fw-semibold" for="v3-as-inapp">In-App Bell Alerts</label>
                        </div>
                    </div>
                    <div class="col-md-2 d-flex align-items-end">
                        <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold">Save Settings</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Filters -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-3">
            <form method="GET" action="index.php" class="row g-2 align-items-end">
                <input type="hidden" name="route" value="email_campaigns/analyticsAlerts">
                <div class="col-md-3">
                    <label class="form-label small fw-semibold mb-1">Campaign</label>
                    <select name="campaign_id" class="form-select form-select-sm">
                        <option value="">All Campaigns &amp; Account Alerts</option>
                        <?php foreach (($campaigns ?? []) as $camp): ?>
                            <option value="<?php echo (int)$camp->campaign_id; ?>" <?php echo ((int)($f['campaign_id'] ?? 0) === (int)$camp->campaign_id) ? 'selected' : ''; ?>>
                                #<?php echo (int)$camp->campaign_id; ?> — <?php echo htmlspecialchars((string)$camp->name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">Severity</label>
                    <select name="severity" class="form-select form-select-sm">
                        <option value="">All Severities</option>
                        <option value="critical" <?php echo (($f['severity'] ?? '') === 'critical') ? 'selected' : ''; ?>>Critical</option>
                        <option value="warning" <?php echo (($f['severity'] ?? '') === 'warning') ? 'selected' : ''; ?>>Warning</option>
                        <option value="informational" <?php echo (($f['severity'] ?? '') === 'informational') ? 'selected' : ''; ?>>Informational</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">Status</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="">All Statuses</option>
                        <option value="unread" <?php echo (($f['status'] ?? '') === 'unread') ? 'selected' : ''; ?>>Unread</option>
                        <option value="read" <?php echo (($f['status'] ?? '') === 'read') ? 'selected' : ''; ?>>Read</option>
                        <option value="resolved" <?php echo (($f['status'] ?? '') === 'resolved') ? 'selected' : ''; ?>>Resolved</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold mb-1">Alert Type</label>
                    <select name="alert_type" class="form-select form-select-sm">
                        <option value="">All Types</option>
                        <?php foreach ([
                            'delivery_failure' => 'Delivery Failure',
                            'sending_failure' => 'Sending Failure',
                            'high_bounce_rate' => 'High Bounce Rate',
                            'high_complaint_rate' => 'High Complaint Rate',
                            'campaign_paused' => 'Campaign Paused',
                            'campaign_cancelled' => 'Campaign Cancelled',
                            'ses_quota_warning' => 'AWS SES Quota / Limit',
                            'unusual_performance' => 'Unusual Performance',
                        ] as $tk => $tl): ?>
                            <option value="<?php echo $tk; ?>" <?php echo (($f['alert_type'] ?? '') === $tk) ? 'selected' : ''; ?>><?php echo $tl; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-flex gap-1">
                    <button type="submit" class="btn btn-sm btn-primary w-100">Filter</button>
                    <a href="index.php?route=email_campaigns/analyticsAlerts" class="btn btn-sm btn-outline-secondary">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Alert History Table -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-primary">Campaign Alert History (<?php echo number_format((int)($ad['total'] ?? 0)); ?>)</h6>
            <span class="small text-muted">Page <?php echo (int)($ad['page'] ?? 1); ?> of <?php echo (int)($ad['total_pages'] ?? 1); ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" style="font-size: 0.82rem;">
                <thead class="table-light">
                    <tr>
                        <th>Severity</th>
                        <th>Campaign</th>
                        <th>Incident &amp; Recommended Action</th>
                        <th>Timestamps (UTC)</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="6" class="text-center py-4 text-muted">No campaign alerts match the active filters. Click "Run Alert Scan Now" to evaluate current campaign metrics.</td></tr>
                    <?php else: ?>
                        <?php foreach ($rows as $row): ?>
                            <?php
                                $sev = (string)($row['severity'] ?? 'warning');
                                $sevCls = ($sev === 'critical') ? 'danger' : (($sev === 'warning') ? 'warning text-dark' : 'info text-dark');
                                $st = (string)($row['status'] ?? 'unread');
                                $stCls = ($st === 'resolved') ? 'success' : (($st === 'read') ? 'secondary' : 'primary');
                            ?>
                            <tr>
                                <td>
                                    <span class="badge bg-<?php echo $sevCls; ?> text-uppercase"><?php echo htmlspecialchars($sev); ?></span>
                                    <div class="small font-monospace text-muted mt-1"><?php echo htmlspecialchars((string)$row['alert_type']); ?></div>
                                </td>
                                <td>
                                    <?php if (!empty($row['campaign_id'])): ?>
                                        <a href="index.php?route=email_campaigns/analytics&campaign_id=<?php echo (int)$row['campaign_id']; ?>" class="fw-semibold text-decoration-none">
                                            #<?php echo (int)$row['campaign_id']; ?> <?php echo htmlspecialchars((string)($row['campaign_name'] ?: 'Campaign')); ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="badge bg-light text-dark border">AWS SES Account</span>
                                    <?php endif; ?>
                                </td>
                                <td style="max-width: 440px;">
                                    <div class="fw-bold text-dark"><?php echo htmlspecialchars((string)$row['title']); ?></div>
                                    <div class="text-secondary mt-0.5"><?php echo htmlspecialchars((string)$row['message']); ?></div>
                                    <div class="mt-1 small text-primary-emphasis bg-light rounded px-2 py-1 border">
                                        <strong>Recommended:</strong> <?php echo htmlspecialchars((string)$row['recommended_action']); ?>
                                    </div>
                                </td>
                                <td class="small text-muted">
                                    <div>First: <?php echo htmlspecialchars((string)$row['first_detected_at']); ?></div>
                                    <div>Last: <?php echo htmlspecialchars((string)$row['last_detected_at']); ?></div>
                                    <div>Seen: <strong><?php echo (int)($row['occurrence_count'] ?? 1); ?>x</strong></div>
                                </td>
                                <td>
                                    <span class="badge bg-<?php echo $stCls; ?> text-uppercase"><?php echo htmlspecialchars($st); ?></span>
                                    <?php if (!empty($row['resolution_note'])): ?>
                                        <div class="small text-muted mt-1"><?php echo htmlspecialchars((string)$row['resolution_note']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <?php if ($st === 'unread'): ?>
                                        <form method="POST" action="index.php?route=email_campaigns/analyticsCampaignAlertAction" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                                            <input type="hidden" name="op" value="mark_read">
                                            <input type="hidden" name="alert_id" value="<?php echo (int)$row['alert_id']; ?>">
                                            <input type="hidden" name="campaign_id" value="<?php echo (int)($f['campaign_id'] ?? 0); ?>">
                                            <button type="submit" class="btn btn-xs btn-outline-secondary py-0 px-2">Mark Read</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($st !== 'resolved'): ?>
                                        <form method="POST" action="index.php?route=email_campaigns/analyticsCampaignAlertAction" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string)$csrf); ?>">
                                            <input type="hidden" name="op" value="resolve">
                                            <input type="hidden" name="alert_id" value="<?php echo (int)$row['alert_id']; ?>">
                                            <input type="hidden" name="campaign_id" value="<?php echo (int)($f['campaign_id'] ?? 0); ?>">
                                            <input type="hidden" name="resolution_note" value="Resolved via Campaign Alerts">
                                            <button type="submit" class="btn btn-xs btn-outline-success py-0 px-2">Resolve</button>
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
