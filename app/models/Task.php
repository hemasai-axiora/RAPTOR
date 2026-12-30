<?php
// Raptor CRM Task Model

class Task extends Model {
    public const STATUSES = ['pending', 'in_progress', 'completed'];
    public const PRIORITIES = ['low', 'medium', 'high'];
    public const REVIEW_STATUSES = ['not_submitted', 'pending_review', 'approved', 'rejected'];

    public function __construct() {
        parent::__construct();
        $this->ensureSchema();
    }

    private function ensureSchema() {
        $cols = [
            "MODIFY COLUMN assigned_to_user_id INT NULL",
            "ADD COLUMN team_id INT NULL AFTER assigned_to_user_id",
            "ADD COLUMN progress_percent INT DEFAULT 0 AFTER status",
            "ADD COLUMN estimated_hours DECIMAL(5,2) DEFAULT 0.00 AFTER progress_percent",
            "ADD COLUMN actual_hours DECIMAL(5,2) DEFAULT 0.00 AFTER estimated_hours",
            "ADD COLUMN proof_url VARCHAR(255) NULL AFTER actual_hours",
            "ADD COLUMN remarks TEXT NULL AFTER proof_url",
            "ADD COLUMN is_carry_forward TINYINT(1) DEFAULT 0 AFTER remarks",
            "ADD COLUMN source_task_id INT NULL AFTER is_carry_forward",
            "ADD COLUMN completed_at DATETIME NULL AFTER source_task_id",
            "ADD COLUMN review_status ENUM('not_submitted','pending_review','approved','rejected') DEFAULT 'not_submitted' AFTER completed_at",
            "ADD COLUMN reviewed_by INT NULL AFTER review_status",
            "ADD COLUMN reviewed_at DATETIME NULL AFTER reviewed_by",
            "ADD COLUMN review_remark TEXT NULL AFTER reviewed_at"
        ];
        foreach ($cols as $sql) {
            try {
                $this->query("ALTER TABLE tasks " . $sql);
                $this->execute();
            } catch (Exception $e) {
                // Column exists
            }
        }
    }

    public function getTasks(?array $visibleUserIds = null, array $filters = []) {
        [$where, $params] = $this->buildWhere($visibleUserIds, $filters);
        $this->query('SELECT t.*, u_assignee.name AS assignee_name, u_creator.name AS creator_name,
                             u_reviewer.name AS reviewer_name, tm.name AS team_name, p.name AS project_name
                      FROM tasks t
                      LEFT JOIN users u_assignee ON t.assigned_to_user_id = u_assignee.user_id
                      LEFT JOIN users u_creator ON t.created_by_user_id = u_creator.user_id
                      LEFT JOIN users u_reviewer ON t.reviewed_by = u_reviewer.user_id
                      LEFT JOIN teams tm ON t.team_id = tm.team_id
                      LEFT JOIN projects p ON t.project_id = p.project_id
                      ' . $where . '
                      ORDER BY t.deadline ASC, t.task_id ASC');
        $this->bindParams($params);
        return $this->resultSet();
    }

    public function getTaskById($id, ?array $visibleUserIds = null) {
        $rows = $this->getTasks($visibleUserIds, ['task_id' => (int) $id]);
        return $rows[0] ?? false;
    }

    public function addTask($data) {
        $this->query('INSERT INTO tasks
            (assigned_to_user_id, team_id, project_id, created_by_user_id, title, description, start_date, priority, deadline,
             status, progress_percent, estimated_hours, remarks)
            VALUES
            (:assigned, :team_id, :project_id, :creator, :title, :desc, :start_date, :priority, :deadline,
             :status, :progress, :estimated, :remarks)');

        $this->bind(':assigned', !empty($data['assigned_to_user_id']) ? (int) $data['assigned_to_user_id'] : null);
        $this->bind(':team_id', !empty($data['team_id']) ? (int) $data['team_id'] : null);
        $this->bind(':project_id', !empty($data['project_id']) ? (int) $data['project_id'] : null);
        $this->bind(':creator', (int) $data['created_by_user_id']);
        $this->bind(':title', $data['title']);
        $this->bind(':desc', $data['description'] ?? null);
        $this->bind(':start_date', $data['start_date'] ?? null);
        $this->bind(':priority', $this->validPriority($data['priority'] ?? 'medium'));
        $this->bind(':deadline', $data['deadline']);
        $this->bind(':status', $this->validStatus($data['status'] ?? 'pending'));
        $this->bind(':progress', $this->clampPercent($data['progress_percent'] ?? 0));
        $this->bind(':estimated', $this->decimal($data['estimated_hours'] ?? 0));
        $this->bind(':remarks', $data['remarks'] ?? null);

        if ($this->execute()) {
            return (int) $this->lastInsertId();
        }
        return false;
    }

    public function updateStatus($id, $status, ?array $visibleUserIds = null) {
        if (!$this->getTaskById((int) $id, $visibleUserIds)) {
            return false;
        }
        $status = $this->validStatus($status);
        $this->query('UPDATE tasks
                      SET status = :status,
                          progress_percent = CASE WHEN :status2 = "completed" THEN 100 ELSE progress_percent END,
                          completed_at = CASE WHEN :status3 = "completed" THEN COALESCE(completed_at, NOW()) ELSE NULL END,
                          review_status = CASE WHEN :status4 = "completed" THEN "pending_review" ELSE "not_submitted" END
                      WHERE task_id = :id');
        $this->bind(':status', $status);
        $this->bind(':status2', $status);
        $this->bind(':status3', $status);
        $this->bind(':status4', $status);
        $this->bind(':id', (int) $id);
        $ok = $this->execute();
        if ($ok) { $this->triggerIntegrationSync(); }
        return $ok;
    }

    public function updateProgress(int $id, array $data, ?array $visibleUserIds = null) {
        if (!$this->getTaskById($id, $visibleUserIds)) {
            return false;
        }
        $progress = $this->clampPercent($data['progress_percent'] ?? 0);
        $status = $progress >= 100 ? 'completed' : ($progress > 0 ? 'in_progress' : 'pending');

        $this->query('UPDATE tasks
                      SET progress_percent = :progress,
                          actual_hours = :actual_hours,
                          remarks = :remarks,
                          status = :status,
                          completed_at = CASE WHEN :status2 = "completed" THEN COALESCE(completed_at, NOW()) ELSE NULL END,
                          review_status = CASE WHEN :status3 = "completed" THEN "pending_review" ELSE "not_submitted" END
                      WHERE task_id = :id');
        $this->bind(':progress', $progress);
        $this->bind(':actual_hours', $this->decimal($data['actual_hours'] ?? 0));
        $this->bind(':remarks', $data['remarks'] ?? null);
        $this->bind(':status', $status);
        $this->bind(':status2', $status);
        $this->bind(':status3', $status);
        $this->bind(':id', $id);
        $ok = $this->execute();
        if ($ok) { $this->triggerIntegrationSync(); }
        return $ok;
    }

    public function completeWithProof(int $id, ?string $proofKey, string $remarks, float $actualHours, ?array $visibleUserIds = null) {
        if (!$this->getTaskById($id, $visibleUserIds)) {
            return false;
        }
        $this->query('UPDATE tasks
                      SET status = "completed", progress_percent = 100, completed_at = NOW(),
                          proof_url = COALESCE(:proof_url, proof_url),
                          remarks = :remarks, actual_hours = :actual_hours,
                          review_status = "pending_review", reviewed_by = NULL, reviewed_at = NULL, review_remark = NULL
                      WHERE task_id = :id');
        $this->bind(':proof_url', $proofKey);
        $this->bind(':remarks', $remarks);
        $this->bind(':actual_hours', $this->decimal($actualHours));
        $this->bind(':id', $id);
        $ok = $this->execute();
        if ($ok) { $this->triggerIntegrationSync(); }
        return $ok;
    }

    public function review(int $id, string $decision, int $reviewerId, string $remark = '', ?array $visibleUserIds = null) {
        if (!$this->getTaskById($id, $visibleUserIds)) {
            return false;
        }
        $dec = strtolower(trim($decision));
        $isApproved = in_array($dec, ['approve', 'approved'], true);
        $reviewStatus = $isApproved ? 'approved' : 'rejected';
        $this->query('UPDATE tasks
                      SET review_status = :review_status,
                          reviewed_by = :reviewer,
                          reviewed_at = NOW(),
                          review_remark = :remark,
                          status = CASE WHEN :is_app1 = 1 THEN "completed" WHEN :is_rej1 = 1 THEN "in_progress" ELSE status END,
                          progress_percent = CASE WHEN :is_app2 = 1 THEN 100 WHEN :is_rej2 = 1 THEN 90 ELSE progress_percent END,
                          completed_at = CASE WHEN :is_app3 = 1 THEN COALESCE(completed_at, NOW()) ELSE NULL END
                      WHERE task_id = :id');
        $this->bind(':review_status', $reviewStatus);
        $this->bind(':is_app1', $isApproved ? 1 : 0);
        $this->bind(':is_rej1', !$isApproved ? 1 : 0);
        $this->bind(':is_app2', $isApproved ? 1 : 0);
        $this->bind(':is_rej2', !$isApproved ? 1 : 0);
        $this->bind(':is_app3', $isApproved ? 1 : 0);
        $this->bind(':reviewer', $reviewerId);
        $this->bind(':remark', $remark);
        $this->bind(':id', $id);
        $ok = $this->execute();
        if ($ok) {
            $this->triggerIntegrationSync();
        }
        return $ok;
    }

    private function triggerIntegrationSync() {
        try {
            if (!class_exists('Target')) {
                require_once APPROOT . '/models/Target.php';
            }
            if (!class_exists('Performance')) {
                require_once APPROOT . '/models/Performance.php';
            }
            $tModel = new Target();
            $tModel->recomputeAll();

            $pModel = new Performance();
            $pModel->recompute('daily');
            $pModel->recompute('weekly');
            $pModel->recompute('monthly');
        } catch (Throwable $e) {
            // Ignore error in async trigger
        }
    }

    public function carryForwardIncomplete(?string $date = null): int {
        $date = $date ?: date('Y-m-d');
        $this->query('SELECT t.*
                      FROM tasks t
                      WHERE t.status <> "completed"
                        AND COALESCE(t.is_archived, 0) = 0
                        -- A project task stays on its project as overdue; a copy would leave the project and take its hours along.
                        AND t.project_id IS NULL
                        AND DATE(t.deadline) < :date
                        AND NOT EXISTS (
                            SELECT 1 FROM tasks c
                            WHERE c.source_task_id = t.task_id
                              AND DATE(c.deadline) >= :date
                        )');
        $this->bind(':date', $date);
        $tasks = $this->resultSet();
        $count = 0;

        foreach ($tasks as $task) {
            $newDeadline = date('Y-m-d H:i:s', strtotime($date . ' ' . date('H:i:s', strtotime($task->deadline))));
            $this->query('INSERT INTO tasks
                (assigned_to_user_id, team_id, created_by_user_id, title, description, start_date, priority, deadline,
                 status, progress_percent, estimated_hours, actual_hours, remarks, is_carry_forward, source_task_id, review_status)
                VALUES
                (:assigned, :team_id, :creator, :title, :description, :start_date, :priority, :deadline,
                 "pending", :progress, :estimated, 0.00, :remarks, TRUE, :source_task_id, "not_submitted")');
            $this->bind(':assigned', !empty($task->assigned_to_user_id) ? (int) $task->assigned_to_user_id : null);
            $this->bind(':team_id', !empty($task->team_id) ? (int) $task->team_id : null);
            $this->bind(':creator', (int) $task->created_by_user_id);
            $this->bind(':title', $task->title);
            $this->bind(':description', $task->description);
            $this->bind(':start_date', $date . ' 00:00:00');
            $this->bind(':priority', $task->priority);
            $this->bind(':deadline', $newDeadline);
            $this->bind(':progress', (int) $task->progress_percent);
            $this->bind(':estimated', $this->decimal($task->estimated_hours ?? 0));
            $this->bind(':remarks', trim(($task->remarks ?? '') . "\nCarried forward from task #" . $task->task_id));
            $this->bind(':source_task_id', (int) $task->task_id);
            if ($this->execute()) {
                $count++;
            }
        }

        return $count;
    }

    public function completionMetrics(?array $visibleUserIds = null): array {
        [$where, $params] = $this->buildWhere($visibleUserIds, []);
        $this->query('SELECT
                         COUNT(*) AS total_tasks,
                         SUM(status = "completed") AS completed_tasks,
                         SUM(review_status = "approved") AS approved_tasks,
                         SUM(is_carry_forward = 1) AS carried_tasks
                      FROM tasks t ' . $where);
        $this->bindParams($params);
        $row = $this->single();
        return [
            'total' => (int) ($row->total_tasks ?? 0),
            'completed' => (int) ($row->completed_tasks ?? 0),
            'approved' => (int) ($row->approved_tasks ?? 0),
            'carried' => (int) ($row->carried_tasks ?? 0),
        ];
    }

    public function deleteTask($id, ?array $visibleUserIds = null) {
        if (!$this->getTaskById((int) $id, $visibleUserIds)) {
            return false;
        }
        $this->query('DELETE FROM tasks WHERE task_id = :id');
        $this->bind(':id', (int) $id);
        $ok = $this->execute();
        if ($ok) {
            $this->triggerIntegrationSync();
        }
        return $ok;
    }

    public function deleteMultipleTasks(array $ids, ?array $visibleUserIds = null): int {
        $count = 0;
        foreach ($ids as $id) {
            if ($this->deleteTask((int) $id, $visibleUserIds)) {
                $count++;
            }
        }
        return $count;
    }

    public function deleteTasksByEmployee(int $employeeUserId, ?array $visibleUserIds = null): int {
        $tasks = $this->getTasks($visibleUserIds, ['assigned_to_user_id' => $employeeUserId]);
        $count = 0;
        foreach ($tasks as $task) {
            if ($this->deleteTask((int) $task->task_id, $visibleUserIds)) {
                $count++;
            }
        }
        return $count;
    }

    public function respondToAssignment(int $taskId, int $userId, string $decision): bool {
        if (!in_array($decision, ['accepted', 'declined'], true)) {
            return false;
        }
        $this->query("UPDATE tasks SET acceptance_status = :dec
                      WHERE task_id = :id AND assigned_to_user_id = :uid
                        AND COALESCE(is_archived, 0) = 0 AND COALESCE(is_draft, 0) = 0");
        $this->bind(':dec', $decision);
        $this->bind(':id', $taskId);
        $this->bind(':uid', $userId);
        return $this->execute() && $this->rowCount() > 0;
    }

    public function setDraft(int $taskId, bool $draft): bool {
        if ($draft) {
            $this->query("UPDATE tasks SET is_draft = 1, board_status = 'backlog'
                          WHERE task_id = :id AND status = 'pending'
                            AND COALESCE(acceptance_status, 'pending') <> 'accepted'
                            AND COALESCE(is_archived, 0) = 0");
        } else {
            $this->query("UPDATE tasks SET is_draft = 0
                          WHERE task_id = :id AND COALESCE(is_archived, 0) = 0");
        }
        $this->bind(':id', $taskId);
        return $this->execute() && $this->rowCount() > 0;
    }

    private function buildWhere(?array $visibleUserIds, array $filters): array {
        $where = ['COALESCE(t.is_archived, 0) = 0', 'COALESCE(t.is_draft, 0) = :is_draft'];
        $params = [':is_draft' => !empty($filters['draft']) ? 1 : 0];

        if ($visibleUserIds !== null) {
            if (!$visibleUserIds) {
                $where[] = '1 = 0';
            } else {
                $keys = [];
                foreach (array_values($visibleUserIds) as $i => $id) {
                    $key = ':visible_' . $i;
                    $keys[] = $key;
                    $params[$key] = (int) $id;
                }
                $where[] = '(t.assigned_to_user_id IN (' . implode(',', $keys) . ') OR t.created_by_user_id IN (' . implode(',', $keys) . ') OR t.team_id IN (SELECT team_id FROM employees WHERE user_id IN (' . implode(',', $keys) . ')))';
            }
        }

        if (!empty($filters['team_id'])) {
            $where[] = 't.team_id = :team_id';
            $params[':team_id'] = (int)$filters['team_id'];
        }

        $now = date('Y-m-d H:i:s');
        $due = [
            'overdue'  => ['t.status <> "completed" AND t.deadline < :due_a', [$now]],
            'today'    => ['DATE(t.deadline) = :due_a', [date('Y-m-d')]],
            'upcoming' => ['t.status <> "completed" AND t.deadline BETWEEN :due_a AND :due_b', [$now, date('Y-m-d H:i:s', strtotime('+7 days'))]],
        ][$filters['due'] ?? ''] ?? null;
        if ($due) {
            $where[] = $due[0];
            $params += array_combine(array_slice([':due_a', ':due_b'], 0, count($due[1])), $due[1]);
        }

        foreach (['task_id', 'assigned_to_user_id', 'project_id', 'priority', 'status', 'review_status'] as $field) {
            if (isset($filters[$field]) && $filters[$field] !== '') {
                $where[] = 't.' . $field . ' = :' . $field;
                $params[':' . $field] = $filters[$field];
            }
        }

        if (!empty($filters['start_date'])) {
            $where[] = 'DATE(t.deadline) >= :start_date';
            $params[':start_date'] = $filters['start_date'];
        }

        if (!empty($filters['end_date'])) {
            $where[] = 'DATE(t.deadline) <= :end_date';
            $params[':end_date'] = $filters['end_date'];
        }

        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }

    private function bindParams(array $params): void {
        foreach ($params as $key => $value) {
            $this->bind($key, $value);
        }
    }

    private function validStatus(string $status): string {
        return in_array($status, self::STATUSES, true) ? $status : 'pending';
    }

    private function validPriority(string $priority): string {
        return in_array($priority, self::PRIORITIES, true) ? $priority : 'medium';
    }

    private function clampPercent($value): int {
        return min(100, max(0, (int) $value));
    }

    private function decimal($value): string {
        return number_format(max(0, (float) $value), 2, '.', '');
    }
}
