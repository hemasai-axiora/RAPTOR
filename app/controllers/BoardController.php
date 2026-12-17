<?php
/**
 * BoardController — Work Board (Kanban for project/team tasks and individual tasks).
 *
 *   board/index                 page. ?project={id} one project board, ?view=all everything in scope,
 *                               default "My issues". ?task={id} opens that task's side panel.
 *   board/data                  GET  JSON cards for a scope (+ new activity since ?since= for live updates)
 *   board/task/{id}             GET  JSON task detail + activity timeline
 *   board/create                POST JSON create a task (project/team task or individual task)
 *   board/move                  POST JSON move a card to another column
 *   board/assign                POST JSON change the assignee
 *   board/priority              POST JSON change the priority
 *   board/comment               POST JSON add a comment
 *   board/people                GET  JSON people a task can be assigned to (?project={id} or individual)
 *
 * Note: no route is named "edit" — Controller::requireAuth() routes those POSTs
 * through the data-edit-request governance flow.
 */

if (!class_exists('TaskBoardService')) {
    require_once APPROOT . '/services/TaskBoardService.php';
}

class BoardController extends Controller {
    private $board;
    private $projects;
    private $notificationModel;
    /** @var array<int, object|false> */
    private $projectCache = [];
    private $visibleCache = null;
    private $visibleLoaded = false;

    public function __construct() {
        $this->board = $this->model('WorkBoard');
        $this->projects = $this->model('Project');
        $this->notificationModel = $this->model('Notification');
    }

    private function role(): string { return (string) ($_SESSION['user_role'] ?? ''); }
    private function uid(): int { return (int) ($_SESSION['user_id'] ?? 0); }

    // ================= Page =================

    public function index() {
        $this->requireAuth();
        $this->requirePermission('tasks', 'view');

        [$scope, $project] = $this->resolveScope($_GET);
        $openTask = (int) ($_GET['task'] ?? 0);
        if ($openTask > 0 && $project === null && empty($_GET['view'])) {
            // Notification links carry only the task id: open it on its project's board when possible.
            $t = $this->board->getTask($openTask);
            if ($t && $t->project_id && $this->canViewTask($t)) {
                $scope = 'project';
                $project = $this->project((int) $t->project_id);
            }
        }

        $sidebar = array_values(array_filter(
            $this->projects->getProjects($this->role(), $this->uid()),
            fn($p) => !in_array($p->status, ['completed', 'cancelled'], true) || ($project && (int) $p->project_id === (int) $project->project_id)
        ));

        $boot = $this->payload($scope, $project, 0);
        $boot['open_task'] = $openTask;
        $boot['me'] = ['id' => $this->uid(), 'name' => (string) ($_SESSION['user_name'] ?? '')];
        $boot['columns'] = TaskBoardService::COLUMNS;
        $boot['people'] = $this->peopleFor($project);
        $boot['can_assign_others'] = TaskBoardService::canAssignOthers($this->role(), $project ? $this->projects->canManage($project, $this->role(), $this->uid()) : false);
        $boot['projects'] = array_map(fn($p) => ['id' => (int) $p->project_id, 'name' => (string) $p->name], $sidebar);

        $this->viewWithLayout('board/index', 'main', [
            'title'          => ($project ? $project->name . ' · ' : '') . 'Work Board | Raptor CRM',
            'active_tab'     => 'work_board',
            'scope'          => $scope,
            'project'        => $project,
            'sidebar'        => $sidebar,
            'boot'           => $boot,
            'can_create_project' => in_array($this->role(), Project::CREATOR_ROLES, true),
            'can_manage_project' => $project ? $this->projects->canManage($project, $this->role(), $this->uid()) : false,
        ]);
    }

    // ================= JSON endpoints =================

    public function data() {
        $this->requireAuthApi();
        [$scope, $project] = $this->resolveScope($_GET);
        $this->jsonOk($this->payload($scope, $project, max(0, (int) ($_GET['since'] ?? 0))));
    }

    public function task($id = 0) {
        $this->requireAuthApi();
        $task = $this->loadVisibleTask((int) $id);
        $card = $this->card($task);
        $ctx = $this->ctx($task);
        $this->jsonOk([
            'task'       => $card + [
                'description'  => (string) ($task->description ?? ''),
                'creator_name' => (string) ($task->creator_name ?? ''),
                'created_ts'   => strtotime((string) $task->created_at),
                'review'       => (string) ($task->review_status ?? ''),
            ],
            'activity'   => array_map([$this, 'activityRow'], $this->board->taskActivity((int) $task->task_id)),
            'can_assign' => TaskBoardService::canAssign($ctx),
            'people'     => TaskBoardService::canAssign($ctx) ? $this->peopleFor($task->project_id ? $this->project((int) $task->project_id) : null) : [],
        ]);
    }

    public function people() {
        $this->requireAuthApi();
        $projectId = (int) ($_GET['project'] ?? 0);
        $project = null;
        if ($projectId > 0) {
            $project = $this->project($projectId);
            if (!$this->projects->canView($project, $this->role(), $this->uid())) {
                $this->jsonError('Project not found or you are not on it.', 403);
            }
            if (!empty($project->team_id)) {
                $this->projects->syncTeamMembers($projectId, (int) $project->team_id, null);
            }
        }
        $manages = $project ? $this->projects->canManage($project, $this->role(), $this->uid()) : false;
        $this->jsonOk([
            'people'            => $this->peopleFor($project),
            'can_assign_others' => TaskBoardService::canAssignOthers($this->role(), $manages),
        ]);
    }

    public function create() {
        $this->requireAuthApi();
        $this->requirePermission('tasks', 'create');
        $this->requirePost();

        $projectId = (int) ($_POST['project_id'] ?? 0);
        $project = null;
        if ($projectId > 0) {
            $project = $this->project($projectId);
            if (!$this->projects->canView($project, $this->role(), $this->uid())) {
                $this->jsonError('Project not found or you are not on it.', 403);
            }
            if (in_array($project->status, ['completed', 'cancelled'], true)) {
                $this->jsonError('This project is ' . $project->status . '. Reopen it before adding tasks.', 422);
            }
        }

        $managesProject = $project ? $this->projects->canManage($project, $this->role(), $this->uid()) : false;
        $assignee = (int) ($_POST['assigned_to_user_id'] ?? 0) ?: $this->uid();
        if ($assignee !== $this->uid() && !TaskBoardService::canAssignOthers($this->role(), $managesProject)) {
            $this->jsonError('You can only create tasks for yourself. Ask your manager to assign work to others.', 403);
        }

        $today = date('Y-m-d');
        $d = [
            'title'            => trim((string) ($_POST['title'] ?? '')),
            'description'      => trim((string) ($_POST['description'] ?? '')),
            'priority'         => (string) ($_POST['priority'] ?? 'medium'),
            'column'           => (string) ($_POST['column'] ?? 'todo'),
            'deadline'         => TaskBoardService::normalizeDeadline((string) ($_POST['deadline'] ?? ''), $today),
            'assignee_id'      => $assignee,
            'assignee_allowed' => $this->assigneeAllowed($assignee, $project),
            'project_id'       => $project ? (int) $project->project_id : null,
            'creator_id'       => $this->uid(),
        ];
        $err = TaskBoardService::validateNewTask($d, $today);
        if ($err !== null) {
            $this->jsonError($err, 422);
        }

        if ($project && !$this->projects->isMember((int) $project->project_id, $assignee)) {
            // A team member who joined after the project was set up: make them a member too.
            $this->projects->addMember((int) $project->project_id, $assignee, 'Team member', $this->uid());
        }

        $taskId = $this->board->createTask($d);
        if (!$taskId) {
            $this->jsonError('Could not create the task.', 500);
        }
        $task = $this->board->getTask($taskId);
        $card = $this->card($task);

        if ($assignee !== $this->uid()) {
            $this->notificationModel->addNotification($assignee, 'New Task Assigned',
                "{$card['key']} \"{$d['title']}\"" . ($project ? " on {$project->name}" : '') . ' — due ' . date('M d, h:i A', strtotime($d['deadline'])) . '.',
                'task', $this->taskLink($taskId), 'info', 'tasks');
        }
        $this->audit("Created task #{$taskId} \"{$d['title']}\" on the Work Board for user #{$assignee}", 'task', $taskId, null, $d);
        $this->jsonOk(['card' => $card], 'Task created.');
    }

    public function move() {
        $this->requireAuthApi();
        $this->requirePost();
        $task = $this->loadVisibleTask((int) ($_POST['task_id'] ?? 0));
        $column = (string) ($_POST['column'] ?? '');
        if (!TaskBoardService::isColumn($column)) {
            $this->jsonError('Unknown column.', 422);
        }
        if (!TaskBoardService::canMove($this->ctx($task))) {
            $this->jsonError('Only the assignee, the task creator or a manager can move this task.', 403);
        }
        $from = TaskBoardService::column($task->board_status, $task->status);
        if (!$this->board->moveTask($task, $column, $this->uid())) {
            $this->jsonError('Could not move the task.', 500);
        }
        $fresh = $this->board->getTask((int) $task->task_id);
        $card = $this->card($fresh);

        if ($from !== $column) {
            $msg = $this->myName() . " moved {$card['key']} \"{$task->title}\" from " . TaskBoardService::label($from) . ' to ' . TaskBoardService::label($column) . '.';
            $notify = [];
            if (in_array($column, ['in_review', 'done'], true)) {
                $notify[] = (int) $task->created_by_user_id;
            }
            $notify[] = (int) $task->assigned_to_user_id;
            foreach (array_unique($notify) as $to) {
                if ($to > 0 && $to !== $this->uid()) {
                    $this->notificationModel->addNotification($to, 'Task ' . TaskBoardService::label($column), $msg, 'task', $this->taskLink((int) $task->task_id), $column === 'done' ? 'success' : 'info', 'tasks');
                }
            }
            $this->audit("Moved task #{$task->task_id} from {$from} to {$column}", 'task', (int) $task->task_id);
        }
        $this->jsonOk(['card' => $card]);
    }

    public function assign() {
        $this->requireAuthApi();
        $this->requirePost();
        $task = $this->loadVisibleTask((int) ($_POST['task_id'] ?? 0));
        $userId = (int) ($_POST['user_id'] ?? 0);
        if (!TaskBoardService::canAssign($this->ctx($task))) {
            $this->jsonError('Only the task creator or a manager can reassign this task.', 403);
        }
        $project = $task->project_id ? $this->project((int) $task->project_id) : null;
        if ($userId <= 0 || !$this->assigneeAllowed($userId, $project)) {
            $this->jsonError('That person cannot be assigned this task.', 422);
        }
        if ($project && !$this->projects->isMember((int) $project->project_id, $userId)) {
            $this->projects->addMember((int) $project->project_id, $userId, 'Team member', $this->uid());
        }
        $this->board->assignTask($task, $userId, $this->uid());
        $card = $this->card($this->board->getTask((int) $task->task_id));
        if ($userId !== $this->uid()) {
            $this->notificationModel->addNotification($userId, 'Task Assigned to You',
                "{$card['key']} \"{$task->title}\" is now assigned to you.", 'task', $this->taskLink((int) $task->task_id), 'info', 'tasks');
        }
        $this->audit("Reassigned task #{$task->task_id} to user #{$userId}", 'task', (int) $task->task_id);
        $this->jsonOk(['card' => $card]);
    }

    public function priority() {
        $this->requireAuthApi();
        $this->requirePost();
        $task = $this->loadVisibleTask((int) ($_POST['task_id'] ?? 0));
        $priority = (string) ($_POST['priority'] ?? '');
        if (!in_array($priority, TaskBoardService::PRIORITIES, true)) {
            $this->jsonError('Choose a valid priority.', 422);
        }
        if (!TaskBoardService::canMove($this->ctx($task))) {
            $this->jsonError('You cannot change this task.', 403);
        }
        $this->board->setPriority($task, $priority, $this->uid());
        $this->audit("Changed task #{$task->task_id} priority to {$priority}", 'task', (int) $task->task_id);
        $this->jsonOk(['card' => $this->card($this->board->getTask((int) $task->task_id))]);
    }

    public function comment() {
        $this->requireAuthApi();
        $this->requirePost();
        $task = $this->loadVisibleTask((int) ($_POST['task_id'] ?? 0));
        $body = trim((string) ($_POST['body'] ?? ''));
        $err = TaskBoardService::validateComment($body);
        if ($err !== null) {
            $this->jsonError($err, 422);
        }
        if (!$this->board->addComment($task, $this->uid(), $body)) {
            $this->jsonError('Could not save the comment.', 500);
        }
        $key = TaskBoardService::issueKey($task->project_code, $task->project_name, (int) $task->task_id);
        foreach (array_unique([(int) $task->assigned_to_user_id, (int) $task->created_by_user_id]) as $to) {
            if ($to > 0 && $to !== $this->uid()) {
                $this->notificationModel->addNotification($to, 'New Comment on ' . $key,
                    $this->myName() . ': ' . mb_substr($body, 0, 140), 'task', $this->taskLink((int) $task->task_id), 'info', 'tasks');
            }
        }
        $this->jsonOk(['activity' => array_map([$this, 'activityRow'], $this->board->taskActivity((int) $task->task_id))]);
    }

    // ================= Scope & payload =================

    /** @return array{0: string, 1: object|null} */
    private function resolveScope(array $q): array {
        $projectId = (int) ($q['project'] ?? 0);
        if ($projectId > 0) {
            $project = $this->project($projectId);
            if ($this->projects->canView($project, $this->role(), $this->uid())) {
                // Pull in anyone who joined the team after the project was created.
                if (!empty($project->team_id)) {
                    $this->projects->syncTeamMembers($projectId, (int) $project->team_id, null);
                }
                return ['project', $project];
            }
        }
        return [($q['view'] ?? '') === 'all' ? 'all' : 'mine', null];
    }

    private function payload(string $scope, $project, int $since): array {
        $cursorBefore = $this->board->cursor();
        if ($scope === 'project') {
            $rows = $this->board->projectTasks((int) $project->project_id);
        } elseif ($scope === 'all') {
            $visibleProjectIds = array_map(fn($p) => (int) $p->project_id, $this->projects->getProjects($this->role(), $this->uid()));
            $rows = $this->board->allTasks($this->visible(), $visibleProjectIds);
        } else {
            $rows = $this->board->myTasks($this->uid());
        }
        $cards = array_map([$this, 'card'], $rows);

        $activity = [];
        $cursor = $cursorBefore;
        if ($since > 0) {
            foreach ($this->board->activitySince(array_column($cards, 'id'), $since) as $a) {
                $activity[] = $this->activityRow($a);
                $cursor = max($cursor, (int) $a->activity_id);
            }
        }

        return [
            'scope'    => $scope,
            'project'  => $project ? [
                'id'        => (int) $project->project_id,
                'name'      => (string) $project->name,
                'team_name' => (string) ($project->team_name ?? ''),
                'status'    => (string) $project->status,
                'key'       => TaskBoardService::keyPrefix($project->code, $project->name),
            ] : null,
            'cards'    => $cards,
            'activity' => $activity,
            'cursor'   => $cursor,
            'now'      => time(),
        ];
    }

    private function card($t): array {
        $column = TaskBoardService::column($t->board_status, (string) $t->status);
        $ctx = $this->ctx($t);
        return [
            'id'                => (int) $t->task_id,
            'key'               => TaskBoardService::issueKey($t->project_code, $t->project_name, (int) $t->task_id),
            'title'             => (string) $t->title,
            'column'            => $column,
            'priority'          => (string) $t->priority,
            'assignee_id'       => (int) $t->assigned_to_user_id,
            'assignee_name'     => (string) ($t->assignee_name ?? 'Unassigned'),
            'assignee_initials' => TaskBoardService::initials($t->assignee_name ?? ''),
            'project_id'        => (int) ($t->project_id ?? 0),
            'project_name'      => (string) ($t->project_name ?? ''),
            'due'               => (string) $t->deadline,
            'due_ts'            => strtotime((string) $t->deadline),
            'overdue'           => $column !== 'done' && strtotime((string) $t->deadline) < time(),
            'updated_ts'        => strtotime((string) $t->updated_at),
            'comments'          => (int) ($t->comment_count ?? 0),
            'progress'          => (int) ($t->progress_percent ?? 0),
            'working'           => TaskBoardService::isWorking($column, $t->last_checkin_at, $t->updated_at, date('Y-m-d H:i:s')),
            'can_move'          => TaskBoardService::canMove($ctx),
        ];
    }

    private function activityRow($a): array {
        $from = $a->from_value;
        $to = $a->to_value;
        if ($a->kind === 'status') {
            $from = TaskBoardService::label($from);
            $to = TaskBoardService::label($to);
        } elseif ($a->kind === 'assigned') {
            $from = $a->from_user_name ?? null;
            $to = $a->to_user_name ?? 'someone';
        } elseif ($a->kind === 'created') {
            $to = TaskBoardService::label($to);
        }
        return [
            'id'            => (int) $a->activity_id,
            'task_id'       => (int) $a->task_id,
            'kind'          => (string) $a->kind,
            'user_id'       => (int) ($a->user_id ?? 0),
            'user_name'     => (string) ($a->user_name ?? 'Someone'),
            'user_initials' => TaskBoardService::initials($a->user_name ?? ''),
            'from'          => $from,
            'to'            => $to,
            'body'          => isset($a->body) ? (string) $a->body : null,
            'ts'            => strtotime((string) $a->created_at),
        ];
    }

    // ================= Access =================

    private function ctx($t): array {
        $visible = $this->visible();
        $manages = false;
        if ($t->project_id) {
            $manages = (int) ($t->project_manager_id ?? 0) === $this->uid() || (int) ($t->project_creator_id ?? 0) === $this->uid();
        }
        return [
            'uid'              => $this->uid(),
            'role'             => $this->role(),
            'assignee_id'      => (int) $t->assigned_to_user_id,
            'creator_id'       => (int) $t->created_by_user_id,
            'manages_project'  => $manages,
            'assignee_visible' => $visible === null || in_array((int) $t->assigned_to_user_id, array_map('intval', (array) $visible), true),
        ];
    }

    private function canViewTask($t): bool {
        if (!$t) {
            return false;
        }
        if ($t->project_id && $this->projects->canView($this->project((int) $t->project_id), $this->role(), $this->uid())) {
            return true;
        }
        $visible = $this->visible();
        if ($visible === null) {
            return true;
        }
        $visible = array_map('intval', (array) $visible);
        if (in_array((int) $t->assigned_to_user_id, $visible, true) || in_array((int) $t->created_by_user_id, $visible, true)) {
            return true;
        }
        return !empty($t->team_id) && $this->projects->isInTeam((int) $t->team_id, $this->uid());
    }

    private function loadVisibleTask(int $id) {
        $task = $id > 0 ? $this->board->getTask($id) : false;
        if (!$this->canViewTask($task)) {
            $this->jsonError('Task not found.', 404);
        }
        return $task;
    }

    /** Can $userId be the assignee of a task on $project (or of an individual task)? */
    private function assigneeAllowed(int $userId, $project): bool {
        if ($userId <= 0) {
            return false;
        }
        if ($project) {
            return $this->projects->isMember((int) $project->project_id, $userId)
                || (!empty($project->team_id) && $this->projects->isInTeam((int) $project->team_id, $userId));
        }
        if ($userId === $this->uid()) {
            return true;
        }
        foreach ($this->board->scopePeople($this->visible()) as $p) {
            if ((int) $p->user_id === $userId) {
                return true;
            }
        }
        return false;
    }

    private function peopleFor($project): array {
        $rows = $project ? $this->board->projectPeople((int) $project->project_id) : $this->board->scopePeople($this->visible());
        return array_map(fn($p) => [
            'id'       => (int) $p->user_id,
            'name'     => (string) $p->name,
            'initials' => TaskBoardService::initials($p->name),
        ], $rows);
    }

    // ================= Helpers =================

    /** visibleUserIds() hits the database for managers; compute it once per request. */
    private function visible(): ?array {
        if (!$this->visibleLoaded) {
            $v = $this->visibleUserIds();
            $this->visibleCache = $v === null ? null : array_map('intval', (array) $v);
            $this->visibleLoaded = true;
        }
        return $this->visibleCache;
    }

    private function project(int $id) {
        if (!array_key_exists($id, $this->projectCache)) {
            $this->projectCache[$id] = $this->projects->getProject($id);
        }
        return $this->projectCache[$id];
    }

    private function requirePost(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->jsonError('POST required.', 405);
        }
    }

    private function taskLink(int $taskId): string {
        return 'index.php?route=board/index&task=' . $taskId;
    }

    private function myName(): string {
        $name = (string) ($_SESSION['user_name'] ?? '');
        return $name !== '' ? $name : 'A teammate';
    }
}
