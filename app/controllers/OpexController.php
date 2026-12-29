<?php
/**
 * OpexController — operational expenses of the company, and recurring schedules.
 *
 *   opex/index            ?tab=expenses|report|recurring  &year= &month= &category= &project= (-1 = company operations)
 *                         &format=xlsx|csv|pdf exports the open tab (expenses or report)
 *   opex/save             POST  add or change an expense
 *   opex/void             POST  take an expense out of every total
 *   opex/saveRecurring    POST  add or change a schedule (posts what is due straight away)
 *   opex/toggleRecurring  POST  pause or resume a schedule
 *
 * An expense with a project is a cost of that project and never OPEX. Those rows are shown and accepted
 * here only for people who also have access to project finances, and only for projects they can see.
 */

if (!class_exists('ProjectCostService')) {
    require_once APPROOT . '/services/ProjectCostService.php';
}

class OpexController extends Controller {
    private const HOME = 'index.php?route=opex/index';
    private $expenses;

    public function __construct() {
        $this->requireAuth();
        $this->requirePermission('opex', 'view');
        $this->expenses = $this->model('Expense');
    }

    public function index() {
        $tab = in_array($_GET['tab'] ?? '', ['report', 'recurring'], true) ? $_GET['tab'] : 'expenses';
        $year = (int) ($_GET['year'] ?? date('Y'));
        if ($year < 2000 || $year > 2100) { $year = (int) date('Y'); }
        $month = (int) ($_GET['month'] ?? 0);
        if ($month < 1 || $month > 12) { $month = 0; }
        $projects = $this->projects('view');
        $project = (int) ($_GET['project'] ?? 0);
        if ($project !== -1 && !isset($projects[$project])) { $project = 0; }
        $category = isset(ProjectCostService::CATEGORIES[$_GET['category'] ?? '']) ? $_GET['category'] : '';
        // Project totals span every project, so only show them to people who can see every project.
        $showProjects = $projects && in_array($_SESSION['user_role'] ?? '', Project::ALL_ACCESS_ROLES, true);

        $from = $month ? sprintf('%04d-%02d-01', $year, $month) : "{$year}-01-01";
        $to = $month ? date('Y-m-t', strtotime($from)) : "{$year}-12-31";
        $rows = $tab === 'expenses' ? $this->expenses->search(['from' => $from, 'to' => $to, 'category' => $category, 'project' => $project], array_keys($projects), 2000) : [];
        $report = $this->expenses->yearReport($year);

        if (in_array($_GET['format'] ?? '', ['xlsx', 'csv', 'pdf'], true)) {
            $this->export($_GET['format'], $tab, $year, $from, $to, $rows, $report, $showProjects);
        }

        $recurring = array_values(array_filter($this->expenses->recurringList(), fn($r) => $r->project_id === null || isset($projects[(int) $r->project_id])));
        $canManage = PermissionService::can('opex', 'manage');
        $editing = $canManage && !empty($_GET['expense']) ? $this->expenses->find((int) $_GET['expense']) : null;
        $editingSchedule = $canManage && !empty($_GET['schedule']) ? $this->expenses->findRecurring((int) $_GET['schedule']) : null;
        $assignable = $canManage ? $this->projects('manage') : [];
        $allowed = fn($row) => $row && ($row->project_id === null || isset($assignable[(int) $row->project_id]));

        $this->viewWithLayout('opex/index', 'main', [
            'title' => 'Operational Expenses | Raptor CRM', 'active_tab' => 'opex',
            'tab' => $tab, 'year' => $year, 'month' => $month, 'category' => $category, 'project' => $project,
            'projects' => $projects, 'assignable' => $assignable, 'show_projects' => $showProjects, 'can_manage' => $canManage,
            'rows' => $rows, 'report' => $report, 'years' => $this->expenses->yearTotals(), 'recurring' => $recurring,
            'editing' => $allowed($editing) ? $editing : null, 'editing_schedule' => $allowed($editingSchedule) ? $editingSchedule : null,
            'tiles' => [
                'month' => $this->expenses->opexTotal(date('Y-m-01'), date('Y-m-t')),
                'year'  => $this->expenses->opexTotal(date('Y-01-01'), date('Y-12-31')),
                'all'   => $this->expenses->opexTotal(),
                'committed' => array_sum(array_map(fn($r) => ProjectCostService::monthlyEquivalent((float) $r->amount, $r->frequency),
                    array_filter($recurring, fn($r) => $r->is_active && $r->project_id === null && (!$r->end_date || $r->end_date >= date('Y-m-d'))))),
            ],
        ]);
    }

    public function save() {
        $this->requireManagePost();
        $id = (int) ($_POST['expense_id'] ?? 0);
        $old = $id > 0 ? $this->expenses->find($id) : null;
        if ($id > 0 && (!$old || !$this->mayUse($old->project_id))) {
            $this->flash('error', 'Expense not found.', self::HOME);
            return;
        }
        $e = ProjectCostService::expenseInput($_POST);
        $e['project_id'] = $this->postedProject();
        $err = ProjectCostService::validateExpense($e, date('Y-m-d')) ?? ($this->mayUse($e['project_id']) ? null : 'Choose a project you can manage.');
        if ($err !== null) {
            $this->flash('error', $err, self::HOME . ($id ? "&expense={$id}" : ''));
            return;
        }
        $saved = $this->expenses->save($id, $e, (int) $_SESSION['user_id']);
        $this->audit(($id ? 'Changed' : 'Added') . " expense #{$saved} \"{$e['title']}\"", 'expenses', $saved, $old ? (array) $old : null, $e);
        $this->flash('success', $e['project_id'] ? 'Expense saved as a project cost.' : 'Expense saved.', self::HOME . '&year=' . substr($e['expense_date'], 0, 4));
    }

    public function void() {
        $this->requireManagePost();
        $e = $this->expenses->find((int) ($_POST['expense_id'] ?? 0));
        if (!$e || !$this->mayUse($e->project_id)) {
            $this->flash('error', 'Expense not found.', self::HOME);
            return;
        }
        $this->expenses->void((int) $e->expense_id, (int) $_SESSION['user_id']);
        $this->audit("Removed expense #{$e->expense_id} \"{$e->title}\"", 'expenses', (int) $e->expense_id, (array) $e);
        $this->flash('success', 'Expense removed from all totals.', self::HOME . '&year=' . substr($e->expense_date, 0, 4));
    }

    public function saveRecurring() {
        $this->requireManagePost();
        $home = self::HOME . '&tab=recurring';
        $id = (int) ($_POST['recurring_id'] ?? 0);
        $old = $id > 0 ? $this->expenses->findRecurring($id) : null;
        if ($id > 0 && (!$old || !$this->mayUse($old->project_id))) {
            $this->flash('error', 'Recurring expense not found.', $home);
            return;
        }
        $r = ProjectCostService::expenseInput($_POST);
        $r['project_id'] = $this->postedProject();
        $r['frequency'] = $old->frequency ?? (string) ($_POST['frequency'] ?? '');
        $r['start_date'] = $old->start_date ?? trim((string) ($_POST['start_date'] ?? ''));
        $r['end_date'] = trim((string) ($_POST['end_date'] ?? ''));
        // The 5-year limit on the start date is for new schedules; an old one can still be changed.
        $err = ProjectCostService::validateRecurring($r, $old ? $old->start_date : date('Y-m-d')) ?? ($this->mayUse($r['project_id']) ? null : 'Choose a project you can manage.');
        if ($err !== null) {
            $this->flash('error', $err, $home . ($id ? "&schedule={$id}" : ''));
            return;
        }
        $saved = $this->expenses->saveRecurring($id, $r, (int) $_SESSION['user_id']);
        $posted = $this->expenses->postDue(date('Y-m-d'), $saved);
        $this->audit(($id ? 'Changed' : 'Added') . " recurring expense #{$saved} \"{$r['title']}\"", 'expenses', $saved, $old ? (array) $old : null, $r);
        $this->flash('success', 'Recurring expense saved.' . ($posted ? " {$posted} due expense" . ($posted === 1 ? ' was' : 's were') . ' added.' : ''), $home);
    }

    public function toggleRecurring() {
        $this->requireManagePost();
        $home = self::HOME . '&tab=recurring';
        $r = $this->expenses->findRecurring((int) ($_POST['recurring_id'] ?? 0));
        if (!$r || !$this->mayUse($r->project_id)) {
            $this->flash('error', 'Recurring expense not found.', $home);
            return;
        }
        $resume = !$r->is_active;
        $this->expenses->setRecurringActive((int) $r->recurring_id, $resume, date('Y-m-d'));
        $this->audit(($resume ? 'Resumed' : 'Paused') . " recurring expense #{$r->recurring_id} \"{$r->title}\"", 'expenses', (int) $r->recurring_id);
        $this->flash('success', $resume ? 'Resumed. Dates missed while it was paused are not charged.' : 'Paused. Nothing more is added until you resume it.', $home);
    }

    // ================= Helpers =================

    private function export(string $format, string $tab, int $year, string $from, string $to, array $rows, array $report, bool $showProjects): void {
        $this->audit("Exported OPEX {$tab} for {$from} to {$to}", 'expenses');
        if ($tab === 'expenses') {
            TableExportService::send($format, "expenses_{$from}_{$to}", "Expenses {$from} to {$to}",
                ['Date', 'Expense', 'Category', 'Assigned to', 'Paid to', 'Notes', 'Amount'],
                array_map(fn($e) => [$e->expense_date, $e->title, ProjectCostService::CATEGORIES[$e->category], $e->project_name ?? 'Company operations', (string) $e->vendor, (string) $e->notes, (float) $e->amount], $rows),
                [12, 30, 16, 26, 22, 34, 14]);
        }
        $keys = [...array_keys(ProjectCostService::CATEGORIES), 'opex', ...($showProjects ? ['project'] : [])];
        $out = [];
        foreach ($report['months'] as $m => $values) {
            $out[] = [date('F', mktime(0, 0, 0, $m, 1, $year)), ...array_map(fn($k) => $values[$k], $keys)];
        }
        $out[] = ['Total', ...array_map(fn($k) => $report['totals'][$k], $keys)];
        TableExportService::send($format, "opex_{$year}", "Operational expenses {$year}",
            ['Month', ...array_values(ProjectCostService::CATEGORIES), 'Total OPEX', ...($showProjects ? ['Project expenses (not OPEX)'] : [])], $out, [14, ...array_fill(0, count($keys), 15)]);
    }

    /** @return array<int, string> project_id => name of the projects whose money this user may view or manage */
    private function projects(string $action): array {
        if (!PermissionService::can('project_finance', $action)) { return []; }
        return array_column($this->model('Project')->getProjects((string) $_SESSION['user_role'], (int) $_SESSION['user_id']), 'name', 'project_id');
    }

    private function postedProject(): ?int {
        $id = (int) ($_POST['project_id'] ?? 0);
        return $id > 0 ? $id : null;
    }

    private function mayUse($projectId): bool {
        return $projectId === null || isset($this->projects('manage')[(int) $projectId]);
    }

    private function requireManagePost(): void {
        $this->requirePermission('opex', 'manage');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { $this->redirect(self::HOME); }
    }

    private function flash(string $type, string $message, string $redirect): void {
        $_SESSION['project_' . $type] = $message;
        $this->redirect($redirect);
    }
}
