<?php
/**
 * Leave & Attendance bug-fix regression tests (offline, no database).
 *  - Company holiday table can replace the statutory list in working-day counts
 *  - Statutory list covers every year a range spans
 *  - Comp-Off balance checks; unknown leave types are rejected (no silent Casual fallback)
 *  - Approval scope guard exists on both approve and reject
 *  - No code still references the dropped attendance.approval_status column
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/services/LeaveService.php';

$passed = 0;
$failed = 0;
function lf_assert(bool $cond, string $label, int &$passed, int &$failed): void {
    if ($cond) { $passed++; } else { $failed++; echo "  [FAIL] {$label}\n"; }
}

echo "=================================================================\n";
echo "   LEAVE & ATTENDANCE FIX REGRESSION TESTS                        \n";
echo "=================================================================\n\n";

echo "[TEST 1] Working-day counts use the company holiday calendar\n";
// Mon 2026-03-09 → Fri 2026-03-13; company holiday on Wed 11th.
lf_assert(LeaveService::calculateBusinessDays('2026-03-09', '2026-03-13', false, ['2026-03-11' => 'Company Day'], false) === 4.0,
    'company holiday excluded', $passed, $failed);
// Holi (2026-03-14 statutory) is a Saturday anyway; use Labour Day Fri 2026-05-01 which is statutory but not in company list.
lf_assert(LeaveService::calculateBusinessDays('2026-04-27', '2026-05-01', false, ['2026-04-28' => 'Company Day'], false) === 4.0,
    'statutory day NOT excluded when company calendar is authoritative', $passed, $failed);
lf_assert(LeaveService::calculateBusinessDays('2026-04-27', '2026-05-01', false) === 4.0,
    'default behaviour still excludes statutory Labour Day', $passed, $failed);
// Fri 2026-12-25 (Christmas) → Fri 2027-01-01 (New Year): Dec 28-31 = 4 working days.
lf_assert(LeaveService::calculateBusinessDays('2026-12-25', '2027-01-01', false) === 4.0,
    'statutory list applied across year boundary', $passed, $failed);
// Fri→Mon spans counted as working days only (the old calendar-day maths gave 4).
lf_assert(LeaveService::calculateBusinessDays('2026-02-06', '2026-02-09', false, [], false) === 2.0,
    'Fri–Mon request is 2 working days, not 4 calendar days', $passed, $failed);

echo "[TEST 2] Balance checks\n";
$bal = (object) ['sick_leave' => 2.0, 'casual_leave' => 5.0, 'earned_leave' => 1.0, 'comp_off' => 1.5];
lf_assert(LeaveService::checkLeaveBalance($bal, 'Comp-Off', 1.0)['allowed'] === true, 'Comp-Off within balance allowed', $passed, $failed);
lf_assert(LeaveService::checkLeaveBalance($bal, 'Comp-Off', 2.0)['allowed'] === false, 'Comp-Off over balance rejected', $passed, $failed);
$unknown = LeaveService::checkLeaveBalance($bal, 'Vacation Bonus', 1.0);
lf_assert($unknown['allowed'] === false && strpos((string) $unknown['error'], 'Unknown') !== false, 'unknown type rejected, not drawn from Casual', $passed, $failed);
lf_assert(LeaveService::checkLeaveBalance($bal, 'Sick Leave', 3.0)['allowed'] === false, 'sick over balance rejected', $passed, $failed);

echo "[TEST 3] Source guards\n";
$ctrl = file_get_contents(__DIR__ . '/../app/controllers/LeavesController.php');
lf_assert(substr_count($ctrl, '$this->approvalScopeError(') >= 2, 'approve and reject both call approvalScopeError', $passed, $failed);
lf_assert(strpos($ctrl, '86400') === false, 'no calendar-day maths left in LeavesController', $passed, $failed);
lf_assert(strpos($ctrl, 'getAvailableBalances') !== false, 'apply checks the detailed ledger balance', $passed, $failed);
foreach (['AttendanceController.php', 'HrmsController.php'] as $f) {
    $src = file_get_contents(__DIR__ . '/../app/controllers/' . $f);
    lf_assert(strpos($src, 'approval_status') === false, "{$f} no longer references dropped approval_status column", $passed, $failed);
}

echo "\n=================================================================\n";
echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "=================================================================\n";
exit($failed > 0 ? 1 : 0);
