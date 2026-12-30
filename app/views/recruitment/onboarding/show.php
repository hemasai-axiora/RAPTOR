<?php
/**
 * Raptor CRM — Pre-joining record: background checks and documents of one person
 */
$id = (int) $app['application_id'];
$closed = $app['current_stage'] === 'hired';
$badge = ['passed' => 'bg-success', 'clear' => 'bg-success', 'failed' => 'bg-danger', 'flagged' => 'bg-warning text-dark', 'discrepancy' => 'bg-warning text-dark'];
$missing = array_diff_key(BackgroundVerificationService::CHECK_TYPES, array_flip(array_column($checks, 'check_type')));
?>
<div class="ats container-fluid py-4">
    <nav aria-label="breadcrumb" class="mb-3">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
            <li class="breadcrumb-item"><a href="index.php?route=recruitment/onboarding">Pre-Joining & BGV</a></li>
            <li class="breadcrumb-item active" aria-current="page"><?= htmlspecialchars($app['first_name'] . ' ' . $app['last_name']) ?></li>
        </ol>
    </nav>

    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4 d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div>
                <h2 class="h3 fw-bold mb-1"><?= htmlspecialchars($app['first_name'] . ' ' . $app['last_name']) ?>
                    <span class="badge fs-6 <?= $closed ? 'bg-success' : 'bg-primary-subtle text-primary' ?>"><?= htmlspecialchars(ApplicationStageService::STAGES[$app['current_stage']]) ?></span>
                </h2>
                <p class="mb-1"><?= htmlspecialchars($app['offer_title'] ?: $app['job_title']) ?>, <?= htmlspecialchars($app['department']) ?></p>
                <p class="small text-muted mb-0">
                    <?= htmlspecialchars($app['email']) ?> &bull; <?= htmlspecialchars($app['phone']) ?>
                    <?php if ($app['proposed_joining_date']): ?>&bull; Joining <?= date('d M Y', strtotime($app['proposed_joining_date'])) ?><?php endif; ?>
                    <?php if ($app['offer_id']): ?>&bull; <a href="index.php?route=recruitment_offer/show/<?= (int)$app['offer_id'] ?>"><?= htmlspecialchars($app['offer_code']) ?></a><?php endif; ?>
                    &bull; <a href="index.php?route=recruitment_candidate/show/<?= (int)$app['candidate_id'] ?>">Candidate profile</a>
                </p>
            </div>
            <?php if ($closed): ?>
                <span class="badge bg-success fs-6">Employee <?= htmlspecialchars($app['employee_code'] ?? '') ?></span>
            <?php else: ?>
            <div class="d-flex flex-wrap gap-2">
                <?php if ($app['current_stage'] === 'bgv'): ?>
                <form method="POST" action="index.php?route=recruitment_onboarding/moveToPreJoining/<?= $id ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <button type="submit" class="btn btn-outline-primary">Checks done, move to Pre-Joining</button>
                </form>
                <?php endif; ?>
                <?php if ($can_convert): ?>
                <a href="index.php?route=recruitment_onboarding/convert/<?= $id ?>" class="btn btn-primary"><i class="fa-solid fa-user-plus me-1"></i> Convert to Employee</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$closed): ?>
    <div class="alert <?= $open_points ? 'alert-warning' : 'alert-success' ?>">
        <?php if ($open_points): ?>
        <strong><?= count($open_points) ?> <?= count($open_points) === 1 ? 'point is' : 'points are' ?> open before joining.</strong>
        <?php else: ?>
        <strong>All checks passed and all documents received.</strong> This person is ready to join.
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="fw-bold mb-3">Background checks</h5>
                    <?php foreach ($checks as $check): ?>
                    <div class="border-bottom py-3">
                        <div class="d-flex justify-content-between gap-2">
                            <span class="fw-semibold"><?= htmlspecialchars(BackgroundVerificationService::CHECK_TYPES[$check['check_type']] ?? $check['check_type']) ?></span>
                            <span class="badge align-self-start <?= $badge[$check['status']] ?? 'bg-secondary' ?>"><?= htmlspecialchars(BackgroundVerificationService::STATUSES[$check['status']] ?? str_replace('_', ' ', $check['status'])) ?></span>
                        </div>
                        <div class="small text-muted">By <?= htmlspecialchars($check['provider_name']) ?><?php if ($check['verified_at']): ?> &bull; Result by <?= htmlspecialchars($check['verified_by_name'] ?? 'Unknown') ?>, <?= date('d M Y', strtotime($check['verified_at'])) ?><?php endif; ?></div>
                        <?php if ($closed): ?>
                            <?php if ($check['findings_summary']): ?><div class="small mt-1"><?= nl2br(htmlspecialchars($check['findings_summary'])) ?></div><?php endif; ?>
                        <?php else: ?>
                        <form method="POST" action="index.php?route=recruitment_onboarding/updateCheck/<?= $id ?>" class="row g-2 mt-1">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                            <input type="hidden" name="bgv_id" value="<?= (int)$check['bgv_id'] ?>">
                            <div class="col-sm-4">
                                <select name="status" class="form-select form-select-sm" aria-label="Result">
                                    <?php foreach (BackgroundVerificationService::STATUSES as $key => $label): ?>
                                    <option value="<?= $key ?>" <?= $check['status'] === $key ? 'selected' : '' ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-5"><input type="text" name="findings" class="form-control form-control-sm" placeholder="What was found" aria-label="What was found" value="<?= htmlspecialchars((string)$check['findings_summary']) ?>"></div>
                            <div class="col-sm-3"><button type="submit" class="btn btn-sm btn-outline-primary w-100">Save</button></div>
                        </form>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <?php if (!$checks): ?><p class="text-muted">No background check has been started.</p><?php endif; ?>

                    <?php if (!$closed && $missing): ?>
                    <form method="POST" action="index.php?route=recruitment_onboarding/startChecks/<?= $id ?>" class="mt-4">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                        <h6 class="fw-bold">Start <?= $checks ? 'another check' : 'background checks' ?></h6>
                        <?php foreach ($missing as $key => $label): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="check_types[]" value="<?= $key ?>" id="check_<?= $key ?>" <?= !$checks && in_array($key, ['employment', 'education', 'criminal'], true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="check_<?= $key ?>"><?= $label ?></label>
                        </div>
                        <?php endforeach; ?>
                        <div class="d-flex flex-wrap align-items-end gap-2 mt-2">
                            <div>
                                <label class="form-label small fw-semibold" for="provider">Done by</label>
                                <input type="text" name="provider_name" id="provider" class="form-control form-control-sm" placeholder="Our own team, or an agency" maxlength="100">
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary">Start checks</button>
                        </div>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <h5 class="fw-bold mb-3">Joining documents</h5>
                    <?php foreach ($checklist as $item): $done = (int)$item['is_completed'] === 1; ?>
                    <form method="POST" action="index.php?route=recruitment_onboarding/verifyChecklist" class="d-flex justify-content-between align-items-center gap-2 border-bottom py-2">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                        <input type="hidden" name="application_id" value="<?= $id ?>">
                        <input type="hidden" name="item_id" value="<?= (int)$item['item_id'] ?>">
                        <input type="hidden" name="is_completed" value="<?= $done ? '0' : '1' ?>">
                        <div>
                            <i class="<?= $done ? 'fa-solid fa-circle-check text-success' : 'fa-regular fa-circle text-muted' ?> me-1"></i> <?= htmlspecialchars($item['item_name']) ?>
                            <?php if ($done): ?><div class="small text-muted"><?= htmlspecialchars($item['verified_by_name'] ?? 'Unknown') ?>, <?= date('d M Y', strtotime($item['verified_at'])) ?></div><?php endif; ?>
                        </div>
                        <?php if (!$closed): ?><button type="submit" class="btn btn-sm flex-shrink-0 <?= $done ? 'btn-outline-secondary' : 'btn-outline-success' ?>"><?= $done ? 'Undo' : 'Received' ?></button><?php endif; ?>
                    </form>
                    <?php endforeach; ?>
                    <?php if (!$checklist): ?><p class="text-muted mb-0">The list appears when background checks are started.</p><?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
