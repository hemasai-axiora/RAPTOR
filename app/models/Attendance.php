<?php
// Raptor CRM — Attendance model (Sprint 2 / Modernized Sprint 5)

if (!class_exists('AttendanceService')) {
    require_once APPROOT . '/services/AttendanceService.php';
}
if (!class_exists('AttendanceReportService')) {
    require_once APPROOT . '/services/AttendanceReportService.php';
}

require_once APPROOT . '/models/Roster.php';

class Attendance extends Model {

    /** Shift for one employee on one date, in the shape of getShiftConfig() plus working-hour limits. */
    public function getShiftForUser(int $userId, string $date): array {
        return (new Roster())->map([$userId], $date, $date)->shift($userId, $date) + $this->getShiftConfig();
    }

    /** Attendance rules set by HR (deduction tiers, overtime basis, ...). */
    public function getPolicy(): array {
        $this->query("SELECT setting_value FROM settings WHERE setting_key = 'attendance.deduction_policy_json'");
        $row = $this->single();
        return ShiftService::normalizePolicy($row ? $row->setting_value : []);
    }

    /**
     * The work date a check-in or check-out belongs to right now. After midnight, an overnight
     * shift that has not ended still belongs to the previous day.
     */
    public function currentWorkDate(int $userId): string {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $roster = (new Roster())->map([$userId], $yesterday, $yesterday);
        $shift = $roster->shift($userId, $yesterday);
        if (!ShiftService::isOvernight($shift)) {
            return $today;
        }
        $this->query('SELECT login_at, logout_at FROM attendance WHERE user_id = :uid AND work_date = :d');
        $this->bind(':uid', $userId);
        $this->bind(':d', $yesterday);
        $row = $this->single();
        $end = ShiftService::window($shift, $yesterday)[1];
        if ($row && $row->login_at) {
            // An open overnight shift may run past its end (overtime) for up to 6 hours.
            return !$row->logout_at && time() < $end + 6 * 3600 ? $yesterday : $today;
        }
        return time() < $end && $roster->off($userId, $yesterday) === null ? $yesterday : $today;
    }

    /** Shift config read from settings with safe defaults. */
    public function getShiftConfig(): array {
        $this->query("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'attendance.%'");
        $rows = $this->resultSet();
        $cfg = [];
        foreach ($rows as $r) { $cfg[$r->setting_key] = $r->setting_value; }
        return AttendanceService::normalizeShiftConfig([
            'shift_start'    => $cfg['attendance.shift_start']    ?? '09:30',
            'shift_end'      => $cfg['attendance.shift_end']      ?? '18:30',
            'grace_minutes'  => (int)($cfg['attendance.grace_minutes'] ?? 15),
            'halfday_minutes'=> (int)($cfg['attendance.halfday_minutes'] ?? 240),
            'policy_version' => $cfg['attendance.policy_version'] ?? 'v1',
            'geofence_enabled'=> ($cfg['attendance.geofence_enabled'] ?? '0') === '1',
        ]);
    }

    // ---------------- Consent ----------------

    public function hasConsent($userId): bool {
        $this->query('SELECT consented FROM location_consents
                      WHERE user_id = :uid ORDER BY consented_at DESC LIMIT 1');
        $this->bind(':uid', (int) $userId);
        $row = $this->single();
        return $row && (int) $row->consented === 1;
    }

    public function saveConsent($userId, $ip, $policyVersion): bool {
        $this->query('INSERT INTO location_consents (user_id, consented, policy_version, ip)
                      VALUES (:uid, 1, :pv, :ip)');
        $this->bind(':uid', (int) $userId);
        $this->bind(':pv', $policyVersion);
        $this->bind(':ip', $ip);
        return $this->execute();
    }

    // ---------------- Today's record ----------------

    public function getToday($userId, $date = null) {
        $date = $date ?: $this->currentWorkDate((int) $userId);
        $this->query('SELECT * FROM attendance WHERE user_id = :uid AND work_date = :d');
        $this->bind(':uid', (int) $userId);
        $this->bind(':d', $date);
        $row = $this->single();

        // Auto-approve pending records automatically using login time
        if ($row && $row->attendance_status === 'Pending') {
            $now = date('Y-m-d H:i:s');
            $apprAt = !empty($row->login_at) ? $row->login_at : $now;
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("UPDATE attendance SET attendance_status = 'Approved', approved_at = :appr_at, approved_by = :uid WHERE attendance_id = :id");
            $stmt->execute([':appr_at' => $apprAt, ':uid' => (int)$userId, ':id' => (int)$row->attendance_id]);
            $row->attendance_status = 'Approved';
            $row->approved_at = $apprAt;
        }

        // Always align approved_at with login_at so approval time matches check-in time exactly
        if ($row && $row->attendance_status === 'Approved' && !empty($row->login_at)) {
            if ($row->approved_at !== $row->login_at) {
                $db = Database::getInstance()->getConnection();
                $stmt = $db->prepare("UPDATE attendance SET approved_at = login_at WHERE attendance_id = :id");
                $stmt->execute([':id' => (int)$row->attendance_id]);
                $row->approved_at = $row->login_at;
            }
        }



        return $row;
    }

    // ---------------- Check-in ----------------

    /**
     * @param array $d  ['selfie_key','lat','lng','accuracy','device','ip']
     * @return array    ['ok'=>bool, 'message'=>string, 'is_late'=>bool]
     */
    public function checkIn($userId, array $d): array {
        $date = $this->currentWorkDate((int) $userId);
        $existing = $this->getToday($userId, $date);
        if ($existing && $existing->login_at) {
            return ['ok' => false, 'message' => 'You have already checked in today.'];
        }

        $roster    = (new Roster())->map([(int) $userId], $date, $date);
        $cfg       = $roster->shift((int) $userId, $date);
        $now       = date('Y-m-d H:i:s');
        
        // Late is measured against the employee's own shift; a week off or holiday is never late.
        $eval      = ShiftService::evaluateDay($cfg, $date, $now, null, 0, ShiftService::DEFAULT_POLICY, $roster->off((int) $userId, $date) !== null);
        $isLate    = $eval['is_late'];

        // Geofence: null = not evaluated, 1 = inside a fence, 0 = outside all fences.
        $geoOk = $this->evalGeofence($d['lat'], $d['lng']);

        // All attendance check-ins are 100% automatically Approved upon check-in
        $approval = 'Approved';

        // The day may already have a row without a login (auto-marked absent, or set by HR).
        $statusSql = Roster::ready() ? 'IF(is_manual = 1, status, VALUES(status))' : 'VALUES(status)';
        $this->query('INSERT INTO attendance
            (user_id, work_date, login_at, login_lat, login_lng, login_accuracy_m,
             login_selfie_url, login_device, login_ip, is_late, geofence_ok, status, 
             attendance_status, requested_at, approved_at, approved_by)
            VALUES
            (:uid, :d, :now, :lat, :lng, :acc, :selfie, :device, :ip, :late, :geo, \'present\', 
             :appr, :req_at, :appr_at, :appr_by)
            ON DUPLICATE KEY UPDATE login_at = VALUES(login_at), login_lat = VALUES(login_lat), login_lng = VALUES(login_lng),
             login_accuracy_m = VALUES(login_accuracy_m), login_selfie_url = VALUES(login_selfie_url), login_device = VALUES(login_device),
             login_ip = VALUES(login_ip), is_late = VALUES(is_late), geofence_ok = VALUES(geofence_ok), status = ' . $statusSql . ',
             attendance_status = VALUES(attendance_status), requested_at = VALUES(requested_at), approved_at = VALUES(approved_at),
             approved_by = VALUES(approved_by), remarks = NULL');
        $this->bind(':uid', (int) $userId);
        $this->bind(':d', $date);
        $this->bind(':now', $now);
        $this->bind(':lat', $d['lat'] !== null ? $d['lat'] : null);
        $this->bind(':lng', $d['lng'] !== null ? $d['lng'] : null);
        $this->bind(':acc', $d['accuracy'] !== null ? (int) $d['accuracy'] : null);
        $this->bind(':selfie', $d['selfie_key']);
        $this->bind(':device', $d['device']);
        $this->bind(':ip', $d['ip']);
        $this->bind(':late', $isLate ? 1 : 0, PDO::PARAM_INT);
        $this->bind(':geo', $geoOk === null ? null : $geoOk, $geoOk === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $this->bind(':appr', $approval);
        $this->bind(':req_at', $now);
        $this->bind(':appr_at', $now);
        $this->bind(':appr_by', (int) $userId, PDO::PARAM_INT);

        $ok = $this->execute();
        if ($ok && Roster::ready()) {
            $this->query('UPDATE attendance SET shift_id = :sid, late_minutes = :lm WHERE user_id = :uid AND work_date = :d');
            $this->bind(':sid', $cfg['shift_id']);
            $this->bind(':lm', $eval['late_minutes']);
            $this->bind(':uid', (int) $userId);
            $this->bind(':d', $date);
            $this->execute();
        }

        if ($ok && $approval === 'Pending') {
            // Find approver(s) based on hierarchy
            $approvers = [];
            $db = Database::getInstance()->getConnection();
            $employeeName = $_SESSION['user_name'] ?? 'Employee';

            if (in_array($role, ['employee', 'sales_person'], true)) {
                // Employee -> Manager
                $stmt = $db->prepare('SELECT reporting_manager_id FROM employees WHERE user_id = :uid');
                $stmt->execute([':uid' => $userId]);
                $mgrId = $stmt->fetchColumn();
                if ($mgrId) {
                    $approvers[] = (int) $mgrId;
                } else {
                    $stmtMgrs = $db->query("SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id WHERE r.role_name = 'manager'");
                    $approvers = array_map('intval', $stmtMgrs->fetchAll(PDO::FETCH_COLUMN)) ?: [];
                }
            } elseif (in_array($role, ['manager', 'team_leader', 'finance', 'analyst'], true)) {
                // Manager/Finance/Analyst -> HR
                $stmtHrs = $db->query("SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id WHERE r.role_name = 'hr'");
                $approvers = array_map('intval', $stmtHrs->fetchAll(PDO::FETCH_COLUMN)) ?: [];
            } elseif ($role === 'hr') {
                // HR -> Admin
                $stmtAdmins = $db->query("SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id WHERE r.role_name = 'admin'");
                $approvers = array_map('intval', $stmtAdmins->fetchAll(PDO::FETCH_COLUMN)) ?: [];
            }

            // Send in-app notification to all approvers
            if (!empty($approvers)) {
                $notifModel = new Notification();
                foreach ($approvers as $apprId) {
                    $notifModel->addNotification(
                        $apprId,
                        'Attendance Approval Required',
                        "$employeeName has clocked in and requires your attendance approval.",
                        'attendance_request',
                        'index.php?route=attendance/approvals',
                        'warning',
                        'attendance'
                    );
                }
            }
        }

        $reasons = [];
        if ($isLate)        { $reasons[] = 'LATE'; }
        if ($geoOk === 0)   { $reasons[] = 'OUTSIDE geofence'; }

        return [
            'ok'         => $ok,
            'work_date'  => $date,
            'late_minutes' => $eval['late_minutes'],
            'is_late'    => $isLate,
            'geofence_ok'=> $geoOk,
            'message'    => $ok
                ? ($approval === 'Pending' ? 'Checked in successfully — pending approval.' : 'Checked in successfully.')
                : 'Check-in failed.',
        ];
    }

    /**
     * Evaluate a coordinate against active 'office' geofences.
     * Delegates great-circle distance math to AttendanceService.
     * @return int|null  1 inside any fence, 0 outside all, null if not evaluated
     *                   (geofencing disabled, no coords, or no fences defined).
     */
    private function evalGeofence($lat, $lng): ?int {
        $this->query("SELECT setting_value FROM settings WHERE setting_key = 'attendance.geofence_enabled'");
        $row = $this->single();
        $geofenceEnabled = ($row && (string) $row->setting_value === '1');

        if (!$geofenceEnabled) { return null; }

        if ($lat === null || $lng === null || $lat === '' || $lng === '') { return 0; }

        $this->query("SELECT center_lat, center_lng, radius_m FROM geofences WHERE type = 'office' AND active = 1");
        $fences = $this->resultSet();
        if (empty($fences)) { return null; }

        return AttendanceService::evaluateGeofence((float)$lat, (float)$lng, $fences, true);
    }

    /** Great-circle distance in metres (delegated to AttendanceService). */
    private function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float {
        return AttendanceService::haversineDistance($lat1, $lng1, $lat2, $lng2);
    }

    // ---------------- Check-out ----------------

    public function checkOut($userId, array $d): array {
        $rec = $this->getToday($userId);
        if (!$rec || !$rec->login_at) {
            return ['ok' => false, 'message' => 'You have not checked in today.'];
        }
        if ($rec->logout_at) {
            return ['ok' => false, 'message' => 'You have already checked out today.'];
        }

        // Close any break still open, then re-read the updated break total.
        $this->autoCloseBreak((int) $rec->attendance_id);
        $rec = $this->getToday($userId);

        $now     = date('Y-m-d H:i:s');
        $date    = $rec->work_date;
        $policy  = $this->getPolicy();
        $roster  = (new Roster())->map([(int) $userId], $date, $date);
        $eval    = ShiftService::evaluateDay($roster->shift((int) $userId, $date), $date, $rec->login_at, $now,
            (int) $rec->break_minutes, $policy, $roster->off((int) $userId, $date) !== null);
        $worked  = $eval['net_minutes'];
        $isEarly = $eval['is_early'];
        $status  = !empty($rec->is_manual) ? $rec->status : $eval['status'];

        $this->query('UPDATE attendance SET
                        logout_at = :now, logout_lat = :lat, logout_lng = :lng,
                        logout_accuracy_m = :acc, logout_selfie_url = :selfie,
                        logout_device = :device, logout_ip = :ip,
                        worked_minutes = :worked, is_early_logout = :early, status = :status
                      WHERE attendance_id = :aid');
        $this->bind(':now', $now);
        $this->bind(':lat', $d['lat'] !== null ? $d['lat'] : null);
        $this->bind(':lng', $d['lng'] !== null ? $d['lng'] : null);
        $this->bind(':acc', $d['accuracy'] !== null ? (int) $d['accuracy'] : null);
        $this->bind(':selfie', $d['selfie_key']);
        $this->bind(':device', $d['device']);
        $this->bind(':ip', $d['ip']);
        $this->bind(':worked', $worked, PDO::PARAM_INT);
        $this->bind(':early', $isEarly ? 1 : 0, PDO::PARAM_INT);
        $this->bind(':status', $status);
        $this->bind(':aid', (int) $rec->attendance_id);
        $ok = $this->execute();
        if ($ok && Roster::ready()) {
            $this->query('UPDATE attendance SET elapsed_minutes = :el, early_minutes = :em, overtime_minutes = :ot, ot_status = :os WHERE attendance_id = :aid');
            $this->bind(':el', $eval['elapsed_minutes']);
            $this->bind(':em', $eval['early_minutes']);
            $this->bind(':ot', $eval['overtime_minutes']);
            $this->bind(':os', $eval['overtime_minutes'] > 0 ? ($policy['ot_approval'] ? 'pending' : 'approved') : 'none');
            $this->bind(':aid', (int) $rec->attendance_id);
            $this->execute();
        }

        return [
            'ok'             => $ok,
            'work_date'      => $date,
            'early_minutes'  => $eval['early_minutes'],
            'overtime_minutes' => $eval['overtime_minutes'],
            'worked_minutes' => $worked,
            'is_early'       => $isEarly,
            'message'        => $ok ? 'Checked out. Worked ' . floor($worked / 60) . 'h ' . ($worked % 60) . 'm.' : 'Check-out failed.',
        ];
    }

    // ---------------- Breaks ----------------

    public function getOpenBreak($attendanceId) {
        $this->query('SELECT * FROM breaks WHERE attendance_id = :aid AND end_at IS NULL ORDER BY start_at DESC LIMIT 1');
        $this->bind(':aid', (int) $attendanceId);
        return $this->single();
    }

    public function startBreak($userId, $reason = null): array {
        $rec = $this->getToday($userId);
        if (!$rec || !$rec->login_at) { return ['ok' => false, 'message' => 'Check in first.']; }
        if ($rec->logout_at)          { return ['ok' => false, 'message' => 'You have already checked out.']; }
        if ($this->getOpenBreak($rec->attendance_id)) { return ['ok' => false, 'message' => 'A break is already running.']; }

        $this->query('INSERT INTO breaks (attendance_id, start_at, reason) VALUES (:aid, :now, :reason)');
        $this->bind(':aid', (int) $rec->attendance_id);
        $this->bind(':now', date('Y-m-d H:i:s'));
        $this->bind(':reason', $reason);
        return ['ok' => $this->execute(), 'message' => 'Break started.'];
    }

    public function endBreak($userId): array {
        $rec = $this->getToday($userId);
        if (!$rec) { return ['ok' => false, 'message' => 'No attendance today.']; }
        $open = $this->getOpenBreak($rec->attendance_id);
        if (!$open) { return ['ok' => false, 'message' => 'No break is running.']; }

        $minutes = max(0, (int) round((time() - strtotime($open->start_at)) / 60));
        $this->query('UPDATE breaks SET end_at = :now, minutes = :m WHERE break_id = :bid');
        $this->bind(':now', date('Y-m-d H:i:s'));
        $this->bind(':m', $minutes, PDO::PARAM_INT);
        $this->bind(':bid', (int) $open->break_id);
        $this->execute();

        // Roll the total break minutes onto the attendance row.
        $this->query('UPDATE attendance SET break_minutes = break_minutes + :m WHERE attendance_id = :aid');
        $this->bind(':m', $minutes, PDO::PARAM_INT);
        $this->bind(':aid', (int) $rec->attendance_id);
        $this->execute();

        return ['ok' => true, 'message' => 'Break ended (' . $minutes . ' min).', 'minutes' => $minutes];
    }

    /** Close an open break silently (used at checkout). */
    private function autoCloseBreak($attendanceId): void {
        $open = $this->getOpenBreak($attendanceId);
        if (!$open) { return; }
        $minutes = max(0, (int) round((time() - strtotime($open->start_at)) / 60));
        $this->query('UPDATE breaks SET end_at = :now, minutes = :m WHERE break_id = :bid');
        $this->bind(':now', date('Y-m-d H:i:s'));
        $this->bind(':m', $minutes, PDO::PARAM_INT);
        $this->bind(':bid', (int) $open->break_id);
        $this->execute();
        $this->query('UPDATE attendance SET break_minutes = break_minutes + :m WHERE attendance_id = :aid');
        $this->bind(':m', $minutes, PDO::PARAM_INT);
        $this->bind(':aid', (int) $attendanceId);
        $this->execute();
    }

    // ---------------- Approvals ----------------

    /**
     * Pending exceptions scoped to a set of user IDs (null = all, for admin).
     */
    public function getPendingApprovals($userIds) {
        $role = $_SESSION['user_role'] ?? '';
        $uid = (int) ($_SESSION['user_id'] ?? 0);

        // Build base query
        $sql = 'SELECT a.*, u.name AS employee_name, r.role_name
                FROM attendance a 
                JOIN users u ON a.user_id = u.user_id
                JOIN roles r ON u.role_id = r.role_id
                WHERE a.attendance_status = \'Pending\'';

        // Filter based on the approver role and specific workflow rules
        if ($role === 'manager' || $role === 'team_leader') {
            // Manager: sees only employee / sales_person requests for their direct reports
            $sql .= " AND r.role_name IN ('employee', 'sales_person') AND a.user_id IN (
                SELECT user_id FROM employees WHERE reporting_manager_id = $uid
            )";
        } elseif ($role === 'hr') {
            // HR: sees only manager, team_leader, finance, analyst requests
            $sql .= " AND r.role_name IN ('manager', 'team_leader', 'finance', 'analyst')";
        } elseif ($role === 'admin') {
            // Admin: sees only HR requests
            $sql .= " AND r.role_name = 'hr'";
        } else {
            // Other roles cannot approve
            return [];
        }

        $sql .= ' ORDER BY a.work_date DESC, a.login_at DESC';
        $this->query($sql);
        return $this->resultSet();
    }

    public function getById($attendanceId) {
        $this->query('SELECT * FROM attendance WHERE attendance_id = :id');
        $this->bind(':id', (int) $attendanceId);
        return $this->single();
    }

    public function setApproval($attendanceId, $decision, $approverId, $remark = null): bool {
        // decision: 'Approved' | 'Rejected'
        $now = date('Y-m-d H:i:s');
        $this->query('UPDATE attendance SET 
                        attendance_status = :st, 
                        approved_by = :by, 
                        approved_at = COALESCE(login_at, :appr_at), 
                        rejection_reason = :rm,
                        remarks = :rm2
                      WHERE attendance_id = :id AND attendance_status = \'Pending\'');
        $this->bind(':st', $decision);
        $this->bind(':by', (int) $approverId);
        $this->bind(':appr_at', $now);
        $this->bind(':rm', $remark);
        $this->bind(':rm2', $remark);
        $this->bind(':id', (int) $attendanceId);
        $this->execute();
        $ok = $this->rowCount() > 0;


        if ($ok) {
            // Send in-app notification to the employee who requested it
            $rec = $this->getById($attendanceId);
            if ($rec) {
                $statusText = ($decision === 'Approved') ? 'approved' : 'rejected';
                $severity = ($decision === 'Approved') ? 'info' : 'critical';
                
                $notifModel = new Notification();
                $notifModel->addNotification(
                    (int) $rec->user_id,
                    'Attendance Request Updated',
                    "Your attendance request for " . date('M d, Y', strtotime($rec->work_date)) . " has been $statusText.",
                    'attendance_update',
                    'index.php?route=attendance/index',
                    $severity,
                    'attendance'
                );
            }
        }
        return $ok;
    }

    /** Auto approve the current pending attendance record for a user. */
    public function autoApproveRecord($userId): bool {
        $today = $this->getToday($userId);
        if (!$today || !$today->login_at) {
            return false;
        }
        if ($today->attendance_status === 'Approved') {
            return true;
        }
        return $this->setApproval($today->attendance_id, 'Approved', $userId, 'Automated auto-approval rule');
    }

    // ---------------- Report ----------------

    /**
     * @param array $f  ['from','to','user_ids'(array|null),'user_id'(optional)]
     */
    public function getReport(array $f) {
        // Auto-approve any legacy or existing pending attendance records in the database
        try {
            $db = Database::getInstance()->getConnection();
            $db->exec("UPDATE attendance SET attendance_status = 'Approved', approved_at = COALESCE(login_at, NOW()), approved_by = COALESCE(approved_by, user_id) WHERE attendance_status = 'Pending'");
        } catch (Exception $e) {}

        $sql = 'SELECT a.*, u.name AS employee_name, e.employee_code, e.team_id, t.name AS team_name
                FROM attendance a
                JOIN users u ON a.user_id = u.user_id
                LEFT JOIN employees e ON u.user_id = e.user_id
                LEFT JOIN teams t ON e.team_id = t.team_id
                WHERE a.work_date BETWEEN :from AND :to';
        $params = [':from' => $f['from'], ':to' => $f['to']];

        if (is_array($f['user_ids'])) {
            if (empty($f['user_ids'])) { return []; }
            $in = implode(',', array_map('intval', $f['user_ids']));
            $sql .= " AND a.user_id IN ($in)";
        }
        if (!empty($f['user_id'])) {
            $sql .= ' AND a.user_id = :uid';
            $params[':uid'] = (int) $f['user_id'];
        }
        if (!empty($f['team_id'])) {
            $sql .= ' AND e.team_id = :team';
            $params[':team'] = (int) $f['team_id'];
        }
        $sql .= ' ORDER BY a.work_date DESC, employee_name ASC';

        $this->query($sql);
        foreach ($params as $k => $v) { $this->bind($k, $v); }
        return $this->resultSet();
    }

    /** Active non-admin/CEO employees with no attendance record on $date. */
    public function getNotCheckedInUsers(string $date, ?array $userIds = null, ?int $teamId = null): array {
        // Nobody is expected to check in on a weekly off or a holiday (resolved per employee below).
        if (!Roster::ready() && (in_array((int) date('N', strtotime($date)), $this->getWeeklyOff(), true) || $this->getHolidayDates($date, $date))) {
            return [];
        }
        $sql = "SELECT u.user_id, u.name AS employee_name, u.email, r.role_name, e.employee_code, t.name AS team_name
                FROM users u
                JOIN roles r ON u.role_id = r.role_id
                LEFT JOIN employees e ON u.user_id = e.user_id
                LEFT JOIN teams t ON e.team_id = t.team_id
                LEFT JOIN attendance a ON u.user_id = a.user_id AND a.work_date = :d
                WHERE u.status = 'active'
                  AND LOWER(r.role_name) NOT IN ('admin', 'ceo')
                  AND a.attendance_id IS NULL
                  AND (COALESCE(e.date_of_joining, e.hire_date) IS NULL OR COALESCE(e.date_of_joining, e.hire_date) <= :d2)
                  AND NOT EXISTS (
                      SELECT 1 FROM leave_requests lr
                      WHERE lr.user_id = u.user_id AND lr.status = 'approved'
                        AND :d3 BETWEEN lr.from_date AND lr.to_date
                  )";
        if (is_array($userIds)) {
            if (empty($userIds)) { return []; }
            $in = implode(',', array_map('intval', $userIds));
            $sql .= " AND u.user_id IN ($in)";
        }
        if ($teamId) {
            $sql .= ' AND e.team_id = :team';
        }
        $sql .= ' ORDER BY u.name ASC';
        $this->query($sql);
        $this->bind(':d', $date);
        $this->bind(':d2', $date);
        $this->bind(':d3', $date);
        if ($teamId) { $this->bind(':team', (int) $teamId); }
        $rows = $this->resultSet();
        $roster = (new Roster())->map(array_map(fn($r) => (int) $r->user_id, $rows), $date, $date);
        return array_values(array_filter($rows, fn($r) => $roster->off((int) $r->user_id, $date) === null));
    }

    /**
     * Automatically mark active employees (excluding admin/ceo) who did not log in
     * on `$workDate` as `absent`. Skipped: weekly-off days, holidays, approved leave
     * days and days before the employee's joining date.
     */
    public function autoMarkAbsent(string $workDate): int {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) {
            return 0;
        }
        if (Roster::ready()) {
            return $this->markAbsentFromRoster($workDate, $workDate);
        }
        if (in_array((int) date('N', strtotime($workDate)), $this->getWeeklyOff(), true)) {
            return 0; // weekly off (default Sat + Sun, same rule as leave day counting)
        }
        $db = Database::getInstance()->getConnection();

        try {
            $holStmt = $db->prepare('SELECT COUNT(*) FROM holidays WHERE holiday_date = :d');
            $holStmt->execute([':d' => $workDate]);
            if ((int) $holStmt->fetchColumn() > 0) {
                return 0;
            }
        } catch (Throwable $ignored) {}

        $sql = "INSERT INTO attendance (user_id, work_date, worked_minutes, break_minutes, is_late, is_early_logout, status, attendance_status, remarks)
                SELECT u.user_id, :d1, 0, 0, 0, 0, 'absent', 'Approved', 'Auto-marked Absent (no login)'
                FROM users u
                JOIN roles r ON u.role_id = r.role_id
                LEFT JOIN employees e ON u.user_id = e.user_id
                LEFT JOIN attendance a ON u.user_id = a.user_id AND a.work_date = :d2
                WHERE u.status = 'active'
                  AND LOWER(r.role_name) NOT IN ('admin', 'ceo')
                  AND a.attendance_id IS NULL
                  AND (COALESCE(e.date_of_joining, e.hire_date) IS NULL OR COALESCE(e.date_of_joining, e.hire_date) <= :d3)
                  AND NOT EXISTS (
                      SELECT 1 FROM leave_requests lr
                      WHERE lr.user_id = u.user_id AND lr.status = 'approved'
                        AND :d4 BETWEEN lr.from_date AND lr.to_date
                  )";
        try {
            $stmt = $db->prepare($sql);
            $stmt->execute([':d1' => $workDate, ':d2' => $workDate, ':d3' => $workDate, ':d4' => $workDate]);
            return $stmt->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Back-fill auto-absent for every past working day in a range (never today or later,
     * so people who have not logged in yet today are not marked absent). Capped at 93 days.
     */
    public function autoMarkAbsentRange(string $from, string $to): int {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $end = min($to, $yesterday);
        if ($end < $from) {
            return 0;
        }
        $start = max($from, date('Y-m-d', strtotime($end . ' -92 days')));
        // Never back-fill before attendance was actually in use (first real login), otherwise
        // viewing or re-running payroll for an old month would invent a month of absences.
        $this->query('SELECT MIN(work_date) AS first_day FROM attendance WHERE login_at IS NOT NULL');
        $first = $this->single();
        if (!$first || empty($first->first_day)) {
            return 0;
        }
        $start = max($start, substr((string) $first->first_day, 0, 10));
        if ($end < $start) {
            return 0;
        }
        if (Roster::ready()) {
            return $this->markAbsentFromRoster($start, $end);
        }
        $marked = 0;
        foreach (AttendanceReportService::workingDates($start, $end, $this->getHolidayDates($start, $end), $this->getWeeklyOff()) as $d) {
            $marked += $this->autoMarkAbsent($d);
        }
        return $marked;
    }

    /** Auto-absent using each employee's own shift, week-offs and holidays. */
    private function markAbsentFromRoster(string $from, string $to): int {
        $db = Database::getInstance()->getConnection();
        $users = $db->query("SELECT u.user_id, COALESCE(e.date_of_joining, e.hire_date) AS joined
                             FROM users u JOIN roles r ON u.role_id = r.role_id LEFT JOIN employees e ON u.user_id = e.user_id
                             WHERE u.status = 'active' AND LOWER(r.role_name) NOT IN ('admin', 'ceo')")->fetchAll(PDO::FETCH_OBJ);
        $stmt = $db->prepare('SELECT user_id, work_date FROM attendance WHERE work_date BETWEEN ? AND ?');
        $stmt->execute([$from, $to]);
        $skip = [];
        foreach ($stmt->fetchAll(PDO::FETCH_OBJ) as $a) { $skip[$a->user_id . '|' . $a->work_date] = true; }
        foreach ($this->getApprovedLeaves($from, $to) as $l) {
            for ($ts = strtotime(max($l->from_date, $from)); $ts <= strtotime(min($l->to_date, $to)); $ts = strtotime('+1 day', $ts)) {
                $skip[$l->user_id . '|' . date('Y-m-d', $ts)] = true;
            }
        }
        $roster = (new Roster())->map(null, $from, $to);
        $insert = $db->prepare("INSERT IGNORE INTO attendance (user_id, work_date, worked_minutes, break_minutes, is_late, is_early_logout, status, attendance_status, remarks)
                                VALUES (?, ?, 0, 0, 0, 0, 'absent', 'Approved', 'Auto-marked Absent (no login)')");
        $marked = 0;
        foreach ($users as $u) {
            $uid = (int) $u->user_id;
            foreach ($roster->workingDays($uid, $from, $to) as $d => $working) {
                if (!$working || isset($skip["{$uid}|{$d}"]) || ($u->joined && $d < substr($u->joined, 0, 10))) { continue; }
                $shift = $roster->shift($uid, $d);
                // Last night's overnight shift may still be running this morning.
                if (ShiftService::isOvernight($shift) && ShiftService::window($shift, $d)[1] > time()) { continue; }
                $insert->execute([$uid, $d]);
                $marked += $insert->rowCount();
            }
        }
        return $marked;
    }

    /** ISO weekday numbers that are weekly offs (setting attendance.weekly_off, default "6,7"). */
    public function getWeeklyOff(): array {
        $this->query("SELECT setting_value FROM settings WHERE setting_key = 'attendance.weekly_off' LIMIT 1");
        $row = $this->single();
        return AttendanceReportService::parseWeeklyOff($row ? $row->setting_value : null);
    }

    /** @return string[] holiday dates (Y-m-d) in the range */
    public function getHolidayDates(string $from, string $to): array {
        $this->query('SELECT holiday_date FROM holidays WHERE holiday_date BETWEEN :f AND :t');
        $this->bind(':f', $from);
        $this->bind(':t', $to);
        return array_map(fn($r) => substr((string) $r->holiday_date, 0, 10), $this->resultSet());
    }

    /** Active employees (and anyone with attendance in the range) for the summary report. */
    public function getReportUsers(string $from, string $to, ?array $userIds, ?int $teamId = null, ?int $userId = null): array {
        $sql = "SELECT u.user_id, u.name AS employee_name, e.employee_code, e.team_id, t.name AS team_name,
                       COALESCE(e.date_of_joining, e.hire_date) AS date_of_joining
                FROM users u
                JOIN roles r ON u.role_id = r.role_id
                LEFT JOIN employees e ON u.user_id = e.user_id
                LEFT JOIN teams t ON e.team_id = t.team_id
                WHERE LOWER(r.role_name) NOT IN ('admin', 'ceo')
                  AND (u.status = 'active'
                       OR EXISTS (SELECT 1 FROM attendance a WHERE a.user_id = u.user_id AND a.work_date BETWEEN :f AND :t))";
        if (is_array($userIds)) {
            if (empty($userIds)) { return []; }
            $sql .= ' AND u.user_id IN (' . implode(',', array_map('intval', $userIds)) . ')';
        }
        if ($teamId) {
            $sql .= ' AND e.team_id = :team';
        }
        if ($userId) {
            $sql .= ' AND u.user_id = :uid';
        }
        $sql .= ' ORDER BY t.name IS NULL, t.name ASC, u.name ASC';
        $this->query($sql);
        $this->bind(':f', $from);
        $this->bind(':t', $to);
        if ($teamId) { $this->bind(':team', $teamId); }
        if ($userId) { $this->bind(':uid', $userId); }
        return $this->resultSet();
    }

    /** Approved leave requests overlapping the range. */
    public function getApprovedLeaves(string $from, string $to, ?array $userIds = null): array {
        $paid = Roster::ready() ? ', (SELECT lt.is_paid FROM leave_types lt WHERE lt.name COLLATE utf8mb4_unicode_ci = leave_requests.leave_type LIMIT 1) AS is_paid' : '';
        $sql = "SELECT user_id, leave_type, from_date, to_date, half_day{$paid}
                FROM leave_requests
                WHERE status = 'approved' AND from_date <= :t AND to_date >= :f";
        if (is_array($userIds)) {
            if (empty($userIds)) { return []; }
            $sql .= ' AND user_id IN (' . implode(',', array_map('intval', $userIds)) . ')';
        }
        $this->query($sql);
        $this->bind(':f', $from);
        $this->bind(':t', $to);
        return $this->resultSet();
    }

    /** Monthly/range summary per employee: present, leaves, LOP, late, early logout, hours. */
    public function getSummary(string $from, string $to, ?array $userIds, ?int $teamId = null, ?int $userId = null): array {
        $users = $this->getReportUsers($from, $to, $userIds, $teamId, $userId);
        if (!$users) {
            return [];
        }
        $ids = array_map(fn($u) => (int) $u->user_id, $users);
        $rows = $this->getReport(['from' => $from, 'to' => $to, 'user_ids' => $ids]);
        return AttendanceReportService::summarize(
            $users,
            $rows,
            $this->getApprovedLeaves($from, $to, $ids),
            $this->getHolidayDates($from, $to),
            $this->getWeeklyOff(),
            $from,
            $to,
            null,
            $this->workingDayMap($ids, $from, $to),
            $this->getDeductionTotals($ids, $from, $to)
        );
    }

    /**
     * LOP days for one employee in a date range, using exactly the same rules as the
     * Attendance Report: absent = 1, half day = 0.5 (unless covered by a half-day paid leave),
     * approved Unpaid/LOP leave = its days. Weekly offs, holidays and days before joining
     * are never LOP (payroll adds pre-joining days itself).
     */
    public function getLopDays(int $userId, string $from, string $to, ?string $dateOfJoining = null): float {
        $user = (object) ['user_id' => $userId, 'employee_name' => '', 'team_name' => '', 'date_of_joining' => $dateOfJoining];
        $summary = AttendanceReportService::summarize(
            [$user],
            $this->getReport(['from' => $from, 'to' => $to, 'user_ids' => [$userId]]),
            $this->getApprovedLeaves($from, $to, [$userId]),
            $this->getHolidayDates($from, $to),
            $this->getWeeklyOff(),
            $from,
            $to,
            null,
            $this->workingDayMap([$userId], $from, $to),
            $this->getDeductionTotals([$userId], $from, $to)
        );
        $this->lastSummary = $summary[$userId] ?? [];
        return (float) ($summary[$userId]['lop_days'] ?? 0.0);
    }

    /** Summary behind the last getLopDays() call, so payroll can store late marks, leave and overtime. */
    public array $lastSummary = [];

    /** @return array<int, array<string, bool>> user => date => working day */
    private function workingDayMap(array $userIds, string $from, string $to): array {
        $roster = (new Roster())->map($userIds, $from, $to);
        $out = [];
        foreach ($userIds as $uid) { $out[$uid] = $roster->workingDays($uid, $from, $to); }
        return $out;
    }

    /**
     * Late / early deductions for every month the range covers in full (or up to today), so a
     * one-day report never shows a whole month's deduction.
     * @return array<int, array{leave: float, lop: float}>
     */
    public function getDeductionTotals(array $userIds, string $from, string $to): array {
        if (!$userIds || !Roster::ready()) { return []; }
        $this->query('SELECT user_id, month_year, days, lop_days FROM attendance_deductions
                      WHERE month_year BETWEEN :f AND :t AND user_id IN (' . implode(',', array_map('intval', $userIds)) . ')');
        $this->bind(':f', substr($from, 0, 7));
        $this->bind(':t', substr($to, 0, 7));
        $out = [];
        foreach ($this->resultSet() as $r) {
            $first = $r->month_year . '-01';
            if ($from > $first || $to < min(date('Y-m-t', strtotime($first)), date('Y-m-d'))) { continue; }
            $uid = (int) $r->user_id;
            $out[$uid] = [
                'lop' => ($out[$uid]['lop'] ?? 0.0) + (float) $r->lop_days,
                'leave' => ($out[$uid]['leave'] ?? 0.0) + (float) $r->days - (float) $r->lop_days,
            ];
        }
        return $out;
    }

    public function getTeams(): array {
        $this->query('SELECT team_id, name FROM teams ORDER BY name ASC');
        return $this->resultSet();
    }
}
