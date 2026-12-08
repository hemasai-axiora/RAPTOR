<?php
/**
 * Migration 0100: AWS SES Webhook Deduplication & Event Audit Table + Indexes
 *
 * Additive schema changes for Phase 2 SES bounce/complaint integration:
 * 1. `ses_webhook_events` stores every verified SNS/SES webhook delivery with a unique
 *    `dedup_key` to atomically prevent duplicate processing, plus SNS MessageId,
 *    SES MessageId, FeedbackId, bounce/complaint diagnostics, correlation method,
 *    and shadow vs auto-suppression state.
 * 2. Safe index check on `ses_event_logs(provider_message_id)` for fast Message-ID correlation.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS ses_webhook_events (
            webhook_event_id INTEGER PRIMARY KEY AUTOINCREMENT,
            dedup_key TEXT NOT NULL UNIQUE,
            sns_message_id TEXT NULL,
            ses_message_id TEXT NULL,
            feedback_id TEXT NULL,
            topic_arn TEXT NULL,
            event_type TEXT NOT NULL,
            bounce_type TEXT NULL,
            bounce_subtype TEXT NULL,
            diagnostic_code TEXT NULL,
            recipient_email TEXT NULL,
            campaign_id INTEGER NULL,
            recipient_id INTEGER NULL,
            correlation_method TEXT NULL,
            processing_status TEXT NOT NULL DEFAULT 'processed',
            auto_suppressed INTEGER NOT NULL DEFAULT 0,
            error_message TEXT NULL,
            payload_json TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_swe_sns_id ON ses_webhook_events (sns_message_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_swe_ses_id ON ses_webhook_events (ses_message_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_swe_email ON ses_webhook_events (recipient_email)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_swe_camp ON ses_webhook_events (campaign_id)");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS ses_webhook_events (
            webhook_event_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            dedup_key VARCHAR(191) NOT NULL,
            sns_message_id VARCHAR(128) NULL,
            ses_message_id VARCHAR(255) NULL,
            feedback_id VARCHAR(255) NULL,
            topic_arn VARCHAR(255) NULL,
            event_type VARCHAR(50) NOT NULL,
            bounce_type VARCHAR(50) NULL,
            bounce_subtype VARCHAR(80) NULL,
            diagnostic_code TEXT NULL,
            recipient_email VARCHAR(255) NULL,
            campaign_id INT NULL,
            recipient_id BIGINT NULL,
            correlation_method VARCHAR(60) NULL,
            processing_status VARCHAR(40) NOT NULL DEFAULT 'processed',
            auto_suppressed TINYINT(1) NOT NULL DEFAULT 0,
            error_message TEXT NULL,
            payload_json MEDIUMTEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_swe_dedup_key (dedup_key),
            INDEX idx_swe_sns_id (sns_message_id),
            INDEX idx_swe_ses_id (ses_message_id),
            INDEX idx_swe_email (recipient_email),
            INDEX idx_swe_camp (campaign_id),
            INDEX idx_swe_status (processing_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Ensure ses_event_logs has an index on provider_message_id for fast webhook correlation
    try {
        $idxStmt = $db->query("SHOW INDEX FROM ses_event_logs WHERE Column_name = 'provider_message_id'");
        if (!$idxStmt || !$idxStmt->fetch()) {
            $db->exec("ALTER TABLE ses_event_logs ADD INDEX idx_sel_provider_message_id (provider_message_id)");
        }
    } catch (Throwable $e) {
        // Non-fatal if table absent or index already present
    }
}

echo "Migration 0100: Ensured ses_webhook_events deduplication table and correlation indexes.\n";
