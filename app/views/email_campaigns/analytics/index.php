<?php
// Raptor CRM - Campaign Analytics & Deliverability Health Dashboard
?>
<div class="container-fluid px-0">
    <!-- Header & Subnav -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold mb-1"><i class="fa-solid fa-chart-line text-primary me-2"></i>Campaign Analytics & Deliverability Health</h3>
            <p class="text-secondary small mb-0">Monitor open/click engagement, bounce/complaint thresholds, and inbox placement across major ESPs.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="index.php?route=email_campaigns/analyticsExport<?php echo $campaign_id ? '&campaign_id=' . $campaign_id : ''; ?>" class="btn btn-outline-primary btn-sm px-3" download>
                <i class="fa-solid fa-file-csv me-1"></i>Export to CSV
            </a>
            <button type="button" class="btn btn-outline-warning btn-sm" data-bs-toggle="modal" data-bs-target="#reengageModal">
                <i class="fa-solid fa-user-clock me-1"></i>Re-engagement Cleanup
            </button>
        </div>
    </div>

    <!-- Sub-navigation Tabs -->
    <ul class="nav nav-pills mb-4 gap-2 border-bottom pb-3">
        <li class="nav-item">
            <a class="nav-link fw-medium" href="index.php?route=email_campaigns/campaigns">
                <i class="fa-solid fa-paper-plane me-1"></i>Campaigns
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link active fw-medium" href="index.php?route=email_campaigns/analytics">
                <i class="fa-solid fa-chart-pie me-1"></i>Analytics & Health
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium" href="index.php?route=email_campaigns/templates">
                <i class="fa-solid fa-file-code me-1"></i>Templates
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium" href="index.php?route=email_campaigns/contacts">
                <i class="fa-solid fa-users me-1"></i>Contacts
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium" href="index.php?route=email_campaigns/lists">
                <i class="fa-solid fa-layer-group me-1"></i>Contact Lists
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium text-danger" href="index.php?route=email_campaigns/suppressions">
                <i class="fa-solid fa-ban me-1"></i>Global Suppression
            </a>
        </li>
    </ul>

    <!-- Flash Messages -->
    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm" role="alert">
            <i class="fa-solid fa-circle-check me-2"></i><?php echo htmlspecialchars((string)$_SESSION['flash_success'], ENT_QUOTES, 'UTF-8'); unset($_SESSION['flash_success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm" role="alert">
            <i class="fa-solid fa-triangle-exclamation me-2"></i><?php echo htmlspecialchars((string)$_SESSION['flash_error'], ENT_QUOTES, 'UTF-8'); unset($_SESSION['flash_error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Filter Bar: Campaign Switcher -->
    <?php $v2On = !empty($analytics_v2_enabled); $v2f = $v2_filters ?? ['from_date' => '', 'to_date' => '']; ?>
    <div class="card border-0 shadow-sm mb-4 no-print">
        <div class="card-body p-3">
            <form method="GET" action="index.php" class="row g-2 align-items-center">
                <input type="hidden" name="route" value="email_campaigns/analytics">
                <div class="<?php echo $v2On ? 'col-md-5' : 'col-md-9'; ?>">
                    <select name="campaign_id" class="form-select" onchange="this.form.submit()">
                        <option value="">-- All Campaigns (Aggregate Delivery Health) --</option>
                        <?php foreach ($campaigns as $camp): ?>
                            <option value="<?php echo $camp->campaign_id; ?>" <?php echo ($campaign_id == $camp->campaign_id) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($camp->name); ?> [<?php echo ucfirst($camp->status); ?> - <?php echo number_format($camp->sent_count); ?> sent]
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($v2On): ?>
                    <div class="col-md-2">
                        <input type="date" name="from_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)$v2f['from_date']); ?>" title="From date" onchange="this.form.submit()">
                    </div>
                    <div class="col-md-2">
                        <input type="date" name="to_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)$v2f['to_date']); ?>" title="To date" onchange="this.form.submit()">
                    </div>
                    <div class="col-md-3 d-flex align-items-center justify-content-end gap-2">
                        <span class="small text-muted">Filters time-series &amp; link clicks</span>
                        <?php if ($campaign_id || !empty($v2f['from_date']) || !empty($v2f['to_date'])): ?>
                            <a href="index.php?route=email_campaigns/analytics" class="btn btn-outline-secondary btn-sm" title="Reset filters"><i class="fa-solid fa-arrow-rotate-left"></i></a>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div class="col-md-3 d-flex gap-1">
                        <button type="submit" class="btn btn-primary w-100"><i class="fa-solid fa-filter me-1"></i>Load Analytics</button>
                        <?php if ($campaign_id): ?>
                            <a href="index.php?route=email_campaigns/analytics" class="btn btn-outline-secondary" title="Reset to Global"><i class="fa-solid fa-arrow-rotate-left"></i></a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <?php if ($v2On && !empty($v2_data)): ?>
        <?php include __DIR__ . '/_v2_sections.php'; ?>
    <?php endif; ?>

    <!-- Deliverability Safeguard Alert if close to thresholds -->
    <?php if ($metrics['rates']['bounce_rate'] > 1.5 || $metrics['rates']['complaint_rate'] > 0.08): ?>
        <div class="alert alert-danger border-0 shadow-sm mb-4">
            <div class="d-flex align-items-center gap-3">
                <i class="fa-solid fa-triangle-exclamation fs-2 text-danger"></i>
                <div>
                    <h6 class="fw-bold mb-1">Reputation Alert: Deliverability Tripwire Warning</h6>
                    <p class="small mb-0">
                        Current bounce rate (<?php echo $metrics['rates']['bounce_rate']; ?>%) or complaint rate (<?php echo $metrics['rates']['complaint_rate']; ?>%) is approaching the 2.0% bounce / 0.1% complaint limit. Review list quality and suppress unengaged subscribers.
                    </p>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- KPI Metric Cards Grid -->
    <div class="row g-3 mb-4">
        <!-- Delivery Rate -->
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card border-0 shadow-sm text-center p-3 h-100">
                <span class="text-secondary small fw-bold text-uppercase">Delivery Rate</span>
                <h3 class="fw-bold text-success my-2"><?php echo $metrics['rates']['delivery_rate']; ?>%</h3>
                <span class="small text-muted d-block"><?php echo number_format($metrics['delivered']); ?> / <?php echo number_format($metrics['sent']); ?> sent</span>
                <span class="small text-secondary mt-1 d-block" style="font-size: 0.72rem;">
                    <span class="text-warning fw-semibold"><?php echo number_format((int)($metrics['queued'] ?? 0)); ?> queued</span>
                    &bull;
                    <span class="<?php echo ((int)($metrics['failed'] ?? 0) > 0) ? 'text-danger fw-semibold' : 'text-muted'; ?>"><?php echo number_format((int)($metrics['failed'] ?? 0)); ?> failed</span>
                </span>
            </div>
        </div>

        <!-- Open Rate -->
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card border-0 shadow-sm text-center p-3 h-100">
                <span class="text-secondary small fw-bold text-uppercase">Open Rate</span>
                <h3 class="fw-bold text-primary my-2"><?php echo $metrics['rates']['open_rate']; ?>%</h3>
                <span class="small text-muted" title="<?php echo $metrics['mpp_opens']; ?> opens via Apple Mail Privacy Protection">
                    <?php echo number_format($metrics['opened']); ?> unique opens
                    <?php if ($metrics['mpp_opens'] > 0): ?>
                        <i class="fa-brands fa-apple text-muted ms-1" title="Includes Apple MPP proxy opens"></i>
                    <?php endif; ?>
                </span>
            </div>
        </div>

        <!-- Click Rate (CTR) -->
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card border-0 shadow-sm text-center p-3 h-100">
                <span class="text-secondary small fw-bold text-uppercase">Click Rate (CTR)</span>
                <h3 class="fw-bold text-info my-2"><?php echo $metrics['rates']['click_rate']; ?>%</h3>
                <span class="small text-muted"><?php echo number_format($metrics['clicked']); ?> unique clicks</span>
            </div>
        </div>

        <!-- Click-to-Open (CTOR) -->
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card border-0 shadow-sm text-center p-3 h-100">
                <span class="text-secondary small fw-bold text-uppercase">Click-To-Open (CTOR)</span>
                <h3 class="fw-bold text-purple my-2" style="color: #8b5cf6;"><?php echo $metrics['rates']['ctor']; ?>%</h3>
                <span class="small text-muted">Engagement depth</span>
            </div>
        </div>

        <!-- Bounce Rate -->
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card border-0 shadow-sm text-center p-3 h-100">
                <span class="text-secondary small fw-bold text-uppercase">Bounce Rate</span>
                <h3 class="fw-bold <?php echo ($metrics['rates']['bounce_rate'] > 2.0) ? 'text-danger' : 'text-dark'; ?> my-2">
                    <?php echo $metrics['rates']['bounce_rate']; ?>%
                </h3>
                <span class="small text-muted">Threshold: &lt; 2.0%</span>
            </div>
        </div>

        <!-- Spam Complaint Rate -->
        <div class="col-6 col-md-4 col-xl-2">
            <div class="card border-0 shadow-sm text-center p-3 h-100">
                <span class="text-secondary small fw-bold text-uppercase">Complaint Rate</span>
                <h3 class="fw-bold <?php echo ($metrics['rates']['complaint_rate'] > 0.1) ? 'text-danger' : 'text-dark'; ?> my-2">
                    <?php echo $metrics['rates']['complaint_rate']; ?>%
                </h3>
                <span class="small text-muted">Threshold: &lt; 0.1%</span>
            </div>
        </div>
    </div>

    <!-- Apple Mail Privacy Protection Notice -->
    <div class="p-3 bg-light rounded border mb-4 small text-secondary">
        <i class="fa-solid fa-circle-info text-primary me-2"></i>
        <strong>Note on Apple Mail Privacy Protection (MPP):</strong> Apple iOS 15+ and macOS Monterey preload email images via cloud proxy servers, which can inflate open rates. True recipient engagement is most accurately assessed via Click-Through Rate (CTR) and Click-to-Open Rate (CTOR).
    </div>

    <!-- Charts & Breakdown Section -->
    <div class="row g-4 mb-4">
        <!-- Left: Major ESP / Domain Family Performance -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-server me-2"></i>Inbox Placement by Email Provider Family</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light small text-uppercase text-secondary">
                                <tr>
                                    <th>Provider Family</th>
                                    <th>Dispatched</th>
                                    <th>Delivered</th>
                                    <th>Opens</th>
                                    <th>Clicks</th>
                                    <th>Bounces</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $corpRows = $corporate_breakdown ?? []; ?>
                                <?php foreach ($domain_breakdown as $provider => $stats): ?>
                                    <?php $isCorp = ($provider === 'Corporate / Other' && !empty($corpRows)); ?>
                                    <tr <?php echo $isCorp ? 'class="cursor-pointer" data-bs-toggle="collapse" data-bs-target="#corpDomainCollapse" aria-expanded="false" style="cursor:pointer;"' : ''; ?>>
                                        <td>
                                            <div class="fw-bold d-flex align-items-center gap-2">
                                                <?php echo htmlspecialchars($provider); ?>
                                                <?php if ($isCorp): ?>
                                                    <span class="badge bg-light text-primary border small fw-normal">
                                                        <i class="fa-solid fa-chevron-down me-1"></i><?php echo count($corpRows); ?> domains
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td><?php echo number_format($stats['sent']); ?></td>
                                        <td class="text-success fw-medium"><?php echo number_format($stats['delivered']); ?></td>
                                        <td class="text-primary"><?php echo number_format($stats['opened']); ?></td>
                                        <td class="text-info"><?php echo number_format($stats['clicked']); ?></td>
                                        <td class="<?php echo ($stats['bounced'] > 0) ? 'text-danger fw-bold' : 'text-muted'; ?>">
                                            <?php echo number_format($stats['bounced']); ?>
                                        </td>
                                    </tr>
                                    <?php if ($isCorp): ?>
                                        <tr class="collapse bg-light" id="corpDomainCollapse">
                                            <td colspan="6" class="p-0">
                                                <div class="p-2 ps-4">
                                                    <table class="table table-sm table-borderless align-middle mb-0" style="font-size: 0.8rem;">
                                                        <thead class="text-muted border-bottom">
                                                            <tr>
                                                                <th>Domain</th>
                                                                <th>Dispatched</th>
                                                                <th>Delivered</th>
                                                                <th>Opens</th>
                                                                <th>Clicks</th>
                                                                <th>Bounces</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php foreach ($corpRows as $cr): ?>
                                                                <tr>
                                                                    <td class="font-monospace"><?php echo htmlspecialchars((string)$cr['domain']); ?></td>
                                                                    <td><?php echo number_format((int)$cr['sent']); ?></td>
                                                                    <td class="text-success"><?php echo number_format((int)$cr['delivered']); ?></td>
                                                                    <td class="text-primary"><?php echo number_format((int)$cr['opened']); ?></td>
                                                                    <td class="text-info"><?php echo number_format((int)$cr['clicked']); ?></td>
                                                                    <td class="<?php echo ((int)$cr['bounced'] > 0) ? 'text-danger fw-bold' : 'text-muted'; ?>"><?php echo number_format((int)$cr['bounced']); ?></td>
                                                                </tr>
                                                            <?php endforeach; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right: Top Clicked URLs -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-arrow-pointer me-2"></i>Top Clicked Links</h6>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($top_links)): ?>
                        <div class="text-center py-5 text-muted small">
                            <i class="fa-solid fa-link-slash fs-3 mb-2 d-block"></i>
                            No link clicks recorded yet.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light small text-uppercase text-secondary">
                                    <tr>
                                        <th>Target URL</th>
                                        <th class="text-end">Clicks</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($top_links as $l): ?>
                                        <tr>
                                            <td>
                                                <div class="text-truncate small" style="max-width: 280px;" title="<?php echo htmlspecialchars($l['target_url']); ?>">
                                                    <i class="fa-solid fa-link text-muted me-1 small"></i>
                                                    <?php echo htmlspecialchars($l['target_url']); ?>
                                                </div>
                                            </td>
                                            <td class="text-end fw-bold text-primary">
                                                <?php echo number_format($l['click_count']); ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Phase 6: AWS SES Event Telemetry, Domain Stats, Queue Health & Google Postmaster -->
    <?php
        $evCounts = $ses_events['counts'] ?? [];
        $evErrors = $ses_events['recent_errors'] ?? [];
        $qh       = $queue_health ?? ['marketing' => [], 'transactional' => []];
    ?>
    <div class="row g-4 mb-4">
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-primary"><i class="fa-brands fa-aws me-2"></i>AWS SES Event Telemetry (7 Days)</h6>
                    <?php
                        $qSent24 = is_array($ses_quota ?? null)
                            ? ($ses_quota['sent_last_24_hours'] ?? null)
                            : (is_object($ses_quota ?? null) ? ($ses_quota->sent_last_24_hours ?? null) : null);
                        $qMax24 = is_array($ses_quota ?? null)
                            ? ($ses_quota['max_24_hour_send'] ?? null)
                            : (is_object($ses_quota ?? null) ? ($ses_quota->max_24_hour_send ?? null) : null);
                        $qAvail = is_array($ses_quota ?? null)
                            ? ($ses_quota['quota_available'] ?? ($qSent24 !== null && $qMax24 !== null))
                            : (is_object($ses_quota ?? null) ? ($ses_quota->quota_available ?? ($qSent24 !== null && $qMax24 !== null)) : false);
                        if (!$qAvail || $qSent24 === null || $qMax24 === null) {
                            error_log('[AnalyticsView] SES quota unavailable or missing sent_last_24_hours / max_24_hour_send keys');
                        }
                    ?>
                    <?php if ($qAvail && $qSent24 !== null && $qMax24 !== null): ?>
                        <span class="badge bg-info-subtle text-info border">24h Quota: <?php echo number_format((int)$qSent24); ?> / <?php echo number_format((int)$qMax24); ?></span>
                    <?php else: ?>
                        <span class="badge bg-secondary-subtle text-secondary border">24h Quota: Quota unavailable</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <div class="row g-2 text-center mb-3">
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Sent</div><div class="fw-bold"><?php echo number_format($evCounts['Send'] ?? 0); ?></div></div></div>
                        <div class="col-3"><div class="p-2 bg-success-subtle rounded"><div class="small text-success">Delivered</div><div class="fw-bold text-success"><?php echo number_format($evCounts['Delivery'] ?? 0); ?></div></div></div>
                        <div class="col-3"><div class="p-2 bg-danger-subtle rounded"><div class="small text-danger">Hard Bounce</div><div class="fw-bold text-danger"><?php echo number_format($evCounts['HardBounce'] ?? 0); ?></div></div></div>
                        <div class="col-3"><div class="p-2 bg-warning-subtle rounded"><div class="small text-warning">Soft Bounce</div><div class="fw-bold text-warning"><?php echo number_format($evCounts['SoftBounce'] ?? 0); ?></div></div></div>
                        <div class="col-3"><div class="p-2 bg-danger-subtle rounded"><div class="small text-danger">Complaints</div><div class="fw-bold text-danger"><?php echo number_format($evCounts['Complaint'] ?? 0); ?></div></div></div>
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Rejects</div><div class="fw-bold"><?php echo number_format($evCounts['Reject'] ?? 0); ?></div></div></div>
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Delays</div><div class="fw-bold"><?php echo number_format($evCounts['DeliveryDelay'] ?? 0); ?></div></div></div>
                        <div class="col-3"><div class="p-2 bg-light rounded"><div class="small text-muted">Sub Events</div><div class="fw-bold"><?php echo number_format($evCounts['Subscription'] ?? 0); ?></div></div></div>
                    </div>
                    <div class="border-top pt-2 small text-secondary d-flex justify-content-between">
                        <span><strong>Marketing Queue:</strong> <?php echo (int)($qh['marketing']['pending'] ?? 0); ?> pending, <?php echo (int)($qh['marketing']['processing'] ?? 0); ?> active, <?php echo (int)($qh['marketing']['failed'] ?? 0); ?> failed</span>
                        <span><strong>Transactional Queue:</strong> <?php echo (int)($qh['transactional']['pending'] ?? 0); ?> pending, <?php echo (int)($qh['transactional']['sent'] ?? 0); ?> sent</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-primary"><i class="fa-brands fa-google me-2"></i>Google Postmaster Tools Reputation</h6>
                    <button type="button" class="btn btn-outline-primary btn-sm py-0" data-bs-toggle="modal" data-bs-target="#postmasterModal">
                        <i class="fa-solid fa-plus me-1"></i>Log Snapshot
                    </button>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($postmaster_metrics)): ?>
                        <div class="text-center py-4 text-muted small px-3">
                            No Google Postmaster snapshots recorded yet. Log Gmail user-reported spam rate (target &lt; 0.1%) and domain reputation here.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0">
                                <thead class="table-light small text-uppercase text-secondary">
                                    <tr>
                                        <th>Date</th>
                                        <th>Domain</th>
                                        <th>Spam %</th>
                                        <th>Domain Rep</th>
                                        <th>DKIM / DMARC</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($postmaster_metrics as $pm): ?>
                                        <tr>
                                            <td class="small"><?php echo htmlspecialchars($pm->metric_date); ?></td>
                                            <td class="small font-monospace"><?php echo htmlspecialchars($pm->domain_name); ?></td>
                                            <td class="small fw-bold <?php echo ((float)$pm->spam_rate >= 0.1) ? 'text-danger' : 'text-success'; ?>"><?php echo number_format((float)$pm->spam_rate, 2); ?>%</td>
                                            <td><span class="badge <?php echo ($pm->domain_reputation === 'HIGH') ? 'bg-success' : (($pm->domain_reputation === 'BAD' || $pm->domain_reputation === 'LOW') ? 'bg-danger' : 'bg-info'); ?>"><?php echo htmlspecialchars($pm->domain_reputation); ?></span></td>
                                            <td class="small"><?php echo round((float)$pm->dkim_success_rate, 1); ?>% / <?php echo round((float)$pm->dmarc_success_rate, 1); ?>%</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($domain_stats)): ?>
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3">
            <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-shield-halved me-2"></i>Domain-Level Reputation &amp; Dispatch Summary (7 Days)</h6>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light small text-uppercase text-secondary">
                    <tr>
                        <th>Domain</th>
                        <th>Category</th>
                        <th>Reputation</th>
                        <th>SES Sent</th>
                        <th>Delivered</th>
                        <th>Hard Bounce</th>
                        <th>Soft Bounce</th>
                        <th>Complaints</th>
                        <th>Delays</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($domain_stats as $ds): ?>
                        <tr>
                            <td class="fw-semibold font-monospace small"><?php echo htmlspecialchars($ds['domain_name']); ?></td>
                            <td><span class="badge bg-info-subtle text-info border"><?php echo htmlspecialchars($ds['category_scope']); ?></span></td>
                            <td>
                                <?php if ($ds['reputation_status'] === 'quarantined'): ?>
                                    <span class="badge bg-danger">Quarantined</span>
                                <?php else: ?>
                                    <span class="badge bg-success-subtle text-success border">Healthy</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo number_format($ds['sent']); ?></td>
                            <td class="text-success"><?php echo number_format($ds['delivered']); ?></td>
                            <td class="<?php echo $ds['hard_bounce'] > 0 ? 'text-danger fw-bold' : 'text-muted'; ?>"><?php echo number_format($ds['hard_bounce']); ?></td>
                            <td><?php echo number_format($ds['soft_bounce']); ?></td>
                            <td class="<?php echo $ds['complaint'] > 0 ? 'text-danger fw-bold' : 'text-muted'; ?>"><?php echo number_format($ds['complaint']); ?></td>
                            <td><?php echo number_format($ds['delay']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($evErrors)): ?>
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white py-3">
            <h6 class="fw-bold mb-0 text-danger"><i class="fa-solid fa-bug me-2"></i>Recent SES Bounce / Complaint / Reject / Delay Errors</h6>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light small text-uppercase text-secondary">
                    <tr>
                        <th>Time (UTC)</th>
                        <th>Event</th>
                        <th>Domain</th>
                        <th>Recipient</th>
                        <th>Diagnostic</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($evErrors as $er): ?>
                        <tr>
                            <td class="small text-muted"><?php echo htmlspecialchars((string)$er['created_at']); ?></td>
                            <td><span class="badge <?php echo in_array($er['event_type'], ['Complaint','Reject'], true) ? 'bg-danger' : 'bg-warning text-dark'; ?>"><?php echo htmlspecialchars((string)$er['event_type']); ?></span></td>
                            <td class="small font-monospace"><?php echo htmlspecialchars((string)($er['domain_name'] ?? '—')); ?></td>
                            <td class="small font-monospace"><?php echo htmlspecialchars((string)$er['recipient_email']); ?></td>
                            <td class="small text-muted"><?php echo htmlspecialchars(substr((string)($er['diagnostic_code'] ?? ''), 0, 140)); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Modal: Record Google Postmaster Metrics -->
<div class="modal fade" id="postmasterModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/postmasterSave">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fa-brands fa-google text-primary me-2"></i>Record Google Postmaster Snapshot</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-2">
                        <div class="col-md-7">
                            <label class="form-label small fw-semibold">Sending Domain</label>
                            <input type="text" name="domain_name" class="form-control form-control-sm font-monospace" placeholder="axioraglobalsolutions.in" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-semibold">Metric Date</label>
                            <input type="date" name="metric_date" class="form-control form-control-sm" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                    </div>
                    <div class="row g-2 mb-2">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Gmail Spam Rate %</label>
                            <input type="number" step="0.01" min="0" max="100" name="spam_rate" class="form-control form-control-sm" value="0.00" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Domain Rep</label>
                            <select name="domain_reputation" class="form-select form-select-sm">
                                <option value="HIGH">HIGH</option>
                                <option value="MEDIUM" selected>MEDIUM</option>
                                <option value="LOW">LOW</option>
                                <option value="BAD">BAD</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">IP Rep</label>
                            <select name="ip_reputation" class="form-select form-select-sm">
                                <option value="HIGH">HIGH</option>
                                <option value="MEDIUM" selected>MEDIUM</option>
                                <option value="LOW">LOW</option>
                                <option value="BAD">BAD</option>
                            </select>
                        </div>
                    </div>
                    <div class="row g-2">
                        <div class="col-md-4"><label class="form-label small fw-semibold">SPF %</label><input type="number" step="0.1" name="spf_success_rate" class="form-control form-control-sm" value="100"></div>
                        <div class="col-md-4"><label class="form-label small fw-semibold">DKIM %</label><input type="number" step="0.1" name="dkim_success_rate" class="form-control form-control-sm" value="100"></div>
                        <div class="col-md-4"><label class="form-label small fw-semibold">DMARC %</label><input type="number" step="0.1" name="dmarc_success_rate" class="form-control form-control-sm" value="100"></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">Save Postmaster Snapshot</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Inactive Subscriber Re-engagement Cleanup -->
<div class="modal fade" id="reengageModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/reengageInactive">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-warning"><i class="fa-solid fa-user-clock me-2"></i>Subscriber Re-Engagement Policy</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning py-2 small mb-3">
                        <i class="fa-solid fa-triangle-exclamation me-1"></i><strong>Deliverability Protection:</strong> Major ESPs (Gmail & Yahoo) penalize senders who persistently email unengaged addresses. Pruning inactive subscribers significantly improves primary inbox placement.
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Inactivity Threshold</label>
                        <select name="inactive_days" class="form-select">
                            <option value="90" selected>90 Days without Opens or Clicks (Standard)</option>
                            <option value="120">120 Days without Opens or Clicks</option>
                            <option value="180">180 Days without Opens or Clicks (Strict)</option>
                        </select>
                    </div>
                    <p class="small text-muted mb-0">
                        Matching contacts will be flagged as <code>unsubscribed</code> and automatically excluded from regular marketing broadcasts.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning btn-sm fw-semibold"><i class="fa-solid fa-check me-1"></i>Flag & Exclude Inactive</button>
                </div>
            </div>
        </form>
    </div>
</div>

