<?php
/**
 * Raptor CRM - Deadline notifications for tasks, project milestones and project end dates.
 * Each person is told once when a deadline is close and once when it was missed, so running it often is safe.
 * Scheduled hourly by bin/scheduler.php.
 */

if (PHP_SAPI !== 'cli') { exit; }

require_once dirname(__DIR__) . '/app/config/config.php';
spl_autoload_register(function ($class) {
    foreach (['/core/', '/models/', '/services/'] as $dir) {
        if (is_file(APPROOT . $dir . $class . '.php')) { require_once APPROOT . $dir . $class . '.php'; return; }
    }
});

echo '[project_deadlines] sent=' . (new ProjectDeadline())->notify(date('Y-m-d H:i:s')) . ' at=' . date('c') . "\n";
