<?php
/**
 * AttendanceReportService — pure calendar maths for the Attendance Report.
 *
 * Builds per-employee and per-team summaries (working days, present, half days,
 * leaves, LOP, late logins, early logouts, worked hours, average in/out time)
 * from raw attendance rows, approved leave requests and the holiday calendar.
 * No database access, so it can be unit-tested directly.
 *
 * Day rules (one outcome per employee per working day):
 *   - Weekly-off days (default Sat+Sun, same as LeaveService) and holidays are not working days.
 *   - Days before the employee's joining date are not counted.
 *   - An attendance row wins over a leave request for the same day (the person actually logged in).
 *   - present / wfh = 1 present day · half_day = 0.5 present + 0.5 LOP · absent = 1 LOP
 *   - status 'leave' without a leave request = 1 paid leave day
 *   - approved leave: paid types → leave days; 'Unpaid Leave' / 'LOP' → LOP days; half-day request = 0.5
 *   - a past working day with nothing recorded = 'unmarked' (auto-absent has not run for it yet)
 */
class AttendanceReportService {

    public const UNPAID_LEAVE_TYPES = ['unpaid leave', 'unpaid', 'lop', 'loss of pay'];

    /**
     * @param array<int, object> $users       user_id, employee_name, employee_code, team_id, team_name, date_of_joining
     * @param array<int, object> $attendance  attendance rows (user_id, work_date, status, login_at, logout_at, worked_minutes, is_late, is_early_logout)
     * @param array<int, object> $leaves      approved leave_requests (user_id, leave_type, from_date, to_date, half_day)
     * @param string[]           $holidays    Y-m-d dates
     * @param int[]              $weeklyOff   ISO weekday numbers (1=Mon … 7=Sun)
     * @param array<int, array<string, bool>> $workingByUser user_id => date => working day (roster); overrides $holidays / $weeklyOff
     * @param array<int, array{leave:float, lop:float}> $deductions late / early logout deductions per user
     * @return array<int, array> user_id => summary
     */
    public static function summarize(array $users, array $attendance, array $leaves, array $holidays, array $weeklyOff, string $from, string $to, ?string $today = null, array $workingByUser = [], array $deductions = []): array {
        $today = $today ?? date('Y-m-d');
        $holidaySet = array_flip($holidays);
        $offSet = array_flip(array_map('intval', $weeklyOff));

        $days = [];
        for ($ts = strtotime($from); $ts <= strtotime($to); $ts = strtotime('+1 day', $ts)) {
            $d = date('Y-m-d', $ts);
            $days[$d] = !isset($offSet[(int) date('N', $ts)]) && !isset($holidaySet[$d]);
        }

        $attByUserDay = [];
        foreach ($attendance as $a) {
            $attByUserDay[(int) $a->user_id][(string) $a->work_date] = $a;
        }

        $leaveByUserDay = [];
        foreach ($leaves as $l) {
            $unpaid = isset($l->is_paid) ? !(int) $l->is_paid : in_array(strtolower(trim((string) $l->leave_type)), self::UNPAID_LEAVE_TYPES, true);
            $isHalf = !empty($l->half_day) && $l->from_date === $l->to_date;
            for ($ts = max(strtotime($l->from_date), strtotime($from)); $ts <= min(strtotime($l->to_date), strtotime($to)); $ts = strtotime('+1 day', $ts)) {
                $leaveByUserDay[(int) $l->user_id][date('Y-m-d', $ts)] = [
                    'type'   => (string) $l->leave_type,
                    'unpaid' => $unpaid,
                    'amount' => $isHalf ? 0.5 : 1.0,
                ];
            }
        }

        $out = [];
        foreach ($users as $u) {
            $uid = (int) $u->user_id;
            $joined = !empty($u->date_of_joining) ? substr((string) $u->date_of_joining, 0, 10) : null;
            $s = [
                'user_id' => $uid,
                'employee_name' => (string) ($u->employee_name ?? ''),
                'employee_code' => (string) ($u->employee_code ?? ''),
                'team_id' => isset($u->team_id) ? (int) $u->team_id : 0,
                'team_name' => (string) ($u->team_name ?? ''),
                'working_days' => 0, 'present_days' => 0.0, 'wfh_days' => 0, 'half_days' => 0,
                'absent_days' => 0, 'paid_leave_days' => 0.0, 'unpaid_leave_days' => 0.0, 'lop_days' => 0.0,
                'unmarked_days' => 0, 'upcoming_days' => 0, 'late_count' => 0, 'early_logout_count' => 0,
                'missed_logout_count' => 0, 'worked_minutes' => 0, 'overtime_minutes' => 0,
                'deduction_leave_days' => 0.0, 'deduction_lop_days' => 0.0, 'leave_by_type' => [],
                'avg_login' => null, 'avg_logout' => null, 'attendance_percent' => 0.0,
            ];
            $loginSecs = [];
            $logoutSecs = [];

            foreach ($days as $d => $isWorking) {
                if ($joined && $d < $joined) {
                    continue;
                }
                $a = $attByUserDay[$uid][$d] ?? null;
                $lv = $leaveByUserDay[$uid][$d] ?? null;
                $isWorking = $workingByUser[$uid][$d] ?? $isWorking;
                // A status HR set by hand counts even on a week off or holiday.
                $manual = $a && !empty($a->is_manual);
                if ($manual) { $isWorking = true; }

                // Login/logout stats count on any day the person actually logged in (incl. weekends).
                if ($a && !empty($a->login_at)) {
                    $s['worked_minutes'] += (int) ($a->worked_minutes ?? 0);
                    if (($a->ot_status ?? 'none') === 'approved') { $s['overtime_minutes'] += (int) ($a->overtime_minutes ?? 0); }
                    if (!empty($a->is_late) && empty($a->late_waived)) { $s['late_count']++; }
                    if (!empty($a->is_early_logout) && empty($a->early_waived)) { $s['early_logout_count']++; }
                    $loginSecs[] = self::secondsOfDay((string) $a->login_at);
                    if (!empty($a->logout_at)) {
                        $logoutSecs[] = self::secondsOfDay((string) $a->logout_at);
                    } elseif ($d < $today) {
                        $s['missed_logout_count']++;
                    }
                }

                if (!$isWorking) {
                    continue;
                }
                if ($d > $today) {
                    $s['upcoming_days']++;
                    continue;
                }
                $s['working_days']++;

                $status = $a ? strtolower((string) $a->status) : null;
                if (in_array($status, ['present', 'wfh', 'on_duty'], true)) {
                    $s['present_days'] += 1;
                    if ($status === 'wfh') { $s['wfh_days']++; }
                } elseif ($status === 'half_day') {
                    $s['half_days']++;
                    $s['present_days'] += 0.5;
                    if ($lv && !$lv['unpaid']) {
                        $s['paid_leave_days'] += 0.5; // half-day leave covers the other half
                        $s['leave_by_type'][$lv['type']] = ($s['leave_by_type'][$lv['type']] ?? 0) + 0.5;
                    } else {
                        $s['lop_days'] += 0.5;
                    }
                } elseif ($status === 'lop') {
                    $s['lop_days'] += 1;
                } elseif ($manual && $status === 'leave') {
                    // Set by HR: wins over any leave request for the day.
                    $type = !empty($a->leave_type) ? $a->leave_type : 'Leave';
                    $s['paid_leave_days'] += 1;
                    $s['leave_by_type'][$type] = ($s['leave_by_type'][$type] ?? 0) + 1;
                } elseif ($status === 'holiday' || $status === 'week_off') {
                    $s['working_days']--; // day off recorded on the attendance row
                } elseif ($status === 'absent' && ($manual || !$lv)) {
                    $s['absent_days']++;
                    $s['lop_days'] += 1;
                } elseif ($lv) {
                    // Approved leave (also overrides an auto-marked absent on the same day).
                    $amount = $lv['amount'];
                    if ($lv['unpaid']) {
                        $s['unpaid_leave_days'] += $amount;
                        $s['lop_days'] += $amount;
                    } else {
                        $s['paid_leave_days'] += $amount;
                    }
                    $s['leave_by_type'][$lv['type']] = ($s['leave_by_type'][$lv['type']] ?? 0) + $amount;
                    if ($amount < 1) {
                        // Half-day leave with no login on that day: the other half is LOP.
                        $s['lop_days'] += 0.5;
                    }
                } elseif ($status === 'leave') {
                    $s['paid_leave_days'] += 1;
                    $s['leave_by_type']['Leave'] = ($s['leave_by_type']['Leave'] ?? 0) + 1;
                } else {
                    $s['unmarked_days']++;
                }
            }

            $s['deduction_leave_days'] = (float) ($deductions[$uid]['leave'] ?? 0);
            $s['deduction_lop_days'] = (float) ($deductions[$uid]['lop'] ?? 0);
            $s['lop_days'] += $s['deduction_lop_days'];
            $s['avg_login'] = self::avgTime($loginSecs);
            $s['avg_logout'] = self::avgTime($logoutSecs);
            $s['attendance_percent'] = $s['working_days'] > 0
                ? round(($s['present_days'] + $s['paid_leave_days']) / $s['working_days'] * 100, 1)
                : 0.0;
            $out[$uid] = $s;
        }
        return $out;
    }

    /**
     * Roll employee summaries up to teams.
     * @return array<string, array> team name => totals (sorted by team name, 'No Team' last)
     */
    public static function teamRollup(array $summaries): array {
        $teams = [];
        $sumKeys = ['working_days', 'present_days', 'wfh_days', 'half_days', 'absent_days', 'paid_leave_days',
                    'unpaid_leave_days', 'lop_days', 'unmarked_days', 'late_count', 'early_logout_count',
                    'missed_logout_count', 'worked_minutes', 'overtime_minutes'];
        foreach ($summaries as $s) {
            $name = $s['team_name'] !== '' ? $s['team_name'] : 'No Team';
            if (!isset($teams[$name])) {
                $teams[$name] = ['team_name' => $name, 'team_id' => $s['team_id'], 'members' => 0] + array_fill_keys($sumKeys, 0);
            }
            $teams[$name]['members']++;
            foreach ($sumKeys as $k) {
                $teams[$name][$k] += $s[$k];
            }
        }
        foreach ($teams as &$t) {
            $t['attendance_percent'] = $t['working_days'] > 0
                ? round(($t['present_days'] + $t['paid_leave_days']) / $t['working_days'] * 100, 1)
                : 0.0;
        }
        unset($t);
        uksort($teams, fn($a, $b) => ($a === 'No Team') <=> ($b === 'No Team') ?: strcasecmp($a, $b));
        return $teams;
    }

    /** Working days in a range (weekly offs and holidays excluded). */
    public static function workingDates(string $from, string $to, array $holidays, array $weeklyOff): array {
        $holidaySet = array_flip($holidays);
        $offSet = array_flip(array_map('intval', $weeklyOff));
        $dates = [];
        for ($ts = strtotime($from); $ts <= strtotime($to); $ts = strtotime('+1 day', $ts)) {
            $d = date('Y-m-d', $ts);
            if (!isset($offSet[(int) date('N', $ts)]) && !isset($holidaySet[$d])) {
                $dates[] = $d;
            }
        }
        return $dates;
    }

    /** Parse the 'attendance.weekly_off' setting ("6,7") into ISO weekday numbers. */
    public static function parseWeeklyOff(?string $value): array {
        $days = array_values(array_filter(array_map('intval', explode(',', (string) $value)), fn($d) => $d >= 1 && $d <= 7));
        return $days ?: [6, 7];
    }

    public static function formatMinutes(int $minutes): string {
        return intdiv($minutes, 60) . 'h ' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT) . 'm';
    }

    private static function secondsOfDay(string $datetime): int {
        $ts = strtotime($datetime);
        return $ts === false ? 0 : ((int) date('G', $ts) * 3600 + (int) date('i', $ts) * 60 + (int) date('s', $ts));
    }

    private static function avgTime(array $secs): ?string {
        if (!$secs) {
            return null;
        }
        $avg = (int) round(array_sum($secs) / count($secs));
        return sprintf('%02d:%02d', intdiv($avg, 3600), intdiv($avg % 3600, 60));
    }
}
