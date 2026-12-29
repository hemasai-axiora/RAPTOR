<?php
/**
 * Raptor CRM - Post recurring expenses that are due.
 * Every scheduled date is posted once, however often this runs; missed days are caught up on the next run.
 * Scheduled daily by bin/scheduler.php.
 */

if (PHP_SAPI !== 'cli') { exit; }

require_once dirname(__DIR__) . '/app/config/config.php';
spl_autoload_register(function ($class) {
    foreach (['/core/', '/models/', '/services/'] as $dir) {
        if (is_file(APPROOT . $dir . $class . '.php')) { require_once APPROOT . $dir . $class . '.php'; return; }
    }
});

echo '[recurring_expenses] posted=' . (new Expense())->postDue(date('Y-m-d')) . ' at=' . date('c') . "\n";
