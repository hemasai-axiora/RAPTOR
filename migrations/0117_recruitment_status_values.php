<?php
/**
 * Migration 0117 — Recruitment status values the application uses but the MySQL ENUMs did not allow.
 *
 * Without these, rejecting an offer, asking for changes to an offer, offering an internship, recording a background
 * check result and saving an assessment template all fail with "Data truncated". Only widens the lists:
 * every existing value stays valid. SQLite stores these columns as text, so nothing is needed there.
 * Rollback: migrations/rollbacks/rollback_0117_recruitment_status_values.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    echo "  [OK] Recruitment status values: nothing to change on SQLite.\n";
    return;
}

$columns = [
    ['recruitment_offers', 'status', 'rejected',
        "ENUM('draft','pending_approval','changes_requested','approved','released','viewed','accepted','declined','expired','withdrawn','rejected') NOT NULL DEFAULT 'draft'"],
    ['recruitment_offers', 'employment_type', 'internship',
        "ENUM('full_time','part_time','contract','internship') NOT NULL DEFAULT 'full_time'"],
    ['recruitment_offer_approvals', 'status', 'changes_requested',
        "ENUM('pending','approved','rejected','changes_requested') NOT NULL DEFAULT 'pending'"],
    ['recruitment_background_checks', 'check_type', 'address',
        "ENUM('employment','education','criminal','reference','identity','address') NOT NULL"],
    ['recruitment_background_checks', 'status', 'passed',
        "ENUM('initiated','in_progress','clear','discrepancy','failed','passed','flagged') NOT NULL DEFAULT 'initiated'"],
    ['recruitment_assessments', 'assessment_type', 'take_home_assignment',
        "ENUM('technical_task','coding_test','aptitude','writing_sample','coding','take_home_assignment','domain_knowledge') NOT NULL"],
    ['recruitment_assessment_submissions', 'status', 'submitted_late',
        "ENUM('assigned','submitted','evaluated','expired','submitted_late') NOT NULL DEFAULT 'assigned'"],
];

$current = $db->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
foreach ($columns as [$table, $column, $newValue, $definition]) {
    $current->execute([$table, $column]);
    $type = (string) $current->fetchColumn();
    $current->closeCursor();
    if ($type === '') {
        throw new RuntimeException("Migration 0117: {$table}.{$column} was not found.");
    }
    if (strpos($type, "'{$newValue}'") === false) {
        $db->exec("ALTER TABLE {$table} MODIFY COLUMN {$column} {$definition}");
        echo "  [OK] {$table}.{$column} now accepts '{$newValue}'.\n";
    }
}
echo "  [OK] Recruitment status values are complete.\n";
