<?php
/**
 * Nightly: mark absences for the last week, credit leave that is due and expire old carried-forward
 * leave, and lapse last year's unused leave. Every step is safe to repeat.  Usage: php bin/cron_attendance_daily.php
 */
require_once dirname(__DIR__) . '/app/config/config.php';
require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/models/Attendance.php';
require_once APPROOT . '/models/LeavePolicy.php';

if (!Roster::ready()) {
    echo "Migration 0109 has not run yet; nothing to do.\n";
    exit(0);
}
$marked = (new Attendance())->autoMarkAbsentRange(date('Y-m-d', strtotime('-7 days')), date('Y-m-d', strtotime('-1 day')));
$policy = new LeavePolicy();
$credited = $policy->runCredits(date('Y-m-d'));
$expired = $policy->expireCarried(date('Y-m-d'));
$lapsed = $policy->lapseUnused(date('Y-m-d'));
echo "Absent marked: {$marked}. Leave credits: {$credited}. Leave expiries: {$expired}. Year-end lapses: {$lapsed}.\n";
