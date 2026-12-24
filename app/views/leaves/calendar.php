<?php include __DIR__ . '/_hr_tabs.php'; ?>
<div class="pulse-card">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h4 class="text-white mb-0"><i class="fa-solid fa-calendar-check text-primary me-2"></i>Holiday & Leave Calendar</h4>
        <a href="index.php?route=leaves/index" class="btn btn-outline-primary btn-sm px-3" style="border-radius: 8px;">
            <i class="fa-solid fa-arrow-left me-1"></i>Back to Leaves
        </a>
    </div>

    <div class="row">
        <!-- Leaves Calendar (Left Column) -->
        <div class="col-lg-8 mb-4">
            <div class="card border-0 shadow-sm p-4" style="background: var(--panel-dark); border: 1px solid var(--border-color) !important; border-radius: 16px;">
                <h5 class="fw-bold text-white mb-3"><i class="fa-solid fa-plane-departure text-primary me-2"></i>Approved Leaves List</h5>
                <div class="table-responsive">
                    <table class="table table-dark table-hover align-middle border-secondary mb-0" id="approved-leaves-table">
                        <thead>
                            <tr class="text-secondary small">
                                <th>Employee</th>
                                <th>Leave Type</th>
                                <th>From</th>
                                <th>To</th>
                                <th>Duration</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($data['leaves'])): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-secondary py-3">No approved leaves scheduled.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($data['leaves'] as $l): ?>
                                    <?php 
                                        $days = $l->working_days ?? ($l->half_day ? 0.5 : (int)round((strtotime($l->to_date) - strtotime($l->from_date)) / 86400) + 1);
                                        $days = (float)$days == (int)$days ? (int)$days : (float)$days;
                                    ?>
                                    <tr class="small" style="border-bottom: 1px solid var(--border-color);">
                                        <td class="text-white fw-bold"><?php echo htmlspecialchars($l->employee_name); ?></td>
                                        <td>
                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                                                <?php echo htmlspecialchars($l->leave_type); ?>
                                            </span>
                                        </td>
                                        <td class="text-secondary"><?php echo htmlspecialchars($l->from_date); ?></td>
                                        <td class="text-secondary"><?php echo htmlspecialchars($l->to_date); ?></td>
                                        <td class="text-white fw-bold"><?php echo $days; ?> Days</td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Holiday List (Right Column) -->
        <div class="col-lg-4 mb-4">
            <div class="card border-0 shadow-sm p-4" style="background: var(--panel-dark); border: 1px solid var(--border-color) !important; border-radius: 16px;">
                <h5 class="fw-bold text-white mb-3"><i class="fa-solid fa-holly-berry text-warning me-2"></i>Upcoming Holidays</h5>
                <div class="d-flex flex-column gap-3">
                    <?php if (empty($data['holidays'])): ?>
                        <div class="text-center text-secondary py-3">No holidays listed.</div>
                    <?php else: ?>
                        <?php foreach ($data['holidays'] as $h): ?>
                            <?php 
                                $isPast = strtotime($h->holiday_date) < time();
                                $badgeStyle = $isPast ? 'background: var(--surface-soft); border: 1px solid var(--border-color); color: var(--text-secondary);' : 'background: #FEF3C7; border: 1px solid #FDE047; color: #92400E;';
                            ?>
                            <div class="p-3 rounded d-flex justify-content-between align-items-center" style="<?php echo $badgeStyle; ?> border-radius: 12px !important;">
                                <div>
                                    <h6 class="fw-bold mb-0 small" style="color: inherit;"><?php echo htmlspecialchars($h->holiday_name); ?><?php echo !empty($h->is_tentative) ? ' *' : ''; ?></h6>
                                    <small style="opacity: 0.85;"><?php echo date('l', strtotime($h->holiday_date)); ?></small>
                                </div>
                                <span class="fw-bold small" style="color: inherit;"><?php echo date('M d, Y', strtotime($h->holiday_date)); ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <?php if (!empty($data['optional_holidays'])): ?>
                <h5 class="fw-bold text-white mt-4 mb-3"><i class="fa-solid fa-star text-warning me-2"></i>Optional Holidays</h5>
                <ul class="list-unstyled small mb-0">
                    <?php foreach ($data['optional_holidays'] as $d => $o): ?>
                        <li class="d-flex justify-content-between gap-2 text-secondary py-1"><span><?php echo htmlspecialchars($o->holiday_name) . ($o->is_tentative ? ' *' : ''); ?></span><span class="text-nowrap"><?php echo date('D, M d, Y', strtotime($d)); ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
                <p class="small text-secondary mt-3 mb-0">* Depends on the sighting of the moon and may change.</p>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    if ($('#approved-leaves-table tbody tr').length > 1 || !$('#approved-leaves-table tbody tr td').hasClass('text-center')) {
        $('#approved-leaves-table').DataTable({
            "pageLength": 10,
            "lengthChange": false,
            "info": false,
            "searching": true,
            "language": {
                "search": "Filter Leaves:"
            }
        });
    }
});
</script>
