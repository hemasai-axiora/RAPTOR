<?php
/**
 * Migration 0114 — Grant HR role access to project costing, profitability, pay rates, and OPEX.
 * Rollback: migrations/rollbacks/rollback_0114_hr_project_costing_permissions.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$hrRoleId = (int) $db->query("SELECT role_id FROM roles WHERE LOWER(role_name) = 'hr' LIMIT 1")->fetchColumn();
if ($hrRoleId > 0) {
    $findPerm = $db->prepare('SELECT permission_id FROM permissions WHERE permission_name = ? LIMIT 1');
    $grant = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id, scope) VALUES (?, ?, ?)');
    foreach (['project_finance.view', 'project_finance.manage', 'opex.view', 'opex.manage', 'pay_rates.manage'] as $permName) {
        $findPerm->execute([$permName]);
        $pid = (int) $findPerm->fetchColumn();
        if ($pid > 0) {
            $grant->execute([$hrRoleId, $pid, 'all']);
        }
    }
}

echo "  [OK] HR permissions for project costing and OPEX granted.\n";
