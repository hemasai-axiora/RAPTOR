<?php
/**
 * TaskBoardService — pure rules for the Work Board (Kanban).
 *
 * No database access here, so every rule is covered by the offline suite
 * bin/test_task_board.php. The model (WorkBoard) and controller
 * (BoardController) call into these helpers.
 *
 * Column ↔ legacy status mapping (tasks.status is still what the rest of
 * Raptor reads — check-ins, reviews, dashboards, payroll targets):
 *
 *   backlog, todo           → pending
 *   in_progress, in_review  → in_progress
 *   done                    → completed
 */
class TaskBoardService {

    /** Board columns in display order. */
    public const COLUMNS = [
        'backlog'     => 'Backlog',
        'todo'        => 'Todo',
        'in_progress' => 'In Progress',
        'in_review'   => 'In Review',
        'done'        => 'Done',
    ];

    public const PRIORITIES = ['low', 'medium', 'high'];

    /** Roles that may move / assign any task they can see. */
    public const ALL_ACCESS_ROLES = ['admin', 'ceo', 'employer'];

    /** Roles that may assign tasks to other people (within their visible scope). */
    public const ASSIGNER_ROLES = ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'];

    /** A task counts as "working" if its assignee checked in on it within this window. */
    public const WORKING_CHECKIN_MINUTES = 75;

    /** …or if it was moved/edited on the board this recently while In Progress. */
    public const WORKING_TOUCH_MINUTES = 15;

    public const MAX_TITLE = 150;
    public const MAX_DESCRIPTION = 5000;
    public const MAX_COMMENT = 2000;

    public static function isColumn(string $column): bool {
        return array_key_exists($column, self::COLUMNS);
    }

    /** tasks.status value for a board column. */
    public static function legacyStatus(string $column): string {
        switch ($column) {
            case 'done':
                return 'completed';
            case 'in_progress':
            case 'in_review':
                return 'in_progress';
            default:
                return 'pending';
        }
    }

    /**
     * Which column a task shows in. board_status wins while it agrees with
     * tasks.status; if another screen (Task Board, check-ins, review) changed
     * the status since, the status wins and we pick its natural column.
     */
    public static function column(?string $boardStatus, string $status): string {
        if ($boardStatus !== null && self::isColumn($boardStatus) && self::legacyStatus($boardStatus) === $status) {
            return $boardStatus;
        }
        switch ($status) {
            case 'completed':
                return 'done';
            case 'in_progress':
                return 'in_progress';
            default:
                return 'todo';
        }
    }

    /**
     * review_status after moving to a column. Moving to In Review or Done
     * submits for review (an existing approval is kept on Done); anything
     * earlier withdraws it.
     */
    public static function reviewStatusFor(string $column, string $current): string {
        if ($column === 'done') {
            return $current === 'approved' ? 'approved' : 'pending_review';
        }
        if ($column === 'in_review') {
            return 'pending_review';
        }
        return 'not_submitted';
    }

    /** Short issue key prefix from the project code or name, e.g. "RAP-01" → "RAP", "Website Revamp" → "WR". */
    public static function keyPrefix(?string $code, ?string $projectName): string {
        $code = strtoupper(trim((string) $code));
        if ($code !== '' && preg_match('/^[A-Z0-9]+/', $code, $m)) {
            $letters = preg_replace('/\d+$/', '', $m[0]);
            $prefix = $letters !== '' ? $letters : $m[0];
            return substr($prefix, 0, 6);
        }
        $name = trim((string) $projectName);
        if ($name !== '') {
            $initials = '';
            foreach (preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                $initials .= strtoupper($word[0]);
            }
            if (strlen($initials) === 1) {
                $initials = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $name), 0, 3));
            }
            if ($initials !== '') {
                return substr($initials, 0, 4);
            }
        }
        return 'TSK';
    }

    public static function issueKey(?string $code, ?string $projectName, int $taskId): string {
        return self::keyPrefix($code, $projectName) . '-' . $taskId;
    }

    /** "Priya Sharma" → "PS", "akash" → "A". */
    public static function initials(?string $name): string {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts) {
            return '?';
        }
        $first = mb_strtoupper(mb_substr($parts[0], 0, 1));
        $last = count($parts) > 1 ? mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1)) : '';
        return $first . $last;
    }

    /** Live "Working" badge: In Progress and recently checked in on, or just touched on the board. */
    public static function isWorking(string $column, ?string $lastCheckinAt, ?string $updatedAt, string $now): bool {
        if ($column !== 'in_progress') {
            return false;
        }
        $nowTs = strtotime($now);
        if ($lastCheckinAt && ($nowTs - strtotime($lastCheckinAt)) <= self::WORKING_CHECKIN_MINUTES * 60) {
            return true;
        }
        return $updatedAt !== null && ($nowTs - strtotime($updatedAt)) <= self::WORKING_TOUCH_MINUTES * 60;
    }

    /**
     * May this viewer drag the task to another column?
     * ctx: uid, role, assignee_id, creator_id, manages_project (bool), assignee_visible (bool)
     */
    public static function canMove(array $ctx): bool {
        $uid = (int) ($ctx['uid'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        if (in_array($ctx['role'] ?? '', self::ALL_ACCESS_ROLES, true) || !empty($ctx['manages_project'])) {
            return true;
        }
        if ($uid === (int) ($ctx['assignee_id'] ?? 0) || $uid === (int) ($ctx['creator_id'] ?? 0)) {
            return true;
        }
        // Managers / team leaders may move tasks of people in their subtree.
        return in_array($ctx['role'] ?? '', ['manager', 'team_leader'], true) && !empty($ctx['assignee_visible']);
    }

    /** May this viewer change the assignee? Same as move, minus the plain assignee. */
    public static function canAssign(array $ctx): bool {
        $uid = (int) ($ctx['uid'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        if (in_array($ctx['role'] ?? '', self::ALL_ACCESS_ROLES, true) || !empty($ctx['manages_project'])) {
            return true;
        }
        if ($uid === (int) ($ctx['creator_id'] ?? 0)) {
            return true;
        }
        return in_array($ctx['role'] ?? '', ['manager', 'team_leader'], true) && !empty($ctx['assignee_visible']);
    }

    /** May this viewer create tasks for people other than themselves? */
    public static function canAssignOthers(string $role, bool $managesProject): bool {
        return $managesProject || in_array($role, self::ASSIGNER_ROLES, true);
    }

    /**
     * Normalise a datetime-local / date input. Empty → default deadline
     * (7 days from today, 18:00). Returns null if unparseable.
     */
    public static function normalizeDeadline(string $raw, string $today): ?string {
        $raw = trim($raw);
        if ($raw === '') {
            return date('Y-m-d 18:00:00', strtotime($today . ' +7 days'));
        }
        $raw = str_replace('T', ' ', $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $raw .= ' 18:00:00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $raw)) {
            $raw .= ':00';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw) || strtotime($raw) === false) {
            return null;
        }
        return date('Y-m-d H:i:s', strtotime($raw));
    }

    /**
     * Validate a new task. $d: title, description, priority, column, deadline (normalised or null),
     * assignee_id, assignee_allowed (bool). Returns an error message or null.
     */
    public static function validateNewTask(array $d, string $today): ?string {
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '' || !preg_match('/\p{L}/u', $title)) {
            return 'Give the task a title (it must contain at least one letter).';
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            return 'Task title must be 150 characters or fewer.';
        }
        if (mb_strlen((string) ($d['description'] ?? '')) > self::MAX_DESCRIPTION) {
            return 'Description must be 5000 characters or fewer.';
        }
        if (!in_array($d['priority'] ?? '', self::PRIORITIES, true)) {
            return 'Choose a valid priority.';
        }
        if (!self::isColumn((string) ($d['column'] ?? ''))) {
            return 'Choose a valid status column.';
        }
        if (empty($d['deadline'])) {
            return 'Enter a valid due date.';
        }
        if (strtotime($d['deadline']) < strtotime($today . ' 00:00:00')) {
            return 'Due date cannot be in the past.';
        }
        if ((int) ($d['assignee_id'] ?? 0) <= 0) {
            return 'Choose who the task is assigned to.';
        }
        if (empty($d['assignee_allowed'])) {
            return 'That person cannot be assigned this task (add them to the project or team first).';
        }
        return null;
    }

    public static function validateComment(string $body): ?string {
        $body = trim($body);
        if ($body === '') {
            return 'Write a comment first.';
        }
        if (mb_strlen($body) > self::MAX_COMMENT) {
            return 'Comments must be 2000 characters or fewer.';
        }
        return null;
    }

    /** Human label for a column key (falls back to the key). */
    public static function label(?string $column): string {
        return self::COLUMNS[$column] ?? ucfirst(str_replace('_', ' ', (string) $column));
    }
}
