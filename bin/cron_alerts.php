<?php
/**
 * Sprint 13 cron: evaluate enabled alert rules and create notifications.
 *
 * Usage:
 *   php bin/cron_alerts.php
 */

require_once dirname(__DIR__) . '/app/config/config.php';
require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/models/AlertRule.php';

$db = Database::getInstance()->getConnection();
$enabled = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'alerts.cron_enabled'")->fetchColumn();
if ($enabled !== false && (string) $enabled !== '1') {
    echo "[SKIP] alerts.cron_enabled is off\n";
    exit(0);
}

$alerts = new AlertRule();
$results = $alerts->runEnabledRules();

foreach ($results as $rule => $created) {
    echo "[OK] {$rule}: {$created} notification(s)\n";
}

// Phase 3 Item 7: Lightweight campaign alerts evaluator (strictly gated by analytics_v3_actions_enabled = 1)
try {
    $v3Flag = strtolower(trim((string)$db->query("SELECT setting_value FROM settings WHERE setting_key = 'analytics_v3_actions_enabled' LIMIT 1")->fetchColumn()));
    if (in_array($v3Flag, ['1', 'true', 'yes', 'on'], true)) {
        require_once APPROOT . '/services/EmailRouterService.php';
        require_once APPROOT . '/services/CampaignAnalyticsV3Service.php';
        require_once APPROOT . '/services/CampaignAlertService.php';
        $cAlertStats = CampaignAlertService::evaluateAllAlerts(null, null, $db);
        echo sprintf(
            "[OK] campaign_alerts: evaluated=%d, created=%d, deduped=%d, dashboard_notifs=%d\n",
            (int)($cAlertStats['evaluated_campaigns'] ?? 0),
            (int)($cAlertStats['created'] ?? 0),
            (int)($cAlertStats['deduped'] ?? 0),
            (int)($cAlertStats['notifications_sent'] ?? 0)
        );
    }
} catch (Throwable $e) {
    error_log('[cron_alerts::campaign_alerts] ' . $e->getMessage());
}
