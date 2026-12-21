<?php
/**
 * Migration 0107 — Role-based performance scoring profiles
 *
 * Every department is now scored on what its job actually is, instead of one sales-centric weight set:
 *   sales / default, digital_marketing, it, hiring, internship, manager.
 *
 * Creates:
 *  - scoring_profiles         : one row per scoring profile (admin-editable)
 *  - scoring_profile_weights  : weight % per (profile, component)
 * Alters:
 *  - teams.scoring_profile_id            : which profile a team's members are scored with
 *  - employees.scoring_profile_id        : per-employee override (wins over team / role)
 *  - performance_scores.scoring_profile_id, profile_rank and the new component columns
 *    (task, ontime, checkin, hiring, review, team), plus 'daily' in the period enum.
 *
 * Idempotent: every change is guarded by an existence check.
 * Rollback: migrations/rollbacks/rollback_0107_role_based_performance_scoring.sql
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

// ─── 1. scoring_profiles ───────────────────────────────────────────────────
if (!$tableExists($db, 'scoring_profiles')) {
    $db->exec("CREATE TABLE scoring_profiles (
        profile_id INT AUTO_INCREMENT PRIMARY KEY,
        profile_key VARCHAR(50) NOT NULL UNIQUE,
        name VARCHAR(100) NOT NULL,
        description VARCHAR(255) NULL,
        is_default TINYINT(1) NOT NULL DEFAULT 0,
        is_manager TINYINT(1) NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "    + scoring_profiles table created\n";
}

// ─── 2. scoring_profile_weights ────────────────────────────────────────────
if (!$tableExists($db, 'scoring_profile_weights')) {
    $db->exec("CREATE TABLE scoring_profile_weights (
        profile_id INT NOT NULL,
        weight_key VARCHAR(50) NOT NULL,
        weight_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (profile_id, weight_key),
        CONSTRAINT fk_spw_profile FOREIGN KEY (profile_id) REFERENCES scoring_profiles (profile_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    echo "    + scoring_profile_weights table created\n";
}

// ─── 3. Seed profiles + default weights ────────────────────────────────────
// Sales/default starts from whatever the admin had configured in the legacy scoring_weights table.
$legacy = [];
if ($tableExists($db, 'scoring_weights')) {
    foreach ($db->query('SELECT weight_key, weight_percent FROM scoring_weights')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $legacy[$row['weight_key']] = (float) $row['weight_percent'];
    }
}
$salesWeights = $legacy ?: [
    'attendance' => 10, 'punctuality' => 8, 'activity' => 12, 'target' => 18, 'lead' => 10,
    'followup' => 10, 'conversion' => 10, 'revenue' => 10, 'meeting' => 6, 'demo' => 6,
];

$profiles = [
    'sales' => ['Sales / Default', 'Sales & CRM roles: leads, follow-ups, conversions, revenue. Used when no other profile applies.', 1, 0, $salesWeights],
    'digital_marketing' => ['Digital Marketing', 'Marketing team: task delivery, on-time execution, logged work hours, lead generation.', 0, 0, [
        'attendance' => 15, 'punctuality' => 10, 'task' => 25, 'ontime' => 15, 'checkin' => 15, 'activity' => 10, 'lead' => 10,
    ]],
    'it' => ['IT Team', 'Engineering / IT: task completion, on-time delivery, logged work hours, manager review.', 0, 0, [
        'attendance' => 15, 'punctuality' => 10, 'task' => 30, 'ontime' => 20, 'checkin' => 20, 'review' => 5,
    ]],
    'hiring' => ['Hiring Team', 'Recruiters: candidates sourced, interviews run, hires closed.', 0, 0, [
        'attendance' => 15, 'punctuality' => 10, 'hiring' => 40, 'task' => 15, 'activity' => 10, 'review' => 10,
    ]],
    'internship' => ['Internship', 'Interns (employment type = Intern): attendance, learning tasks and mentor review.', 0, 0, [
        'attendance' => 25, 'punctuality' => 15, 'task' => 25, 'checkin' => 15, 'review' => 20,
    ]],
    'manager' => ['Managers', 'Manager / team leader roles: scored mainly on their team\'s average. Visible to admins only.', 0, 1, [
        'attendance' => 10, 'punctuality' => 5, 'team' => 50, 'task' => 10, 'ontime' => 10, 'review' => 15,
    ]],
];

$findProfile = $db->prepare('SELECT profile_id FROM scoring_profiles WHERE profile_key = :k');
$insProfile = $db->prepare('INSERT INTO scoring_profiles (profile_key, name, description, is_default, is_manager) VALUES (:k, :n, :d, :def, :mgr)');
$insWeight = $db->prepare('INSERT IGNORE INTO scoring_profile_weights (profile_id, weight_key, weight_percent) VALUES (:p, :k, :w)');
$profileIds = [];
foreach ($profiles as $key => [$name, $desc, $isDefault, $isManager, $weights]) {
    $findProfile->execute([':k' => $key]);
    $id = $findProfile->fetchColumn();
    if ($id === false) {
        $insProfile->execute([':k' => $key, ':n' => $name, ':d' => $desc, ':def' => $isDefault, ':mgr' => $isManager]);
        $id = (int) $db->lastInsertId();
        foreach ($weights as $wk => $wv) {
            $insWeight->execute([':p' => $id, ':k' => $wk, ':w' => $wv]);
        }
        echo "    + scoring profile '{$key}' seeded\n";
    }
    $profileIds[$key] = (int) $id;
}

// ─── 4. teams.scoring_profile_id / employees.scoring_profile_id ────────────
if (!$columnExists($db, 'teams', 'scoring_profile_id')) {
    $db->exec("ALTER TABLE teams ADD COLUMN scoring_profile_id INT NULL, ADD INDEX idx_teams_scoring_profile (scoring_profile_id)");
    echo "    + teams.scoring_profile_id added\n";

    // Best-effort auto-mapping by team name; admins can change it in Performance → Scoring Profiles.
    $map = [
        'digital_marketing' => "LOWER(name) LIKE '%marketing%' OR LOWER(name) LIKE '%digital%'",
        'hiring'            => "LOWER(name) LIKE '%hiring%' OR LOWER(name) LIKE '%recruit%' OR LOWER(name) LIKE '%talent%'",
        'it'                => "LOWER(name) = 'it' OR LOWER(name) LIKE 'it %' OR LOWER(name) LIKE '% it' OR LOWER(name) LIKE '%developer%' OR LOWER(name) LIKE '%engineering%' OR LOWER(name) LIKE '%tech%'",
        'internship'        => "LOWER(name) LIKE '%intern%'",
    ];
    foreach ($map as $key => $cond) {
        $stmt = $db->prepare(sprintf('UPDATE teams SET scoring_profile_id = :p WHERE scoring_profile_id IS NULL AND (%s)', $cond));
        $stmt->execute([':p' => $profileIds[$key]]);
        if ($stmt->rowCount() > 0) {
            echo "    = {$stmt->rowCount()} team(s) mapped to '{$key}'\n";
        }
    }
}
if (!$columnExists($db, 'employees', 'scoring_profile_id')) {
    $db->exec("ALTER TABLE employees ADD COLUMN scoring_profile_id INT NULL, ADD INDEX idx_emp_scoring_profile (scoring_profile_id)");
    echo "    + employees.scoring_profile_id added\n";
}

// ─── 5. performance_scores additions ───────────────────────────────────────
$db->exec("ALTER TABLE performance_scores MODIFY COLUMN period ENUM('daily','weekly','monthly') NOT NULL DEFAULT 'weekly'");

if (!$columnExists($db, 'performance_scores', 'scoring_profile_id')) {
    $db->exec("ALTER TABLE performance_scores
        ADD COLUMN scoring_profile_id INT NULL AFTER user_id,
        ADD COLUMN profile_rank INT NULL AFTER team_rank,
        ADD INDEX idx_perf_profile (scoring_profile_id, period, start_date, end_date)");
    echo "    + performance_scores.scoring_profile_id / profile_rank added\n";
}
foreach (['task', 'ontime', 'checkin', 'hiring', 'review', 'team'] as $component) {
    $col = $component . '_score';
    if (!$columnExists($db, 'performance_scores', $col)) {
        $db->exec("ALTER TABLE performance_scores ADD COLUMN {$col} DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER demo_score");
        echo "    + performance_scores.{$col} added\n";
    }
}

echo "  [OK] role-based performance scoring ensured.\n";
