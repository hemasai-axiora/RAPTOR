<?php
/**
 * LeavesController — Handles employee leave applications, history, calendar, approvals workflow, and admin leave balances.
 */

if (!class_exists('LeaveService')) {
    require_once APPROOT . '/services/LeaveService.php';
}
require_once APPROOT . '/models/LeavePolicy.php';
require_once APPROOT . '/services/AttendanceAccess.php';

class LeavesController extends Controller {
    private $leaveModel;
    private $hrmsModel;
    private $notificationModel;

    /** Built-in leave types, used only until the leave policy tables exist (migration 0109). */
    private const LEAVE_TYPES = ['Casual Leave', 'Sick Leave', 'Earned Leave', 'Comp-Off'];

    /** Active leave types an employee may apply for. With a year: only the types in use that year. */
    private function leaveTypeNames(bool $withBalanceOnly = false, ?int $year = null): array {
        $types = array_filter((new LeavePolicy())->types(true), fn($t) => (!$withBalanceOnly || $t->is_paid)
            && ($year === null || LeavePolicy::availableOn($t, "{$year}-01-01") || LeavePolicy::availableOn($t, "{$year}-12-31")));
        return $types ? array_values(array_map(fn($t) => $t->name, $types)) : self::LEAVE_TYPES;
    }

    /** Types to offer in the form, with the rules the employee should know before applying. */
    private function leaveChoices(LeavePolicy $policy): array {
        $today = date('Y-m-d');
        $out = [];
        foreach ($policy->types(true) as $t) {
            $rules = !empty($t->policy_from);
            // An ended type stays listed only while a request for it could still be made.
            if (!empty($t->policy_to) && $t->policy_to < $today) { continue; }
            $label = $t->name;
            if (!empty($t->policy_to)) { $label .= ' (until ' . date('d M Y', strtotime($t->policy_to)) . ')'; }
            elseif ($rules && $t->policy_from > $today && ($t->prior_entitlement ?? null) === null) { $label .= ' (from ' . date('d M Y', strtotime($t->policy_from)) . ')'; }
            $hints = [];
            if ($rules) {
                if ((int) $t->notice_days) { $hints[] = 'Apply at least ' . (int) $t->notice_days . ' days in advance' . ($t->emergency_allowed ? ', except in an emergency' : ''); }
                if ((int) $t->backdate_days) { $hints[] = 'Tell your manager before the workday starts, or as soon as possible'; }
                if ((int) $t->certificate_after_days) { $hints[] = 'Attach a medical certificate for more than ' . (int) $t->certificate_after_days . ' consecutive days'; }
                if ($t->after_probation) { $hints[] = 'Not available during probation'; }
                if ($t->policy_from > $today && $hints) { array_unshift($hints, 'From ' . date('d M Y', strtotime($t->policy_from))); }
            }
            $out[] = ['name' => $t->name, 'label' => $label, 'hint' => implode('. ', $hints), 'optional' => $rules && $t->optional_holiday,
                'emergency' => $rules && $t->emergency_allowed, 'backdate' => $rules ? (int) $t->backdate_days : 0];
        }
        return $out ?: array_map(fn($n) => ['name' => $n, 'label' => $n, 'hint' => '', 'optional' => false, 'emergency' => false, 'backdate' => 0], self::LEAVE_TYPES);
    }

    /** Balances per year for the cards: this year, and next year's once December starts. */
    private function balanceCards(int $userId): array {
        $out = [];
        foreach (LeavePolicy::rulesReady() ? Leave::holidayYears() : [(int) date('Y')] as $year) {
            foreach ($this->leaveModel->getDetailedLeaveBalances($userId, $year) as $b) { $out[$year][] = $b; }
        }
        return $out;
    }

    /** Who a viewer of the balances page may see: managers only their team. */
    private function balanceScope(): ?array {
        return $_SESSION['user_role'] === 'manager' ? PermissionService::getTeamUserIds((int) $_SESSION['user_id']) : null;
    }

    public function __construct() {
        $this->requireAuth();
        $this->leaveModel = $this->model('Leave');
        $this->hrmsModel = $this->model('Hrms');
        $this->notificationModel = $this->model('Notification');
    }

    /** Display Employee Leave Dashboard, Apply form, and Leave History. */
    public function index() {
        try {
            $userId = (int) $_SESSION['user_id'];
            
            // Ensure leave balance record exists
            $this->leaveModel->ensureLeaveBalanceExists($userId);

            $balances = $this->leaveModel->getLeaveBalances($userId);
            $detailedBalances = $this->leaveModel->getDetailedLeaveBalances($userId);
            $transactions = $this->leaveModel->getLeaveTransactions($userId, 20);
            $requests = $this->leaveModel->getLeaveRequests($userId);
            $holidays = $this->leaveModel->getHolidays(Leave::holidayYears());
            $policy = new LeavePolicy();
            $optional = [];
            foreach (Leave::holidayYears() as $year) { $optional += $policy->optionalDates($year); }

            $data = [
                'title'             => 'My Leaves | Raptor CRM',
                'active_tab'        => 'leaves',
                'balances'          => $balances ?: (object)['sick_leave' => 12.00, 'casual_leave' => 12.00, 'earned_leave' => 15.00],
                'detailed_balances' => $detailedBalances ?: [],
                'transactions'      => $transactions ?: [],
                'requests'          => $requests ?: [],
                'holidays'          => $holidays ?: [],
                'optional_holidays' => $optional,
                'balance_cards'     => $this->balanceCards($userId),
                'leave_choices'     => $this->leaveChoices($policy)
            ];
            $this->viewWithLayout('leaves/index', 'main', $data);
        } catch (Throwable $e) {
            error_log("My Leaves 500 Prevention Catch: " . $e->getMessage());
            $data = [
                'title'             => 'My Leaves | Raptor CRM',
                'active_tab'        => 'leaves',
                'balances'          => (object)['sick_leave' => 12.00, 'casual_leave' => 12.00, 'earned_leave' => 15.00],
                'detailed_balances' => [],
                'transactions'      => [],
                'requests'          => [],
                'holidays'          => [],
                'leave_choices'     => array_map(fn($n) => ['name' => $n, 'label' => $n, 'hint' => '', 'optional' => false, 'emergency' => false, 'backdate' => 0], self::LEAVE_TYPES),
                'error_msg'         => 'Leave details initialized with default state.'
            ];
            $this->viewWithLayout('leaves/index', 'main', $data);
        }
    }

    /** Apply for a new leave request (POST). */
    public function apply() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $_POST = filter_input_array(INPUT_POST, FILTER_SANITIZE_SPECIAL_CHARS) ?: [];
            
            $userId = (int) $_SESSION['user_id'];
            $leaveType = trim($_POST['leave_type'] ?? '');
            $fromDate = trim($_POST['from_date'] ?? '');
            $toDate = trim($_POST['to_date'] ?? '');
            $halfDay = isset($_POST['half_day']) ? 1 : 0;
            $reason = trim($_POST['reason'] ?? '');
            $dated = LeavePolicy::rulesReady();
            $emergency = $dated && isset($_POST['is_emergency']);
            
            // Supporting document handling
            $docKey = null;
            if (isset($_FILES['supporting_doc']) && $_FILES['supporting_doc']['error'] === UPLOAD_ERR_OK) {
                try {
                    $docKey = Storage::put($_FILES['supporting_doc'], 'leaves');
                } catch (Exception $e) {
                    $_SESSION['leaves_error'] = 'Document upload failed: ' . $e->getMessage();
                    $this->redirect('index.php?route=leaves/index');
                    return;
                }
            }

            // Validations
            if (empty($leaveType) || empty($fromDate) || empty($toDate) || empty($reason)) {
                $_SESSION['leaves_error'] = 'All fields are required.';
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            foreach ([$fromDate, $toDate] as $d) {
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    $_SESSION['leaves_error'] = 'Please enter valid dates.';
                    $this->redirect('index.php?route=leaves/index');
                    return;
                }
            }

            $tsFrom = strtotime($fromDate);
            $tsTo = strtotime($toDate);
            $todayTs = strtotime(date('Y-m-d'));
            
            if (!$dated && $tsFrom < $todayTs) { // otherwise the leave type's own rule decides, in applyError()
                $_SESSION['leaves_error'] = 'Leave application From Date must be present or future date.';
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            if ($tsTo < $tsFrom) {
                $_SESSION['leaves_error'] = 'To Date cannot be earlier than From Date.';
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            if (!empty($reason) && !Validation::validateHasAlphanumeric($reason)) {
                $_SESSION['leaves_error'] = 'Leave reason must contain alphanumeric characters.';
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            if ($halfDay && $fromDate !== $toDate) {
                $_SESSION['leaves_error'] = 'A half day must start and end on the same date.';
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            if (!in_array($leaveType, $this->leaveTypeNames(), true)) {
                $_SESSION['leaves_error'] = 'Please choose a valid leave type.';
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            if ($dated) {
                $ruleError = (new LeavePolicy())->applyError($userId, $leaveType, $fromDate, $toDate, (bool) $halfDay, $emergency, $docKey !== null);
                if ($ruleError !== null) {
                    $_SESSION['leaves_error'] = htmlspecialchars($ruleError, ENT_NOQUOTES);
                    $this->redirect('index.php?route=leaves/index');
                    return;
                }
            }

            // Duration in working days, excluding weekends and the company holiday calendar
            $days = $this->businessDays($fromDate, $toDate, (bool)$halfDay, $userId);
            if ($days <= 0.0) {
                $_SESSION['leaves_error'] = 'Selected date range contains zero working days (weekends or holidays).';
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            // Check against the detailed ledger (allocated + carried forward − consumed − pending),
            // i.e. the same balance the employee sees on their dashboard.
            $leaveYear = (int) substr($fromDate, 0, 4);
            if (Roster::ready()) {
                $available = 0.0;
                foreach ($this->leaveModel->getDetailedLeaveBalances($userId, $leaveYear) as $b) {
                    if ($b->leave_type_name === $leaveType) { $available = max(0.0, (float) $b->available_days); }
                }
                $policyError = (new LeavePolicy())->requestError($userId, $leaveType, $fromDate, $days, $available);
                $balanceCheck = ['allowed' => $policyError === null, 'error' => $policyError];
            } else {
                $balances = $this->leaveModel->getAvailableBalances($userId, $leaveYear);
                $balanceCheck = LeaveService::checkLeaveBalance($balances, $leaveType, $days);
            }

            if (!$balanceCheck['allowed']) {
                $_SESSION['leaves_error'] = $balanceCheck['error'] ?? "Insufficient leave balance for {$leaveType}.";
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            $applyData = [
                'user_id'             => $userId,
                'leave_type'          => $leaveType,
                'from_date'           => $fromDate,
                'to_date'             => $toDate,
                'half_day'            => $halfDay,
                'reason'              => $reason,
                'supporting_document' => $docKey,
                'is_emergency'        => $emergency
            ];

            if ($this->leaveModel->applyLeave($applyData)) {
                $db = Database::getInstance()->getConnection();
                $lastId = (int)$db->lastInsertId();
                $this->leaveModel->holdPendingLeave($userId, $leaveType, $days, $lastId);

                // Find reporting manager to notify them
                $profile = $this->hrmsModel->getProfileByUserId($userId);
                $approvers = $profile && $profile->reporting_manager_id ? [(int) $profile->reporting_manager_id] : [];
                $request = $this->leaveModel->getLeaveRequestById($lastId);
                if ($request && $request->status === 'pending_hr') {
                    // No manager stage: HR is the first to act, so HR must hear about it.
                    $approvers = array_merge($approvers, $db->query("SELECT user_id FROM users u JOIN roles r ON u.role_id = r.role_id WHERE r.role_name = 'hr' AND u.status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
                }
                foreach (array_diff(array_unique(array_map('intval', $approvers)), [$userId]) as $approverId) {
                    $this->notificationModel->addNotification(
                        $approverId,
                        $emergency ? 'Emergency Leave Request' : 'New Leave Request',
                        "{$_SESSION['user_name']} has applied for {$days} days of {$leaveType}" . ($fromDate === $toDate ? " on {$fromDate}." : " from {$fromDate} to {$toDate}."),
                        'leave',
                        'index.php?route=leaves/approvals',
                        $emergency ? 'warning' : 'info'
                    );
                }
                
                $this->audit("Applied for {$leaveType} (From: {$fromDate} To: {$toDate})", 'leave_requests');
                $_SESSION['leaves_success'] = 'Leave request submitted successfully for approval.';
            } else {
                $_SESSION['leaves_error'] = 'Failed to submit leave request. Please try again.';
            }
        }
        $this->redirect('index.php?route=leaves/index');
    }

    /** Cancel a pending leave request (POST). */
    public function cancel($id = null) {
        $id = (int)$id;
        $userId = (int)$_SESSION['user_id'];
        
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $req = $this->leaveModel->getLeaveRequestById($id);
            if ($req && $this->leaveModel->cancelLeaveRequest($id, $userId)) {
                $days = $this->requestDays($req);
                $this->leaveModel->releasePendingLeaveHold((int)$req->user_id, $req->leave_type, $days, $id);

                $this->audit("Cancelled pending leave request #{$id}", 'leave_requests', $id);
                $_SESSION['leaves_success'] = 'Leave request has been cancelled.';
            } else {
                $_SESSION['leaves_error'] = 'Leave request could not be cancelled. It may have already been reviewed.';
            }
        }
        $this->redirect('index.php?route=leaves/index');
    }

    /** Display pending leave approvals queue. */
    public function approvals() {
        $userId = (int)$_SESSION['user_id'];
        $role = $_SESSION['user_role'];

        if (!in_array($role, ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'], true)) {
            $this->redirect('index.php?route=leaves/index');
            return;
        }

        $pending = $this->leaveModel->getLeaveRequestsForApprover($userId, $role);
        foreach ($pending as $p) {
            $p->working_days = $this->requestDays($p);
        }

        $data = [
            'title'      => 'Leave Approvals | Raptor CRM',
            'active_tab' => 'leave_approvals',
            'pending'    => $pending
        ];
        $this->viewWithLayout('leaves/approvals', 'main', $data);
    }

    /** Approve a leave request (POST). */
    public function approve($id = null) {
        $id = (int)$id;
        $userId = (int)$_SESSION['user_id'];
        $role = $_SESSION['user_role'];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $req = $this->leaveModel->getLeaveRequestById($id);
            if (!$req) {
                $_SESSION['leaves_error'] = 'Leave request not found.';
                $this->redirect('index.php?route=leaves/approvals');
                return;
            }

            $scopeError = $this->approvalScopeError($req, $userId, $role);
            if ($scopeError !== null) {
                $_SESSION['leaves_error'] = $scopeError;
                $this->redirect('index.php?route=leaves/approvals');
                return;
            }

            $comments = trim($_POST['comments'] ?? '');
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;

            // Enforce Two-stage Workflow
            if ($role === 'manager' || $role === 'team_leader') {
                // Manager approval advances it to HR
                if ($req->status === 'pending_manager') {
                    $this->leaveModel->addLeaveApproval($id, $userId, 'manager', 'approved', $comments, $ip);
                    $this->leaveModel->updateLeaveRequestStatus($id, 'pending_hr');
                    
                    // Notify HR
                    $db = Database::getInstance()->getConnection();
                    $stmt = $db->query("SELECT user_id FROM users u JOIN roles r ON u.role_id = r.role_id WHERE r.role_name = 'hr'");
                    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $hrId) {
                        $this->notificationModel->addNotification(
                            (int) $hrId,
                            'Leave Request Approved by Manager',
                            "{$req->employee_name}'s request for {$req->leave_type} approved by Manager. Needs HR approval.",
                            'leave',
                            'index.php?route=leaves/approvals',
                            'info'
                        );
                    }
                    
                    $this->audit("Manager approved leave request #{$id}", 'leave_requests', $id);
                    $_SESSION['leaves_success'] = 'Request approved and forwarded to HR.';
                } else {
                    $_SESSION['leaves_error'] = 'Invalid request stage for manager approval.';
                }
            } elseif (in_array($role, ['hr', 'admin', 'ceo', 'employer'], true)) {
                // HR/Admin/CEO final approval
                if (in_array($req->status, ['pending_hr', 'pending_manager'], true)) {
                    $stage = ($req->status === 'pending_manager') ? 'manager' : 'hr';
                    
                    $this->leaveModel->addLeaveApproval($id, $userId, $stage, 'approved', $comments, $ip);
                    
                    // Convert exactly the held working days into consumption (never calendar days)
                    $days = $this->requestDays($req);
                    $this->leaveModel->deductLeaveBalance((int)$req->user_id, $req->leave_type, $days);
                    $this->leaveModel->approveLeaveBalanceHold((int)$req->user_id, $req->leave_type, $days, $id, $userId);
                    
                    $this->leaveModel->updateLeaveRequestStatus($id, 'approved');
                    if (Roster::ready()) {
                        // A late or early day now covered by approved leave no longer counts towards deductions.
                        $attendance = $this->model('AttendanceManagement');
                        for ($m = substr($req->from_date, 0, 7); $m <= substr($req->to_date, 0, 7); $m = date('Y-m', strtotime($m . '-01 +1 month'))) {
                            $attendance->recomputeMonth((int) $req->user_id, $m, $userId);
                        }
                    }

                    // Notify employee
                    $this->notificationModel->addNotification(
                        (int) $req->user_id,
                        'Leave Request Approved',
                        "Your leave request for {$req->leave_type} (From: {$req->from_date} To: {$req->to_date}) has been approved.",
                        'leave',
                        'index.php?route=leaves/index',
                        'info'
                    );

                    $this->audit("Final approved leave request #{$id}", 'leave_requests', $id);
                    $_SESSION['leaves_success'] = 'Leave request has been final approved.';
                } else {
                    $_SESSION['leaves_error'] = 'Invalid request stage for HR/Admin approval.';
                }
            }
        }
        $this->redirect('index.php?route=leaves/approvals');
    }

    /** Reject a leave request (POST). */
    public function reject($id = null) {
        $id = (int)$id;
        $userId = (int)$_SESSION['user_id'];
        $role = $_SESSION['user_role'];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $req = $this->leaveModel->getLeaveRequestById($id);
            if (!$req) {
                $_SESSION['leaves_error'] = 'Leave request not found.';
                $this->redirect('index.php?route=leaves/approvals');
                return;
            }

            $scopeError = $this->approvalScopeError($req, $userId, $role);
            if ($scopeError !== null) {
                $_SESSION['leaves_error'] = $scopeError;
                $this->redirect('index.php?route=leaves/approvals');
                return;
            }

            // Managers may only act at their own stage; HR/Admin may reject at either pending stage.
            $isHrLevel = in_array($role, ['hr', 'admin', 'ceo', 'employer'], true);
            $allowedStatuses = $isHrLevel ? ['pending_manager', 'pending_hr'] : ['pending_manager'];
            if (!in_array($req->status, $allowedStatuses, true)) {
                $_SESSION['leaves_error'] = 'This leave request is not awaiting your review.';
                $this->redirect('index.php?route=leaves/approvals');
                return;
            }

            $comments = trim($_POST['comments'] ?? '');
            if (empty($comments)) {
                $_SESSION['leaves_error'] = 'Rejection comments are required.';
                $this->redirect('index.php?route=leaves/approvals');
                return;
            }

            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $stage = $isHrLevel ? 'hr' : 'manager';

            $this->leaveModel->addLeaveApproval($id, $userId, $stage, 'rejected', $comments, $ip);
            $this->leaveModel->updateLeaveRequestStatus($id, 'rejected');

            // Release exactly the held working days
            $days = $this->requestDays($req);
            $this->leaveModel->releasePendingLeaveHold((int)$req->user_id, $req->leave_type, $days, $id);

            // Notify employee
            $this->notificationModel->addNotification(
                (int) $req->user_id,
                'Leave Request Rejected',
                "Your leave request for {$req->leave_type} has been rejected: {$comments}",
                'leave',
                'index.php?route=leaves/index',
                'warning'
            );

            $this->audit("Rejected leave request #{$id}", 'leave_requests', $id);
            $_SESSION['leaves_success'] = 'Leave request has been rejected.';
        }
        $this->redirect('index.php?route=leaves/approvals');
    }

    // ================= Helpers =================

    /**
     * Working days between two dates. The company `holidays` table is the source of truth;
     * the built-in statutory list is only used when that table is empty.
     */
    private function businessDays(string $from, string $to, bool $halfDay, int $forUser = 0): float {
        if ($forUser && Roster::ready() && $to >= $from) {
            // The employee's own roster: week-offs, holidays and single-day changes.
            $working = array_filter($this->model('Roster')->map([$forUser], $from, $to)->workingDays($forUser, $from, $to));
            return $halfDay ? min(0.5, (float) count($working)) : (float) count($working);
        }
        $companyHolidays = $this->leaveModel->getHolidayMap();
        return LeaveService::calculateBusinessDays($from, $to, $halfDay, $companyHolidays, empty($companyHolidays));
    }

    /**
     * Days to release/consume for a request: exactly what was held at submission time,
     * so pending/consumed balances can never drift. Falls back to a working-day count
     * for legacy requests that pre-date the hold ledger.
     */
    private function requestDays($req): float {
        $held = $this->leaveModel->getHeldDays((int)$req->leave_request_id);
        if ($held !== null) {
            return $held;
        }
        return $this->businessDays($req->from_date, $req->to_date, (bool)$req->half_day, (int) $req->user_id);
    }

    /**
     * Who may approve/reject a leave request:
     *  - nobody may act on their own request
     *  - manager / team_leader: only requests from their direct reports (employees.reporting_manager_id)
     *  - hr / admin / ceo / employer: any other employee's request
     * @return string|null Error message, or null when allowed
     */
    private function approvalScopeError($req, int $userId, string $role): ?string {
        if ((int)$req->user_id === $userId) {
            return 'You cannot approve or reject your own leave request.';
        }
        if (in_array($role, ['hr', 'admin', 'ceo', 'employer'], true)) {
            return null;
        }
        if (in_array($role, ['manager', 'team_leader'], true)) {
            return ((int)($req->reporting_manager_id ?? 0) === $userId)
                ? null
                : 'You can only review leave requests from employees who report to you.';
        }
        return 'You do not have permission to review leave requests.';
    }

    /** Renders Calendar view of Approved Leaves and Holidays. */
    public function calendar() {
        $holidays = $this->leaveModel->getHolidays(Leave::holidayYears());
        $optional = [];
        foreach (Leave::holidayYears() as $year) { $optional += (new LeavePolicy())->optionalDates($year); }
        $leaves = $this->leaveModel->getApprovedLeavesForCalendar();
        foreach ($leaves as $l) {
            $l->working_days = $this->requestDays($l);
        }

        $data = [
            'title'      => 'Holidays & Leave Calendar | Raptor CRM',
            'active_tab' => 'leaves_calendar',
            'holidays'   => $holidays,
            'optional_holidays' => $optional,
            'leaves'     => $leaves
        ];
        $this->viewWithLayout('leaves/calendar', 'main', $data);
    }

    /** Admin View: Consolidated Leave Balances List (pivoted per employee) */
    public function balances() {
        try {
            $role = $_SESSION['user_role'];
            if (!in_array($role, ['admin', 'hr', 'manager'], true)) {
                $this->redirect('index.php?route=leaves/index');
                return;
            }

            $filters = [
                'search'      => trim($_GET['search'] ?? ''),
                'department'  => trim($_GET['department'] ?? ''),
                'leave_type'  => trim($_GET['leave_type'] ?? ''),
                'leave_year'  => $this->yearFilter(),
                'low_balance' => isset($_GET['low_balance']) ? 1 : 0
            ];

            $pivotedBalances = $this->leaveModel->getAllDetailedLeaveBalances($filters + ['user_ids' => $this->balanceScope()]);

            // Fetch users list for manual adjustment modal
            $db = Database::getInstance()->getConnection();
            $stmtUsers = $db->query("SELECT user_id, name, email FROM users WHERE status = 'active' ORDER BY name ASC");
            $allUsers = $stmtUsers ? $stmtUsers->fetchAll(PDO::FETCH_OBJ) : [];

            // Fetch departments list
            $stmtDepts = $db->query("SELECT DISTINCT TRIM(department) AS dept FROM employees WHERE department IS NOT NULL AND department != '' ORDER BY dept ASC");
            $departments = $stmtDepts ? array_values(array_filter($stmtDepts->fetchAll(PDO::FETCH_COLUMN))) : [];

            $data = [
                'title'            => 'Employee Leave Balances | Raptor CRM',
                'active_tab'       => 'leave_balances',
                'pivoted_balances' => $pivotedBalances ?: [],
                'filters'          => $filters,
                'all_users'        => $allUsers ?: [],
                'departments'      => $departments ?: [],
                'leave_types'      => $this->leaveTypeNames(true, $filters['leave_year']),
                'adjust_types'     => $this->leaveTypeNames(true, (int) date('Y')),
                'success_msg'      => $_SESSION['leaves_success'] ?? '',
                'error_msg'        => $_SESSION['leaves_error'] ?? ''
            ];
            unset($_SESSION['leaves_success'], $_SESSION['leaves_error']);

            $this->viewWithLayout('leaves/balances', 'main', $data);
        } catch (Throwable $e) {
            error_log("Leave balances 500 catch: " . $e->getMessage());
            $data = [
                'title'            => 'Employee Leave Balances | Raptor CRM',
                'active_tab'       => 'leave_balances',
                'pivoted_balances' => [],
                'filters'          => [],
                'all_users'        => [],
                'departments'      => [],
                'leave_types'      => self::LEAVE_TYPES,
                'adjust_types'     => self::LEAVE_TYPES,
                'error_msg'        => 'Unable to load leave balances.'
            ];
            $this->viewWithLayout('leaves/balances', 'main', $data);
        }
    }

    /** Manual Balance Adjustment (Admin / HR only) */
    public function adjustBalance() {
        $role = $_SESSION['user_role'];
        if (!in_array($role, ['admin', 'hr'], true)) {
            $_SESSION['leaves_error'] = 'Unauthorized action.';
            $this->redirect('index.php?route=leaves/balances');
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
                $_SESSION['leaves_error'] = 'Security validation failed (CSRF token mismatch).';
                $this->redirect('index.php?route=leaves/balances');
                return;
            }

            $userId = (int)($_POST['target_user_id'] ?? 0);
            $leaveType = trim($_POST['leave_type_name'] ?? '');
            $txType = trim($_POST['transaction_type'] ?? 'Manual Adjustment');
            $days = (float)($_POST['days'] ?? 0);
            $remarks = trim($_POST['remarks'] ?? '');

            if ($userId <= 0 || empty($leaveType) || $days == 0 || empty($remarks)) {
                $_SESSION['leaves_error'] = 'All fields (target user, leave type, days, and mandatory remarks) are required.';
                $this->redirect('index.php?route=leaves/balances');
                return;
            }

            $adminUserId = (int)$_SESSION['user_id'];
            $error = $this->adjustmentError($userId, $leaveType, $txType, $days);
            if ($error !== null) {
                $_SESSION['leaves_error'] = $error;
                $this->redirect('index.php?route=leaves/balances');
                return;
            }
            if ($this->leaveModel->adjustLeaveBalance($userId, $leaveType, $txType, $days, $adminUserId, $remarks)) {
                $this->audit("Adjusted leave balance for User #{$userId}: {$txType} {$days} days of {$leaveType}", 'employee_leave_balances');
                $this->notificationModel->addNotification($userId, 'Leave balance updated',
                    "Your {$leaveType} balance was changed by " . ($txType === 'Encashment' ? -abs($days) : $days) . " day(s) ({$txType}). Reason: {$remarks}",
                    'leave', 'index.php?route=leaves/index', 'info');
                $_SESSION['leaves_success'] = 'Leave balance adjusted successfully.';
            } else {
                $_SESSION['leaves_error'] = 'Failed to adjust leave balance.';
            }
        }
        $this->redirect('index.php?route=leaves/balances');
    }

    /** Leave year from the request, limited to the years the page offers. */
    private function yearFilter(): int {
        $default = max(2027, (int) date('Y'));
        $year = (int) ($_GET['leave_year'] ?? $default);
        return $year >= 2027 && $year <= (int) date('Y') + 1 ? $year : $default;
    }

    private function adjustmentError(int $userId, string $leaveType, string $txType, float $days): ?string {
        if ($userId === (int) $_SESSION['user_id']) { return 'You cannot adjust your own leave balance.'; }
        // Adjustments always apply to the active policy year (2027+).
        if (!in_array($leaveType, $this->leaveTypeNames(true, max(2027, (int) date('Y'))), true)) { return 'Please choose a valid leave type.'; }
        if (!in_array($txType, ['Manual Adjustment', 'Accrual', 'Carry-Forward', 'Encashment'], true)) { return 'Please choose a valid adjustment type.'; }
        if (abs($days) > 366 || ($days < 0 && in_array($txType, ['Accrual', 'Carry-Forward'], true))) { return 'Enter a valid number of days.'; }
        if ($txType === 'Encashment' && Roster::ready()) {
            $type = (new LeavePolicy())->type($leaveType);
            if (!$type || !$type->encashable) { return "{$leaveType} cannot be encashed."; }
            foreach ($this->leaveModel->getDetailedLeaveBalances($userId) as $b) {
                if ($b->leave_type_name === $leaveType && abs($days) > (float) $b->available_days) {
                    return 'Only ' . (float) $b->available_days . " day(s) of {$leaveType} are available to encash.";
                }
            }
        }
        return null;
    }

    /** Export Leave Balances CSV */
    public function exportBalancesCsv() {
        $role = $_SESSION['user_role'];
        if (!in_array($role, ['admin', 'hr', 'manager'], true)) {
            $this->redirect('index.php?route=leaves/index');
            return;
        }

        $filters = [
            'search'      => trim($_GET['search'] ?? ''),
            'department'  => trim($_GET['department'] ?? ''),
            'leave_type'  => trim($_GET['leave_type'] ?? ''),
            'leave_year'  => $this->yearFilter(),
            'low_balance' => isset($_GET['low_balance']) ? 1 : 0
        ];

        $balances = $this->leaveModel->getAllDetailedLeaveBalances($filters + ['user_ids' => $this->balanceScope()]);
        $typeNames = $this->leaveTypeNames(true, $filters['leave_year']);
        $safe = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=employee_leave_balances_' . $filters['leave_year'] . '.csv');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Employee Code', 'Employee Name', 'Email', 'Department', ...array_map(fn($t) => $t . ' (Avail/Alloc)', $typeNames), 'Total Available Days', 'Leave Year']);

        foreach ($balances as $b) {
            $cells = array_map(function ($t) use ($b) {
                $r = $b->balances[$t] ?? null;
                return $r ? $r->available_days . '/' . $r->allocated_days : '0/0';
            }, $typeNames);
            fputcsv($output, array_map($safe, [$b->emp_code, $b->employee_name, $b->email, $b->department, ...$cells, $b->total_available, $b->leave_year]));
        }

        fclose($output);
        exit();
    }
}
