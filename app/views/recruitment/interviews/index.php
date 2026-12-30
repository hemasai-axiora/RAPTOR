<?php
/**
 * Raptor CRM — Interview Calendar & Scheduling View (Sprint 5)
 * -------------------------------------------------------------------------
 */

$v = static fn(string $key, $default = '') => htmlspecialchars((string) ($form[$key] ?? $default));
$days = max(1, (int) round((strtotime($end_date) - strtotime($start_date)) / 86400) + 1);
$week = static fn(int $shift) => 'index.php?' . htmlspecialchars(http_build_query([
    'route' => 'recruitment_interview/index', 'start_date' => date('Y-m-d', strtotime("$start_date $shift days")), 'end_date' => date('Y-m-d', strtotime("$end_date $shift days")),
    'interviewer_id' => $selected_user_id, 'department' => $selected_dept
]));
?>
<div class="ats container-fluid py-4">
    <!-- Breadcrumb & Header -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1">
                    <li class="breadcrumb-item"><a href="index.php?route=recruitment">Recruitment ATS</a></li>
                    <li class="breadcrumb-item active" aria-current="page">Interview Calendar</li>
                </ol>
            </nav>
            <h2 class="h3 fw-bold mb-0">Interview Calendar & Coordination</h2>
            <p class="text-muted small mb-0">Schedule multi-round interviews with automated calendar conflict detection and panel coordination.</p>
        </div>

        <div class="d-flex gap-2">
            <a href="index.php?route=recruitment_application/index" class="btn btn-outline-primary">
                <i class="fa-solid fa-table-columns me-1"></i> ATS Kanban
            </a>
            <?php if ($can_schedule): ?>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#scheduleInterviewModal">
                <i class="fa-solid fa-calendar-plus me-1"></i> Schedule Interview
            </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Filter Toolbar -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <form method="GET" action="index.php" class="row g-3 align-items-end">
                <input type="hidden" name="route" value="recruitment_interview/index">

                <div class="col-md-2">
                    <label class="form-label small fw-semibold">From Date</label>
                    <input type="date" name="start_date" class="form-control" value="<?= htmlspecialchars($start_date) ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label small fw-semibold">To Date</label>
                    <input type="date" name="end_date" class="form-control" value="<?= htmlspecialchars($end_date) ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Interviewer</label>
                    <select name="interviewer_id" class="form-select">
                        <option value="">All Interviewers</option>
                        <?php foreach ($interviewers as $u): ?>
                            <option value="<?= (int)$u['user_id'] ?>" <?= ($selected_user_id === (int)$u['user_id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars($u['role_name']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Department</label>
                    <select name="department" class="form-select">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $dept): ?>
                        <option value="<?= htmlspecialchars($dept) ?>" <?= $selected_dept === $dept ? 'selected' : '' ?>><?= htmlspecialchars($dept) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary w-100"><i class="fa-solid fa-filter me-1"></i> Filter Calendar</button>
                    <a href="index.php?route=recruitment_interview/index" class="btn btn-outline-secondary">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Scheduled Interviews List -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-transparent border-0 d-flex justify-content-between align-items-center flex-wrap gap-2 py-3">
            <h5 class="card-title fw-bold mb-0"><?= date('d M', strtotime($start_date)) ?> to <?= date('d M Y', strtotime($end_date)) ?> <span class="badge bg-primary"><?= count($events) ?></span></h5>
            <div class="btn-group">
                <a class="btn btn-sm btn-outline-secondary" href="<?= $week(-$days) ?>"><i class="fa-solid fa-chevron-left"></i><span class="visually-hidden">Earlier</span></a>
                <a class="btn btn-sm btn-outline-secondary" href="index.php?route=recruitment_interview/index">This week</a>
                <a class="btn btn-sm btn-outline-secondary" href="<?= $week($days) ?>"><i class="fa-solid fa-chevron-right"></i><span class="visually-hidden">Later</span></a>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-4">Date & Time</th>
                        <th>Candidate</th>
                        <th>Position</th>
                        <th>Round & Mode</th>
                        <th>Panel Members</th>
                        <th>Status</th>
                        <th class="text-end pe-4">Scorecard</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($events)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="fa-solid fa-calendar-xmark display-6 d-block mb-2"></i>
                                No interviews scheduled for the selected period.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($events as $ev): ?>
                            <tr>
                                <td class="ps-4">
                                    <div class="fw-bold text-dark"><?= date('D, d M Y', strtotime($ev['scheduled_start'])) ?></div>
                                    <div class="small text-muted">
                                        <?= date('h:i A', strtotime($ev['scheduled_start'])) ?> - <?= date('h:i A', strtotime($ev['scheduled_end'])) ?>
                                    </div>
                                </td>
                                <td>
                                    <a class="fw-semibold text-dark text-decoration-none" href="index.php?route=recruitment_candidate/show/<?= (int)$ev['candidate_id'] ?>"><?= htmlspecialchars($ev['first_name'] . ' ' . $ev['last_name']) ?></a>
                                    <div class="small text-muted"><?= htmlspecialchars($ev['candidate_code']) ?></div>
                                </td>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($ev['job_title']) ?></div>
                                    <div class="small text-muted"><?= htmlspecialchars($ev['job_department']) ?></div>
                                </td>
                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($ev['round_name']) ?></div>
                                    <span class="badge bg-light text-secondary border text-capitalize"><?= htmlspecialchars(str_replace('_', ' ', $ev['interview_mode'])) ?></span>
                                    <?php if (!empty($ev['meeting_link']) && in_array($ev['status'], ['scheduled', 'rescheduled'], true)): ?><a class="small" href="<?= htmlspecialchars($ev['meeting_link']) ?>" target="_blank" rel="noopener">Join</a><?php endif; ?>
                                </td>
                                <td>
                                    <?php foreach ($ev['panel_members'] as $p): ?>
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle me-1">
                                            <?= htmlspecialchars($p['name']) ?> <?= (int)$p['is_lead'] === 1 ? '(Lead)' : '' ?><?php if (!empty($p['has_submitted'])): ?> <i class="fa-solid fa-check" title="Scorecard sent"></i><?php endif; ?>
                                        </span>
                                    <?php endforeach; ?>
                                </td>
                                <td>
                                    <?php 
                                    $stClass = match($ev['status']) {
                                        'completed'   => 'bg-success',
                                        'cancelled', 'no_show' => 'bg-danger',
                                        'rescheduled' => 'bg-warning text-dark',
                                        default       => 'bg-info'
                                    };
                                    ?>
                                    <span class="badge <?= $stClass ?> text-capitalize"><?= htmlspecialchars(str_replace('_', ' ', $ev['status'])) ?></span>
                                </td>
                                <td class="text-end pe-4">
                                    <?php
                                    $mine = in_array($user_id, array_map('intval', array_column($ev['panel_members'], 'user_id')), true);
                                    $open = in_array($ev['status'], ['scheduled', 'rescheduled'], true);
                                    ?>
                                    <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                        <?php if (!in_array($ev['status'], ['cancelled', 'no_show'], true)): ?>
                                        <a href="index.php?route=recruitment_interview/evaluate/<?= (int)$ev['interview_id'] ?>" class="btn btn-sm btn-outline-primary">
                                            <i class="fa-solid fa-clipboard-check me-1"></i> <?= $mine ? 'My Scorecard' : 'Scorecards' ?>
                                        </a>
                                        <?php endif; ?>
                                        <?php if ($can_schedule && $open): ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#changeInterviewModal"
                                                data-id="<?= (int)$ev['interview_id'] ?>" data-name="<?= htmlspecialchars($ev['first_name'] . ' ' . $ev['last_name'] . ', ' . $ev['round_name']) ?>"
                                                data-start="<?= date('Y-m-d\TH:i', strtotime($ev['scheduled_start'])) ?>" data-end="<?= date('Y-m-d\TH:i', strtotime($ev['scheduled_end'])) ?>">Change</button>
                                        <?php endif; ?>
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

<?php if ($can_schedule): ?>
<!-- Schedule Interview Modal -->
<div class="modal fade ats" id="scheduleInterviewModal" tabindex="-1" aria-labelledby="scheduleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="index.php?route=recruitment_interview/store">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="scheduleModalLabel">
                        <i class="fa-solid fa-calendar-plus text-primary me-2"></i> Schedule Interview Round
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-md-12">
                            <label class="form-label small fw-semibold">Active Candidate Application <span class="text-danger">*</span></label>
                            <select name="application_id" class="form-select" required>
                                <option value="">Select Candidate Application...</option>
                                <?php foreach ($active_applications as $app): ?>
                                    <option value="<?= (int)$app['application_id'] ?>" data-rounds="<?= (int)$app['rounds'] ?>" <?= (int)($form['application_id'] ?? $selected_application) === (int)$app['application_id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($app['first_name'] . ' ' . $app['last_name']) ?> &bull; <?= htmlspecialchars($app['job_title']) ?> (<?= htmlspecialchars($app['application_code']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (!$active_applications): ?><div class="form-text text-danger">No candidate is at a stage where an interview can be booked. Add a candidate to a job first.</div><?php endif; ?>
                        </div>

                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">Round Number</label>
                            <input type="number" name="round_number" id="roundNumber" class="form-control" value="<?= $v('round_number', 1) ?>" min="1" max="20" required>
                        </div>

                        <div class="col-md-8">
                            <label class="form-label small fw-semibold">Round Name <span class="text-danger">*</span></label>
                            <input type="text" name="round_name" class="form-control" value="<?= $v('round_name', 'Technical Round 1') ?>" maxlength="100" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Interview Type</label>
                            <select name="interview_type" class="form-select">
                                <option value="technical" <?= ($form['interview_type'] ?? 'technical') === 'technical' ? 'selected' : '' ?>>Technical Depth & Architecture</option>
                                <option value="functional" <?= ($form['interview_type'] ?? 'technical') === 'functional' ? 'selected' : '' ?>>Functional & Domain</option>
                                <option value="hr" <?= ($form['interview_type'] ?? 'technical') === 'hr' ? 'selected' : '' ?>>HR & Culture Fit</option>
                                <option value="leadership" <?= ($form['interview_type'] ?? 'technical') === 'leadership' ? 'selected' : '' ?>>Leadership & Executive</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Interview Mode</label>
                            <select name="interview_mode" class="form-select">
                                <option value="video" <?= ($form['interview_mode'] ?? 'video') === 'video' ? 'selected' : '' ?>>Video Conference (Google Meet / Zoom)</option>
                                <option value="in_person" <?= ($form['interview_mode'] ?? 'video') === 'in_person' ? 'selected' : '' ?>>In-Person (On-Site Office)</option>
                                <option value="telephone" <?= ($form['interview_mode'] ?? 'video') === 'telephone' ? 'selected' : '' ?>>Telephone Discussion</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Scheduled Start Time <span class="text-danger">*</span></label>
                            <input type="datetime-local" name="scheduled_start" class="form-control" min="<?= date('Y-m-d\TH:i') ?>" value="<?= $v('scheduled_start') ?>" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Scheduled End Time <span class="text-danger">*</span></label>
                            <input type="datetime-local" name="scheduled_end" class="form-control" min="<?= date('Y-m-d\TH:i') ?>" value="<?= $v('scheduled_end') ?>" required>
                        </div>

                        <div class="col-md-12">
                            <label class="form-label small fw-semibold">Interview Panel Members <span class="text-danger">*</span></label>
                            <select name="panel_user_ids[]" class="form-select" multiple size="5" required>
                                <?php foreach ($interviewers as $u): ?>
                                    <option value="<?= (int)$u['user_id'] ?>" <?= in_array((string)$u['user_id'], (array)($form['panel_user_ids'] ?? []), true) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($u['name']) ?> (<?= htmlspecialchars(str_replace('_', ' ', $u['role_name'])) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Hold Ctrl (Cmd on a Mac) to choose several. Anyone already booked at that time is reported before saving.</div>
                        </div>

                        <div class="col-md-12">
                            <label class="form-label small fw-semibold">Meeting Link / Video Room URL</label>
                            <input type="url" name="meeting_link" class="form-control" placeholder="https://meet.google.com/abc-defg-hij" value="<?= $v('meeting_link') ?>">
                        </div>

                        <div class="col-md-12">
                            <label class="form-label small fw-semibold">Place (for an interview at the office)</label>
                            <input type="text" name="location_details" class="form-control" maxlength="255" value="<?= $v('location_details') ?>">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fa-solid fa-calendar-check me-1"></i> Verify & Schedule Interview
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
<div class="modal fade ats" id="changeInterviewModal" tabindex="-1" aria-labelledby="changeInterviewModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="changeInterviewModalLabel">Change interview</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="fw-semibold" id="changeName"></p>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="changeAction">What happened?</label>
                        <select id="changeAction" class="form-select">
                            <option value="reschedule">Move to another time</option>
                            <option value="cancel">Cancel the interview</option>
                            <option value="noShow">The candidate did not attend</option>
                        </select>
                    </div>
                    <div class="row g-3 mb-3" id="changeTimes">
                        <div class="col-6"><label class="form-label small fw-semibold" for="changeStart">New start</label><input type="datetime-local" name="scheduled_start" id="changeStart" class="form-control"></div>
                        <div class="col-6"><label class="form-label small fw-semibold" for="changeEnd">New end</label><input type="datetime-local" name="scheduled_end" id="changeEnd" class="form-control"></div>
                    </div>
                    <label class="form-label small fw-semibold" for="changeReason">Reason <span class="text-danger">*</span></label>
                    <input type="text" name="reason" id="changeReason" class="form-control" maxlength="250" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save change</button>
                </div>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('changeInterviewModal'), form = modal.querySelector('form'), action = document.getElementById('changeAction'), id = 0;
    function update() {
        form.action = 'index.php?route=recruitment_interview/' + action.value + '/' + id;
        document.getElementById('changeTimes').classList.toggle('d-none', action.value !== 'reschedule');
    }
    action.addEventListener('change', update);
    modal.addEventListener('show.bs.modal', function (e) {
        var d = e.relatedTarget.dataset;
        id = d.id;
        document.getElementById('changeName').textContent = d.name;
        document.getElementById('changeStart').value = d.start;
        document.getElementById('changeEnd').value = d.end;
        update();
    });

    var candidate = document.querySelector('#scheduleInterviewModal [name=application_id]');
    function round() { var o = candidate.selectedOptions[0]; if (o && o.dataset.rounds) { document.getElementById('roundNumber').value = Number(o.dataset.rounds) + 1; } }
    candidate.addEventListener('change', round);
    <?php if ($form || $selected_application): ?>
    <?php if (!$form): ?>round();<?php endif; ?>
    window.addEventListener('load', function () { bootstrap.Modal.getOrCreateInstance(document.getElementById('scheduleInterviewModal')).show(); });
    <?php endif; ?>
})();
</script>
<?php endif; ?>
