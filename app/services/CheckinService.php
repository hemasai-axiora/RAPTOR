<?php
/**
 * Raptor CRM — Hourly Task Check-in & Project Rules
 * -------------------------------------------------------------------------
 * Pure (database-free) rules: when an employee is due for an hourly status
 * prompt, how much time to suggest, how a check-in is validated, and how a
 * check-in maps onto task status. Kept free of I/O so it can be unit tested.
 */

declare(strict_types=1);

class CheckinService {

    public const DEFAULT_INTERVAL_MINUTES = 60;
    public const MAX_CHECKIN_MINUTES = 720;        // one check-in can cover at most 12h
    public const WORK_STATUSES = ['in_progress', 'blocked', 'completed'];
    public const PROJECT_STATUSES = ['planning', 'active', 'on_hold', 'completed', 'cancelled'];

    /**
     * Is the employee due for an hourly check-in?
     *
     * @param string|null $loginAt      Attendance check-in time today (null = not checked in)
     * @param string|null $logoutAt     Attendance check-out time today (non-null = day finished)
     * @param string|null $lastCheckin  Most recent task check-in today
     * @param int         $openTasks    Number of open tasks assigned to the employee
     * @param string      $now          Current time (Y-m-d H:i:s), injectable for tests
     * @param string|null $snoozeUntil  Prompt suppressed until this time
     */
    public static function isDue(?string $loginAt, ?string $logoutAt, ?string $lastCheckin, int $openTasks, string $now, ?string $snoozeUntil = null, int $interval = self::DEFAULT_INTERVAL_MINUTES): bool {
        if ($loginAt === null || $loginAt === '' || ($logoutAt !== null && $logoutAt !== '')) {
            return false;
        }
        if ($openTasks < 1) {
            return false;
        }
        $nowTs = strtotime($now);
        if ($snoozeUntil !== null && $snoozeUntil !== '' && strtotime($snoozeUntil) > $nowTs) {
            return false;
        }
        // Measure from whichever is later: the last check-in or the start of the shift.
        $anchor = max(strtotime($loginAt), $lastCheckin ? strtotime($lastCheckin) : 0);
        return ($nowTs - $anchor) >= $interval * 60;
    }

    /**
     * Minutes to pre-fill in the prompt: time since the last check-in (or since check-in to work),
     * rounded to the nearest 5 and clamped to 5..180 so a forgotten afternoon isn't auto-claimed.
     */
    public static function suggestedMinutes(?string $loginAt, ?string $lastCheckin, string $now): int {
        $anchor = max($loginAt ? strtotime($loginAt) : 0, $lastCheckin ? strtotime($lastCheckin) : 0);
        if ($anchor <= 0) {
            return self::DEFAULT_INTERVAL_MINUTES;
        }
        $elapsed = (int) round((strtotime($now) - $anchor) / 60);
        $rounded = (int) (round($elapsed / 5) * 5);
        return max(5, min(180, $rounded));
    }

    /**
     * Validate a check-in.
     * @param array $c ['task_owner_id','user_id','task_status','work_status','progress','minutes','note']
     * @return string|null Error message, or null when valid
     */
    public static function validateCheckin(array $c): ?string {
        if ((int) ($c['task_owner_id'] ?? 0) !== (int) ($c['user_id'] ?? -1)) {
            return 'You can only update tasks assigned to you.';
        }
        if (($c['task_status'] ?? '') === 'completed') {
            return 'This task is already completed.';
        }
        if (!in_array($c['work_status'] ?? '', self::WORK_STATUSES, true)) {
            return 'Choose a status: in progress, blocked or completed.';
        }
        $progress = $c['progress'] ?? null;
        if (!is_int($progress) || $progress < 0 || $progress > 100) {
            return 'Progress must be between 0 and 100%.';
        }
        $minutes = $c['minutes'] ?? null;
        if (!is_int($minutes) || $minutes <= 0) {
            return 'Enter the time you spent, e.g. 1:00 or 45m.';
        }
        if ($minutes > self::MAX_CHECKIN_MINUTES) {
            return 'One update can cover at most 12 hours.';
        }
        if (mb_strlen(trim((string) ($c['note'] ?? ''))) < 3) {
            return 'Please describe what you worked on.';
        }
        return null;
    }

    /**
     * Task fields after a check-in.
     * @return array{status:string, progress:int}
     */
    public static function taskStateAfter(string $workStatus, int $progress): array {
        if ($workStatus === 'completed') {
            return ['status' => 'completed', 'progress' => 100];
        }
        // Blocked / in-progress work is never "completed", even at 100%.
        return ['status' => 'in_progress', 'progress' => min(99, max(0, $progress))];
    }

    /**
     * Validate project create/update input.
     * @param array $p ['name','status','start_date','end_date','budget_hours']
     */
    public static function validateProject(array $p): ?string {
        $name = trim((string) ($p['name'] ?? ''));
        if ($name === '' || !preg_match('/[\p{L}\p{N}]/u', $name)) {
            return 'Project name is required.';
        }
        if (mb_strlen($name) > 150) {
            return 'Project name is too long (150 characters max).';
        }
        if (!in_array($p['status'] ?? '', self::PROJECT_STATUSES, true)) {
            return 'Choose a valid project status.';
        }
        foreach (['start_date', 'end_date'] as $k) {
            $v = (string) ($p[$k] ?? '');
            if ($v !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || strtotime($v) === false)) {
                return 'Dates must be valid (YYYY-MM-DD).';
            }
        }
        if (!empty($p['start_date']) && !empty($p['end_date']) && $p['end_date'] < $p['start_date']) {
            return 'End date cannot be before the start date.';
        }
        $b = $p['budget_hours'] ?? null;
        if ($b !== null && $b !== '' && (!is_numeric($b) || (float) $b < 0 || (float) $b > 100000)) {
            return 'Budget hours must be a positive number.';
        }
        return null;
    }

    /** Percentage helper that never divides by zero; clamped 0..100. */
    public static function percent(float $part, float $whole): int {
        if ($whole <= 0) {
            return 0;
        }
        return (int) max(0, min(100, round($part / $whole * 100)));
    }
}
