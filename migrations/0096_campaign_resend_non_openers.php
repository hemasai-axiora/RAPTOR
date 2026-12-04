<?php
/**
 * Migration 0096: Additive Tables `campaign_resend_campaigns` & `campaign_resend_recipients`
 *
 * Tracks Resend-to-Non-Openers draft lineage and selected recipient reservations
 * without altering or locking active queue, recipient, or broadcast tables.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_resend_campaigns (
            resend_id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_campaign_id INTEGER NOT NULL,
            target_campaign_id INTEGER NOT NULL,
            resend_list_id INTEGER NULL,
            new_subject VARCHAR(255) NOT NULL,
            selected_count INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source_campaign_id, target_campaign_id)
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crcamp_src ON campaign_resend_campaigns (source_campaign_id)");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_resend_recipients (
            resend_recipient_id INTEGER PRIMARY KEY AUTOINCREMENT,
            source_campaign_id INTEGER NOT NULL,
            target_campaign_id INTEGER NOT NULL,
            source_recipient_id INTEGER NOT NULL,
            contact_id INTEGER NOT NULL,
            email VARCHAR(255) NOT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'reserved',
            created_by INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (source_campaign_id, target_campaign_id, source_recipient_id)
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crr2_src_recip ON campaign_resend_recipients (source_campaign_id, source_recipient_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crr2_src_email ON campaign_resend_recipients (source_campaign_id, email)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crr2_tgt ON campaign_resend_recipients (target_campaign_id)");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_resend_campaigns (
            resend_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            source_campaign_id INT NOT NULL,
            target_campaign_id INT NOT NULL,
            resend_list_id INT NULL,
            new_subject VARCHAR(255) NOT NULL,
            selected_count INT NOT NULL DEFAULT 0,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_crcamp_pair (source_campaign_id, target_campaign_id),
            INDEX idx_crcamp_src (source_campaign_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_resend_recipients (
            resend_recipient_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            source_campaign_id INT NOT NULL,
            target_campaign_id INT NOT NULL,
            source_recipient_id BIGINT NOT NULL,
            contact_id BIGINT NOT NULL,
            email VARCHAR(255) NOT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'reserved',
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_crr2_pair (source_campaign_id, target_campaign_id, source_recipient_id),
            INDEX idx_crr2_src_recip (source_campaign_id, source_recipient_id),
            INDEX idx_crr2_src_email (source_campaign_id, email),
            INDEX idx_crr2_tgt (target_campaign_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

echo "Migration 0096: Created additive campaign_resend_campaigns and campaign_resend_recipients tables.\n";
