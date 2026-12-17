<?php
/**
 * Work Board (Kanban) — offline unit tests for TaskBoardService (no database).
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/services/TaskBoardService.php';

$passed = 0;
$failed = 0;
function wb_assert(bool $cond, string $label, int &$passed, int &$failed): void {
    if ($cond) { $passed++; } else { $failed++; echo "  [FAIL] {$label}\n"; }
}

echo "=================================================================\n";
echo "   WORK BOARD (KANBAN) UNIT TESTS                                \n";
echo "=================================================================\n\n";

echo "[TEST 1] Column ↔ legacy status mapping\n";
wb_assert(TaskBoardService::legacyStatus('backlog') === 'pending', 'backlog → pending', $passed, $failed);
wb_assert(TaskBoardService::legacyStatus('todo') === 'pending', 'todo → pending', $passed, $failed);
wb_assert(TaskBoardService::legacyStatus('in_progress') === 'in_progress', 'in_progress → in_progress', $passed, $failed);
wb_assert(TaskBoardService::legacyStatus('in_review') === 'in_progress', 'in_review → in_progress', $passed, $failed);
wb_assert(TaskBoardService::legacyStatus('done') === 'completed', 'done → completed', $passed, $failed);
wb_assert(TaskBoardService::column('in_review', 'in_progress') === 'in_review', 'board_status kept while consistent', $passed, $failed);
wb_assert(TaskBoardService::column('backlog', 'pending') === 'backlog', 'backlog kept while pending', $passed, $failed);
wb_assert(TaskBoardService::column('in_review', 'completed') === 'done', 'status completed elsewhere → done', $passed, $failed);
wb_assert(TaskBoardService::column('done', 'in_progress') === 'in_progress', 'review rejected elsewhere → in progress', $passed, $failed);
wb_assert(TaskBoardService::column(null, 'pending') === 'todo', 'legacy task with no board_status → todo', $passed, $failed);
wb_assert(TaskBoardService::column('bogus', 'pending') === 'todo', 'unknown board_status ignored', $passed, $failed);
wb_assert(TaskBoardService::isColumn('in_review') && !TaskBoardService::isColumn('cancelled'), 'isColumn', $passed, $failed);

echo "[TEST 2] Review status after a move\n";
wb_assert(TaskBoardService::reviewStatusFor('done', 'not_submitted') === 'pending_review', 'done submits for review', $passed, $failed);
wb_assert(TaskBoardService::reviewStatusFor('done', 'approved') === 'approved', 'done keeps an approval', $passed, $failed);
wb_assert(TaskBoardService::reviewStatusFor('in_review', 'rejected') === 'pending_review', 'in review resubmits', $passed, $failed);
wb_assert(TaskBoardService::reviewStatusFor('todo', 'pending_review') === 'not_submitted', 'moving back withdraws review', $passed, $failed);

echo "[TEST 3] Issue keys & initials\n";
wb_assert(TaskBoardService::keyPrefix('RAP-01', 'Raptor') === 'RAP', 'code RAP-01 → RAP', $passed, $failed);
wb_assert(TaskBoardService::keyPrefix('acm142', null) === 'ACM', 'code acm142 → ACM', $passed, $failed);
wb_assert(TaskBoardService::keyPrefix('2027', null) === '2027', 'numeric code kept', $passed, $failed);
wb_assert(TaskBoardService::keyPrefix(null, 'Website Revamp') === 'WR', 'name initials', $passed, $failed);
wb_assert(TaskBoardService::keyPrefix('', 'Payroll') === 'PAY', 'single word → first 3 letters', $passed, $failed);
wb_assert(TaskBoardService::keyPrefix(null, null) === 'TSK', 'individual task → TSK', $passed, $failed);
wb_assert(TaskBoardService::issueKey('API', 'API Platform', 142) === 'API-142', 'issueKey', $passed, $failed);
wb_assert(TaskBoardService::initials('Priya Sharma') === 'PS', 'initials two words', $passed, $failed);
wb_assert(TaskBoardService::initials('akash') === 'A', 'initials one word', $passed, $failed);
wb_assert(TaskBoardService::initials('  ') === '?', 'initials empty', $passed, $failed);

echo "[TEST 4] Live \"Working\" badge\n";
$now = '2026-12-17 13:00:00';
wb_assert(TaskBoardService::isWorking('in_progress', '2026-12-17 12:10:00', '2026-12-17 09:00:00', $now), 'check-in 50 min ago → working', $passed, $failed);
wb_assert(!TaskBoardService::isWorking('in_progress', '2026-12-17 11:30:00', '2026-12-17 09:00:00', $now), 'check-in 90 min ago → idle', $passed, $failed);
wb_assert(TaskBoardService::isWorking('in_progress', null, '2026-12-17 12:50:00', $now), 'moved 10 min ago → working', $passed, $failed);
wb_assert(!TaskBoardService::isWorking('in_review', '2026-12-17 12:55:00', '2026-12-17 12:55:00', $now), 'only In Progress shows working', $passed, $failed);

echo "[TEST 5] Who may move / assign\n";
$base = ['uid' => 7, 'role' => 'employee', 'assignee_id' => 7, 'creator_id' => 3, 'manages_project' => false, 'assignee_visible' => true];
wb_assert(TaskBoardService::canMove($base), 'assignee can move', $passed, $failed);
wb_assert(!TaskBoardService::canAssign($base), 'plain assignee cannot reassign', $passed, $failed);
$other = ['uid' => 9] + $base;
wb_assert(!TaskBoardService::canMove($other), 'teammate cannot move someone else\'s task', $passed, $failed);
wb_assert(TaskBoardService::canMove(['uid' => 3] + $base) && TaskBoardService::canAssign(['uid' => 3] + $base), 'creator can move and assign', $passed, $failed);
wb_assert(TaskBoardService::canMove(['uid' => 9, 'manages_project' => true] + $base), 'project manager can move', $passed, $failed);
wb_assert(TaskBoardService::canMove(['uid' => 1, 'role' => 'admin'] + $base), 'admin can move', $passed, $failed);
wb_assert(TaskBoardService::canMove(['uid' => 5, 'role' => 'team_leader'] + $base), 'team leader over assignee can move', $passed, $failed);
wb_assert(!TaskBoardService::canMove(['uid' => 5, 'role' => 'team_leader', 'assignee_visible' => false] + $base), 'team leader outside subtree cannot', $passed, $failed);
wb_assert(!TaskBoardService::canMove(['uid' => 0] + $base), 'no user → no move', $passed, $failed);
wb_assert(TaskBoardService::canAssignOthers('manager', false) && !TaskBoardService::canAssignOthers('employee', false), 'role-based assign others', $passed, $failed);
wb_assert(TaskBoardService::canAssignOthers('employee', true), 'project manager (any role) can assign others', $passed, $failed);

echo "[TEST 6] Deadline normalisation\n";
$today = '2026-12-17';
wb_assert(TaskBoardService::normalizeDeadline('', $today) === '2026-12-24 18:00:00', 'empty → +7 days 18:00', $passed, $failed);
wb_assert(TaskBoardService::normalizeDeadline('2026-12-20T09:30', $today) === '2026-12-20 09:30:00', 'datetime-local', $passed, $failed);
wb_assert(TaskBoardService::normalizeDeadline('2026-12-20', $today) === '2026-12-20 18:00:00', 'date only → 18:00', $passed, $failed);
wb_assert(TaskBoardService::normalizeDeadline('20/12/2026', $today) === null, 'bad format → null', $passed, $failed);

echo "[TEST 7] New task & comment validation\n";
$t = ['title' => 'Add rate limiting', 'description' => '', 'priority' => 'high', 'column' => 'todo',
      'deadline' => '2026-12-20 18:00:00', 'assignee_id' => 7, 'assignee_allowed' => true];
wb_assert(TaskBoardService::validateNewTask($t, $today) === null, 'valid task passes', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['title' => '  '] + $t, $today) !== null, 'blank title rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['title' => '1234'] + $t, $today) !== null, 'title without letters rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['title' => 'कार्य सूची'] + $t, $today) === null, 'non-Latin title accepted', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['title' => str_repeat('a', 151)] + $t, $today) !== null, 'title > 150 rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['priority' => 'urgent'] + $t, $today) !== null, 'bad priority rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['column' => 'archived'] + $t, $today) !== null, 'bad column rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['deadline' => null] + $t, $today) !== null, 'missing deadline rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['deadline' => '2026-12-16 18:00:00'] + $t, $today) !== null, 'past deadline rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['deadline' => '2026-12-17 08:00:00'] + $t, $today) === null, 'earlier today allowed', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['assignee_id' => 0] + $t, $today) !== null, 'no assignee rejected', $passed, $failed);
wb_assert(TaskBoardService::validateNewTask(['assignee_allowed' => false] + $t, $today) !== null, 'assignee outside project/team rejected', $passed, $failed);
wb_assert(TaskBoardService::validateComment('Looks good') === null, 'comment ok', $passed, $failed);
wb_assert(TaskBoardService::validateComment('   ') !== null, 'empty comment rejected', $passed, $failed);
wb_assert(TaskBoardService::validateComment(str_repeat('x', 2001)) !== null, 'long comment rejected', $passed, $failed);
wb_assert(TaskBoardService::label('in_review') === 'In Review' && TaskBoardService::label('odd_one') === 'Odd one', 'labels', $passed, $failed);

echo "\n=================================================================\n";
echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "=================================================================\n";
exit($failed > 0 ? 1 : 0);
