<?php
/**
 * Hourly task check-in reminders.
 *
 * Sends an in-app notification to every employee who is checked in (attendance),
 * not yet checked out, has open assigned tasks, and hasn't sent a task update in
 * the last hour. The notification links to My Tasks; the in-app popup handles the
 * same prompt for users who have the portal open.
 *
 * Scheduled by bin/scheduler.php ('0 * * * *'). Safe to run more often: a dedupe
 * key per user per hour prevents duplicate notifications.
 *
 * Usage: php bin/cron_task_checkin_reminders.php [--dry-run]
 */

require_once dirname(__DIR__) . '/app/config/config.php';
require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/services/CheckinService.php';
require_once APPROOT . '/models/TaskCheckin.php';
require_once APPROOT . '/models/Notification.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);

$checkins = new TaskCheckin();
$notifications = new Notification();
$db = Database::getInstance()->getConnection();

$due = $checkins->usersDueForReminder();
$sent = 0;
$hourKey = date('YmdH');

foreach ($due as $u) {
    $dedupe = "task-checkin-{$u->user_id}-{$hourKey}";

    // Skip if this hour's reminder already exists (the dedupe column may not be unique-indexed everywhere).
    $chk = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :u AND dedupe_key = :k');
    $chk->execute([':u' => (int) $u->user_id, ':k' => $dedupe]);
    if ((int) $chk->fetchColumn() > 0) {
        continue;
    }

    $since = $u->last_checkin ? 'your last update at ' . date('h:i A', strtotime($u->last_checkin)) : 'you checked in at ' . date('h:i A', strtotime($u->login_at));
    $msg = "What have you worked on since {$since}? You have {$u->open_tasks} open task(s). Your update is added to your timesheet automatically.";

    if ($dryRun) {
        echo "  [DRY-RUN] would remind user #{$u->user_id} ({$u->name})\n";
        continue;
    }
    if ($notifications->addNotification((int) $u->user_id, 'Hourly Task Update', $msg, 'task_checkin',
            'index.php?route=checkins/index', 'info', 'tasks', $dedupe)) {
        $sent++;
    }
}

echo '[' . date('Y-m-d H:i:s') . "] Task check-in reminders: " . count($due) . " due, {$sent} sent.\n";
exit(0);
