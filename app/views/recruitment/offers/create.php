<?php
/**
 * Raptor CRM — Create Job Offer Wizard View (Sprint 7)
 * -------------------------------------------------------------------------
 */

$v = static fn(string $key, $default = '') => htmlspecialchars((string) ($form[$key] ?? $default));
$is = static fn(string $key, $value, $default = '') => (string) ($form[$key] ?? $default) === (string) $value ? 'selected' : '';
?>
<div class="ats container-fluid py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
            <li class="breadcrumb-item"><a href="index.php?route=recruitment_offer/index">Offer Management</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= $offer ? 'Revise ' . htmlspecialchars($offer['offer_code']) : 'Create Offer Proposal' ?></li>
        </ol>
    </nav>

    <div class="row justify-content-center">
        <div class="col-lg-10">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-transparent py-3">
                    <h4 class="fw-bold mb-0"><?= $offer ? 'Revise Job Offer' : 'Create Job Offer Proposal' ?></h4>
                    <p class="text-muted small mb-0">The offer goes to the department head and HR for approval. Above the approved budget, the CEO approves it too.</p>
                </div>
                <div class="card-body p-4">
                    <form method="POST" action="index.php?route=recruitment_offer/<?= $offer ? 'update/' . (int)$offer['offer_id'] : 'store' ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

                        <!-- Position & Candidate Alignment -->
                        <h6 class="fw-bold text-primary mb-3">1. Candidate & Position Alignment</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-12">
                                <label class="form-label small fw-semibold">Candidate Application <span class="text-danger">*</span></label>
                                <?php if ($offer): ?>
                                <input type="hidden" name="application_id" value="<?= (int)$offer['application_id'] ?>">
                                <input type="text" class="form-control" readonly value="<?= htmlspecialchars($offer['first_name'] . ' ' . $offer['last_name']) ?>">
                                <?php else: ?>
                                <select name="application_id" id="offerApplication" class="form-select" required>
                                    <option value="">Select Candidate Application...</option>
                                    <?php foreach ($eligible_apps as $app): ?>
                                        <option value="<?= (int)$app['application_id'] ?>" <?= $is('application_id', (int)$app['application_id']) ?>
                                                data-fill="<?= htmlspecialchars(json_encode(['job_title' => $app['job_title'], 'department' => $app['department'], 'work_location' => $app['location'], 'employment_type' => $app['employment_type'], 'reporting_manager_id' => $app['hiring_manager_id']]), ENT_QUOTES) ?>"
                                                data-budget="<?= (float)($app['budget_allocated'] ?: $app['max_salary']) ?>">
                                            <?= htmlspecialchars($app['first_name'] . ' ' . $app['last_name']) ?> &bull; <?= htmlspecialchars($app['job_title']) ?> (<?= htmlspecialchars($app['application_code']) ?>, <?= htmlspecialchars(ApplicationStageService::STAGES[$app['current_stage']]) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text" id="offerBudget"><?= $eligible_apps ? '' : 'No candidate is ready for an offer. Shortlist a candidate in the pipeline first.' ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Offered Position Title <span class="text-danger">*</span></label>
                                <input type="text" name="job_title" class="form-control" required placeholder="e.g. Senior Software Engineer" maxlength="150" value="<?= $v('job_title') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Department <span class="text-danger">*</span></label>
                                <select name="department" class="form-select" required>
                                    <option value="">Select Department...</option>
                                    <?php foreach (array_unique(array_filter(array_merge($departments, array_column($eligible_apps, 'department'), [$form['department'] ?? '']))) as $dept): ?>
                                    <option value="<?= htmlspecialchars($dept) ?>" <?= $is('department', $dept) ?>><?= htmlspecialchars($dept) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Work Location <span class="text-danger">*</span></label>
                                <input type="text" name="work_location" class="form-control" required placeholder="e.g. Hyderabad" value="<?= $v('work_location') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Employment Type</label>
                                <select name="employment_type" class="form-select">
                                    <?php foreach (['full_time' => 'Full-Time Permanent', 'part_time' => 'Part-Time', 'contract' => 'Fixed-Term Contract', 'internship' => 'Internship'] as $key => $label): ?>
                                    <option value="<?= $key ?>" <?= $is('employment_type', $key, 'full_time') ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Reporting Manager</label>
                                <select name="reporting_manager_id" class="form-select">
                                    <option value="">Select Manager...</option>
                                    <?php foreach ($managers as $m): ?>
                                        <option value="<?= (int)$m['user_id'] ?>" <?= $is('reporting_manager_id', (int)$m['user_id']) ?>>
                                            <?= htmlspecialchars($m['name']) ?> (<?= htmlspecialchars($m['role_name']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- Compensation Breakdown -->
                        <h6 class="fw-bold text-primary mb-3">2. Compensation Package Breakdown (INR)</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Total Annual Cost to Company (CTC) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white">₹</span>
                                    <input type="number" step="any" min="0" name="annual_ctc" class="form-control form-control-lg fw-bold" required placeholder="e.g. 1500000" value="<?= $v('annual_ctc') ?>">
                                </div>
                                <div class="form-text">Fixed plus variable pay cannot be more than the CTC. The joining bonus is paid on top.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Fixed Base Salary (Annual) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white">₹</span>
                                    <input type="number" step="any" min="0" name="fixed_salary" class="form-control form-control-lg" required placeholder="e.g. 1300000" value="<?= $v('fixed_salary') ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Variable / Performance Pay (Annual)</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white">₹</span>
                                    <input type="number" step="any" min="0" name="variable_pay" class="form-control" value="<?= $v('variable_pay', 0) ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Joining / Sign-On Bonus</label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white">₹</span>
                                    <input type="number" step="any" min="0" name="joining_bonus" class="form-control" value="<?= $v('joining_bonus', 0) ?>">
                                </div>
                            </div>
                        </div>

                        <!-- Timeline & Key Dates -->
                        <h6 class="fw-bold text-primary mb-3">3. Onboarding & Expiry Terms</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Proposed Joining Date <span class="text-danger">*</span></label>
                                <input type="date" name="proposed_joining_date" class="form-control" min="<?= date('Y-m-d') ?>" value="<?= $v('proposed_joining_date') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Offer Expiry Date <span class="text-danger">*</span></label>
                                <input type="date" name="offer_expiry_date" class="form-control" min="<?= date('Y-m-d') ?>" value="<?= $v('offer_expiry_date') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Probation Period (Months)</label>
                                <input type="number" name="probation_period_months" class="form-control" value="<?= $v('probation_period_months', 3) ?>" min="0" max="12">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Standard Notice Period (Days)</label>
                                <input type="number" name="notice_period_days" class="form-control" value="<?= $v('notice_period_days', 30) ?>" min="0" max="90">
                            </div>
                        </div>

                        <div class="d-flex justify-content-end gap-2">
                            <a href="index.php?route=recruitment_offer/<?= $offer ? 'show/' . (int)$offer['offer_id'] : 'index' ?>" class="btn btn-outline-secondary">Cancel</a>
                            <button type="submit" class="btn btn-primary px-4">
                                <i class="fa-solid fa-file-circle-check me-1"></i> <?= $offer ? 'Send for approval again' : 'Submit Offer for Approval' ?>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var form = document.querySelector('.ats form'), select = document.getElementById('offerApplication');
    var ctc = form.elements.annual_ctc, fixed = form.elements.fixed_salary, variable = form.elements.variable_pay;
    // CTC = fixed + variable, so work the third figure out
    function balance() { if (ctc.value !== '' && Number(ctc.value) >= Number(variable.value)) { fixed.value = Number(ctc.value) - Number(variable.value || 0); } }
    ctc.addEventListener('input', balance);
    variable.addEventListener('input', balance);
    if (!select) { return; }
    function fill(overwrite) {
        var option = select.selectedOptions[0];
        if (!option || !option.dataset.fill) { return; }
        var data = JSON.parse(option.dataset.fill);
        Object.keys(data).forEach(function (name) { if (data[name] && (overwrite || !form.elements[name].value)) { form.elements[name].value = data[name]; } });
        var budget = Number(option.dataset.budget);
        document.getElementById('offerBudget').textContent = budget ? 'Approved budget: \u20b9 ' + budget.toLocaleString('en-IN') + ' a year' : 'No budget was set on the requisition.';
    }
    select.addEventListener('change', function () { fill(true); });
    fill(false);
})();
</script>
