<?php
/**
 * Raptor CRM — Recruitment Analytics & Reporting Controller (Sprint 10)
 * -------------------------------------------------------------------------
 * Manages executive ATS analytics dashboards, funnel progression metrics,
 * sourcing channel ROI, and CSV report exports.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/Controller.php';
require_once __DIR__ . '/../core/RecruitmentAccess.php';
require_once __DIR__ . '/../services/recruitment/RecruitmentAnalyticsService.php';

class RecruitmentAnalyticsController extends Controller {
    use RecruitmentAccess;

    private RecruitmentAnalyticsService $analyticsService;

    public function __construct() {
        $this->requireRecruitment();
        $this->need('reports.view');
        $this->analyticsService = new RecruitmentAnalyticsService();
    }

    private function filters(): array {
        return ['department' => trim((string) ($_GET['department'] ?? '')), 'scope' => $this->recruitmentScope()];
    }

    /**
     * Primary Analytics Dashboard View.
     */
    public function index(): void {
        $db = Database::getInstance()->getConnection();
        $filters = $this->filters();
        $departments = $db->query('SELECT DISTINCT r.department FROM recruitment_requisitions r WHERE '
            . RecruitmentScope::requisition($filters['scope']) . " AND r.department <> '' ORDER BY r.department")->fetchAll(PDO::FETCH_COLUMN) ?: [];

        $this->viewWithLayout('recruitment/analytics/index', 'main', [
            'title'        => 'Recruitment Analytics & Funnel Velocity | Raptor ATS',
            'active_tab'   => 'recruitment_analytics',
            'kpis'         => $this->analyticsService->getExecutiveKpis($db, $filters),
            'funnel'       => $this->analyticsService->getFunnelMetrics($db, $filters),
            'timeToHire'   => $this->analyticsService->getTimeToHireMetrics($db, $filters),
            'sourcing'     => $this->analyticsService->getSourcingChannelRoi($db, $filters),
            'offers'       => $this->analyticsService->getOfferAcceptanceRate($db, $filters),
            'departments'  => $departments,
            'selectedDept' => $filters['department'],
            'teamOnly'     => $filters['scope'] !== null,
            'csrf_token'   => $this->generateCsrfToken()
        ]);
    }

    /**
     * Export Sourcing Channel & Conversion Performance as CSV, for the department being viewed.
     */
    public function exportCsv(): void {
        $sourcing = $this->analyticsService->getSourcingChannelRoi(Database::getInstance()->getConnection(), $this->filters());

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="recruitment_sourcing_roi_' . date('Ymd_His') . '.csv"');

        $output = fopen('php://output', 'w');
        fputcsv($output, ['Sourcing Channel', 'Total Applications', 'Qualified Candidates', 'Total Hires', 'Conversion Rate (%)']);
        foreach ($sourcing as $row) {
            fputcsv($output, [
                $row['channel'],
                $row['applications_count'],
                $row['qualified_count'],
                $row['hires_count'],
                $row['conversion_rate'] . '%'
            ]);
        }
        fclose($output);
        exit;
    }
}
