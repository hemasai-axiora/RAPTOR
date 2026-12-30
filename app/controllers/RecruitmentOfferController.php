<?php
/**
 * Raptor CRM — Recruitment Offer Controller (Sprint 7)
 * -------------------------------------------------------------------------
 * Manages offer compensation packages, multi-step approvals, salary
 * protection gates, offer letter generation, and candidate responses.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/OfferService.php';
require_once __DIR__ . '/../services/recruitment/OfferApprovalService.php';

class RecruitmentOfferController extends Controller {
    use RecruitmentAccess;

    private OfferService $offerService;
    private OfferApprovalService $approvalService;

    public function __construct() {
        $this->requireRecruitment();

        $this->approvalService = new OfferApprovalService();
        $this->offerService    = new OfferService($this->approvalService);
    }

    public const STATUSES = [
        'pending_approval' => 'Waiting for approval', 'changes_requested' => 'Changes requested', 'approved' => 'Approved',
        'released' => 'Released', 'accepted' => 'Accepted', 'declined' => 'Declined', 'rejected' => 'Rejected', 'withdrawn' => 'Withdrawn'
    ];

    private function role(): string {
        return (string) ($_SESSION['user_role'] ?? 'employee');
    }

    /** Offers are open to people who work with applications and to people who approve offers (finance). */
    private function needOffers(): void {
        if (!$this->may('application.view')) {
            $this->need('offer.approve');
        }
    }

    /** The offer, or a "not found" page when it does not exist or is another team's. */
    private function find(PDO $db, int $offerId): array {
        $this->requireInScope($db, 'offer', $offerId);
        $offer = $this->offerService->getOfferById($db, $offerId, $this->role());
        if (!$offer) {
            $this->notFound('Offer');
        }
        return $offer;
    }

    /**
     * Offer list and status directory.
     */
    public function index(): void {
        $this->needOffers();
        $db = Database::getInstance()->getConnection();
        $statusFilter = (string) ($_GET['status'] ?? '');
        $deptFilter   = (string) ($_GET['department'] ?? '');

        $this->viewWithLayout('recruitment/offers/index', 'main', [
            'title'         => 'Offer Management | Raptor ATS',
            'active_tab'    => 'recruitment_offers',
            'offers'        => $this->offerService->listOffers($db, ['status' => $statusFilter, 'department' => $deptFilter], $this->role(), $this->recruitmentScope()),
            'role'          => $this->role(),
            'statuses'      => self::STATUSES,
            'departments'   => $this->departmentNames($db),
            'status_filter' => $statusFilter,
            'dept_filter'   => $deptFilter,
            'sees_board'    => $this->may('application.view'),
            'can_create'    => $this->may('offer.create'),
            'csrf_token'    => $this->generateCsrfToken()
        ]);
    }

    /**
     * Offer builder wizard.
     */
    public function create(): void {
        $this->need('offer.create');
        $this->showForm(array_merge(['application_id' => (int) ($_GET['application_id'] ?? 0)], $this->oldInput()), null);
    }

    /**
     * Correct an offer that was sent back for changes.
     */
    public function edit($id = null): void {
        $this->need('offer.create');
        $offer = $this->find(Database::getInstance()->getConnection(), (int) $id);
        if ($offer['status'] !== 'changes_requested') {
            $this->failed('recruitment_offer/show/' . (int) $id, 'Only an offer that was sent back for changes can be edited.');
        }
        $this->showForm(array_merge($offer, $this->oldInput()), $offer);
    }

    private function showForm(array $form, ?array $offer): void {
        $db = Database::getInstance()->getConnection();
        $eligible = [];
        if ($offer === null) {
            // Candidates past screening who have no open offer yet
            $marks = implode(',', array_fill(0, count(OfferService::OPEN_STATUSES), '?'));
            $stmt = $db->prepare("
                SELECT a.application_id, a.application_code, a.current_stage, c.first_name, c.last_name,
                       j.title AS job_title, j.department, j.location, j.workplace_arrangement,
                       r.max_salary, r.budget_allocated, r.hiring_manager_id, r.employment_type
                FROM recruitment_applications a
                JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
                JOIN recruitment_jobs j ON a.job_id = j.job_id
                JOIN recruitment_requisitions r ON j.requisition_id = r.requisition_id
                WHERE a.current_stage IN ('shortlisted', 'assessment', 'technical_interview', 'hr_interview', 'final_interview', 'offer_declined')
                  AND c.is_blacklisted = 0
                  AND NOT EXISTS (SELECT 1 FROM recruitment_offers o WHERE o.application_id = a.application_id AND o.status IN ({$marks}))
                ORDER BY c.first_name, c.last_name
            ");
            $stmt->execute(OfferService::OPEN_STATUSES);
            $eligible = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $this->viewWithLayout('recruitment/offers/create', 'main', [
            'title'         => ($offer ? 'Revise' : 'Create') . ' Job Offer | Raptor ATS',
            'active_tab'    => 'recruitment_offers',
            'eligible_apps' => $eligible,
            'offer'         => $offer,
            'form'          => $form,
            'departments'   => $this->departmentNames($db),
            'managers'      => $this->activePeople($db, ['admin', 'ceo', 'hr', 'manager', 'team_leader']),
            'csrf_token'    => $this->generateCsrfToken()
        ]);
    }

    private function payload(): array {
        $text = static fn(string $key, string $default = '') => trim((string) ($_POST[$key] ?? $default));
        return [
            'application_id'          => (int) $text('application_id'),
            'job_title'               => $text('job_title'),
            'department'              => $text('department'),
            'reporting_manager_id'    => (int) $text('reporting_manager_id') ?: null,
            'work_location'           => $text('work_location'),
            'employment_type'         => $text('employment_type', 'full_time'),
            'annual_ctc'              => (float) $text('annual_ctc'),
            'fixed_salary'            => (float) $text('fixed_salary'),
            'variable_pay'            => (float) $text('variable_pay'),
            'joining_bonus'           => (float) $text('joining_bonus'),
            'proposed_joining_date'   => $text('proposed_joining_date'),
            'offer_expiry_date'       => $text('offer_expiry_date'),
            'probation_period_months' => (int) $text('probation_period_months', '3'),
            'notice_period_days'      => (int) $text('notice_period_days', '30')
        ];
    }

    /**
     * Store new offer proposal.
     */
    public function store(): void {
        $this->requirePost('recruitment/offers');
        $this->need('offer.create');
        try {
            $result = $this->offerService->createOffer(Database::getInstance()->getConnection(), $this->payload(), (int) $_SESSION['user_id']);
        } catch (Throwable $e) {
            $this->failed('recruitment_offer/create', $e, true);
        }
        $this->audit('CREATE', 'recruitment_offer', $result['offer_id']);
        $this->done('recruitment_offer/show/' . $result['offer_id'], 'Offer prepared and sent for approval.'
            . ($result['is_over_budget'] ? ' It is above the approved budget, so the CEO must approve it too.' : ''));
    }

    /**
     * Save a revised offer and send it through approval again.
     */
    public function update($id = null): void {
        $this->requirePost('recruitment/offers');
        $this->need('offer.create');
        $offerId = (int) $id;
        $db = Database::getInstance()->getConnection();
        $this->find($db, $offerId);
        try {
            $this->offerService->reviseOffer($db, $offerId, $this->payload(), (int) $_SESSION['user_id']);
        } catch (Throwable $e) {
            $this->failed('recruitment_offer/edit/' . $offerId, $e, true);
        }
        $this->audit('REVISE', 'recruitment_offer', $offerId);
        $this->done('recruitment_offer/show/' . $offerId, 'Offer revised and sent for approval again.');
    }

    /**
     * View offer details, compensation, approval timeline.
     */
    public function show($id = null): void {
        $this->needOffers();
        $db = Database::getInstance()->getConnection();
        $offer = $this->find($db, (int) ($id ?? $_GET['id'] ?? 0));

        $step = null;
        foreach ($offer['approvals'] as $approval) {
            if ($approval['status'] === 'pending') {
                $step = $approval['approver_role'];
                break;
            }
        }

        $this->viewWithLayout('recruitment/offers/show', 'main', [
            'title'       => "Offer: {$offer['offer_code']} | Raptor ATS",
            'active_tab'  => 'recruitment_offers',
            'offer'       => $offer,
            'role'        => $this->role(),
            'waiting_for' => $step,
            'can_decide'  => $offer['status'] === 'pending_approval' && $step !== null && OfferApprovalService::canAction($step, $this->role()),
            'sees_people' => $this->may('candidate.view'),
            'can_manage'  => $this->may('offer.create'),
            'can_release' => $this->may('offer.release'),
            'letter_html' => $this->offerService->generateOfferLetterHtml($offer, [
                'first_name' => $offer['first_name'],
                'last_name'  => $offer['last_name']
            ], (string) (EmailService::getConfig()['from_name'] ?: 'Axiora Global Solutions')),
            'csrf_token'  => $this->generateCsrfToken()
        ]);
    }

    /**
     * Action an offer approval step. The approval chain itself decides which role may act.
     */
    public function approve($id = null): void {
        $offerId  = (int)($id ?? $_POST['offer_id'] ?? 0);
        $decision = trim((string)($_POST['decision'] ?? ''));
        $comments = trim((string)($_POST['comments'] ?? ''));
        $this->change($offerId, null, ['approved' => 'Approval recorded.', 'rejected' => 'Offer rejected.'][$decision] ?? 'Offer sent back for changes.',
            function (PDO $db, array $offer) use ($offerId, $decision, $comments) {
                $this->approvalService->actionApproval($db, $offerId, (int) $_SESSION['user_id'], $this->role(), $decision, $comments ?: null);
                $this->tell((int) $offer['created_by'], 'Offer ' . str_replace('_', ' ', $decision),
                    "{$offer['offer_code']} for {$offer['first_name']} {$offer['last_name']}", 'recruitment_offer/show/' . $offerId);
                foreach ($this->approvalService->getApprovals($db, $offerId) as $step) {
                    if ($decision === 'approved' && $step['status'] === 'pending') {
                        if ($step['approver_role'] === 'ceo') {
                            $this->tellRoles($db, ['finance', 'ceo'], 'Offer waiting for your approval', "{$offer['offer_code']} for {$offer['first_name']} {$offer['last_name']}", 'recruitment_offer/show/' . $offerId);
                        }
                        break;
                    }
                }
            });
    }

    /**
     * Release approved offer to candidate.
     */
    public function release($id = null): void {
        $offerId = (int)($id ?? $_POST['offer_id'] ?? 0);
        $this->change($offerId, 'offer.release', 'Offer released. The offer letter will be emailed to the candidate.',
            fn(PDO $db) => $this->offerService->releaseOffer($db, $offerId, (int) $_SESSION['user_id']));
    }

    /**
     * Record candidate acceptance or decline.
     */
    public function respond($id = null): void {
        $offerId  = (int)($id ?? $_POST['offer_id'] ?? 0);
        $decision = trim((string)($_POST['decision'] ?? ''));
        $reason   = trim((string)($_POST['reason'] ?? ''));
        $this->change($offerId, 'offer.release', $decision === 'accepted' ? 'Offer accepted. Continue in Pre-Joining & BGV.' : 'Offer declined.',
            fn(PDO $db) => $this->offerService->candidateResponse($db, $offerId, $decision, $reason ?: null));
    }

    /**
     * Take an offer back.
     */
    public function withdraw($id = null): void {
        $offerId = (int) $id;
        $this->change($offerId, 'offer.create', 'Offer withdrawn.',
            fn(PDO $db) => $this->offerService->withdrawOffer($db, $offerId, trim((string) ($_POST['reason'] ?? '')), (int) $_SESSION['user_id']));
    }

    private function change(int $offerId, ?string $permission, string $message, callable $action): void {
        $this->requirePost('recruitment/offers');
        $permission === null ? $this->needOffers() : $this->need($permission);
        $db = Database::getInstance()->getConnection();
        $offer = $this->find($db, $offerId);
        try {
            $action($db, $offer);
        } catch (Throwable $e) {
            $this->failed("recruitment_offer/show/{$offerId}", $e);
        }
        $this->audit('UPDATE', 'recruitment_offer', $offerId, ['status' => $offer['status']], ['result' => $message]);
        $this->done("recruitment_offer/show/{$offerId}", $message);
    }
}
