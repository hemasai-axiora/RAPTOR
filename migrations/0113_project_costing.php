<?php
/**
 * Migration 0113 — Project costing, man-hours, operational expenses and milestones
 *
 * Alters:
 *  - projects                     : budget_amount, estimated_cost, markup_percent, agreed_price
 *  - timesheet_entries.project_id : links a work entry to a project (the old free-text name is kept)
 * Creates:
 *  - employee_cost_rates : hourly cost rate per employee from a date; without one the rate comes from the salary
 *  - recurring_expenses  : schedule that posts into expenses
 *  - expenses            : every expense once; project_id NULL = company operations (OPEX), otherwise a project cost
 *  - project_milestones  : dated project milestones
 * Seeds permissions project_finance.*, opex.* and pay_rates.manage for admin, CEO, employer and finance only.
 *
 * Idempotent: every change is guarded by an existence check.
 * Rollback: migrations/rollbacks/rollback_0113_project_costing.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$columnExists = function (PDO $db, string $table, string $column): bool {
    $stmt = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
};
$engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

// ─── 1. projects: money columns ────────────────────────────────────────────
foreach ([
    'budget_amount'  => "DECIMAL(14,2) NULL COMMENT 'Initial budget' AFTER budget_hours",
    'estimated_cost' => "DECIMAL(14,2) NULL COMMENT 'NULL = use the budget' AFTER budget_amount",
    'markup_percent' => 'DECIMAL(7,2) NULL AFTER estimated_cost',
    'agreed_price'   => "DECIMAL(14,2) NULL COMMENT 'Price agreed with the client; NULL = quoted price' AFTER markup_percent",
] as $column => $definition) {
    if (!$columnExists($db, 'projects', $column)) {
        $db->exec("ALTER TABLE projects ADD COLUMN {$column} {$definition}");
        echo "    + projects.{$column}\n";
    }
}

// ─── 2. timesheet_entries.project_id ───────────────────────────────────────
if (!$columnExists($db, 'timesheet_entries', 'project_id')) {
    $db->exec('ALTER TABLE timesheet_entries ADD COLUMN project_id INT NULL AFTER task_id, ADD INDEX idx_te_project_date (project_id, work_date)');
    // Link existing entries: by their task first, then by a project name that only one project has.
    $byTask = $db->exec('UPDATE timesheet_entries te JOIN tasks t ON t.task_id = te.task_id
                         SET te.project_id = t.project_id, te.updated_at = te.updated_at
                         WHERE te.project_id IS NULL AND t.project_id IS NOT NULL');
    $byName = $db->exec('UPDATE timesheet_entries te
                         JOIN (SELECT LOWER(TRIM(name)) AS n, MIN(project_id) AS project_id FROM projects GROUP BY LOWER(TRIM(name)) HAVING COUNT(*) = 1) p
                           ON p.n = LOWER(TRIM(te.project))
                         SET te.project_id = p.project_id, te.updated_at = te.updated_at
                         WHERE te.project_id IS NULL');
    echo '    + timesheet_entries.project_id (' . ((int) $byTask + (int) $byName) . " entries linked)\n";
}

// ─── 3. New tables ─────────────────────────────────────────────────────────
$db->exec("CREATE TABLE IF NOT EXISTS employee_cost_rates (
    rate_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    hourly_rate DECIMAL(10,2) NOT NULL,
    effective_from DATE NOT NULL,
    set_by_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ecr_user_date (user_id, effective_from),
    CONSTRAINT fk_ecr_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_ecr_setter FOREIGN KEY (set_by_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) {$engine}");

$category = "ENUM('overhead', 'rent', 'liabilities', 'infrastructure', 'miscellaneous') NOT NULL";
$db->exec("CREATE TABLE IF NOT EXISTS recurring_expenses (
    recurring_id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NULL COMMENT 'NULL = company operations',
    category {$category},
    title VARCHAR(150) NOT NULL,
    vendor VARCHAR(150) NULL,
    amount DECIMAL(14,2) NOT NULL,
    frequency ENUM('monthly', 'quarterly', 'yearly') NOT NULL DEFAULT 'monthly',
    start_date DATE NOT NULL,
    end_date DATE NULL,
    post_from DATE NOT NULL COMMENT 'Occurrences before this date are not posted (moved forward when resumed)',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_re_active (is_active),
    CONSTRAINT fk_re_project FOREIGN KEY (project_id) REFERENCES projects (project_id) ON DELETE RESTRICT,
    CONSTRAINT fk_re_creator FOREIGN KEY (created_by_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) {$engine}");

$db->exec("CREATE TABLE IF NOT EXISTS expenses (
    expense_id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NULL COMMENT 'NULL = company operations (OPEX)',
    category {$category},
    title VARCHAR(150) NOT NULL,
    vendor VARCHAR(150) NULL,
    amount DECIMAL(14,2) NOT NULL,
    expense_date DATE NOT NULL,
    notes VARCHAR(500) NULL,
    recurring_id INT NULL,
    occurrence_date DATE NULL COMMENT 'Scheduled date; with recurring_id it can exist only once',
    created_by_user_id INT NULL,
    voided_at DATETIME NULL COMMENT 'Removed from totals but kept, so a schedule never posts it again',
    voided_by_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_exp_occurrence (recurring_id, occurrence_date),
    INDEX idx_exp_project (project_id, expense_date),
    INDEX idx_exp_date (expense_date),
    CONSTRAINT fk_exp_project FOREIGN KEY (project_id) REFERENCES projects (project_id) ON DELETE RESTRICT,
    CONSTRAINT fk_exp_recurring FOREIGN KEY (recurring_id) REFERENCES recurring_expenses (recurring_id) ON DELETE RESTRICT,
    CONSTRAINT fk_exp_creator FOREIGN KEY (created_by_user_id) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT fk_exp_voider FOREIGN KEY (voided_by_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) {$engine}");

$db->exec("CREATE TABLE IF NOT EXISTS project_milestones (
    milestone_id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    due_date DATE NOT NULL,
    completed_at DATETIME NULL,
    created_by_user_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pms_project (project_id, due_date),
    INDEX idx_pms_due (due_date),
    CONSTRAINT fk_pms_project FOREIGN KEY (project_id) REFERENCES projects (project_id) ON DELETE CASCADE,
    CONSTRAINT fk_pms_creator FOREIGN KEY (created_by_user_id) REFERENCES users (user_id) ON DELETE SET NULL
) {$engine}");
echo "    + employee_cost_rates, recurring_expenses, expenses, project_milestones ready\n";

// ─── 4. Settings and permissions ───────────────────────────────────────────
// Hours one month of salary pays for: 22 working days x 8 hours.
$db->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('projects.monthly_hours', '176')");

$roleIds = $db->query('SELECT LOWER(role_name), role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$findPerm = $db->prepare('SELECT permission_id FROM permissions WHERE permission_name = ? LIMIT 1');
$addPerm = $db->prepare('INSERT INTO permissions (permission_name, module, action, description) VALUES (?, ?, ?, ?)');
$grant = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id, scope) VALUES (?, ?, ?)');
foreach ([
    ['project_finance', 'view', 'View project budgets, costs, markup and profit'],
    ['project_finance', 'manage', 'Edit project budgets and markup, and record project expenses'],
    ['opex', 'view', 'View company operational expenses and OPEX reports'],
    ['opex', 'manage', 'Add, change and remove operational and recurring expenses'],
    ['pay_rates', 'manage', 'View and set employee hourly cost rates, and see labour cost per employee'],
] as [$module, $action, $description]) {
    $findPerm->execute(["{$module}.{$action}"]);
    $pid = (int) $findPerm->fetchColumn();
    if (!$pid) {
        $addPerm->execute(["{$module}.{$action}", $module, $action, $description]);
        $pid = (int) $db->lastInsertId();
    }
    foreach (['admin', 'ceo', 'employer', 'finance'] as $role) {
        if (isset($roleIds[$role])) {
            $grant->execute([$roleIds[$role], $pid, 'all']);
        }
    }
}

echo "  [OK] Project costing migration complete.\n";
