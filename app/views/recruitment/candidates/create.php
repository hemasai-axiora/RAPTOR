<?php
/**
 * Raptor CRM — Add Candidate Intake Form (Sprint 4)
 * -------------------------------------------------------------------------
 */

$v = static fn(string $key, $default = '') => htmlspecialchars((string) ($form[$key] ?? $default));
?>
<div class="ats container-fluid py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
            <li class="breadcrumb-item"><a href="index.php?route=recruitment_candidate/index">Candidate Directory</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= $candidate_id ? 'Edit Candidate' : 'Add Candidate' ?></li>
        </ol>
    </nav>

    <div class="row justify-content-center">
        <div class="col-lg-10">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-transparent py-3">
                    <h4 class="fw-bold mb-0"><?= $candidate_id ? 'Edit Candidate' : 'Add Candidate to Talent Master' ?></h4>
                    <p class="text-muted small mb-0"><?= $candidate_id ? 'Changes apply to all applications of this person.' : 'If the email or phone is already known, that profile is updated instead of adding a second one.' ?></p>
                </div>
                <div class="card-body p-4">
                    <form method="POST" action="index.php?route=recruitment_candidate/<?= $candidate_id ? 'update/' . (int) $candidate_id : 'store' ?>" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

                        <!-- Basic Information -->
                        <h6 class="fw-bold text-primary mb-3">1. Personal Information</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">First Name <span class="text-danger">*</span></label>
                                <input type="text" name="first_name" class="form-control" required placeholder="e.g. Rahul" value="<?= $v('first_name') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Last Name <span class="text-danger">*</span></label>
                                <input type="text" name="last_name" class="form-control" required placeholder="e.g. Verma" value="<?= $v('last_name') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Email Address <span class="text-danger">*</span></label>
                                <input type="email" name="email" class="form-control" required placeholder="rahul.verma@example.com" value="<?= $v('email') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Phone Number <span class="text-danger">*</span></label>
                                <input type="tel" name="phone" class="form-control" required placeholder="+91 98765 43210" value="<?= $v('phone') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">City</label>
                                <input type="text" name="city" class="form-control" placeholder="e.g. Bengaluru" value="<?= $v('city') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Country</label>
                                <input type="text" name="country" class="form-control" value="<?= $v('country', 'India') ?>">
                            </div>
                        </div>

                        <!-- Professional Background -->
                        <h6 class="fw-bold text-primary mb-3">2. Professional Profile</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Current Company</label>
                                <input type="text" name="current_company" class="form-control" placeholder="e.g. Infosys Ltd" value="<?= $v('current_company') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Current Designation</label>
                                <input type="text" name="current_designation" class="form-control" placeholder="e.g. Senior Software Engineer" value="<?= $v('current_designation') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Total Experience (Years)</label>
                                <input type="number" step="0.5" min="0" name="total_experience_years" class="form-control" value="<?= $v('total_experience_years', 0) ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Notice Period (Days)</label>
                                <input type="number" min="0" max="365" name="notice_period_days" class="form-control" placeholder="e.g. 30" value="<?= $v('notice_period_days') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Highest Education</label>
                                <input type="text" name="highest_education" class="form-control" placeholder="e.g. B.Tech Computer Science" value="<?= $v('highest_education') ?>">
                            </div>
                            <div class="col-md-12">
                                <label class="form-label small fw-semibold">Primary Skills (comma separated)</label>
                                <input type="text" name="primary_skills" class="form-control" placeholder="PHP 8.2, MySQL, Redis, AWS, Docker" value="<?= $v('primary_skills') ?>">
                            </div>
                            <div class="col-md-12">
                                <label class="form-label small fw-semibold">Other Skills (comma separated)</label>
                                <input type="text" name="secondary_skills" class="form-control" value="<?= $v('secondary_skills') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">LinkedIn Profile</label>
                                <input type="url" name="linkedin_url" class="form-control" placeholder="https://www.linkedin.com/in/..." value="<?= $v('linkedin_url') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Portfolio / Website</label>
                                <input type="url" name="portfolio_url" class="form-control" placeholder="https://" value="<?= $v('portfolio_url') ?>">
                            </div>
                        </div>

                        <!-- Compensation & Confidential Details -->
                        <h6 class="fw-bold text-primary mb-3">3. Compensation (HR Protected)</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Current Annual CTC (₹)</label>
                                <input type="number" step="any" min="0" name="current_ctc" class="form-control" placeholder="e.g. 1200000" value="<?= $v('current_ctc') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Expected Annual CTC (₹)</label>
                                <input type="number" step="any" min="0" name="expected_ctc" class="form-control" placeholder="e.g. 1500000" value="<?= $v('expected_ctc') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Candidate Source</label>
                                <select name="source" class="form-select">
                                    <?php foreach (['direct' => 'Direct Sourcing', 'career_portal' => 'Career Portal', 'linkedin' => 'LinkedIn', 'referral' => 'Employee Referral', 'agency' => 'External Agency', 'other' => 'Other'] as $key => $label): ?>
                                    <option value="<?= $key ?>" <?= ($form['source'] ?? 'direct') === $key ? 'selected' : '' ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Source Detail / Referrer Name</label>
                                <input type="text" name="source_detail" class="form-control" placeholder="e.g. Referred by Alex Vance" value="<?= $v('source_detail') ?>">
                            </div>
                        </div>

                        <?php if (!$candidate_id): ?>
                        <!-- Document Attachment -->
                        <h6 class="fw-bold text-primary mb-3">4. Resume / CV Attachment</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-md-12">
                                <label class="form-label small fw-semibold">Upload Candidate Resume (PDF or Word, up to 5 MB)</label>
                                <input type="file" name="resume" class="form-control" accept=".pdf,.doc,.docx">
                                <div class="form-text">Stored securely in private authenticated storage.</div>
                            </div>
                        </div>

                        <?php endif; ?>
                        <div class="d-flex justify-content-end gap-2">
                            <a href="index.php?route=recruitment_candidate/<?= $candidate_id ? 'show/' . (int) $candidate_id : 'index' ?>" class="btn btn-outline-secondary">Cancel</a>
                            <button type="submit" class="btn btn-primary px-4">
                                <i class="fa-solid fa-circle-check me-1"></i> Save Candidate Profile
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

