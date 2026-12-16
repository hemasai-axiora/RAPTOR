<?php
/**
 * Migration 0103 — Weekly Timesheets with Manager Approval
 *
 * Creates:
 *  - timesheets          : one header row per employee per ISO week (Mon–Sun)
 *  - timesheet_entries   : individual work log lines (date, project, task, details, minutes)
 *  - timesheet_approvals : immutable audit trail of submit / approve / reject actions
 *
 * Idempotent: every CREATE is guarded by an existence check.
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$tableExists = function (PDO $db, string $table): bool {
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t"
    );
    $stmt->execute([':t' => $table]);
    return (int) $stmt->fetchColumn() > 0;
};

// ─── 1. timesheets (weekly header) ─────────────────────────────────────────
if (!$tableExists($db, 'timesheets')) {
    $db->exec("CREATE TABLE timesheets (
        timesheet_id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        week_start DATE NOT NULL,
        week_end DATE NOT NULL,
        status ENUM('draft', 'submitted', 'approved', 'rejected') NOT NULL DEFAULT 'draft',
        total_minutes INT NOT NULL DEFAULT 0,
        employee_notes TEXT NULL,
        submitted_at DATETIME NULL,
        approver_id INT NULL,
        reviewed_at DATETIME NULL,
        manager_comments TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ts_user_week (user_id, week_start),
        INDEX idx_ts_status (status),
        CONSTRAINT fk_ts_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE,
        CONSTRAINT fk_ts_approver FOREIGN KEY (approver_id) REFERENCES users (user_id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo "    + timesheets table created\n";
}

// ─── 2. timesheet_entries (work log lines) ─────────────────────────────────
if (!$tableExists($db, 'timesheet_entries')) {
    $db->exec("CREATE TABLE timesheet_entries (
        entry_id INT AUTO_INCREMENT PRIMARY KEY,
        timesheet_id INT NOT NULL,
        work_date DATE NOT NULL,
        project VARCHAR(150) NOT NULL,
        task VARCHAR(200) NOT NULL,
        description TEXT NULL,
        minutes INT NOT NULL,
        billable TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_te_sheet_date (timesheet_id, work_date),
        CONSTRAINT fk_te_sheet FOREIGN KEY (timesheet_id) REFERENCES timesheets (timesheet_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo "    + timesheet_entries table created\n";
}

// ─── 3. timesheet_approvals (audit trail) ──────────────────────────────────
if (!$tableExists($db, 'timesheet_approvals')) {
    $db->exec("CREATE TABLE timesheet_approvals (
        timesheet_approval_id INT AUTO_INCREMENT PRIMARY KEY,
        timesheet_id INT NOT NULL,
        actor_id INT NOT NULL,
        action ENUM('submitted', 'approved', 'rejected') NOT NULL,
        comments TEXT NULL,
        ip_address VARCHAR(45) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_tsa_sheet (timesheet_id),
        CONSTRAINT fk_tsa_sheet FOREIGN KEY (timesheet_id) REFERENCES timesheets (timesheet_id) ON DELETE CASCADE,
        CONSTRAINT fk_tsa_actor FOREIGN KEY (actor_id) REFERENCES users (user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo "    + timesheet_approvals table created\n";
}

echo "  [OK] Timesheets migration complete.\n";
