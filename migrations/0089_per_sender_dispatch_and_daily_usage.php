<?php
/**
 * Migration 0089: Per-Sender Individual Dispatch Pacing & Daily Quota Tracking
 *
 * Adds `campaign_sender_dispatch_state` so multiple sender addresses sharing the same
 * verified domain (e.g. contacts@, grow@, growing@, grows@, growth@axioraglobalsolutions.in)
 * track individual sent_today counters, independent cooldown locks, and can execute campaigns
 * in parallel without sharing or blocking each other's counters in the UI or queue worker.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
    CREATE TABLE IF NOT EXISTS campaign_sender_dispatch_state (
        sender_email           TEXT PRIMARY KEY,
        domain_name            TEXT NOT NULL DEFAULT '',
        last_dispatched_at     DATETIME NULL,
        last_campaign_id       INTEGER NULL,
        last_recipient_id      INTEGER NULL,
        last_recipient_email   TEXT NULL,
        sent_today             INTEGER NOT NULL DEFAULT 0,
        date_stamp             TEXT NULL,
        is_locked              INTEGER NOT NULL DEFAULT 0,
        locked_by              TEXT NULL,
        locked_at              DATETIME NULL,
        consecutive_sent_count INTEGER NOT NULL DEFAULT 0,
        updated_at             DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    ");
} else {
    $db->exec("
    CREATE TABLE IF NOT EXISTS campaign_sender_dispatch_state (
        sender_email           VARCHAR(255) PRIMARY KEY,
        domain_name            VARCHAR(150) NOT NULL DEFAULT '',
        last_dispatched_at     DATETIME NULL,
        last_campaign_id       INT NULL,
        last_recipient_id      BIGINT NULL,
        last_recipient_email   VARCHAR(255) NULL,
        sent_today             INT NOT NULL DEFAULT 0,
        date_stamp             DATE NULL,
        is_locked              TINYINT(1) NOT NULL DEFAULT 0,
        locked_by              VARCHAR(100) NULL,
        locked_at              DATETIME NULL,
        consecutive_sent_count INT NOT NULL DEFAULT 0,
        updated_at             TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_sender_domain (domain_name),
        INDEX idx_sender_date (date_stamp)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");
}

// Seed initial per-sender state for active pool senders using actual today dispatch counts per from_email
$today = date('Y-m-d');
try {
    $poolRows = $db->query("SELECT from_email, domain_name FROM campaign_sender_pool WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($poolRows as $pr) {
        $senderEmail = strtolower(trim((string)($pr['from_email'] ?? '')));
        $domainName  = strtolower(trim((string)($pr['domain_name'] ?? '')));
        if ($senderEmail === '') {
            continue;
        }
        if ($domainName === '') {
            $domainName = strtolower(trim((string)substr(strrchr($senderEmail, '@') ?: '', 1)));
        }

        $cnt = 0;
        $lastAt = null;
        try {
            $qStmt = $db->prepare("SELECT COUNT(*) AS cnt, MAX(q.dispatched_at) AS last_at
                                   FROM campaign_email_queue q
                                   JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                                   WHERE q.status = 'sent'
                                     AND DATE(q.dispatched_at) = :today
                                     AND LOWER(COALESCE(NULLIF(q.assigned_from_email, ''), c.from_email)) = :email");
            $qStmt->execute([':today' => $today, ':email' => $senderEmail]);
            $qRow = $qStmt->fetch(PDO::FETCH_ASSOC);
            if ($qRow) {
                $cnt = (int)($qRow['cnt'] ?? 0);
                $lastAt = !empty($qRow['last_at']) ? (string)$qRow['last_at'] : null;
            }
        } catch (Throwable $e) {}

        if ($driver === 'sqlite') {
            $ins = $db->prepare("INSERT OR IGNORE INTO campaign_sender_dispatch_state
                                 (sender_email, domain_name, last_dispatched_at, sent_today, date_stamp, is_locked)
                                 VALUES (:email, :dom, :last_at, :cnt, :today, 0)");
        } else {
            $ins = $db->prepare("INSERT INTO campaign_sender_dispatch_state
                                 (sender_email, domain_name, last_dispatched_at, sent_today, date_stamp, is_locked)
                                 VALUES (:email, :dom, :last_at, :cnt, :today, 0)
                                 ON DUPLICATE KEY UPDATE domain_name = VALUES(domain_name)");
        }
        $ins->execute([
            ':email'   => $senderEmail,
            ':dom'     => $domainName,
            ':last_at' => $lastAt,
            ':cnt'     => $cnt,
            ':today'   => $today
        ]);
    }
} catch (Throwable $e) {}

echo "Migration 0089: Created campaign_sender_dispatch_state for per-sender quota, cooldown, and parallel dispatch.\n";
