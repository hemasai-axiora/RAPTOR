<?php
/**
 * Raptor CRM — Recruitment Onboarding & Conversion Controller (Sprint 8)
 * -------------------------------------------------------------------------
 * Manages background verification, pre-joining document checklists, and
 * idempotent conversion of hired candidates into permanent employees.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/BackgroundVerificationService.php';
require_once __DIR__ . '/../services/recruitment/EmployeeConversionService.php';

require_once __DIR__ . '/../services/recruitment/ApplicationStageService.php';

class RecruitmentOnboardingController extends Controller {
    use RecruitmentAccess;

    private BackgroundVerificationService $bgvService;
    private EmployeeConversionService $conversionService;

    public function __construct() {
        $this->requireRecruitment();

        $this->bgvService        = new BackgroundVerificationService();
        $this->conversionService = new EmployeeConversionService();
    }

    /**
     * Onboarding, BGV, and pre-joining dashboard.
     */
    public function index(): void {
        $this->need('onboarding.manage');
        $db = Database::getInstance()->getConnection();
        $filter = (string) ($_GET['show'] ?? 'open');

        $candidates = $db->query("
            SELECT a.application_id, a.application_code, a.current_stage, a.converted_employee_id,
                   c.candidate_id, c.first_name, c.last_name, c.email, c.phone, c.candidate_code,
                   j.title AS job_title, j.department, e.employee_code,
                   o.offer_code, o.job_title AS offer_title, o.proposed_joining_date, o.annual_ctc, o.status AS offer_status,
                   (SELECT COUNT(*) FROM recruitment_background_checks b WHERE b.application_id = a.application_id) AS checks_total,
                   (SELECT COUNT(*) FROM recruitment_background_checks b WHERE b.application_id = a.application_id AND b.status IN ('passed', 'clear')) AS checks_passed,
                   (SELECT COUNT(*) FROM recruitment_background_checks b WHERE b.application_id = a.application_id AND b.status IN ('failed', 'flagged', 'discrepancy')) AS checks_bad,
                   (SELECT COUNT(*) FROM recruitment_pre_joining_checklist p WHERE p.application_id = a.application_id) AS items_total,
                   (SELECT COUNT(*) FROM recruitment_pre_joining_checklist p WHERE p.application_id = a.application_id AND p.is_completed = 1) AS items_done
            FROM recruitment_applications a
            JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
            JOIN recruitment_jobs j ON a.job_id = j.job_id
            LEFT JOIN recruitment_offers o ON o.application_id = a.application_id AND o.status = 'accepted'
            LEFT JOIN employees e ON e.employee_id = a.converted_employee_id
            WHERE a.current_stage IN (" . ($filter === 'joined' ? "'hired'" : "'offer_accepted', 'bgv', 'pre_joining'") . ")
            ORDER BY o.proposed_joining_date, a.application_id DESC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $this->viewWithLayout('recruitment/onboarding/index', 'main', [
            'title'       => 'Onboarding & Employee Conversion | Raptor ATS',
            'active_tab'  => 'recruitment_onboarding',
            'candidates'  => $candidates,
            'filter'      => $filter,
            'csrf_token'  => $this->generateCsrfToken()
        ]);
    }

    /** Candidate, job and accepted offer of an application in the pre-joining phase. */
    private function find(PDO $db, int $applicationId): array {
        $stmt = $db->prepare("
            SELECT a.*, c.first_name, c.last_name, c.email, c.phone, c.candidate_code, j.title AS job_title, j.department,
                   o.offer_id, o.offer_code, o.job_title AS offer_title, o.proposed_joining_date, e.employee_code
            FROM recruitment_applications a
            JOIN recruitment_candidates c ON c.candidate_id = a.candidate_id
            JOIN recruitment_jobs j ON j.job_id = a.job_id
            LEFT JOIN recruitment_offers o ON o.application_id = a.application_id AND o.status = 'accepted'
            LEFT JOIN employees e ON e.employee_id = a.converted_employee_id
            WHERE a.application_id = :id
        ");
        $stmt->execute([':id' => $applicationId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$app || !in_array($app['current_stage'], ['offer_accepted', 'bgv', 'pre_joining', 'hired'], true)) {
            $this->notFound('Pre-joining record');
        }
        return $app;
    }

    /**
     * Background checks and document checklist for one person.
     */
    public function show($id = null): void {
        $this->need('onboarding.manage');
        $db = Database::getInstance()->getConnection();
        $applicationId = (int) $id;
        $app = $this->find($db, $applicationId);

        $this->viewWithLayout('recruitment/onboarding/show', 'main', [
            'title'       => "Pre-Joining: {$app['first_name']} {$app['last_name']} | Raptor ATS",
            'active_tab'  => 'recruitment_onboarding',
            'app'         => $app,
            'checks'      => $this->bgvService->getChecksForApplication($db, $applicationId),
            'checklist'   => $this->bgvService->getPreJoiningChecklist($db, $applicationId),
            'open_points' => $this->bgvService->openPoints($db, $applicationId),
            'can_convert' => $this->may('convert.employee'),
            'csrf_token'  => $this->generateCsrfToken()
        ]);
    }

    /** Run a change on one person's pre-joining record and come back to it. */
    private function change(int $applicationId, string $message, callable $action): void {
        $this->requirePost('recruitment/onboarding');
        $this->need('onboarding.manage');
        $db = Database::getInstance()->getConnection();
        $app = $this->find($db, $applicationId);
        $route = 'recruitment_onboarding/show/' . $applicationId;
        if ($app['current_stage'] === 'hired') {
            $this->failed($route, 'This person has already joined; the record is closed.');
        }
        try {
            $action($db, $app);
        } catch (Throwable $e) {
            $this->failed($route, $e);
        }
        $this->audit('UPDATE', 'recruitment_onboarding', $applicationId, null, ['change' => $message]);
        $this->done($route, $message);
    }

    /**
     * Start the chosen background checks.
     */
    public function startChecks($id = null): void {
        $applicationId = (int) $id;
        $this->change($applicationId, 'Background verification started.', function (PDO $db) use ($applicationId) {
            $provider = mb_substr(trim((string) ($_POST['provider_name'] ?? '')), 0, 100) ?: 'internal';
            $this->bgvService->initiateChecks($db, $applicationId, array_map('strval', (array) ($_POST['check_types'] ?? [])), $provider);
        });
    }

    /**
     * Record the result of a background check.
     */
    public function updateCheck($id = null): void {
        $applicationId = (int) $id;
        $this->change($applicationId, 'Background check updated.', function (PDO $db) use ($applicationId) {
            $bgvId = (int) ($_POST['bgv_id'] ?? 0);
            $this->belongs($db, 'recruitment_background_checks', 'bgv_id', $bgvId, $applicationId);
            $this->bgvService->updateCheckStatus($db, $bgvId, (string) ($_POST['status'] ?? ''), trim((string) ($_POST['findings'] ?? '')) ?: null, (int) $_SESSION['user_id']);
        });
    }

    /** Guard against a check or checklist item of a different person. Table and column are fixed names. */
    private function belongs(PDO $db, string $table, string $key, int $id, int $applicationId): void {
        $stmt = $db->prepare("SELECT 1 FROM {$table} WHERE {$key} = :id AND application_id = :aid");
        $stmt->execute([':id' => $id, ':aid' => $applicationId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException('That item does not belong to this person.');
        }
    }

    /**
     * Tick or untick a pre-joining document checklist item.
     */
    public function verifyChecklist(): void {
        $applicationId = (int) ($_POST['application_id'] ?? 0);
        $done = ($_POST['is_completed'] ?? '1') === '1';
        $this->change($applicationId, $done ? 'Document marked as received.' : 'Document marked as not received.', function (PDO $db) use ($applicationId, $done) {
            $itemId = (int) ($_POST['item_id'] ?? 0);
            $this->belongs($db, 'recruitment_pre_joining_checklist', 'item_id', $itemId, $applicationId);
            $done ? $this->bgvService->verifyChecklistItem($db, $itemId, (int) $_SESSION['user_id']) : $this->bgvService->reopenChecklistItem($db, $itemId);
        });
    }

    /**
     * Background checks are finished: only paperwork is left before joining.
     */
    public function moveToPreJoining($id = null): void {
        $applicationId = (int) $id;
        $this->change($applicationId, 'Moved to pre-joining.', function (PDO $db, array $app) use ($applicationId) {
            foreach ($this->bgvService->getChecksForApplication($db, $applicationId) ?: [['status' => 'missing']] as $check) {
                if (!in_array($check['status'], ['passed', 'clear'], true)) {
                    throw new RuntimeException('Finish all background checks first.');
                }
            }
            if ($app['current_stage'] !== 'pre_joining') {
                (new ApplicationStageService())->transitionStage($db, $applicationId, 'pre_joining', (int) $_SESSION['user_id'], 'BGV_CLEARED', 'Background verification finished.');
            }
        });
    }

    /**
     * View 1-click employee conversion confirmation gate.
     */
    public function convert($id = null): void {
        $this->need('convert.employee');
        $applicationId = (int)($id ?? $_GET['id'] ?? 0);
        $db = Database::getInstance()->getConnection();
        $check = $this->conversionService->canConvertApplication($db, $applicationId);
        if (!$check['can_convert']) {
            $this->failed('recruitment/onboarding', $check['reason']);
        }
        $appData = $check['application'];

        $stmtCand = $db->prepare("SELECT * FROM recruitment_candidates WHERE candidate_id = :id");
        $stmtCand->execute([':id' => $appData['candidate_id']]);
        $cand = $stmtCand->fetch(PDO::FETCH_ASSOC);

        $stmtOff = $db->prepare("SELECT * FROM recruitment_offers WHERE offer_id = :id");
        $stmtOff->execute([':id' => $appData['offer_id']]);
        $offer = $stmtOff->fetch(PDO::FETCH_ASSOC);

        $this->viewWithLayout('recruitment/onboarding/convert', 'main', [
            'title'          => "Convert Candidate: {$cand['first_name']} {$cand['last_name']} | Raptor ATS",
            'active_tab'     => 'recruitment_onboarding',
            'application'    => $appData,
            'candidate'      => $cand,
            'offer'          => $offer,
            'form'           => $this->oldInput(),
            'departments'    => $this->departmentNames($db),
            'open_points'    => $this->bgvService->openPoints($db, $applicationId),
            'has_failed'     => $this->bgvService->hasFailedCheck($db, $applicationId),
            'suggested_code' => $this->conversionService->generateEmployeeCode($db),
            'csrf_token'     => $this->generateCsrfToken()
        ]);
    }

    /**
     * Execute 1-click conversion into Raptor HRMS employees.
     */
    public function executeConversion(): void {
        $this->requirePost('recruitment/onboarding');
        $this->need('convert.employee');
        $db = Database::getInstance()->getConnection();
        $userId = (int) $_SESSION['user_id'];
        $applicationId = (int) ($_POST['application_id'] ?? 0);
        $text = static fn(string $key) => trim((string) ($_POST[$key] ?? ''));
        $monthly = (float) $text('monthly_salary');
        $pf = !empty($_POST['pf_applicable']);
        $reason = $text('override_reason');

        try {
            if ($this->bgvService->hasFailedCheck($db, $applicationId)) {
                throw new RuntimeException('A background check failed, so this person cannot be converted. Update the check or reject the application.');
            }
            $openPoints = $this->bgvService->openPoints($db, $applicationId);
            if ($openPoints && $reason === '') {
                throw new RuntimeException('Checks or documents are still open. Finish them, or explain why this person joins without them.');
            }
            if ($monthly <= 0) {
                throw new InvalidArgumentException('Please enter the monthly salary for the employee record.');
            }
            $joining = DateTime::createFromFormat('Y-m-d', $text('date_of_joining'));
            if (!$joining || $joining->format('Y-m-d') !== $text('date_of_joining')) {
                throw new InvalidArgumentException('Please enter a valid joining date.');
            }
            $result = $this->conversionService->convertCandidateToEmployee($db, $applicationId, [
                'employee_code'      => $text('employee_code'),
                'job_title'          => $text('job_title'),
                'department'         => $text('department'),
                'work_location'      => $text('work_location'),
                'employment_type'    => $text('employment_type'),
                'date_of_joining'    => $text('date_of_joining'),
                'monthly_salary'     => $monthly,
                'pf_applicable'      => $pf,
                'temporary_password' => (string) ($_POST['temporary_password'] ?? '')
            ], $userId);
        } catch (Throwable $e) {
            unset($_POST['temporary_password']);
            $this->failed('recruitment_onboarding/convert/' . $applicationId, $e, true);
        }

        if ($result['already_converted']) {
            $this->done('recruitment/onboarding&show=joined', 'This person was already converted to an employee.');
        }

        // Same follow-up as adding a user by hand: pay grade and salary structure from the monthly amount
        try {
            $payroll = $this->model('Payroll');
            $db->prepare('UPDATE employees SET pay_grade = :grade WHERE employee_id = :id')
               ->execute([':grade' => Payroll::deriveBandFromCtc($monthly), ':id' => $result['employee_id']]);
            $payroll->syncSalaryStructureFromCtc($result['employee_id'], $monthly, $pf, $userId, 'New hire from recruitment', $text('date_of_joining'));
        } catch (Throwable $e) {
            error_log('Recruitment salary structure: ' . $e->getMessage());
            $_SESSION['flash_warning'] = 'The employee was created, but the salary structure was not. Please add it in Payroll.';
        }
        $this->audit('CONVERT', 'recruitment_application', $applicationId, null,
            ['employee_id' => $result['employee_id'], 'open_points' => $openPoints, 'override_reason' => $reason]);
        $this->done('recruitment/onboarding&show=joined', "{$result['employee_code']} created. The new employee can now sign in with their email address"
            . (($_POST['temporary_password'] ?? '') !== '' ? ' and the temporary password.' : ' after using "Forgot password".'));
    }
}
