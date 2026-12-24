<?php
// Muster, corrections, late / early deductions, regularization requests, overtime and dashboard.

require_once APPROOT . '/models/Attendance.php';
require_once APPROOT . '/models/Notification.php';

class AttendanceManagement extends Model {

    /** Muster codes that HR can set, and how each is stored. Leave codes come from leave_types. */
    public const STATUS_CODES = [
        'P' => ['present', 'Present'], 'A' => ['absent', 'Absent'], 'HD' => ['half_day', 'Half Day'],
        'WO' => ['week_off', 'Week Off'], 'H' => ['holiday', 'Holiday'], 'LOP' => ['lop', 'Loss of Pay'],
        'OD' => ['on_duty', 'On Duty'], 'WFH' => ['wfh', 'Work From Home'],
    ];

    private Attendance $att;

    public function __construct() {
        parent::__construct();
        $this->att = new Attendance();
    }

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function in(array $ids): string {
        return implode(',', array_map('intval', $ids)) ?: '0';
    }

    private function notify(int $userId, string $title, string $message, string $url, string $severity = 'info'): void {
        (new Notification())->addNotification($userId, $title, $message, 'attendance_update', $url, $severity, 'attendance');
    }

    // ---------------- People and filters ----------------

    /**
     * Employees matching the filters, inside the viewer's scope.
     * @param int[]|null $scope null = everyone
     */
    public function employees(?array $scope, array $f = [], ?string $from = null, ?string $to = null): array {
        if ($scope === []) { return []; }
        $from = $from ?? date('Y-m-d');
        $to = $to ?? $from;
        $sql = "SELECT u.user_id, u.name AS employee_name, e.employee_id, e.employee_code, e.team_id, t.name AS team_name, e.department,
                       e.job_title, e.reporting_manager_id, COALESCE(e.date_of_joining, e.hire_date) AS date_of_joining, r.role_name
                FROM users u JOIN roles r ON r.role_id = u.role_id
                LEFT JOIN employees e ON e.user_id = u.user_id LEFT JOIN teams t ON t.team_id = e.team_id
                WHERE LOWER(r.role_name) NOT IN ('admin', 'ceo')
                  AND (u.status = 'active' OR EXISTS (SELECT 1 FROM attendance a WHERE a.user_id = u.user_id AND a.work_date BETWEEN ? AND ?))";
        $p = [$from, $to];
        if ($scope !== null) { $sql .= ' AND u.user_id IN (' . $this->in($scope) . ')'; }
        foreach (['department' => 'e.department', 'team_id' => 'e.team_id', 'designation' => 'e.job_title',
                  'manager_id' => 'e.reporting_manager_id', 'user_id' => 'u.user_id'] as $key => $col) {
            if (!empty($f[$key])) { $sql .= " AND {$col} = ?"; $p[] = $f[$key]; }
        }
        return $this->run($sql . ' ORDER BY u.name', $p)->fetchAll(PDO::FETCH_OBJ);
    }

    /** Filter choices, limited to what the viewer may see. */
    public function filterOptions(?array $scope): array {
        $people = $this->employees($scope);
        $opt = ['employees' => $people, 'departments' => [], 'designations' => [], 'teams' => [], 'managers' => []];
        foreach ($people as $p) {
            if ($p->department) { $opt['departments'][$p->department] = $p->department; }
            if ($p->job_title) { $opt['designations'][$p->job_title] = $p->job_title; }
            if ($p->team_id) { $opt['teams'][$p->team_id] = $p->team_name; }
            if ($p->reporting_manager_id) { $opt['managers'][$p->reporting_manager_id] = true; }
        }
        if ($opt['managers']) {
            $opt['managers'] = $this->run('SELECT user_id, name FROM users WHERE user_id IN (' . $this->in(array_keys($opt['managers'])) . ') ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        asort($opt['departments']); asort($opt['designations']); asort($opt['teams']);
        return $opt;
    }

    /** @return array<string, string> leave type name => code */
    public function leaveCodes(bool $paidOnly = false): array {
        return $this->run('SELECT name, code FROM leave_types' . ($paidOnly ? ' WHERE is_paid = 1 AND active = 1' : '') . ' ORDER BY leave_type_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    // ---------------- Muster ----------------

    /**
     * One cell per employee and date, plus the same summary the report and payroll use.
     * @param object[] $users rows from employees()
     * @return array{cells: array, summary: array, dates: string[]}
     */
    public function muster(array $users, string $from, string $to): array {
        $dates = [];
        for ($ts = strtotime($from); $ts <= strtotime($to); $ts = strtotime('+1 day', $ts)) { $dates[] = date('Y-m-d', $ts); }
        if (!$users) { return ['cells' => [], 'summary' => [], 'dates' => $dates]; }

        $ids = array_map(fn($u) => (int) $u->user_id, $users);
        $rows = $this->run('SELECT * FROM attendance WHERE work_date BETWEEN ? AND ? AND user_id IN (' . $this->in($ids) . ')', [$from, $to])->fetchAll(PDO::FETCH_OBJ);
        $leaves = $this->att->getApprovedLeaves($from, $to, $ids);
        $roster = (new Roster())->map($ids, $from, $to);
        $codes = $this->leaveCodes();
        $statusCode = [];
        foreach (self::STATUS_CODES as $code => [$status]) { $statusCode[$status] = $code; }

        $att = [];
        foreach ($rows as $r) { $att[(int) $r->user_id][$r->work_date] = $r; }
        $onLeave = [];
        foreach ($leaves as $l) {
            for ($ts = strtotime(max($l->from_date, $from)); $ts <= strtotime(min($l->to_date, $to)); $ts = strtotime('+1 day', $ts)) {
                $onLeave[(int) $l->user_id][date('Y-m-d', $ts)] = $l;
            }
        }

        $cells = $working = [];
        $today = date('Y-m-d');
        foreach ($users as $u) {
            $uid = (int) $u->user_id;
            foreach ($dates as $d) {
                $a = $att[$uid][$d] ?? null;
                $l = $onLeave[$uid][$d] ?? null;
                $off = $roster->off($uid, $d);
                $shift = $roster->shift($uid, $d);
                $working[$uid][$d] = $off === null;
                $cell = ['code' => '', 'label' => '', 'shift' => $shift['name'], 'shift_time' => $shift['shift_start'] . '–' . $shift['shift_end'],
                         'shift_id' => $shift['shift_id'], 'off' => $off, 'row' => $a, 'late' => $a && $a->is_late && !$a->late_waived,
                         'early' => $a && $a->is_early_logout && !$a->early_waived, 'ot' => $a ? (int) $a->overtime_minutes : 0, 'manual' => $a && $a->is_manual];
                $manual = $cell['manual'];
                if ($u->date_of_joining && $d < substr($u->date_of_joining, 0, 10)) {
                    $cell['label'] = 'Before joining date';
                } elseif ($a && !$manual && $off !== null && !$a->login_at) {
                    // A day that became a week off or holiday after it was auto-marked absent.
                    $cell['code'] = $off === 'holiday' ? 'H' : 'WO';
                } elseif ($a && $a->status === 'leave') {
                    $cell['code'] = $codes[$a->leave_type ?? ''] ?? 'L';
                    $cell['label'] = $a->leave_type ?: 'Leave';
                } elseif ($a && ($manual || $a->login_at || !$l)) {
                    $cell['code'] = $statusCode[$a->status] ?? '';
                } elseif ($off !== null) {
                    $cell['code'] = $off === 'holiday' ? 'H' : 'WO';
                } elseif ($l) {
                    $half = $l->half_day && $l->from_date === $l->to_date;
                    $cell['code'] = $half ? 'HD' : ($codes[$l->leave_type] ?? ((int) ($l->is_paid ?? 1) ? 'L' : 'LOP'));
                    $cell['label'] = $l->leave_type . ($half ? ' (half day)' : '');
                } elseif ($d < $today) {
                    $cell['label'] = 'Not marked yet';
                }
                if ($cell['label'] === '' && $cell['code'] !== '') {
                    $cell['label'] = $cell['code'] === 'H' ? ($roster->holidayName($d) ?? 'Holiday') : (self::STATUS_CODES[$cell['code']][1] ?? $cell['code']);
                }
                $cells[$uid][$d] = $cell;
            }
        }
        $summary = AttendanceReportService::summarize($users, $rows, $leaves, [], [], $from, $to, null, $working,
            $this->att->getDeductionTotals($ids, $from, $to));
        return ['cells' => $cells, 'summary' => $summary, 'dates' => $dates];
    }

    // ---------------- Locks and corrections ----------------

    /** Payroll months that have been approved, locked or released can no longer change. */
    public function isLocked(string $date): bool {
        return (bool) $this->run("SELECT COUNT(*) FROM payroll_runs WHERE month_year = ? AND status IN ('approved', 'locked', 'released')", [substr($date, 0, 7)])->fetchColumn();
    }

    private function row(int $userId, string $date, bool $lock = false): ?object {
        return $this->run('SELECT * FROM attendance WHERE user_id = ? AND work_date = ?' . ($lock ? ' FOR UPDATE' : ''), [$userId, $date])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    private static function snapshot(?object $r): ?string {
        return $r ? json_encode(array_intersect_key((array) $r, array_flip(['status', 'leave_type', 'login_at', 'logout_at', 'worked_minutes',
            'is_late', 'late_minutes', 'is_early_logout', 'early_minutes', 'overtime_minutes', 'late_waived', 'early_waived', 'ot_status']))) : null;
    }

    private function logCorrection(int $userId, string $date, string $source, ?string $before, string $reason, int $by): void {
        $after = $this->row($userId, $date);
        $this->run('INSERT INTO attendance_corrections (user_id, work_date, attendance_id, source, before_json, after_json, reason, changed_by) VALUES (?,?,?,?,?,?,?,?)',
            [$userId, $date, $after->attendance_id ?? null, $source, $before, self::snapshot($after), mb_substr($reason, 0, 255), $by]);
    }

    /**
     * Set one muster cell. Times are optional ("HH:MM"); when given, hours, late, early and OT are recalculated.
     * @return string|null error
     */
    public function correct(int $userId, string $date, string $code, ?string $login, ?string $logout, string $reason, int $by): ?string {
        $reason = trim($reason);
        $leaveType = array_search($code, $this->leaveCodes(true), true) ?: null;
        if (!isset(self::STATUS_CODES[$code]) && !$leaveType) { return 'Choose a valid attendance status.'; }
        if ($reason === '') { return 'Enter a reason for the correction.'; }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d', strtotime('+1 year'))) { return 'Enter a valid date.'; }
        if ($date > date('Y-m-d') && !in_array($code, ['WO', 'H'], true) && !$leaveType) { return 'Future days can only be set to week off, holiday or leave.'; }
        if ($this->isLocked($date)) { return 'Payroll for this month is already approved, so its attendance can no longer be changed.'; }
        foreach ([$login, $logout] as $t) {
            if ($t && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) { return 'Enter times as HH:MM.'; }
        }
        if ($logout && !$login) { return 'Enter a login time as well as a logout time.'; }
        if ($leaveType && $this->run("SELECT COUNT(*) FROM leave_requests WHERE user_id = ? AND status = 'approved' AND ? BETWEEN from_date AND to_date", [$userId, $date])->fetchColumn()) {
            return 'This day is already covered by an approved leave request.';
        }

        if ($leaveType) {
            require_once APPROOT . '/models/LeavePolicy.php';
            if ($error = (new LeavePolicy())->musterError($userId, $leaveType, $date)) { return $error; }
        }

        $this->db->beginTransaction();
        try {
            $old = $this->row($userId, $date, true);
            $before = self::snapshot($old);
            // Give back leave taken by an earlier manual entry before applying the new one.
            if ($old && $old->is_manual && $old->status === 'leave' && $old->leave_type) {
                $this->moveLeave($userId, $old->leave_type, -1.0, (int) substr($date, 0, 4), 'Manual Adjustment', "Attendance corrected for {$date}", $by);
            }
            if ($leaveType) {
                $left = $this->availableLeave($userId, (int) substr($date, 0, 4))[$leaveType] ?? 0.0;
                if ($left < 1) {
                    $this->db->rollBack();
                    return "Not enough {$leaveType} balance ({$left} left). Use LOP instead.";
                }
                $this->moveLeave($userId, $leaveType, 1.0, (int) substr($date, 0, 4), 'Consumption', "Marked in attendance muster for {$date}", $by);
            }

            $roster = (new Roster())->map([$userId], $date, $date);
            $shift = $roster->shift($userId, $date);
            $in = $login ? "{$date} {$login}:00" : null;
            $out = $logout ? "{$date} {$logout}:00" : null;
            if ($out && $out <= $in) { $out = date('Y-m-d H:i:s', strtotime($out . ' +1 day')); }
            $status = $leaveType ? 'leave' : self::STATUS_CODES[$code][0];
            $this->run("INSERT INTO attendance (user_id, work_date, status, attendance_status, approved_by, approved_at, is_manual, leave_type, shift_id)
                        VALUES (?,?,?,'Approved',?,NOW(),1,?,?)
                        ON DUPLICATE KEY UPDATE status = VALUES(status), attendance_status = 'Approved', approved_by = VALUES(approved_by),
                            approved_at = VALUES(approved_at), is_manual = 1, leave_type = VALUES(leave_type), shift_id = VALUES(shift_id), remarks = NULL",
                [$userId, $date, $status, $by, $leaveType, $shift['shift_id']]);
            if ($in) {
                $policy = $this->att->getPolicy();
                $e = ShiftService::evaluateDay($shift, $date, $in, $out, (int) ($old->break_minutes ?? 0), $policy, $roster->off($userId, $date) !== null);
                $this->run('UPDATE attendance SET login_at=?, logout_at=?, worked_minutes=?, elapsed_minutes=?, is_late=?, late_minutes=?,
                            is_early_logout=?, early_minutes=?, overtime_minutes=?, ot_status=? WHERE user_id=? AND work_date=?',
                    [$in, $out, $e['net_minutes'], $e['elapsed_minutes'], (int) $e['is_late'], $e['late_minutes'], (int) $e['is_early'], $e['early_minutes'],
                     $e['overtime_minutes'], $e['overtime_minutes'] > 0 ? 'approved' : 'none', $userId, $date]);
            }
            $this->logCorrection($userId, $date, 'muster', $before, $reason, $by);
            $this->recomputeMonth($userId, substr($date, 0, 7), $by);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('Attendance correction failed: ' . $e->getMessage());
            return 'The correction could not be saved.';
        }
        $label = $leaveType ?: self::STATUS_CODES[$code][1];
        $this->notify($userId, 'Attendance corrected', 'Your attendance for ' . date('d M Y', strtotime($date)) . " was set to {$label}. Reason: {$reason}", 'index.php?route=attendance/calendar&month=' . substr($date, 0, 7));
        return null;
    }

    public function corrections(?array $scope, string $from, string $to, ?int $userId = null, ?string $date = null): array {
        if ($scope === []) { return []; }
        $sql = 'SELECT c.*, u.name AS employee_name, b.name AS changed_by_name FROM attendance_corrections c
                JOIN users u ON u.user_id = c.user_id LEFT JOIN users b ON b.user_id = c.changed_by WHERE c.work_date BETWEEN ? AND ?';
        $p = [$from, $to];
        if ($scope !== null) { $sql .= ' AND c.user_id IN (' . $this->in($scope) . ')'; }
        if ($userId) { $sql .= ' AND c.user_id = ?'; $p[] = $userId; }
        if ($date) { $sql .= ' AND c.work_date = ?'; $p[] = $date; }
        return $this->run($sql . ' ORDER BY c.correction_id DESC LIMIT 500', $p)->fetchAll(PDO::FETCH_OBJ);
    }

    /**
     * Re-evaluate late / early / OT after a shift, week-off or holiday change, from the recorded times.
     * Statuses set by HR and approved payroll months are left alone.
     */
    public function reevaluate(?array $userIds, string $from, ?string $to, int $by): int {
        $to = min($to ?? date('Y-m-d'), date('Y-m-d'));
        if ($to < $from || $userIds === []) { return 0; }
        $sql = 'SELECT * FROM attendance WHERE login_at IS NOT NULL AND work_date BETWEEN ? AND ?';
        if ($userIds !== null) { $sql .= ' AND user_id IN (' . $this->in($userIds) . ')'; }
        $rows = $this->run($sql, [$from, $to])->fetchAll(PDO::FETCH_OBJ);
        $roster = (new Roster())->map($userIds, $from, $to);
        $policy = $this->att->getPolicy();
        $months = $locked = [];
        foreach ($rows as $r) {
            $month = substr($r->work_date, 0, 7);
            $locked[$month] ??= $this->isLocked($r->work_date);
            if ($locked[$month]) { continue; }
            $uid = (int) $r->user_id;
            $shift = $roster->shift($uid, $r->work_date);
            $e = ShiftService::evaluateDay($shift, $r->work_date, $r->login_at, $r->logout_at, (int) $r->break_minutes, $policy, $roster->off($uid, $r->work_date) !== null);
            $keep = $r->is_manual || !in_array($r->status, ['present', 'half_day'], true) || !$r->logout_at;
            $ot = $e['overtime_minutes'] === (int) $r->overtime_minutes ? $r->ot_status
                : ($e['overtime_minutes'] > 0 ? ($policy['ot_approval'] ? 'pending' : 'approved') : 'none');
            $this->run('UPDATE attendance SET shift_id=?, is_late=?, late_minutes=?, is_early_logout=?, early_minutes=?, overtime_minutes=?, elapsed_minutes=?, ot_status=?, status=? WHERE attendance_id=?',
                [$shift['shift_id'], (int) $e['is_late'], $e['late_minutes'], (int) $e['is_early'], $e['early_minutes'], $e['overtime_minutes'], $e['elapsed_minutes'],
                 $ot, $keep ? $r->status : $e['status'], $r->attendance_id]);
            $months["{$uid}|{$month}"] = [$uid, $month];
        }
        foreach ($months as [$uid, $month]) { $this->recomputeMonth($uid, $month, $by); }
        return count($rows);
    }

    // ---------------- Leave ledger ----------------

    /** @return array<string, float> available days per leave type */
    public function availableLeave(int $userId, int $year): array {
        require_once APPROOT . '/models/Leave.php';
        $out = [];
        foreach ((new Leave())->getDetailedLeaveBalances($userId, $year) as $b) { $out[$b->leave_type_name] = (float) $b->available_days; }
        return $out;
    }

    /** Consume (+) or give back (-) leave, with a ledger entry. */
    private function moveLeave(int $userId, string $type, float $days, int $year, string $txType, string $remarks, int $by): void {
        $this->run('UPDATE employee_leave_balances SET consumed_days = GREATEST(0, consumed_days + ?) WHERE user_id = ? AND leave_type_name = ? AND leave_year = ?', [$days, $userId, $type, $year]);
        $this->run('INSERT INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, created_by_user_id, remarks) VALUES (?,?,?,?,?,?)',
            [$userId, $type, $txType, abs($days), $by ?: null, $remarks]);
    }

    // ---------------- Late and early deductions ----------------

    /**
     * Recalculate a month's late and early deductions from scratch and settle only the difference.
     * Safe to call any number of times: one row per employee, month and rule holds the total.
     */
    public function recomputeMonth(int $userId, string $month, int $by = 0): void {
        if (!Roster::ready() || $this->isLocked($month . '-01')) { return; }
        require_once APPROOT . '/models/LeavePolicy.php';
        $policy = $this->att->getPolicy();
        $order = (new LeavePolicy())->deductionOrder($policy['deduct_order'], $userId, $month);
        $enabled = $policy['effective_from'] !== '' && $month >= $policy['effective_from'];
        $first = $month . '-01';
        $last = date('Y-m-t', strtotime($first));

        // Days on approved leave are excluded: a morning on half-day leave is not a late login.
        $rows = $this->run("SELECT a.* FROM attendance a WHERE a.user_id = ? AND a.work_date BETWEEN ? AND ? AND a.login_at IS NOT NULL
                              AND a.status IN ('present', 'half_day', 'wfh', 'on_duty')
                              AND NOT EXISTS (SELECT 1 FROM leave_requests lr WHERE lr.user_id = a.user_id AND lr.status = 'approved' AND a.work_date BETWEEN lr.from_date AND lr.to_date)
                            ORDER BY a.work_date", [$userId, $first, $last])->fetchAll(PDO::FETCH_OBJ);
        $late = 0;
        $early = [];
        foreach ($rows as $r) {
            if ($r->is_late && !$r->late_waived) { $late++; }
            // A half day has already cost half a day, so its early logout is not charged again.
            if ($r->is_early_logout && $r->status !== 'half_day') { $early[] = ['minutes' => (int) $r->early_minutes, 'approved' => (bool) $r->early_waived]; }
        }
        $targets = [
            'late'  => [$late, $enabled ? ShiftService::lateDeduction($late, $policy['late_tiers']) : 0.0],
            'early' => [count($early), $enabled ? ShiftService::earlyDeduction($early, $policy) : 0.0],
        ];

        $own = !$this->db->inTransaction();
        if ($own) { $this->db->beginTransaction(); }
        try {
            $year = (int) substr($month, 0, 4);
            foreach ($targets as $kind => [$count, $days]) {
                $this->run('INSERT IGNORE INTO attendance_deductions (user_id, month_year, kind) VALUES (?,?,?)', [$userId, $month, $kind]);
                $cur = $this->run('SELECT * FROM attendance_deductions WHERE user_id = ? AND month_year = ? AND kind = ? FOR UPDATE', [$userId, $month, $kind])->fetch(PDO::FETCH_OBJ);
                if (abs((float) $cur->days - $days) < 0.001) {
                    if ((int) $cur->event_count !== $count) {
                        $this->run('UPDATE attendance_deductions SET event_count = ? WHERE deduction_id = ?', [$count, $cur->deduction_id]);
                    }
                    continue;
                }
                $label = ($kind === 'late' ? 'late login' : 'early logout') . " deduction for {$month}";
                foreach (json_decode($cur->leave_json ?? '[]', true) ?: [] as $type => $taken) {
                    $this->moveLeave($userId, $type, -(float) $taken, $year, 'Deduction Reversal', "Recalculated {$label}", $by);
                }
                $split = $days > 0 ? ShiftService::allocate($days, $this->availableLeave($userId, $year), $order) : ['leave' => [], 'lop' => 0.0];
                foreach ($split['leave'] as $type => $taken) {
                    $this->moveLeave($userId, $type, (float) $taken, $year, 'Attendance Deduction', ucfirst($label), $by);
                }
                $this->run('UPDATE attendance_deductions SET event_count = ?, days = ?, leave_json = ?, lop_days = ? WHERE deduction_id = ?',
                    [$count, $days, $split['leave'] ? json_encode($split['leave']) : null, $split['lop'], $cur->deduction_id]);
                $parts = array_map(fn($t, $d) => (float) $d . " day(s) {$t}", array_keys($split['leave']), $split['leave']);
                if ($split['lop'] > 0) { $parts[] = $split['lop'] . ' day(s) loss of pay'; }
                $this->notify($userId, 'Attendance deduction updated', ucfirst($label) . ': ' . ($parts ? implode(', ', $parts) : 'none') . '.',
                    'index.php?route=regularization/index', $days > (float) $cur->days ? 'warning' : 'info');
            }
            if ($own) { $this->db->commit(); }
        } catch (Throwable $e) {
            if ($own && $this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
    }

    /** Called after every check-in and check-out: approved early requests, notifications, deductions. */
    public function afterPunch(int $userId, array $res, bool $isCheckout): void {
        if (!Roster::ready() || empty($res['ok'])) { return; }
        try {
            $date = $res['work_date'];
            $day = date('d M Y', strtotime($date));
            if (!$isCheckout && !empty($res['is_late'])) {
                $this->notify($userId, 'Late login', "You logged in {$res['late_minutes']} minutes late on {$day}. You can request regularization.", 'index.php?route=regularization/index', 'warning');
            }
            if ($isCheckout && !empty($res['is_early'])) {
                $approved = $this->run("SELECT COUNT(*) FROM attendance_requests WHERE user_id = ? AND work_date = ? AND type = 'early_logout' AND status = 'hr_approved'
                                        AND minutes >= ?", [$userId, $date, (int) $res['early_minutes']])->fetchColumn();
                if ($approved) {
                    $this->run('UPDATE attendance SET early_waived = 1 WHERE user_id = ? AND work_date = ?', [$userId, $date]);
                } else {
                    $this->notify($userId, 'Early logout', "You logged out {$res['early_minutes']} minutes early on {$day}.", 'index.php?route=regularization/index', 'warning');
                }
            }
            $this->recomputeMonth($userId, substr($date, 0, 7));
        } catch (Throwable $e) {
            // A punch must never fail because of follow-up work; the next recalculation settles it.
            error_log('Attendance follow-up failed: ' . $e->getMessage());
        }
    }

    /** Store the policy, then settle every open month it can affect. */
    public function savePolicy(array $in, int $by): array {
        $old = $this->att->getPolicy();
        $new = ShiftService::normalizePolicy($in);
        $this->run("INSERT INTO settings (setting_key, setting_value) VALUES ('attendance.deduction_policy_json', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [json_encode($new)]);
        $starts = array_filter([$old['effective_from'], $new['effective_from']]);
        if ($starts) {
            $rows = $this->run("SELECT DISTINCT user_id, DATE_FORMAT(work_date, '%Y-%m') AS m FROM attendance WHERE (is_late = 1 OR is_early_logout = 1) AND work_date >= ?
                                ORDER BY m, user_id", [min($starts) . '-01'])->fetchAll(PDO::FETCH_OBJ);
            foreach ($rows as $r) { $this->recomputeMonth((int) $r->user_id, $r->m, $by); }
        }
        return [$old, $new];
    }

    /** True when payroll was generated for the month but is not approved yet: it needs regenerating after a correction. */
    public function payrollGenerated(string $date): bool {
        return (bool) $this->run("SELECT COUNT(*) FROM payroll_runs WHERE month_year = ? AND status = 'generated'", [substr($date, 0, 7)])->fetchColumn();
    }

    public function deductions(array $userIds, string $month): array {
        return $this->run('SELECT * FROM attendance_deductions WHERE month_year = ? AND user_id IN (' . $this->in($userIds) . ')', [$month])->fetchAll(PDO::FETCH_OBJ);
    }

    // ---------------- Regularization and early-logout requests ----------------

    public function lateAndEarlyDays(int $userId, string $from, string $to): array {
        return $this->run('SELECT a.*, s.name AS shift_name FROM attendance a LEFT JOIN shifts s ON s.shift_id = a.shift_id
                           WHERE a.user_id = ? AND a.work_date BETWEEN ? AND ? AND (a.is_late = 1 OR a.is_early_logout = 1) ORDER BY a.work_date DESC', [$userId, $from, $to])->fetchAll(PDO::FETCH_OBJ);
    }

    /** @return string|null error */
    public function submitRequest(int $userId, string $type, string $date, int $minutes, string $reason, ?string $doc): ?string {
        $reason = trim($reason);
        if (!in_array($type, ['late_login', 'early_logout'], true)) { return 'Choose a request type.'; }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) { return 'Choose a valid date.'; }
        if (mb_strlen($reason) < 3) { return 'Enter a reason.'; }
        if ($this->isLocked($date)) { return 'Payroll for this month is already approved.'; }
        $row = $this->row($userId, $date);
        if ($type === 'late_login') {
            if (!$row || !$row->is_late) { return 'There is no late login on this date.'; }
            if ($row->late_waived) { return 'This late login is already regularized.'; }
            $minutes = (int) $row->late_minutes;
        } elseif ($row && $row->logout_at) {
            if (!$row->is_early_logout) { return 'There is no early logout on this date.'; }
            if ($row->early_waived) { return 'This early logout is already approved.'; }
            $minutes = (int) $row->early_minutes;
        } else {
            if ($date < date('Y-m-d') || $date > date('Y-m-d', strtotime('+60 days'))) { return 'Early logout can be requested for today or the next 60 days.'; }
            if ($minutes < 1 || $minutes > 600) { return 'Enter how many minutes early you need to leave.'; }
        }
        $open = $this->run("SELECT COUNT(*) FROM attendance_requests WHERE user_id = ? AND work_date = ? AND type = ? AND status IN ('pending', 'manager_approved')", [$userId, $date, $type])->fetchColumn();
        if ($open) { return 'You already have an open request for this date.'; }

        $this->db->beginTransaction();
        try {
            $this->run('INSERT INTO attendance_requests (user_id, work_date, type, minutes, reason, supporting_document) VALUES (?,?,?,?,?,?)', [$userId, $date, $type, $minutes, $reason, $doc]);
            $id = (int) $this->db->lastInsertId();
            $this->run("INSERT INTO attendance_request_events (request_id, actor_id, action, comment) VALUES (?,?,'submitted',?)", [$id, $userId, $reason]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Regularization request failed: ' . $e->getMessage());
            return 'The request could not be saved.';
        }
        $who = $this->run('SELECT u.name, e.reporting_manager_id FROM users u LEFT JOIN employees e ON e.user_id = u.user_id WHERE u.user_id = ?', [$userId])->fetch(PDO::FETCH_OBJ);
        $to = $who->reporting_manager_id ? [(int) $who->reporting_manager_id] : $this->hrUserIds();
        foreach (array_diff($to, [$userId]) as $rid) {
            $this->notify($rid, 'Regularization request', "{$who->name} submitted a " . str_replace('_', ' ', $type) . ' request for ' . date('d M Y', strtotime($date)) . '.', 'index.php?route=regularization/approvals');
        }
        return null;
    }

    private function hrUserIds(): array {
        return array_map('intval', $this->run("SELECT u.user_id FROM users u JOIN roles r ON r.role_id = u.role_id WHERE r.role_name = 'hr' AND u.status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @param int[]|null $scope */
    public function requests(?array $scope, array $statuses = [], int $limit = 200): array {
        if ($scope === []) { return []; }
        $sql = 'SELECT q.*, u.name AS employee_name, e.department, a.login_at, a.logout_at FROM attendance_requests q JOIN users u ON u.user_id = q.user_id
                LEFT JOIN employees e ON e.user_id = q.user_id LEFT JOIN attendance a ON a.user_id = q.user_id AND a.work_date = q.work_date WHERE 1=1';
        if ($scope !== null) { $sql .= ' AND q.user_id IN (' . $this->in($scope) . ')'; }
        if ($statuses) { $sql .= ' AND q.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')'; }
        $rows = $this->run($sql . ' ORDER BY q.request_id DESC LIMIT ' . (int) $limit, $statuses)->fetchAll(PDO::FETCH_OBJ);
        $events = [];
        if ($rows) {
            foreach ($this->run('SELECT v.*, u.name AS actor_name FROM attendance_request_events v LEFT JOIN users u ON u.user_id = v.actor_id
                                 WHERE v.request_id IN (' . $this->in(array_column($rows, 'request_id')) . ') ORDER BY v.event_id')->fetchAll(PDO::FETCH_OBJ) as $v) {
                $events[$v->request_id][] = $v;
            }
        }
        foreach ($rows as $r) { $r->events = $events[$r->request_id] ?? []; }
        return $rows;
    }

    public function requestOwner(int $id): ?int {
        $uid = $this->run('SELECT user_id FROM attendance_requests WHERE request_id = ?', [$id])->fetchColumn();
        return $uid === false ? null : (int) $uid;
    }

    /**
     * Move a request forward. Managers can approve only a pending request; HR gives final approval
     * at either stage. The caller checks who may act on whom.
     * @param string $action 'approve', 'reject' or 'cancel'
     */
    public function decide(int $id, string $action, bool $isFinal, string $comment, int $by): ?string {
        $comment = trim($comment);
        if ($action === 'reject' && $comment === '') { return 'Enter a comment explaining the rejection.'; }
        $this->db->beginTransaction();
        try {
            $q = $this->run('SELECT * FROM attendance_requests WHERE request_id = ? FOR UPDATE', [$id])->fetch(PDO::FETCH_OBJ);
            $error = null;
            if (!$q) { $error = 'Request not found.'; }
            elseif (!in_array($q->status, $isFinal || $action === 'cancel' ? ['pending', 'manager_approved'] : ['pending'], true)) { $error = 'This request is not awaiting your review.'; }
            elseif ($this->isLocked($q->work_date)) { $error = 'Payroll for this month is already approved.'; }
            if ($error) { $this->db->rollBack(); return $error; }

            $status = ['cancel' => 'cancelled', 'reject' => 'rejected', 'approve' => $isFinal ? 'hr_approved' : 'manager_approved'][$action];
            $this->run('UPDATE attendance_requests SET status = ? WHERE request_id = ?', [$status, $id]);
            $this->run('INSERT INTO attendance_request_events (request_id, actor_id, action, comment) VALUES (?,?,?,?)', [$id, $by, $status, $comment ?: null]);
            $uid = (int) $q->user_id;
            if ($status === 'hr_approved') {
                $row = $this->row($uid, $q->work_date, true);
                $flag = $q->type === 'late_login' ? 'late_waived' : 'early_waived';
                // An early logout approved in advance is applied at check-out instead.
                if ($row && ($q->type === 'late_login' ? $row->is_late : $row->is_early_logout && $row->early_minutes <= $q->minutes)) {
                    $before = self::snapshot($row);
                    $this->run("UPDATE attendance SET {$flag} = 1 WHERE attendance_id = ?", [$row->attendance_id]);
                    $this->logCorrection($uid, $q->work_date, 'regularization', $before, 'Request #' . $id . ' approved' . ($comment ? ": {$comment}" : ''), $by);
                    $this->recomputeMonth($uid, substr($q->work_date, 0, 7), $by);
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('Regularization decision failed: ' . $e->getMessage());
            return 'The decision could not be saved.';
        }
        $label = str_replace('_', ' ', $q->type) . ' request for ' . date('d M Y', strtotime($q->work_date));
        if ($action !== 'cancel') {
            $what = ['rejected' => 'was rejected', 'manager_approved' => 'was approved by your manager and is with HR', 'hr_approved' => 'was approved'][$status];
            $this->notify($uid, 'Regularization update', "Your {$label} {$what}." . ($comment ? " Comment: {$comment}" : ''), 'index.php?route=regularization/index', $status === 'rejected' ? 'warning' : 'info');
        }
        if ($status === 'manager_approved') {
            foreach (array_diff($this->hrUserIds(), [$uid]) as $hr) { $this->notify($hr, 'Regularization needs HR approval', "A manager approved a {$label}.", 'index.php?route=regularization/approvals'); }
        }
        return null;
    }

    // ---------------- Overtime ----------------

    public function overtime(array $users, string $from, string $to): array {
        if (!$users) { return []; }
        $by = [];
        foreach ($users as $u) { $by[(int) $u->user_id] = $u; }
        $rows = $this->run('SELECT attendance_id, user_id, work_date, login_at, logout_at, break_minutes, elapsed_minutes, worked_minutes, overtime_minutes, ot_status
                            FROM attendance WHERE overtime_minutes > 0 AND work_date BETWEEN ? AND ? AND user_id IN (' . $this->in(array_keys($by)) . ') ORDER BY work_date DESC', [$from, $to])->fetchAll(PDO::FETCH_OBJ);
        foreach ($rows as $r) {
            $r->employee_name = $by[$r->user_id]->employee_name;
            $r->team_name = $by[$r->user_id]->team_name ?: 'No Team';
        }
        return $rows;
    }

    public function attendanceOwner(int $attendanceId): ?int {
        $uid = $this->run('SELECT user_id FROM attendance WHERE attendance_id = ?', [$attendanceId])->fetchColumn();
        return $uid === false ? null : (int) $uid;
    }

    public function decideOvertime(int $attendanceId, bool $approve, string $comment, int $by): ?string {
        $this->db->beginTransaction();
        try {
            $r = $this->run('SELECT * FROM attendance WHERE attendance_id = ? FOR UPDATE', [$attendanceId])->fetch(PDO::FETCH_OBJ);
            $error = !$r || $r->ot_status !== 'pending' ? 'This overtime is not awaiting approval.' : ($this->isLocked($r->work_date) ? 'Payroll for this month is already approved.' : null);
            if ($error) { $this->db->rollBack(); return $error; }
            $this->run('UPDATE attendance SET ot_status = ?, ot_approved_by = ?, ot_approved_at = NOW() WHERE attendance_id = ?', [$approve ? 'approved' : 'rejected', $by, $attendanceId]);
            $this->logCorrection((int) $r->user_id, $r->work_date, 'overtime', self::snapshot($r), trim($comment) ?: ($approve ? 'Overtime approved' : 'Overtime rejected'), $by);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            error_log('Overtime decision failed: ' . $e->getMessage());
            return 'The decision could not be saved.';
        }
        $this->notify((int) $r->user_id, 'Overtime ' . ($approve ? 'approved' : 'rejected'),
            AttendanceReportService::formatMinutes((int) $r->overtime_minutes) . ' on ' . date('d M Y', strtotime($r->work_date)) . '.', 'index.php?route=attendance/calendar', $approve ? 'info' : 'warning');
        return null;
    }

    // ---------------- Dashboard ----------------

    /**
     * Headline numbers and per-employee rows for a range. Day counts are employee-days;
     * for a single day they are simply numbers of employees.
     * @param array $f may include 'status' (muster code) and 'shift_id'
     */
    public function dashboard(array $users, array $f, string $from, string $to): array {
        $m = $this->muster($users, $from, $to);
        $leaveCodes = array_diff(array_values($this->leaveCodes()), ['LOP']);
        $leaveCodes[] = 'L';
        $t = ['employees' => 0, 'present' => 0, 'absent' => 0, 'leave' => 0, 'half_day' => 0, 'late' => 0, 'early' => 0, 'ot_minutes' => 0, 'pending' => 0, 'percent' => 0.0];
        $rows = [];
        $worked = $expected = 0.0;
        foreach ($users as $u) {
            $uid = (int) $u->user_id;
            $r = ['employee' => $u->employee_name, 'code' => $u->employee_code ?: '', 'department' => $u->department ?: '', 'team' => $u->team_name ?: '',
                  'present' => 0, 'absent' => 0, 'leave' => 0, 'half_day' => 0, 'late' => 0, 'early' => 0, 'ot_minutes' => 0];
            $matched = false;
            foreach ($m['cells'][$uid] as $c) {
                if (!empty($f['shift_id']) && (int) $c['shift_id'] !== (int) $f['shift_id']) { continue; }
                if (!empty($f['status']) && $c['code'] !== $f['status']) { continue; }
                $matched = true;
                $code = $c['code'];
                if (in_array($code, ['P', 'WFH', 'OD'], true)) { $r['present']++; $worked++; $expected++; }
                elseif ($code === 'HD') { $r['half_day']++; $worked += 0.5; $expected++; }
                elseif (in_array($code, ['A', 'LOP'], true)) { $r['absent']++; $expected++; }
                elseif (in_array($code, $leaveCodes, true)) { $r['leave']++; $worked++; $expected++; }
                $r['late'] += (int) $c['late'];
                $r['early'] += (int) $c['early'];
                if ($c['row'] && $c['row']->ot_status === 'approved') { $r['ot_minutes'] += $c['ot']; }
            }
            if (!$matched && (!empty($f['status']) || !empty($f['shift_id']))) { continue; }
            $rows[$uid] = $r;
            foreach (['present', 'absent', 'leave', 'half_day', 'late', 'early', 'ot_minutes'] as $k) { $t[$k] += $r[$k]; }
        }
        $t['employees'] = count($rows);
        $t['percent'] = $expected > 0 ? round($worked / $expected * 100, 1) : 0.0;
        if ($rows) {
            $t['pending'] = (int) $this->run("SELECT COUNT(*) FROM attendance_requests WHERE status IN ('pending', 'manager_approved') AND user_id IN (" . $this->in(array_keys($rows)) . ')')->fetchColumn();
        }
        return ['totals' => $t, 'rows' => array_values($rows)];
    }
}
