<?php
/**
 * End-to-end attendance, leave and payroll workflow against a DISPOSABLE database.
 * It creates users and attendance, so it refuses to run unless told which database is safe:
 *   ATTENDANCE_E2E_DB=<database name> [BASE_URL=http://127.0.0.1:8099] php bin/test_attendance_e2e.php
 * With BASE_URL set, role restrictions are also checked through real HTTP requests.
 */
declare(strict_types=1);
ob_start();
session_start();
require_once dirname(__DIR__) . '/app/config/config.php';
ob_end_flush();
if (getenv('ATTENDANCE_E2E_DB') !== DB_NAME || in_array(DB_HOST, ['raptor-db', 'db'], true)) {
    fwrite(STDERR, "Refusing to run: set ATTENDANCE_E2E_DB to the name of a disposable database.\n");
    exit(2);
}
foreach (['core/Database', 'core/Model', 'core/PermissionService', 'core/Controller', 'models/AttendanceManagement', 'models/LeavePolicy'] as $f) { require_once APPROOT . "/{$f}.php"; }

$db = Database::getInstance()->getConnection();
$passed = $failed = 0;
function ok($got, $want, string $label): void {
    global $passed, $failed;
    $same = is_float($want) ? abs((float) $got - $want) < 0.001 : $got === $want;
    if ($same) { $passed++; echo "  [PASS] {$label}\n"; return; }
    $failed++;
    echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$q = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); return $s; };
$val = fn(string $sql, array $p = []) => $q($sql, $p)->fetchColumn();

// ---- Fixtures: one team (manager + 3 staff) and one outsider ----
$tag = 'e2e' . bin2hex(random_bytes(3));
$password = bin2hex(random_bytes(9)) . 'Aa1!';
$roles = $q('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$uid = [];
foreach (['admin' => 'admin', 'hr' => 'hr', 'manager' => 'manager', 'emp' => 'employee', 'emp2' => 'employee', 'emp3' => 'employee', 'outsider' => 'employee'] as $k => $role) {
    $q('INSERT INTO users (role_id, name, email, password, status, force_password_reset) VALUES (?,?,?,?,?,0)', [$roles[$role], "{$tag} {$k}", "{$tag}_{$k}@example.test", password_hash($password, PASSWORD_BCRYPT), 'active']);
    $uid[$k] = (int) $db->lastInsertId();
}
$q('INSERT INTO teams (name, manager_user_id) VALUES (?, ?)', ["{$tag} team", $uid['manager']]);
$team = (int) $db->lastInsertId();
foreach ($uid as $k => $id) {
    if ($k === 'admin') { continue; }
    $inTeam = in_array($k, ['emp', 'emp2', 'emp3'], true);
    $q("INSERT INTO employees (user_id, employee_code, department, job_title, salary, date_of_joining, hire_date, employment_type, reporting_manager_id, team_id) VALUES (?,?,'Ops','Agent',30000,'2025-01-01','2025-01-01','Full-time',?,?)",
        [$id, strtoupper($tag) . $id, $inTeam ? $uid['manager'] : null, $inTeam ? $team : null]);
}
$mgmt = new AttendanceManagement(); $roster = new Roster(); $leave = new Leave(); $policy = new LeavePolicy(); $att = new Attendance();
$hr = $uid['hr']; $emp = $uid['emp']; $emp2 = $uid['emp2']; $emp3 = $uid['emp3'];
$M = '2026-11'; // a finished month: 2 Nov 2026 is a Monday
$D = fn(int $n) => sprintf('%s-%02d', $M, $n);
$ded = fn(int $u, string $kind) => (float) $val('SELECT days FROM attendance_deductions WHERE user_id = ? AND month_year = ? AND kind = ?', [$u, $M, $kind]);
$code = function (int $u, string $d) use ($mgmt) { $r = $mgmt->muster([(object) ['user_id' => $u, 'employee_name' => '', 'date_of_joining' => null]], $d, $d); return $r['cells'][$u][$d]['code']; };
$cell = function (int $u, string $d) use ($mgmt) { return $mgmt->muster([(object) ['user_id' => $u, 'employee_name' => '', 'date_of_joining' => null]], $d, $d)['cells'][$u][$d]; };
$punch = function (int $u, string $d, string $in, string $out, int $break = 60) use ($q, $mgmt) {
    $q("INSERT INTO attendance (user_id, work_date, login_at, logout_at, break_minutes, worked_minutes, status, attendance_status) VALUES (?,?,?,?,?,?,'present','Approved')",
        [$u, $d, "{$d} {$in}:00", "{$d} {$out}:00", $break, (strtotime($out) - strtotime($in)) / 60 - $break]);
    $mgmt->reevaluate([$u], $d, $d, 0);
};
$balance = fn(int $u, string $t) => (float) ($mgmt->availableLeave($u, 2026)[$t] ?? -1);

echo "\n1. Shifts and calendar\n";
$shiftIn = ['name' => "{$tag} 9-6", 'start_time' => '09:00', 'end_time' => '18:00', 'min_hours' => 9, 'max_hours' => 11, 'break_minutes' => 60, 'grace_minutes' => 10, 'active' => 1];
ok($roster->saveShift(0, $shiftIn, $hr), null, 'HR creates a 9-6 shift');
ok($roster->saveShift(0, ['name' => "{$tag} night", 'start_time' => '22:00', 'end_time' => '07:00'] + $shiftIn, $hr), null, 'HR creates a night shift');
ok(is_string($roster->saveShift(0, $shiftIn, $hr)), true, 'duplicate shift name rejected');
$s1 = (int) $val('SELECT shift_id FROM shifts WHERE name = ?', ["{$tag} 9-6"]); $s2 = (int) $val('SELECT shift_id FROM shifts WHERE name = ?', ["{$tag} night"]);
ok($roster->assign([$emp, $emp2, $emp3], $s1, '2026-10-01', null, 'team', '', $hr), null, 'fixed shift assigned');
ok($cell($emp, $D(3))['shift_id'], $s1, 'calendar shows the assigned shift');
$roster->assign([$emp], $s2, $D(30), $D(30), 'individual', '', $uid['manager']);
ok($cell($emp, $D(30))['shift_id'], $s2, 'changed shift shows in the calendar');
ok($cell($emp, '2026-12-01')['shift_id'], $s1, 'the shift returns to normal afterwards');
ok(count($roster->assignmentHistory([$emp])), 2, 'assignment history is kept');
$roster->rotate([$emp3], [$s1, $s2], 1, '2027-01-04', '2027-01-31', 'rotation', '', $hr);
ok([$cell($emp3, '2027-01-05')['shift_id'], $cell($emp3, '2027-01-12')['shift_id'], $cell($emp3, '2027-01-19')['shift_id']], [$s1, $s2, $s1], 'weekly rotation');

echo "\n2. Week-offs and holidays\n";
ok($code($emp2, $D(7)), 'WO', 'Saturday is a week off by default');
$roster->setWeekOff([$emp2], [3], $D(1), $D(30), '', $hr);
ok([$code($emp2, $D(4)), $cell($emp2, $D(7))['off']], ['WO', null], 'week-off moved to Wednesday shows in the muster');
$roster->setDay($emp2, $D(5), 'week_off', '', $hr);
ok($code($emp2, $D(5)), 'WO', 'single-day week off');
$roster->saveHoliday("{$tag} day", $D(26));
ok($code($emp, $D(26)), 'H', 'holiday shows in the muster');

echo "\n3. Working hours and overtime\n";
$punch($emp, $D(2), '09:00', '18:00'); $punch($emp, $D(3), '09:00', '20:00'); $punch($emp, $D(4), '09:00', '21:00');
$r = fn(string $c, int $n) => (int) $val("SELECT {$c} FROM attendance WHERE user_id = ? AND work_date = ?", [$emp, $D($n)]);
ok([$r('elapsed_minutes', 2), $r('overtime_minutes', 2)], [540, 0], '9 hours: no overtime');
ok($r('overtime_minutes', 3), 0, '11 hours: no overtime');
ok($r('overtime_minutes', 4), 60, '12 hours: 1 hour overtime');

echo "\n4. Late login deductions\n";
$punch($emp, $D(5), '09:30', '18:30'); 
ok($ded($emp, 'late'), 0.0, 'nothing deducted while the policy has no start month');
$mgmt->savePolicy(['effective_from' => $M], $hr);
$cl = $balance($emp, 'Casual Leave');
ok($ded($emp, 'late'), 0.0, 'first late login: no deduction');
$punch($emp, $D(6), '09:30', '18:30');
ok($ded($emp, 'late'), 0.5, 'second late login: half day');
ok($cl - $balance($emp, 'Casual Leave'), 0.5, 'half day taken from casual leave');
$punch($emp, $D(9), '09:30', '18:30');
ok($ded($emp, 'late'), 0.5, 'third late login: still half a day');
$punch($emp, $D(10), '09:30', '18:30');
ok($ded($emp, 'late'), 1.0, 'fourth late login: one full day in total');
$mgmt->recomputeMonth($emp, $M); $mgmt->recomputeMonth($emp, $M);
ok($cl - $balance($emp, 'Casual Leave'), 1.0, 'recalculating never deducts twice');

echo "\n5. Regularization\n";
ok($mgmt->submitRequest($emp, 'late_login', $D(10), 0, 'Train delay', null), null, 'employee submits');
$id = (int) $val('SELECT MAX(request_id) FROM attendance_requests');
ok(is_string($mgmt->submitRequest($emp, 'late_login', $D(10), 0, 'Again', null)), true, 'second open request for the day rejected');
ok($mgmt->decide($id, 'approve', false, 'Fine', $uid['manager']), null, 'manager approves');
ok([$val('SELECT status FROM attendance_requests WHERE request_id = ?', [$id]), $ded($emp, 'late')], ['manager_approved', 1.0], 'manager approval alone changes nothing');
ok($mgmt->decide($id, 'approve', true, '', $hr), null, 'HR gives final approval');
ok([$ded($emp, 'late'), $cl - $balance($emp, 'Casual Leave')], [0.5, 0.5], 'deduction and leave balance corrected');
$mgmt->submitRequest($emp, 'late_login', $D(9), 0, 'Overslept', null);
$id = (int) $val('SELECT MAX(request_id) FROM attendance_requests');
ok(is_string($mgmt->decide($id, 'reject', true, '', $hr)), true, 'rejecting needs a comment');
ok($mgmt->decide($id, 'reject', true, 'Not a valid reason', $hr), null, 'HR rejects');
ok([$val('SELECT status FROM attendance_requests WHERE request_id = ?', [$id]), $ded($emp, 'late')], ['rejected', 0.5], 'rejection changes nothing');

echo "\n6. Early logout and loss of pay\n";
$q('UPDATE employee_leave_balances SET allocated_days = 0 WHERE user_id = ?', [$emp3]);
$leave->ensureDetailedLeaveBalances($emp3, 2026);
$q("UPDATE employee_leave_balances SET allocated_days = 0 WHERE user_id = ? AND leave_year = 2026", [$emp3]);
$punch($emp3, $D(2), '09:00', '16:30');
ok($ded($emp3, 'early'), 0.0, 'first early logout within 2 hours is free');
$punch($emp3, $D(3), '09:00', '17:00');
ok($ded($emp3, 'early'), 0.5, 'second early logout is charged');
ok((float) $val("SELECT lop_days FROM attendance_deductions WHERE user_id = ? AND kind = 'early'", [$emp3]), 0.5, 'no leave balance: loss of pay');
$mgmt->submitRequest($emp3, 'early_logout', $D(3), 0, 'Doctor', null);
$mgmt->decide((int) $val('SELECT MAX(request_id) FROM attendance_requests'), 'approve', true, '', $hr);
ok($ded($emp3, 'early'), 0.0, 'HR approval removes the charge');
$punch($emp3, $D(4), '09:00', '17:30');
ok($ded($emp3, 'early'), 0.5, 'approved one still uses the monthly allowance');

echo "\n7. Leave credits\n";
$before = $balance($emp2, 'Sick Leave');
ok($policy->credit([$emp2], 'Sick Leave', 1.5, 'Extra', $hr)['credited'], 1, 'manual credit');
ok($balance($emp2, 'Sick Leave') - $before, 1.5, 'balance goes up by the credit');
$lt = ['name' => "{$tag} wellness", 'code' => 'W' . strtoupper(substr(str_shuffle('abcdefghijklmnopqrstuvwxyz'), 0, 5)), 'is_paid' => 1, 'annual_entitlement' => 12, 'min_days' => 0.5, 'credit_mode' => 'monthly', 'credit_day' => 1, 'active' => 1, 'max_accumulation' => 10, 'carry_forward' => 1, 'max_carry_forward' => 5, 'carry_expiry_months' => 3];
ok($policy->saveType(0, $lt), null, 'leave type with monthly credit');
$wl = $policy->type("{$tag} wellness")->name;
$policy->runCredits(date('Y-m-d'));
ok($balance($emp2, $wl), 1.0, 'automatic monthly credit');
$policy->runCredits(date('Y-m-d'));
ok($balance($emp2, $wl), 1.0, 'running the job again credits nothing');
$policy->carryForward(2026, $hr); $policy->carryForward(2026, $hr);
$b27 = fn() => $q('SELECT * FROM employee_leave_balances WHERE user_id = ? AND leave_type_name = ? AND leave_year = 2027', [$emp2, $wl])->fetch(PDO::FETCH_OBJ);
ok((float) $b27()->carried_forward_days, 1.0, 'carried forward once');
$policy->expireCarried('2027-03-31'); ok((float) $b27()->carried_forward_days, 1.0, 'not expired too early');
$policy->expireCarried('2027-04-01'); ok((float) $b27()->carried_forward_days, 0.0, 'unused carried days expire');
ok(is_string($policy->requestError($emp3, 'Casual Leave', '2026-12-28', 1.0, 0.0)), true, 'leave without balance refused');
ok($policy->requestError($emp3, 'Loss of Pay', '2026-12-28', 1.0, 0.0), null, 'loss of pay allowed without balance');

echo "\n8. Corrections, muster and payroll\n";
$clBefore = $balance($emp2, 'Casual Leave');
ok($mgmt->correct($emp2, $D(2), 'CL', null, null, 'Phoned in', $hr), null, 'HR marks casual leave');
ok([$code($emp2, $D(2)), $clBefore - $balance($emp2, 'Casual Leave')], ['CL', 1.0], 'muster shows it and leave is used');
ok($mgmt->correct($emp2, $D(2), 'P', '09:00', '18:00', 'Was present', $hr), null, 'HR corrects to present');
ok([$code($emp2, $D(2)), $clBefore - $balance($emp2, 'Casual Leave')], ['P', 0.0], 'leave is given back');
ok(count($mgmt->corrections(null, $D(1), $D(30), $emp2)), 2, 'both changes are in the history');
ok(is_string($mgmt->correct($emp3, $D(6), 'CL', null, null, 'x', $hr)), true, 'leave without balance cannot be marked');
$lopBefore = $att->getLopDays($emp, $D(1), $D(30));
$mgmt->correct($emp, $D(2), 'LOP', null, null, 'Unauthorised', $hr);
ok($att->getLopDays($emp, $D(1), $D(30)) - $lopBefore, 1.0, 'correction adds a loss-of-pay day');

$_SESSION = ['user_id' => $uid['admin'], 'user_role' => 'admin', 'role_name' => 'admin', 'role_id' => $roles['admin'], 'csrf_token' => 'x', 'last_activity' => time()];
require_once APPROOT . '/controllers/PayrollController.php';
$pay = new PayrollController();
$q("INSERT IGNORE INTO payroll_runs (month_year, status) VALUES (?, 'generated')", [$M]);
$calc = new ReflectionMethod($pay, 'recalculateRunForMonth');
$calc->setAccessible(true);
$slip = fn() => $q('SELECT d.* FROM payroll_details d JOIN payroll_runs r ON r.payroll_run_id = d.payroll_run_id JOIN employees e ON e.employee_id = d.employee_id WHERE r.month_year = ? AND e.user_id = ?', [$M, $emp])->fetch(PDO::FETCH_OBJ);
$calc->invoke($pay, $M); $first = $slip();
ok([(float) $first->overtime_hours, (int) $first->late_marks], [1.0, 3], 'payroll records overtime and late marks');
$mgmt->correct($emp, $D(2), 'P', '09:00', '18:00', 'Restored', $hr);
$calc->invoke($pay, $M);
ok((float) $slip()->net_salary > (float) $first->net_salary, true, 'removing the loss-of-pay day raises net pay');
$q("UPDATE payroll_runs SET status = 'approved' WHERE month_year = ?", [$M]);
ok(is_string($mgmt->correct($emp, $D(2), 'A', null, null, 'Late change', $hr)), true, 'approved payroll months are read-only');
$q("UPDATE payroll_runs SET status = 'generated' WHERE month_year = ?", [$M]);

echo "\n9. Real check-in and check-out\n";
$cap = ['selfie_key' => 'x', 'lat' => null, 'lng' => null, 'accuracy' => null, 'device' => 'test', 'ip' => '127.0.0.1'];
$in = $att->checkIn($uid['outsider'], $cap); $mgmt->afterPunch($uid['outsider'], $in, false);
$out = $att->checkOut($uid['outsider'], $cap); $mgmt->afterPunch($uid['outsider'], $out, true);
ok([$in['ok'], $out['ok']], [true, true], 'employee checks in and out');
ok((int) $val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = 'Attendance corrected'", [$emp]) > 0, true, 'corrections notify the employee');
ok((int) $val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = 'Regularization request'", [$uid['manager']]) > 0, true, 'requests notify the manager');

$base = getenv('BASE_URL');
if ($base) {
    echo "\n10. Roles over HTTP\n";
    foreach (['hr', 'manager', 'emp', 'emp2', 'emp3'] as $k) { $q("INSERT IGNORE INTO attendance (user_id, work_date, login_at, status, attendance_status) VALUES (?, CURDATE(), NOW(), 'present', 'Approved')", [$uid[$k]]); }
    $jars = $tokens = [];
    $http = function (string $who, string $route, ?array $post = null) use (&$jars, &$tokens, $base) {
        $jars[$who] ??= tempnam(sys_get_temp_dir(), 'jar');
        $c = curl_init("{$base}/index.php?route={$route}");
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => $jars[$who], CURLOPT_COOKIEJAR => $jars[$who], CURLOPT_TIMEOUT => 30]);
        if ($post !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post + ['csrf_token' => $tokens[$who] ?? ''])); }
        $body = (string) curl_exec($c);
        $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        curl_close($c);
        if (preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $body, $m)) { $tokens[$who] = $m[1]; }
        return [$status, $body];
    };
    foreach (['admin', 'hr', 'manager', 'emp'] as $k) {
        $http($k, 'auth/login');
        [$s] = $http($k, 'auth/login', ['email' => "{$tag}_{$k}@example.test", 'password' => $password]);
        ok($s, 302, "{$k} signs in");
        $http($k, 'regularization/index'); // refreshes the token
    }
    $pages = ['attendance/dashboard', 'attendance/muster', 'attendance/overtime', 'roster/index', 'regularization/approvals', 'attendance/policy', 'leave_setup/index', 'attendance/calendar', 'regularization/index', 'leaves/index', 'attendance/index', 'attendance/report'];
    $allow = ['admin' => array_fill_keys($pages, 200), 'hr' => array_fill_keys($pages, 200),
        'manager' => ['attendance/policy' => 403, 'leave_setup/index' => 403] + array_fill_keys($pages, 200),
        'emp' => ['attendance/calendar' => 200, 'regularization/index' => 200, 'leaves/index' => 200, 'attendance/index' => 200, 'attendance/report' => 200] + array_fill_keys($pages, 403)];
    $allow['admin']['attendance/index'] = 302;
    foreach ($allow as $who => $list) {
        foreach ($list as $page => $want) {
            [$s, $body] = $http($who, $page);
            $bad = preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>:|Application Exception/', $body, $m) ? $m[0] : '';
            ok([$s, $bad], [$want, ''], "{$who} {$page} = {$want}");
        }
    }
    foreach (['attendance/calendar&view=week', 'attendance/calendar&view=day', "attendance/calendar&user_id={$emp}&month={$M}", 'roster/index&tab=shifts', 'roster/index&tab=weekoffs', 'roster/index&tab=holidays', 'leave_setup/index&tab=credit', 'leave_setup/index&tab=history', "attendance/dashboard&from={$D(1)}&to={$D(30)}", "attendance/muster&month={$M}", "attendance/overtime&month={$M}", 'leaves/balances', 'leaves/approvals', 'leaves/calendar'] as $page) {
        [$s, $body] = $http('hr', $page);
        ok([$s, preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>:|Application Exception/', $body)], [200, 0], "hr {$page}");
    }
    [$s, $body] = $http('admin', 'settings/index');
    ok([$s, preg_match('/(Warning|Notice|Fatal error)<\/b>:|Application Exception/', $body)], [200, 0], 'admin settings page');
    foreach (['muster' => 'PK', 'dashboard' => 'PK', 'overtime' => 'PK'] as $what => $magic) {
        [$s, $body] = $http('hr', "attendance/export/{$what}&month={$M}&format=xlsx"); ok(str_contains($body, "\r\n\r\n{$magic}"), true, "{$what} Excel");
        [$s, $body] = $http('hr', "attendance/export/{$what}&month={$M}&format=pdf"); ok(str_contains($body, '%PDF-1.4'), true, "{$what} PDF");
    }
    $can = function (string $who, string $day) use ($http, $emp2) {
        [, $body] = $http($who, "attendance/calendar&view=day&date={$day}&user_id={$emp2}");
        return preg_match('/data-can="([a-z ]*)"/', $body, $m) ? $m[1] : null;
    };
    ok([$can('hr', $D(9)), $can('manager', date('Y-m-d')), $can('manager', $D(9))], ['correct shift weekoff', 'shift', ''], 'day dialog offers each role only its own actions');
    [, $body] = $http('manager', 'attendance/muster');
    ok([str_contains($body, "{$tag} emp2"), str_contains($body, "{$tag} outsider")], [true, false], 'manager muster shows only the team');
    [, $body] = $http('manager', 'attendance/report');
    ok(str_contains($body, "{$tag} outsider"), false, 'manager report shows only the team');
    [$s] = $http('emp', "attendance/history&user_id={$emp2}&date={$D(2)}"); ok($s, 403, "employee cannot read a colleague's history");
    $today = date('Y-m-d');
    $fix = ['user_id' => $emp2, 'work_date' => $D(9), 'code' => 'P', 'reason' => 'test'];
    $count = fn(string $t) => (int) $val("SELECT COUNT(*) FROM {$t}");
    foreach ([['emp', 'attendance/correct', $fix, 'attendance_corrections'], ['manager', 'attendance/correct', $fix, 'attendance_corrections'],
              ['hr', 'attendance/correct', ['user_id' => $hr] + $fix, 'attendance_corrections'],
              ['emp', 'roster/assign', ['user_ids' => [$emp2], 'shift_ids' => [$s1], 'from' => $today], 'shift_assignments'],
              ['manager', 'roster/assign', ['user_ids' => [$uid['outsider']], 'shift_ids' => [$s1], 'from' => $today], 'shift_assignments'],
              ['manager', 'roster/weekOff', ['user_ids' => [$emp2], 'days' => [1], 'from' => $today], 'employee_week_offs'],
              ['manager', 'roster/setDay', ['user_id' => $emp2, 'work_date' => $today, 'day_type' => 'week_off'], 'attendance_day_overrides'],
              ['manager', 'roster/saveHoliday', ['holiday_name' => 'x', 'holiday_date' => '2027-06-01'], 'holidays'],
              ['manager', 'roster/saveShift', ['name' => "{$tag} x"] + $shiftIn, 'shifts'],
              ['manager', 'leave_setup/credit', ['user_ids' => [$emp2], 'leave_type' => 'Sick Leave', 'days' => 1, 'reason' => 'x'], 'employee_leave_transactions'],
              ['emp', 'leave_setup/saveType', ['name' => 'x', 'code' => 'XX'], 'leave_types']] as [$who, $route, $post, $table]) {
        $n = $count($table);
        [$s] = $http($who, $route, $post);
        ok([$s, $count($table)], [403, $n], "{$who} is refused {$route}");
    }
    $n = $count('shift_assignments');
    $http('manager', 'roster/assign', ['user_ids' => [$emp2], 'shift_ids' => [$s1], 'from' => $D(1)]);
    ok($count('shift_assignments'), $n, 'manager cannot change a past shift');
    $http('manager', 'roster/assign', ['user_ids' => [$emp2], 'shift_ids' => [$s1], 'from' => $today]);
    ok($count('shift_assignments'), $n + 1, 'manager changes a team shift from today');
    $n = $count('attendance_corrections'); $http('hr', 'attendance/correct', $fix); ok($count('attendance_corrections'), $n + 1, 'HR corrects the muster');
    $tokens['hr'] = 'wrong'; [$s] = $http('hr', 'attendance/correct', $fix); ok($s, 403, 'a missing security token is refused');
    $http('emp', 'regularization/submit', ['type' => 'early_logout', 'work_date' => $today, 'minutes' => 30, 'reason' => 'Appointment']);
    $id = (int) $val('SELECT MAX(request_id) FROM attendance_requests WHERE user_id = ?', [$emp]);
    [$s] = $http('emp', "regularization/decide/{$id}", ['decision' => 'approve']); ok($s, 403, 'employee cannot approve their own request');
    $http('manager', "regularization/decide/{$id}", ['decision' => 'approve']);
    ok($val('SELECT status FROM attendance_requests WHERE request_id = ?', [$id]), 'manager_approved', 'manager approval goes to HR, never final');
    $http('emp', 'leaves/apply', ['leave_type' => 'Paid Leave', 'from_date' => '2027-01-05', 'to_date' => '2027-01-06', 'reason' => 'Family', 'is_emergency' => 1]); // Casual Leave ends with 2026
    ok((float) $val("SELECT pending_days FROM employee_leave_balances WHERE user_id = ? AND leave_type_name = 'Paid Leave' AND leave_year = 2027", [$emp]), 2.0, 'January leave is held against 2027, not 2026');
    array_map('unlink', $jars);
}
echo "\n  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed ? 1 : 0);
