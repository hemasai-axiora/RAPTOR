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
                <?php $cStat = strtolower((string)($details['status'] ?? '')); ?>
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
        <div class="btn-group btn-group-sm no-print">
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
