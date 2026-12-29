<?php
/**
 * Raptor CRM — Timesheet Service
 * -------------------------------------------------------------------------
 * Pure (database-free) rules for weekly timesheets: week boundaries,
 * duration parsing, entry validation and status transitions. Kept free of
 * I/O so it can be unit tested offline.
 */

declare(strict_types=1);

class TimesheetService {

    public const MAX_MINUTES_PER_DAY = 1440;   // hard ceiling: 24h
    public const MAX_MINUTES_PER_ENTRY = 1440;

    /** Statuses in which the employee may still add / edit / delete entries. */
    public const EDITABLE_STATUSES = ['draft', 'rejected'];

    /**
     * Monday–Sunday bounds of the week containing $date.
     * @return array{0:string,1:string} [week_start, week_end] as Y-m-d
     */
    public static function weekBounds(string $date): array {
        $ts = strtotime($date);
        if ($ts === false) {
            $ts = time();
        }
        $dow = (int) date('N', $ts); // 1 = Mon … 7 = Sun
        $start = strtotime('-' . ($dow - 1) . ' days', $ts);
        return [date('Y-m-d', $start), date('Y-m-d', strtotime('+6 days', $start))];
    }

    /** The 7 Y-m-d dates of the week starting at $weekStart. */
    public static function weekDates(string $weekStart): array {
        $out = [];
        $ts = strtotime($weekStart);
        for ($i = 0; $i < 7; $i++) {
            $out[] = date('Y-m-d', strtotime("+{$i} days", $ts));
        }
        return $out;
    }

    /**
     * Columns of a report: the 7 days of a week, or the Mon-Sun weeks of a month cut at the month's ends.
     * @return array<int, array{label: string, from: string, to: string}>
     */
    public static function reportColumns(string $period, string $date): array {
        if ($period !== 'month') {
            return array_map(fn($d) => ['label' => date('D j', strtotime($d)), 'from' => $d, 'to' => $d], self::weekDates(self::weekBounds($date)[0]));
        }
        $columns = [];
        $last = date('Y-m-t', strtotime($date));
        for ($from = date('Y-m-01', strtotime($date)); $from <= $last; $from = date('Y-m-d', strtotime($to . ' +1 day'))) {
            $to = min(self::weekBounds($from)[1], $last);
            $columns[] = ['label' => date('M j', strtotime($from)) . '-' . date('j', strtotime($to)), 'from' => $from, 'to' => $to];
        }
        return $columns;
    }

    /**
     * Pivot timesheet lines into groups (employee or project) with the other dimension as rows. All cells are minutes.
     * @param object[] $lines each with user_id, employee_name, project_id, project_name, work_date, minutes
     */
    public static function reportTable(array $lines, array $columns, string $group): array {
        $empty = array_fill(0, count($columns), 0);
        $table = ['groups' => [], 'cells' => $empty, 'total' => 0];
        foreach ($lines as $l) {
            $employee = ['u' . $l->user_id, $l->employee_name];
            $project = [$l->project_id ? 'p' . $l->project_id : 't' . mb_strtolower($l->project_name), $l->project_name];
            [$outer, $inner] = $group === 'project' ? [$project, $employee] : [$employee, $project];
            foreach ($columns as $i => $c) {
                if ($l->work_date < $c['from'] || $l->work_date > $c['to']) { continue; }
                $m = (int) $l->minutes;
                $g = &$table['groups'][$outer[0]];
                $g ??= ['name' => $outer[1], 'cells' => $empty, 'total' => 0, 'rows' => []];
                $g['rows'][$inner[0]] ??= ['name' => $inner[1], 'cells' => $empty, 'total' => 0];
                foreach ([&$table, &$g, &$g['rows'][$inner[0]]] as &$target) {
                    $target['cells'][$i] += $m;
                    $target['total'] += $m;
                }
                unset($g, $target);
            }
        }
        $byName = fn($a, $b) => strcasecmp($a['name'], $b['name']);
        uasort($table['groups'], $byName);
        foreach ($table['groups'] as &$g) { uasort($g['rows'], $byName); }
        return $table;
    }

    /**
     * Parse a duration typed by the employee into minutes.
     * Accepts "2:30", "2h 30m", "2h", "45m", "2.5" (hours), "2,5".
     * Returns null when the input cannot be understood.
     */
    public static function parseDuration(string $raw): ?int {
        $s = strtolower(trim($raw));
        if ($s === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2}):([0-5]\d)$/', $s, $m)) {
            return (int) $m[1] * 60 + (int) $m[2];
        }
        if (preg_match('/^(?:(\d{1,2})\s*h)?\s*(?:(\d{1,3})\s*m)?$/', $s, $m) && ($m[1] ?? '') . ($m[2] ?? '') !== '') {
            return (int) ($m[1] ?? 0) * 60 + (int) ($m[2] ?? 0);
        }
        $s = str_replace(',', '.', $s);
        if (preg_match('/^\d{1,2}(\.\d{1,2})?$/', $s)) {
            return (int) round((float) $s * 60);
        }
        return null;
    }

    /** Format minutes as "7h 30m". */
    public static function formatMinutes(int $minutes): string {
        $minutes = max(0, $minutes);
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        if ($h === 0) {
            return $m . 'm';
        }
        return $m === 0 ? $h . 'h' : $h . 'h ' . $m . 'm';
    }

    public static function isEditable(string $status): bool {
        return in_array($status, self::EDITABLE_STATUSES, true);
    }

    /**
     * Validate a single work entry.
     *
     * @param array  $e               ['work_date','project','task','minutes']
     * @param string $weekStart       Y-m-d Monday of the sheet
     * @param int    $otherMinutesDay Minutes already logged that day (excluding this entry)
     * @param string $today           Y-m-d "today", injectable for tests
     * @return string|null            Error message, or null when valid
     */
    public static function validateEntry(array $e, string $weekStart, int $otherMinutesDay, string $today): ?string {
        $date = (string) ($e['work_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            return 'Please choose a valid work date.';
        }
        [$ws, $we] = self::weekBounds($weekStart);
        if ($date < $ws || $date > $we) {
            return 'Work date must fall inside the selected week.';
        }
        if ($date > $today) {
            return 'You cannot log work for a future date.';
        }
        $project = trim((string) ($e['project'] ?? ''));
        $task    = trim((string) ($e['task'] ?? ''));
        if ($project === '' || $task === '') {
            return 'Project and task are required.';
        }
        if (mb_strlen($project) > 150 || mb_strlen($task) > 200) {
            return 'Project (150) or task (200) is too long.';
        }
        $minutes = $e['minutes'] ?? null;
        if (!is_int($minutes) || $minutes <= 0) {
            return 'Enter the time spent, e.g. 2:30 or 2.5.';
        }
        if ($minutes > self::MAX_MINUTES_PER_ENTRY) {
            return 'A single entry cannot exceed 24 hours.';
        }
        if ($otherMinutesDay + $minutes > self::MAX_MINUTES_PER_DAY) {
            return 'Total time logged for ' . date('D, M d', strtotime($date)) . ' cannot exceed 24 hours.';
        }
        return null;
    }

    /**
     * Whether a sheet may be submitted.
     * @return string|null Error message, or null when it can be submitted
     */
    public static function validateSubmission(string $status, int $entryCount): ?string {
        if (!self::isEditable($status)) {
            return 'This timesheet has already been submitted.';
        }
        if ($entryCount < 1) {
            return 'Add at least one work entry before submitting.';
        }
        return null;
    }

    /**
     * Whether a reviewer decision is valid.
     * @return string|null Error message, or null when allowed
     */
    public static function validateReview(string $status, string $decision, string $comments, int $ownerId, int $reviewerId): ?string {
        if ($ownerId === $reviewerId) {
            return 'You cannot review your own timesheet.';
        }
        if ($status !== 'submitted') {
            return 'Only submitted timesheets can be reviewed.';
        }
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            return 'Unknown review decision.';
        }
        if ($decision === 'rejected' && trim($comments) === '') {
            return 'Please give a reason when rejecting a timesheet.';
        }
        return null;
    }
}
