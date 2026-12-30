<?php
/**
 * Raptor CRM — Employee Conversion Service (Sprint 8)
 * -------------------------------------------------------------------------
 * Manages 1-click transaction-safe conversion of accepted candidates into
 * permanent Raptor HRMS employees with strict idempotency guarantees.
 */

declare(strict_types=1);

require_once __DIR__ . '/ApplicationStageService.php';
require_once __DIR__ . '/RequisitionService.php';

class EmployeeConversionService {

    /**
     * Generate standard employee code: EMP-YYYY-XXXXX
     */
    public function generateEmployeeCode(PDO $db): string {
        $year = date('Y');
        $prefix = "EMP-{$year}-";

        $stmt = $db->query("
            SELECT employee_code 
            FROM employees 
            WHERE employee_code LIKE '{$prefix}%' 
            ORDER BY employee_id DESC 
            LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $seq = 1;
        if ($row && preg_match('/-(\d+)$/', (string)$row['employee_code'], $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        $taken = $db->prepare('SELECT 1 FROM employees WHERE employee_code = :code');
        while (true) {
            $code = sprintf('%s%05d', $prefix, $seq++);
            $taken->execute([':code' => $code]);
            if (!$taken->fetchColumn()) {
                return $code;
            }
        }
    }

    /** Columns differ between installations, so only the ones that exist are written. */
    private function columns(PDO $db, string $table): array {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        return $db->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_COLUMN);
    }

    private function insert(PDO $db, string $table, array $values): int {
        $values = array_intersect_key($values, array_flip($this->columns($db, $table)));
        $names = array_keys($values);
        $db->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $names) . ') VALUES (:' . implode(', :', $names) . ')')->execute($values);
        return (int) $db->lastInsertId();
    }

    /** The offer describes a place ("Bengaluru", "Remote"); HR records only know Office, Remote or Hybrid. */
    private function workLocation(string $value): string {
        foreach (['remote' => 'Remote', 'hybrid' => 'Hybrid'] as $word => $location) {
            if (stripos($value, $word) !== false) {
                return $location;
            }
        }
        return 'Office';
    }

    /**
     * Check if a candidate application is ready for conversion to HRMS employee.
     */
    public function canConvertApplication(PDO $db, int $applicationId): array {
        $stmt = $db->prepare("
            SELECT a.*, c.is_blacklisted, c.first_name, c.last_name,
                   o.offer_id, o.status AS offer_status, o.annual_ctc
            FROM recruitment_applications a
            JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
            LEFT JOIN recruitment_offers o ON a.application_id = o.application_id AND o.status = 'accepted'
            WHERE a.application_id = :id
        ");
        $stmt->execute([':id' => $applicationId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$app) {
            return ['can_convert' => false, 'reason' => "Application #{$applicationId} not found."];
        }

        if (!empty($app['converted_employee_id'])) {
            return ['can_convert' => false, 'reason' => "Candidate is already converted to Employee #{$app['converted_employee_id']}."];
        }

        if ((int)$app['is_blacklisted'] === 1) {
            return ['can_convert' => false, 'reason' => "Candidate profile is blacklisted."];
        }

        if (empty($app['offer_id']) || $app['offer_status'] !== 'accepted') {
            return ['can_convert' => false, 'reason' => "Candidate does not have an accepted offer on record."];
        }

        return [
            'can_convert' => true,
            'application' => $app
        ];
    }

    /**
     * Convert an accepted candidate into a permanent Raptor HRMS employee.
     * Strictly idempotent: if called multiple times, creates 0 duplicate records.
     *
     * @param PDO $db
     * @param int $applicationId
     * @param array $overrides Manual override parameters (e.g. employee_code, designation)
     * @param int $actorUserId HR executor user ID
     * @return array Conversion result
     */
    public function convertCandidateToEmployee(
        PDO $db,
        int $applicationId,
        array $overrides = [],
        int $actorUserId = 1
    ): array {
        // Idempotency Check: if already converted, return immediately!
        $stmtCheck = $db->prepare("SELECT converted_employee_id, current_stage FROM recruitment_applications WHERE application_id = :id");
        $stmtCheck->execute([':id' => $applicationId]);
        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            throw new RuntimeException("Application #{$applicationId} not found.");
        }

        if (!empty($existing['converted_employee_id'])) {
            $existingEmpId = (int)$existing['converted_employee_id'];
            return [
                'success'           => true,
                'already_converted' => true,
                'employee_id'       => $existingEmpId,
                'message'           => "Idempotency Guard: Candidate was already converted to Employee #{$existingEmpId}."
            ];
        }

        // Validate readiness
        $check = $this->canConvertApplication($db, $applicationId);
        if (!$check['can_convert']) {
            throw new RuntimeException("Cannot convert candidate: " . $check['reason']);
        }

        $appData = $check['application'];

        // Fetch full offer details
        $stmtOff = $db->prepare("SELECT * FROM recruitment_offers WHERE offer_id = :oid");
        $stmtOff->execute([':oid' => $appData['offer_id']]);
        $offer = $stmtOff->fetch(PDO::FETCH_ASSOC);

        // Fetch candidate details
        $stmtCand = $db->prepare("SELECT * FROM recruitment_candidates WHERE candidate_id = :cid");
        $stmtCand->execute([':cid' => $appData['candidate_id']]);
        $cand = $stmtCand->fetch(PDO::FETCH_ASSOC);

        $db->beginTransaction();
        try {
            // 1. Resolve or Create User Account in users table
            $pick = static fn(string $key, $default) => trim((string) ($overrides[$key] ?? '')) !== '' ? trim((string) $overrides[$key]) : $default;

            $stmtUser = $db->prepare("SELECT user_id FROM users WHERE LOWER(TRIM(email)) = :email LIMIT 1");
            $stmtUser->execute([':email' => strtolower(trim($cand['email']))]);
            $userId = $stmtUser->fetchColumn();

            if (!$userId) {
                // An ordinary employee account: never fall back to a role with wider access
                $roleId = $db->query("SELECT role_id FROM roles WHERE role_name IN ('employee', 'staff') ORDER BY role_id LIMIT 1")->fetchColumn()
                    ?: $db->query("SELECT role_id FROM roles WHERE role_name NOT IN ('admin', 'ceo', 'hr', 'finance', 'manager') ORDER BY role_id DESC LIMIT 1")->fetchColumn();
                if (!$roleId) {
                    throw new RuntimeException('There is no Employee role to give the new account.');
                }

                // Without a temporary password nobody can sign in until the password is reset.
                $password = (string) ($overrides['temporary_password'] ?? '');
                if ($password !== '' && strlen($password) < 8) {
                    throw new InvalidArgumentException('The temporary password needs at least 8 characters.');
                }
                $userId = $this->insert($db, 'users', [
                    'name'                 => trim("{$cand['first_name']} {$cand['last_name']}"),
                    'email'                => strtolower(trim($cand['email'])),
                    'role_id'              => (int) $roleId,
                    'password'             => password_hash($password !== '' ? $password : bin2hex(random_bytes(24)), PASSWORD_BCRYPT, ['cost' => 10]),
                    'status'               => 'active',
                    'force_password_reset' => 1
                ]);
            } else {
                $userId = (int)$userId;
                $stmtDup = $db->prepare('SELECT employee_code FROM employees WHERE user_id = :uid');
                $stmtDup->execute([':uid' => $userId]);
                if ($existingCode = $stmtDup->fetchColumn()) {
                    throw new RuntimeException("This person already has an employee record ({$existingCode}).");
                }
            }

            // 2. Generate Employee Code & Prepare Employee Profile. Blank boxes fall back to the offer.
            $empCode = $pick('employee_code', null) ?? $this->generateEmployeeCode($db);
            $stmtCode = $db->prepare('SELECT 1 FROM employees WHERE employee_code = :code');
            $stmtCode->execute([':code' => $empCode]);
            if ($stmtCode->fetchColumn()) {
                throw new InvalidArgumentException("Employee code {$empCode} is already in use.");
            }

            $jobTitle    = $pick('job_title', $offer['job_title']);
            $department  = $pick('department', $offer['department']);
            $location    = $pick('work_location', (string) $offer['work_location']);
            $empType     = $pick('employment_type', $offer['employment_type'] ?? 'full_time');
            $joiningDate = $pick('date_of_joining', $offer['proposed_joining_date']);
            $managerId   = !empty($offer['reporting_manager_id']) ? (int) $offer['reporting_manager_id'] : null;
            // Employee records and payroll hold a monthly amount; the screen passes it in explicitly.
            $salary      = (float) $pick('monthly_salary', $offer['annual_ctc'] ?? 0.0);

            $onMysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';

            // 3. Insert into employees table
            $newEmployeeId = $this->insert($db, 'employees', [
                'user_id'              => $userId,
                'employee_code'        => $empCode,
                'department'           => $department,
                'job_title'            => $jobTitle,
                'hire_date'            => $joiningDate,
                'date_of_joining'      => $joiningDate,
                'phone_number'         => mb_substr((string) $cand['phone'], 0, 20),
                'salary'               => $salary,
                'work_location'        => $onMysql ? $this->workLocation((string) $location) : $location,
                'employment_type'      => ['full_time' => 'Full-time', 'part_time' => 'Part-time', 'contract' => 'Contract', 'internship' => 'Intern'][$empType] ?? $empType,
                'pf_applicable'        => !empty($overrides['pf_applicable']) ? 1 : 0,
                'reporting_manager_id' => $managerId,
                'status'               => 'active'
            ]);

            // The probation agreed in the offer decides when sick and paid leave become available.
            if (isset($offer['probation_period_months']) && !empty($joiningDate)) {
                try {
                    require_once dirname(__DIR__, 2) . '/models/LeavePolicy.php';
                    $months = (int)$offer['probation_period_months'];
                    $ends = $months > 0
                        ? LeavePolicy::probationEnd((object)['joined' => $joiningDate], $months)
                        : date('Y-m-d', strtotime($joiningDate . ' -1 day'));
                    $db->prepare('UPDATE employees SET probation_end_date = :ends WHERE employee_id = :id')->execute([':ends' => $ends, ':id' => $newEmployeeId]);
                } catch (Throwable $e) {
                    error_log('Probation date not stored: ' . $e->getMessage()); // column arrives with migration 0110
                }
            }

            // 4. Update recruitment_applications: set converted_employee_id and current_stage = 'hired'
            $stmtAppUp = $db->prepare("
                UPDATE recruitment_applications 
                SET converted_employee_id = :empid, 
                    current_stage = 'hired', 
                    stage_updated_at = CURRENT_TIMESTAMP, 
                    updated_at = CURRENT_TIMESTAMP
                WHERE application_id = :aid
            ");
            $stmtAppUp->execute([
                ':empid' => $newEmployeeId,
                ':aid'   => $applicationId
            ]);

            // 5. Insert stage history audit
            $stmtStage = $db->prepare("
                INSERT INTO recruitment_application_stages (
                    application_id, from_stage, to_stage, actor_user_id, reason_code, comments, created_at
                ) VALUES (
                    :aid, :from_stage, 'hired', :uid, 'CONVERTED_TO_EMPLOYEE', :comments, CURRENT_TIMESTAMP
                )
            ");
            $stmtStage->execute([
                ':aid'        => $applicationId,
                ':from_stage' => $appData['current_stage'] ?? 'offer_accepted',
                ':uid'        => $actorUserId,
                ':comments'   => "Converted to permanent employee #{$empCode}."
            ]);

            // 6. Record note in candidate profile
            $stmtNote = $db->prepare("
                INSERT INTO recruitment_candidate_notes (
                    candidate_id, application_id, author_user_id, note_text, is_confidential, created_at
                ) VALUES (
                    :cid, :aid, :uid, :note, 0, CURRENT_TIMESTAMP
                )
            ");
            $stmtNote->execute([
                ':cid'  => (int)$cand['candidate_id'],
                ':aid'  => $applicationId,
                ':uid'  => $actorUserId,
                ':note' => "Candidate successfully converted to permanent employee #{$empCode} ({$jobTitle}) by User #{$actorUserId}."
            ]);

            // The requisition becomes partially filled or filled
            $stmtReq = $db->prepare('SELECT requisition_id FROM recruitment_jobs WHERE job_id = :jid');
            $stmtReq->execute([':jid' => (int) $appData['job_id']]);
            RequisitionService::recordHire($db, (int) $stmtReq->fetchColumn());

            // 7. Enqueue welcome notification in recruitment_queue
            $payload = json_encode([
                'employee_id'    => $newEmployeeId,
                'application_id' => $applicationId,
                'employee_code'  => $empCode,
                'user_id'        => $userId,
                'employee_name'  => trim("{$cand['first_name']} {$cand['last_name']}"),
                'employee_email' => $cand['email'],
                'job_title'      => $jobTitle,
                'department'     => $department,
                'joining_date'   => $joiningDate
            ]);

            $stmtQ = $db->prepare("
                INSERT INTO recruitment_queue (job_type, payload_json, status, scheduled_at, created_at)
                VALUES ('employee_welcome', :payload, 'pending', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
            ");
            $stmtQ->execute([':payload' => $payload]);

            $db->commit();

            return [
                'success'           => true,
                'already_converted' => false,
                'employee_id'       => $newEmployeeId,
                'employee_code'     => $empCode,
                'user_id'           => $userId,
                'application_id'    => $applicationId,
                'status'            => 'hired'
            ];
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}

