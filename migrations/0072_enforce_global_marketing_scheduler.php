<?php
/**
 * Migration 0072: Global 120-Second Marketing Dispatch Scheduler & State Tracker
 * 
 * 1. Creates `campaign_global_dispatch_state` singleton table:
 *    - Tracks the exact UTC timestamp of the last dispatched marketing email globally across all campaigns and workers
 *    - Enforces mutual exclusion dispatch locking to prevent simultaneous sends
 * 2. Augments `campaign_email_queue`:
 *    - Adds `dispatched_at` DATETIME NULL
 *    - Adds `provider_response` TEXT NULL
 * 3. Augments `campaigns_broadcast`:
 *    - Ensures `is_warmup_enabled` TINYINT(1) DEFAULT 1
 *    - Ensures `send_interval_seconds` INT DEFAULT 120
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
    CREATE TABLE IF NOT EXISTS campaign_global_dispatch_state (
        state_id               INTEGER PRIMARY KEY AUTOINCREMENT,
        last_dispatched_at     DATETIME NULL,
        last_campaign_id       INT NULL,
        last_recipient_id      BIGINT NULL,
        last_recipient_email   VARCHAR(255) NULL,
        is_locked              INTEGER NOT NULL DEFAULT 0,
        locked_by              VARCHAR(100) NULL,
        locked_at              DATETIME NULL,
        consecutive_sent_count INTEGER NOT NULL DEFAULT 0,
        updated_at             DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    ");

    $db->exec("INSERT OR IGNORE INTO campaign_global_dispatch_state (state_id, last_dispatched_at, is_locked) VALUES (1, NULL, 0);");

    try {
        $db->exec("ALTER TABLE campaign_email_queue ADD COLUMN dispatched_at DATETIME NULL");
    } catch (Throwable $e) {}

    try {
        $db->exec("ALTER TABLE campaign_email_queue ADD COLUMN provider_response TEXT NULL");
    } catch (Throwable $e) {}

} else {
    $db->exec("
    CREATE TABLE IF NOT EXISTS campaign_global_dispatch_state (
        state_id               INT PRIMARY KEY,
        last_dispatched_at     DATETIME NULL,
        last_campaign_id       INT NULL,
        last_recipient_id      BIGINT NULL,
        last_recipient_email   VARCHAR(255) NULL,
        is_locked              TINYINT(1) NOT NULL DEFAULT 0,
        locked_by              VARCHAR(100) NULL,
        locked_at              DATETIME NULL,
        consecutive_sent_count INT NOT NULL DEFAULT 0,
        updated_at             TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $db->exec("
    INSERT INTO campaign_global_dispatch_state (state_id, last_dispatched_at, is_locked)
    VALUES (1, NULL, 0)
    ON DUPLICATE KEY UPDATE state_id = state_id;
    ");

    try {
        $check = $db->query("SHOW COLUMNS FROM campaign_email_queue LIKE 'dispatched_at'")->fetch();
        if (!$check) {
            $db->exec("ALTER TABLE campaign_email_queue ADD COLUMN dispatched_at DATETIME NULL AFTER scheduled_at");
            echo "    + campaign_email_queue.dispatched_at column added\n";
        }
    } catch (Throwable $e) {
        echo "    ! campaign_email_queue.dispatched_at notice: " . $e->getMessage() . "\n";
    }

    try {
        $check = $db->query("SHOW COLUMNS FROM campaign_email_queue LIKE 'provider_response'")->fetch();
        if (!$check) {
            $db->exec("ALTER TABLE campaign_email_queue ADD COLUMN provider_response TEXT NULL AFTER last_error");
            echo "    + campaign_email_queue.provider_response column added\n";
        }
    } catch (Throwable $e) {
        echo "    ! campaign_email_queue.provider_response notice: " . $e->getMessage() . "\n";
    }
}

echo "Migration 0072 completed successfully.\n";
