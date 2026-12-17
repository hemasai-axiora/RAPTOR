<?php
/**
 * WorkBoard Model — data access for the Kanban Work Board.
 *
 * Tasks stay in the existing `tasks` table (so they keep appearing on the Task
 * Board, Task Calendar, check-ins and dashboards). This model adds:
 *   - board queries for three scopes: one project, "my issues", "all issues"
 *   - board moves that keep tasks.status / review_status in sync
 *   - the task_activity timeline (status changes, assignments, comments)
 *
 * All SQL uses bound parameters.
 */

if (!class_exists('TaskBoardService')) {
    require_once APPROOT . '/services/TaskBoardService.php';
}

class WorkBoard extends Model {

    /** Done tasks older than this drop off the board (still on the Task Board / reports). */
    private const DONE_VISIBLE_DAYS = 30;
    private const MAX_CARDS = 600;

    private const TASK_SELECT = 'SELECT t.task_id, t.title, t.description, t.priority, t.deadline, t.status, t.board_status,
                t.progress_percent, t.review_status, t.assigned_to_user_id, t.created_by_user_id, t.project_id, t.team_id,
                t.created_at, t.updated_at, t.completed_at,
                a.name AS assignee_name, cr.name AS creator_name,
                p.name AS project_name, p.code AS project_code, p.manager_user_id AS project_manager_id,
                p.created_by_user_id AS project_creator_id,
                (SELECT MAX(c.created_at) FROM task_checkins c WHERE c.task_id = t.task_id) AS last_checkin_at,
                (SELECT COUNT(*) FROM task_activity x WHERE x.task_id = t.task_id AND x.kind = \'comment\') AS comment_count
            FROM tasks t
            LEFT JOIN users a ON t.assigned_to_user_id = a.user_id
            LEFT JOIN users cr ON t.created_by_user_id = cr.user_id
            LEFT JOIN projects p ON t.project_id = p.project_id';

    // ---------------- Board queries ----------------

    /** All cards of one project. Access is checked by the caller. */
    public function projectTasks(int $projectId): array {
        $this->query(self::TASK_SELECT . ' WHERE t.project_id = :p AND ' . $this->doneCutoffSql() . ' ORDER BY ' . $this->orderSql() . ' LIMIT ' . self::MAX_CARDS);
        $this->bind(':p', $projectId);
        return $this->resultSet();
    }

    /** Everything assigned to one person, project or not. */
    public function myTasks(int $uid): array {
        $this->query(self::TASK_SELECT . ' WHERE t.assigned_to_user_id = :u AND ' . $this->doneCutoffSql() . ' ORDER BY ' . $this->orderSql() . ' LIMIT ' . self::MAX_CARDS);
        $this->bind(':u', $uid);
        return $this->resultSet();
    }

    /**
     * Everything the viewer may see: tasks of people in their scope, tasks they
     * created, tasks of their team, and every task on a project they can view.
     * $visibleUserIds === null means unrestricted (admin / CEO).
     */
    public function allTasks(?array $visibleUserIds, array $projectIds): array {
        $where = [$this->doneCutoffSql()];
        $params = [];

        if ($visibleUserIds !== null) {
            $or = [];
            $userKeys = $this->keys('v', $visibleUserIds, $params);
            if ($userKeys) {
                $or[] = 't.assigned_to_user_id IN (' . $userKeys . ')';
                $or[] = 't.created_by_user_id IN (' . $this->keys('c', $visibleUserIds, $params) . ')';
                $or[] = 't.team_id IN (SELECT e.team_id FROM employees e WHERE e.user_id IN (' . $this->keys('e', $visibleUserIds, $params) . '))';
            }
            $projectKeys = $this->keys('p', $projectIds, $params);
            if ($projectKeys) {
                $or[] = 't.project_id IN (' . $projectKeys . ')';
            }
            $where[] = $or ? '(' . implode(' OR ', $or) . ')' : '1 = 0';
        }

        $this->query(self::TASK_SELECT . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $this->orderSql() . ' LIMIT ' . self::MAX_CARDS);
        foreach ($params as $k => $v) {
            $this->bind($k, $v);
        }
        return $this->resultSet();
    }

    public function getTask(int $taskId) {
        $this->query(self::TASK_SELECT . ' WHERE t.task_id = :id');
        $this->bind(':id', $taskId);
        return $this->single();
    }

    // ---------------- Writes ----------------

    public function createTask(array $d) {
        $column = $d['column'];
        $status = TaskBoardService::legacyStatus($column);
        $this->query('INSERT INTO tasks (assigned_to_user_id, project_id, created_by_user_id, title, description, start_date,
                                         priority, deadline, status, board_status, progress_percent, estimated_hours,
                                         review_status, completed_at)
                      VALUES (:a, :p, :by, :title, :descr, :sd, :prio, :dl, :st, :bs, :prog, 0.00, :rs, :done_at)');
        $this->bind(':a', (int) $d['assignee_id']);
        $this->bind(':p', !empty($d['project_id']) ? (int) $d['project_id'] : null);
        $this->bind(':by', (int) $d['creator_id']);
        $this->bind(':title', $d['title']);
        $this->bind(':descr', $d['description'] !== '' ? $d['description'] : null);
        $this->bind(':sd', date('Y-m-d H:i:s'));
        $this->bind(':prio', $d['priority']);
        $this->bind(':dl', $d['deadline']);
        $this->bind(':st', $status);
        $this->bind(':bs', $column);
        $this->bind(':prog', $column === 'done' ? 100 : 0);
        $this->bind(':rs', TaskBoardService::reviewStatusFor($column, 'not_submitted'));
        $this->bind(':done_at', $column === 'done' ? date('Y-m-d H:i:s') : null);
        if (!$this->execute()) {
            return false;
        }
        $id = (int) $this->lastInsertId();
        $this->log($id, !empty($d['project_id']) ? (int) $d['project_id'] : null, (int) $d['creator_id'], 'created', null, $column);
        return $id;
    }

    /** Move a card to another column; keeps the legacy status, progress and review state in sync. */
    public function moveTask($task, string $column, int $byUserId): bool {
        $from = TaskBoardService::column($task->board_status, $task->status);
        if ($from === $column) {
            return true;
        }
        $isDone = $column === 'done' ? 1 : 0;
        $this->query('UPDATE tasks
                      SET board_status = :bs,
                          status = :st,
                          progress_percent = CASE WHEN :d1 = 1 THEN 100 WHEN progress_percent >= 100 THEN 90 ELSE progress_percent END,
                          completed_at = CASE WHEN :d2 = 1 THEN COALESCE(completed_at, NOW()) ELSE NULL END,
                          review_status = :rs
                      WHERE task_id = :id');
        $this->bind(':bs', $column);
        $this->bind(':st', TaskBoardService::legacyStatus($column));
        $this->bind(':d1', $isDone);
        $this->bind(':d2', $isDone);
        $this->bind(':rs', TaskBoardService::reviewStatusFor($column, (string) ($task->review_status ?? 'not_submitted')));
        $this->bind(':id', (int) $task->task_id);
        if (!$this->execute()) {
            return false;
        }
        $this->log((int) $task->task_id, $task->project_id ? (int) $task->project_id : null, $byUserId, 'status', $from, $column);
        return true;
    }

    public function assignTask($task, int $userId, int $byUserId): bool {
        if ((int) $task->assigned_to_user_id === $userId) {
            return true;
        }
        $this->query('UPDATE tasks SET assigned_to_user_id = :u WHERE task_id = :id');
        $this->bind(':u', $userId);
        $this->bind(':id', (int) $task->task_id);
        if (!$this->execute()) {
            return false;
        }
        $this->log((int) $task->task_id, $task->project_id ? (int) $task->project_id : null, $byUserId, 'assigned',
            $task->assigned_to_user_id ? (string) (int) $task->assigned_to_user_id : null, (string) $userId);
        return true;
    }

    public function setPriority($task, string $priority, int $byUserId): bool {
        if ($task->priority === $priority) {
            return true;
        }
        $this->query('UPDATE tasks SET priority = :pr WHERE task_id = :id');
        $this->bind(':pr', $priority);
        $this->bind(':id', (int) $task->task_id);
        if (!$this->execute()) {
            return false;
        }
        $this->log((int) $task->task_id, $task->project_id ? (int) $task->project_id : null, $byUserId, 'priority', $task->priority, $priority);
        return true;
    }

    public function addComment($task, int $userId, string $body): bool {
        return $this->log((int) $task->task_id, $task->project_id ? (int) $task->project_id : null, $userId, 'comment', null, null, $body);
    }

    // ---------------- Activity ----------------

    public function log(int $taskId, ?int $projectId, ?int $userId, string $kind, ?string $from, ?string $to, ?string $body = null): bool {
        $this->query('INSERT INTO task_activity (task_id, project_id, user_id, kind, from_value, to_value, body)
                      VALUES (:t, :p, :u, :k, :f, :to, :b)');
        $this->bind(':t', $taskId);
        $this->bind(':p', $projectId);
        $this->bind(':u', $userId);
        $this->bind(':k', $kind);
        $this->bind(':f', $from);
        $this->bind(':to', $to);
        $this->bind(':b', $body);
        return $this->execute();
    }

    /** Full timeline for the side panel, oldest first. */
    public function taskActivity(int $taskId, int $limit = 200): array {
        $this->query('SELECT x.activity_id, x.task_id, x.user_id, x.kind, x.from_value, x.to_value, x.body, x.created_at,
                             u.name AS user_name, au.name AS to_user_name, fu.name AS from_user_name
                      FROM task_activity x
                      LEFT JOIN users u ON x.user_id = u.user_id
                      LEFT JOIN users au ON x.kind = \'assigned\' AND au.user_id = x.to_value
                      LEFT JOIN users fu ON x.kind = \'assigned\' AND fu.user_id = x.from_value
                      WHERE x.task_id = :t
                      ORDER BY x.activity_id DESC
                      LIMIT :lim');
        $this->bind(':t', $taskId);
        $this->bind(':lim', $limit);
        return array_reverse($this->resultSet());
    }

    /** New activity on the given tasks since a cursor — drives live toasts and card pulses. */
    public function activitySince(array $taskIds, int $sinceId, int $limit = 40): array {
        if (!$taskIds || $sinceId <= 0) {
            return [];
        }
        $params = [':since' => $sinceId];
        $keys = $this->keys('t', $taskIds, $params);
        $this->query('SELECT x.activity_id, x.task_id, x.user_id, x.kind, x.from_value, x.to_value, x.created_at,
                             u.name AS user_name, au.name AS to_user_name
                      FROM task_activity x
                      LEFT JOIN users u ON x.user_id = u.user_id
                      LEFT JOIN users au ON x.kind = \'assigned\' AND au.user_id = x.to_value
                      WHERE x.activity_id > :since AND x.task_id IN (' . $keys . ')
                      ORDER BY x.activity_id ASC
                      LIMIT ' . (int) $limit);
        foreach ($params as $k => $v) {
            $this->bind($k, $v);
        }
        return $this->resultSet();
    }

    public function cursor(): int {
        $this->query('SELECT COALESCE(MAX(activity_id), 0) AS c FROM task_activity');
        $row = $this->single();
        return $row ? (int) $row->c : 0;
    }

    // ---------------- People ----------------

    /** Project members (team members are synced in as members). */
    public function projectPeople(int $projectId): array {
        $this->query("SELECT u.user_id, u.name FROM project_members pm JOIN users u ON u.user_id = pm.user_id
                      WHERE pm.project_id = :p AND u.status = 'active' ORDER BY u.name ASC");
        $this->bind(':p', $projectId);
        return $this->resultSet();
    }

    /** Active users in the viewer's scope (null = everyone). */
    public function scopePeople(?array $visibleUserIds): array {
        $params = [];
        $sql = "SELECT u.user_id, u.name FROM users u WHERE u.status = 'active'";
        if ($visibleUserIds !== null) {
            $keys = $this->keys('s', $visibleUserIds, $params);
            if (!$keys) {
                return [];
            }
            $sql .= ' AND u.user_id IN (' . $keys . ')';
        }
        $this->query($sql . ' ORDER BY u.name ASC');
        foreach ($params as $k => $v) {
            $this->bind($k, $v);
        }
        return $this->resultSet();
    }

    // ---------------- Helpers ----------------

    private function doneCutoffSql(): string {
        return '(t.status <> \'completed\' OR COALESCE(t.completed_at, t.updated_at) >= DATE_SUB(NOW(), INTERVAL ' . self::DONE_VISIBLE_DAYS . ' DAY))';
    }

    private function orderSql(): string {
        return 'FIELD(t.priority, \'high\', \'medium\', \'low\'), t.deadline ASC, t.task_id DESC';
    }

    /** Build a bound IN-list. Returns '' when the list is empty. */
    private function keys(string $prefix, array $ids, array &$params): string {
        $keys = [];
        foreach (array_values(array_unique(array_map('intval', $ids))) as $i => $id) {
            $key = ':' . $prefix . $i;
            $keys[] = $key;
            $params[$key] = $id;
        }
        return implode(',', $keys);
    }
}
