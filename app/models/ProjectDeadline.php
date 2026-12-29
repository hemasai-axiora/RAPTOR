<?php
/**
 * ProjectDeadline Model — project milestones and deadline notifications for tasks, milestones and projects.
 */
class ProjectDeadline extends Model {

    /** How far ahead a warning goes out, and how old a missed deadline may be to still be reported. */
    public const TASK_WARNING_HOURS = 24;
    public const DATE_WARNING_DAYS = 3;
    private const MISSED_LOOKBACK_DAYS = 7;

    // ---------------- Milestones ----------------

    public function milestones(int $projectId): array {
        $this->query('SELECT * FROM project_milestones WHERE project_id = :p ORDER BY due_date, milestone_id');
        $this->bind(':p', $projectId);
        return $this->resultSet();
    }

    /** Milestones of the given projects in a date range; $openOnly leaves out completed ones. */
    public function between(array $projectIds, ?string $from, string $to, bool $openOnly = false): array {
        $ids = array_values(array_unique(array_map('intval', $projectIds)));
        if (!$ids) { return []; }
        $keys = implode(',', array_map(fn($i) => ":p{$i}", array_keys($ids)));
        $this->query("SELECT m.*, p.name AS project_name FROM project_milestones m JOIN projects p ON p.project_id = m.project_id
                      WHERE m.project_id IN ({$keys}) AND m.due_date <= :t" . ($from !== null ? ' AND m.due_date >= :f' : '')
            . ($openOnly ? " AND m.completed_at IS NULL AND p.status NOT IN ('completed', 'cancelled')" : '') . ' ORDER BY m.due_date, m.milestone_id');
        foreach ($ids as $i => $id) { $this->bind(":p{$i}", $id); }
        $this->bind(':t', $to);
        if ($from !== null) { $this->bind(':f', $from); }
        return $this->resultSet();
    }

    public function addMilestone(int $projectId, string $title, string $due, int $userId): bool {
        $this->query('INSERT INTO project_milestones (project_id, title, due_date, created_by_user_id) VALUES (:p, :t, :d, :u)');
        $this->bind(':p', $projectId);
        $this->bind(':t', $title);
        $this->bind(':d', $due);
        $this->bind(':u', $userId);
        return $this->execute();
    }

    public function toggleMilestone(int $id, int $projectId): bool {
        $this->query('UPDATE project_milestones SET completed_at = IF(completed_at IS NULL, NOW(), NULL) WHERE milestone_id = :m AND project_id = :p');
        $this->bind(':m', $id);
        $this->bind(':p', $projectId);
        return $this->execute() && $this->rowCount() > 0;
    }

    public function deleteMilestone(int $id, int $projectId): bool {
        $this->query('DELETE FROM project_milestones WHERE milestone_id = :m AND project_id = :p');
        $this->bind(':m', $id);
        $this->bind(':p', $projectId);
        return $this->execute() && $this->rowCount() > 0;
    }

    // ---------------- Notifications ----------------

    /**
     * Tell people about deadlines that are close or were missed. Each person hears once per deadline and
     * kind; a changed deadline counts as a new one. @return int notifications sent
     */
    public function notify(string $now): int {
        $today = substr($now, 0, 10);
        $soonTask = date('Y-m-d H:i:s', strtotime($now) + self::TASK_WARNING_HOURS * 3600);
        $soonDate = date('Y-m-d', strtotime($today . ' +' . self::DATE_WARNING_DAYS . ' days'));
        $since = date('Y-m-d', strtotime($today . ' -' . self::MISSED_LOOKBACK_DAYS . ' days'));
        $sent = 0;

        // Tasks. One that was carried forward is followed through its newer copy.
        $tasks = $this->rows("SELECT t.task_id, t.title, t.deadline, t.assigned_to_user_id, t.created_by_user_id, p.name AS project_name, p.manager_user_id
                              FROM tasks t LEFT JOIN projects p ON p.project_id = t.project_id
                              WHERE t.status <> 'completed' AND COALESCE(t.is_archived, 0) = 0 AND t.deadline BETWEEN ? AND ?
                                AND (p.project_id IS NULL OR p.status NOT IN ('completed', 'cancelled'))
                                AND NOT EXISTS (SELECT 1 FROM tasks c WHERE c.source_task_id = t.task_id)", [$since . ' 00:00:00', $soonTask]);
        foreach ($tasks as $t) {
            $missed = $t->deadline < $now;
            $who = [$t->assigned_to_user_id, ...($missed ? [$t->manager_user_id ?? $t->created_by_user_id] : [])];
            $sent += $this->send($who, "task-{$t->task_id}", $t->deadline, $missed, 'Task', $t->title . ($t->project_name ? " ({$t->project_name})" : ''),
                date('D, M j, h:i A', strtotime($t->deadline)), 'index.php?route=board/index&task=' . $t->task_id);
        }

        $milestones = $this->rows("SELECT m.milestone_id, m.title, m.due_date, m.project_id, p.name AS project_name, p.manager_user_id, p.created_by_user_id
                                   FROM project_milestones m JOIN projects p ON p.project_id = m.project_id
                                   WHERE m.completed_at IS NULL AND p.status NOT IN ('completed', 'cancelled') AND m.due_date BETWEEN ? AND ?", [$since, $soonDate]);
        foreach ($milestones as $m) {
            $members = array_column($this->rows('SELECT user_id FROM project_members WHERE project_id = ?', [$m->project_id]), 'user_id');
            $sent += $this->send([$m->manager_user_id ?? $m->created_by_user_id, ...$members], "milestone-{$m->milestone_id}", $m->due_date, $m->due_date < $today, 'Milestone', "{$m->title} ({$m->project_name})",
                date('D, M j', strtotime($m->due_date)), 'index.php?route=projects/show/' . $m->project_id);
        }

        $projects = $this->rows("SELECT project_id, name, end_date, manager_user_id, created_by_user_id FROM projects
                                 WHERE status NOT IN ('completed', 'cancelled') AND end_date BETWEEN ? AND ?", [$since, $soonDate]);
        foreach ($projects as $p) {
            $sent += $this->send([$p->manager_user_id ?? $p->created_by_user_id], "project-{$p->project_id}", $p->end_date, $p->end_date < $today, 'Project', $p->name,
                date('D, M j', strtotime($p->end_date)), 'index.php?route=projects/show/' . $p->project_id);
        }
        return $sent;
    }

    private function rows(string $sql, array $params): array {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_OBJ);
    }

    private function send(array $userIds, string $key, string $deadline, bool $missed, string $kind, string $name, string $when, string $url): int {
        $stmt = $this->db->prepare("INSERT INTO notifications (user_id, title, message, type, action_url, severity, category, dedupe_key)
                                    SELECT u.user_id, ?, ?, 'deadline', ?, ?, 'tasks', ? FROM users u WHERE u.user_id = ? AND u.status = 'active'
                                    ON DUPLICATE KEY UPDATE notification_id = notification_id");
        $n = 0;
        foreach (array_unique(array_filter(array_map('intval', $userIds))) as $uid) {
            $stmt->execute([
                $missed ? "{$kind} Deadline Missed" : "{$kind} Due Soon",
                $missed ? "\"{$name}\" was due {$when} and is still open." : "\"{$name}\" is due {$when}.",
                $url, $missed ? 'warning' : 'info',
                'deadline-' . ($missed ? 'missed' : 'soon') . "-{$key}-" . preg_replace('/\D/', '', $deadline) . "-{$uid}", $uid,
            ]);
            $n += $stmt->rowCount() === 1 ? 1 : 0;
        }
        return $n;
    }
}
