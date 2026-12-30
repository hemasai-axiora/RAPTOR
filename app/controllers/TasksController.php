<?php
// Raptor CRM Tasks Controller

class TasksController extends Controller {
    private $taskModel;

    public function __construct() {
        $this->requireAuth();
        $this->requirePermission('tasks', 'view');

        $this->taskModel = $this->model('Task');
    }

    public function index() {
        $filters = [
            'assigned_to_user_id' => $_GET['assigned_to_user_id'] ?? '',
            'team_id' => $_GET['team_id'] ?? '',
            'review_status' => $_GET['review_status'] ?? '',
            'start_date' => $_GET['start_date'] ?? '',
            'end_date' => $_GET['end_date'] ?? '',
            'draft' => !empty($_GET['draft']) && strtolower($_SESSION['user_role'] ?? '') === 'admin',
        ] + $this->deadlineFilters();
        if (Policy::isEmployee() && empty($_GET['assigned_to_user_id'])) {
            // Employee sees tasks assigned to them or their team via $visibleUserIds scoping
        }

        $teamModel = $this->model('Team');
        $visible = $this->visibleUserIds();
        $projects = $this->projects();
        $data = [
            'task_view' => ($_GET['view'] ?? '') === 'deadlines' ? 'deadlines' : 'board',
            'projects' => $projects,
            'own_projects' => array_filter($projects, fn($p) => $this->model('Project')->canManage($p, (string) $_SESSION['user_role'], (int) $_SESSION['user_id'])),
            'milestones' => $this->milestones($filters, null, date('Y-m-d', strtotime('+60 days')), true),
            'title' => 'Task Board | Raptor CRM',
            'active_tab' => 'operations',
            'tasks' => $this->taskModel->getTasks($visible, $filters),
            'metrics' => $this->taskModel->completionMetrics($visible),
            'can_assign' => in_array($_SESSION['user_role'], ['admin', 'manager', 'team_leader'], true),
            'can_review' => in_array($_SESSION['user_role'], ['admin', 'manager', 'team_leader'], true),
            'can_delete' => strtolower($_SESSION['user_role'] ?? '') === 'admin',
            'assignees' => $this->getAssignees(),
            'teams' => $teamModel->getTeams(),
            'filters' => $filters,
            'review_statuses' => Task::REVIEW_STATUSES,
        ];

        $this->viewWithLayout('tasks/index', 'main', $data);
    }

    /** Monthly calendar view of all assigned tasks (managers/admins/HR see all tasks). */
    public function calendar() {
        $month = (isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']))
            ? $_GET['month']
            : date('Y-m');
        $monthStart = $month . '-01';
        $monthEnd   = date('Y-m-t', strtotime($monthStart));

        $filters = [
            'assigned_to_user_id' => $_GET['assigned_to_user_id'] ?? '',
            'team_id'             => $_GET['team_id'] ?? '',
            'start_date'          => $monthStart,
            'end_date'            => $monthEnd,
        ] + $this->deadlineFilters();

        $role = strtolower(trim((string)($_SESSION['user_role'] ?? $_SESSION['role_name'] ?? '')));
        $visible = in_array($role, ['admin', 'manager', 'hr', 'ceo', 'employer'], true)
            ? null
            : $this->visibleUserIds();

        $teamModel = $this->model('Team');
        $allTasks = $this->taskModel->getTasks($visible, $filters);

        $this->viewWithLayout('tasks/calendar', 'main', [
            'title'       => 'Task Calendar | Raptor CRM',
            'active_tab'  => 'task_calendar',
            'month'       => $month,
            'month_start' => $monthStart,
            'month_end'   => $monthEnd,
            'prev_month'  => date('Y-m', strtotime($monthStart . ' -1 month')),
            'next_month'  => date('Y-m', strtotime($monthStart . ' +1 month')),
            'tasks'       => $allTasks,
            'projects'    => $this->projects(),
            'milestones'  => $this->milestones($filters, $monthStart, $monthEnd, false),
            'assignees'   => $this->getAssignees(),
            'teams'       => $teamModel->getTeams(),
            'filters'     => $filters,
        ]);
    }

    /** Project, priority, status and due filters shared by the board, the deadline list and the calendar. */
    private function deadlineFilters(): array {
        $pick = fn(string $key, array $allowed) => in_array($_GET[$key] ?? '', $allowed, true) ? $_GET[$key] : '';
        return [
            'project_id' => (int) ($_GET['project_id'] ?? 0) ?: '',
            'priority'   => $pick('priority', ['high', 'medium', 'low']),
            'status'     => $pick('status', Task::STATUSES),
            'due'        => $pick('due', ['overdue', 'today', 'upcoming']),
        ];
    }

    private function projects(): array {
        return $this->model('Project')->getProjects((string) ($_SESSION['user_role'] ?? ''), (int) $_SESSION['user_id']);
    }

    /** Milestones of visible projects. They have no employee, team, priority or task status, so those filters hide them. */
    private function milestones(array $filters, ?string $from, string $to, bool $openOnly): array {
        foreach (['assigned_to_user_id', 'team_id', 'priority', 'status', 'review_status'] as $k) {
            if (!empty($filters[$k])) { return []; }
        }
        $ids = array_map(fn($p) => (int) $p->project_id, $this->projects());
        if ($filters['project_id']) { $ids = array_intersect($ids, [$filters['project_id']]); }
        $today = date('Y-m-d');
        return array_values(array_filter($this->model('ProjectDeadline')->between($ids, $from, $to, $openOnly), fn($m) => match ($filters['due']) {
            'overdue'  => !$m->completed_at && $m->due_date < $today,
            'today'    => $m->due_date === $today,
            'upcoming' => !$m->completed_at && $m->due_date >= $today && $m->due_date <= date('Y-m-d', strtotime('+7 days')),
            default    => true,
        } && (empty($filters['start_date']) || $m->due_date >= $filters['start_date']) && (empty($filters['end_date']) || $m->due_date <= $filters['end_date'])));
    }

    public function add() {
        $this->requirePermission('tasks', 'create');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $assignedTo = trim((string) ($_POST['assigned_to_user_id'] ?? ''));
            $teamId = trim((string) ($_POST['team_id'] ?? ''));
            $startDate = $this->normalizeDatetime($_POST['start_date'] ?? '');
            $deadline = $this->normalizeDatetime($_POST['deadline'] ?? '');

            if (empty($title) || !preg_match('/[a-zA-Z]/', $title)) {
                $_SESSION['task_error'] = 'Task Title must contain at least one letter.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }
            if (mb_strlen($title) > 150) {
                $_SESSION['task_error'] = 'Task Title must be 150 characters or fewer.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }

            if (empty($assignedTo) && empty($teamId)) {
                $_SESSION['task_error'] = 'Please assign the task to an employee or a team.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }

            $visible = $this->visibleUserIds();
            if ($assignedTo !== '' && $visible !== null && !in_array((int) $assignedTo, $visible, true)) {
                $_SESSION['task_error'] = 'You can only assign tasks within your team scope.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }

            if (empty($deadline)) {
                $_SESSION['task_error'] = 'Deadline is required.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }

            if (!empty($startDate) && strtotime($startDate) < strtotime(date('Y-m-d 00:00:00'))) {
                $_SESSION['task_error'] = 'Start date & time cannot be in the past.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }

            if (strtotime($deadline) < strtotime(date('Y-m-d 00:00:00'))) {
                $_SESSION['task_error'] = 'Deadline date & time cannot be in the past.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }

            if (!empty($startDate) && strtotime($deadline) < strtotime($startDate)) {
                $_SESSION['task_error'] = 'Deadline cannot be earlier than start date.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }

            $projectId = (int) ($_POST['project_id'] ?? 0);
            if ($projectId > 0) {
                $projectModel = $this->model('Project');
                if (!$projectModel->canManage($projectModel->getProject($projectId), (string) $_SESSION['user_role'], (int) $_SESSION['user_id'])
                    || ($assignedTo !== '' && !$projectModel->isMember($projectId, (int) $assignedTo))) {
                    $_SESSION['task_error'] = 'Choose a project you manage, and an employee who is a member of it.';
                    $this->redirect('index.php?route=tasks/index');
                    return;
                }
            }

            $data = [
                'project_id' => $projectId ?: null,
                'assigned_to_user_id' => $assignedTo ?: null,
                'team_id' => $teamId ?: null,
                'created_by_user_id' => $_SESSION['user_id'],
                'title' => $title,
                'description' => trim((string) ($_POST['description'] ?? '')),
                'start_date' => $startDate,
                'priority' => trim((string) ($_POST['priority'] ?? 'medium')),
                'deadline' => $deadline,
                'estimated_hours' => $_POST['estimated_hours'] ?? 0,
                'remarks' => trim((string) ($_POST['remarks'] ?? '')),
                'status' => 'pending',
            ];

            $taskId = $this->taskModel->addTask($data);
            if ($taskId) {
                $this->audit('Created task: ' . $data['title'], 'task', (int) $taskId, null, $data);
                if (!empty($assignedTo) && (int) $assignedTo !== (int) ($_SESSION['user_id'] ?? 0)) {
                    try {
                        $this->model('Notification')->addNotification(
                            (int) $assignedTo,
                            'New Task Assigned',
                            'Task "' . $title . '" has been assigned to you (due ' . date('M d, h:i A', strtotime($deadline)) . ').',
                            'task',
                            'index.php?route=tasks/index',
                            'info',
                            'tasks'
                        );
                    } catch (Throwable $ignored) {}
                }
                $_SESSION['task_success'] = 'Task created successfully.';
            } else {
                $_SESSION['task_error'] = 'Something went wrong while saving the task.';
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    public function updateStatus() {
        $this->requireAuthApi();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $taskId = (int) ($_POST['task_id'] ?? 0);
            $status = trim($_POST['status'] ?? '');
            if (in_array($status, Task::STATUSES, true) && $this->taskModel->updateStatus($taskId, $status, $this->visibleUserIds())) {
                $this->audit('Updated task #' . $taskId . ' status to ' . $status, 'task', $taskId);
                $this->jsonOk(['task_id' => $taskId, 'status' => $status]);
            }
        }

        $this->jsonError('Failed to update task status.');
    }

    public function progress($id) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $ok = $this->taskModel->updateProgress((int) $id, [
                'progress_percent' => $_POST['progress_percent'] ?? 0,
                'actual_hours' => $_POST['actual_hours'] ?? 0,
                'remarks' => trim((string) ($_POST['remarks'] ?? '')),
            ], $this->visibleUserIds());
            if ($ok) {
                $this->audit('Updated task #' . (int) $id . ' progress', 'task', (int) $id);
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    public function complete($id) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $task = $this->taskModel->getTaskById((int) $id, $this->visibleUserIds());
            if (!$task) {
                $this->redirect('index.php?route=tasks/index');
            }

            $proofKey = null;
            try {
                if (!empty($_FILES['proof']['name'])) {
                    $proofKey = Storage::put($_FILES['proof'], 'task-proof');
                } elseif (empty($task->proof_url)) {
                    throw new RuntimeException('Proof file is required to complete this task.');
                }
            } catch (RuntimeException $e) {
                $_SESSION['task_error'] = $e->getMessage();
                $this->redirect('index.php?route=tasks/index');
            }

            $ok = $this->taskModel->completeWithProof(
                (int) $id,
                $proofKey,
                trim((string) ($_POST['remarks'] ?? '')),
                (float) ($_POST['actual_hours'] ?? 0),
                $this->visibleUserIds()
            );
            if ($ok) {
                $this->audit('Completed task #' . (int) $id . ' with proof', 'task', (int) $id);
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    public function review($id) {
        $this->requirePermission('tasks', 'assign');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $task = $this->taskModel->getTaskById((int) $id, $this->visibleUserIds());
            $role = strtolower(trim((string) ($_SESSION['user_role'] ?? '')));
            if ($task && (int) $task->assigned_to_user_id === (int) ($_SESSION['user_id'] ?? 0) && !in_array($role, ['admin', 'ceo'], true)) {
                $_SESSION['task_error'] = 'You cannot review your own task.';
                $this->redirect('index.php?route=tasks/index');
                return;
            }
            $rawDecision = strtolower(trim((string) ($_POST['review_action'] ?? $_POST['decision'] ?? '')));
            if (in_array($rawDecision, ['approve', 'approved'], true)) {
                $decision = 'approved';
            } else {
                $decision = 'rejected';
            }

            $remark = trim((string) ($_POST['review_remark'] ?? ''));
            if ($this->taskModel->review((int) $id, $decision, (int) $_SESSION['user_id'], $remark, $this->visibleUserIds())) {
                $this->audit('Reviewed task #' . (int) $id . ' as ' . $decision, 'task', (int) $id);
                $_SESSION['task_success'] = 'Task reviewed as ' . ucfirst($decision) . '.';
            } else {
                $_SESSION['task_error'] = 'Failed to review task.';
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    public function delete($id) {
        $userRole = strtolower($_SESSION['user_role'] ?? '');
        if ($userRole !== 'admin') {
            $_SESSION['task_error'] = 'Access Denied: Only Admin users are authorized to delete tasks.';
            $this->redirect('index.php?route=tasks/index');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($this->taskModel->deleteTask((int) $id, $this->visibleUserIds())) {
                $this->audit('Deleted task #' . (int) $id, 'task', (int) $id);
                $_SESSION['task_success'] = 'Task deleted successfully.';
            } else {
                $_SESSION['task_error'] = 'Failed to delete task.';
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    public function deleteMultiple() {
        $userRole = strtolower($_SESSION['user_role'] ?? '');
        if ($userRole !== 'admin') {
            $_SESSION['task_error'] = 'Access Denied: Only Admin users are authorized to delete tasks.';
            $this->redirect('index.php?route=tasks/index');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $rawIds = $_POST['task_ids'] ?? [];
            if (is_string($rawIds)) {
                $rawIds = explode(',', $rawIds);
            }
            $taskIds = array_filter(array_map('intval', (array)$rawIds), function($id) { return $id > 0; });

            if (empty($taskIds)) {
                $_SESSION['task_error'] = 'Please select at least one task to delete.';
            } else {
                $count = $this->taskModel->deleteMultipleTasks($taskIds, $this->visibleUserIds());
                if ($count > 0) {
                    $this->audit("Bulk deleted {$count} task(s)", 'task');
                    $_SESSION['task_success'] = "Successfully deleted {$count} task(s).";
                } else {
                    $_SESSION['task_error'] = 'Failed to delete selected tasks.';
                }
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    public function respond() {
        $this->requireAuth();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $taskId = (int) ($_POST['task_id'] ?? 0);
            $decision = strtolower(trim((string) ($_POST['decision'] ?? '')));
            $uid = (int) $_SESSION['user_id'];
            $task = $this->taskModel->getTaskById($taskId, [$uid]);
            if ($task && $this->taskModel->respondToAssignment($taskId, $uid, $decision)) {
                $this->audit("Marked task #{$taskId} assignment as {$decision}", 'task', $taskId);
                if ($decision === 'declined' && !empty($task->created_by_user_id)) {
                    $me = $_SESSION['user_name'] ?? 'Assignee';
                    $this->notificationModel->addNotification(
                        (int) $task->created_by_user_id,
                        'Task Not Accepted',
                        "{$me} declined task \"{$task->title}\". You can reassign it or move it to Draft.",
                        'task',
                        'index.php?route=tasks/index',
                        'warning',
                        'tasks'
                    );
                }
                $_SESSION['task_success'] = $decision === 'accepted' ? 'Task accepted.' : 'Task marked as not accepted.';
            } else {
                $_SESSION['task_error'] = 'Could not update task acceptance.';
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    public function draft() {
        $this->requireAuth();
        if (strtolower($_SESSION['user_role'] ?? '') !== 'admin') {
            $_SESSION['task_error'] = 'Access Denied: Only Admin users can move tasks to Draft.';
            $this->redirect('index.php?route=tasks/index');
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $taskId = (int) ($_POST['task_id'] ?? 0);
            $isDraft = !empty($_POST['is_draft']);
            if ($this->taskModel->setDraft($taskId, $isDraft)) {
                $this->audit($isDraft ? "Moved task #{$taskId} to draft" : "Published draft task #{$taskId}", 'task', $taskId);
                $_SESSION['task_success'] = $isDraft ? 'Task moved to Draft.' : 'Draft task published back to the board.';
            } else {
                $_SESSION['task_error'] = 'Only unaccepted pending tasks can be moved to Draft.';
            }
        }
        $this->redirect('index.php?route=tasks/index' . (!empty($_POST['return_drafts']) ? '&draft=1' : ''));
    }

    public function deleteByEmployee() {
        $userRole = strtolower($_SESSION['user_role'] ?? '');
        if ($userRole !== 'admin') {
            $_SESSION['task_error'] = 'Access Denied: Only Admin users are authorized to delete tasks.';
            $this->redirect('index.php?route=tasks/index');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $employeeUserId = (int)($_POST['employee_user_id'] ?? 0);
            if ($employeeUserId <= 0) {
                $_SESSION['task_error'] = 'Please select a valid employee.';
            } else {
                $count = $this->taskModel->deleteTasksByEmployee($employeeUserId, $this->visibleUserIds());
                if ($count > 0) {
                    $this->audit("Deleted all {$count} task(s) for employee #{$employeeUserId}", 'task');
                    $_SESSION['task_success'] = "Successfully deleted {$count} task(s) assigned to the selected employee.";
                } else {
                    $_SESSION['task_error'] = 'No tasks found for the selected employee or deletion failed.';
                }
            }
        }
        $this->redirect('index.php?route=tasks/index');
    }

    private function normalizeDatetime(string $value): ?string {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        return str_replace('T', ' ', $value) . (strlen($value) === 16 ? ':00' : '');
    }

    private function getAssignees() {
        try {
            $db = Database::getInstance()->getConnection();
            $visible = $this->visibleUserIds();
            $params = [];
            $where = 'WHERE u.status = "active"';
            if ($visible !== null) {
                if (!$visible) {
                    return [];
                }
                $keys = [];
                foreach ($visible as $i => $id) {
                    $key = ':uid' . $i;
                    $keys[] = $key;
                    $params[$key] = (int) $id;
                }
                $where .= ' AND u.user_id IN (' . implode(',', $keys) . ')';
            }
            $stmt = $db->prepare('SELECT u.user_id, u.name FROM users u ' . $where . ' ORDER BY u.name ASC');
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_OBJ);
        } catch (Exception $e) {
            return [];
        }
    }
}
