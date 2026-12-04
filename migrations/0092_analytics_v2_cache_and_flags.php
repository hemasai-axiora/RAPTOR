<?php
/**
 * Migration 0092: Analytics V2 Read Cache & Feature Flag Defaults (Strictly Additive)
 *
 * SAFETY:
 * - Creates a standalone `analytics_cache` table for short (30-60s) aggregate caching and 1h DNS caching.
 * - Seeds `analytics_v2_enabled` (default '0' = OFF) and `auto_suppress_bounces_complaints` (default '0' = OFF) in `settings`.
 * - Performs ZERO ALTER/UPDATE operations on `campaign_email_queue`, `campaign_recipients`, `campaign_email_events`,
 *   or `campaigns_broadcast` so any active sending campaign runs without lock contention or interruption.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS analytics_cache (
            cache_key VARCHAR(120) PRIMARY KEY,
            payload_json TEXT NOT NULL,
            expires_at DATETIME NOT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_analytics_cache_exp ON analytics_cache (expires_at)");

    $db->exec("INSERT OR IGNORE INTO settings (setting_key, setting_value) VALUES ('analytics_v2_enabled', '0')");
    $db->exec("INSERT OR IGNORE INTO settings (setting_key, setting_value) VALUES ('auto_suppress_bounces_complaints', '0')");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS analytics_cache (
            cache_key VARCHAR(120) NOT NULL PRIMARY KEY,
            payload_json MEDIUMTEXT NOT NULL,
            expires_at DATETIME NOT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_analytics_cache_exp (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('analytics_v2_enabled', '0')");
    $db->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('auto_suppress_bounces_complaints', '0')");
}

echo "Migration 0092: Added analytics_cache table and default-OFF analytics_v2_enabled feature flag.\n";
