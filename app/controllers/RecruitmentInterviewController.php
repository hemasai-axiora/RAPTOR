<?php
/**
 * Raptor CRM — Recruitment Interview & Scorecard Controller (Sprint 5)
 * -------------------------------------------------------------------------
 * Manages interview calendar, multi-round scheduling, conflict detection,
 * and blind interview scorecard evaluations.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/RecruitmentAccess.php';

require_once __DIR__ . '/../services/recruitment/InterviewService.php';
require_once __DIR__ . '/../services/recruitment/InterviewEvaluationService.php';
require_once __DIR__ . '/../services/recruitment/ScreeningService.php';

class RecruitmentInterviewController extends Controller {
    use RecruitmentAccess;

    private InterviewService $interviewService;
    private InterviewEvaluationService $evalService;
    private ScreeningService $screeningService;

    public function __construct() {
        $this->requireAuth(); // panel members from any team may open their own scorecard

        $this->interviewService = new InterviewService();
        $this->evalService      = new InterviewEvaluationService();
        $this->screeningService = new ScreeningService();
    }

    private function day(string $value, string $default): string {
        $date = DateTime::createFromFormat('Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : $default;
    }

    /**
     * Interview calendar and schedule view.
     */
    public function index(): void {
        $this->requireRecruitment();
        $this->need('application.view');
        $db = Database::getInstance()->getConnection();
        $scope = $this->recruitmentScope();

        // Defaults to the current week, Monday to Sunday
        $startDate   = $this->day((string) ($_GET['start_date'] ?? ''), date('Y-m-d', strtotime('monday this week')));
        $endDate     = $this->day((string) ($_GET['end_date'] ?? ''), date('Y-m-d', strtotime($startDate . ' +6 days')));
        if ($endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }
        $interviewer = !empty($_GET['interviewer_id']) ? (int)$_GET['interviewer_id'] : null;
        $department  = !empty($_GET['department']) ? trim((string)$_GET['department']) : null;
        $canSchedule = $this->may('interview.schedule');

        $applications = [];
        if ($canSchedule) {
            $applications = $db->query("
                SELECT a.application_id, a.application_code, c.first_name, c.last_name, j.title AS job_title,
                       (SELECT COUNT(*) FROM recruitment_interviews i WHERE i.application_id = a.application_id AND i.status <> 'cancelled') AS rounds
                FROM recruitment_applications a
                JOIN recruitment_candidates c ON a.candidate_id = c.candidate_id
                JOIN recruitment_jobs j ON a.job_id = j.job_id
                JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id
                WHERE a.current_stage IN ('applied', 'screening', 'shortlisted', 'assessment', 'technical_interview', 'hr_interview', 'final_interview')
                  AND c.is_blacklisted = 0 AND " . RecruitmentScope::requisition($scope) . "
                ORDER BY c.first_name, c.last_name
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $this->viewWithLayout('recruitment/interviews/index', 'main', [
            'title'               => 'Interview Calendar & Coordination | Raptor ATS',
            'active_tab'          => 'recruitment_interviews',
            'events'              => $this->interviewService->getCalendar($db, $startDate, $endDate, $interviewer, $department, $scope, (int) $_SESSION['user_id'], true),
            'interviewers'        => $this->activePeople($db),
            'departments'         => $this->departmentNames($db),
            'active_applications' => $applications,
            'selected_application'=> (int) ($_GET['application_id'] ?? 0),
            'can_schedule'        => $canSchedule,
            'user_id'             => (int) $_SESSION['user_id'],
            'form'                => $this->oldInput(),
            'start_date'          => $startDate,
            'end_date'            => $endDate,
            'selected_user_id'    => $interviewer,
            'selected_dept'       => $department,
            'csrf_token'          => $this->generateCsrfToken()
        ]);
    }

    /** Start and end from a form, checked. Interviews cannot be booked in the past. */
    private function slot(): array {
        $start = strtotime((string) ($_POST['scheduled_start'] ?? ''));
        $end = strtotime((string) ($_POST['scheduled_end'] ?? ''));
        if (!$start || !$end) {
            throw new InvalidArgumentException('Please enter a start and an end time.');
        }
        if ($start < time()) {
            throw new InvalidArgumentException('The interview start time is in the past.');
        }
        return [date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $end)];
    }

    private function backToWeekOf(string $start): string {
        return 'recruitment/interviews&start_date=' . date('Y-m-d', strtotime('monday this week', strtotime($start)));
    }

    /**
     * Schedule an interview round with conflict check.
     */
    public function store(): void {
        $this->requireRecruitment();
        $this->requirePost('recruitment/interviews');
        $this->need('interview.schedule');
        $db = Database::getInstance()->getConnection();
        $applicationId = (int) ($_POST['application_id'] ?? 0);
        $panel = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['panel_user_ids'] ?? [])))));

        try {
            if ($applicationId <= 0) {
                throw new InvalidArgumentException('Please choose a candidate.');
            }
            $this->requireInScope($db, 'application', $applicationId);
            [$start, $end] = $this->slot();
            $result = $this->interviewService->scheduleInterview($db, [
                'application_id'   => $applicationId,
                'round_number'     => max(1, min(20, (int) ($_POST['round_number'] ?? 1))),
                'round_name'       => mb_substr(trim((string) ($_POST['round_name'] ?? '')), 0, 100),
                'interview_type'   => trim((string) ($_POST['interview_type'] ?? 'technical')),
                'interview_mode'   => trim((string) ($_POST['interview_mode'] ?? 'video')),
                'scheduled_start'  => $start,
                'scheduled_end'    => $end,
                'meeting_link'     => trim((string) ($_POST['meeting_link'] ?? '')),
                'location_details' => trim((string) ($_POST['location_details'] ?? ''))
            ], $panel, (int) $_SESSION['user_id']);
        } catch (Throwable $e) {
            $this->failed('recruitment/interviews', $e, true);
        }

        $this->audit('CREATE', 'recruitment_interview', $result['interview_id']);
        $this->tellPanel($db, $result['interview_id'], 'You have an interview to conduct');
        $this->done($this->backToWeekOf($start), 'Interview scheduled for ' . date('D d M, h:i A', strtotime($start)) . '. The candidate will be invited by email.');
    }

    private function tellPanel(PDO $db, int $interviewId, string $title): void {
        $interview = $this->interviewService->getInterviewById($db, $interviewId);
        foreach ($interview['panel'] ?? [] as $member) {
            $this->tell((int) $member['interviewer_user_id'], $title,
                "{$interview['first_name']} {$interview['last_name']} - {$interview['round_name']}, " . date('D d M, h:i A', strtotime($interview['scheduled_start'])),
                'recruitment_interview/evaluate/' . $interviewId);
        }
    }

    /**
     * Move an interview to another time.
     */
    public function reschedule($id = null): void {
        $this->changeInterview((int) $id, 'Interview moved', function (PDO $db, int $interviewId, string $reason): string {
            [$start, $end] = $this->slot();
            $this->interviewService->rescheduleInterview($db, $interviewId, $start, $end, $reason, (int) $_SESSION['user_id']);
            return 'Interview moved to ' . date('D d M, h:i A', strtotime($start)) . '. The candidate will be told by email.';
        });
    }

    /**
     * Cancel an interview.
     */
    public function cancel($id = null): void {
        $this->changeInterview((int) $id, 'Interview cancelled', function (PDO $db, int $interviewId, string $reason): string {
            $this->interviewService->cancelInterview($db, $interviewId, $reason, (int) $_SESSION['user_id']);
            return 'Interview cancelled. The candidate will be told by email.';
        });
    }

    /**
     * The candidate did not turn up.
     */
    public function noShow($id = null): void {
        $this->changeInterview((int) $id, 'Candidate did not attend', function (PDO $db, int $interviewId, string $reason): string {
            $this->interviewService->markNoShow($db, $interviewId, $reason);
            return 'Marked as no-show.';
        });
    }

    private function changeInterview(int $interviewId, string $title, callable $action): void {
        $this->requireRecruitment();
        $this->requirePost('recruitment/interviews');
        $this->need('interview.schedule');
        $db = Database::getInstance()->getConnection();
        $this->requireInScope($db, 'interview', $interviewId);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        try {
            if ($reason === '') {
                throw new InvalidArgumentException('Please give a reason.');
            }
            $message = $action($db, $interviewId, $reason);
        } catch (Throwable $e) {
            $this->failed('recruitment/interviews', $e);
        }
        $this->audit('UPDATE', 'recruitment_interview', $interviewId, null, ['change' => $title, 'reason' => $reason]);
        $this->tellPanel($db, $interviewId, $title);
        $interview = $this->interviewService->getInterviewById($db, $interviewId);
        $this->done($this->backToWeekOf($interview['scheduled_start']), $message);
    }

    /** What this person may do with an interview's scorecards, or a "not found" page. */
    private function access(PDO $db, int $interviewId): array {
        $interview = $interviewId > 0 ? $this->interviewService->getInterviewById($db, $interviewId) : null;
        $userId = (int) $_SESSION['user_id'];
        $onPanel = $interview && in_array($userId, array_map('intval', array_column($interview['panel'], 'interviewer_user_id')), true);
        $isHr = in_array((string) ($_SESSION['user_role'] ?? ''), ['admin', 'ceo', 'hr'], true);
        $seesTeam = $interview && !$isHr && Policy::canAccessRecruitment() && $this->may('interview.feedback.view_all')
            && RecruitmentScope::allows($db, $this->recruitmentScope(), 'interview', $interviewId);
        if (!$interview || (!$onPanel && !$isHr && !$seesTeam)) {
            $this->notFound('Interview');
        }
        return ['interview' => $interview, 'on_panel' => $onPanel, 'can_score' => $onPanel || $isHr];
    }

    /**
     * Blind interview scorecard submission view.
     */
    public function evaluate($id = null): void {
        $interviewId = (int)($id ?? $_GET['id'] ?? 0);
        $db = Database::getInstance()->getConnection();
        $userId = (int) $_SESSION['user_id'];
        $access = $this->access($db, $interviewId);
        // Someone who is not scoring (the hiring manager) has nothing to be influenced by, so sees the results.
        $viewAs = $access['on_panel'] ? (string) ($_SESSION['user_role'] ?? 'employee') : 'hr';

        $stmt = $db->prepare('SELECT * FROM recruitment_interview_feedback WHERE interview_id = :iid AND interviewer_user_id = :uid');
        $stmt->execute([':iid' => $interviewId, ':uid' => $userId]);
        $mine = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $this->viewWithLayout('recruitment/interviews/evaluate', 'main', [
            'title'         => "Interview Evaluation: {$access['interview']['round_name']} | Raptor ATS",
            'active_tab'    => 'recruitment_interviews',
            'interview'     => $access['interview'],
            'feedback_data' => $this->evalService->getInterviewFeedback($db, $interviewId, $userId, $viewAs),
            'can_score'     => $access['can_score'] && !in_array($access['interview']['status'], ['cancelled', 'no_show'], true),
            'has_submitted' => (bool) $mine,
            'form'          => array_merge($mine, $this->oldInput()),
            'in_ats'        => Policy::canAccessRecruitment() && $this->may('application.view'),
            'csrf_token'    => $this->generateCsrfToken()
        ]);
    }

    /**
     * Submit interview evaluation scorecard.
     */
    public function submitEvaluation(): void {
        $this->requirePost('recruitment/interviews');
        $db = Database::getInstance()->getConnection();
        $interviewId = (int) ($_POST['interview_id'] ?? 0);
        if (!$this->access($db, $interviewId)['can_score']) {
            $this->denyRecruitment('Only the interview panel and HR can submit a scorecard.');
        }

        try {
            $this->evalService->submitFeedback($db, $interviewId, (int) $_SESSION['user_id'], [
                'technical_rating'       => (int)($_POST['technical_rating'] ?? 0),
                'problem_solving_rating' => (int)($_POST['problem_solving_rating'] ?? 0),
                'communication_rating'   => (int)($_POST['communication_rating'] ?? 0),
                'cultural_fit_rating'    => (int)($_POST['cultural_fit_rating'] ?? 0),
                'overall_rating'         => (int)($_POST['overall_rating'] ?? 0),
                'recommendation'         => trim((string)($_POST['recommendation'] ?? '')),
                'strengths'              => trim((string)($_POST['strengths'] ?? '')),
                'concerns'               => trim((string)($_POST['concerns'] ?? '')),
                'detailed_comments'      => trim((string)($_POST['detailed_comments'] ?? ''))
            ]);
        } catch (Throwable $e) {
            $this->failed("recruitment_interview/evaluate/{$interviewId}", $e, true);
        }
        $this->audit('SCORE', 'recruitment_interview', $interviewId);
        $this->done("recruitment_interview/evaluate/{$interviewId}", 'Your scorecard is saved.');
    }

    /**
     * Initial recruiter screening submission.
     */
    public function screen($id = null): void {
        $this->requireRecruitment();
        $this->requirePost('recruitment/applications');
        $this->need('application.stage.update');
        $db = Database::getInstance()->getConnection();
        $applicationId = (int)($id ?? $_POST['application_id'] ?? 0);
        $this->requireInScope($db, 'application', $applicationId);
        $recommendation = trim((string)($_POST['recommendation'] ?? 'hold'));
        if ($recommendation === 'reject') {
            $this->need('application.reject');
        }

        try {
            $this->screeningService->submitScreening($db, $applicationId, (int) $_SESSION['user_id'], [
                'skills_rating'        => (int)($_POST['skills_rating'] ?? 0),
                'experience_rating'    => (int)($_POST['experience_rating'] ?? 0),
                'communication_rating' => (int)($_POST['communication_rating'] ?? 0),
                'recommendation'       => $recommendation,
                'evaluation_comments'  => trim((string)($_POST['evaluation_comments'] ?? ''))
            ]);
        } catch (Throwable $e) {
            $this->failed('recruitment/applications', $e);
        }
        $this->audit('SCREEN', 'recruitment_application', $applicationId, null, ['recommendation' => $recommendation]);
        $this->done('recruitment/applications', 'Screening saved.');
    }
}
