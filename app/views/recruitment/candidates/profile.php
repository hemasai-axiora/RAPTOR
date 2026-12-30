<?php
/**
 * Raptor CRM — Candidate 360 Profile View (Sprint 4)
 * -------------------------------------------------------------------------
 */

$canEdit = PermissionService::can('recruitment', 'candidate.edit');
$stageName = static fn($stage) => htmlspecialchars(ApplicationStageService::STAGES[$stage] ?? ucwords(str_replace('_', ' ', (string) $stage)));
?>
<div class="ats container-fluid py-4">
    <!-- Breadcrumb -->
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
            <li class="breadcrumb-item"><a href="index.php?route=recruitment_candidate/index">Candidate Directory</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($candidate['candidate_code']) ?></li>
        </ol>
    </nav>

    <!-- Top Candidate Summary Card -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                <div class="d-flex align-items-center">
                    <div class="avatar-lg bg-primary text-white rounded-circle d-flex align-items-center justify-content-center fw-bold fs-2 me-4" style="width: 72px; height: 72px;">
                        <?= htmlspecialchars(mb_strtoupper(mb_substr($candidate['first_name'], 0, 1) . mb_substr($candidate['last_name'], 0, 1))) ?>
                    </div>
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <h2 class="h3 fw-bold mb-0"><?= htmlspecialchars($candidate['first_name'] . ' ' . $candidate['last_name']) ?></h2>
                            <span class="badge bg-light text-secondary border"><?= htmlspecialchars($candidate['candidate_code']) ?></span>
                            <?php if ((int)$candidate['is_blacklisted'] === 1): ?>
                                <span class="badge bg-danger">Blacklisted</span>
                            <?php endif; ?>
                        </div>
                        <p class="text-muted mb-2 fs-6">
                            <?= htmlspecialchars($candidate['current_designation'] ?: 'Applicant') ?> 
                            <?php if (!empty($candidate['current_company'])): ?>
                                &bull; <span class="text-dark fw-semibold"><?= htmlspecialchars($candidate['current_company']) ?></span>
                            <?php endif; ?>
                            &bull; <i class="fa-solid fa-location-dot"></i> <?= htmlspecialchars($candidate['city'] ?: 'India') ?>
                        </p>
                        <div class="d-flex flex-wrap gap-3 small text-muted">
                            <span><i class="fa-solid fa-envelope me-1"></i><?= htmlspecialchars($candidate['email']) ?></span>
                            <span><i class="fa-solid fa-phone me-1"></i><?= htmlspecialchars($candidate['phone']) ?></span>
                            <span><i class="fa-solid fa-briefcase me-1"></i><?= (float)$candidate['total_experience_years'] ?> Years Experience</span>
                            <?php if ($candidate['notice_period_days'] !== null): ?>
                                <span><i class="fa-solid fa-clock me-1"></i><?= (int)$candidate['notice_period_days'] ?> Days Notice</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <div class="d-flex flex-column align-items-end gap-2">
                    <div class="d-flex flex-wrap gap-2">
                        <a href="index.php?route=recruitment_application/index" class="btn btn-outline-primary btn-sm">
                            <i class="fa-solid fa-table-columns me-1"></i> ATS Kanban
                        </a>
                        <?php if ($canEdit): ?>
                        <a href="index.php?route=recruitment_candidate/edit/<?= (int)$candidate['candidate_id'] ?>" class="btn btn-outline-primary btn-sm">
                            <i class="fa-solid fa-pen me-1"></i> Edit
                        </a>
                        <?php if ((int)$candidate['is_blacklisted'] === 1): ?>
                        <form method="POST" action="index.php?route=recruitment_candidate/unblacklist/<?= (int)$candidate['candidate_id'] ?>" onsubmit="return confirm('Take this candidate off the blacklist?');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                            <button type="submit" class="btn btn-outline-success btn-sm"><i class="fa-solid fa-rotate-left me-1"></i> Remove from blacklist</button>
                        </form>
                        <?php else: ?>
                        <button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#blacklistModal">
                            <i class="fa-solid fa-ban me-1"></i> Blacklist
                        </button>
                        <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <!-- Salary Protection Block -->
                    <div class="card bg-light border p-2 text-end" style="min-width: 220px;">
                        <div class="small text-muted fw-semibold">Compensation Details</div>
                        <?php if (!empty($candidate['is_salary_masked'])): ?>
                            <div class="text-secondary small fst-italic">
                                <i class="fa-solid fa-lock text-warning me-1"></i> Restricted (HR Only)
                            </div>
                        <?php else: ?>
                            <div class="small">Current: <strong><?= (float)($candidate['current_ctc'] ?? 0) > 0 ? '₹ ' . number_format((float)$candidate['current_ctc'], 2) : 'Not given' ?></strong></div>
                            <div class="small">Expected: <strong class="text-success"><?= (float)($candidate['expected_ctc'] ?? 0) > 0 ? '₹ ' . number_format((float)$candidate['expected_ctc'], 2) : 'Not given' ?></strong></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Blacklist Alert Banner if applicable -->
    <?php if ((int)$candidate['is_blacklisted'] === 1): ?>
        <div class="alert alert-danger d-flex align-items-center mb-4" role="alert">
            <i class="fa-solid fa-triangle-exclamation fs-4 me-3"></i>
            <div>
                <strong>Candidate Profile is Blacklisted:</strong> <?= htmlspecialchars($candidate['blacklist_reason'] ?? 'Flagged by recruiter.') ?>
            </div>
        </div>
    <?php endif; ?>

    <!-- Navigation Tabs -->
    <ul class="nav nav-tabs nav-fill mb-4" id="candidateTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-semibold" id="overview-tab" data-bs-toggle="tab" data-bs-target="#overview" type="button" role="tab">
                <i class="fa-solid fa-user me-1"></i> Overview & Skills
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-semibold" id="applications-tab" data-bs-toggle="tab" data-bs-target="#applications" type="button" role="tab">
                <i class="fa-solid fa-file-lines me-1"></i> Applications (<?= count($candidate['applications']) ?>)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-semibold" id="activity-tab" data-bs-toggle="tab" data-bs-target="#activity" type="button" role="tab">
                <i class="fa-solid fa-clock-rotate-left me-1"></i> Interviews & History
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-semibold" id="documents-tab" data-bs-toggle="tab" data-bs-target="#documents" type="button" role="tab">
                <i class="fa-solid fa-folder me-1"></i> Documents & Resumes (<?= count($candidate['documents']) ?>)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-semibold" id="notes-tab" data-bs-toggle="tab" data-bs-target="#notes" type="button" role="tab">
                <i class="fa-solid fa-comment-dots me-1"></i> Recruiter Notes (<?= count($candidate['notes']) ?>)
            </button>
        </li>
    </ul>

    <!-- Tab Contents -->
    <div class="tab-content" id="candidateTabsContent">
        <!-- Tab 1: Overview -->
        <div class="tab-pane fade show active" id="overview" role="tabpanel">
            <div class="row g-4">
                <div class="col-md-8">
                    <div class="card border-0 shadow-sm mb-4">
                        <div class="card-body">
                            <h5 class="fw-bold mb-3">Skills & Capabilities</h5>
                            <div class="mb-3">
                                <label class="small text-muted fw-semibold d-block mb-1">Primary Skills</label>
                                <?php 
                                $pskills = array_filter(array_map('trim', explode(',', (string)$candidate['primary_skills'])));
                                if (!empty($pskills)): 
                                    foreach ($pskills as $s): ?>
                                        <span class="badge bg-primary me-1 mb-1 fs-6"><?= htmlspecialchars($s) ?></span>
                                    <?php endforeach; 
                                else: ?>
                                    <span class="text-muted small">None documented</span>
                                <?php endif; ?>
                            </div>

                            <?php if (!empty($candidate['secondary_skills'])): ?>
                                <div class="mb-3">
                                    <label class="small text-muted fw-semibold d-block mb-1">Secondary / Supplementary Skills</label>
                                    <?php foreach (array_filter(array_map('trim', explode(',', (string)$candidate['secondary_skills']))) as $s): ?>
                                        <span class="badge bg-secondary me-1 mb-1"><?= htmlspecialchars($s) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <hr>

                            <h5 class="fw-bold mb-3">Education & Background</h5>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <span class="small text-muted d-block">Highest Education</span>
                                    <strong><?= htmlspecialchars($candidate['highest_education'] ?: 'Not Provided') ?></strong>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <span class="small text-muted d-block">Profile Source</span>
                                    <span class="badge bg-info-subtle text-info border text-capitalize">
                                        <?= htmlspecialchars(str_replace('_', ' ', $candidate['source'])) ?>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="card border-0 shadow-sm mb-4">
                        <div class="card-body">
                            <h5 class="fw-bold mb-3">Professional Links</h5>
                            <ul class="list-unstyled mb-0">
                                <li class="mb-2">
                                    <i class="fa-brands fa-linkedin text-primary me-2"></i>
                                    <?php if (!empty($candidate['linkedin_url'])): ?>
                                        <a href="<?= htmlspecialchars($candidate['linkedin_url']) ?>" target="_blank" rel="noopener">LinkedIn Profile</a>
                                    <?php else: ?>
                                        <span class="text-muted small">Not provided</span>
                                    <?php endif; ?>
                                </li>
                                <li class="mb-2">
                                    <i class="fa-solid fa-globe text-secondary me-2"></i>
                                    <?php if (!empty($candidate['portfolio_url'])): ?>
                                        <a href="<?= htmlspecialchars($candidate['portfolio_url']) ?>" target="_blank" rel="noopener">Portfolio / Website</a>
                                    <?php else: ?>
                                        <span class="text-muted small">Not provided</span>
                                    <?php endif; ?>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <!-- DPDP Consent Log -->
                    <div class="card border-0 shadow-sm">
                        <div class="card-body">
                            <h6 class="fw-bold mb-2"><i class="fa-solid fa-shield-halved text-success me-1"></i> DPDP Consent Verification</h6>
                            <?php if (!empty($candidate['consents'])): ?>
                                <?php foreach ($candidate['consents'] as $cons): ?>
                                    <div class="small border-bottom py-2">
                                        <div class="fw-semibold text-dark"><?= htmlspecialchars($cons['consent_type']) ?></div>
                                        <div class="text-muted">Granted at: <?= htmlspecialchars($cons['granted_at']) ?></div>
                                        <div class="text-muted">IP: <?= htmlspecialchars($cons['ip_address']) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <div class="small text-muted">No explicit consent records recorded.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 2: Applications -->
        <div class="tab-pane fade" id="applications" role="tabpanel">
            <?php if ($open_jobs): ?>
            <form method="POST" action="index.php?route=recruitment_candidate/apply/<?= (int)$candidate['candidate_id'] ?>" class="card border-0 shadow-sm mb-4">
                <div class="card-body d-flex flex-wrap align-items-end gap-3">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <div class="flex-grow-1">
                        <label class="form-label small fw-semibold" for="applyJob">Put forward for a job</label>
                        <select name="job_id" id="applyJob" class="form-select" required>
                            <option value="">Choose an open job...</option>
                            <?php foreach ($open_jobs as $job): ?>
                            <option value="<?= (int)$job['job_id'] ?>"><?= htmlspecialchars($job['title'] . ' (' . $job['job_code'] . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-circle-plus me-1"></i> Add to pipeline</button>
                </div>
            </form>
            <?php elseif ($canEdit && (int)$candidate['is_blacklisted'] === 0): ?>
            <p class="small text-muted">There is no other open job to put this candidate forward for.</p>
            <?php endif; ?>
            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-4">Application Code</th>
                                    <th>Job Position</th>
                                    <th>Department</th>
                                    <th>Current ATS Stage</th>
                                    <th>Applied On</th>
                                    <th class="text-end pe-4">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($candidate['applications'])): ?>
                                    <tr>
                                        <td colspan="6" class="text-center py-4 text-muted">No job applications recorded for this candidate.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($candidate['applications'] as $app): ?>
                                        <tr>
                                            <td class="ps-4 fw-bold"><?= htmlspecialchars($app['application_code']) ?></td>
                                            <td>
                                                <div class="fw-semibold"><?= htmlspecialchars($app['job_title']) ?></div>
                                                <div class="small text-muted"><?= htmlspecialchars($app['job_code']) ?> &bull; <?= htmlspecialchars($app['requisition_code']) ?></div>
                                            </td>
                                            <td><?= htmlspecialchars($app['job_department']) ?></td>
                                            <td>
                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle fs-6 text-capitalize">
                                                    <?= $stageName($app['current_stage']) ?>
                                                </span>
                                            </td>
                                            <td><?= date('d M Y', strtotime($app['created_at'])) ?></td>
                                            <td class="text-end pe-4">
                                                <a href="index.php?route=recruitment_application/index&job_id=<?= $app['job_id'] ?>" class="btn btn-sm btn-outline-primary">
                                                    <i class="fa-solid fa-table-columns me-1"></i> View on Kanban
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Interviews, screenings and stage changes -->
        <div class="tab-pane fade" id="activity" role="tabpanel">
            <div class="row g-4">
                <div class="col-lg-6">
                    <div class="card border-0 shadow-sm mb-4"><div class="card-body">
                        <h5 class="fw-bold mb-3">Interviews</h5>
                        <?php foreach ($candidate['interviews'] as $iv): ?>
                        <div class="border-bottom py-2 d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <a class="fw-semibold text-decoration-none" href="index.php?route=recruitment_interview/evaluate/<?= (int)$iv['interview_id'] ?>"><?= htmlspecialchars($iv['round_name']) ?></a>
                                <div class="small text-muted"><?= htmlspecialchars($iv['job_title']) ?> &bull; <?= date('d M Y, h:i A', strtotime($iv['scheduled_start'])) ?></div>
                            </div>
                            <span class="badge bg-secondary-subtle text-secondary text-capitalize"><?= htmlspecialchars(str_replace('_', ' ', $iv['status'])) ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!$candidate['interviews']): ?><p class="text-muted small mb-0">No interviews yet.</p><?php endif; ?>
                    </div></div>
                    <div class="card border-0 shadow-sm"><div class="card-body">
                        <h5 class="fw-bold mb-3">Screenings</h5>
                        <?php foreach ($candidate['screenings'] as $sc): ?>
                        <div class="border-bottom py-2">
                            <div class="d-flex justify-content-between gap-2">
                                <span class="fw-semibold"><?= htmlspecialchars(ScreeningService::RECOMMENDATIONS[$sc['recommendation']] ?? $sc['recommendation']) ?></span>
                                <span class="badge bg-primary-subtle text-primary"><?= round((float)$sc['overall_score']) ?>%</span>
                            </div>
                            <div class="small text-muted"><?= htmlspecialchars($sc['job_title']) ?> &bull; <?= htmlspecialchars($sc['screener_name'] ?? 'Unknown') ?> &bull; <?= date('d M Y', strtotime($sc['created_at'])) ?></div>
                            <?php if (!empty($sc['evaluation_comments'])): ?><div class="small mt-1"><?= nl2br(htmlspecialchars($sc['evaluation_comments'])) ?></div><?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!$candidate['screenings']): ?><p class="text-muted small mb-0">Not screened yet.</p><?php endif; ?>
                    </div></div>
                </div>
                <div class="col-lg-6">
                    <div class="card border-0 shadow-sm"><div class="card-body">
                        <h5 class="fw-bold mb-3">Stage history</h5>
                        <?php foreach ($candidate['stage_history'] as $h): ?>
                        <div class="border-start border-3 border-primary ps-3 mb-3">
                            <div class="fw-semibold"><?= $h['from_stage'] && $h['from_stage'] !== $h['to_stage'] ? $stageName($h['from_stage']) . ' to ' : '' ?><?= $stageName($h['to_stage']) ?></div>
                            <div class="small text-muted"><?= date('d M Y, h:i A', strtotime($h['created_at'])) ?> &bull; <?= htmlspecialchars($h['actor_name'] ?? 'Automatic') ?></div>
                            <?php if (!empty($h['comments'])): ?><div class="small"><?= htmlspecialchars($h['comments']) ?></div><?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!$candidate['stage_history']): ?><p class="text-muted small mb-0">Nothing recorded yet.</p><?php endif; ?>
                    </div></div>
                    <div class="card border-0 shadow-sm mt-4"><div class="card-body">
                        <h5 class="fw-bold mb-3">Emails to the candidate</h5>
                        <?php foreach ($candidate['emails'] as $mail): ?>
                        <div class="border-bottom py-2 d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <div class="fw-semibold"><?= htmlspecialchars(CandidateMailer::MESSAGES[$mail['template_key']] ?? $mail['subject']) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars($mail['recipient_address']) ?> &bull; <?= date('d M Y, h:i A', strtotime($mail['sent_at'] ?? $mail['created_at'])) ?></div>
                            </div>
                            <span class="badge <?= $mail['status'] === 'failed' ? 'bg-danger-subtle text-danger' : 'bg-success-subtle text-success' ?>"><?= $mail['status'] === 'failed' ? 'Not delivered' : 'Sent' ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php if (!$candidate['emails']): ?><p class="text-muted small mb-0">No emails sent yet.</p><?php endif; ?>
                    </div></div>
                </div>
            </div>
        </div>

        <!-- Tab 3: Documents -->
        <div class="tab-pane fade" id="documents" role="tabpanel">
            <?php if ($canEdit): ?>
            <form method="POST" action="index.php?route=recruitment_candidate/upload/<?= (int)$candidate['candidate_id'] ?>" enctype="multipart/form-data" class="card border-0 shadow-sm mb-4">
                <div class="card-body row g-3 align-items-end">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold" for="docType">Document type</label>
                        <select name="document_type" id="docType" class="form-select">
                            <?php foreach (['resume' => 'Resume', 'cover_letter' => 'Cover letter', 'portfolio' => 'Portfolio', 'certificate' => 'Certificate', 'id_proof' => 'ID proof', 'salary_slip' => 'Salary slip'] as $key => $label): ?>
                            <option value="<?= $key ?>"><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold" for="docFile">File (PDF, Word, JPG or PNG, up to 5 MB)</label>
                        <input type="file" name="document" id="docFile" class="form-control" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" required>
                    </div>
                    <div class="col-md-3"><button type="submit" class="btn btn-primary w-100">Add document</button></div>
                </div>
            </form>
            <?php endif; ?>
            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-4">Document Type</th>
                                    <th>File Name</th>
                                    <th>Size</th>
                                    <th>Uploaded</th>
                                    <th class="text-end pe-4">Download</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($candidate['documents'])): ?>
                                    <tr>
                                        <td colspan="5" class="text-center py-4 text-muted">No documents uploaded.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($candidate['documents'] as $doc): ?>
                                        <tr>
                                            <td class="ps-4">
                                                <span class="badge bg-secondary text-capitalize"><?= htmlspecialchars(str_replace('_', ' ', $doc['document_type'])) ?></span>
                                                <?php if ((int)$doc['is_primary_resume'] === 1): ?>
                                                    <span class="badge bg-success ms-1">Primary Resume</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="fw-semibold"><?= htmlspecialchars($doc['file_name']) ?></td>
                                            <td><?= number_format($doc['file_size_bytes'] / 1024, 1) ?> KB</td>
                                            <td><?= date('d M Y', strtotime($doc['created_at'])) ?></td>
                                            <td class="text-end pe-4">
                                                <a href="index.php?route=recruitment_candidate/downloadDocument&id=<?= $doc['document_id'] ?>" target="_blank" class="btn btn-sm btn-primary">
                                                    <i class="fa-solid fa-cloud-arrow-down me-1"></i> Secure Download
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 4: Recruiter Notes -->
        <div class="tab-pane fade" id="notes" role="tabpanel">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-transparent py-3">
                    <h5 class="card-title fw-bold mb-0">Add Recruiter Note</h5>
                </div>
                <div class="card-body">
                    <form method="POST" action="index.php?route=recruitment_candidate/addNote">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                        <input type="hidden" name="candidate_id" value="<?= (int)$candidate['candidate_id'] ?>">

                        <div class="mb-3">
                            <textarea name="note_text" class="form-control" rows="3" placeholder="Enter confidential screening notes, call summaries, or candidate feedback..." required></textarea>
                        </div>
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="is_confidential" value="1" id="isConfidentialCheck">
                                <label class="form-check-label small fw-semibold" for="isConfidentialCheck">
                                    <i class="fa-solid fa-lock text-warning me-1"></i> Confidential (Visible to HR & Admin only)
                                </label>
                            </div>
                            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane me-1"></i> Save Note</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Notes Timeline -->
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="fw-bold mb-4">Historical Notes (<?= count($candidate['notes']) ?>)</h5>
                    <?php if (empty($candidate['notes'])): ?>
                        <div class="text-muted text-center py-4">No internal notes logged yet.</div>
                    <?php else: ?>
                        <div class="timeline">
                            <?php foreach ($candidate['notes'] as $n): ?>
                                <div class="border-start border-3 ps-3 mb-4 <?= (int)$n['is_confidential'] === 1 ? 'border-warning' : 'border-primary' ?>">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="fw-bold text-dark">
                                            <?= htmlspecialchars($n['author_name'] ?: 'Recruitment System') ?>
                                            <span class="badge bg-light text-muted border ms-1"><?= htmlspecialchars($n['author_role'] ?? 'staff') ?></span>
                                            <?php if ((int)$n['is_confidential'] === 1): ?>
                                                <span class="badge bg-warning text-dark ms-1"><i class="fa-solid fa-lock"></i> Confidential</span>
                                            <?php endif; ?>
                                        </span>
                                        <span class="small text-muted"><?= htmlspecialchars($n['created_at']) ?></span>
                                    </div>
                                    <p class="mb-0 text-secondary"><?= nl2br(htmlspecialchars($n['note_text'])) ?></p>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($canEdit): ?>
<!-- Blacklist Modal -->
<div class="modal fade ats" id="blacklistModal" tabindex="-1" aria-labelledby="blacklistModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=recruitment_candidate/blacklist">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            <input type="hidden" name="candidate_id" value="<?= (int)$candidate['candidate_id'] ?>">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="blacklistModalLabel">
                        <i class="fa-solid fa-circle-exclamation text-danger me-2"></i> Blacklist Candidate
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted small">
                        Blacklisting will flag this candidate across all current and future job applications.
                    </p>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Reason for Blacklisting</label>
                        <textarea name="reason" class="form-control" rows="3" placeholder="Provide mandatory reason (e.g. fraudulent credentials, offer revocation, behavioral misconduct)..." required></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Confirm Blacklist</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<script>
// Bring people back to the tab they were working in after saving
(function () {
    var key = 'atsCandidateTab<?= (int)$candidate['candidate_id'] ?>';
    document.querySelectorAll('#candidateTabs [data-bs-toggle="tab"]').forEach(function (tab) {
        tab.addEventListener('shown.bs.tab', function () { sessionStorage.setItem(key, tab.id); });
    });
    window.addEventListener('load', function () {
        var tab = document.getElementById(sessionStorage.getItem(key) || '');
        if (tab && window.bootstrap) { bootstrap.Tab.getOrCreateInstance(tab).show(); }
    });
})();
</script>
