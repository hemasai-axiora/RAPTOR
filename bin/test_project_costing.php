<?php
/**
 * Project costing, OPEX, timesheet reports — offline tests.
 * The money rules run without a database; the ledger queries run against an in-memory SQLite copy of their tables.
 */

declare(strict_types=1);

define('APPROOT', dirname(__DIR__) . '/app');
foreach (['core/Database', 'core/Model', 'services/ProjectCostService', 'services/TimesheetService', 'models/ProjectFinance', 'models/Expense'] as $f) {
    require_once APPROOT . "/{$f}.php";
}

$passed = $failed = 0;
function eq($got, $want, string $label): void {
    global $passed, $failed;
    $same = is_float($got) || is_float($want) ? $got !== null && $want !== null && abs($got - $want) < 0.001 : $got === $want;
    if ($same) { $passed++; return; }
    $failed++;
    echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$S = 'ProjectCostService';

echo "=== PROJECT COSTING, OPEX & TIMESHEET REPORT TESTS ===\n";

echo "[1] Hourly rate\n";
eq($S::rateOn('2026-06-15', [], 88000.0, [], 176.0), 500.0, 'salary / monthly hours');
eq($S::rateOn('2026-06-15', ['2026-06-01' => '650.00'], 88000.0, [], 176.0), 650.0, 'a set rate wins over the salary');
eq($S::rateOn('2026-05-31', ['2026-06-01' => '650.00'], 88000.0, [], 176.0), 500.0, 'a rate does not apply before its start date');
eq($S::rateOn('2026-08-01', ['2026-07-01' => 700, '2026-06-01' => 650], null, [], 176.0), 700.0, 'the latest started rate applies');
eq($S::rateOn('2026-06-15', [], null, [], 176.0), null, 'no rate and no salary is unknown, not zero');
eq($S::rateOn('2026-06-15', [], 0.0, [], 176.0), null, 'zero salary is unknown');
eq($S::rateOn('2026-06-15', [], 88000.0, [], 0.0), null, 'zero monthly hours does not divide');
eq($S::rateOn('2026-03-01', [], 88000.0, ['2026-04-01' => 70400.0], 176.0), 400.0, 'work before a raise keeps the old salary');
eq($S::rateOn('2026-04-01', [], 88000.0, ['2026-04-01' => 70400.0], 176.0), 500.0, 'the raise counts from its own day');
eq($S::salaryOn('2026-01-01', 90000.0, ['2026-04-01' => 70000.0, '2026-02-01' => 60000.0]), 60000.0, 'two raises: the earliest later one decides');
eq($S::labourCost(90, 500.0), 750.0, '1.5 hours x 500');
eq($S::labourCost(90, null), 0.0, 'missing rate costs nothing');

echo "[2] Project figures\n";
$p = fn($b, $e, $m, $a) => ['budget' => $b, 'estimated_cost' => $e, 'markup' => $m, 'agreed_price' => $a];
$f = $S::figures($p(100000.0, 80000.0, 25.0, null), 30000.0, 10000.0);
eq($f['actual_cost'], 40000.0, 'total cost = employee cost + project expenses');
eq($f['remaining'], 60000.0, 'remaining budget');
eq($f['utilization'], 40.0, 'utilization %');
eq($f['estimated_price'], 100000.0, 'selling price = cost x (1 + markup)');
eq($f['estimated_profit'], 20000.0, 'estimated profit');
eq($f['estimated_margin'], 20.0, 'margin is on the price, not the cost');
eq($f['actual_profit'], 60000.0, 'actual profit = revenue - total cost');
eq($f['price_at_actual'], 50000.0, 'markup on the actual cost');
eq($f['profit_variance'], 40000.0, 'actual against estimated profit');
$f = $S::figures($p(100000.0, null, 25.0, 110000.0), 120000.0, 0.0);
eq($f['estimated_cost'], 100000.0, 'blank estimate uses the budget');
eq($f['revenue'], 110000.0, 'agreed price replaces the quoted price');
eq($f['actual_profit'], -10000.0, 'a loss is negative');
eq($f['remaining'], -20000.0, 'over budget is negative');
eq($f['over_budget'], true, 'over budget flag');
eq($f['utilization'], 120.0, 'utilization can pass 100%');
foreach ([null, 0.0] as $budget) {
    $f = $S::figures($p($budget, null, null, null), 500.0, 0.0);
    eq($f['utilization'], null, 'no division by a missing or zero budget');
    eq($f['actual_profit'], null, 'no price means no profit figure');
    eq($f['estimated_margin'], null, 'no margin without a price');
}
eq($S::figures($p(0.0, null, 20.0, null), 0.0, 0.0)['estimated_margin'], null, 'zero price has no margin');
eq($S::figures($p(null, null, 20.0, 5000.0), 1000.0, 0.0)['actual_profit'], 4000.0, 'agreed price works without an estimate');
eq($S::sellingPrice(1000.0, 0.0), 1000.0, '0% markup sells at cost');

echo "[3] Totals\n";
$t = $S::totals([$S::figures($p(1000.0, null, 10.0, null), 500.0, 0.0), $S::figures($p(null, null, null, null), 9000.0, 0.0), $S::figures($p(0.0, null, null, null), 0.0, 100.0)]);
eq($t['actual_cost'], 9600.0, 'cost of every project');
eq($t['utilization'], 50.0, 'projects without a budget do not distort utilization');
eq($t['without_budget'], 2, 'missing and zero budgets are counted');
eq($t['without_revenue'], 2, 'projects without a price are counted');
eq($t['estimated_profit'], 100.0, 'profit adds up priced projects only');
eq($S::totals([])['utilization'], null, 'no projects');

echo "[4] Recurring dates\n";
eq($S::occurrences('2026-01-31', 'monthly', null, '2026-01-31', '2026-04-30'), ['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30'], 'month ends');
eq($S::occurrences('2026-11-15', 'quarterly', null, '2026-01-01', '2027-06-01'), ['2026-11-15', '2027-02-15', '2027-05-15'], 'quarterly over a year end');
eq($S::occurrences('2024-02-29', 'yearly', null, '2024-01-01', '2026-12-31'), ['2024-02-29', '2025-02-28', '2026-02-28'], 'leap day');
eq($S::occurrences('2026-01-01', 'monthly', '2026-02-15', '2026-01-01', '2026-12-31'), ['2026-01-01', '2026-02-01'], 'stops at the end date');
eq($S::occurrences('2026-05-01', 'monthly', null, '2026-01-01', '2026-04-30'), [], 'not started');
eq($S::occurrences('2026-05-01', 'weekly', null, '2026-01-01', '2027-01-01'), [], 'unknown frequency');
eq($S::monthlyEquivalent(12000.0, 'yearly'), 1000.0, 'yearly per month');

echo "[5] Input and display\n";
eq($S::parseAmount('1,25,000.50'), 125000.5, 'grouped amount');
eq($S::parseAmount(''), null, 'blank');
foreach (['-5', '1.234', 'abc', '1e5', '1234567890123'] as $bad) { eq($S::parseAmount($bad), false, "rejects {$bad}"); }
$e = ['title' => 'Rent', 'category' => 'rent', 'amount' => 100.0, 'expense_date' => '2026-06-01'];
eq($S::validateExpense($e, '2026-06-01'), null, 'valid expense');
foreach ([['title' => ''], ['category' => 'travel'], ['amount' => 0.0], ['amount' => false], ['amount' => null], ['expense_date' => '2026-06-02'], ['expense_date' => '2026-02-30']] as $bad) {
    eq(is_string($S::validateExpense($bad + $e, '2026-06-01')), true, 'rejects ' . json_encode($bad));
}
$r = $e + ['frequency' => 'monthly', 'start_date' => '2026-06-01', 'end_date' => ''];
eq($S::validateRecurring($r, '2026-06-01'), null, 'valid schedule');
foreach ([['frequency' => 'daily'], ['start_date' => '2001-01-01'], ['end_date' => '2026-05-31']] as $bad) { eq(is_string($S::validateRecurring($bad + $r, '2026-06-01')), true, 'rejects ' . json_encode($bad)); }
eq(is_string($S::validateFinance(['budget' => 1.0, 'estimated_cost' => null, 'agreed_price' => null, 'markup' => 1001.0])), true, 'markup limit');
eq($S::validateFinance(['budget' => 0.0, 'estimated_cost' => null, 'agreed_price' => null, 'markup' => null]), null, 'zero budget is allowed');
eq($S::money(1234567.5), '₹12,34,567.50', 'Indian grouping');
eq($S::money(-45000.0), '-₹45,000', 'negative');
eq($S::money(null), '—', 'unknown is a dash');

echo "[6] Ledger: nothing counted twice\n";
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
$db->sqliteCreateFunction('NOW', fn() => '2026-06-30 12:00:00', 0);
$db->exec("CREATE TABLE users (user_id INTEGER PRIMARY KEY, name TEXT);
    CREATE TABLE employees (employee_id INTEGER PRIMARY KEY, user_id INT, salary REAL);
    CREATE TABLE salary_revision_history (revision_id INTEGER PRIMARY KEY, employee_id INT, effective_date TEXT, previous_ctc REAL);
    CREATE TABLE settings (setting_key TEXT, setting_value TEXT);
    CREATE TABLE employee_cost_rates (user_id INT, effective_from TEXT, hourly_rate REAL);
    CREATE TABLE projects (project_id INTEGER PRIMARY KEY, name TEXT);
    CREATE TABLE tasks (task_id INTEGER PRIMARY KEY, title TEXT, project_id INT);
    CREATE TABLE timesheets (timesheet_id INTEGER PRIMARY KEY, user_id INT, status TEXT);
    CREATE TABLE timesheet_entries (entry_id INTEGER PRIMARY KEY, timesheet_id INT, task_id INT, project_id INT, work_date TEXT, project TEXT, task TEXT, description TEXT, minutes INT);
    CREATE TABLE task_checkins (checkin_id INTEGER PRIMARY KEY, task_id INT, user_id INT, project_id INT, timesheet_entry_id INT, minutes INT, note TEXT, created_at TEXT);
    CREATE TABLE recurring_expenses (recurring_id INTEGER PRIMARY KEY, project_id INT, category TEXT, title TEXT, vendor TEXT, amount REAL, frequency TEXT, start_date TEXT, end_date TEXT, post_from TEXT, is_active INT DEFAULT 1, created_by_user_id INT);
    CREATE TABLE expenses (expense_id INTEGER PRIMARY KEY, project_id INT, category TEXT, title TEXT, vendor TEXT, amount REAL, expense_date TEXT, notes TEXT, recurring_id INT, occurrence_date TEXT, created_by_user_id INT, voided_at TEXT, voided_by_user_id INT, UNIQUE (recurring_id, occurrence_date));
    INSERT INTO users VALUES (1, 'Asha'), (2, 'Ravi');
    INSERT INTO employees VALUES (1, 1, 17600), (2, 2, NULL);
    INSERT INTO projects VALUES (1, 'Alpha'), (2, 'Beta');
    INSERT INTO tasks VALUES (1, 'Build', 1);
    INSERT INTO timesheets VALUES (1, 1, 'approved'), (2, 2, 'draft'), (3, 1, 'rejected');
    INSERT INTO timesheet_entries VALUES (1, 1, 1, 1, '2026-06-01', 'Alpha', 'Build', '', 120), (2, 2, NULL, 1, '2026-06-02', 'Alpha', 'Test', '', 60),
        (3, 3, NULL, 1, '2026-06-09', 'Alpha', 'Sent back', '', 600), (4, 1, NULL, NULL, '2026-06-03', 'General Work', 'Mail', '', 30);
    INSERT INTO task_checkins VALUES (1, 1, 1, 1, 1, 120, 'in the sheet', '2026-06-01 10:00:00'), (2, 1, 1, 1, NULL, 60, 'week was closed', '2026-06-01 18:00:00');");
Database::setMockConnection($db);
$finance = new ProjectFinance();
$ledger = new Expense();
$project = (object) ['project_id' => 1, 'budget_amount' => '10000.00', 'estimated_cost' => null, 'markup_percent' => '50.00', 'agreed_price' => null];

eq($finance->minutesByProject([1, 2]), [1 => 240], 'a check-in already in a timesheet counts once; a rejected sheet does not count');
eq($finance->minutesInProject(1, 'user_id'), [1 => 180, 2 => 60], 'hours per employee');
eq(array_sum(array_map(fn($l) => (int) $l->minutes, $finance->timesheetLines('2026-06-01', '2026-06-30', null, []))), 270, 'report includes unlinked work');
eq(count($finance->timesheetLines('2026-06-01', '2026-06-30', [2], [])), 1, 'report is limited to the allowed employees');
$ledger->save(0, ['project_id' => 1, 'category' => 'infrastructure', 'title' => 'Server', 'vendor' => '', 'amount' => 1000.0, 'expense_date' => '2026-06-05', 'notes' => ''], 1);
$rent = $ledger->save(0, ['project_id' => null, 'category' => 'rent', 'title' => 'Office', 'vendor' => '', 'amount' => 5000.0, 'expense_date' => '2026-06-05', 'notes' => ''], 1);
$f = $finance->figuresFor([$project])[1];
eq($f['labour'], 300.0, '3 rated hours x 100');
eq($f['unrated_minutes'], 60, 'hours without a rate are reported');
eq($f['actual_cost'], 1300.0, 'project cost holds its own expense, not the office rent');
eq($ledger->opexTotal(), 5000.0, 'OPEX leaves out the project expense');
eq($ledger->opexTotal() + $ledger->projectTotal(), 6000.0, 'OPEX + project expenses = everything, once');
$ledger->save($rent, ['project_id' => 1, 'category' => 'rent', 'title' => 'Office', 'vendor' => '', 'amount' => 5000.0, 'expense_date' => '2026-06-05', 'notes' => ''], 1);
eq([$ledger->opexTotal(), $finance->expensesByProject([1])[1]], [0.0, 6000.0], 'moving an expense to a project moves the money');
eq($ledger->void($rent, 1), true, 'remove an expense');
eq($finance->expensesByProject([1])[1], 1000.0, 'a removed expense leaves the cost');
eq(count($ledger->search([], [])), 0, 'project expenses stay hidden without project access');

echo "[7] Recurring expenses post once\n";
$id = $ledger->saveRecurring(0, ['project_id' => null, 'category' => 'rent', 'title' => 'Rent', 'vendor' => '', 'amount' => 100.0, 'end_date' => '', 'frequency' => 'monthly', 'start_date' => '2026-01-31'], 1);
eq($ledger->postDue('2026-03-31'), 3, 'three dates are due');
eq($ledger->postDue('2026-03-31'), 0, 'a second run adds nothing');
eq($ledger->opexTotal(), 300.0, 'three months of rent');
$one = (int) $db->query('SELECT MAX(expense_id) FROM expenses')->fetchColumn();
$ledger->void($one, 1);
eq($ledger->postDue('2026-03-31'), 0, 'a removed occurrence is not posted again');
$db->exec("UPDATE expenses SET expense_date = '2026-02-10' WHERE occurrence_date = '2026-02-28'");
eq($ledger->postDue('2026-03-31'), 0, 'moving the date of an occurrence does not post it again');
try { $db->exec("INSERT INTO expenses (recurring_id, occurrence_date, amount) VALUES ({$id}, '2026-01-31', 1)"); $dup = true; } catch (PDOException $x) { $dup = false; }
eq($dup, false, 'the unique key refuses a duplicate');
$ledger->setRecurringActive($id, false, '2026-04-01');
eq($ledger->postDue('2026-05-31'), 0, 'paused');

echo "[8] Timesheet report\n";
$cols = TimesheetService::reportColumns('week', '2026-06-03');
eq([count($cols), $cols[0]['from'], $cols[6]['to']], [7, '2026-06-01', '2026-06-07'], 'week columns');
$cols = TimesheetService::reportColumns('month', '2026-07-15');
eq([$cols[0]['from'], $cols[0]['to'], end($cols)['to']], ['2026-07-01', '2026-07-05', '2026-07-31'], 'month columns stay inside the month');
$lines = $finance->timesheetLines('2026-06-01', '2026-06-30', null, []);
$cols = TimesheetService::reportColumns('month', '2026-06-01');
foreach (['employee', 'project'] as $group) {
    $t = TimesheetService::reportTable($lines, $cols, $group);
    eq([$t['total'], array_sum($t['cells']), array_sum(array_column($t['groups'], 'total'))], [270, 270, 270], "by {$group}: rows, columns and total agree");
}
$t = TimesheetService::reportTable($lines, $cols, 'project');
eq([$t['groups']['p1']['total'], $t['groups']['p1']['rows']['u1']['total']], [240, 180], 'project > employee hours');

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed === 0 ? 0 : 1);
