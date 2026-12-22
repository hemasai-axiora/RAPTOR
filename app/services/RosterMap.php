<?php
/**
 * RosterMap — answers "which shift, and is it a working day?" for any employee and date.
 *
 * The single source for the calendar, the muster, auto-absent, leave day counts and payroll LOP.
 * Pure: Roster::map() loads the rows, this class only resolves them.
 *
 * Shift:    newest assignment covering the date > team default > department default > organisation default
 * Day off:  single-day override > holiday > employee week-off > shift week-off > organisation week-off
 */
class RosterMap {
    private array $shifts;
    private array $assignments = [];
    private array $weekOffs = [];
    private array $overrides = [];
    private array $users = [];
    private array $holidays;
    private array $orgOff;
    private array $altSaturdays;
    private array $orgShift;

    /**
     * @param array<int, array> $shifts normalized shifts keyed by id
     * @param array $data keys: assignments, week_offs, overrides, users (row lists), holidays (date => name),
     *                    org_off (ISO weekdays), alt_saturdays (e.g. [1,3] = only those Saturdays are off), org_shift
     */
    public function __construct(array $shifts, array $data) {
        $this->shifts = $shifts;
        // Rows arrive in any order; sort so the newest (highest id) is checked first.
        foreach ($data['assignments'] ?? [] as $a) { $this->assignments[(int) $a->user_id][(int) $a->assignment_id] = $a; }
        foreach ($data['week_offs'] ?? [] as $w) { $this->weekOffs[(int) $w->user_id][(int) $w->week_off_id] = $w; }
        foreach ($this->assignments as &$list) { krsort($list); }
        unset($list);
        foreach ($this->weekOffs as &$list) { krsort($list); }
        unset($list);
        foreach ($data['overrides'] ?? [] as $o) { $this->overrides[(int) $o->user_id][substr((string) $o->work_date, 0, 10)] = $o->day_type; }
        foreach ($data['users'] ?? [] as $u) { $this->users[(int) $u->user_id] = $u; }
        $this->holidays = $data['holidays'] ?? [];
        $this->orgOff = $data['org_off'] ?? [6, 7];
        $this->altSaturdays = $data['alt_saturdays'] ?? [];
        $this->orgShift = $data['org_shift'];
    }

    public function shift(int $userId, string $date): array {
        $row = self::covering($this->assignments[$userId] ?? [], $date);
        if ($row && isset($this->shifts[(int) $row->shift_id])) {
            return $this->shifts[(int) $row->shift_id];
        }
        $u = $this->users[$userId] ?? null;
        foreach (['team_id', 'department'] as $key) {
            $value = $u->$key ?? null;
            if (!$value) { continue; }
            foreach ($this->shifts as $s) {
                if ($s['active'] && $s[$key] && strcasecmp(trim((string) $s[$key]), trim((string) $value)) === 0) {
                    return $s;
                }
            }
        }
        return $this->orgShift;
    }

    /** @return string|null 'week_off', 'holiday', or null for a working day */
    public function off(int $userId, string $date): ?string {
        $override = $this->overrides[$userId][$date] ?? null;
        if ($override === 'working') { return null; }
        if ($override === 'week_off') { return 'week_off'; }
        if (isset($this->holidays[$date])) { return 'holiday'; }

        $ts = strtotime($date);
        $iso = (int) date('N', $ts);
        $row = self::covering($this->weekOffs[$userId] ?? [], $date);
        if ($row) {
            return in_array($iso, self::parseDays($row->days), true) ? 'week_off' : null;
        }
        $shiftOff = $this->shift($userId, $date)['week_off_days'];
        if ($shiftOff !== null) {
            return in_array($iso, $shiftOff, true) ? 'week_off' : null;
        }
        if (!in_array($iso, $this->orgOff, true)) { return null; }
        if ($iso === 6 && $this->altSaturdays) {
            return in_array(intdiv((int) date('j', $ts) - 1, 7) + 1, $this->altSaturdays, true) ? 'week_off' : null;
        }
        return 'week_off';
    }

    public function holidayName(string $date): ?string {
        return $this->holidays[$date] ?? null;
    }

    /** @return array<string, bool> date => true when it is a working day */
    public function workingDays(int $userId, string $from, string $to): array {
        $out = [];
        for ($ts = strtotime($from); $ts <= strtotime($to); $ts = strtotime('+1 day', $ts)) {
            $d = date('Y-m-d', $ts);
            $out[$d] = $this->off($userId, $d) === null;
        }
        return $out;
    }

    /** @return int[] valid ISO weekdays; an empty string means none */
    public static function parseDays(?string $csv): array {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $csv)), fn($d) => $d >= 1 && $d <= 7)));
    }

    private static function covering(array $rowsNewestFirst, string $date): ?object {
        foreach ($rowsNewestFirst as $r) {
            if ($r->effective_from <= $date && ($r->effective_to === null || $r->effective_to >= $date)) {
                return $r;
            }
        }
        return null;
    }
}
