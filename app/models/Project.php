<?php
/**
 * Project Model — projects, members, project tasks and project-level rollups.
 * Tasks live in the existing `tasks` table (linked by tasks.project_id) so they
 * also appear on the Task Board. All SQL uses bound parameters.
 */

if (!class_exists('CheckinService')) {
    require_once APPROOT . '/services/CheckinService.php';
}
if (!class_exists('ProjectFinance')) {
    require_once APPROOT . '/models/ProjectFinance.php';
}

class Project extends Model {

    /** Roles that see every project (finance: read only, to follow budgets and costs). */
    public const ALL_ACCESS_ROLES = ['admin', 'ceo', 'employer', 'hr', 'finance'];
    /** Roles that may create projects. */
    public const CREATOR_ROLES = ['admin', 'ceo', 'employer', 'manager', 'team_leader'];

    // ---------------- Access ----------------

    public function isMember(int $projectId, int $userId): bool {
        $this->query('SELECT 1 FROM project_members WHERE project_id = :p AND user_id = :u');
        $this->bind(':p', $projectId);
        $this->bind(':u', $userId);
        return (bool) $this->single();
    }

    public function canView($project, string $role, int $uid): bool {
        if (!$project) { return false; }
        if (in_array($role, self::ALL_ACCESS_ROLES, true)) { return true; }
        if ((int) $project->manager_user_id === $uid || (int) $project->created_by_user_id === $uid) { return true; }
        if ($this->isMember((int) $project->project_id, $uid)) { return true; }
        return !empty($project->team_id) && $this->isInTeam((int) $project->team_id, $uid);
    }

    /** Is the user on this team (employees.team_id)? */
    public function isInTeam(int $teamId, int $userId): bool {
        $this->query('SELECT 1 FROM employees WHERE team_id = :t AND user_id = :u');
        $this->bind(':t', $teamId);
        $this->bind(':u', $userId);
        return (bool) $this->single();
    }

    /**
     * Add every active member of the project's team as a project member so they
     * show up as assignees and in hour reports. Idempotent (INSERT IGNORE).
     */
    public function syncTeamMembers(int $projectId, int $teamId, ?int $addedBy): int {
        if ($teamId <= 0) { return 0; }
        $this->query("INSERT IGNORE INTO project_members (project_id, user_id, role_label, added_by_user_id)
                      SELECT :p, e.user_id, 'Team member', :by
                      FROM employees e JOIN users u ON u.user_id = e.user_id
                      WHERE e.team_id = :t AND u.status = 'active'");
        $this->bind(':p', $projectId);
        $this->bind(':by', $addedBy);
        $this->bind(':t', $teamId);
        return $this->execute() ? $this->rowCount() : 0;
    }

    /** Edit project, manage members, create/assign tasks. */
    public function canManage($project, string $role, int $uid): bool {
        if (!$project) { return false; }
        if (in_array($role, ['admin', 'ceo', 'employer'], true)) { return true; }
        return (int) $project->manager_user_id === $uid || (int) $project->created_by_user_id === $uid;
    }

    // ---------------- Projects ----------------

    public function getProjects(string $role, int $uid, string $status = ''): array {
        $sql = 'SELECT p.*, m.name AS manager_name, tm.name AS team_name,
                       (SELECT COUNT(*) FROM project_members pm WHERE pm.project_id = p.project_id) AS member_count,
                       (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.project_id) AS task_total,
                       (SELECT COUNT(*) FROM tasks t WHERE t.project_id = p.project_id AND t.status = \'completed\') AS task_done
                FROM projects p
                LEFT JOIN users m ON p.manager_user_id = m.user_id
                LEFT JOIN teams tm ON p.team_id = tm.team_id
                WHERE 1 = 1';
        $params = [];
        if (!in_array($role, self::ALL_ACCESS_ROLES, true)) {
            $sql .= ' AND (p.manager_user_id = :u1 OR p.created_by_user_id = :u2
                           OR EXISTS (SELECT 1 FROM project_members pm2 WHERE pm2.project_id = p.project_id AND pm2.user_id = :u3)
                           OR (p.team_id IS NOT NULL AND EXISTS (SELECT 1 FROM employees e2 WHERE e2.team_id = p.team_id AND e2.user_id = :u4)))';
            $params[':u1'] = $uid; $params[':u2'] = $uid; $params[':u3'] = $uid; $params[':u4'] = $uid;
        }
        if ($status !== '' && in_array($status, CheckinService::PROJECT_STATUSES, true)) {
            $sql .= ' AND p.status = :st';
            $params[':st'] = $status;
        }
        $sql .= " ORDER BY FIELD(p.status, 'active', 'planning', 'on_hold', 'completed', 'cancelled'), p.end_date IS NULL, p.end_date ASC, p.name ASC";
        $this->query($sql);
        foreach ($params as $k => $v) { $this->bind($k, $v); }
        $projects = $this->resultSet();
        $minutes = $projects ? (new ProjectFinance())->minutesByProject(array_map(fn($p) => (int) $p->project_id, $projects)) : [];
        foreach ($projects as $p) { $p->logged_minutes = $minutes[(int) $p->project_id] ?? 0; }
        return $projects;
    }

    public function getProject(int $id) {
        $this->query('SELECT p.*, m.name AS manager_name, c.name AS creator_name, tm.name AS team_name
                      FROM projects p
                      LEFT JOIN users m ON p.manager_user_id = m.user_id
                      LEFT JOIN users c ON p.created_by_user_id = c.user_id
                      LEFT JOIN teams tm ON p.team_id = tm.team_id
                      WHERE p.project_id = :id');
        $this->bind(':id', $id);
        return $this->single();
    }

    public function createProject(array $d, int $creatorId) {
        $this->query('INSERT INTO projects (name, code, client_name, description, manager_user_id, team_id, status, start_date, end_date, budget_hours, created_by_user_id)
                      VALUES (:n, :code, :client, :descr, :mgr, :team, :st, :sd, :ed, :bh, :by)');
        $this->bindProject($d);
        $this->bind(':by', $creatorId);
        if (!$this->execute()) {
            return false;
        }
        $id = (int) $this->lastInsertId();
        // Manager is always a member so they show up in assignee lists and reports.
        if (!empty($d['manager_user_id'])) {
            $this->addMember($id, (int) $d['manager_user_id'], 'Project Manager', $creatorId);
        }
        if (!empty($d['team_id'])) {
            $this->syncTeamMembers($id, (int) $d['team_id'], $creatorId);
        }
        return $id;
    }

    public function updateProject(int $id, array $d): bool {
        $this->query('UPDATE projects SET name = :n, code = :code, client_name = :client, description = :descr,
                             manager_user_id = :mgr, team_id = :team, status = :st, start_date = :sd, end_date = :ed, budget_hours = :bh
                      WHERE project_id = :id');
        $this->bindProject($d);
        $this->bind(':id', $id);
        $ok = $this->execute();
        if ($ok && !empty($d['manager_user_id'])) {
            $this->addMember($id, (int) $d['manager_user_id'], 'Project Manager', null);
        }
        if ($ok && !empty($d['team_id'])) {
            $this->syncTeamMembers($id, (int) $d['team_id'], null);
        }
        return $ok;
    }

    private function bindProject(array $d): void {
        $this->bind(':n', $d['name']);
        $this->bind(':code', $d['code'] !== '' ? $d['code'] : null);
        $this->bind(':client', $d['client_name'] !== '' ? $d['client_name'] : null);
        $this->bind(':descr', $d['description'] !== '' ? $d['description'] : null);
        $this->bind(':mgr', !empty($d['manager_user_id']) ? (int) $d['manager_user_id'] : null);
        $this->bind(':team', !empty($d['team_id']) ? (int) $d['team_id'] : null);
        $this->bind(':st', $d['status']);
        $this->bind(':sd', $d['start_date'] !== '' ? $d['start_date'] : null);
        $this->bind(':ed', $d['end_date'] !== '' ? $d['end_date'] : null);
        $this->bind(':bh', ($d['budget_hours'] !== '' && $d['budget_hours'] !== null) ? number_format((float) $d['budget_hours'], 2, '.', '') : null);
    }

    // ---------------- Members ----------------

    public function getMembers(int $projectId): array {
        $this->query('SELECT pm.*, u.name, u.email, r.role_name,
                             (SELECT COUNT(*) FROM tasks t WHERE t.project_id = pm.project_id AND t.assigned_to_user_id = pm.user_id AND t.status <> \'completed\') AS open_tasks
                      FROM project_members pm
                      JOIN users u ON pm.user_id = u.user_id
                      LEFT JOIN roles r ON u.role_id = r.role_id
                      WHERE pm.project_id = :p
                      ORDER BY u.name ASC');
        $this->bind(':p', $projectId);
        $members = $this->resultSet();
        $minutes = (new ProjectFinance())->minutesInProject($projectId, 'user_id');
        foreach ($members as $m) { $m->logged_minutes = $minutes[(int) $m->user_id] ?? 0; }
        return $members;
    }

    public function addMember(int $projectId, int $userId, ?string $label, ?int $addedBy): bool {
        $this->query('INSERT IGNORE INTO project_members (project_id, user_id, role_label, added_by_user_id) VALUES (:p, :u, :l, :by)');
        $this->bind(':p', $projectId);
        $this->bind(':u', $userId);
        $this->bind(':l', $label !== '' ? $label : null);
        $this->bind(':by', $addedBy);
        return $this->execute();
    }

    public function removeMember(int $projectId, int $userId): bool {
        $this->query('DELETE FROM project_members WHERE project_id = :p AND user_id = :u');
        $this->bind(':p', $projectId);
        $this->bind(':u', $userId);
        return $this->execute() && $this->rowCount() > 0;
    }

    public function countOpenTasksFor(int $projectId, int $userId): int {
        $this->query('SELECT COUNT(*) AS c FROM tasks WHERE project_id = :p AND assigned_to_user_id = :u AND status <> \'completed\'');
        $this->bind(':p', $projectId);
        $this->bind(':u', $userId);
        $row = $this->single();
        return $row ? (int) $row->c : 0;
    }

    /** Active users that can be added to projects / chosen as manager. */
    public function getActiveUsers(): array {
        $this->query("SELECT u.user_id, u.name, r.role_name FROM users u JOIN roles r ON u.role_id = r.role_id
                      WHERE u.status = 'active' ORDER BY u.name ASC");
        return $this->resultSet();
    }

    // ---------------- Tasks ----------------

    public function getTasks(int $projectId): array {
        $this->query('SELECT t.*, a.name AS assignee_name,
                             (SELECT MAX(c.created_at) FROM task_checkins c WHERE c.task_id = t.task_id) AS last_checkin_at,
                             (SELECT c.work_status FROM task_checkins c WHERE c.task_id = t.task_id ORDER BY c.created_at DESC, c.checkin_id DESC LIMIT 1) AS last_work_status
                      FROM tasks t
                      LEFT JOIN users a ON t.assigned_to_user_id = a.user_id
                      WHERE t.project_id = :p
                      ORDER BY FIELD(t.status, \'in_progress\', \'pending\', \'completed\'), t.deadline ASC, t.task_id ASC');
        $this->bind(':p', $projectId);
        $tasks = $this->resultSet();
        $minutes = (new ProjectFinance())->minutesInProject($projectId, 'task_id');
        foreach ($tasks as $t) { $t->logged_minutes = $minutes[(int) $t->task_id] ?? 0; }
        return $tasks;
    }

    public function addTask(int $projectId, array $d, int $creatorId) {
        $this->query('INSERT INTO tasks (assigned_to_user_id, project_id, created_by_user_id, title, description, start_date,
                                         priority, deadline, status, progress_percent, estimated_hours, review_status)
                      VALUES (:a, :p, :by, :title, :descr, :sd, :prio, :dl, \'pending\', 0, :est, \'not_submitted\')');
        $this->bind(':a', (int) $d['assigned_to_user_id']);
        $this->bind(':p', $projectId);
        $this->bind(':by', $creatorId);
        $this->bind(':title', $d['title']);
        $this->bind(':descr', $d['description'] !== '' ? $d['description'] : null);
        $this->bind(':sd', date('Y-m-d H:i:s'));
        $this->bind(':prio', $d['priority']);
        $this->bind(':dl', $d['deadline']);
        $this->bind(':est', number_format((float) $d['estimated_hours'], 2, '.', ''));
        return $this->execute() ? (int) $this->lastInsertId() : false;
    }

    public function getTaskInProject(int $taskId, int $projectId) {
        $this->query('SELECT * FROM tasks WHERE task_id = :t AND project_id = :p');
        $this->bind(':t', $taskId);
        $this->bind(':p', $projectId);
        return $this->single();
    }

    public function reassignTask(int $taskId, int $projectId, int $userId): bool {
        $this->query('UPDATE tasks SET assigned_to_user_id = :u WHERE task_id = :t AND project_id = :p');
        $this->bind(':u', $userId);
        $this->bind(':t', $taskId);
        $this->bind(':p', $projectId);
        return $this->execute();
    }

    // ---------------- Activity ----------------

    public function getRecentCheckins(int $projectId, int $limit = 30): array {
        $this->query('SELECT c.*, u.name AS user_name, t.title AS task_title
                      FROM task_checkins c
                      JOIN users u ON c.user_id = u.user_id
                      JOIN tasks t ON c.task_id = t.task_id
                      WHERE c.project_id = :p
                      ORDER BY c.created_at DESC, c.checkin_id DESC
                      LIMIT :lim');
        $this->bind(':p', $projectId);
        $this->bind(':lim', $limit);
        return $this->resultSet();
    }
}
