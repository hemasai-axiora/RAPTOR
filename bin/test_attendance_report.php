<?php
/**
 * Attendance Report regression tests (offline, no database).
 *  - Working days skip weekly offs, holidays and days before joining
 *  - Present / half day / absent / paid leave / unpaid (LOP) leave / unmarked counting
 *  - Approved leave overrides a wrongly auto-marked absent on the same day
 *  - Late, early logout, missed logout, average in/out, worked minutes
 *  - Team roll-up totals
 *  - Excel export: 3 sheets, valid XML, KPI/team-colour/title bug fixes
 *  - Source guards: auto-absent skips weekly offs, joining date, uses bound params
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/services/AttendanceReportService.php';
require_once __DIR__ . '/../app/services/AttendanceExcelService.php';

$passed = 0;
$failed = 0;
function ar_assert(bool $cond, string $label, int &$passed, int &$failed): void {
    if ($cond) { $passed++; } else { $failed++; echo "  [FAIL] {$label}\n"; }
}
function ar_row(int $uid, string $date, string $status, ?string $in = null, ?string $out = null, int $mins = 0, int $late = 0, int $early = 0): object {
    return (object) ['user_id' => $uid, 'work_date' => $date, 'status' => $status,
        'login_at' => $in ? "$date $in" : null, 'logout_at' => $out ? "$date $out" : null,
        'worked_minutes' => $mins, 'is_late' => $late, 'is_early_logout' => $early,
        'break_minutes' => 0, 'geofence_ok' => null, 'attendance_status' => 'Approved',
        'employee_name' => "User $uid", 'team_name' => $uid === 1 ? 'IT Team' : 'Digital Marketing'];
}

echo "=================================================================\n";
echo "   ATTENDANCE REPORT REGRESSION TESTS                             \n";
echo "=================================================================\n\n";

// Dec 2026: 1 Tue … 4 Fri (holiday), 5 Sat, 6 Sun, 7 Mon … 11 Fri (= "today").
$from = '2026-12-01'; $to = '2026-12-11'; $today = '2026-12-11';
$users = [
    (object) ['user_id' => 1, 'employee_name' => 'Asha', 'employee_code' => 'E001', 'team_id' => 10, 'team_name' => 'IT Team', 'date_of_joining' => '2025-01-01'],
    (object) ['user_id' => 2, 'employee_name' => 'Ravi', 'employee_code' => 'E002', 'team_id' => 20, 'team_name' => 'Digital Marketing', 'date_of_joining' => '2026-12-08'],
];
$attendance = [
    ar_row(1, '2026-12-01', 'present', '09:50:00', '18:30:00', 520, 1, 0),
    ar_row(1, '2026-12-02', 'half_day', '09:30:00', '13:30:00', 240, 0, 1),
    ar_row(1, '2026-12-03', 'absent'),
    ar_row(1, '2026-12-05', 'present', '10:00:00', '14:00:00', 240),   // worked a Saturday
    ar_row(1, '2026-12-07', 'absent'),                                   // auto-absent, but on approved leave
    ar_row(1, '2026-12-10', 'wfh', '09:10:00', '18:10:00', 540),
    ar_row(2, '2026-12-08', 'present', '09:20:00', '18:20:00', 540),
    ar_row(2, '2026-12-09', 'present', '09:40:00', null, 0),             // never logged out
];
$leaves = [
    (object) ['user_id' => 1, 'leave_type' => 'Casual Leave', 'from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'half_day' => 0],
    (object) ['user_id' => 1, 'leave_type' => 'Unpaid Leave', 'from_date' => '2026-12-09', 'to_date' => '2026-12-09', 'half_day' => 0],
];
$holidays = ['2026-12-04'];
$sum = AttendanceReportService::summarize($users, $attendance, $leaves, $holidays, [6, 7], $from, $to, $today);
$a = $sum[1];
$b = $sum[2];

echo "[TEST 1] Working days\n";
ar_assert($a['working_days'] === 8, 'weekly offs + holiday excluded (8 working days), got ' . $a['working_days'], $passed, $failed);
ar_assert($b['working_days'] === 4, 'days before joining excluded (4 working days), got ' . $b['working_days'], $passed, $failed);
ar_assert(AttendanceReportService::workingDates($from, $to, $holidays, [6, 7]) === ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'], 'workingDates list', $passed, $failed);
ar_assert(AttendanceReportService::parseWeeklyOff('7') === [7] && AttendanceReportService::parseWeeklyOff('') === [6, 7] && AttendanceReportService::parseWeeklyOff('x,9') === [6, 7], 'weekly_off parsing + default', $passed, $failed);

echo "[TEST 2] Present, leave and LOP\n";
ar_assert($a['present_days'] === 2.5, 'present = 1 + 0.5 (half) + 1 (wfh), got ' . $a['present_days'], $passed, $failed);
ar_assert($a['wfh_days'] === 1 && $a['half_days'] === 1, 'wfh and half-day counts', $passed, $failed);
ar_assert($a['absent_days'] === 1, 'auto-absent on approved leave day is not counted as absent, got ' . $a['absent_days'], $passed, $failed);
ar_assert($a['paid_leave_days'] === 2.0, 'casual leave = 2 paid days, got ' . $a['paid_leave_days'], $passed, $failed);
ar_assert($a['unpaid_leave_days'] === 1.0, 'unpaid leave = 1 day', $passed, $failed);
ar_assert($a['lop_days'] === 2.5, 'LOP = absent 1 + half 0.5 + unpaid 1 = 2.5, got ' . $a['lop_days'], $passed, $failed);
ar_assert(($a['leave_by_type']['Casual Leave'] ?? 0) == 2 && ($a['leave_by_type']['Unpaid Leave'] ?? 0) == 1, 'leave breakdown by type', $passed, $failed);
ar_assert($a['unmarked_days'] === 1, 'today with no login is unmarked, not absent', $passed, $failed);
ar_assert($a['attendance_percent'] === 56.3, 'attendance % = (2.5 + 2) / 8, got ' . $a['attendance_percent'], $passed, $failed);

echo "[TEST 3] Login / logout stats\n";
ar_assert($a['late_count'] === 1 && $a['early_logout_count'] === 1, 'late + early logout counts', $passed, $failed);
ar_assert($a['worked_minutes'] === 520 + 240 + 240 + 540, 'worked minutes include the Saturday shift', $passed, $failed);
ar_assert($a['avg_login'] === '09:37', 'average login time, got ' . var_export($a['avg_login'], true), $passed, $failed);
ar_assert($b['missed_logout_count'] === 1 && $b['avg_logout'] === '18:20', 'missed logout counted, avg logout ignores it', $passed, $failed);
ar_assert($b['present_days'] === 2.0 && $b['unmarked_days'] === 2 && $b['lop_days'] === 0.0, 'new joiner: 2 present, 2 unmarked, no LOP', $passed, $failed);

echo "[TEST 4] Half-day leave\n";
$half = AttendanceReportService::summarize(
    [(object) ['user_id' => 3, 'employee_name' => 'X', 'team_name' => '', 'date_of_joining' => null]],
    [ar_row(3, '2026-12-01', 'half_day', '09:30:00', '13:30:00', 240)],
    [(object) ['user_id' => 3, 'leave_type' => 'Sick Leave', 'from_date' => '2026-12-01', 'to_date' => '2026-12-01', 'half_day' => 1],
     (object) ['user_id' => 3, 'leave_type' => 'Casual Leave', 'from_date' => '2026-12-02', 'to_date' => '2026-12-02', 'half_day' => 1]],
    [], [6, 7], '2026-12-01', '2026-12-02', '2026-12-11'
)[3];
ar_assert($half['present_days'] === 0.5 && $half['paid_leave_days'] === 1.0, 'half day worked + half-day leaves = 0.5 present, 1 paid leave', $passed, $failed);
ar_assert($half['lop_days'] === 0.5, 'half-day leave with no login → other half is LOP, got ' . $half['lop_days'], $passed, $failed);

echo "[TEST 5] Team roll-up\n";
$teams = AttendanceReportService::teamRollup($sum);
ar_assert(array_keys($teams) === ['Digital Marketing', 'IT Team'], 'teams sorted by name', $passed, $failed);
ar_assert($teams['IT Team']['members'] === 1 && $teams['IT Team']['lop_days'] === 2.5, 'IT Team totals', $passed, $failed);
$teams2 = AttendanceReportService::teamRollup($sum + [3 => $half]);
ar_assert(array_key_last($teams2) === 'No Team', 'employees without a team grouped last under "No Team"', $passed, $failed);

echo "[TEST 6] Excel workbook\n";
$notChecked = [(object) ['employee_name' => 'Ravi', 'team_name' => 'Digital Marketing']];
$xlsx = AttendanceExcelService::buildWorkbook($from, $to, $attendance, $notChecked, $sum, $teams);
ar_assert(substr($xlsx, 0, 2) === 'PK', 'xlsx is a zip package', $passed, $failed);
foreach (['xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml', 'Employee Summary', 'Team Summary', 'rId4'] as $needle) {
    ar_assert(strpos($xlsx, $needle) !== false, "package contains {$needle}", $passed, $failed);
}
ar_assert(strpos($xlsx, 'Attendance 01-Dec to 11-Dec') !== false, 'range sheet title uses the To date (not today)', $passed, $failed);
ar_assert(strpos($xlsx, 'Present: 6') !== false, 'Present KPI excludes the 2 absent rows (6 of 8 rows), cached value', $passed, $failed);
if (class_exists('ZipArchive')) {
    $tmp = tempnam(sys_get_temp_dir(), 'attx');
    file_put_contents($tmp, $xlsx);
    $zip = new ZipArchive();
    $ok = $zip->open($tmp) === true;
    ar_assert($ok, 'ZipArchive opens the workbook', $passed, $failed);
    if ($ok) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $prev = libxml_use_internal_errors(true);
            ar_assert(simplexml_load_string((string) $zip->getFromIndex($i)) !== false, "{$name} is well-formed XML", $passed, $failed);
            libxml_use_internal_errors($prev);
        }
        $zip->close();
    }
    @unlink($tmp);
}
$teamStyle = new ReflectionMethod('AttendanceExcelService', 'teamStyle');
$teamStyle->setAccessible(true);
ar_assert($teamStyle->invoke(null, 'Digital Marketing', 7) === 17, '"Digital Marketing" no longer coloured as IT', $passed, $failed);
ar_assert($teamStyle->invoke(null, 'IT Team', 7) === 13 && $teamStyle->invoke(null, 'Hiring Team', 7) === 14, 'IT / Hiring colours', $passed, $failed);
$colName = new ReflectionMethod('AttendanceExcelService', 'colName');
$colName->setAccessible(true);
ar_assert($colName->invoke(null, 0) === 'A' && $colName->invoke(null, 19) === 'T' && $colName->invoke(null, 26) === 'AA', 'column names', $passed, $failed);

echo "[TEST 7] Source guards\n";
$model = file_get_contents(__DIR__ . '/../app/models/Attendance.php');
ar_assert(strpos($model, 'getWeeklyOff(), true)') !== false, 'autoMarkAbsent skips weekly offs', $passed, $failed);
ar_assert(substr_count($model, 'COALESCE(e.date_of_joining, e.hire_date) <=') >= 2, 'auto-absent + not-checked-in respect joining date', $passed, $failed);
ar_assert(strpos($model, 'function autoMarkAbsentRange') !== false, 'range back-fill exists', $passed, $failed);
ar_assert(strpos($model, "e.team_id = ' .") === false, 'team filter is a bound parameter', $passed, $failed);
$ctrl = file_get_contents(__DIR__ . '/../app/controllers/AttendanceController.php');
ar_assert(strpos($ctrl, 'autoMarkAbsentRange($from, $to)') !== false, 'report back-fills the whole range, not just the To date', $passed, $failed);

echo "[TEST 8] Payroll LOP uses the same rules\n";
// September 2026 payroll: 1 Tue … 30 Wed. Weekends 5/6, 12/13 … ; no holidays.
$payUser = [(object) ['user_id' => 9, 'employee_name' => 'P', 'team_name' => '', 'date_of_joining' => '2026-09-10']];
$payAtt = [
    ar_row(9, '2026-09-05', 'absent'),                                   // Saturday auto-absent (old bug) → not LOP
    ar_row(9, '2026-09-08', 'absent'),                                   // before joining → payroll adds pre-join days itself
    ar_row(9, '2026-09-14', 'absent'),                                   // real absence → 1
    ar_row(9, '2026-09-15', 'half_day', '09:30:00', '13:30:00', 240),    // half day, no leave → 0.5
    ar_row(9, '2026-09-16', 'half_day', '09:30:00', '13:30:00', 240),    // half day + half-day sick leave → 0
    ar_row(9, '2026-09-21', 'absent'),                                   // auto-absent on a casual-leave day → 0
];
$payLeaves = [
    (object) ['user_id' => 9, 'leave_type' => 'Sick Leave', 'from_date' => '2026-09-16', 'to_date' => '2026-09-16', 'half_day' => 1],
    (object) ['user_id' => 9, 'leave_type' => 'Casual Leave', 'from_date' => '2026-09-21', 'to_date' => '2026-09-21', 'half_day' => 0],
    (object) ['user_id' => 9, 'leave_type' => 'LOP', 'from_date' => '2026-09-24', 'to_date' => '2026-09-28', 'half_day' => 0], // Thu–Mon: 3 working days
];
$pay = AttendanceReportService::summarize($payUser, $payAtt, $payLeaves, [], [6, 7], '2026-09-01', '2026-09-30', '2026-10-05')[9];
ar_assert($pay['unpaid_leave_days'] === 3.0, 'approved LOP leave counts only working days (3), got ' . $pay['unpaid_leave_days'], $passed, $failed);
ar_assert($pay['lop_days'] === 4.5, 'payroll LOP = absent 1 + half 0.5 + LOP leave 3 = 4.5, got ' . $pay['lop_days'], $passed, $failed);
$oldRule = 0.0;
foreach ($payAtt as $r) { $oldRule += $r->status === 'absent' ? 1.0 : ($r->status === 'half_day' ? 0.5 : 0.0); }
ar_assert($oldRule === 5.0 && $pay['lop_days'] !== $oldRule, 'old payroll rule (5.0) charged weekend/pre-join/leave days and missed LOP leave', $passed, $failed);

$payroll = file_get_contents(__DIR__ . '/../app/controllers/PayrollController.php');
ar_assert(strpos($payroll, '$attendanceModel->getLopDays(') !== false, 'payroll uses Attendance::getLopDays', $passed, $failed);
ar_assert(strpos($payroll, "WHEN status = 'half_day' THEN 0.5") === false, 'old raw absent/half-day SQL removed from payroll', $passed, $failed);
ar_assert(strpos($payroll, '$preJoinDays + max($manualLop, $attLop)') !== false, 'manual LOP override and pre-joining days still applied', $passed, $failed);
ar_assert(strpos($payroll, '$attendanceModel->autoMarkAbsentRange(') !== false, 'payroll back-fills missed auto-absent days first', $passed, $failed);
ar_assert(strpos($model, 'function getLopDays') !== false && strpos($model, 'WHERE login_at IS NOT NULL') !== false, 'getLopDays exists; back-fill never goes before first real login', $passed, $failed);

echo "\n=================================================================\n";
echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "=================================================================\n";
exit($failed > 0 ? 1 : 0);
