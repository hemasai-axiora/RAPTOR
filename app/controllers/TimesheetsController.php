<?php
/**
 * TimesheetsController — Weekly work-log timesheets.
 *
 * Employee flow : timesheets/index → add/edit/delete entries → submit for approval
 * Manager flow  : timesheets/approvals → timesheets/review/{id} → approve / reject (with reason)
 *
 * Rejected sheets re-open for editing and can be re-submitted. All state-changing
 * routes are POST-only; CSRF is validated centrally by Controller::requireAuth().
 */

if (!class_exists('TimesheetService')) {
    require_once APPROOT . '/services/TimesheetService.php';
}

class TimesheetsController extends Controller {
    private $ts;
    private $notificationModel;

    /** Roles that can review other people's timesheets. */
    private const REVIEWER_ROLES = ['admin', 'ceo', 'employer', 'hr', 'manager', 'team_leader'];
    /** @var object[]|null projects the user can see, loaded once */
    private ?array $visibleProjects = null;

    public function __construct() {
        $this->requireAuth();
        $this->ts = $this->model('Timesheet');
        $this->notificationModel = $this->model('Notification');
    }

    // ================= Employee =================

    /** Weekly timesheet grid for the logged-in user. ?week=Y-m-d selects any day in the target week. */
    public function index() {
        $userId = (int) $_SESSION['user_id'];
        $weekParam = (isset($_GET['week']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['week'])) ? $_GET['week'] : date('Y-m-d');
        [$weekStart, $weekEnd] = TimesheetService::weekBounds($weekParam);

        // Do not create draft rows for future weeks just by browsing.
        [$currentWeekStart] = TimesheetService::weekBounds(date('Y-m-d'));
        $sheet = ($weekStart <= $currentWeekStart)
            ? $this->ts->getOrCreateSheet($userId, $weekStart)
            : $this->ts->getSheetForWeek($userId, $weekStart);

        $entries = $sheet ? $this->ts->getEntries((int) $sheet->timesheet_id) : [];

        $data = [
            'title'          => 'My Timesheet | Raptor CRM',
            'active_tab'     => 'timesheets',
            'sheet'          => $sheet,
            'entries'        => $entries,
            'week_start'     => $weekStart,
            'week_end'       => $weekEnd,
            'week_dates'     => TimesheetService::weekDates($weekStart),
            'prev_week'      => date('Y-m-d', strtotime($weekStart . ' -7 days')),
            'next_week'      => date('Y-m-d', strtotime($weekStart . ' +7 days')),
            'is_future_week' => $weekStart > $currentWeekStart,
            'editable'       => $sheet ? TimesheetService::isEditable($sheet->status) : false,
            'attendance'     => $this->ts->getAttendanceMinutes($userId, $weekStart, $weekEnd),
            'holidays'       => $this->ts->getHolidaysBetween($weekStart, $weekEnd),
            'leave_days'     => $this->ts->getLeaveDays($userId, $weekStart, $weekEnd),
            'history'        => $sheet ? $this->ts->getHistory((int) $sheet->timesheet_id) : [],
            'recent'         => $this->ts->getRecentSheets($userId, 8),
            'user_tasks'     => $this->ts->getUserTasks($userId),
            'projects'       => $this->projects(),
            'is_reviewer'    => in_array($_SESSION['user_role'] ?? '', self::REVIEWER_ROLES, true),
            'is_admin'       => strtolower((string) ($_SESSION['user_role'] ?? '')) === 'admin',
            'last_approved_at' => $sheet ? $this->ts->lastApprovedAt((int) $sheet->timesheet_id) : null,
        ];
        $this->viewWithLayout('timesheets/index', 'main', $data);
    }

    /** Full searchable timesheet history across all weeks (with month & description filter). */
    public function history() {
        $userId = (int) $_SESSION['user_id'];
        $q = trim((string) ($_GET['q'] ?? ''));
        $month = trim((string) ($_GET['month'] ?? ''));
        if ($month !== '' && !preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = '';
        }

        $entries = $this->ts->searchHistory($userId, $q, $month);
        $totalMinutes = 0;
        foreach ($entries as $e) {
            $totalMinutes += (int) ($e->minutes ?? 0);
        }

        $this->viewWithLayout('timesheets/history', 'main', [
            'title'         => 'My Timesheet History | Raptor CRM',
            'active_tab'    => 'timesheets',
            'entries'       => $entries,
            'total_minutes' => $totalMinutes,
            'q'             => $q,
            'month'         => $month,
            'is_reviewer'   => in_array($_SESSION['user_role'] ?? '', self::REVIEWER_ROLES, true),
        ]);
    }

    /** Add (entry_id empty) or update (entry_id set) a work entry. POST. */
    public function saveEntry() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=timesheets/index');
            return;
        }
        $userId  = (int) $_SESSION['user_id'];
        $entryId = (int) ($_POST['entry_id'] ?? 0);
        $week    = (string) ($_POST['week_start'] ?? '');
        [$weekStart] = TimesheetService::weekBounds(preg_match('/^\d{4}-\d{2}-\d{2}$/', $week) ? $week : date('Y-m-d'));
        $back = 'index.php?route=timesheets/index&week=' . urlencode($weekStart);

        $minutes = TimesheetService::parseDuration((string) ($_POST['duration'] ?? ''));
        $entry = [
            'work_date'   => trim((string) ($_POST['work_date'] ?? '')),
            'project'     => trim((string) ($_POST['project'] ?? '')),
            'task'        => trim((string) ($_POST['task'] ?? '')),
            'description' => mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 2000),
            'minutes'     => $minutes,
            'billable'    => !empty($_POST['billable']),
        ];

        if ($entryId > 0) {
            $existing = $this->ts->getEntry($entryId);
            if (!$existing || (int) $existing->user_id !== $userId) {
                $this->flash('error', 'Entry not found.', $back);
                return;
            }
            if (!TimesheetService::isEditable($existing->status)) {
                $this->flash('error', 'This timesheet is locked because it has been submitted or approved.', $back);
                return;
            }
            $lastApproved = $this->ts->lastApprovedAt((int) $existing->timesheet_id);
            if ($lastApproved !== null && strtotime((string) ($existing->updated_at ?? $existing->created_at)) <= strtotime($lastApproved)) {
                $this->flash('error', 'Approved entries cannot be edited.', $back);
                return;
            }
            $sheetId = (int) $existing->timesheet_id;
            $weekStart = $existing->week_start;
            // An unchanged project name keeps its link, even if the project was renamed since.
            $entry['project_id'] = $entry['project'] === (string) $existing->project ? ($existing->project_id ?? null) : $this->projectIdFor($entry['project']);
        } else {
            [$currentWeekStart] = TimesheetService::weekBounds(date('Y-m-d'));
            if ($weekStart > $currentWeekStart) {
                $this->flash('error', 'You cannot log work for a future week.', $back);
                return;
            }
            $sheet = $this->ts->getOrCreateSheet($userId, $weekStart);
            if (!$sheet) {
                $this->flash('error', 'Could not open the timesheet for this week.', $back);
                return;
            }
            if (!TimesheetService::isEditable($sheet->status)) {
                $this->flash('error', 'This timesheet is locked because it has been submitted or approved.', $back);
                return;
            }
            $sheetId = (int) $sheet->timesheet_id;
            $entry = $this->linkToTask($entry, (int) ($_POST['task_id'] ?? 0));
        }

        $already = preg_match('/^\d{4}-\d{2}-\d{2}$/', $entry['work_date'])
            ? $this->ts->minutesOnDate($sheetId, $entry['work_date'], $entryId)
            : 0;
        $error = TimesheetService::validateEntry($entry, $weekStart, $already, date('Y-m-d'));
        if ($error !== null) {
            $this->flash('error', $error, $back);
            return;
        }

        $ok = $entryId > 0
            ? $this->ts->updateEntry($entryId, $sheetId, $entry)
            : $this->ts->addEntry($sheetId, $entry);

        if (!$ok) {
            $this->flash('error', 'Could not save the entry. Please try again.', $back);
            return;
        }

        $savedCount = 1;
        $extraErrors = [];
        if ($entryId === 0 && !empty($_POST['extra_entries']) && is_array($_POST['extra_entries'])) {
            $today = date('Y-m-d');
            foreach ($_POST['extra_entries'] as $idx => $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $exProj = trim((string) ($raw['project'] ?? ''));
                $exTask = trim((string) ($raw['task'] ?? ''));
                $exDur  = trim((string) ($raw['duration'] ?? ''));
                if ($exProj === '' && $exTask === '' && $exDur === '') {
                    continue;
                }
                $exEntry = [
                    'work_date'   => trim((string) ($raw['work_date'] ?? $entry['work_date'])),
                    'project'     => $exProj,
                    'task'        => $exTask,
                    'description' => mb_substr(trim((string) ($raw['description'] ?? '')), 0, 2000),
                    'minutes'     => TimesheetService::parseDuration($exDur),
                    'billable'    => !empty($raw['billable']),
                ];
                $exAlready = preg_match('/^\d{4}-\d{2}-\d{2}$/', $exEntry['work_date'])
                    ? $this->ts->minutesOnDate($sheetId, $exEntry['work_date'], 0)
                    : 0;
                $exErr = TimesheetService::validateEntry($exEntry, $weekStart, $exAlready, $today);
                if ($exErr !== null) {
                    $extraErrors[] = 'Extra row #' . ((int)$idx + 2) . ': ' . $exErr;
                    continue;
                }
                if ($this->ts->addEntry($sheetId, $this->linkToTask($exEntry))) {
                    $savedCount++;
                }
            }
        }

        $this->audit(($entryId > 0 ? 'Updated' : "Added {$savedCount}") . " timesheet entry(ies) ({$entry['work_date']}, {$minutes} min)", 'timesheets', $sheetId);
        if (!empty($extraErrors)) {
            $this->flash('error', "Saved {$savedCount} entry(ies), but some rows had errors: " . implode(' | ', $extraErrors), $back);
        } else {
            $this->flash('success', $entryId > 0 ? 'Entry updated.' : ($savedCount > 1 ? "{$savedCount} work entries added." : 'Entry added.'), $back);
        }
    }

    /** Reopen a submitted (not yet approved) timesheet back to draft so more works can be added. POST. */
    public function reopen() {
        $userId = (int) $_SESSION['user_id'];
        $week = (string) ($_POST['week_start'] ?? '');
        [$weekStart] = TimesheetService::weekBounds(preg_match('/^\d{4}-\d{2}-\d{2}$/', $week) ? $week : date('Y-m-d'));
        $back = 'index.php?route=timesheets/index&week=' . urlencode($weekStart);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect($back);
            return;
        }
        $sheetId = (int) ($_POST['timesheet_id'] ?? 0);
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        if ($sheetId > 0 && $this->ts->reopenToDraft($sheetId, $userId, $ip)) {
            $this->audit('Reopened timesheet to add more work entries', 'timesheets', $sheetId);
            $this->flash('success', 'Timesheet reopened. You can now add more work entries and submit again.', $back);
        } else {
            $this->flash('error', 'Only submitted or approved timesheets can be reopened.', $back);
        }
    }

    /** Delete an entry from an editable sheet (admin only). POST. */
    public function deleteEntry($id = 0) {
        $userId = (int) $_SESSION['user_id'];
        $back = 'index.php?route=timesheets/index';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect($back);
            return;
        }
        if (strtolower((string) ($_SESSION['user_role'] ?? '')) !== 'admin') {
            $this->flash('error', 'Only administrators can delete timesheet entries.', $back);
            return;
        }
        $existing = $this->ts->getEntry((int) $id);
        if (!$existing || (int) $existing->user_id !== $userId) {
            $this->flash('error', 'Entry not found.', $back);
            return;
        }
        $back .= '&week=' . urlencode($existing->week_start);
        if (!TimesheetService::isEditable($existing->status)) {
            $this->flash('error', 'This timesheet is locked because it has been submitted or approved.', $back);
            return;
        }
        if ($this->ts->deleteEntry((int) $id, (int) $existing->timesheet_id)) {
            $this->audit('Deleted timesheet entry #' . (int) $id, 'timesheets', (int) $existing->timesheet_id);
            $this->flash('success', 'Entry deleted.', $back);
        } else {
            $this->flash('error', 'Could not delete the entry.', $back);
        }
    }

    /** Submit the week for manager approval. POST. */
    public function submit($id = 0) {
        $userId = (int) $_SESSION['user_id'];
        $back = 'index.php?route=timesheets/index';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect($back);
            return;
        }
        $sheet = $this->ts->getSheetById((int) $id);
        if (!$sheet || (int) $sheet->user_id !== $userId) {
            $this->flash('error', 'Timesheet not found.', $back);
            return;
        }
        $back .= '&week=' . urlencode($sheet->week_start);

        $error = TimesheetService::validateSubmission($sheet->status, $this->ts->countEntries((int) $sheet->timesheet_id));
        if ($error !== null) {
            $this->flash('error', $error, $back);
            return;
        }

        $notes = mb_substr(trim((string) ($_POST['employee_notes'] ?? '')), 0, 1000);
        if (!$this->ts->submit((int) $sheet->timesheet_id, $userId, $notes, $_SERVER['REMOTE_ADDR'] ?? null)) {
            $this->flash('error', 'Could not submit the timesheet. It may already be submitted.', $back);
            return;
        }

        $sheet = $this->ts->getSheetById((int) $sheet->timesheet_id);
        $weekLabel = date('M d', strtotime($sheet->week_start)) . ' – ' . date('M d, Y', strtotime($sheet->week_end));
        $hours = TimesheetService::formatMinutes((int) $sheet->total_minutes);
        foreach ($this->ts->findApproverIds($userId) as $approverId) {
            $this->notificationModel->addNotification(
                $approverId,
                'Timesheet Approval Required',
                ($_SESSION['user_name'] ?? 'An employee') . " submitted a timesheet for {$weekLabel} ({$hours}).",
                'timesheet',
                'index.php?route=timesheets/review/' . (int) $sheet->timesheet_id,
                'info',
                'timesheets'
            );
        }

        $this->audit("Submitted timesheet for week {$sheet->week_start}", 'timesheets', (int) $sheet->timesheet_id);
        $this->flash('success', 'Timesheet submitted for approval.', $back);
    }

    // ================= Manager / Reviewer =================

    private function requireReviewer(): void {
        if (!in_array($_SESSION['user_role'] ?? '', self::REVIEWER_ROLES, true)) {
            $this->flash('error', 'You do not have permission to review timesheets.', 'index.php?route=timesheets/index');
            exit();
        }
    }

    /** Whether the current user may review the given sheet. */
    private function canReview($sheet): bool {
        if (!$sheet) {
            return false;
        }
        $uid = (int) $_SESSION['user_id'];
        if ((int) $sheet->user_id === $uid) {
            return false;
        }
        $scope = $this->ts->getReviewableUserIds($_SESSION['user_role'] ?? '', $uid);
        return $scope === null || in_array((int) $sheet->user_id, $scope, true);
    }

    /** Pending + recently reviewed timesheets for the reviewer's scope. */
    public function approvals() {
        $this->requireReviewer();
        $uid = (int) $_SESSION['user_id'];
        $scope = $this->ts->getReviewableUserIds($_SESSION['user_role'] ?? '', $uid);

        $data = [
            'title'      => 'Timesheet Approvals | Raptor CRM',
            'active_tab' => 'timesheet_approvals',
            'pending'    => $this->ts->getSheetsForReviewer($scope, $uid, 'submitted', 200),
            'reviewed'   => $this->ts->getSheetsForReviewer($scope, $uid, 'reviewed', 30),
        ];
        $this->viewWithLayout('timesheets/approvals', 'main', $data);
    }

    /** Read-only detail of a sheet with approve/reject controls. Owners may also view their own. */
    public function review($id = 0) {
        $sheet = $this->ts->getSheetById((int) $id);
        $uid = (int) $_SESSION['user_id'];
        $isOwner = $sheet && (int) $sheet->user_id === $uid;

        if (!$sheet || (!$isOwner && !$this->canReview($sheet))) {
            $this->flash('error', 'Timesheet not found or outside your approval scope.', 'index.php?route=timesheets/' . ($isOwner ? 'index' : 'approvals'));
            return;
        }

        $data = [
            'title'      => 'Review Timesheet | Raptor CRM',
            'active_tab' => $isOwner ? 'timesheets' : 'timesheet_approvals',
            'sheet'      => $sheet,
            'entries'    => $this->ts->getEntries((int) $sheet->timesheet_id),
            'week_dates' => TimesheetService::weekDates($sheet->week_start),
            'attendance' => $this->ts->getAttendanceMinutes((int) $sheet->user_id, $sheet->week_start, $sheet->week_end),
            'holidays'   => $this->ts->getHolidaysBetween($sheet->week_start, $sheet->week_end),
            'leave_days' => $this->ts->getLeaveDays((int) $sheet->user_id, $sheet->week_start, $sheet->week_end),
            'history'    => $this->ts->getHistory((int) $sheet->timesheet_id),
            'can_review' => !$isOwner && $sheet->status === 'submitted',
        ];
        $this->viewWithLayout('timesheets/review', 'main', $data);
    }

    public function approve($id = 0) {
        $this->decide((int) $id, 'approved');
    }

    public function reject($id = 0) {
        $this->decide((int) $id, 'rejected');
    }

    private function decide(int $id, string $decision): void {
        $this->requireReviewer();
        $back = 'index.php?route=timesheets/approvals';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect($back);
            return;
        }
        $sheet = $this->ts->getSheetById($id);
        if (!$this->canReview($sheet)) {
            $this->flash('error', 'Timesheet not found or outside your approval scope.', $back);
            return;
        }

        $uid = (int) $_SESSION['user_id'];
        $comments = mb_substr(trim((string) ($_POST['comments'] ?? '')), 0, 1000);
        $error = TimesheetService::validateReview($sheet->status, $decision, $comments, (int) $sheet->user_id, $uid);
        if ($error !== null) {
            $this->flash('error', $error, 'index.php?route=timesheets/review/' . $id);
            return;
        }

        if (!$this->ts->review($id, $uid, $decision, $comments, $_SERVER['REMOTE_ADDR'] ?? null)) {
            $this->flash('error', 'Could not update the timesheet. It may have been reviewed already.', $back);
            return;
        }

        $weekLabel = date('M d', strtotime($sheet->week_start)) . ' – ' . date('M d, Y', strtotime($sheet->week_end));
        $msg = $decision === 'approved'
            ? "Your timesheet for {$weekLabel} has been approved."
            : "Your timesheet for {$weekLabel} was sent back: {$comments}";
        $this->notificationModel->addNotification(
            (int) $sheet->user_id,
            $decision === 'approved' ? 'Timesheet Approved' : 'Timesheet Rejected',
            $msg,
            'timesheet',
            'index.php?route=timesheets/index&week=' . urlencode($sheet->week_start),
            $decision === 'approved' ? 'info' : 'warning',
            'timesheets'
        );

        $this->audit(ucfirst($decision) . " timesheet #{$id} ({$sheet->employee_name}, week {$sheet->week_start})", 'timesheets', $id);
        $this->flash('success', $decision === 'approved' ? 'Timesheet approved.' : 'Timesheet rejected and returned to the employee.', $back);
    }

    /** CSV of reviewed + pending timesheet lines in the reviewer's scope for a date range. */
    public function export() {
        $this->requireReviewer();
        $uid = (int) $_SESSION['user_id'];
        $to   = (!empty($_GET['to'])   && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to']))   ? $_GET['to']   : date('Y-m-d');
        $from = (!empty($_GET['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'])) ? $_GET['from'] : date('Y-m-d', strtotime('-29 days'));
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $scope = $this->ts->getReviewableUserIds($_SESSION['user_role'] ?? '', $uid);

        $db = Database::getInstance()->getConnection();
        $sql = 'SELECT te.work_date, u.name AS employee_name, te.project, te.task, te.description,
                       te.minutes, te.billable, t.status, ap.name AS approver_name
                FROM timesheet_entries te
                JOIN timesheets t ON te.timesheet_id = t.timesheet_id
                JOIN users u ON t.user_id = u.user_id
                LEFT JOIN users ap ON t.approver_id = ap.user_id
                WHERE te.work_date BETWEEN :f AND :t AND t.status <> \'draft\'';
        if (is_array($scope)) {
            if (empty($scope)) { $scope = [0]; }
            $sql .= ' AND t.user_id IN (' . implode(',', array_map('intval', $scope)) . ')';
        }
        $sql .= ' ORDER BY te.work_date ASC, u.name ASC';
        $stmt = $db->prepare($sql);
        $stmt->execute([':f' => $from, ':t' => $to]);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="timesheets_' . $from . '_to_' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Employee', 'Project', 'Task', 'Details', 'Hours', 'Billable', 'Status', 'Approver']);
        while ($r = $stmt->fetch(PDO::FETCH_OBJ)) {
            fputcsv($out, [
                $r->work_date, $r->employee_name, $r->project, $r->task, $r->description ?? '',
                round(((int) $r->minutes) / 60, 2), $r->billable ? 'Yes' : 'No', ucfirst($r->status), $r->approver_name ?? '',
            ]);
        }
        fclose($out);
        exit();
    }

    // ================= Reports =================

    /** Weekly or monthly hours, by employee or by project. ?period=week|month &date= &group= &user= &project= &format=xlsx|csv|pdf */
    public function report() {
        $uid = (int) $_SESSION['user_id'];
        $role = (string) ($_SESSION['user_role'] ?? '');
        $period = ($_GET['period'] ?? '') === 'month' ? 'month' : 'week';
        $group = ($_GET['group'] ?? '') === 'project' ? 'project' : 'employee';
        $date = (string) ($_GET['date'] ?? '');
        $date = preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $date) && strtotime($date) !== false ? date('Y-m-d', strtotime($date)) : date('Y-m-d');
        $columns = TimesheetService::reportColumns($period, $date);
        $from = $columns[0]['from'];
        $to = end($columns)['to'];

        // Reviewers see their people, project managers their projects, finance and top management everyone.
        $scope = in_array($role, ['finance'], true) ? null : $this->ts->getReviewableUserIds($role, $uid);
        if ($scope !== null) { $scope[] = $uid; }
        $managed = array_filter($this->projects(), fn($p) => (int) $p->manager_user_id === $uid || (int) $p->created_by_user_id === $uid);
        $finance = $this->model('ProjectFinance');
        $all = $finance->timesheetLines($from, $to, $scope, array_map(fn($p) => (int) $p->project_id, $managed));

        $people = $projects = [];
        foreach ($all as $l) {
            $people[(int) $l->user_id] = $l->employee_name;
            $projects[$l->project_id ? (int) $l->project_id : -1] = $l->project_id ? $l->project_name : 'Not linked to a project';
        }
        asort($people);
        asort($projects);
        $user = isset($people[(int) ($_GET['user'] ?? 0)]) ? (int) $_GET['user'] : 0;
        $project = isset($projects[(int) ($_GET['project'] ?? 0)]) ? (int) $_GET['project'] : 0;
        $lines = array_values(array_filter($all, fn($l) => (!$user || (int) $l->user_id === $user) && (!$project || ($l->project_id ? (int) $l->project_id : -1) === $project)));
        $table = TimesheetService::reportTable($lines, $columns, $group);

        if (in_array($_GET['format'] ?? '', ['xlsx', 'csv', 'pdf'], true) && !empty($_GET['log'])) {
            $this->audit("Exported daily task log {$from} to {$to}", 'timesheets');
            TableExportService::send($_GET['format'], "task_log_{$from}_{$to}", "Daily task log, {$from} to {$to}",
                ['Date', 'Employee', 'Project', 'Task', 'Details', 'Hours', 'Timesheet'],
                array_map(fn($l) => [$l->work_date, $l->employee_name, $l->project_name, $l->task_title, $l->details, round($l->minutes / 60, 2), $l->sheet_status], $lines),
                [12, 24, 24, 34, 44, 9, 12]);
        }
        if (in_array($_GET['format'] ?? '', ['xlsx', 'csv', 'pdf'], true)) {
            $h = fn(int $m) => round($m / 60, 2);
            $rows = [];
            foreach ($table['groups'] as $g) {
                foreach ($g['rows'] as $r) { $rows[] = [$g['name'], $r['name'], ...array_map($h, $r['cells']), $h($r['total'])]; }
            }
            $rows[] = ['Total', '', ...array_map($h, $table['cells']), $h($table['total'])];
            $this->audit("Exported {$period}ly timesheet report {$from} to {$to}", 'timesheets');
            TableExportService::send($_GET['format'], "timesheet_{$period}_{$from}", ucfirst($period) . "ly timesheet hours, {$from} to {$to}",
                [...($group === 'project' ? ['Project', 'Employee'] : ['Employee', 'Project']), ...array_column($columns, 'label'), 'Total hours'],
                $rows, [26, 26, ...array_fill(0, count($columns), 11), 12]);
        }
        $this->viewWithLayout('timesheets/report', 'main', [
            'title' => 'Timesheet Reports | Raptor CRM', 'active_tab' => 'timesheet_report',
            'period' => $period, 'group' => $group, 'date' => $date, 'from' => $from, 'to' => $to, 'columns' => $columns, 'table' => $table, 'lines' => $lines,
            'people' => $people, 'projects' => $projects, 'user' => $user, 'project' => $project,
            'prev' => date('Y-m-d', strtotime($from . ' -1 day')), 'next' => date('Y-m-d', strtotime($to . ' +1 day')),
        ]);
    }

    // ================= Helpers =================

    /** Projects the logged-in user can see. */
    private function projects(): array {
        return $this->visibleProjects ??= $this->model('Project')->getProjects((string) ($_SESSION['user_role'] ?? ''), (int) $_SESSION['user_id']);
    }

    /** The visible project with this name, or null when there is none or several. */
    private function projectIdFor(string $name): ?int {
        $found = array_values(array_filter($this->projects(), fn($p) => mb_strtolower(trim($p->name)) === mb_strtolower(trim($name))));
        return count($found) === 1 ? (int) $found[0]->project_id : null;
    }

    /** Link a new entry to its project, and to the task when it is one of the user's own open tasks. */
    private function linkToTask(array $entry, int $taskId = 0): array {
        $entry['project_id'] = $this->projectIdFor($entry['project']);
        if ($taskId > 0) {
            foreach ($this->ts->getUserTasks((int) $_SESSION['user_id']) as $t) {
                if ((int) $t->task_id === $taskId && $t->title === $entry['task']) {
                    $entry['task_id'] = $taskId;
                    if ($t->project_id && $t->project_name === $entry['project']) { $entry['project_id'] = (int) $t->project_id; }
                }
            }
        }
        return $entry;
    }

    private function flash(string $type, string $message, string $redirect): void {
        $_SESSION['timesheet_' . $type] = $message;
        $this->redirect($redirect);
    }
}
