<?php
/**
 * Raptor CRM — limits recruitment queries to the requisitions a person may work with.
 */

declare(strict_types=1);

class RecruitmentScope {

    /**
     * SQL condition on a requisition alias. $userIds null = everything.
     * The ids are cast to integers, so nothing from the request reaches the SQL.
     */
    public static function requisition(?array $userIds, string $alias = 'r'): string {
        if ($userIds === null) {
            return '1=1';
        }
        $in = implode(',', array_map('intval', $userIds)) ?: '0';
        return "({$alias}.hiring_manager_id IN ({$in}) OR {$alias}.created_by IN ({$in}))";
    }

    /** Is this application (or job, offer, interview or candidate) inside the scope? */
    public static function allows(PDO $db, ?array $userIds, string $what, int $id): bool {
        $table = [
            'application' => ['recruitment_applications', 'application_id'],
            'candidate'   => ['recruitment_candidates', 'candidate_id'],
            'offer'       => ['recruitment_offers', 'offer_id'],
            'interview'   => ['recruitment_interviews', 'interview_id'],
            'requisition' => ['recruitment_requisitions', 'requisition_id'],
        ][$what] ?? null;
        if ($userIds === null && $table) {
            // Whole organisation: it only has to exist
            $stmt = $db->prepare("SELECT 1 FROM {$table[0]} WHERE {$table[1]} = :id");
            $stmt->execute([':id' => $id]);
            return (bool) $stmt->fetchColumn();
        }
        $from = [
            'application' => 'recruitment_applications a JOIN recruitment_jobs j ON j.job_id = a.job_id JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id WHERE a.application_id = :id',
            'candidate'   => 'recruitment_applications a JOIN recruitment_jobs j ON j.job_id = a.job_id JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id WHERE a.candidate_id = :id',
            'offer'       => 'recruitment_offers o JOIN recruitment_applications a ON a.application_id = o.application_id JOIN recruitment_jobs j ON j.job_id = a.job_id JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id WHERE o.offer_id = :id',
            'interview'   => 'recruitment_interviews i JOIN recruitment_applications a ON a.application_id = i.application_id JOIN recruitment_jobs j ON j.job_id = a.job_id JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id WHERE i.interview_id = :id',
            'requisition' => 'recruitment_requisitions r WHERE r.requisition_id = :id',
        ][$what] ?? null;
        if ($from === null) {
            throw new InvalidArgumentException("Unknown recruitment record type: {$what}");
        }
        $stmt = $db->prepare("SELECT 1 FROM {$from} AND " . self::requisition($userIds) . ' LIMIT 1');
        $stmt->execute([':id' => $id]);
        return (bool) $stmt->fetchColumn();
    }
}
