<?php
/**
 * ProjectFinance Model — man-hours, employee cost and profitability per project.
 *
 * Man-hours have one source, the ledger below: every timesheet entry linked to a project, plus hourly
 * check-ins that never reached a timesheet (the week was already submitted). A check-in that did reach the
 * timesheet is counted there only. Entries on a rejected timesheet are left out until it is submitted again.
 *
 * Queries here throw on failure: a money figure must never silently turn into zero.
 */

if (!class_exists('ProjectCostService')) {
    require_once APPROOT . '/services/ProjectCostService.php';
}
if (!class_exists('TimesheetService')) {
    require_once APPROOT . '/services/TimesheetService.php';
}

class ProjectFinance extends Model {

    private const LEDGER = "(SELECT te.project_id, te.task_id, ts.user_id, te.work_date, te.minutes, te.project AS project_text, te.task AS task_title,
                                    te.description AS details, ts.status AS sheet_status
                             FROM timesheet_entries te JOIN timesheets ts ON ts.timesheet_id = te.timesheet_id
                             WHERE ts.status <> 'rejected'
                             UNION ALL
                             SELECT c.project_id, c.task_id, c.user_id, DATE(c.created_at), c.minutes, '', t.title, c.note, 'update only'
                             FROM task_checkins c JOIN tasks t ON t.task_id = c.task_id
                             WHERE c.timesheet_entry_id IS NULL)";

    private ?array $rateData = null;

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** IN-list with bound values; an empty list matches nothing. */
    private static function in(array $ids, array &$params): string {
        $ids = array_values(array_unique(array_map('intval', $ids))) ?: [0];
        array_push($params, ...$ids);
        return implode(',', array_fill(0, count($ids), '?'));
    }

    // ---------------- Man-hours ----------------

    /** @return array<int, int> project_id => minutes */
    public function minutesByProject(array $projectIds): array {
        $p = [];
        $in = self::in($projectIds, $p);
        return array_map('intval', $this->run('SELECT l.project_id, SUM(l.minutes) FROM ' . self::LEDGER . " l WHERE l.project_id IN ({$in}) GROUP BY l.project_id", $p)
            ->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Hours inside one project per user_id or per task_id. @return array<int, int> */
    public function minutesInProject(int $projectId, string $by): array {
        $by = $by === 'task_id' ? 'task_id' : 'user_id';
        return array_map('intval', $this->run("SELECT l.{$by}, SUM(l.minutes) FROM " . self::LEDGER . " l WHERE l.project_id = ? AND l.{$by} IS NOT NULL GROUP BY l.{$by}", [$projectId])
            ->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Timesheet lines between two dates. $userIds null = everyone; hours on $projectIds are always included.
     */
    public function timesheetLines(string $from, string $to, ?array $userIds, array $projectIds): array {
        $p = [$from, $to];
        $sql = 'SELECT l.*, u.name AS employee_name, COALESCE(p.name, NULLIF(l.project_text, \'\'), \'General Work\') AS project_name
                FROM ' . self::LEDGER . ' l JOIN users u ON u.user_id = l.user_id LEFT JOIN projects p ON p.project_id = l.project_id
                WHERE l.work_date BETWEEN ? AND ?';
        if ($userIds !== null) {
            $sql .= ' AND (l.user_id IN (' . self::in($userIds, $p) . ') OR l.project_id IN (' . self::in($projectIds, $p) . '))';
        }
        return $this->run($sql . ' ORDER BY l.work_date DESC, u.name ASC', $p)->fetchAll(PDO::FETCH_OBJ);
    }

    // ---------------- Employee cost ----------------

    /**
     * Hours and employee cost per project.
     * @return array<int, array{minutes: int, cost: float, unrated_minutes: int, people: array<int, array{name: string, minutes: int, cost: float, unrated_minutes: int}>}>
     */
    public function labour(array $projectIds): array {
        $p = [];
        $in = self::in($projectIds, $p);
        $rows = $this->run('SELECT l.project_id, l.user_id, u.name, l.work_date, SUM(l.minutes) AS minutes
                            FROM ' . self::LEDGER . " l JOIN users u ON u.user_id = l.user_id
                            WHERE l.project_id IN ({$in}) GROUP BY l.project_id, l.user_id, u.name, l.work_date ORDER BY u.name", $p)->fetchAll(PDO::FETCH_OBJ);
        // Add up the minutes that share a rate before pricing them, so rounding never builds up day by day.
        $groups = [];
        foreach ($rows as $r) {
            $rate = $this->rateOn((int) $r->user_id, $r->work_date);
            $key = $rate === null ? 'none' : (string) $rate;
            $g = &$groups[(int) $r->project_id][(int) $r->user_id];
            $g['name'] = $r->name;
            $g['rates'][$key] = ($g['rates'][$key] ?? 0) + (int) $r->minutes;
            unset($g);
        }
        $out = [];
        foreach ($groups as $pid => $people) {
            $sum = ['minutes' => 0, 'cost' => 0.0, 'unrated_minutes' => 0, 'people' => []];
            foreach ($people as $uid => $g) {
                $one = ['name' => $g['name'], 'minutes' => array_sum($g['rates']), 'cost' => 0.0, 'unrated_minutes' => $g['rates']['none'] ?? 0];
                foreach ($g['rates'] as $rate => $minutes) {
                    $one['cost'] += ProjectCostService::labourCost($minutes, $rate === 'none' ? null : (float) $rate);
                }
                $sum['people'][$uid] = $one;
                foreach (['minutes', 'cost', 'unrated_minutes'] as $k) { $sum[$k] += $one[$k]; }
            }
            $out[$pid] = $sum;
        }
        return $out;
    }

    public function monthlyHours(): float {
        $v = $this->run("SELECT setting_value FROM settings WHERE setting_key = 'projects.monthly_hours'")->fetchColumn();
        return is_numeric($v) && (float) $v > 0 ? (float) $v : ProjectCostService::DEFAULT_MONTHLY_HOURS;
    }

    public function rateOn(int $userId, string $date): ?float {
        $d = $this->rateData ??= $this->loadRates();
        return ProjectCostService::rateOn($date, $d['rates'][$userId] ?? [], $d['salary'][$userId] ?? null, $d['revisions'][$userId] ?? [], $d['hours']);
    }

    private function loadRates(): array {
        $d = ['rates' => [], 'salary' => [], 'revisions' => [], 'hours' => $this->monthlyHours()];
        foreach ($this->run('SELECT user_id, effective_from, hourly_rate FROM employee_cost_rates') as $r) {
            $d['rates'][(int) $r->user_id][$r->effective_from] = (float) $r->hourly_rate;
        }
        foreach ($this->run('SELECT user_id, salary FROM employees WHERE salary IS NOT NULL') as $r) {
            $d['salary'][(int) $r->user_id] = (float) $r->salary;
        }
        // Several revisions can share one date: the first of them holds the salary before that day.
        foreach ($this->run('SELECT e.user_id, h.effective_date, h.previous_ctc FROM salary_revision_history h
                             JOIN employees e ON e.employee_id = h.employee_id ORDER BY h.revision_id DESC') as $r) {
            $d['revisions'][(int) $r->user_id][$r->effective_date] = (float) $r->previous_ctc;
        }
        return $d;
    }

    /** Active employees with today's rate and where it comes from. */
    public function rateList(string $today): array {
        $rows = $this->run("SELECT u.user_id, u.name, r.role_name,
                                   (SELECT MAX(c.effective_from) FROM employee_cost_rates c WHERE c.user_id = u.user_id AND c.effective_from <= ?) AS set_from,
                                   (SELECT MIN(c.effective_from) FROM employee_cost_rates c WHERE c.user_id = u.user_id AND c.effective_from > ?) AS next_from
                            FROM users u JOIN roles r ON r.role_id = u.role_id WHERE u.status = 'active' ORDER BY u.name", [$today, $today])->fetchAll(PDO::FETCH_OBJ);
        foreach ($rows as $r) {
            $r->rate = $this->rateOn((int) $r->user_id, $today);
            $r->source = $r->set_from ? 'set' : ($r->rate !== null ? 'salary' : 'missing');
        }
        return $rows;
    }

    public function saveRate(int $userId, float $rate, string $from, int $byUserId): void {
        $this->run('INSERT INTO employee_cost_rates (user_id, hourly_rate, effective_from, set_by_user_id) VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE hourly_rate = VALUES(hourly_rate), set_by_user_id = VALUES(set_by_user_id)',
            [$userId, number_format($rate, 2, '.', ''), $from, $byUserId]);
        $this->rateData = null;
    }

    public function saveMonthlyHours(float $hours): void {
        $this->run("INSERT INTO settings (setting_key, setting_value) VALUES ('projects.monthly_hours', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [(string) $hours]);
        $this->rateData = null;
    }

    // ---------------- Figures ----------------

    /** @return array<int, float> project_id => expenses assigned to it */
    public function expensesByProject(array $projectIds): array {
        $p = [];
        $in = self::in($projectIds, $p);
        return array_map('floatval', $this->run("SELECT project_id, SUM(amount) FROM expenses WHERE voided_at IS NULL AND project_id IN ({$in}) GROUP BY project_id", $p)
            ->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Financial figures for project rows that carry the budget columns.
     * @return array<int, array> project_id => ProjectCostService::figures() + minutes, unrated_minutes, people
     */
    public function figuresFor(array $projects): array {
        $ids = array_map(fn($p) => (int) $p->project_id, $projects);
        $labour = $this->labour($ids);
        $expenses = $this->expensesByProject($ids);
        $num = fn($v) => $v === null ? null : (float) $v;
        $out = [];
        foreach ($projects as $p) {
            $id = (int) $p->project_id;
            $l = $labour[$id] ?? ['minutes' => 0, 'cost' => 0.0, 'unrated_minutes' => 0, 'people' => []];
            $budgetHours = isset($p->budget_hours) && $p->budget_hours !== null && (float) $p->budget_hours > 0 ? (float) $p->budget_hours : null;
            $actualHours = round($l['minutes'] / 60, 2);
            $hoursUtil = ProjectCostService::ratio($actualHours, $budgetHours);
            $overHours = $budgetHours !== null && $actualHours > $budgetHours;
            $fig = ProjectCostService::figures([
                'budget'         => $num($p->budget_amount),
                'estimated_cost' => $num($p->estimated_cost),
                'markup'         => $num($p->markup_percent),
                'agreed_price'   => $num($p->agreed_price),
            ], $l['cost'], $expenses[$id] ?? 0.0);
            $limitStatus = ($fig['over_budget'] || $overHours)
                ? 'exceeding'
                : ((($fig['utilization'] !== null && $fig['utilization'] >= 85) || ($hoursUtil !== null && $hoursUtil >= 85))
                    ? 'near'
                    : (($fig['budget'] !== null || $budgetHours !== null) ? 'within' : 'unset'));
            $out[$id] = $fig + [
                'minutes'           => $l['minutes'],
                'unrated_minutes'   => $l['unrated_minutes'],
                'people'            => $l['people'],
                'budget_hours'      => $budgetHours,
                'actual_hours'      => $actualHours,
                'hours_remaining'   => $budgetHours !== null ? round($budgetHours - $actualHours, 2) : null,
                'hours_utilization' => $hoursUtil,
                'over_hours'        => $overHours,
                'limit_status'      => $limitStatus,
            ];
        }
        return $out;
    }

    /** @param array{budget: ?float, estimated_cost: ?float, markup: ?float, agreed_price: ?float, budget_hours?: ?float} $f */
    public function saveFinance(int $projectId, array $f): void {
        if (array_key_exists('budget_hours', $f)) {
            $this->run('UPDATE projects SET budget_amount = ?, estimated_cost = ?, markup_percent = ?, agreed_price = ?, budget_hours = ? WHERE project_id = ?',
                [$f['budget'], $f['estimated_cost'], $f['markup'], $f['agreed_price'], $f['budget_hours'], $projectId]);
            return;
        }
        $this->run('UPDATE projects SET budget_amount = ?, estimated_cost = ?, markup_percent = ?, agreed_price = ? WHERE project_id = ?',
            [$f['budget'], $f['estimated_cost'], $f['markup'], $f['agreed_price'], $projectId]);
    }
}
