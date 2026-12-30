<?php
/**
 * Raptor CRM — Recruitment Candidate Controller (Sprint 4)
 * -------------------------------------------------------------------------
 * Manages the Candidate master directory, Candidate 360 profile view,
 * manual profile intake, secure document downloads, and recruiter notes.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/CandidateService.php';
require_once __DIR__ . '/../services/recruitment/CandidateDeduplicationService.php';
require_once __DIR__ . '/../services/recruitment/ApplicationStageService.php';
require_once __DIR__ . '/../core/Storage.php';

require_once __DIR__ . '/../services/recruitment/ScreeningService.php';
require_once __DIR__ . '/../services/recruitment/CandidateMailer.php';

class RecruitmentCandidateController extends Controller {
    use RecruitmentAccess;

    private CandidateService $candidateService;
    private CandidateDeduplicationService $dedupService;

    public function __construct() {
        $this->requireRecruitment();

        $this->dedupService = new CandidateDeduplicationService();
        $this->candidateService = new CandidateService($this->dedupService);
    }

    private const DOCUMENT_TYPES = ['resume', 'cover_letter', 'portfolio', 'certificate', 'id_proof', 'salary_slip'];

    private const MIME = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
    ];

    /**
     * Candidate master directory.
     */
    public function index(): void {
        $this->need('candidate.view');
        $db = Database::getInstance()->getConnection();
        $filters = [
            'search'         => (string) ($_GET['search'] ?? ''),
            'source'         => (string) ($_GET['source'] ?? ''),
            'is_blacklisted' => (string) ($_GET['is_blacklisted'] ?? ''),
            'min_exp'        => (string) ($_GET['min_exp'] ?? '')
        ];

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = 25;
        $results = $this->candidateService->listCandidates($db, $filters, $limit, ($page - 1) * $limit, $this->recruitmentScope());

        $this->viewWithLayout('recruitment/candidates/index', 'main', [
            'title'       => 'Candidate Directory | Raptor ATS',
            'active_tab'  => 'recruitment_candidates',
            'candidates'  => $results['records'],
            'total'       => $results['total'],
            'page'        => $page,
            'pages'       => max(1, (int) ceil($results['total'] / $limit)),
            'filters'     => $filters,
            'csrf_token'  => $this->generateCsrfToken()
        ]);
    }

    /**
     * Candidate 360 profile.
     */
    public function show($id = null): void {
        $this->need('candidate.view');
        $candidateId = (int) ($id ?? $_GET['id'] ?? 0);
        $db = Database::getInstance()->getConnection();
        $role = (string) ($_SESSION['user_role'] ?? 'employee');
        $scope = $this->recruitmentScope();
        $this->requireInScope($db, 'candidate', $candidateId);

        $candidate = $this->candidateService->getCandidateById($db, $candidateId, (int) $_SESSION['user_id'], $role, $scope);
        if (!$candidate) {
            $this->notFound('Candidate');
        }

        $jobs = [];
        if ($this->may('candidate.edit') && (int) $candidate['is_blacklisted'] === 0) {
            $stmt = $db->prepare("SELECT j.job_id, j.title, j.job_code FROM recruitment_jobs j
                                  WHERE j.status IN ('published', 'paused')
                                    AND NOT EXISTS (SELECT 1 FROM recruitment_applications a WHERE a.job_id = j.job_id AND a.candidate_id = :cid)
                                  ORDER BY j.title");
            $stmt->execute([':cid' => $candidateId]);
            $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $this->viewWithLayout('recruitment/candidates/profile', 'main', [
            'title'      => "Candidate: {$candidate['first_name']} {$candidate['last_name']} | Raptor ATS",
            'active_tab' => 'recruitment_candidates',
            'candidate'  => $candidate,
            'open_jobs'  => $jobs,
            'role'       => $role,
            'csrf_token' => $this->generateCsrfToken()
        ]);
    }

    /**
     * Profile alias for show().
     */
    public function profile($id = null): void {
        $this->show($id);
    }

    /**
     * Add manual candidate intake form.
     */
    public function create(): void {
        $this->need('candidate.create');
        $this->showForm($this->oldInput(), null);
    }

    /**
     * Change a candidate's details.
     */
    public function edit($id = null): void {
        $this->need('candidate.edit');
        $db = Database::getInstance()->getConnection();
        $candidate = $this->candidateService->getCandidateById($db, (int) $id, (int) $_SESSION['user_id'], (string) $_SESSION['user_role']);
        if (!$candidate) {
            $this->notFound('Candidate');
        }
        $this->showForm(array_merge($candidate, $this->oldInput()), (int) $id);
    }

    private function showForm(array $form, ?int $candidateId): void {
        $this->viewWithLayout('recruitment/candidates/create', 'main', [
            'title'        => ($candidateId ? 'Edit' : 'Add') . ' Candidate | Raptor ATS',
            'active_tab'   => 'recruitment_candidates',
            'form'         => $form,
            'candidate_id' => $candidateId,
            'csrf_token'   => $this->generateCsrfToken()
        ]);
    }

    private function payload(): array {
        $text = static fn(string $key, string $default = '') => trim((string) ($_POST[$key] ?? $default));
        $number = static fn(string $key) => is_numeric($_POST[$key] ?? '') ? (float) $_POST[$key] : null;
        return [
            'first_name'             => $text('first_name'),
            'last_name'              => $text('last_name'),
            'email'                  => $text('email'),
            'phone'                  => $text('phone'),
            'current_company'        => $text('current_company'),
            'current_designation'    => $text('current_designation'),
            'total_experience_years' => $number('total_experience_years') ?? 0.0,
            'primary_skills'         => $text('primary_skills'),
            'secondary_skills'       => $text('secondary_skills'),
            'highest_education'      => $text('highest_education'),
            'city'                   => $text('city'),
            'country'                => $text('country', 'India') ?: 'India',
            'notice_period_days'     => $number('notice_period_days') !== null ? (int) $number('notice_period_days') : null,
            'current_ctc'            => $number('current_ctc'),
            'expected_ctc'           => $number('expected_ctc'),
            'linkedin_url'           => $text('linkedin_url'),
            'portfolio_url'          => $text('portfolio_url'),
            'source'                 => $text('source', 'direct') ?: 'direct',
            'source_detail'          => $text('source_detail')
        ];
    }

    /** Validate and store an uploaded file; null when none was chosen. */
    private function storeUpload(string $field): ?array {
        $file = $_FILES[$field] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        try {
            $key = Storage::put($file, 'recruitment_resumes', Storage::WORD_TYPES);
        } catch (Throwable $e) {
            error_log('Candidate document refused: ' . $e->getMessage());
            throw new InvalidArgumentException('The file could not be saved. Please choose a PDF, Word, JPG or PNG file of up to 5 MB.');
        }
        return ['key' => $key, 'name' => mb_substr((string) $file['name'], 0, 200), 'size' => (int) $file['size'],
                'mime' => self::MIME[strtolower(pathinfo($key, PATHINFO_EXTENSION))] ?? 'application/octet-stream'];
    }

    /**
     * Store manual candidate intake.
     */
    public function store(): void {
        $this->requirePost('recruitment/candidates');
        $this->need('candidate.create');
        $db = Database::getInstance()->getConnection();
        $userId = (int) $_SESSION['user_id'];
        $payload = $this->payload();

        try {
            $this->candidateService->validateProfile($payload);
            $file = $this->storeUpload('resume');
            $result = $this->candidateService->createOrUpdateCandidate($db, $payload, $userId);
            if ($file) {
                $this->candidateService->attachDocument($db, (int) $result['candidate_id'], 'resume', $file['key'], $file['name'], $file['size'], $file['mime'], true, $userId);
            }
        } catch (Throwable $e) {
            $this->failed('recruitment_candidate/create', $e, true);
        }

        $this->audit('CREATE', 'recruitment_candidate', $result['candidate_id']);
        $message = !empty($result['is_duplicate'])
            ? 'This person was already in the database (same email or phone), so their profile was updated.'
            : 'Candidate added.';
        if (!empty($result['same_name'])) {
            $_SESSION['flash_warning'] = 'Another candidate has the same or a very similar name: ' . implode(', ', $result['same_name']) . '. Please check they are different people.';
        }
        $this->done('recruitment_candidate/show/' . $result['candidate_id'], $message);
    }

    /**
     * Save changed candidate details.
     */
    public function update($id = null): void {
        $this->requirePost('recruitment/candidates');
        $this->need('candidate.edit');
        $candidateId = (int) $id;
        $this->requireInScope(Database::getInstance()->getConnection(), 'candidate', $candidateId);
        try {
            $this->candidateService->updateCandidate(Database::getInstance()->getConnection(), $candidateId, $this->payload());
        } catch (Throwable $e) {
            $this->failed('recruitment_candidate/edit/' . $candidateId, $e, true);
        }
        $this->audit('UPDATE', 'recruitment_candidate', $candidateId);
        $this->done('recruitment_candidate/show/' . $candidateId, 'Candidate details saved.');
    }

    /**
     * Put this candidate forward for a job.
     */
    public function apply($id = null): void {
        $this->requirePost('recruitment/candidates');
        $this->need('candidate.edit');
        $candidateId = (int) $id;
        $this->requireInScope(Database::getInstance()->getConnection(), 'candidate', $candidateId);
        try {
            $result = (new ApplicationStageService())->createApplication(Database::getInstance()->getConnection(), $candidateId, (int) ($_POST['job_id'] ?? 0), (int) $_SESSION['user_id']);
        } catch (Throwable $e) {
            $this->failed('recruitment_candidate/show/' . $candidateId, $e);
        }
        $this->audit('CREATE', 'recruitment_application', $result['application_id']);
        $this->done('recruitment_candidate/show/' . $candidateId, "Added to the pipeline as {$result['application_code']}.");
    }

    /**
     * Add a document to the profile.
     */
    public function upload($id = null): void {
        $this->requirePost('recruitment/candidates');
        $this->need('candidate.edit');
        $candidateId = (int) $id;
        $type = (string) ($_POST['document_type'] ?? '');
        $db = Database::getInstance()->getConnection();
        try {
            if (!in_array($type, self::DOCUMENT_TYPES, true)) {
                throw new InvalidArgumentException('Please choose what kind of document this is.');
            }
            $this->requireInScope($db, 'candidate', $candidateId);
            $file = $this->storeUpload('document');
            if (!$file) {
                throw new InvalidArgumentException('Please choose a file.');
            }
            $this->candidateService->attachDocument($db, $candidateId, $type, $file['key'], $file['name'], $file['size'], $file['mime'], $type === 'resume', (int) $_SESSION['user_id']);
        } catch (Throwable $e) {
            $this->failed('recruitment_candidate/show/' . $candidateId, $e);
        }
        $this->done('recruitment_candidate/show/' . $candidateId, 'Document added.');
    }

    /**
     * Add internal recruiter note.
     */
    public function addNote($id = null): void {
        $this->requirePost('recruitment/candidates');
        $this->need('candidate.view');
        $candidateId = (int) ($id ?? $_POST['candidate_id'] ?? 0);
        $noteText = trim((string) ($_POST['note_text'] ?? ''));
        $applicationId = !empty($_POST['application_id']) ? (int) $_POST['application_id'] : null;
        $db = Database::getInstance()->getConnection();
        $this->requireInScope($db, 'candidate', $candidateId);
        if ($noteText === '') {
            $this->failed('recruitment_candidate/show/' . $candidateId, 'Please write a note first.');
        }
        $this->candidateService->addNote($db, $candidateId, $noteText, (int) $_SESSION['user_id'], $applicationId, !empty($_POST['is_confidential']));
        $this->done('recruitment_candidate/show/' . $candidateId, 'Note added.');
    }

    /**
     * Blacklist candidate profile.
     */
    public function blacklist($id = null): void {
        $this->requirePost('recruitment/candidates');
        $this->need('candidate.edit');
        $candidateId = (int) ($id ?? $_POST['candidate_id'] ?? 0);
        $this->requireInScope(Database::getInstance()->getConnection(), 'candidate', $candidateId);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if ($reason === '') {
            $this->failed('recruitment_candidate/show/' . $candidateId, 'Please give a reason for blacklisting.');
        }
        $this->candidateService->blacklistCandidate(Database::getInstance()->getConnection(), $candidateId, $reason, (int) $_SESSION['user_id']);
        $this->audit('BLACKLIST', 'recruitment_candidate', $candidateId, null, ['reason' => $reason]);
        $this->done('recruitment_candidate/show/' . $candidateId, 'Candidate blacklisted.');
    }

    /**
     * Take a candidate off the blacklist.
     */
    public function unblacklist($id = null): void {
        $this->requirePost('recruitment/candidates');
        $this->need('candidate.edit');
        $candidateId = (int) $id;
        $this->requireInScope(Database::getInstance()->getConnection(), 'candidate', $candidateId);
        $this->candidateService->unblacklistCandidate(Database::getInstance()->getConnection(), $candidateId, (int) $_SESSION['user_id']);
        $this->audit('UNBLACKLIST', 'recruitment_candidate', $candidateId);
        $this->done('recruitment_candidate/show/' . $candidateId, 'Candidate removed from the blacklist.');
    }

    /**
     * Secure candidate document download endpoint.
     * Enforces active authenticated session and returns 403 Forbidden if unauthenticated.
     */
    public function downloadDocument($id = null): void {
        $this->need('candidate.view');
        $db = Database::getInstance()->getConnection();
        $doc = $this->candidateService->getDocumentById($db, (int) ($id ?? $_GET['id'] ?? 0));
        if (!$doc) {
            $this->notFound('Document');
        }
        $this->requireInScope($db, 'candidate', (int) $doc['candidate_id']);

        $filePath = Storage::path($doc['storage_key']);
        if (!$filePath || !file_exists($filePath)) {
            $this->notFound('Document file');
        }

        // The type comes from the checked, stored file, never from what the uploader's browser claimed.
        $ext = strtolower(pathinfo($doc['storage_key'], PATHINFO_EXTENSION));
        $inline = in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true);
        $name = preg_replace('/[^A-Za-z0-9 ._-]+/', '_', basename((string) $doc['file_name'])) ?: 'document.' . $ext;
        header('Content-Type: ' . (self::MIME[$ext] ?? 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . filesize($filePath));
        readfile($filePath);
        exit;
    }
}
