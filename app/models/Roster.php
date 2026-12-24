<?php
// Shifts, shift assignments, week-offs and holidays.

require_once APPROOT . '/services/ShiftService.php';
require_once APPROOT . '/services/RosterMap.php';

class Roster extends Model {
    private static ?bool $ready = null;

    /** False until migration 0109 has run; callers then keep the old single-shift behaviour. */
    public static function ready(): bool {
        if (self::$ready === null) {
            try {
                Database::getInstance()->getConnection()->query('SELECT 1 FROM leave_types LIMIT 1');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Run a statement and let failures surface (the base Model hides them). */
    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function settings(): array {
        return $this->run("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'attendance.%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    // ---------------- Resolution ----------------

    private static function normalizeShift(object $s, int $halfday): array {
        return [
            'shift_id' => (int) $s->shift_id, 'name' => $s->name,
            'shift_start' => substr($s->start_time, 0, 5), 'shift_end' => substr($s->end_time, 0, 5),
            'grace_minutes' => (int) $s->grace_minutes, 'break_minutes' => (int) $s->break_minutes,
            'min_work_minutes' => (int) $s->min_work_minutes, 'max_work_minutes' => (int) $s->max_work_minutes,
            'halfday_minutes' => $halfday,
            'week_off_days' => $s->week_off_days === null ? null : RosterMap::parseDays($s->week_off_days),
            'department' => $s->department, 'team_id' => $s->team_id ? (int) $s->team_id : null,
            'active' => (int) $s->active, 'is_default' => (int) $s->is_default,
        ];
    }

    /** @param int[]|null $userIds null = everyone */
    public function map(?array $userIds, string $from, string $to): RosterMap {
        $cfg = $this->settings();
        $halfday = (int) ($cfg['attendance.halfday_minutes'] ?? 240);
        $org = [
            'shift_id' => null, 'name' => 'General Shift',
            'shift_start' => $cfg['attendance.shift_start'] ?? '09:30', 'shift_end' => $cfg['attendance.shift_end'] ?? '18:30',
            'grace_minutes' => (int) ($cfg['attendance.grace_minutes'] ?? 15), 'break_minutes' => 60,
            'min_work_minutes' => 540, 'max_work_minutes' => 660, 'halfday_minutes' => $halfday,
            'week_off_days' => null, 'department' => null, 'team_id' => null, 'active' => 1, 'is_default' => 1,
        ];
        $data = [
            'org_off' => RosterMap::parseDays($cfg['attendance.weekly_off'] ?? '6,7') ?: [6, 7],
            'alt_saturdays' => RosterMap::parseDays($cfg['attendance.weekly_off_saturdays'] ?? ''),
            'holidays' => $this->run('SELECT holiday_date, holiday_name FROM holidays WHERE holiday_date BETWEEN ? AND ?', [$from, $to])->fetchAll(PDO::FETCH_KEY_PAIR),
        ];
        $shifts = [];
        if (self::ready() && $userIds !== []) {
            foreach ($this->run('SELECT * FROM shifts ORDER BY shift_id')->fetchAll(PDO::FETCH_OBJ) as $s) {
                $shifts[(int) $s->shift_id] = self::normalizeShift($s, $halfday);
                if ($s->is_default) { $org = $shifts[(int) $s->shift_id]; }
            }
            $in = $userIds === null ? '' : ' AND user_id IN (' . implode(',', array_map('intval', $userIds)) . ')';
            $overlap = "effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)";
            $data['assignments'] = $this->run("SELECT * FROM shift_assignments WHERE {$overlap}{$in}", [$to, $from])->fetchAll(PDO::FETCH_OBJ);
            $data['week_offs'] = $this->run("SELECT * FROM employee_week_offs WHERE {$overlap}{$in}", [$to, $from])->fetchAll(PDO::FETCH_OBJ);
            $data['overrides'] = $this->run("SELECT * FROM attendance_day_overrides WHERE work_date BETWEEN ? AND ?{$in}", [$from, $to])->fetchAll(PDO::FETCH_OBJ);
            $data['users'] = $this->run("SELECT user_id, team_id, department FROM employees WHERE 1=1{$in}")->fetchAll(PDO::FETCH_OBJ);
        }
        $data['org_shift'] = $org;
        return new RosterMap($shifts, $data);
    }

    // ---------------- Shifts ----------------

    public function shifts(bool $activeOnly = false): array {
        return $this->run('SELECT s.*, t.name AS team_name FROM shifts s LEFT JOIN teams t ON t.team_id = s.team_id'
            . ($activeOnly ? ' WHERE s.active = 1' : '') . ' ORDER BY s.active DESC, s.is_default DESC, s.name')->fetchAll(PDO::FETCH_OBJ);
    }

    /** @return string|null error message, or null when saved */
    public function saveShift(int $id, array $in, int $by): ?string {
        $time = '/^([01]\d|2[0-3]):[0-5]\d$/';
        $name = trim((string) ($in['name'] ?? ''));
        $start = substr((string) ($in['start_time'] ?? ''), 0, 5);
        $end = substr((string) ($in['end_time'] ?? ''), 0, 5);
        if ($name === '' || mb_strlen($name) > 100) { return 'Enter a shift name of up to 100 characters.'; }
        if (!preg_match($time, $start) || !preg_match($time, $end) || $start === $end) { return 'Enter a valid start and end time.'; }
        $min = (int) round((float) ($in['min_hours'] ?? 9) * 60);
        $max = (int) round((float) ($in['max_hours'] ?? 11) * 60);
        $break = (int) ($in['break_minutes'] ?? 60);
        $grace = (int) ($in['grace_minutes'] ?? 0);
        if ($min < 60 || $max < $min || $max > 1440) { return 'Maximum hours must be at least the minimum, and no more than 24.'; }
        if ($break < 0 || $break >= $min || $grace < 0 || $grace > 240) { return 'Check the break and grace minutes.'; }
        $dup = $this->run('SELECT COUNT(*) FROM shifts WHERE name = ? AND shift_id <> ?', [$name, $id])->fetchColumn();
        if ($dup) { return 'A shift with this name already exists.'; }
        $current = $id ? $this->run('SELECT * FROM shifts WHERE shift_id = ?', [$id])->fetch(PDO::FETCH_OBJ) : null;
        if ($id && !$current) { return 'Shift not found.'; }

        $active = empty($in['active']) ? 0 : 1;
        if ($current && $current->is_default && !$active) { return 'The default shift cannot be deactivated.'; }
        // "Use organisation default" is stored as NULL, which is different from "no days off" ('').
        $offDays = empty($in['custom_week_off']) ? null : implode(',', RosterMap::parseDays(implode(',', (array) ($in['week_off_days'] ?? []))));
        $values = [$name, $start, $end, $break, $min, $max, $grace, $offDays,
                   trim((string) ($in['department'] ?? '')) ?: null, (int) ($in['team_id'] ?? 0) ?: null, $active];
        if ($id) {
            $this->run('UPDATE shifts SET name=?, start_time=?, end_time=?, break_minutes=?, min_work_minutes=?, max_work_minutes=?,
                        grace_minutes=?, week_off_days=?, department=?, team_id=?, active=? WHERE shift_id=?', [...$values, $id]);
        } else {
            $this->run('INSERT INTO shifts (name, start_time, end_time, break_minutes, min_work_minutes, max_work_minutes,
                        grace_minutes, week_off_days, department, team_id, active, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [...$values, $by]);
        }
        if ($current && $current->is_default) {
            // Alerts and the Settings page still read these keys, so keep them equal to the default shift.
            $save = 'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)';
            foreach (['shift_start' => $start, 'shift_end' => $end, 'grace_minutes' => (string) $grace] as $k => $v) {
                $this->run($save, ["attendance.{$k}", $v]);
            }
        }
        return null;
    }

    /** Copy the Settings page's shift times onto the default shift. */
    public function syncDefaultFromSettings(): void {
        if (!self::ready()) { return; }
        $c = $this->settings();
        $time = '/^([01]\d|2[0-3]):[0-5]\d$/';
        if (preg_match($time, $c['attendance.shift_start'] ?? '') && preg_match($time, $c['attendance.shift_end'] ?? '')) {
            $this->run('UPDATE shifts SET start_time = ?, end_time = ?, grace_minutes = ? WHERE is_default = 1',
                [$c['attendance.shift_start'], $c['attendance.shift_end'], max(0, (int) ($c['attendance.grace_minutes'] ?? 15))]);
        }
    }

    // ---------------- Assignments ----------------

    private static function validRange(string $from, ?string $to): bool {
        $ok = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        return $ok($from) && ($to === null || ($ok($to) && $to >= $from));
    }

    /** @param int[] $userIds @return string|null error */
    public function assign(array $userIds, int $shiftId, string $from, ?string $to, string $source, string $reason, int $by): ?string {
        return $this->rotate($userIds, [$shiftId], 0, $from, $to, $source, $reason, $by);
    }

    /**
     * Assign shifts in turn, each for $weeks weeks, until $to. $weeks = 0 assigns the first shift for the whole range.
     * @param int[] $userIds @param int[] $shiftIds
     */
    public function rotate(array $userIds, array $shiftIds, int $weeks, string $from, ?string $to, string $source, string $reason, int $by): ?string {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        $shiftIds = array_values(array_filter(array_map('intval', $shiftIds)));
        if (!$userIds) { return 'Select at least one employee.'; }
        if (!self::validRange($from, $to)) { return 'Enter a valid date range.'; }
        if ($weeks > 0 && (count($shiftIds) < 2 || $to === null)) { return 'A rotation needs at least two shifts and an end date.'; }
        if ($weeks > 0 && (strtotime($to) - strtotime($from)) / 86400 > 370) { return 'A rotation can cover at most one year.'; }
        $active = array_map('intval', $this->run('SELECT shift_id FROM shifts WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN));
        if (!$shiftIds || array_diff($shiftIds, $active)) { return 'Select an active shift.'; }

        $blocks = [];
        if ($weeks > 0) {
            for ($i = 0, $start = $from; $start <= $to; $i++) {
                $end = min($to, date('Y-m-d', strtotime($start . ' +' . ($weeks * 7 - 1) . ' days')));
                $blocks[] = [$shiftIds[$i % count($shiftIds)], $start, $end];
                $start = date('Y-m-d', strtotime($end . ' +1 day'));
            }
        } else {
            $blocks[] = [$shiftIds[0], $from, $to];
        }
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('INSERT INTO shift_assignments (user_id, shift_id, effective_from, effective_to, source, reason, assigned_by) VALUES (?,?,?,?,?,?,?)');
            foreach ($userIds as $uid) {
                foreach ($blocks as [$sid, $f, $t]) {
                    $stmt->execute([$uid, $sid, $f, $t, $source, mb_substr($reason, 0, 255) ?: null, $by]);
                }
            }
            $this->db->commit();
            return null;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Shift assignment failed: ' . $e->getMessage());
            return 'The shift could not be assigned.';
        }
    }

    public function assignmentHistory(?array $userIds, int $limit = 100): array {
        if ($userIds === []) { return []; }
        $in = $userIds === null ? '' : ' WHERE a.user_id IN (' . implode(',', array_map('intval', $userIds)) . ')';
        return $this->run("SELECT a.*, s.name AS shift_name, u.name AS employee_name, b.name AS assigned_by_name
                           FROM shift_assignments a JOIN shifts s ON s.shift_id = a.shift_id JOIN users u ON u.user_id = a.user_id
                           LEFT JOIN users b ON b.user_id = a.assigned_by{$in} ORDER BY a.assignment_id DESC LIMIT " . (int) $limit)->fetchAll(PDO::FETCH_OBJ);
    }

    // ---------------- Week-offs ----------------

    /** @param int[] $userIds @param int[] $days ISO weekdays */
    public function setWeekOff(array $userIds, array $days, string $from, ?string $to, string $reason, int $by): ?string {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (!$userIds) { return 'Select at least one employee.'; }
        if (!self::validRange($from, $to)) { return 'Enter a valid date range.'; }
        $csv = implode(',', RosterMap::parseDays(implode(',', $days)));
        $this->db->beginTransaction();
        try {
            foreach ($userIds as $uid) {
                $this->run('INSERT INTO employee_week_offs (user_id, days, effective_from, effective_to, reason, created_by) VALUES (?,?,?,?,?,?)',
                    [$uid, $csv, $from, $to, mb_substr($reason, 0, 255) ?: null, $by]);
            }
            $this->db->commit();
            return null;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log('Week-off change failed: ' . $e->getMessage());
            return 'The week-off could not be saved.';
        }
    }

    /** $type: 'week_off', 'working', or 'default' to remove the single-day override. */
    public function setDay(int $userId, string $date, string $type, string $reason, int $by): ?string {
        if (!self::validRange($date, null)) { return 'Enter a valid date.'; }
        if ($type === 'default') {
            $this->run('DELETE FROM attendance_day_overrides WHERE user_id = ? AND work_date = ?', [$userId, $date]);
            return null;
        }
        if (!in_array($type, ['week_off', 'working'], true)) { return 'Choose week off or working day.'; }
        $this->run('INSERT INTO attendance_day_overrides (user_id, work_date, day_type, reason, created_by) VALUES (?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE day_type = VALUES(day_type), reason = VALUES(reason), created_by = VALUES(created_by)',
            [$userId, $date, $type, mb_substr($reason, 0, 255) ?: null, $by]);
        return null;
    }

    public function weekOffHistory(int $limit = 50): array {
        return $this->run('SELECT w.*, u.name AS employee_name, b.name AS created_by_name FROM employee_week_offs w
                           JOIN users u ON u.user_id = w.user_id LEFT JOIN users b ON b.user_id = w.created_by
                           ORDER BY w.week_off_id DESC LIMIT ' . (int) $limit)->fetchAll(PDO::FETCH_OBJ);
    }

    /** Copy each scoped employee's previous-month shift & week-off roster into targetMonth (Y-m). */
    public function copyMonthRoster(string $targetMonth, ?array $userIds, int $by): array {
        $targetFrom = $targetMonth . '-01';
        $targetTo = date('Y-m-t', strtotime($targetFrom));
        $prevFrom = date('Y-m-01', strtotime($targetFrom . ' -1 month'));
        $prevTo = date('Y-m-t', strtotime($prevFrom));

        if ($userIds === null) {
            $ids = array_map('intval', $this->run("SELECT user_id FROM users WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        }
        $ids = array_values(array_filter($ids, fn($id) => $id > 0 && $id !== $by));
        if (!$ids) {
            return ['count' => 0, 'user_ids' => [], 'from' => $targetFrom, 'to' => $targetTo];
        }

        $prevMap = $this->map($ids, $prevFrom, $prevTo);
        $reason = 'Copied from ' . date('M Y', strtotime($prevFrom));
        $updated = [];
        foreach ($ids as $uid) {
            $shift = $prevMap->shift($uid, $prevTo);
            if (!empty($shift->shift_id)) {
                $this->assign([$uid], (int) $shift->shift_id, $targetFrom, $targetTo, 'roster', $reason, $by);
                $updated[$uid] = true;
            }
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $woRows = $this->run(
            "SELECT user_id, days FROM employee_week_offs
             WHERE user_id IN ({$in}) AND effective_from <= ? AND (effective_to IS NULL OR effective_to >= ?)
             ORDER BY week_off_id ASC",
            array_merge($ids, [$prevTo, $prevFrom])
        )->fetchAll(PDO::FETCH_OBJ);
        $latestWo = [];
        foreach ($woRows as $w) { $latestWo[(int) $w->user_id] = RosterMap::parseDays((string) $w->days); }
        foreach ($latestWo as $uid => $days) {
            $this->setWeekOff([$uid], $days, $targetFrom, $targetTo, $reason, $by);
            $updated[$uid] = true;
        }
        return ['count' => count($updated), 'user_ids' => array_keys($updated), 'from' => $targetFrom, 'to' => $targetTo];
    }

    // ---------------- Holidays ----------------

    public function holidays(int $year): array {
        return $this->run('SELECT * FROM holidays WHERE YEAR(holiday_date) = ? ORDER BY holiday_date', [$year])->fetchAll(PDO::FETCH_OBJ);
    }

    public function holidayDate(int $id): ?string {
        return $this->run('SELECT holiday_date FROM holidays WHERE holiday_id = ?', [$id])->fetchColumn() ?: null;
    }

    public function saveHoliday(string $name, string $date, bool $tentative = false): ?string {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || !self::validRange($date, null)) { return 'Enter a holiday name and a valid date.'; }
        $this->run('INSERT INTO holidays (holiday_name, holiday_date) VALUES (?, ?) ON DUPLICATE KEY UPDATE holiday_name = VALUES(holiday_name)', [$name, $date]);
        require_once APPROOT . '/models/LeavePolicy.php';
        if (LeavePolicy::rulesReady()) { $this->run('UPDATE holidays SET is_tentative = ? WHERE holiday_date = ?', [(int) $tentative, $date]); }
        return null;
    }

    public function deleteHoliday(int $id): void {
        $this->run('DELETE FROM holidays WHERE holiday_id = ?', [$id]);
    }
}
