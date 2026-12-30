<?php
/**
 * Raptor CRM — Internal Job Postings Controller (Sprint 3)
 * -----------------------------------------------------------------------------------
 * Manages career portal publishing, active job postings, and applicant volume.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/JobPublishingService.php';

class RecruitmentJobController extends Controller {
    use RecruitmentAccess;
    private JobPublishingService $publishingService;
    private PDO $db;

    public function __construct() {
        $this->requireRecruitment();

        $this->publishingService = new JobPublishingService();
        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * List all Job Postings (Internal ATS View).
     */
    public function index(): void {
        $this->need('requisition.view');
        $scope = RecruitmentScope::requisition($this->recruitmentScope());

        $jobs = $this->db->query("
            SELECT j.*, r.requisition_code, r.vacancies, r.status AS requisition_status, u.name as publisher_name,
                   (SELECT COUNT(*) FROM recruitment_applications a WHERE a.job_id = j.job_id) AS applicants
            FROM recruitment_jobs j
            JOIN recruitment_requisitions r ON j.requisition_id = r.requisition_id
            LEFT JOIN users u ON j.created_by = u.user_id
            WHERE {$scope}
            ORDER BY j.job_id DESC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Also fetch approved requisitions eligible for publishing
        $pendingPublish = $this->db->query("
            SELECT r.requisition_id, r.requisition_code, r.title, r.department, r.vacancies
            FROM recruitment_requisitions r
            WHERE r.status = 'approved' AND {$scope}
              AND NOT EXISTS (SELECT 1 FROM recruitment_jobs j WHERE j.requisition_id = r.requisition_id)
            ORDER BY r.requisition_id DESC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $this->viewWithLayout('recruitment/jobs/index', 'main', [
            'title'          => 'Job Postings & Career Listings | Raptor ATS',
            'active_tab'     => 'recruitment_requisitions',
            'jobs'           => $jobs,
            'pending_publish'=> $pendingPublish,
            'can_publish'    => $this->may('job.publish'),
            'csrf_token'     => $this->generateCsrfToken()
        ]);
    }

    /**
     * Publish an approved Requisition.
     */
    public function publish($id = null): void {
        $requisitionId = (int) ($id ?? $_POST['requisition_id'] ?? 0);
        $this->change('The job is now live on the career site.', function () use ($requisitionId) {
            $this->publishingService->publishJob($this->db, $requisitionId, $_POST, (int) $_SESSION['user_id']);
        });
    }

    /**
     * Pause a published job.
     */
    public function pause($id = null): void {
        $this->change('The job is paused and hidden from the career site.', fn() => $this->publishingService->pauseJob($this->db, (int) $id));
    }

    /**
     * Put a paused or closed job back on the career site.
     */
    public function resume($id = null): void {
        $this->change('The job is live on the career site again.', fn() => $this->publishingService->resumeJob($this->db, (int) $id));
    }

    /**
     * Close a job.
     */
    public function close($id = null): void {
        $this->change('The job posting is closed.', fn() => $this->publishingService->closeJob($this->db, (int) $id));
    }

    private function change(string $message, callable $action): void {
        $this->requirePost('recruitment/jobs');
        $this->need('job.publish');
        try {
            $action();
        } catch (Throwable $e) {
            $this->failed('recruitment/jobs', $e);
        }
        $this->done('recruitment/jobs', $message);
    }
}
