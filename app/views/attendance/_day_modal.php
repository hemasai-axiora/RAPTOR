<?php
// Details of one day, plus the changes the viewer may make. Filled in by attendance-management.js.
$back = $h(http_build_query($_GET));
$csrf = '<input type="hidden" name="csrf_token" value="' . $h($_SESSION['csrf_token'] ?? '') . '"><input type="hidden" name="back" value="' . $back . '">';
?>
<div class="modal fade" id="attm-day-modal" tabindex="-1" aria-labelledby="attm-day-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="attm-day-title" data-f="title"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <dl class="row mb-3">
                    <dt class="col-4 col-md-2">Status</dt><dd class="col-8 col-md-4" data-f="status"></dd>
                    <dt class="col-4 col-md-2">Shift</dt><dd class="col-8 col-md-4" data-f="shift"></dd>
                    <dt class="col-4 col-md-2">Time</dt><dd class="col-8 col-md-4" data-f="times"></dd>
                    <dt class="col-4 col-md-2">Notes</dt><dd class="col-8 col-md-4" data-f="flags"></dd>
                </dl>

                <section data-needs="correct" class="mb-4" hidden>
                    <h6 class="fw-bold">Correct attendance</h6>
                    <form method="POST" action="index.php?route=attendance/correct" class="row g-2 align-items-end">
                        <?php echo $csrf; ?><input type="hidden" name="user_id"><input type="hidden" name="work_date">
                        <div class="col-12 col-md-4"><label class="att-label" for="dm-code">Status</label>
                            <select name="code" id="dm-code" class="form-select" required>
                                <option value="">Choose…</option>
                                <?php foreach (AttendanceManagement::STATUS_CODES as $code => [, $label]): ?><option value="<?php echo $code; ?>"><?php echo "{$code} – {$label}"; ?></option><?php endforeach; ?>
                                <?php foreach ($paid_codes as $label => $code): ?><option value="<?php echo $h($code); ?>"><?php echo $h("{$code} – {$label}"); ?></option><?php endforeach; ?>
                            </select></div>
                        <div class="col-6 col-md-2"><label class="att-label" for="dm-in">Login</label><input type="time" name="login" id="dm-in" class="form-control"></div>
                        <div class="col-6 col-md-2"><label class="att-label" for="dm-out">Logout</label><input type="time" name="logout" id="dm-out" class="form-control"></div>
                        <div class="col-12 col-md-4"><label class="att-label" for="dm-reason">Reason</label><input type="text" name="reason" id="dm-reason" maxlength="255" class="form-control" required></div>
                        <div class="col-12"><button class="btn btn-primary btn-sm">Save attendance</button> <span class="attm-help">Leave types are taken from the employee's balance.</span></div>
                    </form>
                </section>

                <?php if (!empty($shifts)): ?>
                <section data-needs="shift" class="mb-4" hidden>
                    <h6 class="fw-bold">Change shift</h6>
                    <form method="POST" action="index.php?route=roster/assign" class="row g-2 align-items-end">
                        <?php echo $csrf; ?><input type="hidden" name="user_ids[]">
                        <div class="col-12 col-md-4"><label class="att-label" for="dm-shift">Shift</label>
                            <select name="shift_ids[]" id="dm-shift" class="form-select"><?php foreach ($shifts as $s): ?><option value="<?php echo (int) $s->shift_id; ?>"><?php echo $h($s->name . ' ' . substr($s->start_time, 0, 5) . '–' . substr($s->end_time, 0, 5)); ?></option><?php endforeach; ?></select></div>
                        <div class="col-6 col-md-3"><label class="att-label" for="dm-from">From</label><input type="date" name="from" id="dm-from" class="form-control" required></div>
                        <div class="col-6 col-md-3"><label class="att-label" for="dm-to">To (blank = ongoing)</label><input type="date" name="to" id="dm-to" class="form-control"></div>
                        <div class="col-12 col-md-2"><button class="btn btn-primary btn-sm w-100">Assign</button></div>
                    </form>
                </section>
                <section data-needs="weekoff" class="mb-4" hidden>
                    <h6 class="fw-bold">Week off</h6>
                    <form method="POST" action="index.php?route=roster/setDay" class="row g-2 align-items-end">
                        <?php echo $csrf; ?><input type="hidden" name="user_id"><input type="hidden" name="work_date">
                        <div class="col-12 col-md-4"><label class="att-label" for="dm-type">This day is</label>
                            <select name="day_type" id="dm-type" class="form-select"><option value="week_off">A week off</option><option value="working">A working day</option><option value="default">As per normal schedule</option></select></div>
                        <div class="col-12 col-md-6"><label class="att-label" for="dm-wreason">Reason</label><input type="text" name="reason" id="dm-wreason" maxlength="255" class="form-control"></div>
                        <div class="col-12 col-md-2"><button class="btn btn-primary btn-sm w-100">Save</button></div>
                    </form>
                </section>
                <?php endif; ?>

                <h6 class="fw-bold">Correction history</h6>
                <div class="attm-help" data-f="history"></div>
            </div>
        </div>
    </div>
</div>
