<?php
/**
 * Timesheet Model — weekly work logs submitted by employees and approved by managers.
 * All SQL uses bound parameters; ID lists are int-cast before IN() expansion.
 */

if (!class_exists('TimesheetService')) {
    require_once APPROOT . '/services/TimesheetService.php';
}

class Timesheet extends Model {

    // ---------------- Sheets ----------------

    public function getSheetForWeek(int $userId, string $weekStart) {
        $this->query('SELECT * FROM timesheets WHERE user_id = :uid AND week_start = :ws');
        $this->bind(':uid', $userId);
        $this->bind(':ws', $weekStart);
        return $this->single();
    }

    /** Fetch the sheet for a week, creating an empty draft if it does not exist yet. */
    public function getOrCreateSheet(int $userId, string $weekStart) {
        $sheet = $this->getSheetForWeek($userId, $weekStart);
        if ($sheet) {
            return $sheet;
        }
        [$ws, $we] = TimesheetService::weekBounds($weekStart);
        $this->query('INSERT IGNORE INTO timesheets (user_id, week_start, week_end, status) VALUES (:uid, :ws, :we, \'draft\')');
        $this->bind(':uid', $userId);
        $this->bind(':ws', $ws);
        $this->bind(':we', $we);
        $this->execute();
        return $this->getSheetForWeek($userId, $ws);
    }

    public function getSheetById(int $id) {
        $this->query('SELECT t.*, u.name AS employee_name, u.email AS employee_email,
                             e.department, e.job_title, e.reporting_manager_id,
                             ap.name AS approver_name
                      FROM timesheets t
                      JOIN users u ON t.user_id = u.user_id
                      LEFT JOIN employees e ON u.user_id = e.user_id
                      LEFT JOIN users ap ON t.approver_id = ap.user_id
                      WHERE t.timesheet_id = :id');
        $this->bind(':id', $id);
        return $this->single();
    }

    public function getRecentSheets(int $userId, int $limit = 8): array {
        $this->query('SELECT * FROM timesheets WHERE user_id = :uid ORDER BY week_start DESC LIMIT :lim');
        $this->bind(':uid', $userId);
        $this->bind(':lim', $limit);
        return $this->resultSet();
    }

    /** Active tasks assigned to the user for optional selection when logging hours. */
    public function getUserTasks(int $userId, int $limit = 50): array {
        try {
            $this->query("SELECT t.task_id, t.title, t.status, t.project_id, COALESCE(p.name, '') AS project_name
                          FROM tasks t
                          LEFT JOIN projects p ON t.project_id = p.project_id
                          WHERE t.assigned_to_user_id = :uid
                            AND t.status != 'completed'
                            AND COALESCE(t.is_archived, 0) = 0
                          ORDER BY t.updated_at DESC, t.task_id DESC
                          LIMIT :lim");
            $this->bind(':uid', $userId);
            $this->bind(':lim', $limit);
            return $this->resultSet();
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Search all logged timesheet entries for a user with optional keyword and YYYY-MM month filter. */
    public function searchHistory(int $userId, string $q = '', string $month = ''): array {
        $sql = 'SELECT e.*, t.status AS sheet_status, t.week_start
                FROM timesheet_entries e
                JOIN timesheets t ON e.timesheet_id = t.timesheet_id
                WHERE t.user_id = :uid';
        if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
            $sql .= ' AND e.work_date LIKE :month';
        }
        if ($q !== '') {
            $sql .= ' AND (e.description LIKE :q1 OR e.project LIKE :q2 OR e.task LIKE :q3)';
        }
        $sql .= ' ORDER BY e.work_date DESC, e.entry_id DESC LIMIT 500';

        $this->query($sql);
        $this->bind(':uid', $userId);
        if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->bind(':month', $month . '%');
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $this->bind(':q1', $like);
            $this->bind(':q2', $like);
            $this->bind(':q3', $like);
        }
        return $this->resultSet();
    }

    // ---------------- Entries ----------------

    public function getEntries(int $sheetId): array {
        $this->query('SELECT * FROM timesheet_entries WHERE timesheet_id = :sid ORDER BY work_date ASC, entry_id ASC');
        $this->bind(':sid', $sheetId);
        return $this->resultSet();
    }

    public function getEntry(int $entryId) {
        $this->query('SELECT te.*, t.user_id, t.status, t.week_start
                      FROM timesheet_entries te
                      JOIN timesheets t ON te.timesheet_id = t.timesheet_id
                      WHERE te.entry_id = :id');
        $this->bind(':id', $entryId);
        return $this->single();
    }

    public function minutesOnDate(int $sheetId, string $date, int $excludeEntryId = 0): int {
        $this->query('SELECT COALESCE(SUM(minutes), 0) AS total FROM timesheet_entries
                      WHERE timesheet_id = :sid AND work_date = :d AND entry_id <> :ex');
        $this->bind(':sid', $sheetId);
        $this->bind(':d', $date);
        $this->bind(':ex', $excludeEntryId);
        $row = $this->single();
        return $row ? (int) $row->total : 0;
    }

    public function addEntry(int $sheetId, array $e): bool {
        $this->query('INSERT INTO timesheet_entries (timesheet_id, task_id, project_id, work_date, project, task, description, minutes, billable)
                      VALUES (:sid, :tid, :pid, :d, :p, :t, :desc, :m, :b)');
        $this->bind(':sid', $sheetId);
        $this->bind(':tid', $e['task_id'] ?? null);
        $this->bind(':pid', $e['project_id'] ?? null);
        $this->bind(':d', $e['work_date']);
        $this->bind(':p', $e['project']);
        $this->bind(':t', $e['task']);
        $this->bind(':desc', $e['description'] !== '' ? $e['description'] : null);
        $this->bind(':m', (int) $e['minutes']);
        $this->bind(':b', $e['billable'] ? 1 : 0);
        $ok = $this->execute();
        if ($ok) { $this->recalcTotal($sheetId); }
        return $ok;
    }

    public function updateEntry(int $entryId, int $sheetId, array $e): bool {
        $this->query('UPDATE timesheet_entries
                      SET work_date = :d, project_id = :pid, project = :p, task = :t, description = :desc, minutes = :m, billable = :b
                      WHERE entry_id = :id AND timesheet_id = :sid');
        $this->bind(':pid', $e['project_id'] ?? null);
        $this->bind(':d', $e['work_date']);
        $this->bind(':p', $e['project']);
        $this->bind(':t', $e['task']);
        $this->bind(':desc', $e['description'] !== '' ? $e['description'] : null);
        $this->bind(':m', (int) $e['minutes']);
        $this->bind(':b', $e['billable'] ? 1 : 0);
        $this->bind(':id', $entryId);
        $this->bind(':sid', $sheetId);
        $ok = $this->execute();
        if ($ok) { $this->recalcTotal($sheetId); }
        return $ok;
    }

    public function deleteEntry(int $entryId, int $sheetId): bool {
        $this->query('DELETE FROM timesheet_entries WHERE entry_id = :id AND timesheet_id = :sid');
        $this->bind(':id', $entryId);
        $this->bind(':sid', $sheetId);
        $ok = $this->execute() && $this->rowCount() > 0;
        if ($ok) { $this->recalcTotal($sheetId); }
        return $ok;
    }

    /**
     * Write a check-in into the timesheet: one automatic line per task per day.
     * Later check-ins on the same task/day add their minutes to that line and
     * append their note, so the sheet stays readable.
     * @return int Entry ID, or 0 on failure
     */
    public function addOrMergeAutoEntry(int $sheetId, string $date, int $taskId, string $project, string $task, int $minutes, string $note, ?int $projectId = null): int {
        $stamp = date('H:i') . ' — ' . $note;
        $this->query('SELECT entry_id FROM timesheet_entries
                      WHERE timesheet_id = :sid AND work_date = :d AND task_id = :t AND is_auto = 1
                      LIMIT 1');
        $this->bind(':sid', $sheetId);
        $this->bind(':d', $date);
        $this->bind(':t', $taskId);
        $existing = $this->single();

        if ($existing) {
            $this->query('UPDATE timesheet_entries
                          SET minutes = minutes + :m,
                              description = TRIM(CONCAT(COALESCE(description, \'\'), \'\n\', :note))
                          WHERE entry_id = :id');
            $this->bind(':m', $minutes);
            $this->bind(':note', $stamp);
            $this->bind(':id', (int) $existing->entry_id);
            $ok = $this->execute();
            $entryId = (int) $existing->entry_id;
        } else {
            $this->query('INSERT INTO timesheet_entries (timesheet_id, task_id, project_id, work_date, project, task, description, minutes, billable, is_auto)
                          VALUES (:sid, :t, :pid, :d, :p, :task, :descr, :m, 0, 1)');
            $this->bind(':pid', $projectId);
            $this->bind(':sid', $sheetId);
            $this->bind(':t', $taskId);
            $this->bind(':d', $date);
            $this->bind(':p', mb_substr($project, 0, 150));
            $this->bind(':task', mb_substr($task, 0, 200));
            $this->bind(':descr', $stamp);
            $this->bind(':m', $minutes);
            $ok = $this->execute();
            $entryId = $ok ? (int) $this->lastInsertId() : 0;
        }

        if ($ok) {
            $this->recalcTotal($sheetId);
        }
        return $ok ? $entryId : 0;
    }

    public function countEntries(int $sheetId): int {
        $this->query('SELECT COUNT(*) AS c FROM timesheet_entries WHERE timesheet_id = :sid');
        $this->bind(':sid', $sheetId);
        $row = $this->single();
        return $row ? (int) $row->c : 0;
    }

    private function recalcTotal(int $sheetId): void {
        $this->query('UPDATE timesheets
                      SET total_minutes = (SELECT COALESCE(SUM(minutes), 0) FROM timesheet_entries WHERE timesheet_id = :sid)
                      WHERE timesheet_id = :sid2');
        $this->bind(':sid', $sheetId);
        $this->bind(':sid2', $sheetId);
        $this->execute();
    }

    // ---------------- Workflow ----------------

    /** Move a draft/rejected sheet to 'submitted'. Returns false if it was not editable. */
    public function submit(int $sheetId, int $userId, string $notes, ?string $ip): bool {
        $this->query('UPDATE timesheets
                      SET status = \'submitted\', submitted_at = :now, employee_notes = :notes,
                          approver_id = NULL, reviewed_at = NULL, manager_comments = NULL
                      WHERE timesheet_id = :id AND user_id = :uid AND status IN (\'draft\', \'rejected\')');
        $this->bind(':now', date('Y-m-d H:i:s'));
        $this->bind(':notes', $notes !== '' ? $notes : null);
        $this->bind(':id', $sheetId);
        $this->bind(':uid', $userId);
        $ok = $this->execute() && $this->rowCount() > 0;
        if ($ok) {
            $this->logAction($sheetId, $userId, 'submitted', $notes, $ip);
        }
        return $ok;
    }

    /** Reopen a submitted (not yet approved) sheet back to draft so the employee can add more work entries. */
    public function reopenToDraft(int $sheetId, int $userId, ?string $ip): bool {
        $this->query('UPDATE timesheets
                      SET status = \'draft\', submitted_at = NULL
                      WHERE timesheet_id = :id AND user_id = :uid AND status IN (\'submitted\', \'approved\')');
        $this->bind(':id', $sheetId);
        $this->bind(':uid', $userId);
        $ok = $this->execute() && $this->rowCount() > 0;
        if ($ok) {
            $this->logAction($sheetId, $userId, 'reopened', 'Reopened to add more work entries', $ip);
        }
        return $ok;
    }

    /** Timestamp of the latest approval action on a sheet, or null if never approved. */
    public function lastApprovedAt(int $sheetId): ?string {
        try {
            $this->query("SELECT MAX(created_at) AS approved_at FROM timesheet_approvals WHERE timesheet_id = :id AND action = 'approved'");
            $this->bind(':id', $sheetId);
            $row = $this->single();
            return !empty($row->approved_at) ? (string) $row->approved_at : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Approve or reject a submitted sheet. Guarded on status so double-clicks are harmless. */
    public function review(int $sheetId, int $reviewerId, string $decision, string $comments, ?string $ip): bool {
        $this->query('UPDATE timesheets
                      SET status = :st, approver_id = :rid, reviewed_at = :now, manager_comments = :c
                      WHERE timesheet_id = :id AND status = \'submitted\' AND user_id <> :rid2');
        $this->bind(':st', $decision);
        $this->bind(':rid', $reviewerId);
        $this->bind(':now', date('Y-m-d H:i:s'));
        $this->bind(':c', $comments !== '' ? $comments : null);
        $this->bind(':id', $sheetId);
        $this->bind(':rid2', $reviewerId);
        $ok = $this->execute() && $this->rowCount() > 0;
        if ($ok) {
            $this->logAction($sheetId, $reviewerId, $decision, $comments, $ip);
        }
        return $ok;
    }

    private function logAction(int $sheetId, int $actorId, string $action, string $comments, ?string $ip): void {
        $this->query('INSERT INTO timesheet_approvals (timesheet_id, actor_id, action, comments, ip_address)
                      VALUES (:sid, :aid, :act, :c, :ip)');
        $this->bind(':sid', $sheetId);
        $this->bind(':aid', $actorId);
        $this->bind(':act', $action);
        $this->bind(':c', $comments !== '' ? $comments : null);
        $this->bind(':ip', $ip);
        $this->execute();
    }

    public function getHistory(int $sheetId): array {
        $this->query('SELECT tsa.*, u.name AS actor_name
                      FROM timesheet_approvals tsa
                      JOIN users u ON tsa.actor_id = u.user_id
                      WHERE tsa.timesheet_id = :sid
                      ORDER BY tsa.created_at ASC, tsa.timesheet_approval_id ASC');
        $this->bind(':sid', $sheetId);
        return $this->resultSet();
    }

    // ---------------- Approver scope ----------------

    /**
     * User IDs whose timesheets the given reviewer may approve.
     * null = unrestricted (admin / ceo / employer). Never includes the reviewer.
     *  - manager / team_leader : direct reports + members of teams they lead/manage
     *  - hr                    : managers, team leaders, finance, analysts, and anyone without a reporting manager
     */
    public function getReviewableUserIds(string $role, int $reviewerId): ?array {
        if (in_array($role, ['admin', 'ceo', 'employer'], true)) {
            return null;
        }

        if ($role === 'hr') {
            $this->query("SELECT u.user_id
                          FROM users u
                          JOIN roles r ON u.role_id = r.role_id
                          LEFT JOIN employees e ON u.user_id = e.user_id
                          WHERE u.user_id <> :uid
                            AND (r.role_name IN ('manager', 'team_leader', 'finance', 'analyst')
                                 OR (r.role_name NOT IN ('admin', 'ceo', 'hr')
                                     AND (e.reporting_manager_id IS NULL OR e.reporting_manager_id = 0)))");
            $this->bind(':uid', $reviewerId);
        } elseif (in_array($role, ['manager', 'team_leader'], true)) {
            $this->query('SELECT DISTINCT e.user_id
                          FROM employees e
                          LEFT JOIN teams t ON e.team_id = t.team_id
                          WHERE e.user_id <> :uid
                            AND (e.reporting_manager_id = :uid2
                                 OR t.team_leader_user_id = :uid3
                                 OR t.manager_user_id = :uid4)');
            $this->bind(':uid', $reviewerId);
            $this->bind(':uid2', $reviewerId);
            $this->bind(':uid3', $reviewerId);
            $this->bind(':uid4', $reviewerId);
        } else {
            return [];
        }

        return array_values(array_unique(array_map(fn($r) => (int) $r->user_id, $this->resultSet())));
    }

    /** Submitted (or reviewed, when $status != 'submitted') sheets visible to a reviewer. */
    public function getSheetsForReviewer(?array $userIds, int $reviewerId, string $status = 'submitted', int $limit = 100): array {
        if (is_array($userIds) && empty($userIds)) {
            return [];
        }
        $sql = 'SELECT t.*, u.name AS employee_name, e.department, e.job_title, ap.name AS approver_name,
                       (SELECT COUNT(*) FROM timesheet_entries te WHERE te.timesheet_id = t.timesheet_id) AS entry_count
                FROM timesheets t
                JOIN users u ON t.user_id = u.user_id
                LEFT JOIN employees e ON u.user_id = e.user_id
                LEFT JOIN users ap ON t.approver_id = ap.user_id
                WHERE t.user_id <> :rid';
        if ($status === 'submitted') {
            $sql .= " AND t.status = 'submitted'";
            $order = ' ORDER BY t.submitted_at ASC';
        } else {
            $sql .= " AND t.status IN ('approved', 'rejected')";
            $order = ' ORDER BY t.reviewed_at DESC';
        }
        if (is_array($userIds)) {
            $sql .= ' AND t.user_id IN (' . implode(',', array_map('intval', $userIds)) . ')';
        }
        $sql .= $order . ' LIMIT :lim';

        $this->query($sql);
        $this->bind(':rid', $reviewerId);
        $this->bind(':lim', $limit);
        return $this->resultSet();
    }

    /** Who should be notified when $userId submits a sheet (mirrors the leave / attendance hierarchy). */
    public function findApproverIds(int $userId): array {
        $this->query('SELECT r.role_name, e.reporting_manager_id
                      FROM users u
                      JOIN roles r ON u.role_id = r.role_id
                      LEFT JOIN employees e ON u.user_id = e.user_id
                      WHERE u.user_id = :uid');
        $this->bind(':uid', $userId);
        $row = $this->single();
        if (!$row) {
            return [];
        }

        $role = (string) $row->role_name;
        if (in_array($role, ['employee', 'sales_person'], true) && !empty($row->reporting_manager_id)) {
            return [(int) $row->reporting_manager_id];
        }

        $target = ($role === 'hr') ? 'admin' : 'hr';
        $this->query('SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id
                      WHERE r.role_name = :rn AND u.status = \'active\' AND u.user_id <> :uid');
        $this->bind(':rn', $target);
        $this->bind(':uid', $userId);
        return array_map(fn($r) => (int) $r->user_id, $this->resultSet());
    }

    // ---------------- Context for the weekly grid ----------------

    /** ['Y-m-d' => worked_minutes] from attendance, so employees/managers can compare logged vs. clocked time. */
    public function getAttendanceMinutes(int $userId, string $from, string $to): array {
        $this->query('SELECT work_date, worked_minutes, login_at, logout_at
                      FROM attendance WHERE user_id = :uid AND work_date BETWEEN :f AND :t');
        $this->bind(':uid', $userId);
        $this->bind(':f', $from);
        $this->bind(':t', $to);
        $out = [];
        foreach ($this->resultSet() as $r) {
            $out[$r->work_date] = (int) $r->worked_minutes;
        }
        return $out;
    }

    /** ['Y-m-d' => holiday name] for the range. */
    public function getHolidaysBetween(string $from, string $to): array {
        $this->query('SELECT holiday_date, holiday_name FROM holidays WHERE holiday_date BETWEEN :f AND :t');
        $this->bind(':f', $from);
        $this->bind(':t', $to);
        $out = [];
        foreach ($this->resultSet() as $r) {
            $out[$r->holiday_date] = $r->holiday_name;
        }
        return $out;
    }

    /** ['Y-m-d' => leave type] of approved leave days in the range. */
    public function getLeaveDays(int $userId, string $from, string $to): array {
        $this->query('SELECT from_date, to_date, leave_type, half_day FROM leave_requests
                      WHERE user_id = :uid AND status = \'approved\' AND from_date <= :t AND to_date >= :f');
        $this->bind(':uid', $userId);
        $this->bind(':f', $from);
        $this->bind(':t', $to);
        $out = [];
        foreach ($this->resultSet() as $r) {
            $d = max($r->from_date, $from);
            $end = min($r->to_date, $to);
            while ($d <= $end) {
                $out[$d] = $r->leave_type . ($r->half_day ? ' (½ day)' : '');
                $d = date('Y-m-d', strtotime($d . ' +1 day'));
            }
        }
        return $out;
    }
}
