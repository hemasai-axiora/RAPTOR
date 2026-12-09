<?php
// Raptor CRM - Campaign Builder with Pre-Send Quality Gate
?>
<div class="container-fluid px-0">
    <div class="d-flex align-items-center mb-4 gap-3">
        <a href="index.php?route=email_campaigns/campaigns" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
            <h3 class="fw-bold mb-1"><?php echo $campaign ? 'Campaign Builder: ' . htmlspecialchars($campaign->name) : 'Create New Email Campaign'; ?></h3>
            <p class="text-secondary small mb-0">Compose broadcast, configure A/B subject tests, select audiences, and run deliverability pre-send verification.</p>
        </div>
    </div>

    <!-- Flash Messages -->
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm" role="alert">
            <i class="fa-solid fa-triangle-exclamation me-2"></i><?php echo $_SESSION['flash_error']; unset($_SESSION['flash_error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm" role="alert">
            <i class="fa-solid fa-circle-check me-2"></i><?php echo $_SESSION['flash_success']; unset($_SESSION['flash_success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <form method="POST" action="index.php?route=email_campaigns/campaignSave" id="campaign-form" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
        <input type="hidden" name="template_id" id="camp_template_id" value="<?php echo htmlspecialchars((string)($campaign->template_id ?? '')); ?>">
        <input type="hidden" name="pdf_attachment_path" id="camp_pdf_path" value="<?php echo htmlspecialchars((string)($campaign->pdf_attachment_path ?? '')); ?>">
        <input type="hidden" name="pdf_attachment_name" id="camp_pdf_name" value="<?php echo htmlspecialchars((string)($campaign->pdf_attachment_name ?? '')); ?>">
        <input type="hidden" name="launch_after_save" id="launch_after_save" value="0">
        <?php if ($campaign): ?>
            <input type="hidden" name="campaign_id" value="<?php echo $campaign->campaign_id; ?>">
        <?php endif; ?>

        <div class="card border-0 shadow-sm mb-4" id="campaign-flow-stepper">
            <div class="card-body py-2 px-3">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <div class="d-flex flex-wrap align-items-center gap-1 flex-grow-1" id="flow-step-pills">
                        <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 flow-step-btn" data-step="1" onclick="jumpToCampaignStep(1);">
                            <span class="flow-step-badge me-1">1</span>Basics &amp; Audience
                        </button>
                        <i class="fa-solid fa-chevron-right text-muted small d-none d-md-inline"></i>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 flow-step-btn" data-step="2" onclick="jumpToCampaignStep(2);">
                            <span class="flow-step-badge me-1">2</span>Domain &amp; Mail
                        </button>
                        <i class="fa-solid fa-chevron-right text-muted small d-none d-md-inline"></i>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 flow-step-btn" data-step="3" onclick="jumpToCampaignStep(3);">
                            <span class="flow-step-badge me-1">3</span>Subject &amp; Preheader
                        </button>
                        <i class="fa-solid fa-chevron-right text-muted small d-none d-md-inline"></i>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 flow-step-btn" data-step="4" onclick="jumpToCampaignStep(4);">
                            <span class="flow-step-badge me-1">4</span>Template &amp; Content
                        </button>
                        <i class="fa-solid fa-chevron-right text-muted small d-none d-md-inline"></i>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 flow-step-btn" data-step="5" onclick="jumpToCampaignStep(5);">
                            <span class="flow-step-badge me-1">5</span>Delivery &amp; Limits
                        </button>
                    </div>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Builder View Mode">
                        <button type="button" class="btn btn-outline-primary active" id="btn-mode-all-steps" onclick="setCampaignFlowMode('all');">All Steps</button>
                        <button type="button" class="btn btn-outline-primary" id="btn-mode-guided" onclick="setCampaignFlowMode('guided');">Step-by-Step</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- Left 8 Cols: Clear 5-Step Flow -->
            <div class="col-lg-8">
                <!-- STEP 1: Campaign Basics & Target Audience -->
                <div class="card border-0 shadow-sm mb-4 campaign-step-card" id="step-card-1" data-step="1">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-users-viewfinder me-2"></i>1. Campaign Basics &amp; Audience</h6>
                        <span class="badge bg-light text-secondary border">Step 1 of 5</span>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-5">
                                <label class="form-label small fw-semibold" for="campaign_name">Internal Campaign Name <span class="text-danger">*</span></label>
                                <input type="text" name="name" id="campaign_name" class="form-control" placeholder="e.g. Q4 Product Release Announcement" value="<?php echo htmlspecialchars($campaign->name ?? ''); ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold" for="campaign_category">Campaign Category (Compliance Lane) <span class="text-danger">*</span></label>
                                <?php $curCat = $campaign->campaign_category ?? 'marketing_optin'; ?>
                                <select name="campaign_category" id="campaign_category" class="form-select" onchange="syncCategoryPacingGuardrails(this.value);">
                                    <option value="marketing_optin" <?php echo $curCat === 'marketing_optin' ? 'selected' : ''; ?>>Permission-Based Marketing (Opt-In)</option>
                                    <option value="cold_outreach" <?php echo $curCat === 'cold_outreach' ? 'selected' : ''; ?>>Cold B2B Outreach (Isolated Pool)</option>
                                    <option value="transactional" <?php echo $curCat === 'transactional' ? 'selected' : ''; ?>>Transactional / System Alert</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold" for="communication_intent">Communication Intent <span class="badge bg-secondary-subtle text-secondary">Guidance</span></label>
                                <select name="communication_intent" class="form-select" id="communication_intent">
                                    <option value="promotional" <?php echo (($campaign->communication_intent ?? 'promotional') === 'promotional') ? 'selected' : ''; ?>>Promotional / Marketing</option>
                                    <option value="personal_style" <?php echo (($campaign->communication_intent ?? '') === 'personal_style') ? 'selected' : ''; ?>>Personal-Style Correspondence</option>
                                    <option value="operational" <?php echo (($campaign->communication_intent ?? '') === 'operational') ? 'selected' : ''; ?>>Operational / Transactional</option>
                                </select>
                            </div>

                            <div class="col-12"><hr class="my-1 text-muted opacity-25"></div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="audience_list">Select Subscriber List</label>
                                <select name="list_id" id="audience_list" class="form-select">
                                    <option value="">-- None / Use Dynamic Segment --</option>
                                    <option value="-1" data-count="-1" <?php echo (($campaign->list_id ?? 0) == -1) ? 'selected' : ''; ?>>★ All Active Subscribers (Broadcast to All Contacts)</option>
                                    <?php foreach ($lists as $l): ?>
                                        <option value="<?php echo $l->list_id; ?>" data-count="<?php echo (int)$l->active_subscribers; ?>" <?php echo (($campaign->list_id ?? 0) == $l->list_id) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($l->name); ?> (<?php echo number_format($l->active_subscribers); ?> subscribers)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="audience_segment">Or Select Dynamic Segment</label>
                                <select name="segment_id" id="audience_segment" class="form-select">
                                    <option value="">-- None / Use List --</option>
                                    <?php foreach ($segments as $s): ?>
                                        <option value="<?php echo $s->segment_id; ?>" <?php echo (($campaign->segment_id ?? 0) == $s->segment_id) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($s->name); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12" id="audience-reach-hint"></div>
                            <div class="col-12" id="audience-verification-bar">
                                <div class="p-2 px-3 border rounded bg-light d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <div class="small">
                                        <strong class="text-dark"><i class="fa-solid fa-shield-check text-primary me-1"></i>Pre-Send Email Check:</strong>
                                        <span class="text-muted">Check domains, typos, dead servers &amp; past bounces before launch to reduce bounce rate.</span>
                                    </div>
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <label class="form-check-label small text-muted mb-0 d-flex align-items-center gap-1" style="cursor:pointer;">
                                            <input type="checkbox" id="verify-force-recheck" class="form-check-input mt-0">
                                            <span>Re-check all MX</span>
                                        </label>
                                        <a href="index.php?route=email_campaigns/bounced" target="_blank" class="btn btn-outline-danger btn-sm">
                                            <i class="fa-solid fa-envelope-circle-xmark me-1"></i>Bounced List
                                        </a>
                                        <button type="button" class="btn btn-outline-primary btn-sm" id="btn-verify-audience-emails">
                                            <i class="fa-solid fa-magnifying-glass-chart me-1"></i>Verify Audience Emails
                                        </button>
                                    </div>
                                </div>
                                <div id="audience-verification-result" class="mt-2 d-none"></div>
                            </div>
                        </div>
                        <div class="guided-step-nav d-none justify-content-end mt-3 pt-2 border-top">
                            <button type="button" class="btn btn-primary btn-sm px-3" onclick="jumpToCampaignStep(2);">Next: Domain &amp; Sender Mail <i class="fa-solid fa-arrow-right ms-1"></i></button>
                        </div>
                    </div>
                </div>

                <!-- STEP 2: Sending Domain & Sender Mail Setup -->
                <div class="card border-0 shadow-sm mb-4 campaign-step-card" id="step-card-2" data-step="2">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-globe me-2"></i>2. Sending Domain &amp; Mail Selection</h6>
                        <span class="badge bg-light text-secondary border">Step 2 of 5</span>
                    </div>
                    <div class="card-body">
                        <div class="row g-3">
                            <?php
                                $initialFromEmail = (!empty($campaign->from_email) && $campaign->from_email !== 'noreply@axiora.in')
                                    ? trim((string)$campaign->from_email)
                                    : ($default_from_email ?? 'contacts@axioraglobalsolutions.in');
                                $initialFromEmailLower = strtolower($initialFromEmail);
                                $initialFromDomain = strrchr($initialFromEmailLower, '@') !== false
                                    ? strtolower(trim((string)substr(strrchr($initialFromEmailLower, '@'), 1)))
                                    : '';

                                $domainSenderGroups = $domain_sender_map ?? [];
                                if (empty($domainSenderGroups) && !empty($sender_pool)) {
                                    $tmpGroups = [];
                                    foreach ($sender_pool as $sp) {
                                        $spEmail = strtolower(trim((string)($sp->from_email ?? '')));
                                        if ($spEmail === '') continue;
                                        $spDom = strtolower(trim((string)($sp->domain_name ?? '')));
                                        if ($spDom === '' && strrchr($spEmail, '@') !== false) {
                                            $spDom = strtolower(trim((string)substr(strrchr($spEmail, '@'), 1)));
                                        }
                                        if ($spDom === '') continue;
                                        if (!isset($tmpGroups[$spDom])) {
                                            $tmpGroups[$spDom] = [
                                                'domain_id' => (int)($sp->domain_id ?? 0),
                                                'domain_name' => $spDom,
                                                'is_default' => false,
                                                'reputation_status' => 'healthy',
                                                'category_scope' => (string)($sp->category_scope ?? 'marketing_optin'),
                                                'senders' => []
                                            ];
                                        }
                                        $tmpGroups[$spDom]['senders'][] = [
                                            'sender_id' => (int)($sp->sender_id ?? 0),
                                            'from_email' => $spEmail,
                                            'from_name' => trim((string)($sp->from_name ?? '')) ?: 'Axiora Global Solutions',
                                            'reply_to' => trim((string)($sp->reply_to ?? '')),
                                            'is_active' => true,
                                            'category_scope' => (string)($sp->category_scope ?? 'marketing_optin'),
                                        ];
                                    }
                                    $domainSenderGroups = array_values($tmpGroups);
                                }
                                $availableDomainNames = array_column($domainSenderGroups, 'domain_name');
                                $isInitialDomainKnown = ($initialFromDomain !== '' && in_array($initialFromDomain, $availableDomainNames, true));
                                $initialSelectedDomain = $isInitialDomainKnown ? $initialFromDomain : '__custom__';
                            ?>
                            <div class="col-md-6">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label class="form-label small fw-semibold mb-0" for="sending_domain_select">Select Sending Domain <span class="text-danger">*</span></label>
                                    <a href="index.php?route=email_campaigns/domains" target="_blank" class="small text-decoration-none"><i class="fa-solid fa-plus-circle me-1"></i>Add Domain / Mails</a>
                                </div>
                                <select id="sending_domain_select" class="form-select" onchange="handleSendingDomainChange(this.value);">
                                    <?php foreach ($domainSenderGroups as $dg): ?>
                                        <?php
                                            $dgName = (string)$dg['domain_name'];
                                            $dgCount = count($dg['senders'] ?? []);
                                            $isQuarantined = (($dg['reputation_status'] ?? 'healthy') === 'quarantined');
                                            $dgLabel = $dgName . ' (' . $dgCount . ($dgCount === 1 ? ' mail' : ' mails') . ')'
                                                . (!empty($dg['is_default']) ? ' ★' : '')
                                                . ($isQuarantined ? ' [Quarantined]' : '');
                                        ?>
                                        <option value="<?php echo htmlspecialchars($dgName); ?>" <?php echo $initialSelectedDomain === $dgName ? 'selected' : ''; ?> <?php echo $isQuarantined ? 'disabled' : ''; ?>>
                                            <?php echo htmlspecialchars($dgLabel); ?>
                                        </option>
                                    <?php endforeach; ?>
                                    <option value="__custom__" <?php echo $initialSelectedDomain === '__custom__' ? 'selected' : ''; ?>>-- Custom Email / Manual Entry --</option>
                                </select>
                                <div class="form-text small"><i class="fa-solid fa-globe text-primary me-1"></i>Choose a verified domain to filter its available sender emails.</div>
                            </div>
                            <div class="col-md-6">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label class="form-label small fw-semibold mb-0" for="sender_email_select">From Email Address (Select Mail) <span class="text-danger">*</span></label>
                                    <button type="button" class="btn btn-link btn-sm p-0 small text-decoration-none d-none" id="btn_back_to_domain_mails" onclick="restoreDomainEmailDropdown();">
                                        <i class="fa-solid fa-list me-1"></i>Select from list
                                    </button>
                                </div>
                                <select id="sender_email_select" class="form-select <?php echo $initialSelectedDomain === '__custom__' ? 'd-none' : ''; ?>" onchange="handleSenderEmailSelectChange(this.value);"></select>
                                <input type="email" name="from_email" id="from_email" list="pool-senders-datalist" class="form-control <?php echo $initialSelectedDomain === '__custom__' ? '' : 'd-none mt-2'; ?>" placeholder="contacts@axioraglobalsolutions.in" value="<?php echo htmlspecialchars($initialFromEmail); ?>" required>
                                <datalist id="pool-senders-datalist">
                                    <?php foreach (($sender_pool ?? []) as $sp): ?>
                                        <option value="<?php echo htmlspecialchars($sp->from_email); ?>"><?php echo htmlspecialchars($sp->from_name . ' (' . $sp->from_email . ')'); ?></option>
                                    <?php endforeach; ?>
                                </datalist>
                                <div class="form-text small" id="sender_email_hint"><i class="fa-solid fa-circle-check text-success me-1"></i>Shows active sender emails configured under the selected domain.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">From Name <span class="text-danger">*</span></label>
                                <input type="text" name="from_name" id="from_name" class="form-control" placeholder="Axiora Global" value="<?php echo htmlspecialchars($campaign->from_name ?? ($default_from_name ?? 'Axiora Global')); ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Reply-To Email <span class="text-success small fw-medium">(Customer Replies)</span></label>
                                <input type="email" name="reply_to" id="reply_to" class="form-control" placeholder="contacts@axioraglobalsolutions.com" value="<?php echo htmlspecialchars(!empty($campaign->reply_to) ? $campaign->reply_to : ($default_reply_to ?? 'contacts@axioraglobalsolutions.com')); ?>">
                                <div class="form-text small"><i class="fa-solid fa-inbox text-info me-1"></i>Auto-syncs with selected mail or customize for Zoho replies.</div>
                            </div>
                            <script>
                            (function() {
                                const DOMAIN_SENDER_GROUPS = <?php echo json_encode($domainSenderGroups, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
                                const IS_EDIT_MODE = <?php echo $campaign ? 'true' : 'false'; ?>;
                                const INITIAL_FROM_EMAIL = <?php echo json_encode($initialFromEmailLower, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

                                const domainSelect = document.getElementById('sending_domain_select');
                                const mailSelect = document.getElementById('sender_email_select');
                                const fromEmailInput = document.getElementById('from_email');
                                const fromNameInput = document.getElementById('from_name');
                                const replyToInput = document.getElementById('reply_to');
                                const backToListBtn = document.getElementById('btn_back_to_domain_mails');
                                const emailHint = document.getElementById('sender_email_hint');

                                let userEditedFromName = IS_EDIT_MODE;
                                let userEditedReplyTo = IS_EDIT_MODE;
                                if (fromNameInput) {
                                    fromNameInput.addEventListener('input', function() { userEditedFromName = true; });
                                }
                                if (replyToInput) {
                                    replyToInput.addEventListener('input', function() { userEditedReplyTo = true; });
                                }

                                function findDomainGroup(domainName) {
                                    const key = String(domainName || '').trim().toLowerCase();
                                    return DOMAIN_SENDER_GROUPS.find(g => String(g.domain_name || '').toLowerCase() === key) || null;
                                }

                                function applySenderMetadata(senderObj, forceSync) {
                                    if (!senderObj) return;
                                    if (fromNameInput && senderObj.from_name && (forceSync || !userEditedFromName)) {
                                        fromNameInput.value = senderObj.from_name;
                                    }
                                    if (replyToInput && senderObj.reply_to && (forceSync || !userEditedReplyTo)) {
                                        replyToInput.value = senderObj.reply_to;
                                    }
                                }

                                window.handleSendingDomainChange = function(domainVal, isInitialLoad) {
                                    if (!mailSelect || !fromEmailInput) return;
                                    const dom = String(domainVal || '').trim().toLowerCase();

                                    if (dom === '__custom__' || dom === '') {
                                        mailSelect.classList.add('d-none');
                                        fromEmailInput.classList.remove('d-none');
                                        if (backToListBtn) backToListBtn.classList.add('d-none');
                                        if (emailHint) {
                                            emailHint.innerHTML = '<i class="fa-solid fa-keyboard text-secondary me-1"></i>Enter any verified AWS SES sender email address manually.';
                                        }
                                        return;
                                    }

                                    const group = findDomainGroup(dom);
                                    const senders = (group && Array.isArray(group.senders)) ? group.senders : [];
                                    mailSelect.innerHTML = '';

                                    if (senders.length === 0) {
                                        mailSelect.classList.add('d-none');
                                        fromEmailInput.classList.remove('d-none');
                                        if (backToListBtn) backToListBtn.classList.add('d-none');
                                        if (!isInitialLoad) {
                                            const curVal = String(fromEmailInput.value || '').trim().toLowerCase();
                                            if (!curVal.endsWith('@' + dom)) {
                                                fromEmailInput.value = 'contacts@' + dom;
                                            }
                                        }
                                        fromEmailInput.placeholder = 'contacts@' + dom;
                                        if (emailHint) {
                                            emailHint.innerHTML = '<i class="fa-solid fa-circle-info text-warning me-1"></i>No saved mails for <strong class="text-dark">' + dom + '</strong> yet. Type an email above or add mails under Domains &amp; DNS.';
                                        }
                                        return;
                                    }

                                    senders.forEach(s => {
                                        const opt = document.createElement('option');
                                        opt.value = s.from_email;
                                        opt.textContent = s.from_email;
                                        mailSelect.appendChild(opt);
                                    });

                                    const customOpt = document.createElement('option');
                                    customOpt.value = '__custom_for_domain__';
                                    customOpt.textContent = '+ Enter custom @' + dom + ' email...';
                                    mailSelect.appendChild(customOpt);

                                    const targetEmail = isInitialLoad ? INITIAL_FROM_EMAIL : String(fromEmailInput.value || '').trim().toLowerCase();
                                    const matched = senders.find(s => String(s.from_email || '').toLowerCase() === targetEmail);

                                    if (matched) {
                                        mailSelect.value = matched.from_email;
                                        mailSelect.classList.remove('d-none');
                                        fromEmailInput.classList.add('d-none');
                                        fromEmailInput.value = matched.from_email;
                                        if (backToListBtn) backToListBtn.classList.add('d-none');
                                        if (!isInitialLoad) applySenderMetadata(matched, true);
                                    } else if (isInitialLoad && targetEmail && targetEmail.endsWith('@' + dom)) {
                                        mailSelect.value = '__custom_for_domain__';
                                        mailSelect.classList.add('d-none');
                                        fromEmailInput.classList.remove('d-none');
                                        if (backToListBtn) backToListBtn.classList.remove('d-none');
                                    } else {
                                        const firstSender = senders[0];
                                        mailSelect.value = firstSender.from_email;
                                        mailSelect.classList.remove('d-none');
                                        fromEmailInput.classList.add('d-none');
                                        fromEmailInput.value = firstSender.from_email;
                                        if (backToListBtn) backToListBtn.classList.add('d-none');
                                        if (!isInitialLoad) applySenderMetadata(firstSender, true);
                                    }

                                    if (emailHint) {
                                        emailHint.innerHTML = '<i class="fa-solid fa-circle-check text-success me-1"></i>' + senders.length + ' sender mail(s) available under <strong class="text-dark">' + dom + '</strong>.';
                                    }
                                };

                                window.handleSenderEmailSelectChange = function(val) {
                                    if (!domainSelect || !mailSelect || !fromEmailInput) return;
                                    const dom = String(domainSelect.value || '').trim().toLowerCase();
                                    const group = findDomainGroup(dom);
                                    const senders = (group && Array.isArray(group.senders)) ? group.senders : [];

                                    if (val === '__custom_for_domain__') {
                                        mailSelect.classList.add('d-none');
                                        fromEmailInput.classList.remove('d-none');
                                        if (backToListBtn) backToListBtn.classList.remove('d-none');
                                        if (!String(fromEmailInput.value || '').trim().toLowerCase().endsWith('@' + dom)) {
                                            fromEmailInput.value = 'contacts@' + dom;
                                        }
                                        fromEmailInput.focus();
                                        return;
                                    }

                                    mailSelect.classList.remove('d-none');
                                    fromEmailInput.classList.add('d-none');
                                    if (backToListBtn) backToListBtn.classList.add('d-none');
                                    fromEmailInput.value = val;

                                    const chosen = senders.find(s => String(s.from_email || '').toLowerCase() === String(val || '').toLowerCase());
                                    applySenderMetadata(chosen, true);
                                };

                                window.restoreDomainEmailDropdown = function() {
                                    if (!domainSelect || !mailSelect || !fromEmailInput) return;
                                    const dom = String(domainSelect.value || '').trim().toLowerCase();
                                    const group = findDomainGroup(dom);
                                    const senders = (group && Array.isArray(group.senders)) ? group.senders : [];
                                    if (senders.length === 0) return;

                                    mailSelect.classList.remove('d-none');
                                    fromEmailInput.classList.add('d-none');
                                    if (backToListBtn) backToListBtn.classList.add('d-none');
                                    mailSelect.value = senders[0].from_email;
                                    fromEmailInput.value = senders[0].from_email;
                                    applySenderMetadata(senders[0], true);
                                };

                                if (domainSelect) {
                                    handleSendingDomainChange(domainSelect.value, true);
                                }
                            })();
                            </script>
                            <!-- Multi-Domain Sender Rotation Pool -->
                            <?php
                                $poolSenders = $sender_pool ?? [];
                                $isRotEnabled = !empty($campaign->use_domain_rotation);
                                $selectedPoolEmails = [];
                                if (!empty($campaign->sender_pool_json)) {
                                    $decPool = json_decode((string)$campaign->sender_pool_json, true);
                                    if (is_array($decPool)) {
                                        $selectedPoolEmails = array_map(fn($v) => strtolower(trim((string)$v)), $decPool);
                                    }
                                }
                            ?>
                            <div class="col-12">
                                <div class="p-2 border rounded d-flex justify-content-between align-items-center bg-light">
                                    <div>
                                        <div class="fw-semibold small"><i class="fa-solid fa-arrows-rotate text-primary me-1"></i>Multi-Domain Sender Rotation (Optional Parallel Dispatch)</div>
                                        <div class="text-muted" style="font-size:0.75rem;">
                                            Rotate sends across multiple emails &amp; domains automatically (<?php echo count($poolSenders); ?> active sender(s) available &bull; <a href="index.php?route=email_campaigns/domains" target="_blank">Manage Pool</a>)
                                        </div>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" name="use_domain_rotation" id="use_domain_rotation" value="1" <?php echo $isRotEnabled ? 'checked' : ''; ?> onchange="document.getElementById('sender-pool-selector-box').classList.toggle('d-none', !this.checked);">
                                    </div>
                                </div>
                            </div>
                            <div class="col-12 <?php echo $isRotEnabled ? '' : 'd-none'; ?>" id="sender-pool-selector-box">
                                <div class="p-3 border rounded bg-light-subtle">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                                        <div>
                                            <div class="small fw-semibold text-dark">
                                                <i class="fa-solid fa-layer-group text-primary me-1"></i>Select Domains &amp; Sender Emails for Parallel Dispatch (per-domain pacing):
                                            </div>
                                            <div class="small text-muted" id="pool-selection-summary">Calculating selected pool senders...</div>
                                        </div>
                                        <?php if (!empty($poolSenders)): ?>
                                            <div class="btn-group btn-group-sm">
                                                <button type="button" class="btn btn-outline-primary py-0 px-2" onclick="toggleAllPoolSenders(true);">Select All</button>
                                                <button type="button" class="btn btn-outline-secondary py-0 px-2" onclick="toggleAllPoolSenders(false);">Clear All</button>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if (empty($poolSenders)): ?>
                                        <div class="small text-muted">No active pool senders found. Add multiple verified domains and mails under <a href="index.php?route=email_campaigns/domains">Domains &amp; DNS &rarr; Sender Rotation Pool</a>.</div>
                                    <?php else: ?>
                                        <?php
                                            $poolByDomain = [];
                                            foreach ($poolSenders as $ps) {
                                                $pe = strtolower(trim((string)$ps->from_email));
                                                $pDom = strtolower(trim((string)($ps->domain_name ?? '')));
                                                if ($pDom === '' && strrchr($pe, '@') !== false) {
                                                    $pDom = strtolower(trim((string)substr(strrchr($pe, '@'), 1)));
                                                }
                                                $poolByDomain[$pDom][] = $ps;
                                            }
                                            ksort($poolByDomain);
                                        ?>
                                        <div class="d-flex flex-column gap-3">
                                            <?php foreach ($poolByDomain as $pDom => $domSenders): ?>
                                                <div class="border rounded bg-white p-2">
                                                    <div class="d-flex justify-content-between align-items-center pb-2 mb-2 border-bottom">
                                                        <div class="small fw-bold text-primary">
                                                            <i class="fa-solid fa-globe me-1"></i><?php echo htmlspecialchars($pDom); ?>
                                                            <span class="badge bg-primary-subtle text-primary ms-1"><?php echo count($domSenders); ?> mail(s)</span>
                                                        </div>
                                                        <div class="btn-group btn-group-sm">
                                                            <button type="button" class="btn btn-link btn-sm py-0 px-1 text-decoration-none" onclick="toggleDomainPoolGroup('<?php echo htmlspecialchars($pDom, ENT_QUOTES); ?>', true);">All</button>
                                                            <button type="button" class="btn btn-link btn-sm py-0 px-1 text-decoration-none text-secondary" onclick="toggleDomainPoolGroup('<?php echo htmlspecialchars($pDom, ENT_QUOTES); ?>', false);">None</button>
                                                        </div>
                                                    </div>
                                                    <div class="row g-2">
                                                        <?php foreach ($domSenders as $ps): ?>
                                                            <?php
                                                                $pe = strtolower(trim((string)$ps->from_email));
                                                                $isChecked = empty($selectedPoolEmails) || in_array($pe, $selectedPoolEmails, true);
                                                            ?>
                                                            <div class="col-md-6">
                                                                <label class="d-flex align-items-center gap-2 p-2 bg-light-subtle border rounded small mb-0" style="cursor:pointer;">
                                                                    <input class="form-check-input mt-0 pool-sender-checkbox" type="checkbox" name="sender_pool_emails[]" data-domain="<?php echo htmlspecialchars($pDom); ?>" value="<?php echo htmlspecialchars($pe); ?>" <?php echo $isChecked ? 'checked' : ''; ?> onchange="updatePoolSelectionSummary();">
                                                                    <span class="fw-semibold text-truncate"><?php echo htmlspecialchars($pe); ?></span>
                                                                </label>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <script>
                                        function toggleDomainPoolGroup(dom, checked) {
                                            document.querySelectorAll('.pool-sender-checkbox').forEach(function(cb) {
                                                if ((cb.getAttribute('data-domain') || '') === dom) {
                                                    cb.checked = !!checked;
                                                }
                                            });
                                            updatePoolSelectionSummary();
                                        }
                                        function toggleAllPoolSenders(checked) {
                                            document.querySelectorAll('.pool-sender-checkbox').forEach(function(cb) {
                                                cb.checked = !!checked;
                                            });
                                            updatePoolSelectionSummary();
                                        }
                                        function updatePoolSelectionSummary() {
                                            const el = document.getElementById('pool-selection-summary');
                                            if (!el) return;
                                            const checked = Array.from(document.querySelectorAll('.pool-sender-checkbox:checked'));
                                            const domains = new Set(checked.map(cb => cb.getAttribute('data-domain') || ''));
                                            el.textContent = checked.length + ' mail(s) across ' + domains.size + ' domain(s) selected for rotation';
                                        }
                                        updatePoolSelectionSummary();
                                        </script>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="guided-step-nav d-none justify-content-between mt-3 pt-2 border-top">
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="jumpToCampaignStep(1);"><i class="fa-solid fa-arrow-left me-1"></i>Back: Basics &amp; Audience</button>
                            <button type="button" class="btn btn-primary btn-sm px-3" onclick="jumpToCampaignStep(3);">Next: Subject &amp; Preheader <i class="fa-solid fa-arrow-right ms-1"></i></button>
                        </div>
                    </div>
                </div>

                <!-- STEP 3: Subject Line, Preheader & Optional A/B Testing -->
                <div class="card border-0 shadow-sm mb-4 campaign-step-card" id="step-card-3" data-step="3">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-heading me-2"></i>3. Subject Line &amp; Preheader</h6>
                            <button type="button" class="btn btn-outline-primary btn-sm py-1 px-2" id="btn-open-ai-subject" data-bs-toggle="modal" data-bs-target="#aiSubjectModal">
                                <i class="fa-solid fa-wand-magic-sparkles text-primary me-1"></i>AI Subject Copilot
                            </button>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="ab_toggle" <?php echo (!empty($campaign->subject_b)) ? 'checked' : ''; ?>>
                                <label class="form-check-label small fw-semibold" for="ab_toggle">A/B Test</label>
                            </div>
                            <span class="badge bg-light text-secondary border">Step 3 of 5</span>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label small fw-semibold mb-0" for="subject_a">Subject Line (Variant A) <span class="text-danger">*</span></label>
                                <span class="badge bg-secondary-subtle text-secondary small" id="subject-char-count">0 / 55 chars</span>
                            </div>
                            <div class="input-group">
                                <input type="text" name="subject_a" id="subject_a" class="form-control" placeholder="Primary compelling subject line" value="<?php echo htmlspecialchars($campaign->subject_a ?? ''); ?>" required>
                                <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#aiSubjectModal" title="AI Subject Line Suggestions">
                                    <i class="fa-solid fa-wand-magic-sparkles"></i>
                                </button>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-1">
                                <div class="form-text small mb-0">Recommended: 30–55 chars. Avoid ALL-CAPS and spam triggers like "FREE", "GUARANTEED".</div>
                                <div id="subject-spam-indicator" class="small"></div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold" for="preheader_input">Preheader Snippet <span class="text-muted fw-normal">(Optional inbox preview text)</span></label>
                            <input type="text" name="preheader" id="preheader_input" class="form-control" placeholder="Preview text shown next to subject line in inbox" value="<?php echo htmlspecialchars($campaign->preheader ?? ''); ?>">
                        </div>

                        <!-- A/B Test Container -->
                        <div id="ab-container" style="display: <?php echo (!empty($campaign->subject_b)) ? 'block' : 'none'; ?>;" class="p-3 bg-light rounded border border-warning-subtle">
                            <div class="mb-3">
                                <label class="form-label small fw-semibold text-warning-emphasis">Subject Line (Variant B)</label>
                                <div class="input-group">
                                    <input type="text" name="subject_b" id="subject_b" class="form-control" placeholder="Alternative test subject line" value="<?php echo htmlspecialchars($campaign->subject_b ?? ''); ?>">
                                    <button type="button" class="btn btn-outline-warning" data-bs-toggle="modal" data-bs-target="#aiSubjectModal" title="Use AI Suggestions for Variant B">
                                        <i class="fa-solid fa-wand-magic-sparkles"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Test Sample Size (%)</label>
                                    <input type="number" name="ab_split_percent" min="10" max="50" step="5" class="form-control form-control-sm" value="<?php echo $campaign->ab_split_percent ?? 20; ?>">
                                    <div class="form-text small">Split test across 10-50% of the audience. Winner will be auto-sent to remaining contacts.</div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold">Winning Metric</label>
                                    <select name="ab_winner_metric" class="form-select form-select-sm">
                                        <option value="opens" <?php echo (($campaign->ab_winner_metric ?? 'opens') === 'opens') ? 'selected' : ''; ?>>Highest Open Rate</option>
                                        <option value="clicks" <?php echo (($campaign->ab_winner_metric ?? '') === 'clicks') ? 'selected' : ''; ?>>Highest Click-Through Rate</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="guided-step-nav d-none justify-content-between mt-3 pt-2 border-top">
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="jumpToCampaignStep(2);"><i class="fa-solid fa-arrow-left me-1"></i>Back: Domain &amp; Mail</button>
                            <button type="button" class="btn btn-primary btn-sm px-3" onclick="jumpToCampaignStep(4);">Next: Template &amp; Content <i class="fa-solid fa-arrow-right ms-1"></i></button>
                        </div>
                    </div>
                </div>

                <!-- STEP 4: Template & Content Editor (Untouched Editor & Template Loader) -->
                <div class="campaign-step-card" id="step-card-4" data-step="4">
                <div class="card border-0 shadow-sm mb-4" id="email-editor-card">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-envelope-open-text me-2"></i>4. Email Content & Design</h6>
                        <div class="d-flex align-items-center gap-2">
                            <!-- Editor mode tabs in header -->
                            <ul class="nav nav-pills nav-sm mb-0" id="editor-mode-tabs" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link active py-1 px-3 small fw-bold" id="tab-visual-btn" data-bs-toggle="pill" data-bs-target="#tab-visual" type="button" role="tab" aria-selected="true">
                                        <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Visual
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link py-1 px-3 small fw-bold" id="c-html-tab" data-bs-toggle="pill" data-bs-target="#tab-c-html" type="button" role="tab" aria-selected="false">
                                        <i class="fa-solid fa-code me-1"></i>HTML Source
                                    </button>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <button class="nav-link py-1 px-3 small fw-bold" id="c-plain-tab" data-bs-toggle="pill" data-bs-target="#tab-c-plain" type="button" role="tab" aria-selected="false">
                                        <i class="fa-solid fa-align-left me-1"></i>Plain Text
                                    </button>
                                </li>
                            </ul>
                            <!-- Load Template dropdown -->
                            <div class="dropdown">
                                <button class="btn btn-outline-secondary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fa-solid fa-file-import me-1"></i>Load Template
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end" style="max-height: 360px; overflow-y: auto;">
                                    <?php foreach ($templates as $t): ?>
                                        <li>
                                            <a class="dropdown-item btn-load-tpl d-flex justify-content-between align-items-center gap-2" href="#"
                                               data-id="<?php echo $t->template_id; ?>"
                                               data-subject="<?php echo htmlspecialchars($t->subject_default ?? ''); ?>"
                                               data-intent="<?php echo htmlspecialchars($t->communication_intent ?? 'promotional'); ?>"
                                               data-pdf-path="<?php echo htmlspecialchars($t->pdf_attachment_path ?? ''); ?>"
                                               data-pdf-name="<?php echo htmlspecialchars($t->pdf_attachment_name ?? ''); ?>"
                                               data-video-url="<?php echo htmlspecialchars($t->video_url ?? ''); ?>"
                                               data-video-title="<?php echo htmlspecialchars($t->video_title ?? ''); ?>"
                                               data-html="<?php echo htmlspecialchars($t->html_content); ?>"
                                               data-plain="<?php echo htmlspecialchars($t->plain_text_content); ?>">
                                                <span><?php echo htmlspecialchars($t->name); ?></span>
                                                <span class="d-flex align-items-center gap-1">
                                                    <?php if (!empty($t->pdf_attachment_path)): ?>
                                                        <span class="badge bg-danger-subtle text-danger" style="font-size:0.65rem;">PDF</span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($t->video_url)): ?>
                                                        <span class="badge bg-info-subtle text-info" style="font-size:0.65rem;">Video</span>
                                                    <?php endif; ?>
                                                    <?php if (($t->communication_intent ?? '') === 'personal_style'): ?>
                                                        <span class="badge bg-success-subtle text-success" style="font-size:0.68rem;">Personal Inbox</span>
                                                    <?php endif; ?>
                                                </span>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <!-- Merge tags picker bar -->
                        <div class="px-3 pt-3 pb-2 border-bottom bg-light d-flex flex-wrap align-items-center gap-1">
                            <span class="small fw-bold text-muted me-2"><i class="fa-solid fa-tags me-1"></i>Insert merge tag:</span>
                            <?php foreach ($merge_tags as $tag => $label): ?>
                                <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2 btn-insert-camp-tag" data-tag="<?php echo htmlspecialchars($tag); ?>" title="<?php echo htmlspecialchars($label); ?>" style="font-size: 0.75rem;">
                                    <code><?php echo htmlspecialchars($tag); ?></code>
                                </button>
                            <?php endforeach; ?>
                        </div>

                        <!-- Tab Panes -->
                        <div class="tab-content">

                            <!-- ===== TAB: VISUAL EDITOR ===== -->
                            <div class="tab-pane fade show active" id="tab-visual" role="tabpanel">
                                <div class="d-flex" style="height:540px;">

                                    <!-- Block Palette (left) -->
                                    <div id="block-palette" style="width:170px;min-width:170px;border-right:1px solid #e2e8f0;overflow-y:auto;padding:10px;background:#f8fafc;">
                                        <div class="text-muted small fw-bold mb-2 text-uppercase" style="font-size:0.68rem;letter-spacing:.05em;">Blocks</div>
                                        <div class="d-grid gap-1">
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="header" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-heading me-1 text-primary"></i>Header
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="hero" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-star me-1 text-warning"></i>Hero Text
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="text" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-paragraph me-1 text-secondary"></i>Text Block
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="image" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-image me-1 text-success"></i>Image
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="button" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-hand-pointer me-1 text-info"></i>Button / CTA
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="divider" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-minus me-1 text-secondary"></i>Divider
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="columns" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-table-columns me-1 text-purple"></i>2-Column
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm text-start py-1 px-2 ve-add-block" data-block-type="footer" style="font-size:0.78rem;">
                                                <i class="fa-solid fa-link-slash me-1 text-danger"></i>Unsub Footer
                                            </button>
                                        </div>
                                        <hr class="my-2">
                                        <div class="text-muted small fw-bold mb-1 text-uppercase" style="font-size:0.68rem;letter-spacing:.05em;">Actions</div>
                                        <button type="button" class="btn btn-outline-danger btn-sm w-100 py-1" id="ve-clear-canvas" style="font-size:0.75rem;">
                                            <i class="fa-solid fa-trash-can me-1"></i>Clear All
                                        </button>
                                    </div>

                                    <!-- Canvas (right) -->
                                    <div id="email-canvas" style="flex:1;overflow-y:auto;padding:16px;background:#f0f4f8;">
                                        <div id="canvas-empty-hint" class="text-center text-muted py-5" style="pointer-events:none;">
                                            <i class="fa-solid fa-wand-magic-sparkles fa-2x mb-3 opacity-25"></i>
                                            <div class="small">Click a block on the left to add it to your email canvas.</div>
                                        </div>
                                        <div id="canvas-blocks"></div>
                                    </div>
                                </div>
                            </div>

                            <!-- ===== TAB: HTML SOURCE ===== -->
                            <div class="tab-pane fade" id="tab-c-html" role="tabpanel">
                                <div class="p-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                        <span class="small fw-bold text-muted"><i class="fa-solid fa-code me-1"></i>Email HTML Source</span>
                                        <button type="button" class="btn btn-outline-success btn-sm shadow-sm" id="btn-convert-raw-to-html">
                                            <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Convert Text / Draft to Clean Email HTML
                                        </button>
                                    </div>
                                    <textarea name="html_content" id="camp_html" rows="20" class="form-control font-monospace small"><?php echo htmlspecialchars($campaign->html_content ?? CampaignTemplate::getPrebuiltTemplateAnnouncement()); ?></textarea>
                                    <div class="form-text small mt-1 text-muted"><i class="fa-solid fa-circle-info me-1"></i>Paste plain text or raw HTML above and click <strong>Convert Text to Clean Email HTML</strong> to auto-wrap it into a responsive, mobile-optimized template with RFC 8058 unsubscribe tags.</div>
                                </div>
                            </div>

                            <!-- ===== TAB: PLAIN TEXT ===== -->
                            <div class="tab-pane fade" id="tab-c-plain" role="tabpanel">
                                <div class="p-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                        <span class="small fw-bold text-muted"><i class="fa-solid fa-align-left me-1"></i>Plain Text Alternative</span>
                                        <div class="d-flex gap-2">
                                            <button type="button" class="btn btn-outline-success btn-sm shadow-sm" id="btn-convert-plain-to-html">
                                                <i class="fa-solid fa-wand-magic-sparkles me-1"></i>Convert Plain Text to Email HTML
                                            </button>
                                            <button type="button" class="btn btn-outline-primary btn-sm" id="btn-sync-camp-plain">
                                                <i class="fa-solid fa-arrows-rotate me-1"></i>Auto-Sync from HTML
                                            </button>
                                        </div>
                                    </div>
                                    <textarea name="plain_text_content" id="camp_plain" rows="20" class="form-control font-monospace small"><?php echo htmlspecialchars($campaign->plain_text_content ?? ''); ?></textarea>
                                    <div class="form-text small mt-1 text-muted"><i class="fa-solid fa-circle-info me-1"></i>Draft your email text here and click <strong>Convert Plain Text to Email HTML</strong> to generate professional email markup automatically.</div>
                                </div>
                            </div>

                        </div><!-- /.tab-content -->

                        <!-- Media Attachments Bar (PDF & Video) -->
                        <div class="p-3 border-top bg-light">
                            <div class="row g-3 align-items-start">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold mb-1"><i class="fa-solid fa-file-pdf text-danger me-1"></i>PDF Attachment (Optional, max 5 MB)</label>
                                    <input type="file" name="pdf_file" id="camp_pdf_file" class="form-control form-control-sm" accept=".pdf,application/pdf">
                                    <div id="camp-pdf-current" class="mt-2 small <?php echo empty($campaign->pdf_attachment_path) ? 'd-none' : ''; ?>">
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1">
                                            <i class="fa-solid fa-paperclip me-1"></i><span id="camp-pdf-label"><?php echo htmlspecialchars((string)($campaign->pdf_attachment_name ?? basename((string)($campaign->pdf_attachment_path ?? '')))); ?></span>
                                        </span>
                                        <label class="form-check-label text-danger ms-2 small">
                                            <input type="checkbox" name="remove_pdf" id="camp_remove_pdf" value="1" class="form-check-input me-1">Remove PDF
                                        </label>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold mb-1"><i class="fa-solid fa-video text-primary me-1"></i>Video Option (Paste URL or Upload MP4, max 100 MB)</label>
                                    <div class="row g-1 mb-1">
                                        <div class="col-7">
                                            <input type="url" name="video_url" id="camp_video_url" class="form-control form-control-sm" placeholder="Video URL (https://...)" value="<?php echo htmlspecialchars((string)($campaign->video_url ?? '')); ?>">
                                        </div>
                                        <div class="col-5">
                                            <input type="text" name="video_title" id="camp_video_title" class="form-control form-control-sm" placeholder="Button Title (both URL & MP4)" value="<?php echo htmlspecialchars((string)($campaign->video_title ?? '')); ?>">
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <input type="file" name="video_file" id="camp_video_file" class="form-control form-control-sm" style="max-width: 210px;" accept="video/mp4,video/webm,video/quicktime">
                                        <button type="button" class="btn btn-outline-primary btn-xs py-1 px-2" id="btn-camp-insert-video-card">
                                            <i class="fa-solid fa-circle-play me-1"></i>Insert Video Card
                                        </button>
                                        <span class="small text-muted d-none" id="camp-video-upload-status"></span>
                                    </div>
                                    <div class="form-text small text-muted mt-1">Works with <strong>either</strong> a pasted URL (Zoho/YouTube/Vimeo) <strong>or</strong> an uploaded MP4 (max 100 MB). Button Title applies to both.</div>
                                </div>
                            </div>
                        </div>
                    </div><!-- /.card-body -->
                    <div class="guided-step-nav d-none justify-content-between px-3 pb-3 pt-2 border-top bg-white">
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="jumpToCampaignStep(3);"><i class="fa-solid fa-arrow-left me-1"></i>Back: Subject &amp; Preheader</button>
                        <button type="button" class="btn btn-primary btn-sm px-3" onclick="jumpToCampaignStep(5);">Next: Delivery &amp; Limits <i class="fa-solid fa-arrow-right ms-1"></i></button>
                    </div>
                </div><!-- /#email-editor-card -->
                </div><!-- /#step-card-4 -->

                <!-- STEP 5: Delivery Pacing, Tracking & Safety Limits -->
                <div class="card border-0 shadow-sm mb-4 campaign-step-card" id="step-card-5" data-step="5">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-sliders me-2"></i>5. Delivery Pacing, Tracking &amp; Safety Limits</h6>
                            <div class="small text-muted mt-1" id="delivery-settings-summary-text">120s per-domain gap &bull; Warm-Up ON &bull; Opens &amp; Clicks Tracked</div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-toggle-delivery-settings" onclick="toggleDeliverySettingsBody();">
                                <i class="fa-solid fa-chevron-down me-1"></i>Customize
                            </button>
                            <span class="badge bg-light text-secondary border">Step 5 of 5</span>
                        </div>
                    </div>
                    <div class="card-body d-none" id="delivery-settings-body">
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">
                                    <i class="fa-solid fa-stopwatch text-warning me-1"></i>Dispatch Pacing (Per-Domain Gap)
                                </label>
                                <?php $minPacingUi = (($campaign->campaign_category ?? 'marketing_optin') === 'cold_outreach') ? 120 : 15; ?>
                                <div class="input-group">
                                    <input type="number" min="<?php echo $minPacingUi; ?>" step="5" name="send_interval_seconds" id="send_interval_seconds" class="form-control" value="<?php echo htmlspecialchars($campaign->send_interval_seconds ?? '120'); ?>" required>
                                    <span class="input-group-text bg-light text-muted small">Sec</span>
                                </div>
                                <div class="form-text small text-muted" id="pacing-hint-text"><i class="fa-solid fa-shield-halved text-success me-1"></i>Opt-in min 15s/domain; Cold B2B strictly &ge;120s/domain.</div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Daily Campaign Send Limit</label>
                                <input type="number" min="10" max="50000" name="daily_send_limit" id="daily_send_limit" class="form-control" placeholder="Auto (Warmup / Pool Cap)" value="<?php echo htmlspecialchars((string)($campaign->daily_send_limit ?? '')); ?>">
                                <div class="form-text small text-muted">Caps dispatches per 24h window.</div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold">Max Bounce %</label>
                                <input type="number" step="0.1" min="0.5" max="10" name="bounce_pause_threshold" class="form-control" value="<?php echo htmlspecialchars((string)($campaign->bounce_pause_threshold ?? '2.0')); ?>">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold">Max Complaint %</label>
                                <input type="number" step="0.01" min="0.02" max="1" name="complaint_pause_threshold" class="form-control" value="<?php echo htmlspecialchars((string)($campaign->complaint_pause_threshold ?? '0.10')); ?>">
                            </div>
                            <div class="col-md-4">
                                <div class="p-2 border rounded d-flex justify-content-between align-items-center bg-light h-100">
                                    <div>
                                        <div class="fw-semibold small"><i class="fa-solid fa-temperature-arrow-up text-info me-1"></i>Warm-Up Schedule</div>
                                        <div class="text-muted" style="font-size:0.72rem;">Progressive daily caps (50–10k/day).</div>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" name="is_warmup_enabled" id="is_warmup_enabled" value="1" <?php echo (!isset($campaign->is_warmup_enabled) || (int)$campaign->is_warmup_enabled === 1) ? 'checked' : ''; ?>>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-2 border rounded d-flex justify-content-between align-items-center bg-light h-100">
                                    <div>
                                        <div class="fw-semibold small"><i class="fa-solid fa-eye text-success me-1"></i>Track Email Opens</div>
                                        <div class="text-muted" style="font-size:0.72rem;">Updates Opens metric automatically.</div>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input type="hidden" name="track_opens" value="0">
                                        <input class="form-check-input" type="checkbox" name="track_opens" id="track_opens" value="1" <?php echo (!isset($campaign->track_opens) || (int)$campaign->track_opens === 1) ? 'checked' : ''; ?>>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="p-2 border rounded d-flex justify-content-between align-items-center bg-light h-100">
                                    <div>
                                        <div class="fw-semibold small"><i class="fa-solid fa-arrow-pointer text-info me-1"></i>Track Link Clicks</div>
                                        <div class="text-muted" style="font-size:0.72rem;">Updates Clicks metric automatically.</div>
                                    </div>
                                    <div class="form-check form-switch mb-0">
                                        <input type="hidden" name="track_clicks" value="0">
                                        <input class="form-check-input" type="checkbox" name="track_clicks" id="track_clicks" value="1" <?php echo (!isset($campaign->track_clicks) || (int)$campaign->track_clicks === 1) ? 'checked' : ''; ?>>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <script>
                        function syncCategoryPacingGuardrails(cat) {
                            var inp = document.getElementById('send_interval_seconds');
                            var hint = document.getElementById('pacing-hint-text');
                            if (!inp) return;
                            if (cat === 'cold_outreach') {
                                inp.min = '120';
                                if (parseInt(inp.value || '0', 10) < 120) inp.value = '120';
                                if (hint) hint.innerHTML = '<i class="fa-solid fa-shield-halved text-warning me-1"></i>Cold B2B strictly enforces >= 120s per domain.';
                            } else if (cat === 'transactional') {
                                inp.min = '0';
                                if (hint) hint.innerHTML = '<i class="fa-solid fa-bolt text-info me-1"></i>Transactional lane dispatches immediately via isolated queue.';
                            } else {
                                inp.min = '15';
                                if (parseInt(inp.value || '0', 10) < 15) inp.value = '15';
                                if (hint) hint.innerHTML = '<i class="fa-solid fa-shield-halved text-success me-1"></i>Opt-in min 15s per domain (configurable across warmed domains).';
                            }
                            if (typeof updateCampaignFlowUI === 'function') updateCampaignFlowUI();
                        }
                        function toggleDeliverySettingsBody(forceOpen) {
                            var body = document.getElementById('delivery-settings-body');
                            var btn = document.getElementById('btn-toggle-delivery-settings');
                            if (!body) return;
                            var shouldOpen = (typeof forceOpen === 'boolean') ? forceOpen : body.classList.contains('d-none');
                            body.classList.toggle('d-none', !shouldOpen);
                            if (btn) {
                                btn.innerHTML = shouldOpen
                                    ? '<i class="fa-solid fa-chevron-up me-1"></i>Hide'
                                    : '<i class="fa-solid fa-chevron-down me-1"></i>Customize';
                            }
                        }
                        </script>
                        <div class="guided-step-nav d-none justify-content-start mt-3 pt-2 border-top">
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="jumpToCampaignStep(4);"><i class="fa-solid fa-arrow-left me-1"></i>Back: Template &amp; Content</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right 4 Cols: Sticky Readiness Summary, Deliverability & Launch Action Center -->
            <div class="col-lg-4">
                <div style="position: sticky; top: 1rem;">
                <!-- Visual Deliverability Health Meter & Quality Gate Action Card -->
                <div class="card border-0 shadow-sm mb-4 border-start border-4 border-primary">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <div class="d-flex align-items-center gap-2">
                            <h6 class="fw-bold mb-0 text-primary"><i class="fa-solid fa-shield-halved me-2"></i>Deliverability Intelligence</h6>
                        </div>
                        <a href="index.php?route=email_campaigns/alerts" class="badge bg-warning text-dark text-decoration-none">Alert Center</a>
                    </div>
                    <div class="card-body">
                        <?php if ($campaign && !empty($campaign->approved_snapshot_hash)): ?>
                            <div class="alert alert-success py-2 mb-3 small d-flex align-items-center gap-2">
                                <i class="fa-solid fa-lock text-success fs-5"></i>
                                <div>
                                    <strong>Campaign Approved & Snapshot Locked</strong><br>
                                    <code class="text-dark small">SHA-256: <?php echo substr($campaign->approved_snapshot_hash, 0, 16); ?>...</code>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Visual Deliverability Health Meter (0-100 Score Gauge) -->
                        <div class="p-3 mb-3 bg-light rounded-3 border text-center" id="health-meter-box">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="small fw-bold text-uppercase text-muted" style="letter-spacing: 0.05em; font-size: 0.72rem;">Deliverability Health Score</span>
                                <span class="badge bg-secondary" id="health-meter-badge">Audit Pending</span>
                            </div>

                            <div class="d-flex align-items-center justify-content-center my-2 gap-3">
                                <div class="position-relative d-inline-flex align-items-center justify-content-center" style="width: 100px; height: 100px;">
                                    <svg width="100" height="100" viewBox="0 0 100 100" style="transform: rotate(-90deg);">
                                        <circle cx="50" cy="50" r="42" fill="none" stroke="#e2e8f0" stroke-width="8"></circle>
                                        <circle id="meter-circle" cx="50" cy="50" r="42" fill="none" stroke="#64748b" stroke-width="8" stroke-dasharray="263.89" stroke-dashoffset="263.89" stroke-linecap="round" style="transition: stroke-dashoffset 0.8s ease, stroke 0.4s ease;"></circle>
                                    </svg>
                                    <div class="position-absolute text-center">
                                        <div class="fs-3 fw-bold lh-1 text-dark" id="meter-score-text">--</div>
                                        <small class="text-muted" style="font-size: 0.65rem;">/ 100</small>
                                    </div>
                                </div>
                                <div class="text-start small">
                                    <div class="mb-1"><i class="fa-solid fa-shield text-primary me-1"></i><strong>20</strong> Rules Checked</div>
                                    <div class="mb-1"><span class="badge bg-danger rounded-pill me-1" id="meter-blocks-count">0</span> Blockers</div>
                                    <div><span class="badge bg-warning text-dark rounded-pill me-1" id="meter-warnings-count">0</span> Warnings</div>
                                </div>
                            </div>
                            <div class="small text-muted mt-1" id="meter-status-note">Run preflight check to calculate real-time deliverability score.</div>
                        </div>

                        <!-- Action Buttons -->
                        <div class="d-grid gap-2 mb-3">
                            <button type="button" class="btn btn-primary btn-sm shadow-sm" id="btn-run-audit" data-campaign-id="<?php echo $campaign ? $campaign->campaign_id : 0; ?>">
                                <i class="fa-solid fa-stethoscope me-1"></i>Run Preflight Engine (D-001 - D-020)
                            </button>
                            <button type="button" class="btn btn-outline-dark btn-sm shadow-sm" id="btn-open-test-preview">
                                <i class="fa-solid fa-magnifying-glass-chart text-danger me-1"></i>1-Click Test Preview & Spam Scanner
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="modal" data-bs-target="#testSendModal">
                                <i class="fa-solid fa-paper-plane me-1"></i>Quick Send Test Email
                            </button>
                        </div>

                        <!-- Audit Results Accordion / Breakdown -->
                        <div id="audit-results-card" style="display: none;" class="p-3 bg-light rounded border mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold small mb-0" id="audit-status-heading">Preflight Status</h6>
                                <div class="btn-group btn-group-sm" role="group" id="pillar-filter-group">
                                    <button type="button" class="btn btn-outline-secondary py-0 px-2 active" data-pillar="all">All</button>
                                    <button type="button" class="btn btn-outline-secondary py-0 px-2" data-pillar="auth">Auth</button>
                                    <button type="button" class="btn btn-outline-secondary py-0 px-2" data-pillar="legal">Legal</button>
                                    <button type="button" class="btn btn-outline-secondary py-0 px-2" data-pillar="content">Content</button>
                                </div>
                            </div>
                            <div id="audit-checklist-items" class="small"></div>
                        </div>

                        <!-- Campaign Flow Quick Summary -->
                        <div class="p-2 mb-3 bg-light rounded border small" id="sidebar-flow-summary">
                            <div class="fw-bold text-dark mb-1"><i class="fa-solid fa-list-check text-primary me-1"></i>Campaign Flow Summary</div>
                            <div class="d-flex justify-content-between py-1 border-bottom"><span class="text-muted">Audience:</span><span class="fw-semibold text-end text-truncate ms-2" style="max-width: 175px;" id="sum-audience">Not selected</span></div>
                            <div class="d-flex justify-content-between py-1 border-bottom"><span class="text-muted">Sender:</span><span class="fw-semibold text-end text-truncate ms-2" style="max-width: 175px;" id="sum-sender">--</span></div>
                            <div class="d-flex justify-content-between py-1 border-bottom"><span class="text-muted">Subject:</span><span class="fw-semibold text-end text-truncate ms-2" style="max-width: 175px;" id="sum-subject">Not entered</span></div>
                            <div class="d-flex justify-content-between pt-1"><span class="text-muted">Delivery:</span><span class="fw-semibold text-end text-truncate ms-2" style="max-width: 175px;" id="sum-delivery">120s &bull; Warm-up</span></div>
                        </div>

                        <div class="d-grid gap-2">
                            <button type="submit" class="btn btn-primary shadow-sm" onclick="var l=document.getElementById('launch_after_save'); if(l) l.value='0';"><i class="fa-solid fa-floppy-disk me-2"></i>Save Draft</button>

                            <?php if ($campaign && in_array($campaign->status, ['draft', 'needs_review'])): ?>
                                <button type="button" class="btn btn-outline-success shadow-sm" id="btn-approve-snapshot" data-campaign-id="<?php echo $campaign->campaign_id; ?>">
                                    <i class="fa-solid fa-stamp me-2"></i>Approve Campaign Snapshot
                                </button>
                            <?php endif; ?>

                            <?php if (!$campaign || in_array($campaign->status, ['draft', 'approved', 'scheduled', 'failed'])): ?>
                                <button type="button" class="btn btn-success shadow-sm" id="btn-launch-campaign" data-campaign-id="<?php echo $campaign->campaign_id ?? 0; ?>">
                                    <i class="fa-solid fa-rocket me-2"></i><?php echo $campaign ? 'Verify & Launch Campaign' : 'Save & Launch Campaign'; ?>
                                </button>
                            <?php endif; ?>

                            <?php if ($campaign && in_array($campaign->status, ['queued', 'sending'])): ?>
                                <button type="button" class="btn btn-primary shadow-sm" onclick="document.getElementById('form-process-queue').submit();">
                                    <i class="fa-solid fa-bolt me-2"></i>Process Queue Now
                                </button>
                                <button type="button" class="btn btn-warning shadow-sm" onclick="if(confirm('Pause this campaign?')) document.getElementById('form-pause-campaign').submit();">
                                    <i class="fa-solid fa-pause me-2"></i>Pause Campaign
                                </button>
                            <?php endif; ?>

                            <?php if ($campaign && $campaign->status === 'paused'): ?>
                                <button type="button" class="btn btn-info text-white shadow-sm" onclick="document.getElementById('form-resume-campaign').submit();">
                                    <i class="fa-solid fa-play me-2"></i>Resume Campaign
                                </button>
                            <?php endif; ?>

                            <?php if ($campaign && in_array($campaign->status, ['queued', 'sending', 'paused'])): ?>
                                <button type="button" class="btn btn-outline-danger btn-sm shadow-sm" onclick="if(confirm('Cancel campaign and discard remaining queue?')) document.getElementById('form-cancel-campaign').submit();">
                                    <i class="fa-solid fa-xmark me-2"></i>Cancel Campaign
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Live Mini Preview -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                        <span class="small fw-bold text-muted"><i class="fa-solid fa-eye me-1"></i>Mini Preview</span>
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none small" id="btn-mini-preview-popout">Full Screen Preview</button>
                    </div>
                    <div class="card-body p-2 bg-light">
                        <iframe id="camp-preview-frame" style="width: 100%; height: 350px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff;" sandbox="allow-same-origin"></iframe>
                    </div>
                </div>
                </div><!-- /sticky wrapper -->
            </div>
        </div>
    </form>
</div>

<?php if ($campaign): ?>
<form id="form-process-queue" method="POST" action="index.php?route=email_campaigns/queueProcess" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
    <input type="hidden" name="campaign_id" value="<?php echo $campaign->campaign_id; ?>">
</form>
<form id="form-pause-campaign" method="POST" action="index.php?route=email_campaigns/campaignPause" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
    <input type="hidden" name="campaign_id" value="<?php echo $campaign->campaign_id; ?>">
</form>
<form id="form-resume-campaign" method="POST" action="index.php?route=email_campaigns/campaignResume" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
    <input type="hidden" name="campaign_id" value="<?php echo $campaign->campaign_id; ?>">
</form>
<form id="form-cancel-campaign" method="POST" action="index.php?route=email_campaigns/campaignCancel" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
    <input type="hidden" name="campaign_id" value="<?php echo $campaign->campaign_id; ?>">
</form>
<?php endif; ?>

<!-- Modal 1: AI Subject Line & Pre-Check Copilot -->
<div class="modal fade" id="aiSubjectModal" tabindex="-1" aria-labelledby="aiSubjectModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light py-3 border-bottom">
                <div class="d-flex align-items-center gap-2">
                    <div class="rounded p-2 bg-primary-subtle text-primary">
                        <i class="fa-solid fa-wand-magic-sparkles"></i>
                    </div>
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="aiSubjectModalLabel">AI Subject Line Copilot & Deliverability Pre-Check</h5>
                        <p class="text-muted small mb-0">Generates 5 high-converting, spam-free subject lines using multi-model intelligence.</p>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-md-7">
                        <label class="form-label small fw-semibold">Campaign Topic / Value Offer <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="ai_topic_input" placeholder="e.g. Q4 Modernization Release & Feature Walkthrough">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold">Desired Copywriting Tone</label>
                        <select class="form-select" id="ai_tone_select">
                            <option value="compelling">Compelling & Benefit-Driven (High Open Rate)</option>
                            <option value="urgent">Urgent & Timeline-Sensitive (Action Oriented)</option>
                            <option value="curiosity">Curiosity & Thought-Provoking (Engagement)</option>
                            <option value="b2b">Executive & B2B Briefing (Enterprise Professional)</option>
                        </select>
                    </div>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div class="small text-muted">
                        <i class="fa-solid fa-shield-check text-success me-1"></i>Enforces spam word filtering, character length limits (30-55 chars), and mobile inbox fit.
                    </div>
                    <button type="button" class="btn btn-primary px-3 shadow-sm" id="btn-generate-ai-subjects">
                        <i class="fa-solid fa-bolt me-1"></i>Generate AI Subjects
                    </button>
                </div>

                <!-- Suggestions Result Container -->
                <div id="ai-subject-results-container">
                    <div class="text-center py-4 text-muted border rounded bg-light" id="ai-subject-placeholder">
                        <i class="fa-solid fa-lightbulb fs-2 text-secondary mb-2"></i>
                        <p class="mb-0">Click <strong>Generate AI Subjects</strong> to craft 5 spam-tested subject line variants tailored to your campaign topic.</p>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <span class="small text-muted me-auto" id="ai-provider-badge"><i class="fa-solid fa-robot me-1"></i>Powered by Universal AI Service (Gemini / Claude / GPT)</span>
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal 2: 1-Click Test Broadcast Preview with Automated Spam Trigger Word Highlighting -->
<div class="modal fade" id="testPreviewModal" tabindex="-1" aria-labelledby="testPreviewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-light py-3 border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="d-flex align-items-center gap-2">
                    <div class="rounded p-2 bg-danger-subtle text-danger">
                        <i class="fa-solid fa-magnifying-glass-chart"></i>
                    </div>
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="testPreviewModalLabel">1-Click Test Broadcast Preview & Spam Scanner</h5>
                        <p class="text-muted small mb-0">High-fidelity inbox simulator with automated spam trigger phrase detection.</p>
                    </div>
                </div>
                <!-- Device & Highlighter Controls -->
                <div class="d-flex align-items-center gap-3">
                    <div class="btn-group btn-group-sm" role="group">
                        <button type="button" class="btn btn-outline-secondary active" id="btn-view-desktop" title="Desktop View (Full Width)">
                            <i class="fa-solid fa-desktop me-1"></i>Desktop
                        </button>
                        <button type="button" class="btn btn-outline-secondary" id="btn-view-mobile" title="Mobile Inbox View (375px)">
                            <i class="fa-solid fa-mobile-screen-button me-1"></i>Mobile (375px)
                        </button>
                    </div>
                    <div class="form-check form-switch mb-0">
                        <input class="form-check-input" type="checkbox" id="toggle-spam-highlight" checked>
                        <label class="form-check-label small fw-semibold text-danger" for="toggle-spam-highlight">Highlight Spam Triggers</label>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
            </div>
            <div class="modal-body p-3 bg-light">
                <!-- Spam Scanner Intelligence Banner -->
                <div class="card border-0 shadow-sm mb-3" id="spam-scanner-summary-card">
                    <div class="card-body p-3">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge fs-6 px-3 py-2" id="spam-score-pill">Score: --</span>
                                <div>
                                    <h6 class="fw-bold mb-0" id="spam-status-headline">Evaluating content against 200+ known spam triggers...</h6>
                                    <small class="text-muted" id="spam-triggers-summary-text">Scan completed across subject line and rendered HTML alternative.</small>
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-1" id="spam-keywords-list"></div>
                        </div>
                    </div>
                </div>

                <!-- Inbox Header Card -->
                <div class="card border-0 shadow-sm mb-3">
                    <div class="card-body p-3">
                        <div class="row g-2 small">
                            <div class="col-md-6">
                                <span class="text-muted">From:</span>
                                <strong id="preview-from-header">Axiora Global &lt;broadcast@mail.axiora.com&gt;</strong>
                            </div>
                            <div class="col-md-6 text-md-end">
                                <span class="text-muted">To:</span>
                                <strong>Jane Doe &lt;jane.doe@example.com&gt;</strong> (Sample Recipient)
                            </div>
                            <div class="col-12 mt-2 pt-2 border-top">
                                <span class="text-muted me-1">Subject:</span>
                                <span class="fw-bold fs-6" id="preview-subject-header">--</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Simulated Email Display Container -->
                <div class="d-flex justify-content-center">
                    <div id="simulated-device-frame" style="width: 100%; transition: width 0.3s ease; background: #fff; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.08); overflow: hidden; min-height: 480px;">
                        <iframe id="test-preview-iframe" style="width: 100%; height: 480px; border: none; background: #fff;" sandbox="allow-same-origin"></iframe>
                    </div>
                </div>

                <!-- 1-Click Live Test Dispatcher Toolbar -->
                <div class="card border-0 shadow-sm mt-3 border-start border-3 border-success">
                    <div class="card-body p-3">
                        <div class="row g-2 align-items-center">
                            <div class="col-md-5">
                                <h6 class="fw-bold mb-1 text-success"><i class="fa-solid fa-paper-plane me-1"></i>Dispatch 1-Click Test Broadcast</h6>
                                <p class="text-muted small mb-0">Sends complete email with test tokens to inspect in your actual mail client.</p>
                            </div>
                            <div class="col-md-5">
                                <input type="email" class="form-control form-control-sm" id="quick_test_email" placeholder="recipient@example.com" value="<?php echo htmlspecialchars($_SESSION['user_email'] ?? 'admin@axiora.in'); ?>">
                            </div>
                            <div class="col-md-2 d-grid">
                                <button type="button" class="btn btn-success btn-sm shadow-sm" id="btn-quick-dispatch-test">
                                    <i class="fa-solid fa-paper-plane me-1"></i>Send Now
                                </button>
                            </div>
                            <div class="col-12" id="quick-test-feedback"></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close Preview</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Send Test Email (Direct Modal) -->
<div class="modal fade" id="testSendModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="fa-solid fa-paper-plane text-primary me-2"></i>Send Test Email to Self</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-3">
                    Dispatches a live rendering of this campaign with populated test merge tags to your inbox. Verify subject line, layout, and mobile rendering before launching.
                </p>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Test Recipient Email <span class="text-danger">*</span></label>
                    <input type="email" id="modal_test_email" class="form-control" value="<?php echo htmlspecialchars($_SESSION['user_email'] ?? 'admin@axiora.in'); ?>" required>
                </div>
                <div id="test-send-feedback" class="small"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-primary btn-sm" id="btn-dispatch-test" data-campaign-id="<?php echo $campaign ? $campaign->campaign_id : 0; ?>">
                    <i class="fa-solid fa-play me-1"></i>Send Test Email
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Forms: Launch and Approve Campaign Confirmation -->
<?php if ($campaign): ?>
<form method="POST" action="index.php?route=email_campaigns/campaignLaunch" id="launch-form">
    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
    <input type="hidden" name="campaign_id" value="<?php echo $campaign->campaign_id; ?>">
</form>
<form method="POST" action="index.php?route=email_campaigns/campaignApprove" id="approve-form">
    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
    <input type="hidden" name="campaign_id" value="<?php echo $campaign->campaign_id; ?>">
</form>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const htmlArea = document.getElementById('camp_html');
    const plainArea = document.getElementById('camp_plain');
    const previewFrame = document.getElementById('camp-preview-frame');
    const abToggle = document.getElementById('ab_toggle');
    const abContainer = document.getElementById('ab-container');
    const btnSyncPlain = document.getElementById('btn-sync-camp-plain');
    const subjectA = document.getElementById('subject_a');
    const subjectB = document.getElementById('subject_b');
    const subjectCharCount = document.getElementById('subject-char-count');
    const subjectSpamIndicator = document.getElementById('subject-spam-indicator');

    // Known spam phrases for fast client-side typing feedback
    const quickSpamKeywords = [
        '100% free', 'act now', 'buy direct', 'cheap', 'click here', 'click now',
        'earn extra cash', 'fast cash', 'free gift', 'free trial', 'guaranteed',
        'make money', 'no hidden costs', 'risk-free', 'winner', 'miracle', 'urgent'
    ];

    function evaluateSubjectA() {
        if (!subjectA) return;
        const text = subjectA.value.trim();
        const len = text.length;
        if (subjectCharCount) {
            subjectCharCount.textContent = len + ' / 55 chars';
            if (len >= 30 && len <= 55) {
                subjectCharCount.className = 'badge bg-success-subtle text-success small';
            } else if (len > 55) {
                subjectCharCount.className = 'badge bg-warning-subtle text-warning small';
            } else {
                subjectCharCount.className = 'badge bg-secondary-subtle text-secondary small';
            }
        }

        if (subjectSpamIndicator) {
            const lower = text.toLowerCase();
            let found = null;
            for (let kw of quickSpamKeywords) {
                if (lower.includes(kw)) {
                    found = kw;
                    break;
                }
            }
            if (found) {
                subjectSpamIndicator.innerHTML = '<span class="text-danger fw-semibold"><i class="fa-solid fa-triangle-exclamation me-1"></i>Spam trigger: "' + found + '"</span>';
            } else {
                subjectSpamIndicator.innerHTML = '';
            }
        }
    }

    if (subjectA) {
        subjectA.addEventListener('input', evaluateSubjectA);
        evaluateSubjectA();
    }

    function updateCampPreview() {
        if (!previewFrame || !htmlArea) return;
        let rendered = htmlArea.value
            .replace(/\{\{\s*first_name(?:\|([^}]+))?\s*\}\}/g, '$1' || 'John')
            .replace(/\{\{\s*last_name\s*\}\}/g, 'Doe')
            .replace(/\{\{\s*company_name\s*\}\}/g, 'Acme Corp')
            .replace(/\{\{\s*unsubscribe_url\s*\}\}/g, '#preview-unsubscribe')
            .replace(/\{\{\s*company_address\s*\}\}/g, 'Axiora Global Solutions, Cyber City, Hyderabad, India')
            .replace(/\{\{\s*current_year\s*\}\}/g, '2026');

        const doc = previewFrame.contentDocument || previewFrame.contentWindow.document;
        doc.open();
        doc.write(rendered);
        doc.close();
    }

    if (htmlArea) {
        htmlArea.addEventListener('input', updateCampPreview);
        updateCampPreview();
    }

    if (abToggle && abContainer) {
        abToggle.addEventListener('change', function() {
            abContainer.style.display = this.checked ? 'block' : 'none';
        });
    }

    // Insert Merge Tag
    document.querySelectorAll('.btn-insert-camp-tag').forEach(btn => {
        btn.addEventListener('click', function() {
            const tag = this.getAttribute('data-tag');
            const start = htmlArea.selectionStart;
            const end = htmlArea.selectionEnd;
            htmlArea.value = htmlArea.value.substring(0, start) + tag + htmlArea.value.substring(end);
            htmlArea.focus();
            htmlArea.selectionStart = htmlArea.selectionEnd = start + tag.length;
            updateCampPreview();
        });
    });

    // Auto sync plain text
    if (btnSyncPlain) {
        btnSyncPlain.addEventListener('click', function() {
            let text = htmlArea.value
                .replace(/<style[^>]*>.*?<\/style>/gis, '')
                .replace(/<script[^>]*>.*?<\/script>/gis, '')
                .replace(/<a\s+[^>]*href=["']([^"']*)["'][^>]*>(.*?)<\/a>/gis, '$2 ($1)')
                .replace(/<\/(h[1-6]|p|div|tr)>/gi, '\n\n')
                .replace(/<br\s*\/?>/gi, '\n')
                .replace(/<li[^>]*>/gi, '• ')
                .replace(/<\/li>/gi, '\n');
            const temp = document.createElement('div');
            temp.innerHTML = text;
            plainArea.value = (temp.textContent || temp.innerText || '').trim();
        });
    }

    // Convert Plain Text / Draft into Clean, Responsive Email HTML
    function convertRawTextToEmailHtml(rawText) {
        if (!rawText || !rawText.trim()) return '';

        const trimmed = rawText.trim();
        const hasFullTable = /<table[^>]*role=["']presentation["']/i.test(trimmed);

        if (hasFullTable) {
            let out = trimmed;
            if (!/\{\{\s*unsubscribe_url\s*\}\}/i.test(out)) {
                const footer = '\n\n<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:20px;border-top:1px solid #e2e8f0;padding-top:16px;text-align:center;font-size:12px;color:#64748b;">' +
                    '<tr><td>{{company_address}}</td></tr>' +
                    '<tr><td style="padding-top:6px;"><a href="{{unsubscribe_url}}" style="color:#475569;text-decoration:underline;">Unsubscribe</a></td></tr>' +
                    '</table>';
                if (/<\/body>/i.test(out)) {
                    out = out.replace(/<\/body>/i, footer + '</body>');
                } else {
                    out += footer;
                }
            }
            return out;
        }

        const lines = trimmed.split(/\r?\n/);
        let htmlLines = [];
        let inList = false;

        for (let i = 0; i < lines.length; i++) {
            let line = lines[i].trim();
            if (!line) {
                if (inList) {
                    htmlLines.push('</ul>');
                    inList = false;
                }
                continue;
            }

            // Detect Bullet points
            if (/^[•\-\*\+]\s+/.test(line)) {
                if (!inList) {
                    htmlLines.push('<ul style="margin:8px 0 16px 20px;padding:0;color:#334155;font-size:15px;line-height:1.6;">');
                    inList = true;
                }
                let itemText = line.replace(/^[•\-\*\+]\s+/, '');
                itemText = itemText.replace(/(https?:\/\/[^\s]+)/g, '<a href="$1" style="color:#2563eb;text-decoration:underline;">$1</a>');
                htmlLines.push('<li style="margin-bottom:6px;">' + itemText + '</li>');
                continue;
            } else if (inList) {
                htmlLines.push('</ul>');
                inList = false;
            }

            // Detect Headings (# or <title> or ALL-CAPS short line)
            if (/^#+\s+/.test(line)) {
                let hText = line.replace(/^#+\s+/, '');
                htmlLines.push('<h2 style="color:#0f172a;font-size:20px;font-weight:700;margin:24px 0 12px 0;line-height:1.3;">' + hText + '</h2>');
                continue;
            }

            // Linkify URLs
            line = line.replace(/(https?:\/\/[^\s]+)/g, '<a href="$1" style="color:#2563eb;font-weight:600;text-decoration:underline;">$1</a>');

            // Regular paragraph
            htmlLines.push('<p style="margin:0 0 14px 0;color:#334155;font-size:15px;line-height:1.6;">' + line + '</p>');
        }

        if (inList) {
            htmlLines.push('</ul>');
        }

        const bodyContent = htmlLines.join('\n');
        const intentEl = document.getElementById('communication_intent');
        const intent = intentEl ? intentEl.value : 'promotional';

        if (intent === 'personal_style') {
            return `<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Message</title>
</head>
<body style="margin:0;padding:0;background-color:#ffffff;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1e293b;">
    <div style="width:100%;padding:8px 4px;font-size:15px;line-height:1.65;color:#1e293b;">
${bodyContent}
    </div>
</body>
</html>`;
        }

        return `<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Email Broadcast</title>
</head>
<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f1f5f9;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:820px;background-color:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.08);">
                    <!-- Brand Header -->
                    <tr>
                        <td style="padding:24px 32px 16px;border-bottom:1px solid #f1f5f9;">
                            <span style="font-size:18px;font-weight:700;color:#0f172a;letter-spacing:-0.02em;">Axiora Global</span>
                        </td>
                    </tr>
                    <!-- Main Body -->
                    <tr>
                        <td style="padding:28px 32px;">
${bodyContent}
                        </td>
                    </tr>
                    <!-- Compliance Footer -->
                    <tr>
                        <td style="padding:20px 32px;background-color:#f8fafc;border-top:1px solid #e2e8f0;text-align:center;font-size:12px;color:#64748b;line-height:1.5;">
                            <div>{{company_address}}</div>
                            <div style="margin-top:8px;">
                                You received this email because you are a registered subscriber.
                                <br>
                                <a href="{{unsubscribe_url}}" style="color:#475569;text-decoration:underline;">Unsubscribe</a>
                            </div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>`;
    }

    const btnConvertRaw = document.getElementById('btn-convert-raw-to-html');
    if (btnConvertRaw) {
        btnConvertRaw.addEventListener('click', function() {
            const raw = htmlArea.value.trim();
            if (!raw) {
                alert('Please enter or paste some text or email draft into the HTML Source area first.');
                return;
            }
            const formatted = convertRawTextToEmailHtml(raw);
            htmlArea.value = formatted;
            updateCampPreview();
            if (typeof veParseHtmlToBlocks === 'function') {
                const parsed = veParseHtmlToBlocks(formatted);
                if (parsed && parsed.length && window.emailBlocks) {
                    window.emailBlocks = parsed;
                    if (typeof veRenderCanvas === 'function') veRenderCanvas();
                }
            }
            alert('Text converted into clean, responsive email HTML with compliant unsubscribe tags!');
        });
    }

    const btnConvertPlain = document.getElementById('btn-convert-plain-to-html');
    if (btnConvertPlain) {
        btnConvertPlain.addEventListener('click', function() {
            const raw = plainArea.value.trim();
            if (!raw) {
                alert('Please enter or paste text into the Plain Text area first.');
                return;
            }
            const formatted = convertRawTextToEmailHtml(raw);
            htmlArea.value = formatted;
            updateCampPreview();
            if (typeof window.veResetBlocks === 'function') {
                window.veResetBlocks([], false);
            }
            // Switch to HTML tab to show user
            const htmlTabBtn = document.getElementById('c-html-tab');
            if (htmlTabBtn) {
                const tab = new bootstrap.Tab(htmlTabBtn);
                tab.show();
            }
            alert('Plain text converted to clean email HTML! You can inspect the HTML code or preview below.');
        });
    }

    // Load starter template – sync HTML, plain text, subject, intent, and visual canvas cleanly
    document.querySelectorAll('.btn-load-tpl').forEach(item => {
        item.addEventListener('click', function(e) {
            e.preventDefault();
            const tplId   = this.getAttribute('data-id') || '';
            const html    = this.getAttribute('data-html') || '';
            const plain   = this.getAttribute('data-plain') || '';
            const subject = this.getAttribute('data-subject') || '';
            const intent  = this.getAttribute('data-intent') || '';
            const pdfPath = this.getAttribute('data-pdf-path') || '';
            const pdfName = this.getAttribute('data-pdf-name') || '';
            const vidUrl  = this.getAttribute('data-video-url') || '';
            const vidTitle = this.getAttribute('data-video-title') || '';

            const tplIdInput = document.getElementById('camp_template_id');
            if (tplIdInput) tplIdInput.value = tplId;

            const pdfPathInput = document.getElementById('camp_pdf_path');
            const pdfNameInput = document.getElementById('camp_pdf_name');
            const pdfWrap = document.getElementById('camp-pdf-current');
            const pdfLabel = document.getElementById('camp-pdf-label');
            const removePdfChk = document.getElementById('camp_remove_pdf');
            if (pdfPathInput) pdfPathInput.value = pdfPath;
            if (pdfNameInput) pdfNameInput.value = pdfName;
            if (removePdfChk) removePdfChk.checked = false;
            if (pdfWrap && pdfLabel) {
                if (pdfPath) {
                    pdfLabel.textContent = pdfName || pdfPath.split('/').pop();
                    pdfWrap.classList.remove('d-none');
                } else {
                    pdfWrap.classList.add('d-none');
                }
            }
            const vidUrlEl = document.getElementById('camp_video_url');
            const vidTitleEl = document.getElementById('camp_video_title');
            if (vidUrlEl && vidUrl) vidUrlEl.value = vidUrl;
            if (vidTitleEl && vidTitle) vidTitleEl.value = vidTitle;

            htmlArea.value  = html;
            plainArea.value = plain;

            if (subject && subjectA) {
                subjectA.value = subject;
                evaluateSubjectA();
            }

            const intentEl = document.getElementById('communication_intent');
            if (intent && intentEl) {
                intentEl.value = intent;
            }

            updateCampPreview();

            // Only seed visual canvas for templates built with Raptor Visual Editor; preserve all custom HTML templates intact
            let parsed = [];
            if (html.indexOf('data-raptor-ve="1"') !== -1 && typeof window.veParseHtmlToBlocks === 'function') {
                parsed = window.veParseHtmlToBlocks(html) || [];
            }
            if (typeof window.veResetBlocks === 'function') {
                window.veResetBlocks(parsed, false);
            }

            // Switch to HTML Source tab for custom/personal templates so exact HTML is preserved and visible
            if (!parsed || parsed.length === 0) {
                const htmlTabBtn = document.getElementById('c-html-tab');
                if (htmlTabBtn && window.bootstrap && bootstrap.Tab) {
                    new bootstrap.Tab(htmlTabBtn).show();
                }
            }
        });
    });

    const btnCampInsertVideo = document.getElementById('btn-camp-insert-video-card');
    if (btnCampInsertVideo) {
        const insertCardHtmlIntoEditor = function(vidUrl, vidTitle) {
            const safeTitle = (vidTitle || '').trim() || 'Watch Video Presentation';
            const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            const cardHtml = '\n<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0;background-color:#0f172a;border-radius:10px;overflow:hidden;">\n  <tr>\n    <td align="center" style="padding:28px 20px;">\n      <a href="' + esc(vidUrl) + '" target="_blank" style="display:inline-block;text-decoration:none;color:#ffffff;">\n        <div style="width:56px;height:56px;line-height:56px;border-radius:50%;background-color:#2563eb;color:#ffffff;font-size:22px;font-weight:bold;margin:0 auto 12px auto;">&#9658;</div>\n        <div style="font-size:17px;font-weight:700;color:#ffffff;margin-bottom:6px;">' + esc(safeTitle) + '</div>\n        <div style="font-size:13px;color:#cbd5e1;">Click here to watch the video</div>\n      </a>\n    </td>\n  </tr>\n</table>\n';

            if (/<\/body>/i.test(htmlArea.value)) {
                htmlArea.value = htmlArea.value.replace(/<\/body>/i, cardHtml + '</body>');
            } else {
                htmlArea.value += cardHtml;
            }
            updateCampPreview();
        };

        btnCampInsertVideo.addEventListener('click', function() {
            const urlInput = document.getElementById('camp_video_url');
            const titleInput = document.getElementById('camp_video_title');
            const fileInput = document.getElementById('camp_video_file');
            const statusEl = document.getElementById('camp-video-upload-status');

            const vidUrl = (urlInput ? urlInput.value : '').trim();
            const vidTitle = (titleInput ? titleInput.value : '').trim() || 'Watch Video Presentation';
            const hasFile = !!(fileInput && fileInput.files && fileInput.files[0]);

            if (hasFile) {
                const file = fileInput.files[0];
                if (file.size > 100 * 1024 * 1024) {
                    alert('Video file exceeds the 100 MB upload limit. Please upload a smaller MP4 or paste a video link.');
                    return;
                }
                const csrfInput = document.querySelector('#campaign-form input[name="csrf_token"]');
                const fd = new FormData();
                if (csrfInput) fd.append('csrf_token', csrfInput.value);
                fd.append('video_file', file);
                fd.append('video_title', vidTitle);

                btnCampInsertVideo.disabled = true;
                btnCampInsertVideo.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Uploading Video...';
                if (statusEl) {
                    statusEl.textContent = 'Uploading ' + file.name + '...';
                    statusEl.className = 'small text-primary';
                }

                fetch('index.php?route=email_campaigns/uploadMediaAjax', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    body: fd
                })
                .then(res => res.text().then(txt => {
                    try { return { ok: res.ok, status: res.status, data: JSON.parse(txt) }; }
                    catch (e) { return { ok: false, status: res.status, data: { error: txt || ('HTTP ' + res.status) } }; }
                }))
                .then(r => {
                    btnCampInsertVideo.disabled = false;
                    btnCampInsertVideo.innerHTML = '<i class="fa-solid fa-circle-play me-1"></i>Insert Video Card';
                    if (!r.ok || !r.data || !r.data.success || !r.data.video_url) {
                        const errTxt = (r.data && r.data.error) ? String(r.data.error).replace(/<[^>]*>/g, ' ').trim() : ('Upload failed (HTTP ' + r.status + ')');
                        if (statusEl) {
                            statusEl.textContent = errTxt;
                            statusEl.className = 'small text-danger';
                        }
                        alert(errTxt);
                        return;
                    }
                    if (urlInput) urlInput.value = r.data.video_url;
                    if (fileInput) fileInput.value = '';
                    if (statusEl) {
                        statusEl.textContent = 'Uploaded & inserted: ' + (vidTitle || r.data.video_title);
                        statusEl.className = 'small text-success';
                    }
                    insertCardHtmlIntoEditor(r.data.video_url, vidTitle);
                })
                .catch(() => {
                    btnCampInsertVideo.disabled = false;
                    btnCampInsertVideo.innerHTML = '<i class="fa-solid fa-circle-play me-1"></i>Insert Video Card';
                    if (statusEl) {
                        statusEl.textContent = 'Network error uploading video.';
                        statusEl.className = 'small text-danger';
                    }
                    alert('Network error uploading video.');
                });
                return;
            }

            if (!vidUrl) {
                alert('Paste a Video URL or select an MP4 file first.');
                return;
            }
            if (statusEl) {
                statusEl.textContent = 'Inserted card: ' + vidTitle;
                statusEl.className = 'small text-success';
            }
            insertCardHtmlIntoEditor(vidUrl, vidTitle);
        });
    }

    // =========================================================================
    // SPRINT 4: AI SUBJECT LINE COPILOT (AiService::generate)
    // =========================================================================
    const btnGenerateAi = document.getElementById('btn-generate-ai-subjects');
    const aiTopicInput = document.getElementById('ai_topic_input');
    const aiToneSelect = document.getElementById('ai_tone_select');
    const aiResultsContainer = document.getElementById('ai-subject-results-container');
    const aiProviderBadge = document.getElementById('ai-provider-badge');

    // Auto-prefill topic when AI modal is opened
    const aiModalEl = document.getElementById('aiSubjectModal');
    if (aiModalEl) {
        aiModalEl.addEventListener('show.bs.modal', function() {
            if (aiTopicInput && !aiTopicInput.value) {
                const campNameInput = document.querySelector('input[name="name"]');
                const existingSub = subjectA ? subjectA.value.trim() : '';
                if (existingSub) {
                    aiTopicInput.value = existingSub;
                } else if (campNameInput && campNameInput.value) {
                    aiTopicInput.value = campNameInput.value.trim();
                }
            }
        });
    }

    if (btnGenerateAi) {
        btnGenerateAi.addEventListener('click', function() {
            const topic = (aiTopicInput ? aiTopicInput.value.trim() : '') || 'Product Update Announcement';
            const tone = aiToneSelect ? aiToneSelect.value : 'compelling';
            const intentEl = document.getElementById('communication_intent');
            const intent = intentEl ? intentEl.value : 'promotional';

            btnGenerateAi.disabled = true;
            btnGenerateAi.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Generating...';
            aiResultsContainer.innerHTML = '<div class="text-center py-4"><i class="fa-solid fa-circle-notch fa-spin fs-3 text-primary mb-2"></i><div class="text-muted small">Generating 5 spam-tested subject lines with deliverability rationale...</div></div>';

            fetch('index.php?route=email_campaigns/aiSubjectLines', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ topic: topic, tone: tone, intent: intent })
            })
            .then(res => res.json())
            .then(data => {
                btnGenerateAi.disabled = false;
                btnGenerateAi.innerHTML = '<i class="fa-solid fa-bolt me-1"></i>Generate AI Subjects';

                if (!data.success || !data.suggestions || data.suggestions.length === 0) {
                    aiResultsContainer.innerHTML = '<div class="alert alert-danger py-2">' + (data.error || 'Failed to generate suggestions.') + '</div>';
                    return;
                }

                if (aiProviderBadge) {
                    aiProviderBadge.innerHTML = '<i class="fa-solid fa-microchip me-1"></i>Engine: ' + (data.provider || 'AI Copilot') + ' (' + data.suggestions.length + ' variants)';
                }

                let html = '<div class="list-group gap-2">';
                data.suggestions.forEach((item, idx) => {
                    html += `
                    <div class="list-group-item list-group-item-action border rounded-3 p-3 position-relative">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle small">${item.angle || 'Variant ' + (idx + 1)}</span>
                            <span class="badge bg-success-subtle text-success small"><i class="fa-solid fa-gauge-high me-1"></i>${item.predicted_strength || 'High Strength'}</span>
                        </div>
                        <h6 class="fw-bold mb-1 text-dark" id="sugg-sub-${idx}">${escapeHtml(item.subject)}</h6>
                        <p class="text-muted small mb-2" id="sugg-pre-${idx}"><span class="fw-semibold">Preview Text:</span> ${escapeHtml(item.preview || 'Open to review latest announcements.')}</p>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary py-1 btn-apply-sub-a" data-idx="${idx}">
                                <i class="fa-solid fa-check me-1"></i>Use as Subject A
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-warning py-1 btn-apply-sub-b" data-idx="${idx}">
                                <i class="fa-solid fa-flask me-1"></i>Use for A/B Test (B)
                            </button>
                        </div>
                    </div>`;
                });
                html += '</div>';
                aiResultsContainer.innerHTML = html;

                // Wire Apply Buttons
                document.querySelectorAll('.btn-apply-sub-a').forEach(btn => {
                    btn.addEventListener('click', function() {
                        const idx = this.getAttribute('data-idx');
                        const sub = document.getElementById('sugg-sub-' + idx).textContent;
                        const pre = document.getElementById('sugg-pre-' + idx).textContent.replace(/^Preview Text:\s*/, '');
                        if (subjectA) {
                            subjectA.value = sub;
                            evaluateSubjectA();
                        }
                        const preInput = document.querySelector('input[name="preheader"]');
                        if (preInput) preInput.value = pre;

                        // Close modal
                        const modalInstance = bootstrap.Modal.getInstance(aiModalEl);
                        if (modalInstance) modalInstance.hide();
                    });
                });

                document.querySelectorAll('.btn-apply-sub-b').forEach(btn => {
                    btn.addEventListener('click', function() {
                        const idx = this.getAttribute('data-idx');
                        const sub = document.getElementById('sugg-sub-' + idx).textContent;
                        if (abToggle && !abToggle.checked) {
                            abToggle.checked = true;
                            if (abContainer) abContainer.style.display = 'block';
                        }
                        if (subjectB) {
                            subjectB.value = sub;
                        }
                        const modalInstance = bootstrap.Modal.getInstance(aiModalEl);
                        if (modalInstance) modalInstance.hide();
                    });
                });
            })
            .catch(() => {
                btnGenerateAi.disabled = false;
                btnGenerateAi.innerHTML = '<i class="fa-solid fa-bolt me-1"></i>Generate AI Subjects';
                aiResultsContainer.innerHTML = '<div class="alert alert-danger py-2">Error connecting to AI Copilot service.</div>';
            });
        });
    }

    // =========================================================================
    // SPRINT 4: VISUAL DELIVERABILITY HEALTH METER (0–100 GAUGE)
    // =========================================================================
    const btnRunAudit = document.getElementById('btn-run-audit');
    const meterCircle = document.getElementById('meter-circle');
    const meterScoreText = document.getElementById('meter-score-text');
    const healthMeterBadge = document.getElementById('health-meter-badge');
    const meterBlocksCount = document.getElementById('meter-blocks-count');
    const meterWarningsCount = document.getElementById('meter-warnings-count');
    const meterStatusNote = document.getElementById('meter-status-note');
    let currentFindings = [];

    function updateDeliverabilityMeter(score, blocks, warnings, status) {
        if (!meterCircle || !meterScoreText) return;
        const boundedScore = Math.max(0, Math.min(100, Math.round(score)));
        meterScoreText.textContent = boundedScore;
        const circumference = 263.89; // 2 * PI * 42
        const offset = circumference * (1 - (boundedScore / 100));
        meterCircle.style.strokeDashoffset = offset;

        if (boundedScore >= 80) {
            meterCircle.style.stroke = '#10b981'; // Green
            if (healthMeterBadge) {
                healthMeterBadge.className = 'badge bg-success';
                healthMeterBadge.textContent = 'Optimal / Ready';
            }
            if (meterStatusNote) meterStatusNote.innerHTML = '<span class="text-success"><i class="fa-solid fa-circle-check me-1"></i>Deliverability is excellent. Campaign meets compliance standards.</span>';
        } else if (boundedScore >= 60) {
            meterCircle.style.stroke = '#f59e0b'; // Amber
            if (healthMeterBadge) {
                healthMeterBadge.className = 'badge bg-warning text-dark';
                healthMeterBadge.textContent = 'Needs Attention';
            }
            if (meterStatusNote) meterStatusNote.innerHTML = '<span class="text-warning-emphasis"><i class="fa-solid fa-triangle-exclamation me-1"></i>Actionable warnings detected. Review findings below.</span>';
        } else {
            meterCircle.style.stroke = '#ef4444'; // Red
            if (healthMeterBadge) {
                healthMeterBadge.className = 'badge bg-danger';
                healthMeterBadge.textContent = 'Launch Blocked';
            }
            if (meterStatusNote) meterStatusNote.innerHTML = '<span class="text-danger"><i class="fa-solid fa-circle-xmark me-1"></i>Critical blockers identified. You must resolve blockers before sending.</span>';
        }

        if (meterBlocksCount) meterBlocksCount.textContent = blocks;
        if (meterWarningsCount) meterWarningsCount.textContent = warnings;
    }

    function ensureComplianceFooter() {
        const intentEl = document.getElementById('communication_intent');
        const intent = intentEl ? intentEl.value : 'promotional';
        if (intent === 'personal_style' || intent === 'operational') {
            return; // Personal-style 1-to-1 correspondence & operational notices omit bulk unsubscribe footers
        }
        if (htmlArea && htmlArea.value && htmlArea.value.trim()) {
            const val = htmlArea.value.trim();
            if (!val.includes('{{unsubscribe_url}}') && !val.toLowerCase().includes('unsubscribe')) {
                const footer = '\n\n<div style="margin-top:24px;padding-top:16px;border-top:1px solid #e2e8f0;font-size:12px;color:#718096;text-align:center;">' +
                    'Axiora Global Solutions, Cyber City, Hyderabad, India | <a href="{{unsubscribe_url}}" style="color:#4a5568;text-decoration:underline;">Unsubscribe</a>' +
                    '</div>';
                if (val.toLowerCase().includes('</body>')) {
                    htmlArea.value = val.replace(/<\/body>/i, footer + '</body>');
                } else {
                    htmlArea.value = val + footer;
                }
                updateCampPreview();
            }
        }
        if (plainArea && plainArea.value && plainArea.value.trim()) {
            const pVal = plainArea.value.trim();
            if (!pVal.includes('{{unsubscribe_url}}') && !pVal.toLowerCase().includes('unsubscribe')) {
                plainArea.value = pVal + '\n\nAxiora Global Solutions, Cyber City, Hyderabad, India | Unsubscribe: {{unsubscribe_url}}';
            }
        }
    }

    function buildAuditFormData(formEl) {
        const fd = new FormData(formEl);
        // Binary attachments (PDF up to 5 MB, MP4 up to 100 MB) are only uploaded on Save/Launch, never during AJAX audits
        fd.delete('pdf_file');
        fd.delete('video_file');
        return fd;
    }

    function validateSelectedMediaFiles() {
        const pdfInput = document.getElementById('camp_pdf_file');
        if (pdfInput && pdfInput.files && pdfInput.files[0] && pdfInput.files[0].size > 5 * 1024 * 1024) {
            alert('PDF attachment exceeds the 5 MB limit. Please compress or choose a smaller PDF.');
            return false;
        }
        const vidInput = document.getElementById('camp_video_file');
        if (vidInput && vidInput.files && vidInput.files[0] && vidInput.files[0].size > 100 * 1024 * 1024) {
            alert('Video file exceeds the 100 MB upload limit. Either choose a smaller video or paste an external video URL instead.');
            return false;
        }
        return true;
    }

    function validateHtmlCompleteness(rawHtml) {
        const trimmed = (rawHtml || '').trim();
        if (!trimmed) return true;
        const hasOpenHtml = /<html\b/i.test(trimmed) && !/<\/html>/i.test(trimmed);
        const hasOpenBody = /<body\b/i.test(trimmed) && !/<\/body>/i.test(trimmed);
        const endsMidTag = /<\/?[a-zA-Z!][^>]*$/.test(trimmed);
        if (hasOpenHtml || hasOpenBody || endsMidTag) {
            const htmlTabBtn = document.getElementById('c-html-tab');
            if (htmlTabBtn && window.bootstrap && bootstrap.Tab) {
                new bootstrap.Tab(htmlTabBtn).show();
            }
            alert('Email HTML appears truncated or incomplete (cut off mid-tag or missing closing </body>/</html>). Please reload the template before saving or launching.');
            return false;
        }
        return true;
    }

    const campaignFormEl = document.getElementById('campaign-form');
    if (campaignFormEl) {
        campaignFormEl.addEventListener('submit', function(e) {
            if (!validateSelectedMediaFiles()) {
                e.preventDefault();
                return;
            }
            if (htmlArea && !htmlArea.value.trim() && plainArea && plainArea.value.trim()) {
                htmlArea.value = convertRawTextToEmailHtml(plainArea.value);
                updateCampPreview();
            }
            if (htmlArea && !htmlArea.value.trim()) {
                e.preventDefault();
                const htmlTabBtn = document.getElementById('c-html-tab');
                if (htmlTabBtn && window.bootstrap && bootstrap.Tab) {
                    new bootstrap.Tab(htmlTabBtn).show();
                }
                alert('Please enter email content or load a template before saving.');
                return;
            }
            if (htmlArea && !validateHtmlCompleteness(htmlArea.value)) {
                e.preventDefault();
                return;
            }
            ensureComplianceFooter();
        });
    }

    if (btnRunAudit) {
        btnRunAudit.addEventListener('click', function() {
            ensureComplianceFooter();
            const cid = this.getAttribute('data-campaign-id');
            const card = document.getElementById('audit-results-card');
            const heading = document.getElementById('audit-status-heading');
            const items = document.getElementById('audit-checklist-items');

            card.style.display = 'block';
            items.innerHTML = '<div class="text-center py-2"><i class="fa-solid fa-spinner fa-spin me-1"></i>Evaluating 20 deliverability policies...</div>';

            // Gather current form values for real-time audit (without heavy binary files)
            const formEl = document.getElementById('campaign-form');
            const fd = buildAuditFormData(formEl);

            fetch('index.php?route=email_campaigns/preflightAjax', {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: fd
            })
            .then(res => {
                if (!res.ok) {
                    return res.text().then(text => { throw new Error(text || ('HTTP ' + res.status)); });
                }
                return res.json();
            })
            .then(data => {
                const score = (typeof data.score === 'number') ? data.score : 85;
                const summary = data.summary || { block: 0, high: 0, warning: 0, info: 0 };
                updateDeliverabilityMeter(score, summary.block || 0, (summary.high || 0) + (summary.warning || 0), data.status);

                currentFindings = data.findings || [];
                renderPillarFindings('all');

                if (data.status === 'ready') {
                    heading.innerHTML = '<span class="text-success"><i class="fa-solid fa-circle-check me-1"></i>Preflight Ready (Score: ' + score + '/100)</span>';
                } else if (data.status === 'blocked') {
                    heading.innerHTML = '<span class="text-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i>Blocked: ' + summary.block + ' Blocker(s)</span>';
                } else {
                    heading.innerHTML = '<span class="text-warning"><i class="fa-solid fa-triangle-exclamation me-1"></i>Review Needed: ' + summary.high + ' Warning(s)</span>';
                }
            })
            .catch((err) => {
                const rawMsg = (err && err.message) ? String(err.message) : 'Failed to connect to preflight endpoint.';
                const cleanMsg = /413|Request Entity Too Large/i.test(rawMsg)
                    ? 'Request payload too large (HTTP 413). Keep PDF <= 5 MB and Video <= 100 MB.'
                    : rawMsg.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                heading.innerHTML = '<span class="text-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i>Preflight Error</span>';
                items.innerHTML = '<div class="text-danger small">' + escapeHtml(cleanMsg) + '</div>';
            });
        });
    }

    // Pillar Filter clicks
    document.querySelectorAll('#pillar-filter-group button').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('#pillar-filter-group button').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            const pillar = this.getAttribute('data-pillar');
            renderPillarFindings(pillar);
        });
    });

    const rulePillarMap = {
        'D-001': 'auth', 'D-002': 'auth', 'D-016': 'auth', 'D-020': 'auth',
        'D-003': 'legal', 'D-004': 'legal', 'D-005': 'legal', 'D-006': 'legal',
        'D-007': 'content', 'D-008': 'content', 'D-009': 'content', 'D-010': 'content',
        'D-013': 'content', 'D-014': 'content', 'D-015': 'content',
        'D-011': 'delivery', 'D-012': 'delivery', 'D-017': 'delivery', 'D-018': 'delivery', 'D-019': 'delivery'
    };

    function renderPillarFindings(pillar) {
        const items = document.getElementById('audit-checklist-items');
        if (!items) return;

        let filtered = currentFindings;
        if (pillar !== 'all') {
            filtered = currentFindings.filter(f => (rulePillarMap[f.rule_id] || 'content') === pillar);
        }

        if (filtered.length === 0) {
            items.innerHTML = '<div class="alert alert-success py-2 mb-0 mt-2 small"><i class="fa-solid fa-circle-check me-1"></i>All evaluated rules in this category are fully compliant.</div>';
            return;
        }

        let html = '<div class="list-group list-group-flush mt-2">';
        filtered.forEach(f => {
            const badgeClass = f.severity === 'BLOCK' ? 'bg-danger' : (f.severity === 'HIGH' ? 'bg-warning text-dark' : 'bg-info text-dark');
            html += `
            <div class="list-group-item px-0 py-2">
                <div class="d-flex align-items-center gap-1 mb-1">
                    <span class="badge ${badgeClass} small">${f.severity}</span>
                    <code class="text-primary fw-bold">${escapeHtml(f.rule_id)}</code>
                    <span class="small fw-semibold text-dark">${escapeHtml(f.message)}</span>
                </div>
                <div class="text-muted small ps-3 border-start border-2 border-secondary-subtle">
                    <span class="fw-semibold">Fix:</span> ${escapeHtml(f.remediation || 'Review campaign settings.')}
                </div>
            </div>`;
        });
        html += '</div>';
        items.innerHTML = html;
    }

    // =========================================================================
    // SPRINT 4: 1-CLICK TEST BROADCAST PREVIEW & SPAM SCANNER
    // =========================================================================
    const btnOpenTestPreview = document.getElementById('btn-open-test-preview');
    const testPreviewModalEl = document.getElementById('testPreviewModal');
    const testPreviewIframe = document.getElementById('test-preview-iframe');
    const simulatedDeviceFrame = document.getElementById('simulated-device-frame');
    const toggleSpamHighlight = document.getElementById('toggle-spam-highlight');
    const spamScorePill = document.getElementById('spam-score-pill');
    const spamStatusHeadline = document.getElementById('spam-status-headline');
    const spamTriggersSummary = document.getElementById('spam-triggers-summary-text');
    const spamKeywordsList = document.getElementById('spam-keywords-list');
    const previewSubjectHeader = document.getElementById('preview-subject-header');
    const previewFromHeader = document.getElementById('preview-from-header');
    const btnViewDesktop = document.getElementById('btn-view-desktop');
    const btnViewMobile = document.getElementById('btn-view-mobile');
    const btnQuickDispatch = document.getElementById('btn-quick-dispatch-test');
    const quickTestFeedback = document.getElementById('quick-test-feedback');

    let cachedPreviewData = null;

    if (btnOpenTestPreview && testPreviewModalEl) {
        btnOpenTestPreview.addEventListener('click', function() {
            const modal = new bootstrap.Modal(testPreviewModalEl);
            modal.show();

            const formEl = document.getElementById('campaign-form');
            const fd = buildAuditFormData(formEl);

            spamStatusHeadline.textContent = 'Scanning broadcast content for deliverability and spam triggers...';
            spamScorePill.className = 'badge bg-secondary';
            spamScorePill.textContent = 'Scanning...';
            spamKeywordsList.innerHTML = '';

            fetch('index.php?route=email_campaigns/testPreview', {
                method: 'POST',
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    spamStatusHeadline.textContent = 'Error: ' + (data.error || 'Failed to scan preview');
                    return;
                }
                cachedPreviewData = data;
                renderTestPreviewModal(data);
            })
            .catch(() => {
                spamStatusHeadline.textContent = 'Failed to connect to preview scanner endpoint.';
            });
        });
    }

    function renderTestPreviewModal(data) {
        if (!data) return;
        const score = parseFloat(data.spam_score) || 0.0;
        const triggerCount = data.trigger_count || 0;

        if (score >= 4.0 || triggerCount > 2) {
            spamScorePill.className = 'badge bg-danger fs-6 px-3 py-2';
            spamScorePill.textContent = 'Spam Score: ' + score.toFixed(1) + ' / 10 (Elevated)';
            spamStatusHeadline.textContent = '⚠️ Elevated Spam Risk: ' + triggerCount + ' spam triggers detected in copy.';
        } else if (score > 0 || triggerCount > 0) {
            spamScorePill.className = 'badge bg-warning text-dark fs-6 px-3 py-2';
            spamScorePill.textContent = 'Spam Score: ' + score.toFixed(1) + ' / 10 (Moderate)';
            spamStatusHeadline.textContent = 'Notice: ' + triggerCount + ' potential trigger word(s) identified.';
        } else {
            spamScorePill.className = 'badge bg-success fs-6 px-3 py-2';
            spamScorePill.textContent = 'Spam Score: 0.0 / 10 (Clean)';
            spamStatusHeadline.textContent = '✓ Deliverability Clean: Zero high-risk spam keywords detected.';
        }

        if (previewFromHeader) {
            previewFromHeader.textContent = (data.from_name || 'Axiora Global') + ' <' + (data.from_email || 'broadcast@mail.axiora.com') + '>';
        }

        // Render Trigger Badges
        if (spamKeywordsList) {
            if (data.spam_triggers && data.spam_triggers.length > 0) {
                let badgeHtml = '';
                data.spam_triggers.slice(0, 6).forEach(kw => {
                    badgeHtml += '<span class="badge bg-danger-subtle text-danger border border-danger-subtle small me-1">"' + escapeHtml(kw) + '"</span>';
                });
                spamKeywordsList.innerHTML = badgeHtml;
            } else {
                spamKeywordsList.innerHTML = '<span class="badge bg-success-subtle text-success small"><i class="fa-solid fa-shield-check me-1"></i>Spam-Free</span>';
            }
        }

        updateIframePreviewContent();
    }

    function updateIframePreviewContent() {
        if (!cachedPreviewData || !testPreviewIframe) return;
        const isHighlight = toggleSpamHighlight && toggleSpamHighlight.checked;
        const htmlToRender = isHighlight ? cachedPreviewData.highlighted_html : cachedPreviewData.rendered_html;
        const subjectToRender = isHighlight ? cachedPreviewData.highlighted_subject : cachedPreviewData.subject;

        if (previewSubjectHeader) {
            previewSubjectHeader.innerHTML = subjectToRender || '(No Subject Line)';
        }

        const doc = testPreviewIframe.contentDocument || testPreviewIframe.contentWindow.document;
        doc.open();
        doc.write(htmlToRender);
        doc.close();
    }

    if (toggleSpamHighlight) {
        toggleSpamHighlight.addEventListener('change', updateIframePreviewContent);
    }

    if (btnViewDesktop && btnViewMobile && simulatedDeviceFrame) {
        btnViewDesktop.addEventListener('click', function() {
            btnViewDesktop.classList.add('active');
            btnViewMobile.classList.remove('active');
            simulatedDeviceFrame.style.width = '100%';
        });
        btnViewMobile.addEventListener('click', function() {
            btnViewMobile.classList.add('active');
            btnViewDesktop.classList.remove('active');
            simulatedDeviceFrame.style.width = '375px';
        });
    }

    // 1-Click Quick Test Send
    if (btnQuickDispatch) {
        btnQuickDispatch.addEventListener('click', function() {
            const emailInput = document.getElementById('quick_test_email');
            const email = emailInput ? emailInput.value.trim() : '';
            if (!email) {
                alert('Please provide a valid test recipient email address.');
                return;
            }

            btnQuickDispatch.disabled = true;
            btnQuickDispatch.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Sending...';
            quickTestFeedback.innerHTML = '';

            const fd = buildAuditFormData(document.getElementById('campaign-form'));
            fd.append('test_email', email);

            fetch('index.php?route=email_campaigns/campaignTestSend', {
                method: 'POST',
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                btnQuickDispatch.disabled = false;
                btnQuickDispatch.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i>Send Now';
                if (data.success) {
                    quickTestFeedback.innerHTML = '<div class="alert alert-success py-2 mb-0 mt-2 small"><i class="fa-solid fa-circle-check me-1"></i>' + data.message + '</div>';
                } else {
                    quickTestFeedback.innerHTML = '<div class="alert alert-danger py-2 mb-0 mt-2 small"><i class="fa-solid fa-triangle-exclamation me-1"></i>' + (data.error || 'Failed to dispatch test send.') + '</div>';
                }
            })
            .catch(() => {
                btnQuickDispatch.disabled = false;
                btnQuickDispatch.innerHTML = '<i class="fa-solid fa-paper-plane me-1"></i>Send Now';
                quickTestFeedback.innerHTML = '<div class="alert alert-danger py-2 mb-0 mt-2 small">Error dispatching test send.</div>';
            });
        });
    }

    // Direct modal dispatch test
    const btnDispatchTest = document.getElementById('btn-dispatch-test');
    if (btnDispatchTest) {
        btnDispatchTest.addEventListener('click', function() {
            const cid = this.getAttribute('data-campaign-id');
            const email = document.getElementById('modal_test_email').value;
            const fb = document.getElementById('test-send-feedback');

            fb.innerHTML = '<div class="text-primary"><i class="fa-solid fa-spinner fa-spin me-1"></i>Sending test email to ' + email + '...</div>';
            this.disabled = true;

            const fd = new FormData(document.getElementById('campaign-form'));
            fd.append('campaign_id', cid);
            fd.append('test_email', email);

            fetch('index.php?route=email_campaigns/campaignTestSend', {
                method: 'POST',
                body: fd
            })
            .then(res => res.json())
            .then(data => {
                btnDispatchTest.disabled = false;
                if (data.success) {
                    fb.innerHTML = '<div class="alert alert-success py-2 mb-0 mt-2"><i class="fa-solid fa-circle-check me-1"></i>' + data.message + '</div>';
                } else {
                    fb.innerHTML = '<div class="alert alert-danger py-2 mb-0 mt-2">' + data.error + '</div>';
                }
            })
            .catch(() => {
                btnDispatchTest.disabled = false;
                fb.innerHTML = '<div class="alert alert-danger py-2 mb-0 mt-2">Error dispatching test send.</div>';
            });
        });
    }

    // Approve Campaign Snapshot Trigger
    const btnApprove = document.getElementById('btn-approve-snapshot');
    if (btnApprove) {
        btnApprove.addEventListener('click', function() {
            if (confirm('Approve campaign snapshot? This will freeze the content hash and record maker-checker compliance signoff.')) {
                document.getElementById('approve-form').submit();
            }
        });
    }

    // Mutual exclusivity + live subscriber feedback for Target Audience selection
    const audienceListEl = document.getElementById('audience_list');
    const audienceSegEl  = document.getElementById('audience_segment');
    const audienceHintEl = document.getElementById('audience-reach-hint');

    function updateAudienceHint() {
        if (!audienceHintEl) return;
        const listVal = audienceListEl ? audienceListEl.value : '';
        const segVal  = audienceSegEl ? audienceSegEl.value : '';
        if (!listVal && !segVal) {
            audienceHintEl.innerHTML = '<div class="small text-warning-emphasis bg-warning-subtle border border-warning-subtle rounded px-3 py-2"><i class="fa-solid fa-triangle-exclamation me-1"></i>No target audience selected yet. Choose a Subscriber List or Dynamic Segment before launching.</div>';
            return;
        }
        if (listVal && audienceListEl) {
            const opt = audienceListEl.options[audienceListEl.selectedIndex];
            const cnt = opt ? parseInt(opt.getAttribute('data-count') || '0', 10) : 0;
            if (listVal === '-1') {
                audienceHintEl.innerHTML = '<div class="small text-success bg-success-subtle border border-success-subtle rounded px-3 py-2"><i class="fa-solid fa-users me-1"></i>Targeting all subscribed non-suppressed contacts across your workspace.</div>';
            } else if (cnt <= 0) {
                audienceHintEl.innerHTML = '<div class="small text-danger bg-danger-subtle border border-danger-subtle rounded px-3 py-2"><i class="fa-solid fa-circle-exclamation me-1"></i>Selected list currently shows <strong>0 active subscribers</strong>. Add/import contacts or check Global Suppression before launching.</div>';
            } else {
                audienceHintEl.innerHTML = '<div class="small text-success bg-success-subtle border border-success-subtle rounded px-3 py-2"><i class="fa-solid fa-circle-check me-1"></i>Selected list has <strong>' + cnt.toLocaleString() + ' active subscriber(s)</strong> (globally suppressed addresses will be excluded automatically).</div>';
            }
            return;
        }
        if (segVal) {
            audienceHintEl.innerHTML = '<div class="small text-info-emphasis bg-info-subtle border border-info-subtle rounded px-3 py-2"><i class="fa-solid fa-filter me-1"></i>Dynamic segment active — matching subscribed contacts will be evaluated at launch.</div>';
        }
    }

    if (audienceListEl) {
        audienceListEl.addEventListener('change', function() {
            if (this.value && audienceSegEl) audienceSegEl.value = '';
            updateAudienceHint();
            resetAudienceVerificationBox();
        });
    }
    if (audienceSegEl) {
        audienceSegEl.addEventListener('change', function() {
            if (this.value && audienceListEl) audienceListEl.value = '';
            updateAudienceHint();
            resetAudienceVerificationBox();
        });
    }
    updateAudienceHint();

    const btnVerifyAudience = document.getElementById('btn-verify-audience-emails');
    const verifyResultBox = document.getElementById('audience-verification-result');
    let lastFlaggedContactIds = [];

    function resetAudienceVerificationBox() {
        lastFlaggedContactIds = [];
        if (verifyResultBox) {
            verifyResultBox.classList.add('d-none');
            verifyResultBox.innerHTML = '';
        }
    }

    if (btnVerifyAudience && verifyResultBox) {
        btnVerifyAudience.addEventListener('click', function() {
            const listVal = audienceListEl ? audienceListEl.value : '';
            const segVal = audienceSegEl ? audienceSegEl.value : '';
            if (!listVal && !segVal) {
                verifyResultBox.classList.remove('d-none');
                verifyResultBox.innerHTML = '<div class="alert alert-warning py-2 small mb-0"><i class="fa-solid fa-triangle-exclamation me-1"></i>Please select a Subscriber List or Dynamic Segment first.</div>';
                return;
            }

            const csrfEl = document.querySelector('#campaign-form input[name="csrf_token"]');
            const forceRecheckEl = document.getElementById('verify-force-recheck');
            const fd = new FormData();
            if (csrfEl) fd.append('csrf_token', csrfEl.value);
            if (listVal) fd.append('list_id', listVal);
            if (segVal) fd.append('segment_id', segVal);
            if (forceRecheckEl && forceRecheckEl.checked) fd.append('force_recheck', '1');

            btnVerifyAudience.disabled = true;
            btnVerifyAudience.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Checking Emails...';
            verifyResultBox.classList.remove('d-none');
            verifyResultBox.innerHTML = '<div class="p-2 border rounded bg-white small text-muted"><i class="fa-solid fa-spinner fa-spin me-1"></i>Validating email syntax, past bounces/suppressions, domain typos, and DNS MX mail servers...</div>';

            fetch('index.php?route=email_campaigns/verifyAudienceAjax', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(data => {
                btnVerifyAudience.disabled = false;
                btnVerifyAudience.innerHTML = '<i class="fa-solid fa-magnifying-glass-chart me-1"></i>Verify Audience Emails';
                if (!data || !data.success) {
                    verifyResultBox.innerHTML = '<div class="alert alert-danger py-2 small mb-0">' + escapeHtml((data && data.error) || 'Failed to verify audience.') + '</div>';
                    return;
                }

                const c = data.counts || {};
                lastFlaggedContactIds = Array.isArray(data.flagged_contact_ids) ? data.flagged_contact_ids : [];
                const riskyCount = parseInt(data.flagged_risky_total || 0, 10);
                const exclCount = parseInt(data.already_excluded_total || 0, 10);
                const readyCount = parseInt(c.ready_to_send || 0, 10);
                const totalCount = parseInt(c.total_audience || 0, 10);

                let html = '<div class="p-3 border rounded bg-white shadow-sm small">';
                html += '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">';
                html += '<div class="fw-bold text-dark"><i class="fa-solid fa-clipboard-check text-primary me-1"></i>Pre-Campaign Verification Report (' + totalCount.toLocaleString() + ' checked)</div>';
                if (lastFlaggedContactIds.length > 0) {
                    html += '<button type="button" class="btn btn-danger btn-sm" id="btn-exclude-risky-audience"><i class="fa-solid fa-shield-halved me-1"></i>Exclude ' + lastFlaggedContactIds.length + ' Risky Email(s) Before Send</button>';
                } else {
                    html += '<span class="badge bg-success-subtle text-success border"><i class="fa-solid fa-circle-check me-1"></i>No New Risky Emails Detected</span>';
                }
                html += '</div>';

                html += '<div class="row g-2 mb-2">';
                html += '<div class="col-md-4"><div class="p-2 rounded bg-success-subtle border border-success-subtle"><div class="text-muted">Ready to Send</div><div class="fw-bold fs-6 text-success">' + readyCount.toLocaleString() + '</div></div></div>';
                html += '<div class="col-md-4"><div class="p-2 rounded bg-secondary-subtle border"><div class="text-muted">Already Bounced / Blocked</div><div class="fw-bold fs-6 text-dark">' + exclCount.toLocaleString() + ' <span class="fw-normal small">(' + (c.already_bounced || 0) + ' bounced)</span></div></div></div>';
                html += '<div class="col-md-4"><div class="p-2 rounded ' + (riskyCount > 0 ? 'bg-danger-subtle border border-danger-subtle' : 'bg-light border') + '"><div class="text-muted">Dead Domain / Typo / Bad</div><div class="fw-bold fs-6 ' + (riskyCount > 0 ? 'text-danger' : 'text-dark') + '">' + riskyCount.toLocaleString() + '</div></div></div>';
                html += '</div>';

                if (Array.isArray(data.sample_issues) && data.sample_issues.length > 0) {
                    html += '<div class="table-responsive mb-2" style="max-height:180px;overflow-y:auto;"><table class="table table-sm table-bordered mb-0 align-middle">';
                    html += '<thead class="table-light"><tr><th>Email</th><th>Issue</th><th>Details</th><th>Suggestion</th></tr></thead><tbody>';
                    data.sample_issues.forEach(function(item) {
                        html += '<tr>';
                        html += '<td class="fw-semibold">' + escapeHtml(item.email || '') + '</td>';
                        html += '<td><span class="badge bg-danger-subtle text-danger">' + escapeHtml(item.issue || '') + '</span></td>';
                        html += '<td class="text-muted">' + escapeHtml(item.reason || '') + '</td>';
                        html += '<td class="text-primary">' + escapeHtml(item.suggestion || '--') + '</td>';
                        html += '</tr>';
                    });
                    html += '</tbody></table></div>';
                }

                if (data.smtp_mailbox_note) {
                    html += '<div class="text-muted mt-1" style="font-size:0.75rem;"><i class="fa-solid fa-circle-info text-info me-1"></i>' + escapeHtml(data.smtp_mailbox_note) + '</div>';
                }
                html += '</div>';
                verifyResultBox.innerHTML = html;

                const btnExclude = document.getElementById('btn-exclude-risky-audience');
                if (btnExclude) {
                    btnExclude.addEventListener('click', function() {
                        const exFd = new FormData();
                        if (csrfEl) exFd.append('csrf_token', csrfEl.value);
                        exFd.append('contact_ids', lastFlaggedContactIds.join(','));
                        btnExclude.disabled = true;
                        btnExclude.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Excluding...';
                        fetch('index.php?route=email_campaigns/suppressInvalidAudienceAjax', {
                            method: 'POST',
                            body: exFd
                        })
                        .then(r => r.json())
                        .then(exRes => {
                            if (exRes && exRes.success) {
                                btnExclude.className = 'btn btn-success btn-sm';
                                btnExclude.innerHTML = '<i class="fa-solid fa-check me-1"></i>Excluded ' + (exRes.excluded_count || 0) + ' Email(s)';
                            } else {
                                btnExclude.disabled = false;
                                btnExclude.innerHTML = 'Exclude Risky Emails Before Send';
                            }
                        })
                        .catch(() => {
                            btnExclude.disabled = false;
                        });
                    });
                }
            })
            .catch(() => {
                btnVerifyAudience.disabled = false;
                btnVerifyAudience.innerHTML = '<i class="fa-solid fa-magnifying-glass-chart me-1"></i>Verify Audience Emails';
                verifyResultBox.innerHTML = '<div class="alert alert-danger py-2 small mb-0">Error running pre-campaign email verification.</div>';
            });
        });
    }

    // Launch Campaign Trigger: always persist current form fields (audience, tracking, content) before launching
    const btnLaunch = document.getElementById('btn-launch-campaign');
    if (btnLaunch) {
        btnLaunch.addEventListener('click', function() {
            const listVal = audienceListEl ? audienceListEl.value : '';
            const segVal  = audienceSegEl ? audienceSegEl.value : '';
            if (!listVal && !segVal) {
                if (audienceListEl) audienceListEl.focus();
                alert('Please select a Target Subscriber List or Dynamic Segment before launching.');
                return;
            }
            if (htmlArea && !htmlArea.value.trim() && plainArea && plainArea.value.trim()) {
                htmlArea.value = convertRawTextToEmailHtml(plainArea.value);
                updateCampPreview();
            }
            if (htmlArea && !htmlArea.value.trim()) {
                alert('Please enter email content or load a template before launching.');
                return;
            }
            if (htmlArea && !validateHtmlCompleteness(htmlArea.value)) {
                return;
            }
            ensureComplianceFooter();
            if (confirm('Save changes and launch this campaign? The pre-send deliverability checklist will be verified and messages will be queued for worker dispatch.')) {
                const launchFlag = document.getElementById('launch_after_save');
                if (launchFlag && campaignFormEl) {
                    launchFlag.value = '1';
                    if (typeof campaignFormEl.requestSubmit === 'function') {
                        campaignFormEl.requestSubmit();
                    } else {
                        campaignFormEl.submit();
                    }
                } else {
                    const launchForm = document.getElementById('launch-form');
                    if (launchForm) launchForm.submit();
                }
            }
        });
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // =========================================================================
    // VISUAL DRAG-AND-DROP EMAIL EDITOR
    // =========================================================================
    (function() {
        'use strict';

        // ── State ──────────────────────────────────────────────────────────────
        let emailBlocks = [];
        let veBlockCounter = 0;
        let veEditingId = null; // block currently being edited inline

        // Expose globally so btn-load-tpl handler above can call them
        window.emailBlocks = emailBlocks;

        function genId() { return 'blk_' + (++veBlockCounter); }

        // ── Default data for each block type ──────────────────────────────────
        const blockDefaults = {
            header:  { logo_url: '', company_name: 'Axiora Global', bg_color: '#1a56db', text_color: '#ffffff' },
            hero:    { heading: 'Welcome, {{first_name}}!', subtext: 'Thanks for being with us. Here\'s what\'s new.', bg_color: '#f0f7ff', text_color: '#1e293b' },
            text:    { content: 'Dear {{first_name}},\n\nWe have an important update to share with you.\n\nBest regards,\nThe Axiora Team' },
            image:   { src: 'https://placehold.co/560x200/e2e8f0/94a3b8?text=Email+Banner', alt: 'Email image', link: '' },
            button:  { label: 'View Details', url: '#', bg_color: '#1a56db', text_color: '#ffffff' },
            divider: { color: '#e2e8f0', height: '1' },
            columns: { left: 'Left column text goes here.', right: 'Right column text goes here.' },
            footer:  { company_name: 'Axiora Global Solutions', address: '{{company_address}}', extra: '' }
        };

        // ── HTML Generator ────────────────────────────────────────────────────
        function generateEmailHtml(blocks) {
            if (!blocks || blocks.length === 0) {
                return document.getElementById('camp_html') ? document.getElementById('camp_html').value : '';
            }

            let rows = '';
            blocks.forEach(function(blk) {
                rows += renderBlockHtmlRow(blk);
            });

            return '<!DOCTYPE html>\n<html lang="en">\n<head>\n<meta charset="UTF-8">\n<meta name="viewport" content="width=device-width,initial-scale=1">\n<title>Email</title>\n</head>\n' +
                '<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;">\n' +
                '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f5;">\n' +
                '<tbody><tr><td align="center" style="padding:16px 8px;">\n' +
                '<table role="presentation" data-raptor-ve="1" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.08);">\n' +
                '<tbody>\n' + rows + '</tbody>\n</table>\n' +
                '</td></tr></tbody>\n</table>\n</body>\n</html>';
        }

        function renderBlockHtmlRow(blk) {
            const d = blk.data || {};
            switch (blk.type) {
                case 'header': {
                    const bg   = d.bg_color   || '#1a56db';
                    const tc   = d.text_color  || '#ffffff';
                    const name = d.company_name || 'Axiora Global';
                    const logo = d.logo_url ? '<img src="' + escHtml(d.logo_url) + '" alt="Logo" style="height:40px;vertical-align:middle;margin-right:10px;">' : '';
                    return '<tr><td style="background:' + bg + ';padding:20px 24px;text-align:left;">' +
                        logo + '<span style="color:' + tc + ';font-size:20px;font-weight:700;vertical-align:middle;">' + escHtml(name) + '</span>' +
                        '</td></tr>\n';
                }
                case 'hero': {
                    const bg  = d.bg_color  || '#f0f7ff';
                    const tc  = d.text_color || '#1e293b';
                    return '<tr><td style="background:' + bg + ';padding:36px 32px;text-align:center;">' +
                        '<h1 style="margin:0 0 12px;font-size:28px;font-weight:700;color:' + tc + ';line-height:1.3;">' + escHtml(d.heading || 'Welcome!') + '</h1>' +
                        '<p style="margin:0;font-size:16px;color:' + tc + ';line-height:1.6;opacity:.85;">' + escHtml(d.subtext || '') + '</p>' +
                        '</td></tr>\n';
                }
                case 'text': {
                    const lines = (d.content || '').split('\n').map(function(l){ return l ? '<p style="margin:0 0 10px;">' + escHtml(l) + '</p>' : '<br>'; }).join('');
                    return '<tr><td style="padding:24px 32px;font-size:15px;color:#374151;line-height:1.7;">' + lines + '</td></tr>\n';
                }
                case 'image': {
                    const wrap = d.link ? '<a href="' + escHtml(d.link) + '" style="display:block;">' : '';
                    const wrapEnd = d.link ? '</a>' : '';
                    return '<tr><td style="padding:0;text-align:center;">' + wrap +
                        '<img src="' + escHtml(d.src || '') + '" alt="' + escHtml(d.alt || '') + '" style="width:100%;max-width:600px;display:block;border:0;">' +
                        wrapEnd + '</td></tr>\n';
                }
                case 'button': {
                    const bg = d.bg_color   || '#1a56db';
                    const tc = d.text_color  || '#ffffff';
                    return '<tr><td style="padding:20px 32px;text-align:center;">' +
                        '<a href="' + escHtml(d.url || '#') + '" style="display:inline-block;background:' + bg + ';color:' + tc + ';text-decoration:none;font-size:16px;font-weight:600;padding:12px 32px;border-radius:6px;">' +
                        escHtml(d.label || 'Click Here') + '</a>' +
                        '</td></tr>\n';
                }
                case 'divider': {
                    const color = d.color || '#e2e8f0';
                    return '<tr><td style="padding:4px 32px;"><hr style="border:none;border-top:' + escHtml(d.height || '1') + 'px solid ' + color + ';margin:0;"></td></tr>\n';
                }
                case 'columns': {
                    return '<tr><td style="padding:20px 24px;">' +
                        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tbody><tr>' +
                        '<td width="50%" style="padding:0 8px 0 0;vertical-align:top;font-size:14px;color:#374151;line-height:1.6;">' + escHtml(d.left || '') + '</td>' +
                        '<td width="50%" style="padding:0 0 0 8px;vertical-align:top;font-size:14px;color:#374151;line-height:1.6;">' + escHtml(d.right || '') + '</td>' +
                        '</tr></tbody></table></td></tr>\n';
                }
                case 'footer': {
                    const companyName = d.company_name || 'Axiora Global Solutions';
                    const address     = d.address      || '{{company_address}}';
                    const extra       = d.extra        || '';
                    return '<tr><td style="background:#f8fafc;padding:20px 32px;text-align:center;border-top:1px solid #e2e8f0;">' +
                        '<p style="margin:0 0 6px;font-size:12px;color:#94a3b8;">' + escHtml(companyName) + (extra ? '<br>' + escHtml(extra) : '') + '</p>' +
                        '<p style="margin:0 0 6px;font-size:12px;color:#94a3b8;">' + escHtml(address) + '</p>' +
                        '<p style="margin:0;font-size:12px;"><a href="{{unsubscribe_url}}" style="color:#6366f1;text-decoration:underline;">Unsubscribe</a> &nbsp;|&nbsp; <a href="#" style="color:#6366f1;text-decoration:underline;">View in Browser</a></p>' +
                        '</td></tr>\n';
                }
                default: return '';
            }
        }

        function escHtml(str) {
            if (!str) return '';
            return String(str)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;')
                .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
        }

        // ── Sync HTML textarea ────────────────────────────────────────────────
        function syncHtmlFromBlocks() {
            const area = document.getElementById('camp_html');
            if (!area) return;
            if (emailBlocks.length === 0) return; // Don't wipe a hand-written template
            area.value = generateEmailHtml(emailBlocks);
            if (typeof updateCampPreview === 'function') updateCampPreview();
        }

        // ── Canvas Rendering ──────────────────────────────────────────────────
        function veRenderCanvas(syncToSource) {
            if (typeof syncToSource === 'undefined') syncToSource = true;
            const canvas   = document.getElementById('canvas-blocks');
            const emptyHint = document.getElementById('canvas-empty-hint');
            if (!canvas) return;

            if (emailBlocks.length === 0) {
                canvas.innerHTML = '';
                if (emptyHint) {
                    const area = document.getElementById('camp_html');
                    const hasCustomHtml = area && area.value && area.value.trim().length > 0;
                    emptyHint.innerHTML = hasCustomHtml
                        ? '<i class="fa-solid fa-code fa-2x mb-3 text-success opacity-75"></i><div class="small fw-semibold text-dark">Custom HTML template is loaded intact.</div><div class="small text-muted mt-1">View/edit in the <strong>HTML Source</strong> tab or preview on the right.<br>Adding blocks here replaces HTML Source with block builder output.</div>'
                        : '<i class="fa-solid fa-wand-magic-sparkles fa-2x mb-3 opacity-25"></i><div class="small">Click a block on the left to add it to your email canvas.</div>';
                    emptyHint.style.display = 'block';
                }
                return;
            }
            if (emptyHint) emptyHint.style.display = 'none';

            canvas.innerHTML = '';
            emailBlocks.forEach(function(blk, idx) {
                const card = document.createElement('div');
                card.className = 'mb-2 border rounded bg-white position-relative';
                card.setAttribute('data-block-id', blk.id);
                card.style.cssText = 'transition:box-shadow .15s;';

                // ── toolbar ──
                const toolbar = document.createElement('div');
                toolbar.className = 'd-flex align-items-center gap-1 px-2 py-1 border-bottom bg-light';
                toolbar.style.cssText = 'border-radius:4px 4px 0 0;';
                toolbar.innerHTML =
                    '<span class="badge bg-primary-subtle text-primary small" style="font-size:0.68rem;">' + blk.type.toUpperCase() + '</span>' +
                    '<div class="ms-auto d-flex gap-1">' +
                    (idx > 0 ? '<button type="button" class="btn btn-xs btn-outline-secondary py-0 px-1 ve-move-up" data-id="' + blk.id + '" title="Move up" style="font-size:0.72rem;">&#8593;</button>' : '') +
                    (idx < emailBlocks.length - 1 ? '<button type="button" class="btn btn-xs btn-outline-secondary py-0 px-1 ve-move-down" data-id="' + blk.id + '" title="Move down" style="font-size:0.72rem;">&#8595;</button>' : '') +
                    '<button type="button" class="btn btn-xs btn-outline-primary py-0 px-1 ve-edit-block" data-id="' + blk.id + '" title="Edit block" style="font-size:0.72rem;">&#9998; Edit</button>' +
                    '<button type="button" class="btn btn-xs btn-outline-danger py-0 px-1 ve-delete-block" data-id="' + blk.id + '" title="Delete block" style="font-size:0.72rem;">&#128465;</button>' +
                    '</div>';
                card.appendChild(toolbar);

                // ── preview ──
                const preview = document.createElement('div');
                preview.className = 'p-2';
                preview.style.cssText = 'pointer-events:none;overflow:hidden;max-height:120px;';
                preview.innerHTML = renderBlockPreview(blk);
                card.appendChild(preview);

                // ── inline edit panel (hidden initially) ──
                const editPanel = document.createElement('div');
                editPanel.className = 've-edit-panel p-2 border-top bg-light';
                editPanel.style.display = (veEditingId === blk.id) ? 'block' : 'none';
                editPanel.innerHTML = buildEditFields(blk);
                card.appendChild(editPanel);

                canvas.appendChild(card);
            });

            wireCanvasEvents();
            if (syncToSource) {
                syncHtmlFromBlocks();
            }
        }

        // ── Block canvas preview ──────────────────────────────────────────────
        function renderBlockPreview(blk) {
            const d = blk.data || {};
            switch (blk.type) {
                case 'header':
                    return '<div style="background:' + (d.bg_color||'#1a56db') + ';padding:10px 14px;border-radius:4px;">' +
                        (d.logo_url ? '<img src="' + escHtml(d.logo_url) + '" style="height:28px;vertical-align:middle;margin-right:8px;">' : '<i class="fa-solid fa-building" style="color:' + (d.text_color||'#fff') + ';margin-right:8px;"></i>') +
                        '<strong style="color:' + (d.text_color||'#fff') + ';font-size:14px;">' + escHtml(d.company_name||'Company Name') + '</strong></div>';
                case 'hero':
                    return '<div style="background:' + (d.bg_color||'#f0f7ff') + ';padding:14px;border-radius:4px;text-align:center;">' +
                        '<div style="font-weight:700;font-size:16px;color:' + (d.text_color||'#1e293b') + ';">' + escHtml(d.heading||'Hero Heading') + '</div>' +
                        '<div style="font-size:12px;color:' + (d.text_color||'#1e293b') + ';opacity:.75;margin-top:4px;">' + escHtml((d.subtext||'').substring(0,80)) + '</div></div>';
                case 'text':
                    return '<div style="font-size:13px;color:#374151;line-height:1.5;">' + escHtml((d.content||'').substring(0,120)) + (((d.content||'').length>120)?'…':'') + '</div>';
                case 'image':
                    return '<div style="text-align:center;"><img src="' + escHtml(d.src||'') + '" style="max-width:100%;max-height:80px;border-radius:4px;" onerror="this.src=\'https://placehold.co/400x80/e2e8f0/94a3b8?text=Image\'"></div>';
                case 'button':
                    return '<div style="text-align:center;padding:6px 0;"><span style="display:inline-block;background:' + (d.bg_color||'#1a56db') + ';color:' + (d.text_color||'#fff') + ';padding:7px 20px;border-radius:5px;font-size:13px;font-weight:600;">' + escHtml(d.label||'Button') + '</span></div>';
                case 'divider':
                    return '<hr style="border:none;border-top:' + escHtml(d.height||'1') + 'px solid ' + (d.color||'#e2e8f0') + ';margin:4px 0;">';
                case 'columns':
                    return '<table width="100%" style="font-size:12px;color:#374151;"><tr>' +
                        '<td width="50%" style="padding-right:8px;border-right:1px dashed #e2e8f0;">' + escHtml((d.left||'').substring(0,60)) + '</td>' +
                        '<td width="50%" style="padding-left:8px;">' + escHtml((d.right||'').substring(0,60)) + '</td>' +
                        '</tr></table>';
                case 'footer':
                    return '<div style="background:#f8fafc;padding:8px;text-align:center;border-radius:4px;font-size:11px;color:#94a3b8;">' +
                        escHtml(d.company_name||'Company') + ' &bull; ' + escHtml(d.address||'{{company_address}}') +
                        '<br><span style="color:#6366f1;text-decoration:underline;">Unsubscribe</span></div>';
                default: return '<span class="text-muted small">' + blk.type + '</span>';
            }
        }

        // ── Inline edit field builder ─────────────────────────────────────────
        function buildEditFields(blk) {
            const d = blk.data || {};
            const id = blk.id;
            let html = '<div class="row g-2" style="font-size:0.8rem;">';

            const fld = function(label, name, val, type) {
                type = type || 'text';
                if (type === 'textarea') {
                    return '<div class="col-12"><label class="form-label small mb-1 fw-semibold">' + label + '</label>' +
                        '<textarea class="form-control form-control-sm ve-field" data-block-id="' + id + '" data-field="' + name + '" rows="3">' + escHtml(val||'') + '</textarea></div>';
                }
                return '<div class="col-md-6"><label class="form-label small mb-1 fw-semibold">' + label + '</label>' +
                    '<input type="' + type + '" class="form-control form-control-sm ve-field" data-block-id="' + id + '" data-field="' + name + '" value="' + escHtml(val||'') + '"></div>';
            };
            const colorFld = function(label, name, val) {
                return '<div class="col-md-6"><label class="form-label small mb-1 fw-semibold">' + label + '</label>' +
                    '<div class="d-flex gap-1"><input type="color" class="form-control form-control-sm form-control-color ve-field" data-block-id="' + id + '" data-field="' + name + '" value="' + escHtml(val||'#000000') + '" style="width:40px;padding:1px 2px;">' +
                    '<input type="text" class="form-control form-control-sm ve-field-color-text" data-block-id="' + id + '" data-field="' + name + '" value="' + escHtml(val||'#000000') + '"></div></div>';
            };

            switch (blk.type) {
                case 'header':
                    html += fld('Logo URL', 'logo_url', d.logo_url) + fld('Company Name', 'company_name', d.company_name) + colorFld('Background', 'bg_color', d.bg_color) + colorFld('Text Color', 'text_color', d.text_color);
                    break;
                case 'hero':
                    html += fld('Heading', 'heading', d.heading) + fld('Subtext', 'subtext', d.subtext) + colorFld('Background', 'bg_color', d.bg_color) + colorFld('Text Color', 'text_color', d.text_color);
                    break;
                case 'text':
                    html += fld('Content', 'content', d.content, 'textarea').replace('col-12', 'col-12');
                    // Fix: make textarea full-width
                    html = html.replace('col-md-6', 'col-12');
                    break;
                case 'image':
                    html += fld('Image URL', 'src', d.src) + fld('Alt Text', 'alt', d.alt) + fld('Link URL (optional)', 'link', d.link);
                    break;
                case 'button':
                    html += fld('Button Label', 'label', d.label) + fld('URL', 'url', d.url) + colorFld('Background', 'bg_color', d.bg_color) + colorFld('Text Color', 'text_color', d.text_color);
                    break;
                case 'divider':
                    html += fld('Line Color', 'color', d.color) + fld('Height (px)', 'height', d.height);
                    break;
                case 'columns':
                    html += fld('Left Column', 'left', d.left, 'textarea') + fld('Right Column', 'right', d.right, 'textarea');
                    break;
                case 'footer':
                    html += fld('Company Name', 'company_name', d.company_name) + fld('Address', 'address', d.address) + fld('Extra Line', 'extra', d.extra);
                    break;
            }

            html += '</div>';
            html += '<div class="mt-2 d-flex gap-1"><button type="button" class="btn btn-primary btn-sm ve-apply-edit" data-id="' + id + '"><i class="fa-solid fa-check me-1"></i>Apply</button>' +
                '<button type="button" class="btn btn-outline-secondary btn-sm ve-cancel-edit" data-id="' + id + '">Cancel</button></div>';
            return html;
        }

        // ── Wire canvas event listeners ───────────────────────────────────────
        function wireCanvasEvents() {
            // Move up
            document.querySelectorAll('.ve-move-up').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const idx = emailBlocks.findIndex(function(b){ return b.id === id; });
                    if (idx > 0) {
                        const tmp = emailBlocks[idx - 1];
                        emailBlocks[idx - 1] = emailBlocks[idx];
                        emailBlocks[idx] = tmp;
                        veRenderCanvas();
                    }
                });
            });

            // Move down
            document.querySelectorAll('.ve-move-down').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const idx = emailBlocks.findIndex(function(b){ return b.id === id; });
                    if (idx < emailBlocks.length - 1) {
                        const tmp = emailBlocks[idx + 1];
                        emailBlocks[idx + 1] = emailBlocks[idx];
                        emailBlocks[idx] = tmp;
                        veRenderCanvas();
                    }
                });
            });

            // Delete
            document.querySelectorAll('.ve-delete-block').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    emailBlocks = emailBlocks.filter(function(b){ return b.id !== id; });
                    if (veEditingId === id) veEditingId = null;
                    veRenderCanvas();
                });
            });

            // Open edit panel
            document.querySelectorAll('.ve-edit-block').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    veEditingId = (veEditingId === id) ? null : id;
                    veRenderCanvas();
                    // Scroll to card
                    const card = document.querySelector('[data-block-id="' + id + '"]');
                    if (card) card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                });
            });

            // Apply edit
            document.querySelectorAll('.ve-apply-edit').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const id = this.getAttribute('data-id');
                    const blk = emailBlocks.find(function(b){ return b.id === id; });
                    if (!blk) return;

                    // Gather all ve-field inputs for this block
                    const card = document.querySelector('[data-block-id="' + id + '"]');
                    if (card) {
                        card.querySelectorAll('.ve-field').forEach(function(input) {
                            const field = input.getAttribute('data-field');
                            if (field) blk.data[field] = input.value;
                        });
                    }
                    veEditingId = null;
                    veRenderCanvas();
                });
            });

            // Cancel edit
            document.querySelectorAll('.ve-cancel-edit').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    veEditingId = null;
                    veRenderCanvas();
                });
            });

            // Sync color pickers ↔ text inputs
            document.querySelectorAll('input[type="color"].ve-field').forEach(function(picker) {
                picker.addEventListener('input', function() {
                    const field = this.getAttribute('data-field');
                    const blockId = this.getAttribute('data-block-id');
                    const textInput = this.closest('.d-flex') ? this.closest('.d-flex').querySelector('.ve-field-color-text') : null;
                    if (textInput) textInput.value = this.value;
                });
            });
        }

        // ── Add block from palette ─────────────────────────────────────────────
        function addBlock(type) {
            const defaults = JSON.parse(JSON.stringify(blockDefaults[type] || {}));
            emailBlocks.push({ id: genId(), type: type, data: defaults });
            veEditingId = null;
            veRenderCanvas();
        }

        // ── Palette click handlers ─────────────────────────────────────────────
        document.querySelectorAll('.ve-add-block').forEach(function(btn) {
            btn.addEventListener('click', function() {
                addBlock(this.getAttribute('data-block-type'));
            });
        });

        // Clear canvas
        const veClearBtn = document.getElementById('ve-clear-canvas');
        if (veClearBtn) {
            veClearBtn.addEventListener('click', function() {
                if (emailBlocks.length === 0) return;
                if (confirm('Clear all blocks from the canvas? The HTML Source tab will retain its content.')) {
                    emailBlocks = [];
                    veEditingId = null;
                    veRenderCanvas();
                }
            });
        }

        // ── Tab switch: Visual → HTML: sync blocks → html ─────────────────────
        const htmlTabBtn = document.getElementById('c-html-tab');
        if (htmlTabBtn) {
            htmlTabBtn.addEventListener('click', function() {
                if (emailBlocks.length > 0) syncHtmlFromBlocks();
            });
        }

        // ── Tab switch: HTML → Visual: parse VE HTML cleanly without overwriting custom templates ──────
        const visualTabBtn = document.getElementById('tab-visual-btn');
        if (visualTabBtn) {
            visualTabBtn.addEventListener('click', function() {
                if (emailBlocks.length === 0) {
                    const area = document.getElementById('camp_html');
                    if (area && area.value && area.value.trim()) {
                        const parsed = veParseHtmlToBlocks(area.value);
                        if (parsed && parsed.length) {
                            emailBlocks = parsed;
                        }
                    }
                    veRenderCanvas(false);
                }
            });
        }

        // ── Best-effort HTML parser ───────────────────────────────────────────
        function veParseHtmlToBlocks(html) {
            // Only convert HTML created by Raptor Visual Editor; never strip or reconstruct custom user/loaded templates
            if (!html || html.indexOf('data-raptor-ve="1"') === -1) {
                return [];
            }
            const blocks = [];
            try {
                const parser = new DOMParser();
                const doc    = parser.parseFromString(html, 'text/html');

                doc.querySelectorAll('table[data-raptor-ve="1"] > tbody > tr > td[style]').forEach(function(td) {
                    const style = td.getAttribute('style') || '';
                    const text  = (td.textContent || '').trim();

                    // Header: contains strong + bg color in blue-ish range
                    if (style.includes('background:#1a56db') || style.includes('background: #1a56db')) {
                        const strong = td.querySelector('strong');
                        blocks.push({ id: genId(), type: 'header', data: Object.assign({}, blockDefaults.header, {
                            company_name: strong ? strong.textContent.trim() : 'Company',
                            bg_color: '#1a56db'
                        })});
                        return;
                    }
                    // Hero: has h1
                    if (td.querySelector('h1')) {
                        const h1  = td.querySelector('h1');
                        const sub = td.querySelector('p');
                        blocks.push({ id: genId(), type: 'hero', data: Object.assign({}, blockDefaults.hero, {
                            heading: h1 ? h1.textContent.trim() : '',
                            subtext: sub ? sub.textContent.trim() : ''
                        })});
                        return;
                    }
                    // Button: has an <a> with display:inline-block
                    const a = td.querySelector('a[style*="display:inline-block"]');
                    if (a) {
                        blocks.push({ id: genId(), type: 'button', data: Object.assign({}, blockDefaults.button, {
                            label: a.textContent.trim(),
                            url: a.getAttribute('href') || '#'
                        })});
                        return;
                    }
                    // Image: has img and no other significant text
                    if (td.querySelector('img') && text.length < 5) {
                        const img = td.querySelector('img');
                        blocks.push({ id: genId(), type: 'image', data: Object.assign({}, blockDefaults.image, {
                            src: img.getAttribute('src') || '',
                            alt: img.getAttribute('alt') || ''
                        })});
                        return;
                    }
                    // Divider: has hr
                    if (td.querySelector('hr')) {
                        blocks.push({ id: genId(), type: 'divider', data: Object.assign({}, blockDefaults.divider)});
                        return;
                    }
                    // Footer: has unsubscribe link
                    if (html.toLowerCase().includes('unsubscribe') && style.includes('background:#f8fafc')) {
                        blocks.push({ id: genId(), type: 'footer', data: Object.assign({}, blockDefaults.footer)});
                        return;
                    }
                    // 2-column: has nested table with 2 tds width=50%
                    const innerTable = td.querySelector('table');
                    if (innerTable) {
                        const cols = innerTable.querySelectorAll('td[width="50%"]');
                        if (cols.length === 2) {
                            blocks.push({ id: genId(), type: 'columns', data: {
                                left:  cols[0].textContent.trim(),
                                right: cols[1].textContent.trim()
                            }});
                            return;
                        }
                    }
                    // Generic text block (has non-trivial text)
                    if (text.length > 10) {
                        blocks.push({ id: genId(), type: 'text', data: { content: text.substring(0, 800) }});
                    }
                });
            } catch(e) {
                // Parsing failed; return empty so canvas keeps existing HTML
                return [];
            }
            return blocks;
        }

        // Expose helpers for btn-load-tpl handler
        window.veParseHtmlToBlocks = veParseHtmlToBlocks;
        window.veRenderCanvas = veRenderCanvas;
        window.veResetBlocks = function(newBlocks, syncToSource) {
            emailBlocks = Array.isArray(newBlocks) ? newBlocks : [];
            veEditingId = null;
            veRenderCanvas(syncToSource === true);
        };
        window.emailBlocks = emailBlocks; // keep reference

        // ── Init: if editing an existing campaign, preserve custom HTML verbatim ─
        (function initVisualEditor() {
            const area = document.getElementById('camp_html');
            let isVeTemplate = false;
            if (area && area.value && area.value.trim()) {
                const parsed = veParseHtmlToBlocks(area.value);
                if (parsed && parsed.length) {
                    emailBlocks = parsed;
                    isVeTemplate = true;
                } else {
                    const htmlTabBtn = document.getElementById('c-html-tab');
                    if (htmlTabBtn && window.bootstrap && bootstrap.Tab) {
                        new bootstrap.Tab(htmlTabBtn).show();
                    }
                }
            }
            veRenderCanvas(false);
            if (!isVeTemplate && typeof updateCampPreview === 'function') {
                updateCampPreview();
            }
        })();

    })(); // end IIFE visual editor
    // =========================================================================
    // END VISUAL EDITOR
    // =========================================================================

    // =========================================================================
    // 5-STEP CAMPAIGN BUILDER FLOW CONTROLLER
    // =========================================================================
    let currentFlowMode = 'all';
    let currentFlowStep = 1;

    window.setCampaignFlowMode = function(mode) {
        currentFlowMode = (mode === 'guided') ? 'guided' : 'all';
        const btnAll = document.getElementById('btn-mode-all-steps');
        const btnGuided = document.getElementById('btn-mode-guided');
        if (btnAll) btnAll.classList.toggle('active', currentFlowMode === 'all');
        if (btnGuided) btnGuided.classList.toggle('active', currentFlowMode === 'guided');

        document.querySelectorAll('.guided-step-nav').forEach(function(nav) {
            nav.classList.toggle('d-none', currentFlowMode !== 'guided');
            nav.classList.toggle('d-flex', currentFlowMode === 'guided');
        });

        document.querySelectorAll('.campaign-step-card').forEach(function(card) {
            if (currentFlowMode === 'all') {
                card.classList.remove('d-none');
            } else {
                const st = parseInt(card.getAttribute('data-step') || '1', 10);
                card.classList.toggle('d-none', st !== currentFlowStep);
            }
        });

        if (currentFlowMode === 'guided' && currentFlowStep === 5 && typeof toggleDeliverySettingsBody === 'function') {
            toggleDeliverySettingsBody(true);
        }
        window.updateCampaignFlowUI();
    };

    window.jumpToCampaignStep = function(stepNum) {
        currentFlowStep = Math.max(1, Math.min(5, parseInt(stepNum, 10) || 1));
        if (currentFlowMode === 'guided') {
            document.querySelectorAll('.campaign-step-card').forEach(function(card) {
                const st = parseInt(card.getAttribute('data-step') || '1', 10);
                card.classList.toggle('d-none', st !== currentFlowStep);
            });
        }
        if (currentFlowStep === 5 && typeof toggleDeliverySettingsBody === 'function') {
            toggleDeliverySettingsBody(true);
        }
        const target = document.getElementById('step-card-' + currentFlowStep);
        if (target && typeof target.scrollIntoView === 'function') {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        window.updateCampaignFlowUI();
    };

    window.updateCampaignFlowUI = function() {
        const nameEl = document.getElementById('campaign_name');
        const listEl = document.getElementById('audience_list');
        const segEl = document.getElementById('audience_segment');
        const fromEmailEl = document.getElementById('from_email');
        const fromNameEl = document.getElementById('from_name');
        const rotEl = document.getElementById('use_domain_rotation');
        const subAEl = document.getElementById('subject_a');
        const htmlEl = document.getElementById('camp_html');
        const pacingEl = document.getElementById('send_interval_seconds');
        const warmupEl = document.getElementById('is_warmup_enabled');
        const opensEl = document.getElementById('track_opens');
        const clicksEl = document.getElementById('track_clicks');

        const hasName = !!(nameEl && nameEl.value.trim());
        const hasAudience = !!(
            (listEl && listEl.value && listEl.value !== '')
            || (segEl && segEl.value && segEl.value !== '')
        );
        const step1Done = hasName && hasAudience;
        const step2Done = !!(fromEmailEl && fromEmailEl.value.trim() && fromNameEl && fromNameEl.value.trim());
        const step3Done = !!(subAEl && subAEl.value.trim());
        const step4Done = !!(htmlEl && htmlEl.value.trim().length > 20);
        const stepDoneMap = { 1: step1Done, 2: step2Done, 3: step3Done, 4: step4Done, 5: true };

        document.querySelectorAll('.flow-step-btn').forEach(function(btn) {
            const st = parseInt(btn.getAttribute('data-step') || '1', 10);
            const isActive = (st === currentFlowStep);
            const isDone = !!stepDoneMap[st];
            const badgeEl = btn.querySelector('.flow-step-badge');
            if (badgeEl) {
                badgeEl.innerHTML = isDone ? '<i class="fa-solid fa-check"></i>' : String(st);
            }
            btn.classList.remove('btn-primary', 'btn-outline-secondary', 'btn-outline-success');
            if (isActive) {
                btn.classList.add('btn-primary');
            } else if (isDone) {
                btn.classList.add('btn-outline-success');
            } else {
                btn.classList.add('btn-outline-secondary');
            }
        });

        // Update Sidebar Quick Summary & Delivery Summary
        const sumAud = document.getElementById('sum-audience');
        if (sumAud) {
            if (listEl && listEl.value) {
                const opt = listEl.options[listEl.selectedIndex];
                sumAud.textContent = opt ? opt.textContent.replace(/\s+/g, ' ').trim() : 'List #' + listEl.value;
            } else if (segEl && segEl.value) {
                const opt = segEl.options[segEl.selectedIndex];
                sumAud.textContent = opt ? opt.textContent.trim() : 'Segment #' + segEl.value;
            } else {
                sumAud.textContent = 'Not selected';
            }
        }
        const sumSender = document.getElementById('sum-sender');
        if (sumSender) {
            if (rotEl && rotEl.checked) {
                const cnt = document.querySelectorAll('.pool-sender-checkbox:checked').length;
                sumSender.textContent = 'Pool Rotation (' + cnt + ' mails)';
            } else {
                sumSender.textContent = (fromEmailEl && fromEmailEl.value.trim()) ? fromEmailEl.value.trim() : '--';
            }
        }
        const sumSub = document.getElementById('sum-subject');
        if (sumSub) {
            sumSub.textContent = (subAEl && subAEl.value.trim()) ? subAEl.value.trim() : 'Not entered';
        }

        const gapSec = (pacingEl && pacingEl.value) ? pacingEl.value : '120';
        const warmTxt = (warmupEl && warmupEl.checked) ? 'Warm-Up ON' : 'Warm-Up OFF';
        const trkTxt = ((opensEl && opensEl.checked) || (clicksEl && clicksEl.checked)) ? 'Opens & Clicks Tracked' : 'Tracking Minimal';
        const delivHeaderSum = document.getElementById('delivery-settings-summary-text');
        if (delivHeaderSum) {
            delivHeaderSum.innerHTML = gapSec + 's per-domain gap &bull; ' + warmTxt + ' &bull; ' + trkTxt;
        }
        const sumDeliv = document.getElementById('sum-delivery');
        if (sumDeliv) {
            sumDeliv.textContent = gapSec + 's • ' + warmTxt;
        }
    };

    // Ensure HTML5 validation reveals the step holding an invalid field when in Guided mode
    const campForm = document.getElementById('campaign-form');
    if (campForm) {
        campForm.addEventListener('invalid', function(ev) {
            if (currentFlowMode === 'guided' && ev.target) {
                const card = ev.target.closest('.campaign-step-card');
                if (card) {
                    const st = parseInt(card.getAttribute('data-step') || '1', 10);
                    window.jumpToCampaignStep(st);
                }
            }
        }, true);

        ['input', 'change'].forEach(function(evtName) {
            campForm.addEventListener(evtName, function() {
                window.updateCampaignFlowUI();
            });
        });
    }

    window.updateCampaignFlowUI();
});
</script>

