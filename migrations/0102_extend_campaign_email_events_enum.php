<?php
/**
 * Migration 0102: Extend campaign_email_events.event_type ENUM
 *
 * Adds 'reject' and 'delivery_delay' while preserving all existing ENUM values:
 * sent, delivered, open, click, soft_bounce, hard_bounce, complaint, unsubscribe.
 *
 * Rollback SQL (if needed after removing reject/delivery_delay rows):
 *   ALTER TABLE campaign_email_events
 *     MODIFY COLUMN event_type ENUM('sent','delivered','open','click','soft_bounce','hard_bounce','complaint','unsubscribe') NOT NULL;
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

if ($driver !== 'sqlite') {
    $col = $db->query("SHOW COLUMNS FROM `campaign_email_events` LIKE 'event_type'")->fetch(PDO::FETCH_ASSOC);
    $type = strtolower((string)($col['Type'] ?? ''));
    if ($col && (!str_contains($type, "'reject'") || !str_contains($type, "'delivery_delay'"))) {
        $db->exec(
            "ALTER TABLE `campaign_email_events`
             MODIFY COLUMN `event_type` ENUM(
                 'sent','delivered','open','click',
                 'soft_bounce','hard_bounce','complaint','unsubscribe',
                 'reject','delivery_delay'
             ) NOT NULL"
        );
    }
}
