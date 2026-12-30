<?php
/**
 * Migration 0116 — Add acceptance_status and is_draft to tasks.
 * Allows assignees to accept/decline tasks, and Admin to move unaccepted tasks to Draft.
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$hasCol = function (string $col) use ($db): bool {
    $s = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks' AND COLUMN_NAME = ?");
    $s->execute([$col]);
    return (int) $s->fetchColumn() > 0;
};

if (!$hasCol('acceptance_status')) {
    $db->exec("ALTER TABLE tasks ADD COLUMN acceptance_status ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending' AFTER review_status");
}
if (!$hasCol('is_draft')) {
    $db->exec("ALTER TABLE tasks ADD COLUMN is_draft TINYINT(1) NOT NULL DEFAULT 0 AFTER is_archived");
}

echo "  [OK] tasks.acceptance_status and tasks.is_draft ready.\n";
