<?php
// Raptor CRM Performance Controller
//
// Visibility:
//   admin / ceo            → every score, every scoring profile (incl. Managers), profile configuration
//   manager / team_leader  → own score + the people they manage (never other managers)
//   everyone else          → own score + their teammates' scores and the team rating

class PerformanceController extends Controller {
    private const FULL_ACCESS_ROLES = ['admin', 'ceo'];

    private $performanceModel;

    public function __construct() {
        $this->requireAuth();

        if ($_SESSION['user_role'] === 'employer') {
            $this->redirect('index.php?route=dashboard/executive');
        }

        $this->performanceModel = $this->model('Performance');
    }

    public function index() {
        $period = $_GET['period'] ?? 'weekly';
        if (!in_array($period, ['daily', 'weekly', 'monthly'], true)) {
            $period = 'weekly';
        }
        [$start, $end] = $this->performanceModel->periodRange($period, $this->validDate($_GET['start'] ?? null), $this->validDate($_GET['end'] ?? null));

        // Scores calculate themselves in real time for the window being viewed.
        $this->performanceModel->recompute($period, $start, $end);

        $uid = (int) $_SESSION['user_id'];
        $fullAccess = $this->hasFullAccess();
        $isManager = $this->isManagerRole();

        $allVisible = $this->visibleScores($this->performanceModel->getScores($period, $start, $end, $this->scopeUserIds()));

        // Profile tabs: only profiles that actually appear in what this user may see.
        $profiles = [];
        foreach ($this->performanceModel->getProfiles(true) as $p) {
            foreach ($allVisible as $s) {
                if ((int) $s->scoring_profile_id === (int) $p->profile_id) {
                    $profiles[] = $p;
                    break;
                }
            }
        }
        $profileId = isset($_GET['profile']) && $_GET['profile'] !== '' ? (int) $_GET['profile'] : 0;
        $scores = $profileId
            ? array_values(array_filter($allVisible, fn($s) => (int) $s->scoring_profile_id === $profileId))
            : $allVisible;

        $myScore = null;
        foreach ($allVisible as $s) {
            if ((int) $s->user_id === $uid) { $myScore = $s; break; }
        }

        $data = [
            'title' => 'Performance | Raptor CRM',
            'active_tab' => 'performance',
            'period' => $period,
            'start' => $start,
            'end' => $end,
            'scores' => $scores,
            'profiles' => $profiles,
            'profile_id' => $profileId,
            'my_score' => $myScore,
            'team_summaries' => $this->performanceModel->summarizeTeams(
                array_filter($allVisible, fn($s) => empty($s->profile_is_manager))
            ),
            'profile_weights' => $this->performanceModel->profileWeightMap(),
            'component_meta' => Performance::COMPONENT_META,
            'scope_label' =>$fullAccess ? 'All employees' : ($isManager ? 'You and the people you manage' : 'You and your team'),
            'can_manage' => $fullAccess || $isManager,
            'is_admin' => $fullAccess,
        ];

        $this->viewWithLayout('performance/index', 'main', $data);
    }

    public function profile($userId = 0) {
        $userId = (int) ($userId ?: $_SESSION['user_id']);

        if (!$this->canViewProfile($userId)) {
            $this->viewWithLayout('errors/403', 'main', [
                'title' => 'Access Denied',
                'message' => 'You can only view your own performance profile or those of people you manage.'
            ]);
            return;
        }

        $period = $_GET['period'] ?? 'weekly';
        if (!in_array($period, ['weekly', 'monthly'], true)) {
            $period = 'weekly';
        }
        $this->performanceModel->recompute($period);
        $score = $this->performanceModel->getLatestForUser($userId, $period);
        $reviews = $score
            ? $this->performanceModel->getReviews($userId, $score->period, $score->start_date, $score->end_date)
            : [];

        $weights = [];
        if ($score && $score->scoring_profile_id) {
            $weights = $this->performanceModel->profileWeightMap()[(int) $score->scoring_profile_id] ?? [];
        }

        $data = [
            'title' => 'Performance Profile | Raptor CRM',
            'active_tab' => 'performance',
            'score' => $score,
            'weights' => $weights,
            'component_meta' => Performance::COMPONENT_META,
            'reviews' => $reviews,
            'user_id' => $userId,
            'period' => $period,
            'can_review' => $userId !== (int) $_SESSION['user_id'] && $this->canReview($userId),
        ];

        $this->viewWithLayout('performance/profile', 'main', $data);
    }

    public function recompute() {
        if (!($this->hasFullAccess() || $this->isManagerRole()) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=performance/index');
        }
        $this->validateCsrf();
        $period = in_array($_POST['period'] ?? 'weekly', ['daily', 'weekly', 'monthly'], true) ? $_POST['period'] : 'weekly';
        $count = $this->performanceModel->recompute($period, $this->validDate($_POST['start'] ?? null), $this->validDate($_POST['end'] ?? null));
        $this->audit('Recomputed ' . $count . ' performance scores', 'performance');
        $this->redirect('index.php?route=performance/index&period=' . $period);
    }

    /** Legacy global weights form → now lives in the scoring profile settings. */
    public function weights() {
        $this->redirect('index.php?route=performance/settings');
    }

    // ─── Admin: scoring profile configuration ─────────────────────────────

    public function settings() {
        $this->requireFullAccess();
        $profiles = $this->performanceModel->getProfiles(true);
        $profileId = (int) ($_GET['profile'] ?? 0);
        if (!$profileId && $profiles) {
            $profileId = (int) $profiles[0]->profile_id;
        }

        $data = [
            'title' => 'Scoring Profiles | Performance',
            'active_tab' => 'performance',
            'profiles' => $profiles,
            'profile_id' => $profileId,
            'profile' => $profileId ? $this->performanceModel->getProfile($profileId) : null,
            'weights' => $this->performanceModel->profileWeightMap()[$profileId] ?? [],
            'component_meta' => Performance::COMPONENT_META,
            'teams' => $this->performanceModel->getTeamsWithProfiles(),
            'employees' => $this->performanceModel->getEmployeesWithProfiles(),
            'flash' => $_SESSION['perf_flash'] ?? null,
        ];
        unset($_SESSION['perf_flash']);

        $this->viewWithLayout('performance/settings', 'main', $data);
    }

    public function saveProfileWeights() {
        $this->requireFullAccess();
        $this->requirePost();
        $profileId = (int) ($_POST['profile_id'] ?? 0);
        $profile = $profileId ? $this->performanceModel->getProfile($profileId) : null;
        if (!$profile) {
            $this->redirect('index.php?route=performance/settings');
        }
        $weights = is_array($_POST['weights'] ?? null) ? $_POST['weights'] : [];
        $this->performanceModel->saveProfileWeights($profileId, $weights);
        $this->audit('Updated scoring weights for profile ' . $profile->profile_key, 'scoring_profile', $profileId);
        $_SESSION['perf_flash'] = 'Weights saved for ' . $profile->name . '. Scores recalculate on the next leaderboard visit.';
        $this->redirect('index.php?route=performance/settings&profile=' . $profileId);
    }

    public function assignTeams() {
        $this->requireFullAccess();
        $this->requirePost();
        $valid = $this->validProfileIds();
        foreach ((array) ($_POST['teams'] ?? []) as $teamId => $profileId) {
            $pid = (int) $profileId;
            $this->performanceModel->setTeamProfile((int) $teamId, isset($valid[$pid]) ? $pid : null);
        }
        $this->audit('Updated team scoring profile assignments', 'scoring_profile');
        $_SESSION['perf_flash'] = 'Team scoring profiles saved.';
        $this->redirect('index.php?route=performance/settings&profile=' . (int) ($_POST['return_profile'] ?? 0) . '#teams');
    }

    public function assignEmployees() {
        $this->requireFullAccess();
        $this->requirePost();
        $valid = $this->validProfileIds();
        foreach ((array) ($_POST['overrides'] ?? []) as $userId => $profileId) {
            $pid = (int) $profileId;
            $this->performanceModel->setEmployeeProfile((int) $userId, isset($valid[$pid]) ? $pid : null);
        }
        $this->audit('Updated employee scoring profile overrides', 'scoring_profile');
        $_SESSION['perf_flash'] = 'Employee overrides saved.';
        $this->redirect('index.php?route=performance/settings&profile=' . (int) ($_POST['return_profile'] ?? 0) . '#employees');
    }

    public function review($userId) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$this->canReview((int) $userId) || (int) $userId === (int) $_SESSION['user_id']) {
            $this->redirect('index.php?route=performance/index');
        }
        $this->validateCsrf();
        $_POST = filter_input_array(INPUT_POST, FILTER_SANITIZE_SPECIAL_CHARS) ?: [];
        $period = in_array($_POST['period'] ?? 'weekly', ['daily', 'weekly', 'monthly'], true) ? $_POST['period'] : 'weekly';
        $start = $this->validDate($_POST['start_date'] ?? null) ?? date('Y-m-d');
        $end = $this->validDate($_POST['end_date'] ?? null) ?? date('Y-m-d');
        $rating = (int) ($_POST['rating'] ?? 0);
        $this->performanceModel->addReview([
            'user_id' => (int) $userId,
            'reviewer_user_id' => (int) $_SESSION['user_id'],
            'period' => $period,
            'start_date' => $start,
            'end_date' => $end,
            'rating' => ($rating >= 1 && $rating <= 5) ? (string) $rating : '',
            'remarks' => trim($_POST['remarks'] ?? ''),
        ]);
        $this->audit('Added manager review for user #' . (int) $userId, 'manager_review', (int) $userId);
        $this->redirect('index.php?route=performance/profile/' . (int) $userId . '&period=' . urlencode($period));
    }

    // ─── Access helpers ───────────────────────────────────────────────────

    private function role(): string {
        return strtolower($_SESSION['user_role'] ?? '');
    }

    private function hasFullAccess(): bool {
        return in_array($this->role(), self::FULL_ACCESS_ROLES, true);
    }

    private function isManagerRole(): bool {
        return in_array($this->role(), Performance::MANAGER_ROLES, true);
    }

    /** User ids whose scores this user may see (null = everyone). */
    private function scopeUserIds(): ?array {
        $uid = (int) $_SESSION['user_id'];
        if ($this->hasFullAccess()) {
            return null;
        }
        if ($this->isManagerRole()) {
            return array_values(array_unique(array_merge([$uid], $this->performanceModel->managedUserIds($uid))));
        }
        $teamId = $this->performanceModel->teamIdForUser($uid);
        return $teamId
            ? array_values(array_unique(array_merge([$uid], $this->performanceModel->teamMemberIds($teamId))))
            : [$uid];
    }

    /** Manager-profile scores are admin-only; a manager still sees their own. */
    private function visibleScores(array $scores): array {
        if ($this->hasFullAccess()) {
            return $scores;
        }
        $uid = (int) $_SESSION['user_id'];
        return array_values(array_filter($scores, fn($s) => empty($s->profile_is_manager) || (int) $s->user_id === $uid));
    }

    private function canViewProfile(int $userId): bool {
        if ($userId === (int) $_SESSION['user_id'] || $this->hasFullAccess()) {
            return true;
        }
        return $this->canReview($userId);
    }

    /** Admins review anyone; managers review the non-manager people they manage. */
    private function canReview(int $userId): bool {
        if ($this->hasFullAccess()) {
            return true;
        }
        if (!$this->isManagerRole()) {
            return false;
        }
        if (!in_array($userId, $this->performanceModel->managedUserIds((int) $_SESSION['user_id']), true)) {
            return false;
        }
        $score = $this->performanceModel->getLatestForUser($userId, 'weekly');
        $managerKeys = array_map(fn($p) => (int) $p->profile_id, array_filter($this->performanceModel->getProfiles(false), fn($p) => (int) $p->is_manager === 1));
        return !$score || !in_array((int) $score->scoring_profile_id, $managerKeys, true);
    }

    private function requireFullAccess(): void {
        if (!$this->hasFullAccess()) {
            $this->redirect('index.php?route=performance/index');
        }
    }

    private function requirePost(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=performance/settings');
        }
        $this->validateCsrf();
    }

    private function validProfileIds(): array {
        $ids = [];
        foreach ($this->performanceModel->getProfiles(true) as $p) {
            $ids[(int) $p->profile_id] = true;
        }
        return $ids;
    }

    private function validDate(?string $value): ?string {
        if (!$value) {
            return null;
        }
        $d = DateTime::createFromFormat('Y-m-d', $value);
        return $d && $d->format('Y-m-d') === $value ? $value : null;
    }
}
