<?php
/* ── Leave balance cards: the ledger that requests are checked against ── */
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$cardStyle = [
    'Sick Leave' => ['fa-notes-medical', 'leave-tone-green'], 'Paid Leave' => ['fa-umbrella-beach', 'leave-tone-blue'],
    'Optional Holiday' => ['fa-star', 'leave-tone-amber'], 'Casual Leave' => ['fa-mug-hot', 'leave-tone-blue'],
    'Earned Leave' => ['fa-umbrella-beach', 'leave-tone-amber'],
];
$optionalHolidays = $data['optional_holidays'] ?? [];
$holidayNote = 'Depends on the sighting of the moon and may change.';
?>

<style>
/* ── My Leaves — Light HRMS Theme ── */
.leave-balance-card {
    background: #ffffff;
    border: 1px solid #E2E8F0;
    border-radius: 14px;
    padding: 1.25rem 1rem;
    text-align: center;
    box-shadow: 0 1px 4px rgba(0,0,0,0.05);
    transition: transform 0.2s ease, box-shadow 0.2s ease;
}
.leave-card-icon { font-size: 1.8rem; margin-bottom: 0.5rem; }
.leave-card-value { color: #1E293B; font-weight: 700; font-size: 1.6rem; margin: 0; }
.leave-tone-green { border-top: 4px solid #10B981; } .leave-tone-green .leave-card-icon { color: #10B981; }
.leave-tone-blue { border-top: 4px solid #2563EB; } .leave-tone-blue .leave-card-icon { color: #2563EB; }
.leave-tone-amber { border-top: 4px solid #F59E0B; } .leave-tone-amber .leave-card-icon { color: #F59E0B; }
.leave-balance-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 6px 20px rgba(37,99,235,0.10);
}
.leave-section-header {
    display: flex;
    align-items: center;
    gap: 0.6rem;
    background: #EFF6FF;
    padding: 0.7rem 1rem;
    border-radius: 10px;
    margin-bottom: 1.25rem;
    border-left: 4px solid #2563EB;
}
.leave-section-header i { color: #2563EB; font-size: 1rem; }
.leave-section-header h5 { margin: 0; font-size: 0.95rem; font-weight: 700; color: #1E40AF; }
.leave-form-card, .leave-history-card, .leave-holiday-card {
    background: #ffffff;
    border: 1px solid #E2E8F0;
    border-radius: 14px;
    padding: 1.5rem;
    box-shadow: 0 1px 4px rgba(0,0,0,0.05);
}
.leave-table thead th {
    background: #EFF6FF;
    color: #334155;
    font-size: 0.78rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.4px;
    padding: 0.85rem 1rem;
    border-bottom: 2px solid #DBEAFE;
}
.leave-table tbody tr:nth-child(even) { background: #F8FAFC; }
.leave-table tbody tr:hover { background: #EFF6FF; }
.leave-table tbody td { padding: 0.75rem 1rem; vertical-align: middle; border-color: #E2E8F0; font-size: 0.88rem; color: #1E293B; }
.leave-holiday-item {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0.6rem 0.9rem;
    border-radius: 8px;
    background: #F8FAFC;
    border: 1px solid #E2E8F0;
    margin-bottom: 0.5rem;
    transition: background 0.15s;
}
.leave-holiday-item:hover { background: #EFF6FF; border-color: #DBEAFE; }
.leave-label { font-size: 0.76rem; font-weight: 700; color: #475569; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 0.35rem; display: block; }
</style>

<div class="pulse-card" style="background: #F8FAFC; border: none; box-shadow: none; padding: 0;">

    <!-- ── Leave Balance Cards ── -->
    <?php foreach ($data['balance_cards'] ?? [] as $year => $rows): $other = []; ?>
        <?php if (count($data['balance_cards']) > 1): ?><h6 class="leave-label"><?php echo (int) $year; ?> balance</h6><?php endif; ?>
        <div class="row mb-3 g-3">
            <?php foreach ($rows as $b): $left = number_format((float) $b->available_days, 1);
                if (!isset($cardStyle[$b->leave_type_name])) { $other[] = $h($b->leave_type_name) . ': ' . $left; continue; }
                [$icon, $tone] = $cardStyle[$b->leave_type_name]; ?>
            <div class="col-md-4">
                <div class="leave-balance-card <?php echo $tone; ?>">
                    <div class="leave-card-icon"><i class="fa-solid <?php echo $icon; ?>"></i></div>
                    <span class="leave-label"><?php echo $h($b->leave_type_name); ?></span>
                    <h3 class="leave-card-value"><?php echo $left; ?></h3>
                    <small class="text-secondary">of <?php echo number_format((float) $b->allocated_days + (float) $b->carried_forward_days, 1); ?> days available</small>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if ($other): ?><p class="text-secondary small"><?php echo implode(' · ', $other); ?> days available</p><?php endif; ?>
    <?php endforeach; ?>

    <!-- ── Flash Alerts ── -->
    <?php if (isset($_SESSION['leaves_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm mb-4" role="alert">
            <i class="fa-solid fa-circle-check me-2"></i><?php echo $_SESSION['leaves_success']; unset($_SESSION['leaves_success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['leaves_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm mb-4" role="alert">
            <i class="fa-solid fa-circle-exclamation me-2"></i><?php echo $_SESSION['leaves_error']; unset($_SESSION['leaves_error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- ── Apply Leave Form (Left) ── -->
        <div class="col-lg-5">
            <div class="leave-form-card">
                <div class="leave-section-header">
                    <i class="fa-solid fa-paper-plane"></i>
                    <h5>Apply for Leave</h5>
                </div>
                <form action="index.php?route=leaves/apply" method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ''; ?>">

                    <div class="mb-3">
                        <label for="leave_type" class="leave-label">Leave Type</label>
                        <select class="form-select" id="leave_type" name="leave_type" required
                                style="border-color: #CBD5E1; border-radius: 8px;">
                            <?php foreach ($data['leave_choices'] as $c): ?><option value="<?php echo $h($c['name']); ?>" data-hint="<?php echo $h($c['hint']); ?>" data-optional="<?php echo (int) $c['optional']; ?>" data-emergency="<?php echo (int) $c['emergency']; ?>" data-min="<?php echo date('Y-m-d', strtotime('-' . (int) $c['backdate'] . ' days')); ?>"><?php echo $h($c['label']); ?></option><?php endforeach; ?>
                        </select>
                        <div class="form-text" id="leave_hint" aria-live="polite"></div>
                    </div>

                    <div class="mb-3 d-none" id="optional_wrap">
                        <label for="optional_date" class="leave-label">Optional Holiday</label>
                        <select class="form-select" id="optional_date">
                            <option value="">Choose a holiday</option>
                            <?php foreach ($optionalHolidays as $d => $o): if ($d < date('Y-m-d')) { continue; } ?><option value="<?php echo $h($d); ?>"><?php echo date('D, d M Y', strtotime($d)) . ' — ' . $h($o->holiday_name) . ($o->is_tentative ? ' *' : ''); ?></option><?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row mb-3" id="dates_wrap">
                        <div class="col-6">
                            <label for="from_date" class="leave-label">From Date</label>
                            <input type="date" class="form-control" id="from_date" name="from_date"
                                   min="<?php echo date('Y-m-d'); ?>" required style="border-color: #CBD5E1; border-radius: 8px;">
                        </div>
                        <div class="col-6">
                            <label for="to_date" class="leave-label">To Date</label>
                            <input type="date" class="form-control" id="to_date" name="to_date"
                                   min="<?php echo date('Y-m-d'); ?>" required style="border-color: #CBD5E1; border-radius: 8px;">
                        </div>
                    </div>

                    <div class="mb-3 form-check d-none" id="emergency_wrap">
                        <input type="checkbox" class="form-check-input" id="is_emergency" name="is_emergency" value="1">
                        <label class="form-check-label small" for="is_emergency">This is an emergency</label>
                    </div>

                    <div class="mb-3 form-check" id="half_wrap">
                        <input type="checkbox" class="form-check-input" id="half_day" name="half_day">
                        <label class="form-check-label small" for="half_day" style="color: #475569;">Apply for Half Day</label>
                    </div>

                    <div class="mb-3">
                        <label for="reason" class="leave-label">Reason</label>
                        <textarea class="form-control" id="reason" name="reason" rows="3"
                                  placeholder="Brief explanation of your leave request..."
                                  required style="border-color: #CBD5E1; border-radius: 8px;"></textarea>
                    </div>

                    <div class="mb-4">
                        <label for="supporting_doc" class="leave-label">Supporting Document <span style="color:#94A3B8;">(Optional)</span></label>
                        <input class="form-control" type="file" id="supporting_doc" name="supporting_doc"
                               accept=".pdf,.png,.jpg,.jpeg"
                               style="border-color: #CBD5E1; border-radius: 8px;">
                        <div class="form-text mt-1" style="color:#64748B; font-size:0.78rem;">PDF, PNG, JPG accepted · Max 5 MB</div>
                    </div>

                    <button type="submit" class="btn w-100 fw-bold py-2"
                            style="background: #2563EB; color: #fff; border-radius: 10px; border: none; font-size: 0.93rem; letter-spacing: 0.2px;"
                            onmouseover="this.style.background='#1D4ED8'" onmouseout="this.style.background='#2563EB'">
                        <i class="fa-solid fa-check-circle me-2"></i>Submit Leave Application
                    </button>
                </form>
            </div>
        </div>

        <!-- ── Leave History & Holidays (Right) ── -->
        <div class="col-lg-7">
            <!-- Leave History -->
            <div class="leave-history-card mb-4">
                <div class="leave-section-header">
                    <i class="fa-solid fa-clock-rotate-left"></i>
                    <h5>My Leave History</h5>
                </div>
                <div class="table-responsive">
                    <table class="table leave-table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th>From</th>
                                <th>To</th>
                                <th>Status</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($data['requests'])): ?>
                                <tr>
                                    <td colspan="5" class="text-center py-4" style="color: #64748B;">
                                        <i class="fa-solid fa-calendar-xmark me-2" style="color:#CBD5E1;"></i>No leave requests found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($data['requests'] as $req):
                                    $statusMap = [
                                        'approved'        => ['label' => 'Approved',        'bg' => '#D1FAE5', 'color' => '#065F46'],
                                        'rejected'        => ['label' => 'Rejected',        'bg' => '#FEE2E2', 'color' => '#991B1B'],
                                        'cancelled'       => ['label' => 'Cancelled',       'bg' => '#F1F5F9', 'color' => '#475569'],
                                        'pending_hr'      => ['label' => 'Pending HR',      'bg' => '#CFFAFE', 'color' => '#155E75'],
                                        'pending_manager' => ['label' => 'Pending Manager', 'bg' => '#FEF3C7', 'color' => '#92400E'],
                                    ];
                                    $s = $statusMap[$req->status] ?? ['label' => strtoupper($req->status), 'bg' => '#EFF6FF', 'color' => '#1E40AF'];
                                ?>
                                <tr>
                                    <td style="font-weight: 600;"><?php echo htmlspecialchars($req->leave_type); ?><?php if (!empty($req->is_emergency)): ?> <span class="badge bg-warning text-dark">Emergency</span><?php endif; ?></td>
                                    <td><?php echo date('M d, Y', strtotime($req->from_date)); ?></td>
                                    <td><?php echo date('M d, Y', strtotime($req->to_date)); ?></td>
                                    <td>
                                        <span style="display:inline-block; padding: 0.28rem 0.65rem; border-radius: 20px; font-size: 0.74rem; font-weight: 700; background: <?php echo $s['bg']; ?>; color: <?php echo $s['color']; ?>;">
                                            <?php echo $s['label']; ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <?php if (in_array($req->status, ['pending_manager', 'pending_hr'], true)): ?>
                                            <form action="index.php?route=leaves/cancel/<?php echo $req->leave_request_id; ?>" method="POST" class="d-inline"
                                                  onsubmit="return confirm('Cancel this leave request?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ''; ?>">
                                                <button type="submit" class="btn btn-sm" style="border: 1px solid #EF4444; color: #EF4444; border-radius: 6px; background: transparent; font-size: 0.8rem; padding: 0.25rem 0.65rem;"
                                                        onmouseover="this.style.background='#FEE2E2'" onmouseout="this.style.background='transparent'">
                                                    <i class="fa-solid fa-ban me-1"></i>Cancel
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span style="color: #CBD5E1;">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Leave Transactions & Audit Ledger -->
            <div class="leave-history-card mb-4">
                <div class="leave-section-header">
                    <i class="fa-solid fa-list-check"></i>
                    <h5>Leave Ledger &amp; Balance Transaction History</h5>
                </div>
                <div class="table-responsive">
                    <table class="table leave-table align-middle">
                        <thead>
                            <tr>
                                <th>Date &amp; Time</th>
                                <th>Leave Type</th>
                                <th>Transaction Type</th>
                                <th>Days</th>
                                <th>Remarks &amp; References</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($data['transactions'])): ?>
                                <tr>
                                    <td colspan="5" class="text-center py-3" style="color: #64748B;">No transactions recorded.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($data['transactions'] as $tx): ?>
                                    <tr>
                                        <td><?php echo formatToLocalTime($tx->created_at, 'M d, Y H:i'); ?></td>
                                        <td class="fw-bold"><?php echo htmlspecialchars($tx->leave_type_name); ?></td>
                                        <td>
                                            <?php 
                                                $badgeClass = match($tx->transaction_type) {
                                                    'Consumption'        => 'bg-danger text-white',
                                                    'Pending Hold'       => 'bg-warning text-dark',
                                                    'Pending Release'    => 'bg-info text-dark',
                                                    'Accrual'            => 'bg-success text-white',
                                                    'Manual Adjustment' => 'bg-primary text-white',
                                                    default              => 'bg-secondary text-white'
                                                };
                                            ?>
                                            <span class="badge <?php echo $badgeClass; ?>"><?php echo htmlspecialchars($tx->transaction_type); ?></span>
                                        </td>
                                        <td class="fw-bold"><?php echo number_format($tx->days, 1); ?>d</td>
                                        <td class="small text-muted">
                                            <?php echo htmlspecialchars($tx->remarks ?? ''); ?>
                                            <?php if ($tx->reference_leave_request_id): ?>
                                                <span class="badge bg-light text-dark border ms-1">Req #<?php echo $tx->reference_leave_request_id; ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Holiday List -->
            <div class="leave-holiday-card">
                <div class="leave-section-header">
                    <i class="fa-solid fa-umbrella-beach"></i>
                    <h5>Fixed Holidays (<?php echo implode(' and ', Leave::holidayYears()); ?>)</h5>
                </div>
                <div class="row g-0">
                    <?php if (empty($data['holidays'])): ?>
                        <p style="color: #64748B; font-size: 0.88rem;">No holidays found for this year.</p>
                    <?php else: ?>
                        <?php foreach ($data['holidays'] as $hol): ?>
                            <div class="col-md-6 pe-md-2 mb-2">
                                <div class="leave-holiday-item">
                                    <span style="color: #1E293B; font-size: 0.85rem; font-weight: 600;">
                                        <?php echo $h($hol->holiday_name); ?><?php if (!empty($hol->is_tentative)): ?><span title="<?php echo $h($holidayNote); ?>"> *</span><?php endif; ?>
                                    </span>
                                    <span style="color: #64748B; font-size: 0.78rem; white-space: nowrap; margin-left: 0.5rem;">
                                        <?php echo date('D, M d, Y', strtotime($hol->holiday_date)); ?>
                                    </span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <?php if ($optionalHolidays): ?>
                <div class="leave-section-header mt-3">
                    <i class="fa-solid fa-star"></i>
                    <h5>Optional Holidays (choose from this list)</h5>
                </div>
                <div class="row g-0">
                    <?php foreach ($optionalHolidays as $d => $o): ?>
                        <div class="col-md-6 pe-md-2 mb-2">
                            <div class="leave-holiday-item">
                                <span class="small fw-semibold"><?php echo $h($o->holiday_name) . ($o->is_tentative ? ' *' : ''); ?></span>
                                <span class="small text-secondary text-nowrap ms-2"><?php echo date('D, M d, Y', strtotime($d)); ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if (array_filter([...($data['holidays'] ?? []), ...array_values($optionalHolidays)], fn($x) => !empty($x->is_tentative))): ?><p class="small text-secondary mb-0">* <?php echo $h($holidayNote); ?></p><?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    // Shows only the fields a leave type uses. The server checks every rule again.
    const el = id => document.getElementById(id);
    const type = el('leave_type'), pick = el('optional_date'), from = el('from_date'), to = el('to_date');
    function copyDate() { from.value = to.value = pick.value; }
    function sync() {
        const o = type.selectedOptions[0];
        if (!o) { return; }
        const optional = o.dataset.optional === '1', emergency = o.dataset.emergency === '1';
        el('leave_hint').textContent = o.dataset.hint;
        el('optional_wrap').classList.toggle('d-none', !optional);
        el('dates_wrap').classList.toggle('d-none', optional);
        el('half_wrap').classList.toggle('d-none', optional);
        el('emergency_wrap').classList.toggle('d-none', !emergency);
        pick.required = optional;
        from.required = to.required = !optional; // a hidden required field would block the form silently
        from.min = to.min = optional ? '' : o.dataset.min;
        if (optional) { el('half_day').checked = false; copyDate(); }
        if (!emergency) { el('is_emergency').checked = false; }
    }
    type.addEventListener('change', function () { from.value = to.value = ''; pick.value = ''; sync(); });
    pick.addEventListener('change', copyDate);
    sync();
})();
</script>
