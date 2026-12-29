<?php
/** Festival date rules, templates and message text. No database needed. Usage: php bin/test_festival_wishes.php */
declare(strict_types=1);
define('APPROOT', dirname(__DIR__) . '/app');
foreach (['core/Model', 'models/Festival', 'models/Wish', 'services/WishSender'] as $f) { require_once APPROOT . "/{$f}.php"; }
$passed = $failed = 0;
function fw_eq($got, $want, string $label): void {
    global $passed, $failed;
    if ($got === $want) { $passed++; echo "  [PASS] {$label}\n"; return; }
    $failed++; echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}

fw_eq(array_map([Festival::class, 'easter'], [2024, 2025, 2026, 2027, 2028, 2038]), ['2024-03-31', '2025-04-20', '2026-04-05', '2027-03-28', '2028-04-16', '2038-04-25'], 'Easter in known years');
fw_eq(Festival::dateFor('easter:-2', 2027), '2027-03-26', 'Good Friday 2027');
fw_eq([Festival::dateFor('nth:5-0-2', 2027), Festival::dateFor('nth:6-0-3', 2027), Festival::dateFor('nth:8-0-1', 2027)], ['2027-05-09', '2027-06-20', '2027-08-01'], "Mother's, Father's and Friendship Day 2027");
fw_eq([Festival::dateFor('nth:5-0-2', 2028), Festival::dateFor('nth:2-0-5', 2027)], ['2028-05-14', null], 'next year moves; a fifth Sunday may not exist');
fw_eq([Festival::dateFor('fixed:01-26', 2031), Festival::dateFor('fixed:02-29', 2027), Festival::dateFor('fixed:02-29', 2028)], ['2031-01-26', null, '2028-02-29'], 'fixed dates');
fw_eq([Festival::dateFor('variable', 2027), Festival::dateFor('fixed:13-01', 2027), Festival::dateFor('nonsense', 2027)], [null, null, null], 'no date from variable or broken rules');
fw_eq([Festival::parseDate('29-10-2027'), Festival::parseDate('2027-10-29'), Festival::parseDate('9/4/2027'), Festival::parseDate('31-02-2027'), Festival::parseDate('soon')], ['2027-10-29', '2027-10-29', '2027-04-09', null, null], 'date formats');
fw_eq(Festival::ruleFrom(['rule_kind' => 'nth', 'rule_nth_month' => '5', 'rule_weekday' => '0', 'rule_nth' => '2']), 'nth:5-0-2', 'rule from the form');
fw_eq([Festival::ruleFrom(['rule_kind' => 'fixed', 'rule_month' => '2', 'rule_day' => '30']), Festival::ruleFrom(['rule_kind' => 'x'])], [null, null], 'impossible rules refused');
fw_eq([Festival::ruleLabel('nth:5-0-2'), Festival::ruleLabel('easter:-2'), Festival::ruleLabel('fixed:12-25')], ['Second Sunday of May', '2 days before Easter', 'Every 25 December'], 'rule wording');
fw_eq(Festival::pick(['in_app', 'email', 'sms'], Festival::CHANNELS), 'email,in_app', 'unknown channels dropped');

fw_eq(Wish::render('Hi {name}, {festival} {year} {other}', ['name' => '{year}', 'festival' => 'Holi', 'year' => 2027]), 'Hi {year}, Holi 2027 {other}', 'a value is never expanded again');
fw_eq([Wish::placeholderError('{name} {year}') === null, Wish::placeholderError('{nmae}') === null], [true, false], 'misspelt placeholder caught');
fw_eq(array_map(fn($t) => Wish::timeError($t) === null, ['08:00', '20:59', '07:59', '21:00', '9:00', '24:00']), [true, true, false, false, false, false], 'send times');
fw_eq(Wish::shortName('Eid-ul-Fitr (Ramzan Eid)'), 'Eid-ul-Fitr', 'bracketed notes left out of sentences');
fw_eq([Wish::shortName('Diwali / Deepavali'), Wish::shortName('Bathukamma begins (Engili Pula Bathukamma)'), Wish::shortName('Holi')], ['Diwali', 'Bathukamma', 'Holi'], 'second names left out of sentences');

$v = ['name' => 'Asha', 'festival' => 'Holi', 'company_name' => 'Axiora'];
fw_eq(count(WishSender::whatsappParameters('Hi {{1}}, happy {{2}}', $v)[0]['parameters']), 2, 'WhatsApp gets as many values as its template');
fw_eq(WishSender::whatsappParameters('Happy Holi!', $v), [], 'WhatsApp template without values');
[$html, $text] = WishSender::emailBody((object) ['theme' => 'diyas', 'greeting' => 'Happy <b>Diwali</b>', 'recipient_name' => '<script>x</script>'], "Line one\n<img>", 'Axiora', ['card' => 'https://x.test/c?a=1&b=2', 'stop' => 'https://x.test/s']);
fw_eq([str_contains($html, '<script>'), str_contains($html, '<b>'), str_contains($html, '<img>'), str_contains($html, 'a=1&amp;b=2')], [false, false, false, true], 'email text is escaped');
fw_eq([str_contains($text, 'Unsubscribe: https://x.test/s'), str_contains(WishSender::emailBody((object) ['theme' => 'x', 'greeting' => 'g', 'recipient_name' => 'n'], 'm', 'c', ['card' => 'u'])[0], 'Unsubscribe')], [true, false], 'unsubscribe link only when given');

// Every scene, template and rule named by the migration must exist.
$js = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/public/assets/js/festival-scenes.js'));
preg_match_all('/^        (\w+)\(w, h, r, f\) \{/m', $js, $scenes);
fw_eq(array_values(array_diff(array_keys(Festival::THEMES), $scenes[1])), [], 'every theme has an animation');
$seed = str_replace("\r\n", "\n", file_get_contents(dirname(__DIR__) . '/migrations/0111_festival_wishes.php'));
preg_match_all("/'(fixed:[\d-]+|nth:[\d-]+|easter:-?\d+|variable)', (null|'(\d\d-\d\d)'), .*?, '(\w+)', '(\w+)'\],$/m", $seed, $rows, PREG_SET_ORDER);
fw_eq(count($rows), 83, 'all 83 seeded festivals read');
fw_eq(array_filter($rows, fn($r) => !isset(Festival::THEMES[$r[4]]) || !str_contains($seed, "    ['{$r[5]}', ") || ($r[1] === 'variable' ? Festival::parseDate("2027-{$r[3]}") : Festival::dateFor($r[1], 2028)) === null), [], 'seeded rules, themes and templates are valid');

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed ? 1 : 0);
