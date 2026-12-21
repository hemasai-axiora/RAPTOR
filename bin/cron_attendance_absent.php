<?php
/**
 * Daily cron: automatically mark active employees (except admin/ceo) who did not
 * log in on the target date as `absent` (skipping holidays and approved leaves).
 *
 * Usage:
 *   php bin/cron_attendance_absent.php            # marks today's non-logins (run end of day)
 *   php bin/cron_attendance_absent.php 2026-12-20 # marks a specific YYYY-MM-DD
 */
require_once dirname(__DIR__) . '/app/config/config.php';
require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/models/Attendance.php';

$date = (!empty($argv[1]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $argv[1]))
    ? $argv[1]
    : date('Y-m-d');

$att = new Attendance();
$marked = $att->autoMarkAbsent($date);
echo "[{$date}] Auto-marked {$marked} employee(s) as absent (no login).\n";
