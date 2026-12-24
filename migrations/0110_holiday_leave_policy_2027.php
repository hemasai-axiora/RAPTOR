<?php
/**
 * Migration 0110 — Holiday and Leave Policy 2027
 *
 * Every rule is dated: leave up to 31 December 2026 keeps its old types, quotas and checks.
 *  - 6 fixed holidays, 15 optional holidays to choose 6 from, 6 sick days, 6 paid days
 *  - Casual Leave, Earned Leave and Comp-Off end on 31 December 2026
 *  - probation end dates, for "no sick or paid leave during probation"
 *
 * The data step runs once (settings key leave.policy_2027), so HR's later changes are never undone.
 * Rollback: migrations/rollbacks/rollback_0110_holiday_leave_policy_2027.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$addColumn = function (string $table, string $column, string $ddl) use ($db): void {
    $s = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $s->execute([$table, $column]);
    if (!(int) $s->fetchColumn()) {
        $db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$ddl}");
        echo "    + {$table}.{$column}\n";
    }
};

// ─── 1. Columns ────────────────────────────────────────────────────────────
foreach ([
    'policy_from'            => "DATE NULL COMMENT 'Entitlement and rules apply to leave from this date'",
    'policy_to'              => "DATE NULL COMMENT 'Last day this type can be used'",
    'prior_entitlement'      => "DECIMAL(5,2) NULL COMMENT 'Days per year before policy_from; NULL = type did not exist'",
    'prorate'                => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Joiners get days in proportion to months of service'",
    'after_probation'        => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Cannot be used during probation'",
    'notice_days'            => 'INT NOT NULL DEFAULT 0',
    'emergency_allowed'      => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Notice can be skipped in an emergency'",
    'certificate_after_days' => "INT NOT NULL DEFAULT 0 COMMENT 'Document needed beyond this many consecutive days; 0 = never'",
    'backdate_days'          => "INT NOT NULL DEFAULT 0 COMMENT 'How many days late a request may be made'",
    'optional_holiday'       => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Only for dates in optional_holidays'",
] as $column => $ddl) {
    $addColumn('leave_types', $column, $ddl);
}
$addColumn('employee_leave_balances', 'service_months', "TINYINT NULL COMMENT 'Months of service behind the allocation'");
$addColumn('leave_requests', 'is_emergency', 'TINYINT(1) NOT NULL DEFAULT 0');
$addColumn('employees', 'probation_end_date', "DATE NULL COMMENT 'Last day of probation; NULL = joining date + default months'");
$addColumn('holidays', 'is_tentative', "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Depends on the sighting of the moon'");

// A separate table: a row in `holidays` is a day off for everyone in attendance, payroll and timesheets.
$db->exec("CREATE TABLE IF NOT EXISTS optional_holidays (
    optional_holiday_id INT AUTO_INCREMENT PRIMARY KEY,
    holiday_name VARCHAR(100) NOT NULL,
    holiday_date DATE NOT NULL,
    is_tentative TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_oh_date (holiday_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// ─── 2. Policy data (once) ─────────────────────────────────────────────────
if ((int) $db->query("SELECT COUNT(*) FROM settings WHERE setting_key = 'leave.policy_2027'")->fetchColumn()) {
    echo "  [OK] 2027 policy already loaded; HR settings left as they are.\n";
    return;
}
$run = function (string $sql, array $p = []) use ($db): PDOStatement { $s = $db->prepare($sql); $s->execute($p); return $s; };

$db->beginTransaction();
try {
    // 2027 holidays entered earlier are replaced by the policy's list. They are kept in the setting for rollback.
    $replaced = $run('SELECT holiday_name, holiday_date FROM holidays WHERE YEAR(holiday_date) = 2027')->fetchAll(PDO::FETCH_ASSOC);
    $run('DELETE FROM holidays WHERE YEAR(holiday_date) = 2027');
    foreach ([
        ['2027-01-15', 'Pongal / Sankranti', 0], ['2027-01-26', 'Republic Day', 0], ['2027-03-10', 'Eid-ul-Fitr', 1],
        ['2027-04-07', 'Ugadi', 0], ['2027-06-02', 'Telangana Formation Day', 0], ['2027-10-29', 'Diwali', 0],
    ] as [$date, $name, $moon]) {
        $run('INSERT INTO holidays (holiday_date, holiday_name, is_tentative) VALUES (?,?,?)', [$date, $name, $moon]);
    }
    foreach ([
        ['2027-01-01', "New Year's Day", 0], ['2027-01-14', 'Bhogi', 0], ['2027-03-11', 'Day after Eid-ul-Fitr', 1],
        ['2027-03-23', 'Holi', 0], ['2027-03-26', 'Good Friday', 0], ['2027-04-14', 'Ambedkar Jayanti', 0],
        ['2027-04-15', 'Sri Rama Navami', 0], ['2027-05-17', 'Bakrid', 1], ['2027-08-02', 'Bonalu', 0],
        ['2027-08-13', 'Varalakshmi Vratham', 0], ['2027-08-17', 'Raksha Bandhan', 0], ['2027-08-26', 'Sri Krishna Ashtami', 0],
        ['2027-10-07', 'Durga Ashtami', 0], ['2027-10-08', 'Maha Navami', 0], ['2027-12-24', 'Christmas Eve', 0],
    ] as [$date, $name, $moon]) {
        $run('INSERT IGNORE INTO optional_holidays (holiday_date, holiday_name, is_tentative) VALUES (?,?,?)', [$date, $name, $moon]);
    }

    $run("UPDATE leave_types SET policy_to = '2026-12-31' WHERE name IN ('Casual Leave', 'Earned Leave', 'Comp-Off')");

    $code = function (string $wanted) use ($run): string {
        for ($c = $wanted; $run('SELECT COUNT(*) FROM leave_types WHERE code = ?', [$c])->fetchColumn(); $c .= 'X') { }
        return $c;
    };
    foreach (['Sick Leave' => 'SL', 'Paid Leave' => 'PDL', 'Optional Holiday' => 'OH'] as $name => $c) {
        if (!$run('SELECT COUNT(*) FROM leave_types WHERE name = ?', [$name])->fetchColumn()) {
            $run('INSERT INTO leave_types (name, code, is_paid, annual_entitlement) VALUES (?,?,1,0)', [$name, $code($c)]);
        } elseif ($name === 'Sick Leave') {
            $run("UPDATE leave_types SET prior_entitlement = annual_entitlement WHERE name = 'Sick Leave'");
        }
    }
    $common = "policy_from = '2027-01-01', policy_to = NULL, annual_entitlement = 6, monthly_entitlement = 0, credit_mode = 'upfront', credit_from = NULL,
               max_accumulation = 0, min_service_months = 0, applicable_categories = 'Full-time', encashable = 0, active = 1";
    $run("UPDATE leave_types SET {$common}, description = 'Illness. Medical certificate needed for more than 2 consecutive days', prorate = 1, after_probation = 1,
          certificate_after_days = 2, backdate_days = 7, carry_forward = 0, max_carry_forward = 0, max_consecutive_days = 0 WHERE name = 'Sick Leave'");
    // Unused paid leave carries forward "as applicable law requires"; HR sets the limit in Leave Setup.
    $run("UPDATE leave_types SET {$common}, description = 'Planned leave. Apply 15 days ahead, except in emergencies', prorate = 1, after_probation = 1,
          notice_days = 15, emergency_allowed = 1, carry_forward = 1, max_carry_forward = 60 WHERE name = 'Paid Leave'");
    $run("UPDATE leave_types SET {$common}, description = 'Choose up to 6 dates from the optional holiday list, 15 days ahead', optional_holiday = 1,
          notice_days = 15, min_days = 1, max_consecutive_days = 1, carry_forward = 0, max_carry_forward = 0 WHERE name = 'Optional Holiday'");

    // Balances for 2027 that were opened early still hold the old quotas. Days already used or requested stay covered.
    $note = 'Holiday and Leave Policy 2027';
    $old = $run("SELECT * FROM employee_leave_balances WHERE leave_year >= 2027 AND leave_type_name IN ('Casual Leave', 'Earned Leave', 'Comp-Off', 'Sick Leave')")->fetchAll(PDO::FETCH_OBJ);
    foreach ($old as $b) {
        $sick = $b->leave_type_name === 'Sick Leave';
        $new = $sick ? 6.0 : min((float) $b->allocated_days, (float) $b->consumed_days + (float) $b->pending_days);
        // service_months = 12 is corrected for joiners the next time the balance is read.
        $run('UPDATE employee_leave_balances SET allocated_days = ?, service_months = ? WHERE id = ?', [$new, $sick ? 12 : null, $b->id]);
        if (abs($new - (float) $b->allocated_days) > 0.001) {
            $run("INSERT INTO employee_leave_transactions (user_id, leave_type_name, transaction_type, days, remarks) VALUES (?,?,'Manual Adjustment',?,?)",
                [$b->user_id, $b->leave_type_name, $new - (float) $b->allocated_days, $note]);
        }
    }
    $run("DELETE FROM employee_leave_balances WHERE leave_year >= 2027 AND leave_type_name IN ('Casual Leave', 'Earned Leave', 'Comp-Off')
          AND allocated_days = 0 AND carried_forward_days = 0 AND consumed_days = 0 AND pending_days = 0");

    $run("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('leave.probation_months', '3')");
    $run("INSERT INTO settings (setting_key, setting_value) VALUES ('leave.policy_2027', ?)", [json_encode(['replaced_holidays' => $replaced])]);
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    throw $e;
}

foreach ($replaced as $r) { echo "    - replaced earlier 2027 holiday {$r['holiday_date']} {$r['holiday_name']}\n"; }
$open = $run("SELECT leave_request_id, leave_type FROM leave_requests WHERE to_date >= '2027-01-01' AND status IN ('pending_manager', 'pending_hr', 'approved')
              AND leave_type IN ('Casual Leave', 'Earned Leave', 'Comp-Off')")->fetchAll(PDO::FETCH_OBJ);
foreach ($open as $r) { echo "    ! request #{$r->leave_request_id} uses {$r->leave_type} in 2027, which has ended: ask HR to review it\n"; }
echo "  [OK] Holiday and Leave Policy 2027 ready.\n";
