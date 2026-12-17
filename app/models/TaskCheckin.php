<?php
/**
 * TaskCheckin Model — hourly status updates on assigned tasks.
 * Each check-in updates the task (status / progress / actual hours) and is
 * written into the employee's weekly timesheet by the controller.
 */

if (!class_exists('CheckinService')) {
    require_once APPROOT . '/services/CheckinService.php';
}

class TaskCheckin extends Model {

    /** Open tasks assigned to the user, with project name (if any). */
    public function getOpenTasksForUser(int $userId): array {
        $this->query('SELECT t.task_id, t.title, t.status, t.progress_percent, t.deadline, t.priority, t.project_id,
                             p.name AS project_name
                      FROM tasks t
                      LEFT JOIN projects p ON t.project_id = p.project_id
                      WHERE t.assigned_to_user_id = :u
                        AND t.status <> \'completed\'
                        AND COALESCE(t.is_archived, 0) = 0
                      ORDER BY t.project_id IS NULL, p.name ASC, t.deadline ASC');
        $this->bind(':u', $userId);
        return $this->resultSet();
    }

    public function getTask(int $taskId) {
        $this->query('SELECT t.*, p.name AS project_name, p.manager_user_id
                      FROM tasks t LEFT JOIN projects p ON t.project_id = p.project_id
                      WHERE t.task_id = :t');
        $this->bind(':t', $taskId);
        return $this->single();
    }

    public function getTodayAttendance(int $userId) {
        $this->query('SELECT login_at, logout_at FROM attendance WHERE user_id = :u AND work_date = :d');
        $this->bind(':u', $userId);
        $this->bind(':d', date('Y-m-d'));
        return $this->single();
    }

    public function lastCheckinToday(int $userId): ?string {
        $this->query('SELECT MAX(created_at) AS last_at FROM task_checkins WHERE user_id = :u AND created_at >= :d');
        $this->bind(':u', $userId);
        $this->bind(':d', date('Y-m-d 00:00:00'));
        $row = $this->single();
        return ($row && $row->last_at) ? (string) $row->last_at : null;
    }

    public function record(array $c): int {
        $this->query('INSERT INTO task_checkins (task_id, project_id, user_id, work_status, progress_percent, minutes, note, source, created_at)
                      VALUES (:t, :p, :u, :ws, :pr, :m, :n, :src, :at)');
        $this->bind(':t', (int) $c['task_id']);
        $this->bind(':p', $c['project_id'] ? (int) $c['project_id'] : null);
        $this->bind(':u', (int) $c['user_id']);
        $this->bind(':ws', $c['work_status']);
        $this->bind(':pr', (int) $c['progress']);
        $this->bind(':m', (int) $c['minutes']);
        $this->bind(':n', $c['note']);
        $this->bind(':src', $c['source'] === 'prompt' ? 'prompt' : 'manual');
        $this->bind(':at', date('Y-m-d H:i:s'));
        return $this->execute() ? (int) $this->lastInsertId() : 0;
    }

    /** Push the check-in onto the task: status, board_status, progress and accumulated actual hours. */
    public function applyToTask(int $taskId, string $status, int $progress, int $minutes): bool {
        $boardStatus = $status === 'completed' ? 'done' : 'in_progress';
        $this->query('UPDATE tasks
                      SET status = :st,
                          board_status = :bs,
                          progress_percent = :pr,
                          actual_hours = LEAST(999.99, COALESCE(actual_hours, 0) + :hrs),
                          completed_at = CASE WHEN :st2 = \'completed\' THEN COALESCE(completed_at, NOW()) ELSE completed_at END,
                          review_status = CASE WHEN :st3 = \'completed\' THEN \'pending_review\' ELSE review_status END
                      WHERE task_id = :t');
        $this->bind(':st', $status);
        $this->bind(':bs', $boardStatus);
        $this->bind(':st2', $status);
        $this->bind(':st3', $status);
        $this->bind(':pr', $progress);
        $this->bind(':hrs', number_format($minutes / 60, 2, '.', ''));
        $this->bind(':t', $taskId);
        return $this->execute();
    }

    /** Active admin user IDs for project/task hourly status notifications. */
    public function getActiveAdminIds(): array {
        $this->query('SELECT u.user_id
                      FROM users u
                      JOIN roles r ON u.role_id = r.role_id
                      WHERE LOWER(r.role_name) = "admin" AND LOWER(u.status) = "active"');
        return array_map(fn($r) => (int) $r->user_id, $this->resultSet());
    }

    public function linkTimesheetEntry(int $checkinId, int $entryId): void {
        $this->query('UPDATE task_checkins SET timesheet_entry_id = :e WHERE checkin_id = :c');
        $this->bind(':e', $entryId);
        $this->bind(':c', $checkinId);
        $this->execute();
    }

    public function getCheckinsForUser(int $userId, string $from, string $to): array {
        $this->query('SELECT c.*, t.title AS task_title, p.name AS project_name
                      FROM task_checkins c
                      JOIN tasks t ON c.task_id = t.task_id
                      LEFT JOIN projects p ON c.project_id = p.project_id
                      WHERE c.user_id = :u AND c.created_at BETWEEN :f AND :t
                      ORDER BY c.created_at DESC, c.checkin_id DESC');
        $this->bind(':u', $userId);
        $this->bind(':f', $from . ' 00:00:00');
        $this->bind(':t', $to . ' 23:59:59');
        return $this->resultSet();
    }

    /**
     * Users due an hourly reminder right now (used by the cron job):
     * checked in today, not checked out, have open tasks, and no check-in within $interval minutes.
     */
    public function usersDueForReminder(int $interval = CheckinService::DEFAULT_INTERVAL_MINUTES): array {
        $cutoff = date('Y-m-d H:i:s', time() - $interval * 60);
        $this->query('SELECT a.user_id, a.login_at, u.name,
                             (SELECT COUNT(*) FROM tasks t WHERE t.assigned_to_user_id = a.user_id
                                 AND t.status <> \'completed\' AND COALESCE(t.is_archived, 0) = 0) AS open_tasks,
                             (SELECT MAX(c.created_at) FROM task_checkins c WHERE c.user_id = a.user_id AND c.created_at >= :day) AS last_checkin
                      FROM attendance a
                      JOIN users u ON a.user_id = u.user_id
                      WHERE a.work_date = :d AND a.login_at IS NOT NULL AND a.logout_at IS NULL
                        AND u.status = \'active\'
                        AND a.login_at <= :cut');
        $this->bind(':day', date('Y-m-d 00:00:00'));
        $this->bind(':d', date('Y-m-d'));
        $this->bind(':cut', $cutoff);
        $due = [];
        foreach ($this->resultSet() as $r) {
            if (CheckinService::isDue($r->login_at, null, $r->last_checkin, (int) $r->open_tasks, date('Y-m-d H:i:s'), null, $interval)) {
                $due[] = $r;
            }
        }
        return $due;
    }
}
