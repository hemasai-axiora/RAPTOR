<?php
/**
 * Leave Model — Handles leaves logic, approvals, and holiday calendar.
 */
require_once APPROOT . '/models/Roster.php';

class Leave extends Model {

    public function getLeaveBalances(int $userId) {
        try {
            $this->query('SELECT * FROM leave_balances WHERE user_id = :uid');
            $this->bind(':uid', $userId);
            $res = $this->single();
            return $res ?: (object)['sick_leave' => 12.00, 'casual_leave' => 12.00, 'earned_leave' => 15.00];
        } catch (Throwable $e) {
            error_log("getLeaveBalances error: " . $e->getMessage());
            return (object)['sick_leave' => 12.00, 'casual_leave' => 12.00, 'earned_leave' => 15.00];
        }
    }

    public function ensureLeaveBalanceExists(int $userId) {
        try {
            $bal = $this->getLeaveBalances($userId);
            if (!$bal || !isset($bal->sick_leave)) {
                $this->query('INSERT IGNORE INTO leave_balances (user_id, sick_leave, casual_leave, earned_leave) VALUES (:uid, 12.00, 12.00, 15.00)');
                $this->bind(':uid', $userId);
                $this->execute();
            }
        } catch (Throwable $e) {
            error_log("ensureLeaveBalanceExists error: " . $e->getMessage());
        }
    }

    public function getLeaveRequests(int $userId): array {
        try {
            $this->query('SELECT * FROM leave_requests WHERE user_id = :uid ORDER BY created_at DESC');
            $this->bind(':uid', $userId);
            return $this->resultSet() ?: [];
        } catch (Throwable $e) {
            error_log("getLeaveRequests error: " . $e->getMessage());
            return [];
        }
    }

    public function getLeaveRequestById(int $id) {
        $this->query('SELECT lr.*, u.name AS employee_name, u.email AS employee_email,
                             e.department, e.job_title, e.reporting_manager_id
                      FROM leave_requests lr
                      JOIN users u ON lr.user_id = u.user_id
                      LEFT JOIN employees e ON u.user_id = e.user_id
                      WHERE lr.leave_request_id = :id');
        $this->bind(':id', $id);
        return $this->single();
    }

    public function getLeaveRequestsForApprover(int $userId, string $role): array {
        if (in_array($role, ['admin', 'ceo', 'employer', 'hr'], true)) {
            // Approvers never see (or act on) their own requests.
            $this->query('SELECT lr.*, u.name AS employee_name, e.department, e.job_title
                          FROM leave_requests lr
                          JOIN users u ON lr.user_id = u.user_id
                          LEFT JOIN employees e ON u.user_id = e.user_id
                          WHERE lr.status IN (\'pending_manager\', \'pending_hr\')
                            AND lr.user_id <> :uid
                          ORDER BY lr.created_at DESC');
            $this->bind(':uid', $userId);
            return $this->resultSet() ?: [];
        }

        // Manager / Team Leader
        $this->query('SELECT lr.*, u.name AS employee_name, e.department, e.job_title
                      FROM leave_requests lr
                      JOIN users u ON lr.user_id = u.user_id
                      JOIN employees e ON u.user_id = e.user_id
                      WHERE e.reporting_manager_id = :uid
                        AND lr.status = \'pending_manager\'
                      ORDER BY lr.created_at DESC');
        $this->bind(':uid', $userId);
        return $this->resultSet() ?: [];
    }

    public function applyLeave(array $data): bool {
        $userId = (int) ($data['user_id'] ?? 0);
        $status = 'pending_manager';

        try {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT r.role_name, e.reporting_manager_id 
                                  FROM users u 
                                  JOIN roles r ON u.role_id = r.role_id 
                                  LEFT JOIN employees e ON u.user_id = e.user_id 
                                  WHERE u.user_id = :uid LIMIT 1");
            $stmt->execute([':uid' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_OBJ);

            if ($row) {
                if (in_array($row->role_name, ['manager', 'team_leader', 'hr', 'finance', 'analyst', 'ceo', 'admin'], true) || empty($row->reporting_manager_id)) {
                    $status = 'pending_hr';
                }
            }
        } catch (Throwable $e) {
            // fallback
        }

        $emergency = !empty($data['is_emergency']); // only ever set once migration 0110 has added the column
        $this->query('INSERT INTO leave_requests (user_id, leave_type, from_date, to_date, half_day, reason, supporting_document, status' . ($emergency ? ', is_emergency' : '') . ')
                      VALUES (:uid, :type, :from, :to, :hd, :reason, :doc, :status' . ($emergency ? ', 1' : '') . ')');
        $this->bind(':uid', $data['user_id']);
        $this->bind(':type', $data['leave_type']);
        $this->bind(':from', $data['from_date']);
        $this->bind(':to', $data['to_date']);
        $this->bind(':hd', $data['half_day']);
        $this->bind(':reason', $data['reason']);
        $this->bind(':doc', $data['supporting_document'] ?: null);
        $this->bind(':status', $status);
        return $this->execute();
    }

    public function cancelLeaveRequest(int $id, int $userId): bool {
        $this->query('UPDATE leave_requests SET status = \'cancelled\'
                      WHERE leave_request_id = :id AND user_id = :uid AND status IN (\'pending_manager\', \'pending_hr\')');
        $this->bind(':id', $id);
        $this->bind(':uid', $userId);
        $this->execute();
        return $this->rowCount() > 0;
    }

    public function getLeaveApprovals(int $requestId): array {
        $this->query('SELECT la.*, u.name AS approver_name
                      FROM leave_approvals la
                      JOIN users u ON la.approver_id = u.user_id
                      WHERE la.leave_request_id = :rid
                      ORDER BY la.created_at ASC');
        $this->bind(':rid', $requestId);
        return $this->resultSet() ?: [];
    }

    public function addLeaveApproval(int $requestId, int $approverId, string $stage, string $status, string $comments, ?string $ip): bool {
        $this->query('INSERT INTO leave_approvals (leave_request_id, approver_id, stage, status, comments, ip_address)
                      VALUES (:rid, :aid, :stage, :status, :comments, :ip)');
        $this->bind(':rid', $requestId);
        $this->bind(':aid', $approverId);
        $this->bind(':stage', $stage);
        $this->bind(':status', $status);
        $this->bind(':comments', $comments);
        $this->bind(':ip', $ip);
        return $this->execute();
    }

    public function updateLeaveRequestStatus(int $requestId, string $status): bool {
        $this->query('UPDATE leave_requests SET status = :status WHERE leave_request_id = :rid');
        $this->bind(':status', $status);
        $this->bind(':rid', $requestId);
        return $this->execute();
    }

    public function deductLeaveBalance(int $userId, string $leaveType, float $days): bool {
        $column = match($leaveType) {
            // Fixed whitelist: column names below are never user-supplied.
            'Sick Leave'   => 'sick_leave',
            'Casual Leave' => 'casual_leave',
            'Earned Leave' => 'earned_leave',
            default        => null
        };

        if ($column) {
            $this->query("UPDATE leave_balances SET {$column} = GREATEST(0, {$column} - :days) WHERE user_id = :uid");
            $this->bind(':days', $days);
            $this->bind(':uid', $userId);
            $this->execute();
        }
        return true;
    }

    /** Years worth showing to employees: 2027 onwards (and next year once December starts). @return int[] */
    public static function holidayYears(?string $today = null): array {
        $today = $today ?? date('Y-m-d');
        $year = (int) substr($today, 0, 4);
        if ($year < 2027) { return [2027]; }
        return substr($today, 5, 2) === '12' ? [$year, $year + 1] : [$year];
    }

    /** Fixed company holidays. @param int[]|null $years null = every year */
    public function getHolidays(?array $years = null): array {
        try {
            $this->query('SELECT * FROM holidays ORDER BY holiday_date ASC');
            $res = $this->resultSet() ?: [];
            if (!empty($res)) {
                return $years === null ? $res : array_values(array_filter($res, fn($h) => in_array((int) substr($h->holiday_date, 0, 4), $years, true)));
            }
        } catch (\Throwable $e) {}

        // Fallback to statutory calendar from LeaveService
        $year = (int)date('Y');
        $statutory = class_exists('LeaveService') ? LeaveService::getStatutoryHolidays($year) : [];
        $fallback = [];
        foreach ($statutory as $date => $name) {
            $fallback[] = (object)[
                'holiday_date' => $date,
                'holiday_name' => $name,
                'type' => 'statutory'
            ];
        }
        return $fallback;
    }

    /**
     * Company holidays from the `holidays` table as ['Y-m-d' => name].
     * Empty when the table is empty/unavailable (callers then fall back to the statutory list).
     */
    public function getHolidayMap(): array {
        try {
            $this->query('SELECT holiday_date, holiday_name FROM holidays');
            $map = [];
            foreach ($this->resultSet() ?: [] as $h) {
                $map[$h->holiday_date] = $h->holiday_name;
            }
            return $map;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Working days placed on hold when the request was submitted (sum of its 'Pending Hold' ledger rows).
     * Returns null for legacy requests that have no hold row.
     */
    public function getHeldDays(int $requestId): ?float {
        $this->query('SELECT COUNT(*) AS n, COALESCE(SUM(days), 0) AS total
                      FROM employee_leave_transactions
                      WHERE reference_leave_request_id = :rid AND transaction_type = \'Pending Hold\'');
        $this->bind(':rid', $requestId);
        $row = $this->single();
        return ($row && (int) $row->n > 0) ? (float) $row->total : null;
    }

    /**
     * Available days per leave type from the detailed ledger (the same numbers the dashboard shows),
     * shaped for LeaveService::checkLeaveBalance().
     */
    public function getAvailableBalances(int $userId, ?int $year = null): object {
        $map = ['Sick Leave' => 'sick_leave', 'Casual Leave' => 'casual_leave', 'Earned Leave' => 'earned_leave', 'Comp-Off' => 'comp_off'];
        $out = (object) ['sick_leave' => 0.0, 'casual_leave' => 0.0, 'earned_leave' => 0.0, 'comp_off' => 0.0];
        foreach ($this->getDetailedLeaveBalances($userId, $year) as $b) {
            if (isset($map[$b->leave_type_name])) {
                $out->{$map[$b->leave_type_name]} = max(0.0, (float) $b->available_days);
            }
        }
        return $out;
    }

    public function getApprovedLeavesForCalendar(): array {
        $this->query('SELECT lr.*, u.name AS employee_name
                      FROM leave_requests lr
                      JOIN users u ON lr.user_id = u.user_id
                      WHERE lr.status = \'approved\'');
        return $this->resultSet() ?: [];
    }

    /** Leave year a request is charged to: the year it starts in. */
    private function requestYear(int $requestId): int {
        $this->query('SELECT YEAR(from_date) AS y FROM leave_requests WHERE leave_request_id = :rid');
        $this->bind(':rid', $requestId);
        $row = $this->single();
        return $row && $row->y ? (int) $row->y : (int) date('Y');
    }

    /**
     * Starting balance per active paid leave type, from the leave policy (built-in quotas before migration 0109).
     * @return array<string, array{days: float, months: ?int, type: ?object}> months is set when dated policy rules apply
     */
    private function startingQuotas(int $userId, int $year): array {
        if (!Roster::ready()) {
            return array_map(fn($d) => ['days' => $d, 'months' => null, 'type' => null], ['Casual Leave' => 12.00, 'Sick Leave' => 10.00, 'Earned Leave' => 15.00, 'Comp-Off' => 6.00]);
        }
        require_once APPROOT . '/models/LeavePolicy.php';
        $policy = new LeavePolicy();
        $employee = $policy->employee($userId);
        $quotas = [];
        foreach ($policy->types(true) as $t) {
            if (!$t->is_paid || (!LeavePolicy::availableOn($t, "{$year}-01-01") && !LeavePolicy::availableOn($t, "{$year}-12-31"))) { continue; }
            // Eligibility is judged at year end, so someone who qualifies during the year gets the allocation.
            $upfront = $t->credit_mode === 'upfront' || ($t->credit_from && $t->credit_from > "{$year}-12-31" && $t->annual_entitlement > 0);
            $months = LeavePolicy::quotaMonths($t, $employee, $year);
            $quotas[$t->name] = ['days' => $upfront ? LeavePolicy::quota($t, $months, $year) : 0.0, 'type' => $t,
                'months' => $upfront && LeavePolicy::governs($t, "{$year}-12-31") ? $months : null];
        }
        return $quotas;
    }

    /** Ensure user has detailed leave balance rows for given year */
    public function ensureDetailedLeaveBalances(int $userId, ?int $year = null) {
        $year = $year ?? (int) date('Y');
        $this->query('SELECT * FROM employee_leave_balances WHERE user_id = :uid AND leave_year = :yr');
        $this->bind(':uid', $userId);
        $this->bind(':yr', $year);
        $existing = [];
        foreach ($this->resultSet() ?: [] as $r) { $existing[$r->leave_type_name] = $r; }

        foreach ($this->startingQuotas($userId, $year) as $t => ['days' => $q, 'months' => $months, 'type' => $type]) {
            if (isset($existing[$t])) {
                $was = $existing[$t]->service_months ?? null;
                if ($months !== null && $was !== null && (int) $was !== $months && $year >= (int) date('Y')) {
                    $this->resizeAllocation($userId, $type, $year, (int) $was, $months);
                }
                continue;
            }
            $this->query('INSERT INTO employee_leave_balances (user_id, leave_type_name, leave_year, allocated_days) VALUES (:uid, :type, :yr, :q)');
            $this->bind(':uid', $userId);
            $this->bind(':type', $t);
            $this->bind(':yr', $year);
            $this->bind(':q', $q);
            $this->execute();
            if ($months !== null) {
                $this->query('UPDATE employee_leave_balances SET service_months = :m WHERE user_id = :uid AND leave_type_name = :type AND leave_year = :yr');
                $this->bind(':m', $months);
                $this->bind(':uid', $userId);
                $this->bind(':type', $t);
                $this->bind(':yr', $year);
                $this->execute();
            }

            if ($q <= 0) { continue; }
            $this->query('INSERT IGNORE INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, period_key, remarks) VALUES (:uid, :type, \'Accrual\', :q, :pk, \'Annual policy quota initialization\')');
            $this->bind(':uid', $userId);
            $this->bind(':type', $t);
            $this->bind(':q', $q);
            $this->bind(':pk', $year . '-INIT');
            $this->execute();
        }
    }

    /** The joining date or employment type changed after the leave was given: settle the difference once. */
    private function resizeAllocation(int $userId, object $type, int $year, int $was, int $months): void {
        $diff = LeavePolicy::quota($type, $months, $year) - LeavePolicy::quota($type, $was, $year);
        $this->query('UPDATE employee_leave_balances SET allocated_days = GREATEST(0, allocated_days + :diff), service_months = :new
                      WHERE user_id = :uid AND leave_type_name = :type AND leave_year = :yr AND service_months = :was');
        foreach ([':diff' => $diff, ':new' => $months, ':uid' => $userId, ':type' => $type->name, ':yr' => $year, ':was' => $was] as $k => $v) { $this->bind($k, $v); }
        $this->execute();
        if ($this->rowCount() === 0 || $diff == 0.0) { return; }
        $this->query("INSERT INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, remarks) VALUES (:uid, :type, 'Manual Adjustment', :days, :rem)");
        foreach ([':uid' => $userId, ':type' => $type->name, ':days' => $diff, ':rem' => "Recalculated for {$months} month(s) of service in {$year}"] as $k => $v) { $this->bind($k, $v); }
        $this->execute();
    }

    /** Fetch detailed leave balances for a specific user and year */
    public function getDetailedLeaveBalances(int $userId, ?int $year = null): array {
        $year = $year ?? (int) date('Y');
        $this->ensureDetailedLeaveBalances($userId, $year);
        $this->query('SELECT *, (allocated_days + carried_forward_days - consumed_days - pending_days) AS available_days 
                      FROM employee_leave_balances 
                      WHERE user_id = :uid AND leave_year = :yr 
                      ORDER BY leave_type_name ASC');
        $this->bind(':uid', $userId);
        $this->bind(':yr', $year);
        return $this->resultSet() ?: [];
    }

    /** Record pending hold transaction on leave request submission */
    public function holdPendingLeave(int $userId, string $leaveType, float $days, int $requestId): bool {
        $year = $this->requestYear($requestId);
        $this->ensureDetailedLeaveBalances($userId, $year);
        $this->query('UPDATE employee_leave_balances 
                      SET pending_days = pending_days + :days 
                      WHERE user_id = :uid AND leave_type_name = :type AND leave_year = :yr');
        $this->bind(':yr', $year);
        $this->bind(':days', $days);
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->execute();

        $this->query('INSERT INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, reference_leave_request_id, remarks)
                      VALUES (:uid, :type, \'Pending Hold\', :days, :rid, \'Pending leave request submitted\')');
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->bind(':days', $days);
        $this->bind(':rid', $requestId);
        return $this->execute();
    }

    /** Approve pending hold -> convert to Consumption */
    public function approveLeaveBalanceHold(int $userId, string $leaveType, float $days, int $requestId, int $approverId): bool {
        $year = $this->requestYear($requestId);
        $this->query('UPDATE employee_leave_balances 
                      SET pending_days = GREATEST(0, pending_days - :days),
                          consumed_days = consumed_days + :days2 
                      WHERE user_id = :uid AND leave_type_name = :type AND leave_year = :yr');
        $this->bind(':yr', $year);
        $this->bind(':days', $days);
        $this->bind(':days2', $days);
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->execute();

        $this->query('INSERT INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, reference_leave_request_id, created_by_user_id, remarks)
                      VALUES (:uid, :type, \'Consumption\', :days, :rid, :aid, \'Leave request approved\')');
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->bind(':days', $days);
        $this->bind(':rid', $requestId);
        $this->bind(':aid', $approverId);
        return $this->execute();
    }

    /** Release pending hold on rejection or cancellation */
    public function releasePendingLeaveHold(int $userId, string $leaveType, float $days, int $requestId): bool {
        $year = $this->requestYear($requestId);
        $this->query('UPDATE employee_leave_balances 
                      SET pending_days = GREATEST(0, pending_days - :days) 
                      WHERE user_id = :uid AND leave_type_name = :type AND leave_year = :yr');
        $this->bind(':yr', $year);
        $this->bind(':days', $days);
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->execute();

        $this->query('INSERT INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, reference_leave_request_id, remarks)
                      VALUES (:uid, :type, \'Pending Release\', :days, :rid, \'Pending leave request rejected or cancelled\')');
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->bind(':days', $days);
        $this->bind(':rid', $requestId);
        return $this->execute();
    }

    /** Admin Manual Adjustment */
    public function adjustLeaveBalance(int $userId, string $leaveType, string $txType, float $days, int $adminUserId, string $remarks): bool {
        $year = (int) date('Y');
        $this->ensureDetailedLeaveBalances($userId, $year);
        if ($txType === 'Encashment') {
            $days = -abs($days); // encashing leave always reduces the balance
        }
        
        if (in_array($txType, ['Accrual', 'Carry-Forward'], true)) {
            $col = ($txType === 'Carry-Forward') ? 'carried_forward_days' : 'allocated_days';
            $this->query("UPDATE employee_leave_balances SET {$col} = {$col} + :days WHERE user_id = :uid AND leave_type_name = :type AND leave_year = :yr");
        } else {
            $this->query("UPDATE employee_leave_balances SET allocated_days = GREATEST(0, allocated_days + :days) WHERE user_id = :uid AND leave_type_name = :type AND leave_year = :yr");
        }
        $this->bind(':yr', $year);
        $this->bind(':days', $days);
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->execute();

        $this->query('INSERT INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, created_by_user_id, remarks)
                      VALUES (:uid, :type, :txtype, :days, :aid, :rem)');
        $this->bind(':uid', $userId);
        $this->bind(':type', $leaveType);
        $this->bind(':txtype', $txType);
        $this->bind(':days', $days);
        $this->bind(':aid', $adminUserId);
        $this->bind(':rem', $remarks);
        return $this->execute();
    }

    /** Get transaction history for employee */
    public function getLeaveTransactions(int $userId, int $limit = 25): array {
        $this->query('SELECT tx.*, u.name AS created_by_name 
                      FROM employee_leave_transactions tx
                      LEFT JOIN users u ON tx.created_by_user_id = u.user_id
                      WHERE tx.user_id = :uid 
                      ORDER BY tx.created_at DESC LIMIT :lim');
        $this->bind(':uid', $userId);
        $this->bind(':lim', $limit);
        return $this->resultSet() ?: [];
    }

    /** Fetch all detailed leave balances pivoted by user */
    public function getAllDetailedLeaveBalances(array $filters = []): array {
        $year = (int)($filters['leave_year'] ?? date('Y'));
        
        // Ensure all active users have detailed leave balance records initialized
        try {
            $this->query("SELECT user_id FROM users WHERE status = 'active'");
            $activeUsers = $this->resultSet() ?: [];
            foreach ($activeUsers as $au) {
                $this->ensureDetailedLeaveBalances((int)$au->user_id, $year);
            }
        } catch (Throwable $e) {
            error_log("ensureDetailedLeaveBalances error: " . $e->getMessage());
        }

        try {
            $sql = "SELECT u.user_id, u.name AS employee_name, u.email, 
                           COALESCE(e.department, 'General') AS department,
                           COALESCE(NULLIF(e.employee_code, ''), CONCAT('EMP-', u.user_id)) AS emp_code,
                           b.leave_type_name, 
                           COALESCE(b.allocated_days, 0) AS allocated_days, 
                           COALESCE(b.carried_forward_days, 0) AS carried_forward_days, 
                           COALESCE(b.consumed_days, 0) AS consumed_days, 
                           COALESCE(b.pending_days, 0) AS pending_days,
                           COALESCE(b.allocated_days + b.carried_forward_days - b.consumed_days - b.pending_days, 0) AS available_days
                    FROM users u
                    LEFT JOIN employees e ON u.user_id = e.user_id
                    LEFT JOIN employee_leave_balances b ON u.user_id = b.user_id AND b.leave_year = :yr
                    WHERE u.status = 'active'";
            
            $params = [':yr' => $year];

            if (isset($filters['user_ids']) && is_array($filters['user_ids'])) {
                $sql .= ' AND u.user_id IN (' . (implode(',', array_map('intval', $filters['user_ids'])) ?: '0') . ')';
            }

            if (!empty($filters['search'])) {
                $sql .= " AND (u.name LIKE :s1 OR u.email LIKE :s2 OR e.department LIKE :s3 OR e.employee_code LIKE :s4)";
                foreach ([':s1', ':s2', ':s3', ':s4'] as $k) { $params[$k] = '%' . $filters['search'] . '%'; }
            }

            if (!empty($filters['department'])) {
                $sql .= " AND LOWER(TRIM(e.department)) = LOWER(TRIM(:dept))";
                $params[':dept'] = $filters['department'];
            }

            if (!empty($filters['leave_type'])) {
                $sql .= " AND b.leave_type_name = :ltype";
                $params[':ltype'] = $filters['leave_type'];
            }

            $sql .= " ORDER BY u.name ASC, b.leave_type_name ASC";

            $this->query($sql);
            foreach ($params as $k => $v) {
                $this->bind($k, $v);
            }
            $rows = $this->resultSet() ?: [];

            // Pivot by user
            $pivoted = [];
            foreach ($rows as $r) {
                $uid = $r->user_id;
                if (!isset($pivoted[$uid])) {
                    $pivoted[$uid] = (object)[
                        'user_id' => $r->user_id,
                        'employee_name' => $r->employee_name,
                        'email' => $r->email,
                        'department' => $r->department ?: 'General',
                        'emp_code' => $r->emp_code ?: ('EMP-' . $r->user_id),
                        'leave_year' => $year,
                        'balances' => [],
                        'total_available' => 0.0,
                        'is_low_balance' => false
                    ];
                }
                if (!empty($r->leave_type_name)) {
                    $avail = (float)$r->available_days;
                    $pivoted[$uid]->balances[$r->leave_type_name] = $r;
                    $pivoted[$uid]->total_available += $avail;
                    if ($avail < 3.00) {
                        $pivoted[$uid]->is_low_balance = true;
                    }
                }
            }

            if (!empty($filters['low_balance'])) {
                $pivoted = array_filter($pivoted, fn($item) => $item->is_low_balance);
            }

            return array_values($pivoted);
        } catch (Throwable $e) {
            error_log("getAllDetailedLeaveBalances error: " . $e->getMessage());
            return [];
        }
    }
}
