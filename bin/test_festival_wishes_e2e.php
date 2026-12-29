<?php
/**
 * Festival wishes against a DISPOSABLE database: preparing, approving, sending, opting out. No real message is sent.
 *   WISHES_E2E_DB=<database name> php bin/test_festival_wishes_e2e.php
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/config/config.php';
if (getenv('WISHES_E2E_DB') !== DB_NAME || in_array(DB_HOST, ['raptor-db', 'db'], true)) { fwrite(STDERR, "Refusing to run: set WISHES_E2E_DB to the name of a disposable database.\n"); exit(2); }
spl_autoload_register(function (string $c): void { foreach (['core', 'models', 'services', 'services/mailers'] as $d) { if (is_file($f = APPROOT . "/{$d}/{$c}.php")) { require_once $f; return; } } });
$db = Database::getInstance()->getConnection();
$passed = $failed = 0;
function ok($got, $want, string $label): void {
    global $passed, $failed;
    if ($got === $want) { $passed++; echo "  [PASS] {$label}\n"; return; }
    $failed++; echo "  [FAIL] {$label}: got " . var_export($got, true) . ', wanted ' . var_export($want, true) . "\n";
}
$q = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); return $s; };
$n = fn(string $sql, array $p = []) => (int) $q($sql, $p)->fetchColumn();

// A small, known audience and a marketing sender that records instead of sending.
$db->exec("UPDATE users SET status='inactive'"); $db->exec("UPDATE clients SET status='inactive'"); $db->exec("UPDATE customers SET status='Churned'");
$db->exec('DELETE FROM wish_deliveries'); $db->exec('DELETE FROM wishes');
$db->exec('UPDATE festivals SET auto_send = 0'); $db->exec('DELETE FROM festival_dates WHERE year = 2028');
$tag = 'fw' . bin2hex(random_bytes(3));
$role = $n("SELECT role_id FROM roles WHERE role_name='employee'");
$uid = [];
foreach (['a', 'b'] as $k) {
    $q("INSERT INTO users (role_id,name,email,password,status) VALUES (?,?,?,'x','active')", [$role, "Emp {$k}", "{$tag}{$k}@example.test"]);
    $uid[$k] = (int) $db->lastInsertId();
    $q("INSERT INTO employees (user_id,employee_code,department,job_title,hire_date,phone_number) VALUES (?,?,'Ops','Agent','2020-01-01',?)", [$uid[$k], $tag . $k, '98765432' . ($k === 'a' ? '10' : '11')]);
}
$q("INSERT INTO clients (company_name,email,phone,status) VALUES (?,?,'9876500001','active'),(?,?,'9876500002','active'),(?,?,NULL,'active')", ["{$tag} One", "{$tag}c1@example.test", "{$tag} Two", "{$tag}c2@example.test", "{$tag} Out", "{$tag}out@example.test"]);
$q("INSERT INTO customers (customer_code,first_name,customer_type,email,phone,status) VALUES (?,'Same','Business',?,NULL,'Active')", [$tag, "{$tag}c1@example.test"]);
(new CampaignSuppression())->suppress("{$tag}out@example.test");
foreach (['enabled' => '1', 'driver' => 'smtp', 'host' => '127.0.0.1', 'from_address' => 'hello@example.test', 'from_name' => 'Axiora'] as $k => $v) { $q('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)', ["mail.marketing.{$k}", $v]); }
$q("DELETE FROM settings WHERE setting_key='wishes.paused'");
$box = new class implements MailerAdapterInterface { public array $sent = []; public function getName(): string { return 'test'; } public function send(array $m): MailerSendResult { $this->sent[] = $m; return MailerSendResult::success('x'); } public function verifyConnection(): bool { return true; } public function __call($a, $b) { return true; } };
MailerFactory::setAdapter($box);
$staff = []; $refuse = false;
$sender = new WishSender(function (string $to, string $name, string $s, string $html, string $text) use (&$staff, &$refuse) { if ($refuse) { return ['success' => false, 'error' => 'refused']; } $staff[] = [$to, $s, $text]; return ['success' => true]; });

$fests = new Festival(); $wishes = new Wish();
$day = date('Y-m-d', strtotime('+1 day')); $year = (int) substr($day, 0, 4);
$at = fn(string $t, int $d = 0) => date('Y-m-d', strtotime("{$day} 12:00 {$d} days")) . " {$t}:00";
$tpl = $n("SELECT template_id FROM wish_templates WHERE code='FESTIVAL_GENERIC'");
$make = function (string $name, array $more = []) use ($fests, $tpl, $n) {
    $e = $fests->saveFestival(0, $more + ['name' => $name, 'rule_kind' => 'variable', 'send_time' => '09:00', 'theme' => 'diyas', 'template_id' => $tpl, 'is_active' => 1, 'show_in_app' => 1], 1, true);
    if ($e) { throw new RuntimeException($e); }
    return $n('SELECT MAX(festival_id) FROM festivals');
};
$f1 = $make("{$tag} Lights");
echo "\n1. Dates\n";
ok($fests->saveDates($year, [$f1 => $day], []), ['saved' => 1, 'errors' => []], 'date entered');
$occ = array_values(array_filter($fests->between($day, $day), fn($f) => (int) $f->festival_id === $f1))[0];
ok(count(array_filter($fests->today($day), fn($f) => (int) $f->festival_id === $f1)), 0, 'an unconfirmed date is not shown to employees');
ok(count($fests->saveDates($year, [$f1 => ($year + 1) . '-01-05'], [])['errors']), 1, 'a date in another year is refused');

echo "\n2. Preparing and approving\n";
$form = ['festival_date_id' => $occ->festival_date_id, 'audiences' => ['employees', 'clients', 'customers'], 'channels' => ['email', 'in_app'], 'subject' => '{festival} wishes', 'body' => 'Hello from {company_name}', 'advance_days' => 0, 'send_time' => '09:00'];
ok($wishes->save(0, ['body' => 'Hi {nam}'] + $form, 1)['error'] !== null, true, 'misspelt placeholder refused');
ok($wishes->save(0, ['send_time' => '23:00'] + $form, 1)['error'] !== null, true, 'late-night sending refused');
$w1 = $wishes->save(0, $form, 1)['id']; $w = $wishes->find($w1);
$reach = $wishes->recipients($w->audiences, $w->channels);
ok([count($reach['list']), $reach['opted_out']], [6, 1], '2 employees on 2 channels, 2 clients; a customer sharing a client address counts once; the unsubscribed client is left out');
ok(count($wishes->blockers($w, $reach['list'])), 1, 'blocked while the date is unconfirmed');
$sender->tick($at('10:00'));
ok($n("SELECT COUNT(*) FROM wish_deliveries"), 0, 'a draft is never sent');
$fests->saveDates($year, [$f1 => $day], [$f1 => 1]);
ok($wishes->blockers($wishes->find($w1), $reach['list']), [], 'ready once confirmed');
ok([$wishes->approve($w1, 1), $wishes->approve($w1, 1)], [true, false], 'approved once');
$wishes->save($w1, $form, 1);
ok($wishes->find($w1)->status, 'draft', 'a change needs approval again');
$wishes->approve($w1, 1);

echo "\n3. Sending\n";
$sender->tick($at('08:59')); ok(count($staff), 0, 'nothing before the send time');
$wishes->setPaused(true); $sender->tick($at('09:00')); ok(count($staff), 0, 'nothing while paused'); $wishes->setPaused(false);
$sender->tick($at('09:01'));
ok([count($staff), count($box->sent), $n("SELECT COUNT(*) FROM notifications WHERE user_id IN ({$uid['a']},{$uid['b']}) AND category='celebration'")], [2, 1, 2], 'employees by email and in-app; one client email');
ok([$staff[0][1], str_contains($staff[0][2], 'Unsubscribe')], ["{$tag} Lights wishes", false], 'employee email text');
ok([isset($box->sent[0]['headers']['List-Unsubscribe']), $box->sent[0]['from_email']], [true, 'hello@example.test'], 'client email uses the marketing sender with an unsubscribe header');
$r = $sender->tick($at('09:02')); ok([count($box->sent), $r['note']], [1, 'Client email is waiting for its next slot.'], 'second client waits for the pacing interval');
$slot = fn() => $db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR");
$slot(); $sender->tick($at('09:05')); $slot(); $sender->tick($at('09:08'));
ok([count($staff), count($box->sent), $wishes->find($w1)->status], [2, 2, 'sent'], 'everyone greeted once, then finished');
$w2 = $wishes->save(0, ['audiences' => ['employees']] + $form, 1)['id'];
ok($wishes->alreadyGreeted($wishes->find($w2), $wishes->recipients('employees', 'email,in_app')['list']), 4, 'a second wish warns about people already greeted');
$wishes->approve($w2, 1); $sender->tick($at('11:00')); ok(count($staff), 2, 'and does not greet them again');

echo "\n4. Private links\n";
$token = $q("SELECT token FROM wish_deliveries WHERE address=?", ["{$tag}c2@example.test"])->fetchColumn();
ok([$wishes->byToken($token)->recipient_name, $wishes->byToken('zz'), $wishes->byToken(str_repeat('0', 32))], ["{$tag} Two", null, null], 'a card opens only with its own token');
$wishes->optOut($wishes->byToken($token)); ok((new CampaignSuppression())->isSuppressed("{$tag}c2@example.test"), true, 'unsubscribing works');

echo "\n5. Failures, cancelling and missed festivals\n";
$f2 = $make("{$tag} Colours"); $fests->saveDates($year, [$f2 => $day], [$f2 => 1]);
$o2 = $n('SELECT festival_date_id FROM festival_dates WHERE festival_id=?', [$f2]);
$w3 = $wishes->save(0, ['festival_date_id' => $o2, 'audiences' => ['employees'], 'channels' => ['email']] + $form, 1)['id']; $wishes->approve($w3, 1);
$refuse = true; foreach (['12:00', '12:05', '12:11', '12:22'] as $t) { $sender->tick($at($t)); }
ok($q('SELECT DISTINCT status, attempts FROM wish_deliveries WHERE wish_id=?', [$w3])->fetchAll(PDO::FETCH_NUM), [['failed', 3]], 'tried three times, ten minutes apart');
$q("UPDATE wish_deliveries SET detail='Interrupted while sending; it may have arrived.' WHERE wish_id=? LIMIT 1", [$w3]);
$refuse = false; ok($wishes->retryFailed($w3), 1, 'retry leaves alone the one that may have arrived');
ok($wishes->cancel($w3), true, 'cancelled'); $before = count($staff); $sender->tick($at('13:00')); ok(count($staff), $before, 'nothing goes out after cancelling');
$f3 = $make("{$tag} Late"); $fests->saveDates($year, [$f3 => $day], [$f3 => 1]);
$w4 = $wishes->save(0, ['festival_date_id' => $n('SELECT festival_date_id FROM festival_dates WHERE festival_id=?', [$f3]), 'audiences' => ['employees']] + $form, 1)['id']; $wishes->approve($w4, 1);
$sender->tick($at('09:00', 1)); ok([$wishes->find($w4)->status, count($staff)], ['missed', $before], 'a festival that has passed is never greeted late');

echo "\n6. Automatic wishes and moved dates\n";
$f4 = $make("{$tag} Auto", ['auto_send' => 1, 'auto_audiences' => ['employees'], 'auto_channels' => ['email', 'whatsapp']]);
$fests->saveDates($year, [$f4 => $day], []); $sender->tick($at('08:00', -1)); ok($n('SELECT COUNT(*) FROM wishes w JOIN festival_dates d USING(festival_date_id) WHERE d.festival_id=?', [$f4]), 0, 'waits for a confirmed date');
$fests->saveDates($year, [$f4 => $day], [$f4 => 1]); $sender->tick($at('08:01', -1)); $sender->tick($at('08:02', -1));
$auto = $q('SELECT w.* FROM wishes w JOIN festival_dates d USING(festival_date_id) WHERE d.festival_id=?', [$f4])->fetchAll(PDO::FETCH_OBJ);
ok([count($auto), $auto[0]->status, $auto[0]->channels, $auto[0]->send_at], [1, 'approved', 'email', $at('09:00')], 'prepared once, approved, without WhatsApp');
if (substr($at('09:00', 1), 0, 4) === (string) $year) { $fests->saveDates($year, [$f4 => substr($at('09:00', 1), 0, 10)], [$f4 => 1]); ok($wishes->find((int) $auto[0]->wish_id)->send_at, $at('09:00', 1), 'moving the date moves the wish'); }
$wishes->cancel((int) $auto[0]->wish_id); $sender->tick($at('08:03', -1)); ok($n('SELECT COUNT(*) FROM wishes w JOIN festival_dates d USING(festival_date_id) WHERE d.festival_id=?', [$f4]), 1, 'a cancelled automatic wish does not come back');

echo "\n7. Import\n";
$csv = tempnam(sys_get_temp_dir(), 'fw'); file_put_contents($csv, "\xEF\xBB\xBFDate,Festival / Occasion\n17-10-2028,Diwali / Deepavali\n05-05-2027,Holi\n01-01-2028,No Such Festival\n");
$r = $fests->importCsv($csv, 2028); ok([$r['saved'], count($r['errors'])], [1, 2], 'good row saved; wrong year and unknown name reported');
ok($q("SELECT d.festival_date, d.is_confirmed FROM festival_dates d JOIN festivals f USING(festival_id) WHERE f.code='DIWALI' AND d.year=2028")->fetch(PDO::FETCH_NUM), ['2028-10-17', 0], 'imported dates start unconfirmed');

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed ? 1 : 0);
