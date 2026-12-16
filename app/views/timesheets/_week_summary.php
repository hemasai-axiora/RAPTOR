<?php
/**
 * Shared 7-day summary strip.
 * Expects: $week_dates, $entries, $attendance, $holidays, $leave_days
 */
$tsDayTotals = array_fill_keys($week_dates, 0);
foreach ($entries as $tsE) {
    if (isset($tsDayTotals[$tsE->work_date])) {
        $tsDayTotals[$tsE->work_date] += (int) $tsE->minutes;
    }
}
$tsToday = date('Y-m-d');
?>
<div class="ts-days">
    <?php foreach ($week_dates as $tsD): ?>
        <?php
            $tsDow     = (int) date('N', strtotime($tsD));
            $tsHoliday = $holidays[$tsD] ?? null;
            $tsLeave   = $leave_days[$tsD] ?? null;
            $tsOff     = $tsDow >= 6 || $tsHoliday || $tsLeave;
            $tsClocked = $attendance[$tsD] ?? null;
            $tsLogged  = $tsDayTotals[$tsD];
            // Flag days where logged work differs from clocked attendance by more than an hour.
            $tsMismatch = $tsClocked !== null && $tsClocked > 0 && abs($tsClocked - $tsLogged) > 60;
        ?>
        <div class="ts-day <?php echo $tsD === $tsToday ? 'ts-day-today' : ''; ?> <?php echo $tsOff ? 'ts-day-off' : ''; ?>">
            <div class="ts-day-name"><?php echo date('D', strtotime($tsD)); ?> · <?php echo date('M d', strtotime($tsD)); ?></div>
            <div class="ts-day-total"><?php echo TimesheetService::formatMinutes($tsLogged); ?></div>
            <div class="ts-day-meta">
                Clocked: <?php echo $tsClocked !== null ? TimesheetService::formatMinutes($tsClocked) : '—'; ?>
            </div>
            <?php if ($tsHoliday): ?>
                <span class="ts-tag ts-tag-holiday" title="Holiday"><i class="fa-solid fa-umbrella-beach me-1"></i><?php echo htmlspecialchars($tsHoliday); ?></span>
            <?php endif; ?>
            <?php if ($tsLeave): ?>
                <span class="ts-tag ts-tag-leave" title="Approved leave"><i class="fa-solid fa-plane-departure me-1"></i><?php echo htmlspecialchars($tsLeave); ?></span>
            <?php endif; ?>
            <?php if ($tsMismatch): ?>
                <span class="ts-tag ts-tag-diff" title="Logged hours differ from attendance by more than 1 hour">≠ attendance</span>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
