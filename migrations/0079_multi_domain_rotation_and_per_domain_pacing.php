<?php
/**
 * Migration 0079: Multi-Domain Sender Rotation & Per-Domain Parallel Pacing Engine
 *
 * 1. Creates `campaign_domain_dispatch_state`: tracks independent per-domain UTC dispatch
 *    timestamps and atomic mutex locks so multiple warmed domains can dispatch in parallel
 *    while each individual domain keeps strict 120s anti-burst spacing.
 * 2. Creates `campaign_sender_pool`: manages verified sender identities across multiple
 *    domains/subdomains for round-robin / quota-aware campaign rotation.
 * 3. Augments `campaigns_broadcast`: adds `use_domain_rotation` and `sender_pool_json`.
 * 4. Augments `campaign_email_queue`: adds `assigned_domain`, `assigned_from_email`,
 *    `assigned_from_name`, `assigned_reply_to`.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver === 'sqlite') {
    $db->exec("
    CREATE TABLE IF NOT EXISTS campaign_domain_dispatch_state (
        domain_name            TEXT PRIMARY KEY,
        last_dispatched_at     DATETIME NULL,
        last_campaign_id       INT NULL,
        last_recipient_id      BIGINT NULL,
        last_recipient_email   TEXT NULL,
        is_locked              INTEGER NOT NULL DEFAULT 0,
        locked_by              TEXT NULL,
        locked_at              DATETIME NULL,
        consecutive_sent_count INTEGER NOT NULL DEFAULT 0,
        updated_at             DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    ");

    $db->exec("
    CREATE TABLE IF NOT EXISTS campaign_sender_pool (
        sender_id          INTEGER PRIMARY KEY AUTOINCREMENT,
        domain_id          INTEGER NULL,
        domain_name        TEXT NOT NULL,
        from_name          TEXT NOT NULL DEFAULT 'Axiora Global Solutions',
        from_email         TEXT NOT NULL UNIQUE,
        reply_to           TEXT NULL,
        daily_cap_override INTEGER NULL,
        is_active          INTEGER NOT NULL DEFAULT 1,
        created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at         DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    ");

    foreach ([
        "ALTER TABLE campaigns_broadcast ADD COLUMN use_domain_rotation INTEGER NOT NULL DEFAULT 0",
        "ALTER TABLE campaigns_broadcast ADD COLUMN sender_pool_json TEXT NULL",
        "ALTER TABLE campaign_email_queue ADD COLUMN assigned_domain TEXT NULL",
        "ALTER TABLE campaign_email_queue ADD COLUMN assigned_from_email TEXT NULL",
        "ALTER TABLE campaign_email_queue ADD COLUMN assigned_from_name TEXT NULL",
        "ALTER TABLE campaign_email_queue ADD COLUMN assigned_reply_to TEXT NULL"
    ] as $alterSql) {
        try {
            $db->exec($alterSql);
        } catch (Throwable $e) {}
    }
} else {
    $db->exec("
    CREATE TABLE IF NOT EXISTS campaign_domain_dispatch_state (
        domain_name            VARCHAR(150) PRIMARY KEY,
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
    CREATE TABLE IF NOT EXISTS campaign_sender_pool (
        sender_id          INT AUTO_INCREMENT PRIMARY KEY,
        domain_id          INT NULL,
        domain_name        VARCHAR(150) NOT NULL,
        from_name          VARCHAR(150) NOT NULL DEFAULT 'Axiora Global Solutions',
        from_email         VARCHAR(255) NOT NULL UNIQUE,
        reply_to           VARCHAR(255) NULL,
        daily_cap_override INT NULL,
        is_active          TINYINT(1) NOT NULL DEFAULT 1,
        created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_pool_active_domain (is_active, domain_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $alters = [
        'campaigns_broadcast' => [
            'use_domain_rotation' => "ALTER TABLE campaigns_broadcast ADD COLUMN use_domain_rotation TINYINT(1) NOT NULL DEFAULT 0",
            'sender_pool_json'    => "ALTER TABLE campaigns_broadcast ADD COLUMN sender_pool_json TEXT NULL"
        ],
        'campaign_email_queue' => [
            'assigned_domain'     => "ALTER TABLE campaign_email_queue ADD COLUMN assigned_domain VARCHAR(150) NULL",
            'assigned_from_email' => "ALTER TABLE campaign_email_queue ADD COLUMN assigned_from_email VARCHAR(255) NULL",
            'assigned_from_name'  => "ALTER TABLE campaign_email_queue ADD COLUMN assigned_from_name VARCHAR(150) NULL",
            'assigned_reply_to'   => "ALTER TABLE campaign_email_queue ADD COLUMN assigned_reply_to VARCHAR(255) NULL"
        ]
    ];

    foreach ($alters as $table => $cols) {
        foreach ($cols as $col => $ddl) {
            try {
                $chk = $db->query("SHOW COLUMNS FROM {$table} LIKE '{$col}'")->fetch();
                if (!$chk) {
                    $db->exec($ddl);
                }
            } catch (Throwable $e) {}
        }
    }
}

// Ensure default verified sender exists in sender pool for immediate visibility
try {
    $chkPool = $db->query("SELECT COUNT(*) FROM campaign_sender_pool")->fetchColumn();
    if ((int)$chkPool === 0) {
        $fromEmail = 'contacts@axioraglobalsolutions.in';
        $fromName  = 'Axiora Global Solutions';
        $replyTo   = 'contacts@axioraglobalsolutions.com';
        try {
            $sRow = $db->query("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('mail.marketing.from_address','mail.marketing.from_name','mail.marketing.reply_to')")->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!empty($sRow['mail.marketing.from_address']) && filter_var($sRow['mail.marketing.from_address'], FILTER_VALIDATE_EMAIL)) {
                $fromEmail = strtolower(trim($sRow['mail.marketing.from_address']));
            }
            if (!empty($sRow['mail.marketing.from_name'])) {
                $fromName = trim($sRow['mail.marketing.from_name']);
            }
            if (!empty($sRow['mail.marketing.reply_to']) && filter_var($sRow['mail.marketing.reply_to'], FILTER_VALIDATE_EMAIL)) {
                $replyTo = strtolower(trim($sRow['mail.marketing.reply_to']));
            }
        } catch (Throwable $e) {}

        $dom = strtolower(substr(strrchr($fromEmail, '@') ?: '', 1));
        if ($dom !== '') {
            $stmt = $db->prepare("INSERT INTO campaign_sender_pool (domain_name, from_name, from_email, reply_to, is_active) VALUES (:dom, :fn, :fe, :rt, 1)");
            $stmt->execute([':dom' => $dom, ':fn' => $fromName, ':fe' => $fromEmail, ':rt' => $replyTo]);
        }
    }
} catch (Throwable $e) {}

if (class_exists('CampaignBroadcast') && method_exists('CampaignBroadcast', 'resetSchemaCache')) {
    CampaignBroadcast::resetSchemaCache();
}
if (class_exists('EmailQueueService') && method_exists('EmailQueueService', 'resetSchemaCache')) {
    EmailQueueService::resetSchemaCache();
}

echo "Migration 0079 completed successfully (Multi-domain rotation & per-domain dispatch tables ready).\n";
