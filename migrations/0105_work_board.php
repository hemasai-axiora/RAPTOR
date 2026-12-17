<?php
/**
 * Migration 0105 — Work Board (Kanban for projects, teams and individual tasks)
 *
 * Alters:
 *  - projects.team_id     : a project can be handed to a whole team; every team member sees its board
 *  - tasks.board_status   : finer Kanban column (backlog / todo / in_progress / in_review / done).
 *                           tasks.status stays the source of truth for the rest of Raptor and is kept in sync.
 * Creates:
 *  - task_activity        : per-task timeline (created, moved, assigned, commented) that drives the
 *                           live board animations and the issue side panel.
 *
 * Idempotent: every change is guarded by an existence check.
 * Rollback: migrations/rollbacks/rollback_0105_work_board.sql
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

// ─── 1. projects.team_id ───────────────────────────────────────────────────
if (!$columnExists($db, 'projects', 'team_id')) {
    $db->exec("ALTER TABLE projects ADD COLUMN team_id INT NULL AFTER manager_user_id, ADD INDEX idx_proj_team (team_id)");
    echo "    + projects.team_id added\n";
}

// ─── 2. tasks.board_status ─────────────────────────────────────────────────
if (!$columnExists($db, 'tasks', 'board_status')) {
    $db->exec("ALTER TABLE tasks ADD COLUMN board_status ENUM('backlog', 'todo', 'in_progress', 'in_review', 'done') NULL AFTER status");
    // Seed from the legacy status so existing tasks land in the right column.
    $db->exec("UPDATE tasks SET board_status = CASE status
                   WHEN 'completed' THEN 'done'
                   WHEN 'in_progress' THEN 'in_progress'
                   ELSE 'todo' END
               WHERE board_status IS NULL");
    echo "    + tasks.board_status added and seeded\n";
}

// ─── 3. task_activity ──────────────────────────────────────────────────────
if (!$tableExists($db, 'task_activity')) {
    $db->exec("CREATE TABLE task_activity (
        activity_id INT AUTO_INCREMENT PRIMARY KEY,
        task_id INT NOT NULL,
        project_id INT NULL,
        user_id INT NULL,
        kind ENUM('created', 'status', 'assigned', 'comment', 'priority') NOT NULL,
        from_value VARCHAR(60) NULL,
        to_value VARCHAR(60) NULL,
        body TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ta_task (task_id, activity_id),
        INDEX idx_ta_project (project_id, activity_id),
        CONSTRAINT fk_ta_task FOREIGN KEY (task_id) REFERENCES tasks (task_id) ON DELETE CASCADE,
        CONSTRAINT fk_ta_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    echo "    + task_activity table created\n";
}

echo "  [OK] Work Board migration complete.\n";
