<?php
/**
 * Raptor CRM — Requisition Management Controller (Sprint 2)
 * -----------------------------------------------------------------------------------
 * Manages job requisition creation, editing, multi-level approvals, and status review.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/RequisitionService.php';

class RecruitmentRequisitionController extends Controller {
    use RecruitmentAccess;
    private RequisitionService $requisitionService;
    private PDO $db;

    public function __construct() {
        $this->requireRecruitment();

        $this->requisitionService = new RequisitionService();
        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * List Requisitions with filters and pagination.
     */
    public function index(): void {
        $this->need('requisition.view');
        $userId = (int) $_SESSION['user_id'];
        $role   = (string) ($_SESSION['user_role'] ?? 'employee');

        $filters = [
            'status'     => (string) ($_GET['status'] ?? 'all'),
            'department' => (string) ($_GET['department'] ?? ''),
            'search'     => (string) ($_GET['search'] ?? '')
        ];
        $page = max(1, (int)($_GET['page'] ?? 1));
        $result = $this->requisitionService->listRequisitions($this->db, $filters, $userId, $role, $page, 15);

        $this->viewWithLayout('recruitment/requisitions/index', 'main', [
            'title'          => 'Job Requisitions | Raptor ATS',
            'active_tab'     => 'recruitment_requisitions',
            'role'           => $role,
            'requisitions'   => $result['data'],
            'total'          => $result['total'],
            'page'           => $result['page'],
            'pages'          => $result['pages'],
            'filters'        => $filters,
            'departments'    => $this->departmentNames($this->db),
            'csrf_token'     => $this->generateCsrfToken()
        ]);
    }

    /**
     * Requisition Creation Wizard.
     */
    public function create(): void {
        $this->need('requisition.create');
        $this->showForm($this->oldInput(), null);
    }

    /**
     * Change a draft or a requisition that was sent back.
     */
    public function edit($id = null): void {
        $this->need('requisition.edit');
        $req = $this->find((int) $id);
        if (!in_array($req['status'], RequisitionService::EDITABLE_STATUSES, true)) {
            $this->failed('recruitment_requisition/show/' . (int) $id, 'Only drafts and requisitions sent back for changes can be edited.');
        }
        $this->showForm(array_merge($req, $this->oldInput()), (int) $id);
    }

    private function showForm(array $form, ?int $requisitionId): void {
        $templates = $this->db->query("SELECT template_id, title, department, job_summary, responsibilities, required_skills, min_experience_years
                                       FROM recruitment_job_descriptions WHERE is_active = 1 ORDER BY title ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $this->viewWithLayout('recruitment/requisitions/create', 'main', [
            'title'          => ($requisitionId ? 'Edit' : 'Create') . ' Job Requisition | Raptor ATS',
            'active_tab'     => 'recruitment_requisitions',
            'user_id'        => (int) $_SESSION['user_id'],
            'form'           => $form,
            'requisition_id' => $requisitionId,
            'templates'      => $templates,
            'departments'    => $this->departmentNames($this->db),
            'managers'       => $this->activePeople($this->db, ['admin', 'ceo', 'hr', 'manager', 'team_leader']),
            'teams'          => $this->db->query('SELECT team_id, name FROM teams ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'branches'       => $this->db->query('SELECT branch_id, name FROM branches ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'csrf_token'     => $this->generateCsrfToken()
        ]);
    }

    /**
     * Store new Requisition.
     */
    public function store(): void {
        $this->requirePost('recruitment/requisitions');
        $this->need('requisition.create');
        try {
            $result = $this->requisitionService->createRequisition($this->db, $_POST, (int) $_SESSION['user_id']);
        } catch (Throwable $e) {
            $this->failed('recruitment_requisition/create', $e, true);
        }
        $this->audit('CREATE', 'recruitment_requisition', $result['requisition_id'], null, ['title' => $_POST['title'] ?? '']);
        $this->done('recruitment_requisition/show/' . $result['requisition_id'],
            !empty($_POST['submit_for_approval']) ? 'Requisition created and sent for approval.' : 'Requisition saved as a draft.');
    }

    /**
     * Save changes to a draft or returned requisition, and send it for approval if asked.
     */
    public function update($id = null): void {
        $this->requirePost('recruitment/requisitions');
        $this->need('requisition.edit');
        $requisitionId = (int) $id;
        $this->find($requisitionId);
        $userId = (int) $_SESSION['user_id'];
        try {
            $this->requisitionService->updateRequisition($this->db, $requisitionId, $_POST, $userId);
            if (!empty($_POST['submit_for_approval'])) {
                $this->requisitionService->submitForApproval($this->db, $requisitionId, $userId);
            }
        } catch (Throwable $e) {
            $this->failed('recruitment_requisition/edit/' . $requisitionId, $e, true);
        }
        $this->audit('UPDATE', 'recruitment_requisition', $requisitionId, null, ['submitted' => !empty($_POST['submit_for_approval'])]);
        $this->done('recruitment_requisition/show/' . $requisitionId,
            !empty($_POST['submit_for_approval']) ? 'Changes saved and sent for approval.' : 'Changes saved.');
    }

    /**
     * View single Requisition & Approval Timeline.
     */
    public function show($id = null): void {
        $this->need('requisition.view');
        $requisition = $this->find((int) $id);
        $userId = (int) $_SESSION['user_id'];
        $role   = (string) ($_SESSION['user_role'] ?? 'employee');

        $step = $this->openStep($requisition);
        $isOwn = $step !== null && RequisitionApprovalService::isOwnRequest($step, $requisition, $role, $userId);

        $this->viewWithLayout('recruitment/requisitions/view', 'main', [
            'title'       => $requisition['title'] . ' (' . $requisition['requisition_code'] . ') | Raptor ATS',
            'active_tab'  => 'recruitment_requisitions',
            'role'        => $role,
            'user_id'     => $userId,
            'req'         => $requisition,
            'waiting_for' => $step['approver_role'] ?? null,
            'can_decide'  => $requisition['status'] === 'pending_approval' && $step !== null && $this->may('requisition.approve')
                             && !$isOwn && RequisitionApprovalService::canAction($step, $role, $userId),
            'is_own'      => $isOwn,
            'csrf_token'  => $this->generateCsrfToken()
        ]);
    }

    /** The approval step the requisition is waiting for. */
    private function openStep(array $requisition): ?array {
        foreach ($requisition['approvals'] as $approval) {
            if ($approval['status'] === 'pending') {
                return $approval;
            }
        }
        return null;
    }

    /** Finance does not watch this module all day, so tell them when a requisition reaches their step. */
    private function tellNextApprover(int $requisitionId): void {
        $requisition = $this->find($requisitionId);
        $step = $requisition['status'] === 'pending_approval' ? $this->openStep($requisition) : null;
        if (($step['approver_role'] ?? '') === 'finance') {
            $this->tellRoles($this->db, ['finance'], 'Requisition waiting for your approval',
                "{$requisition['requisition_code']} {$requisition['title']}", 'recruitment_requisition/show/' . $requisitionId);
        }
    }

    /**
     * Alias for show()
     */
    public function detail($id = null): void {
        $this->show($id);
    }

    /** The requisition, or a "not found" page when it does not exist or is another team's. */
    private function find(int $requisitionId): array {
        $requisition = $requisitionId > 0
            ? $this->requisitionService->getRequisition($this->db, $requisitionId, (int) $_SESSION['user_id'], (string) ($_SESSION['user_role'] ?? 'employee'))
            : null;
        if (!$requisition) {
            $this->notFound('Requisition');
        }
        return $requisition;
    }

    /**
     * Action an approval decision (Approve / Reject / Changes Requested).
     */
    public function approve($id = null): void {
        $this->requirePost('recruitment/requisitions');
        $this->need('requisition.approve');
        $requisitionId = (int) ($id ?? $_POST['requisition_id'] ?? 0);
        $req = $this->find($requisitionId);
        $decision = (string) ($_POST['decision'] ?? '');
        $role = (string) ($_SESSION['user_role'] ?? 'employee');
        $step = $this->openStep($req);
        if ($step !== null && RequisitionApprovalService::isOwnRequest($step, $req, $role, (int) $_SESSION['user_id'])) {
            $this->failed('recruitment_requisition/show/' . $requisitionId, 'You raised this requisition, so another manager or HR has to decide the department head step.');
        }
        try {
            (new RequisitionApprovalService())->actionApproval(
                $this->db,
                $requisitionId,
                (int) $_SESSION['user_id'],
                $role,
                $decision,
                trim((string) ($_POST['comments'] ?? '')),
                $_SERVER['REMOTE_ADDR'] ?? null
            );
        } catch (Throwable $e) {
            $this->failed('recruitment_requisition/show/' . $requisitionId, $e);
        }
        $this->audit('DECIDE', 'recruitment_requisition', $requisitionId, null, ['decision' => $decision]);
        $this->tell((int) $req['created_by'], 'Requisition ' . str_replace('_', ' ', $decision),
            "{$req['requisition_code']} {$req['title']}", 'recruitment_requisition/show/' . $requisitionId);
        $this->tellNextApprover($requisitionId);
        $this->done('recruitment_requisition/show/' . $requisitionId, [
            'approved' => 'Approval recorded.', 'rejected' => 'Requisition rejected.'
        ][$decision] ?? 'Sent back for changes.');
    }

    /** Create a new reusable Job Description template from the Requisition screen (AJAX JSON). */
    public function saveTemplate(): void {
        $this->requireAuthApi();
        $this->need('requisition.create');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->jsonError('Method not allowed.', 405);
        }
        $title = mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 150);
        $dept = mb_substr(trim((string) ($_POST['department'] ?? '')), 0, 100);
        $summary = trim((string) ($_POST['job_summary'] ?? ''));
        $resp = trim((string) ($_POST['responsibilities'] ?? ''));
        $skills = mb_substr(trim((string) ($_POST['required_skills'] ?? '')), 0, 500);
        $exp = max(0, min(50, (float) ($_POST['min_experience_years'] ?? 0)));

        if ($title === '' || $dept === '' || $summary === '') {
            $this->jsonError('Title, department, and job summary are required.', 422);
        }

        $uid = (int) ($_SESSION['user_id'] ?? 1);
        $s = $this->db->prepare('INSERT INTO recruitment_job_descriptions (title, department, job_summary, responsibilities, required_skills, min_experience_years, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?)');
        $s->execute([$title, $dept, $summary, $resp, $skills, $exp, $uid]);
        $id = (int) $this->db->lastInsertId();
        $this->audit('CREATE', 'recruitment_job_description', $id, null, ['title' => $title, 'department' => $dept]);

        $this->jsonOk([
            'template_id'          => $id,
            'title'                => $title,
            'department'           => $dept,
            'job_summary'          => $summary,
            'responsibilities'     => $resp,
            'required_skills'      => $skills,
            'min_experience_years' => $exp,
        ], 'Role template created.');
    }

    /**
     * Submit draft requisition for approval.
     */
    public function submit($id = null): void {
        $this->requirePost('recruitment/requisitions');
        $this->need('requisition.create');
        $requisitionId = (int) $id;
        $this->find($requisitionId);
        try {
            $this->requisitionService->submitForApproval($this->db, $requisitionId, (int) $_SESSION['user_id']);
        } catch (Throwable $e) {
            $this->failed('recruitment_requisition/show/' . $requisitionId, $e);
        }
        $this->done('recruitment_requisition/show/' . $requisitionId, 'Sent for approval.');
    }

    /**
     * Stop hiring for this requisition; its job posting closes too.
     */
    public function close($id = null): void {
        $this->requirePost('recruitment/requisitions');
        $this->need('requisition.edit');
        $requisitionId = (int) $id;
        $this->find($requisitionId);
        try {
            $this->requisitionService->closeRequisition($this->db, $requisitionId);
        } catch (Throwable $e) {
            $this->failed('recruitment_requisition/show/' . $requisitionId, $e);
        }
        $this->audit('CLOSE', 'recruitment_requisition', $requisitionId);
        $this->done('recruitment_requisition/show/' . $requisitionId, 'Requisition closed.');
    }
}
