<?php
/**
 * Holiday and Leave Policy 2027 against a DISPOSABLE database, through the models and real HTTP requests.
 *   ATTENDANCE_E2E_DB=<database name> BASE_URL=http://127.0.0.1:8099 php bin/test_leave_policy_2027_e2e.php
 */
declare(strict_types=1);
ob_start();
session_start();
require_once dirname(__DIR__) . '/app/config/config.php';
ob_end_flush();
$base = getenv('BASE_URL');
if (getenv('ATTENDANCE_E2E_DB') !== DB_NAME || in_array(DB_HOST, ['raptor-db', 'db'], true) || !$base) {
    fwrite(STDERR, "Refusing to run: set ATTENDANCE_E2E_DB to the name of a disposable database, and BASE_URL.\n");
    exit(2);
}
if (date('Y-m-d') > '2027-09-01') { fwrite(STDERR, "The 2027 dates used here have passed.\n"); exit(2); }
foreach (['core/Database', 'core/Model', 'core/PermissionService', 'core/Controller', 'models/AttendanceManagement', 'models/LeavePolicy'] as $f) { require_once APPROOT . "/{$f}.php"; }

$db = Database::getInstance()->getConnection();
$passed = $failed = 0;
function ok($got, $want, string $label): void {
    global $passed, $failed;
    if (is_float($want) ? abs((float) $got - $want) < 0.001 : $got === $want) { $passed++; echo "  [PASS] {$label}\n"; return; }
    $failed++;
    echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$q = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); return $s; };
$val = fn(string $sql, array $p = []) => $q($sql, $p)->fetchColumn();

$tag = 'lp' . bin2hex(random_bytes(3));
$password = bin2hex(random_bytes(9)) . 'Aa1!';
$roles = $q('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$uid = [];
foreach (['hr' => ['hr', '2020-01-01', 'Full-time'], 'manager' => ['manager', '2020-01-01', 'Full-time'], 'emp' => ['employee', '2020-01-01', 'Full-time'], 'other' => ['employee', '2020-01-01', 'Full-time'],
          'joiner' => ['employee', '2027-07-10', 'Full-time'], 'new' => ['employee', date('Y-m-d', strtotime('-10 days')), 'Full-time'], 'intern' => ['employee', '2020-01-01', 'Intern']] as $k => [$role, $joined, $kind]) {
    $q("INSERT INTO users (role_id, name, email, password, status, force_password_reset) VALUES (?,?,?,?,'active',0)", [$roles[$role], "{$tag} {$k}", "{$tag}_{$k}@example.test", password_hash($password, PASSWORD_BCRYPT)]);
    $uid[$k] = (int) $db->lastInsertId();
    $q("INSERT INTO employees (user_id, employee_code, department, job_title, salary, date_of_joining, hire_date, employment_type, reporting_manager_id) VALUES (?,?,'Ops','Agent',30000,?,?,?,?)",
        [$uid[$k], strtoupper($tag) . $uid[$k], $joined, $joined, $kind, in_array($k, ['hr', 'manager'], true) ? null : $uid['manager']]);
}
$leave = new Leave(); $policy = new LeavePolicy(); $mgmt = new AttendanceManagement(); $roster = new Roster();
$bal = function (int $u, int $y = 2027) use ($leave) { $o = []; foreach ($leave->getDetailedLeaveBalances($u, $y) as $b) { $o[$b->leave_type_name] = (float) $b->available_days; } ksort($o); return $o; };

echo "\n1. Entitlement\n";
ok($bal($uid['emp']), ['Optional Holiday' => 6.0, 'Paid Leave' => 6.0, 'Sick Leave' => 6.0], '2027: six of each, and no other type');
if (date('Y') === '2026') { ok($bal($uid['emp'], 2026), ['Casual Leave' => 12.0, 'Comp-Off' => 6.0, 'Earned Leave' => 15.0, 'Sick Leave' => 10.0], '2026 balances are unchanged'); }
ok($bal($uid['joiner']), ['Optional Holiday' => 6.0, 'Paid Leave' => 3.0, 'Sick Leave' => 3.0], 'July joiner gets six months of leave');
$q("UPDATE employees SET date_of_joining = '2027-10-01' WHERE user_id = ?", [$uid['joiner']]);
$bal($uid['joiner']);
ok($bal($uid['joiner'])['Paid Leave'], 1.5, 'a corrected joining date corrects the balance, once');
ok($bal($uid['intern']), ['Optional Holiday' => 0.0, 'Paid Leave' => 0.0, 'Sick Leave' => 0.0], 'full-time employees only');
ok($q('SELECT COUNT(*) FROM holidays WHERE YEAR(holiday_date) = 2027')->fetchColumn() . '/' . count($policy->optionalDates(2027)), '6/15', 'six fixed and fifteen optional holidays');

echo "\n2. Holidays in attendance\n";
$map = $roster->map([$uid['emp']], '2027-01-01', '2027-12-31');
ok([$map->off($uid['emp'], '2027-01-15'), $map->off($uid['emp'], '2027-01-14'), $map->off($uid['emp'], '2027-08-13')], ['holiday', null, null], 'fixed holiday is off, optional holiday is a working day');
ok(count(array_filter($map->workingDays($uid['emp'], '2027-01-01', '2027-12-31'))), 255, '261 weekdays less six holidays');

echo "\n3. Requests over HTTP\n";
$jars = $tokens = [];
$http = function (string $who, string $route, ?array $post = null, ?string $file = null) use (&$jars, &$tokens, $base) {
    $jars[$who] ??= tempnam(sys_get_temp_dir(), 'jar');
    $c = curl_init("{$base}/index.php?route={$route}");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => $jars[$who], CURLOPT_COOKIEJAR => $jars[$who], CURLOPT_TIMEOUT => 20]);
    if ($post !== null) {
        $post += ['csrf_token' => $tokens[$who] ?? ''];
        curl_setopt($c, CURLOPT_POSTFIELDS, $file ? $post + ['supporting_doc' => new CURLFile($file, 'image/png', 'cert.png')] : http_build_query($post));
    }
    $body = (string) curl_exec($c);
    $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    if (preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $body, $m)) { $tokens[$who] = $m[1]; }
    return [$status, $body];
};
foreach (['hr', 'manager', 'emp', 'other', 'new', 'intern'] as $k) {
    $q("INSERT IGNORE INTO attendance (user_id, work_date, login_at, status, attendance_status) VALUES (?, CURDATE(), NOW(), 'present', 'Approved')", [$uid[$k]]);
    $http($k, 'auth/login');
    [$s] = $http($k, 'auth/login', ['email' => "{$tag}_{$k}@example.test", 'password' => $password]);
    ok($s, 302, "{$k} signs in");
    $http($k, 'leaves/index');
}
/** Apply and return the message shown to the employee. */
$apply = function (string $who, string $type, string $from, ?string $to = null, array $more = [], ?string $file = null) use ($http) {
    $http($who, 'leaves/apply', ['leave_type' => $type, 'from_date' => $from, 'to_date' => $to ?? $from, 'reason' => 'Policy test'] + $more, $file);
    [, $body] = $http($who, 'leaves/index');
    return preg_match('/alert alert-(success|danger).*?<\/i>(.*?)<button/s', $body, $m) ? ($m[1] === 'success' ? 'ok' : trim($m[2])) : 'no message';
};
$monday = date('Y-m-d', strtotime('monday', strtotime(max('2027-01-18', date('Y-m-d', strtotime('+20 days'))))));
while (count(array_filter($map->workingDays($uid['emp'], $monday, date('Y-m-d', strtotime($monday . ' +11 days'))))) < 10) { $monday = date('Y-m-d', strtotime($monday . ' +7 days')); }
$day = fn(int $n) => date('Y-m-d', strtotime("{$monday} +{$n} days"));
$soon = max('2027-01-04', date('Y-m-d', strtotime('+1 day')));
while (!$map->workingDays($uid['emp'], $soon, $soon)[$soon]) { $soon = date('Y-m-d', strtotime($soon . ' +1 day')); }

$has = fn(string $message, string $part) => str_contains($message, $part);
ok($has($apply('emp', 'Casual Leave', $day(0)), 'ended on 31 Dec 2026'), true, 'casual leave refused in 2027');
ok($has($apply('emp', 'Paid Leave', $soon), '15 days in advance'), true, 'paid leave at short notice refused');
ok($apply('emp', 'Paid Leave', $soon, null, ['is_emergency' => 1]), 'ok', 'the same request as an emergency');
ok((int) $val('SELECT is_emergency FROM leave_requests WHERE user_id = ? ORDER BY leave_request_id DESC LIMIT 1', [$uid['emp']]), 1, 'emergency is recorded');
ok((int) $val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = 'Emergency Leave Request'", [$uid['manager']]), 1, 'the manager is told');
ok($apply('emp', 'Paid Leave', $day(0), $day(1)), 'ok', 'paid leave with notice');
ok($has($apply('emp', 'Paid Leave', $day(1)), 'already have a leave request'), true, 'overlapping request refused');
ok($has($apply('emp', 'Paid Leave', $day(2), $day(8)), 'Insufficient'), true, 'more than six days refused');
ok($has($apply('emp', 'Sick Leave', $day(7), $day(9)), 'medical certificate'), true, 'three sick days without a certificate refused');
$png = tempnam(sys_get_temp_dir(), 'png');
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
ok($apply('emp', 'Sick Leave', $day(7), $day(9), [], $png), 'ok', 'three sick days with a certificate');
ok($has($apply('emp', 'Sick Leave', $day(10)), 'medical certificate'), true, 'splitting sick leave does not avoid the certificate');
$optional = array_values(array_filter(array_keys($policy->optionalDates(2027)), fn($d) => $d >= date('Y-m-d', strtotime('+15 days'))));
ok($has($apply('emp', 'Optional Holiday', $day(3)), 'optional holiday list'), true, 'optional holiday on another date refused');
foreach (array_slice($optional, -6) as $d) { ok($apply('emp', 'Optional Holiday', $d), 'ok', "optional holiday {$d}"); }
ok($has($apply('emp', 'Optional Holiday', $optional[count($optional) - 7]), 'Insufficient'), true, 'a seventh optional holiday refused');
foreach (['Sick Leave', 'Paid Leave'] as $t) { ok($has($apply('new', $t, $day(0)), 'during probation'), true, "{$t} refused during probation"); }
ok($apply('new', 'Optional Holiday', end($optional)), 'ok', 'optional holidays are allowed during probation');
ok($has($apply('intern', 'Sick Leave', $day(0)), 'not eligible'), true, 'an intern is outside the policy');
ok($has($apply('emp', 'Paid Leave', '2027-02-30'), 'valid dates'), true, 'an impossible date refused');

echo "\n4. Approval\n";
$rid = (int) $val("SELECT leave_request_id FROM leave_requests WHERE user_id = ? AND leave_type = 'Optional Holiday' ORDER BY from_date LIMIT 1", [$uid['emp']]);
[, $body] = $http('manager', 'leaves/approvals');
ok(str_contains($body, 'Emergency'), true, 'the approver sees the emergency mark');
$http('manager', "leaves/approve/{$rid}", ['comments' => 'ok']);
ok($val('SELECT status FROM leave_requests WHERE leave_request_id = ?', [$rid]), 'pending_hr', 'manager approval goes to HR');
$http('hr', 'leaves/approvals');
$http('hr', "leaves/approve/{$rid}", ['comments' => 'ok']);
ok($val('SELECT status FROM leave_requests WHERE leave_request_id = ?', [$rid]), 'approved', 'HR gives final approval');
$date = $val('SELECT from_date FROM leave_requests WHERE leave_request_id = ?', [$rid]);
$cell = $mgmt->muster([(object) ['user_id' => $uid['emp'], 'employee_name' => '', 'date_of_joining' => null]], $date, $date)['cells'][$uid['emp']][$date];
ok($cell['code'], 'OH', 'the muster shows the optional holiday');
$paidId = (int) $val("SELECT leave_request_id FROM leave_requests WHERE user_id = ? AND leave_type = 'Paid Leave' ORDER BY leave_request_id DESC LIMIT 1", [$uid['emp']]);
$http('hr', "leaves/reject/{$paidId}", ['comments' => 'Busy week']);
ok($bal($uid['emp'])['Paid Leave'], 5.0, 'a rejected request gives the days back');
$key = $val("SELECT supporting_document FROM leave_requests WHERE user_id = ? AND supporting_document IS NOT NULL", [$uid['emp']]);
foreach (['emp' => 200, 'manager' => 200, 'hr' => 200, 'other' => 403] as $who => $want) { [$s] = $http($who, 'file/show&key=' . urlencode((string) $key)); ok($s, $want, "{$who} opening the certificate = {$want}"); }

echo "\n5. HR tools\n";
foreach (['leave_setup/index', 'leave_setup/index&tab=probation', 'roster/index&tab=holidays&year=2027', 'leaves/calendar', 'leaves/balances&leave_year=2027', 'leaves/balances&leave_year=2026', 'leaves/index', 'hrms/dashboard'] as $page) {
    foreach (['hr', 'emp'] as $who) {
        if ($who === 'emp' && !in_array($page, ['leaves/index', 'leaves/calendar', 'hrms/dashboard'], true)) { continue; }
        [$s, $body] = $http($who, $page);
        ok([$s, preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>:|Application Exception/', $body)], [200, 0], "{$who} {$page}");
    }
}
$http('hr', 'leave_setup/index&tab=probation');
$http('hr', 'leave_setup/saveProbation', ['user_id' => $uid['new'], 'probation_end_date' => date('Y-m-d', strtotime('-1 day'))]);
ok($apply('new', 'Sick Leave', $day(0)), 'ok', 'sick leave works once HR ends the probation');
$post = ['holiday_name' => "{$tag} day", 'holiday_date' => '2027-11-10', 'kind' => 'optional'];
$http('emp', 'roster/saveHoliday', $post);
ok(isset($policy->optionalDates(2027)['2027-11-10']), false, 'an employee cannot add holidays');
$http('hr', 'roster/saveHoliday', $post);
$added = $policy->optionalDates(2027)['2027-11-10'] ?? null;
ok([(bool) $added, (int) $val("SELECT COUNT(*) FROM holidays WHERE holiday_date = '2027-11-10'")], [true, 0], 'HR adds an optional holiday, which is not a day off for all');
$http('hr', "roster/deleteOptionalHoliday/{$added->optional_holiday_id}", ['year' => 2027]);
ok(isset($policy->optionalDates(2027)['2027-11-10']), false, 'HR deletes it');
$taken = $policy->optionalDates(2027)[$date];
$http('hr', "roster/deleteOptionalHoliday/{$taken->optional_holiday_id}", ['year' => 2027]);
ok(isset($policy->optionalDates(2027)[$date]), true, 'a holiday someone has chosen cannot be deleted');
$sl = $policy->type('Sick Leave');
$q('UPDATE leave_types SET code = code WHERE name = ?', ['Sick Leave']);
ok($policy->saveType((int) $sl->leave_type_id, ['applicable_categories' => explode(',', $sl->applicable_categories)] + (array) $sl), null, 'HR saves a leave type');
ok((array) $policy->type('Sick Leave') == ['updated_at' => $policy->type('Sick Leave')->updated_at] + (array) $sl, true, 'saving without changes keeps every rule');

echo "\n6. Muster, deductions and year end\n";
$other = $uid['other'];
ok(is_string($policy->musterError($other, 'Casual Leave', '2027-02-01')), true, 'HR cannot mark casual leave in 2027');
ok(is_string($policy->musterError($other, 'Optional Holiday', '2027-02-01')), true, 'HR cannot mark an optional holiday on another date');
ok($policy->musterError($other, 'Optional Holiday', '2027-03-23'), null, 'HR can mark a listed optional holiday');
$order = ['Casual Leave', 'Earned Leave'];
ok([$policy->deductionOrder($order, $other, '2026-12'), $policy->deductionOrder($order, $other, '2027-02')], [$order, ['Paid Leave']], 'deductions use paid leave from 2027');
$q('UPDATE employees SET probation_end_date = ? WHERE user_id = ?', ['2027-06-30', $other]);
ok($policy->deductionOrder($order, $other, '2027-02'), [], 'no paid leave is deducted during probation');
$q('UPDATE employees SET probation_end_date = NULL WHERE user_id = ?', [$other]);
$late = fn(string $from, string $today, ?string $to = null) => $policy->applyError($other, 'Sick Leave', $from, $to ?? $from, false, false, false, $today);
ok([$late('2027-02-01', '2027-02-03'), is_string($late('2027-02-01', '2027-02-10'))], [null, true], 'sick leave can be reported late, within a week');
$q("INSERT INTO attendance (user_id, work_date, login_at, status, attendance_status) VALUES (?, '2027-02-02', '2027-02-02 09:00:00', 'present', 'Approved')", [$other]);
ok(is_string($late('2027-02-02', '2027-02-03')), true, 'no late sick leave for a day that was worked');

$bal($other);
$q("UPDATE employee_leave_balances SET consumed_days = 2 WHERE user_id = ? AND leave_year = 2027", [$other]);
$policy->lapseUnused('2028-01-07');
ok($bal($other)['Sick Leave'], 4.0, 'sick leave waits for late requests before lapsing');
$policy->lapseUnused('2028-01-08'); $policy->lapseUnused('2028-01-09');
ok($bal($other), ['Optional Holiday' => 0.0, 'Paid Leave' => 4.0, 'Sick Leave' => 0.0], 'optional and sick leave lapse, paid leave does not');
$policy->carryForward(2027, $uid['hr']); $policy->carryForward(2027, $uid['hr']);
ok($bal($other, 2028), ['Optional Holiday' => 6.0, 'Paid Leave' => 10.0, 'Sick Leave' => 6.0], 'only paid leave carries forward, once');
if (date('Y') === '2026') {
    $q("UPDATE leave_types SET carry_forward = 1, max_carry_forward = 5 WHERE name = 'Earned Leave'");
    $bal($other, 2026);
    $policy->carryForward(2026, $uid['hr']); $policy->carryForward(2026, $uid['hr']);
    $q("UPDATE leave_types SET carry_forward = 0, max_carry_forward = 0 WHERE name = 'Earned Leave'");
    ok((float) $val("SELECT carried_forward_days FROM employee_leave_balances WHERE user_id = ? AND leave_year = 2027 AND leave_type_name = 'Paid Leave'", [$other]), 5.0, 'if HR allows it, earned leave from 2026 moves to paid leave');
}
array_map('unlink', $jars); unlink($png);
echo "\n  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed ? 1 : 0);
