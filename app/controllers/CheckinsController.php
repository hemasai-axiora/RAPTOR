<?php
/**
 * CheckinsController — hourly task status updates.
 *
 *   checkins/index   My Tasks: open assigned tasks with an update form + recent updates
 *   checkins/due     GET JSON  is an hourly prompt due? (polled by the layout popup)
 *   checkins/submit  POST      record an update → task progress + automatic timesheet entry
 *   checkins/snooze  POST JSON hide the prompt for 15 minutes
 *
 * Each update is written into the employee's weekly timesheet (one line per task per day,
 * later updates add to that line). If the week's timesheet is already submitted/approved,
 * the update is still saved on the task but not added to the timesheet.
 */

if (!class_exists('CheckinService')) {
    require_once APPROOT . '/services/CheckinService.php';
}
if (!class_exists('TimesheetService')) {
    require_once APPROOT . '/services/TimesheetService.php';
}

class CheckinsController extends Controller {
    private $checkins;
    private $timesheets;
    private $notificationModel;

    private const SNOOZE_MINUTES = 15;

    public function __construct() {
        $this->requireAuth();
        $this->checkins = $this->model('TaskCheckin');
        $this->timesheets = $this->model('Timesheet');
        $this->notificationModel = $this->model('Notification');
    }

    private function uid(): int { return (int) $_SESSION['user_id']; }

    /** My Tasks page. */
    public function index() {
        $uid = $this->uid();
        $att = $this->checkins->getTodayAttendance($uid);
        $last = $this->checkins->lastCheckinToday($uid);
        $now = date('Y-m-d H:i:s');
        [$weekStart] = TimesheetService::weekBounds(date('Y-m-d'));

        $data = [
            'title'        => 'My Tasks & Hourly Updates | Raptor CRM',
            'active_tab'   => 'checkins',
            'tasks'        => $this->checkins->getOpenTasksForUser($uid),
            'recent'       => $this->checkins->getCheckinsForUser($uid, date('Y-m-d', strtotime('-6 days')), date('Y-m-d')),
            'suggested'    => CheckinService::suggestedMinutes($att->login_at ?? null, $last, $now),
            'last_checkin' => $last,
            'checked_in'   => $att && $att->login_at && !$att->logout_at,
            'week_start'   => $weekStart,
        ];
        $this->viewWithLayout('checkins/index', 'main', $data);
    }

    /** JSON: whether the hourly prompt should be shown now. */
    public function due() {
        $this->requireAuthApi();
        $uid = $this->uid();
        $att = $this->checkins->getTodayAttendance($uid);
        $tasks = $this->checkins->getOpenTasksForUser($uid);
        $last = $this->checkins->lastCheckinToday($uid);
        $now = date('Y-m-d H:i:s');
        $snooze = $_SESSION['checkin_snooze_until'] ?? null;

        $due = CheckinService::isDue($att->login_at ?? null, $att->logout_at ?? null, $last, count($tasks), $now, $snooze);
        $this->jsonOk([
            'due'               => $due,
            'suggested_minutes' => CheckinService::suggestedMinutes($att->login_at ?? null, $last, $now),
            'last_checkin'      => $last,
            'tasks'             => $due ? array_map(fn($t) => [
                'task_id'  => (int) $t->task_id,
                'title'    => $t->title,
                'project'  => $t->project_name ?? 'General',
                'progress' => (int) $t->progress_percent,
            ], $tasks) : [],
        ]);
    }

    /** POST JSON: suppress the prompt for a short while. */
    public function snooze() {
        $this->requireAuthApi();
        $_SESSION['checkin_snooze_until'] = date('Y-m-d H:i:s', time() + self::SNOOZE_MINUTES * 60);
        $this->jsonOk(['until' => $_SESSION['checkin_snooze_until']], 'Reminder snoozed for ' . self::SNOOZE_MINUTES . ' minutes.');
    }

    /** POST: record a status update (from the popup via AJAX, or the My Tasks page form). */
    public function submit() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=checkins/index');
            return;
        }
        $uid = $this->uid();
        $task = $this->checkins->getTask((int) ($_POST['task_id'] ?? 0));
        $minutes = TimesheetService::parseDuration((string) ($_POST['duration'] ?? ''));
        $progressRaw = $_POST['progress'] ?? '';
        $progress = is_numeric($progressRaw) ? (int) $progressRaw : null;
        $workStatus = (string) ($_POST['work_status'] ?? 'in_progress');
        $note = mb_substr(trim(strip_tags((string) ($_POST['note'] ?? ''))), 0, 2000);

        $error = !$task ? 'Task not found.' : CheckinService::validateCheckin([
            'task_owner_id' => (int) $task->assigned_to_user_id,
            'user_id'       => $uid,
            'task_status'   => $task->status,
            'work_status'   => $workStatus,
            'progress'      => $progress,
            'minutes'       => $minutes,
            'note'          => $note,
        ]);
        if ($error !== null) {
            $this->respond(false, $error);
            return;
        }

        $state = CheckinService::taskStateAfter($workStatus, $progress);
        $checkinId = $this->checkins->record([
            'task_id'     => (int) $task->task_id,
            'project_id'  => $task->project_id,
            'user_id'     => $uid,
            'work_status' => $workStatus,
            'progress'    => $state['progress'],
            'minutes'     => $minutes,
            'note'        => $note,
            'source'      => ($_POST['source'] ?? '') === 'prompt' ? 'prompt' : 'manual',
        ]);
        if (!$checkinId) {
            $this->respond(false, 'Could not save your update. Please try again.');
            return;
        }
        $this->checkins->applyToTask((int) $task->task_id, $state['status'], $state['progress'], $minutes);
        unset($_SESSION['checkin_snooze_until']);

        $tsNote = $this->writeToTimesheet($uid, $task, $minutes, $note, $checkinId);
        $this->notifyManager($task, $workStatus, $note, (int) $state['progress']);

        $this->audit("Hourly update on task #{$task->task_id}: {$workStatus}, {$state['progress']}%, {$minutes} min", 'task_checkins', $checkinId);
        $this->respond(true, 'Update saved. ' . $tsNote);
    }

    // ================= Helpers =================

    /** Add the update to this week's timesheet. Returns a short message for the user. */
    private function writeToTimesheet(int $uid, $task, int $minutes, string $note, int $checkinId): string {
        $today = date('Y-m-d');
        [$weekStart] = TimesheetService::weekBounds($today);
        $sheet = $this->timesheets->getOrCreateSheet($uid, $weekStart);
        if (!$sheet) {
            return 'It could not be added to your timesheet.';
        }
        if (!TimesheetService::isEditable($sheet->status)) {
            return 'This week\'s timesheet is already ' . $sheet->status . ', so it was not added there.';
        }
        $project = $task->project_name ?: 'General';
        $already = $this->timesheets->minutesOnDate((int) $sheet->timesheet_id, $today);
        $err = TimesheetService::validateEntry(
            ['work_date' => $today, 'project' => $project, 'task' => $task->title, 'minutes' => $minutes],
            $weekStart, $already, $today
        );
        if ($err !== null) {
            return 'Not added to your timesheet: ' . $err;
        }
        $entryId = $this->timesheets->addOrMergeAutoEntry((int) $sheet->timesheet_id, $today, (int) $task->task_id, $project, $task->title, $minutes, $note,
            $task->project_id ? (int) $task->project_id : null);
        if ($entryId) {
            $this->checkins->linkTimesheetEntry($checkinId, $entryId);
            return TimesheetService::formatMinutes($minutes) . ' added to your timesheet.';
        }
        return 'It could not be added to your timesheet.';
    }

    /** Notify the project manager, task creator, and active admins on hourly task/project status updates. */
    private function notifyManager($task, string $workStatus, string $note, int $progress = 0): void {
        $targets = [];
        $mgrOrCreator = (int) ($task->manager_user_id ?: $task->created_by_user_id);
        if ($mgrOrCreator > 0) {
            $targets[] = $mgrOrCreator;
        }
        foreach ($this->checkins->getActiveAdminIds() as $adminId) {
            if ($adminId > 0) {
                $targets[] = $adminId;
            }
        }
        $targets = array_values(array_filter(array_unique($targets), fn($id) => $id !== $this->uid()));
        if (!$targets) {
            return;
        }

        $who = $_SESSION['user_name'] ?? 'An employee';
        $proj = !empty($task->project_name) ? $task->project_name : 'General';
        $where = 'index.php?route=board/index&task=' . (int) $task->task_id;
        $snippet = mb_substr($note, 0, 120);

        if ($workStatus === 'blocked') {
            $title = 'Task Blocked — ' . $proj;
            $msg = "{$who} is blocked on \"{$task->title}\" ({$progress}%): {$snippet}";
            $level = 'warning';
        } elseif ($workStatus === 'completed') {
            $title = 'Task Completed — ' . $proj;
            $msg = "{$who} marked \"{$task->title}\" as completed (100%) and ready for review.";
            $level = 'success';
        } else {
            $title = 'Hourly Status Update — ' . $proj;
            $msg = "{$who} updated \"{$task->title}\" to {$progress}% (In Progress): {$snippet}";
            $level = 'info';
        }

        foreach ($targets as $target) {
            $this->notificationModel->addNotification($target, $title, $msg, 'task', $where, $level, 'tasks');
        }
    }

    private function respond(bool $ok, string $message): void {
        if ($this->isAjax()) {
            $ok ? $this->jsonOk(null, $message) : $this->jsonError($message, 422);
            return;
        }
        $_SESSION['checkin_' . ($ok ? 'success' : 'error')] = $message;
        $this->redirect('index.php?route=checkins/index');
    }
}
