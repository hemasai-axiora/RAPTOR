<?php
/**
 * Raptor CRM — Recruitment Analytics & Intelligence Service (Sprint 10)
 * -------------------------------------------------------------------------
 * Provides executive analytics for hiring velocity, recruitment funnel
 * drop-off analysis, sourcing channel ROI, and offer acceptance ratios.
 *
 * Every method accepts the same filters: department, job_id and scope
 * (user ids whose requisitions count; null = the whole organisation).
 */

declare(strict_types=1);

require_once __DIR__ . '/RecruitmentScope.php';

class RecruitmentAnalyticsService {

    private const FUNNEL = [
        'applied'     => 'Applied',
        'screening'   => 'Screened',
        'shortlisted' => 'Shortlisted / assessed',
        'interview'   => 'Interview stage',
        'offer'       => 'Offer released',
        'hired'       => 'Hired'
    ];

    /** How far along each pipeline stage is, as a position in FUNNEL. */
    private const STAGE_RANK = [
        'applied' => 0, 'screening' => 1, 'shortlisted' => 2, 'assessment' => 2,
        'technical_interview' => 3, 'hr_interview' => 3, 'final_interview' => 3, 'offer_preparation' => 3, 'offer_approved' => 3,
        'offer_released' => 4, 'offered' => 4, 'offer_accepted' => 4, 'offer_declined' => 4, 'bgv' => 4, 'pre_joining' => 4,
        'hired' => 5
    ];

    private const CHANNELS = [
        'career_portal' => 'Career Portal', 'referral' => 'Referral', 'linkedin' => 'LinkedIn',
        'direct' => 'Direct', 'agency' => 'Agency', 'other' => 'Other'
    ];

    /** Shared WHERE for everything that hangs off a job (j) and its requisition (r). */
    private function where(array $filters, array &$params): string {
        $sql = RecruitmentScope::requisition($filters['scope'] ?? null);
        if (!empty($filters['department'])) {
            $sql .= ' AND r.department = :dept';
            $params[':dept'] = $filters['department'];
        }
        if (!empty($filters['job_id'])) {
            $sql .= ' AND j.job_id = :jid';
            $params[':jid'] = (int) $filters['job_id'];
        }
        return $sql;
    }

    /**
     * One row per application with the furthest funnel step it reached (from its history and current stage).
     */
    private function applications(PDO $db, array $filters): array {
        $params = [];
        $where = $this->where($filters, $params);
        $from = 'FROM recruitment_applications a
                 JOIN recruitment_jobs j ON j.job_id = a.job_id
                 JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id';

        $stmt = $db->prepare("SELECT a.application_id, a.current_stage, a.created_at, a.stage_updated_at, c.source
                              {$from} JOIN recruitment_candidates c ON c.candidate_id = a.candidate_id WHERE {$where}");
        $stmt->execute($params);
        $apps = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['rank'] = self::STAGE_RANK[$row['current_stage']] ?? 0;
            $apps[(int) $row['application_id']] = $row;
        }

        $stmt = $db->prepare("SELECT DISTINCT s.application_id, s.to_stage {$from}
                              JOIN recruitment_application_stages s ON s.application_id = a.application_id WHERE {$where}");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['application_id'];
            // "Hired" only counts while it is true; it is not something a person passes through.
            if (isset($apps[$id]) && $row['to_stage'] !== 'hired') {
                $apps[$id]['rank'] = max($apps[$id]['rank'], self::STAGE_RANK[$row['to_stage']] ?? 0);
            }
        }
        return $apps;
    }

    /**
     * Compute hiring funnel progression: how many applications reached each step, or a later one.
     */
    public function getFunnelMetrics(PDO $db, array $filters = []): array {
        $ranks = array_column($this->applications($db, $filters), 'rank');
        $total = count($ranks);

        $funnel = [];
        $previous = $total;
        $step = 0;
        foreach (self::FUNNEL as $key => $label) {
            $count = count(array_filter($ranks, static fn($rank) => $rank >= $step));
            $funnel[] = [
                'stage_key'       => $key,
                'stage_label'     => $label,
                'candidate_count' => $count,
                'pct_of_total'    => $total > 0 ? round($count / $total * 100, 1) : 0.0,
                'step_conversion' => $previous > 0 ? round($count / $previous * 100, 1) : 0.0
            ];
            $previous = $count;
            $step++;
        }

        return ['total_applications' => $total, 'funnel_stages' => $funnel];
    }

    /**
     * Compute time to hire: days from application to hire.
     */
    public function getTimeToHireMetrics(PDO $db, array $filters = []): array {
        $days = [];
        foreach ($this->applications($db, $filters) as $app) {
            if ($app['current_stage'] === 'hired' && !empty($app['stage_updated_at']) && !empty($app['created_at'])) {
                $days[] = max(0, (strtotime($app['stage_updated_at']) - strtotime($app['created_at'])) / 86400);
            }
        }
        return [
            'total_hires'       => count($days),
            'avg_days_to_hire'  => $days ? round(array_sum($days) / count($days), 1) : 0.0,
            'min_days_to_hire'  => $days ? round(min($days), 1) : 0.0,
            'max_days_to_hire'  => $days ? round(max($days), 1) : 0.0,
            'benchmark_target'  => 30.0 // Standard 30-day enterprise target
        ];
    }

    /**
     * Calculate candidate sourcing channel distribution and conversion efficiency.
     * Qualified = reached the shortlist or beyond.
     */
    public function getSourcingChannelRoi(PDO $db, array $filters = []): array {
        $channels = [];
        foreach ($this->applications($db, $filters) as $app) {
            $source = $app['source'] ?: 'direct';
            $channels[$source] ??= ['applications' => 0, 'qualified' => 0, 'hires' => 0];
            $channels[$source]['applications']++;
            $channels[$source]['qualified'] += $app['rank'] >= 2 ? 1 : 0;
            $channels[$source]['hires'] += $app['current_stage'] === 'hired' ? 1 : 0;
        }
        uasort($channels, static fn($a, $b) => $b['applications'] <=> $a['applications']);

        $results = [];
        foreach ($channels as $source => $n) {
            $results[] = [
                'channel'            => self::CHANNELS[$source] ?? ucfirst(str_replace('_', ' ', (string) $source)),
                'applications_count' => $n['applications'],
                'qualified_count'    => $n['qualified'],
                'hires_count'        => $n['hires'],
                'conversion_rate'    => round($n['hires'] / $n['applications'] * 100, 1)
            ];
        }
        return $results;
    }

    /**
     * Calculate formal offer acceptance ratio and decline analytics.
     */
    public function getOfferAcceptanceRate(PDO $db, array $filters = []): array {
        $params = [];
        $where = $this->where($filters, $params);
        $stmt = $db->prepare("
            SELECT 
                COUNT(*) AS total_released,
                SUM(CASE WHEN o.status = 'accepted' THEN 1 ELSE 0 END) AS accepted_count,
                SUM(CASE WHEN o.status = 'declined' THEN 1 ELSE 0 END) AS declined_count,
                SUM(CASE WHEN o.status IN ('released', 'viewed') THEN 1 ELSE 0 END) AS pending_count
            FROM recruitment_offers o
            JOIN recruitment_applications a ON a.application_id = o.application_id
            JOIN recruitment_jobs j ON j.job_id = a.job_id
            JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id
            WHERE o.status IN ('released', 'viewed', 'accepted', 'declined', 'expired') AND {$where}
        ");
        $stmt->execute($params);
        $data = $stmt->fetch(PDO::FETCH_ASSOC);

        $accepted = (int) ($data['accepted_count'] ?? 0);
        $declined = (int) ($data['declined_count'] ?? 0);

        return [
            'total_released'  => (int) ($data['total_released'] ?? 0),
            'accepted_count'  => $accepted,
            'declined_count'  => $declined,
            'pending_count'   => (int) ($data['pending_count'] ?? 0),
            'acceptance_rate' => ($accepted + $declined) > 0 ? round($accepted / ($accepted + $declined) * 100, 1) : 0.0
        ];
    }

    /**
     * Requisitions still being hired for, and how many of their positions are not filled yet.
     */
    public static function openPositions(PDO $db, ?array $scope = null, string $department = ''): array {
        $params = [];
        $where = RecruitmentScope::requisition($scope);
        if ($department !== '') {
            $where .= ' AND r.department = :dept';
            $params[':dept'] = $department;
        }
        $stmt = $db->prepare("
            SELECT r.vacancies,
                   (SELECT COUNT(*) FROM recruitment_applications a JOIN recruitment_jobs j ON j.job_id = a.job_id
                    WHERE j.requisition_id = r.requisition_id AND a.current_stage = 'hired') AS hires
            FROM recruitment_requisitions r
            WHERE r.status IN ('approved', 'open', 'partially_filled') AND {$where}
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $positions = 0;
        foreach ($rows as $row) {
            $positions += max(0, (int) $row['vacancies'] - (int) $row['hires']);
        }
        return ['requisitions' => count($rows), 'positions' => $positions];
    }

    /**
     * Consolidate high-level KPI tiles for executive dashboard.
     */
    public function getExecutiveKpis(PDO $db, array $filters = []): array {
        $totalApps = count($this->applications($db, $filters));
        $timeToHire = $this->getTimeToHireMetrics($db, $filters);
        $offers = $this->getOfferAcceptanceRate($db, $filters);
        $open = self::openPositions($db, $filters['scope'] ?? null, (string) ($filters['department'] ?? ''));

        return [
            'total_applications'     => $totalApps,
            'total_hires'            => $timeToHire['total_hires'],
            'open_requisitions'      => $open['requisitions'],
            'open_positions'         => $open['positions'],
            'avg_days_to_hire'       => $timeToHire['avg_days_to_hire'],
            'funnel_conversion_rate' => $totalApps > 0 ? round($timeToHire['total_hires'] / $totalApps * 100, 1) : 0.0,
            'offer_acceptance_rate'  => $offers['acceptance_rate']
        ];
    }
}
