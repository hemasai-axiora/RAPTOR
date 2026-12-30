<?php
/**
 * Raptor CRM — Onboarding & Employee Conversion Dashboard (Sprint 8)
 * -------------------------------------------------------------------------
 */
?>
<div class="ats container-fluid py-4">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Onboarding & Conversion</li>
                </ol>
            </nav>
            <h2 class="h3 fw-bold mb-0">Pre-Joining, BGV & Employee Conversion</h2>
            <p class="text-muted small mb-0">Oversee background verification, pre-onboarding document verification, and 1-click employee conversion.</p>
        </div>

        <div class="d-flex gap-2">
            <a href="index.php?route=recruitment_offer/index" class="btn btn-outline-primary">
                <i class="fa-solid fa-file-circle-check me-1"></i> Offers Directory
            </a>
            <a href="index.php?route=recruitment_application/index" class="btn btn-outline-secondary">
                <i class="fa-solid fa-table-columns me-1"></i> ATS Kanban
            </a>
        </div>
    </div>

    <div class="d-flex gap-2 mb-3">
        <a href="index.php?route=recruitment/onboarding" class="btn btn-sm <?= $filter === 'joined' ? 'btn-outline-primary' : 'btn-primary' ?>">In progress</a>
        <a href="index.php?route=recruitment/onboarding&show=joined" class="btn btn-sm <?= $filter === 'joined' ? 'btn-primary' : 'btn-outline-primary' ?>">Joined</a>
    </div>

    <!-- Candidate Onboarding Table -->
    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-4">Candidate</th>
                        <th>Position & Dept</th>
                        <th>Joining Date</th>
                        <th>Stage</th>
                        <th>Background checks</th>
                        <th>Documents</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$candidates): ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="fa-solid fa-user-check display-6 d-block mb-2"></i>
                                <?= $filter === 'joined' ? 'Nobody has joined through recruitment yet.' : 'Nobody is waiting to join. People appear here once they accept their offer.' ?>
                            </td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($candidates as $c): $late = $filter !== 'joined' && $c['proposed_joining_date'] && $c['proposed_joining_date'] < date('Y-m-d'); ?>
                        <tr>
                            <td class="ps-4">
                                <a class="fw-bold text-dark text-decoration-none" href="index.php?route=recruitment_onboarding/show/<?= (int)$c['application_id'] ?>"><?= htmlspecialchars($c['first_name'] . ' ' . $c['last_name']) ?></a>
                                <div class="small text-muted"><?= htmlspecialchars($c['candidate_code']) ?> &bull; <?= htmlspecialchars($c['email']) ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= htmlspecialchars($c['offer_title'] ?: $c['job_title']) ?></div>
                                <div class="small text-muted"><?= htmlspecialchars($c['department']) ?></div>
                            </td>
                            <td>
                                <?= $c['proposed_joining_date'] ? date('d M Y', strtotime($c['proposed_joining_date'])) : '<span class="text-muted">Not set</span>' ?>
                                <?php if ($late): ?><div class="small text-danger">Date has passed</div><?php endif; ?>
                            </td>
                            <td><span class="badge <?= $c['current_stage'] === 'hired' ? 'bg-success' : 'bg-primary-subtle text-primary' ?>"><?= htmlspecialchars(ApplicationStageService::STAGES[$c['current_stage']]) ?></span></td>
                            <td>
                                <?php if ((int)$c['checks_total'] === 0): ?><span class="text-muted small">Not started</span>
                                <?php else: ?><?= (int)$c['checks_passed'] ?> of <?= (int)$c['checks_total'] ?> passed<?php if ((int)$c['checks_bad'] > 0): ?> <span class="badge bg-danger"><?= (int)$c['checks_bad'] ?> to review</span><?php endif; ?><?php endif; ?>
                            </td>
                            <td><?= (int)$c['items_total'] === 0 ? '<span class="text-muted small">Not started</span>' : (int)$c['items_done'] . ' of ' . (int)$c['items_total'] ?></td>
                            <td class="text-end pe-4">
                                <?php if ($c['converted_employee_id']): ?>
                                    <span class="badge bg-success"><i class="fa-solid fa-check-double me-1"></i> <?= htmlspecialchars($c['employee_code'] ?? 'Employee') ?></span>
                                <?php endif; ?>
                                <a href="index.php?route=recruitment_onboarding/show/<?= (int)$c['application_id'] ?>" class="btn btn-sm btn-outline-primary">Open</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
