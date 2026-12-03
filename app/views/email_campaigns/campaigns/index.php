<?php
// Raptor CRM - Email Campaigns Dashboard (Modern FlowMail & Marketigo Edition)
$stats = $stats ?? [
    'total_campaigns' => 0,
    'active_campaigns' => 0,
    'scheduled_campaigns' => 0,
    'completed_campaigns' => 0,
    'total_sent' => 0,
    'total_delivered' => 0,
    'total_opened' => 0,
    'total_clicked' => 0,
    'avg_open_rate' => 0.0,
    'avg_click_rate' => 0.0
];
?>
<div class="container-fluid px-0">
    <!-- Header Section -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h2 class="fw-bold mb-1 tracking-tight text-dark">Campaigns</h2>
            <p class="text-secondary small mb-0">Welcome back! Monitor broadcasts, track live deliverability, and optimize audience engagement.</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="index.php?route=email_campaigns/analytics" class="btn btn-outline-secondary btn-sm px-3 rounded-pill fw-medium">
                <i class="fa-solid fa-chart-pie me-1 text-primary"></i>Email Analytics
            </a>
            <a href="index.php?route=email_campaigns/campaignCreate" class="btn btn-primary btn-sm px-4 rounded-pill fw-medium shadow-sm" style="background: linear-gradient(135deg, #6366f1 0%, #4f46e5 100%); border: none;">
                <i class="fa-solid fa-plus me-1"></i>New Campaign
            </a>
        </div>
    </div>

    <!-- Sub-navigation Pills -->
    <ul class="nav nav-pills mb-4 gap-2 border-bottom pb-3">
        <li class="nav-item">
            <a class="nav-link active fw-medium rounded-pill px-3 py-2" href="index.php?route=email_campaigns/campaigns">
                <i class="fa-solid fa-paper-plane me-1"></i>Campaigns (<?php echo number_format($total_count); ?>)
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium rounded-pill px-3 py-2 text-secondary" href="index.php?route=email_campaigns/templates">
                <i class="fa-solid fa-file-code me-1"></i>Templates
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium rounded-pill px-3 py-2 text-secondary" href="index.php?route=email_campaigns/contacts">
                <i class="fa-solid fa-users me-1"></i>Contacts
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium rounded-pill px-3 py-2 text-secondary" href="index.php?route=email_campaigns/lists">
                <i class="fa-solid fa-layer-group me-1"></i>Contact Lists
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium rounded-pill px-3 py-2 text-secondary" href="index.php?route=email_campaigns/segments">
                <i class="fa-solid fa-filter me-1"></i>Segments
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium rounded-pill px-3 py-2 text-danger" href="index.php?route=email_campaigns/suppressions">
                <i class="fa-solid fa-ban me-1"></i>Global Suppression
            </a>
        </li>
    </ul>

    <!-- Flash Messages -->
    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm rounded-4 mb-4" role="alert">
            <div class="d-flex align-items-center">
                <i class="fa-solid fa-circle-check fs-5 me-2 text-success"></i>
                <div><?php echo $_SESSION['flash_success'];
                        unset($_SESSION['flash_success']); ?></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_warning'])): ?>
        <div class="alert alert-warning alert-dismissible fade show border-0 shadow-sm rounded-4 mb-4" role="alert">
            <div class="d-flex align-items-center">
                <i class="fa-solid fa-triangle-exclamation fs-5 me-2 text-warning"></i>
                <div><?php echo $_SESSION['flash_warning'];
                        unset($_SESSION['flash_warning']); ?></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm rounded-4 mb-4" role="alert">
            <div class="d-flex align-items-center">
                <i class="fa-solid fa-circle-xmark fs-5 me-2 text-danger"></i>
                <div><?php echo $_SESSION['flash_error'];
                        unset($_SESSION['flash_error']); ?></div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Marketing Email Sending Scheduler & Live Queue Monitor (Section 4 & 5 Requirements) -->
    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white overflow-hidden" style="border: 1px solid #e2e8f0 !important;">
        <div class="card-header bg-white border-bottom p-3.5 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <div class="rounded-3 p-2 d-flex align-items-center justify-content-center" style="width: 36px; height: 36px; background: rgba(99, 102, 241, 0.1); color: #6366f1;">
                    <i class="fa-solid fa-clock-rotate-left"></i>
                </div>
                <div>
                    <h5 class="fw-bold mb-0 text-dark">Marketing Email Dispatcher &amp; Live Monitor</h5>
                    <?php $domTelemetry = $monitoring['domain_telemetry'] ?? []; ?>
                    <?php if (count($domTelemetry) > 1): ?>
                        <span class="text-secondary small">Multi-domain parallel dispatch active across <strong><?php echo count($domTelemetry); ?> domains</strong> (configurable per-domain category pacing)</span>
                    <?php else: ?>
                        <span class="text-secondary small">Category-aware per-domain pacing active (Opt-In &ge;15s, Cold Outreach &ge;120s, Transactional instant)</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php
                    $activeCamps = $monitoring['active_campaigns'] ?? [];
                    $activeLabelNames = array_map(fn($ac) => (string)($ac['name'] ?? ''), array_slice($activeCamps, 0, 2));
                    $activeLabelText = !empty($activeLabelNames)
                        ? implode(', ', $activeLabelNames) . (count($activeCamps) > 2 ? ' +' . (count($activeCamps) - 2) . ' more' : '')
                        : '';
                ?>
                <?php if (($monitoring['sending_status'] ?? 'idle') === 'pacing'): ?>
                    <span id="pacing-status-pill" data-remaining="<?php echo (int)($monitoring['seconds_until_next'] ?? 0); ?>" data-pending="<?php echo (int)($monitoring['emails_pending'] ?? 0); ?>" data-active-names="<?php echo htmlspecialchars($activeLabelText); ?>" class="badge bg-warning-subtle text-warning border border-warning-subtle rounded-pill px-3 py-1.5 fw-semibold">
                        <i class="fa-solid fa-hourglass-half fa-spin me-1"></i>Pacing: <span id="pacing-seconds-val"><?php echo (int)($monitoring['seconds_until_next'] ?? 0); ?></span>s remaining<?php if ($activeLabelText !== ''): ?> &bull; <span class="text-dark"><?php echo htmlspecialchars($activeLabelText); ?></span><?php endif; ?>
                    </span>
                <?php elseif (($monitoring['sending_status'] ?? 'idle') === 'dispatching'): ?>
                    <span id="pacing-status-pill" data-remaining="0" data-pending="<?php echo (int)($monitoring['emails_pending'] ?? 0); ?>" data-active-names="<?php echo htmlspecialchars($activeLabelText); ?>" class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-1.5 fw-semibold">
                        <i class="fa-solid fa-bolt me-1"></i>Slot Ready / Dispatching<?php if ($activeLabelText !== ''): ?> &bull; <span class="text-dark"><?php echo htmlspecialchars($activeLabelText); ?></span><?php endif; ?>
                    </span>
                <?php else: ?>
                    <span id="pacing-status-pill" data-remaining="0" data-pending="0" class="badge bg-secondary-subtle text-secondary border border-secondary-subtle rounded-pill px-3 py-1.5 fw-semibold">
                        <i class="fa-solid fa-check me-1"></i>Queue Idle
                    </span>
                <?php endif; ?>
                <button class="btn btn-sm btn-outline-secondary rounded-pill px-3" type="button" data-bs-toggle="collapse" data-bs-target="#dispatchLogsCollapse" aria-expanded="false">
                    <i class="fa-solid fa-list-check me-1"></i>Dispatch Logs (<?php echo count($monitoring['recent_logs'] ?? []); ?>)
                </button>
            </div>
        </div>

        <div class="card-body p-4">
            <!-- 6 Monitor KPI Metrics Grid -->
            <div class="row g-3 text-center mb-3">
                <div class="col-6 col-sm-4 col-md-2">
                    <div class="p-2.5 rounded-3 bg-light">
                        <span class="text-secondary small d-block">Total Recipients</span>
                        <span class="fw-bold fs-5 text-dark"><?php echo number_format($monitoring['total_recipients'] ?? 0); ?></span>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-md-2">
                    <div class="p-2.5 rounded-3 bg-light">
                        <span class="text-secondary small d-block">Emails Sent</span>
                        <span class="fw-bold fs-5 text-primary"><?php echo number_format($monitoring['emails_sent'] ?? 0); ?></span>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-md-2">
                    <div class="p-2.5 rounded-3 bg-light">
                        <span class="text-secondary small d-block">Emails Pending</span>
                        <span class="fw-bold fs-5 text-warning"><?php echo number_format($monitoring['emails_pending'] ?? 0); ?></span>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-md-2">
                    <div class="p-2.5 rounded-3 bg-light">
                        <span class="text-secondary small d-block">Delivered (Confirmed)</span>
                        <span class="fw-bold fs-5 text-success"><?php echo number_format($monitoring['emails_delivered'] ?? 0); ?></span>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-md-2">
                    <div class="p-2.5 rounded-3 bg-light">
                        <span class="text-secondary small d-block">Emails Bounced</span>
                        <span class="fw-bold fs-5 text-danger"><?php echo number_format($monitoring['emails_bounced'] ?? 0); ?></span>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-md-2">
                    <div class="p-2.5 rounded-3 bg-light">
                        <span class="text-secondary small d-block">Emails Failed</span>
                        <span class="fw-bold fs-5 text-danger"><?php echo number_format($monitoring['emails_failed'] ?? 0); ?></span>
                    </div>
                </div>
            </div>

            <!-- Progress & Scheduler Scheduling Details -->
            <div class="row g-3 align-items-center pt-2">
                <div class="col-md-6">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="small fw-semibold text-secondary">Campaign Queue Completion</span>
                        <span class="small fw-bold text-dark"><?php echo ($monitoring['completion_percentage'] ?? 0); ?>%</span>
                    </div>
                    <div class="progress" style="height: 8px; border-radius: 6px;">
                        <div class="progress-bar bg-primary" role="progressbar" style="width: <?php echo min(100, max(0, (float)($monitoring['completion_percentage'] ?? 0))); ?>%;" aria-valuenow="<?php echo ($monitoring['completion_percentage'] ?? 0); ?>" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="small text-secondary"><i class="fa-regular fa-clock me-1 text-muted"></i>Last Email Sent:</div>
                    <div class="small fw-semibold text-dark">
                        <?php echo !empty($monitoring['last_sent_utc']) ? date('M j, Y g:i:s A', strtotime($monitoring['last_sent_utc'])) . ' UTC' : 'None yet'; ?>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="small text-secondary"><i class="fa-solid fa-hourglass-start me-1 text-muted"></i>Next Scheduled Email:</div>
                    <div class="small fw-semibold text-dark">
                        <?php echo !empty($monitoring['next_scheduled_utc']) ? date('M j, Y g:i:s A', strtotime($monitoring['next_scheduled_utc'])) . ' UTC' : 'Queue empty'; ?>
                    </div>
                </div>
            </div>

            <?php if (count($domTelemetry) > 1): ?>
                <div class="mt-3 pt-3 border-top">
                    <div class="small fw-semibold text-secondary mb-2"><i class="fa-solid fa-arrows-rotate text-primary me-1"></i>Per-Domain Warm-Up &amp; Parallel Pacing</div>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach ($domTelemetry as $dt): ?>
                            <?php $domSec = (int)($dt['seconds_until_next'] ?? 0); ?>
                            <span class="badge bg-light text-dark border px-2 py-1 fw-normal">
                                <strong class="font-monospace"><?php echo htmlspecialchars((string)$dt['domain_name']); ?></strong>
                                &bull; <?php echo (int)($dt['sent_today'] ?? 0); ?>/<?php echo (int)($dt['daily_cap'] ?? 50); ?>
                                <?php if ($domSec > 0): ?>
                                    <span class="text-warning ms-1">(<?php echo $domSec; ?>s)</span>
                                <?php else: ?>
                                    <span class="text-success ms-1">(Ready)</span>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Collapsible Detailed Dispatch Logs (Section 5 Requirement) -->
            <div class="collapse mt-3 pt-3 border-top" id="dispatchLogsCollapse">
                <h6 class="fw-bold small text-secondary mb-2"><i class="fa-solid fa-clipboard-list me-1 text-primary"></i>Recent Email Dispatch Logs (UTC &amp; Local)</h6>
                <?php if (empty($monitoring['recent_logs'])): ?>
                    <p class="text-muted small mb-0">No email dispatches recorded in queue yet.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.8rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Queue ID</th>
                                    <th>Campaign</th>
                                    <th>Recipient</th>
                                    <th>Status</th>
                                    <th>Attempts</th>
                                    <th>Dispatched (UTC)</th>
                                    <th>Scheduled (UTC)</th>
                                    <th>Provider Response / Error</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($monitoring['recent_logs'] as $log): ?>
                                    <tr>
                                        <td>#<?php echo htmlspecialchars((string)$log['queue_id']); ?></td>
                                        <td><?php echo htmlspecialchars($log['campaign_name'] ?? ('Campaign #' . $log['campaign_id'])); ?></td>
                                        <td class="font-monospace"><?php echo htmlspecialchars($log['recipient_email']); ?></td>
                                        <td>
                                            <?php
                                            $stBadge = match ($log['status']) {
                                                'sent' => 'success',
                                                'processing' => 'info',
                                                'failed' => 'danger',
                                                default => 'warning'
                                            };
                                            ?>
                                            <span class="badge bg-<?php echo $stBadge; ?>-subtle text-<?php echo $stBadge; ?> rounded-pill px-2 py-0.5">
                                                <?php echo htmlspecialchars($log['status']); ?>
                                            </span>
                                        </td>
                                        <td><?php echo htmlspecialchars((string)$log['attempts']); ?></td>
                                        <td><?php echo !empty($log['dispatch_timestamp']) ? htmlspecialchars($log['dispatch_timestamp']) : '-'; ?></td>
                                        <td><?php echo htmlspecialchars($log['scheduled_at']); ?></td>
                                        <td class="text-truncate" style="max-width: 200px;" title="<?php echo htmlspecialchars($log['provider_response'] ?: ($log['last_error'] ?? '')); ?>">
                                            <?php echo htmlspecialchars($log['provider_response'] ?: ($log['last_error'] ?? 'OK')); ?>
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

    <!-- 4 Modern KPI Cards (FlowMail reference design) -->
    <div class="row g-3 mb-4">
        <!-- Total Campaigns -->
        <div class="col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100 bg-white">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-secondary small fw-medium">Total Campaigns</span>
                    <div class="rounded-3 p-2 d-flex align-items-center justify-content-center" style="width: 38px; height: 38px; background: rgba(99, 102, 241, 0.1); color: #6366f1;">
                        <i class="fa-regular fa-envelope"></i>
                    </div>
                </div>
                <div class="d-flex align-items-baseline gap-2">
                    <h3 class="fw-bold mb-0 text-dark"><?php echo number_format($stats['total_campaigns'] ?? 0); ?></h3>
                    <span class="badge bg-success-subtle text-success rounded-pill px-2 py-1 small fw-semibold">
                        <i class="fa-solid fa-arrow-trend-up me-1"></i>Active
                    </span>
                </div>
                <span class="text-muted small mt-1">All broadcasts in system</span>
            </div>
        </div>

        <!-- Active & Sending -->
        <div class="col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100 bg-white">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-secondary small fw-medium">Active & Sending</span>
                    <div class="rounded-3 p-2 d-flex align-items-center justify-content-center" style="width: 38px; height: 38px; background: rgba(16, 185, 129, 0.1); color: #10b981;">
                        <i class="fa-solid fa-paper-plane"></i>
                    </div>
                </div>
                <div class="d-flex align-items-baseline gap-2">
                    <h3 class="fw-bold mb-0 text-dark"><?php echo number_format($stats['active_campaigns'] ?? 0); ?></h3>
                    <span class="badge bg-success-subtle text-success rounded-pill px-2 py-1 small fw-semibold">
                        <i class="fa-solid fa-bolt me-1"></i>Live
                    </span>
                </div>
                <span class="text-muted small mt-1">In dispatch or queue</span>
            </div>
        </div>

        <!-- Scheduled / Queued -->
        <div class="col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100 bg-white">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-secondary small fw-medium">Scheduled</span>
                    <div class="rounded-3 p-2 d-flex align-items-center justify-content-center" style="width: 38px; height: 38px; background: rgba(245, 158, 11, 0.1); color: #f59e0b;">
                        <i class="fa-regular fa-clock"></i>
                    </div>
                </div>
                <div class="d-flex align-items-baseline gap-2">
                    <h3 class="fw-bold mb-0 text-dark"><?php echo number_format($stats['scheduled_campaigns'] ?? 0); ?></h3>
                    <span class="badge bg-warning-subtle text-warning rounded-pill px-2 py-1 small fw-semibold">
                        Pending
                    </span>
                </div>
                <span class="text-muted small mt-1">Automated send pipeline</span>
            </div>
        </div>

        <!-- Avg. Open Rate -->
        <div class="col-sm-6 col-xl-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 h-100 bg-white">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="text-secondary small fw-medium">Avg. Open Rate</span>
                    <div class="rounded-3 p-2 d-flex align-items-center justify-content-center" style="width: 38px; height: 38px; background: rgba(14, 165, 233, 0.1); color: #0ea5e9;">
                        <i class="fa-solid fa-envelope-open-text"></i>
                    </div>
                </div>
                <div class="d-flex align-items-baseline gap-2">
                    <h3 class="fw-bold mb-0 text-dark"><?php echo number_format($stats['avg_open_rate'] ?? 0, 1); ?>%</h3>
                    <span class="badge bg-info-subtle text-info rounded-pill px-2 py-1 small fw-semibold">
                        <i class="fa-solid fa-bullseye me-1"></i>Benchmark
                    </span>
                </div>
                <span class="text-muted small mt-1">Total sent: <?php echo number_format($stats['total_sent'] ?? 0); ?></span>
            </div>
        </div>
    </div>

    <!-- Filter & Search Toolbar (FlowMail Layout) -->
    <div class="card border-0 shadow-sm rounded-4 mb-4 bg-white">
        <div class="card-body p-3">
            <form method="GET" action="index.php" class="row g-2 align-items-center">
                <input type="hidden" name="route" value="email_campaigns/campaigns">
                <div class="col-md-3">
                    <h5 class="fw-bold mb-0 text-dark d-flex align-items-center">
                        <i class="fa-solid fa-layer-group text-primary me-2"></i>Recent Campaigns
                    </h5>
                </div>
                <div class="col-md-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light border-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                        <input type="text" name="search" class="form-control form-control-sm bg-light border-0" placeholder="Search campaigns by name or subject..." value="<?php echo htmlspecialchars($filters['search']); ?>">
                    </div>
                </div>
                <div class="col-md-3">
                    <select name="status" class="form-select form-select-sm bg-light border-0">
                        <option value="">All Statuses</option>
                        <option value="draft" <?php echo $filters['status'] === 'draft' ? 'selected' : ''; ?>>Draft</option>
                        <option value="scheduled" <?php echo $filters['status'] === 'scheduled' ? 'selected' : ''; ?>>Scheduled</option>
                        <option value="queued" <?php echo $filters['status'] === 'queued' ? 'selected' : ''; ?>>Queued</option>
                        <option value="sending" <?php echo $filters['status'] === 'sending' ? 'selected' : ''; ?>>Sending</option>
                        <option value="completed" <?php echo $filters['status'] === 'completed' ? 'selected' : ''; ?>>Completed</option>
                        <option value="paused" <?php echo $filters['status'] === 'paused' ? 'selected' : ''; ?>>Paused</option>
                        <option value="failed" <?php echo $filters['status'] === 'failed' ? 'selected' : ''; ?>>Failed</option>
                    </select>
                </div>
                <div class="col-md-2 d-flex gap-1">
                    <button type="submit" class="btn btn-sm btn-primary w-100 rounded-pill">Filter</button>
                    <a href="index.php?route=email_campaigns/campaigns" class="btn btn-sm btn-light rounded-pill px-3" title="Reset Filters"><i class="fa-solid fa-rotate-left"></i></a>
                </div>
            </form>
        </div>
    </div>

    <!-- Campaigns FlowMail Cards List -->
    <?php if (empty($campaigns)): ?>
        <div class="card border-0 shadow-sm rounded-4 p-5 text-center bg-white">
            <div class="mb-3">
                <div class="d-inline-flex p-4 rounded-circle" style="background: rgba(99, 102, 241, 0.08); color: #6366f1;">
                    <i class="fa-solid fa-paper-plane fa-3x"></i>
                </div>
            </div>
            <h5 class="fw-bold text-dark">No email campaigns found</h5>
            <p class="text-secondary small mb-4">Start by creating your first broadcast with built-in A/B split testing and deliverability pre-flight checks.</p>
            <div>
                <a href="index.php?route=email_campaigns/campaignCreate" class="btn btn-primary rounded-pill px-4 shadow-sm">
                    <i class="fa-solid fa-plus me-1"></i>Create First Campaign
                </a>
            </div>
        </div>
    <?php else: ?>
        <div class="d-flex flex-column gap-3 mb-4">
            <?php foreach ($campaigns as $c): ?>
                <?php
                $sent = (int)$c->sent_count;
                $delivered = (int)$c->delivered_count;
                $opened = (int)$c->opened_count;
                $clicked = (int)$c->clicked_count;
                $openRate = $sent > 0 ? round(($opened / $sent) * 100, 1) : 0;
                $clickRate = $opened > 0 ? round(($clicked / $opened) * 100, 1) : 0;

                // Status styling
                $statusConfig = match ($c->status) {
                    'sending', 'queued' => ['badge' => 'success', 'icon' => 'fa-bolt', 'label' => 'Active'],
                    'completed' => ['badge' => 'primary', 'icon' => 'fa-check', 'label' => 'Completed'],
                    'scheduled' => ['badge' => 'warning', 'icon' => 'fa-clock', 'label' => 'Scheduled'],
                    'paused' => ['badge' => 'warning', 'icon' => 'fa-pause', 'label' => 'Paused'],
                    'failed' => ['badge' => 'danger', 'icon' => 'fa-triangle-exclamation', 'label' => 'Failed'],
                    default => ['badge' => 'secondary', 'icon' => 'fa-pencil', 'label' => 'Draft']
                };

                $hasDeliveryIssue = ($c->status === 'failed' || $c->status === 'paused' || (!empty($c->latest_queue_error) && $sent === 0));
                ?>
                <div class="card border-0 shadow-sm rounded-4 p-4 bg-white transition-all campaign-card" style="border: 1px solid #f1f5f9 !important;">
                    <!-- Top Row: Icon, Title, Actions & Status -->
                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 pb-3 border-bottom">
                        <div class="d-flex align-items-start gap-3">
                            <div class="rounded-3 p-3 d-flex align-items-center justify-content-center text-primary flex-shrink-0" style="width: 48px; height: 48px; background: rgba(99, 102, 241, 0.1);">
                                <i class="fa-solid fa-envelope fs-5" style="color: #6366f1;"></i>
                            </div>
                            <div>
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <h5 class="fw-bold mb-0">
                                        <a href="index.php?route=email_campaigns/campaignEdit&id=<?php echo $c->campaign_id; ?>" class="text-decoration-none text-dark text-hover-primary">
                                            <?php echo htmlspecialchars($c->name); ?>
                                        </a>
                                    </h5>
                                    <?php if (!empty($c->subject_b)): ?>
                                        <span class="badge bg-warning-subtle text-warning border border-warning-subtle rounded-pill small">
                                            <i class="fa-solid fa-code-compare me-1"></i>A/B Test
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-secondary small mt-1">
                                    <i class="fa-regular fa-comment-dots text-muted me-1"></i><?php echo htmlspecialchars($c->subject_a); ?>
                                    <span class="mx-2 text-muted">&bull;</span>
                                    <i class="fa-regular fa-calendar text-muted me-1"></i><?php echo date('M j, Y \a\t g:i A', strtotime($c->created_at)); ?>
                                </div>
                            </div>
                        </div>

                        <!-- Right Badges & Actions -->
                        <div class="d-flex align-items-center gap-2 flex-wrap justify-content-end">
                            <?php if (in_array($c->status ?? '', ['sending', 'queued'], true)): ?>
                                <?php
                                    $campRemaining = (int)($c->pacing_remaining_seconds ?? 0);
                                    $campPending   = (int)($c->pending_count ?? 0);
                                    $campSender    = (string)($c->active_sender_email ?? $c->from_email ?? '');
                                ?>
                                <?php if ($campRemaining > 0): ?>
                                    <span class="badge bg-warning-subtle text-warning border border-warning-subtle rounded-pill px-3 py-2 fw-semibold campaign-pacing-pill"
                                          data-remaining="<?php echo $campRemaining; ?>"
                                          data-pending="<?php echo $campPending; ?>"
                                          data-sender="<?php echo htmlspecialchars($campSender); ?>"
                                          title="Active Sender: <?php echo htmlspecialchars($campSender); ?> | <?php echo $campPending; ?> pending in queue">
                                        <i class="fa-solid fa-clock fa-spin me-1"></i>Pacing: <span class="campaign-pacing-sec"><?php echo $campRemaining; ?></span>s remaining
                                        <?php if ($campSender !== ''): ?>
                                            <span class="text-dark fw-normal ms-1">&bull; <?php echo htmlspecialchars($campSender); ?></span>
                                        <?php endif; ?>
                                        <?php if ($campPending > 0): ?>
                                            <span class="text-muted fw-normal ms-1">(<?php echo number_format($campPending); ?> left)</span>
                                        <?php endif; ?>
                                    </span>
                                <?php elseif ($campPending > 0): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-2 fw-semibold campaign-pacing-pill"
                                          data-remaining="0"
                                          data-pending="<?php echo $campPending; ?>"
                                          data-sender="<?php echo htmlspecialchars($campSender); ?>"
                                          title="Active Sender: <?php echo htmlspecialchars($campSender); ?> | <?php echo $campPending; ?> pending in queue">
                                        <i class="fa-solid fa-bolt me-1"></i>Slot Ready &bull; <?php echo htmlspecialchars($campSender); ?> (<?php echo number_format($campPending); ?> left)
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <span class="badge bg-<?php echo $statusConfig['badge']; ?>-subtle text-<?php echo $statusConfig['badge']; ?> border border-<?php echo $statusConfig['badge']; ?>-subtle rounded-pill px-3 py-2 fw-semibold">
                                <i class="fa-solid <?php echo $statusConfig['icon']; ?> me-1"></i><?php echo $statusConfig['label']; ?>
                            </span>

                            <div class="dropdown">
                                <button class="btn btn-light btn-sm rounded-circle p-2" type="button" data-bs-toggle="dropdown" style="width: 32px; height: 32px;">
                                    <i class="fa-solid fa-ellipsis-vertical text-muted"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end shadow border-0 rounded-3">
                                    <li>
                                        <a class="dropdown-item small" href="index.php?route=email_campaigns/campaignEdit&id=<?php echo $c->campaign_id; ?>">
                                            <i class="fa-solid fa-pen-to-square me-2 text-primary"></i>Edit / Inspect
                                        </a>
                                    </li>
                                    <li>
                                        <a class="dropdown-item small" href="index.php?route=email_campaigns/analytics&campaign_id=<?php echo $c->campaign_id; ?>">
                                            <i class="fa-solid fa-chart-line me-2 text-info"></i>Detailed Analytics
                                        </a>
                                    </li>
                                    <?php if ($c->status === 'draft' || $c->status === 'failed' || ($c->status === 'completed' && $sent === 0)): ?>
                                        <li>
                                            <form method="POST" action="index.php?route=email_campaigns/campaignLaunch" onsubmit="return confirm('Start campaign broadcast for <?php echo htmlspecialchars(addslashes($c->name)); ?> now with strict 120s dispatch interval?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                                <input type="hidden" name="campaign_id" value="<?php echo $c->campaign_id; ?>">
                                                <button type="submit" class="dropdown-item small text-success fw-medium">
                                                    <i class="fa-solid fa-play me-2 text-success"></i>Start Campaign
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>

                                    <?php if ($c->status === 'sending' || $c->status === 'queued'): ?>
                                        <li>
                                            <form method="POST" action="index.php?route=email_campaigns/campaignPause" onsubmit="return confirm('Pause campaign broadcast for <?php echo htmlspecialchars(addslashes($c->name)); ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                                <input type="hidden" name="campaign_id" value="<?php echo $c->campaign_id; ?>">
                                                <button type="submit" class="dropdown-item small text-warning fw-medium">
                                                    <i class="fa-solid fa-pause me-2 text-warning"></i>Pause Campaign
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>

                                    <?php if ($c->status === 'paused'): ?>
                                        <li>
                                            <form method="POST" action="index.php?route=email_campaigns/campaignResume" onsubmit="return confirm('Resume campaign broadcast for <?php echo htmlspecialchars(addslashes($c->name)); ?> with strict 120s pacing?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                                <input type="hidden" name="campaign_id" value="<?php echo $c->campaign_id; ?>">
                                                <button type="submit" class="dropdown-item small text-success fw-medium">
                                                    <i class="fa-solid fa-play me-2 text-success"></i>Resume Campaign
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>

                                    <?php if ($c->status === 'sending' || $c->status === 'queued' || $c->status === 'paused'): ?>
                                        <li>
                                            <form method="POST" action="index.php?route=email_campaigns/campaignCancel" onsubmit="return confirm('Stop and cancel this active campaign permanently? Remaining queued emails will be discarded.');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                                <input type="hidden" name="campaign_id" value="<?php echo $c->campaign_id; ?>">
                                                <button type="submit" class="dropdown-item small text-danger fw-medium">
                                                    <i class="fa-solid fa-stop me-2 text-danger"></i>Stop Campaign
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>
                                    <?php if ($c->status === 'draft'): ?>
                                        <li>
                                            <hr class="dropdown-divider">
                                        </li>
                                        <li>
                                            <form method="POST" action="index.php?route=email_campaigns/campaignDelete" onsubmit="return confirm('Delete this draft campaign permanently?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                                <input type="hidden" name="campaign_id" value="<?php echo $c->campaign_id; ?>">
                                                <button type="submit" class="dropdown-item small text-danger">
                                                    <i class="fa-solid fa-trash me-2"></i>Delete Draft
                                                </button>
                                            </form>
                                        </li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <!-- Middle Row: Metrics Strip (FlowMail 5-column metric blocks) -->
                    <div class="row g-2 pt-3 pb-2 text-center text-sm-start">
                        <div class="col-6 col-sm-4 col-md-2">
                            <span class="text-secondary small d-block">Sent</span>
                            <span class="fw-bold fs-5 text-dark"><?php echo number_format($sent); ?></span>
                        </div>
                        <div class="col-6 col-sm-4 col-md-2">
                            <span class="text-secondary small d-block">Delivered</span>
                            <span class="fw-bold fs-5 text-success"><?php echo number_format($delivered); ?></span>
                        </div>
                        <div class="col-6 col-sm-4 col-md-2">
                            <span class="text-secondary small d-block">Opens</span>
                            <span class="fw-bold fs-5 text-primary"><?php echo number_format($opened); ?></span>
                        </div>
                        <div class="col-6 col-sm-4 col-md-2">
                            <span class="text-secondary small d-block">Clicks</span>
                            <span class="fw-bold fs-5 text-info"><?php echo number_format($clicked); ?></span>
                        </div>
                        <div class="col-6 col-sm-4 col-md-2">
                            <span class="text-secondary small d-block">Open Rate</span>
                            <span class="fw-bold fs-5 text-dark"><?php echo $openRate; ?>%</span>
                        </div>
                        <div class="col-6 col-sm-4 col-md-2">
                            <span class="text-secondary small d-block">Click Rate</span>
                            <span class="fw-bold fs-5 text-dark"><?php echo $clickRate; ?>%</span>
                        </div>
                    </div>

                    <!-- Bottom Row: Audience Tag & Delivery Notices -->
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-3 border-top mt-2">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <?php if (!empty($c->segment_name)): ?>
                                <span class="badge bg-light text-dark border rounded-pill px-3 py-1 small">
                                    <i class="fa-solid fa-filter text-primary me-1"></i>Segment: <?php echo htmlspecialchars($c->segment_name); ?>
                                </span>
                            <?php elseif (!empty($c->list_name)): ?>
                                <span class="badge bg-light text-dark border rounded-pill px-3 py-1 small">
                                    <i class="fa-solid fa-users text-primary me-1"></i>Audience: <?php echo htmlspecialchars($c->list_name); ?>
                                </span>
                            <?php else: ?>
                                <span class="badge bg-light text-muted border rounded-pill px-3 py-1 small">
                                    <i class="fa-solid fa-address-book me-1"></i>All Eligible Contacts
                                </span>
                            <?php endif; ?>

                            <span class="badge bg-light text-secondary border rounded-pill px-3 py-1 small">
                                <i class="fa-regular fa-paper-plane me-1"></i><?php echo number_format($c->total_recipients); ?> Recipients
                            </span>

                            <?php if ($c->pre_send_checklist_passed): ?>
                                <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2 py-1 small">
                                    <i class="fa-solid fa-shield-check me-1"></i>Checklist Passed
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary-subtle text-secondary border rounded-pill px-2 py-1 small">
                                    <i class="fa-solid fa-hourglass-half me-1"></i>Audit Pending
                                </span>
                            <?php endif; ?>
                        </div>

                        <?php if ($hasDeliveryIssue): ?>
                            <?php
                            $noticeMsg = !empty($c->latest_queue_error) ? $c->latest_queue_error : ($c->paused_reason ?: 'Messages deferred or rejected by provider');
                            $cleanSnippet = strlen($noticeMsg) > 55 ? substr($noticeMsg, 0, 55) . '...' : $noticeMsg;
                            ?>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <div class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-3 py-2 small fw-normal d-flex align-items-center" title="<?php echo htmlspecialchars($noticeMsg); ?>">
                                    <i class="fa-solid fa-triangle-exclamation me-1"></i>Notice: <?php echo htmlspecialchars($cleanSnippet); ?>
                                </div>
                                <form method="POST" action="index.php?route=email_campaigns/campaignLaunch" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                    <input type="hidden" name="campaign_id" value="<?php echo $c->campaign_id; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-primary rounded-pill px-3 py-1 fw-medium shadow-sm">
                                        <i class="fa-solid fa-rotate me-1"></i>Retry Dispatch
                                    </button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Pagination -->
    <?php if ($total_pages > 1): ?>
        <div class="card border-0 shadow-sm rounded-4 p-3 bg-white d-flex flex-row justify-content-between align-items-center">
            <span class="small text-muted">Page <?php echo $current_page; ?> of <?php echo $total_pages; ?> (<?php echo number_format($total_count); ?> total campaigns)</span>
            <nav>
                <ul class="pagination pagination-sm mb-0">
                    <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                        <?php if ($p == 1 || $p == $total_pages || abs($p - $current_page) <= 2): ?>
                            <li class="page-item <?php echo ($p == $current_page) ? 'active' : ''; ?>">
                                <a class="page-link rounded-circle mx-1" href="index.php?route=email_campaigns/campaigns&page=<?php echo $p; ?>&<?php echo http_build_query(array_filter($filters)); ?>"><?php echo $p; ?></a>
                            </li>
                        <?php elseif (abs($p - $current_page) == 3): ?>
                            <li class="page-item disabled"><span class="page-link border-0">...</span></li>
                        <?php endif; ?>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<style>
    .campaign-card {
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }

    .campaign-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.05), 0 8px 10px -6px rgba(0, 0, 0, 0.01) !important;
    }

    .text-hover-primary:hover {
        color: #4f46e5 !important;
    }
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const pill = document.getElementById('pacing-status-pill');
    const secVal = document.getElementById('pacing-seconds-val');
    const campPills = Array.from(document.querySelectorAll('.campaign-pacing-pill'));

    let globalRemaining = pill ? parseInt(pill.getAttribute('data-remaining') || '0', 10) : 0;
    const globalPending = pill ? parseInt(pill.getAttribute('data-pending') || '0', 10) : 0;
    const activeNames = pill ? (pill.getAttribute('data-active-names') || '') : '';

    const hasActiveCountdowns = (pill && globalPending > 0 && globalRemaining > 0) ||
        campPills.some(el => parseInt(el.getAttribute('data-remaining') || '0', 10) > 0);
    if (!hasActiveCountdowns) return;

    let reloadScheduled = false;
    setInterval(function() {
        if (pill && globalPending > 0 && globalRemaining > 0) {
            globalRemaining--;
            if (secVal) secVal.textContent = globalRemaining;
            if (globalRemaining === 0) {
                pill.className = 'badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-1.5 fw-semibold';
                pill.innerHTML = '<i class="fa-solid fa-bolt me-1"></i>Slot Ready — Dispatching...' +
                    (activeNames ? ' &bull; <span class="text-dark">' + activeNames.replace(/[<>&"]/g, '') + '</span>' : '');
                if (!reloadScheduled) {
                    reloadScheduled = true;
                    setTimeout(function() { window.location.reload(); }, 4000);
                }
            }
        }

        campPills.forEach(function(cp) {
            let rem = parseInt(cp.getAttribute('data-remaining') || '0', 10);
            if (rem > 0) {
                rem--;
                cp.setAttribute('data-remaining', String(rem));
                const secSpan = cp.querySelector('.campaign-pacing-sec');
                if (secSpan) secSpan.textContent = rem;
                if (rem === 0) {
                    const sender = (cp.getAttribute('data-sender') || '').replace(/[<>&"]/g, '');
                    const pend = parseInt(cp.getAttribute('data-pending') || '0', 10);
                    cp.className = 'badge bg-success-subtle text-success border border-success-subtle rounded-pill px-3 py-2 fw-semibold campaign-pacing-pill';
                    cp.innerHTML = '<i class="fa-solid fa-bolt me-1"></i>Slot Ready — Dispatching' +
                        (sender ? ' &bull; ' + sender : '') +
                        (pend > 0 ? ' (' + pend.toLocaleString() + ' left)' : '');
                    if (!reloadScheduled) {
                        reloadScheduled = true;
                        setTimeout(function() { window.location.reload(); }, 4000);
                    }
                }
            }
        });
    }, 1000);
});
</script>
