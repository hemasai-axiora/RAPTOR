<?php
/**
 * Migration 0112 — Per-festival pause flag for automated wishes.
 * Rollback: migrations/rollbacks/rollback_0112_festival_auto_paused.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$exists = (int) $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'festivals' AND COLUMN_NAME = 'auto_paused'")->fetchColumn();

if ($exists === 0) {
    $db->exec("ALTER TABLE festivals ADD COLUMN auto_paused TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_send");
}

echo "  [OK] festivals.auto_paused column ready.\n";
