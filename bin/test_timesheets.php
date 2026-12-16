<?php
/**
 * Timesheet Service — offline unit tests (no database).
 * Covers week bounds, duration parsing, entry validation, submission and review rules.
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/services/TimesheetService.php';

$passed = 0;
$failed = 0;

function ts_assert(bool $cond, string $label, int &$passed, int &$failed): void {
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "=================================================================\n";
echo "   TIMESHEET SERVICE UNIT TESTS                                   \n";
echo "=================================================================\n\n";

// ── Week bounds ────────────────────────────────────────────────────────────
echo "[TEST 1] Week bounds (Mon–Sun)\n";
ts_assert(TimesheetService::weekBounds('2026-12-16') === ['2026-12-14', '2026-12-20'], 'Wednesday maps to Mon 14 – Sun 20', $passed, $failed);
ts_assert(TimesheetService::weekBounds('2026-12-14') === ['2026-12-14', '2026-12-20'], 'Monday is its own week start', $passed, $failed);
ts_assert(TimesheetService::weekBounds('2026-12-20') === ['2026-12-14', '2026-12-20'], 'Sunday belongs to preceding Monday', $passed, $failed);
ts_assert(TimesheetService::weekBounds('2026-12-31') === ['2026-12-28', '2027-01-03'], 'Week spanning new year', $passed, $failed);
$dates = TimesheetService::weekDates('2026-12-14');
ts_assert(count($dates) === 7 && $dates[0] === '2026-12-14' && $dates[6] === '2026-12-20', 'weekDates returns 7 consecutive days', $passed, $failed);

// ── Duration parsing ───────────────────────────────────────────────────────
echo "[TEST 2] Duration parsing\n";
$cases = [
    '2:30' => 150, '0:45' => 45, '8:00' => 480, '2.5' => 150, '2,5' => 150, '2' => 120,
    '2h 30m' => 150, '2h' => 120, '45m' => 45, '1h15m' => 75, ' 3:15 ' => 195,
];
foreach ($cases as $in => $want) {
    ts_assert(TimesheetService::parseDuration((string) $in) === $want, "parseDuration('{$in}') === {$want}", $passed, $failed);
}
foreach (['', 'abc', '2:75', '-1', '1:2:3', 'h'] as $bad) {
    ts_assert(TimesheetService::parseDuration($bad) === null, "parseDuration('{$bad}') rejects", $passed, $failed);
}
ts_assert(TimesheetService::formatMinutes(150) === '2h 30m', 'formatMinutes 150', $passed, $failed);
ts_assert(TimesheetService::formatMinutes(120) === '2h', 'formatMinutes 120', $passed, $failed);
ts_assert(TimesheetService::formatMinutes(45) === '45m', 'formatMinutes 45', $passed, $failed);
ts_assert(TimesheetService::formatMinutes(-5) === '0m', 'formatMinutes clamps negatives', $passed, $failed);

// ── Entry validation ───────────────────────────────────────────────────────
echo "[TEST 3] Entry validation\n";
$today = '2026-12-16';
$ok = ['work_date' => '2026-12-15', 'project' => 'Raptor', 'task' => 'Build timesheets', 'minutes' => 240];
ts_assert(TimesheetService::validateEntry($ok, '2026-12-14', 0, $today) === null, 'valid entry passes', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['work_date' => '2026-12-13'] + $ok, '2026-12-14', 0, $today) !== null, 'date before week rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['work_date' => '2026-12-17'] + $ok, '2026-12-14', 0, $today) !== null, 'future date rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['work_date' => 'bad'] + $ok, '2026-12-14', 0, $today) !== null, 'malformed date rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['project' => '  '] + $ok, '2026-12-14', 0, $today) !== null, 'blank project rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['task' => ''] + $ok, '2026-12-14', 0, $today) !== null, 'blank task rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['minutes' => null] + $ok, '2026-12-14', 0, $today) !== null, 'missing duration rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['minutes' => 0] + $ok, '2026-12-14', 0, $today) !== null, 'zero duration rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['minutes' => 1500] + $ok, '2026-12-14', 0, $today) !== null, '>24h single entry rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry($ok, '2026-12-14', 1300, $today) !== null, 'daily total >24h rejected', $passed, $failed);
ts_assert(TimesheetService::validateEntry($ok, '2026-12-14', 1200, $today) === null, 'daily total exactly 24h allowed', $passed, $failed);
ts_assert(TimesheetService::validateEntry(['project' => str_repeat('x', 151)] + $ok, '2026-12-14', 0, $today) !== null, 'over-long project rejected', $passed, $failed);

// ── Submission & review rules ──────────────────────────────────────────────
echo "[TEST 4] Submission and review rules\n";
ts_assert(TimesheetService::isEditable('draft') && TimesheetService::isEditable('rejected'), 'draft/rejected editable', $passed, $failed);
ts_assert(!TimesheetService::isEditable('submitted') && !TimesheetService::isEditable('approved'), 'submitted/approved locked', $passed, $failed);
ts_assert(TimesheetService::validateSubmission('draft', 3) === null, 'draft with entries can submit', $passed, $failed);
ts_assert(TimesheetService::validateSubmission('rejected', 1) === null, 'rejected sheet can re-submit', $passed, $failed);
ts_assert(TimesheetService::validateSubmission('draft', 0) !== null, 'empty sheet cannot submit', $passed, $failed);
ts_assert(TimesheetService::validateSubmission('submitted', 3) !== null, 'already submitted cannot submit', $passed, $failed);
ts_assert(TimesheetService::validateSubmission('approved', 3) !== null, 'approved cannot submit', $passed, $failed);
ts_assert(TimesheetService::validateReview('submitted', 'approved', '', 5, 9) === null, 'manager can approve without comment', $passed, $failed);
ts_assert(TimesheetService::validateReview('submitted', 'rejected', 'Missing Friday', 5, 9) === null, 'reject with reason allowed', $passed, $failed);
ts_assert(TimesheetService::validateReview('submitted', 'rejected', '   ', 5, 9) !== null, 'reject without reason blocked', $passed, $failed);
ts_assert(TimesheetService::validateReview('submitted', 'approved', '', 5, 5) !== null, 'self-approval blocked', $passed, $failed);
ts_assert(TimesheetService::validateReview('draft', 'approved', '', 5, 9) !== null, 'cannot review a draft', $passed, $failed);
ts_assert(TimesheetService::validateReview('approved', 'rejected', 'x', 5, 9) !== null, 'cannot re-review approved', $passed, $failed);
ts_assert(TimesheetService::validateReview('submitted', 'maybe', '', 5, 9) !== null, 'unknown decision blocked', $passed, $failed);

echo "\n=================================================================\n";
echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "=================================================================\n";
exit($failed > 0 ? 1 : 0);
