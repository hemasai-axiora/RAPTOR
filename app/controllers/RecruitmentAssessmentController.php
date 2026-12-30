<?php
/**
 * Raptor CRM — Recruitment Assessment Controller (Sprint 6)
 * -------------------------------------------------------------------------
 * Manages assessment templates, candidate assignment dispatch, submission
 * review, and recruiter scoring rubrics.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/AssessmentService.php';

class RecruitmentAssessmentController extends Controller {
    use RecruitmentAccess;

    private AssessmentService $assessmentService;

    public function __construct() {
        $this->requireRecruitment();

        $this->assessmentService = new AssessmentService();
    }

    /**
     * Assessment catalog & submissions overview.
     */
    public function index(): void {
        $this->need('assessment.manage');
        $db = Database::getInstance()->getConnection();

        $statusFilter = $_GET['status'] ?? '';
        $submissions = $this->assessmentService->listSubmissions($db, ['status' => $statusFilter, 'scope' => $this->recruitmentScope()]);
        $templates   = $this->assessmentService->listAssessments($db, false);

        // Fetch active applications for assignment dropdown
        $stmtApps = $db->query("
            SELECT a.application_id, a.application_code, c.first_name, c.last_name, j.title AS job_title
            FROM recruitment_applications a
            JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
            JOIN recruitment_jobs j ON a.job_id = j.job_id
            JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id
            WHERE a.current_stage IN ('applied', 'screening', 'shortlisted', 'assessment', 'technical_interview', 'hr_interview', 'final_interview')
              AND " . RecruitmentScope::requisition($this->recruitmentScope()) . "
            ORDER BY a.application_id DESC
        ");
        $activeApplications = $stmtApps->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $data = [
            'title'               => 'Assessments & Assignments | Raptor ATS',
            'active_tab'          => 'recruitment_assessments',
            'submissions'         => $submissions,
            'templates'           => $templates,
            'active_applications' => $activeApplications,
            'status_filter'       => $statusFilter,
            'csrf_token'          => $this->generateCsrfToken()
        ];

        $this->viewWithLayout('recruitment/assessments/index', 'main', $data);
    }

    /**
     * Create a new assessment template definition.
     */
    public function store(): void {
        $this->requirePost('recruitment/assessments');
        $this->need('assessment.manage');

        $db = Database::getInstance()->getConnection();

        $payload = [
            'title'            => trim($_POST['title'] ?? ''),
            'assessment_type'  => trim($_POST['assessment_type'] ?? 'take_home_assignment'),
            'description'      => trim($_POST['description'] ?? ''),
            'instructions'     => trim($_POST['instructions'] ?? ''),
            'duration_minutes' => (int)($_POST['duration_minutes'] ?? 120),
            'max_score'        => (int)($_POST['max_score'] ?? 100),
            'passing_score'    => (int)($_POST['passing_score'] ?? 60)
        ];

        try {
            $this->assessmentService->createAssessment($db, $payload);
            $this->done('recruitment/assessments', 'Assessment template created.');
        } catch (Throwable $e) {
            $this->failed('recruitment/assessments', $e);
        }
    }

    /**
     * Assign assessment to candidate application.
     */
    public function assign(): void {
        $this->requirePost('recruitment/assessments');
        $this->need('assessment.manage');

        $db = Database::getInstance()->getConnection();
        $userId = (int)$_SESSION['user_id'];

        $assessmentId  = (int)($_POST['assessment_id'] ?? 0);
        $applicationId = (int)($_POST['application_id'] ?? 0);
        $dueDate       = trim((string)($_POST['due_date'] ?? ''));

        if ($assessmentId <= 0 || $applicationId <= 0 || empty($dueDate)) {
            $this->failed('recruitment/assessments', 'Please choose a candidate, an assessment and a due date.');
        }

        $this->requireInScope($db, 'application', $applicationId);
        try {
            $this->assessmentService->assignAssessment($db, $assessmentId, $applicationId, $dueDate, $userId);
            $this->done('recruitment/assessments', 'Assessment assigned.');
        } catch (Throwable $e) {
            $this->failed('recruitment/assessments', $e);
        }
    }

    /**
     * Review & grade candidate submission view.
     */
    public function evaluate($id = null): void {
        $submissionId = (int)($id ?? $_GET['id'] ?? 0);
        if ($submissionId <= 0) {
            $this->redirect('index.php?route=recruitment_assessment/index');
            return;
        }

        $db = Database::getInstance()->getConnection();
        $submission = $this->assessmentService->getSubmissionById($db, $submissionId);

        if (!$submission) {
            $this->notFound('Submission');
        }
        $this->need('assessment.manage');
        $this->requireInScope($db, 'application', (int) $submission['application_id']);

        $data = [
            'title'      => "Grade Assessment: {$submission['first_name']} {$submission['last_name']} | Raptor ATS",
            'active_tab' => 'recruitment_assessments',
            'sub'        => $submission,
            'csrf_token' => $this->generateCsrfToken()
        ];

        $this->viewWithLayout('recruitment/assessments/evaluate', 'main', $data);
    }

    /**
     * Submit grade & evaluation feedback for candidate submission.
     */
    public function grade(): void {
        $this->requirePost('recruitment/assessments');
        $this->need('assessment.manage');

        $db = Database::getInstance()->getConnection();
        $userId = (int)$_SESSION['user_id'];

        $submissionId = (int)($_POST['submission_id'] ?? 0);
        $scoreAwarded = (int)($_POST['score_awarded'] ?? 0);
        $comments     = trim((string)($_POST['evaluator_comments'] ?? ''));

        if ($submissionId <= 0) {
            $this->notFound('Submission');
        }

        $submission = $this->assessmentService->getSubmissionById($db, $submissionId);
        $this->requireInScope($db, 'application', (int) ($submission['application_id'] ?? 0));
        try {
            $this->assessmentService->evaluateSubmission($db, $submissionId, $scoreAwarded, $comments, $userId);
            $this->done("recruitment_assessment/evaluate/{$submissionId}", 'Grade saved.');
        } catch (Throwable $e) {
            $this->failed('recruitment_assessment/evaluate/' . $submissionId, $e);
        }
    }
}

