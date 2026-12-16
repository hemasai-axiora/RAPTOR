<?php
/**
 * Migration 0104 — Project Management + Hourly Task Check-ins
 *
 * Creates:
 *  - projects          : project header (manager, client, status, dates, hour budget)
 *  - project_members   : who works on a project
 *  - task_checkins     : hourly status updates an employee gives on an assigned task
 * Alters:
 *  - tasks.project_id                 : links existing Task Board tasks to a project (nullable, backward compatible)
 *  - timesheet_entries.task_id/is_auto: marks entries written automatically from check-ins
 *
 * Idempotent: every change is guarded by an existence check.
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$tableExists = function (PDO $db, string $table): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t");
    $stmt->execute([':t' => $table]);
    return (int) $stmt->fetchColumn() > 0;
};
$columnExists = function (PDO $db, string $table, string $column): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c");
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
};

// ─── 1. projects ───────────────────────────────────────────────────────────
if (!$tableExists($db, 'projects')) {
    $db->exec("CREATE TABLE projects (
        project_id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        code VARCHAR(20) NULL,
        client_name VARCHAR(150) NULL,
        description TEXT NULL,
        manager_user_id INT NULL,
        status ENUM('planning', 'active', 'on_hold', 'completed', 'cancelled') NOT NULL DEFAULT 'active',
        start_date DATE NULL,
        end_date DATE NULL,
        budget_hours DECIMAL(8,2) NULL,
        created_by_user_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_proj_status (status),
        INDEX idx_proj_manager (manager_user_id),
        CONSTRAINT fk_proj_manager FOREIGN KEY (manager_user_id) REFERENCES users (user_id) ON DELETE SET NULL,
        CONSTRAINT fk_proj_creator FOREIGN KEY (created_by_user_id) REFERENCES users (user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo "    + projects table created\n";
}

// ─── 2. project_members ────────────────────────────────────────────────────
if (!$tableExists($db, 'project_members')) {
    $db->exec("CREATE TABLE project_members (
        project_member_id INT AUTO_INCREMENT PRIMARY KEY,
        project_id INT NOT NULL,
        user_id INT NOT NULL,
        role_label VARCHAR(60) NULL,
        added_by_user_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_pm (project_id, user_id),
        INDEX idx_pm_user (user_id),
        CONSTRAINT fk_pm_project FOREIGN KEY (project_id) REFERENCES projects (project_id) ON DELETE CASCADE,
        CONSTRAINT fk_pm_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo "    + project_members table created\n";
}

// ─── 3. tasks.project_id ───────────────────────────────────────────────────
if (!$columnExists($db, 'tasks', 'project_id')) {
    $db->exec("ALTER TABLE tasks ADD COLUMN project_id INT NULL AFTER team_id, ADD INDEX idx_tasks_project (project_id)");
    echo "    + tasks.project_id added\n";
}

// ─── 4. task_checkins ──────────────────────────────────────────────────────
if (!$tableExists($db, 'task_checkins')) {
    $db->exec("CREATE TABLE task_checkins (
        checkin_id INT AUTO_INCREMENT PRIMARY KEY,
        task_id INT NOT NULL,
        project_id INT NULL,
        user_id INT NOT NULL,
        work_status ENUM('in_progress', 'blocked', 'completed') NOT NULL DEFAULT 'in_progress',
        progress_percent INT NOT NULL DEFAULT 0,
        minutes INT NOT NULL,
        note TEXT NOT NULL,
        source ENUM('prompt', 'manual') NOT NULL DEFAULT 'manual',
        timesheet_entry_id INT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_tc_user_time (user_id, created_at),
        INDEX idx_tc_task (task_id),
        INDEX idx_tc_project (project_id),
        CONSTRAINT fk_tc_task FOREIGN KEY (task_id) REFERENCES tasks (task_id) ON DELETE CASCADE,
        CONSTRAINT fk_tc_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo "    + task_checkins table created\n";
}

// ─── 5. timesheet_entries auto-link columns ────────────────────────────────
if ($tableExists($db, 'timesheet_entries')) {
    if (!$columnExists($db, 'timesheet_entries', 'task_id')) {
        $db->exec("ALTER TABLE timesheet_entries ADD COLUMN task_id INT NULL AFTER timesheet_id, ADD INDEX idx_te_task (task_id)");
        echo "    + timesheet_entries.task_id added\n";
    }
    if (!$columnExists($db, 'timesheet_entries', 'is_auto')) {
        $db->exec("ALTER TABLE timesheet_entries ADD COLUMN is_auto TINYINT(1) NOT NULL DEFAULT 0 AFTER billable");
        echo "    + timesheet_entries.is_auto added\n";
    }
} else {
    echo "    ! timesheet_entries missing — run 0103_timesheets first\n";
}

echo "  [OK] Projects & check-ins migration complete.\n";
