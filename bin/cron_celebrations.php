<?php
/**
 * Day-before notifications for birthdays and company holidays, to every active user.
 * Runs hourly through the working day so a missed run is caught up; nobody is notified twice.
 * Usage: php bin/cron_celebrations.php
 */
require_once dirname(__DIR__) . '/app/config/config.php';
require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/models/Celebration.php';

echo 'Celebration notifications sent: ' . (new Celebration())->notifyTomorrow(date('Y-m-d')) . ".\n";
