<?php
/**
 * Raptor CRM — ATS Kanban Pipeline View (Sprint 4)
 * -------------------------------------------------------------------------
 * Interactive drag-and-drop recruitment pipeline board with optimistic UI,
 * stage validation, and CSRF protection.
 */
?>
<div class="ats container-fluid py-4">
    <!-- Top Header & Job Filter -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
                    <li class="breadcrumb-item active" aria-current="page">ATS Application Pipeline</li>
                </ol>
            </nav>
            <h2 class="h3 fw-bold mb-0">Recruitment Pipeline Kanban</h2>
            <p class="text-muted small mb-0"><?= $can_move ? 'Drag a card to another stage, or use the menu on the card.' : 'Candidates by stage.' ?></p>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-3">
            <form method="GET" action="index.php" class="d-flex align-items-center gap-2">
                <input type="hidden" name="route" value="recruitment_application/index">
                <label class="small fw-semibold text-nowrap mb-0">Filter by Vacancy:</label>
                <select name="job_id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Vacancies</option>
                    <?php foreach ($active_jobs as $job): ?>
                        <option value="<?= (int)$job['job_id'] ?>" <?= ($selected_job_id === (int)$job['job_id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($job['title']) ?> (<?= htmlspecialchars($job['job_code']) ?><?= $job['status'] === 'published' ? '' : ', ' . htmlspecialchars(str_replace('_', ' ', $job['status'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <?php if (PermissionService::can('recruitment', 'candidate.create')): ?>
            <a href="index.php?route=recruitment_candidate/create" class="btn btn-sm btn-primary">
                <i class="fa-solid fa-user-plus me-1"></i> Add Candidate
            </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Kanban Columns Wrapper -->
    <div class="kanban-board-wrapper d-flex gap-3 overflow-auto pb-4">
        <?php foreach ($board as $colKey => $col): ?>
            <div class="kanban-column card border-0 bg-light shadow-sm flex-shrink-0" 
                 data-stage="<?= htmlspecialchars($colKey) ?>">
                
                <!-- Column Header -->
                <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0 text-dark">
                        <?= htmlspecialchars($col['title']) ?>
                    </h6>
                    <span class="badge bg-secondary rounded-pill kanban-col-count"><?= (int)$col['count'] ?></span>
                </div>

                <!-- Column Drop Zone / Card List -->
                <div class="card-body p-2 kanban-dropzone flex-grow-1" 
                     ondragover="kanbanDragOver(event)" 
                     ondragleave="kanbanDragLeave(event)" 
                     ondrop="kanbanDrop(event, '<?= htmlspecialchars($colKey) ?>')">
                    
                        <div class="empty-column-placeholder <?= $col['cards'] ? 'd-none' : '' ?> text-center text-muted py-4 small">
                            <i class="fa-solid fa-inbox d-block fs-3 mb-1 text-secondary opacity-50"></i>
                            No candidates in this stage
                        </div>
                        <?php foreach ($col['cards'] as $card): ?>
                            <div class="kanban-card card border shadow-xs mb-3 bg-white" 
                                 id="app-card-<?= (int)$card['application_id'] ?>" 
                                 data-name="<?= htmlspecialchars($card['candidate_name']) ?>"
                                 <?php if ($can_move && $colKey !== 'hired'): ?>draggable="true" 
                                 ondragstart="kanbanDragStart(event, <?= (int)$card['application_id'] ?>)"<?php endif; ?>>
                                <div class="card-body p-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <a href="index.php?route=recruitment_candidate/show/<?= $card['candidate_id'] ?>" class="fw-bold text-dark text-decoration-none">
                                            <?= htmlspecialchars($card['candidate_name']) ?>
                                        </a>
                                        <span class="badge bg-light text-muted border small"><?= (float)$card['total_experience'] ?>y</span>
                                    </div>

                                    <div class="small text-muted mb-2">
                                        <?= htmlspecialchars($card['current_designation']) ?> &bull; <?= htmlspecialchars($card['current_company']) ?>
                                    </div>

                                    <div class="mb-2">
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle small">
                                            <?= htmlspecialchars($card['job_title']) ?>
                                        </span>
                                        <span class="badge bg-info-subtle text-info kanban-stage-label <?= $card['current_stage'] === $colKey ? 'd-none' : '' ?>"><?= htmlspecialchars($card['stage_label']) ?></span>
                                        <?php if ($card['is_blacklisted']): ?><span class="badge bg-danger">Blacklisted</span><?php endif; ?>
                                    </div>

                                    <!-- Primary Skills Badges -->
                                    <div class="mb-2">
                                        <?php foreach (array_slice($card['primary_skills'], 0, 3) as $skill): ?>
                                            <span class="badge bg-light text-secondary border me-1 small"><?= htmlspecialchars($skill) ?></span>
                                        <?php endforeach; ?>
                                    </div>

                                    <!-- Card Footer -->
                                    <div class="d-flex justify-content-between align-items-center pt-2 border-top small text-muted">
                                        <span>
                                            <i class="fa-solid fa-clock me-1"></i><?= (int)$card['days_in_stage'] ?>d in stage
                                        </span>
                                        <?php if ($card['match_score_advisory'] !== null): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle">
                                                <?= (int)$card['match_score_advisory'] ?>% Match
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <?php
                                    $early = in_array($card['current_stage'], ['applied', 'screening', 'shortlisted', 'assessment'], true);
                                    $beforeOffer = $early || in_array($card['current_stage'], ['technical_interview', 'hr_interview', 'final_interview'], true);
                                    ?>
                                    <?php if ($can_move && $colKey !== 'hired'): ?>
                                    <select class="form-select form-select-sm mt-2 kanban-action" data-id="<?= (int)$card['application_id'] ?>" aria-label="Next step for <?= htmlspecialchars($card['candidate_name']) ?>">
                                        <option value="">Next step...</option>
                                        <?php if ($early): ?><option value="screen">Record screening</option><?php endif; ?>
                                        <?php if ($beforeOffer && PermissionService::can('recruitment', 'interview.schedule')): ?><option value="go:recruitment/interviews&application_id=<?= (int)$card['application_id'] ?>">Schedule interview</option><?php endif; ?>
                                        <?php if ($beforeOffer && $card['current_stage'] !== 'applied' && $card['current_stage'] !== 'screening' && PermissionService::can('recruitment', 'offer.create')): ?><option value="go:recruitment_offer/create&application_id=<?= (int)$card['application_id'] ?>">Prepare offer</option><?php endif; ?>
                                        <?php if ($colKey === 'offer_preparation' && PermissionService::can('recruitment', 'onboarding.manage') && in_array($card['current_stage'], ['offer_accepted', 'bgv', 'pre_joining'], true)): ?><option value="go:recruitment_onboarding/show/<?= (int)$card['application_id'] ?>">Open pre-joining</option><?php endif; ?>
                                        <?php if ($beforeOffer): ?>
                                        <optgroup label="Move to">
                                            <?php foreach (ApplicationStageService::MANUAL_STAGES as $stage): if (in_array($stage, ['rejected', 'withdrawn'], true)) { continue; } ?>
                                            <option value="move:<?= $stage ?>"><?= htmlspecialchars(ApplicationStageService::STAGES[$stage]) ?></option>
                                            <?php endforeach; ?>
                                        </optgroup>
                                        <?php endif; ?>
                                        <optgroup label="Leave the pipeline">
                                            <?php if ($can_reject): ?><option value="leave:rejected">Reject</option><?php endif; ?>
                                            <option value="leave:withdrawn">Candidate withdrew</option>
                                        </optgroup>
                                    </select>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($closed): ?>
    <details class="card border-0 shadow-sm">
        <summary class="card-body fw-bold">Rejected, withdrawn and declined (<?= count($closed) ?>)</summary>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light"><tr><th class="ps-4">Candidate</th><th>Vacancy</th><th>Outcome</th><th>When</th><th class="text-end pe-4">Reopen</th></tr></thead>
                <tbody>
                    <?php foreach ($closed as $row): ?>
                    <tr>
                        <td class="ps-4"><a class="fw-semibold text-decoration-none" href="index.php?route=recruitment_candidate/show/<?= (int)$row['candidate_id'] ?>"><?= htmlspecialchars($row['first_name'] . ' ' . $row['last_name']) ?></a></td>
                        <td><?= htmlspecialchars($row['job_title']) ?></td>
                        <td><?= htmlspecialchars(ApplicationStageService::STAGES[$row['current_stage']]) ?><?php if ($row['current_stage'] === 'rejected' && $row['rejection_reason']): ?><div class="small text-muted"><?= htmlspecialchars($row['rejection_reason']) ?></div><?php endif; ?></td>
                        <td><?= date('d M Y', strtotime($row['stage_updated_at'])) ?></td>
                        <td class="text-end pe-4"><?php if ($can_move): ?><button type="button" class="btn btn-sm btn-outline-primary" onclick="reopenApplication(<?= (int)$row['application_id'] ?>)">Back to Screening</button><?php endif; ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
    <?php endif; ?>
</div>

<?php if ($can_move): ?>
<div class="modal fade ats" id="leaveModal" tabindex="-1" aria-labelledby="leaveModalLabel" aria-hidden="true">
    <div class="modal-dialog"><form class="modal-content" id="leaveForm">
        <div class="modal-header">
            <h5 class="modal-title fw-bold" id="leaveModalLabel"></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
            <label class="form-label small fw-semibold" for="leaveReason">Reason <span class="text-danger">*</span></label>
            <input type="text" id="leaveReason" class="form-control mb-3" maxlength="100" required>
            <label class="form-label small fw-semibold" for="leaveComments">Notes</label>
            <textarea id="leaveComments" class="form-control" rows="3"></textarea>
            <p class="small text-muted mt-2 mb-0">Open offers are withdrawn and planned interviews cancelled.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-danger">Confirm</button>
        </div>
    </form></div>
</div>

<div class="modal fade ats" id="screenModal" tabindex="-1" aria-labelledby="screenModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="index.php?route=recruitment_interview/screen">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            <input type="hidden" name="application_id" id="screenApplication">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="screenModalLabel">Record screening</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="fw-semibold" id="screenName"></p>
                    <?php foreach (['skills_rating' => 'Skills', 'experience_rating' => 'Experience', 'communication_rating' => 'Communication'] as $key => $label): ?>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="<?= $key ?>"><?= $label ?></label>
                        <select name="<?= $key ?>" id="<?= $key ?>" class="form-select" required>
                            <option value="">Choose...</option>
                            <?php foreach ([1 => 'Poor', 2 => 'Weak', 3 => 'Acceptable', 4 => 'Good', 5 => 'Excellent'] as $n => $word): ?>
                            <option value="<?= $n ?>"><?= $n ?> - <?= $word ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endforeach; ?>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="screenResult">Result</label>
                        <select name="recommendation" id="screenResult" class="form-select">
                            <option value="shortlist">Shortlist for interview</option>
                            <option value="hold">Put on hold</option>
                            <option value="request_info">Request more information</option>
                            <?php if ($can_reject): ?><option value="reject">Reject</option><?php endif; ?>
                        </select>
                    </div>
                    <label class="form-label small fw-semibold" for="screenComments">Comments</label>
                    <textarea name="evaluation_comments" id="screenComments" class="form-control" rows="3"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save screening</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
window.RAPTOR_CSRF_TOKEN = <?= json_encode($csrf_token) ?>;
const STAGE_NAMES = <?= json_encode(ApplicationStageService::STAGES) ?>;
const STAGE_COLUMN = { assessment: 'shortlisted', final_interview: 'hr_interview' };

let draggedAppId = null;

function say(type, message) {
    if (typeof RaptorToast !== 'undefined') { RaptorToast.show({ type: type, message: message }); } else { alert(message); }
}

function kanbanDragStart(e, applicationId) {
    draggedAppId = applicationId;
    e.dataTransfer.setData('text/plain', applicationId);
    e.dataTransfer.effectAllowed = 'move';
}

function kanbanDragOver(e) {
    if (!draggedAppId) { return; }
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    e.currentTarget.classList.add('kanban-over');
}

function kanbanDragLeave(e) {
    e.currentTarget.classList.remove('kanban-over');
}

function kanbanDrop(e, newStage) {
    e.preventDefault();
    e.currentTarget.classList.remove('kanban-over');
    const id = draggedAppId;
    draggedAppId = null;
    const card = document.getElementById('app-card-' + id);
    if (card && card.closest('.kanban-column').dataset.stage !== newStage) { moveCard(id, newStage); }
}

function sendStage(id, stage, reason, comments) {
    return fetch('index.php?route=recruitment_application/stage/' + id, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': window.RAPTOR_CSRF_TOKEN },
        body: JSON.stringify({ application_id: id, to_stage: stage, reason_code: reason || '', comments: comments || '' })
    }).then(res => res.json().catch(() => { throw new Error('The server did not answer as expected. Please reload the page.'); }))
      .then(data => {
          if (!data.success) { throw new Error((data.error && data.error.message) || 'This change was not accepted.'); }
          return data;
      });
}

// Show the move at once, and put the card back if the server refuses it
function moveCard(id, stage) {
    const card = document.getElementById('app-card-' + id);
    const from = card.parentElement, before = card.nextElementSibling;
    const column = STAGE_COLUMN[stage] || stage;
    document.querySelector('.kanban-column[data-stage="' + column + '"] .kanban-dropzone').appendChild(card);
    updateColumnCounts();
    sendStage(id, stage).then(() => {
        const label = card.querySelector('.kanban-stage-label');
        label.textContent = STAGE_NAMES[stage];
        label.classList.toggle('d-none', column === stage);
        say('success', card.dataset.name + ' moved to ' + STAGE_NAMES[stage] + '.');
    }).catch(err => {
        from.insertBefore(card, before);
        updateColumnCounts();
        say('error', err.message === 'Failed to fetch' ? 'No connection. The change was not saved.' : err.message);
    });
}

function reopenApplication(id) {
    sendStage(id, 'screening', 'REOPENED').then(() => location.reload()).catch(err => say('error', err.message));
}

function updateColumnCounts() {
    document.querySelectorAll('.kanban-column').forEach(col => {
        const cards = col.querySelectorAll('.kanban-card').length;
        col.querySelector('.kanban-col-count').textContent = cards;
        col.querySelector('.empty-column-placeholder').classList.toggle('d-none', cards > 0);
    });
}

let leaving = null;
document.querySelectorAll('.kanban-action').forEach(select => {
    select.addEventListener('change', () => {
        const id = Number(select.dataset.id), choice = select.value;
        const name = document.getElementById('app-card-' + id).dataset.name;
        select.value = '';
        if (choice === 'screen') {
            document.getElementById('screenApplication').value = id;
            document.getElementById('screenName').textContent = name;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('screenModal')).show();
        } else if (choice.startsWith('go:')) {
            location.href = 'index.php?route=' + choice.slice(3);
        } else if (choice.startsWith('move:')) {
            moveCard(id, choice.slice(5));
        } else if (choice.startsWith('leave:')) {
            leaving = { id: id, stage: choice.slice(6) };
            document.getElementById('leaveModalLabel').textContent = (leaving.stage === 'rejected' ? 'Reject ' : 'Withdraw ') + name;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('leaveModal')).show();
        }
    });
});
const leaveForm = document.getElementById('leaveForm');
if (leaveForm) {
    leaveForm.addEventListener('submit', e => {
        e.preventDefault();
        const button = leaveForm.querySelector('[type=submit]');
        button.disabled = true;
        sendStage(leaving.id, leaving.stage, document.getElementById('leaveReason').value, document.getElementById('leaveComments').value)
            .then(() => location.reload())
            .catch(err => { button.disabled = false; say('error', err.message); });
    });
}
</script>
