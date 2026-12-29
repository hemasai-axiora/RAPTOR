<?php
/** Birthdays and upcoming holidays for the landing page, and their day-before notifications. */
class Celebration extends Model {

    private function run(string $sql, array $params = []): PDOStatement {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** The birthday falling in a given year. 29 February is celebrated on the 28th in other years. */
    public static function birthdayIn(string $dob, int $year): string {
        $md = substr($dob, 5, 5);
        return $year . '-' . ($md === '02-29' && !checkdate(2, 29, $year) ? '02-28' : $md);
    }

    private static function daysBetween(string $from, string $to): int {
        return (int) round((strtotime($to) - strtotime($from)) / 86400);
    }

    /**
     * Everyone with a birthday this month, topped up with the next ones so that at least $min are still to come.
     * @param object[] $people user_id, name, job_title, profile_photo, date_of_birth
     * @return object[] with date, days (negative = already celebrated) and this_month. The birth year is never passed on.
     */
    public static function birthdayList(array $people, string $today, int $min = 3): array {
        $year = (int) substr($today, 0, 4);
        $month = $later = [];
        foreach ($people as $p) {
            $date = self::birthdayIn($p->date_of_birth, $year);
            $thisMonth = substr($date, 0, 7) === substr($today, 0, 7);
            if (!$thisMonth && $date < $today) { $date = self::birthdayIn($p->date_of_birth, $year + 1); }
            $row = (object) ['user_id' => (int) $p->user_id, 'name' => (string) $p->name, 'job_title' => (string) ($p->job_title ?? ''),
                'photo' => (string) ($p->profile_photo ?? ''), 'date' => $date, 'days' => self::daysBetween($today, $date), 'this_month' => $thisMonth];
            if ($thisMonth) { $month[] = $row; } else { $later[] = $row; }
        }
        $byDate = fn($a, $b) => [$a->date, $a->name] <=> [$b->date, $b->name];
        usort($month, $byDate);
        usort($later, $byDate);
        $coming = array_values(array_filter($month, fn($r) => $r->days >= 0));
        $past = array_values(array_filter($month, fn($r) => $r->days < 0));
        return [...$coming, ...array_slice($later, 0, max(0, $min - count($coming))), ...$past];
    }

    private function people(): array {
        return $this->run("SELECT u.user_id, u.name, e.job_title, e.profile_photo, e.date_of_birth FROM employees e JOIN users u ON u.user_id = e.user_id
                           WHERE u.status = 'active' AND u.is_archived = 0 AND e.status = 'active' AND e.is_archived = 0 AND e.date_of_birth IS NOT NULL")->fetchAll(PDO::FETCH_OBJ);
    }

    public function birthdays(string $today, int $min = 3): array {
        return self::birthdayList($this->people(), $today, $min);
    }

    /** The next fixed holidays, today included. */
    public function holidays(string $today, int $limit = 3): array {
        $rows = $this->run('SELECT * FROM holidays WHERE holiday_date >= ? ORDER BY holiday_date LIMIT ' . (int) $limit, [$today])->fetchAll(PDO::FETCH_OBJ);
        foreach ($rows as $r) { $r->days = self::daysBetween($today, $r->holiday_date); }
        return $rows;
    }

    /** Data for the page. A failure here must never stop anyone from checking in. */
    public function forPage(): array {
        $today = date('Y-m-d');
        $festivals = ['festivals_today' => $this->festivals($today)];
        try {
            $birthdays = $this->birthdays($today);
            return $festivals + ['birthdays' => $birthdays, 'birthdays_today' => array_values(array_filter($birthdays, fn($b) => $b->days === 0)), 'upcoming_holidays' => $this->holidays($today)];
        } catch (Throwable $e) {
            error_log('Celebrations failed: ' . $e->getMessage());
            return $festivals + ['birthdays' => [], 'birthdays_today' => [], 'upcoming_holidays' => []];
        }
    }

    /** Today's festivals with their greeting text. Empty until migration 0111 has run. */
    private function festivals(string $today): array {
        try {
            require_once APPROOT . '/models/Festival.php';
            require_once APPROOT . '/models/Wish.php';
            require_once APPROOT . '/services/EmailService.php';
            $model = new Festival();
            $list = $model->today($today);
            $company = $list ? (new Wish())->companyName() : '';
            foreach ($list as $f) {
                $f->message = Wish::render((string) ($model->template((int) $f->template_id)->body ?? ''), ['name' => $_SESSION['user_name'] ?? 'team', 'festival' => Wish::shortName($f->name), 'company_name' => $company, 'year' => $f->year]);
            }
            return $list;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Tell every active user about tomorrow's birthdays and holidays. The unique dedupe key makes repeats harmless.
     * @return int notifications created
     */
    public function notifyTomorrow(string $today): int {
        $tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
        $label = date('D, d M', strtotime($tomorrow));
        $sent = 0;
        foreach ($this->people() as $p) {
            if (self::birthdayIn($p->date_of_birth, (int) substr($tomorrow, 0, 4)) !== $tomorrow) { continue; }
            $sent += $this->notifyAll("Birthday tomorrow: {$p->name}", "{$p->name} celebrates a birthday tomorrow ({$label}). Don't forget to send your wishes!",
                "birthday-{$p->user_id}-{$tomorrow}", (int) $p->user_id);
        }
        foreach ($this->run('SELECT holiday_name FROM holidays WHERE holiday_date = ?', [$tomorrow])->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $sent += $this->notifyAll("Holiday tomorrow: {$name}", "Tomorrow ({$label}) is a company holiday for {$name}.", "holiday-{$tomorrow}", 0);
        }
        return $sent;
    }

    private function notifyAll(string $title, string $message, string $key, int $exceptUser): int {
        return $this->run("INSERT IGNORE INTO notifications (user_id, title, message, type, action_url, severity, category, dedupe_key)
                           SELECT user_id, ?, ?, 'celebration', 'index.php?route=attendance/index', 'info', 'celebration', CONCAT(?, '-u', user_id)
                           FROM users WHERE status = 'active' AND is_archived = 0 AND user_id <> ?", [mb_substr($title, 0, 150), $message, $key, $exceptUser])->rowCount();
    }
}
