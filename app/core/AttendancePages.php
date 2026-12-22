<?php
/** Shared by the attendance, roster, regularization and leave setup controllers. */
require_once APPROOT . '/models/Roster.php';
require_once APPROOT . '/services/AttendanceAccess.php';

trait AttendancePages {

    /** Stop with a 403 unless the user holds the permission for at least one person. */
    protected function requireAccess(string $permission): void {
        if (AttendanceAccess::can($permission)) { return; }
        $this->denyAccess();
    }

    protected function denyAccess(): void {
        if ($this->isAjax()) { $this->jsonError('You do not have permission to perform this action.', 403); }
        http_response_code(403);
        $this->viewWithLayout('errors/403', 'main', ['title' => 'Access Denied', 'active_tab' => '', 'message' => 'You do not have permission to access this resource.']);
        exit();
    }

    protected function requirePost(string $fallback): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { $this->redirect($fallback); }
    }

    /** Store the outcome for the next page. */
    protected function flash(?string $error, string $success = ''): void {
        $_SESSION[$error !== null ? 'attm_error' : 'attm_success'] = $error ?? $success;
    }

    /** Return to the page a form was opened from, rebuilt from known parameters only. */
    protected function goBack(string $fallback): void {
        parse_str((string) ($_POST['back'] ?? ''), $q);
        $routes = ['attendance/muster', 'attendance/calendar', 'attendance/overtime', 'roster/index', 'regularization/approvals'];
        if (!in_array($q['route'] ?? '', $routes, true)) { $this->redirect($fallback); }
        $keep = array_intersect_key($q, array_flip(['route', 'month', 'date', 'view', 'tab', 'department', 'team_id', 'designation', 'manager_id', 'user_id']));
        $this->redirect('index.php?' . http_build_query(array_filter($keep, 'is_string')));
    }

    protected function dateParam(array $src, string $key, string $default): string {
        $v = (string) ($src[$key] ?? '');
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : $default;
    }

    protected function monthParam(): string {
        $v = (string) ($_GET['month'] ?? '');
        return preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $v) ? $v : date('Y-m');
    }

    /** Department / team / designation / manager / employee filters. */
    protected function peopleFilters(): array {
        $f = [];
        foreach (['department', 'designation'] as $k) { $f[$k] = mb_substr(trim((string) ($_GET[$k] ?? '')), 0, 150); }
        foreach (['team_id', 'manager_id', 'user_id'] as $k) { $f[$k] = max(0, (int) ($_GET[$k] ?? 0)); }
        return $f;
    }
}
