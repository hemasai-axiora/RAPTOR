<?php
/**
 * Sprint 12 cron: generate daily, weekly, and monthly report summaries.
 *
 * Usage:
 *   php bin/cron_report_summaries.php
 */

require_once dirname(__DIR__) . '/app/config/config.php';
require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/models/ReportSuite.php';

$reports = new ReportSuite();
$jobs = [];

$yesterday = date('Y-m-d', strtotime('-1 day'));
$jobs[] = ['daily', $yesterday, $yesterday, 'daily_summary'];

if (date('N') === '1') {
    $jobs[] = ['weekly', date('Y-m-d', strtotime('last monday -7 days')), date('Y-m-d', strtotime('last sunday')), 'daily_summary'];
}

if (date('j') === '1') {
    $jobs[] = ['monthly', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last month')), 'monthly_summary'];
}

foreach ($jobs as [$period, $from, $to, $key]) {
    $result = $reports->run($key, ['from' => $from, 'to' => $to], null);
    $reports->saveSummary($key, $period, $from, $to, $result['rows'], null);
    echo "[OK] {$period} {$key} {$from}..{$to} saved\n";

    $recipients = $reports->digestRecipients();
    if ($period === 'monthly' && $recipients) {
        $body = $result['title'] . " ({$from} to {$to})\n\n";
        foreach ($result['rows'] as $row) {
            $body .= $row['metric'] . ': ' . $row['value'] . "\n";
        }

        foreach ($recipients as $email) {
            @mail($email, 'Raptor monthly sales summary', $body);
        }
        $reports->markEmailed($key, $period, $from, $to);
        echo "[OK] monthly digest attempted for " . count($recipients) . " recipient(s)\n";
    }
}

// Phase 3 Item 8: Flag-gated scheduled campaign reports (never triggers marketing emails or touches workers)
try {
    $db = Database::getInstance()->getConnection();
    $v3Flag = strtolower(trim((string)$db->query("SELECT setting_value FROM settings WHERE setting_key = 'analytics_v3_actions_enabled' LIMIT 1")->fetchColumn()));
    if (in_array($v3Flag, ['1', 'true', 'yes', 'on'], true)) {
        require_once APPROOT . '/services/CampaignAnalyticsV3Service.php';
        require_once APPROOT . '/services/CampaignReportService.php';
        $cRepStats = CampaignReportService::runDueScheduledReports(null, $db);
        echo sprintf(
            "[OK] campaign_scheduled_reports: checked=%d, executed=%d, skipped_dup=%d, failed=%d\n",
            (int)($cRepStats['checked'] ?? 0),
            (int)($cRepStats['executed'] ?? 0),
            (int)($cRepStats['skipped_duplicate'] ?? 0),
            (int)($cRepStats['failed'] ?? 0)
        );
    }
} catch (Throwable $e) {
    error_log('[cron_report_summaries::campaign_scheduled_reports] ' . $e->getMessage());
}
