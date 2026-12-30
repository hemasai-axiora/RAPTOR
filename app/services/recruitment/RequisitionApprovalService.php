<?php
/**
 * Raptor CRM — Requisition Approval Service (Sprint 2)
 * -----------------------------------------------------------------------------------
 * Manages multi-level approval chains, segregation of duties, and decision states.
 */

declare(strict_types=1);

class RequisitionApprovalService {

    /**
     * Initializes the multi-step approval chain for a requisition.
     */
    public function initializeApprovalChain(PDO $db, int $requisitionId, array $requisitionData): array {
        // Step 1: Department Head
        // Step 2: HR Manager
        // Step 3: Finance Director / CEO (if high budget or urgent priority)
        $steps = [
            [1, 'department_head'],
            [2, 'hr_manager']
        ];

        $maxSalary = (float) ($requisitionData['max_salary'] ?? 0);
        $priority  = (string) ($requisitionData['hiring_priority'] ?? 'medium');

        if ($maxSalary >= 1500000 || $priority === 'urgent') {
            $steps[] = [3, 'finance'];
        }

        $stmtIns = $db->prepare("
            INSERT INTO recruitment_requisition_approvals 
            (requisition_id, step_number, approver_role, status, created_at)
            VALUES (:req_id, :step, :role, 'pending', CURRENT_TIMESTAMP)
        ");

        $createdSteps = [];
        foreach ($steps as [$stepNum, $roleName]) {
            $stmtIns->execute([
                ':req_id' => $requisitionId,
                ':step'   => $stepNum,
                ':role'   => $roleName
            ]);
            $createdSteps[] = ['step_number' => $stepNum, 'approver_role' => $roleName, 'status' => 'pending'];
        }

        return $createdSteps;
    }

    /**
     * May this person decide this approval step?
     */
    public static function canAction(array $step, string $userRole, int $userId): bool {
        if (in_array($userRole, ['admin', 'ceo'], true)) {
            return true;
        }
        if (!empty($step['approver_id']) && (int) $step['approver_id'] === $userId) {
            return true;
        }
        return in_array($userRole, [
            'department_head' => ['manager', 'team_leader', 'hr'],
            'hr_manager'      => ['hr'],
            'finance'         => ['finance'],
        ][$step['approver_role']] ?? [], true);
    }

    /**
     * Whoever raised a requisition cannot also decide its department head step; admin and CEO stand above that.
     */
    public static function isOwnRequest(array $step, array $requisition, string $userRole, int $userId): bool {
        return ($step['approver_role'] ?? '') === 'department_head'
            && (int) ($requisition['created_by'] ?? 0) === $userId
            && !in_array($userRole, ['admin', 'ceo'], true);
    }

    /**
     * Actions an approval step (approve, reject, changes_requested).
     */
    public function actionApproval(
        PDO $db,
        int $requisitionId,
        int $userId,
        string $userRole,
        string $decision,
        ?string $comments = null,
        ?string $ipAddress = null
    ): array {
        if (!in_array($decision, ['approved', 'rejected', 'changes_requested'], true)) {
            throw new InvalidArgumentException("Invalid approval decision: {$decision}");
        }

        // A rejected or withdrawn requisition can still hold later pending steps; they must not revive it.
        $stmtStatus = $db->prepare('SELECT status FROM recruitment_requisitions WHERE requisition_id = :id');
        $stmtStatus->execute([':id' => $requisitionId]);
        if ($stmtStatus->fetchColumn() !== 'pending_approval') {
            throw new RuntimeException('This requisition is not waiting for approval.');
        }
        if ($decision !== 'approved' && trim((string) $comments) === '') {
            throw new InvalidArgumentException('Please say why, so the requester knows what to do next.');
        }

        // Fetch current active pending step
        $stmtCurr = $db->prepare("
            SELECT approval_id, step_number, approver_role, approver_id 
            FROM recruitment_requisition_approvals
            WHERE requisition_id = :req_id AND status = 'pending'
            ORDER BY step_number ASC
            LIMIT 1
        ");
        $stmtCurr->execute([':req_id' => $requisitionId]);
        $currentStep = $stmtCurr->fetch(PDO::FETCH_ASSOC);

        if (!$currentStep) {
            throw new RuntimeException("No pending approval steps found for requisition #{$requisitionId}.");
        }

        // Verify authorization for this step
        if (!self::canAction($currentStep, $userRole, $userId)) {
            $waitingFor = ucwords(str_replace('_', ' ', (string) $currentStep['approver_role']));
            throw new RuntimeException("This step is waiting for the {$waitingFor}; your role cannot decide it.");
        }

        // Action the current step
        $stmtUpdate = $db->prepare("
            UPDATE recruitment_requisition_approvals
            SET status = :decision,
                comments = :comments,
                actioned_by = :uid,
                actioned_at = CURRENT_TIMESTAMP,
                ip_address = :ip
            WHERE approval_id = :aid
        ");
        $stmtUpdate->execute([
            ':decision' => $decision,
            ':comments' => $comments,
            ':uid'      => $userId,
            ':ip'       => $ipAddress,
            ':aid'      => (int) $currentStep['approval_id']
        ]);

        $newRequisitionStatus = 'pending_approval';

        if ($decision === 'rejected') {
            $newRequisitionStatus = 'rejected';
        } elseif ($decision === 'changes_requested') {
            $newRequisitionStatus = 'changes_requested';
        } else {
            // Check if more pending steps remain
            $stmtRem = $db->prepare("
                SELECT COUNT(*) FROM recruitment_requisition_approvals
                WHERE requisition_id = :req_id AND status = 'pending'
            ");
            $stmtRem->execute([':req_id' => $requisitionId]);
            $remaining = (int) $stmtRem->fetchColumn();

            if ($remaining === 0) {
                $newRequisitionStatus = 'approved';
            }
        }

        // Update requisition status
        $stmtReq = $db->prepare("
            UPDATE recruitment_requisitions 
            SET status = :status, updated_at = CURRENT_TIMESTAMP 
            WHERE requisition_id = :req_id
        ");
        $stmtReq->execute([
            ':status' => $newRequisitionStatus,
            ':req_id' => $requisitionId
        ]);

        return [
            'success'               => true,
            'actioned_step'         => $currentStep['step_number'],
            'decision'              => $decision,
            'requisition_status'    => $newRequisitionStatus
        ];
    }

    /**
     * Get complete approval history for a requisition.
     */
    public function getApprovalHistory(PDO $db, int $requisitionId): array {
        $stmt = $db->prepare("
            SELECT a.approval_id, a.step_number, a.approver_role, a.approver_id, a.status, a.comments, 
                   a.actioned_at, a.ip_address, u.name as actioned_by_name
            FROM recruitment_requisition_approvals a
            LEFT JOIN users u ON a.actioned_by = u.user_id
            WHERE a.requisition_id = :req_id
            ORDER BY a.step_number ASC
        ");
        $stmt->execute([':req_id' => $requisitionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
