<?php
/**
 * Migration 0094: Additive Table `campaign_recipient_cancellations`
 *
 * Allows Cancel to mark unsent recipients as cancelled without altering or locking
 * `campaign_recipients` or modifying its existing ENUM schema, and without deleting rows.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_recipient_cancellations (
            recipient_id INTEGER PRIMARY KEY,
            campaign_id INTEGER NOT NULL,
            cancelled_by INTEGER NULL,
            cancelled_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crc_camp ON campaign_recipient_cancellations (campaign_id)");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_recipient_cancellations (
            recipient_id BIGINT NOT NULL PRIMARY KEY,
            campaign_id INT NOT NULL,
            cancelled_by INT NULL,
            cancelled_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_crc_camp (campaign_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

echo "Migration 0094: Created additive campaign_recipient_cancellations table.\n";
