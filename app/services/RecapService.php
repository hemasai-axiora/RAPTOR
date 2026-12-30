<?php
/**
 * RecapService — every number shown in the Monthly Recap.
 *
 * Sources of truth (so the recap always agrees with the rest of the app):
 *   - Days, late marks, average in/out → AttendanceReportService (same rules as the Attendance Report)
 *   - Hours   → attendance.worked_minutes (breaks removed at check-out); timesheet hours are shown separately
 *   - Tasks   → tasks.completed_at · Meetings → completed meetings assigned to the employee
 *   - Score   → the performance snapshot of exactly this month, never another period
 *
 * A figure that cannot be read is null (shown as "—"), never a made-up 0.
 * The static methods are pure so they can be unit-tested without a database.
 */
class RecapService {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    // ---------------- Pure rules ----------------

    /**
     * Reporting window for a month. A running month stops at today and is compared with the
     * same number of days of the previous month, so a half-finished month never looks like a drop.
     * Invalid or future months fall back to the current month.
     */
    public static function period(?string $month, string $today): array {
        $current = substr($today, 0, 7);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month) || $month > $current) {
            $month = $current;
        }
        $start = "{$month}-01";
        $monthEnd = date('Y-m-t', strtotime($start));
        $running = $month === $current && $today < $monthEnd;
        $prevStart = date('Y-m-01', strtotime("{$start} -1 month"));
        $prevEnd = date('Y-m-t', strtotime($prevStart));
        if ($running) {
            $prevEnd = min($prevEnd, substr($prevStart, 0, 8) . substr($today, 8, 2));
        }
        return [
            'month' => $month, 'start' => $start, 'month_end' => $monthEnd,
            'end' => $running ? $today : $monthEnd, 'is_running' => $running,
            'prev_start' => $prevStart, 'prev_end' => $prevEnd,
        ];
    }

    /** Minutes per 7-day block (1–7, 8–14, …) and the busiest block; null when nothing was clocked. */
    public static function weeks(array $rows, string $monthEnd): array {
        $last = (int) substr($monthEnd, 8, 2);
        $weeks = [];
        for ($d = 1, $n = 1; $d <= $last; $d += 7, $n++) {
            $weeks[$n] = ['from' => $d, 'to' => min($d + 6, $last), 'minutes' => 0, 'days' => 0];
        }
        foreach ($rows as $r) {
            if (empty($r->login_at)) { continue; }
            $n = intdiv((int) substr((string) $r->work_date, 8, 2) - 1, 7) + 1;
            $weeks[$n]['minutes'] += (int) $r->worked_minutes;
            $weeks[$n]['days']++;
        }
        $max = max(array_column($weeks, 'minutes'));
        return ['weeks' => $weeks, 'busiest' => $max > 0 ? array_search($max, array_column($weeks, 'minutes'), true) + 1 : null];
    }

    /** Login count, on-time rate, longest on-time run (in days logged in) and the longest day. */
    public static function punctuality(array $rows): array {
        $logins = $late = $run = $best = 0;
        $longest = null;
        usort($rows, fn($a, $b) => strcmp((string) $a->work_date, (string) $b->work_date));
        foreach ($rows as $r) {
            if (empty($r->login_at)) { continue; }
            $logins++;
            if (!empty($r->is_late) && empty($r->late_waived)) {
                $late++;
                $run = 0;
            } else {
                $best = max($best, ++$run);
            }
            if ((int) $r->worked_minutes > ($longest['minutes'] ?? 0)) {
                $longest = ['date' => substr((string) $r->work_date, 0, 10), 'minutes' => (int) $r->worked_minutes];
            }
        }
        return [
            'logins' => $logins, 'late' => $late, 'streak' => $best, 'longest_day' => $longest,
            'on_time_percent' => $logins ? (int) floor(($logins - $late) / $logins * 100) : null,
        ];
    }

    /**
     * One state per calendar day: present, half, leave, absent, holiday, off, unmarked, upcoming or na (before joining).
     * @param array<string, bool>   $working  date => working day
     * @param array<string, string> $holidays date => name
     */
    public static function calendar(array $rows, array $leaves, array $working, array $holidays, string $today, ?string $joined = null): array {
        $byDay = [];
        foreach ($rows as $r) { $byDay[substr((string) $r->work_date, 0, 10)] = $r; }
        $out = [];
        foreach ($working as $d => $isWorking) {
            $r = $byDay[$d] ?? null;
            $status = $r ? strtolower((string) $r->status) : '';
            $onLeave = false;
            foreach ($leaves as $l) {
                if (substr((string) $l->from_date, 0, 10) <= $d && substr((string) $l->to_date, 0, 10) >= $d) { $onLeave = true; }
            }
            $manual = $r && !empty($r->is_manual);
            if ($joined && $d < $joined) {
                $state = 'na';
            } elseif ($r && !empty($r->login_at) && $status === 'half_day') {
                $state = 'half';
            } elseif ($r && !empty($r->login_at) && !in_array($status, ['half_day', 'absent', 'leave', 'lop'], true)) {
                $state = 'present';
            } elseif (!$isWorking && !$manual) {
                $state = isset($holidays[$d]) ? 'holiday' : 'off';
            } elseif ($d > $today) {
                $state = 'upcoming';
            } elseif (in_array($status, ['present', 'wfh', 'on_duty'], true)) {
                $state = 'present';
            } elseif ($status === 'half_day') {
                $state = 'half';
            } elseif ($status === 'holiday' || $status === 'week_off') {
                $state = $status === 'holiday' ? 'holiday' : 'off';
            } elseif ($status === 'leave' || ($onLeave && !($manual && in_array($status, ['absent', 'lop'], true)))) {
                $state = 'leave';
            } elseif ($status === 'absent' || $status === 'lop') {
                $state = 'absent';
            } else {
                $state = 'unmarked';
            }
            $out[$d] = [
                'state' => $state, 'minutes' => $r ? (int) $r->worked_minutes : 0,
                'late' => $r && !empty($r->login_at) && !empty($r->is_late) && empty($r->late_waived),
                'holiday' => $holidays[$d] ?? null,
                'extra' => !$isWorking && $r && !empty($r->login_at),
            ];
        }
        return $out;
    }

    /**
     * Standing among everyone scored for the period. Equal scores share a rank.
     * @param object[] $scores rows with user_id, overall_score, scoring_profile_id
     */
    public static function standing(array $scores, int $uid): ?array {
        $mine = null;
        foreach ($scores as $s) {
            if ((int) $s->user_id === $uid) { $mine = $s; }
        }
        if (!$mine) { return null; }
        $rankIn = function (array $rows) use ($mine): int {
            return 1 + count(array_filter($rows, fn($s) => (float) $s->overall_score > (float) $mine->overall_score));
        };
        $peers = array_filter($scores, fn($s) => ($s->scoring_profile_id ?? null) == ($mine->scoring_profile_id ?? null));
        $total = count($scores);
        $rank = $rankIn($scores);
        return [
            'row' => $mine, 'rank' => $rank, 'total' => $total,
            'score' => (float) $mine->overall_score,
            'top' => max(array_map(fn($s) => (float) $s->overall_score, $scores)),
            'average' => array_sum(array_map(fn($s) => (float) $s->overall_score, $scores)) / $total,
            'position' => $total > 1 ? ($total - $rank) / ($total - 1) * 100 : 100.0,
            'profile_rank' => $rankIn($peers), 'profile_total' => count($peers),
            'profile_name' => (string) ($mine->profile_name ?? ''),
        ];
    }

    /** @return array<int, array{0:string,1:string,2:string}> icon, title, reason — only what was really earned */
    public static function badges(array $m): array {
        $out = [];
        if ($m['working_days'] >= 5 && $m['present_days'] >= $m['working_days']) {
            $out[] = ['fa-calendar-check', 'Full house', "Present all {$m['working_days']} working days"];
        }
        if ($m['logins'] >= 5 && $m['late'] === 0) {
            $out[] = ['fa-stopwatch', 'Always on time', "{$m['logins']} logins, no late marks"];
        } elseif ($m['streak'] >= 5) {
            $out[] = ['fa-fire', 'On a roll', "{$m['streak']} on-time logins in a row"];
        }
        if ((int) $m['tasks_completed'] >= 3 && $m['tasks_on_time'] === $m['tasks_completed']) {
            $out[] = ['fa-bullseye', 'Deadline keeper', "All {$m['tasks_completed']} tasks finished on time"];
        }
        if ($m['worked_minutes'] >= 6000) {
            $out[] = ['fa-hourglass-half', 'Century club', intdiv($m['worked_minutes'], 60) . ' hours clocked'];
        }
        if ((int) $m['checkins'] >= 50) {
            $out[] = ['fa-bolt', 'Always in the loop', "{$m['checkins']} hourly updates"];
        }
        return $out;
    }

    // ---------------- Data ----------------

    /** All figures for one employee between two dates. */
    public function metrics(int $uid, string $from, string $to, ?string $joined, string $today): array {
        $rows = $this->all('SELECT * FROM attendance WHERE user_id = ? AND work_date BETWEEN ? AND ? ORDER BY work_date', [$uid, $from, $to]) ?? [];
        $attendance = new Attendance();
        $leaves = $attendance->getApprovedLeaves($from, $to, [$uid]);
        $working = (new Roster())->map([$uid], $from, $to)->workingDays($uid, $from, $to);
        $summary = AttendanceReportService::summarize(
            [(object) ['user_id' => $uid, 'date_of_joining' => $joined]],
            $rows, $leaves, $attendance->getHolidayDates($from, $to), $attendance->getWeeklyOff(),
            $from, $to, $today, [$uid => $working]
        )[$uid];

        $window = [$uid, "{$from} 00:00:00", "{$to} 23:59:59"];
        $tasks = $this->all("SELECT COUNT(*) AS done, COALESCE(SUM(completed_at <= deadline), 0) AS on_time, COALESCE(SUM(priority = 'high'), 0) AS high
                             FROM tasks WHERE assigned_to_user_id = ? AND COALESCE(is_archived, 0) = 0
                               AND status = 'completed' AND completed_at BETWEEN ? AND ?", $window)[0] ?? null;

        return self::punctuality($rows) + [
            'rows' => $rows, 'leaves' => $leaves, 'summary' => $summary,
            'present_days' => $summary['present_days'], 'working_days' => $summary['working_days'],
            'worked_minutes' => $summary['worked_minutes'],
            'timesheet_minutes' => $this->count("SELECT COALESCE(SUM(te.minutes), 0) FROM timesheet_entries te JOIN timesheets ts ON ts.timesheet_id = te.timesheet_id
                                                 WHERE ts.user_id = ? AND ts.status <> 'rejected' AND te.work_date BETWEEN ? AND ?", [$uid, $from, $to]),
            'tasks_completed' => $tasks ? (int) $tasks->done : null,
            'tasks_on_time' => $tasks ? (int) $tasks->on_time : null,
            'tasks_high' => $tasks ? (int) $tasks->high : null,
            'checkins' => $this->count('SELECT COUNT(*) FROM task_checkins WHERE user_id = ? AND created_at BETWEEN ? AND ?', $window),
            'meetings' => $this->count("SELECT COUNT(*) FROM meetings WHERE assigned_to_user_id = ? AND status = 'completed' AND scheduled_start BETWEEN ? AND ?", $window),
        ];
    }

    public function profile(int $uid): ?object {
        return $this->all("SELECT u.name, COALESCE(e.job_title, r.role_name) AS job_title, COALESCE(e.profile_photo, '') AS photo,
                                  e.team_id, t.name AS team_name, COALESCE(e.date_of_joining, e.hire_date) AS joined
                           FROM users u JOIN roles r ON u.role_id = r.role_id
                           LEFT JOIN employees e ON e.user_id = u.user_id
                           LEFT JOIN teams t ON t.team_id = e.team_id
                           WHERE u.user_id = ? LIMIT 1", [$uid])[0] ?? null;
    }

    /** @return array<string, string> date => holiday name */
    public function holidays(string $from, string $to): array {
        $out = [];
        foreach ($this->all('SELECT holiday_date, holiday_name FROM holidays WHERE holiday_date BETWEEN ? AND ?', [$from, $to]) ?? [] as $h) {
            $out[substr((string) $h->holiday_date, 0, 10)] = (string) $h->holiday_name;
        }
        return $out;
    }

    /** Where the logged time went: top projects from the timesheet (rejected sheets excluded). */
    public function topProjects(int $uid, string $from, string $to, int $limit = 4): array {
        return $this->all("SELECT te.project AS name, SUM(te.minutes) AS minutes
                           FROM timesheet_entries te JOIN timesheets ts ON ts.timesheet_id = te.timesheet_id
                           WHERE ts.user_id = ? AND ts.status <> 'rejected' AND te.work_date BETWEEN ? AND ?
                           GROUP BY te.project ORDER BY minutes DESC, te.project LIMIT " . max(1, $limit), [$uid, $from, $to]) ?? [];
    }

    /** People who logged work on the same projects in the period, most time first. */
    public function collaborators(int $uid, string $from, string $to, int $limit = 3): array {
        $a = "{$from} 00:00:00";
        $b = "{$to} 23:59:59";
        return $this->all("SELECT u.user_id, u.name, COALESCE(e.job_title, r.role_name) AS job_title, COALESCE(e.profile_photo, '') AS photo,
                                  COUNT(DISTINCT c.project_id) AS shared_projects, SUM(c.minutes) AS minutes
                           FROM task_checkins c
                           JOIN users u ON u.user_id = c.user_id AND u.status = 'active' AND COALESCE(u.is_archived, 0) = 0
                           JOIN roles r ON r.role_id = u.role_id
                           LEFT JOIN employees e ON e.user_id = u.user_id
                           WHERE c.user_id <> ? AND c.created_at BETWEEN ? AND ?
                             AND c.project_id IN (SELECT project_id FROM task_checkins WHERE user_id = ? AND project_id IS NOT NULL AND created_at BETWEEN ? AND ?)
                           GROUP BY u.user_id, u.name, e.job_title, r.role_name, e.profile_photo
                           ORDER BY shared_projects DESC, minutes DESC, u.name LIMIT " . max(1, $limit), [$uid, $a, $b, $uid, $a, $b]) ?? [];
    }

    public function teammates(int $uid, int $teamId, int $limit = 3): array {
        return $this->all("SELECT u.user_id, u.name, COALESCE(e.job_title, r.role_name) AS job_title, COALESCE(e.profile_photo, '') AS photo
                           FROM users u JOIN roles r ON u.role_id = r.role_id JOIN employees e ON e.user_id = u.user_id
                           WHERE e.team_id = ? AND u.user_id <> ? AND u.status = 'active' AND COALESCE(u.is_archived, 0) = 0
                           ORDER BY u.name LIMIT " . max(1, $limit), [$teamId, $uid]) ?? [];
    }

    /** When the month's score snapshot was last written (null = never). */
    public function scoredAt(string $start, string $monthEnd): ?string {
        $rows = $this->all("SELECT MAX(computed_at) AS at FROM performance_scores WHERE period = 'monthly' AND start_date = ? AND end_date = ?", [$start, $monthEnd]);
        return $rows[0]->at ?? null;
    }

    private function count(string $sql, array $params): ?int {
        $rows = $this->all($sql, $params);
        return $rows === null ? null : (int) current((array) $rows[0]);
    }

    /** @return object[]|null null when the query failed; the failure is logged, not hidden */
    private function all(string $sql, array $params): ?array {
        try {
            $s = $this->db->prepare($sql);
            $s->execute($params);
            return $s->fetchAll(PDO::FETCH_OBJ);
        } catch (Throwable $e) {
            error_log('Monthly Recap query failed: ' . $e->getMessage());
            return null;
        }
    }
}
