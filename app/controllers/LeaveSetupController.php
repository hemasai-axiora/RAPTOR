<?php
/** LeaveSetupController — leave types, credits and year-end carry-forward (HR / Admin). */

require_once APPROOT . '/core/AttendancePages.php';

class LeaveSetupController extends Controller {
    use AttendancePages;

    private $policy;
    private int $me;

    public function __construct() {
        $this->requireAuth();
        $this->requireAccess('leave_setup.manage');
        $this->policy = $this->model('LeavePolicy');
        $this->me = (int) $_SESSION['user_id'];
    }

    public function index() {
        $userId = (int) ($_GET['user_id'] ?? 0) ?: null;
        $tx = (string) ($_GET['tx'] ?? '');
        $this->viewWithLayout('leaves/setup', 'main', [
            'title' => 'Leave Setup | Raptor CRM', 'active_tab' => 'leave_setup',
            'tab' => in_array($_GET['tab'] ?? '', ['credit', 'history', 'probation'], true) ? $_GET['tab'] : 'types',
            'types' => $this->policy->types(), 'options' => $this->model('AttendanceManagement')->filterOptions(null),
            'transactions' => $this->policy->transactions(null, $userId, $tx ?: null), 'user_id' => $userId, 'tx' => $tx,
            'rules_ready' => LeavePolicy::rulesReady(),
            'probation' => ($_GET['tab'] ?? '') === 'probation' && LeavePolicy::rulesReady() ? $this->policy->probationList() : [],
            'probation_months' => $this->policy->probationMonths(),
        ]);
    }

    /** One employee's probation end date, or the default length for everyone without one. */
    public function saveProbation() {
        $this->requirePost('index.php?route=leave_setup/index&tab=probation');
        if (!LeavePolicy::rulesReady()) { $this->redirect('index.php?route=leave_setup/index'); return; }
        $userId = (int) ($_POST['user_id'] ?? 0);
        if ($userId) {
            if (!AttendanceAccess::canActOn('leave_setup.manage', $userId)) { $this->denyAccess(); }
            $date = trim((string) ($_POST['probation_end_date'] ?? ''));
            $error = $this->policy->saveProbation($userId, $date);
            if ($error === null) { $this->audit('Set probation end for user #' . $userId . ' to ' . ($date ?: 'default'), 'employees', $userId); }
        } else {
            $months = filter_var($_POST['probation_months'] ?? '', FILTER_VALIDATE_INT);
            $error = $this->policy->saveProbationMonths($months === false ? -1 : $months);
            if ($error === null) { $this->audit("Set default probation to {$months} month(s)", 'settings'); }
        }
        $this->flash($error, 'Probation saved.');
        $this->redirect('index.php?route=leave_setup/index&tab=probation');
    }

    public function saveType() {
        $this->requirePost('index.php?route=leave_setup/index');
        $id = (int) ($_POST['leave_type_id'] ?? 0);
        $error = $this->policy->saveType($id, $_POST);
        if ($error === null) { $this->audit('Saved leave type ' . strtoupper((string) $_POST['code']), 'leave_types', $id ?: null, null, array_diff_key($_POST, ['csrf_token' => 1])); }
        $this->flash($error, 'Leave type saved.');
        $this->redirect('index.php?route=leave_setup/index');
    }

    public function credit() {
        $this->requirePost('index.php?route=leave_setup/index&tab=credit');
        $ids = array_map('intval', (array) ($_POST['user_ids'] ?? []));
        $mgmt = $this->model('AttendanceManagement');
        if ((int) ($_POST['team_id'] ?? 0) > 0) {
            foreach ($mgmt->employees(null, ['team_id' => (int) $_POST['team_id']]) as $e) { $ids[] = (int) $e->user_id; }
        }
        // Nobody credits their own leave.
        $ids = array_values(array_filter(array_unique($ids), fn($id) => AttendanceAccess::canActOn('leave_setup.manage', $id)));
        $type = (string) ($_POST['leave_type'] ?? '');
        $days = (float) ($_POST['days'] ?? 0);
        $r = $this->policy->credit($ids, $type, $days, (string) ($_POST['reason'] ?? ''), $this->me);
        if ($r['error'] === null) { $this->audit("Credited {$days} day(s) of {$type} to {$r['credited']} employee(s)", 'employee_leave_transactions', null, null, ['users' => $ids]); }
        $this->flash($r['error'], "Leave credited to {$r['credited']} employee(s)." . ($r['skipped'] ? " {$r['skipped']} skipped: not eligible or over the maximum accumulation." : ''));
        $this->redirect('index.php?route=leave_setup/index&tab=credit');
    }

    /** Run the same automatic credits as the nightly job. */
    public function runCredits() {
        $this->requirePost('index.php?route=leave_setup/index&tab=credit');
        $n = $this->policy->runCredits(date('Y-m-d'));
        $this->audit("Ran automatic leave credits: {$n}", 'employee_leave_transactions');
        $this->flash(null, $n ? "{$n} automatic credit(s) added." : 'No automatic credits are due.');
        $this->redirect('index.php?route=leave_setup/index&tab=credit');
    }

    public function carryForward() {
        $this->requirePost('index.php?route=leave_setup/index&tab=credit');
        $year = (int) ($_POST['from_year'] ?? 0);
        $allowed = [(int) date('Y') - 1, ...((int) date('n') === 12 ? [(int) date('Y')] : [])];
        if (!in_array($year, $allowed, true)) {
            $this->flash('Leave can be carried forward from last year, or from this year in December.');
        } else {
            $n = $this->policy->carryForward($year, $this->me);
            $this->audit("Carried leave forward from {$year}: {$n} balance(s)", 'employee_leave_transactions');
            $this->flash(null, $n ? "{$n} balance(s) carried forward to " . ($year + 1) . '.' : 'There was nothing left to carry forward.');
        }
        $this->redirect('index.php?route=leave_setup/index&tab=credit');
    }
}
