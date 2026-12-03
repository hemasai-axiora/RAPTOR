<?php
/**
 * Migration 0098: Additive Tables for Scheduled Campaign Reports & Secure Shareable Links
 *
 * Phase 3 Item 8:
 *  - `campaign_report_schedules`: daily/weekly/monthly schedules + custom date ranges + campaign IDs
 *  - `campaign_report_runs`: immutable aggregate report snapshots + duplicate execution constraint
 *  - `campaign_report_shares`: SHA-256 hashed share tokens (raw tokens NEVER persisted), expiration & revocation
 *  - `campaign_report_share_logs`: access & rate-limit audit trail
 *
 * Zero locking ALTERs on active campaign, queue, recipient, or tracking tables.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_schedules (
            schedule_id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(150) NOT NULL,
            frequency VARCHAR(20) NOT NULL DEFAULT 'weekly',
            date_range_mode VARCHAR(30) NOT NULL DEFAULT 'last_7_days',
            custom_from_date DATE NULL,
            custom_to_date DATE NULL,
            campaign_ids_json TEXT NULL,
            format VARCHAR(10) NOT NULL DEFAULT 'csv',
            is_active INTEGER NOT NULL DEFAULT 1,
            last_run_at DATETIME NULL,
            next_run_at DATETIME NOT NULL,
            last_period_key VARCHAR(40) NULL,
            created_by INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crs_active_next ON campaign_report_schedules (is_active, next_run_at)");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_runs (
            run_id INTEGER PRIMARY KEY AUTOINCREMENT,
            schedule_id INTEGER NULL,
            period_key VARCHAR(64) NULL,
            title VARCHAR(180) NOT NULL,
            trigger_type VARCHAR(20) NOT NULL DEFAULT 'manual',
            format VARCHAR(10) NOT NULL DEFAULT 'csv',
            date_from DATE NULL,
            date_to DATE NULL,
            campaign_ids_json TEXT NULL,
            summary_json TEXT NULL,
            artifact_csv TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'completed',
            error_message TEXT NULL,
            generated_by INTEGER NULL,
            executed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (schedule_id, period_key)
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crr_exec ON campaign_report_runs (executed_at)");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_shares (
            share_id INTEGER PRIMARY KEY AUTOINCREMENT,
            run_id INTEGER NOT NULL,
            label VARCHAR(150) NULL,
            token_hash VARCHAR(64) NOT NULL UNIQUE,
            token_prefix VARCHAR(12) NOT NULL,
            expires_at DATETIME NOT NULL,
            revoked_at DATETIME NULL,
            revoked_by INTEGER NULL,
            access_count INTEGER NOT NULL DEFAULT 0,
            last_accessed_at DATETIME NULL,
            created_by INTEGER NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crs2_run ON campaign_report_shares (run_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crs2_exp ON campaign_report_shares (expires_at)");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_share_logs (
            log_id INTEGER PRIMARY KEY AUTOINCREMENT,
            share_id INTEGER NULL,
            outcome VARCHAR(32) NOT NULL,
            ip_address VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            accessed_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_crsl_share_time ON campaign_report_share_logs (share_id, accessed_at)");
} else {
    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_schedules (
            schedule_id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            frequency ENUM('daily', 'weekly', 'monthly') NOT NULL DEFAULT 'weekly',
            date_range_mode VARCHAR(30) NOT NULL DEFAULT 'last_7_days',
            custom_from_date DATE NULL,
            custom_to_date DATE NULL,
            campaign_ids_json TEXT NULL,
            format ENUM('csv', 'pdf', 'both') NOT NULL DEFAULT 'csv',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_run_at DATETIME NULL,
            next_run_at DATETIME NOT NULL,
            last_period_key VARCHAR(40) NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_crs_active_next (is_active, next_run_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_runs (
            run_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            schedule_id INT NULL,
            period_key VARCHAR(64) NULL,
            title VARCHAR(180) NOT NULL,
            trigger_type ENUM('scheduled', 'manual') NOT NULL DEFAULT 'manual',
            format ENUM('csv', 'pdf', 'both') NOT NULL DEFAULT 'csv',
            date_from DATE NULL,
            date_to DATE NULL,
            campaign_ids_json TEXT NULL,
            summary_json MEDIUMTEXT NULL,
            artifact_csv MEDIUMTEXT NULL,
            status ENUM('completed', 'failed') NOT NULL DEFAULT 'completed',
            error_message TEXT NULL,
            generated_by INT NULL,
            executed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_crr_sched_period (schedule_id, period_key),
            INDEX idx_crr_exec (executed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_shares (
            share_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            run_id BIGINT NOT NULL,
            label VARCHAR(150) NULL,
            token_hash VARCHAR(64) NOT NULL,
            token_prefix VARCHAR(12) NOT NULL,
            expires_at DATETIME NOT NULL,
            revoked_at DATETIME NULL,
            revoked_by INT NULL,
            access_count INT NOT NULL DEFAULT 0,
            last_accessed_at DATETIME NULL,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_crs2_token_hash (token_hash),
            INDEX idx_crs2_run (run_id),
            INDEX idx_crs2_exp (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS campaign_report_share_logs (
            log_id BIGINT AUTO_INCREMENT PRIMARY KEY,
            share_id BIGINT NULL,
            outcome VARCHAR(32) NOT NULL,
            ip_address VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            accessed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_crsl_share_time (share_id, accessed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

echo "Migration 0098: Created scheduled reports, execution history, and hashed share link tables.\n";
