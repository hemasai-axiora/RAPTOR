<?php
/**
 * TaskDashboard Model — read-only rollups for the task management dashboard.
 *
 * Every query is restricted by a task "scope" built once per request:
 *  - admin / ceo / employer / hr : every task
 *  - manager / team_leader       : tasks assigned to their team, tasks they created,
 *                                  and tasks in projects they manage / belong to
 *  - everyone else               : tasks assigned to them
 * Optional project filter narrows any scope. All values are bound parameters.
 */

class TaskDashboard extends Model {

    private string $scopeSql = '1 = 1';
    private array $scopeParams = [];

    /**
     * @param array|null $teamUserIds null = unrestricted (from Controller::visibleUserIds())
     */
    public function setScope(string $role, int $uid, ?array $teamUserIds, int $projectId = 0): void {
        $sql = [];
        $params = [];

        if (!in_array($role, ['admin', 'ceo', 'employer', 'hr'], true)) {
            if (in_array($role, ['manager', 'team_leader'], true)) {
                $ids = array_values(array_unique(array_map('intval', $teamUserIds ?? [$uid])));
                $ids[] = $uid;
                $in = implode(',', array_unique($ids)); // int-cast above
                $sql[] = "(t.assigned_to_user_id IN ({$in})
                           OR t.created_by_user_id = :sc_u1
                           OR t.project_id IN (SELECT p.project_id FROM projects p
                                               WHERE p.manager_user_id = :sc_u2 OR p.created_by_user_id = :sc_u3
                                                  OR EXISTS (SELECT 1 FROM project_members pm WHERE pm.project_id = p.project_id AND pm.user_id = :sc_u4)))";
                $params += [':sc_u1' => $uid, ':sc_u2' => $uid, ':sc_u3' => $uid, ':sc_u4' => $uid];
            } else {
                $sql[] = 't.assigned_to_user_id = :sc_u1';
                $params[':sc_u1'] = $uid;
            }
        }
        if ($projectId > 0) {
            $sql[] = 't.project_id = :sc_p';
            $params[':sc_p'] = $projectId;
        }
        $sql[] = 'COALESCE(t.is_archived, 0) = 0';

        $this->scopeSql = implode(' AND ', $sql);
        $this->scopeParams = $params;
    }

    private function run(string $sql, array $params = [], bool $single = false) {
        $this->query($sql);
        foreach ($this->scopeParams + $params as $k => $v) {
            $this->bind($k, $v);
        }
        return $single ? $this->single() : $this->resultSet();
    }

    /** Latest check-in status per task (to detect "blocked right now"). */
    private const LAST_STATUS = '(SELECT c.work_status FROM task_checkins c WHERE c.task_id = t.task_id ORDER BY c.created_at DESC, c.checkin_id DESC LIMIT 1)';

    // ---------------- Headline numbers ----------------

    public function summary(string $from): array {
        $now = date('Y-m-d H:i:s');
        $row = $this->run("SELECT
                SUM(t.status <> 'completed') AS open_tasks,
                SUM(t.status = 'pending') AS pending,
                SUM(t.status = 'in_progress' AND COALESCE(" . self::LAST_STATUS . ", '') <> 'blocked') AS in_progress,
                SUM(t.status <> 'completed' AND " . self::LAST_STATUS . " = 'blocked') AS blocked,
                SUM(t.status = 'completed') AS completed_all,
                SUM(t.status <> 'completed' AND t.deadline < :now1) AS overdue,
                SUM(t.status <> 'completed' AND t.deadline BETWEEN :now2 AND :wk) AS due_week,
                SUM(t.status <> 'completed' AND t.priority = 'high') AS high_pending,
                SUM(t.status = 'completed' AND t.completed_at >= :f1) AS completed_period,
                SUM(t.status = 'completed' AND t.completed_at >= :f2 AND t.completed_at <= t.deadline) AS on_time_period
            FROM tasks t WHERE {$this->scopeSql}",
            [':now1' => $now, ':now2' => $now, ':wk' => date('Y-m-d H:i:s', strtotime('+7 days')), ':f1' => $from . ' 00:00:00', ':f2' => $from . ' 00:00:00'], true);

        $hours = $this->run("SELECT COALESCE(SUM(c.minutes), 0) AS m, COUNT(*) AS n
                             FROM task_checkins c JOIN tasks t ON c.task_id = t.task_id
                             WHERE {$this->scopeSql} AND c.created_at >= :f", [':f' => $from . ' 00:00:00'], true);

        $out = [];
        foreach (['open_tasks', 'pending', 'in_progress', 'blocked', 'completed_all', 'overdue', 'due_week', 'high_pending', 'completed_period', 'on_time_period'] as $k) {
            $out[$k] = (int) ($row->$k ?? 0);
        }
        $out['logged_minutes'] = (int) ($hours->m ?? 0);
        $out['updates'] = (int) ($hours->n ?? 0);
        $out['on_time_pct'] = $out['completed_period'] > 0 ? (int) round($out['on_time_period'] / $out['completed_period'] * 100) : null;
        return $out;
    }

    // ---------------- Charts ----------------

    /** ['Y-m-d' => minutes] for every day from $from to today (zeros filled). */
    public function minutesPerDay(string $from): array {
        $days = [];
        for ($d = $from; $d <= date('Y-m-d'); $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $days[$d] = 0;
        }
        $rows = $this->run("SELECT DATE(c.created_at) AS d, SUM(c.minutes) AS m
                            FROM task_checkins c JOIN tasks t ON c.task_id = t.task_id
                            WHERE {$this->scopeSql} AND c.created_at >= :f
                            GROUP BY DATE(c.created_at)", [':f' => $from . ' 00:00:00']);
        foreach ($rows as $r) {
            if (isset($days[$r->d])) { $days[$r->d] = (int) $r->m; }
        }
        return $days;
    }

    /** Per-assignee workload: open, overdue, completed in period, minutes logged in period. */
    public function workload(string $from, int $limit = 10): array {
        return $this->run("SELECT u.user_id, u.name,
                    SUM(t.status <> 'completed') AS open_tasks,
                    SUM(t.status <> 'completed' AND t.deadline < :now) AS overdue,
                    SUM(t.status = 'completed' AND t.completed_at >= :f1) AS completed_period,
                    (SELECT COALESCE(SUM(c.minutes), 0) FROM task_checkins c WHERE c.user_id = u.user_id AND c.created_at >= :f2) AS minutes_period
                FROM tasks t JOIN users u ON t.assigned_to_user_id = u.user_id
                WHERE {$this->scopeSql}
                GROUP BY u.user_id, u.name
                HAVING open_tasks > 0 OR completed_period > 0
                ORDER BY open_tasks DESC, overdue DESC, u.name ASC
                LIMIT :lim", [':now' => date('Y-m-d H:i:s'), ':f1' => $from . ' 00:00:00', ':f2' => $from . ' 00:00:00', ':lim' => $limit]);
    }

    /** Overdue open tasks per project_id (for project health). */
    public function overdueByProject(): array {
        $rows = $this->run("SELECT t.project_id, COUNT(*) AS n FROM tasks t
                            WHERE {$this->scopeSql} AND t.project_id IS NOT NULL AND t.status <> 'completed' AND t.deadline < :now
                            GROUP BY t.project_id", [':now' => date('Y-m-d H:i:s')]);
        $out = [];
        foreach ($rows as $r) { $out[(int) $r->project_id] = (int) $r->n; }
        return $out;
    }

    // ---------------- Lists ----------------

    private function taskList(string $where, array $params, string $order, int $limit): array {
        return $this->run("SELECT t.task_id, t.title, t.status, t.priority, t.deadline, t.progress_percent, t.project_id,
                                  p.name AS project_name, a.name AS assignee_name, " . self::LAST_STATUS . " AS last_work_status
                           FROM tasks t
                           LEFT JOIN projects p ON t.project_id = p.project_id
                           LEFT JOIN users a ON t.assigned_to_user_id = a.user_id
                           WHERE {$this->scopeSql} AND {$where}
                           ORDER BY {$order} LIMIT :lim", $params + [':lim' => $limit]);
    }

    public function overdueTasks(int $limit = 8): array {
        return $this->taskList("t.status <> 'completed' AND t.deadline < :now", [':now' => date('Y-m-d H:i:s')], 't.deadline ASC', $limit);
    }

    public function upcomingTasks(int $limit = 8): array {
        $now = date('Y-m-d H:i:s');
        return $this->taskList("t.status <> 'completed' AND t.deadline BETWEEN :now AND :wk",
            [':now' => $now, ':wk' => date('Y-m-d H:i:s', strtotime('+7 days'))], 't.deadline ASC', $limit);
    }

    public function blockedTasks(int $limit = 8): array {
        return $this->taskList("t.status <> 'completed' AND " . self::LAST_STATUS . " = 'blocked'", [], 't.deadline ASC', $limit);
    }

    public function recentActivity(int $limit = 12): array {
        return $this->run("SELECT c.*, u.name AS user_name, t.title AS task_title, p.name AS project_name
                           FROM task_checkins c
                           JOIN tasks t ON c.task_id = t.task_id
                           JOIN users u ON c.user_id = u.user_id
                           LEFT JOIN projects p ON c.project_id = p.project_id
                           WHERE {$this->scopeSql}
                           ORDER BY c.created_at DESC, c.checkin_id DESC LIMIT :lim", [':lim' => $limit]);
    }
}
