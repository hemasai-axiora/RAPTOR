<?php include __DIR__ . '/_top.php';
$blankAuto = [
    'heading' => 'Create Automate Wish',
    'festival_id' => $festivals[0]->festival_id ?? '',
    'template_id' => $festivals[0]->template_id ?? ($templates[0]->template_id ?? ''),
    'send_time' => isset($festivals[0]->send_time) ? substr($festivals[0]->send_time, 0, 5) : '09:00',
    'auto_audiences' => 'employees',
    'auto_channels' => 'email,in_app',
    'auto_paused' => 0,
];
?>
<?php if ($paused): ?>
<div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2">
    <span>All festival wishes are currently paused. Resume sending to allow automated wishes to go out.</span>
    <?php if ($can_approve): ?>
    <form method="POST" action="index.php?route=wishes/pause" class="m-0"><?php echo $csrf; ?><input type="hidden" name="paused" value=""><input type="hidden" name="redirect_to" value="automatic"><button class="btn btn-primary btn-sm">Resume all wishes</button></form>
    <?php endif; ?>
</div>
<?php endif; ?>

<section class="fw-card">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <div>
            <h3 class="mb-0">Automate Wishes</h3>
            <p class="fw-help mb-0">Automated wishes prepare and send themselves every year (<?php echo WishSender::AUTO_LEAD_DAYS; ?> days before each confirmed festival date). You can view, edit, or pause any rule at any time.</p>
        </div>
        <input type="search" class="form-control form-control-sm ms-md-auto" style="max-width:16rem" placeholder="Search automated wishes" aria-label="Search automated wishes" data-filter="#fw-auto-table tbody tr">
        <?php if ($can_approve): ?>
        <button type="button" class="btn btn-primary btn-sm" data-target="#fw-auto-modal" data-edit="<?php echo $json($blankAuto); ?>">Create Automate Wish</button>
        <?php endif; ?>
    </div>

    <?php if (!$auto_wishes): ?>
        <p class="fw-help mb-0">No automated wishes yet.<?php if ($can_approve): ?> Click <strong>Create Automate Wish</strong> to schedule one automatically every year.<?php endif; ?></p>
    <?php else: ?>
    <div class="table-responsive">
        <table class="fw-table" id="fw-auto-table">
            <thead>
                <tr>
                    <th>Festival</th>
                    <th>Next Date</th>
                    <th>Template &amp; Time</th>
                    <th>To &amp; Channels</th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($auto_wishes as $f):
                $isPaused = !empty($f->auto_paused);
                $dateLabel = $f->next_date ? date('D, d M Y', strtotime($f->next_date)) : 'Not set';
                $timeLabel = date('g:i A', strtotime('2026-01-01 ' . $f->send_time));
                $shortName = Wish::shortName($f->name);
                $vars = ['name' => 'Priya', 'festival' => $shortName, 'company_name' => $company, 'year' => (string) ($f->next_year ?? $year)];
                $viewPayload = [
                    'name' => $f->name,
                    'greeting' => $f->greeting ?: ('Happy ' . $shortName),
                    'theme' => $f->theme,
                    'date_label' => $dateLabel . ($f->next_date && !$f->next_confirmed ? ' (Unconfirmed)' : ''),
                    'time_label' => $timeLabel,
                    'audiences_label' => $labels((string) $f->auto_audiences, Festival::AUDIENCES),
                    'channels_label' => $labels((string) $f->auto_channels, array_diff_key(Festival::CHANNELS, ['whatsapp' => 1])),
                    'subject' => Wish::render((string) ($f->template_subject ?? ''), $vars),
                    'body' => Wish::render((string) ($f->template_body ?? ''), $vars),
                    'status_label' => $isPaused ? 'Paused' : (!$f->next_confirmed ? 'Waiting for date' : (!empty($f->wish_id) ? ($statusName[$f->wish_status] ?? 'Scheduled') : 'Active')),
                    'status_class' => $isPaused ? 'is-cancelled' : (!$f->next_confirmed ? 'is-draft' : 'is-approved'),
                    'wish_id' => $f->wish_id ? (int) $f->wish_id : 0,
                ];
                $editPayload = [
                    'heading' => 'Edit Automate Wish — ' . $f->name,
                    'festival_id' => (int) $f->festival_id,
                    'template_id' => (int) $f->template_id,
                    'send_time' => substr((string) $f->send_time, 0, 5),
                    'auto_audiences' => (string) $f->auto_audiences,
                    'auto_channels' => (string) $f->auto_channels,
                    'auto_paused' => $isPaused ? 1 : 0,
                ];
            ?>
                <tr class="<?php echo $isPaused ? 'is-off' : ''; ?>">
                    <td>
                        <strong><?php echo $h($f->name); ?></strong>
                        <span class="fw-sub"><?php echo $h($f->region); ?></span>
                    </td>
                    <td>
                        <?php echo $h($dateLabel); ?>
                        <?php if ($f->next_date && !$f->next_confirmed): ?>
                            <span class="fw-sub text-warning">Date not confirmed</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php echo $h($f->template_name ?: 'Default'); ?>
                        <span class="fw-sub"><?php echo $h($timeLabel); ?></span>
                    </td>
                    <td>
                        <?php echo $h($labels((string) $f->auto_audiences, Festival::AUDIENCES)); ?>
                        <span class="fw-sub"><?php echo $h($labels((string) $f->auto_channels, array_diff_key(Festival::CHANNELS, ['whatsapp' => 1]))); ?></span>
                    </td>
                    <td>
                        <?php if ($isPaused): ?>
                            <span class="fw-tag is-cancelled">Paused</span>
                        <?php elseif (!$f->next_confirmed): ?>
                            <span class="fw-tag is-draft">Waiting for date</span>
                        <?php elseif (!empty($f->wish_id)): ?>
                            <span class="fw-tag is-<?php echo $h($f->wish_status); ?>"><?php echo $h($statusName[$f->wish_status] ?? 'Scheduled'); ?></span>
                        <?php else: ?>
                            <span class="fw-tag is-approved">Active</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end">
                        <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-auto-view="<?php echo $json($viewPayload); ?>">View</button>
                            <?php if ($can_approve): ?>
                            <button type="button" class="btn btn-outline-primary btn-sm" data-target="#fw-auto-modal" data-edit="<?php echo $json($editPayload); ?>">Edit</button>
                            <form method="POST" action="index.php?route=wishes/toggleAutomaticPause" class="d-inline">
                                <?php echo $csrf; ?>
                                <input type="hidden" name="festival_id" value="<?php echo (int) $f->festival_id; ?>">
                                <input type="hidden" name="paused" value="<?php echo $isPaused ? '0' : '1'; ?>">
                                <button class="btn btn-sm <?php echo $isPaused ? 'btn-outline-success' : 'btn-outline-warning'; ?>">
                                    <?php echo $isPaused ? 'Resume' : 'Pause'; ?>
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php if ($can_approve): ?>
<div class="modal fade" id="fw-auto-modal" tabindex="-1" aria-labelledby="fw-auto-modal-t" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form method="POST" action="index.php?route=wishes/saveAutomatic" class="modal-content" id="fw-auto-form">
            <?php echo $csrf; ?>
            <div class="modal-header">
                <h5 class="modal-title" id="fw-auto-modal-t">Automate Wish</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="fa-festival_id">Festival</label>
                        <select name="festival_id" id="fa-festival_id" class="form-select" required>
                            <?php foreach ($festivals as $fest): ?>
                            <option value="<?php echo (int) $fest->festival_id; ?>"
                                    data-template="<?php echo (int) $fest->template_id; ?>"
                                    data-time="<?php echo $h(substr((string) $fest->send_time, 0, 5)); ?>">
                                <?php echo $h($fest->name . ($fest->festival_date ? ' (' . date('j M Y', strtotime($fest->festival_date)) . ')' : '')); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="fa-template_id">Greeting Template</label>
                        <select name="template_id" id="fa-template_id" class="form-select" required>
                            <?php foreach ($templates as $tpl): ?>
                            <option value="<?php echo (int) $tpl->template_id; ?>"><?php echo $h($tpl->name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="fa-send_time">Send time</label>
                        <input type="time" name="send_time" id="fa-send_time" min="<?php echo Wish::DAY_START; ?>" max="20:59" class="form-control" required>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label d-block">Audiences</label>
                        <?php foreach (Festival::AUDIENCES as $k => $l): ?>
                        <label class="me-3"><input type="checkbox" class="form-check-input me-1" name="auto_audiences[]" value="<?php echo $k; ?>"><?php echo $h($l); ?></label>
                        <?php endforeach; ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label d-block">Channels</label>
                        <?php foreach (array_diff_key(Festival::CHANNELS, ['whatsapp' => 1]) as $k => $l): ?>
                        <label class="me-3"><input type="checkbox" class="form-check-input me-1" name="auto_channels[]" value="<?php echo $k; ?>"><?php echo $h($l); ?></label>
                        <?php endforeach; ?>
                        <span class="fw-sub">WhatsApp wishes require one-by-one approval and are scheduled manually from Wishes.</span>
                    </div>
                    <div class="col-12">
                        <label><input type="checkbox" class="form-check-input me-1" name="auto_paused" value="1"> Pause this automated wish (save settings without sending yet)</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary">Save Automate Wish</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="modal fade" id="fw-auto-view" tabindex="-1" aria-labelledby="fw-auto-view-t" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="fw-auto-view-t">Automated Wish Preview</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="fw-mini mb-3">
                    <div class="fw-scene" id="fv-scene" data-scene="confetti" data-focus="centre"><canvas aria-hidden="true"></canvas></div>
                    <div class="fw-mini-text">
                        <span class="fw-sub" id="fv-subject"></span>
                        <h4 id="fv-greeting"></h4>
                        <p id="fv-body"></p>
                    </div>
                </div>
                <dl class="row mb-0 small">
                    <dt class="col-sm-3">Festival</dt><dd class="col-sm-9" id="fv-name"></dd>
                    <dt class="col-sm-3">Next Date</dt><dd class="col-sm-9" id="fv-date"></dd>
                    <dt class="col-sm-3">Send Time</dt><dd class="col-sm-9" id="fv-time"></dd>
                    <dt class="col-sm-3">Audiences</dt><dd class="col-sm-9" id="fv-audiences"></dd>
                    <dt class="col-sm-3">Channels</dt><dd class="col-sm-9" id="fv-channels"></dd>
                    <dt class="col-sm-3">Status</dt><dd class="col-sm-9"><span class="fw-tag" id="fv-status"></span></dd>
                </dl>
            </div>
            <div class="modal-footer">
                <a href="#" class="btn btn-outline-primary" id="fv-wish-link" hidden>Open scheduled wish</a>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
