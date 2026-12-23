<?php
/**
 * Attendance, shift, deduction and leave policy rules (offline, no database).
 * The full workflow against a database is in bin/test_attendance_e2e.php.
 */
declare(strict_types=1);
define('APPROOT', dirname(__DIR__) . '/app');
class Model { public function __construct() {} }
require_once APPROOT . '/services/ShiftService.php';
require_once APPROOT . '/services/RosterMap.php';
require_once APPROOT . '/services/AttendanceReportService.php';
require_once APPROOT . '/services/TableExportService.php';
require_once APPROOT . '/models/LeavePolicy.php';

$passed = $failed = 0;
function am_eq($got, $want, string $label): void {
    global $passed, $failed;
    if ($got === $want) { $passed++; return; }
    $failed++;
    echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$shift = ['shift_id' => 1, 'name' => 'General', 'shift_start' => '09:00', 'shift_end' => '18:00', 'grace_minutes' => 10, 'break_minutes' => 60,
    'min_work_minutes' => 540, 'max_work_minutes' => 660, 'halfday_minutes' => 240, 'week_off_days' => null, 'department' => null, 'team_id' => null, 'active' => 1];
$P = ShiftService::DEFAULT_POLICY;
$day = fn($in, $out, $policy = null, $off = false, $s = null, $brk = 60) => ShiftService::evaluateDay($s ?? $shift, '2026-12-01', "2026-12-01 {$in}:00", $out ? (str_contains($out, ' ') ? "{$out}:00" : "2026-12-01 {$out}:00") : null, $brk, $policy ?? $P, $off);

// Working hours: the four examples in the specification, and a short day
foreach ([['18:00', 540, 0], ['19:00', 600, 0], ['20:00', 660, 0], ['21:00', 720, 60]] as [$out, $elapsed, $ot]) {
    am_eq($day('09:00', $out)['elapsed_minutes'], $elapsed, "9:00-{$out} elapsed");
    am_eq($day('09:00', $out)['overtime_minutes'], $ot, "9:00-{$out} overtime");
}
am_eq($day('09:00', '17:00')['short_minutes'], 60, 'under 9 hours is short');
am_eq($day('09:00', '17:00')['status'], 'present', 'short day stays present by default');
am_eq($day('09:00', '17:00', ['short_hours_action' => 'half_day'] + $P)['status'], 'half_day', 'short day can be a half day');
am_eq($day('09:00', '21:00', ['ot_basis' => 'net'] + $P)['overtime_minutes'], 0, 'OT can exclude breaks');
// Late and early
am_eq($day('09:10', null)['is_late'], false, 'inside grace');
am_eq($day('09:11', null)['late_minutes'], 11, 'after grace, minutes counted from shift start');
am_eq($day('10:00', '14:00', null, true)['is_late'], false, 'never late on a day off');
am_eq($day('09:00', '16:30')['early_minutes'], 90, 'early logout minutes');
$night = ['shift_start' => '22:00', 'shift_end' => '07:00'] + $shift;
am_eq($day('22:00', '2026-12-02 07:00', null, false, $night)['is_early'], false, 'overnight shift ends next day');
am_eq($day('22:00', '2026-12-02 06:00', null, false, $night)['early_minutes'], 60, 'overnight early logout');
// Late tiers: totals, never summed
foreach ([0 => 0.0, 1 => 0.0, 2 => 0.5, 3 => 0.5, 4 => 1.0, 5 => 1.0] as $n => $d) { am_eq(ShiftService::lateDeduction($n, $P['late_tiers']), $d, "{$n} late logins"); }
// Early allowance
$ev = fn(int $m, bool $ok = false) => ['minutes' => $m, 'approved' => $ok];
am_eq(ShiftService::earlyDeduction([$ev(60)], $P), 0.0, 'first early logout is free');
am_eq(ShiftService::earlyDeduction([$ev(121)], $P), 0.5, 'over two hours is charged');
am_eq(ShiftService::earlyDeduction([$ev(60), $ev(60)], $P), 0.5, 'second early logout is charged');
am_eq(ShiftService::earlyDeduction([$ev(60), $ev(60, true)], $P), 0.0, 'approved one is never charged');
// Leave first, then LOP
am_eq(ShiftService::allocate(1.0, ['Casual Leave' => 0.5, 'Earned Leave' => 0], ['Casual Leave', 'Earned Leave']), ['leave' => ['Casual Leave' => 0.5], 'lop' => 0.5], 'leave then LOP');
am_eq(ShiftService::allocate(0.5, [], ['Casual Leave']), ['leave' => [], 'lop' => 0.5], 'no balance is all LOP');
am_eq(ShiftService::normalizePolicy('{"late_tiers":[{"count":-1,"days":9}],"effective_from":"bad"}')['late_tiers'], [], 'invalid policy values dropped');

// Roster precedence. 2026-12-05 is a Saturday.
$row = fn(array $a) => (object) $a;
$map = new RosterMap([1 => $shift, 2 => ['shift_id' => 2, 'name' => 'Night', 'week_off_days' => [7]] + $shift, 3 => ['shift_id' => 3, 'team_id' => 9] + $shift], [
    'org_shift' => $shift, 'org_off' => [6, 7], 'holidays' => ['2026-12-25' => 'Christmas'], 'users' => [$row(['user_id' => 1, 'team_id' => 9, 'department' => null])],
    'assignments' => [$row(['user_id' => 1, 'assignment_id' => 1, 'shift_id' => 1, 'effective_from' => '2026-12-01', 'effective_to' => null]),
                      $row(['user_id' => 1, 'assignment_id' => 2, 'shift_id' => 2, 'effective_from' => '2026-12-05', 'effective_to' => '2026-12-06'])],
    'week_offs' => [$row(['user_id' => 2, 'week_off_id' => 1, 'days' => '3', 'effective_from' => '2026-12-01', 'effective_to' => null])],
    'overrides' => [$row(['user_id' => 3, 'work_date' => '2026-12-25', 'day_type' => 'working'])],
]);
am_eq($map->shift(1, '2026-11-30')['shift_id'], 3, 'team shift before any assignment');
am_eq($map->shift(1, '2026-12-04')['shift_id'], 1, 'assignment beats team shift');
am_eq($map->shift(1, '2026-12-05')['shift_id'], 2, 'newest assignment wins');
am_eq($map->off(1, '2026-12-05'), null, 'shift week-off replaces the default');
am_eq($map->off(2, '2026-12-05'), null, 'employee week-off replaces the default');
am_eq($map->off(2, '2026-12-02'), 'week_off', 'employee week-off applies');
am_eq($map->off(2, '2026-12-25'), 'holiday', 'holiday');
am_eq($map->off(3, '2026-12-25'), null, 'single-day override beats a holiday');

// Deductions reach the LOP that payroll reads
$sum = AttendanceReportService::summarize([$row(['user_id' => 1])], [$row(['user_id' => 1, 'work_date' => '2026-12-01', 'status' => 'lop', 'is_manual' => 1])], [], [], [], '2026-12-01', '2026-12-01', '2026-12-02', [], [1 => ['leave' => 0.5, 'lop' => 0.5]]);
am_eq($sum[1]['lop_days'], 1.5, 'LOP day plus deduction LOP');

// Automatic credit periods
$type = $row(['credit_mode' => 'monthly', 'credit_from' => '2026-02-01', 'credit_day' => 5, 'annual_entitlement' => 12, 'monthly_entitlement' => 0]);
am_eq(array_keys(LeavePolicy::duePeriods($type, '2026-04-04')), ['2026-M2', '2026-M3'], 'monthly credits: from the start date, only once due');
$type->credit_mode = 'quarterly'; $type->credit_from = '2026-01-01';
am_eq(LeavePolicy::duePeriods($type, '2026-04-05')['2026-Q2']['days'], 3.0, 'quarterly credit is a quarter of the year');
$elig = $row(['applicable_categories' => 'Full-time', 'min_service_months' => 6]);
am_eq(LeavePolicy::eligible($elig, $row(['employment_type' => 'Full-time', 'joined' => '2026-01-01']), '2026-06-30'), false, 'service too short');
am_eq(LeavePolicy::eligible($elig, $row(['employment_type' => 'Full-time', 'joined' => '2026-01-01']), '2026-07-01'), true, 'service reached');
am_eq(LeavePolicy::eligible($elig, $row(['employment_type' => 'Intern', 'joined' => '2020-01-01']), '2026-07-01'), false, 'category excluded');

// Exports
$csv = TableExportService::csv(['Name'], [['=HYPERLINK("x")'], ['-5']]);
am_eq(str_contains($csv, "'=HYPERLINK") && str_contains($csv, "\n-5"), true, 'CSV formulas neutralised, numbers kept');
$pdf = TableExportService::pdf('Muster (test)', ['A', 'B'], array_fill(0, 80, ['x', 'y']), [10, 10]);
am_eq(str_starts_with($pdf, '%PDF-1.4') && str_contains($pdf, '/Count 3'), true, 'PDF paginates');
preg_match('/startxref\n(\d+)/', $pdf, $m);
am_eq(substr($pdf, (int) $m[1], 4), 'xref', 'PDF cross-reference offset is right');
am_eq(str_starts_with(AttendanceExcelService::buildTable('T', ['A'], [['P']], [5], ['P' => 9]), 'PK'), true, 'Excel package');

// Every new state-changing action checks a permission
foreach (['Roster' => ['saveShift', 'assign', 'weekOff', 'setDay', 'saveHoliday', 'deleteHoliday', 'copyPreviousMonth'], 'Attendance' => ['correct', 'decideOvertime', 'policy', 'exportCalendarTemplate'], 'Regularization' => ['decide']] as $c => $methods) {
    $src = file_get_contents(APPROOT . "/controllers/{$c}Controller.php");
    foreach ($methods as $fn) { am_eq((bool) preg_match("/function {$fn}\(.*?\n    }/s", $src, $m) && str_contains($m[0], 'requireAccess('), true, "{$c}::{$fn} checks access"); }
}

// Bulk upload access & strict system-option validation + XLSX round-trip parsing
$attSrc = file_get_contents(APPROOT . '/controllers/AttendanceController.php');
am_eq(str_contains($attSrc, 'bulkUploadCalendar') && str_contains($attSrc, "AttendanceAccess::can('attendance_muster.correct')"), true, 'Attendance::bulkUploadCalendar checks access');
am_eq(str_contains($attSrc, '$ownOnly = ($scope === [] || $scope === [$me]);'), true, 'Calendar scopes employee ownOnly vs manager team');

require_once APPROOT . '/core/Controller.php';
require_once APPROOT . '/controllers/AttendanceController.php';
$xlsxBytes = AttendanceExcelService::buildTable('Test', ['Emp ID', 'Employee Name', 'Date (YYYY-MM-DD)', 'Status Code', 'Shift Name'], [['EMP01', 'Alice', '2026-12-22', 'P', 'General']], [12, 20, 14, 12, 16]);
$tmpXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'raptor_test_cal_' . getmypid() . '.xlsx';
file_put_contents($tmpXlsx, $xlsxBytes);
$refParse = new ReflectionMethod(AttendanceController::class, 'parseXlsxRows');
$refParse->setAccessible(true);
$refCtrl = (new ReflectionClass(AttendanceController::class))->newInstanceWithoutConstructor();
$parsed = $refParse->invoke($refCtrl, $tmpXlsx);
@unlink($tmpXlsx);
am_eq(is_array($parsed) && count($parsed) >= 3 && ($parsed[2][0] ?? '') === 'EMP01' && ($parsed[2][3] ?? '') === 'P', true, 'XLSX bulk upload parser reads generated template');

// UI removals & Calendar additions
am_eq(!str_contains(file_get_contents(APPROOT . '/views/attendance/policy.php'), 'When deductions apply'), true, 'Policy UI hides When deductions apply');
am_eq(!str_contains(file_get_contents(APPROOT . '/views/attendance/_hr_tabs.php'), 'Attendance Approvals'), true, 'HR tabs hide Attendance Approvals');
am_eq(!str_contains(file_get_contents(APPROOT . '/views/roster/index.php'), "'weekoffs' => 'Week-offs'"), true, 'Roster tabs hide Change week-offs');
$calSrc = file_get_contents(APPROOT . '/views/attendance/calendar.php');
am_eq(str_contains($calSrc, 'Take from Previous Month Roster') && str_contains($calSrc, 'Bulk Upload (Excel)') && str_contains($calSrc, 'Allowed System Options Only'), true, 'Calendar view includes roster copy and strict bulk upload');

echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed ? 1 : 0);
