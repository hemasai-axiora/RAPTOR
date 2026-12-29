<?php
/**
 * Festivals, their date in each year, greeting templates and posters.
 * A festival carries a rule instead of a date, so the calendar repeats without code changes:
 *   fixed:MM-DD            same day every year
 *   nth:month-weekday-n    e.g. nth:5-0-2 = second Sunday of May (0 = Sunday)
 *   easter:offset          days from Western Easter
 *   variable               lunar or regional; an admin enters and confirms each year's date
 */
class Festival extends Model {

    /** Animation scenes in public/assets/js/festival-scenes.js, with the colour used where animation cannot run (email). */
    public const THEMES = [
        'fireworks' => ['Fireworks', '#312E81'], 'diyas' => ['Lamps', '#7C2D12'], 'colours' => ['Colour powder', '#86198F'], 'kites' => ['Kites', '#1D4ED8'],
        'bonfire' => ['Bonfire', '#7F1D1D'], 'sunrise' => ['Sunrise', '#9A3412'], 'tricolour' => ['Tricolour', '#1E3A8A'], 'crescent' => ['Crescent and lanterns', '#134E4A'],
        'snow' => ['Snow and tree', '#14532D'], 'flowers' => ['Flower rangoli', '#9D174D'], 'garland' => ['Mango-leaf garland', '#3F6212'], 'lotus' => ['Lotus', '#581C87'],
        'bells' => ['Temple bells', '#78350F'], 'candles' => ['Quiet candles', '#1F2937'], 'hearts' => ['Hearts', '#9F1239'], 'leaves' => ['Growing sapling', '#166534'],
        'chalk' => ['Chalkboard', '#134E4A'], 'balloons' => ['Balloons', '#0E7490'], 'confetti' => ['Confetti', '#4C1D95'],
    ];
    public const AUDIENCES = ['employees' => 'Employees', 'clients' => 'Clients', 'customers' => 'Customers'];
    public const CHANNELS = ['email' => 'Email', 'whatsapp' => 'WhatsApp', 'in_app' => 'In-app notification'];
    public const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    // ── Dates ──────────────────────────────────────────────────────────────

    /** Western Easter Sunday (anonymous Gregorian algorithm). */
    public static function easter(int $y): string {
        $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $n = $h + $l - 7 * intdiv($a + 11 * $h + 22 * $l, 451) + 114;
        return sprintf('%04d-%02d-%02d', $y, intdiv($n, 31), $n % 31 + 1);
    }

    /** The date a rule gives in a year, or null when it has none (variable, or 29 February in a common year). */
    public static function dateFor(string $rule, int $year): ?string {
        [$kind, $arg] = explode(':', $rule, 2) + [1 => ''];
        if ($kind === 'fixed' && preg_match('/^(\d{2})-(\d{2})$/', $arg, $m)) {
            return checkdate((int) $m[1], (int) $m[2], $year) ? "{$year}-{$arg}" : null;
        }
        if ($kind === 'nth' && preg_match('/^(\d{1,2})-([0-6])-([1-5])$/', $arg, $m) && $m[1] >= 1 && $m[1] <= 12) {
            $first = (int) date('w', mktime(12, 0, 0, (int) $m[1], 1, $year));
            $day = 1 + ((int) $m[2] - $first + 7) % 7 + 7 * ((int) $m[3] - 1);
            return checkdate((int) $m[1], $day, $year) ? sprintf('%04d-%02d-%02d', $year, $m[1], $day) : null;
        }
        if ($kind === 'easter' && preg_match('/^-?\d{1,2}$/', $arg)) {
            return date('Y-m-d', strtotime(self::easter($year) . ' 12:00 ' . sprintf('%+d', $arg) . ' days'));
        }
        return null;
    }

    public static function ruleLabel(string $rule): string {
        [$kind, $arg] = explode(':', $rule, 2) + [1 => ''];
        if ($kind === 'fixed') { return 'Every ' . date('j F', strtotime("2028-{$arg}")); }
        if ($kind === 'nth') {
            [$m, $w, $n] = array_map('intval', explode('-', $arg));
            return ['', 'First', 'Second', 'Third', 'Fourth', 'Fifth'][$n] . ' ' . self::WEEKDAYS[$w] . ' of ' . date('F', mktime(12, 0, 0, $m, 1));
        }
        if ($kind === 'easter') { return (int) $arg === 0 ? 'Easter Sunday' : abs((int) $arg) . ' days ' . ($arg < 0 ? 'before' : 'after') . ' Easter'; }
        return 'Set each year';
    }

    /** Accepts 2027-10-29, and 29-10-2027 or 29/10/2027 as in the workbook. */
    public static function parseDate(string $v): ?string {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m)) { [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]]; }
        elseif (preg_match('#^(\d{1,2})[-/](\d{1,2})[-/](\d{4})$#', $v, $m)) { [$y, $mo, $d] = [(int) $m[3], (int) $m[2], (int) $m[1]]; }
        else { return null; }
        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** Fill in calculated dates for a year. Safe to repeat. */
    public function ensureYear(int $year): void {
        $missing = $this->run("SELECT f.festival_id, f.date_rule FROM festivals f LEFT JOIN festival_dates d ON d.festival_id = f.festival_id AND d.year = ?
                               WHERE f.date_rule <> 'variable' AND d.festival_date_id IS NULL", [$year])->fetchAll(PDO::FETCH_OBJ);
        foreach ($missing as $f) {
            if ($date = self::dateFor($f->date_rule, $year)) {
                $this->run('INSERT IGNORE INTO festival_dates (festival_id, year, festival_date, is_confirmed) VALUES (?,?,?,1)', [$f->festival_id, $year, $date]);
            }
        }
    }

    /** Set one year's date and move any wish that has not started sending. */
    private function setDate(int $festivalId, int $year, string $date, bool $confirmed): void {
        $this->run('INSERT INTO festival_dates (festival_id, year, festival_date, is_confirmed) VALUES (?,?,?,?)
                    ON DUPLICATE KEY UPDATE festival_date = VALUES(festival_date), is_confirmed = VALUES(is_confirmed)', [$festivalId, $year, $date, (int) $confirmed]);
        $this->run("UPDATE wishes w JOIN festival_dates d ON d.festival_date_id = w.festival_date_id
                    SET w.send_at = TIMESTAMP(DATE_SUB(d.festival_date, INTERVAL w.advance_days DAY), w.send_time)
                    WHERE d.festival_id = ? AND d.year = ? AND w.status IN ('draft', 'approved')", [$festivalId, $year]);
    }

    /**
     * Save the dates an admin entered for one year. Only variable festivals are touched.
     * @param array $dates [festival_id => date text]  @param array $confirmed [festival_id => anything]
     * @return array{saved:int, errors:string[]}
     */
    public function saveDates(int $year, array $dates, array $confirmed): array {
        $saved = 0; $errors = [];
        $current = [];
        foreach ($this->yearList($year) as $f) { $current[(int) $f->festival_id] = $f; }
        foreach ($dates as $id => $text) {
            $f = $current[(int) $id] ?? null;
            if (!$f || $f->date_rule !== 'variable' || !is_string($text)) { continue; }
            if (trim($text) === '') {
                if ($f->festival_date !== null) { $errors[] = "{$f->name}: a saved date cannot be blank. Untick Confirmed instead."; }
                continue;
            }
            $date = self::parseDate($text);
            if ($date === null || (int) substr($date, 0, 4) !== $year) { $errors[] = "{$f->name}: enter a date in {$year}."; continue; }
            $ok = !empty($confirmed[$id]);
            if ($date === $f->festival_date && $ok === (bool) $f->is_confirmed) { continue; }
            $this->setDate((int) $id, $year, $date, $ok);
            $saved++;
        }
        return ['saved' => $saved, 'errors' => $errors];
    }

    /**
     * Load a year's dates from a CSV with the workbook's Date and Festival columns. Imported dates start unconfirmed.
     * @return array{saved:int, errors:string[]}
     */
    public function importCsv(string $path, int $year): array {
        $fh = fopen($path, 'r');
        if (!$fh) { return ['saved' => 0, 'errors' => ['The file could not be read.']]; }
        $clean = fn($v) => mb_strtolower(trim(str_replace("\u{2019}", "'", preg_replace('/^\xEF\xBB\xBF/', '', (string) $v))));
        $head = array_map($clean, fgetcsv($fh, 0, ',', '"', '\\') ?: []);
        $dateCol = array_search('date', $head, true);
        $nameCol = false;
        foreach ($head as $i => $h) { if (str_starts_with($h, 'festival')) { $nameCol = $i; break; } }
        if ($dateCol === false || $nameCol === false) { fclose($fh); return ['saved' => 0, 'errors' => ['The first row needs a Date column and a Festival column.']]; }
        $byName = [];
        foreach ($this->yearList($year) as $f) { $byName[$clean($f->name)] = $f; }
        $saved = 0; $errors = [];
        for ($line = 2; $line <= 1000 && ($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false; $line++) {
            $name = trim((string) ($row[$nameCol] ?? ''));
            if ($name === '') { continue; }
            $f = $byName[$clean($name)] ?? null;
            $date = self::parseDate((string) ($row[$dateCol] ?? ''));
            if (!$f) { $errors[] = "Row {$line}: \"" . mb_substr($name, 0, 60) . '" is not in the festival list. Add it first.'; continue; }
            if ($date === null || (int) substr($date, 0, 4) !== $year) { $errors[] = "Row {$line}: {$f->name} needs a date in {$year}."; continue; }
            if ($f->date_rule !== 'variable' || $date === $f->festival_date) { continue; }
            $this->setDate((int) $f->festival_id, $year, $date, false);
            $saved++;
        }
        fclose($fh);
        return ['saved' => $saved, 'errors' => $errors];
    }

    // ── Lists ──────────────────────────────────────────────────────────────

    /** Every festival with its date in one year (null when not set yet), in date order. */
    public function yearList(int $year): array {
        $this->ensureYear($year);
        return $this->run('SELECT f.*, d.festival_date_id, d.festival_date, COALESCE(d.is_confirmed, 0) AS is_confirmed, t.name AS template_name
                           FROM festivals f LEFT JOIN festival_dates d ON d.festival_id = f.festival_id AND d.year = ?
                           LEFT JOIN wish_templates t ON t.template_id = f.template_id
                           ORDER BY d.festival_date IS NULL, d.festival_date, f.name', [$year])->fetchAll(PDO::FETCH_OBJ);
    }

    /** Active festivals between two dates, tentative ones included. */
    public function between(string $from, string $to): array {
        for ($y = (int) substr($from, 0, 4); $y <= (int) substr($to, 0, 4); $y++) { $this->ensureYear($y); }
        $rows = $this->run('SELECT f.*, d.festival_date_id, d.year, d.festival_date, d.is_confirmed FROM festival_dates d JOIN festivals f ON f.festival_id = d.festival_id
                            WHERE f.is_active = 1 AND d.festival_date BETWEEN ? AND ? ORDER BY d.festival_date, f.festival_id', [$from, $to])->fetchAll(PDO::FETCH_OBJ);
        foreach ($rows as $r) { $r->days = (int) round((strtotime($r->festival_date) - strtotime($from)) / 86400); }
        return $rows;
    }

    /** What every employee sees today. Unconfirmed dates are left out. */
    public function today(string $today): array {
        return array_values(array_filter($this->between($today, $today), fn($f) => $f->is_confirmed && $f->show_in_app));
    }

    public function occurrence(int $festivalDateId): ?object {
        return $this->run('SELECT f.*, d.festival_date_id, d.year, d.festival_date, d.is_confirmed, t.subject AS template_subject, t.body AS template_body
                           FROM festival_dates d JOIN festivals f ON f.festival_id = d.festival_id LEFT JOIN wish_templates t ON t.template_id = f.template_id
                           WHERE d.festival_date_id = ?', [$festivalDateId])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    public function find(int $id): ?object {
        return $this->run('SELECT * FROM festivals WHERE festival_id = ?', [$id])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    /** Festivals with no date yet in a year. */
    public function missingDates(int $year): int {
        return (int) $this->run('SELECT COUNT(*) FROM festivals f LEFT JOIN festival_dates d ON d.festival_id = f.festival_id AND d.year = ?
                                 WHERE f.is_active = 1 AND d.festival_date_id IS NULL', [$year])->fetchColumn();
    }

    // ── Saving ─────────────────────────────────────────────────────────────

    /** Keep only known keys, in their usual order. */
    public static function pick($given, array $allowed): string {
        return implode(',', array_values(array_intersect(array_keys($allowed), is_array($given) ? $given : [])));
    }

    /** Build a date rule from the form's fields, or null when it is not a real date. */
    public static function ruleFrom(array $in): ?string {
        $kind = (string) ($in['rule_kind'] ?? '');
        $n = fn(string $k) => (int) ($in[$k] ?? 0);
        if ($kind === 'variable') { return 'variable'; }
        $rule = match ($kind) {
            'fixed' => sprintf('fixed:%02d-%02d', $n('rule_month'), $n('rule_day')),
            'nth' => sprintf('nth:%d-%d-%d', $n('rule_nth_month'), $n('rule_weekday'), $n('rule_nth')),
            'easter' => 'easter:' . $n('rule_offset'),
            default => '',
        };
        // 2028 is a leap year, so 29 February is accepted and skipped in other years.
        return self::dateFor($rule, 2028) !== null ? $rule : null;
    }

    /** @return string|null an error to show, or null when saved */
    public function saveFestival(int $id, array $in, int $userId, bool $mayApprove): ?string {
        $before = $id ? $this->find($id) : null;
        if ($id && !$before) { return 'That festival no longer exists.'; }
        $text = fn(string $k, int $max) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
        $name = $text('name', 120);
        if ($name === '') { return 'Enter a festival name.'; }
        $rule = self::ruleFrom($in);
        if ($rule === null) { return 'Choose a valid date rule.'; }
        $time = (string) ($in['send_time'] ?? '');
        if ($error = Wish::timeError($time)) { return $error; }
        $theme = (string) ($in['theme'] ?? '');
        $template = (int) ($in['template_id'] ?? 0);
        if (!isset(self::THEMES[$theme]) || !$this->template($template)) { return 'Choose an animation and a template.'; }

        $auto = $before ? (int) $before->auto_send : 0;
        [$audiences, $channels] = $before ? [$before->auto_audiences, $before->auto_channels] : ['employees', 'email,in_app'];
        $approver = $before->auto_approved_by ?? null;
        if ($mayApprove) {
            $auto = (int) !empty($in['auto_send']);
            $audiences = self::pick($in['auto_audiences'] ?? [], self::AUDIENCES) ?: 'employees';
            // WhatsApp needs a Meta-approved template chosen per wish, so it is never automatic.
            $channels = self::pick($in['auto_channels'] ?? [], array_diff_key(self::CHANNELS, ['whatsapp' => 1])) ?: 'email';
            $approver = $auto ? $userId : null;
        }
        $values = [$name, $text('greeting', 120) ?: "Happy {$name}", $text('category', 60) ?: 'Other', $text('region', 100) ?: 'India', $rule, $text('date_note', 150) ?: null, $theme, $template,
            $time, (int) !empty($in['show_in_app']), (int) !empty($in['is_active']), $auto, $audiences, $channels, $approver];
        if ($id) {
            $this->run('UPDATE festivals SET name=?, greeting=?, category=?, region=?, date_rule=?, date_note=?, theme=?, template_id=?, send_time=?, show_in_app=?, is_active=?,
                        auto_send=?, auto_paused=IF(?=0, 0, auto_paused), auto_audiences=?, auto_channels=?, auto_approved_by=? WHERE festival_id=?',
                        [...array_slice($values, 0, 12), $auto, ...array_slice($values, 12), $id]);
        } else {
            $code = trim(preg_replace('/[^A-Z0-9]+/', '_', strtoupper($name)), '_') ?: 'FESTIVAL';
            $code = substr($code, 0, 50);
            if ($this->run('SELECT 1 FROM festivals WHERE code = ?', [$code])->fetchColumn()) { return 'A festival with this name already exists.'; }
            $this->run('INSERT INTO festivals (name, greeting, category, region, date_rule, date_note, theme, template_id, send_time, show_in_app, is_active,
                        auto_send, auto_audiences, auto_channels, auto_approved_by, code) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [...$values, $code]);
            $id = (int) $this->db->lastInsertId();
        }
        // A changed rule moves the coming dates; days already past stay as they were celebrated.
        if ($rule !== 'variable' && $rule !== ($before->date_rule ?? null)) {
            foreach ([(int) date('Y'), (int) date('Y') + 1] as $y) {
                $date = self::dateFor($rule, $y);
                if ($date !== null && $date >= date('Y-m-d')) { $this->setDate($id, $y, $date, true); }
            }
        }
        return null;
    }

    // ── Templates and posters ──────────────────────────────────────────────

    public function templates(bool $activeOnly = false): array {
        return $this->run('SELECT * FROM wish_templates ' . ($activeOnly ? 'WHERE is_active = 1 ' : '') . 'ORDER BY name')->fetchAll(PDO::FETCH_OBJ);
    }

    public function template(int $id): ?object {
        return $this->run('SELECT * FROM wish_templates WHERE template_id = ?', [$id])->fetch(PDO::FETCH_OBJ) ?: null;
    }

    public function saveTemplate(int $id, array $in): ?string {
        $text = fn(string $k, int $max) => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
        [$name, $subject, $body] = [$text('name', 100), $text('subject', 150), $text('body', 2000)];
        if ($name === '' || $subject === '' || $body === '') { return 'Enter a name, a subject and a message.'; }
        if ($error = Wish::placeholderError($subject . $body)) { return $error; }
        if ($id) {
            $this->run('UPDATE wish_templates SET name=?, subject=?, body=?, is_active=? WHERE template_id=?', [$name, $subject, $body, (int) !empty($in['is_active']), $id]);
            return null;
        }
        $code = substr(trim(preg_replace('/[^A-Z0-9]+/', '_', strtoupper($name)), '_') ?: 'TEMPLATE', 0, 40);
        if ($this->run('SELECT 1 FROM wish_templates WHERE code = ?', [$code])->fetchColumn()) { return 'A template with this name already exists.'; }
        $this->run('INSERT INTO wish_templates (code, name, subject, body) VALUES (?,?,?,?)', [$code, $name, $subject, $body]);
        return null;
    }

    public function posters(): array {
        return $this->run('SELECT p.*, f.name AS festival_name FROM festival_posters p LEFT JOIN festivals f ON f.festival_id = p.festival_id
                           WHERE p.is_archived = 0 ORDER BY p.poster_id DESC')->fetchAll(PDO::FETCH_OBJ);
    }

    public function addPoster(?int $festivalId, string $title, string $key, int $userId): void {
        $this->run('INSERT INTO festival_posters (festival_id, title, storage_key, created_by) VALUES (?,?,?,?)', [$festivalId, $title, $key, $userId]);
    }

    public function archivePoster(int $id): void {
        $this->run('UPDATE festival_posters SET is_archived = 1 WHERE poster_id = ?', [$id]);
    }

    // ── Automated wishes ───────────────────────────────────────────────────

    /** All festivals configured for automatic sending, with their next date and any prepared wish. */
    public function automaticList(int $year): array {
        $this->ensureYear($year);
        $this->ensureYear($year + 1);
        $today = date('Y-m-d');
        return $this->run(
            "SELECT f.*, t.name AS template_name, t.subject AS template_subject, t.body AS template_body,
                    d.festival_date_id, d.year AS next_year, d.festival_date AS next_date, COALESCE(d.is_confirmed, 0) AS next_confirmed,
                    w.wish_id, w.status AS wish_status, w.send_at AS wish_send_at
             FROM festivals f
             LEFT JOIN wish_templates t ON t.template_id = f.template_id
             LEFT JOIN festival_dates d ON d.festival_date_id = (
                 SELECT d2.festival_date_id FROM festival_dates d2
                 WHERE d2.festival_id = f.festival_id AND d2.festival_date >= ?
                 ORDER BY d2.festival_date ASC LIMIT 1
             )
             LEFT JOIN wishes w ON w.festival_date_id = d.festival_date_id AND w.auto_key = 1
             WHERE f.auto_send = 1
             ORDER BY f.auto_paused ASC, d.festival_date IS NULL, d.festival_date ASC, f.name ASC",
            [$today]
        )->fetchAll(PDO::FETCH_OBJ);
    }

    /** Create or edit an automated wish configuration for a festival. */
    public function saveAutomatic(int $festivalId, array $in, int $userId): ?string {
        $fest = $this->find($festivalId);
        if (!$fest) { return 'Choose a valid festival.'; }
        $templateId = (int) ($in['template_id'] ?? 0);
        $tpl = $this->template($templateId);
        if (!$tpl) { return 'Choose a greeting template.'; }
        $time = substr((string) ($in['send_time'] ?? ''), 0, 5);
        if ($error = Wish::timeError($time)) { return $error; }
        $audiences = self::pick($in['auto_audiences'] ?? [], self::AUDIENCES);
        $channels = self::pick($in['auto_channels'] ?? [], array_diff_key(self::CHANNELS, ['whatsapp' => 1]));
        if ($audiences === '' || $channels === '') { return 'Choose at least one audience and one channel.'; }
        if ($channels === 'in_app' && !str_contains($audiences, 'employees')) {
            return 'In-app notifications reach employees only. Add email for clients and customers.';
        }
        $paused = (int) !empty($in['auto_paused']);
        $this->run(
            'UPDATE festivals SET auto_send = 1, auto_paused = ?, template_id = ?, send_time = ?, auto_audiences = ?, auto_channels = ?, auto_approved_by = ? WHERE festival_id = ?',
            [$paused, $templateId, "{$time}:00", $audiences, $channels, $userId, $festivalId]
        );
        // Sync any upcoming automatic wish that has not started sending yet.
        $this->run(
            "UPDATE wishes w JOIN festival_dates d ON d.festival_date_id = w.festival_date_id
             SET w.audiences = ?, w.channels = ?, w.subject = ?, w.body = ?, w.send_time = ?,
                 w.send_at = TIMESTAMP(DATE_SUB(d.festival_date, INTERVAL w.advance_days DAY), ?)
             WHERE d.festival_id = ? AND d.festival_date >= CURDATE() AND w.auto_key = 1 AND w.status IN ('draft', 'approved')",
            [$audiences, $channels, $tpl->subject, $tpl->body, "{$time}:00", "{$time}:00", $festivalId]
        );
        return null;
    }

    /** Pause or resume an individual automated wish. */
    public function setAutomaticPaused(int $festivalId, bool $paused): bool {
        $fest = $this->find($festivalId);
        if (!$fest || !$fest->auto_send) { return false; }
        $this->run('UPDATE festivals SET auto_paused = ? WHERE festival_id = ? AND auto_send = 1', [(int) $paused, $festivalId]);
        return true;
    }
}
