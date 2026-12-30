<?php
/**
 * Monthly Recap regression tests (offline, no database).
 *  - Month window: running month vs same days last month, bad/future months
 *  - Weekly hours, on-time rate and streak, longest day
 *  - Calendar day states, shared ranks, badges only when earned
 *  - Source guards for the bugs the first version shipped with
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/services/RecapService.php';

$passed = 0;
$failed = 0;
function rc_assert(bool $cond, string $label, int &$passed, int &$failed): void {
    if ($cond) { $passed++; } else { $failed++; echo "  [FAIL] {$label}\n"; }
}
function rc_row(string $date, string $status, int $mins, bool $login = true, int $late = 0, int $waived = 0): object {
    return (object) ['work_date' => $date, 'status' => $status, 'login_at' => $login ? "$date 09:30:00" : null,
        'worked_minutes' => $mins, 'is_late' => $late, 'late_waived' => $waived, 'is_manual' => 0];
}

echo "=== MONTHLY RECAP TESTS ===\n";

// ─── Period ───
$p = RecapService::period('2026-12', '2026-12-30');
rc_assert($p['is_running'] && $p['end'] === '2026-12-30' && $p['prev_start'] === '2026-11-01' && $p['prev_end'] === '2026-11-30', 'running month stops today', $passed, $failed);
$p = RecapService::period('2026-12', '2026-12-10');
rc_assert($p['prev_end'] === '2026-11-10', 'compared with the same days last month', $passed, $failed);
$p = RecapService::period('2027-03', '2027-03-30');
rc_assert($p['prev_end'] === '2027-02-28', 'previous month shorter than today', $passed, $failed);
$p = RecapService::period('2026-10', '2026-12-10');
rc_assert(!$p['is_running'] && $p['end'] === '2026-10-31' && $p['prev_end'] === '2026-09-30', 'past month is whole', $passed, $failed);
foreach (['2026-13', '2027-01', 'abc', '', null] as $bad) {
    rc_assert(RecapService::period($bad, '2026-12-10')['month'] === '2026-12', 'falls back to current month: ' . var_export($bad, true), $passed, $failed);
}

// ─── Weeks: most hours wins, not most days ───
$rows = [rc_row('2026-12-01', 'present', 300), rc_row('2026-12-02', 'present', 300), rc_row('2026-12-03', 'present', 300),
    rc_row('2026-12-08', 'present', 600, true, 1), rc_row('2026-12-09', 'present', 660, true, 1, 1), rc_row('2026-12-10', 'absent', 0, false)];
$w = RecapService::weeks($rows, '2026-12-31');
rc_assert($w['busiest'] === 2 && $w['weeks'][1]['minutes'] === 900 && $w['weeks'][2]['minutes'] === 1260, 'busiest week is by hours', $passed, $failed);
rc_assert(count($w['weeks']) === 5 && $w['weeks'][5]['from'] === 29 && $w['weeks'][5]['to'] === 31, 'last block ends with the month', $passed, $failed);
rc_assert(count(RecapService::weeks([], '2027-02-28')['weeks']) === 4 && RecapService::weeks([], '2027-02-28')['busiest'] === null, 'February has 4 blocks; no hours = no busiest week', $passed, $failed);

// ─── Punctuality ───
$t = RecapService::punctuality(array_reverse($rows));
rc_assert($t['logins'] === 5 && $t['late'] === 1 && $t['on_time_percent'] === 80, 'waived late is not late; absent is not a login', $passed, $failed);
rc_assert($t['streak'] === 3 && $t['longest_day'] === ['date' => '2026-12-09', 'minutes' => 660], 'streak and longest day', $passed, $failed);
rc_assert(RecapService::punctuality([])['on_time_percent'] === null, 'no logins = no percentage', $passed, $failed);

// ─── Calendar ───
$working = ['2026-12-01' => true, '2026-12-02' => true, '2026-12-03' => true, '2026-12-04' => false, '2026-12-05' => false, '2026-12-06' => false, '2026-12-07' => true, '2026-12-08' => true, '2026-12-09' => true];
$c = RecapService::calendar(
    [rc_row('2026-12-02', 'half_day', 200), rc_row('2026-12-03', 'absent', 0, false), rc_row('2026-12-06', 'present', 240)],
    [(object) ['from_date' => '2026-12-03', 'to_date' => '2026-12-03']], $working, ['2026-12-04' => 'Test Day'], '2026-12-08', '2026-12-02');
rc_assert(array_column($c, 'state') === ['na', 'half', 'leave', 'holiday', 'off', 'present', 'unmarked', 'unmarked', 'upcoming'], 'calendar states', $passed, $failed);

rc_assert(array_keys(array_filter($c, fn($d) => $d['extra'])) === ['2026-12-06'], 'login on a day off is flagged', $passed, $failed);

// ─── Standing ───
$s = fn($id, $score, $prof) => (object) ['user_id' => $id, 'overall_score' => (string) $score, 'scoring_profile_id' => $prof, 'profile_name' => 'IT'];
$list = [$s(1, 90, 1), $s(2, 80, 1), $s(3, 80, 2), $s(4, 60, 2)];
rc_assert(RecapService::standing($list, 3)['rank'] === 2 && RecapService::standing($list, 2)['rank'] === 2 && RecapService::standing($list, 4)['rank'] === 4, 'equal scores share a rank', $passed, $failed);
rc_assert(RecapService::standing($list, 3)['profile_rank'] === 1 && RecapService::standing($list, 3)['profile_total'] === 2, 'rank within the scoring profile', $passed, $failed);
rc_assert(RecapService::standing($list, 1)['position'] == 100 && RecapService::standing($list, 4)['position'] == 0, 'track position is not clamped', $passed, $failed);
rc_assert(RecapService::standing($list, 9) === null && RecapService::standing([], 1) === null, 'not scored = no standing', $passed, $failed);

// ─── Badges ───
$none = ['working_days' => 20, 'present_days' => 12.5, 'logins' => 13, 'late' => 4, 'streak' => 3, 'tasks_completed' => 5, 'tasks_on_time' => 4, 'worked_minutes' => 5999, 'checkins' => null];
rc_assert(RecapService::badges($none) === [], 'nothing earned = no badges', $passed, $failed);
$all = ['present_days' => 20.0, 'late' => 0, 'tasks_on_time' => 5, 'worked_minutes' => 6000, 'checkins' => 50] + $none;
rc_assert(count(RecapService::badges($all)) === 5, 'all badges earned', $passed, $failed);

// ─── Source guards ───
$src = file_get_contents(__DIR__ . '/../app/services/RecapService.php');
$ctl = file_get_contents(__DIR__ . '/../app/controllers/RecapController.php');
rc_assert(strpos($src, 'meeting_date') === false && strpos($src, 'assigned_to_user_id = ? AND status = \'completed\' AND scheduled_start') !== false, 'meetings use the real columns', $passed, $failed);
rc_assert(strpos($src, 'TIMESTAMPDIFF') === false && strpos($src, 'AttendanceReportService::summarize') !== false, 'days and hours follow the Attendance Report', $passed, $failed);
rc_assert(strpos($ctl, "getScores('monthly', \$p['start'], \$p['month_end'])") !== false, 'score is read for exactly the chosen month', $passed, $failed);

echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
