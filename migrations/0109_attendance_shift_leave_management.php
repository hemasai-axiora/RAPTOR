<?php
/**
 * Migration 0109 — Attendance, shift roster and leave policy management
 *
 * Additive and idempotent. No table or column is dropped and no historical attendance row is
 * rewritten. Defaults reproduce today's behaviour:
 *  - the seeded default shift copies attendance.shift_start / shift_end / grace_minutes
 *  - seeded leave types copy the quotas employees already have (credit_mode = 'upfront')
 *  - late / early deductions stay OFF until HR sets an effective month on the policy page
 *
 * Rollback: migrations/rollbacks/rollback_0109_attendance_shift_leave_management.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$columnExists = function (string $table, string $column) use ($db): bool {
    $s = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
    $s->execute([':t' => $table, ':c' => $column]);
    return (int) $s->fetchColumn() > 0;
};
$indexExists = function (string $table, string $index) use ($db): bool {
    $s = $db->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i');
    $s->execute([':t' => $table, ':i' => $index]);
    return (int) $s->fetchColumn() > 0;
};
$opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

// ─── 1. Shifts ─────────────────────────────────────────────────────────────
$db->exec("CREATE TABLE IF NOT EXISTS shifts (
    shift_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL COMMENT 'Earlier than or equal to start_time = ends the next day',
    break_minutes INT NOT NULL DEFAULT 60,
    min_work_minutes INT NOT NULL DEFAULT 540 COMMENT 'Including break',
    max_work_minutes INT NOT NULL DEFAULT 660 COMMENT 'Beyond this is overtime',
    grace_minutes INT NOT NULL DEFAULT 15,
    week_off_days VARCHAR(20) NULL COMMENT 'ISO weekdays, e.g. 7 or 6,7. NULL = organisation default',
    department VARCHAR(100) NULL COMMENT 'Default shift for this department',
    team_id INT NULL COMMENT 'Default shift for this team',
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_shift_name (name),
    CONSTRAINT fk_shift_team FOREIGN KEY (team_id) REFERENCES teams(team_id) ON DELETE SET NULL
) {$opts}");

// Append-only: the newest row covering a date wins, so the table is its own history.
$db->exec("CREATE TABLE IF NOT EXISTS shift_assignments (
    assignment_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    shift_id INT NOT NULL,
    effective_from DATE NOT NULL,
    effective_to DATE NULL COMMENT 'NULL = until changed',
    source ENUM('individual','team','rotation') NOT NULL DEFAULT 'individual',
    reason VARCHAR(255) NULL,
    assigned_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sa_user_dates (user_id, effective_from, effective_to),
    CONSTRAINT fk_sa_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_sa_shift FOREIGN KEY (shift_id) REFERENCES shifts(shift_id) ON DELETE RESTRICT,
    CONSTRAINT fk_sa_by FOREIGN KEY (assigned_by) REFERENCES users(user_id) ON DELETE SET NULL
) {$opts}");

$db->exec("CREATE TABLE IF NOT EXISTS employee_week_offs (
    week_off_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    days VARCHAR(20) NOT NULL COMMENT 'ISO weekdays; empty = no weekly off',
    effective_from DATE NOT NULL,
    effective_to DATE NULL,
    reason VARCHAR(255) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ewo_user (user_id, effective_from),
    CONSTRAINT fk_ewo_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_ewo_by FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL
) {$opts}");

$db->exec("CREATE TABLE IF NOT EXISTS attendance_day_overrides (
    override_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    work_date DATE NOT NULL,
    day_type ENUM('week_off','working') NOT NULL,
    reason VARCHAR(255) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ado_user_day (user_id, work_date),
    CONSTRAINT fk_ado_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_ado_by FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL
) {$opts}");

// ─── 2. Attendance columns ─────────────────────────────────────────────────
$columns = [
    'shift_id'         => 'INT NULL',
    'elapsed_minutes'  => 'INT NOT NULL DEFAULT 0',
    'late_minutes'     => 'INT NOT NULL DEFAULT 0',
    'early_minutes'    => 'INT NOT NULL DEFAULT 0',
    'overtime_minutes' => 'INT NOT NULL DEFAULT 0',
    'late_waived'      => 'TINYINT(1) NOT NULL DEFAULT 0',
    'early_waived'     => 'TINYINT(1) NOT NULL DEFAULT 0',
    'leave_type'       => 'VARCHAR(50) NULL',
    'is_manual'        => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Status set by HR; never overwritten by check-in/out'",
    'ot_status'        => "ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none'",
    'ot_approved_by'   => 'INT NULL',
    'ot_approved_at'   => 'DATETIME NULL',
];
foreach ($columns as $col => $ddl) {
    if (!$columnExists('attendance', $col)) {
        $db->exec("ALTER TABLE attendance ADD COLUMN {$col} {$ddl}");
        echo "    + attendance.{$col}\n";
    }
}
$db->exec("ALTER TABLE attendance MODIFY COLUMN status
    ENUM('present','half_day','absent','leave','holiday','wfh','on_duty','week_off','lop') DEFAULT 'present'");

$db->exec("CREATE TABLE IF NOT EXISTS attendance_corrections (
    correction_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    work_date DATE NOT NULL,
    attendance_id BIGINT NULL,
    source ENUM('muster','regularization','overtime') NOT NULL DEFAULT 'muster',
    before_json JSON NULL,
    after_json JSON NULL,
    reason VARCHAR(255) NOT NULL,
    changed_by INT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ac_user_day (user_id, work_date),
    CONSTRAINT fk_ac_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_ac_by FOREIGN KEY (changed_by) REFERENCES users(user_id) ON DELETE SET NULL
) {$opts}");

// ─── 3. Regularization and early-logout requests ───────────────────────────
$db->exec("CREATE TABLE IF NOT EXISTS attendance_requests (
    request_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    work_date DATE NOT NULL,
    type ENUM('late_login','early_logout') NOT NULL,
    minutes INT NOT NULL DEFAULT 0,
    reason TEXT NOT NULL,
    supporting_document VARCHAR(255) NULL,
    status ENUM('pending','manager_approved','hr_approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ar_user_day (user_id, work_date, type),
    INDEX idx_ar_status (status),
    CONSTRAINT fk_ar_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) {$opts}");

$db->exec("CREATE TABLE IF NOT EXISTS attendance_request_events (
    event_id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    actor_id INT NULL,
    action ENUM('submitted','manager_approved','hr_approved','rejected','cancelled') NOT NULL,
    comment TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_are_request (request_id),
    CONSTRAINT fk_are_request FOREIGN KEY (request_id) REFERENCES attendance_requests(request_id) ON DELETE CASCADE,
    CONSTRAINT fk_are_actor FOREIGN KEY (actor_id) REFERENCES users(user_id) ON DELETE SET NULL
) {$opts}");

// One row per employee, month and rule holding the TOTAL deduction: cannot be charged twice.
$db->exec("CREATE TABLE IF NOT EXISTS attendance_deductions (
    deduction_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    month_year CHAR(7) NOT NULL,
    kind ENUM('late','early') NOT NULL,
    event_count INT NOT NULL DEFAULT 0,
    days DECIMAL(4,2) NOT NULL DEFAULT 0,
    leave_json JSON NULL COMMENT 'Days taken from each leave type',
    lop_days DECIMAL(4,2) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ad_user_month_kind (user_id, month_year, kind),
    CONSTRAINT fk_ad_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) {$opts}");

// ─── 4. Leave types and ledger ─────────────────────────────────────────────
$db->exec("CREATE TABLE IF NOT EXISTS leave_types (
    leave_type_id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL COMMENT 'Matches leave_type_name in the ledger',
    code VARCHAR(10) NOT NULL,
    description VARCHAR(255) NULL,
    is_paid TINYINT(1) NOT NULL DEFAULT 1,
    annual_entitlement DECIMAL(5,2) NOT NULL DEFAULT 0,
    monthly_entitlement DECIMAL(5,2) NOT NULL DEFAULT 0,
    max_accumulation DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '0 = no cap',
    carry_forward TINYINT(1) NOT NULL DEFAULT 0,
    max_carry_forward DECIMAL(5,2) NOT NULL DEFAULT 0,
    carry_expiry_months INT NOT NULL DEFAULT 0 COMMENT '0 = never expires',
    min_days DECIMAL(4,2) NOT NULL DEFAULT 0.5,
    max_consecutive_days DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT '0 = no limit',
    min_service_months INT NOT NULL DEFAULT 0,
    applicable_categories VARCHAR(255) NULL COMMENT 'employees.employment_type list; NULL = all',
    encashable TINYINT(1) NOT NULL DEFAULT 0,
    credit_mode ENUM('upfront','monthly','quarterly','half_yearly','annual','manual') NOT NULL DEFAULT 'upfront',
    credit_day TINYINT NOT NULL DEFAULT 1,
    credit_from DATE NULL COMMENT 'Automatic credits start here',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_lt_name (name),
    UNIQUE KEY uq_lt_code (code)
) {$opts}");

// Migration 0033 only declares a function the runner never calls, so clean installs lack these two.
$db->exec("CREATE TABLE IF NOT EXISTS employee_leave_balances (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    employee_id INT NULL,
    leave_type_name VARCHAR(50) NOT NULL,
    leave_year INT NOT NULL,
    allocated_days DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    carried_forward_days DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    consumed_days DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    pending_days DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_user_type_year (user_id, leave_type_name, leave_year),
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS employee_leave_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    leave_type_name VARCHAR(50) NOT NULL,
    transaction_type VARCHAR(30) NOT NULL,
    days DECIMAL(5,2) NOT NULL,
    reference_leave_request_id INT NULL,
    created_by_user_id INT NULL,
    remarks TEXT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$db->exec("ALTER TABLE employee_leave_transactions MODIFY COLUMN transaction_type
    ENUM('Accrual','Consumption','Carry-Forward','Manual Adjustment','Encashment','Pending Hold','Pending Release',
         'Manual Credit','Expiry','Attendance Deduction','Deduction Reversal') NOT NULL");
if (!$columnExists('employee_leave_transactions', 'period_key')) {
    $db->exec("ALTER TABLE employee_leave_transactions ADD COLUMN period_key VARCHAR(20) NULL COMMENT 'Set for run-once credits'");
}
if (!$indexExists('employee_leave_transactions', 'uq_elt_period')) {
    $db->exec('ALTER TABLE employee_leave_transactions ADD UNIQUE KEY uq_elt_period (user_id, leave_type_name, period_key)');
}

// ─── 5. Seeds ──────────────────────────────────────────────────────────────
$setting = function (string $key, string $default) use ($db): string {
    $s = $db->prepare('SELECT setting_value FROM settings WHERE setting_key = :k LIMIT 1');
    $s->execute([':k' => $key]);
    $v = $s->fetchColumn();
    return ($v === false || $v === null || $v === '') ? $default : (string) $v;
};
$addShift = $db->prepare('INSERT IGNORE INTO shifts (name, start_time, end_time, grace_minutes, is_default) VALUES (:n, :s, :e, :g, :d)');
if ((int) $db->query('SELECT COUNT(*) FROM shifts')->fetchColumn() === 0) {
    $addShift->execute([
        ':n' => 'General Shift', ':s' => $setting('attendance.shift_start', '09:30'), ':e' => $setting('attendance.shift_end', '18:30'),
        ':g' => (int) $setting('attendance.grace_minutes', '15'), ':d' => 1,
    ]);
    foreach (json_decode($setting('attendance.shift_templates_json', '[]'), true) ?: [] as $t) {
        if (!empty($t['name']) && !empty($t['start_time']) && !empty($t['end_time'])) {
            $addShift->execute([':n' => mb_substr($t['name'], 0, 100), ':s' => $t['start_time'], ':e' => $t['end_time'], ':g' => (int) ($t['grace_minutes'] ?? 15), ':d' => 0]);
        }
    }
    echo "    + shifts seeded from current settings\n";
}
$addType = $db->prepare('INSERT IGNORE INTO leave_types (name, code, description, is_paid, annual_entitlement, encashable, credit_mode, active)
                         VALUES (:n, :c, :d, :p, :a, :e, :m, :act)');
foreach ([
    ['Casual Leave', 'CL', 'Short personal leave', 1, 12, 0, 'upfront', 1],
    ['Sick Leave', 'SL', 'Illness or medical appointments', 1, 10, 0, 'upfront', 1],
    ['Earned Leave', 'EL', 'Planned leave', 1, 15, 1, 'upfront', 1],
    ['Comp-Off', 'CO', 'Time off for working a holiday or week off', 1, 6, 0, 'upfront', 1],
    ['Loss of Pay', 'LOP', 'Unpaid leave', 0, 0, 0, 'manual', 1],
    // Entitlements for these are a company decision: created inactive for HR to configure.
    ['Maternity Leave', 'ML', 'Set entitlement and eligibility before activating', 1, 0, 0, 'manual', 0],
    ['Paternity Leave', 'PL', 'Set entitlement and eligibility before activating', 1, 0, 0, 'manual', 0],
] as [$n, $c, $d, $p, $a, $e, $m, $act]) {
    $addType->execute([':n' => $n, ':c' => $c, ':d' => $d, ':p' => $p, ':a' => $a, ':e' => $e, ':m' => $m, ':act' => $act]);
}

// ─── 6. Permissions ────────────────────────────────────────────────────────
// Separate modules on purpose: PermissionService::can() grants every action on 'attendance'
// and 'leave' to all operational roles, so those names cannot protect anything.
$matrix = [
    ['attendance_muster', 'view',    'View attendance muster, calendar and dashboard', ['hr' => 'all', 'analyst' => 'all', 'manager' => 'team', 'team_leader' => 'team']],
    ['attendance_muster', 'correct', 'Correct attendance in the muster',               ['hr' => 'all']],
    ['shift_roster',      'assign',  'Assign and change employee shifts',              ['hr' => 'all', 'manager' => 'team', 'team_leader' => 'team']],
    ['shift_roster',      'manage',  'Create and configure shifts',                    ['hr' => 'all']],
    ['week_offs',         'manage',  'Change employee week-offs',                      ['hr' => 'all']],
    ['holidays',          'manage',  'Manage the holiday calendar',                    ['hr' => 'all']],
    ['regularization',    'approve', 'Review late login and early logout requests',    ['hr' => 'all', 'manager' => 'team', 'team_leader' => 'team']],
    ['overtime',          'approve', 'Approve overtime',                               ['hr' => 'all', 'manager' => 'team', 'team_leader' => 'team']],
    ['attendance_policy', 'manage',  'Configure attendance deduction policy',          ['hr' => 'all']],
    ['leave_setup',       'manage',  'Configure leave types and credit leave',         ['hr' => 'all']],
];
$roleIds = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$findPerm = $db->prepare('SELECT permission_id FROM permissions WHERE permission_name = :n LIMIT 1');
$addPerm = $db->prepare('INSERT INTO permissions (permission_name, module, action, description) VALUES (:n, :m, :a, :d)');
$grant = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id, scope) VALUES (:r, :p, :s)');
foreach ($matrix as [$module, $action, $desc, $roles]) {
    $findPerm->execute([':n' => "{$module}.{$action}"]);
    $pid = (int) $findPerm->fetchColumn();
    if (!$pid) {
        $addPerm->execute([':n' => "{$module}.{$action}", ':m' => $module, ':a' => $action, ':d' => $desc]);
        $pid = (int) $db->lastInsertId();
    }
    foreach ($roles + ['admin' => 'all'] as $role => $scope) {
        if (isset($roleIds[$role])) {
            $grant->execute([':r' => $roleIds[$role], ':p' => $pid, ':s' => $scope]);
        }
    }
}
echo "  [OK] attendance, shift and leave management ready.\n";
