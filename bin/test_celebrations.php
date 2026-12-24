<?php
/** Birthday list rules (offline, no database). */
declare(strict_types=1);
class Model { public function __construct() {} }
require_once dirname(__DIR__) . '/app/models/Celebration.php';
$passed = $failed = 0;
function ce_eq($got, $want, string $label): void {
    global $passed, $failed;
    if ($got === $want) { $passed++; return; }
    $failed++;
    echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$p = fn(int $id, string $dob) => (object) ['user_id' => $id, 'name' => "P{$id}", 'job_title' => 'Agent', 'profile_photo' => null, 'date_of_birth' => $dob];
$ids = fn(array $l) => array_map(fn($b) => $b->user_id, $l);
$people = [$p(1, '1990-12-05'), $p(2, '1991-12-24'), $p(3, '1992-12-30'), $p(4, '1993-01-02'), $p(5, '1994-03-01'), $p(6, '1995-11-30')];
$list = Celebration::birthdayList($people, '2026-12-24');
ce_eq($ids($list), [2, 3, 4, 1], 'this month, topped up to three upcoming across the new year, celebrated ones last');
ce_eq([$list[0]->days, $list[1]->days, $list[2]->days, $list[3]->days], [0, 6, 9, -19], 'days until each birthday');
ce_eq([$list[2]->date, $list[2]->this_month, $list[3]->this_month], ['2027-01-02', false, true], 'next year and month flags');
ce_eq(property_exists($list[0], 'date_of_birth'), false, 'the birth year is not passed to the page');
$busy = array_map(fn($n) => $p($n, sprintf('1990-06-%02d', 10 + $n)), range(1, 5));
ce_eq(count(Celebration::birthdayList([...$busy, $p(9, '1990-07-01')], '2027-06-01')), 5, 'a full month shows everyone and nothing extra');
ce_eq(Celebration::birthdayList([], '2027-06-01'), [], 'no birthdays');
ce_eq([Celebration::birthdayIn('2000-02-29', 2027), Celebration::birthdayIn('2000-02-29', 2028)], ['2027-02-28', '2028-02-29'], '29 February');
$src = file_get_contents(dirname(__DIR__) . '/bin/scheduler.php');
ce_eq(str_contains($src, "'file' => 'cron_celebrations.php'"), true, 'the notification job is scheduled');
echo "  SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed ? 1 : 0);
