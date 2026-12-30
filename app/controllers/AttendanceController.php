<?php
/**
 * Raptor CRM — Attendance (Sprint 2)
 * Sales persons check in/out with a selfie + GPS. Managers/team leaders can
 * view (approvals come in Sprint 3). Check-in/out are JSON/AJAX endpoints so
 * the responsive UI can capture camera + location before posting.
 */

require_once APPROOT . '/core/AttendancePages.php';

class AttendanceController extends Controller {
    use AttendancePages;

    private $att;

    public function __construct() {
        $this->requireAuth();
        $this->att = $this->model('Attendance');
    }

    /** Self attendance screen. */
    public function index() {
        $this->requirePermission('attendance', 'view');
        if ($_SESSION['user_role'] === 'admin') {
            $this->redirect('index.php?route=dashboard/index');
        }
        $userId = (int) $_SESSION['user_id'];
        $today  = $this->att->getToday($userId);
        $topPerformers = [];
        try {
            $topPerformers = $this->model('Performance')->topPerformers(3, 'weekly');
        } catch (Throwable $e) {
            $topPerformers = [];
        }
        $data = [
            'title'          => 'My Attendance | Raptor CRM',
            'active_tab'     => 'attendance',
            'today'          => $today,
            'has_consent'    => $this->att->hasConsent($userId),
            'shift'          => $this->att->getShiftForUser($userId, $this->att->currentWorkDate($userId)),
            'open_break'     => $today ? $this->att->getOpenBreak($today->attendance_id) : null,
            'top_performers' => $topPerformers,
        ] + $this->model('Celebration')->forPage();
        $this->viewWithLayout('attendance/index', 'main', $data);
    }

    /** Start a break (JSON). */
    public function breakStart() {
        $this->requireAuthApi();
        $reason = isset($_POST['reason']) ? substr(trim($_POST['reason']), 0, 150) : null;
        $res = $this->att->startBreak((int) $_SESSION['user_id'], $reason);
        if (!$res['ok']) { $this->jsonError($res['message']); }
        $this->audit('Break started', 'attendance');
        $this->jsonOk(null, $res['message']);
    }

    /** End a break (JSON). */
    public function breakEnd() {
        $this->requireAuthApi();
        $res = $this->att->endBreak((int) $_SESSION['user_id']);
        if (!$res['ok']) { $this->jsonError($res['message']); }
        $this->audit('Break ended', 'attendance');
        $this->jsonOk(['minutes' => $res['minutes'] ?? 0], $res['message']);
    }

    /** Record location-tracking consent (JSON). */
    public function consent() {
        $this->requireAuthApi();
        $cfg = $this->att->getShiftConfig();
        $ok = $this->att->saveConsent(
            (int) $_SESSION['user_id'],
            $_SERVER['REMOTE_ADDR'] ?? null,
            $cfg['policy_version']
        );
        if (!$ok) { $this->jsonError('Could not save consent.'); }
        $this->audit('Attendance consent granted', 'location_consent');
        $this->jsonOk(null, 'Consent recorded.');
    }

    /** Check in (JSON): expects selfie data URL + lat/lng/accuracy. */
    public function checkin() {
        $this->requireAuthApi();
        $userId = (int) $_SESSION['user_id'];

        if (!$this->att->hasConsent($userId)) {
            $this->jsonError('Location consent is required before checking in.', 403);
        }

        $in = $this->collectCapture();
        if ($in === null) { return; } // error already emitted

        $res = $this->att->checkIn($userId, $in);
        if (!$res['ok']) { $this->jsonError($res['message']); }
        $this->management()->afterPunch($userId, $res, false);

        $this->audit('Checked in' . ($res['is_late'] ? ' (LATE)' : ''), 'attendance');
        $this->jsonOk(['is_late' => $res['is_late']], $res['message']);
    }

    /** Check out (JSON). */
    public function checkout() {
        $this->requireAuthApi();
        $userId = (int) $_SESSION['user_id'];

        $in = $this->collectCapture();
        if ($in === null) { return; }

        $res = $this->att->checkOut($userId, $in);
        if (!$res['ok']) { $this->jsonError($res['message']); }
        $this->management()->afterPunch($userId, $res, true);

        $this->audit('Checked out', 'attendance');
        $this->jsonOk(['worked_minutes' => $res['worked_minutes'], 'is_early' => $res['is_early']], $res['message']);
    }

    /** Overtime Auto Check-out Endpoint (JSON) */
    public function autoCheckout() {
        $this->requireAuthApi();
        $userId = (int) $_SESSION['user_id'];
        $today = $this->att->getToday($userId);

        if (!$today || !$today->login_at) {
            $this->jsonError('No active check-in record found to auto check-out.');
            return;
        }

        if ($today->logout_at) {
            $this->jsonOk(null, 'Already checked out today.');
            return;
        }

        $in = [
            'selfie_key' => $today->login_selfie_url ?? 'attendance/overtime_auto_checkout.jpg',
            'lat'        => $today->login_lat,
            'lng'        => $today->login_lng,
            'accuracy'   => $today->login_accuracy_m,
            'device'     => 'Overtime Auto-Logout (' . substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 100) . ')',
            'ip'         => $_SERVER['REMOTE_ADDR'] ?? null,
        ];

        $res = $this->att->checkOut($userId, $in);
        if (!$res['ok']) {
            $this->jsonError($res['message']);
            return;
        }
        $this->management()->afterPunch($userId, $res, true);

        $this->audit('Overtime auto clock-out executed after the maximum shift hours', 'attendance');
        $this->jsonOk(['worked_minutes' => $res['worked_minutes']], 'Overtime duty completed — auto clocked out successfully.');
    }


    /** Live status check endpoint (JSON) for real-time polling of approval status and timers. */
    public function status() {
        $this->requireAuthApi();
        $userId = (int) $_SESSION['user_id'];
        $today = $this->att->getToday($userId);

        if (!$today) {
            $this->jsonOk(['has_login' => false, 'attendance_status' => null]);
            return;
        }

        $this->jsonOk([
            'has_login'         => !empty($today->login_at),
            'has_logout'        => !empty($today->logout_at),
            'attendance_status' => $today->attendance_status,
            'rejection_reason'  => $today->rejection_reason,
            'approved_at'       => $today->approved_at ? formatToLocalTime($today->approved_at, 'h:i A') : null,
            'login_at'          => $today->login_at,
            'login_time_formatted' => formatToLocalTime($today->login_at, 'h:i A'),
            'requested_at'      => $today->requested_at ?? $today->login_at,
            'worked_minutes'    => (int) $today->worked_minutes,
            'break_minutes'     => (int) $today->break_minutes,
        ]);
    }

    /** Auto-approve endpoint (JSON) for automated approval workflow / interactive trigger. */
    public function autoApprove() {
        $this->requireAuthApi();
        $userId = (int) $_SESSION['user_id'];
        $res = $this->att->autoApproveRecord($userId);
        if ($res) {
            $this->audit('Automated attendance approval executed', 'attendance');
            $this->jsonOk(null, 'Attendance status successfully auto-approved!');
        } else {
            $this->jsonError('No pending attendance record found to auto-approve.');
        }
    }


    // ================= Oversight: approvals & report =================

    private function requireOversight() {
        $this->requirePermission('attendance', 'approve');
    }

    /** Pending attendance exceptions queue (scoped to the viewer's team subtree). */
    public function approvals() {
        $this->requireOversight();
        $data = [
            'title'      => 'Attendance Approvals | Raptor CRM',
            'active_tab' => 'attendance_approvals',
            'pending'    => $this->att->getPendingApprovals($this->visibleUserIds()),
        ];
        $this->viewWithLayout('attendance/approvals', 'main', $data);
    }

    public function approve($id = 0) {
        $this->requireOversight();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->requireAuth(); // re-validates CSRF on POST
            if ($this->inScope((int) $id)) {
                $ok = $this->att->setApproval((int) $id, 'Approved', (int) $_SESSION['user_id']);
                if ($ok) { $this->audit('Approved attendance #' . (int) $id, 'attendance', (int) $id); }
            }
        }
        $this->redirect('index.php?route=attendance/approvals');
    }

    /** Bulk automate approval for all visible pending attendance requests. */
    public function approveAll() {
        $this->requireOversight();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->requireAuth();
            $pending = $this->att->getPendingApprovals($this->visibleUserIds());
            $count = 0;
            $approverId = (int) $_SESSION['user_id'];
            foreach ($pending as $p) {
                if ($this->inScope((int) $p->attendance_id)) {
                    $ok = $this->att->setApproval((int) $p->attendance_id, 'Approved', $approverId, 'Automated bulk approval');
                    if ($ok) { $count++; }
                }
            }
            if ($count > 0) {
                $this->audit("Bulk automated approval of $count attendance requests", 'attendance');
                $_SESSION['att_msg'] = "$count attendance request(s) automatically approved!";
            }
        }
        $this->redirect('index.php?route=attendance/approvals');
    }


    public function reject($id = 0) {
        $this->requireOversight();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->requireAuth();
            $remark = isset($_POST['remark']) ? substr(trim($_POST['remark']), 0, 255) : null;
            if ($this->inScope((int) $id)) {
                $ok = $this->att->setApproval((int) $id, 'Rejected', (int) $_SESSION['user_id'], $remark);
                if ($ok) { $this->audit('Rejected attendance #' . (int) $id, 'attendance', (int) $id); }
            }
        }
        $this->redirect('index.php?route=attendance/approvals');
    }

    /** Ensure the target attendance row belongs to a user the approver may see, and matches hierarchy. */
    private function inScope(int $attendanceId): bool {
        $rec = $this->att->getById($attendanceId);
        if (!$rec) { return false; }

        $role = $_SESSION['user_role'];
        $uid  = (int) $_SESSION['user_id'];

        // Enforce: Cannot approve their own attendance
        if ((int) $rec->user_id === $uid) {
            return false;
        }

        // Fetch owner details
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT u.user_id, r.role_name, e.reporting_manager_id 
                              FROM users u 
                              JOIN roles r ON u.role_id = r.role_id
                              LEFT JOIN employees e ON u.user_id = e.user_id 
                              WHERE u.user_id = :uid");
        $stmt->execute([':uid' => $rec->user_id]);
        $owner = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$owner) { return false; }

        // Enforce specific approval workflow hierarchy:
        if ($role === 'manager' || $role === 'team_leader') {
            // Manager/Team Leader can only approve employees assigned to them (Employee / Sales Person)
            return in_array($owner->role_name, ['employee', 'sales_person'], true) && (int) $owner->reporting_manager_id === $uid;
        }

        if ($role === 'hr') {
            // HR can only approve Manager, Team Leader, Finance, and Analyst attendance
            return in_array($owner->role_name, ['manager', 'team_leader', 'finance', 'analyst'], true);
        }

        if (in_array($role, ['admin', 'ceo', 'employer'], true)) {
            return true;
        }

        return false;
    }

    public function report() {
        $this->requireOversight();
        $d = $this->buildReportData();
        $data = [
            'title'          => 'Attendance Report | Raptor CRM',
            'active_tab'     => 'attendance_report',
            'from'           => $d['from'],
            'to'             => $d['to'],
            'month'          => $d['month'],
            'report_view'    => $d['view'],
            'team_id'        => $d['team_id'],
            'user_id'        => $d['user_id'],
            'teams'          => $this->att->getTeams(),
            'employees'      => $d['employees'],
            'rows'           => $d['rows'],
            'summary'        => $d['summary'],
            'team_summary'   => $d['team_summary'],
            'not_checked_in' => $d['not_checked_in'],
            'error'          => $d['error'],
        ];
        $this->viewWithLayout('attendance/report', 'main', $data);
    }

    /** Native .xlsx export: Daily Log, Employee Summary and Team Summary sheets. */
    public function exportReport() {
        $this->requireOversight();
        $d = $this->buildReportData();
        if ($d['error'] !== '') {
            $_SESSION['report_error'] = $d['error'];
            $this->redirect('index.php?route=attendance/report&' . $this->reportQuery($d));
            return;
        }

        if (!class_exists('AttendanceExcelService')) {
            require_once APPROOT . '/services/AttendanceExcelService.php';
        }
        $xlsx = AttendanceExcelService::buildWorkbook($d['from'], $d['to'], $d['rows'], $d['not_checked_in'], $d['summary'], $d['team_summary']);
        $fname = $d['month']
            ? 'attendance_' . $d['month'] . '.xlsx'
            : (($d['from'] === $d['to']) ? 'attendance_' . $d['to'] . '.xlsx' : 'attendance_' . $d['from'] . '_to_' . $d['to'] . '.xlsx');

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . strlen($xlsx));
        header('Cache-Control: max-age=0');
        echo $xlsx;
        exit();
    }

    /**
     * Shared by the page and the export: validate filters, back-fill auto-absent for
     * past working days, then load logs + employee summary + team summary.
     */
    private function buildReportData(): array {
        [$from, $to, $month] = $this->reportRange();
        $view = in_array($_GET['view'] ?? '', ['logs', 'employees', 'teams'], true) ? $_GET['view'] : 'logs';
        $teamId = (int) ($_GET['team_id'] ?? 0) ?: null;
        $userId = (int) ($_GET['user_id'] ?? 0) ?: null;
        $today = date('Y-m-d');

        $out = [
            'from' => $from, 'to' => $to, 'month' => $month, 'view' => $view,
            'team_id' => $teamId, 'user_id' => $userId, 'error' => '',
            'rows' => [], 'summary' => [], 'team_summary' => [], 'not_checked_in' => [], 'employees' => [],
        ];
        if ($to < $from) {
            $out['error'] = 'To Date cannot be earlier than From Date.';
            return $out;
        }
        if ($from > $today || $to > $today) {
            $out['error'] = 'From Date and To Date cannot be in the future.';
            return $out;
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 92) {
            $out['error'] = 'Please choose a range of at most 3 months.';
            return $out;
        }

        // Every past working day in the range gets its auto-absent rows (not just the To date).
        $this->att->autoMarkAbsentRange($from, $to);

        $role = strtolower(trim((string)($_SESSION['user_role'] ?? $_SESSION['role_name'] ?? '')));
        // Managers and team leaders see their team only.
        $visibleIds = in_array($role, ['admin', 'hr', 'ceo', 'employer'], true) ? null : $this->visibleUserIds();

        $out['employees'] = $this->att->getReportUsers($from, $to, $visibleIds, $teamId);
        $out['rows'] = $this->att->getReport(['from' => $from, 'to' => $to, 'user_ids' => $visibleIds, 'team_id' => $teamId, 'user_id' => $userId]);
        $out['summary'] = $this->att->getSummary($from, $to, $visibleIds, $teamId, $userId);
        $out['team_summary'] = AttendanceReportService::teamRollup($out['summary']);
        $notChecked = $this->att->getNotCheckedInUsers($to, $visibleIds, $teamId);
        if ($userId) {
            $notChecked = array_values(array_filter($notChecked, fn($n) => (int) $n->user_id === $userId));
        }
        $out['not_checked_in'] = $notChecked;
        return $out;
    }

    private function reportQuery(array $d): string {
        return http_build_query(array_filter([
            'from' => $d['from'], 'to' => $d['to'], 'month' => $d['month'], 'view' => $d['view'],
            'team_id' => $d['team_id'], 'user_id' => $d['user_id'],
        ]));
    }

    /**
     * Parse filters. `month=YYYY-MM` selects that calendar month (capped at today);
     * otherwise from/to, defaulting to the present date only.
     */
    private function reportRange(): array {
        $month = (!empty($_GET['month']) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['month'])) ? $_GET['month'] : '';
        if ($month !== '') {
            $from = $month . '-01';
            $to = min(date('Y-m-t', strtotime($from)), date('Y-m-d'));
            if ($from > date('Y-m-d')) {
                $to = $from; // future month → validation error downstream
            }
            return [$from, $to, $month];
        }
        $to   = (!empty($_GET['to'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']))   ? $_GET['to']   : date('Y-m-d');
        $from = (!empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'])) ? $_GET['from'] : date('Y-m-d');
        return [$from, $to, ''];
    }

    /**
     * Shared: pull selfie + geo + device from the request, store the selfie,
     * and return a normalized array. Emits a JSON error and returns null on failure.
     */
    private function collectCapture(): ?array {
        $selfie = $_POST['selfie'] ?? '';
        if ($selfie === '') {
            $this->jsonError('A selfie is required.');
            return null;
        }

        try {
            $selfieKey = Storage::putDataUrl($selfie, 'attendance');
        } catch (Exception $e) {
            $this->jsonError('Selfie upload failed: ' . $e->getMessage());
            return null;
        }

        // Latitude/longitude are optional but strongly encouraged; store null if absent.
        $lat = (isset($_POST['lat']) && is_numeric($_POST['lat'])) ? (float) $_POST['lat'] : null;
        $lng = (isset($_POST['lng']) && is_numeric($_POST['lng'])) ? (float) $_POST['lng'] : null;
        $acc = (isset($_POST['accuracy']) && is_numeric($_POST['accuracy'])) ? (int) $_POST['accuracy'] : null;

        return [
            'selfie_key' => $selfieKey,
            'lat'        => $lat,
            'lng'        => $lng,
            'accuracy'   => $acc,
            'device'     => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
            'ip'         => $_SERVER['REMOTE_ADDR'] ?? null,
        ];
    }

    // ================= Muster, calendar, dashboard, overtime, policy =================

    private function management(): AttendanceManagement {
        return $this->model('AttendanceManagement');
    }

    /** Employees as rows, dates as columns. */
    public function muster() {
        $this->requireAccess('attendance_muster.view');
        $mgmt = $this->management();
        $month = $this->monthParam();
        [$from, $to] = [$month . '-01', date('Y-m-t', strtotime($month . '-01'))];
        $scope = AttendanceAccess::scope('attendance_muster.view');
        $filters = $this->peopleFilters();
        $this->att->autoMarkAbsentRange($from, $to);
        $users = $mgmt->employees($scope, $filters, $from, $to);
        $this->viewWithLayout('attendance/muster', 'main', [
            'title' => 'Attendance Muster | Raptor CRM', 'active_tab' => 'attendance_muster',
            'month' => $month, 'filters' => $filters, 'options' => $mgmt->filterOptions($scope), 'users' => $users,
            'muster' => $mgmt->muster($users, $from, $to), 'leave_codes' => $mgmt->leaveCodes(), 'paid_codes' => $mgmt->leaveCodes(true),
            'correct_scope' => AttendanceAccess::scope('attendance_muster.correct'), 'locked' => $mgmt->isLocked($from),
            'corrections' => $mgmt->corrections($scope, $from, $to, $filters['user_id'] ?: null),
        ]);
    }

    /** Save one muster cell (HR / Admin). */
    public function correct() {
        $this->requirePost('index.php?route=attendance/muster');
        $this->requireAccess('attendance_muster.correct');
        $userId = (int) ($_POST['user_id'] ?? 0);
        if (!AttendanceAccess::canActOn('attendance_muster.correct', $userId)) { $this->denyAccess(); }
        $date = (string) ($_POST['work_date'] ?? '');
        $mgmt = $this->management();
        $error = $mgmt->correct($userId, $date, (string) ($_POST['code'] ?? ''), trim((string) ($_POST['login'] ?? '')) ?: null,
            trim((string) ($_POST['logout'] ?? '')) ?: null, (string) ($_POST['reason'] ?? ''), (int) $_SESSION['user_id']);
        if ($error === null) {
            $this->audit("Corrected attendance of user #{$userId} for {$date}", 'attendance', $userId);
        }
        $this->flash($error, 'Attendance updated.' . ($error === null && $mgmt->payrollGenerated($date) ? ' Payroll was already generated for this month: generate it again to include this change.' : ''));
        $this->goBack('index.php?route=attendance/muster');
    }

    /** Correction history of one day (JSON). */
    public function history() {
        $this->requireAuthApi();
        $userId = (int) ($_GET['user_id'] ?? 0);
        $date = $this->dateParam($_GET, 'date', '');
        $scope = AttendanceAccess::scope('attendance_muster.view');
        if ($date === '' || !Roster::ready() || ($userId !== (int) $_SESSION['user_id'] && $scope !== null && !in_array($userId, $scope, true))) {
            $this->jsonError('You do not have permission to view this record.', 403);
        }
        $this->jsonOk(array_map(fn($c) => [
            'when' => formatToLocalTime($c->changed_at, 'd M Y, h:i A'), 'by' => $c->changed_by_name ?? 'System', 'reason' => $c->reason,
            'before' => json_decode($c->before_json ?? 'null', true)['status'] ?? null, 'after' => json_decode($c->after_json ?? 'null', true)['status'] ?? null,
        ], $this->management()->corrections([$userId], $date, $date, $userId, $date)));
    }

    /** Monthly, weekly and daily calendar. Employees see only their own. */
    public function calendar() {
        if (!Roster::ready()) { $this->denyAccess(); }
        $mgmt = $this->management();
        $me = (int) $_SESSION['user_id'];
        $scope = AttendanceAccess::scope('attendance_muster.view');
        $ownOnly = ($scope === [] || $scope === [$me]);
        if ($ownOnly) { $scope = [$me]; }
        $view = in_array($_GET['view'] ?? '', ['week', 'day'], true) ? $_GET['view'] : 'month';
        $date = $this->dateParam($_GET, 'date', isset($_GET['month']) ? $this->monthParam() . '-01' : date('Y-m-d'));
        [$from, $to] = [
            'month' => [date('Y-m-01', strtotime($date)), date('Y-m-t', strtotime($date))],
            'week' => [date('Y-m-d', strtotime('monday this week', strtotime($date))), date('Y-m-d', strtotime('sunday this week', strtotime($date)))],
            'day' => [$date, $date],
        ][$view];
        $filters = $ownOnly ? ['user_id' => $me] : $this->peopleFilters();
        $this->att->autoMarkAbsentRange($from, $to);
        $users = $mgmt->employees($scope, $filters, $from, $to);
        $this->viewWithLayout('attendance/calendar', 'main', [
            'title' => 'Attendance Calendar | Raptor CRM', 'active_tab' => $ownOnly ? 'my_attendance_calendar' : 'attendance_calendar',
            'cal_view' => $view, 'date' => $date, 'from' => $from, 'to' => $to, 'filters' => $filters, 'own_only' => $ownOnly,
            'options' => $ownOnly ? [] : $mgmt->filterOptions($scope), 'users' => $users, 'muster' => $mgmt->muster($users, $from, $to),
            'shifts' => $this->model('Roster')->shifts(true), 'leave_codes' => $mgmt->leaveCodes(), 'paid_codes' => $mgmt->leaveCodes(true),
            'correct_scope' => AttendanceAccess::scope('attendance_muster.correct'), 'shift_scope' => AttendanceAccess::scope('shift_roster.assign'),
            'weekoff_scope' => AttendanceAccess::scope('week_offs.manage'), 'locked' => $mgmt->isLocked($from),
            'can_copy_roster' => !$ownOnly && !$mgmt->isLocked($from) && AttendanceAccess::can('shift_roster.assign'),
            'can_bulk_upload' => !$ownOnly && !$mgmt->isLocked($from) && (AttendanceAccess::can('attendance_muster.correct') || AttendanceAccess::can('shift_roster.assign')),
        ]);
    }

    public function dashboard() {
        $this->requireAccess('attendance_muster.view');
        $d = $this->dashboardData();
        $this->viewWithLayout('attendance/dashboard', 'main', $d + [
            'title' => 'Attendance Dashboard | Raptor CRM', 'active_tab' => 'attendance_dashboard',
            'options' => $this->management()->filterOptions(AttendanceAccess::scope('attendance_muster.view')),
            'shifts' => $this->model('Roster')->shifts(), 'codes' => $this->statusLabels(),
        ]);
    }

    /** @return array<string, string> code => label for every status and leave type */
    private function statusLabels(): array {
        return array_map(fn($s) => $s[1], AttendanceManagement::STATUS_CODES) + array_flip($this->management()->leaveCodes());
    }

    private function dashboardData(): array {
        $today = date('Y-m-d');
        $from = min($today, $this->dateParam($_GET, 'from', $today));
        $to = min($today, $this->dateParam($_GET, 'to', $today));
        if ($to < $from) { [$from, $to] = [$to, $from]; }
        $error = '';
        if ((strtotime($to) - strtotime($from)) / 86400 > 92) {
            $error = 'Please choose a range of at most 3 months. Showing the last 3 months of it.';
            $from = date('Y-m-d', strtotime($to . ' -92 days'));
        }
        $filters = $this->peopleFilters() + ['status' => strtoupper(substr((string) ($_GET['status'] ?? ''), 0, 6)), 'shift_id' => max(0, (int) ($_GET['shift_id'] ?? 0))];
        $mgmt = $this->management();
        $this->att->autoMarkAbsentRange($from, $to);
        $users = $mgmt->employees(AttendanceAccess::scope('attendance_muster.view'), $filters, $from, $to);
        return ['from' => $from, 'to' => $to, 'filters' => $filters, 'error' => $error, 'dash' => $mgmt->dashboard($users, $filters, $from, $to)];
    }

    /** Employee-wise and team-wise overtime for a month. */
    public function overtime() {
        $this->requireAccess('attendance_muster.view');
        $this->viewWithLayout('attendance/overtime', 'main', $this->overtimeData() + [
            'title' => 'Overtime | Raptor CRM', 'active_tab' => 'attendance_overtime',
            'options' => $this->management()->filterOptions(AttendanceAccess::scope('attendance_muster.view')),
            'approve_scope' => AttendanceAccess::scope('overtime.approve'),
        ]);
    }

    private function overtimeData(): array {
        $month = $this->monthParam();
        $filters = $this->peopleFilters();
        $mgmt = $this->management();
        [$from, $to] = [$month . '-01', date('Y-m-t', strtotime($month . '-01'))];
        $rows = $mgmt->overtime($mgmt->employees(AttendanceAccess::scope('attendance_muster.view'), $filters, $from, $to), $from, $to);
        $byEmployee = $byTeam = [];
        foreach ($rows as $r) {
            foreach ([[&$byEmployee, $r->user_id, $r->employee_name], [&$byTeam, $r->team_name, $r->team_name]] as [&$bucket, $key, $name]) {
                $bucket[$key] ??= ['name' => $name, 'team' => $r->team_name, 'days' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0];
                $bucket[$key]['days']++;
                $bucket[$key][$r->ot_status] += (int) $r->overtime_minutes;
            }
            unset($bucket);
        }
        return ['month' => $month, 'filters' => $filters, 'rows' => $rows, 'by_employee' => $byEmployee, 'by_team' => $byTeam];
    }

    public function decideOvertime($id = 0) {
        $this->requirePost('index.php?route=attendance/overtime');
        $this->requireAccess('overtime.approve');
        $id = (int) $id;
        $mgmt = $this->management();
        if (!AttendanceAccess::canActOn('overtime.approve', (int) $mgmt->attendanceOwner($id))) { $this->denyAccess(); }
        $approve = ($_POST['decision'] ?? '') === 'approve';
        $error = $mgmt->decideOvertime($id, $approve, (string) ($_POST['comment'] ?? ''), (int) $_SESSION['user_id']);
        if ($error === null) { $this->audit(($approve ? 'Approved' : 'Rejected') . " overtime on attendance #{$id}", 'attendance', $id); }
        $this->flash($error, $approve ? 'Overtime approved.' : 'Overtime rejected.');
        $this->goBack('index.php?route=attendance/overtime');
    }

    /** Late, early logout, overtime and working-hour rules (HR / Admin). */
    public function policy() {
        $this->requireAccess('attendance_policy.manage');
        $mgmt = $this->management();
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $tiers = [];
            foreach ((array) ($_POST['tier_count'] ?? []) as $i => $count) { $tiers[] = ['count' => $count, 'days' => $_POST['tier_days'][$i] ?? 0]; }
            $in = ['late_tiers' => $tiers, 'deduct_order' => array_values(array_intersect((array) ($_POST['deduct_order'] ?? []), array_keys($mgmt->leaveCodes(true))))];
            foreach (['effective_from', 'early_allowed', 'early_max_minutes', 'early_excess_days', 'ot_basis', 'ot_approval', 'short_hours_action'] as $k) {
                $in[$k] = $_POST[$k] ?? '';
            }
            [$old, $new] = $mgmt->savePolicy($in, (int) $_SESSION['user_id']);
            $this->audit('Changed attendance deduction policy', 'settings', null, $old, $new);
            $this->flash(null, 'Policy saved and open months recalculated.');
            $this->redirect('index.php?route=attendance/policy');
        }
        $this->viewWithLayout('attendance/policy', 'main', [
            'title' => 'Attendance Policy | Raptor CRM', 'active_tab' => 'attendance_policy',
            'policy' => $this->att->getPolicy(), 'leave_types' => array_keys($mgmt->leaveCodes(true)),
        ]);
    }

    /** Excel, CSV or PDF of the muster, dashboard or overtime page with its current filters. */
    public function export($what = 'muster') {
        $this->requireAccess('attendance_muster.view');
        require_once APPROOT . '/services/TableExportService.php';
        $format = (string) ($_GET['format'] ?? 'xlsx');
        $mgmt = $this->management();
        $this->audit("Exported attendance {$what} ({$format})", 'attendance');

        if ($what === 'dashboard') {
            $d = $this->dashboardData();
            $rows = array_map(fn($r) => [$r['code'], $r['employee'], $r['department'], $r['team'], $r['present'], $r['half_day'], $r['leave'], $r['absent'],
                $r['late'], $r['early'], round($r['ot_minutes'] / 60, 2)], $d['dash']['rows']);
            TableExportService::send($format, "attendance_dashboard_{$d['from']}_to_{$d['to']}", "Attendance {$d['from']} to {$d['to']} - {$d['dash']['totals']['percent']}% attendance",
                ['Emp ID', 'Employee', 'Department', 'Team', 'Present', 'Half Day', 'Leave', 'Absent', 'Late', 'Early Logout', 'OT Hours'], $rows, [10, 26, 20, 20, 10, 10, 9, 9, 8, 13, 10]);
        }
        if ($what === 'overtime') {
            $d = $this->overtimeData();
            $team = ($_GET['group'] ?? '') === 'team';
            $rows = array_map(fn($r) => array_merge($team ? [$r['name']] : [$r['name'], $r['team']], [$r['days'], round($r['approved'] / 60, 2), round($r['pending'] / 60, 2), round($r['rejected'] / 60, 2)]),
                array_values($team ? $d['by_team'] : $d['by_employee']));
            TableExportService::send($format, 'overtime_' . ($team ? 'team_' : 'employee_') . $d['month'], 'Overtime ' . date('F Y', strtotime($d['month'] . '-01')),
                [...($team ? ['Team'] : ['Employee', 'Team']), 'OT Days', 'Approved Hours', 'Pending Hours', 'Rejected Hours'], $rows, $team ? [28, 10, 16, 16, 16] : [28, 22, 10, 16, 16, 16]);
        }

        $month = $this->monthParam();
        [$from, $to] = [$month . '-01', date('Y-m-t', strtotime($month . '-01'))];
        $this->att->autoMarkAbsentRange($from, $to);
        $users = $mgmt->employees(AttendanceAccess::scope('attendance_muster.view'), $this->peopleFilters(), $from, $to);
        $m = $mgmt->muster($users, $from, $to);
        $rows = [];
        foreach ($users as $u) {
            $s = $m['summary'][(int) $u->user_id];
            $rows[] = [$u->employee_code ?: '-', $u->employee_name, ...array_map(fn($c) => $c['code'], array_values($m['cells'][(int) $u->user_id])),
                (float) $s['present_days'], (float) $s['paid_leave_days'], (float) $s['lop_days'], (int) $s['late_count'], round($s['overtime_minutes'] / 60, 1)];
        }
        $styles = ['P' => 9, 'A' => 10, 'LOP' => 10, 'HD' => 11, 'WO' => 13, 'H' => 15, 'OD' => 17, 'WFH' => 17] + array_fill_keys(array_values($mgmt->leaveCodes()), 16);
        TableExportService::send($format, "attendance_muster_{$month}", 'Attendance Muster ' . date('F Y', strtotime($from)),
            ['Emp ID', 'Employee', ...array_map(fn($d) => date('j', strtotime($d)), $m['dates']), 'Present', 'Leave', 'LOP', 'Late', 'OT (h)'],
            $rows, [10, 24, ...array_fill(0, count($m['dates']), 5), 9, 8, 7, 7, 8], $styles, 2);
    }

    /** Download Excel template for Calendar bulk upload using existing system codes and shifts only. */
    public function exportCalendarTemplate() {
        $this->requireAccess('attendance_muster.view');
        require_once APPROOT . '/services/TableExportService.php';
        $mgmt = $this->management();
        $date = $this->dateParam($_GET, 'date', date('Y-m-d'));
        $users = $mgmt->employees(AttendanceAccess::scope('attendance_muster.view'), $this->peopleFilters(), $date, $date);
        $m = $mgmt->muster($users, $date, $date);
        $rows = [];
        foreach ($users as $u) {
            $c = $m['cells'][(int) $u->user_id][$date] ?? ['code' => '', 'shift' => ''];
            $rows[] = [$u->employee_code ?: (string) $u->user_id, $u->employee_name, $date, $c['code'], $c['shift'], '', '', ''];
        }
        $validCodes = implode(', ', array_merge(array_keys(AttendanceManagement::STATUS_CODES), array_values($mgmt->leaveCodes())));
        $validShifts = implode(', ', array_map(fn($s) => $s->name, $this->model('Roster')->shifts(true)));
        TableExportService::send('xlsx', 'calendar_bulk_template_' . $date, "Calendar Bulk Upload (Codes: {$validCodes} | Shifts: {$validShifts})",
            ['Emp ID', 'Employee Name', 'Date (YYYY-MM-DD)', 'Status Code', 'Shift Name', 'Login (HH:MM)', 'Logout (HH:MM)', 'Reason'],
            $rows, [12, 26, 16, 14, 22, 14, 14, 28]);
    }

    /** Bulk upload Excel (.xlsx) or CSV into Calendar, validating strictly against existing system options. */
    public function bulkUploadCalendar() {
        $this->requirePost('index.php?route=attendance/calendar');
        if (!AttendanceAccess::can('attendance_muster.correct') && !AttendanceAccess::can('shift_roster.assign')) {
            $this->denyAccess();
        }
        $file = $_FILES['calendar_file'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $this->flash('Please choose a valid .xlsx or .csv file to upload.');
            $this->goBack('index.php?route=attendance/calendar');
        }
        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $rows = $ext === 'csv' ? $this->parseCsvRows($file['tmp_name']) : ($ext === 'xlsx' ? $this->parseXlsxRows($file['tmp_name']) : null);
        if ($rows === null) {
            $this->flash('Only .xlsx or .csv files are supported.');
            $this->goBack('index.php?route=attendance/calendar');
        }

        $mgmt = $this->management();
        $roster = $this->model('Roster');
        $me = (int) $_SESSION['user_id'];
        $validCodes = array_flip(array_merge(array_keys(AttendanceManagement::STATUS_CODES), array_values($mgmt->leaveCodes())));
        $shiftByName = [];
        foreach ($roster->shifts(true) as $s) {
            $shiftByName[strtolower(trim($s->name))] = (int) $s->shift_id;
        }
        $empScope = AttendanceAccess::scope('attendance_muster.view');
        $byCode = [];
        $byName = [];
        foreach ($mgmt->employees($empScope, [], date('Y-m-01'), date('Y-m-t')) as $u) {
            if (!empty($u->employee_code)) { $byCode[strtolower(trim((string) $u->employee_code))] = (int) $u->user_id; }
            $byCode[(string) $u->user_id] = (int) $u->user_id;
            $byName[strtolower(trim((string) $u->employee_name))] = (int) $u->user_id;
        }

        $updated = 0;
        $errors = [];
        foreach ($rows as $idx => $r) {
            $empKey = strtolower(trim((string) ($r[0] ?? '')));
            $nameKey = strtolower(trim((string) ($r[1] ?? '')));
            $date = trim((string) ($r[2] ?? ''));
            $code = strtoupper(trim((string) ($r[3] ?? '')));
            $shiftName = strtolower(trim((string) ($r[4] ?? '')));
            $login = trim((string) ($r[5] ?? ''));
            $logout = trim((string) ($r[6] ?? ''));
            $reason = trim((string) ($r[7] ?? '')) ?: 'Bulk calendar upload';

            if ($empKey === '' && $nameKey === '' && $date === '') { continue; }
            if ($empKey === 'emp id' || $date === 'date (yyyy-mm-dd)') { continue; }
            $uid = $byCode[$empKey] ?? $byName[$nameKey] ?? 0;
            if ($uid <= 0) { $errors[] = 'Row ' . ($idx + 1) . ': employee not found or out of scope.'; continue; }
            if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $date)) {
                $errors[] = 'Row ' . ($idx + 1) . ": invalid date '{$date}'."; continue;
            }
            if ($mgmt->isLocked($date)) { $errors[] = 'Row ' . ($idx + 1) . ": payroll locked for {$date}."; continue; }

            $didRow = false;
            if ($shiftName !== '') {
                if (!isset($shiftByName[$shiftName])) { $errors[] = 'Row ' . ($idx + 1) . ": shift '{$r[4]}' does not exist in system."; continue; }
                if (AttendanceAccess::canActOn('shift_roster.assign', $uid)) {
                    $err = $roster->assign([$uid], $shiftByName[$shiftName], $date, $date, 'roster', $reason, $me);
                    if ($err !== null) { $errors[] = 'Row ' . ($idx + 1) . ': ' . $err; continue; }
                    $didRow = true;
                }
            }
            if ($code !== '') {
                if (!isset($validCodes[$code])) { $errors[] = 'Row ' . ($idx + 1) . ": status code '{$code}' is not a valid system option."; continue; }
                if ($code === 'WO') {
                    if (AttendanceAccess::canActOn('week_offs.manage', $uid) || AttendanceAccess::canActOn('shift_roster.assign', $uid)) {
                        $err = $roster->setDay($uid, $date, 'week_off', $reason, $me);
                        if ($err !== null) { $errors[] = 'Row ' . ($idx + 1) . ': ' . $err; continue; }
                        $mgmt->reevaluate([$uid], $date, $date, $me);
                        $didRow = true;
                    }
                } elseif (AttendanceAccess::canActOn('attendance_muster.correct', $uid)) {
                    $err = $mgmt->correct($uid, $date, $code, $login ?: null, $logout ?: null, $reason, $me);
                    if ($err !== null) { $errors[] = 'Row ' . ($idx + 1) . ': ' . $err; continue; }
                    $didRow = true;
                }
            }
            if ($didRow) { $updated++; }
        }

        if ($updated > 0) { $this->audit("Bulk uploaded calendar ({$updated} row(s))", 'attendance'); }
        $msg = "Updated {$updated} row(s).";
        if ($errors) { $msg .= ' Skipped ' . count($errors) . ': ' . implode(' | ', array_slice($errors, 0, 3)); }
        $this->flash($updated === 0 && $errors ? $msg : null, $msg);
        $this->goBack('index.php?route=attendance/calendar');
    }

    private function parseCsvRows(string $path): array {
        $rows = [];
        if (($h = fopen($path, 'r')) !== false) {
            while (($data = fgetcsv($h)) !== false) { $rows[] = $data; }
            fclose($h);
        }
        return $rows;
    }

    private function readZipEntry(string $path, string $target): ?string {
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) { return null; }
            $data = $zip->getFromName($target);
            $zip->close();
            return $data === false ? null : $data;
        }
        $bin = @file_get_contents($path);
        if ($bin === false) { return null; }
        $eocd = strrpos($bin, "\x50\x4b\x05\x06");
        if ($eocd === false) { return null; }
        $cdOffset = unpack('V', substr($bin, $eocd + 16, 4))[1];
        $cdEntries = unpack('v', substr($bin, $eocd + 10, 2))[1];
        $pos = $cdOffset;
        for ($i = 0; $i < $cdEntries; $i++) {
            if (substr($bin, $pos, 4) !== "\x50\x4b\x01\x02") { break; }
            $hdr = unpack('vmethod/vmtime/vmdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/vint/Vext/Vloff', substr($bin, $pos + 10, 36));
            $name = substr($bin, $pos + 46, $hdr['nlen']);
            $pos += 46 + $hdr['nlen'] + $hdr['xlen'] + $hdr['clen'];
            if ($name !== $target) { continue; }
            $lp = $hdr['loff'];
            $lh = unpack('vnlen/vxlen', substr($bin, $lp + 26, 4));
            $raw = substr($bin, $lp + 30 + $lh['nlen'] + $lh['xlen'], $hdr['csize']);
            if ($hdr['method'] === 0) { return $raw; }
            if ($hdr['method'] === 8) { $out = @gzinflate($raw); return $out === false ? null : $out; }
            return null;
        }
        return null;
    }

    private function parseXlsxRows(string $path): ?array {
        $sheetXml = $this->readZipEntry($path, 'xl/worksheets/sheet1.xml');
        if ($sheetXml === null || !($xml = @simplexml_load_string($sheetXml))) { return null; }
        $shared = [];
        if (($ssXml = $this->readZipEntry($path, 'xl/sharedStrings.xml')) !== null) {
            $sx = @simplexml_load_string($ssXml);
            if ($sx) { foreach ($sx->si as $si) { $shared[] = (string) ($si->t ?? ''); } }
        }
        $rows = [];
        foreach ($xml->sheetData->row as $row) {
            $r = [];
            foreach ($row->c as $c) {
                $ref = (string) $c['r'];
                $colLetters = preg_replace('/\d+/', '', $ref);
                $colIdx = 0;
                for ($i = 0; $i < strlen($colLetters); $i++) {
                    $colIdx = $colIdx * 26 + (ord(strtoupper($colLetters[$i])) - 64);
                }
                $colIdx = max(0, $colIdx - 1);
                $type = (string) $c['t'];
                $val = isset($c->v) ? (string) $c->v : (isset($c->is->t) ? (string) $c->is->t : '');
                if ($type === 's') { $val = $shared[(int) $val] ?? ''; }
                $r[$colIdx] = $val;
            }
            if ($r) {
                ksort($r);
                $rows[] = array_replace(array_fill(0, max(array_keys($r)) + 1, ''), $r);
            }
        }
        return $rows;
    }
}
