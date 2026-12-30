<?php
/**
 * Raptor CRM — Offer Management & Salary Protection Service (Sprint 7)
 * -------------------------------------------------------------------------
 * Manages compensation package building, budget overrun checking, versioned
 * offer letters, salary confidentiality masking, and candidate responses.
 */

declare(strict_types=1);

require_once __DIR__ . '/OfferApprovalService.php';
require_once __DIR__ . '/ApplicationStageService.php';
require_once __DIR__ . '/RecruitmentScope.php';

class OfferService {

    private OfferApprovalService $approvalService;

    public function __construct(?OfferApprovalService $approvalService = null) {
        $this->approvalService = $approvalService ?? new OfferApprovalService();
    }

    /**
     * Generate unique offer reference code: OFF-YYYY-XXXXX
     */
    public function generateOfferCode(PDO $db): string {
        $year = date('Y');
        $prefix = "OFF-{$year}-";

        $stmt = $db->query("
            SELECT offer_code 
            FROM recruitment_offers 
            WHERE offer_code LIKE '{$prefix}%' 
            ORDER BY offer_id DESC 
            LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $seq = 1;
        if ($row && preg_match('/-(\d+)$/', $row['offer_code'], $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return sprintf('%s%05d', $prefix, $seq);
    }

    /** An application can only have one of these at a time. */
    public const OPEN_STATUSES = ['draft', 'pending_approval', 'changes_requested', 'approved', 'released', 'viewed', 'accepted'];

    /**
     * Check the terms of an offer. Throws with a message for the person filling the form.
     */
    private function validateTerms(array $t): void {
        foreach (['job_title' => 'Job title', 'department' => 'Department', 'work_location' => 'Work location'] as $field => $label) {
            if ($t[$field] === '') {
                throw new InvalidArgumentException("{$label} is required.");
            }
        }
        if ($t['annual_ctc'] <= 0 || $t['fixed_salary'] <= 0) {
            throw new InvalidArgumentException("Annual CTC and Fixed Base Salary must be greater than zero.");
        }
        if ($t['variable_pay'] < 0 || $t['joining_bonus'] < 0) {
            throw new InvalidArgumentException('Variable pay and joining bonus cannot be negative.');
        }
        if ($t['fixed_salary'] + $t['variable_pay'] > $t['annual_ctc']) {
            throw new InvalidArgumentException('Fixed salary plus variable pay is more than the annual CTC.');
        }
        if (!in_array($t['employment_type'], ['full_time', 'part_time', 'contract', 'internship'], true)) {
            throw new InvalidArgumentException('Please choose a valid employment type.');
        }
        foreach (['proposed_joining_date' => 'joining date', 'offer_expiry_date' => 'offer expiry date'] as $field => $label) {
            $date = DateTime::createFromFormat('Y-m-d', $t[$field]);
            if (!$date || $date->format('Y-m-d') !== $t[$field]) {
                throw new InvalidArgumentException("Please enter a valid {$label}.");
            }
        }
        if ($t['offer_expiry_date'] < date('Y-m-d')) {
            throw new InvalidArgumentException('The offer expiry date has already passed.');
        }
        if ($t['proposed_joining_date'] < date('Y-m-d')) {
            throw new InvalidArgumentException('The joining date has already passed.');
        }
        if ($t['probation_period_months'] < 0 || $t['probation_period_months'] > 24 || $t['notice_period_days'] < 0 || $t['notice_period_days'] > 365) {
            throw new InvalidArgumentException('Probation can be up to 24 months and notice up to 365 days.');
        }
    }

    /**
     * Correct an offer that was sent back for changes, and send it through approval again from the first step.
     */
    public function reviseOffer(PDO $db, int $offerId, array $data, int $actorUserId): array {
        $stmt = $db->prepare('SELECT o.*, r.max_salary, r.budget_allocated FROM recruitment_offers o
                              JOIN recruitment_applications a ON a.application_id = o.application_id
                              JOIN recruitment_jobs j ON j.job_id = a.job_id
                              JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id
                              WHERE o.offer_id = :id');
        $stmt->execute([':id' => $offerId]);
        $offer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$offer) {
            throw new RuntimeException('Offer not found.');
        }
        if ($offer['status'] !== 'changes_requested') {
            throw new RuntimeException('Only an offer that was sent back for changes can be edited.');
        }
        $terms = [
            'job_title'               => trim((string) ($data['job_title'] ?? $offer['job_title'])),
            'department'              => trim((string) ($data['department'] ?? $offer['department'])),
            'work_location'           => trim((string) ($data['work_location'] ?? $offer['work_location'])),
            'employment_type'         => (string) ($data['employment_type'] ?? $offer['employment_type']),
            'annual_ctc'              => (float) ($data['annual_ctc'] ?? $offer['annual_ctc']),
            'fixed_salary'            => (float) ($data['fixed_salary'] ?? $offer['fixed_salary']),
            'variable_pay'            => (float) ($data['variable_pay'] ?? $offer['variable_pay']),
            'joining_bonus'           => (float) ($data['joining_bonus'] ?? $offer['joining_bonus']),
            'proposed_joining_date'   => trim((string) ($data['proposed_joining_date'] ?? $offer['proposed_joining_date'])),
            'offer_expiry_date'       => trim((string) ($data['offer_expiry_date'] ?? $offer['offer_expiry_date'])),
            'probation_period_months' => (int) ($data['probation_period_months'] ?? $offer['probation_period_months']),
            'notice_period_days'      => (int) ($data['notice_period_days'] ?? $offer['notice_period_days']),
        ];
        $this->validateTerms($terms);
        $terms['reporting_manager_id'] = !empty($data['reporting_manager_id']) ? (int) $data['reporting_manager_id'] : null;

        $db->beginTransaction();
        try {
            $set = implode(', ', array_map(static fn($f) => "{$f} = :{$f}", array_keys($terms)));
            $params = [':id' => $offerId];
            foreach ($terms as $field => $value) {
                $params[":{$field}"] = $value;
            }
            $db->prepare("UPDATE recruitment_offers SET {$set}, version_number = version_number + 1, status = 'pending_approval',
                          decision_reason = NULL, updated_at = CURRENT_TIMESTAMP WHERE offer_id = :id")->execute($params);
            $db->prepare('DELETE FROM recruitment_offer_approvals WHERE offer_id = :id')->execute([':id' => $offerId]);
            $chain = $this->approvalService->initializeApprovalChain($db, $offerId, $terms['annual_ctc'],
                $offer['max_salary'] !== null ? (float) $offer['max_salary'] : null,
                $offer['budget_allocated'] !== null ? (float) $offer['budget_allocated'] : null);
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return ['success' => true, 'offer_id' => $offerId, 'status' => 'pending_approval', 'steps_count' => $chain['steps_count']];
    }

    /**
     * Take back an offer that has not been accepted or declined. The candidate returns to the final interview stage.
     */
    public function withdrawOffer(PDO $db, int $offerId, string $reason, int $actorUserId): void {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Please say why the offer is being withdrawn.');
        }
        $stmt = $db->prepare('SELECT o.status, o.offer_code, o.application_id, a.current_stage FROM recruitment_offers o
                              JOIN recruitment_applications a ON a.application_id = o.application_id WHERE o.offer_id = :id');
        $stmt->execute([':id' => $offerId]);
        $offer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$offer || !in_array($offer['status'], ['draft', 'pending_approval', 'changes_requested', 'approved', 'released', 'viewed', 'expired'], true)) {
            throw new RuntimeException('This offer can no longer be withdrawn.');
        }
        $db->beginTransaction();
        try {
            $db->prepare("UPDATE recruitment_offers SET status = 'withdrawn', decision_reason = :reason, updated_at = CURRENT_TIMESTAMP WHERE offer_id = :id")
               ->execute([':reason' => $reason, ':id' => $offerId]);
            if (in_array($offer['current_stage'], ['offer_preparation', 'offer_approved', 'offer_released'], true)) {
                (new ApplicationStageService())->transitionStage($db, (int) $offer['application_id'], 'final_interview', $actorUserId,
                    'OFFER_WITHDRAWN', "Offer {$offer['offer_code']} withdrawn: {$reason}");
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Create a formal job offer with compensation breakdown and approval workflow.
     */
    public function createOffer(PDO $db, array $data, int $creatorUserId): array {
        $applicationId = (int)($data['application_id'] ?? 0);
        if ($applicationId <= 0) {
            throw new InvalidArgumentException("A valid application ID is required.");
        }

        // Fetch application, candidate, and requisition budget parameters
        $stmtApp = $db->prepare("
            SELECT a.*, c.first_name, c.last_name, c.email,
                   j.title AS default_job_title, j.department AS default_department,
                   j.location AS default_location,
                   r.requisition_id, r.requisition_code, r.max_salary, r.budget_allocated
            FROM recruitment_applications a
            JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
            JOIN recruitment_jobs j ON a.job_id = j.job_id
            JOIN recruitment_requisitions r ON j.requisition_id = r.requisition_id
            WHERE a.application_id = :id
        ");
        $stmtApp->execute([':id' => $applicationId]);
        $app = $stmtApp->fetch(PDO::FETCH_ASSOC);

        if (!$app) {
            throw new RuntimeException("Application #{$applicationId} not found.");
        }

        $jobTitle    = trim((string)($data['job_title'] ?? $app['default_job_title']));
        $department  = trim((string)($data['department'] ?? $app['default_department']));
        $location    = trim((string)($data['work_location'] ?? $app['default_location']));
        $annualCtc   = (float)($data['annual_ctc'] ?? 0.0);
        $fixedSalary = (float)($data['fixed_salary'] ?? 0.0);
        $variablePay = (float)($data['variable_pay'] ?? 0.0);
        $bonus       = (float)($data['joining_bonus'] ?? 0.0);

        $joiningDate = trim((string)($data['proposed_joining_date'] ?? ''));
        $expiryDate  = trim((string)($data['offer_expiry_date'] ?? ''));

        if (empty($joiningDate) || empty($expiryDate)) {
            throw new InvalidArgumentException("Proposed joining date and offer expiry date are required.");
        }

        $probationMonths = (int)($data['probation_period_months'] ?? 3);
        $noticeDays      = (int)($data['notice_period_days'] ?? 30);
        $this->validateTerms([
            'job_title' => $jobTitle, 'department' => $department, 'work_location' => $location,
            'employment_type' => (string)($data['employment_type'] ?? 'full_time'),
            'annual_ctc' => $annualCtc, 'fixed_salary' => $fixedSalary, 'variable_pay' => $variablePay, 'joining_bonus' => $bonus,
            'proposed_joining_date' => $joiningDate, 'offer_expiry_date' => $expiryDate,
            'probation_period_months' => $probationMonths, 'notice_period_days' => $noticeDays
        ]);
        if (in_array($app['current_stage'], ['hired', 'rejected', 'withdrawn'], true)) {
            throw new InvalidArgumentException('This application is closed. Reopen it on the pipeline board before making an offer.');
        }
        $marks = implode(',', array_fill(0, count(self::OPEN_STATUSES), '?'));
        $stmtOpen = $db->prepare("SELECT offer_code FROM recruitment_offers WHERE application_id = ? AND status IN ({$marks}) LIMIT 1");
        $stmtOpen->execute(array_merge([$applicationId], self::OPEN_STATUSES));
        if ($openCode = $stmtOpen->fetchColumn()) {
            throw new InvalidArgumentException("This candidate already has an open offer ({$openCode}).");
        }
        $offerCode       = $this->generateOfferCode($db);

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("
                INSERT INTO recruitment_offers (
                    offer_code, application_id, version_number, job_title, department,
                    reporting_manager_id, work_location, employment_type,
                    annual_ctc, fixed_salary, variable_pay, joining_bonus, currency,
                    proposed_joining_date, offer_expiry_date, probation_period_months, notice_period_days,
                    status, created_by, created_at, updated_at
                ) VALUES (
                    :code, :aid, 1, :title, :dept,
                    :mgr, :loc, :etype,
                    :ctc, :fixed, :var, :bonus, 'INR',
                    :jdate, :edate, :prob, :notice,
                    'pending_approval', :uid, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
                )
            ");
            $stmt->execute([
                ':code'   => $offerCode,
                ':aid'    => $applicationId,
                ':title'  => $jobTitle,
                ':dept'   => $department,
                ':mgr'    => !empty($data['reporting_manager_id']) ? (int)$data['reporting_manager_id'] : null,
                ':loc'    => $location,
                ':etype'  => $data['employment_type'] ?? 'full_time',
                ':ctc'    => $annualCtc,
                ':fixed'  => $fixedSalary,
                ':var'    => $variablePay,
                ':bonus'  => $bonus,
                ':jdate'  => $joiningDate,
                ':edate'  => $expiryDate,
                ':prob'   => $probationMonths,
                ':notice' => $noticeDays,
                ':uid'    => $creatorUserId
            ]);

            $offerId = (int)$db->lastInsertId();

            // Initialize multi-tier approval chain with budget overrun check
            $chainResult = $this->approvalService->initializeApprovalChain(
                $db,
                $offerId,
                $annualCtc,
                $app['max_salary'] !== null ? (float)$app['max_salary'] : null,
                $app['budget_allocated'] !== null ? (float)$app['budget_allocated'] : null
            );

            // Advance application stage to 'offer_preparation'
            $stageService = new ApplicationStageService();
            $stageService->transitionStage(
                $db,
                $applicationId,
                'offer_preparation',
                $creatorUserId,
                'OFFER_GENERATED',
                "Generated offer #{$offerCode}."
            );

            $db->commit();

            return [
                'success'        => true,
                'offer_id'       => $offerId,
                'offer_code'     => $offerCode,
                'status'         => 'pending_approval',
                'is_over_budget' => $chainResult['is_over_budget'],
                'steps_count'    => $chainResult['steps_count']
            ];
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Release an approved offer to the candidate.
     */
    public function releaseOffer(PDO $db, int $offerId, int $actorUserId): array {
        $offer = $this->getOfferById($db, $offerId, 'hr');
        if (!$offer) {
            throw new RuntimeException("Offer #{$offerId} not found.");
        }

        if ($offer['status'] !== 'approved') {
            throw new InvalidArgumentException("Offer #{$offerId} cannot be released until all approvals are completed (Current status: '{$offer['status']}').");
        }
        if ($offer['offer_expiry_date'] < date('Y-m-d')) {
            throw new InvalidArgumentException('The offer expiry date has passed. Withdraw this offer and create a new one.');
        }

        $db->beginTransaction();
        try {
            // Update offer status
            $db->prepare("UPDATE recruitment_offers SET status = 'released', updated_at = CURRENT_TIMESTAMP WHERE offer_id = :id")->execute([':id' => $offerId]);

            // Transition application stage to 'offer_released'
            $stageService = new ApplicationStageService();
            $stageService->transitionStage(
                $db,
                (int)$offer['application_id'],
                'offer_released',
                $actorUserId,
                'OFFER_RELEASED_TO_CANDIDATE',
                "Offer #{$offer['offer_code']} released to candidate."
            );

            // Enqueue candidate offer email
            $payload = json_encode([
                'offer_id'         => $offerId,
                'offer_code'       => $offer['offer_code'],
                'candidate_name'   => "{$offer['first_name']} {$offer['last_name']}",
                'candidate_email'  => $offer['candidate_email'],
                'job_title'        => $offer['job_title'],
                'annual_ctc'       => (float)$offer['annual_ctc'],
                'joining_date'     => $offer['proposed_joining_date'],
                'offer_expiry_date'=> $offer['offer_expiry_date']
            ]);

            $stmtQ = $db->prepare("
                INSERT INTO recruitment_queue (job_type, payload_json, status, scheduled_at, created_at)
                VALUES ('offer_released', :payload, 'pending', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
            ");
            $stmtQ->execute([':payload' => $payload]);

            $db->commit();

            return [
                'success'    => true,
                'offer_id'   => $offerId,
                'status'     => 'released'
            ];
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Record candidate acceptance or decline of an offer.
     */
    public function candidateResponse(
        PDO $db,
        int $offerId,
        string $decision,
        ?string $reason = null
    ): array {
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['accepted', 'declined'], true)) {
            throw new InvalidArgumentException("Candidate response decision must be 'accepted' or 'declined'.");
        }

        $offer = $this->getOfferById($db, $offerId, 'hr');
        if (!$offer) {
            throw new RuntimeException("Offer #{$offerId} not found.");
        }

        if ($offer['status'] !== 'released') {
            throw new InvalidArgumentException("Offer #{$offerId} must be in 'released' status to record candidate response (Current: '{$offer['status']}').");
        }
        if ($decision === 'accepted' && $offer['offer_expiry_date'] < date('Y-m-d')) {
            throw new InvalidArgumentException('This offer expired on ' . date('d M Y', strtotime($offer['offer_expiry_date'])) . ' and can no longer be accepted.');
        }

        $db->beginTransaction();
        try {
            $stageService = new ApplicationStageService();

            if ($decision === 'accepted') {
                $db->prepare("UPDATE recruitment_offers SET status = 'accepted', accepted_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE offer_id = :id")
                   ->execute([':id' => $offerId]);

                $stageService->transitionStage(
                    $db,
                    (int)$offer['application_id'],
                    'offer_accepted',
                    null,
                    'CANDIDATE_ACCEPTED_OFFER',
                    "Candidate formally accepted offer on " . date('Y-m-d H:i:s')
                );
            } else {
                $stmtDec = $db->prepare("
                    UPDATE recruitment_offers 
                    SET status = 'declined', declined_at = CURRENT_TIMESTAMP, decision_reason = :reason, updated_at = CURRENT_TIMESTAMP
                    WHERE offer_id = :id
                ");
                $stmtDec->execute([
                    ':reason' => $reason ?? 'Candidate declined offer',
                    ':id'     => $offerId
                ]);

                $stageService->transitionStage(
                    $db,
                    (int)$offer['application_id'],
                    'offer_declined',
                    null,
                    'CANDIDATE_DECLINED_OFFER',
                    $reason ?? 'Candidate declined offer'
                );
            }

            $db->commit();

            return [
                'success'  => true,
                'offer_id' => $offerId,
                'decision' => $decision,
                'status'   => $decision
            ];
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Fetch offer record with salary confidentiality protection.
     */
    public function getOfferById(
        PDO $db,
        int $offerId,
        string $requestingRole = 'employee'
    ): ?array {
        $stmt = $db->prepare("
            SELECT o.*, 
                   a.candidate_id, a.job_id, a.application_code, a.current_stage,
                   c.first_name, c.last_name, c.email AS candidate_email, c.phone AS candidate_phone, c.candidate_code,
                   j.title AS requisition_job_title, j.department AS requisition_department,
                   u.name AS creator_name
            FROM recruitment_offers o
            JOIN recruitment_applications a ON o.application_id = a.application_id
            JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
            JOIN recruitment_jobs j ON a.job_id = j.job_id
            LEFT JOIN users u ON o.created_by = u.user_id
            WHERE o.offer_id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $offerId]);
        $offer = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$offer) {
            return null;
        }

        // Apply Salary Confidentiality Masking
        $canViewSalary = in_array(strtolower($requestingRole), ['admin', 'ceo', 'hr', 'hr_manager', 'finance'], true);
        if (!$canViewSalary) {
            $offer['annual_ctc']       = null;
            $offer['fixed_salary']     = null;
            $offer['variable_pay']     = null;
            $offer['joining_bonus']    = null;
            $offer['is_salary_masked'] = true;
        } else {
            $offer['is_salary_masked'] = false;
        }

        // Attach approval steps
        $offer['approvals'] = $this->approvalService->getApprovals($db, $offerId);

        return $offer;
    }

    /**
     * List all offers across requisitions with optional filters.
     */
    public function listOffers(
        PDO $db,
        array $filters = [],
        string $requestingRole = 'employee',
        ?array $scopeUserIds = null
    ): array {
        $conditions = [RecruitmentScope::requisition($scopeUserIds)];
        $params = [];

        if (!empty($filters['status'])) {
            $conditions[] = "o.status = :status";
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['department'])) {
            $conditions[] = "o.department = :dept";
            $params[':dept'] = $filters['department'];
        }

        $whereSql = implode(' AND ', $conditions);

        $stmt = $db->prepare("
            SELECT o.*, 
                   c.first_name, c.last_name, c.candidate_code,
                   (SELECT ap.approver_role FROM recruitment_offer_approvals ap
                    WHERE ap.offer_id = o.offer_id AND ap.status = 'pending' ORDER BY ap.step_number LIMIT 1) AS waiting_for
            FROM recruitment_offers o
            JOIN recruitment_applications a ON o.application_id = a.application_id
            JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
            JOIN recruitment_jobs j ON a.job_id = j.job_id
            JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id
            WHERE {$whereSql}
            ORDER BY o.offer_id DESC
        ");
        $stmt->execute($params);
        $offers = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $canViewSalary = in_array(strtolower($requestingRole), ['admin', 'ceo', 'hr', 'hr_manager', 'finance'], true);
        if (!$canViewSalary) {
            foreach ($offers as &$off) {
                $off['annual_ctc']       = null;
                $off['fixed_salary']     = null;
                $off['variable_pay']     = null;
                $off['joining_bonus']    = null;
                $off['is_salary_masked'] = true;
            }
        }

        return $offers;
    }

    /**
     * Generate HTML printable offer letter document.
     */
    public function generateOfferLetterHtml(array $offer, array $candidate, string $companyName = 'Raptor CRM Enterprise'): string {
        $esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        foreach (['offer_code', 'job_title', 'department', 'work_location', 'proposed_joining_date', 'offer_expiry_date'] as $field) {
            $offer[$field] = $esc($offer[$field] ?? '');
        }
        $candidate['first_name'] = $esc($candidate['first_name'] ?? '');
        $candidate['last_name'] = $esc($candidate['last_name'] ?? '');
        $companyName = $esc($companyName);
        $ctcStr = !empty($offer['is_salary_masked']) ? '[RESTRICTED CONFIDENTIAL]' : '₹ ' . number_format((float)($offer['annual_ctc'] ?? 0), 2);
        $fixedStr = !empty($offer['is_salary_masked']) ? '[RESTRICTED]' : '₹ ' . number_format((float)($offer['fixed_salary'] ?? 0), 2);

        return "
        <div style='font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 800px; margin: 0 auto; padding: 40px; border: 1px solid #e0e0e0;'>
            <div style='text-align: center; border-bottom: 2px solid #0d6efd; padding-bottom: 20px; margin-bottom: 30px;'>
                <h1 style='color: #0d6efd; margin: 0;'>{$companyName}</h1>
                <p style='color: #666; margin: 5px 0 0 0;'>Official Letter of Employment Offer</p>
            </div>
            
            <p><strong>Date:</strong> " . date('F d, Y') . "</p>
            <p><strong>Offer Reference:</strong> {$offer['offer_code']}</p>
            
            <p>Dear <strong>{$candidate['first_name']} {$candidate['last_name']}</strong>,</p>
            
            <p>We are pleased to offer you the position of <strong>{$offer['job_title']}</strong> in our <strong>{$offer['department']}</strong> department at <strong>{$companyName}</strong>.</p>
            
            <h3 style='color: #0d6efd; border-bottom: 1px solid #ddd; padding-bottom: 5px;'>Compensation Terms</h3>
            <table style='width: 100%; border-collapse: collapse; margin-bottom: 20px;'>
                <tr><td style='padding: 8px 0; border-bottom: 1px solid #f0f0f0;'><strong>Total Cost to Company (Annual CTC):</strong></td><td style='text-align: right; font-weight: bold;'>{$ctcStr}</td></tr>
                <tr><td style='padding: 8px 0; border-bottom: 1px solid #f0f0f0;'><strong>Fixed Annual Base Salary:</strong></td><td style='text-align: right;'>{$fixedStr}</td></tr>
                <tr><td style='padding: 8px 0; border-bottom: 1px solid #f0f0f0;'><strong>Work Location:</strong></td><td style='text-align: right;'>{$offer['work_location']}</td></tr>
                <tr><td style='padding: 8px 0; border-bottom: 1px solid #f0f0f0;'><strong>Proposed Joining Date:</strong></td><td style='text-align: right; color: #0d6efd; font-weight: bold;'>{$offer['proposed_joining_date']}</td></tr>
                <tr><td style='padding: 8px 0; border-bottom: 1px solid #f0f0f0;'><strong>Offer Valid Until:</strong></td><td style='text-align: right;'>{$offer['offer_expiry_date']}</td></tr>
            </table>
            
            <p>Please review and sign this offer letter prior to the offer expiry date.</p>
            
            <div style='margin-top: 50px; display: flex; justify-content: space-between;'>
                <div>
                    <p style='margin: 0;'>____________________________</p>
                    <p style='margin: 5px 0 0 0;'><strong>Authorized Signatory</strong><br>{$companyName}</p>
                </div>
                <div>
                    <p style='margin: 0;'>____________________________</p>
                    <p style='margin: 5px 0 0 0;'><strong>Candidate Acceptance</strong><br>{$candidate['first_name']} {$candidate['last_name']}</p>
                </div>
            </div>
        </div>
        ";
    }
}

