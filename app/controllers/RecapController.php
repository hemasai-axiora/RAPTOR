<?php
/**
 * Monthly Recap — animated story of one employee's month. All figures come from RecapService.
 */
class RecapController extends Controller {
    /** A running month's score is refreshed at most this often per session. */
    private const SCORE_TTL = 900;

    public function __construct() {
        $this->requireAuth();
    }

    public function index() {
        require_once APPROOT . '/services/RecapService.php';
        require_once APPROOT . '/services/AttendanceReportService.php';
        $this->model('Attendance');
        $this->model('Roster');

        $uid = (int) $_SESSION['user_id'];
        $today = date('Y-m-d');
        $recap = new RecapService(Database::getInstance()->getConnection());
        $p = RecapService::period(is_string($_GET['month'] ?? null) ? $_GET['month'] : null, $today);

        $me = $recap->profile($uid) ?: (object) ['name' => $_SESSION['user_name'] ?? 'Team Member', 'job_title' => 'Employee', 'photo' => '', 'team_id' => null, 'team_name' => '', 'joined' => null];
        $joined = !empty($me->joined) ? substr((string) $me->joined, 0, 10) : null;

        $now = $recap->metrics($uid, $p['start'], $p['end'], $joined, $today);
        // Only compare with a period the employee was here for.
        $prev = !$joined || $joined <= $p['prev_start'] ? $recap->metrics($uid, $p['prev_start'], $p['prev_end'], $joined, $today) : null;
        if ($prev && !$prev['logins'] && !$prev['tasks_completed'] && !$prev['timesheet_minutes']) {
            $prev = null;
        }

        $holidays = $recap->holidays($p['start'], $p['month_end']);
        $working = (new Roster())->map([$uid], $p['start'], $p['month_end'])->workingDays($uid, $p['start'], $p['month_end']);
        $leaves = (new Attendance())->getApprovedLeaves($p['start'], $p['month_end'], [$uid]);
        $people = $recap->collaborators($uid, $p['start'], $p['end']);
        $collaborated = (bool) $people;
        if (!$people && !empty($me->team_id)) {
            $people = $recap->teammates($uid, (int) $me->team_id);
        }

        $label = date('F Y', strtotime($p['start']));
        $this->viewWithLayout('recap/index', 'main', [
            'title'        => "Monthly Recap ({$label}) | Raptor CRM",
            'active_tab'   => 'recap',
            'period'       => $p,
            'today'        => $today,
            'month_label'  => $label,
            'short_month'  => date('F', strtotime($p['start'])),
            'prev_label'   => date('M', strtotime($p['prev_start'])),
            'me'           => $me,
            'now'          => $now,
            'prev'         => $prev,
            'calendar'     => RecapService::calendar($now['rows'], $leaves, $working, $holidays, $today, $joined),
            'week_data'    => RecapService::weeks($now['rows'], $p['month_end']),
            'projects'     => $recap->topProjects($uid, $p['start'], $p['end']),
            'standing'     => $standing = $this->standing($recap, $uid, $p, $now['logins'] > 0),
            'components'   => $standing ? $this->components($standing['row']) : [],
            'badges'       => RecapService::badges($now),
            'people'       => $people,
            'collaborated' => $collaborated,
        ]);
    }

    /** Standing from this month's own snapshot; (re)scored when it is missing or was taken before the month was complete. */
    private function standing(RecapService $recap, int $uid, array $p, bool $hasActivity): ?array {
        try {
            $performance = $this->model('Performance');
            $at = $recap->scoredAt($p['start'], $p['month_end']);
            $fresh = $at && ($p['is_running'] ? strtotime($at) > time() - self::SCORE_TTL : substr($at, 0, 10) > $p['month_end']);
            // computed_at only moves when a score changes, so remember the check as well.
            $checked = (int) ($_SESSION['recap_scored'][$p['month']] ?? 0) > time() - self::SCORE_TTL;
            if ($hasActivity && !$fresh && !$checked) {
                $performance->recompute('monthly', $p['start'], $p['month_end']);
                $_SESSION['recap_scored'][$p['month']] = time();
            }
            return RecapService::standing($performance->getScores('monthly', $p['start'], $p['month_end']), $uid);
        } catch (Throwable $e) {
            error_log('Monthly Recap score failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Only the components the employee's own scoring profile counts, heaviest first. */
    private function components(object $row): array {
        $weights = $this->model('Performance')->profileWeightMap()[(int) $row->scoring_profile_id] ?? [];
        arsort($weights);
        $out = [];
        foreach ($weights as $key => $weight) {
            $score = (float) ($row->{$key . '_score'} ?? 0);
            // Manager review and team score are skipped by the scoring model when there is no data.
            if ($weight <= 0 || !isset(Performance::COMPONENT_META[$key]) || ($score <= 0 && in_array($key, ['review', 'team'], true))) {
                continue;
            }
            [$label, , $hint] = Performance::COMPONENT_META[$key];
            $out[] = ['label' => $label, 'hint' => $hint, 'weight' => (float) $weight, 'score' => $score];
        }
        return $out;
    }
}
