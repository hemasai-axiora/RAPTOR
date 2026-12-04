<?php
/**
 * Migration 0099: Unlock Analytics V2 & Analytics V3 Actions Feature Flags
 *
 * Explicitly enables `analytics_v2_enabled` and `analytics_v3_actions_enabled`
 * for production release after Phase 1-3 QA and MySQL 8.0 validation.
 * Keeps `auto_suppress_bounces_complaints` unchanged ('0' = OFF).
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('analytics_v2_enabled', '1')");
    $db->exec("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('analytics_v3_actions_enabled', '1')");
} else {
    $db->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('analytics_v2_enabled', '1')
               ON DUPLICATE KEY UPDATE setting_value = '1'");
    $db->exec("INSERT INTO settings (setting_key, setting_value) VALUES ('analytics_v3_actions_enabled', '1')
               ON DUPLICATE KEY UPDATE setting_value = '1'");
}

echo "Migration 0099: Enabled analytics_v2_enabled = '1' and analytics_v3_actions_enabled = '1'.\n";
