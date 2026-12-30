<?php
/**
 * Raptor CRM — Recruitment ATS Model (Sprint 1 Foundation)
 * -----------------------------------------------------------------------------------
 * Manages recruitment data retrieval, pipeline aggregations, and dashboard metrics.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/services/recruitment/RecruitmentAnalyticsService.php';

class Recruitment extends Model {

    /** Hub pipeline tiles and the stages each one counts. */
    private const PIPELINE = [
        'applied'             => ['applied'],
        'screening'           => ['screening'],
        'shortlisted'         => ['shortlisted', 'assessment'],
        'technical_interview' => ['technical_interview'],
        'hr_interview'        => ['hr_interview', 'final_interview'],
        'offer_released'      => ['offer_preparation', 'offer_approved', 'offer_released', 'offer_accepted', 'bgv', 'pre_joining'],
        'hired'               => ['hired']
    ];

    /**
     * Fetch central recruitment dashboard statistics scoped to user's authorized role & subtree.
     * 'error' is true when the figures could not be read, so the page never shows a failure as zero.
     */
    public function getDashboardStats(string $role, int $userId): array {
        $stats = [
            'error'               => false,
            'active_requisitions' => 0,
            'open_vacancies'      => 0,
            'total_candidates'    => 0,
            'active_applications' => 0,
            'interviews_today'    => 0,
            'pending_offers'      => 0,
            'hired_count'         => 0,
            'pipeline_funnel'     => array_fill_keys(array_keys(self::PIPELINE), 0),
            'recent_requisitions' => [],
            'upcoming_interviews' => []
        ];

        try {
            $db = $this->db;
            $scope = Policy::recruitmentScopeIds($userId, $role);
            $scopeSql = RecruitmentScope::requisition($scope);
            $fromApplications = "FROM recruitment_applications a
                JOIN recruitment_jobs j ON j.job_id = a.job_id
                JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id";
            $rows = static function (string $sql, array $params = []) use ($db): array {
                $stmt = $db->prepare($sql);
                $stmt->execute($params);
                return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            };

            // 1. Requisitions being hired for, and positions still to fill
            $open = RecruitmentAnalyticsService::openPositions($db, $scope);
            $stats['active_requisitions'] = $open['requisitions'];
            $stats['open_vacancies']      = $open['positions'];

            // 2. Candidates: everyone, or for managers the people who applied to their team's requisitions
            $stats['total_candidates'] = (int) $rows($scope === null
                ? 'SELECT COUNT(*) AS n FROM recruitment_candidates WHERE is_blacklisted = 0'
                : "SELECT COUNT(DISTINCT c.candidate_id) AS n {$fromApplications}
                   JOIN recruitment_candidates c ON c.candidate_id = a.candidate_id
                   WHERE c.is_blacklisted = 0 AND {$scopeSql}")[0]['n'];

            // 3. Applications by stage
            $stages = array_column($rows("SELECT a.current_stage, COUNT(*) AS n {$fromApplications} WHERE {$scopeSql} GROUP BY a.current_stage"), 'n', 'current_stage');
            foreach (self::PIPELINE as $tile => $members) {
                $stats['pipeline_funnel'][$tile] = (int) array_sum(array_intersect_key($stages, array_flip($members)));
            }
            $closed = array_flip(['hired', 'rejected', 'withdrawn', 'offer_declined']);
            $stats['active_applications'] = (int) array_sum(array_diff_key($stages, $closed));
            $stats['hired_count'] = (int) ($stages['hired'] ?? 0);

            // 4. Interviews still to happen or done today
            $stats['interviews_today'] = (int) $rows("SELECT COUNT(*) AS n {$fromApplications}
                JOIN recruitment_interviews i ON i.application_id = a.application_id
                WHERE i.scheduled_start >= :today AND i.scheduled_start < :tomorrow
                  AND i.status IN ('scheduled', 'rescheduled', 'completed') AND {$scopeSql}",
                [':today' => date('Y-m-d 00:00:00'), ':tomorrow' => date('Y-m-d 00:00:00', strtotime('+1 day'))])[0]['n'];

            // 5. Offers not yet answered
            $stats['pending_offers'] = (int) $rows("SELECT COUNT(*) AS n {$fromApplications}
                JOIN recruitment_offers o ON o.application_id = a.application_id
                WHERE o.status IN ('pending_approval', 'changes_requested', 'approved', 'released', 'viewed') AND {$scopeSql}")[0]['n'];

            // 6. Active requisitions, newest first
            $stats['recent_requisitions'] = $rows("
                SELECT r.requisition_id, r.requisition_code, r.title, r.department, r.vacancies, r.status, r.hiring_priority,
                       u.name as hiring_manager_name, r.target_hire_date
                FROM recruitment_requisitions r
                LEFT JOIN users u ON r.hiring_manager_id = u.user_id
                WHERE r.status IN ('approved', 'open', 'partially_filled') AND {$scopeSql}
                ORDER BY r.requisition_id DESC
                LIMIT 5
            ");

            // 7. Upcoming interviews
            $stats['upcoming_interviews'] = $rows("
                SELECT i.interview_id, i.round_name, i.interview_type, i.interview_mode, i.scheduled_start, i.meeting_link,
                       c.first_name, c.last_name, j.title as job_title
                {$fromApplications}
                JOIN recruitment_interviews i ON i.application_id = a.application_id
                JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
                WHERE i.scheduled_start >= :now AND i.status IN ('scheduled', 'rescheduled') AND {$scopeSql}
                ORDER BY i.scheduled_start ASC
                LIMIT 5
            ", [':now' => date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {
            error_log("Recruitment Model Exception: " . $e->getMessage());
            $stats['error'] = true;
        }

        return $stats;
    }
}
