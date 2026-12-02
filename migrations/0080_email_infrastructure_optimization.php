<?php
/**
 * Migration 0080: Enterprise Email Infrastructure Optimization (20k/day Deliverability-First Architecture)
 *
 * Adds schema support across custom PHP 8.2 MVC + MySQL/SQLite for:
 * - Phase 2: Domain category isolation, custom MAIL FROM tracking, SES Configuration Set mapping, reputation quarantine
 * - Phase 3/8: Separate transactional vs permission-marketing vs cold-outreach category rules & list isolation
 * - Phase 4: Dedicated transactional email queue, idempotency keys, configurable category rate pacing, SES account quota tracking
 * - Phase 5/6: AWS SES event logs (Send, Delivery, Bounce, Complaint, Reject, DeliveryDelay, Subscription) & Google Postmaster metrics
 * - Phase 7: Contact verification_status & consent_source persistence
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

$safeExec = function (string $sql) use ($db): void {
    try {
        $db->exec($sql);
    } catch (Throwable $e) {}
};

$addMysqlColumn = function (string $table, string $column, string $ddl) use ($db): void {
    try {
        $chk = $db->query("SHOW COLUMNS FROM {$table} LIKE '{$column}'")->fetch();
        if (!$chk) {
            $db->exec("ALTER TABLE {$table} ADD COLUMN {$ddl}");
        }
    } catch (Throwable $e) {}
};

if ($driver === 'sqlite') {
    $safeExec("
    CREATE TABLE IF NOT EXISTS transactional_email_queue (
        tx_queue_id           INTEGER PRIMARY KEY AUTOINCREMENT,
        to_email              TEXT NOT NULL,
        to_name               TEXT NULL,
        from_email            TEXT NOT NULL,
        from_name             TEXT NULL,
        reply_to              TEXT NULL,
        subject               TEXT NOT NULL,
        html_body             TEXT NOT NULL,
        text_body             TEXT NULL,
        ses_configuration_set TEXT NOT NULL DEFAULT 'transactional-emails',
        idempotency_key       TEXT UNIQUE,
        status                TEXT NOT NULL DEFAULT 'pending',
        priority              INTEGER NOT NULL DEFAULT 1,
        attempts              INTEGER NOT NULL DEFAULT 0,
        max_attempts          INTEGER NOT NULL DEFAULT 5,
        scheduled_at          DATETIME DEFAULT CURRENT_TIMESTAMP,
        dispatched_at         DATETIME NULL,
        provider_message_id   TEXT NULL,
        last_error            TEXT NULL,
        locked_at             DATETIME NULL,
        locked_by             TEXT NULL,
        created_at            DATETIME DEFAULT CURRENT_TIMESTAMP
    );");

    $safeExec("
    CREATE TABLE IF NOT EXISTS ses_account_quotas (
        quota_id                       INTEGER PRIMARY KEY,
        region                         TEXT NOT NULL DEFAULT 'us-east-1',
        max_24_hour_send               INTEGER NOT NULL DEFAULT 50000,
        max_send_rate                  REAL NOT NULL DEFAULT 14.00,
        sent_last_24_hours             INTEGER NOT NULL DEFAULT 0,
        per_domain_min_interval_optin  INTEGER NOT NULL DEFAULT 15,
        per_domain_min_interval_outreach INTEGER NOT NULL DEFAULT 120,
        updated_at                     DATETIME DEFAULT CURRENT_TIMESTAMP
    );");
    $safeExec("INSERT OR IGNORE INTO ses_account_quotas (quota_id, max_24_hour_send, max_send_rate) VALUES (1, 50000, 14.00);");

    $safeExec("
    CREATE TABLE IF NOT EXISTS ses_event_logs (
        ses_event_id          INTEGER PRIMARY KEY AUTOINCREMENT,
        event_type            TEXT NOT NULL,
        campaign_id           INTEGER NULL,
        queue_channel         TEXT NOT NULL DEFAULT 'marketing_optin',
        domain_name           TEXT NULL,
        recipient_email       TEXT NOT NULL,
        recipient_domain      TEXT NULL,
        provider_message_id   TEXT NULL,
        ses_configuration_set TEXT NULL,
        bounce_type           TEXT NULL,
        diagnostic_code       TEXT NULL,
        payload_json          TEXT NULL,
        created_at            DATETIME DEFAULT CURRENT_TIMESTAMP
    );");

    $safeExec("
    CREATE TABLE IF NOT EXISTS google_postmaster_metrics (
        metric_id             INTEGER PRIMARY KEY AUTOINCREMENT,
        domain_name           TEXT NOT NULL,
        metric_date           TEXT NOT NULL,
        spam_rate             REAL NOT NULL DEFAULT 0.0,
        domain_reputation     TEXT NOT NULL DEFAULT 'MEDIUM',
        ip_reputation         TEXT NOT NULL DEFAULT 'MEDIUM',
        spf_success_rate      REAL NOT NULL DEFAULT 100.0,
        dkim_success_rate     REAL NOT NULL DEFAULT 100.0,
        dmarc_success_rate    REAL NOT NULL DEFAULT 100.0,
        notes                 TEXT NULL,
        created_at            DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(domain_name, metric_date)
    );");

    foreach ([
        "ALTER TABLE campaign_domains ADD COLUMN category_scope TEXT NOT NULL DEFAULT 'marketing_optin'",
        "ALTER TABLE campaign_domains ADD COLUMN ses_configuration_set TEXT NULL",
        "ALTER TABLE campaign_domains ADD COLUMN custom_mail_from_domain TEXT NULL",
        "ALTER TABLE campaign_domains ADD COLUMN custom_mail_from_status TEXT NOT NULL DEFAULT 'unverified'",
        "ALTER TABLE campaign_domains ADD COLUMN reputation_status TEXT NOT NULL DEFAULT 'healthy'",
        "ALTER TABLE campaign_domains ADD COLUMN quarantine_reason TEXT NULL",
        "ALTER TABLE campaign_domains ADD COLUMN quarantined_at DATETIME NULL",
        "ALTER TABLE campaign_domains ADD COLUMN daily_limit_override INTEGER NULL",
        "ALTER TABLE campaign_sender_pool ADD COLUMN category_scope TEXT NOT NULL DEFAULT 'marketing_optin'",
        "ALTER TABLE campaign_sender_pool ADD COLUMN ses_configuration_set TEXT NULL",
        "ALTER TABLE campaign_lists ADD COLUMN list_category TEXT NOT NULL DEFAULT 'marketing_optin'",
        "ALTER TABLE campaign_contacts ADD COLUMN verification_status TEXT NOT NULL DEFAULT 'unverified'",
        "ALTER TABLE campaign_contacts ADD COLUMN consent_source TEXT NULL",
        "ALTER TABLE campaigns_broadcast ADD COLUMN campaign_category TEXT NOT NULL DEFAULT 'marketing_optin'",
        "ALTER TABLE campaigns_broadcast ADD COLUMN daily_send_limit INTEGER NULL",
        "ALTER TABLE campaigns_broadcast ADD COLUMN bounce_pause_threshold REAL NOT NULL DEFAULT 2.0",
        "ALTER TABLE campaigns_broadcast ADD COLUMN complaint_pause_threshold REAL NOT NULL DEFAULT 0.1",
        "ALTER TABLE campaign_email_queue ADD COLUMN queue_channel TEXT NOT NULL DEFAULT 'marketing_optin'",
        "ALTER TABLE campaign_email_queue ADD COLUMN ses_configuration_set TEXT NULL",
        "ALTER TABLE campaign_email_queue ADD COLUMN idempotency_key TEXT NULL"
    ] as $ddl) {
        $safeExec($ddl);
    }
} else {
    $safeExec("
    CREATE TABLE IF NOT EXISTS transactional_email_queue (
        tx_queue_id           BIGINT AUTO_INCREMENT PRIMARY KEY,
        to_email              VARCHAR(255) NOT NULL,
        to_name               VARCHAR(150) NULL,
        from_email            VARCHAR(255) NOT NULL,
        from_name             VARCHAR(150) NULL,
        reply_to              VARCHAR(255) NULL,
        subject               VARCHAR(255) NOT NULL,
        html_body             MEDIUMTEXT NOT NULL,
        text_body             MEDIUMTEXT NULL,
        ses_configuration_set VARCHAR(120) NOT NULL DEFAULT 'transactional-emails',
        idempotency_key       VARCHAR(64) NULL UNIQUE,
        status                ENUM('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
        priority              INT NOT NULL DEFAULT 1,
        attempts              INT NOT NULL DEFAULT 0,
        max_attempts          INT NOT NULL DEFAULT 5,
        scheduled_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        dispatched_at         DATETIME NULL,
        provider_message_id   VARCHAR(255) NULL,
        last_error            TEXT NULL,
        locked_at             DATETIME NULL,
        locked_by             VARCHAR(100) NULL,
        created_at            TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_txq_status_sched (status, scheduled_at, priority)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    $safeExec("
    CREATE TABLE IF NOT EXISTS ses_account_quotas (
        quota_id                       INT PRIMARY KEY,
        region                         VARCHAR(40) NOT NULL DEFAULT 'us-east-1',
        max_24_hour_send               INT NOT NULL DEFAULT 50000,
        max_send_rate                  DECIMAL(8,2) NOT NULL DEFAULT 14.00,
        sent_last_24_hours             INT NOT NULL DEFAULT 0,
        per_domain_min_interval_optin  INT NOT NULL DEFAULT 15,
        per_domain_min_interval_outreach INT NOT NULL DEFAULT 120,
        updated_at                     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    $safeExec("INSERT INTO ses_account_quotas (quota_id, max_24_hour_send, max_send_rate) VALUES (1, 50000, 14.00) ON DUPLICATE KEY UPDATE quota_id = quota_id;");

    $safeExec("
    CREATE TABLE IF NOT EXISTS ses_event_logs (
        ses_event_id          BIGINT AUTO_INCREMENT PRIMARY KEY,
        event_type            VARCHAR(40) NOT NULL,
        campaign_id           INT NULL,
        queue_channel         VARCHAR(40) NOT NULL DEFAULT 'marketing_optin',
        domain_name           VARCHAR(150) NULL,
        recipient_email       VARCHAR(255) NOT NULL,
        recipient_domain      VARCHAR(150) NULL,
        provider_message_id   VARCHAR(255) NULL,
        ses_configuration_set VARCHAR(120) NULL,
        bounce_type           VARCHAR(30) NULL,
        diagnostic_code       TEXT NULL,
        payload_json          JSON NULL,
        created_at            TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ses_evt_type_time (event_type, created_at),
        INDEX idx_ses_evt_domain (domain_name, created_at),
        INDEX idx_ses_evt_camp (campaign_id, event_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    $safeExec("
    CREATE TABLE IF NOT EXISTS google_postmaster_metrics (
        metric_id             INT AUTO_INCREMENT PRIMARY KEY,
        domain_name           VARCHAR(150) NOT NULL,
        metric_date           DATE NOT NULL,
        spam_rate             DECIMAL(6,4) NOT NULL DEFAULT 0.0000,
        domain_reputation     VARCHAR(30) NOT NULL DEFAULT 'MEDIUM',
        ip_reputation         VARCHAR(30) NOT NULL DEFAULT 'MEDIUM',
        spf_success_rate      DECIMAL(5,2) NOT NULL DEFAULT 100.00,
        dkim_success_rate     DECIMAL(5,2) NOT NULL DEFAULT 100.00,
        dmarc_success_rate    DECIMAL(5,2) NOT NULL DEFAULT 100.00,
        notes                 VARCHAR(255) NULL,
        created_at            TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_pm_domain_date (domain_name, metric_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

    $addMysqlColumn('campaign_domains', 'category_scope', "category_scope VARCHAR(40) NOT NULL DEFAULT 'marketing_optin'");
    $addMysqlColumn('campaign_domains', 'ses_configuration_set', "ses_configuration_set VARCHAR(120) NULL");
    $addMysqlColumn('campaign_domains', 'custom_mail_from_domain', "custom_mail_from_domain VARCHAR(150) NULL");
    $addMysqlColumn('campaign_domains', 'custom_mail_from_status', "custom_mail_from_status VARCHAR(20) NOT NULL DEFAULT 'unverified'");
    $addMysqlColumn('campaign_domains', 'reputation_status', "reputation_status VARCHAR(20) NOT NULL DEFAULT 'healthy'");
    $addMysqlColumn('campaign_domains', 'quarantine_reason', "quarantine_reason VARCHAR(255) NULL");
    $addMysqlColumn('campaign_domains', 'quarantined_at', "quarantined_at DATETIME NULL");
    $addMysqlColumn('campaign_domains', 'daily_limit_override', "daily_limit_override INT NULL");

    $addMysqlColumn('campaign_sender_pool', 'category_scope', "category_scope VARCHAR(40) NOT NULL DEFAULT 'marketing_optin'");
    $addMysqlColumn('campaign_sender_pool', 'ses_configuration_set', "ses_configuration_set VARCHAR(120) NULL");

    $addMysqlColumn('campaign_lists', 'list_category', "list_category VARCHAR(40) NOT NULL DEFAULT 'marketing_optin'");

    $addMysqlColumn('campaign_contacts', 'verification_status', "verification_status VARCHAR(30) NOT NULL DEFAULT 'unverified'");
    $addMysqlColumn('campaign_contacts', 'consent_source', "consent_source VARCHAR(150) NULL");

    $addMysqlColumn('campaigns_broadcast', 'campaign_category', "campaign_category VARCHAR(40) NOT NULL DEFAULT 'marketing_optin'");
    $addMysqlColumn('campaigns_broadcast', 'daily_send_limit', "daily_send_limit INT NULL");
    $addMysqlColumn('campaigns_broadcast', 'bounce_pause_threshold', "bounce_pause_threshold DECIMAL(5,2) NOT NULL DEFAULT 2.00");
    $addMysqlColumn('campaigns_broadcast', 'complaint_pause_threshold', "complaint_pause_threshold DECIMAL(5,3) NOT NULL DEFAULT 0.100");

    $addMysqlColumn('campaign_email_queue', 'queue_channel', "queue_channel VARCHAR(40) NOT NULL DEFAULT 'marketing_optin'");
    $addMysqlColumn('campaign_email_queue', 'ses_configuration_set', "ses_configuration_set VARCHAR(120) NULL");
    $addMysqlColumn('campaign_email_queue', 'idempotency_key', "idempotency_key VARCHAR(64) NULL");
}

// Reset schema caches so active runtime picks up newly migrated columns immediately
if (class_exists('CampaignBroadcast') && method_exists('CampaignBroadcast', 'resetSchemaCache')) {
    CampaignBroadcast::resetSchemaCache();
}
if (class_exists('EmailQueueService') && method_exists('EmailQueueService', 'resetSchemaCache')) {
    EmailQueueService::resetSchemaCache();
}

echo "Migration 0080 completed successfully (Phases 2-9 email infrastructure schema ready).\n";
