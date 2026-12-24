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
        $probation = self::rulesReady() ? ', probation_end_date' : '';
        return $this->run("SELECT employment_type, COALESCE(date_of_joining, hire_date) AS joined{$probation} FROM employees WHERE user_id = ?", [$userId])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    // ---------------- Dated policy rules (Holiday and Leave Policy 2027) ----------------

    private static ?bool $rulesReady = null;

    /** False until migration 0110 has run; callers then keep the earlier behaviour. */
    public static function rulesReady(): bool {
        if (self::$rulesReady === null) {
            try {
                Database::getInstance()->getConnection()->query('SELECT 1 FROM optional_holidays LIMIT 1');
                self::$rulesReady = Roster::ready();
            } catch (Throwable $e) {
                self::$rulesReady = false;
            }
        }
        return self::$rulesReady;
    }

    /** True when the type's current rules apply on this date. Types without a start date have no dated rules. */
    public static function governs(object $type, string $date): bool {
        return !empty($type->policy_from) && $date >= $type->policy_from;
    }

    /** Can leave of this type be taken on this date? */
    public static function availableOn(object $type, string $date): bool {
        if (!empty($type->policy_to) && $date > $type->policy_to) { return false; }
        return empty($type->policy_from) || $date >= $type->policy_from || ($type->prior_entitlement ?? null) !== null;
    }

    /** Months of service that count in a leave year; the joining month counts in full. */
    public static function serviceMonths(?object $employee, int $year): int {
        $joined = $employee->joined ?? null;
        if (!$joined || (int) substr($joined, 0, 4) < $year) { return 12; }
        return (int) substr($joined, 0, 4) > $year ? 0 : 13 - (int) substr($joined, 5, 2);
    }

    /** Service months behind an allocation; 0 when the employee is not eligible for the type. */
    public static function quotaMonths(object $type, ?object $employee, int $year): int {
        return self::eligible($type, $employee, "{$year}-12-31") ? self::serviceMonths($employee, $year) : 0;
    }

    /** Days for a leave year, in half-day steps when given in proportion to service. */
    public static function quota(object $type, int $months, int $year): float {
        if ($months <= 0) { return 0.0; }
        if (!empty($type->policy_from) && !self::governs($type, "{$year}-12-31")) { return (float) ($type->prior_entitlement ?? 0); }
        $annual = (float) $type->annual_entitlement;
        return empty($type->prorate) ? $annual : round($annual * $months / 12 * 2) / 2;
    }

    /** Last day of probation, or null when it cannot be worked out. */
    public static function probationEnd(?object $employee, int $defaultMonths): ?string {
        if (!empty($employee->probation_end_date)) { return $employee->probation_end_date; }
        if (empty($employee->joined) || $defaultMonths <= 0) { return null; }
        $joined = new DateTimeImmutable($employee->joined);
        $month = $joined->modify('first day of this month')->modify("+{$defaultMonths} months");
        // 30 November + 3 months is 28 February, not 2 March.
        $day = min((int) $joined->format('j'), (int) $month->format('t'));
        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day)->modify('-1 day')->format('Y-m-d');
    }

    public function probationMonths(): int {
        $v = $this->run("SELECT setting_value FROM settings WHERE setting_key = 'leave.probation_months'")->fetchColumn();
        return $v === false ? 3 : max(0, (int) $v);
    }

    private function probationError(object $t, int $userId, string $date): ?string {
        if (empty($t->after_probation) || !self::governs($t, $date)) { return null; }
        $end = self::probationEnd($this->employee($userId), $this->probationMonths());
        return $end && $date <= $end ? "{$t->name} is not available during probation, which ends on " . date('d M Y', strtotime($end)) . '.' : null;
    }

    /**
     * Timing and document rules for a request.
     * @param array{from: string, to: string, emergency: bool, document: bool, consecutive: int, optional_dates: string[]} $r
     */
    public static function timingError(object $t, array $r, string $today): ?string {
        $rules = self::governs($t, $r['from']);
        $earliest = date('Y-m-d', strtotime($today . ' -' . ($rules ? (int) $t->backdate_days : 0) . ' days'));
        if ($r['from'] < $earliest) {
            return $earliest === $today ? 'Leave application From Date must be present or future date.'
                : "{$t->name} can be applied for up to " . (int) $t->backdate_days . ' days after it starts.';
        }
        if (substr($r['from'], 0, 4) !== substr($r['to'], 0, 4)) { return 'Leave balances are yearly. Please send one request for each year.'; }
        if (!$rules) { return null; }
        if ($t->optional_holiday && !in_array($r['from'], $r['optional_dates'], true)) { return 'Choose a date from the optional holiday list.'; }
        $notice = (int) $t->notice_days;
        if ($notice > 0 && $r['from'] < date('Y-m-d', strtotime("{$today} +{$notice} days")) && !($t->emergency_allowed && $r['emergency'])) {
            return "{$t->name} must be requested at least {$notice} days in advance." . ($t->emergency_allowed ? ' For an emergency, tick "This is an emergency".' : '');
        }
        $limit = (int) $t->certificate_after_days;
        if ($limit > 0 && $r['consecutive'] > $limit && !$r['document']) {
            return "A medical certificate is required for more than {$limit} consecutive days of {$t->name}. Please attach it.";
        }
        return null;
    }

    /**
     * Longest unbroken run of leave containing a new request. Days off in between do not break the run.
     * @param array<string, bool> $workingDays date => working day, covering the request and its surroundings
     * @param array<string, bool> $taken       dates already on this leave
     */
    public static function consecutiveDays(array $workingDays, array $taken, string $from, string $to): int {
        $run = 0;
        $hasNew = false;
        foreach ($workingDays as $d => $working) {
            if (!$working) { continue; }
            $new = $d >= $from && $d <= $to;
            if ($new || isset($taken[$d])) { $run++; $hasNew = $hasNew || $new; continue; }
            if ($hasNew) { return $run; }
            $run = 0;
        }
        return $hasNew ? $run : 0;
    }

    /** Every date, notice, document and overlap rule for a new request. Balance and eligibility are in requestError(). */
    public function applyError(int $userId, string $typeName, string $from, string $to, bool $half, bool $emergency, bool $document, ?string $today = null): ?string {
        $t = $this->type($typeName);
        if (!$t || !$t->active) { return 'Please choose a valid leave type.'; }
        $consecutive = 0;
        if ((int) $t->certificate_after_days > 0 && self::governs($t, $from) && substr($from, 0, 4) === substr($to, 0, 4)) {
            $start = date('Y-m-d', strtotime($from . ' -30 days'));
            $end = date('Y-m-d', strtotime($to . ' +30 days'));
            $taken = [];
            foreach ($this->run("SELECT from_date, to_date FROM leave_requests WHERE user_id = ? AND leave_type = ? AND status IN ('pending_manager', 'pending_hr', 'approved')
                                 AND from_date <= ? AND to_date >= ?", [$userId, $t->name, $end, $start])->fetchAll(PDO::FETCH_OBJ) as $l) {
                for ($d = $l->from_date; $d <= $l->to_date; $d = date('Y-m-d', strtotime($d . ' +1 day'))) { $taken[$d] = true; }
            }
            $consecutive = self::consecutiveDays((new Roster())->map([$userId], $start, $end)->workingDays($userId, $start, $end), $taken, $from, $to);
        }
        $today = $today ?? date('Y-m-d');
        $error = self::timingError($t, ['from' => $from, 'to' => $to, 'emergency' => $emergency, 'document' => $document, 'consecutive' => $consecutive,
            'optional_dates' => $t->optional_holiday ? array_keys($this->optionalDates((int) substr($from, 0, 4))) : []], $today);
        if ($error) { return $error; }

        // Two separate half days may share a date; anything else would charge the same day twice.
        $overlaps = $this->run("SELECT half_day FROM leave_requests WHERE user_id = ? AND status IN ('pending_manager', 'pending_hr', 'approved') AND from_date <= ? AND to_date >= ?",
            [$userId, $to, $from])->fetchAll(PDO::FETCH_COLUMN);
        if ($overlaps && !($half && count($overlaps) === 1 && (int) $overlaps[0] === 1)) { return 'You already have a leave request for these dates.'; }
        if ($this->run("SELECT COUNT(*) FROM attendance WHERE user_id = ? AND work_date BETWEEN ? AND ?
                        AND ((is_manual = 1 AND status = 'leave') OR (login_at IS NOT NULL AND work_date < ? AND ? = 0))", [$userId, $from, $to, $today, (int) $half])->fetchColumn()) {
            return 'Attendance or leave is already recorded for one of these days. Please ask HR to correct it.';
        }
        if ($from < $today && $this->run("SELECT COUNT(*) FROM payroll_runs WHERE month_year BETWEEN ? AND ? AND status IN ('approved', 'locked', 'released')",
            [substr($from, 0, 7), substr($to, 0, 7)])->fetchColumn()) {
            return 'Payroll for this month is already approved. Please ask HR.';
        }
        return null;
    }

    /** Checks for leave that HR marks directly in the muster. HR may skip the notice period, but nothing else. */
    public function musterError(int $userId, string $typeName, string $date): ?string {
        $t = self::rulesReady() ? $this->type($typeName) : null;
        if (!$t) { return null; }
        if (!self::availableOn($t, $date)) { return "{$t->name} is not available on " . date('d M Y', strtotime($date)) . '.'; }
        if ($t->optional_holiday && !isset($this->optionalDates((int) substr($date, 0, 4))[$date])) { return 'This date is not on the optional holiday list.'; }
        return $this->probationError($t, $userId, $date);
    }

    /**
     * Leave types that late and early deductions may use in a month. Paid Leave takes the place of types that
     * have ended; optional holidays and leave blocked by probation are never used.
     * @return string[]
     */
    public function deductionOrder(array $order, int $userId, string $month): array {
        if (!self::rulesReady()) { return $order; }
        $last = date('Y-m-t', strtotime($month . '-01'));
        $out = [];
        foreach ($order as $name) {
            $t = $this->type($name);
            if ($t && !self::availableOn($t, $last)) { $t = $this->type('Paid Leave'); }
            if ($t && self::availableOn($t, $last) && !$t->optional_holiday && !$this->probationError($t, $userId, $last)) { $out[] = $t->name; }
        }
        return array_values(array_unique($out));
    }

    // ---------------- Optional holidays ----------------

    /** @return array<string, object> date => row. A date that became a fixed holiday is no longer a choice. */
    public function optionalDates(int $year): array {
        if (!self::rulesReady()) { return []; }
        $out = [];
        foreach ($this->run('SELECT * FROM optional_holidays WHERE YEAR(holiday_date) = ? AND holiday_date NOT IN (SELECT holiday_date FROM holidays) ORDER BY holiday_date', [$year])->fetchAll(PDO::FETCH_OBJ) as $r) {
            $out[$r->holiday_date] = $r;
        }
        return $out;
    }

    public function saveOptionalHoliday(string $name, string $date, bool $tentative): ?string {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return 'Enter a holiday name and a valid date.'; }
        if ($this->run('SELECT COUNT(*) FROM holidays WHERE holiday_date = ?', [$date])->fetchColumn()) { return 'This date is already a fixed holiday.'; }
        $this->run('INSERT INTO optional_holidays (holiday_name, holiday_date, is_tentative) VALUES (?,?,?) ON DUPLICATE KEY UPDATE holiday_name = VALUES(holiday_name), is_tentative = VALUES(is_tentative)',
            [$name, $date, (int) $tentative]);
        return null;
    }

    public function deleteOptionalHoliday(int $id): ?string {
        $date = $this->run('SELECT holiday_date FROM optional_holidays WHERE optional_holiday_id = ?', [$id])->fetchColumn();
        if (!$date) { return 'Holiday not found.'; }
        $n = (int) $this->run("SELECT COUNT(*) FROM leave_requests lr JOIN leave_types lt ON lt.name COLLATE utf8mb4_unicode_ci = lr.leave_type COLLATE utf8mb4_unicode_ci
                               WHERE lt.optional_holiday = 1 AND lr.from_date = ? AND lr.status IN ('pending_manager', 'pending_hr', 'approved')", [$date])->fetchColumn();
        if ($n) { return "{$n} employee(s) have chosen this holiday. Settle their requests before deleting it."; }
        $this->run('DELETE FROM optional_holidays WHERE optional_holiday_id = ?', [$id]);
        return null;
    }

    // ---------------- Probation ----------------

    /** Active employees with their probation end; those still on probation first. */
    public function probationList(): array {
        $months = $this->probationMonths();
        $rows = $this->run("SELECT u.user_id, u.name, e.employee_code, COALESCE(e.date_of_joining, e.hire_date) AS joined, e.probation_end_date
                            FROM employees e JOIN users u ON u.user_id = e.user_id WHERE u.status = 'active' ORDER BY joined DESC, u.name")->fetchAll(PDO::FETCH_OBJ);
        foreach ($rows as $r) {
            $r->ends = self::probationEnd($r, $months);
            $r->on_probation = $r->ends !== null && $r->ends >= date('Y-m-d');
        }
        usort($rows, fn($a, $b) => $b->on_probation <=> $a->on_probation);
        return $rows;
    }

    /** An empty date returns the employee to the default probation length. */
    public function saveProbation(int $userId, string $date): ?string {
        $e = $this->employee($userId);
        if (!$e) { return 'Employee not found.'; }
        if ($date !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) { return 'Enter a valid date.'; }
        // The day before joining means "no probation".
        if ($date !== '' && $e->joined && $date < date('Y-m-d', strtotime($e->joined . ' -1 day'))) { return 'Probation cannot end before the joining date.'; }
        $this->run('UPDATE employees SET probation_end_date = ? WHERE user_id = ?', [$date ?: null, $userId]);
        return null;
    }

    public function saveProbationMonths(int $months): ?string {
        if ($months < 0 || $months > 24) { return 'Probation must be between 0 and 24 months.'; }
        $this->run("INSERT INTO settings (setting_key, setting_value) VALUES ('leave.probation_months', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [(string) $months]);
        return null;
    }

    /** Category and length-of-service rules. An employee without a profile only meets unrestricted types. */
    public static function eligible(object $type, ?object $employee, string $date): bool {
        $categories = array_filter(array_map('trim', explode(',', (string) $type->applicable_categories)));
        if (!empty($type->policy_from) && !self::governs($type, $date)) { $categories = []; } // the restriction starts with the policy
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
        if (!self::availableOn($t, $from)) {
            return !empty($t->policy_to) && $from > $t->policy_to ? "{$t->name} ended on " . date('d M Y', strtotime($t->policy_to)) . '. Please choose another leave type.'
                : "{$t->name} starts on " . date('d M Y', strtotime($t->policy_from)) . '.';
        }
        if ($error = $this->probationError($t, $userId, $from)) { return $error; }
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
                  'min_days' => 366, 'max_consecutive_days' => 366, 'min_service_months' => 240, 'notice_days' => 365, 'certificate_after_days' => 366, 'backdate_days' => 60] as $k => $max) {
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
        if (self::rulesReady()) {
            $cols = [...$cols, 'notice_days', 'certificate_after_days', 'backdate_days', 'emergency_allowed', 'prorate', 'after_probation'];
            array_push($values, (int) $v['notice_days'], (int) $v['certificate_after_days'], (int) $v['backdate_days'],
                empty($in['emergency_allowed']) ? 0 : 1, empty($in['prorate']) ? 0 : 1, empty($in['after_probation']) ? 0 : 1);
            if (!$cur) { $cols[] = 'policy_from'; $values[] = date('Y-01-01'); } // its rules apply from this leave year
        }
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
                    if (!self::availableOn($t, $p['date']) || !self::eligible($t, $e, $p['date'])) { continue; }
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
        if (!self::availableOn($t, date('Y-m-d'))) { return $fail("{$t->name} is not in use this year."); }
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
                // Days of a type that has ended move to Paid Leave.
                $ended = !self::availableOn($t, "{$to}-01-01");
                $target = $ended ? $this->type('Paid Leave') : $t;
                if (!$target) { continue; }
                $this->db->beginTransaction();
                try {
                    $old = $this->balance($uid, $t->name, $fromYear);
                    $new = $this->balance($uid, $target->name, $to);
                    $days = $old && $new ? self::room($target, $new, min((float) $t->max_carry_forward, max(0.0, (float) $old->available_days))) : 0.0;
                    $done = $days > 0 && $this->post($uid, $target, $to, 'carried_forward_days', $days, 'Carry-Forward', "CF-{$to}" . ($ended ? "-{$t->code}" : ''),
                        "Carried forward from {$fromYear}" . ($ended ? " {$t->name}" : ''), $by);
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

    /** Daily job: unused days of types without carry-forward lapse on 31 December. Waits until late requests have closed. */
    public function lapseUnused(string $today): int {
        if (!self::rulesReady()) { return 0; }
        $year = (int) substr($today, 0, 4) - 1;
        $count = 0;
        foreach ($this->types() as $t) {
            if (!$t->is_paid || $t->carry_forward || !self::governs($t, "{$year}-01-01")
                || $today <= date('Y-m-d', strtotime("{$year}-12-31 +" . (int) $t->backdate_days . ' days'))) { continue; }
            $rows = $this->run('SELECT user_id FROM employee_leave_balances WHERE leave_type_name = ? AND leave_year = ?
                                AND allocated_days + carried_forward_days - consumed_days - pending_days > 0', [$t->name, $year])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows as $uid) {
                $this->db->beginTransaction();
                try {
                    $unused = (float) $this->balance((int) $uid, $t->name, $year)->available_days;
                    $done = $unused > 0 && $this->post((int) $uid, $t, $year, 'allocated_days', -$unused, 'Expiry', "LAPSE-{$year}", "Unused {$year} leave lapsed on 31 December", null);
                    $this->db->commit();
                    if ($done) { $count++; }
                } catch (Throwable $ex) {
                    if ($this->db->inTransaction()) { $this->db->rollBack(); }
                    error_log("Leave lapse failed for user {$uid}: " . $ex->getMessage());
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
