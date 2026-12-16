<?php
/**
 * Projects & hourly task check-ins — offline unit tests (no database).
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/services/CheckinService.php';

$passed = 0;
$failed = 0;
function ci_assert(bool $cond, string $label, int &$passed, int &$failed): void {
    if ($cond) { $passed++; } else { $failed++; echo "  [FAIL] {$label}\n"; }
}

echo "=================================================================\n";
echo "   PROJECTS & HOURLY TASK CHECK-IN UNIT TESTS                     \n";
echo "=================================================================\n\n";

echo "[TEST 1] When is an hourly update due?\n";
$in = '2026-12-16 09:30:00';
ci_assert(!CheckinService::isDue(null, null, null, 3, '2026-12-16 11:00:00'), 'not checked in → never due', $passed, $failed);
ci_assert(!CheckinService::isDue($in, '2026-12-16 18:00:00', null, 3, '2026-12-16 19:00:00'), 'checked out → not due', $passed, $failed);
ci_assert(!CheckinService::isDue($in, null, null, 0, '2026-12-16 11:00:00'), 'no open tasks → not due', $passed, $failed);
ci_assert(!CheckinService::isDue($in, null, null, 2, '2026-12-16 10:15:00'), '45 min after check-in → not yet', $passed, $failed);
ci_assert(CheckinService::isDue($in, null, null, 2, '2026-12-16 10:30:00'), '60 min after check-in → due', $passed, $failed);
ci_assert(!CheckinService::isDue($in, null, '2026-12-16 10:40:00', 2, '2026-12-16 11:20:00'), '40 min after last update → not due', $passed, $failed);
ci_assert(CheckinService::isDue($in, null, '2026-12-16 10:40:00', 2, '2026-12-16 11:41:00'), '61 min after last update → due', $passed, $failed);
ci_assert(!CheckinService::isDue($in, null, null, 2, '2026-12-16 11:00:00', '2026-12-16 11:10:00'), 'snoozed → not due', $passed, $failed);
ci_assert(CheckinService::isDue($in, null, null, 2, '2026-12-16 11:15:00', '2026-12-16 11:10:00'), 'snooze expired → due', $passed, $failed);
ci_assert(CheckinService::isDue($in, null, null, 2, '2026-12-16 10:00:00', null, 30), 'custom 30-min interval', $passed, $failed);
// A check-in from before today's attendance check-in must not make the user look overdue.
ci_assert(!CheckinService::isDue($in, null, '2026-12-16 08:00:00', 2, '2026-12-16 10:00:00'), 'anchor is the later of check-in and last update', $passed, $failed);

echo "[TEST 2] Suggested minutes\n";
ci_assert(CheckinService::suggestedMinutes($in, null, '2026-12-16 10:32:00') === 60, '62 min → rounds to 60', $passed, $failed);
ci_assert(CheckinService::suggestedMinutes($in, '2026-12-16 10:30:00', '2026-12-16 11:18:00') === 50, '48 min since last update → 50', $passed, $failed);
ci_assert(CheckinService::suggestedMinutes($in, null, '2026-12-16 17:00:00') === 180, 'long gap clamps to 180', $passed, $failed);
ci_assert(CheckinService::suggestedMinutes($in, null, '2026-12-16 09:31:00') === 5, 'tiny gap floors at 5', $passed, $failed);
ci_assert(CheckinService::suggestedMinutes(null, null, '2026-12-16 09:31:00') === 60, 'no anchor → default 60', $passed, $failed);

echo "[TEST 3] Check-in validation\n";
$ok = ['task_owner_id' => 7, 'user_id' => 7, 'task_status' => 'in_progress', 'work_status' => 'in_progress', 'progress' => 40, 'minutes' => 60, 'note' => 'Built the API'];
ci_assert(CheckinService::validateCheckin($ok) === null, 'valid check-in passes', $passed, $failed);
ci_assert(CheckinService::validateCheckin(['user_id' => 8] + $ok) !== null, "can't update someone else's task", $passed, $failed);
ci_assert(CheckinService::validateCheckin(['task_status' => 'completed'] + $ok) !== null, "can't update a completed task", $passed, $failed);
ci_assert(CheckinService::validateCheckin(['work_status' => 'done'] + $ok) !== null, 'unknown status rejected', $passed, $failed);
ci_assert(CheckinService::validateCheckin(['progress' => 101] + $ok) !== null, 'progress > 100 rejected', $passed, $failed);
ci_assert(CheckinService::validateCheckin(['progress' => null] + $ok) !== null, 'missing progress rejected', $passed, $failed);
ci_assert(CheckinService::validateCheckin(['minutes' => null] + $ok) !== null, 'missing time rejected', $passed, $failed);
ci_assert(CheckinService::validateCheckin(['minutes' => 721] + $ok) !== null, '> 12h rejected', $passed, $failed);
ci_assert(CheckinService::validateCheckin(['note' => ' a '] + $ok) !== null, 'empty note rejected', $passed, $failed);

echo "[TEST 4] Task state after a check-in\n";
ci_assert(CheckinService::taskStateAfter('completed', 30) === ['status' => 'completed', 'progress' => 100], 'completed → 100%', $passed, $failed);
ci_assert(CheckinService::taskStateAfter('in_progress', 100) === ['status' => 'in_progress', 'progress' => 99], 'in progress never auto-completes', $passed, $failed);
ci_assert(CheckinService::taskStateAfter('blocked', 50) === ['status' => 'in_progress', 'progress' => 50], 'blocked keeps progress', $passed, $failed);

echo "[TEST 5] Project validation & percentages\n";
$p = ['name' => 'Website revamp', 'status' => 'active', 'start_date' => '2026-12-01', 'end_date' => '2027-01-31', 'budget_hours' => '120'];
ci_assert(CheckinService::validateProject($p) === null, 'valid project passes', $passed, $failed);
ci_assert(CheckinService::validateProject(['name' => '  '] + $p) !== null, 'blank name rejected', $passed, $failed);
ci_assert(CheckinService::validateProject(['status' => 'paused'] + $p) !== null, 'bad status rejected', $passed, $failed);
ci_assert(CheckinService::validateProject(['end_date' => '2026-11-01'] + $p) !== null, 'end before start rejected', $passed, $failed);
ci_assert(CheckinService::validateProject(['start_date' => '01/12/2026'] + $p) !== null, 'bad date format rejected', $passed, $failed);
ci_assert(CheckinService::validateProject(['budget_hours' => '-5'] + $p) !== null, 'negative budget rejected', $passed, $failed);
ci_assert(CheckinService::validateProject(['budget_hours' => ''] + $p) === null, 'empty budget allowed', $passed, $failed);
ci_assert(CheckinService::percent(3, 4) === 75 && CheckinService::percent(5, 0) === 0 && CheckinService::percent(9, 4) === 100, 'percent helper', $passed, $failed);

echo "\n=================================================================\n";
echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "=================================================================\n";
exit($failed > 0 ? 1 : 0);
