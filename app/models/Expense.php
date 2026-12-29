<?php
/**
 * Expense Model — one ledger for every business expense.
 *
 * A row with a project is a cost of that project; a row without one is company operations (OPEX).
 * A row is never both, so project cost + OPEX is the full spend with nothing counted twice.
 * Employee claims stay in Payroll > Reimbursements; they are not copied here.
 */

if (!class_exists('ProjectCostService')) {
    require_once APPROOT . '/services/ProjectCostService.php';
}

class Expense extends Model {

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    // ---------------- Ledger ----------------

    /**
     * @param array{from?: string, to?: string, category?: string, project?: int} $f project 0 = all, -1 = company operations
     * @param int[] $projectIds projects whose expenses may be shown; company operations are always included
     */
    public function search(array $f, array $projectIds, int $limit = 500): array {
        $sql = 'SELECT e.*, p.name AS project_name, u.name AS created_by_name
                FROM expenses e LEFT JOIN projects p ON p.project_id = e.project_id LEFT JOIN users u ON u.user_id = e.created_by_user_id
                WHERE e.voided_at IS NULL';
        $p = array_map('intval', array_values($projectIds));
        $sql .= $p ? ' AND (e.project_id IS NULL OR e.project_id IN (' . implode(',', array_fill(0, count($p), '?')) . '))' : ' AND e.project_id IS NULL';
        if (!empty($f['from'])) { $sql .= ' AND e.expense_date >= ?'; $p[] = $f['from']; }
        if (!empty($f['to'])) { $sql .= ' AND e.expense_date <= ?'; $p[] = $f['to']; }
        if (!empty($f['category'])) { $sql .= ' AND e.category = ?'; $p[] = $f['category']; }
        if (!empty($f['project'])) {
            $sql .= $f['project'] < 0 ? ' AND e.project_id IS NULL' : ' AND e.project_id = ?';
            if ($f['project'] > 0) { $p[] = (int) $f['project']; }
        }
        return $this->run($sql . ' ORDER BY e.expense_date DESC, e.expense_id DESC LIMIT ' . $limit, $p)->fetchAll(PDO::FETCH_OBJ);
    }

    public function find(int $id) {
        return $this->run('SELECT * FROM expenses WHERE expense_id = ? AND voided_at IS NULL', [$id])->fetch(PDO::FETCH_OBJ);
    }

    /** @param array $e project_id (int|null), category, title, vendor, amount, expense_date, notes */
    public function save(int $id, array $e, int $userId): int {
        $values = [$e['project_id'], $e['category'], $e['title'], $e['vendor'] !== '' ? $e['vendor'] : null, $e['amount'], $e['expense_date'], $e['notes'] !== '' ? $e['notes'] : null];
        if ($id > 0) {
            $this->run('UPDATE expenses SET project_id = ?, category = ?, title = ?, vendor = ?, amount = ?, expense_date = ?, notes = ? WHERE expense_id = ? AND voided_at IS NULL', [...$values, $id]);
            return $id;
        }
        $this->run('INSERT INTO expenses (project_id, category, title, vendor, amount, expense_date, notes, created_by_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [...$values, $userId]);
        return (int) $this->lastInsertId();
    }

    /** Take an expense out of every total. The row stays, so its schedule does not post it again. */
    public function void(int $id, int $userId): bool {
        return $this->run('UPDATE expenses SET voided_at = NOW(), voided_by_user_id = ? WHERE expense_id = ? AND voided_at IS NULL', [$userId, $id])->rowCount() > 0;
    }

    // ---------------- Reports ----------------

    /** Company operations only. */
    public function opexTotal(?string $from = null, ?string $to = null): float {
        return $this->sum('project_id IS NULL', $from, $to);
    }

    public function projectTotal(?string $from = null, ?string $to = null): float {
        return $this->sum('project_id IS NOT NULL', $from, $to);
    }

    private function sum(string $where, ?string $from, ?string $to): float {
        $p = [];
        if ($from !== null) { $where .= ' AND expense_date >= ?'; $p[] = $from; }
        if ($to !== null) { $where .= ' AND expense_date <= ?'; $p[] = $to; }
        return (float) $this->run("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE voided_at IS NULL AND {$where}", $p)->fetchColumn();
    }

    /**
     * One year of spend by month.
     * @return array{months: array<int, array<string, float>>, totals: array<string, float>} keys: each category (OPEX), opex, project
     */
    public function yearReport(int $year): array {
        $blank = array_fill_keys(array_keys(ProjectCostService::CATEGORIES), 0.0) + ['opex' => 0.0, 'project' => 0.0];
        $months = array_fill(1, 12, $blank);
        $totals = $blank;
        $rows = $this->run('SELECT MONTH(expense_date) AS m, category, project_id IS NULL AS is_opex, SUM(amount) AS total FROM expenses
                            WHERE voided_at IS NULL AND expense_date BETWEEN ? AND ? GROUP BY m, category, is_opex', ["{$year}-01-01", "{$year}-12-31"]);
        foreach ($rows as $r) {
            foreach ($r->is_opex ? [$r->category, 'opex'] : ['project'] as $k) {
                $months[(int) $r->m][$k] += (float) $r->total;
                $totals[$k] += (float) $r->total;
            }
        }
        return ['months' => $months, 'totals' => $totals];
    }

    /** @return array<int, object{y: int, opex: float, project: float}> newest year first */
    public function yearTotals(): array {
        return $this->run('SELECT YEAR(expense_date) AS y, SUM(IF(project_id IS NULL, amount, 0)) AS opex, SUM(IF(project_id IS NULL, 0, amount)) AS project
                           FROM expenses WHERE voided_at IS NULL GROUP BY y ORDER BY y DESC')->fetchAll(PDO::FETCH_OBJ);
    }

    // ---------------- Recurring ----------------

    public function recurringList(): array {
        return $this->run('SELECT r.*, p.name AS project_name,
                                  (SELECT MAX(e.occurrence_date) FROM expenses e WHERE e.recurring_id = r.recurring_id) AS last_posted
                           FROM recurring_expenses r LEFT JOIN projects p ON p.project_id = r.project_id
                           ORDER BY r.is_active DESC, r.title')->fetchAll(PDO::FETCH_OBJ);
    }

    public function findRecurring(int $id) {
        return $this->run('SELECT * FROM recurring_expenses WHERE recurring_id = ?', [$id])->fetch(PDO::FETCH_OBJ);
    }

    /** Start date and frequency are fixed once created; everything else applies to later postings only. */
    public function saveRecurring(int $id, array $r, int $userId): int {
        $values = [$r['project_id'], $r['category'], $r['title'], $r['vendor'] !== '' ? $r['vendor'] : null, $r['amount'], $r['end_date'] !== '' ? $r['end_date'] : null];
        if ($id > 0) {
            $this->run('UPDATE recurring_expenses SET project_id = ?, category = ?, title = ?, vendor = ?, amount = ?, end_date = ? WHERE recurring_id = ?', [...$values, $id]);
            return $id;
        }
        $this->run('INSERT INTO recurring_expenses (project_id, category, title, vendor, amount, end_date, frequency, start_date, post_from, created_by_user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [...$values, $r['frequency'], $r['start_date'], $r['start_date'], $userId]);
        return (int) $this->lastInsertId();
    }

    /** Resuming continues from today: dates missed while paused are not charged. */
    public function setRecurringActive(int $id, bool $active, string $today): void {
        if ($active) {
            $this->run('UPDATE recurring_expenses SET is_active = 1, post_from = GREATEST(post_from, ?) WHERE recurring_id = ? AND is_active = 0', [$today, $id]);
        } else {
            $this->run('UPDATE recurring_expenses SET is_active = 0 WHERE recurring_id = ?', [$id]);
        }
    }

    /**
     * Post every occurrence that is due and not yet in the ledger. Safe to run at any time and as often as
     * needed: the unique key (recurring_id, occurrence_date) allows each occurrence once, even if two runs overlap.
     * @return int number of expenses added
     */
    public function postDue(string $today, ?int $onlyId = null): int {
        $rows = $this->run('SELECT * FROM recurring_expenses WHERE is_active = 1 AND start_date <= ?' . ($onlyId ? ' AND recurring_id = ?' : ''), $onlyId ? [$today, $onlyId] : [$today])->fetchAll(PDO::FETCH_OBJ);
        $added = 0;
        foreach ($rows as $r) {
            $done = $this->run('SELECT occurrence_date FROM expenses WHERE recurring_id = ?', [$r->recurring_id])->fetchAll(PDO::FETCH_COLUMN);
            foreach (array_diff(ProjectCostService::occurrences($r->start_date, $r->frequency, $r->end_date, $r->post_from, $today), $done) as $date) {
                try {
                    $this->run('INSERT INTO expenses (project_id, category, title, vendor, amount, expense_date, recurring_id, occurrence_date, created_by_user_id)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$r->project_id, $r->category, $r->title, $r->vendor, $r->amount, $date, $r->recurring_id, $date, $r->created_by_user_id]);
                    $added++;
                } catch (PDOException $e) {
                    // Another run posted this date in the meantime; anything else is a real error.
                    if (!$this->run('SELECT 1 FROM expenses WHERE recurring_id = ? AND occurrence_date = ?', [$r->recurring_id, $date])->fetchColumn()) { throw $e; }
                }
            }
        }
        return $added;
    }
}
