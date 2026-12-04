<?php
// Partial: Campaign Analytics V2 Read-Only Panels (Phase 2)
// Rendered strictly when setting `analytics_v2_enabled` is ON.
$v2 = $v2_data ?? [];
$v2f = $v2_filters ?? ['from_date' => '', 'to_date' => '', 'recip_filter' => 'all', 'recip_page' => 1];
$v2PanelErr = static function (?array $panel): string {
    if (!is_array($panel) || !empty($panel['ok'])) {
        return '';
    }
    return '<div class="alert alert-warning py-2 px-3 small mb-2"><i class="fa-solid fa-circle-info me-1"></i>'
        . htmlspecialchars((string)($panel['error'] ?? 'Panel temporarily unavailable')) . '</div>';
};

$detailsPanel = $v2['details'] ?? ['ok' => true, 'data' => null];
$details      = $detailsPanel['data'] ?? null;
$progPanel    = $v2['progress'] ?? ['ok' => true, 'data' => []];
$prog         = $progPanel['data'] ?? [];
$kpiPanel     = $v2['kpis'] ?? ['ok' => true, 'data' => []];
$kpis         = $kpiPanel['data'] ?? [];
$tsPanel      = $v2['timeseries'] ?? ['ok' => true, 'data' => ['buckets' => []]];
$tsData       = $tsPanel['data'] ?? ['buckets' => []];
$recipPanel   = $v2['recipients'] ?? ['ok' => true, 'data' => ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1]];
$recipData    = $recipPanel['data'] ?? ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
$linkPanel    = $v2['links'] ?? ['ok' => true, 'data' => ['link_tracking_enabled' => true, 'links' => []]];
$linkData     = $linkPanel['data'] ?? ['link_tracking_enabled' => true, 'links' => []];
$authPanel    = $v2['domain_auth'] ?? ['ok' => true, 'data' => []];
$domAuth      = $authPanel['data'] ?? [];
$sesRepPanel  = $v2['ses_reputation'] ?? ['ok' => true, 'data' => []];
$sesRep       = $sesRepPanel['data'] ?? [];
?>

<style>
@media print {
    .nav-pills, .sidebar, header, .no-print, #reengageModal, #postmasterModal { display: none !important; }
    .card { break-inside: avoid; box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
}
</style>

<!-- V2 Top Meta Bar: Last Updated, 30s Auto-Refresh Indicator & Per-Section Exports -->
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 p-2.5 bg-light rounded border no-print">
    <div class="d-flex flex-wrap align-items-center gap-3 small text-secondary">
        <span><i class="fa-regular fa-clock me-1 text-primary"></i>Last updated: <strong id="v2-last-updated"><?php echo htmlspecialchars((string)($v2['generated_at_utc'] ?? gmdate('Y-m-d H:i:s'))); ?> UTC</strong></span>
        <?php if (!empty($selected_campaign) && in_array($selected_campaign->status ?? '', ['sending', 'queued'], true)): ?>
            <span class="badge bg-success-subtle text-success border border-success-subtle">
                <i class="fa-solid fa-rotate fa-spin me-1"></i>Auto-refresh in <span id="v2-refresh-sec">30</span>s
            </span>
            <label class="form-check-label small ms-1">
                <input type="checkbox" id="v2-pause-refresh" class="form-check-input me-1">Pause auto-refresh
            </label>
        <?php endif; ?>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <?php if (!empty($analytics_v3_enabled)): ?>
            <?php $v3UnreadAlerts = (int)($v3_alert_counts['unread'] ?? 0); $v3CritAlerts = (int)($v3_alert_counts['critical'] ?? 0); ?>
            <a href="index.php?route=email_campaigns/analyticsAlerts<?php echo $campaign_id ? ('&campaign_id=' . (int)$campaign_id) : ''; ?>"
               class="btn btn-sm <?php echo $v3CritAlerts > 0 ? 'btn-danger' : ($v3UnreadAlerts > 0 ? 'btn-warning' : 'btn-outline-secondary'); ?>">
                <i class="fa-solid fa-bell me-1"></i>Campaign Alerts<?php echo $v3UnreadAlerts > 0 ? (' (' . $v3UnreadAlerts . ')') : ''; ?>
            </a>
            <a href="index.php?route=email_campaigns/analyticsReports<?php echo $campaign_id ? ('&campaign_id=' . (int)$campaign_id) : ''; ?>" class="btn btn-sm btn-outline-secondary">
                <i class="fa-solid fa-calendar-check me-1"></i>Reports &amp; Share
            </a>
            <a href="index.php?route=email_campaigns/auditLog<?php echo $campaign_id ? ('&campaign_id=' . (int)$campaign_id) : ''; ?>" class="btn btn-sm btn-outline-secondary">
                <i class="fa-solid fa-clipboard-list me-1"></i>Audit Log
            </a>
        <?php endif; ?>
        <div class="btn-group btn-group-sm" role="group" aria-label="Toggle Unique or Total Metrics">
            <button type="button" class="btn btn-primary active v2-metric-mode-btn" data-mode="unique">Unique</button>
            <button type="button" class="btn btn-outline-primary v2-metric-mode-btn" data-mode="total">Total Events</button>
        </div>
        <button type="button" class="btn btn-sm btn-outline-dark" onclick="window.print();">
            <i class="fa-solid fa-file-pdf text-danger me-1"></i>Export PDF
        </button>
        <div class="dropdown">
            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                <i class="fa-solid fa-download me-1"></i>Section CSV
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                <?php $qBase = 'index.php?route=email_campaigns/analyticsSectionExport' . ($campaign_id ? ('&campaign_id=' . (int)$campaign_id) : '') . (!empty($v2f['from_date']) ? '&from_date=' . urlencode($v2f['from_date']) : '') . (!empty($v2f['to_date']) ? '&to_date=' . urlencode($v2f['to_date']) : ''); ?>
                <li><a class="dropdown-item small" href="<?php echo $qBase; ?>&section=recipients">Recipients Drill-Down CSV</a></li>
                <li><a class="dropdown-item small" href="<?php echo $qBase; ?>&section=links">Link Report CSV</a></li>
                <li><a class="dropdown-item small" href="<?php echo $qBase; ?>&section=domains">Provider Family CSV</a></li>
                <li><a class="dropdown-item small" href="<?php echo $qBase; ?>&section=corporate">Corporate Domains CSV</a></li>
                <li><a class="dropdown-item small" href="<?php echo $qBase; ?>&section=timeseries">Engagement Timeline CSV</a></li>
            </ul>
        </div>
    </div>
</div>

<!-- 1. Campaign Details Card & Health Badge -->
<?php echo $v2PanelErr($detailsPanel); ?>
<?php if ($details): ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-circle-info me-2"></i>Campaign Overview: <?php echo htmlspecialchars($details['name']); ?></h6>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <?php if (!empty($analytics_v3_enabled)): ?>
                <?php
                    $cStat = strtolower((string)($details['status'] ?? ''));
                    $v3FailedCnt = (int)($prog['failed'] ?? 0);
                ?>
                <?php if (in_array($cStat, ['sending', 'queued'], true)): ?>
                    <button type="button" class="btn btn-sm btn-outline-warning fw-semibold v3-open-action-btn"
                            data-action-type="pause"
                            data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                            data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                        <i class="fa-solid fa-pause me-1"></i>Pause Campaign
                    </button>
                <?php elseif ($cStat === 'paused'): ?>
                    <button type="button" class="btn btn-sm btn-outline-success fw-semibold v3-open-action-btn"
                            data-action-type="resume"
                            data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                            data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                        <i class="fa-solid fa-play me-1"></i>Resume Campaign
                    </button>
                <?php endif; ?>
                <?php if ($v3FailedCnt > 0 && !in_array($cStat, ['draft', 'cancelled'], true)): ?>
                    <button type="button" class="btn btn-sm btn-outline-primary fw-semibold v3-open-retry-btn"
                            data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                            data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                        <i class="fa-solid fa-rotate-right me-1"></i>Retry Failed (<?php echo number_format($v3FailedCnt); ?>)
                    </button>
                <?php endif; ?>
                <?php if (!in_array($cStat, ['draft', 'cancelled'], true)): ?>
                    <button type="button" class="btn btn-sm btn-outline-info fw-semibold v3-open-resend-btn"
                            data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                            data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                        <i class="fa-solid fa-paper-plane me-1"></i>Resend to Non-Openers
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-success fw-semibold v3-open-save-list-btn"
                            data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                            data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                        <i class="fa-solid fa-address-book me-1"></i>Save Openers / Clickers
                    </button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-outline-secondary fw-semibold v3-open-dup-btn"
                        data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                        data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                    <i class="fa-solid fa-copy me-1"></i>Duplicate Campaign
                </button>
                <?php if (in_array($cStat, ['draft', 'scheduled', 'queued', 'sending', 'paused'], true)): ?>
                    <button type="button" class="btn btn-sm btn-outline-danger fw-semibold v3-open-action-btn"
                            data-action-type="cancel"
                            data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                            data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                        <i class="fa-solid fa-ban me-1"></i>Cancel Campaign
                    </button>
                <?php endif; ?>
            <?php endif; ?>
            <span class="badge bg-<?php echo $details['health']['badge']; ?>-subtle text-<?php echo $details['health']['badge']; ?> border border-<?php echo $details['health']['badge']; ?>-subtle px-3 py-1">
                Health: <?php echo htmlspecialchars($details['health']['label']); ?>
            </span>
            <span class="badge bg-secondary-subtle text-secondary border px-2 py-1 text-uppercase"><?php echo htmlspecialchars($details['status']); ?></span>
        </div>
    </div>
    <div class="card-body py-3">
        <div class="row g-3 small">
            <div class="col-md-4"><span class="text-muted d-block">Subject</span><strong class="text-dark"><?php echo htmlspecialchars($details['subject'] ?: '—'); ?></strong></div>
            <div class="col-md-4"><span class="text-muted d-block">From</span><strong class="text-dark"><?php echo htmlspecialchars($details['from_name']); ?> &lt;<?php echo htmlspecialchars($details['from_email']); ?>&gt;</strong></div>
            <div class="col-md-4"><span class="text-muted d-block">Template</span><strong class="text-dark"><?php echo htmlspecialchars($details['template_name']); ?></strong></div>
            <div class="col-md-4"><span class="text-muted d-block">Audience</span><strong class="text-dark"><?php echo htmlspecialchars($details['audience']); ?></strong></div>
            <div class="col-md-4"><span class="text-muted d-block">Started / Created (UTC)</span><strong class="text-dark"><?php echo htmlspecialchars($details['started_at'] ?: 'Not started'); ?></strong></div>
            <div class="col-md-4"><span class="text-muted d-block">Created By</span><strong class="text-dark"><?php echo htmlspecialchars($details['created_by']); ?></strong></div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- 2. Send Progress Bar & ETA -->
<?php echo $v2PanelErr($progPanel); ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body py-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
            <span class="small fw-bold text-dark"><i class="fa-solid fa-gauge-high text-primary me-1"></i>Send Progress &amp; Pace</span>
            <span class="small text-secondary">
                <strong><?php echo number_format((int)($prog['sent'] ?? 0)); ?></strong> sent &bull;
                <strong class="text-warning"><?php echo number_format((int)($prog['queued'] ?? 0)); ?></strong> queued &bull;
                <strong class="text-danger"><?php echo number_format((int)($prog['failed'] ?? 0)); ?></strong> failed
                <?php if ((float)($prog['rate_per_min'] ?? 0) > 0): ?>
                    &bull; 15m avg: <strong><?php echo number_format((float)$prog['rate_per_min'], 2); ?>/min</strong>
                <?php endif; ?>
                <?php if (!empty($prog['estimated_finish_utc'])): ?>
                    &bull; ETA: <strong><?php echo htmlspecialchars((string)$prog['estimated_finish_utc']); ?> UTC</strong> (~<?php echo (int)$prog['eta_minutes']; ?>m)
                <?php endif; ?>
            </span>
        </div>
        <div class="progress" style="height: 10px;">
            <div class="progress-bar bg-primary" role="progressbar" style="width: <?php echo min(100, max(0, (float)($prog['percent'] ?? 0))); ?>%;"></div>
        </div>
    </div>
</div>

<!-- 3 & 4 & 10. Extended KPIs + Unique/Total Engagement Summary + Bot Filtering -->
<?php echo $v2PanelErr($kpiPanel); ?>
<div class="row g-3 mb-4">
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm p-3 text-center h-100">
            <span class="text-muted small fw-bold text-uppercase" id="v2-opens-title">Unique Opens</span>
            <h4 class="fw-bold text-primary my-1" id="v2-opens-val"
                data-unique="<?php echo number_format((int)($kpis['unique_opens'] ?? 0)); ?>"
                data-total="<?php echo number_format((int)($kpis['total_opens'] ?? 0)); ?>"><?php echo number_format((int)($kpis['unique_opens'] ?? 0)); ?></h4>
            <span class="small text-muted" id="v2-opens-sub"
                data-unique="Human est: <?php echo number_format((int)($kpis['human_opens'] ?? 0)); ?> (<?php echo (float)($kpis['human_open_rate'] ?? 0); ?>%)"
                data-total="Total rate: <?php echo (float)($kpis['total_open_rate'] ?? 0); ?>%">Human est: <?php echo number_format((int)($kpis['human_opens'] ?? 0)); ?> (<?php echo (float)($kpis['human_open_rate'] ?? 0); ?>%)</span>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm p-3 text-center h-100">
            <span class="text-muted small fw-bold text-uppercase" id="v2-clicks-title">Unique Clicks</span>
            <h4 class="fw-bold text-info my-1" id="v2-clicks-val"
                data-unique="<?php echo number_format((int)($kpis['unique_clicks'] ?? 0)); ?>"
                data-total="<?php echo number_format((int)($kpis['total_clicks'] ?? 0)); ?>"><?php echo number_format((int)($kpis['unique_clicks'] ?? 0)); ?></h4>
            <span class="small text-muted" id="v2-clicks-sub"
                data-unique="Human est: <?php echo number_format((int)($kpis['human_clicks'] ?? 0)); ?> (<?php echo (float)($kpis['human_click_rate'] ?? 0); ?>%)"
                data-total="Total CTOR: <?php echo (float)($kpis['total_ctor'] ?? 0); ?>%">Human est: <?php echo number_format((int)($kpis['human_clicks'] ?? 0)); ?> (<?php echo (float)($kpis['human_click_rate'] ?? 0); ?>%)</span>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm p-3 text-center h-100">
            <span class="text-muted small fw-bold text-uppercase">Unsubscribes</span>
            <h4 class="fw-bold text-dark my-1"><?php echo number_format((int)($kpis['unsubscribe_count'] ?? 0)); ?></h4>
            <span class="small text-muted"><?php echo (float)($kpis['unsubscribe_rate'] ?? 0); ?>% rate</span>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm p-3 text-center h-100">
            <span class="text-muted small fw-bold text-uppercase">Suppressed</span>
            <h4 class="fw-bold text-danger my-1"><?php echo number_format((int)($kpis['suppressed_count'] ?? 0)); ?></h4>
            <span class="small text-muted">Global suppression list</span>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm p-3 text-center h-100">
            <span class="text-muted small fw-bold text-uppercase">Likely Bot Opens</span>
            <h4 class="fw-bold text-warning my-1"><?php echo number_format((int)($kpis['likely_bot_opens'] ?? 0)); ?></h4>
            <span class="small text-muted"><?php echo number_format((int)($kpis['likely_bot_clicks'] ?? 0)); ?> bot clicks (raw kept)</span>
        </div>
    </div>
    <div class="col-6 col-md-4 col-xl-2">
        <div class="card border-0 shadow-sm p-3 text-center h-100">
            <span class="text-muted small fw-bold text-uppercase">Replies / Goals</span>
            <h4 class="fw-bold text-success my-1"><?php echo number_format((int)($kpis['replies_goals_count'] ?? 0)); ?></h4>
            <span class="small text-muted"><?php echo number_format((int)($kpis['queued_count'] ?? 0)); ?> queued &bull; <?php echo number_format((int)($kpis['failed_count'] ?? 0)); ?> failed</span>
        </div>
    </div>
</div>

<!-- 5. Opens & Clicks Over Time Chart (Hourly first 48h, Daily thereafter) -->
<?php echo $v2PanelErr($tsPanel); ?>
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-chart-area me-2"></i>Opens &amp; Clicks Over Time (Hourly First 48h, Daily Afterward)</h6>
        <?php if (!empty($v2f['from_date']) || !empty($v2f['to_date'])): ?>
            <span class="badge bg-info-subtle text-info border small">Date filter active</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php $buckets = $tsData['buckets'] ?? []; ?>
        <?php if (empty($buckets)): ?>
            <div class="text-center py-4 text-muted small">No open or click events recorded in the selected window yet.</div>
        <?php else: ?>
            <?php
                $maxVal = 1;
                foreach ($buckets as $b) {
                    $maxVal = max($maxVal, (int)$b['opens'], (int)$b['clicks']);
                }
                $chartBuckets = array_slice($buckets, -36);
            ?>
            <div class="d-flex align-items-end gap-1 overflow-x-auto pb-2" style="min-height: 150px;">
                <?php foreach ($chartBuckets as $b): ?>
                    <?php
                        $oh = max(4, (int)round(((int)$b['opens'] / $maxVal) * 110));
                        $ch = max(2, (int)round(((int)$b['clicks'] / $maxVal) * 110));
                    ?>
                    <div class="d-flex flex-column align-items-center flex-shrink-0" style="min-width: 28px;" title="<?php echo htmlspecialchars($b['label'] . ': ' . $b['opens'] . ' opens, ' . $b['clicks'] . ' clicks'); ?>">
                        <div class="d-flex align-items-end gap-1" style="height: 115px;">
                            <div style="width: 10px; height: <?php echo $oh; ?>px; background: #2563eb; border-radius: 3px 3px 0 0;"></div>
                            <div style="width: 8px; height: <?php echo $ch; ?>px; background: #0ea5e9; border-radius: 3px 3px 0 0;"></div>
                        </div>
                        <span class="text-muted mt-1" style="font-size: 0.62rem; writing-mode: horizontal-tb;"><?php echo htmlspecialchars($b['label']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="small text-muted mt-2 d-flex gap-3">
                <span><span style="display:inline-block;width:10px;height:10px;background:#2563eb;border-radius:2px;"></span> Opens</span>
                <span><span style="display:inline-block;width:10px;height:10px;background:#0ea5e9;border-radius:2px;"></span> Clicks</span>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- 7, 8 & 9. Link Report (UTM + Track Status), Domain Auth & Blocklist, SES Account Reputation -->
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <?php echo $v2PanelErr($linkPanel); ?>
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-link me-2"></i>Link Report &amp; UTM Breakdown</h6>
                <?php if (!empty($linkData['link_tracking_enabled'])): ?>
                    <span class="badge bg-success-subtle text-success border border-success-subtle">Link Tracking: ON</span>
                <?php else: ?>
                    <span class="badge bg-secondary-subtle text-secondary border">Link Tracking: OFF</span>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($linkData['links'])): ?>
                    <div class="text-center py-4 text-muted small">No tracked link clicks found.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.82rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Target URL / UTM Tags</th>
                                    <th class="text-end">Unique</th>
                                    <th class="text-end">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($linkData['links'] as $lk): ?>
                                    <tr>
                                        <td>
                                            <div class="text-truncate" style="max-width: 300px;" title="<?php echo htmlspecialchars($lk['target_url']); ?>">
                                                <?php echo htmlspecialchars($lk['target_url']); ?>
                                            </div>
                                            <?php if (!empty($lk['utm'])): ?>
                                                <div class="d-flex flex-wrap gap-1 mt-1">
                                                    <?php foreach ($lk['utm'] as $uk => $uv): ?>
                                                        <span class="badge bg-light text-secondary border" style="font-size: 0.68rem;"><?php echo htmlspecialchars($uk . '=' . $uv); ?></span>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end fw-semibold"><?php echo number_format((int)$lk['unique_clicks']); ?></td>
                                        <td class="text-end text-primary fw-bold"><?php echo number_format((int)$lk['total_clicks']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="row g-3 h-100">
            <div class="col-12">
                <?php echo $v2PanelErr($authPanel); ?>
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-2.5 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-lock me-2"></i>Domain Auth &amp; Blocklist (1h Cached)</h6>
                        <span class="small font-monospace text-muted"><?php echo htmlspecialchars((string)($domAuth['domain'] ?? '—')); ?></span>
                    </div>
                    <div class="card-body py-2.5 d-flex flex-wrap gap-2">
                        <?php foreach (['spf' => 'SPF', 'dkim' => 'DKIM', 'dmarc' => 'DMARC'] as $dk => $dLbl): ?>
                            <?php
                                $st = (string)($domAuth[$dk] ?? 'unavailable');
                                $cls = ($st === 'valid') ? 'success' : (($st === 'missing') ? 'danger' : 'secondary');
                            ?>
                            <span class="badge bg-<?php echo $cls; ?>-subtle text-<?php echo $cls; ?> border border-<?php echo $cls; ?>-subtle px-2.5 py-1.5">
                                <?php echo $dLbl; ?>: <?php echo htmlspecialchars(strtoupper($st)); ?>
                            </span>
                        <?php endforeach; ?>
                        <?php
                            $bl = (string)($domAuth['blocklist_status'] ?? 'unavailable');
                            $blCls = ($bl === 'clean') ? 'success' : (($bl === 'listed') ? 'danger' : 'secondary');
                            $blLabel = match ($bl) {
                                'clean' => 'Not listed',
                                'listed' => 'Listed',
                                default => 'Check unavailable',
                            };
                        ?>
                        <span class="badge bg-<?php echo $blCls; ?>-subtle text-<?php echo $blCls; ?> border border-<?php echo $blCls; ?>-subtle px-2.5 py-1.5">
                            Blocklist: <?php echo htmlspecialchars($blLabel); ?>
                        </span>
                    </div>
                </div>
            </div>

            <div class="col-12">
                <?php echo $v2PanelErr($sesRepPanel); ?>
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white py-2.5 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-shield-heart me-2"></i>SES Account Reputation (7 Days)</h6>
                        <?php
                            $repSt = (string)($sesRep['status'] ?? 'healthy');
                            $repCls = ($repSt === 'critical') ? 'danger' : (($repSt === 'warning') ? 'warning' : 'success');
                        ?>
                        <span class="badge bg-<?php echo $repCls; ?>-subtle text-<?php echo $repCls; ?> border border-<?php echo $repCls; ?>-subtle text-uppercase"><?php echo htmlspecialchars($repSt); ?></span>
                    </div>
                    <div class="card-body py-2.5">
                        <div class="row g-2 text-center small">
                            <div class="col-6">
                                <div class="p-2 bg-light rounded">
                                    <span class="text-muted d-block">Account Bounce Rate</span>
                                    <strong class="fs-6 <?php echo ((float)($sesRep['bounce_rate'] ?? 0) >= 2.0) ? 'text-danger' : 'text-dark'; ?>"><?php echo (float)($sesRep['bounce_rate'] ?? 0); ?>%</strong>
                                    <span class="text-muted d-block" style="font-size: 0.7rem;">SES Warning &ge; 2% / Cap 5%</span>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="p-2 bg-light rounded">
                                    <span class="text-muted d-block">Account Complaint Rate</span>
                                    <strong class="fs-6 <?php echo ((float)($sesRep['complaint_rate'] ?? 0) >= 0.1) ? 'text-danger' : 'text-dark'; ?>"><?php echo (float)($sesRep['complaint_rate'] ?? 0); ?>%</strong>
                                    <span class="text-muted d-block" style="font-size: 0.7rem;">SES Limit &lt; 0.1%</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- 6. Recipient Drill-Down Table with Filter Pills, Pagination, Bounce Reason & CRM Link -->
<?php echo $v2PanelErr($recipPanel); ?>
<div class="card border-0 shadow-sm mb-4" id="v2-recipients-section">
    <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-users-viewfinder me-2"></i>Recipient Engagement Drill-Down (<?php echo number_format((int)($recipData['total'] ?? 0)); ?>)</h6>
        <div class="d-flex flex-wrap align-items-center gap-2 no-print">
            <?php if (!empty($analytics_v3_enabled) && !empty($details) && (int)($prog['failed'] ?? 0) > 0 && !in_array(strtolower((string)($details['status'] ?? '')), ['draft', 'cancelled'], true)): ?>
                <button type="button" class="btn btn-sm btn-outline-primary fw-semibold v3-open-retry-btn"
                        data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                        data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                    <i class="fa-solid fa-rotate-right me-1"></i>Retry Failed (<?php echo number_format((int)$prog['failed']); ?>)
                </button>
            <?php endif; ?>
            <?php if (!empty($analytics_v3_enabled) && !empty($details) && !in_array(strtolower((string)($details['status'] ?? '')), ['draft', 'cancelled'], true)): ?>
                <button type="button" class="btn btn-sm btn-outline-success fw-semibold v3-open-save-list-btn"
                        data-campaign-id="<?php echo (int)$details['campaign_id']; ?>"
                        data-campaign-name="<?php echo htmlspecialchars((string)$details['name']); ?>">
                    <i class="fa-solid fa-address-book me-1"></i>Save Openers / Clickers
                </button>
            <?php endif; ?>
            <div class="btn-group btn-group-sm">
            <?php
                $curRF = (string)($recipData['filter'] ?? 'all');
                foreach (['all' => 'All', 'opened' => 'Opened', 'clicked' => 'Clicked', 'bounced' => 'Bounced', 'failed' => 'Failed'] as $fk => $fLbl):
                    $urlF = 'index.php?route=email_campaigns/analytics'
                        . ($campaign_id ? '&campaign_id=' . (int)$campaign_id : '')
                        . '&recip_filter=' . $fk
                        . (!empty($v2f['from_date']) ? '&from_date=' . urlencode($v2f['from_date']) : '')
                        . (!empty($v2f['to_date']) ? '&to_date=' . urlencode($v2f['to_date']) : '')
                        . '#v2-recipients-section';
            ?>
                <a href="<?php echo $urlF; ?>" class="btn <?php echo ($curRF === $fk) ? 'btn-primary' : 'btn-outline-secondary'; ?>"><?php echo $fLbl; ?></a>
            <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.82rem;">
            <thead class="table-light">
                <tr>
                    <th>Recipient</th>
                    <th>Status</th>
                    <th>Opens</th>
                    <th>Clicks</th>
                    <th>Bounce / Error Reason</th>
                    <th class="text-end no-print">CRM</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($recipData['rows'])): ?>
                    <tr><td colspan="6" class="text-center py-4 text-muted">No matching recipients found.</td></tr>
                <?php else: ?>
                    <?php foreach ($recipData['rows'] as $rr): ?>
                        <tr>
                            <td>
                                <span class="font-monospace fw-semibold"><?php echo htmlspecialchars((string)$rr['email']); ?></span>
                                <?php if (!empty($rr['contact_name'])): ?>
                                    <small class="text-muted d-block"><?php echo htmlspecialchars((string)$rr['contact_name']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge bg-light text-dark border"><?php echo htmlspecialchars((string)$rr['status']); ?></span></td>
                            <td><?php echo (int)$rr['open_count']; ?></td>
                            <td><?php echo (int)$rr['click_count']; ?></td>
                            <td class="text-danger small"><?php echo htmlspecialchars((string)($rr['bounce_reason'] ?? '—')); ?></td>
                            <td class="text-end no-print">
                                <a href="<?php echo htmlspecialchars((string)$rr['crm_url']); ?>" class="btn btn-xs btn-outline-primary py-0 px-2">View Contact</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ((int)($recipData['total_pages'] ?? 1) > 1): ?>
        <div class="card-footer bg-white d-flex justify-content-between align-items-center py-2 no-print">
            <span class="small text-muted">Page <?php echo (int)$recipData['page']; ?> of <?php echo (int)$recipData['total_pages']; ?></span>
            <div class="btn-group btn-group-sm">
                <?php
                    $curP = (int)$recipData['page'];
                    $totP = (int)$recipData['total_pages'];
                    $pageUrl = static fn(int $p): string => 'index.php?route=email_campaigns/analytics'
                        . ($campaign_id ? '&campaign_id=' . (int)$campaign_id : '')
                        . '&recip_filter=' . urlencode($curRF)
                        . '&recip_page=' . $p
                        . (!empty($v2f['from_date']) ? '&from_date=' . urlencode($v2f['from_date']) : '')
                        . (!empty($v2f['to_date']) ? '&to_date=' . urlencode($v2f['to_date']) : '')
                        . '#v2-recipients-section';
                ?>
                <a href="<?php echo $pageUrl(max(1, $curP - 1)); ?>" class="btn btn-outline-secondary <?php echo $curP <= 1 ? 'disabled' : ''; ?>">Prev</a>
                <a href="<?php echo $pageUrl(min($totP, $curP + 1)); ?>" class="btn btn-outline-secondary <?php echo $curP >= $totP ? 'disabled' : ''; ?>">Next</a>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($analytics_v3_enabled) && !empty($details)): ?>
<!-- V3 Confirmation Modals (Pause / Resume / Cancel with exact affected count & typed confirm) -->
<div class="modal fade" id="v3PauseModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/analyticsPauseCampaign">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="campaign_id" id="v3-pause-cid" value="">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title fw-bold text-warning">Pause Selected Campaign</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body small">
                    <p>Confirm pausing <strong id="v3-pause-cname"></strong>? Queued items will stay intact without dispatching until resumed.</p>
                    <div class="alert alert-warning py-2 mb-2">Records affected: <strong id="v3-pause-cnt">...</strong> pending queued emails</div>
                    <label class="form-label fw-semibold">Reason (logged in audit history)</label>
                    <input type="text" name="reason" class="form-control form-control-sm" value="Paused by administrator from Analytics" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Keep Sending</button>
                    <button type="submit" class="btn btn-sm btn-warning fw-semibold">Confirm Pause</button>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="v3ResumeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/analyticsResumeCampaign">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="campaign_id" id="v3-resume-cid" value="">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title fw-bold text-success">Resume Selected Campaign</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body small">
                    <p>Confirm resuming <strong id="v3-resume-cname"></strong>? Only unsent pending recipients will continue via the normal scheduler.</p>
                    <div class="alert alert-info py-2 mb-0">Records affected: <strong id="v3-resume-cnt">...</strong> pending unsent emails</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-success fw-semibold">Confirm Resume</button>
                </div>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="v3CancelModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/analyticsCancelCampaign">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="campaign_id" id="v3-cancel-cid" value="">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title fw-bold text-danger">Cancel Selected Campaign</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body small">
                    <p>Confirm cancelling <strong id="v3-cancel-cname"></strong>? Unsent emails will be marked cancelled and never sent. Historical rows are preserved.</p>
                    <div class="alert alert-danger py-2 mb-2">Records affected: <strong id="v3-cancel-cnt">...</strong> unsent recipients</div>
                    <label class="form-label fw-semibold">Type <code>CANCEL</code> or the exact campaign name to confirm:</label>
                    <input type="text" name="typed_confirm" id="v3-cancel-typed" class="form-control form-control-sm" placeholder="Type CANCEL" required autocomplete="off">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Back</button>
                    <button type="submit" class="btn btn-sm btn-danger fw-semibold">Confirm Cancel</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Item 3: Retry Failed Emails Modal (Grouped Failure Reasons + Suppression Exclusions + 1-Retry Guard) -->
<div class="modal fade" id="v3RetryFailedModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="index.php?route=email_campaigns/analyticsRetryFailed">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="campaign_id" id="v3-retry-cid" value="">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-primary"><i class="fa-solid fa-rotate-right me-2"></i>Retry Failed Emails: <span id="v3-retry-cname"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body small">
                    <div id="v3-retry-loading" class="text-muted py-3 text-center">Loading failure reasons and suppression checks...</div>
                    <div id="v3-retry-error" class="alert alert-danger py-2 d-none"></div>
                    <div id="v3-retry-content" class="d-none">
                        <h6 class="fw-bold text-dark mb-2">1. Failure Reasons (Grouped by Reason)</h6>
                        <div class="table-responsive mb-3 border rounded" style="max-height: 190px;">
                            <table class="table table-sm table-striped mb-0" style="font-size: 0.8rem;">
                                <thead class="table-light">
                                    <tr>
                                        <th>Failure Reason</th>
                                        <th class="text-end">Total</th>
                                        <th class="text-end">Eligible</th>
                                        <th class="text-end">Skipped</th>
                                    </tr>
                                </thead>
                                <tbody id="v3-retry-reasons-body"></tbody>
                            </table>
                        </div>

                        <h6 class="fw-bold text-dark mb-2">2. Safety Exclusions &amp; Records Affected</h6>
                        <div class="row g-2 mb-3">
                            <div class="col-md-4">
                                <div class="p-2.5 bg-primary-subtle border border-primary-subtle rounded text-center">
                                    <span class="text-muted d-block">Eligible to Re-Queue</span>
                                    <strong class="fs-5 text-primary" id="v3-retry-eligible-cnt">0</strong>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-2.5 bg-light border rounded text-center">
                                    <span class="text-muted d-block">Total Failed Rows</span>
                                    <strong class="fs-5 text-dark" id="v3-retry-total-cnt">0</strong>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-2.5 bg-warning-subtle border border-warning-subtle rounded text-center">
                                    <span class="text-muted d-block">Safely Skipped</span>
                                    <strong class="fs-5 text-warning-emphasis" id="v3-retry-skipped-cnt">0</strong>
                                </div>
                            </div>
                        </div>

                        <div id="v3-retry-skip-details" class="alert alert-secondary py-2 mb-3"></div>

                        <div id="v3-retry-repeat-box" class="alert alert-warning py-2 mb-3 d-none">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" name="include_already_retried" value="1" id="v3-retry-include-repeat">
                                <label class="form-check-label fw-semibold" for="v3-retry-include-repeat">
                                    Include <span id="v3-retry-already-cnt">0</span> recipient(s) that already used their 1-retry limit
                                </label>
                            </div>
                            <div id="v3-retry-repeat-confirm-wrap" class="d-none">
                                <label class="form-label fw-semibold mb-1">Confirm additional retry by typing <code>YES</code>:</label>
                                <input type="text" name="confirm_repeat_retry" id="v3-retry-confirm-repeat-input" class="form-control form-control-sm" placeholder="Type YES" autocomplete="off">
                            </div>
                        </div>

                        <div class="alert alert-info py-2 mb-0">
                            <i class="fa-solid fa-gauge me-1"></i>Eligible recipients enter the normal queue and respect all per-domain pacing intervals, warm-up caps, SES quotas, and duplicate-send checks.
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" id="v3-retry-submit-btn" class="btn btn-sm btn-primary fw-semibold" disabled>Confirm Retry Failed Emails</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Item 4: Resend to Non-Openers Modal (Preview Metrics, Recipient Selection, Differing Subject & Confirmation Screen) -->
<div class="modal fade" id="v3ResendNonOpenersModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl">
        <form method="POST" action="index.php?route=email_campaigns/analyticsResendNonOpeners" id="v3-resend-form">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="campaign_id" id="v3-resend-cid" value="">
            <input type="hidden" name="confirm_resend" id="v3-resend-confirm-input" value="0">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-info-emphasis"><i class="fa-solid fa-paper-plane me-2"></i>Resend to Non-Openers: <span id="v3-resend-cname"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body small">
                    <div id="v3-resend-loading" class="text-muted py-4 text-center">Loading non-openers eligibility &amp; suppression checks...</div>
                    <div id="v3-resend-error" class="alert alert-danger py-2 d-none"></div>

                    <div id="v3-resend-content" class="d-none">
                        <div class="alert alert-warning py-2 mb-3">
                            <i class="fa-solid fa-triangle-exclamation me-1"></i>
                            <strong>Accuracy Notice:</strong> <span id="v3-resend-mpp-warning">Apple Mail Privacy Protection (MPP) and corporate email scanners can make non-opener detection less accurate.</span>
                        </div>

                        <div id="v3-resend-step1">
                            <!-- 6 Required Preview Counters -->
                            <div class="row g-2 mb-3 text-center">
                                <div class="col-6 col-md-2">
                                    <div class="p-2 bg-light border rounded">
                                        <span class="text-muted d-block">Original</span>
                                        <strong class="fs-6" id="v3-rs-orig">0</strong>
                                    </div>
                                </div>
                                <div class="col-6 col-md-2">
                                    <div class="p-2 bg-light border rounded">
                                        <span class="text-muted d-block">Delivered</span>
                                        <strong class="fs-6 text-success" id="v3-rs-deliv">0</strong>
                                    </div>
                                </div>
                                <div class="col-6 col-md-2">
                                    <div class="p-2 bg-light border rounded">
                                        <span class="text-muted d-block">Opened</span>
                                        <strong class="fs-6 text-primary" id="v3-rs-open">0</strong>
                                    </div>
                                </div>
                                <div class="col-6 col-md-2">
                                    <div class="p-2 bg-light border rounded">
                                        <span class="text-muted d-block">Non-Openers</span>
                                        <strong class="fs-6 text-dark" id="v3-rs-nonopen">0</strong>
                                    </div>
                                </div>
                                <div class="col-6 col-md-2">
                                    <div class="p-2 bg-info-subtle border border-info-subtle rounded">
                                        <span class="text-muted d-block">Eligible</span>
                                        <strong class="fs-6 text-info-emphasis" id="v3-rs-elig">0</strong>
                                    </div>
                                </div>
                                <div class="col-6 col-md-2">
                                    <div class="p-2 bg-warning-subtle border border-warning-subtle rounded">
                                        <span class="text-muted d-block">Excluded</span>
                                        <strong class="fs-6 text-warning-emphasis" id="v3-rs-excl">0</strong>
                                    </div>
                                </div>
                            </div>

                            <div id="v3-rs-excl-detail" class="alert alert-secondary py-2 mb-3"></div>
                            <div id="v3-rs-deliv-tip" class="alert alert-info py-2 mb-3 d-none"></div>

                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold" for="v3-rs-new-subject">New Subject Line (required &amp; must differ from original) <span class="text-danger">*</span></label>
                                    <input type="text" name="new_subject" id="v3-rs-new-subject" class="form-control form-control-sm" placeholder="Enter a fresh subject line..." required>
                                    <div class="form-text">Original subject: <span class="fw-semibold" id="v3-rs-orig-subject"></span></div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold" for="v3-rs-new-name">New Draft Campaign Name</label>
                                    <input type="text" name="new_campaign_name" id="v3-rs-new-name" class="form-control form-control-sm" placeholder="Resend (Non-Openers): ...">
                                </div>
                            </div>

                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <h6 class="fw-bold mb-0">Select Eligible Recipients (<span id="v3-rs-selected-cnt">0</span> selected)</h6>
                                <div class="d-flex align-items-center gap-2">
                                    <input type="text" id="v3-rs-search" class="form-control form-control-sm" placeholder="Filter by email..." style="max-width: 210px;">
                                    <button type="button" class="btn btn-xs btn-outline-primary py-1 px-2" id="v3-rs-select-all">Select All</button>
                                    <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2" id="v3-rs-select-none">Clear</button>
                                </div>
                            </div>
                            <div class="table-responsive border rounded" style="max-height: 220px;">
                                <table class="table table-sm table-hover mb-0" style="font-size: 0.8rem;">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width: 34px;">Pick</th>
                                            <th>Email</th>
                                            <th>Contact Name</th>
                                        </tr>
                                    </thead>
                                    <tbody id="v3-rs-recip-body"></tbody>
                                </table>
                            </div>
                        </div>

                        <!-- Step 2: Explicit Confirmation Screen before creating Draft -->
                        <div id="v3-resend-step2" class="d-none">
                            <div class="alert alert-info py-2.5 mb-3">
                                <h6 class="fw-bold mb-1">Confirm Non-Opener Resend Draft</h6>
                                <p class="mb-1">Original campaign stays untouched. This creates a <strong>new Draft campaign</strong> (you review and launch it manually) with a snapshot list containing only the selected recipients:</p>
                                <ul class="mb-0 ps-3">
                                    <li>Selected Eligible Recipients: <strong id="v3-rs-conf-cnt">0</strong></li>
                                    <li>New Draft Name: <strong id="v3-rs-conf-name"></strong></li>
                                    <li>New Subject: <strong id="v3-rs-conf-subj"></strong> (differs from original)</li>
                                    <li>Queue Safety: Uses normal email queue &amp; cron scheduling, respecting AWS SES quotas, warm-up caps, Global Suppression, and pacing (zero inline bulk sending).</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="button" id="v3-rs-back-btn" class="btn btn-sm btn-outline-secondary d-none">Back to Edit</button>
                    <button type="button" id="v3-rs-review-btn" class="btn btn-sm btn-info fw-semibold text-white" disabled>Review &amp; Confirm Resend</button>
                    <button type="submit" id="v3-rs-submit-btn" class="btn btn-sm btn-primary fw-semibold d-none">Confirm &amp; Create Resend Draft</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Item 5: Save Openers / Clickers as Contact List Modal -->
<div class="modal fade" id="v3SaveListModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl">
        <form method="POST" action="index.php?route=email_campaigns/analyticsSaveEngagedList" id="v3-save-list-form">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="campaign_id" id="v3-sl-cid" value="">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-success"><i class="fa-solid fa-address-book me-2"></i>Save Openers / Clickers to Contact List: <span id="v3-sl-cname"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body small">
                    <div id="v3-sl-loading" class="text-muted py-4 text-center">Loading openers &amp; clickers breakdown...</div>
                    <div id="v3-sl-error" class="alert alert-danger py-2 d-none"></div>

                    <div id="v3-sl-content" class="d-none">
                        <!-- Audience Counts Before Saving -->
                        <div class="row g-2 mb-3 text-center">
                            <div class="col-6 col-md-2">
                                <div class="p-2 bg-light border rounded">
                                    <span class="text-muted d-block">Openers</span>
                                    <strong class="fs-6 text-primary" id="v3-sl-cnt-open">0</strong>
                                </div>
                            </div>
                            <div class="col-6 col-md-2">
                                <div class="p-2 bg-light border rounded">
                                    <span class="text-muted d-block">Clickers</span>
                                    <strong class="fs-6 text-info" id="v3-sl-cnt-click">0</strong>
                                </div>
                            </div>
                            <div class="col-6 col-md-2">
                                <div class="p-2 bg-light border rounded">
                                    <span class="text-muted d-block">Both (Union)</span>
                                    <strong class="fs-6 text-dark" id="v3-sl-cnt-both">0</strong>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="p-2 bg-success-subtle border border-success-subtle rounded">
                                    <span class="text-muted d-block">Eligible to Save</span>
                                    <strong class="fs-6 text-success" id="v3-sl-cnt-elig">0</strong>
                                </div>
                            </div>
                            <div class="col-12 col-md-3">
                                <div class="p-2 bg-warning-subtle border border-warning-subtle rounded">
                                    <span class="text-muted d-block">Safely Excluded</span>
                                    <strong class="fs-6 text-warning-emphasis" id="v3-sl-cnt-excl">0</strong>
                                </div>
                            </div>
                        </div>

                        <div id="v3-sl-excl-detail" class="alert alert-secondary py-2 mb-3"></div>

                        <div class="row g-3 mb-3 align-items-end">
                            <div class="col-md-5">
                                <label class="form-label fw-semibold d-block">Engagement Segment</label>
                                <div class="btn-group btn-group-sm w-100" role="group">
                                    <input type="radio" class="btn-check v3-sl-seg-radio" name="segment" id="v3-sl-seg-open" value="openers">
                                    <label class="btn btn-outline-primary" for="v3-sl-seg-open">Openers</label>
                                    <input type="radio" class="btn-check v3-sl-seg-radio" name="segment" id="v3-sl-seg-click" value="clickers">
                                    <label class="btn btn-outline-primary" for="v3-sl-seg-click">Clickers</label>
                                    <input type="radio" class="btn-check v3-sl-seg-radio" name="segment" id="v3-sl-seg-both" value="both" checked>
                                    <label class="btn btn-outline-primary" for="v3-sl-seg-both">Both (Openers &amp; Clickers)</label>
                                </div>
                            </div>
                            <div class="col-md-7">
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" name="exclude_bots" value="1" id="v3-sl-exclude-bots" checked>
                                    <label class="form-check-label fw-semibold" for="v3-sl-exclude-bots">
                                        Exclude likely bot opens &amp; clicks (security scanners / instant prefetches)
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-3 p-2.5 bg-light rounded border">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold d-block">Destination List</label>
                                <div class="form-check">
                                    <input class="form-check-input v3-sl-mode-radio" type="radio" name="target_mode" id="v3-sl-mode-new" value="new" checked>
                                    <label class="form-check-label fw-semibold" for="v3-sl-mode-new">Create New Contact List</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input v3-sl-mode-radio" type="radio" name="target_mode" id="v3-sl-mode-existing" value="existing">
                                    <label class="form-check-label fw-semibold" for="v3-sl-mode-existing">Add to Compatible Existing List</label>
                                </div>
                                <div class="form-text">Source category: <span class="badge bg-secondary-subtle text-dark" id="v3-sl-source-cat">marketing_optin</span></div>
                            </div>
                            <div class="col-md-8" id="v3-sl-new-wrap">
                                <label class="form-label fw-semibold" for="v3-sl-new-name">New Contact List Name <span class="text-danger">*</span></label>
                                <input type="text" name="new_list_name" id="v3-sl-new-name" class="form-control form-control-sm mb-2" placeholder="Engaged Contacts: ...">
                                <input type="text" name="new_list_description" id="v3-sl-new-desc" class="form-control form-control-sm" placeholder="Optional description...">
                            </div>
                            <div class="col-md-8 d-none" id="v3-sl-existing-wrap">
                                <label class="form-label fw-semibold" for="v3-sl-existing-select">Compatible Existing List (same isolation category, non-internal)</label>
                                <select name="existing_list_id" id="v3-sl-existing-select" class="form-select form-select-sm"></select>
                                <div class="form-text">Already-member contacts are automatically deduplicated.</div>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <h6 class="fw-bold mb-0">Select Contacts to Save (<span id="v3-sl-selected-cnt">0</span> selected)</h6>
                            <div class="d-flex align-items-center gap-2">
                                <input type="text" id="v3-sl-search" class="form-control form-control-sm" placeholder="Filter by email..." style="max-width: 210px;">
                                <button type="button" class="btn btn-xs btn-outline-success py-1 px-2" id="v3-sl-select-all">Select All</button>
                                <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2" id="v3-sl-select-none">Clear</button>
                            </div>
                        </div>
                        <div class="table-responsive border rounded" style="max-height: 220px;">
                            <table class="table table-sm table-hover mb-0" style="font-size: 0.8rem;">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 34px;">Pick</th>
                                        <th>Email</th>
                                        <th>Name</th>
                                        <th>Engagement</th>
                                    </tr>
                                </thead>
                                <tbody id="v3-sl-recip-body"></tbody>
                            </table>
                        </div>
                        <div class="alert alert-info py-2 mt-3 mb-0">
                            <i class="fa-solid fa-shield-check me-1"></i>Respects unsubscribes, complaints, hard bounces, Global Suppression, and category isolation rules. Saving a list never triggers automatic emails.
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" id="v3-sl-submit-btn" class="btn btn-sm btn-success fw-semibold" disabled>Save Selected Contacts to List</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Item 6: Duplicate Campaign Modal -->
<div class="modal fade" id="v3DuplicateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/analyticsDuplicateCampaign">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="campaign_id" id="v3-dup-cid" value="">
            <input type="hidden" name="return_to" value="analytics">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold text-primary"><i class="fa-solid fa-copy me-2"></i>Duplicate Campaign: <span id="v3-dup-cname"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body small">
                    <div id="v3-dup-loading" class="text-muted py-3 text-center">Loading campaign configuration...</div>
                    <div id="v3-dup-error" class="alert alert-danger py-2 d-none"></div>
                    <div id="v3-dup-content" class="d-none">
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="v3-dup-new-name">New Draft Campaign Name <span class="text-danger">*</span></label>
                            <input type="text" name="new_name" id="v3-dup-new-name" class="form-control form-control-sm" required maxlength="150">
                        </div>
                        <ul class="list-group list-group-flush border rounded mb-3">
                            <li class="list-group-item py-1.5 d-flex justify-content-between"><span class="text-muted">Subject</span><strong id="v3-dup-subj" class="text-truncate ms-2" style="max-width:260px;"></strong></li>
                            <li class="list-group-item py-1.5 d-flex justify-content-between"><span class="text-muted">Sender</span><strong id="v3-dup-sender"></strong></li>
                            <li class="list-group-item py-1.5 d-flex justify-content-between"><span class="text-muted">Audience</span><strong id="v3-dup-aud"></strong></li>
                            <li class="list-group-item py-1.5 d-flex justify-content-between"><span class="text-muted">Category &amp; Pacing</span><strong id="v3-dup-cat"></strong></li>
                        </ul>
                        <div class="alert alert-info py-2 mb-0">
                            <i class="fa-solid fa-shield-check me-1"></i>Creates a clean <strong>Draft</strong> copy with a new Campaign ID. Historical recipient rows, stats, queued items, and schedules are NOT copied. Redirects to the editor so you can review before launching.
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" id="v3-dup-submit-btn" class="btn btn-sm btn-primary fw-semibold" disabled>Create Draft Copy &amp; Edit</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.v3-open-action-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const act = this.getAttribute('data-action-type');
            const cid = this.getAttribute('data-campaign-id');
            const cname = this.getAttribute('data-campaign-name');
            const modalMap = { pause: 'v3PauseModal', resume: 'v3ResumeModal', cancel: 'v3CancelModal' };
            const mEl = document.getElementById(modalMap[act]);
            if (!mEl || !window.bootstrap) return;

            document.getElementById('v3-' + act + '-cid').value = cid;
            document.getElementById('v3-' + act + '-cname').textContent = cname;
            const cntEl = document.getElementById('v3-' + act + '-cnt');
            cntEl.textContent = 'Checking...';
            if (act === 'cancel') {
                const ti = document.getElementById('v3-cancel-typed');
                if (ti) ti.value = '';
            }
            new bootstrap.Modal(mEl).show();

            fetch('index.php?route=email_campaigns/analyticsActionPreview&campaign_id=' + encodeURIComponent(cid))
                .then(r => r.json())
                .then(res => {
                    if (res && res.success) {
                        cntEl.textContent = act === 'cancel'
                            ? String(res.unsent_recipient_count || 0)
                            : String(res.pending_queue_count || 0);
                    } else {
                        cntEl.textContent = '0';
                    }
                })
                .catch(function() { cntEl.textContent = '0'; });
        });
    });

    // Item 3: Retry Failed Preview & 1-Retry Secondary Confirmation
    const retryModalEl = document.getElementById('v3RetryFailedModal');
    const retryIncChk = document.getElementById('v3-retry-include-repeat');
    const retryConfirmWrap = document.getElementById('v3-retry-repeat-confirm-wrap');
    const retryConfirmInput = document.getElementById('v3-retry-confirm-repeat-input');
    const retrySubmitBtn = document.getElementById('v3-retry-submit-btn');
    let retryState = { cid: '', eligible: 0, canRetry: false };

    function updateRetrySubmitState() {
        if (!retrySubmitBtn) return;
        const repeatChecked = !!(retryIncChk && retryIncChk.checked);
        const repeatConfirmed = !repeatChecked || ((retryConfirmInput ? retryConfirmInput.value.trim().toUpperCase() : '') === 'YES');
        retrySubmitBtn.disabled = !(retryState.canRetry && retryState.eligible > 0 && repeatConfirmed);
    }

    function loadRetryPreview(cid, includeRepeat) {
        const loadEl = document.getElementById('v3-retry-loading');
        const errEl = document.getElementById('v3-retry-error');
        const contentEl = document.getElementById('v3-retry-content');
        if (loadEl) loadEl.classList.remove('d-none');
        if (errEl) errEl.classList.add('d-none');
        if (contentEl) contentEl.classList.add('d-none');
        if (retrySubmitBtn) retrySubmitBtn.disabled = true;

        const url = 'index.php?route=email_campaigns/analyticsRetryPreview&campaign_id='
            + encodeURIComponent(cid) + (includeRepeat ? '&include_already_retried=1' : '');

        fetch(url)
            .then(r => r.json())
            .then(res => {
                if (loadEl) loadEl.classList.add('d-none');
                if (!res || !res.success) {
                    if (errEl) {
                        errEl.textContent = (res && res.error) ? res.error : 'Unable to load failed recipients preview.';
                        errEl.classList.remove('d-none');
                    }
                    return;
                }
                if (contentEl) contentEl.classList.remove('d-none');

                retryState.eligible = Number(res.eligible_count || 0);
                retryState.canRetry = Boolean(res.can_retry);

                if (!res.can_retry && res.blocked_reason && errEl) {
                    errEl.textContent = res.blocked_reason;
                    errEl.classList.remove('d-none');
                }

                document.getElementById('v3-retry-eligible-cnt').textContent = String(res.eligible_count || 0);
                document.getElementById('v3-retry-total-cnt').textContent = String(res.total_failed || 0);
                document.getElementById('v3-retry-skipped-cnt').textContent = String(res.skipped_total || 0);

                const tbody = document.getElementById('v3-retry-reasons-body');
                tbody.textContent = '';
                const groups = Array.isArray(res.failure_reasons) ? res.failure_reasons : [];
                if (groups.length === 0) {
                    const tr = document.createElement('tr');
                    const td = document.createElement('td');
                    td.colSpan = 4;
                    td.className = 'text-center text-muted py-2';
                    td.textContent = 'No failed recipients found for this campaign.';
                    tr.appendChild(td);
                    tbody.appendChild(tr);
                } else {
                    groups.forEach(function(g) {
                        const tr = document.createElement('tr');
                        const tdR = document.createElement('td');
                        tdR.textContent = String(g.reason || 'Unknown failure reason');
                        const tdT = document.createElement('td');
                        tdT.className = 'text-end fw-semibold';
                        tdT.textContent = String(g.count || 0);
                        const tdE = document.createElement('td');
                        tdE.className = 'text-end text-primary fw-semibold';
                        tdE.textContent = String(g.eligible_count || 0);
                        const tdS = document.createElement('td');
                        tdS.className = 'text-end text-muted';
                        tdS.textContent = String(g.skipped_count || 0);
                        tr.append(tdR, tdT, tdE, tdS);
                        tbody.appendChild(tr);
                    });
                }

                const sk = res.skipped_breakdown || {};
                const parts = [];
                if (Number(sk.global_suppression || 0) > 0) parts.push('Global Suppression: ' + sk.global_suppression);
                if (Number(sk.hard_bounce || 0) > 0) parts.push('Hard Bounced: ' + sk.hard_bounce);
                if (Number(sk.complained || 0) > 0) parts.push('Complained: ' + sk.complained);
                if (Number(sk.already_retried || 0) > 0) parts.push('Already Retried Once: ' + sk.already_retried);
                if (Number(sk.already_queued_or_sent || 0) > 0) parts.push('Already Queued/Sent: ' + sk.already_queued_or_sent);
                if (Number(sk.cancelled || 0) > 0) parts.push('Cancelled: ' + sk.cancelled);
                const skipEl = document.getElementById('v3-retry-skip-details');
                skipEl.textContent = parts.length > 0
                    ? 'Skipped reasons: ' + parts.join(' | ')
                    : 'Skipped reasons: None (all failed recipients are eligible).';

                const repBox = document.getElementById('v3-retry-repeat-box');
                const alreadyCnt = Number(sk.already_retried || 0);
                if (alreadyCnt > 0 || includeRepeat) {
                    if (alreadyCnt > 0) {
                        document.getElementById('v3-retry-already-cnt').textContent = String(alreadyCnt);
                    }
                    repBox.classList.remove('d-none');
                } else {
                    repBox.classList.add('d-none');
                }

                updateRetrySubmitState();
            })
            .catch(function() {
                if (loadEl) loadEl.classList.add('d-none');
                if (errEl) {
                    errEl.textContent = 'Network error while loading retry preview.';
                    errEl.classList.remove('d-none');
                }
            });
    }

    document.querySelectorAll('.v3-open-retry-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const cid = this.getAttribute('data-campaign-id');
            const cname = this.getAttribute('data-campaign-name');
            if (!retryModalEl || !window.bootstrap) return;
            retryState = { cid: cid, eligible: 0, canRetry: false };
            document.getElementById('v3-retry-cid').value = cid;
            document.getElementById('v3-retry-cname').textContent = cname || '';
            if (retryIncChk) retryIncChk.checked = false;
            if (retryConfirmWrap) retryConfirmWrap.classList.add('d-none');
            if (retryConfirmInput) retryConfirmInput.value = '';
            new bootstrap.Modal(retryModalEl).show();
            loadRetryPreview(cid, false);
        });
    });

    if (retryIncChk) {
        retryIncChk.addEventListener('change', function() {
            const checked = Boolean(this.checked);
            if (retryConfirmWrap) retryConfirmWrap.classList.toggle('d-none', !checked);
            if (!checked && retryConfirmInput) retryConfirmInput.value = '';
            if (retryState.cid) loadRetryPreview(retryState.cid, checked);
            updateRetrySubmitState();
        });
    }
    if (retryConfirmInput) {
        retryConfirmInput.addEventListener('input', updateRetrySubmitState);
    }

    // Item 4: Resend to Non-Openers Modal Logic
    const resendModalEl = document.getElementById('v3ResendNonOpenersModal');
    const rsStep1 = document.getElementById('v3-resend-step1');
    const rsStep2 = document.getElementById('v3-resend-step2');
    const rsReviewBtn = document.getElementById('v3-rs-review-btn');
    const rsBackBtn = document.getElementById('v3-rs-back-btn');
    const rsSubmitBtn = document.getElementById('v3-rs-submit-btn');
    const rsNewSubj = document.getElementById('v3-rs-new-subject');
    const rsNewName = document.getElementById('v3-rs-new-name');
    const rsSearch = document.getElementById('v3-rs-search');
    const rsConfirmInput = document.getElementById('v3-resend-confirm-input');
    let rsState = { origSubject: '', canResend: false };

    function getCheckedResendCount() {
        return document.querySelectorAll('.v3-rs-recip-chk:checked').length;
    }

    function updateResendReviewState() {
        const selCnt = getCheckedResendCount();
        const cntEl = document.getElementById('v3-rs-selected-cnt');
        if (cntEl) cntEl.textContent = String(selCnt);

        const subj = rsNewSubj ? rsNewSubj.value.trim() : '';
        const diffSubj = subj !== '' && subj.toLowerCase() !== rsState.origSubject.trim().toLowerCase();
        if (rsReviewBtn) {
            rsReviewBtn.disabled = !(rsState.canResend && selCnt > 0 && diffSubj);
        }
    }

    function showResendStep(stepNum) {
        if (!rsStep1 || !rsStep2) return;
        const isStep2 = (stepNum === 2);
        rsStep1.classList.toggle('d-none', isStep2);
        rsStep2.classList.toggle('d-none', !isStep2);
        if (rsReviewBtn) rsReviewBtn.classList.toggle('d-none', isStep2);
        if (rsBackBtn) rsBackBtn.classList.toggle('d-none', !isStep2);
        if (rsSubmitBtn) rsSubmitBtn.classList.toggle('d-none', !isStep2);
        if (rsConfirmInput) rsConfirmInput.value = isStep2 ? '1' : '0';
    }

    document.querySelectorAll('.v3-open-resend-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const cid = this.getAttribute('data-campaign-id');
            const cname = this.getAttribute('data-campaign-name') || '';
            if (!resendModalEl || !window.bootstrap) return;

            rsState = { origSubject: '', canResend: false };
            document.getElementById('v3-resend-cid').value = cid;
            document.getElementById('v3-resend-cname').textContent = cname;
            if (rsNewSubj) rsNewSubj.value = '';
            if (rsNewName) rsNewName.value = 'Resend (Non-Openers): ' + cname;
            if (rsSearch) rsSearch.value = '';
            showResendStep(1);

            const loadEl = document.getElementById('v3-resend-loading');
            const errEl = document.getElementById('v3-resend-error');
            const contentEl = document.getElementById('v3-resend-content');
            if (loadEl) loadEl.classList.remove('d-none');
            if (errEl) errEl.classList.add('d-none');
            if (contentEl) contentEl.classList.add('d-none');
            if (rsReviewBtn) rsReviewBtn.disabled = true;

            new bootstrap.Modal(resendModalEl).show();

            fetch('index.php?route=email_campaigns/analyticsResendNonOpenersPreview&campaign_id=' + encodeURIComponent(cid))
                .then(r => r.json())
                .then(res => {
                    if (loadEl) loadEl.classList.add('d-none');
                    if (!res || !res.success) {
                        if (errEl) {
                            errEl.textContent = (res && res.error) ? res.error : 'Unable to load non-openers preview.';
                            errEl.classList.remove('d-none');
                        }
                        return;
                    }
                    if (contentEl) contentEl.classList.remove('d-none');

                    rsState.origSubject = String(res.original_subject || '');
                    rsState.canResend = Boolean(res.can_resend);

                    if (!res.can_resend && res.blocked_reason && errEl) {
                        errEl.textContent = res.blocked_reason;
                        errEl.classList.remove('d-none');
                    }

                    document.getElementById('v3-rs-orig').textContent = String(res.total_original_recipients || 0);
                    document.getElementById('v3-rs-deliv').textContent = String(res.total_delivered || 0);
                    document.getElementById('v3-rs-open').textContent = String(res.total_opened || 0);
                    document.getElementById('v3-rs-nonopen').textContent = String(res.total_non_openers || 0);
                    document.getElementById('v3-rs-elig').textContent = String(res.total_eligible || 0);
                    document.getElementById('v3-rs-excl').textContent = String(res.total_excluded || 0);
                    document.getElementById('v3-rs-orig-subject').textContent = rsState.origSubject || '(none)';

                    const eb = res.excluded_breakdown || {};
                    const eParts = [];
                    if (Number(eb.already_resent || 0) > 0) eParts.push('Already Resent: ' + eb.already_resent);
                    if (Number(eb.unsubscribed || 0) > 0) eParts.push('Unsubscribed: ' + eb.unsubscribed);
                    if (Number(eb.complained || 0) > 0) eParts.push('Complained: ' + eb.complained);
                    if (Number(eb.hard_bounced || 0) > 0) eParts.push('Hard-Bounced: ' + eb.hard_bounced);
                    if (Number(eb.global_suppression || 0) > 0) eParts.push('Global Suppression: ' + eb.global_suppression);
                    if (Number(eb.likely_bot_open || 0) > 0) eParts.push('Likely Bot Open: ' + eb.likely_bot_open);
                    document.getElementById('v3-rs-excl-detail').textContent = eParts.length > 0
                        ? 'Excluded non-openers breakdown: ' + eParts.join(' | ')
                        : 'Excluded non-openers breakdown: None.';

                    const tipEl = document.getElementById('v3-rs-deliv-tip');
                    if (Number(res.total_delivered || 0) === 0 && Number(res.not_delivered_sent_only || 0) > 0) {
                        tipEl.textContent = 'Note: ' + res.not_delivered_sent_only + ' sent email(s) are awaiting confirmed Delivery telemetry; only confirmed delivered non-openers are eligible.';
                        tipEl.classList.remove('d-none');
                    } else {
                        tipEl.classList.add('d-none');
                    }

                    const tbody = document.getElementById('v3-rs-recip-body');
                    tbody.textContent = '';
                    const recips = Array.isArray(res.eligible_recipients) ? res.eligible_recipients : [];
                    if (recips.length === 0) {
                        const tr = document.createElement('tr');
                        const td = document.createElement('td');
                        td.colSpan = 3;
                        td.className = 'text-center text-muted py-3';
                        td.textContent = 'No eligible non-openers available for resend.';
                        tr.appendChild(td);
                        tbody.appendChild(tr);
                    } else {
                        recips.forEach(function(rec) {
                            const tr = document.createElement('tr');
                            tr.setAttribute('data-email', String(rec.email || '').toLowerCase());
                            const tdC = document.createElement('td');
                            const chk = document.createElement('input');
                            chk.type = 'checkbox';
                            chk.name = 'selected_recipient_ids[]';
                            chk.value = String(rec.recipient_id);
                            chk.className = 'form-check-input v3-rs-recip-chk';
                            chk.checked = true;
                            chk.addEventListener('change', updateResendReviewState);
                            tdC.appendChild(chk);

                            const tdE = document.createElement('td');
                            tdE.className = 'font-monospace';
                            tdE.textContent = String(rec.email || '');

                            const tdN = document.createElement('td');
                            tdN.textContent = (String(rec.first_name || '') + ' ' + String(rec.last_name || '')).trim() || '—';

                            tr.append(tdC, tdE, tdN);
                            tbody.appendChild(tr);
                        });
                    }
                    updateResendReviewState();
                })
                .catch(function() {
                    if (loadEl) loadEl.classList.add('d-none');
                    if (errEl) {
                        errEl.textContent = 'Network error while loading non-openers preview.';
                        errEl.classList.remove('d-none');
                    }
                });
        });
    });

    if (rsNewSubj) rsNewSubj.addEventListener('input', updateResendReviewState);
    if (rsSearch) {
        rsSearch.addEventListener('input', function() {
            const q = this.value.trim().toLowerCase();
            document.querySelectorAll('#v3-rs-recip-body tr[data-email]').forEach(function(tr) {
                const em = tr.getAttribute('data-email') || '';
                tr.style.display = (q === '' || em.indexOf(q) !== -1) ? '' : 'none';
            });
        });
    }
    const rsSelAll = document.getElementById('v3-rs-select-all');
    const rsSelNone = document.getElementById('v3-rs-select-none');
    if (rsSelAll) {
        rsSelAll.addEventListener('click', function() {
            document.querySelectorAll('.v3-rs-recip-chk').forEach(function(c) { c.checked = true; });
            updateResendReviewState();
        });
    }
    if (rsSelNone) {
        rsSelNone.addEventListener('click', function() {
            document.querySelectorAll('.v3-rs-recip-chk').forEach(function(c) { c.checked = false; });
            updateResendReviewState();
        });
    }
    if (rsReviewBtn) {
        rsReviewBtn.addEventListener('click', function() {
            const errEl = document.getElementById('v3-resend-error');
            const subj = rsNewSubj ? rsNewSubj.value.trim() : '';
            if (subj === '' || subj.toLowerCase() === rsState.origSubject.trim().toLowerCase()) {
                if (errEl) {
                    errEl.textContent = 'Please provide a new subject line that differs from the original campaign subject.';
                    errEl.classList.remove('d-none');
                }
                return;
            }
            if (errEl) errEl.classList.add('d-none');
            document.getElementById('v3-rs-conf-cnt').textContent = String(getCheckedResendCount());
            document.getElementById('v3-rs-conf-name').textContent = rsNewName ? rsNewName.value.trim() : '';
            document.getElementById('v3-rs-conf-subj').textContent = subj;
            showResendStep(2);
        });
    }
    if (rsBackBtn) {
        rsBackBtn.addEventListener('click', function() { showResendStep(1); });
    }

    // Item 5: Save Openers / Clickers to Contact List Modal Logic
    const slModalEl = document.getElementById('v3SaveListModal');
    const slSubmitBtn = document.getElementById('v3-sl-submit-btn');
    const slExcludeBots = document.getElementById('v3-sl-exclude-bots');
    const slNewWrap = document.getElementById('v3-sl-new-wrap');
    const slExistingWrap = document.getElementById('v3-sl-existing-wrap');
    const slNewName = document.getElementById('v3-sl-new-name');
    const slExistingSelect = document.getElementById('v3-sl-existing-select');
    const slSearch = document.getElementById('v3-sl-search');
    let slState = { cid: '', compatible: true };

    function getSlSegment() {
        const chk = document.querySelector('.v3-sl-seg-radio:checked');
        return chk ? chk.value : 'both';
    }

    function getSlMode() {
        const chk = document.querySelector('.v3-sl-mode-radio:checked');
        return chk ? chk.value : 'new';
    }

    function updateSlSubmitState() {
        const selCnt = document.querySelectorAll('.v3-sl-recip-chk:checked').length;
        const cntEl = document.getElementById('v3-sl-selected-cnt');
        if (cntEl) cntEl.textContent = String(selCnt);

        const mode = getSlMode();
        const targetOk = mode === 'new'
            ? !!(slNewName && slNewName.value.trim() !== '')
            : !!(slExistingSelect && slExistingSelect.value !== '' && slState.compatible);
        if (slSubmitBtn) {
            slSubmitBtn.disabled = !(selCnt > 0 && targetOk);
        }
    }

    function loadSaveListPreview() {
        if (!slState.cid) return;
        const loadEl = document.getElementById('v3-sl-loading');
        const errEl = document.getElementById('v3-sl-error');
        const contentEl = document.getElementById('v3-sl-content');
        if (loadEl) loadEl.classList.remove('d-none');
        if (errEl) errEl.classList.add('d-none');
        if (contentEl) contentEl.classList.add('d-none');
        if (slSubmitBtn) slSubmitBtn.disabled = true;

        const seg = getSlSegment();
        const exBots = (slExcludeBots && !slExcludeBots.checked) ? '0' : '1';
        const exListId = (getSlMode() === 'existing' && slExistingSelect && slExistingSelect.value) ? slExistingSelect.value : '';

        const url = 'index.php?route=email_campaigns/analyticsSaveListPreview'
            + '&campaign_id=' + encodeURIComponent(slState.cid)
            + '&segment=' + encodeURIComponent(seg)
            + '&exclude_bots=' + encodeURIComponent(exBots)
            + (exListId ? '&existing_list_id=' + encodeURIComponent(exListId) : '');

        fetch(url)
            .then(r => r.json())
            .then(res => {
                if (loadEl) loadEl.classList.add('d-none');
                if (!res || !res.success) {
                    if (errEl) {
                        errEl.textContent = (res && res.error) ? res.error : 'Unable to load engaged contacts preview.';
                        errEl.classList.remove('d-none');
                    }
                    return;
                }
                if (contentEl) contentEl.classList.remove('d-none');
                slState.compatible = Boolean(res.target_list_compatible !== false);

                if (!slState.compatible && res.target_list_error && errEl) {
                    errEl.textContent = res.target_list_error;
                    errEl.classList.remove('d-none');
                }

                const useHuman = Boolean(res.exclude_bots);
                document.getElementById('v3-sl-cnt-open').textContent = String(useHuman ? (res.total_openers_human || 0) : (res.total_openers_raw || 0));
                document.getElementById('v3-sl-cnt-click').textContent = String(useHuman ? (res.total_clickers_human || 0) : (res.total_clickers_raw || 0));
                document.getElementById('v3-sl-cnt-both').textContent = String(useHuman ? (res.total_both_human || 0) : (res.total_both_raw || 0));
                document.getElementById('v3-sl-cnt-elig').textContent = String(res.eligible_count || 0);
                document.getElementById('v3-sl-cnt-excl').textContent = String(res.excluded_total || 0);
                document.getElementById('v3-sl-source-cat').textContent = String(res.source_category || 'marketing_optin');

                const ec = res.excluded_counts || {};
                const parts = [];
                if (Number(ec.likely_bot_excluded || 0) > 0) parts.push('Bot-only Filtered: ' + ec.likely_bot_excluded);
                if (Number(ec.unsubscribed || 0) > 0) parts.push('Unsubscribed: ' + ec.unsubscribed);
                if (Number(ec.complained || 0) > 0) parts.push('Complained: ' + ec.complained);
                if (Number(ec.hard_bounced || 0) > 0) parts.push('Hard-Bounced: ' + ec.hard_bounced);
                if (Number(ec.global_suppression || 0) > 0) parts.push('Global Suppression: ' + ec.global_suppression);
                if (Number(ec.category_isolation || 0) > 0) parts.push('Category Isolation: ' + ec.category_isolation);
                if (Number(ec.already_in_target_list || 0) > 0) parts.push('Already in List: ' + ec.already_in_target_list);
                if (Number(ec.duplicate_contact || 0) > 0) parts.push('Duplicates Removed: ' + ec.duplicate_contact);
                if (Number(ec.missing_contact || 0) > 0) parts.push('Missing Contact Record: ' + ec.missing_contact);
                document.getElementById('v3-sl-excl-detail').textContent = parts.length > 0
                    ? 'Exclusions applied: ' + parts.join(' | ')
                    : 'Exclusions applied: None.';

                if (slExistingSelect) {
                    const prevVal = exListId || slExistingSelect.value;
                    slExistingSelect.textContent = '';
                    const defOpt = document.createElement('option');
                    defOpt.value = '';
                    defOpt.textContent = '-- Select compatible list --';
                    slExistingSelect.appendChild(defOpt);
                    const lists = Array.isArray(res.compatible_existing_lists) ? res.compatible_existing_lists : [];
                    lists.forEach(function(lst) {
                        const opt = document.createElement('option');
                        opt.value = String(lst.list_id);
                        opt.textContent = String(lst.name) + ' (' + String(lst.total_contacts || 0) + ' contacts)';
                        if (prevVal && String(lst.list_id) === String(prevVal)) {
                            opt.selected = true;
                        }
                        slExistingSelect.appendChild(opt);
                    });
                }

                const tbody = document.getElementById('v3-sl-recip-body');
                tbody.textContent = '';
                const contacts = Array.isArray(res.eligible_contacts) ? res.eligible_contacts : [];
                if (contacts.length === 0) {
                    const tr = document.createElement('tr');
                    const td = document.createElement('td');
                    td.colSpan = 4;
                    td.className = 'text-center text-muted py-3';
                    td.textContent = 'No eligible contacts match this filter.';
                    tr.appendChild(td);
                    tbody.appendChild(tr);
                } else {
                    contacts.forEach(function(c) {
                        const tr = document.createElement('tr');
                        tr.setAttribute('data-email', String(c.email || '').toLowerCase());
                        const tdC = document.createElement('td');
                        const chk = document.createElement('input');
                        chk.type = 'checkbox';
                        chk.name = 'selected_contact_ids[]';
                        chk.value = String(c.contact_id);
                        chk.className = 'form-check-input v3-sl-recip-chk';
                        chk.checked = true;
                        chk.addEventListener('change', updateSlSubmitState);
                        tdC.appendChild(chk);

                        const tdE = document.createElement('td');
                        tdE.className = 'font-monospace';
                        tdE.textContent = String(c.email || '');

                        const tdN = document.createElement('td');
                        tdN.textContent = (String(c.first_name || '') + ' ' + String(c.last_name || '')).trim() || '—';

                        const tdEng = document.createElement('td');
                        tdEng.textContent = String(c.engagement_type || 'Engaged');

                        tr.append(tdC, tdE, tdN, tdEng);
                        tbody.appendChild(tr);
                    });
                }
                updateSlSubmitState();
            })
            .catch(function() {
                if (loadEl) loadEl.classList.add('d-none');
                if (errEl) {
                    errEl.textContent = 'Network error while loading engaged contacts.';
                    errEl.classList.remove('d-none');
                }
            });
    }

    document.querySelectorAll('.v3-open-save-list-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const cid = this.getAttribute('data-campaign-id');
            const cname = this.getAttribute('data-campaign-name') || '';
            if (!slModalEl || !window.bootstrap) return;
            slState = { cid: cid, compatible: true };
            document.getElementById('v3-sl-cid').value = cid;
            document.getElementById('v3-sl-cname').textContent = cname;
            const segBoth = document.getElementById('v3-sl-seg-both');
            if (segBoth) segBoth.checked = true;
            if (slExcludeBots) slExcludeBots.checked = true;
            const modeNew = document.getElementById('v3-sl-mode-new');
            if (modeNew) modeNew.checked = true;
            if (slNewWrap) slNewWrap.classList.remove('d-none');
            if (slExistingWrap) slExistingWrap.classList.add('d-none');
            if (slNewName) slNewName.value = 'Engaged List: ' + cname;
            if (slSearch) slSearch.value = '';
            new bootstrap.Modal(slModalEl).show();
            loadSaveListPreview();
        });
    });

    document.querySelectorAll('.v3-sl-seg-radio').forEach(function(r) {
        r.addEventListener('change', loadSaveListPreview);
    });
    if (slExcludeBots) {
        slExcludeBots.addEventListener('change', loadSaveListPreview);
    }
    document.querySelectorAll('.v3-sl-mode-radio').forEach(function(r) {
        r.addEventListener('change', function() {
            const isExist = (getSlMode() === 'existing');
            if (slNewWrap) slNewWrap.classList.toggle('d-none', isExist);
            if (slExistingWrap) slExistingWrap.classList.toggle('d-none', !isExist);
            loadSaveListPreview();
        });
    });
    if (slExistingSelect) slExistingSelect.addEventListener('change', loadSaveListPreview);
    if (slNewName) slNewName.addEventListener('input', updateSlSubmitState);
    if (slSearch) {
        slSearch.addEventListener('input', function() {
            const q = this.value.trim().toLowerCase();
            document.querySelectorAll('#v3-sl-recip-body tr[data-email]').forEach(function(tr) {
                const em = tr.getAttribute('data-email') || '';
                tr.style.display = (q === '' || em.indexOf(q) !== -1) ? '' : 'none';
            });
        });
    }
    const slSelAll = document.getElementById('v3-sl-select-all');
    const slSelNone = document.getElementById('v3-sl-select-none');
    if (slSelAll) {
        slSelAll.addEventListener('click', function() {
            document.querySelectorAll('.v3-sl-recip-chk').forEach(function(c) { c.checked = true; });
            updateSlSubmitState();
        });
    }
    if (slSelNone) {
        slSelNone.addEventListener('click', function() {
            document.querySelectorAll('.v3-sl-recip-chk').forEach(function(c) { c.checked = false; });
            updateSlSubmitState();
        });
    }

    // Item 6: Duplicate Campaign Modal Logic
    const dupModalEl = document.getElementById('v3DuplicateModal');
    const dupSubmitBtn = document.getElementById('v3-dup-submit-btn');
    const dupNewNameInput = document.getElementById('v3-dup-new-name');
    document.querySelectorAll('.v3-open-dup-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const cid = this.getAttribute('data-campaign-id');
            const cname = this.getAttribute('data-campaign-name') || '';
            if (!dupModalEl || !window.bootstrap) return;

            document.getElementById('v3-dup-cid').value = cid;
            document.getElementById('v3-dup-cname').textContent = cname;
            const loadEl = document.getElementById('v3-dup-loading');
            const errEl = document.getElementById('v3-dup-error');
            const contentEl = document.getElementById('v3-dup-content');
            if (loadEl) loadEl.classList.remove('d-none');
            if (errEl) errEl.classList.add('d-none');
            if (contentEl) contentEl.classList.add('d-none');
            if (dupSubmitBtn) dupSubmitBtn.disabled = true;

            new bootstrap.Modal(dupModalEl).show();

            fetch('index.php?route=email_campaigns/analyticsDuplicatePreview&campaign_id=' + encodeURIComponent(cid))
                .then(r => r.json())
                .then(res => {
                    if (loadEl) loadEl.classList.add('d-none');
                    if (!res || !res.success) {
                        if (errEl) {
                            errEl.textContent = (res && res.error) ? res.error : 'Unable to load duplicate preview.';
                            errEl.classList.remove('d-none');
                        }
                        return;
                    }
                    if (contentEl) contentEl.classList.remove('d-none');
                    if (dupNewNameInput) dupNewNameInput.value = String(res.suggested_name || (cname + ' Copy'));
                    document.getElementById('v3-dup-subj').textContent = String(res.subject_a || '(none)');
                    document.getElementById('v3-dup-sender').textContent = String((res.from_name || '') + ' <' + (res.from_email || '') + '>');
                    document.getElementById('v3-dup-aud').textContent = String(res.audience_label || 'None');
                    document.getElementById('v3-dup-cat').textContent = String(res.campaign_category || 'marketing_optin')
                        + ' • ' + String(res.send_interval_seconds || 120) + 's pacing'
                        + (res.use_domain_rotation ? ' • Pool Rotation' : '');
                    if (dupSubmitBtn) dupSubmitBtn.disabled = false;
                })
                .catch(function() {
                    if (loadEl) loadEl.classList.add('d-none');
                    if (errEl) {
                        errEl.textContent = 'Network error while loading campaign details.';
                        errEl.classList.remove('d-none');
                    }
                });
        });
    });

    // 4. Unique vs Total toggle
    document.querySelectorAll('.v2-metric-mode-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            const mode = this.getAttribute('data-mode');
            document.querySelectorAll('.v2-metric-mode-btn').forEach(function(b) {
                b.className = (b.getAttribute('data-mode') === mode)
                    ? 'btn btn-primary active v2-metric-mode-btn'
                    : 'btn btn-outline-primary v2-metric-mode-btn';
            });
            const oTitle = document.getElementById('v2-opens-title');
            const cTitle = document.getElementById('v2-clicks-title');
            const oVal = document.getElementById('v2-opens-val');
            const cVal = document.getElementById('v2-clicks-val');
            const oSub = document.getElementById('v2-opens-sub');
            const cSub = document.getElementById('v2-clicks-sub');
            if (oTitle) oTitle.textContent = mode === 'total' ? 'Total Opens' : 'Unique Opens';
            if (cTitle) cTitle.textContent = mode === 'total' ? 'Total Clicks' : 'Unique Clicks';
            if (oVal) oVal.textContent = oVal.getAttribute('data-' + mode) || oVal.textContent;
            if (cVal) cVal.textContent = cVal.getAttribute('data-' + mode) || cVal.textContent;
            if (oSub) oSub.textContent = oSub.getAttribute('data-' + mode) || oSub.textContent;
            if (cSub) cSub.textContent = cSub.getAttribute('data-' + mode) || cSub.textContent;
        });
    });

    // 11. Auto-refresh every 30s when status is Sending/Queued
    const refSecEl = document.getElementById('v2-refresh-sec');
    const pauseChk = document.getElementById('v2-pause-refresh');
    if (refSecEl) {
        let sec = 30;
        setInterval(function() {
            if (pauseChk && pauseChk.checked) return;
            sec--;
            if (sec <= 0) {
                window.location.reload();
                return;
            }
            refSecEl.textContent = String(sec);
        }, 1000);
    }
});
</script>
