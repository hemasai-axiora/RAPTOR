<?php
/**
 * Sends approved festival wishes. Called every minute by bin/cron_wishes.php.
 *
 *  - only one run at a time (database lock), and each message is claimed before it is sent, so nobody is greeted twice
 *  - employees: corporate mail server. Clients and customers: marketing mail server, one message per pacing interval,
 *    within the sender's warm-up quota, never to a suppressed address
 *  - between 08:00 and 21:00 only, and never after the festival day
 */
class WishSender {

    private const EMPLOYEE_EMAILS = 15;
    private const WHATSAPP = 20;
    private const IN_APP = 500;
    private const MAX_ATTEMPTS = 3;
    /** Days before a festival that its automatic wish appears, so an admin can still change or cancel it. */
    public const AUTO_LEAD_DAYS = 7;

    private PDO $db;
    private Wish $wishes;
    /** @var callable(string $to, string $name, string $subject, string $html, string $text): array */
    private $employeeMailer;
    private string $company;

    public function __construct(?callable $employeeMailer = null) {
        $this->db = Database::getInstance()->getConnection();
        $this->wishes = new Wish();
        $this->employeeMailer = $employeeMailer ?? [EmailService::class, 'send'];
        $this->company = $this->wishes->companyName();
    }

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** @return array{prepared:int, sent:int, failed:int, note:string} */
    public function tick(string $now): array {
        $out = ['prepared' => 0, 'sent' => 0, 'failed' => 0, 'note' => ''];
        if (!(int) $this->run("SELECT GET_LOCK(CONCAT('raptor_wishes_', DATABASE()), 0)")->fetchColumn()) { return ['note' => 'Another run is still sending.'] + $out; }
        try {
            $out['prepared'] = $this->prepareAutomatic($now);
            $this->closeFinished($now);
            if ($this->wishes->paused()) { return ['note' => 'Sending is paused.'] + $out; }
            $clock = substr($now, 11, 5);
            if ($clock < Wish::DAY_START || $clock >= Wish::DAY_END) { return ['note' => 'Outside sending hours.'] + $out; }
            $this->start($now);
            foreach ([
                ["x.channel = 'in_app'", self::IN_APP],
                ["x.channel = 'email' AND x.audience = 'employees'", self::EMPLOYEE_EMAILS],
                ["x.channel = 'whatsapp'", self::WHATSAPP],
            ] as [$which, $limit]) {
                foreach ($this->queue($which, $limit, $now) as $m) { $this->deliver($m, $now, $out); }
            }
            $out['note'] = $this->externalEmail($now, $out);
            $this->closeFinished($now);
            return $out;
        } finally {
            $this->run("SELECT RELEASE_LOCK(CONCAT('raptor_wishes_', DATABASE()))");
        }
    }

    /** Create the approved wish for every festival switched to automatic. Needs a confirmed date; made once per year. */
    private function prepareAutomatic(string $now): int {
        $made = 0;
        $today = substr($now, 0, 10);
        foreach ((new Festival())->between($today, date('Y-m-d', strtotime("{$today} 12:00 +" . self::AUTO_LEAD_DAYS . ' days'))) as $f) {
            if (!$f->auto_send || !empty($f->auto_paused) || !$f->is_confirmed || !$f->template_id) { continue; }
            $sendAt = "{$f->festival_date} {$f->send_time}";
            $t = (new Festival())->template((int) $f->template_id);
            // Switched on after today's send time: too late for this year.
            if (!$t || $sendAt < $now) { continue; }
            $made += $this->run("INSERT IGNORE INTO wishes (festival_date_id, auto_key, audiences, channels, subject, body, send_time, send_at, status, approved_by, approved_at)
                                 VALUES (?,1,?,?,?,?,?,?,'approved',?,?)", [$f->festival_date_id, $f->auto_audiences, $f->auto_channels, $t->subject, $t->body, $f->send_time, $sendAt, $f->auto_approved_by, $now])->rowCount();
        }
        return $made;
    }

    /** Fix the recipient list of each wish that is now due. */
    private function start(string $now): void {
        $due = $this->run("SELECT w.* FROM wishes w JOIN festival_dates d ON d.festival_date_id = w.festival_date_id JOIN festivals f ON f.festival_id = d.festival_id
                           WHERE w.status = 'approved' AND w.send_at <= ? AND d.festival_date >= ? AND d.is_confirmed = 1 AND f.is_active = 1 AND (w.auto_key IS NULL OR f.auto_paused = 0)", [$now, substr($now, 0, 10)])->fetchAll(PDO::FETCH_OBJ);
        foreach ($due as $w) {
            $people = $this->wishes->recipients($w->audiences, $w->channels)['list'];
            $this->db->beginTransaction();
            try {
                if ($this->run("UPDATE wishes SET status='sending' WHERE wish_id=? AND status='approved'", [$w->wish_id])->rowCount() === 1) {
                    foreach ($people as $p) {
                        $this->run('INSERT IGNORE INTO wish_deliveries (wish_id, festival_date_id, channel, audience, recipient_name, address, token, updated_at) VALUES (?,?,?,?,?,?,?,?)',
                            [$w->wish_id, $w->festival_date_id, $p->channel, $p->audience, mb_substr($p->name, 0, 150), $p->address, bin2hex(random_bytes(16)), $now]);
                    }
                }
                $this->db->commit();
            } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
        }
    }

    private function queue(string $which, int $limit, string $now): array {
        return $this->run("SELECT x.*, w.subject, w.body, w.whatsapp_template_id, f.name AS festival_name, f.greeting, f.theme, d.year, p.storage_key AS poster_key
                           FROM wish_deliveries x JOIN wishes w ON w.wish_id = x.wish_id JOIN festival_dates d ON d.festival_date_id = w.festival_date_id
                           JOIN festivals f ON f.festival_id = d.festival_id LEFT JOIN festival_posters p ON p.poster_id = w.poster_id
                           WHERE x.status = 'pending' AND w.status = 'sending' AND f.is_active = 1 AND d.is_confirmed = 1 AND d.festival_date >= ? AND (w.auto_key IS NULL OR f.auto_paused = 0) AND (x.not_before IS NULL OR x.not_before <= ?) AND {$which}
                           ORDER BY x.delivery_id LIMIT {$limit}", [substr($now, 0, 10), $now])->fetchAll(PDO::FETCH_OBJ);
    }

    /** One client or customer email, when the marketing sender is free. Returns why nothing went out, if so. */
    private function externalEmail(string $now, array &$out): string {
        $m = $this->queue("x.channel = 'email' AND x.audience <> 'employees'", 1, $now)[0] ?? null;
        if (!$m) { return ''; }
        $config = EmailService::getMarketingConfig();
        if (empty($config['enabled'])) { return 'Client email is waiting: the marketing mail server is not set up.'; }
        $sender = strtolower(trim((string) $config['from_address']));
        $domain = (string) substr(strrchr($sender, '@') ?: '', 1);
        $quota = EmailRouterService::getSesQuotaStatus($this->db);
        if (($quota['max_24_hour_send'] ?? 0) > 0 && $quota['sent_last_24_hours'] >= $quota['max_24_hour_send']) { return 'Client email is waiting: the daily mail quota is used up.'; }
        if ($config['warmup_enabled'] && !WarmupScheduleService::canSendForSender($sender, $domain)) { return "Client email is waiting: today's warm-up limit is reached."; }
        $worker = 'wishes_' . getmypid();
        if (!MarketingSchedulerService::acquireSenderLock($sender, $domain, $worker, $this->db)) { return 'Client email is waiting: the sender is busy.'; }
        try {
            if (MarketingSchedulerService::getSecondsUntilNextSenderDispatch($sender, $domain, $config['pacing_seconds'], $this->db) > 0) { return 'Client email is waiting for its next slot.'; }
            if ($this->deliver($m, $now, $out, $config)) {
                WarmupScheduleService::recordSenderSend($sender, $domain);
                MarketingSchedulerService::recordSenderDispatch($sender, $domain, 0, 0, $m->address, null, $this->db);
                MarketingSchedulerService::recordGlobalDispatch(0, 0, $m->address, null, $this->db);
            }
            return '';
        } finally {
            MarketingSchedulerService::releaseSenderLock($sender, $domain, $worker, $this->db);
        }
    }

    private function deliver(object $m, string $now, array &$out, array $marketing = []): bool {
        if ($this->run("UPDATE wish_deliveries SET status='sending', attempts=attempts+1, updated_at=? WHERE delivery_id=? AND status='pending'", [$now, $m->delivery_id])->rowCount() !== 1) { return false; }
        try {
            $r = match (true) {
                $m->channel === 'in_app' => $this->sendInApp($m),
                $m->channel === 'whatsapp' => $this->sendWhatsApp($m),
                default => $this->sendEmail($m, $marketing),
            };
        } catch (Throwable $e) {
            error_log("Festival wish {$m->delivery_id} failed: " . $e->getMessage());
            $r = ['success' => false, 'error' => 'Could not send. See the server log.'];
        }
        if (!empty($r['success'])) {
            $this->run("UPDATE wish_deliveries SET status='sent', detail=NULL, updated_at=? WHERE delivery_id=?", [$now, $m->delivery_id]);
            $out['sent']++;
            return true;
        }
        $status = !empty($r['skip']) ? 'skipped' : ($m->attempts + 1 >= self::MAX_ATTEMPTS ? 'failed' : 'pending');
        $this->run('UPDATE wish_deliveries SET status=?, detail=?, not_before=?, updated_at=? WHERE delivery_id=?',
            [$status, mb_substr((string) ($r['error'] ?? 'Unknown error'), 0, 255), date('Y-m-d H:i:s', strtotime($now) + 600), $now, $m->delivery_id]);
        if ($status === 'failed') { $out['failed']++; }
        return false;
    }

    // ── Channels ───────────────────────────────────────────────────────────

    private function values(object $m): array {
        return ['name' => $m->recipient_name, 'festival' => Wish::shortName($m->festival_name), 'company_name' => $this->company, 'year' => $m->year];
    }

    private function sendInApp(object $m): array {
        $v = $this->values($m);
        $this->run("INSERT IGNORE INTO notifications (user_id, title, message, type, action_url, severity, category, dedupe_key) VALUES (?,?,?,'celebration',?,'info','celebration',?)",
            [(int) $m->address, mb_substr(Wish::render($m->subject, $v), 0, 150), Wish::render($m->body, $v), "index.php?route=wishes/card/{$m->token}", "wish-{$m->festival_date_id}-u{$m->address}"]);
        return ['success' => true];
    }

    private function sendWhatsApp(object $m): array {
        if (TelephonyService::isDndRestricted($m->address)) { return ['success' => false, 'skip' => true, 'error' => 'On the do-not-disturb list.']; }
        $t = $this->run("SELECT name, language, body_text FROM whatsapp_templates WHERE template_id = ? AND status = 'APPROVED'", [$m->whatsapp_template_id])->fetch(PDO::FETCH_OBJ);
        if (!$t) { return ['success' => false, 'skip' => true, 'error' => 'The WhatsApp template is no longer approved.']; }
        return WhatsAppService::sendTemplateMessage($m->address, $t->name, $t->language, self::whatsappParameters($t->body_text, $this->values($m)));
    }

    /** {{1}} is the name, {{2}} the festival, {{3}} the company. Meta rejects a message with too many or too few values. */
    public static function whatsappParameters(string $body, array $v): array {
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $body, $found);
        $n = $found[1] ? max(array_map('intval', $found[1])) : 0;
        if ($n === 0) { return []; }
        $all = [$v['name'], $v['festival'], $v['company_name']];
        return [['type' => 'body', 'parameters' => array_map(fn($i) => ['type' => 'text', 'text' => (string) ($all[$i] ?? $v['company_name'])], range(0, $n - 1))]];
    }

    private function sendEmail(object $m, array $marketing): array {
        $external = $m->audience !== 'employees';
        if ($external && (new CampaignSuppression())->isSuppressed($m->address)) { return ['success' => false, 'skip' => true, 'error' => 'Unsubscribed or blocked address.']; }
        $v = $this->values($m);
        $subject = Wish::render($m->subject, $v);
        $base = UnsubscribeService::getPublicBaseUrl();
        $links = ['card' => "{$base}/index.php?route=wishes/card/{$m->token}"];
        if ($m->poster_key) { $links['poster'] = "{$base}/index.php?route=wishes/poster/{$m->token}"; }
        if ($external) { $links['stop'] = "{$base}/index.php?route=wishes/stop/{$m->token}"; }
        [$html, $text] = self::emailBody($m, Wish::render($m->body, $v), $this->company, $links);
        if (!$external) { return ($this->employeeMailer)($m->address, $m->recipient_name, $subject, $html, $text); }
        $result = MailerFactory::getAdapter()->send([
            'to' => $m->address, 'to_name' => $m->recipient_name, 'from_email' => $marketing['from_address'], 'from_name' => $marketing['from_name'], 'reply_to' => $marketing['reply_to'],
            'subject' => $subject, 'html' => $html, 'text' => $text, 'attachments' => [],
            'headers' => ['List-Unsubscribe' => "<{$links['stop']}>", 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'],
        ]);
        return $result->isSuccess() ? ['success' => true] : ['success' => false, 'error' => (string) $result->getErrorMessage()];
    }

    /**
     * Mail programs do not run animation, so the email is a still card with a link to the animated one.
     * @return array{0:string, 1:string} HTML and plain text
     */
    public static function emailBody(object $m, string $message, string $company, array $links): array {
        $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
        $colour = Festival::THEMES[$m->theme][1] ?? '#4C1D95';
        $poster = isset($links['poster']) ? '<tr><td><img src="' . $h($links['poster']) . '" alt="' . $h($m->greeting) . '" width="560" style="display:block;width:100%;height:auto;border:0;"></td></tr>' : '';
        $stop = isset($links['stop']) ? '<br><a href="' . $h($links['stop']) . '" style="color:#475569;">Unsubscribe</a>' : '';
        $address = 'Axiora Global Solutions, Cyber City, Hyderabad, India';
        $html = '<!DOCTYPE html><html><body style="margin:0;padding:24px 12px;background:#F1F5F9;font-family:Arial,Helvetica,sans-serif;">'
            . '<table role="presentation" align="center" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#FFFFFF;border-radius:12px;overflow:hidden;">'
            . '<tr><td style="background:' . $colour . ';padding:36px 32px;color:#FFFFFF;font-size:28px;line-height:1.25;font-weight:bold;">' . $h($m->greeting) . '</td></tr>' . $poster
            . '<tr><td style="padding:28px 32px;color:#1E293B;font-size:16px;line-height:1.6;">Dear ' . $h($m->recipient_name) . ',<br><br>' . nl2br($h($message))
            . '<br><br><a href="' . $h($links['card']) . '" style="display:inline-block;background:' . $colour . ';color:#FFFFFF;text-decoration:none;padding:12px 22px;border-radius:8px;font-weight:bold;">Open your animated card</a>'
            . '<br><br>Warm regards,<br>' . $h($company) . '</td></tr>'
            . '<tr><td style="padding:16px 32px;background:#F8FAFC;color:#475569;font-size:12px;line-height:1.5;">' . $h($address) . $stop . '</td></tr></table></body></html>';
        $text = "{$m->greeting}\n\nDear {$m->recipient_name},\n\n{$message}\n\nOpen your animated card: {$links['card']}\n\nWarm regards,\n{$company}\n{$address}"
            . (isset($links['stop']) ? "\nUnsubscribe: {$links['stop']}" : '');
        return [$html, $text];
    }

    /** Finish wishes with nothing left to send, and drop what is left once a festival is over. */
    private function closeFinished(string $now): void {
        // A crash between sending and recording leaves the outcome unknown; sending again could greet someone twice.
        $this->run("UPDATE wish_deliveries SET status='failed', detail='Interrupted while sending; it may have arrived.', updated_at=? WHERE status='sending' AND updated_at < ?", [$now, date('Y-m-d H:i:s', strtotime($now) - 900)]);
        $lastDay = substr($now, 11, 5) >= Wish::DAY_END ? substr($now, 0, 10) : date('Y-m-d', strtotime(substr($now, 0, 10) . ' 12:00 -1 day'));
        $this->run("UPDATE wish_deliveries x JOIN festival_dates d ON d.festival_date_id = x.festival_date_id SET x.status='skipped', x.detail=COALESCE(x.detail, 'The festival ended before this could be sent.'), x.updated_at=?
                    WHERE x.status='pending' AND d.festival_date <= ?", [$now, $lastDay]);
        $this->run("UPDATE wishes w JOIN festival_dates d ON d.festival_date_id = w.festival_date_id SET w.status='missed' WHERE w.status IN ('draft','approved') AND d.festival_date <= ?", [$lastDay]);
        $this->run("UPDATE wishes w SET w.status='sent' WHERE w.status='sending' AND NOT EXISTS (SELECT 1 FROM wish_deliveries x WHERE x.wish_id = w.wish_id AND x.status IN ('pending','sending'))");
    }
}
