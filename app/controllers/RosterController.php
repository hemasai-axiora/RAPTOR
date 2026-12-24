<?php
/** RosterController — shifts, shift assignments, week-offs and holidays. */

require_once APPROOT . '/core/AttendancePages.php';
require_once APPROOT . '/models/LeavePolicy.php';

class RosterController extends Controller {
    use AttendancePages;

    private $roster;
    private $mgmt;
    private int $me;

    public function __construct() {
        $this->requireAuth();
        $this->roster = $this->model('Roster');
        $this->mgmt = $this->model('AttendanceManagement');
        $this->me = (int) $_SESSION['user_id'];
    }

    public function index() {
        $this->requireAccess('shift_roster.assign');
        $scope = AttendanceAccess::scope('shift_roster.assign');
        $isHr = AttendanceAccess::coversAll('week_offs.manage');
        $tabs = $isHr ? ['assign', 'shifts', 'weekoffs', 'holidays'] : ['assign', 'shifts'];
        $defaultYear = max(2027, (int) date('Y'));
        $year = (int) ($_GET['year'] ?? $defaultYear);
        $year = $year >= 2027 && $year <= 2100 ? $year : $defaultYear;
        $this->viewWithLayout('roster/index', 'main', [
            'title' => 'Shift Roster | Raptor CRM', 'active_tab' => 'shift_roster',
            'tab' => in_array($_GET['tab'] ?? '', $tabs, true) ? $_GET['tab'] : 'assign', 'is_hr' => $isHr,
            'can_manage_shifts' => AttendanceAccess::can('shift_roster.manage'),
            'shifts' => $this->roster->shifts(), 'options' => $this->mgmt->filterOptions($scope),
            'departments' => $this->mgmt->filterOptions(null)['departments'], 'teams' => $this->model('Attendance')->getTeams(),
            'history' => $this->roster->assignmentHistory($scope), 'week_offs' => $isHr ? $this->roster->weekOffHistory() : [],
            'holidays' => $isHr ? $this->roster->holidays($year) : [], 'year' => $year,
            'optional_ready' => LeavePolicy::rulesReady(), 'optional_holidays' => $isHr ? $this->model('LeavePolicy')->optionalDates($year) : [],
        ]);
    }

    public function saveShift() {
        $this->requirePost('index.php?route=roster/index&tab=shifts');
        $this->requireAccess('shift_roster.manage');
        $error = $this->roster->saveShift((int) ($_POST['shift_id'] ?? 0), $_POST, $this->me);
        if ($error === null) { $this->audit('Saved shift "' . trim((string) $_POST['name']) . '"', 'shifts', (int) ($_POST['shift_id'] ?? 0) ?: null, null, array_diff_key($_POST, ['csrf_token' => 1])); }
        $this->flash($error, 'Shift saved. It applies to check-ins from now on; recorded days keep their result.');
        $this->redirect('index.php?route=roster/index&tab=shifts');
    }

    /** Employees chosen in a form: picked one by one, or a whole team. Everyone must be inside the user's scope. */
    private function targets(string $permission): array {
        $ids = array_map('intval', (array) ($_POST['user_ids'] ?? []));
        $team = (int) ($_POST['team_id'] ?? 0);
        if ($team > 0) {
            // Picking a team means "everyone in it I may change", so the user's own record is left out.
            $scope = AttendanceAccess::scope($permission);
            foreach ($this->mgmt->employees($scope, ['team_id' => $team]) as $e) {
                if (AttendanceAccess::canActOn($permission, (int) $e->user_id)) { $ids[] = (int) $e->user_id; }
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        foreach ($ids as $id) {
            if (!AttendanceAccess::canActOn($permission, $id)) { $this->denyAccess(); }
        }
        return $ids;
    }

    /** Rules shared by every roster change: no approved payroll month, and only HR may change past days. */
    private function dateError(string $from, bool $isHr): ?string {
        if ($from === '') { return 'Enter a valid start date.'; }
        if (!$isHr && $from < date('Y-m-d')) { return 'Shifts can be changed from today onwards. Ask HR to change past days.'; }
        return $this->mgmt->isLocked($from) ? 'Payroll for this month is already approved, so its roster can no longer be changed.' : null;
    }

    private function notifyAll(array $userIds, string $title, string $message): void {
        $n = $this->model('Notification');
        foreach ($userIds as $uid) {
            $n->addNotification((int) $uid, $title, $message, 'attendance_update', 'index.php?route=attendance/calendar', 'info', 'attendance');
        }
    }

    public function assign() {
        $this->requirePost('index.php?route=roster/index');
        $this->requireAccess('shift_roster.assign');
        $ids = $this->targets('shift_roster.assign');
        $from = $this->dateParam($_POST, 'from', '');
        $to = $this->dateParam($_POST, 'to', '') ?: null;
        $shiftIds = array_map('intval', (array) ($_POST['shift_ids'] ?? []));
        $weeks = ($_POST['mode'] ?? '') === 'rotate' ? max(1, min(12, (int) ($_POST['weeks'] ?? 1))) : 0;
        $source = $weeks ? 'rotation' : ((int) ($_POST['team_id'] ?? 0) > 0 ? 'team' : 'individual');
        $error = $this->dateError($from, AttendanceAccess::coversAll('shift_roster.assign'))
            ?? $this->roster->rotate($ids, $shiftIds, $weeks, $from, $to, $source, trim((string) ($_POST['reason'] ?? '')), $this->me);
        if ($error === null) {
            $this->mgmt->reevaluate($ids, $from, $to, $this->me);
            $names = array_column($this->roster->shifts(), 'name', 'shift_id');
            $label = implode(', ', array_map(fn($s) => $names[$s] ?? '', array_filter($shiftIds)));
            $range = date('d M Y', strtotime($from)) . ($to ? ($to === $from ? '' : ' to ' . date('d M Y', strtotime($to))) : ' onwards');
            $this->notifyAll($ids, 'Shift changed', ($weeks ? 'Rotating shifts' : 'Your shift') . ": {$label}, {$range}.");
            $this->audit("Assigned shift {$label} ({$range}) to " . count($ids) . ' employee(s)', 'shift_assignments', null, null, ['users' => $ids, 'shifts' => $shiftIds, 'weeks' => $weeks]);
        }
        $this->flash($error, 'Shift assigned to ' . count($ids) . ' employee(s).');
        $this->goBack('index.php?route=roster/index');
    }

    private function overridesAllowed(): bool {
        $stmt = Database::getInstance()->getConnection()->query("SELECT setting_value FROM settings WHERE setting_key = 'attendance.allow_week_off_override'");
        return $stmt->fetchColumn() !== '0';
    }

    /** Weekly pattern for one or more employees (HR / Admin). */
    public function weekOff() {
        $this->requirePost('index.php?route=roster/index&tab=weekoffs');
        $this->requireAccess('week_offs.manage');
        $ids = $this->targets('week_offs.manage');
        $from = $this->dateParam($_POST, 'from', '');
        $to = $this->dateParam($_POST, 'to', '') ?: null;
        $days = array_map('intval', (array) ($_POST['days'] ?? []));
        $error = $this->overridesAllowed() ? $this->dateError($from, true) : 'Employee week-offs are turned off in Settings.';
        $error ??= $this->roster->setWeekOff($ids, $days, $from, $to, trim((string) ($_POST['reason'] ?? '')), $this->me);
        if ($error === null) {
            $this->mgmt->reevaluate($ids, $from, $to, $this->me);
            $names = implode(', ', array_map(fn($d) => date('l', strtotime('2024-01-0' . $d)), array_filter($days, fn($d) => $d >= 1 && $d <= 7))) ?: 'none';
            $this->notifyAll($ids, 'Week-off changed', "Your week-off from " . date('d M Y', strtotime($from)) . " is: {$names}.");
            $this->audit("Set week-off ({$names}) from {$from} for " . count($ids) . ' employee(s)', 'employee_week_offs', null, null, ['users' => $ids, 'days' => $days, 'to' => $to]);
        }
        $this->flash($error, 'Week-off saved for ' . count($ids) . ' employee(s).');
        $this->goBack('index.php?route=roster/index&tab=weekoffs');
    }

    /** Make a single day a week off or a working day (HR / Admin). */
    public function setDay() {
        $this->requirePost('index.php?route=attendance/calendar');
        $this->requireAccess('week_offs.manage');
        $uid = (int) ($_POST['user_id'] ?? 0);
        if (!AttendanceAccess::canActOn('week_offs.manage', $uid)) { $this->denyAccess(); }
        $date = $this->dateParam($_POST, 'work_date', '');
        $type = (string) ($_POST['day_type'] ?? '');
        $error = $this->overridesAllowed() ? $this->dateError($date, true) : 'Employee week-offs are turned off in Settings.';
        $error ??= $this->roster->setDay($uid, $date, $type, trim((string) ($_POST['reason'] ?? '')), $this->me);
        if ($error === null) {
            $this->mgmt->reevaluate([$uid], $date, $date, $this->me);
            $label = ['week_off' => 'a week off', 'working' => 'a working day', 'default' => 'back to your normal schedule'][$type];
            $this->notifyAll([$uid], 'Week-off changed', date('d M Y', strtotime($date)) . " is now {$label}.");
            $this->audit("Set {$date} to {$type} for user #{$uid}", 'attendance_day_overrides', $uid);
        }
        $this->flash($error, 'Day updated.');
        $this->goBack('index.php?route=attendance/calendar');
    }

    public function saveHoliday() {
        $this->requirePost('index.php?route=roster/index&tab=holidays');
        $this->requireAccess('holidays.manage');
        $date = $this->dateParam($_POST, 'holiday_date', '');
        $optional = ($_POST['kind'] ?? '') === 'optional' && LeavePolicy::rulesReady();
        $name = (string) ($_POST['holiday_name'] ?? '');
        $tentative = !empty($_POST['is_tentative']);
        $error = $this->dateError($date, true) ?? ($optional ? $this->model('LeavePolicy')->saveOptionalHoliday($name, $date, $tentative) : $this->roster->saveHoliday($name, $date, $tentative));
        if ($error === null && $optional) {
            $this->audit('Saved optional holiday "' . trim($name) . "\" on {$date}", 'optional_holidays');
        } elseif ($error === null) {
            $this->mgmt->reevaluate(null, $date, $date, $this->me);
            $this->audit('Saved holiday "' . trim((string) $_POST['holiday_name']) . "\" on {$date}", 'holidays');
        }
        $this->flash($error, 'Holiday saved.');
        $this->redirect('index.php?route=roster/index&tab=holidays&year=' . substr($date ?: date('Y'), 0, 4));
    }

    public function deleteHoliday($id = 0) {
        $this->requirePost('index.php?route=roster/index&tab=holidays');
        $this->requireAccess('holidays.manage');
        $date = $this->roster->holidayDate((int) $id);
        $error = $date ? $this->dateError($date, true) : 'Holiday not found.';
        if ($error === null) {
            $this->roster->deleteHoliday((int) $id);
            $this->mgmt->reevaluate(null, $date, $date, $this->me);
            $this->audit("Deleted holiday on {$date}", 'holidays', (int) $id);
        }
        $this->flash($error, 'Holiday deleted.');
        $this->redirect('index.php?route=roster/index&tab=holidays&year=' . substr($date ?: date('Y'), 0, 4));
    }

    public function deleteOptionalHoliday($id = 0) {
        $this->requirePost('index.php?route=roster/index&tab=holidays');
        $this->requireAccess('holidays.manage');
        $error = LeavePolicy::rulesReady() ? $this->model('LeavePolicy')->deleteOptionalHoliday((int) $id) : 'Holiday not found.';
        if ($error === null) { $this->audit('Deleted optional holiday #' . (int) $id, 'optional_holidays', (int) $id); }
        $this->flash($error, 'Optional holiday deleted.');
        $this->redirect('index.php?route=roster/index&tab=holidays&year=' . (int) ($_POST['year'] ?? date('Y')));
    }

    /** Copy previous month's shift & week-off roster into the viewed month. */
    public function copyPreviousMonth() {
        $this->requirePost('index.php?route=attendance/calendar');
        $this->requireAccess('shift_roster.assign');
        $month = preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) ($_POST['month'] ?? '')) ? (string) $_POST['month'] : date('Y-m');
        $from = $month . '-01';
        if ($this->mgmt->isLocked($from)) {
            $this->flash('Payroll for ' . date('F Y', strtotime($from)) . ' is locked.');
            $this->goBack('index.php?route=attendance/calendar&date=' . $from);
        }
        $scope = AttendanceAccess::scope('shift_roster.assign');
        $res = $this->roster->copyMonthRoster($month, $scope, $this->me);
        if (!empty($res['user_ids'])) {
            $this->mgmt->reevaluate($res['user_ids'], $res['from'], $res['to'], $this->me);
            $this->audit("Copied previous month roster into {$month} for {$res['count']} employee(s)", 'employee_shift_assignments', null, null, ['month' => $month, 'count' => $res['count']]);
        }
        $this->flash(null, $res['count'] > 0 ? "Copied previous month roster for {$res['count']} employee(s)." : 'No previous month roster entries found to copy.');
        $this->goBack('index.php?route=attendance/calendar&date=' . $from);
    }
}
