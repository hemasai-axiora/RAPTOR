<?php
/**
 * Raptor CRM — Recruitment ATS Core Controller (Sprint 1)
 * -----------------------------------------------------------------------------------
 * Primary controller for the Enterprise Recruitment Management Module (ATS).
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

class RecruitmentController extends Controller {
    use RecruitmentAccess;
    private Recruitment $recruitmentModel;

    public function __construct() {
        $this->requireRecruitment();

        $this->recruitmentModel = $this->model('Recruitment');
    }

    /**
     * Primary entry point — Recruitment Hub Dashboard.
     */
    public function index(): void {
        $this->dashboard();
    }

    /**
     * Central Recruitment Dashboard & Pipeline Funnel.
     */
    public function dashboard(): void {
        if (!$this->may('dashboard.view')) {
            // Finance has no Hub; its work starts at the requisitions.
            $this->redirect('index.php?route=recruitment/requisitions');
        }
        $correlationId = $this->initCorrelationId();
        $userId = (int) $_SESSION['user_id'];
        $role   = (string) ($_SESSION['user_role'] ?? 'employee');

        $stats = $this->recruitmentModel->getDashboardStats($role, $userId);

        $data = [
            'title'          => 'Recruitment Hub | Raptor ATS',
            'active_tab'     => 'recruitment_dashboard',
            'role'           => $role,
            'stats'          => $stats,
            'correlation_id' => $correlationId,
            'csrf_token'     => $this->generateCsrfToken()
        ];

        $this->viewWithLayout('recruitment/dashboard/index', 'main', $data);
    }

    /**
     * Job Requisitions list & management (Sprint 2).
     */
    public function requisitions(): void {
        require_once __DIR__ . '/RecruitmentRequisitionController.php';
        $controller = new RecruitmentRequisitionController();
        $controller->index();
    }

    /**
     * Job Postings & Career Listings (Sprint 3).
     */
    public function jobs(): void {
        require_once __DIR__ . '/RecruitmentJobController.php';
        $controller = new RecruitmentJobController();
        $controller->index();
    }

    /**
     * Candidate master directory (Sprint 4).
     */
    public function candidates(): void {
        require_once __DIR__ . '/RecruitmentCandidateController.php';
        $controller = new RecruitmentCandidateController();
        $controller->index();
    }

    /**
     * Candidate 360 profile view (Sprint 4).
     */
    public function candidate($id = null): void {
        require_once __DIR__ . '/RecruitmentCandidateController.php';
        $controller = new RecruitmentCandidateController();
        $controller->show($id);
    }

    /**
     * Applications / ATS Kanban Pipeline (Sprint 4).
     */
    public function applications(): void {
        require_once __DIR__ . '/RecruitmentApplicationController.php';
        $controller = new RecruitmentApplicationController();
        $controller->index();
    }

    /**
     * Interviews & Blind Scorecards (Sprint 5).
     */
    public function interviews(): void {
        require_once __DIR__ . '/RecruitmentInterviewController.php';
        $controller = new RecruitmentInterviewController();
        $controller->index();
    }

    /**
     * Candidate Assessments & Assignments (Sprint 6).
     */
    public function assessments(): void {
        require_once __DIR__ . '/RecruitmentAssessmentController.php';
        $controller = new RecruitmentAssessmentController();
        $controller->index();
    }

    /**
     * Offer Management & Approvals (Sprint 7).
     */
    public function offers(): void {
        require_once __DIR__ . '/RecruitmentOfferController.php';
        $controller = new RecruitmentOfferController();
        $controller->index();
    }

    /**
     * Pre-joining, BGV & Employee Conversion (Sprint 8).
     */
    public function onboarding(): void {
        require_once __DIR__ . '/RecruitmentOnboardingController.php';
        $controller = new RecruitmentOnboardingController();
        $controller->index();
    }

    /**
     * Recruitment Analytics, Funnel Velocity & Sourcing ROI (Sprint 10).
     */
    public function reports(): void {
        require_once __DIR__ . '/RecruitmentAnalyticsController.php';
        $controller = new RecruitmentAnalyticsController();
        $controller->index();
    }
}

