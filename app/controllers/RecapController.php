<?php
/**
 * Monthly Recap Controller — Zoho Cliq Rewind-style monthly summary cards
 * powered by each employee's real attendance, timesheets, tasks, check-ins, and performance scores.
 */
class RecapController extends Controller {

    public function __construct() {
        $this->requireAuth();
    }

    public function index() {
        $uid = (int) $_SESSION['user_id'];
        $month = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
        $start = "{$month}-01";
        $end = date('Y-m-t', strtotime($start));
        $monthLabel = date('F Y', strtotime($start));
        $shortMonth = date('F', strtotime($start));
        $year = date('Y', strtotime($start));

        $db = Database::getInstance()->getConnection();
        $scalar = function (string $sql, array $params = []) use ($db) {
            try {
                $s = $db->prepare($sql);
                $s->execute($params);
                return $s->fetchColumn();
            } catch (Throwable $e) {
                return 0;
            }
        };

        // Profile
        $s = $db->prepare("SELECT u.name, COALESCE(e.job_title, r.role_name) AS job_title, COALESCE(e.profile_photo, '') AS photo, e.team_id, t.name AS team_name
                           FROM users u JOIN roles r ON u.role_id = r.role_id
                           LEFT JOIN employees e ON e.user_id = u.user_id
                           LEFT JOIN teams t ON t.team_id = e.team_id
                           WHERE u.user_id = ? LIMIT 1");
        $s->execute([$uid]);
        $me = $s->fetch(PDO::FETCH_OBJ) ?: (object) ['name' => $_SESSION['user_name'] ?? 'Team Member', 'job_title' => 'Employee', 'photo' => '', 'team_id' => null, 'team_name' => ''];

        // Core monthly counts
        $daysPresent = (int) $scalar("SELECT COUNT(*) FROM attendance WHERE user_id = ? AND work_date BETWEEN ? AND ? AND login_at IS NOT NULL", [$uid, $start, $end]);
        $tsMinutes = (int) $scalar("SELECT COALESCE(SUM(te.minutes), 0) FROM timesheet_entries te JOIN timesheets ts ON ts.timesheet_id = te.timesheet_id WHERE ts.user_id = ? AND ts.status <> 'rejected' AND te.work_date BETWEEN ? AND ?", [$uid, $start, $end]);
        $attMinutes = (int) $scalar("SELECT COALESCE(SUM(TIMESTAMPDIFF(MINUTE, login_at, COALESCE(logout_at, login_at))), 0) FROM attendance WHERE user_id = ? AND work_date BETWEEN ? AND ? AND login_at IS NOT NULL", [$uid, $start, $end]);
        $hoursWorked = round(max($tsMinutes, $attMinutes) / 60, 1);

        $tasksCompleted = (int) $scalar("SELECT COUNT(*) FROM tasks WHERE assigned_to_user_id = ? AND COALESCE(is_archived,0) = 0 AND status IN ('done','completed') AND DATE(COALESCE(completed_at, updated_at)) BETWEEN ? AND ?", [$uid, $start, $end]);
        $tasksTotal = (int) $scalar("SELECT COUNT(*) FROM tasks WHERE assigned_to_user_id = ? AND COALESCE(is_archived,0) = 0 AND DATE(created_at) <= ? AND (completed_at IS NULL OR DATE(completed_at) >= ?)", [$uid, $end, $start]);
        $checkinsCount = (int) $scalar("SELECT COUNT(*) FROM task_checkins WHERE user_id = ? AND DATE(created_at) BETWEEN ? AND ?", [$uid, $start, $end]);
        $meetingsCount = (int) $scalar("SELECT COUNT(*) FROM meetings WHERE (user_id = ? OR created_by = ?) AND DATE(meeting_date) BETWEEN ? AND ?", [$uid, $uid, $start, $end]);

        // Performance rank & breakdown
        $rank = 0; $totalEvaluated = 0; $myScore = 0.0; $topScore = 0.0;
        $attScore = 0.0; $punctScore = 0.0; $taskScore = 0.0;
        try {
            $ps = $db->prepare("SELECT period, start_date, end_date FROM performance_scores WHERE period IN ('monthly','weekly') AND start_date <= ? ORDER BY FIELD(period,'monthly','weekly'), end_date DESC LIMIT 1");
            $ps->execute([$end]);
            $win = $ps->fetch(PDO::FETCH_OBJ);
            if ($win) {
                $all = $db->prepare("SELECT user_id, overall_score, attendance_score, punctuality_score, task_score FROM performance_scores WHERE period = ? AND start_date = ? AND end_date = ? ORDER BY overall_score DESC");
                $all->execute([$win->period, $win->start_date, $win->end_date]);
                $rows = $all->fetchAll(PDO::FETCH_OBJ);
                $totalEvaluated = count($rows);
                $topScore = $rows ? (float) $rows[0]->overall_score : 0.0;
                foreach ($rows as $idx => $r) {
                    if ((int) $r->user_id === $uid) {
                        $rank = $idx + 1;
                        $myScore = (float) $r->overall_score;
                        $attScore = (float) $r->attendance_score;
                        $punctScore = (float) $r->punctuality_score;
                        $taskScore = (float) $r->task_score;
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            // Keep zeros
        }

        // Weekly activity breakdown within the selected month (Week 1..5)
        $weeks = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        try {
            $ws = $db->prepare("SELECT FLOOR((DAY(work_date) - 1) / 7) + 1 AS wk, COUNT(*) AS days FROM attendance WHERE user_id = ? AND work_date BETWEEN ? AND ? AND login_at IS NOT NULL GROUP BY wk");
            $ws->execute([$uid, $start, $end]);
            foreach ($ws->fetchAll(PDO::FETCH_OBJ) as $w) {
                $wk = max(1, min(5, (int) $w->wk));
                $weeks[$wk] = (int) $w->days;
            }
        } catch (Throwable $e) {}
        $busiestWeek = array_keys($weeks, max($weeks))[0] ?? 1;

        // Teammates / Work BFFs
        $bffs = [];
        try {
            if (!empty($me->team_id)) {
                $bs = $db->prepare("SELECT u.user_id, u.name, COALESCE(e.job_title, r.role_name) AS job_title, COALESCE(e.profile_photo, '') AS photo
                                    FROM users u JOIN roles r ON u.role_id = r.role_id
                                    JOIN employees e ON e.user_id = u.user_id
                                    WHERE e.team_id = ? AND u.user_id <> ? AND u.status = 'active' AND u.is_archived = 0
                                    ORDER BY u.name ASC LIMIT 3");
                $bs->execute([(int) $me->team_id, $uid]);
                $bffs = $bs->fetchAll(PDO::FETCH_OBJ);
            }
            if (empty($bffs)) {
                $bffs = $this->model('Performance')->topPerformers(3, 'weekly');
            }
        } catch (Throwable $e) {}

        $this->viewWithLayout('recap/index', 'main', [
            'title'           => "Monthly Recap ({$monthLabel}) | Raptor CRM",
            'active_tab'      => 'recap',
            'month'           => $month,
            'month_label'     => $monthLabel,
            'short_month'     => $shortMonth,
            'year'            => $year,
            'me'              => $me,
            'days_present'    => $daysPresent,
            'hours_worked'    => $hoursWorked,
            'tasks_completed' => $tasksCompleted,
            'tasks_total'     => $tasksTotal,
            'checkins_count'  => $checkinsCount,
            'meetings_count'  => $meetingsCount,
            'rank'            => $rank,
            'total_evaluated' => $totalEvaluated,
            'my_score'        => $myScore,
            'top_score'       => $topScore,
            'att_score'       => $attScore,
            'punct_score'     => $punctScore,
            'task_score'      => $taskScore,
            'weeks'           => $weeks,
            'busiest_week'    => $busiestWeek,
            'bffs'            => $bffs,
        ]);
    }
}
