<?php
/**
 * Migration 0118 — Finance can open and decide the recruitment approvals that wait for it.
 *
 * Requisitions with a high budget or urgent priority have a finance step, and offers above budget may be decided by
 * finance, but the role had no recruitment permission. It gets requisitions and offers only, not candidates or interviews.
 * Rollback: migrations/rollbacks/rollback_0118_recruitment_finance_access.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$ignore = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
$grant = $db->prepare("{$ignore} INTO role_permissions (role_id, permission_id, scope)
                       SELECT r.role_id, p.permission_id, 'all' FROM roles r JOIN permissions p ON p.permission_name = ? WHERE LOWER(r.role_name) = 'finance'");
foreach (['recruitment.requisition.view', 'recruitment.requisition.approve', 'recruitment.offer.approve', 'recruitment.offer.view_salary'] as $permission) {
    $grant->execute([$permission]);
}
echo "  [OK] Finance can work on recruitment approvals.\n";
