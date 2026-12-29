<?php
/**
 * Migration 0115 — Ensure employees.view / employees.create / employees.edit permissions exist and are granted to HR.
 * Rollback: migrations/rollbacks/rollback_0115_hr_employee_edit_permissions.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$roleIds = $db->query('SELECT LOWER(role_name), role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$findPerm = $db->prepare('SELECT permission_id FROM permissions WHERE permission_name = ? LIMIT 1');
$addPerm = $db->prepare('INSERT INTO permissions (permission_name, module, action, description) VALUES (?, ?, ?, ?)');
$grant = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id, scope) VALUES (?, ?, ?)');

foreach ([
    ['employees', 'view', 'View employee directory and profiles'],
    ['employees', 'create', 'Add new employees'],
    ['employees', 'edit', 'Edit employee details'],
] as [$module, $action, $description]) {
    $name = "{$module}.{$action}";
    $findPerm->execute([$name]);
    $pid = (int) $findPerm->fetchColumn();
    if (!$pid) {
        $addPerm->execute([$name, $module, $action, $description]);
        $pid = (int) $db->lastInsertId();
    }
    foreach (['admin', 'ceo', 'employer', 'hr'] as $role) {
        if (isset($roleIds[$role])) {
            $grant->execute([$roleIds[$role], $pid, 'all']);
        }
    }
}

echo "  [OK] HR permissions for viewing, creating, and editing employee details granted.\n";
