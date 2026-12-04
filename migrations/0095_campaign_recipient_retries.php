<?php
/**
 * Migration 0095: Additive Table `campaign_recipient_retries`
 *
 * Tracks manual retry attempts per (campaign_id, recipient_id) so Phase 3 Item 3
 * enforces a strict 1-retry limit by default (requiring explicit re-confirmation for additional retries)
 * without altering or locking `campaign_email_queue` or `campaign_recipients`.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_recipient_retries (
            retry_id INTEGER PRIMARY KEY AUTOINCREMENT,
            campaign_id INTEGER NOT NULL,
            recipient_id INTEGER NOT NULL,
            retry_count INTEGER NOT NULL DEFAULT 1,
            last_retried_by INTEGER NULL,
            last_retried_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            last_failure_reason VARCHAR(255) NULL,
            UNIQUE (campaign_id, recipient_id)
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crr_camp ON campaign_recipient_retries (campaign_id)");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_recipient_retries (
            retry_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            campaign_id INT NOT NULL,
            recipient_id BIGINT NOT NULL,
            retry_count INT NOT NULL DEFAULT 1,
            last_retried_by INT NULL,
            last_retried_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            last_failure_reason VARCHAR(255) NULL,
            UNIQUE KEY uq_crr_camp_recip (campaign_id, recipient_id),
            INDEX idx_crr_camp (campaign_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

echo "Migration 0095: Created additive campaign_recipient_retries table.\n";
