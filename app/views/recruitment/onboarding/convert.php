<?php
/**
 * Raptor CRM — 1-Click Employee Conversion Confirmation Gate View (Sprint 8)
 * -------------------------------------------------------------------------
 */

$v = static fn(string $key, $default = '') => htmlspecialchars((string) ($form[$key] ?? $default));
?>
<div class="ats container-fluid py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
            <li class="breadcrumb-item"><a href="index.php?route=recruitment_onboarding/index">Onboarding & Conversion</a></li>
            <li class="breadcrumb-item active" aria-current="page">Convert to Permanent Employee</li>
        </ol>
    </nav>

    <!-- Confirmation Warning Gate Banner -->
    <div class="alert alert-warning border-warning d-flex align-items-center mb-4 shadow-sm" role="alert">
        <i class="fa-solid fa-triangle-exclamation fs-3 text-warning me-3"></i>
        <div>
            <h5 class="alert-heading fw-bold mb-1">CONFIRMATION GATE: Permanent Employee Conversion</h5>
            <p class="mb-0 small">
                This creates an active employee with a login, and marks the candidate as <strong>Hired</strong>. It cannot be undone here.
            </p>
        </div>
    </div>

    <?php if ($has_failed): ?>
    <div class="alert alert-danger"><strong>A background check failed.</strong> This person cannot be converted until that is resolved. <a class="alert-link" href="index.php?route=recruitment_onboarding/show/<?= (int)$application['application_id'] ?>">Open the checks</a></div>
    <?php endif; ?>

    <div class="row justify-content-center">
        <div class="col-lg-10">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-transparent py-3">
                    <h4 class="fw-bold mb-0">Convert Accepted Candidate to Permanent Employee</h4>
                    <p class="text-muted small mb-0">
                        Candidate: <strong><?= htmlspecialchars($candidate['first_name'] . ' ' . $candidate['last_name']) ?></strong> (<?= htmlspecialchars($candidate['candidate_code']) ?>)
                        &bull; Offer: <strong><?= htmlspecialchars($offer['offer_code']) ?></strong>
                        &bull; Proposed Joining: <strong><?= date('d M Y', strtotime($offer['proposed_joining_date'])) ?></strong>
                    </p>
                </div>
                <div class="card-body p-4">
                    <form method="POST" action="index.php?route=recruitment_onboarding/executeConversion">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                        <input type="hidden" name="application_id" value="<?= (int)$application['application_id'] ?>">

                        <h6 class="fw-bold text-primary mb-3">Mapped Employee Profile Fields</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Full Legal Name</label>
                                <input type="text" class="form-control bg-light" readonly value="<?= htmlspecialchars($candidate['first_name'] . ' ' . $candidate['last_name']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Corporate / Primary Email</label>
                                <input type="email" class="form-control bg-light" readonly value="<?= htmlspecialchars($candidate['email']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Employee Reference Code <span class="text-danger">*</span></label>
                                <input type="text" name="employee_code" class="form-control fw-bold" required maxlength="50" value="<?= $v('employee_code', $suggested_code) ?>">
                                <div class="form-text">The next free code. You can change it.</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Official Designation <span class="text-danger">*</span></label>
                                <input type="text" name="job_title" class="form-control" required value="<?= $v('job_title', $offer['job_title']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Department <span class="text-danger">*</span></label>
                                <select name="department" class="form-select" required>
                                    <?php foreach (array_unique(array_merge($departments, [$offer['department']])) as $dept): ?>
                                    <option value="<?= htmlspecialchars($dept) ?>" <?= ($form['department'] ?? $offer['department']) === $dept ? 'selected' : '' ?>><?= htmlspecialchars($dept) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Work Location <span class="text-danger">*</span></label>
                                <input type="text" name="work_location" class="form-control" required value="<?= $v('work_location', $offer['work_location']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Employment Type</label>
                                <select name="employment_type" class="form-select">
                                    <option value="full_time" <?= ($form['employment_type'] ?? $offer['employment_type']) === 'full_time' ? 'selected' : '' ?>>Full-Time Permanent</option>
                                    <option value="part_time" <?= ($form['employment_type'] ?? $offer['employment_type']) === 'part_time' ? 'selected' : '' ?>>Part-Time</option>
                                    <option value="contract" <?= ($form['employment_type'] ?? $offer['employment_type']) === 'contract' ? 'selected' : '' ?>>Contract</option>
                                    <option value="internship" <?= ($form['employment_type'] ?? $offer['employment_type']) === 'internship' ? 'selected' : '' ?>>Internship</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Effective Date of Joining <span class="text-danger">*</span></label>
                                <input type="date" name="date_of_joining" class="form-control fw-bold text-primary" required value="<?= $v('date_of_joining', $offer['proposed_joining_date']) ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="monthlySalary">Monthly Salary for Payroll (INR) <span class="text-danger">*</span></label>
                                <input type="number" step="any" min="1" name="monthly_salary" id="monthlySalary" class="form-control" required value="<?= $v('monthly_salary', round((float)$offer['annual_ctc'] / 12, 2)) ?>">
                                <div class="form-text">The annual CTC divided by 12. Payroll works with the monthly amount.</div>
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" name="pf_applicable" value="1" id="pfApplicable" <?= !$form || !empty($form['pf_applicable']) ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="pfApplicable">Provident fund (PF) applies</label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold" for="tempPassword">Temporary Password</label>
                                <input type="password" name="temporary_password" id="tempPassword" class="form-control" minlength="8" autocomplete="new-password">
                                <div class="form-text">At least 8 characters. Must be changed at first sign-in. Leave empty to let the person use "Forgot password".</div>
                            </div>
                            <div class="col-md-12">
                                <div class="card bg-light border p-3">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <span class="small text-muted fw-semibold d-block">Annual Compensation (CTC)</span>
                                            <span class="h4 fw-bold text-success mb-0">₹ <?= number_format((float)($offer['annual_ctc'] ?? 0), 2) ?></span>
                                            <span class="small text-muted ms-2">(Fixed: ₹ <?= number_format((float)($offer['fixed_salary'] ?? 0), 2) ?>)</span>
                                        </div>
                                        <div class="badge bg-success-subtle text-success border border-success-subtle p-2">
                                            <i class="fa-solid fa-circle-check me-1"></i> Pre-Approved in Offer
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <?php if ($open_points): ?>
                        <div class="alert alert-warning">
                            <strong>Still open:</strong>
                            <ul class="mb-2"><?php foreach ($open_points as $point): ?><li><?= htmlspecialchars($point) ?></li><?php endforeach; ?></ul>
                            <label class="form-label small fw-semibold" for="overrideReason">Why does this person join without these? <span class="text-danger">*</span></label>
                            <input type="text" name="override_reason" id="overrideReason" class="form-control" required maxlength="250" value="<?= $v('override_reason') ?>">
                        </div>
                        <?php endif; ?>
                        <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center pt-3 border-top">
                            <a href="index.php?route=recruitment_onboarding/show/<?= (int)$application['application_id'] ?>" class="btn btn-outline-secondary">
                                <i class="fa-solid fa-arrow-left me-1"></i> Cancel / Return
                            </a>
                            <button type="submit" class="btn btn-primary px-4 py-2 fw-bold" <?= $has_failed ? 'disabled' : '' ?>>
                                <i class="fa-solid fa-user-check me-1"></i> CONFIRM & CONVERT TO EMPLOYEE
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

