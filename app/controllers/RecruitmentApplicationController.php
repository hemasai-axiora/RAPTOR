<?php
/**
 * Raptor CRM — Recruitment Application & Kanban Controller (Sprint 4)
 * -------------------------------------------------------------------------
 * Serves the interactive ATS Kanban pipeline board, stage advancement API,
 * and tabular application views with CSRF verification and RBAC scoping.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/ApplicationStageService.php';

class RecruitmentApplicationController extends Controller {
    use RecruitmentAccess;

    private ApplicationStageService $stageService;

    public function __construct() {
        $this->requireRecruitment();

        $this->stageService = new ApplicationStageService();
    }

    /**
     * Primary ATS Kanban Pipeline Board.
     */
    public function index(): void {
        $this->need('application.view');
        $db = Database::getInstance()->getConnection();
        $scope = $this->recruitmentScope();
        $jobId = !empty($_GET['job_id']) ? (int)$_GET['job_id'] : null;
        $recruiterId = !empty($_GET['recruiter_id']) ? (int)$_GET['recruiter_id'] : null;

        $jobs = $db->query("
            SELECT j.job_id, j.job_code, j.title, j.department, j.status
            FROM recruitment_jobs j
            JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id
            WHERE " . RecruitmentScope::requisition($scope) . "
            ORDER BY (j.status = 'closed'), j.job_id DESC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $this->viewWithLayout('recruitment/applications/index', 'main', [
            'title'           => 'Recruitment Pipeline Kanban | Raptor ATS',
            'active_tab'      => 'recruitment_applications',
            'board'           => $this->stageService->getKanbanBoard($db, $jobId, $recruiterId, $scope),
            'closed'          => $this->stageService->getClosedApplications($db, $jobId, $scope),
            'active_jobs'     => $jobs,
            'selected_job_id' => $jobId,
            'can_move'        => $this->may('application.stage.update'),
            'can_reject'      => $this->may('application.reject'),
            'csrf_token'      => $this->generateCsrfToken()
        ]);
    }

    /**
     * Drag-and-drop / AJAX stage transition endpoint.
     */
    public function stage($id = null): void {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->stageError('Stage changes must be sent as a form.', 405);
        }
        // Accept JSON payload or form POST
        $input = json_decode((string) file_get_contents('php://input'), true);
        $input = is_array($input) ? $input : $_POST;
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? '');
        if (!$this->validateCsrfToken($token)) {
            $this->stageError('Your session has changed. Please reload the page and try again.', 403);
        }

        $applicationId = (int) ($id ?? $input['application_id'] ?? 0);
        $toStage = trim((string) ($input['to_stage'] ?? ''));
        $reason = trim((string) ($input['reason_code'] ?? ''));
        $comments = trim((string) ($input['comments'] ?? ''));
        if ($applicationId <= 0 || $toStage === '') {
            $this->stageError('Please choose a candidate and a stage.', 400);
        }
        if (!$this->may($toStage === 'rejected' ? 'application.reject' : 'application.stage.update')) {
            $this->stageError('Your role does not allow this change.', 403);
        }

        $db = Database::getInstance()->getConnection();
        if (!RecruitmentScope::allows($db, $this->recruitmentScope(), 'application', $applicationId)) {
            $this->stageError('This application was not found.', 404);
        }
        try {
            $result = $this->stageService->moveByHand($db, $applicationId, $toStage, (int) $_SESSION['user_id'], $reason ?: null, $comments ?: null);
        } catch (PDOException $e) {
            error_log('Recruitment stage change: ' . $e->getMessage());
            $this->stageError('The change could not be saved because of a database error.', 500);
        } catch (Throwable $e) {
            $this->stageError($e->getMessage(), 400);
        }
        $this->audit('MOVE', 'recruitment_application', $applicationId, ['stage' => $result['from_stage'] ?? null], ['stage' => $toStage]);
        $this->json($result);
    }

    private function stageError(string $message, int $status): void {
        $this->json(['success' => false, 'error' => ['message' => $message]], $status);
    }
}
