<?php
/**
 * Migration 0097: Additive Tables `campaign_alerts` & `campaign_alert_settings`
 *
 * Phase 3 Item 7: Campaign Alerts & Configurable Threshold Settings.
 * Additive-only schema with zero locking ALTERs on active campaign/queue/recipient tables.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_alerts (
            alert_id INTEGER PRIMARY KEY AUTOINCREMENT,
            campaign_id INTEGER NULL,
            alert_type VARCHAR(64) NOT NULL,
            severity VARCHAR(20) NOT NULL DEFAULT 'warning',
            dedup_key VARCHAR(160) NOT NULL UNIQUE,
            title VARCHAR(180) NOT NULL,
            message TEXT NOT NULL,
            recommended_action TEXT NOT NULL,
            metrics_json TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'unread',
            occurrence_count INTEGER NOT NULL DEFAULT 1,
            first_detected_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_detected_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            read_by INTEGER NULL,
            read_at DATETIME NULL,
            resolved_by INTEGER NULL,
            resolved_at DATETIME NULL,
            resolution_note VARCHAR(255) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_ca_camp_time ON campaign_alerts (campaign_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_ca_sev_stat ON campaign_alerts (severity, status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_ca_stat_time ON campaign_alerts (status, created_at)");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_alert_settings (
            setting_id INTEGER PRIMARY KEY,
            bounce_warning_pct REAL NOT NULL DEFAULT 1.50,
            bounce_critical_pct REAL NOT NULL DEFAULT 2.00,
            complaint_warning_pct REAL NOT NULL DEFAULT 0.080,
            complaint_critical_pct REAL NOT NULL DEFAULT 0.100,
            delivery_failure_warning_pct REAL NOT NULL DEFAULT 5.00,
            delivery_failure_critical_pct REAL NOT NULL DEFAULT 10.00,
            ses_quota_warning_pct REAL NOT NULL DEFAULT 80.00,
            ses_quota_critical_pct REAL NOT NULL DEFAULT 95.00,
            min_sample_size INTEGER NOT NULL DEFAULT 20,
            notify_in_app INTEGER NOT NULL DEFAULT 1,
            notify_email_recipients TEXT NULL,
            updated_by INTEGER NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("INSERT OR IGNORE INTO campaign_alert_settings (setting_id) VALUES (1)");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_alerts (
            alert_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT NULL,
            alert_type VARCHAR(64) NOT NULL,
            severity ENUM('critical', 'warning', 'informational') NOT NULL DEFAULT 'warning',
            dedup_key VARCHAR(160) NOT NULL,
            title VARCHAR(180) NOT NULL,
            message TEXT NOT NULL,
            recommended_action TEXT NOT NULL,
            metrics_json MEDIUMTEXT NULL,
            status ENUM('unread', 'read', 'resolved') NOT NULL DEFAULT 'unread',
            occurrence_count INT NOT NULL DEFAULT 1,
            first_detected_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_detected_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            read_by INT NULL,
            read_at DATETIME NULL,
            resolved_by INT NULL,
            resolved_at DATETIME NULL,
            resolution_note VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ca_dedup (dedup_key),
            INDEX idx_ca_camp_time (campaign_id, created_at),
            INDEX idx_ca_sev_stat (severity, status),
            INDEX idx_ca_stat_time (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_alert_settings (
            setting_id TINYINT PRIMARY KEY,
            bounce_warning_pct DECIMAL(6,2) NOT NULL DEFAULT 1.50,
            bounce_critical_pct DECIMAL(6,2) NOT NULL DEFAULT 2.00,
            complaint_warning_pct DECIMAL(6,3) NOT NULL DEFAULT 0.080,
            complaint_critical_pct DECIMAL(6,3) NOT NULL DEFAULT 0.100,
            delivery_failure_warning_pct DECIMAL(6,2) NOT NULL DEFAULT 5.00,
            delivery_failure_critical_pct DECIMAL(6,2) NOT NULL DEFAULT 10.00,
            ses_quota_warning_pct DECIMAL(6,2) NOT NULL DEFAULT 80.00,
            ses_quota_critical_pct DECIMAL(6,2) NOT NULL DEFAULT 95.00,
            min_sample_size INT NOT NULL DEFAULT 20,
            notify_in_app TINYINT(1) NOT NULL DEFAULT 1,
            notify_email_recipients TEXT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("INSERT IGNORE INTO campaign_alert_settings (setting_id) VALUES (1)");
}

echo "Migration 0097: Created additive campaign_alerts and campaign_alert_settings tables.\n";
