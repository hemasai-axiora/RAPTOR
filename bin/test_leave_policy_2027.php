<?php
/** Holiday and Leave Policy 2027: every rule as a pure function (offline, no database). */
declare(strict_types=1);
defined('APPROOT') || define('APPROOT', dirname(__DIR__) . '/app');
require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/models/LeavePolicy.php';

$passed = $failed = 0;
function lp_eq($got, $want, string $label): void {
    global $passed, $failed;
    if ($got === $want) { $passed++; return; }
    $failed++;
    echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$type = fn(array $a) => (object) ($a + ['name' => 'X', 'policy_from' => '2027-01-01', 'policy_to' => null, 'prior_entitlement' => null, 'annual_entitlement' => 6, 'prorate' => 0,
    'after_probation' => 0, 'notice_days' => 0, 'emergency_allowed' => 0, 'certificate_after_days' => 0, 'backdate_days' => 0, 'optional_holiday' => 0,
    'applicable_categories' => 'Full-time', 'min_service_months' => 0]);
$sick = $type(['name' => 'Sick Leave', 'prior_entitlement' => 10, 'prorate' => 1, 'after_probation' => 1, 'certificate_after_days' => 2, 'backdate_days' => 7]);
$paid = $type(['name' => 'Paid Leave', 'prorate' => 1, 'after_probation' => 1, 'notice_days' => 15, 'emergency_allowed' => 1]);
$optional = $type(['name' => 'Optional Holiday', 'notice_days' => 15, 'optional_holiday' => 1]);
$casual = $type(['name' => 'Casual Leave', 'policy_from' => null, 'policy_to' => '2026-12-31', 'annual_entitlement' => 12]);
$emp = fn(?string $joined, string $kind = 'Full-time', ?string $probation = null) => (object) ['employment_type' => $kind, 'joined' => $joined, 'probation_end_date' => $probation];

// Which types exist when
lp_eq(LeavePolicy::availableOn($casual, '2026-12-31'), true, 'casual leave works on the last day of 2026');
lp_eq(LeavePolicy::availableOn($casual, '2027-01-01'), false, 'casual leave ends with 2026');
lp_eq(LeavePolicy::availableOn($paid, '2026-12-31'), false, 'paid leave does not exist in 2026');
lp_eq(LeavePolicy::availableOn($paid, '2027-01-01'), true, 'paid leave starts in 2027');
lp_eq(LeavePolicy::availableOn($sick, '2026-06-01'), true, 'sick leave exists in both years');

// Entitlement, scope and proportion
lp_eq(LeavePolicy::quota($sick, 12, 2027), 6.0, 'six sick days in 2027');
lp_eq(LeavePolicy::quota($sick, 12, 2026), 10.0, 'the 2026 quota is unchanged');
foreach (['2020-05-01' => 6.0, '2027-01-20' => 6.0, '2027-04-01' => 4.5, '2027-07-31' => 3.0, '2027-12-01' => 0.5, '2028-01-01' => 0.0] as $joined => $days) {
    lp_eq(LeavePolicy::quota($paid, LeavePolicy::quotaMonths($paid, $emp($joined), 2027), 2027), $days, "joined {$joined}: {$days} paid days");
}
lp_eq(LeavePolicy::quota($optional, LeavePolicy::quotaMonths($optional, $emp('2027-07-01'), 2027), 2027), 6.0, 'optional holidays are not reduced');
lp_eq(LeavePolicy::quotaMonths($paid, $emp('2020-01-01', 'Intern'), 2027), 0, 'the policy covers full-time employees only');
lp_eq(LeavePolicy::eligible($sick, $emp('2020-01-01', 'Intern'), '2026-12-01'), true, 'the full-time restriction does not reach back into 2026');

// Probation
lp_eq(LeavePolicy::probationEnd($emp('2027-01-15'), 3), '2027-04-14', 'three months from joining');
lp_eq(LeavePolicy::probationEnd($emp('2026-11-30'), 3), '2027-02-27', 'short months do not spill over');
lp_eq(LeavePolicy::probationEnd($emp('2027-01-15', 'Full-time', '2027-07-31'), 3), '2027-07-31', "the employee's own date wins");
lp_eq(LeavePolicy::probationEnd($emp('2027-01-15'), 0), null, 'zero months means no probation');

// Notice, emergency, optional list
$ask = fn(object $t, string $from, string $today, array $r = []) => LeavePolicy::timingError($t, $r + ['from' => $from, 'to' => $r['to'] ?? $from, 'emergency' => false, 'document' => false,
    'consecutive' => 1, 'optional_dates' => ['2027-03-23']], $today);
lp_eq($ask($paid, '2027-03-16', '2027-03-01'), null, 'paid leave exactly 15 days ahead');
lp_eq(is_string($ask($paid, '2027-03-15', '2027-03-01')), true, 'paid leave 14 days ahead refused');
lp_eq($ask($paid, '2027-03-01', '2027-03-01', ['emergency' => true]), null, 'paid leave today in an emergency');
lp_eq($ask($optional, '2027-03-23', '2027-03-08'), null, 'optional holiday 15 days ahead');
lp_eq(is_string($ask($optional, '2027-03-23', '2027-03-09', ['emergency' => true])), true, 'no emergency exception for optional holidays');
lp_eq(is_string($ask($optional, '2027-03-24', '2027-03-01')), true, 'a date outside the optional list refused');
lp_eq($ask($casual, '2026-12-24', '2026-12-24'), null, '2026 leave keeps its rules: no notice needed');
lp_eq(is_string($ask($casual, '2026-12-23', '2026-12-24')), true, '2026 leave still cannot start in the past');
lp_eq(is_string($ask($casual, '2026-12-30', '2026-12-24', ['to' => '2027-01-04'])), true, 'a request cannot span two leave years');

// Sick leave
lp_eq($ask($sick, '2027-03-01', '2027-03-01'), null, 'sick leave on the same day');
lp_eq($ask($sick, '2027-02-22', '2027-03-01'), null, 'sick leave reported within a week');
lp_eq(is_string($ask($sick, '2027-02-21', '2027-03-01')), true, 'sick leave reported too late');
lp_eq(is_string($ask($sick, '2026-12-31', '2027-01-02')), true, 'late reporting starts with the 2027 policy');
lp_eq($ask($sick, '2027-03-01', '2027-03-01', ['consecutive' => 2]), null, 'two days without a certificate');
lp_eq(is_string($ask($sick, '2027-03-01', '2027-03-01', ['consecutive' => 3])), true, 'three days need a certificate');
lp_eq($ask($sick, '2027-03-01', '2027-03-01', ['consecutive' => 3, 'document' => true]), null, 'three days with a certificate');

// Consecutive days. 5 March 2027 is a Friday.
$week = [];
for ($d = '2027-03-01'; $d <= '2027-03-14'; $d = date('Y-m-d', strtotime($d . ' +1 day'))) { $week[$d] = date('N', strtotime($d)) < 6; }
lp_eq(LeavePolicy::consecutiveDays($week, [], '2027-03-05', '2027-03-08'), 2, 'a weekend is not counted');
lp_eq(LeavePolicy::consecutiveDays($week, ['2027-03-04' => true, '2027-03-05' => true], '2027-03-08', '2027-03-08'), 3, 'a weekend does not break the run');
lp_eq(LeavePolicy::consecutiveDays($week, ['2027-03-01' => true, '2027-03-03' => true], '2027-03-02', '2027-03-02'), 3, 'a request that joins two earlier ones');
lp_eq(LeavePolicy::consecutiveDays($week, ['2027-03-01' => true], '2027-03-03', '2027-03-03'), 1, 'a working day breaks the run');

// The migration holds exactly the policy's calendar
$sql = file_get_contents(dirname(__DIR__) . '/migrations/0110_holiday_leave_policy_2027.php');
[$fixedPart, $optionalPart] = explode('INSERT INTO holidays', $sql, 2);
$days = function (string $part): array {
    preg_match_all("/\\['(2027-\\d\\d-\\d\\d)', (?:'([^']+)'|\"([^\"]+)\")/", $part, $m, PREG_SET_ORDER);
    return array_combine(array_column($m, 1), array_map(fn($x) => ($x[3] ?? '') ?: $x[2], $m));
};
$fixed = $days($fixedPart); $choice = $days($optionalPart);
lp_eq($fixed, ['2027-01-15' => 'Pongal / Sankranti', '2027-01-26' => 'Republic Day', '2027-03-10' => 'Eid-ul-Fitr', '2027-04-07' => 'Ugadi',
    '2027-06-02' => 'Telangana Formation Day', '2027-10-29' => 'Diwali'], 'fixed holidays');
$weekday = fn(array $list) => implode(' ', array_map(fn($d) => date('D', strtotime($d)), array_keys($list)));
lp_eq($weekday($fixed), 'Fri Tue Wed Wed Wed Fri', 'fixed holidays fall on the weekdays in the policy');
lp_eq(count($choice), 15, 'fifteen optional holidays');
lp_eq($weekday($choice), 'Fri Thu Thu Tue Fri Wed Thu Mon Mon Fri Tue Thu Thu Fri Fri', 'optional holidays fall on the weekdays in the policy');

// State-changing actions check access
$src = file_get_contents(APPROOT . '/controllers/RosterController.php');
lp_eq((bool) preg_match('/function deleteOptionalHoliday\(.*?\n    }/s', $src, $m) && str_contains($m[0], "requireAccess('holidays.manage')"), true, 'deleting an optional holiday checks access');
lp_eq(str_contains(file_get_contents(APPROOT . '/controllers/FileController.php'), "strpos(\$key, 'leaves/') === 0"), true, 'medical certificates are access-checked');

echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed ? 1 : 0);
