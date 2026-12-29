<?php
/**
 * Project costing against a DISPOSABLE MySQL database: what the offline suite cannot cover.
 * Everything runs in one transaction that is rolled back.
 *   COSTING_E2E_DB=<database name> php bin/test_project_costing_e2e.php
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/config/config.php';
if (getenv('COSTING_E2E_DB') !== DB_NAME || in_array(DB_HOST, ['raptor-db', 'db'], true)) { fwrite(STDERR, "Refusing to run: set COSTING_E2E_DB to the name of a disposable database.\n"); exit(2); }
spl_autoload_register(function (string $c): void { foreach (['core', 'models', 'services'] as $d) { if (is_file($f = APPROOT . "/{$d}/{$c}.php")) { require_once $f; return; } } });
$db = Database::getInstance()->getConnection();
$passed = $failed = 0;
function ok($got, $want, string $label): void {
    global $passed, $failed;
    if ($got == $want) { $passed++; echo "  [PASS] {$label}\n"; return; }
    $failed++; echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$q = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); return $s; };
$tasks = new Task(); // its schema check runs DDL, which would end the transaction
$db->beginTransaction();
$q('DELETE FROM expenses'); $q('DELETE FROM recurring_expenses');
$q("UPDATE tasks SET status = 'completed'"); $q("UPDATE projects SET status = 'completed'");
$role = fn(string $r) => (int) $q('SELECT role_id FROM roles WHERE role_name = ?', [$r])->fetchColumn();
$user = function (string $n, string $r) use ($q, $db, $role) { $q("INSERT INTO users (role_id, name, email, password, status) VALUES (?, ?, ?, 'x', 'active')", [$role($r), $n, uniqid($n) . '@example.test']); return (int) $db->lastInsertId(); };
[$boss, $dev, $outsider] = [$user('Boss', 'manager'), $user('Dev', 'employee'), $user('Out', 'employee')];

$projects = new Project();
$pid = (int) $projects->createProject(['name' => 'E2E ' . uniqid(), 'code' => '', 'client_name' => '', 'description' => '', 'manager_user_id' => $boss, 'team_id' => 0, 'status' => 'active', 'start_date' => '2026-06-01', 'end_date' => '2026-07-02', 'budget_hours' => ''], $boss);
$projects->addMember($pid, $dev, '', $boss);
$finance = new ProjectFinance(); $expenses = new Expense();

echo "[1] Hours and cost\n";
$finance->saveRate($dev, 200.0, '2026-06-01', $boss); $finance->saveRate($dev, 300.0, '2026-06-10', $boss); $finance->saveRate($dev, 400.0, '2026-06-10', $boss);
$ts = new Timesheet();
$sheet = $ts->getOrCreateSheet($dev, '2026-06-01', '2026-06-07');
$ts->addEntry((int) $sheet->timesheet_id, ['project_id' => $pid, 'work_date' => '2026-06-02', 'project' => 'E2E', 'task' => 'Build', 'description' => '', 'minutes' => 120, 'billable' => 1]);
$sheet = $ts->getOrCreateSheet($dev, '2026-06-08', '2026-06-14');
$ts->addEntry((int) $sheet->timesheet_id, ['project_id' => $pid, 'work_date' => '2026-06-11', 'project' => 'E2E', 'task' => 'Build', 'description' => '', 'minutes' => 60, 'billable' => 1]);
$finance->saveFinance($pid, ['budget' => 10000.0, 'estimated_cost' => 8000.0, 'markup' => 25.0, 'agreed_price' => null]);
$expenses->save(0, ['project_id' => $pid, 'category' => 'infrastructure', 'title' => 'Server', 'vendor' => '', 'amount' => 200.0, 'expense_date' => '2026-06-03', 'notes' => ''], $boss);
$f = $finance->figuresFor([$projects->getProject($pid)])[$pid];
ok([$f['minutes'], $f['labour'], $f['actual_cost'], $f['utilization'], $f['estimated_profit'], $f['actual_profit']], [180, 800.0, 1000.0, 10.0, 2000.0, 9000.0], 'each day uses the rate of that day; saving a rate twice replaces it');
ok((int) $projects->getMembers($pid)[0]->logged_minutes + (int) ($projects->getMembers($pid)[1]->logged_minutes ?? 0), 180, 'members show the same hours');

echo "[2] OPEX report and recurring expenses\n";
$id = $expenses->saveRecurring(0, ['project_id' => null, 'category' => 'rent', 'title' => 'Rent', 'vendor' => '', 'amount' => 100.0, 'end_date' => '', 'frequency' => 'monthly', 'start_date' => '2026-01-05'], $boss);
ok([$expenses->postDue('2026-03-10'), $expenses->postDue('2026-03-10')], [3, 0], 'posts once');
$expenses->setRecurringActive($id, false, '2026-03-10');
$expenses->setRecurringActive($id, true, '2026-06-01');
ok($expenses->postDue('2026-06-10'), 1, 'resuming skips the dates missed while paused');
$r = $expenses->yearReport(2026);
ok([$r['totals']['rent'], $r['totals']['opex'], $r['totals']['project'], $r['months'][6]['opex'], $r['months'][6]['project']], [400.0, 400.0, 200.0, 100.0, 200.0], 'year report keeps OPEX and project expenses apart');
ok([(int) $expenses->yearTotals()[0]->y, (float) $expenses->yearTotals()[0]->opex], [2026, 400.0], 'yearly totals');

echo "[3] Deadlines\n";
$task = (int) $projects->addTask($pid, ['assigned_to_user_id' => $dev, 'title' => 'Late', 'description' => '', 'priority' => 'high', 'deadline' => '2026-06-30 10:00:00', 'estimated_hours' => 1], $boss);
$dl = new ProjectDeadline();
$dl->addMilestone($pid, 'Beta', '2026-07-01', $boss);
$count = fn(int $u, string $t) => (int) $q('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = ?', [$u, $t])->fetchColumn();
$dl->notify('2026-06-29 12:00:00');
ok($dl->notify('2026-06-29 13:00:00'), 0, 'the same warning is not sent again');
ok([$count($dev, 'Task Due Soon'), $count($dev, 'Milestone Due Soon'), $count($boss, 'Project Due Soon'), $count($outsider, 'Milestone Due Soon')], [1, 1, 1, 0], 'warnings reach the people concerned only');
$dl->notify('2026-06-30 11:00:00');
ok([$count($dev, 'Task Deadline Missed'), $count($boss, 'Task Deadline Missed')], [1, 1], 'a missed task reaches the assignee and the manager');
$before = (int) $q('SELECT COUNT(*) FROM tasks')->fetchColumn();
$tasks->carryForwardIncomplete('2026-07-01');
ok((int) $q('SELECT COUNT(*) FROM tasks')->fetchColumn(), $before, 'a project task is not copied out of its project');
$q("UPDATE projects SET status = 'cancelled' WHERE project_id = ?", [$pid]);
ok($dl->notify('2026-07-03 09:00:00'), 0, 'a cancelled project is quiet');

$db->rollBack();
echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
