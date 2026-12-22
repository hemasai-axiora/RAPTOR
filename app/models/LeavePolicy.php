<?php
// Leave types, eligibility, automatic and manual credits, carry-forward and expiry.

require_once APPROOT . '/models/Roster.php';
require_once APPROOT . '/models/Leave.php';
require_once APPROOT . '/models/Notification.php';

class LeavePolicy extends Model {

    public const CREDIT_MODES = [
        'upfront' => 'Full year at the start', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly',
        'half_yearly' => 'Half-yearly', 'annual' => 'Annual', 'manual' => 'Manual only',
    ];
    public const CATEGORIES = ['Full-time', 'Part-time', 'Contract', 'Intern'];

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    // ---------------- Leave types ----------------

    public function types(bool $activeOnly = false): array {
        if (!Roster::ready()) { return []; }
        return $this->run('SELECT * FROM leave_types' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY active DESC, leave_type_id')->fetchAll(PDO::FETCH_OBJ);
    }

    public function type(string $name): ?object {
        foreach ($this->types() as $t) { if ($t->name === $name) { return $t; } }
        return null;
    }

    public function employee(int $userId): ?object {
        return $this->run('SELECT employment_type, COALESCE(date_of_joining, hire_date) AS joined FROM employees WHERE user_id = ?', [$userId])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    /** Category and length-of-service rules. An employee without a profile only meets unrestricted types. */
    public static function eligible(object $type, ?object $employee, string $date): bool {
        $categories = array_filter(array_map('trim', explode(',', (string) $type->applicable_categories)));
        if ($categories && !in_array($employee->employment_type ?? '', $categories, true)) { return false; }
        $joined = $employee->joined ?? null;
        if ($joined && $joined > $date) { return false; }
        if ((int) $type->min_service_months > 0) {
            return $joined && date('Y-m-d', strtotime($joined . ' +' . (int) $type->min_service_months . ' months')) <= $date;
        }
        return true;
    }

    /** Policy checks for a leave request. Returns an error message or null. */
    public function requestError(int $userId, string $typeName, string $from, float $days, float $available): ?string {
        $t = $this->type($typeName);
        if (!$t || !$t->active) { return 'Please choose a valid leave type.'; }
        if (!self::eligible($t, $this->employee($userId), $from)) { return "You are not eligible for {$t->name} yet."; }
        if ($days < (float) $t->min_days) { return "{$t->name} must be at least " . (float) $t->min_days . ' day(s).'; }
        if ((float) $t->max_consecutive_days > 0 && $days > (float) $t->max_consecutive_days) {
            return "{$t->name} cannot exceed " . (float) $t->max_consecutive_days . ' day(s) at a time.';
        }
        if ($t->is_paid && $days > $available) {
            return "Insufficient leave balance for {$t->name}. Available: {$available} day(s), requested: {$days} day(s). You can apply for Loss of Pay instead.";
        }
        return null;
    }

    public function saveType(int $id, array $in): ?string {
        $cur = $id ? $this->run('SELECT * FROM leave_types WHERE leave_type_id = ?', [$id])->fetch(PDO::FETCH_OBJ) : null;
        if ($id && !$cur) { return 'Leave type not found.'; }
        // The name links balances, history and past requests, so it is fixed once created.
        $name = $cur ? $cur->name : trim((string) ($in['name'] ?? ''));
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if ($name === '' || mb_strlen($name) > 50) { return 'Enter a leave name of up to 50 characters.'; }
        if (!preg_match('/^[A-Z]{1,6}$/', $code)) { return 'Enter a leave code of 1 to 6 letters.'; }
        require_once APPROOT . '/models/AttendanceManagement.php';
        if (isset(AttendanceManagement::STATUS_CODES[$code]) && !($cur && $cur->code === $code)) { return "The code {$code} is already used for an attendance status."; }
        if ($this->run('SELECT COUNT(*) FROM leave_types WHERE (name = ? OR code = ?) AND leave_type_id <> ?', [$name, $code, $id])->fetchColumn()) {
            return 'Another leave type already uses this name or code.';
        }
        $num = fn(string $k, float $max) => is_numeric($in[$k] ?? 0) && ($in[$k] ?? 0) >= 0 && ($in[$k] ?? 0) <= $max ? round((float) ($in[$k] ?? 0), 2) : null;
        $v = [];
        foreach (['annual_entitlement' => 366, 'monthly_entitlement' => 31, 'max_accumulation' => 999, 'max_carry_forward' => 366, 'carry_expiry_months' => 12,
                  'min_days' => 366, 'max_consecutive_days' => 366, 'min_service_months' => 240] as $k => $max) {
            $v[$k] = $num($k, $max);
            if ($v[$k] === null) { return 'Check the value for ' . str_replace('_', ' ', $k) . '.'; }
        }
        $mode = (string) ($in['credit_mode'] ?? 'upfront');
        if (!isset(self::CREDIT_MODES[$mode])) { return 'Choose how leave is credited.'; }
        if (!($cur ? $cur->is_paid : !empty($in['is_paid']))) { $mode = 'manual'; } // unpaid leave has no balance to credit
        $day = (int) ($in['credit_day'] ?? 1);
        if ($day < 1 || $day > 28) { return 'Credit day must be between 1 and 28.'; }

        $auto = in_array($mode, ['monthly', 'quarterly', 'half_yearly', 'annual'], true);
        $creditFrom = $cur->credit_from ?? null;
        if ($auto && (!$cur || $cur->credit_mode !== $mode || !$creditFrom)) {
            // This year's full entitlement was already given to types credited up front, and changing
            // frequency mid-year would overlap, so an existing type switches on the next 1 January.
            $creditFrom = $cur && $cur->credit_mode !== 'manual' ? (date('Y') + 1) . '-01-01' : date('Y-m-01');
        }
        $categories = array_values(array_intersect(self::CATEGORIES, (array) ($in['applicable_categories'] ?? [])));
        $values = [$code, mb_substr(trim((string) ($in['description'] ?? '')), 0, 255) ?: null, $cur ? (int) $cur->is_paid : (empty($in['is_paid']) ? 0 : 1),
            $v['annual_entitlement'], $v['monthly_entitlement'], $v['max_accumulation'], empty($in['carry_forward']) ? 0 : 1, $v['max_carry_forward'],
            (int) $v['carry_expiry_months'], max(0.5, $v['min_days']), $v['max_consecutive_days'], (int) $v['min_service_months'],
            $categories && count($categories) < count(self::CATEGORIES) ? implode(',', $categories) : null,
            empty($in['encashable']) ? 0 : 1, $mode, $day, $auto ? $creditFrom : null, empty($in['active']) ? 0 : 1];
        $cols = ['code', 'description', 'is_paid', 'annual_entitlement', 'monthly_entitlement', 'max_accumulation', 'carry_forward', 'max_carry_forward',
            'carry_expiry_months', 'min_days', 'max_consecutive_days', 'min_service_months', 'applicable_categories', 'encashable', 'credit_mode', 'credit_day', 'credit_from', 'active'];
        if ($id) {
            $this->run('UPDATE leave_types SET ' . implode(' = ?, ', $cols) . ' = ? WHERE leave_type_id = ?', [...$values, $id]);
        } else {
            $this->run('INSERT INTO leave_types (name, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')', [$name, ...$values]);
        }
        return null;
    }

    // ---------------- Credits ----------------

    /**
     * Automatic credits due in the current leave year up to $today.
     * @return array<string, array{date: string, days: float}> keyed by a period that is credited only once
     */
    public static function duePeriods(object $type, string $today): array {
        $months = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'annual' => 12][$type->credit_mode] ?? 0;
        if (!$months || !$type->credit_from) { return []; }
        $year = (int) substr($today, 0, 4);
        $annual = (float) $type->annual_entitlement;
        $days = $months === 1 && (float) $type->monthly_entitlement > 0 ? (float) $type->monthly_entitlement : round($annual * $months / 12, 2);
        $out = [];
        for ($m = 1, $n = 1; $m <= 12 && $days > 0; $m += $months, $n++) {
            $date = sprintf('%04d-%02d-%02d', $year, $m, (int) $type->credit_day);
            if ($date > $today || $date < $type->credit_from) { continue; }
            $out[$year . '-' . ['monthly' => 'M', 'quarterly' => 'Q', 'half_yearly' => 'H', 'annual' => 'A'][$type->credit_mode] . $n] = ['date' => $date, 'days' => $days];
        }
        return $out;
    }

    /** Add a once-only ledger row and update the balance. Returns false when the period was already processed. */
    private function post(int $userId, object $type, int $year, string $column, float $days, string $txType, ?string $key, string $remarks, ?int $by): bool {
        $new = $this->run('INSERT IGNORE INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, created_by_user_id, remarks, period_key) VALUES (?,?,?,?,?,?,?)',
            [$userId, $type->name, $txType, abs($days), $by, $remarks, $key])->rowCount() > 0;
        if ($new && $days != 0.0) {
            // $column is one of two literals chosen in this class, never user input.
            $this->run("UPDATE employee_leave_balances SET {$column} = {$column} + ? WHERE user_id = ? AND leave_type_name = ? AND leave_year = ?", [$days, $userId, $type->name, $year]);
        }
        return $new;
    }

    private function balance(int $userId, string $type, int $year): ?object {
        return $this->run('SELECT *, allocated_days + carried_forward_days - consumed_days - pending_days AS available_days
                           FROM employee_leave_balances WHERE user_id = ? AND leave_type_name = ? AND leave_year = ? FOR UPDATE', [$userId, $type, $year])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    /** Days that can still be added before the maximum accumulation is reached. */
    private static function room(object $type, object $balance, float $days): float {
        $max = (float) $type->max_accumulation;
        return $max > 0 ? max(0.0, min($days, round($max - (float) $balance->available_days, 2))) : $days;
    }

    private function staff(): array {
        return $this->run("SELECT u.user_id, e.employment_type, COALESCE(e.date_of_joining, e.hire_date) AS joined FROM users u JOIN roles r ON r.role_id = u.role_id
                           LEFT JOIN employees e ON e.user_id = u.user_id WHERE u.status = 'active' AND LOWER(r.role_name) NOT IN ('admin', 'ceo')")->fetchAll(PDO::FETCH_OBJ);
    }

    private function notify(int $userId, string $title, string $message): void {
        (new Notification())->addNotification($userId, $title, $message, 'leave', 'index.php?route=leaves/index', 'info', 'leave');
    }

    /** Daily job: credit every period that is due and not yet credited. Safe to run repeatedly. */
    public function runCredits(string $today): int {
        $leave = new Leave();
        $count = 0;
        $year = (int) substr($today, 0, 4);
        $staff = $this->staff();
        foreach ($this->types(true) as $t) {
            $due = self::duePeriods($t, $today);
            if (!$due) { continue; }
            foreach ($staff as $e) {
                $uid = (int) $e->user_id;
                $leave->ensureDetailedLeaveBalances($uid, $year);
                foreach ($due as $key => $p) {
                    if (!self::eligible($t, $e, $p['date'])) { continue; }
                    $this->db->beginTransaction();
                    try {
                        $days = self::room($t, $this->balance($uid, $t->name, $year), $p['days']);
                        // A capped credit is still recorded, so it is not granted later when the balance drops.
                        $note = 'Automatic credit ' . $key . ($days < $p['days'] ? ' (limited by maximum accumulation)' : '');
                        $done = $this->post($uid, $t, $year, 'allocated_days', $days, 'Accrual', $key, $note, null);
                        $this->db->commit();
                        if ($done && $days > 0) {
                            $count++;
                            $this->notify($uid, 'Leave credited', "{$days} day(s) of {$t->name} were added to your balance.");
                        }
                    } catch (Throwable $ex) {
                        if ($this->db->inTransaction()) { $this->db->rollBack(); }
                        error_log("Leave credit {$key} failed for user {$uid}: " . $ex->getMessage());
                    }
                }
            }
        }
        return $count;
    }

    /**
     * HR credit to one or more employees.
     * @param int[] $userIds
     * @return array{error: ?string, credited: int, skipped: int}
     */
    public function credit(array $userIds, string $typeName, float $days, string $reason, int $by): array {
        $fail = fn(string $m) => ['error' => $m, 'credited' => 0, 'skipped' => 0];
        $t = $this->type($typeName);
        if (!$t || !$t->active || !$t->is_paid) { return $fail('Choose an active paid leave type.'); }
        if ($days <= 0 || $days > 366 || fmod($days * 2, 1.0) != 0.0) { return $fail('Enter leave days in steps of 0.5.'); }
        if (trim($reason) === '') { return $fail('Enter a reason for the credit.'); }
        if (!$userIds) { return $fail('Select an employee or a team.'); }
        $year = (int) date('Y');
        $leave = new Leave();
        $credited = $skipped = 0;
        $done = [];
        foreach ($userIds as $uid) { $leave->ensureDetailedLeaveBalances((int) $uid, $year); }
        $this->db->beginTransaction();
        try {
            foreach (array_unique(array_map('intval', $userIds)) as $uid) {
                $b = $this->balance($uid, $t->name, $year);
                if (!$b || !self::eligible($t, $this->employee($uid), date('Y-m-d')) || self::room($t, $b, $days) < $days) { $skipped++; continue; }
                $this->post($uid, $t, $year, 'allocated_days', $days, 'Manual Credit', null, trim($reason), $by);
                $done[] = $uid;
                $credited++;
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Manual leave credit failed: ' . $e->getMessage());
            return $fail('The leave could not be credited.');
        }
        foreach ($done as $uid) { $this->notify($uid, 'Leave credited', "{$days} day(s) of {$t->name} were added to your balance. Reason: " . trim($reason)); }
        return ['error' => $credited ? null : 'Nobody was credited: they are not eligible, or it would exceed the maximum accumulation.', 'credited' => $credited, 'skipped' => $skipped];
    }

    /** Move unused days of carry-forward types into the next year. Each employee and type moves once. */
    public function carryForward(int $fromYear, int $by): int {
        $leave = new Leave();
        $to = $fromYear + 1;
        $count = 0;
        $types = array_filter($this->types(true), fn($t) => $t->carry_forward && $t->is_paid && (float) $t->max_carry_forward > 0);
        foreach ($types ? $this->staff() : [] as $e) {
            $uid = (int) $e->user_id;
            $leave->ensureDetailedLeaveBalances($uid, $fromYear);
            $leave->ensureDetailedLeaveBalances($uid, $to);
            foreach ($types as $t) {
                $this->db->beginTransaction();
                try {
                    $old = $this->balance($uid, $t->name, $fromYear);
                    $new = $this->balance($uid, $t->name, $to);
                    $days = $old && $new ? self::room($t, $new, min((float) $t->max_carry_forward, max(0.0, (float) $old->available_days))) : 0.0;
                    $done = $days > 0 && $this->post($uid, $t, $to, 'carried_forward_days', $days, 'Carry-Forward', "CF-{$to}", "Carried forward from {$fromYear}", $by);
                    $this->db->commit();
                    if ($done) {
                        $count++;
                        $this->notify($uid, 'Leave carried forward', "{$days} day(s) of {$t->name} were carried forward to {$to}.");
                    }
                } catch (Throwable $ex) {
                    if ($this->db->inTransaction()) { $this->db->rollBack(); }
                    error_log("Carry forward failed for user {$uid}: " . $ex->getMessage());
                }
            }
        }
        return $count;
    }

    /** Daily job: remove carried-forward days that were not used in time. Carried days count as used first. */
    public function expireCarried(string $today): int {
        $year = (int) substr($today, 0, 4);
        $count = 0;
        foreach ($this->types() as $t) {
            if ((int) $t->carry_expiry_months <= 0 || $today < date('Y-m-d', strtotime("{$year}-01-01 +{$t->carry_expiry_months} months"))) { continue; }
            $rows = $this->run('SELECT user_id FROM employee_leave_balances WHERE leave_type_name = ? AND leave_year = ? AND carried_forward_days > 0', [$t->name, $year])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $uid) {
                $this->db->beginTransaction();
                try {
                    $b = $this->balance((int) $uid, $t->name, $year);
                    $unused = max(0.0, (float) $b->carried_forward_days - (float) $b->consumed_days - (float) $b->pending_days);
                    $done = $unused > 0 && $this->post((int) $uid, $t, $year, 'carried_forward_days', -$unused, 'Expiry', "EX-{$year}", 'Carried-forward leave expired', null);
                    $this->db->commit();
                    if ($done) {
                        $count++;
                        $this->notify((int) $uid, 'Leave expired', "{$unused} carried-forward day(s) of {$t->name} have expired.");
                    }
                } catch (Throwable $ex) {
                    if ($this->db->inTransaction()) { $this->db->rollBack(); }
                    error_log("Leave expiry failed for user {$uid}: " . $ex->getMessage());
                }
            }
        }
        return $count;
    }

    /** Ledger entries, newest first. @param int[]|null $scope */
    public function transactions(?array $scope, ?int $userId = null, ?string $txType = null, int $limit = 200): array {
        if ($scope === []) { return []; }
        $sql = 'SELECT t.*, u.name AS employee_name, b.name AS created_by_name FROM employee_leave_transactions t JOIN users u ON u.user_id = t.user_id
                LEFT JOIN users b ON b.user_id = t.created_by_user_id WHERE 1=1';
        $p = [];
        if ($scope !== null) { $sql .= ' AND t.user_id IN (' . implode(',', array_map('intval', $scope)) . ')'; }
        if ($userId) { $sql .= ' AND t.user_id = ?'; $p[] = $userId; }
        if ($txType) { $sql .= ' AND t.transaction_type = ?'; $p[] = $txType; }
        return $this->run($sql . ' ORDER BY t.id DESC LIMIT ' . (int) $limit, $p)->fetchAll(PDO::FETCH_OBJ);
    }
}
