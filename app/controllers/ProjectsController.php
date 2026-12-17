<?php
/**
 * ProjectsController — Project management.
 *
 *   projects/index            list of projects the user can see (+ create form for managers)
 *   projects/show/{id}        project detail: members, tasks, hourly check-in feed, hours per member
 *   projects/create           POST  create project
 *   projects/update/{id}      POST  update project details / status
 *   projects/addMember/{id}   POST  add member
 *   projects/removeMember/{id} POST remove member
 *   projects/addTask/{id}     POST  create + assign a task (notifies assignee)
 *   projects/reassign/{id}    POST  reassign a task to another member
 *
 * Note: no route is named "edit" — Controller::requireAuth() routes those POSTs
 * through the data-edit-request governance flow.
 */

if (!class_exists('CheckinService')) {
    require_once APPROOT . '/services/CheckinService.php';
}

class ProjectsController extends Controller {
    private $projects;
    private $notificationModel;

    public function __construct() {
        $this->requireAuth();
        $this->projects = $this->model('Project');
        $this->notificationModel = $this->model('Notification');
    }

    private function role(): string { return $_SESSION['user_role'] ?? ''; }
    private function uid(): int { return (int) $_SESSION['user_id']; }

    public function index() {
        $status = (string) ($_GET['status'] ?? '');
        $data = [
            'title'        => 'Projects | Raptor CRM',
            'active_tab'   => 'projects',
            'projects'     => $this->projects->getProjects($this->role(), $this->uid(), $status),
            'status'       => $status,
            'can_create'   => in_array($this->role(), Project::CREATOR_ROLES, true),
            'users'        => in_array($this->role(), Project::CREATOR_ROLES, true) ? $this->projects->getActiveUsers() : [],
            'teams'        => in_array($this->role(), Project::CREATOR_ROLES, true) ? $this->model('Team')->getTeams() : [],
        ];
        $this->viewWithLayout('projects/index', 'main', $data);
    }

    /** Task management dashboard. ?days=7|14|30  ?project={id} */
    public function dashboard() {
        $daysReq = (int) ($_GET['days'] ?? 14);
        $days = in_array($daysReq, [7, 14, 30], true) ? $daysReq : 14;
        $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));

        $visibleProjects = $this->projects->getProjects($this->role(), $this->uid());
        $projectId = (int) ($_GET['project'] ?? 0);
        $visibleIds = array_map(fn($p) => (int) $p->project_id, $visibleProjects);
        if ($projectId > 0 && !in_array($projectId, $visibleIds, true)) {
            $projectId = 0;
        }

        $dash = $this->model('TaskDashboard');
        $dash->setScope($this->role(), $this->uid(), $this->visibleUserIds(), $projectId);

        $overdueByProject = $dash->overdueByProject();
        $health = [];
        foreach ($visibleProjects as $p) {
            if (in_array($p->status, ['completed', 'cancelled'], true) || ($projectId && (int) $p->project_id !== $projectId)) {
                continue;
            }
            $hours = ((int) $p->logged_minutes) / 60;
            $budget = (float) ($p->budget_hours ?? 0);
            $overdue = $overdueByProject[(int) $p->project_id] ?? 0;
            $late = $p->end_date && $p->end_date < date('Y-m-d');
            $burn = $budget > 0 ? $hours / $budget : 0;
            $p->overdue_tasks = $overdue;
            $p->hours = $hours;
            $p->burn_pct = (int) round($burn * 100);
            $p->task_pct = CheckinService::percent((float) $p->task_done, (float) $p->task_total);
            $p->health = ($late || $burn > 1.0 || $overdue >= 3) ? 'off_track' : (($overdue > 0 || $burn > 0.9) ? 'at_risk' : 'on_track');
            $health[] = $p;
        }
        $rank = ['off_track' => 0, 'at_risk' => 1, 'on_track' => 2];
        usort($health, fn($a, $b) => $rank[$a->health] <=> $rank[$b->health] ?: strcmp($a->name, $b->name));

        $data = [
            'title'      => 'Task Dashboard | Raptor CRM',
            'active_tab' => 'task_dashboard',
            'days'       => $days,
            'from'       => $from,
            'project_id' => $projectId,
            'projects'   => $visibleProjects,
            'summary'    => $dash->summary($from),
            'per_day'    => $dash->minutesPerDay($from),
            'workload'   => $dash->workload($from, 10),
            'health'     => array_slice($health, 0, 8),
            'overdue'    => $dash->overdueTasks(8),
            'upcoming'   => $dash->upcomingTasks(8),
            'blocked'    => $dash->blockedTasks(6),
            'activity'   => $dash->recentActivity(12),
            'is_personal'=> !in_array($this->role(), ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'], true),
        ];
        $this->viewWithLayout('projects/dashboard', 'main', $data);
    }

    public function show($id = 0) {
        $project = $this->projects->getProject((int) $id);
        if (!$this->projects->canView($project, $this->role(), $this->uid())) {
            $this->flash('error', 'Project not found or you are not a member.', 'index.php?route=projects/index');
            return;
        }
        $tasks = $this->projects->getTasks((int) $project->project_id);
        $done = count(array_filter($tasks, fn($t) => $t->status === 'completed'));
        $members = $this->projects->getMembers((int) $project->project_id);
        $logged = array_sum(array_map(fn($m) => (int) $m->logged_minutes, $members));

        $data = [
            'title'      => $project->name . ' | Projects | Raptor CRM',
            'active_tab' => 'projects',
            'project'    => $project,
            'members'    => $members,
            'tasks'      => $tasks,
            'checkins'   => $this->projects->getRecentCheckins((int) $project->project_id, 30),
            'can_manage' => $this->projects->canManage($project, $this->role(), $this->uid()),
            'users'      => $this->projects->getActiveUsers(),
            'teams'      => $this->model('Team')->getTeams(),
            'task_pct'   => CheckinService::percent($done, count($tasks)),
            'tasks_done' => $done,
            'logged_minutes' => $logged,
            'budget_pct' => CheckinService::percent($logged / 60, (float) ($project->budget_hours ?? 0)),
        ];
        $this->viewWithLayout('projects/view', 'main', $data);
    }

    public function create() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($this->role(), Project::CREATOR_ROLES, true)) {
            $this->flash('error', 'You do not have permission to create projects.', 'index.php?route=projects/index');
            return;
        }
        $d = $this->projectInput();
        if ($d['manager_user_id'] === 0) {
            $d['manager_user_id'] = $this->uid();
        }
        $err = CheckinService::validateProject($d);
        if ($err !== null) {
            $this->flash('error', $err, 'index.php?route=projects/index');
            return;
        }
        $id = $this->projects->createProject($d, $this->uid());
        if (!$id) {
            $this->flash('error', 'Could not create the project.', 'index.php?route=projects/index');
            return;
        }
        if ($d['manager_user_id'] !== $this->uid()) {
            $this->notificationModel->addNotification($d['manager_user_id'], 'Project Assigned',
                "You were made project manager of \"{$d['name']}\".", 'project', 'index.php?route=projects/show/' . $id, 'info', 'projects');
        }
        if ($d['team_id'] > 0) {
            $this->notifyTeam($id, $d['name'], $d['manager_user_id']);
        }
        $this->audit("Created project \"{$d['name']}\"", 'projects', $id);
        $this->flash('success', 'Project created. Add members and tasks below.', 'index.php?route=projects/show/' . $id);
    }

    public function update($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $d = $this->projectInput();
        if ($d['manager_user_id'] === 0) {
            $d['manager_user_id'] = (int) $project->manager_user_id;
        }
        $err = CheckinService::validateProject($d);
        if ($err !== null) {
            $this->flash('error', $err, $this->back($project));
            return;
        }
        $teamChanged = $d['team_id'] > 0 && $d['team_id'] !== (int) ($project->team_id ?? 0);
        if ($this->projects->updateProject((int) $project->project_id, $d)) {
            if ($teamChanged) {
                $this->notifyTeam((int) $project->project_id, $d['name'], $d['manager_user_id']);
            }
            $this->audit("Updated project \"{$d['name']}\" (status: {$d['status']})", 'projects', (int) $project->project_id);
            $this->flash('success', 'Project updated.', $this->back($project));
        } else {
            $this->flash('error', 'Could not update the project.', $this->back($project));
        }
    }

    public function addMember($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $userId = (int) ($_POST['user_id'] ?? 0);
        $label = mb_substr(trim((string) ($_POST['role_label'] ?? '')), 0, 60);
        if ($userId <= 0) {
            $this->flash('error', 'Choose a person to add.', $this->back($project));
            return;
        }
        $this->projects->addMember((int) $project->project_id, $userId, $label, $this->uid());
        if ($userId !== $this->uid()) {
            $this->notificationModel->addNotification($userId, 'Added to Project',
                "You were added to the project \"{$project->name}\".", 'project', $this->back($project), 'info', 'projects');
        }
        $this->audit("Added user #{$userId} to project #{$project->project_id}", 'projects', (int) $project->project_id);
        $this->flash('success', 'Member added.', $this->back($project));
    }

    public function removeMember($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $userId = (int) ($_POST['user_id'] ?? 0);
        if ($userId === (int) $project->manager_user_id) {
            $this->flash('error', 'Change the project manager before removing them.', $this->back($project));
            return;
        }
        if ($this->projects->countOpenTasksFor((int) $project->project_id, $userId) > 0) {
            $this->flash('error', 'Reassign this member\'s open tasks before removing them.', $this->back($project));
            return;
        }
        $this->projects->removeMember((int) $project->project_id, $userId);
        $this->audit("Removed user #{$userId} from project #{$project->project_id}", 'projects', (int) $project->project_id);
        $this->flash('success', 'Member removed.', $this->back($project));
    }

    public function addTask($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $back = $this->back($project);

        $title = trim(strip_tags((string) ($_POST['title'] ?? '')));
        $assignee = (int) ($_POST['assigned_to_user_id'] ?? 0);
        $deadlineRaw = trim((string) ($_POST['deadline'] ?? ''));
        $deadline = $deadlineRaw !== '' ? str_replace('T', ' ', $deadlineRaw) . (strlen($deadlineRaw) === 16 ? ':00' : '') : '';
        $priority = in_array($_POST['priority'] ?? '', ['low', 'medium', 'high'], true) ? $_POST['priority'] : 'medium';
        $est = (float) ($_POST['estimated_hours'] ?? 0);

        if ($title === '' || mb_strlen($title) > 150) {
            $this->flash('error', 'Task title is required (150 characters max).', $back);
            return;
        }
        if ($assignee <= 0 || !$this->projects->isMember((int) $project->project_id, $assignee)) {
            $this->flash('error', 'Assign the task to a project member (add them as a member first).', $back);
            return;
        }
        if ($deadline === '' || strtotime($deadline) === false || strtotime($deadline) < strtotime(date('Y-m-d 00:00:00'))) {
            $this->flash('error', 'Choose a deadline that is today or later.', $back);
            return;
        }
        if ($est < 0 || $est > 999) {
            $this->flash('error', 'Estimated hours must be between 0 and 999.', $back);
            return;
        }

        $taskId = $this->projects->addTask((int) $project->project_id, [
            'assigned_to_user_id' => $assignee,
            'title'               => $title,
            'description'         => mb_substr(trim(strip_tags((string) ($_POST['description'] ?? ''))), 0, 5000),
            'priority'            => $priority,
            'deadline'            => $deadline,
            'estimated_hours'     => $est,
        ], $this->uid());

        if (!$taskId) {
            $this->flash('error', 'Could not create the task.', $back);
            return;
        }
        $this->notificationModel->addNotification($assignee, 'New Task Assigned',
            "\"{$title}\" on {$project->name} — due " . date('M d, h:i A', strtotime($deadline)) . '. You will be asked for an update every hour while you work on it.',
            'task', 'index.php?route=checkins/index', 'info', 'tasks');
        $this->audit("Assigned task #{$taskId} \"{$title}\" to user #{$assignee} on project #{$project->project_id}", 'projects', (int) $project->project_id);
        $this->flash('success', 'Task created and assigned.', $back);
    }

    public function reassign($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $taskId = (int) ($_POST['task_id'] ?? 0);
        $userId = (int) ($_POST['assigned_to_user_id'] ?? 0);
        $task = $this->projects->getTaskInProject($taskId, (int) $project->project_id);
        if (!$task || !$this->projects->isMember((int) $project->project_id, $userId)) {
            $this->flash('error', 'Choose a task and a project member.', $this->back($project));
            return;
        }
        $this->projects->reassignTask($taskId, (int) $project->project_id, $userId);
        $this->notificationModel->addNotification($userId, 'Task Reassigned to You',
            "\"{$task->title}\" on {$project->name} is now assigned to you.", 'task', 'index.php?route=checkins/index', 'info', 'tasks');
        $this->audit("Reassigned task #{$taskId} to user #{$userId}", 'projects', (int) $project->project_id);
        $this->flash('success', 'Task reassigned.', $this->back($project));
    }

    // ================= Helpers =================

    private function requireManage(int $id) {
        $project = $this->projects->getProject($id);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->projects->canManage($project, $this->role(), $this->uid())) {
            $this->flash('error', 'Only the project manager or an admin can change this project.',
                $project ? $this->back($project) : 'index.php?route=projects/index');
            return null;
        }
        return $project;
    }

    private function projectInput(): array {
        $s = fn($k, $len) => mb_substr(trim(strip_tags((string) ($_POST[$k] ?? ''))), 0, $len);
        return [
            'name'            => $s('name', 150),
            'code'            => $s('code', 20),
            'client_name'     => $s('client_name', 150),
            'description'     => $s('description', 5000),
            'manager_user_id' => (int) ($_POST['manager_user_id'] ?? 0),
            'team_id'         => max(0, (int) ($_POST['team_id'] ?? 0)),
            'status'          => (string) ($_POST['status'] ?? 'active'),
            'start_date'      => trim((string) ($_POST['start_date'] ?? '')),
            'end_date'        => trim((string) ($_POST['end_date'] ?? '')),
            'budget_hours'    => trim((string) ($_POST['budget_hours'] ?? '')),
        ];
    }

    /** Tell every member of a newly assigned team that the project is now on their Work Board. */
    private function notifyTeam(int $projectId, string $name, int $managerId): void {
        foreach ($this->projects->getMembers($projectId) as $m) {
            $memberId = (int) $m->user_id;
            if ($memberId === $this->uid() || $memberId === $managerId) {
                continue;
            }
            $this->notificationModel->addNotification($memberId, 'Project Assigned to Your Team',
                "Your team is now working on \"{$name}\". Open the Work Board to see its tasks.",
                'project', 'index.php?route=board/index&project=' . $projectId, 'info', 'projects');
        }
    }

    private function back($project): string {
        return 'index.php?route=projects/show/' . (int) $project->project_id;
    }

    private function flash(string $type, string $message, string $redirect): void {
        $_SESSION['project_' . $type] = $message;
        $this->redirect($redirect);
    }
}
