<?php
/**
 * Migration 0093: Campaign Audit Log Table & Analytics V3 Actions Feature Flag (Additive Only)
 *
 * - Creates standalone `campaign_audit_log` table for V3 action governance
 *   (started, paused, resumed, cancelled, edited, retried, resent, list_saved, duplicated, suppression_added, setting_changed).
 * - Seeds `analytics_v3_actions_enabled = '0'` (default OFF) in `settings`.
 * - Preserves existing `campaign_audit_logs` and performs ZERO locking ALTERs on active queue/recipient/campaign tables.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_audit_log (
            audit_id INTEGER PRIMARY KEY AUTOINCREMENT,
            campaign_id INTEGER NULL,
            user_id INTEGER NULL,
            action VARCHAR(64) NOT NULL,
            entity_type VARCHAR(50) NOT NULL DEFAULT 'campaign',
            entity_id INTEGER NULL,
            affected_count INTEGER NOT NULL DEFAULT 0,
            details_json TEXT NULL,
            ip_address VARCHAR(45) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cal3_camp_time ON campaign_audit_log (campaign_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cal3_user_time ON campaign_audit_log (user_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cal3_action_time ON campaign_audit_log (action, created_at)");
    $db->exec("INSERT OR IGNORE INTO settings (setting_key, setting_value) VALUES ('analytics_v3_actions_enabled', '0')");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_audit_log (
            audit_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT NULL,
            user_id INT NULL,
            action VARCHAR(64) NOT NULL,
            entity_type VARCHAR(50) NOT NULL DEFAULT 'campaign',
            entity_id BIGINT NULL,
            affected_count INT NOT NULL DEFAULT 0,
            details_json MEDIUMTEXT NULL,
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cal3_camp_time (campaign_id, created_at),
            INDEX idx_cal3_user_time (user_id, created_at),
            INDEX idx_cal3_action_time (action, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $db->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('analytics_v3_actions_enabled', '0')");
}

echo "Migration 0093: Created campaign_audit_log table and default-OFF analytics_v3_actions_enabled flag.\n";
