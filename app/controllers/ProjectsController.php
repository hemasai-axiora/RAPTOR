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
 *   projects/addMilestone|toggleMilestone|deleteMilestone/{id}  POST  project milestones
 *
 * Money (needs project_finance.* or pay_rates.manage, checked here and never only in the view):
 *   projects/saveFinance/{id}  POST  budget, estimated cost, markup, agreed price
 *   projects/addExpense/{id}   POST  expense that belongs to this project
 *   projects/voidExpense/{id}  POST  take an expense out of the totals
 *   projects/profitability     report over all visible projects (+ export)
 *   projects/rates             hourly cost rates
 *
 * Note: no route is named "edit" — Controller::requireAuth() routes those POSTs
 * through the data-edit-request governance flow.
 */

if (!class_exists('CheckinService')) {
    require_once APPROOT . '/services/CheckinService.php';
}
if (!class_exists('ProjectCostService')) {
    require_once APPROOT . '/services/ProjectCostService.php';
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

        // Headline figures cover the visible projects, or the chosen one.
        $kpiProjects = array_values(array_filter($visibleProjects, fn($p) => !$projectId || (int) $p->project_id === $projectId));
        $today = date('Y-m-d');
        $inWeek = date('Y-m-d', strtotime('+7 days'));
        $openMilestones = $this->model('ProjectDeadline')->between(array_map(fn($p) => (int) $p->project_id, $kpiProjects), null, date('Y-m-d', strtotime('+30 days')), true);
        $money = PermissionService::can('project_finance', 'view') ? ProjectCostService::totals($this->model('ProjectFinance')->figuresFor($kpiProjects)) : null;
        $opex = null;
        if (PermissionService::can('opex', 'view')) {
            $expenses = $this->model('Expense');
            $opex = ['total' => $expenses->opexTotal(), 'month' => $expenses->opexTotal(date('Y-m-01'), date('Y-m-t'))];
        }

        $data = [
            'kpi'        => [
                'projects'   => count($kpiProjects),
                'active'     => count(array_filter($kpiProjects, fn($p) => $p->status === 'active')),
                'minutes'    => array_sum(array_map(fn($p) => (int) $p->logged_minutes, $kpiProjects)),
                'milestones' => count(array_filter($openMilestones, fn($m) => $m->due_date >= $today && $m->due_date <= $inWeek)),
                'ends'       => count(array_filter($kpiProjects, fn($p) => $p->end_date && $p->end_date >= $today && $p->end_date <= $inWeek && !in_array($p->status, ['completed', 'cancelled'], true))),
            ],
            'money'      => $money,
            'opex'       => $opex,
            'milestones' => $openMilestones,
            'title'      => 'Projects Workboard | Raptor CRM',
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

        $canFinance = PermissionService::can('project_finance', 'view');
        $data = [
            'finance'          => $canFinance ? $this->model('ProjectFinance')->figuresFor([$project])[(int) $project->project_id] : null,
            'project_expenses' => $canFinance ? $this->model('Expense')->search(['project' => (int) $project->project_id], [(int) $project->project_id]) : [],
            'can_edit_finance' => $canFinance && PermissionService::can('project_finance', 'manage'),
            'can_see_rates'    => $canFinance && PermissionService::can('pay_rates', 'manage'),
            'milestones'       => $this->model('ProjectDeadline')->milestones((int) $project->project_id),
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

    // ================= Milestones =================

    public function addMilestone($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $title = trim(strip_tags((string) ($_POST['title'] ?? '')));
        $due = trim((string) ($_POST['due_date'] ?? ''));
        if ($title === '' || mb_strlen($title) > 150 || !ProjectCostService::isDate($due)) {
            $this->flash('error', 'A milestone needs a name (150 characters max) and a valid date.', $this->back($project));
            return;
        }
        $this->model('ProjectDeadline')->addMilestone((int) $project->project_id, $title, $due, $this->uid());
        $this->audit("Added milestone \"{$title}\" ({$due}) to project #{$project->project_id}", 'projects', (int) $project->project_id);
        $this->flash('success', 'Milestone added.', $this->back($project));
    }

    public function toggleMilestone($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $ok = $this->model('ProjectDeadline')->toggleMilestone((int) ($_POST['milestone_id'] ?? 0), (int) $project->project_id);
        $this->flash($ok ? 'success' : 'error', $ok ? 'Milestone updated.' : 'Milestone not found.', $this->back($project));
    }

    public function deleteMilestone($id = 0) {
        $project = $this->requireManage((int) $id);
        if (!$project) { return; }
        $mid = (int) ($_POST['milestone_id'] ?? 0);
        $ok = $this->model('ProjectDeadline')->deleteMilestone($mid, (int) $project->project_id);
        if ($ok) { $this->audit("Deleted milestone #{$mid} from project #{$project->project_id}", 'projects', (int) $project->project_id); }
        $this->flash($ok ? 'success' : 'error', $ok ? 'Milestone deleted.' : 'Milestone not found.', $this->back($project));
    }

    // ================= Money =================

    public function saveFinance($id = 0) {
        $project = $this->requireFinance((int) $id);
        if (!$project) { return; }
        $f = [];
        foreach (['budget', 'estimated_cost', 'markup', 'agreed_price'] as $k) {
            $f[$k] = ProjectCostService::parseAmount((string) ($_POST[$k] ?? ''));
        }
        $err = ProjectCostService::validateFinance($f);
        if ($err !== null) {
            $this->flash('error', $err, $this->back($project));
            return;
        }
        if (array_key_exists('budget_hours', $_POST)) {
            $bh = ProjectCostService::parseAmount((string) $_POST['budget_hours']);
            if ($bh === false || ($bh !== null && $bh < 0)) {
                $this->flash('error', 'Estimated man-hours must be zero or a positive number.', $this->back($project));
                return;
            }
            $f['budget_hours'] = $bh;
        }
        $this->model('ProjectFinance')->saveFinance((int) $project->project_id, $f);
        $this->audit("Updated budget and pricing of project #{$project->project_id}", 'projects', (int) $project->project_id,
            ['budget' => $project->budget_amount, 'estimated_cost' => $project->estimated_cost, 'markup' => $project->markup_percent, 'agreed_price' => $project->agreed_price], $f);
        $this->flash('success', 'Budget and pricing saved.', $this->back($project));
    }

    public function addExpense($id = 0) {
        $project = $this->requireFinance((int) $id);
        if (!$project) { return; }
        $e = ProjectCostService::expenseInput($_POST);
        $err = ProjectCostService::validateExpense($e, date('Y-m-d'));
        if ($err !== null) {
            $this->flash('error', $err, $this->back($project));
            return;
        }
        $e['project_id'] = (int) $project->project_id;
        $expenseId = $this->model('Expense')->save(0, $e, $this->uid());
        $this->audit("Added expense #{$expenseId} \"{$e['title']}\" to project #{$project->project_id}", 'expenses', $expenseId, null, $e);
        $this->flash('success', 'Expense added to the project cost.', $this->back($project));
    }

    public function voidExpense($id = 0) {
        $project = $this->requireFinance((int) $id);
        if (!$project) { return; }
        $expenses = $this->model('Expense');
        $e = $expenses->find((int) ($_POST['expense_id'] ?? 0));
        if (!$e || (int) $e->project_id !== (int) $project->project_id) {
            $this->flash('error', 'Expense not found on this project.', $this->back($project));
            return;
        }
        $expenses->void((int) $e->expense_id, $this->uid());
        $this->audit("Removed expense #{$e->expense_id} \"{$e->title}\" from project #{$project->project_id}", 'expenses', (int) $e->expense_id, (array) $e);
        $this->flash('success', 'Expense removed from the project cost.', $this->back($project));
    }

    /** Estimated against actual profit for every visible project. ?status= &format=xlsx|csv|pdf */
    public function profitability() {
        $this->requirePermission('project_finance', 'view');
        $status = in_array($_GET['status'] ?? '', CheckinService::PROJECT_STATUSES, true) ? $_GET['status'] : '';
        $projects = $this->projects->getProjects($this->role(), $this->uid(), $status);
        $figures = $this->model('ProjectFinance')->figuresFor($projects);
        $totals = ProjectCostService::totals($figures);
        // Company OPEX belongs to no project, so it is only set against the profit of all projects together.
        $opex = $status === '' && in_array($this->role(), Project::ALL_ACCESS_ROLES, true) && PermissionService::can('opex', 'view')
            ? $this->model('Expense')->opexTotal() : null;

        if (in_array($_GET['format'] ?? '', ['xlsx', 'csv', 'pdf'], true)) {
            $keys = ['budget', 'estimated_cost', 'labour', 'expenses', 'actual_cost', 'utilization', 'markup', 'revenue', 'estimated_profit', 'actual_profit', 'actual_margin'];
            $statusLabels = ['exceeding' => 'Exceeding limit', 'near' => 'Near limit', 'within' => 'Within limit', 'unset' => 'No limit set'];
            $rows = [];
            foreach ($projects as $p) {
                $f = $figures[(int) $p->project_id];
                $rows[] = [$p->name, str_replace('_', ' ', $p->status), $statusLabels[$f['limit_status']] ?? '', $f['budget_hours'] ?? '', round($f['minutes'] / 60, 2), ...array_map(fn($k) => $f[$k] ?? '', $keys)];
            }
            $rows[] = ['Total', '', '', '', round(array_sum(array_column($figures, 'minutes')) / 60, 2), ...array_map(fn($k) => $totals[$k] ?? '', $keys)];
            if ($opex !== null) {
                $pad = array_fill(0, 11, '');
                $rows[] = ['Company OPEX', '', '', '', '', ...array_replace($pad, [9 => -$opex])];
                $rows[] = ['Profit after OPEX', '', '', '', '', ...array_replace($pad, [9 => round($totals['actual_profit'] - $opex, 2)])];
            }
            $this->audit('Exported the project profitability report', 'projects');
            TableExportService::send($_GET['format'], 'project_profitability_' . date('Y-m-d'), 'Project profitability on ' . date('M d, Y'),
                ['Project', 'Status', 'Limit Status', 'Est. Hours', 'Actual Hours', 'Budget', 'Estimated cost', 'Salaries cost', 'Expenses', 'Total cost', 'Budget used %', 'Markup %', 'Revenue', 'Estimated profit', 'Actual profit', 'Margin %'],
                $rows, [26, 11, 14, 10, 10, 13, 13, 13, 13, 13, 9, 9, 13, 13, 13, 9]);
        }
        $this->viewWithLayout('projects/profitability', 'main', [
            'title' => 'Project Profitability | Raptor CRM', 'active_tab' => 'profitability',
            'projects' => $projects, 'figures' => $figures, 'totals' => $totals, 'opex' => $opex, 'status' => $status,
        ]);
    }

    /** Hourly cost rates. GET lists them, POST saves one rate or the monthly hours. */
    public function rates() {
        $this->requirePermission('pay_rates', 'manage');
        $finance = $this->model('ProjectFinance');
        $here = 'index.php?route=projects/rates';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (isset($_POST['monthly_hours'])) {
                $hours = ProjectCostService::parseAmount((string) $_POST['monthly_hours']);
                if (!is_float($hours) || $hours < 1 || $hours > 744) {
                    $this->flash('error', 'Monthly hours must be between 1 and 744.', $here);
                    return;
                }
                $finance->saveMonthlyHours($hours);
                $this->audit("Set paid hours per month to {$hours}", 'pay_rates');
                $this->flash('success', 'Monthly hours saved. Rates taken from salaries were recalculated.', $here);
                return;
            }
            $userId = (int) ($_POST['user_id'] ?? 0);
            $rate = ProjectCostService::parseAmount((string) ($_POST['hourly_rate'] ?? ''));
            $from = trim((string) ($_POST['effective_from'] ?? ''));
            $known = in_array($userId, array_map(fn($u) => (int) $u->user_id, $this->projects->getActiveUsers()), true);
            if (!$known || !is_float($rate) || $rate <= 0 || $rate > 99999999.99 || !ProjectCostService::isDate($from)) {
                $this->flash('error', 'Enter a rate above zero and the date it starts.', $here);
                return;
            }
            $finance->saveRate($userId, $rate, $from, $this->uid());
            $this->audit("Set the hourly cost rate of user #{$userId} from {$from}", 'pay_rates', $userId);
            $this->flash('success', 'Hourly rate saved.', $here);
            return;
        }
        $this->viewWithLayout('projects/rates', 'main', [
            'title' => 'Hourly Cost Rates | Raptor CRM', 'active_tab' => 'profitability',
            'people' => $finance->rateList(date('Y-m-d')), 'monthly_hours' => $finance->monthlyHours(),
        ]);
    }

    // ================= Helpers =================

    /** The project, when this is a POST from someone who can see it and may change its money. */
    private function requireFinance(int $id) {
        $this->requirePermission('project_finance', 'manage');
        $project = $this->projects->getProject($id);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->projects->canView($project, $this->role(), $this->uid())) {
            $this->flash('error', 'Project not found.', 'index.php?route=projects/index');
            return null;
        }
        return $project;
    }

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
