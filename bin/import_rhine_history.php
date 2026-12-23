<?php
/**
 * Idempotent importer for historical active-employee Attendance (login/logout)
 * and Timesheet history from the Rhine database CSV exports.
 *
 * Usage:
 *   php bin/import_rhine_history.php [--dir="/path/to/Rhine database"] [--dry-run]
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/config/config.php';
require_once dirname(__DIR__) . '/app/core/Database.php';

$dir = dirname(__DIR__) . '/Rhine database';
$dryRun = false;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--dir=')) {
        $dir = substr($arg, 6);
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    }
}

$attCsv = rtrim($dir, "/\\") . '/attendance_login_logout.csv';
$tsCsv  = rtrim($dir, "/\\") . '/timesheets.csv';
if (!is_file($attCsv) || !is_file($tsCsv)) {
    fwrite(STDERR, "Missing CSV files in: {$dir}\n");
    exit(1);
}

$db = Database::getInstance()->getConnection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Map only present ACTIVE employees by employee_code and lowercase email.
$activeMap = [];
$stmtUsers = $db->query(
    "SELECT u.user_id, LOWER(TRIM(u.email)) AS email, UPPER(TRIM(COALESCE(e.employee_code, ''))) AS emp_code
     FROM users u
     LEFT JOIN employees e ON e.user_id = u.user_id
     WHERE u.status = 'active'"
);
foreach ($stmtUsers->fetchAll(PDO::FETCH_ASSOC) as $u) {
    $uid = (int) $u['user_id'];
    if ($u['emp_code'] !== '') { $activeMap['code:' . $u['emp_code']] = $uid; }
    if ($u['email'] !== '') { $activeMap['mail:' . $u['email']] = $uid; }
}

$resolveUid = static function (string $empCode, string $email) use ($activeMap): int {
    $c = strtoupper(trim($empCode));
    if ($c !== '' && isset($activeMap['code:' . $c])) { return $activeMap['code:' . $c]; }
    $m = strtolower(trim($email));
    if ($m !== '' && isset($activeMap['mail:' . $m])) { return $activeMap['mail:' . $m]; }
    return 0;
};

if (!$dryRun) { $db->beginTransaction(); }

try {
    // 1. Attendance (login/logout) — insert only if (user_id, work_date) does not already exist.
    $attCheck = $db->prepare('SELECT attendance_id FROM attendance WHERE user_id = ? AND work_date = ? LIMIT 1');
    $attInsert = $db->prepare(
        'INSERT INTO attendance (
            user_id, work_date, login_at, logout_at,
            login_lat, login_lng, logout_lat, logout_lng, login_accuracy_m, logout_accuracy_m,
            login_ip, logout_ip, worked_minutes, elapsed_minutes, break_minutes,
            status, attendance_status, remarks, is_manual
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,0)'
    );

    $attInserted = 0;
    $attSkippedExisting = 0;
    $attSkippedInactive = 0;
    if (($h = fopen($attCsv, 'r')) !== false) {
        fgetcsv($h); // header
        while (($r = fgetcsv($h)) !== false) {
            if (count($r) < 9) { continue; }
            $uid = $resolveUid((string) $r[2], (string) $r[4]);
            if ($uid <= 0) { $attSkippedInactive++; continue; }

            $workDate = trim((string) $r[5]);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) { continue; }

            $attCheck->execute([$uid, $workDate]);
            if ($attCheck->fetchColumn()) { $attSkippedExisting++; continue; }

            $loginAt  = trim((string) $r[6]) ?: null;
            $logoutAt = trim((string) $r[7]) ?: null;
            $durHrs   = trim((string) $r[8]);
            $workedMin = 0;
            if ($durHrs !== '' && is_numeric($durHrs) && (float) $durHrs > 0) {
                $workedMin = (int) round((float) $durHrs * 60);
            } elseif ($loginAt && $logoutAt) {
                $workedMin = max(0, (int) round((strtotime($logoutAt) - strtotime($loginAt)) / 60));
            }
            $status = ($logoutAt && $workedMin > 0 && $workedMin < 270) ? 'half_day' : 'present';

            if (!$dryRun) {
                $attInsert->execute([
                    $uid,
                    $workDate,
                    $loginAt,
                    $logoutAt,
                    trim((string) ($r[11] ?? '')) !== '' ? (float) $r[11] : null,
                    trim((string) ($r[12] ?? '')) !== '' ? (float) $r[12] : null,
                    trim((string) ($r[14] ?? '')) !== '' ? (float) $r[14] : null,
                    trim((string) ($r[15] ?? '')) !== '' ? (float) $r[15] : null,
                    trim((string) ($r[13] ?? '')) !== '' ? (int) round((float) $r[13]) : null,
                    trim((string) ($r[16] ?? '')) !== '' ? (int) round((float) $r[16]) : null,
                    trim((string) ($r[9] ?? '')) ?: null,
                    trim((string) ($r[10] ?? '')) ?: null,
                    $workedMin,
                    $workedMin,
                    $status,
                    'Approved',
                    'Imported from Rhine',
                ]);
            }
            $attInserted++;
        }
        fclose($h);
    }

    // 2. Timesheets & Timesheet Entries — group by Monday-Sunday week, deduplicate entries.
    $tsFind = $db->prepare('SELECT timesheet_id, status FROM timesheets WHERE user_id = ? AND week_start = ? LIMIT 1');
    $tsCreate = $db->prepare(
        'INSERT INTO timesheets (user_id, week_start, week_end, status, total_minutes, submitted_at, created_at)
         VALUES (?, ?, ?, ?, 0, ?, ?)'
    );
    $entryExists = $db->prepare(
        'SELECT entry_id FROM timesheet_entries WHERE timesheet_id = ? AND work_date = ? AND minutes = ? AND COALESCE(description, "") = ? LIMIT 1'
    );
    $entryInsert = $db->prepare(
        'INSERT INTO timesheet_entries (timesheet_id, work_date, project, task, description, minutes, billable, is_auto, created_at)
         VALUES (?, ?, ?, ?, ?, ?, 1, 0, ?)'
    );

    $tsHeadersCreated = 0;
    $tsEntriesInserted = 0;
    $tsSkippedExisting = 0;
    $tsSkippedInactive = 0;
    $touchedTimesheets = [];
    $weekCache = [];

    if (($h = fopen($tsCsv, 'r')) !== false) {
        fgetcsv($h); // header
        while (($r = fgetcsv($h)) !== false) {
            if (count($r) < 10) { continue; }
            $uid = $resolveUid((string) $r[2], (string) $r[4]);
            if ($uid <= 0) { $tsSkippedInactive++; continue; }

            $workDate = trim((string) $r[6]);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) { continue; }

            $minutes = max(0, (int) round((float) $r[7] * 60));
            $rawDesc = trim((string) $r[8]);
            $task = 'General';
            $desc = $rawDesc;
            if (preg_match('/^\[Task:\s*([^\]]+)\]\s*(.*)$/s', $rawDesc, $m)) {
                $task = mb_substr(trim($m[1]), 0, 200) ?: 'General';
                $desc = trim($m[2]) ?: $task;
            }
            $rawStatus = strtolower(trim((string) $r[9]));
            $tsStatus = $rawStatus === 'approved' ? 'approved' : 'submitted';
            $createdAt = trim((string) ($r[10] ?? '')) ?: ($workDate . ' 18:00:00');

            $dt = new DateTimeImmutable($workDate);
            $dow = (int) $dt->format('N');
            $weekStart = $dt->modify('-' . ($dow - 1) . ' days')->format('Y-m-d');
            $weekEnd   = $dt->modify('+' . (7 - $dow) . ' days')->format('Y-m-d');
            $wkKey = $uid . '|' . $weekStart;

            if (!isset($weekCache[$wkKey])) {
                $tsFind->execute([$uid, $weekStart]);
                $tid = (int) $tsFind->fetchColumn();
                if ($tid <= 0 && !$dryRun) {
                    $tsCreate->execute([$uid, $weekStart, $weekEnd, $tsStatus, $createdAt, $createdAt]);
                    $tid = (int) $db->lastInsertId();
                    $tsHeadersCreated++;
                } elseif ($tid <= 0) {
                    $tid = -1;
                    $tsHeadersCreated++;
                }
                $weekCache[$wkKey] = $tid;
            }
            $tid = $weekCache[$wkKey];

            if ($tid > 0) {
                $entryExists->execute([$tid, $workDate, $minutes, $desc]);
                if ($entryExists->fetchColumn()) {
                    $tsSkippedExisting++;
                    continue;
                }
            }

            if (!$dryRun) {
                $entryInsert->execute([$tid, $workDate, 'Rhine History', $task, $desc, $minutes, $createdAt]);
                $touchedTimesheets[$tid] = true;
            }
            $tsEntriesInserted++;
        }
        fclose($h);
    }

    if (!$dryRun && $touchedTimesheets) {
        $recalc = $db->prepare(
            'UPDATE timesheets SET total_minutes = (SELECT COALESCE(SUM(minutes), 0) FROM timesheet_entries WHERE timesheet_id = ?) WHERE timesheet_id = ?'
        );
        foreach (array_keys($touchedTimesheets) as $tid) {
            $recalc->execute([$tid, $tid]);
        }
    }

    if (!$dryRun) { $db->commit(); }

    echo sprintf(
        "%sAttendance: inserted=%d, skipped_existing=%d, skipped_inactive=%d\nTimesheets: headers_created=%d, entries_inserted=%d, skipped_existing=%d, skipped_inactive=%d\n",
        $dryRun ? "[DRY-RUN] " : "",
        $attInserted, $attSkippedExisting, $attSkippedInactive,
        $tsHeadersCreated, $tsEntriesInserted, $tsSkippedExisting, $tsSkippedInactive
    );
} catch (Throwable $e) {
    if (!$dryRun && $db->inTransaction()) { $db->rollBack(); }
    fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
    exit(1);
}
