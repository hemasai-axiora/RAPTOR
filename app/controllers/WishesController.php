<?php
/**
 * Festival & Wishes Management.
 * wishes.view: see. wishes.manage: edit festivals, templates and posters, and prepare wishes. wishes.approve: allow sending.
 * card, poster and stop are public: the 32-character token in a message is the key to that one message.
 */
class WishesController extends Controller {

    private Festival $festivals;
    private Wish $wishes;

    public function __construct() {
        $this->festivals = $this->model('Festival');
        $this->wishes = $this->model('Wish');
    }

    private function page(string $view, string $title, array $data = []): void {
        $this->viewWithLayout("wishes/{$view}", 'main', $data + [
            'title' => "{$title} | Raptor CRM", 'active_tab' => 'wishes', 'tab' => $view,
            'can_manage' => Policy::can('wishes', 'manage'), 'can_approve' => Policy::can('wishes', 'approve'),
        ]);
    }

    /** Guard for every form post. CSRF is checked by requireAuth(). */
    private function post(string $action, string $fallback = 'index'): void {
        $this->requirePermission('wishes', $action);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { $this->redirect("index.php?route=wishes/{$fallback}"); }
    }

    private function finish(?string $error, string $success, string $to): void {
        $_SESSION[$error !== null ? 'attm_error' : 'attm_success'] = $error ?? $success;
        $this->redirect("index.php?route=wishes/{$to}");
    }

    private function year($value): int {
        $y = (int) $value;
        return $y >= 2020 && $y <= 2100 ? $y : (int) date('Y');
    }

    // ── Pages ──────────────────────────────────────────────────────────────

    public function index() {
        $this->requirePermission('wishes', 'view');
        $today = date('Y-m-d');
        $upcoming = $this->festivals->between($today, date('Y-m-d', strtotime('+45 days')));
        $next = (int) date('Y') + 1;
        $this->page('index', 'Festival & Wishes', [
            'upcoming' => $upcoming, 'today_list' => array_values(array_filter($upcoming, fn($f) => $f->days === 0)),
            'soon' => count(array_filter($upcoming, fn($f) => $f->days > 0 && $f->days <= 30)),
            'unconfirmed' => array_values(array_filter($upcoming, fn($f) => !$f->is_confirmed)),
            'counts' => $this->wishes->counts((int) date('Y')), 'year' => (int) date('Y'),
            'next_year' => $next, 'missing_next' => (int) date('n') >= 10 ? $this->festivals->missingDates($next) : 0,
            'wishes' => array_slice($this->wishes->all(), 0, 6), 'paused' => $this->wishes->paused(),
        ]);
    }

    public function festivals() {
        $this->requirePermission('wishes', 'view');
        $year = $this->year($_GET['year'] ?? (date('n') >= 11 ? date('Y') + 1 : date('Y')));
        $this->page('festivals', 'Festivals', ['year' => $year, 'festivals' => $this->festivals->yearList($year), 'templates' => $this->festivals->templates()]);
    }

    public function sent() {
        $this->requirePermission('wishes', 'view');
        $status = in_array($_GET['status'] ?? '', ['draft', 'approved', 'sending', 'sent', 'missed', 'cancelled'], true) ? $_GET['status'] : '';
        $this->page('sent', 'Wishes', ['wishes' => $this->wishes->all($status), 'status' => $status]);
    }

    public function automatic() {
        $this->requirePermission('wishes', 'view');
        $year = (int) date('Y');
        $this->page('automatic', 'Automate Wishes', [
            'auto_wishes' => $this->festivals->automaticList($year),
            'festivals' => array_values(array_filter($this->festivals->yearList($year), fn($f) => (int) $f->is_active === 1)),
            'templates' => $this->festivals->templates(true),
            'paused' => $this->wishes->paused(),
            'company' => $this->wishes->companyName(),
            'year' => $year,
        ]);
    }

    public function templates() {
        $this->requirePermission('wishes', 'view');
        $this->page('templates', 'Greeting Templates', ['templates' => $this->festivals->templates()]);
    }

    public function posters() {
        $this->requirePermission('wishes', 'view');
        $this->page('posters', 'Festival Posters', ['posters' => $this->festivals->posters(), 'festivals' => $this->festivals->yearList((int) date('Y'))]);
    }

    public function animations() {
        $this->requirePermission('wishes', 'view');
        $used = [];
        foreach ($this->festivals->yearList((int) date('Y')) as $f) { if ($f->is_active) { $used[$f->theme][] = $f->name; } }
        $this->page('animations', 'Festival Animations', ['used' => $used]);
    }

    public function compose($id = 0) {
        $this->requirePermission('wishes', 'manage');
        $wish = (int) $id ? $this->wishes->find((int) $id) : null;
        if ((int) $id && (!$wish || !in_array($wish->status, ['draft', 'approved'], true))) { $this->finish('This wish can no longer be changed.', '', 'sent'); }
        $options = $this->festivals->between(date('Y-m-d'), date('Y-m-d', strtotime('+365 days')));
        foreach ($options as $o) { $t = $this->festivals->template((int) $o->template_id); $o->subject = $t->subject ?? ''; $o->body = $t->body ?? ''; }
        $this->page('compose', $wish ? 'Change Wish' : 'New Wish', [
            'tab' => 'sent', 'wish' => $wish, 'options' => $options, 'selected' => $wish ? (int) $wish->festival_date_id : (int) ($_GET['date'] ?? 0),
            'templates' => $this->festivals->templates(true), 'posters' => $this->festivals->posters(), 'wa_templates' => $this->wishes->whatsappTemplates(), 'company' => $this->wishes->companyName(),
        ]);
    }

    public function show($id = 0) {
        $this->requirePermission('wishes', 'view');
        $wish = $this->wishes->find((int) $id);
        if (!$wish) { $this->finish('That wish was not found.', '', 'sent'); }
        $open = in_array($wish->status, ['draft', 'approved'], true);
        $reach = $open ? $this->wishes->recipients($wish->audiences, $wish->channels) : ['list' => [], 'no_address' => 0, 'opted_out' => 0];
        $external = count(array_filter($reach['list'], fn($r) => $r->channel === 'email' && $r->audience !== 'employees'));
        $this->page('show', 'Wish', [
            'tab' => 'sent', 'wish' => $wish, 'open' => $open, 'reach' => $reach, 'blockers' => $open ? $this->wishes->blockers($wish, $reach['list']) : [],
            'already' => $open ? $this->wishes->alreadyGreeted($wish, $reach['list']) : 0,
            'external' => $external, 'external_minutes' => (int) ceil($external * EmailService::getMarketingConfig()['pacing_seconds'] / 60),
            'window_minutes' => $this->sendingMinutes($wish),
            'deliveries' => $open ? [] : $this->wishes->deliveries((int) $wish->wish_id), 'company' => $this->wishes->companyName(), 'paused' => $this->wishes->paused(),
        ]);
    }

    /** Minutes available between the send time and the end of the festival day, within sending hours. */
    private function sendingMinutes(object $wish): int {
        $minutes = fn(string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        [$from, $to] = [$minutes(Wish::DAY_START), $minutes(Wish::DAY_END)];
        return $to - $minutes(substr($wish->send_at, 11, 5)) + (int) $wish->advance_days * ($to - $from);
    }

    // ── Actions ────────────────────────────────────────────────────────────

    public function saveDates() {
        $this->post('manage', 'festivals');
        $year = $this->year($_POST['year'] ?? 0);
        $r = $this->festivals->saveDates($year, (array) ($_POST['dates'] ?? []), (array) ($_POST['confirmed'] ?? []));
        if ($r['saved']) { $this->audit("Updated {$r['saved']} festival date(s) for {$year}", 'festival_dates'); }
        $this->finish($r['errors'] ? "{$r['saved']} saved. " . implode(' ', array_slice($r['errors'], 0, 5)) : null, "{$r['saved']} date(s) updated for {$year}.", "festivals&year={$year}");
    }

    public function importDates() {
        $this->post('manage', 'festivals');
        $year = $this->year($_POST['year'] ?? 0);
        $file = $_FILES['csv'] ?? [];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $file['size'] > 1048576) { $this->finish('Choose a CSV file smaller than 1 MB.', '', "festivals&year={$year}"); }
        $r = $this->festivals->importCsv($file['tmp_name'], $year);
        if ($r['saved']) { $this->audit("Imported {$r['saved']} festival date(s) for {$year}", 'festival_dates'); }
        $more = count($r['errors']) > 5 ? ' And ' . (count($r['errors']) - 5) . ' more.' : '';
        $this->finish($r['errors'] ? "{$r['saved']} imported. " . implode(' ', array_slice($r['errors'], 0, 5)) . $more : null, "{$r['saved']} date(s) imported. Check them, then tick Confirmed.", "festivals&year={$year}");
    }

    public function saveFestival() {
        $this->post('manage', 'festivals');
        $id = (int) ($_POST['festival_id'] ?? 0);
        $error = $this->festivals->saveFestival($id, $_POST, (int) $_SESSION['user_id'], Policy::can('wishes', 'approve'));
        if ($error === null) { $this->audit('Saved festival ' . mb_substr((string) $_POST['name'], 0, 120), 'festivals', $id ?: null, null, array_diff_key($_POST, ['csrf_token' => 1])); }
        $this->finish($error, 'Festival saved.', 'festivals&year=' . $this->year($_POST['year'] ?? 0));
    }

    public function saveTemplate() {
        $this->post('manage', 'templates');
        $id = (int) ($_POST['template_id'] ?? 0);
        $error = $this->festivals->saveTemplate($id, $_POST);
        if ($error === null) { $this->audit('Saved greeting template ' . mb_substr((string) $_POST['name'], 0, 100), 'wish_templates', $id ?: null); }
        $this->finish($error, 'Template saved. Wishes already prepared keep their own text.', 'templates');
    }

    public function uploadPoster() {
        $this->post('manage', 'posters');
        $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 100);
        $festival = (int) ($_POST['festival_id'] ?? 0) ?: null;
        if ($title === '' || ($festival && !$this->festivals->find($festival))) { $this->finish('Enter a title for the poster.', '', 'posters'); }
        $file = $_FILES['poster'] ?? [];
        // Emails load the poster at full size, so keep it light. Storage accepts PDF too; a poster must be a picture.
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $file['size'] > 3 * 1048576 || !in_array(@getimagesize($file['tmp_name'])['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $this->finish('Choose a JPG, PNG or WebP picture up to 3 MB.', '', 'posters');
        }
        try { $key = Storage::put($file, 'wish-posters'); } catch (RuntimeException $e) { $this->finish($e->getMessage(), '', 'posters'); }
        $this->festivals->addPoster($festival, $title, $key, (int) $_SESSION['user_id']);
        $this->audit("Added festival poster {$title}", 'festival_posters');
        $this->finish(null, 'Poster added.', 'posters');
    }

    public function archivePoster() {
        $this->post('manage', 'posters');
        $id = (int) ($_POST['poster_id'] ?? 0);
        $this->festivals->archivePoster($id);
        $this->audit('Archived festival poster', 'festival_posters', $id);
        $this->finish(null, 'Poster archived. Wishes that already use it keep it.', 'posters');
    }

    public function save() {
        $this->post('manage', 'sent');
        $id = (int) ($_POST['wish_id'] ?? 0);
        $r = $this->wishes->save($id, $_POST, (int) $_SESSION['user_id']);
        if ($r['error'] !== null) {
            $_SESSION['wish_form'] = array_intersect_key($_POST, array_flip(['festival_date_id', 'audiences', 'channels', 'subject', 'body', 'poster_id', 'whatsapp_template_id', 'advance_days', 'send_time']));
            $this->finish($r['error'], '', 'compose' . ($id ? "/{$id}" : ''));
        }
        $this->audit(($id ? 'Changed' : 'Prepared') . ' festival wish', 'wishes', $r['id']);
        $this->finish(null, 'Wish saved as a draft. It is not sent until it is approved.', "show/{$r['id']}");
    }

    public function approve() {
        $this->post('approve', 'sent');
        $id = (int) ($_POST['wish_id'] ?? 0);
        $wish = $this->wishes->find($id);
        if (!$wish) { $this->finish('That wish was not found.', '', 'sent'); }
        $why = $this->wishes->blockers($wish, $this->wishes->recipients($wish->audiences, $wish->channels)['list']);
        // The approver agrees to the text on screen; if it changed meanwhile they must look again.
        if (!hash_equals(sha1("{$wish->subject}|{$wish->body}|{$wish->audiences}|{$wish->channels}|{$wish->send_at}"), (string) ($_POST['seen'] ?? ''))) { $why[] = 'The wish was changed after you opened it. Check it again.'; }
        $ok = !$why && $this->wishes->approve($id, (int) $_SESSION['user_id']);
        if ($ok) { $this->audit("Approved festival wish for {$wish->festival_name}", 'wishes', $id); }
        $this->finish($ok ? null : ($why ? implode(' ', $why) : 'Only a draft can be approved.'), 'Approved. Sending starts ' . date('j M Y, g:i A', strtotime(max($wish->send_at, date('Y-m-d H:i:s')))) . '.', "show/{$id}");
    }

    public function cancel() {
        $this->post('manage', 'sent');
        $id = (int) ($_POST['wish_id'] ?? 0);
        $ok = $this->wishes->cancel($id);
        if ($ok) { $this->audit('Cancelled festival wish', 'wishes', $id); }
        $this->finish($ok ? null : 'This wish has already finished.', 'Cancelled. Nothing more will be sent.', "show/{$id}");
    }

    public function retry() {
        $this->post('approve', 'sent');
        $id = (int) ($_POST['wish_id'] ?? 0);
        $n = $this->wishes->retryFailed($id);
        if ($n) { $this->audit("Retried {$n} failed festival message(s)", 'wishes', $id); }
        $this->finish($n ? null : 'There is nothing to try again, or the festival is over.', "{$n} message(s) will be tried again.", "show/{$id}");
    }

    /** Email the signed-in user a copy. */
    public function test() {
        $this->post('manage', 'sent');
        $id = (int) ($_POST['wish_id'] ?? 0);
        $wish = $this->wishes->find($id);
        $s = Database::getInstance()->getConnection()->prepare('SELECT name, email FROM users WHERE user_id = ?');
        $s->execute([(int) $_SESSION['user_id']]);
        $me = $s->fetch(PDO::FETCH_OBJ);
        if (!$wish || !$me) { $this->finish('That wish was not found.', '', 'sent'); }
        $company = $this->wishes->companyName();
        $v = ['name' => $me->name, 'festival' => Wish::shortName($wish->festival_name), 'company_name' => $company, 'year' => $wish->year];
        $m = (object) ['theme' => $wish->theme, 'greeting' => $wish->greeting, 'recipient_name' => $me->name];
        [$html, $text] = WishSender::emailBody($m, Wish::render($wish->body, $v), $company, ['card' => UnsubscribeService::getPublicBaseUrl() . "/index.php?route=wishes/show/{$id}"]);
        $r = EmailService::send($me->email, $me->name, '[Test] ' . Wish::render($wish->subject, $v), $html, $text);
        if (empty($r['success'])) { error_log('Festival wish test email failed: ' . ($r['error'] ?? '')); }
        $this->finish(!empty($r['success']) ? null : 'The test email could not be sent. Check the mail settings.', "Test sent to {$me->email}. It leaves out the poster.", "show/{$id}");
    }

    public function pause() {
        $this->post('approve');
        $on = !empty($_POST['paused']);
        $this->wishes->setPaused($on);
        $this->audit($on ? 'Paused all festival wishes' : 'Resumed festival wishes', 'settings');
        $to = ($_POST['redirect_to'] ?? '') === 'automatic' ? 'automatic' : 'index';
        $this->finish(null, $on ? 'All festival wishes are paused.' : 'Sending resumed.', $to);
    }

    public function saveAutomatic() {
        $this->post('approve', 'automatic');
        $id = (int) ($_POST['festival_id'] ?? 0);
        $error = $this->festivals->saveAutomatic($id, $_POST, (int) $_SESSION['user_id']);
        if ($error === null) {
            $this->audit('Saved automated wish', 'festivals', $id, null, array_diff_key($_POST, ['csrf_token' => 1]));
        }
        $this->finish($error, 'Automated wish saved.', 'automatic');
    }

    public function toggleAutomaticPause() {
        $this->post('approve', 'automatic');
        $id = (int) ($_POST['festival_id'] ?? 0);
        $on = !empty($_POST['paused']);
        $ok = $this->festivals->setAutomaticPaused($id, $on);
        if ($ok) {
            $this->audit($on ? 'Paused automated wish' : 'Resumed automated wish', 'festivals', $id);
        }
        $this->finish($ok ? null : 'Automated wish not found.', $on ? 'Automated wish paused.' : 'Automated wish resumed.', 'automatic');
    }

    // ── Public, by token ───────────────────────────────────────────────────

    private function delivery($token): object {
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        $m = $this->wishes->byToken((string) $token);
        if (!$m) { http_response_code(404); die('This link is not valid.'); }
        return $m;
    }

    /** The animated greeting card. */
    public function card($token = '') {
        $m = $this->delivery($token);
        $company = $this->wishes->companyName();
        $this->view('wishes/card', ['m' => $m, 'company' => $company, 'token' => (string) $token,
            'message' => Wish::render($m->body, ['name' => $m->recipient_name, 'festival' => Wish::shortName($m->festival_name), 'company_name' => $company, 'year' => $m->year])]);
    }

    public function poster($token = '') {
        $m = $this->delivery($token);
        if (!$m->poster_key) { http_response_code(404); die('No poster.'); }
        if (defined('STORAGE_PROVIDER') && STORAGE_PROVIDER === 's3') { header('Location: ' . Storage::presign($m->poster_key)); exit(); }
        $path = Storage::path($m->poster_key);
        if ($path === null) { http_response_code(404); die('No poster.'); }
        header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($path));
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=86400');
        readfile($path);
        exit();
    }

    /**
     * Unsubscribe. Opening the link only shows a button, because mail scanners open links.
     * A post needs no CSRF token: mail programs post here directly (RFC 8058) and the token is the proof.
     */
    public function stop($token = '') {
        $m = $this->delivery($token);
        $done = false;
        if ($m->channel !== 'in_app' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { $this->wishes->optOut($m); $done = true; }
        $this->view('wishes/stop', ['m' => $m, 'done' => $done, 'token' => (string) $token]);
    }
}
