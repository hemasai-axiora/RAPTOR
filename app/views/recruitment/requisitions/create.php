<?php
/**
 * Raptor CRM — Create Job Requisition Wizard (Sprint 2)
 * -----------------------------------------------------------------------------------
 * Design System: Bootstrap 5.3 + Glassmorphic Cards + Validation
 */

$v = static fn(string $key, $default = '') => htmlspecialchars((string) ($form[$key] ?? $default));
$is = static fn(string $key, $value, $default = '') => (string) ($form[$key] ?? $default) === (string) $value ? 'selected' : '';
?>

<div class="ats container-fluid px-4 py-4">
    <!-- Header -->
    <div class="mb-4">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-1 small">
                <li class="breadcrumb-item"><a href="index.php?route=recruitment/dashboard" class="text-decoration-none">Recruitment</a></li>
                <li class="breadcrumb-item"><a href="index.php?route=recruitment/requisitions" class="text-decoration-none">Requisitions</a></li>
                <li class="breadcrumb-item active" aria-current="page"><?php echo $requisition_id ? 'Edit' : 'Create'; ?></li>
            </ol>
        </nav>
        <h1 class="h3 fw-bold mb-1 text-main"><?php echo $requisition_id ? 'Edit Job Requisition' : 'Create Job Requisition'; ?></h1>
        <p class="text-muted mb-0">Define organizational headcount demands, role requirements, compensation parameters, and approval routing.</p>
    </div>

    <!-- Wizard Form Card -->
    <form method="POST" action="index.php?route=recruitment_requisition/<?php echo $requisition_id ? 'update/' . (int) $requisition_id : 'store'; ?>">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">

        <div class="row g-4">
            <!-- Left Column: Primary Details -->
            <div class="col-lg-8">
                <!-- 1. Position & Role Overview -->
                <div class="card border-0 shadow-sm rounded-4 mb-4 bg-card">
                    <div class="card-header bg-transparent border-0 pt-4 pb-2 px-4">
                        <h5 class="fw-bold mb-0 text-main">
                            <i class="fa-solid fa-briefcase text-primary me-2"></i>Position Details
                        </h5>
                    </div>
                    <div class="card-body p-4 pt-2">
                        <div class="row g-3">
                            <div class="col-md-12">
                                <label class="form-label small fw-semibold">Job Description Template (Optional Autofill)</label>
                                <div class="input-group">
                                    <select id="templateSelector" class="form-select">
                                        <option value="">-- Choose a standard template to autofill --</option>
                                        <?php foreach ($templates as $t): ?>
                                        <option value="<?php echo (int)$t['template_id']; ?>" data-template="<?php echo htmlspecialchars(json_encode($t), ENT_QUOTES); ?>">
                                            <?php echo htmlspecialchars($t['title']); ?> (<?php echo htmlspecialchars($t['department']); ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#newJdTemplateModal" title="Create New Role Template" aria-label="Create New Role Template">
                                        <i class="fa-solid fa-plus"></i>
                                    </button>
                                </div>
                            </div>

                            <div class="col-md-8">
                                <label class="form-label small fw-semibold">Position Title <span class="text-danger">*</span></label>
                                <input type="text" name="title" id="posTitle" class="form-control" maxlength="150" placeholder="e.g. Senior Backend PHP Engineer" required value="<?php echo $v('title'); ?>">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Department <span class="text-danger">*</span></label>
                                <select name="department" id="posDept" class="form-select" required>
                                    <option value="">-- Select --</option>
                                    <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo htmlspecialchars($dept); ?>" <?php echo $is('department', $dept); ?>><?php echo htmlspecialchars($dept); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Employment Type</label>
                                <select name="employment_type" class="form-select">
                                    <option value="full_time" <?php echo $is('employment_type', 'full_time', 'full_time'); ?>>Full-Time Permanent</option>
                                    <option value="part_time" <?php echo $is('employment_type', 'part_time', 'full_time'); ?>>Part-Time</option>
                                    <option value="contract" <?php echo $is('employment_type', 'contract', 'full_time'); ?>>Contractor</option>
                                    <option value="internship" <?php echo $is('employment_type', 'internship', 'full_time'); ?>>Internship</option>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Workplace Model</label>
                                <select name="workplace_arrangement" class="form-select">
                                    <option value="on_site" <?php echo $is('workplace_arrangement', 'on_site', 'hybrid'); ?>>On-Site</option>
                                    <option value="hybrid" <?php echo $is('workplace_arrangement', 'hybrid', 'hybrid'); ?>>Hybrid</option>
                                    <option value="remote" <?php echo $is('workplace_arrangement', 'remote', 'hybrid'); ?>>Fully Remote</option>
                                </select>
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-semibold">Number of Vacancies <span class="text-danger">*</span></label>
                                <input type="number" name="vacancies" class="form-control" value="<?php echo $v('vacancies', 1); ?>" min="1" max="100" required>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Hiring Reason</label>
                                <select name="hiring_reason" class="form-select">
                                    <option value="new_position" <?php echo $is('hiring_reason', 'new_position', 'new_position'); ?>>New Position / Team Expansion</option>
                                    <option value="replacement" <?php echo $is('hiring_reason', 'replacement', 'new_position'); ?>>Employee Replacement</option>
                                    <option value="expansion" <?php echo $is('hiring_reason', 'expansion', 'new_position'); ?>>Business Unit Expansion</option>
                                    <option value="project_based" <?php echo $is('hiring_reason', 'project_based', 'new_position'); ?>>Specific Project Requirement</option>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small fw-semibold">Hiring Priority</label>
                                <select name="hiring_priority" class="form-select">
                                    <option value="low" <?php echo $is('hiring_priority', 'low', 'medium'); ?>>Low</option>
                                    <option value="medium" <?php echo $is('hiring_priority', 'medium', 'medium'); ?>>Medium</option>
                                    <option value="high" <?php echo $is('hiring_priority', 'high', 'medium'); ?>>High</option>
                                    <option value="urgent" <?php echo $is('hiring_priority', 'urgent', 'medium'); ?>>Urgent / Critical</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 2. Job Description, Responsibilities & Skills -->
                <div class="card border-0 shadow-sm rounded-4 mb-4 bg-card">
                    <div class="card-header bg-transparent border-0 pt-4 pb-2 px-4">
                        <h5 class="fw-bold mb-0 text-main">
                            <i class="fa-solid fa-file-lines text-primary me-2"></i>Role Specifications
                        </h5>
                    </div>
                    <div class="card-body p-4 pt-2">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Job Description / Summary <span class="text-danger">*</span></label>
                                <textarea name="job_description" id="jobDesc" rows="4" class="form-control" placeholder="Detailed summary of role objectives..." required><?php echo $v('job_description'); ?></textarea>
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-semibold">Key Responsibilities</label>
                                <textarea name="responsibilities" id="jobResp" rows="3" class="form-control" placeholder="• Architect services&#10;• Collaborate with team..."><?php echo $v('responsibilities'); ?></textarea>
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-semibold">Required Technical & Functional Skills</label>
                                <textarea name="required_skills" id="jobSkills" rows="2" class="form-control" placeholder="e.g. PHP 8.2, MySQL 8.0, REST APIs, Docker, Git"><?php echo $v('required_skills'); ?></textarea>
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-semibold">Business Justification</label>
                                <textarea name="business_justification" rows="2" class="form-control" placeholder="Strategic justification for headcount authorization..."><?php echo $v('business_justification'); ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right Column: Compensation & Hierarchy -->
            <div class="col-lg-4">
                <!-- 3. Compensation & Budget -->
                <div class="card border-0 shadow-sm rounded-4 mb-4 bg-card">
                    <div class="card-header bg-transparent border-0 pt-4 pb-2 px-4">
                        <h5 class="fw-bold mb-0 text-main">
                            <i class="fa-solid fa-coins text-warning me-2"></i>Compensation
                        </h5>
                    </div>
                    <div class="card-body p-4 pt-2">
                        <?php
                            $salaryBands = [
                                120000 => '₹1,20,000 (1.2 LPA)',
                                180000 => '₹1,80,000 (1.8 LPA)',
                                240000 => '₹2,40,000 (2.4 LPA)',
                                300000 => '₹3,00,000 (3 LPA)',
                                400000 => '₹4,00,000 (4 LPA)',
                                500000 => '₹5,00,000 (5 LPA)',
                                600000 => '₹6,00,000 (6 LPA)',
                                800000 => '₹8,00,000 (8 LPA)',
                                1000000 => '₹10,00,000 (10 LPA)',
                                1200000 => '₹12,00,000 (12 LPA)',
                                1500000 => '₹15,00,000 (15 LPA)',
                                1800000 => '₹18,00,000 (18 LPA)',
                                2000000 => '₹20,00,000 (20 LPA)',
                                2500000 => '₹25,00,000 (25 LPA)',
                                3000000 => '₹30,00,000 (30 LPA)',
                            ];
                            $expBands = ['0' => 'Fresher (0 yrs)', '0.5' => '0.5 yrs', '1' => '1 yr', '1.5' => '1.5 yrs', '2' => '2 yrs', '3' => '3 yrs', '3.5' => '3.5 yrs', '4' => '4 yrs', '5' => '5 yrs', '6' => '6 yrs', '7' => '7 yrs', '8' => '8 yrs', '10' => '10+ yrs', '12' => '12+ yrs', '15' => '15+ yrs'];
                            $curMinSal = isset($form['min_salary']) && $form['min_salary'] !== '' ? (string)(int)$form['min_salary'] : '';
                            $curMaxSal = isset($form['max_salary']) && $form['max_salary'] !== '' ? (string)(int)$form['max_salary'] : '';
                            $curExp = isset($form['min_experience_years']) && $form['min_experience_years'] !== '' ? (string)(float)$form['min_experience_years'] : '0';
                        ?>
                        <div class="row g-3">
                            <div class="col-6">
                                <label class="form-label small fw-semibold">Min Salary (INR a year)</label>
                                <select name="min_salary" class="form-select">
                                    <option value="">-- Select --</option>
                                    <?php foreach ($salaryBands as $amt => $lbl): ?>
                                    <option value="<?php echo $amt; ?>" <?php echo $curMinSal === (string)$amt ? 'selected' : ''; ?>><?php echo $lbl; ?></option>
                                    <?php endforeach; ?>
                                    <?php if ($curMinSal !== '' && !isset($salaryBands[(int)$curMinSal])): ?>
                                    <option value="<?php echo htmlspecialchars($curMinSal); ?>" selected>₹<?php echo number_format((int)$curMinSal); ?></option>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold">Max Salary (INR a year)</label>
                                <select name="max_salary" class="form-select">
                                    <option value="">-- Select --</option>
                                    <?php foreach ($salaryBands as $amt => $lbl): ?>
                                    <option value="<?php echo $amt; ?>" <?php echo $curMaxSal === (string)$amt ? 'selected' : ''; ?>><?php echo $lbl; ?></option>
                                    <?php endforeach; ?>
                                    <?php if ($curMaxSal !== '' && !isset($salaryBands[(int)$curMaxSal])): ?>
                                    <option value="<?php echo htmlspecialchars($curMaxSal); ?>" selected>₹<?php echo number_format((int)$curMaxSal); ?></option>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <div class="form-check form-switch mt-1">
                                    <input type="hidden" name="is_salary_confidential" value="0">
                                    <input class="form-check-input" type="checkbox" name="is_salary_confidential" value="1" id="confSalary" <?php echo (int) ($form['is_salary_confidential'] ?? 1) === 1 ? 'checked' : ''; ?>>
                                    <label class="form-check-label small" for="confSalary">
                                        Mask salary from non-HR interviewers
                                    </label>
                                </div>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold">Min Experience (Yrs)</label>
                                <select name="min_experience_years" id="minExp" class="form-select">
                                    <?php foreach ($expBands as $val => $lbl): ?>
                                    <option value="<?php echo $val; ?>" <?php echo $curExp === (string)$val ? 'selected' : ''; ?>><?php echo $lbl; ?></option>
                                    <?php endforeach; ?>
                                    <?php if (!isset($expBands[$curExp])): ?>
                                    <option value="<?php echo htmlspecialchars($curExp); ?>" selected><?php echo htmlspecialchars($curExp); ?> yrs</option>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold">Target Hire Date</label>
                                <input type="date" name="target_hire_date" class="form-control" value="<?php echo $v('target_hire_date'); ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 4. Organizational Routing -->
                <div class="card border-0 shadow-sm rounded-4 mb-4 bg-card">
                    <div class="card-header bg-transparent border-0 pt-4 pb-2 px-4">
                        <h5 class="fw-bold mb-0 text-main">
                            <i class="fa-solid fa-sitemap text-info me-2"></i>Routing & Approvals
                        </h5>
                    </div>
                    <div class="card-body p-4 pt-2">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label small fw-semibold">Hiring Manager <span class="text-danger">*</span></label>
                                <select name="hiring_manager_id" class="form-select" required>
                                    <?php foreach ($managers as $mgr): ?>
                                    <option value="<?php echo (int)$mgr['user_id']; ?>" <?php echo $is('hiring_manager_id', (int) $mgr['user_id'], $user_id); ?>>
                                        <?php echo htmlspecialchars($mgr['name']); ?> (<?php echo htmlspecialchars($mgr['role_name']); ?>)
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-semibold">Team / Division</label>
                                <select name="team_id" class="form-select">
                                    <option value="">-- Not Assigned to Specific Team --</option>
                                    <?php foreach ($teams as $tm): ?>
                                    <option value="<?php echo (int)$tm['team_id']; ?>" <?php echo $is('team_id', (int) $tm['team_id']); ?>><?php echo htmlspecialchars($tm['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-12">
                                <label class="form-label small fw-semibold">Branch Office / Location</label>
                                <select name="branch_id" class="form-select">
                                    <option value="">-- Primary Headquarters --</option>
                                    <?php foreach ($branches as $br): ?>
                                    <option value="<?php echo (int)$br['branch_id']; ?>" <?php echo $is('branch_id', (int) $br['branch_id']); ?>><?php echo htmlspecialchars($br['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Action Card -->
                <div class="card border-0 shadow-sm rounded-4 bg-card">
                    <div class="card-body p-4">
                        <div class="d-grid gap-2">
                            <button type="submit" name="submit_for_approval" value="1" class="btn btn-primary py-2 fw-semibold shadow-sm">
                                <i class="fa-solid fa-paper-plane me-2"></i>Submit for Approval
                            </button>
                            <button type="submit" name="submit_for_approval" value="0" class="btn btn-outline-secondary py-2">
                                <i class="fa-solid fa-floppy-disk me-2"></i><?php echo $requisition_id ? 'Save Changes' : 'Save as Draft'; ?>
                            </button>
                            <a href="index.php?route=<?php echo $requisition_id ? 'recruitment_requisition/show/' . (int) $requisition_id : 'recruitment/requisitions'; ?>" class="btn btn-link text-muted small text-decoration-none text-center">
                                Cancel & Return
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>

<!-- Create New Role Template Modal -->
<div class="modal fade" id="newJdTemplateModal" tabindex="-1" aria-labelledby="newJdTemplateLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold" id="newJdTemplateLabel"><i class="fa-solid fa-plus-circle text-primary me-2"></i>Create New Role Template</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="newJdTemplateForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                <div class="modal-body">
                    <div id="jdTplErr" class="alert alert-danger py-2 small d-none"></div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Role Title <span class="text-danger">*</span></label>
                            <input type="text" name="title" class="form-control" maxlength="150" placeholder="e.g. Digital Marketing Lead" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Department <span class="text-danger">*</span></label>
                            <select name="department" class="form-select" required>
                                <option value="">-- Select --</option>
                                <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo htmlspecialchars($dept); ?>"><?php echo htmlspecialchars($dept); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold">Min Exp (Yrs)</label>
                            <input type="number" name="min_experience_years" class="form-control" step="0.5" min="0" max="50" value="1">
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Job Summary <span class="text-danger">*</span></label>
                            <textarea name="job_summary" class="form-control" rows="2" required placeholder="Brief summary of the role..."></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Key Responsibilities</label>
                            <textarea name="responsibilities" class="form-control" rows="3" placeholder="- Responsibility 1&#10;- Responsibility 2"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label small fw-semibold">Required Skills</label>
                            <input type="text" name="required_skills" class="form-control" maxlength="500" placeholder="e.g. PHP, MySQL, React">
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-semibold" id="jdTplSaveBtn">Save &amp; Use Template</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.getElementById('templateSelector').addEventListener('change', function () {
    var data = this.selectedOptions[0].dataset.template;
    if (!data) { return; }
    var t = JSON.parse(data);
    var values = { posTitle: t.title, posDept: t.department, jobDesc: t.job_summary, jobResp: t.responsibilities, jobSkills: t.required_skills, minExp: t.min_experience_years };
    var typed = Object.keys(values).some(function (id) {
        var field = document.getElementById(id);
        return id !== 'minExp' && field.value.trim() !== '' && field.value !== (field.dataset.filled || '');
    });
    if (typed && !confirm('Replace what you have typed with this template?')) { this.value = ''; return; }
    Object.keys(values).forEach(function (id) {
        var field = document.getElementById(id);
        var val = values[id] === null ? '' : values[id];
        if (id === 'minExp' && val !== '') { val = String(parseFloat(val)); }
        field.value = val;
        field.dataset.filled = field.value;
    });
});

document.getElementById('newJdTemplateForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var form = this, err = document.getElementById('jdTplErr'), btn = document.getElementById('jdTplSaveBtn');
    err.classList.add('d-none');
    btn.disabled = true;
    fetch('index.php?route=recruitment_requisition/saveTemplate', { method: 'POST', body: new FormData(form) })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            btn.disabled = false;
            if (!res.success || !res.data) {
                err.textContent = res.message || 'Could not save template.';
                err.classList.remove('d-none');
                return;
            }
            var t = res.data, sel = document.getElementById('templateSelector');
            var opt = document.createElement('option');
            opt.value = t.template_id;
            opt.textContent = t.title + ' (' + t.department + ')';
            opt.dataset.template = JSON.stringify(t);
            sel.appendChild(opt);
            sel.value = String(t.template_id);
            sel.dispatchEvent(new Event('change'));
            form.reset();
            bootstrap.Modal.getOrCreateInstance(document.getElementById('newJdTemplateModal')).hide();
        })
        .catch(function () {
            btn.disabled = false;
            err.textContent = 'Network error while saving template.';
            err.classList.remove('d-none');
        });
});
</script>
