<?php
/**
 * Raptor CRM — Attendance (Sprint 2)
 * Sales persons check in/out with a selfie + GPS. Managers/team leaders can
 * view (approvals come in Sprint 3). Check-in/out are JSON/AJAX endpoints so
 * the responsive UI can capture camera + location before posting.
 */

class AttendanceController extends Controller {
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
        $data = [
            'title'       => 'My Attendance | Raptor CRM',
            'active_tab'  => 'attendance',
            'today'       => $today,
            'has_consent' => $this->att->hasConsent($userId),
            'shift'       => $this->att->getShiftConfig(),
            'open_break'  => $today ? $this->att->getOpenBreak($today->attendance_id) : null,
        ];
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

        $this->audit('Overtime auto clock-out executed after 10+ hours duty', 'attendance');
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
        $visibleIds = in_array($role, ['admin', 'hr', 'manager', 'ceo', 'employer'], true) ? null : $this->visibleUserIds();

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
}
