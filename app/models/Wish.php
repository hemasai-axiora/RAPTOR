<?php
/**
 * A wish is one greeting for one festival date: who gets it, on which channels, and when.
 * draft -> approved -> sending -> sent, or cancelled / missed. Only WishSender moves it past approved.
 */
class Wish extends Model {

    /** Greetings go out between these times only. */
    public const DAY_START = '08:00';
    public const DAY_END = '21:00';
    public const PLACEHOLDERS = ['name', 'festival', 'company_name', 'year'];
    public const MAX_ADVANCE_DAYS = 15;

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    // ── Text ───────────────────────────────────────────────────────────────

    public static function render(string $text, array $values): string {
        return preg_replace_callback('/\{(\w+)\}/', fn($m) => array_key_exists($m[1], $values) ? (string) $values[$m[1]] : $m[0], $text);
    }

    public static function placeholderError(string $text): ?string {
        preg_match_all('/\{(\w*)\}/', $text, $m);
        $unknown = array_diff(array_unique($m[1]), self::PLACEHOLDERS);
        return $unknown ? 'Unknown placeholder {' . reset($unknown) . '}. Use {' . implode('}, {', self::PLACEHOLDERS) . '}.' : null;
    }

    public static function timeError(string $time): ?string {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:00)?$/', $time) && $time >= self::DAY_START && substr($time, 0, 5) < self::DAY_END
            ? null : 'Choose a send time from ' . self::DAY_START . ' and before ' . self::DAY_END . '.';
    }

    /** The name without a bracketed note, for use inside a sentence. */
    public static function shortName(string $festival): string {
        return trim(preg_replace('/\s*\([^)]*\)|\s+\/\s.*$|\s+begins\b/', '', $festival)) ?: $festival;
    }

    public function companyName(): string {
        return (string) (EmailService::getConfig()['from_name'] ?: 'Axiora Global Solutions');
    }

    // ── Recipients ─────────────────────────────────────────────────────────

    /** Address in the form used by the unique key, or null when it cannot be used. */
    private static function address(string $channel, object $p): ?string {
        if ($channel === 'in_app') { return $p->user_id ? (string) $p->user_id : null; }
        if ($channel === 'email') {
            $e = strtolower(trim((string) $p->email));
            return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
        }
        $phone = TelephonyService::normalizePhone((string) $p->phone);
        return preg_match('/^\+\d{10,15}$/', $phone) ? $phone : null;
    }

    /** Active people only. Churned customers and archived records are left out. */
    private function people(string $audience): array {
        $sql = [
            'employees' => "SELECT u.user_id, u.name, u.email, e.phone_number AS phone FROM employees e JOIN users u ON u.user_id = e.user_id
                            WHERE u.status = 'active' AND u.is_archived = 0 AND e.status = 'active' AND e.is_archived = 0 ORDER BY u.user_id",
            'clients' => "SELECT NULL AS user_id, company_name AS name, email, phone FROM clients WHERE status = 'active' AND is_archived = 0 ORDER BY client_id",
            'customers' => "SELECT NULL AS user_id, COALESCE(NULLIF(first_name, ''), company_name) AS name, email, phone FROM customers WHERE status <> 'Churned' ORDER BY customer_id",
        ][$audience];
        return $this->run($sql)->fetchAll(PDO::FETCH_OBJ);
    }

    /**
     * Everyone a wish would reach, one row per channel and address. Clients and customers who opted out are left out.
     * @return array{list:array, no_address:int, opted_out:int}
     */
    public function recipients(string $audiences, string $channels): array {
        $blocked = CampaignSuppression::getSuppressedEmailSet($this->db);
        $dnd = array_flip($this->run('SELECT phone_number FROM dnd_registry')->fetchAll(PDO::FETCH_COLUMN));
        $list = []; $noAddress = $optedOut = 0;
        foreach (explode(',', $audiences) as $audience) {
            foreach ($this->people($audience) as $p) {
                foreach (explode(',', $channels) as $channel) {
                    if ($channel === 'in_app' && $audience !== 'employees') { continue; }
                    $address = self::address($channel, $p);
                    if ($address === null) { $noAddress++; continue; }
                    if (($channel === 'email' && $audience !== 'employees' && isset($blocked[$address])) || ($channel === 'whatsapp' && isset($dnd[$address]))) { $optedOut++; continue; }
                    $list["{$channel}|{$address}"] ??= (object) ['audience' => $audience, 'channel' => $channel, 'address' => $address, 'name' => trim((string) $p->name) ?: 'there'];
                }
            }
        }
        return ['list' => array_values($list), 'no_address' => $noAddress, 'opted_out' => $optedOut];
    }

    // ── Reading ────────────────────────────────────────────────────────────

    private const SELECT = "SELECT w.*, f.festival_id, f.name AS festival_name, f.greeting, f.theme, f.is_active AS festival_active, d.festival_date, d.year, d.is_confirmed,
            p.storage_key AS poster_key, a.name AS approved_by_name,
            (SELECT COUNT(*) FROM wish_deliveries x WHERE x.wish_id = w.wish_id AND x.status = 'sent') AS sent_count,
            (SELECT COUNT(*) FROM wish_deliveries x WHERE x.wish_id = w.wish_id AND x.status IN ('pending', 'sending')) AS waiting_count,
            (SELECT COUNT(*) FROM wish_deliveries x WHERE x.wish_id = w.wish_id AND x.status IN ('failed', 'skipped')) AS failed_count
        FROM wishes w JOIN festival_dates d ON d.festival_date_id = w.festival_date_id JOIN festivals f ON f.festival_id = d.festival_id
        LEFT JOIN festival_posters p ON p.poster_id = w.poster_id LEFT JOIN users a ON a.user_id = w.approved_by ";

    public function find(int $id): ?object {
        return $this->run(self::SELECT . 'WHERE w.wish_id = ?', [$id])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    public function all(string $status = ''): array {
        return $this->run(self::SELECT . ($status !== '' ? 'WHERE w.status = ? ' : '') . "ORDER BY FIELD(w.status, 'sending', 'draft', 'approved', 'sent', 'missed', 'cancelled'), w.send_at LIMIT 300",
            $status !== '' ? [$status] : [])->fetchAll(PDO::FETCH_OBJ);
    }

    public function deliveries(int $wishId): array {
        return $this->run("SELECT * FROM wish_deliveries WHERE wish_id = ? ORDER BY FIELD(status, 'failed', 'skipped', 'sending', 'pending', 'sent'), recipient_name LIMIT 1000", [$wishId])->fetchAll(PDO::FETCH_OBJ);
    }

    /** A delivery by its private link. */
    public function byToken(string $token): ?object {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) { return null; }
        return $this->run('SELECT x.*, w.subject, w.body, f.name AS festival_name, f.greeting, f.theme, d.year, p.storage_key AS poster_key FROM wish_deliveries x JOIN wishes w ON w.wish_id = x.wish_id
                           JOIN festival_dates d ON d.festival_date_id = w.festival_date_id JOIN festivals f ON f.festival_id = d.festival_id
                           LEFT JOIN festival_posters p ON p.poster_id = w.poster_id WHERE x.token = ?', [$token])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    public function counts(int $year): array {
        return $this->run("SELECT (SELECT COUNT(*) FROM festivals WHERE is_active = 1) AS festivals,
            (SELECT COUNT(*) FROM wishes WHERE status IN ('approved', 'sending')) AS scheduled, (SELECT COUNT(*) FROM wishes WHERE status = 'draft') AS pending,
            (SELECT COUNT(*) FROM wish_deliveries x JOIN festival_dates d ON d.festival_date_id = x.festival_date_id WHERE x.status = 'sent' AND d.year = ?) AS sent", [$year])->fetch(PDO::FETCH_ASSOC);
    }

    /** WhatsApp only delivers company-started messages that use a template Meta approved. */
    public function whatsappTemplates(): array {
        return $this->run("SELECT template_id, name, language, body_text FROM whatsapp_templates WHERE status = 'APPROVED' AND header_type IN ('NONE', 'TEXT') ORDER BY name")->fetchAll(PDO::FETCH_OBJ);
    }

    // ── Changing ───────────────────────────────────────────────────────────

    /** @return array{id:int, error:?string} */
    public function save(int $id, array $in, int $userId): array {
        $fail = fn(string $m) => ['id' => $id, 'error' => $m];
        $wish = $id ? $this->find($id) : null;
        if ($id && (!$wish || !in_array($wish->status, ['draft', 'approved'], true))) { return $fail('This wish can no longer be changed.'); }
        $date = (new Festival())->occurrence((int) ($in['festival_date_id'] ?? 0));
        if (!$date) { return $fail('Choose a festival.'); }
        if ($wish && $wish->auto_key && (int) $wish->festival_date_id !== (int) $date->festival_date_id) { return $fail('An automatic wish stays with its festival. Cancel it and prepare another.'); }
        $audiences = Festival::pick($in['audiences'] ?? [], Festival::AUDIENCES);
        $channels = Festival::pick($in['channels'] ?? [], Festival::CHANNELS);
        if ($audiences === '' || $channels === '') { return $fail('Choose at least one audience and one channel.'); }
        if ($channels === 'in_app' && !str_contains($audiences, 'employees')) { return $fail('In-app notifications reach employees only. Add email or WhatsApp for clients and customers.'); }
        $subject = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($in['subject'] ?? ''))), 0, 150);
        $body = mb_substr(trim((string) ($in['body'] ?? '')), 0, 2000);
        if ($subject === '' || $body === '') { return $fail('Enter a subject and a message.'); }
        if ($error = self::placeholderError($subject . $body)) { return $fail($error); }
        $advance = filter_var($in['advance_days'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => self::MAX_ADVANCE_DAYS]]);
        if ($advance === false) { return $fail('Send at most ' . self::MAX_ADVANCE_DAYS . ' days early.'); }
        $time = substr((string) ($in['send_time'] ?? ''), 0, 5);
        if ($error = self::timeError($time)) { return $fail($error); }
        $poster = (int) ($in['poster_id'] ?? 0) ?: null;
        if ($poster && !$this->run('SELECT 1 FROM festival_posters WHERE poster_id = ? AND is_archived = 0', [$poster])->fetchColumn()) { return $fail('That poster is no longer available.'); }
        $wa = str_contains($channels, 'whatsapp') ? ((int) ($in['whatsapp_template_id'] ?? 0) ?: null) : null;
        if ($wa && !in_array($wa, array_map('intval', array_column($this->whatsappTemplates(), 'template_id')), true)) { return $fail('Choose a WhatsApp template that Meta has approved.'); }
        $sendAt = date('Y-m-d', strtotime($date->festival_date . " 12:00 -{$advance} days")) . " {$time}:00";

        // Any change needs approval again.
        $values = [$date->festival_date_id, $audiences, $channels, $subject, $body, $poster, $wa, $advance, $time, $sendAt];
        if ($id) {
            $done = $this->run("UPDATE wishes SET festival_date_id=?, audiences=?, channels=?, subject=?, body=?, poster_id=?, whatsapp_template_id=?, advance_days=?, send_time=?, send_at=?,
                                status='draft', approved_by=NULL, approved_at=NULL WHERE wish_id=? AND status IN ('draft', 'approved')", [...$values, $id])->rowCount();
            if (!$done && $wish->status === 'approved') { return $fail('This wish has just started sending and can no longer be changed.'); }
        } else {
            $this->run('INSERT INTO wishes (festival_date_id, audiences, channels, subject, body, poster_id, whatsapp_template_id, advance_days, send_time, send_at, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [...$values, $userId]);
            $id = (int) $this->db->lastInsertId();
        }
        return ['id' => $id, 'error' => null];
    }

    /** Reasons this wish cannot be approved now. Empty = ready. */
    public function blockers(object $wish, array $recipients): array {
        $why = [];
        if (!$wish->festival_active) { $why[] = 'The festival is switched off.'; }
        if (!$wish->is_confirmed) { $why[] = 'The festival date is not confirmed. Check it on the Festivals page first.'; }
        if (date('Y-m-d H:i') >= $wish->festival_date . ' ' . self::DAY_END) { $why[] = 'The festival is over.'; }
        if (!$recipients) { $why[] = 'Nobody in the chosen audiences can be reached on these channels.'; }
        $externalEmail = array_filter($recipients, fn($r) => $r->channel === 'email' && $r->audience !== 'employees');
        if ($externalEmail && empty(EmailService::getMarketingConfig()['enabled'])) { $why[] = 'Client and customer email uses the marketing mail server, which is not set up in Settings.'; }
        if (str_contains($wish->channels, 'whatsapp')) {
            if (!$wish->whatsapp_template_id) { $why[] = 'WhatsApp needs a template that Meta has approved.'; }
            if (empty($_ENV['WHATSAPP_PHONE_NUMBER_ID']) || empty($_ENV['WHATSAPP_TOKEN'] ?? $_ENV['WHATSAPP_ACCESS_TOKEN'] ?? '')) { $why[] = 'WhatsApp is not connected on this server.'; }
        }
        return $why;
    }

    /** People who already have a greeting, sent or waiting, for the same festival on the same channel. */
    public function alreadyGreeted(object $wish, array $recipients): int {
        $have = array_flip($this->run("SELECT CONCAT(channel, '|', address) FROM wish_deliveries WHERE festival_date_id = ? AND wish_id <> ?", [$wish->festival_date_id, $wish->wish_id])->fetchAll(PDO::FETCH_COLUMN));
        return count(array_filter($recipients, fn($r) => isset($have["{$r->channel}|{$r->address}"])));
    }

    public function approve(int $id, int $userId): bool {
        return $this->run("UPDATE wishes SET status='approved', approved_by=?, approved_at=? WHERE wish_id=? AND status='draft'", [$userId, date('Y-m-d H:i:s'), $id])->rowCount() === 1;
    }

    /** Stop a wish. Messages already sent cannot be recalled; everything still waiting is dropped. */
    public function cancel(int $id): bool {
        $done = $this->run("UPDATE wishes SET status='cancelled' WHERE wish_id=? AND status IN ('draft','approved','sending')", [$id])->rowCount() === 1;
        if ($done) { $this->run("DELETE FROM wish_deliveries WHERE wish_id=? AND status='pending'", [$id]); }
        return $done;
    }

    /** Try failed messages again while the festival is still on. Interrupted ones are left alone: they may have arrived. */
    public function retryFailed(int $id): int {
        $wish = $this->find($id);
        if (!$wish || !in_array($wish->status, ['sending', 'sent'], true) || $wish->festival_date < date('Y-m-d')) { return 0; }
        $n = $this->run("UPDATE wish_deliveries SET status='pending', attempts=0, not_before=NULL, detail=NULL WHERE wish_id=? AND status='failed' AND detail NOT LIKE 'Interrupted%'", [$id])->rowCount();
        if ($n) { $this->run("UPDATE wishes SET status='sending' WHERE wish_id=? AND status='sent'", [$id]); }
        return $n;
    }

    /** Stop future emails or WhatsApp messages to the person behind a private link. */
    public function optOut(object $delivery): void {
        if ($delivery->channel === 'email') { (new CampaignSuppression())->suppress($delivery->address, 'unsubscribe', 'Unsubscribed from festival wishes'); }
        if ($delivery->channel === 'whatsapp') { (new DndRegistry())->addNumber($delivery->address, 'promotional_only', 'customer_optout'); }
    }

    public function paused(): bool {
        return $this->run("SELECT setting_value FROM settings WHERE setting_key = 'wishes.paused'")->fetchColumn() === '1';
    }

    public function setPaused(bool $paused): void {
        $this->run("INSERT INTO settings (setting_key, setting_value) VALUES ('wishes.paused', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [$paused ? '1' : '0']);
    }
}
