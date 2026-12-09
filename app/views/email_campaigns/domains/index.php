<?php
// Raptor CRM - Sending Domains & DNS Authentication Overview
?>
<div class="container-fluid px-0">
    <!-- Header & Subnav -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold mb-1"><i class="fa-solid fa-shield-halved text-primary me-2"></i>Sending Domains & DNS Authentication</h3>
            <p class="text-secondary small mb-0">Configure dedicated sending subdomains with SPF, 2048-bit DKIM, DMARC, and MX routing to maximize inbox placement.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="index.php?route=email_campaigns/deliverabilityGuidance" class="btn btn-outline-info btn-sm">
                <i class="fa-solid fa-graduation-cap me-1"></i>Reputation & Postmaster Guide
            </a>
            <a href="index.php?route=email_campaigns/healthReport" class="btn btn-outline-secondary btn-sm">
                <i class="fa-solid fa-heart-pulse me-1"></i>Health Report
            </a>
            <button type="button" class="btn btn-primary btn-sm px-3" data-bs-toggle="modal" data-bs-target="#addDomainModal">
                <i class="fa-solid fa-plus me-1"></i>Add Sending Domain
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
            <a class="nav-link fw-medium" href="index.php?route=email_campaigns/analytics">
                <i class="fa-solid fa-chart-pie me-1"></i>Analytics
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link active fw-medium" href="index.php?route=email_campaigns/domains">
                <i class="fa-solid fa-shield-halved me-1"></i>Domains & DNS
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium" href="index.php?route=email_campaigns/deliverabilityGuidance">
                <i class="fa-solid fa-book-bookmark me-1"></i>Deliverability Guidance
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium" href="index.php?route=email_campaigns/healthReport">
                <i class="fa-solid fa-heart-pulse me-1"></i>Daily Health Report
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
                <i class="fa-solid fa-list me-1"></i>Lists
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link fw-medium text-danger" href="index.php?route=email_campaigns/suppressions">
                <i class="fa-solid fa-ban me-1"></i>Global Suppression
            </a>
        </li>
    </ul>

    <!-- Domain Best Practices Banner -->
    <div class="alert alert-info border-0 shadow-sm mb-4">
        <div class="d-flex align-items-start gap-3">
            <i class="fa-solid fa-circle-info fa-lg mt-1 text-info"></i>
            <div class="small">
                <strong>Deliverability Best Practice: Dedicated Subdomain Isolation</strong><br>
                Never send bulk marketing campaigns from your naked apex domain (e.g. <code>company.com</code>). 
                Always use a dedicated subdomain (such as <code>mail.company.com</code> or <code>marketing.company.com</code>). 
                This protects your critical corporate communication reputation from marketing spam traps and rate throttles.
            </div>
        </div>
    </div>

    <!-- AWS SES Quota & Category Pacing Control Card -->
    <?php if (!empty($ses_quota)): ?>
        <?php
            $qSent = (int)($ses_quota->sent_last_24_hours ?? 0);
            $qMax  = max(1, (int)($ses_quota->max_24_hour_send ?? 50000));
            $qPct  = min(100, round(($qSent / $qMax) * 100, 1));
        ?>
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-primary"><i class="fa-brands fa-aws me-2"></i>AWS SES Account Quota &amp; Category Scheduling Controls (<?php echo htmlspecialchars($ses_quota->region ?? 'us-east-1'); ?>)</h6>
                <span class="badge bg-info-subtle text-info border"><?php echo number_format($qSent); ?> / <?php echo number_format($qMax); ?> (<?php echo $qPct; ?>% 24h used) &bull; Max <?php echo htmlspecialchars((string)($ses_quota->max_send_rate ?? 14)); ?>/sec</span>
            </div>
            <div class="card-body py-3">
                <form method="POST" action="index.php?route=email_campaigns/sesQuotaSave" class="row g-2 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold mb-1">Daily SES Quota</label>
                        <input type="number" name="max_24_hour_send" min="200" class="form-control form-control-sm font-monospace" value="<?php echo (int)$qMax; ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">Max Rate (emails/sec)</label>
                        <input type="number" step="0.5" min="1" name="max_send_rate" class="form-control form-control-sm font-monospace" value="<?php echo htmlspecialchars((string)($ses_quota->max_send_rate ?? 14)); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold mb-1">Opt-In Min Gap / Domain (sec)</label>
                        <input type="number" name="per_domain_min_interval_optin" min="5" class="form-control form-control-sm font-monospace" value="<?php echo (int)($ses_quota->per_domain_min_interval_optin ?? 15); ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold mb-1">Cold B2B Min Gap / Domain (sec)</label>
                        <input type="number" name="per_domain_min_interval_outreach" min="60" class="form-control form-control-sm font-monospace" value="<?php echo (int)($ses_quota->per_domain_min_interval_outreach ?? 120); ?>">
                    </div>
                    <div class="col-md-1">
                        <button type="submit" class="btn btn-primary btn-sm w-100" title="Save Quota & Pacing"><i class="fa-solid fa-save"></i></button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- Sending Domains Table -->
    <div class="card border-0 shadow-sm rounded-3">
        <div class="card-header bg-transparent border-bottom py-3 d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0 fw-semibold">Configured Sending Subdomains</h5>
            <span class="badge bg-secondary rounded-pill"><?php echo count($domains); ?> Domains</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th style="min-width: 200px;">Domain Name</th>
                        <th>Category / Config Set</th>
                        <th class="text-center">SPF</th>
                        <th class="text-center">DKIM (2048-bit)</th>
                        <th class="text-center">DMARC</th>
                        <th class="text-center">MX / MAIL FROM</th>
                        <th>Reputation &amp; DNS</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($domains)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-5 text-secondary">
                                <i class="fa-solid fa-globe fa-3x mb-3 text-secondary opacity-50"></i>
                                <p class="mb-2 fw-medium">No sending domains configured yet.</p>
                                <p class="small text-muted mb-3">Add your dedicated email marketing subdomain (e.g., <code>mail.company.com</code>) to generate 2048-bit DKIM keys and DNS records.</p>
                                <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addDomainModal">
                                    <i class="fa-solid fa-plus me-1"></i>Add Sending Domain
                                </button>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php
                            $senderCountsByDomain = [];
                            foreach (($sender_pool ?? []) as $spRow) {
                                $dKey = strtolower(trim((string)($spRow->domain_name ?? '')));
                                if ($dKey === '' && strrchr((string)($spRow->from_email ?? ''), '@') !== false) {
                                    $dKey = strtolower(trim((string)substr(strrchr((string)$spRow->from_email, '@'), 1)));
                                }
                                if ($dKey !== '') {
                                    $senderCountsByDomain[$dKey] = ($senderCountsByDomain[$dKey] ?? 0) + 1;
                                }
                            }
                        ?>
                        <?php foreach ($domains as $d): ?>
                            <?php 
                                $isAllValid = ($d->spf_status === 'valid' && $d->dkim_status === 'valid' && $d->dmarc_status === 'valid');
                                $statusBadge = $isAllValid 
                                    ? '<span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1"><i class="fa-solid fa-check-circle me-1"></i>Fully Verified</span>'
                                    : '<span class="badge bg-warning-subtle text-warning border border-warning-subtle px-2 py-1"><i class="fa-solid fa-triangle-exclamation me-1"></i>Action Needed</span>';
                                $domKeyLower = strtolower(trim((string)$d->domain_name));
                                $domMailCount = $senderCountsByDomain[$domKeyLower] ?? 0;
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-bold">
                                        <a href="index.php?route=email_campaigns/domainShow&id=<?php echo $d->domain_id; ?>" class="text-decoration-none">
                                            <?php echo htmlspecialchars($d->domain_name); ?>
                                        </a>
                                        <?php if (!empty($d->is_default)): ?>
                                            <span class="badge bg-primary-subtle text-primary ms-1" style="font-size:10px;">DEFAULT</span>
                                        <?php endif; ?>
                                    </div>
                                    <small class="text-muted">Selector: <code><?php echo htmlspecialchars($d->dkim_selector ?: 'raptor'); ?></code></small>
                                    <span class="badge bg-secondary-subtle text-secondary ms-1" style="font-size:10px;"><?php echo $domMailCount; ?> mail(s)</span>
                                </td>
                                <td>
                                    <?php $catScope = $d->category_scope ?? 'marketing_optin'; ?>
                                    <span class="badge bg-info-subtle text-info border"><?php echo htmlspecialchars($catScope); ?></span>
                                    <?php if (!empty($d->ses_configuration_set)): ?>
                                        <div class="small text-muted font-monospace mt-1" style="font-size:0.72rem;"><?php echo htmlspecialchars($d->ses_configuration_set); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($d->spf_status === 'valid'): ?>
                                        <span class="badge bg-success"><i class="fa-solid fa-check"></i> Valid</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary"><?php echo ucfirst($d->spf_status ?? 'unverified'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($d->dkim_status === 'valid'): ?>
                                        <span class="badge bg-success"><i class="fa-solid fa-check"></i> Valid</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary"><?php echo ucfirst($d->dkim_status ?? 'unverified'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($d->dmarc_status === 'valid'): ?>
                                        <span class="badge bg-success"><i class="fa-solid fa-check"></i> Valid</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary"><?php echo ucfirst($d->dmarc_status ?? 'unverified'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($d->mx_status === 'valid'): ?>
                                        <span class="badge bg-success"><i class="fa-solid fa-check"></i> Valid</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary"><?php echo ucfirst($d->mx_status ?? 'unverified'); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($d->custom_mail_from_domain)): ?>
                                        <div class="small text-muted font-monospace mt-1" style="font-size:0.7rem;" title="Custom MAIL FROM: <?php echo htmlspecialchars($d->custom_mail_from_status ?? 'unverified'); ?>">
                                            <?php echo htmlspecialchars($d->custom_mail_from_domain); ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo $statusBadge; ?>
                                    <?php if (($d->reputation_status ?? 'healthy') === 'quarantined'): ?>
                                        <div class="mt-1">
                                            <span class="badge bg-danger"><i class="fa-solid fa-ban me-1"></i>QUARANTINED</span>
                                            <?php if (!empty($d->quarantine_reason)): ?>
                                                <div class="text-danger" style="font-size:0.7rem;"><?php echo htmlspecialchars($d->quarantine_reason); ?></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="mt-1"><span class="badge bg-success-subtle text-success border" style="font-size:0.7rem;">Reputation Healthy</span></div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <div class="btn-group btn-group-sm">
                                        <button type="button" class="btn btn-outline-primary" title="Add Sender Mail(s) to this Domain" onclick="openAddPoolSenderForDomain('<?php echo htmlspecialchars($d->domain_name, ENT_QUOTES); ?>')">
                                            <i class="fa-solid fa-envelope-circle-check me-1"></i>+ Mail
                                        </button>
                                        <button type="button" class="btn btn-outline-secondary" title="Configure Governance" onclick="openDomainGovernanceModal(<?php echo (int)$d->domain_id; ?>, '<?php echo htmlspecialchars($d->domain_name, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($d->category_scope ?? 'marketing_optin', ENT_QUOTES); ?>', '<?php echo htmlspecialchars($d->ses_configuration_set ?? '', ENT_QUOTES); ?>', '<?php echo htmlspecialchars($d->custom_mail_from_domain ?? '', ENT_QUOTES); ?>', '<?php echo htmlspecialchars((string)($d->daily_limit_override ?? ''), ENT_QUOTES); ?>')">
                                            <i class="fa-solid fa-sliders"></i>
                                        </button>
                                        <?php if (($d->reputation_status ?? 'healthy') === 'quarantined'): ?>
                                            <form method="POST" action="index.php?route=email_campaigns/domainUnquarantine" class="d-inline" onsubmit="return confirm('Restore quarantined domain <?php echo htmlspecialchars($d->domain_name); ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                                <input type="hidden" name="domain_id" value="<?php echo (int)$d->domain_id; ?>">
                                                <button type="submit" class="btn btn-outline-warning" title="Restore from Quarantine"><i class="fa-solid fa-unlock"></i></button>
                                            </form>
                                        <?php endif; ?>
                                        <a href="index.php?route=email_campaigns/domainShow&id=<?php echo $d->domain_id; ?>" class="btn btn-outline-primary" title="DNS Records & Setup">
                                            <i class="fa-solid fa-gear me-1"></i>DNS
                                        </a>
                                        <a href="index.php?route=email_campaigns/domainVerify&id=<?php echo $d->domain_id; ?>" class="btn btn-outline-success" title="Run Live DNS Lookup">
                                            <i class="fa-solid fa-rotate me-1"></i>Verify
                                        </a>
                                        <form method="POST" action="index.php?route=email_campaigns/domainDelete" class="d-inline" onsubmit="return confirm('Are you sure you want to delete domain <?php echo htmlspecialchars($d->domain_name); ?>?');">
                                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                            <input type="hidden" name="domain_id" value="<?php echo $d->domain_id; ?>">
                                            <button type="submit" class="btn btn-outline-danger" title="Delete Domain">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Multi-Domain Sender Rotation Pool -->
    <?php
        $telemetryByDomain = [];
        foreach (($domain_telemetry ?? []) as $dt) {
            $telemetryByDomain[strtolower((string)($dt['domain_name'] ?? ''))] = $dt;
        }
        $telemetryBySender = $sender_telemetry ?? [];
        $poolList = $sender_pool ?? [];
        $activePoolCount = count(array_filter($poolList, fn($s) => !empty($s->is_active)));
        $poolDomainCounts = [];
        foreach ($poolList as $pItem) {
            $pDomKey = strtolower(trim((string)($pItem->domain_name ?? '')));
            if ($pDomKey === '' && strrchr((string)($pItem->from_email ?? ''), '@') !== false) {
                $pDomKey = strtolower(trim((string)substr(strrchr((string)$pItem->from_email, '@'), 1)));
            }
            if ($pDomKey !== '') {
                $poolDomainCounts[$pDomKey] = ($poolDomainCounts[$pDomKey] ?? 0) + 1;
            }
        }
        ksort($poolDomainCounts);
    ?>
    <div class="card border-0 shadow-sm rounded-3 mt-4">
        <div class="card-header bg-transparent border-bottom py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h5 class="card-title mb-0 fw-semibold">
                    <i class="fa-solid fa-arrows-rotate text-primary me-2"></i>Multi-Domain Sender Rotation Pool
                </h5>
                <div class="small text-secondary mt-1">
                    Each active sender tracks its own independent pacing interval &amp; daily quota (<strong><?php echo $activePoolCount; ?> active sender(s)</strong> across <strong><?php echo count($poolDomainCounts); ?> domain(s)</strong>).
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <?php if (!empty($poolDomainCounts)): ?>
                    <select id="poolDomainFilter" class="form-select form-select-sm font-monospace" style="width:auto;" onchange="filterPoolByDomain(this.value);">
                        <option value="all">All Domains (<?php echo count($poolList); ?>)</option>
                        <?php foreach ($poolDomainCounts as $pDomKey => $pDomCnt): ?>
                            <option value="<?php echo htmlspecialchars($pDomKey); ?>"><?php echo htmlspecialchars($pDomKey); ?> (<?php echo $pDomCnt; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
                <button type="button" class="btn btn-primary btn-sm px-3" data-bs-toggle="modal" data-bs-target="#addPoolSenderModal">
                    <i class="fa-solid fa-plus me-1"></i>Add Pool Sender(s)
                </button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>From Email</th>
                        <th>From Name</th>
                        <th>Reply-To</th>
                        <th>Warm-Up &amp; Daily Quota</th>
                        <th>Per-Domain Pacing</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($poolList)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-4 text-secondary small">
                                No pool senders configured yet. Add verified SES sender addresses across your outreach domains to rotate campaigns in parallel.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($poolList as $ps): ?>
                            <?php
                                $emailKey = strtolower(trim((string)($ps->from_email ?? '')));
                                $domKey = strtolower(trim((string)($ps->domain_name ?? '')));
                                $st = $telemetryBySender[$emailKey] ?? ($telemetryByDomain[$domKey] ?? null);
                                $stage = $st['warmup_stage'] ?? 1;
                                $sentToday = $st['sent_today'] ?? 0;
                                $dailyCap = !empty($ps->daily_cap_override) ? (int)$ps->daily_cap_override : ($st['daily_cap'] ?? 50);
                                $cooldown = (int)($st['seconds_until_next'] ?? 0);
                            ?>
                            <tr class="pool-sender-row" data-domain="<?php echo htmlspecialchars($domKey); ?>">
                                <td class="font-monospace fw-semibold">
                                    <?php echo htmlspecialchars($ps->from_email); ?>
                                    <span class="badge bg-light text-secondary border ms-1 fw-normal"><?php echo htmlspecialchars($domKey); ?></span>
                                </td>
                                <td><?php echo htmlspecialchars($ps->from_name); ?></td>
                                <td class="font-monospace small text-muted"><?php echo htmlspecialchars($ps->reply_to ?: 'Same as From'); ?></td>
                                <td>
                                    <span class="badge bg-info-subtle text-info border">Stage <?php echo (int)$stage; ?></span>
                                    <span class="small ms-1 text-dark fw-medium"><?php echo (int)$sentToday; ?> / <?php echo number_format((int)$dailyCap); ?> today</span>
                                </td>
                                <td>
                                    <?php if ($cooldown > 0): ?>
                                        <span class="badge bg-warning-subtle text-warning border"><?php echo $cooldown; ?>s cooldown</span>
                                    <?php else: ?>
                                        <span class="badge bg-success-subtle text-success border">Slot Ready</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($ps->is_active)): ?>
                                        <span class="badge bg-success">Active</span>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">Paused</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <button type="button" class="btn btn-sm btn-outline-primary" title="Edit Daily Quota Cap" onclick="openPoolCapModal(<?php echo (int)$ps->sender_id; ?>, '<?php echo htmlspecialchars($ps->from_email, ENT_QUOTES); ?>', '<?php echo (int)$dailyCap; ?>')">
                                            <i class="fa-solid fa-sliders"></i>
                                        </button>
                                        <form method="POST" action="index.php?route=email_campaigns/senderPoolToggle" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                            <input type="hidden" name="sender_id" value="<?php echo (int)$ps->sender_id; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary" title="Toggle Active/Paused">
                                                <i class="fa-solid <?php echo !empty($ps->is_active) ? 'fa-pause' : 'fa-play'; ?>"></i>
                                            </button>
                                        </form>
                                        <form method="POST" action="index.php?route=email_campaigns/senderPoolDelete" class="d-inline" onsubmit="return confirm('Remove <?php echo htmlspecialchars($ps->from_email); ?> from rotation pool?');">
                                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                            <input type="hidden" name="sender_id" value="<?php echo (int)$ps->sender_id; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Remove Sender">
                                                <i class="fa-solid fa-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal: Add Pool Sender Identity -->
<div class="modal fade" id="addPoolSenderModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/senderPoolAdd">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fa-solid fa-arrows-rotate text-primary me-2"></i>Add Sender to Rotation Pool</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-medium" for="pool_add_domain_select">Select Sending Domain</label>
                        <select name="domain_name" id="pool_add_domain_select" class="form-select font-monospace" onchange="syncPoolAddDomainSuffix(this.value);">
                            <?php foreach (($domains ?? []) as $dOpt): ?>
                                <option value="<?php echo htmlspecialchars(strtolower(trim((string)$dOpt->domain_name))); ?>">
                                    <?php echo htmlspecialchars($dOpt->domain_name); ?><?php echo !empty($dOpt->is_default) ? ' (Default)' : ''; ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="">-- Other / Enter Full Email Address(es) --</option>
                        </select>
                        <div class="form-text">Domain must be verified in AWS SES before sending live mail.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-medium" for="pool_add_from_email">Sender Email Username(s) or Full Address(es) <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <textarea name="from_email" id="pool_add_from_email" rows="2" class="form-control font-monospace" placeholder="outreach&#10;sales, hello, connect" required></textarea>
                            <span class="input-group-text bg-light font-monospace small" id="pool_add_domain_suffix"></span>
                        </div>
                        <div class="form-text">Enter one local username (e.g. <code>outreach</code>) or multiple comma/newline-separated names (e.g. <code>outreach, sales, team</code>) to add multiple emails under the selected domain at once.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-medium">From Display Name</label>
                        <input type="text" name="from_name" class="form-control" value="Axiora Global Solutions" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-medium">Reply-To Address</label>
                        <input type="email" name="reply_to" class="form-control font-monospace" placeholder="contacts@axioraglobalsolutions.com" value="contacts@axioraglobalsolutions.com">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-medium">Category Scope (Strict Isolation)</label>
                        <select name="category_scope" class="form-select">
                            <option value="marketing_optin">Permission-Based Marketing (Opt-In)</option>
                            <option value="cold_outreach">Cold B2B Outreach (Isolated Identity)</option>
                            <option value="transactional">Transactional Only</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-medium">AWS SES Configuration Set (Optional)</label>
                        <input type="text" name="ses_configuration_set" class="form-control font-monospace" placeholder="e.g. marketing-optin / marketing-outreach">
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-medium">Custom Daily Cap Override (Optional)</label>
                        <input type="number" name="daily_cap_override" min="10" max="50000" class="form-control" placeholder="Leave blank to follow automatic Warm-Up Stage cap">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary px-3"><i class="fa-solid fa-plus me-1"></i>Add to Pool</button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Add Sending Domain -->
<div class="modal fade" id="addDomainModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/domainCreate">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fa-solid fa-plus-circle text-primary me-2"></i>Add Dedicated Sending Domain</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-medium">Domain or Subdomain <span class="text-danger">*</span></label>
                        <input type="text" name="domain_name" class="form-control" placeholder="e.g. mail.axiora.com" required>
                        <div class="form-text">Recommended: use a subdomain such as <code>mail.yourcompany.com</code> to protect root domain reputation.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-medium">DKIM Selector</label>
                        <input type="text" name="dkim_selector" class="form-control" value="raptor">
                        <div class="form-text">Default is <code>raptor</code> (e.g. <code>raptor._domainkey.mail.axiora.com</code>).</div>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" name="is_default" value="1" id="isDefaultCheck" checked>
                        <label class="form-check-label fw-medium" for="isDefaultCheck">Set as Default Sending Domain</label>
                    </div>
                    <div class="alert alert-light border small text-muted mb-0">
                        <i class="fa-solid fa-key me-1 text-primary"></i>
                        A brand-new <strong>2048-bit RSA private & public keypair</strong> will be generated automatically upon creation.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary px-3">
                        <i class="fa-solid fa-shield me-1"></i>Generate Keys & Add Domain
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Domain Governance & SES Config Set -->
<div class="modal fade" id="domainGovernanceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=email_campaigns/domainGovernanceSave">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="domain_id" id="gov_domain_id" value="">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold"><i class="fa-solid fa-sliders text-primary me-2"></i>Domain Governance: <span id="gov_domain_label"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Authorized Category Scope</label>
                        <select name="category_scope" id="gov_category_scope" class="form-select form-select-sm">
                            <option value="marketing_optin">Permission-Based Marketing (marketing_optin)</option>
                            <option value="cold_outreach">Cold B2B Outreach (cold_outreach)</option>
                            <option value="transactional">Transactional Only (transactional)</option>
                            <option value="all">Shared / All Categories (Not Recommended)</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">AWS SES Configuration Set</label>
                        <input type="text" name="ses_configuration_set" id="gov_ses_config_set" class="form-control form-control-sm font-monospace" placeholder="marketing-optin / marketing-outreach / transactional-emails">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Custom MAIL FROM Subdomain</label>
                        <input type="text" name="custom_mail_from_domain" id="gov_mail_from" class="form-control form-control-sm font-monospace" placeholder="e.g. bounce.yourdomain.com">
                        <div class="form-text small">Requires SES MX + SPF TXT records on that subdomain. Raptor does not modify production DNS automatically.</div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold small">Daily Cap Override (Optional)</label>
                        <input type="number" name="daily_limit_override" id="gov_daily_override" min="10" max="50000" class="form-control form-control-sm" placeholder="Leave blank for progressive warm-up schedule">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">Save Policy</button>
                </div>
            </div>
        </form>
    </div>
</div>
<script>
function syncPoolAddDomainSuffix(dom) {
    var suffixEl = document.getElementById('pool_add_domain_suffix');
    var inputEl = document.getElementById('pool_add_from_email');
    if (!suffixEl) return;
    if (dom) {
        suffixEl.textContent = '@' + dom;
        suffixEl.classList.remove('d-none');
        if (inputEl) inputEl.placeholder = 'outreach, sales, hello';
    } else {
        suffixEl.textContent = '';
        suffixEl.classList.add('d-none');
        if (inputEl) inputEl.placeholder = 'outreach@yourdomain.com';
    }
}
function openAddPoolSenderForDomain(domName) {
    var sel = document.getElementById('pool_add_domain_select');
    if (sel) {
        sel.value = String(domName || '').toLowerCase();
        syncPoolAddDomainSuffix(sel.value);
    }
    var m = bootstrap.Modal.getOrCreateInstance(document.getElementById('addPoolSenderModal'));
    m.show();
    setTimeout(function() {
        var inp = document.getElementById('pool_add_from_email');
        if (inp) inp.focus();
    }, 250);
}
function filterPoolByDomain(domVal) {
    var rows = document.querySelectorAll('.pool-sender-row');
    rows.forEach(function(tr) {
        var rowDom = tr.getAttribute('data-domain') || '';
        tr.style.display = (domVal === 'all' || rowDom === domVal) ? '' : 'none';
    });
}
document.addEventListener('DOMContentLoaded', function() {
    var sel = document.getElementById('pool_add_domain_select');
    if (sel) syncPoolAddDomainSuffix(sel.value);
});
function openPoolCapModal(senderId, fromEmail, currentCap) {
    document.getElementById('pool_cap_sender_id').value = senderId;
    document.getElementById('pool_cap_email_label').textContent = fromEmail;
    document.getElementById('pool_cap_input').value = currentCap || '';
    var m = bootstrap.Modal.getOrCreateInstance(document.getElementById('editPoolCapModal'));
    m.show();
}
function openDomainGovernanceModal(id, domName, scope, configSet, mailFrom, dailyCap) {
    document.getElementById('gov_domain_id').value = id;
    document.getElementById('gov_domain_label').textContent = domName;
    document.getElementById('gov_category_scope').value = scope || 'marketing_optin';
    document.getElementById('gov_ses_config_set').value = configSet || '';
    document.getElementById('gov_mail_from').value = mailFrom || '';
    document.getElementById('gov_daily_override').value = dailyCap || '';
    var m = bootstrap.Modal.getOrCreateInstance(document.getElementById('domainGovernanceModal'));
    m.show();
}
</script>

<!-- Modal: Edit Pool Sender Daily Cap -->
<div class="modal fade" id="editPoolCapModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm">
        <form method="POST" action="index.php?route=email_campaigns/senderPoolCapSave">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
            <input type="hidden" name="sender_id" id="pool_cap_sender_id" value="">
            <div class="modal-content">
                <div class="modal-header">
                    <h6 class="modal-title fw-bold"><i class="fa-solid fa-sliders text-primary me-2"></i>Daily Quota Override</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="small text-muted font-monospace mb-2" id="pool_cap_email_label"></div>
                    <label class="form-label fw-semibold small">Daily Cap (emails/day)</label>
                    <input type="number" name="daily_cap_override" id="pool_cap_input" min="10" max="50000" class="form-control form-control-sm" placeholder="e.g. 1100 (blank = auto stage)">
                    <div class="form-text small">Leave blank to revert to automatic progressive warm-up stage cap.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary btn-sm">Update Quota</button>
                </div>
            </div>
        </form>
    </div>
</div>

