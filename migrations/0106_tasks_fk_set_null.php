<?php
/**
 * Migration 0106 — Prevent User Deletion from Cascading/Wiping Tasks
 *
 * Replaces ON DELETE CASCADE on tasks.assigned_to_user_id with ON DELETE SET NULL
 * and on tasks.created_by_user_id with ON DELETE RESTRICT so deleting an employee
 * or admin account never silently destroys historical tasks or task_activity.
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$getFkName = function (PDO $db, string $table, string $column): ?string {
    $stmt = $db->prepare(
        "SELECT CONSTRAINT_NAME
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = :t
           AND COLUMN_NAME = :c
           AND REFERENCED_TABLE_NAME = 'users'
         LIMIT 1"
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    $name = $stmt->fetchColumn();
    return $name ? (string) $name : null;
};

$getDeleteRule = function (PDO $db, string $table, string $fkName): ?string {
    $stmt = $db->prepare(
        "SELECT DELETE_RULE
         FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE()
           AND TABLE_NAME = :t
           AND CONSTRAINT_NAME = :fk
         LIMIT 1"
    );
    $stmt->execute([':t' => $table, ':fk' => $fkName]);
    $rule = $stmt->fetchColumn();
    return $rule ? strtoupper((string) $rule) : null;
};

// 1. tasks.assigned_to_user_id -> ON DELETE SET NULL
$db->exec("ALTER TABLE tasks MODIFY COLUMN assigned_to_user_id INT NULL");
$db->exec("UPDATE tasks SET assigned_to_user_id = NULL WHERE assigned_to_user_id IS NOT NULL AND assigned_to_user_id NOT IN (SELECT user_id FROM users)");

$fkAssigned = $getFkName($db, 'tasks', 'assigned_to_user_id');
if ($fkAssigned && $getDeleteRule($db, 'tasks', $fkAssigned) !== 'SET NULL') {
    $db->exec("ALTER TABLE tasks DROP FOREIGN KEY `{$fkAssigned}`");
    $db->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_assignee_safe FOREIGN KEY (assigned_to_user_id) REFERENCES users (user_id) ON DELETE SET NULL");
    echo "    + tasks.assigned_to_user_id FK updated to ON DELETE SET NULL\n";
} elseif (!$fkAssigned) {
    $db->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_assignee_safe FOREIGN KEY (assigned_to_user_id) REFERENCES users (user_id) ON DELETE SET NULL");
    echo "    + tasks.assigned_to_user_id FK created with ON DELETE SET NULL\n";
}

// 2. tasks.created_by_user_id -> ON DELETE RESTRICT
$fallbackUser = (int) $db->query("SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id WHERE LOWER(r.role_name) = 'admin' AND LOWER(u.status) = 'active' ORDER BY u.user_id ASC LIMIT 1")->fetchColumn();
if ($fallbackUser <= 0) {
    $fallbackUser = (int) $db->query("SELECT user_id FROM users ORDER BY user_id ASC LIMIT 1")->fetchColumn();
}
if ($fallbackUser > 0) {
    $stmtOrphanCreator = $db->prepare("UPDATE tasks SET created_by_user_id = :fb WHERE created_by_user_id NOT IN (SELECT user_id FROM users)");
    $stmtOrphanCreator->execute([':fb' => $fallbackUser]);
}

$fkCreator = $getFkName($db, 'tasks', 'created_by_user_id');
if ($fkCreator && $getDeleteRule($db, 'tasks', $fkCreator) !== 'RESTRICT') {
    $db->exec("ALTER TABLE tasks DROP FOREIGN KEY `{$fkCreator}`");
    $db->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_creator_safe FOREIGN KEY (created_by_user_id) REFERENCES users (user_id) ON DELETE RESTRICT");
    echo "    + tasks.created_by_user_id FK updated to ON DELETE RESTRICT\n";
} elseif (!$fkCreator) {
    $db->exec("ALTER TABLE tasks ADD CONSTRAINT fk_tasks_creator_safe FOREIGN KEY (created_by_user_id) REFERENCES users (user_id) ON DELETE RESTRICT");
    echo "    + tasks.created_by_user_id FK created with ON DELETE RESTRICT\n";
}

echo "  [OK] Tasks FK safety migration complete.\n";
