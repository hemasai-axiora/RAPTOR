<?php
// Raptor CRM Performance Scoring Model
//
// Scores are role-based: every scored user resolves to one scoring profile
// (Sales/Default, Digital Marketing, IT, Hiring, Internship, Managers) and is
// scored with that profile's weights. Resolution order:
//   employee override → manager/team_leader role → Intern employment type →
//   team's profile → hr role (Hiring) → default profile.

class Performance extends Model {
    public const COMPONENTS = [
        'attendance', 'punctuality', 'activity', 'target', 'lead', 'followup', 'conversion', 'revenue', 'meeting', 'demo',
        'task', 'ontime', 'checkin', 'hiring', 'review', 'team',
    ];

    /** key => [label, icon, description] */
    public const COMPONENT_META = [
        'attendance'  => ['Attendance', '📅', 'Days present vs workdays elapsed'],
        'punctuality' => ['Punctuality', '⏰', 'On-time check-ins vs days present'],
        'activity'    => ['Activity Volume', '⚡', 'Logged comms, tasks, follow-ups & lead actions'],
        'target'      => ['Target Achievement', '🎯', 'Average target completion progress'],
        'lead'        => ['Lead Generation', '🧲', 'New leads acquired in period'],
        'followup'    => ['Follow-up Discipline', '📞', 'Completed/scheduled follow-ups ratio'],
        'conversion'  => ['Conversions', '🚀', 'Converted leads count'],
        'revenue'     => ['Revenue', '💰', 'Converted lead value generated'],
        'meeting'     => ['Meetings', '🤝', 'Completed client meetings'],
        'demo'        => ['Demos', '💻', 'Completed product demos'],
        'task'        => ['Task Completion', '✅', 'Tasks completed vs tasks due in period'],
        'ontime'      => ['On-time Delivery', '⏱️', 'Tasks completed on or before deadline'],
        'checkin'     => ['Logged Work Hours', '🕒', 'Task check-in hours vs 6h per workday'],
        'hiring'      => ['Hiring Output', '🧑‍💼', 'Candidates sourced, interviews run, hires closed'],
        'review'      => ['Manager Review', '⭐', 'Average manager rating (skipped if none)'],
        'team'        => ['Team Performance', '👥', 'Average overall score of the team (skipped if no team)'],
    ];

    /** Roles that receive a performance score. */
    public const SCORED_ROLES = ['employee', 'sales_person', 'manager', 'team_leader', 'hr'];
    public const MANAGER_ROLES = ['manager', 'team_leader'];

    /** Components that are left out of the weighting (not zeroed) when there is no data. */
    private const OPTIONAL_COMPONENTS = ['review', 'team'];

    // ─── Scoring profiles (admin configuration) ───────────────────────────

    public function getProfiles(bool $activeOnly = true): array {
        $this->query('SELECT * FROM scoring_profiles' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY is_default DESC, is_manager ASC, name ASC');
        return $this->resultSet();
    }

    public function getProfile(int $profileId) {
        $this->query('SELECT * FROM scoring_profiles WHERE profile_id = :id');
        $this->bind(':id', $profileId);
        return $this->single();
    }

    /** @return array<int, array<string, float>> profile_id => [component => weight] */
    public function profileWeightMap(): array {
        $this->query('SELECT profile_id, weight_key, weight_percent FROM scoring_profile_weights');
        $map = [];
        foreach ($this->resultSet() as $row) {
            $map[(int) $row->profile_id][$row->weight_key] = (float) $row->weight_percent;
        }
        return $map;
    }

    public function saveProfileWeights(int $profileId, array $weights): void {
        foreach (self::COMPONENTS as $key) {
            $value = isset($weights[$key]) ? max(0.0, min(100.0, (float) $weights[$key])) : 0.0;
            $this->query('INSERT INTO scoring_profile_weights (profile_id, weight_key, weight_percent)
                          VALUES (:p, :k, :w) ON DUPLICATE KEY UPDATE weight_percent = :w2');
            $this->bind(':p', $profileId);
            $this->bind(':k', $key);
            $this->bind(':w', $value);
            $this->bind(':w2', $value);
            $this->execute();
        }
    }

    public function getTeamsWithProfiles(): array {
        $this->query('SELECT t.team_id, t.name, t.scoring_profile_id,
                             (SELECT COUNT(*) FROM employees e WHERE e.team_id = t.team_id) AS member_count
                      FROM teams t ORDER BY t.name ASC');
        return $this->resultSet();
    }

    public function setTeamProfile(int $teamId, ?int $profileId): bool {
        $this->query('UPDATE teams SET scoring_profile_id = :p WHERE team_id = :t');
        $this->bind(':p', $profileId);
        $this->bind(':t', $teamId);
        return $this->execute();
    }

    /** Scored employees with their override, team profile and resolved profile. */
    public function getEmployeesWithProfiles(): array {
        $rows = $this->scoreUsers();
        $resolved = $this->resolveProfiles($rows);
        foreach ($rows as $row) {
            $row->resolved_profile_id = $resolved[(int) $row->user_id] ?? null;
        }
        return $rows;
    }

    public function setEmployeeProfile(int $userId, ?int $profileId): bool {
        $this->query('UPDATE employees SET scoring_profile_id = :p WHERE user_id = :u');
        $this->bind(':p', $profileId);
        $this->bind(':u', $userId);
        return $this->execute();
    }

    // ─── Legacy global weights (kept for backward compatibility) ──────────

    public function getWeights() {
        $this->query('SELECT * FROM scoring_weights WHERE active = TRUE ORDER BY label ASC');
        return $this->resultSet();
    }

    public function saveWeights(array $weights): void {
        foreach ($weights as $key => $value) {
            if (!in_array($key, self::COMPONENTS, true)) {
                continue;
            }
            $this->query('UPDATE scoring_weights SET weight_percent = :w WHERE weight_key = :k');
            $this->bind(':w', max(0, (float) $value));
            $this->bind(':k', $key);
            $this->execute();
        }
    }

    // ─── Reading scores ───────────────────────────────────────────────────

    public function getScores(string $period, string $start, string $end, ?array $visibleUserIds = null, ?int $profileId = null) {
        [$where, $params] = $this->scopeWhere($visibleUserIds, 'ps.user_id');
        $where[] = 'ps.period = :period AND ps.start_date = :start AND ps.end_date = :end';
        $where[] = 'r.role_name IN (' . $this->roleList(self::SCORED_ROLES) . ')';
        $params[':period'] = $period;
        $params[':start'] = $start;
        $params[':end'] = $end;
        if ($profileId) {
            $where[] = 'ps.scoring_profile_id = :profile';
            $params[':profile'] = $profileId;
        }

        $this->query('SELECT ps.*, u.name AS user_name, r.role_name, e.team_id, t.name AS team_name,
                             sp.name AS profile_name, sp.profile_key, sp.is_manager AS profile_is_manager
                      FROM performance_scores ps
                      JOIN users u ON ps.user_id = u.user_id
                      JOIN roles r ON u.role_id = r.role_id
                      LEFT JOIN employees e ON u.user_id = e.user_id
                      LEFT JOIN teams t ON e.team_id = t.team_id
                      LEFT JOIN scoring_profiles sp ON ps.scoring_profile_id = sp.profile_id
                      WHERE ' . implode(' AND ', $where) . '
                      ORDER BY ps.overall_score DESC, u.name ASC');
        $this->bindParams($params);
        return $this->resultSet();
    }

    /** Top N active performers for the current period (falls back to latest scored period). */
    public function topPerformers(int $limit = 3, string $period = 'weekly'): array {
        [$start, $end] = $this->periodRange($period);
        $sql = 'SELECT ps.user_id, ps.overall_score, ps.rank_in_org, u.name,
                       COALESCE(e.job_title, r.role_name) AS job_title,
                       COALESCE(e.profile_photo, \'\') AS photo,
                       t.name AS team_name
                FROM performance_scores ps
                JOIN users u ON ps.user_id = u.user_id
                JOIN roles r ON u.role_id = r.role_id
                LEFT JOIN employees e ON u.user_id = e.user_id
                LEFT JOIN teams t ON e.team_id = t.team_id
                WHERE u.status = \'active\' AND u.is_archived = 0
                  AND ps.period = :period AND ps.start_date = :start AND ps.end_date = :end
                  AND r.role_name IN (' . $this->roleList(self::SCORED_ROLES) . ')
                ORDER BY ps.overall_score DESC, u.name ASC
                LIMIT ' . max(1, (int) $limit);
        $this->query($sql);
        $this->bind(':period', $period);
        $this->bind(':start', $start);
        $this->bind(':end', $end);
        $rows = $this->resultSet();
        if (!empty($rows)) {
            return $rows;
        }
        $this->query('SELECT start_date, end_date FROM performance_scores WHERE period = :period ORDER BY end_date DESC LIMIT 1');
        $this->bind(':period', $period);
        $latest = $this->single();
        if (!$latest) {
            return [];
        }
        $this->query($sql);
        $this->bind(':period', $period);
        $this->bind(':start', $latest->start_date);
        $this->bind(':end', $latest->end_date);
        return $this->resultSet();
    }

    public function getLatestForUser(int $userId, string $period = 'weekly') {
        $this->query('SELECT ps.*, u.name AS user_name, t.name AS team_name, sp.name AS profile_name, sp.profile_key
                      FROM performance_scores ps
                      JOIN users u ON ps.user_id = u.user_id
                      LEFT JOIN employees e ON u.user_id = e.user_id
                      LEFT JOIN teams t ON e.team_id = t.team_id
                      LEFT JOIN scoring_profiles sp ON ps.scoring_profile_id = sp.profile_id
                      WHERE ps.user_id = :uid AND ps.period = :period
                      ORDER BY ps.end_date DESC LIMIT 1');
        $this->bind(':uid', $userId);
        $this->bind(':period', $period);
        return $this->single();
    }

    /** Team id of a user (employees.team_id) or null. */
    public function teamIdForUser(int $userId): ?int {
        $this->query('SELECT team_id FROM employees WHERE user_id = :u LIMIT 1');
        $this->bind(':u', $userId);
        $row = $this->single();
        return $row && $row->team_id ? (int) $row->team_id : null;
    }

    /** User ids of everyone on a team. */
    public function teamMemberIds(int $teamId): array {
        $this->query('SELECT user_id FROM employees WHERE team_id = :t AND user_id IS NOT NULL');
        $this->bind(':t', $teamId);
        return array_map(fn($r) => (int) $r->user_id, $this->resultSet());
    }

    /**
     * Team rating summary built from a list of score rows (already visibility-scoped).
     * @return array<int, object> team_id => {team_id, team_name, avg_score, members, best}
     */
    public function summarizeTeams(array $scores): array {
        $teams = [];
        foreach ($scores as $s) {
            if (empty($s->team_id)) {
                continue;
            }
            $tid = (int) $s->team_id;
            if (!isset($teams[$tid])) {
                $teams[$tid] = (object) ['team_id' => $tid, 'team_name' => $s->team_name, 'total' => 0.0, 'members' => 0, 'avg_score' => 0.0];
            }
            $teams[$tid]->total += (float) $s->overall_score;
            $teams[$tid]->members++;
        }
        foreach ($teams as $t) {
            $t->avg_score = $t->members ? round($t->total / $t->members, 1) : 0.0;
            $t->band = $this->band($t->avg_score);
        }
        uasort($teams, fn($a, $b) => $b->avg_score <=> $a->avg_score);
        return $teams;
    }

    public function getReviews(int $userId, string $period, string $start, string $end) {
        $this->query('SELECT r.*, u.name AS reviewer_name
                      FROM manager_reviews r
                      JOIN users u ON r.reviewer_user_id = u.user_id
                      WHERE r.user_id = :uid AND r.period = :period AND r.start_date = :start AND r.end_date = :end
                      ORDER BY r.created_at DESC');
        $this->bind(':uid', $userId);
        $this->bind(':period', $period);
        $this->bind(':start', $start);
        $this->bind(':end', $end);
        return $this->resultSet();
    }

    public function addReview(array $data): bool {
        $this->query('INSERT INTO manager_reviews
            (user_id, reviewer_user_id, period, start_date, end_date, rating, remarks)
            VALUES (:uid, :reviewer, :period, :start, :end, :rating, :remarks)');
        $this->bind(':uid', (int) $data['user_id']);
        $this->bind(':reviewer', (int) $data['reviewer_user_id']);
        $this->bind(':period', $data['period']);
        $this->bind(':start', $data['start_date']);
        $this->bind(':end', $data['end_date']);
        $this->bind(':rating', $data['rating'] !== '' ? (int) $data['rating'] : null);
        $this->bind(':remarks', $data['remarks'] ?? null);
        return $this->execute();
    }

    // ─── Computing scores ─────────────────────────────────────────────────

    public function recompute(string $period = 'weekly', ?string $start = null, ?string $end = null): int {
        [$start, $end] = $this->periodRange($period, $start, $end);
        $users = $this->scoreUsers();
        if (!$users) {
            return 0;
        }
        $profileOf = $this->resolveProfiles($users);
        $weightsByProfile = $this->profileWeightMap();
        $managerProfiles = $this->managerProfileIds();

        // Pass 1: individual components for everyone. The team component needs pass-1 results.
        $results = [];
        foreach ($users as $user) {
            $uid = (int) $user->user_id;
            $pid = $profileOf[$uid] ?? null;
            $weights = $weightsByProfile[$pid] ?? [];
            $components = array_fill_keys(self::COMPONENTS, 0.0);
            $components['team'] = null; // filled in pass 2
            foreach ($weights as $key => $weight) {
                if ($weight > 0 && $key !== 'team') {
                    $components[$key] = $this->componentScore($key, $uid, $start, $end);
                }
            }
            $results[$uid] = ['profile' => $pid, 'weights' => $weights, 'components' => $components];
            $results[$uid]['overall'] = $this->weighted($components, $weights);
        }

        // Pass 2: team component (managers are judged on their non-manager members' pass-1 scores).
        foreach ($results as $uid => &$r) {
            if (($r['weights']['team'] ?? 0) <= 0) {
                continue;
            }
            $memberScores = [];
            foreach ($this->managedUserIds($uid) as $mid) {
                if ($mid !== $uid && isset($results[$mid]) && !in_array($results[$mid]['profile'], $managerProfiles, true)) {
                    $memberScores[] = $results[$mid]['overall'];
                }
            }
            $r['components']['team'] = $memberScores ? round(array_sum($memberScores) / count($memberScores), 2) : null;
            $r['overall'] = $this->weighted($r['components'], $r['weights']);
        }
        unset($r);

        foreach ($results as $uid => $r) {
            $this->saveScore($uid, $period, $start, $end, $r['profile'], $r['components'], $r['overall']);
        }

        $this->updateRanks($period, $start, $end);
        return count($results);
    }

    public function periodRange(string $period, ?string $start = null, ?string $end = null): array {
        if ($start && $end) {
            return [$start, $end];
        }
        if ($period === 'daily') {
            return [date('Y-m-d'), date('Y-m-d')];
        }
        if ($period === 'monthly') {
            return [date('Y-m-01'), date('Y-m-t')];
        }
        return [date('Y-m-d', strtotime('monday this week')), date('Y-m-d', strtotime('sunday this week'))];
    }

    /** @param array<string, float|null> $components */
    private function weighted(array $components, array $weights): float {
        $sum = 0.0;
        $totalWeight = 0.0;
        foreach ($weights as $key => $weight) {
            if ($weight <= 0) {
                continue;
            }
            $score = array_key_exists($key, $components) ? $components[$key] : 0.0;
            if ($score === null && in_array($key, self::OPTIONAL_COMPONENTS, true)) {
                continue; // no data: leave it out instead of counting it as zero
            }
            $sum += (float) $score * $weight;
            $totalWeight += $weight;
        }
        return $totalWeight > 0 ? round($sum / $totalWeight, 2) : 0.0;
    }

    private function saveScore(int $uid, string $period, string $start, string $end, ?int $profileId, array $components, float $overall): void {
        $cols = array_map(fn($k) => $k . '_score', self::COMPONENTS);
        $insertCols = implode(', ', $cols);
        $insertVals = implode(', ', array_map(fn($k) => ':' . $k, self::COMPONENTS));
        $updates = implode(', ', array_map(fn($k) => $k . '_score = :' . $k . '2', self::COMPONENTS));

        $this->query("INSERT INTO performance_scores
            (user_id, scoring_profile_id, period, start_date, end_date, {$insertCols}, overall_score, performance_band)
            VALUES (:uid, :profile, :period, :start, :end, {$insertVals}, :overall, :band)
            ON DUPLICATE KEY UPDATE scoring_profile_id = :profile2, {$updates}, overall_score = :overall2, performance_band = :band2");
        $band = $this->band($overall);
        $this->bind(':uid', $uid);
        $this->bind(':profile', $profileId);
        $this->bind(':profile2', $profileId);
        $this->bind(':period', $period);
        $this->bind(':start', $start);
        $this->bind(':end', $end);
        foreach (self::COMPONENTS as $key) {
            $value = (float) ($components[$key] ?? 0.0);
            $this->bind(':' . $key, $value);
            $this->bind(':' . $key . '2', $value);
        }
        $this->bind(':overall', $overall);
        $this->bind(':overall2', $overall);
        $this->bind(':band', $band);
        $this->bind(':band2', $band);
        $this->execute();
    }

    private function componentScore(string $key, int $uid, string $start, string $end): ?float {
        switch ($key) {
            case 'attendance':  return $this->attendanceScore($uid, $start, $end);
            case 'punctuality': return $this->punctualityScore($uid, $start, $end);
            case 'activity':    return $this->activityScore($uid, $start, $end);
            case 'target':      return $this->targetScore($uid, $start, $end);
            case 'lead':        return $this->leadScore($uid, $start, $end);
            case 'followup':    return $this->followupScore($uid, $start, $end);
            case 'conversion':  return $this->conversionScore($uid, $start, $end);
            case 'revenue':     return $this->revenueScore($uid, $start, $end);
            case 'meeting':     return $this->meetingScore($uid, $start, $end, 'meeting');
            case 'demo':        return $this->meetingScore($uid, $start, $end, 'demo');
            case 'task':        return $this->taskScore($uid, $start, $end);
            case 'ontime':      return $this->onTimeScore($uid, $start, $end);
            case 'checkin':     return $this->checkinScore($uid, $start, $end);
            case 'hiring':      return $this->hiringScore($uid, $start, $end);
            case 'review':      return $this->reviewScore($uid, $start, $end);
        }
        return 0.0;
    }

    /** Active users that get a score, with what's needed to resolve their profile. */
    private function scoreUsers(): array {
        $this->query('SELECT u.user_id, u.name, r.role_name, e.team_id, e.employment_type,
                             e.scoring_profile_id AS override_profile_id,
                             t.name AS team_name, t.scoring_profile_id AS team_profile_id
                      FROM users u
                      JOIN roles r ON u.role_id = r.role_id
                      LEFT JOIN employees e ON u.user_id = e.user_id
                      LEFT JOIN teams t ON e.team_id = t.team_id
                      WHERE u.status = "active" AND r.role_name IN (' . $this->roleList(self::SCORED_ROLES) . ')
                      ORDER BY u.name ASC');
        return $this->resultSet();
    }

    /** @return array<int, int|null> user_id => profile_id */
    private function resolveProfiles(array $users): array {
        $byKey = [];
        $default = null;
        foreach ($this->getProfiles(true) as $p) {
            $byKey[$p->profile_key] = (int) $p->profile_id;
            if ((int) $p->is_default === 1) {
                $default = (int) $p->profile_id;
            }
        }
        $active = array_flip(array_values($byKey));

        $map = [];
        foreach ($users as $u) {
            $role = strtolower((string) $u->role_name);
            $override = $u->override_profile_id ? (int) $u->override_profile_id : null;
            $teamProfile = $u->team_profile_id ? (int) $u->team_profile_id : null;

            if ($override && isset($active[$override])) {
                $pid = $override;
            } elseif (in_array($role, self::MANAGER_ROLES, true) && isset($byKey['manager'])) {
                $pid = $byKey['manager'];
            } elseif (strcasecmp((string) ($u->employment_type ?? ''), 'Intern') === 0 && isset($byKey['internship'])) {
                $pid = $byKey['internship'];
            } elseif ($teamProfile && isset($active[$teamProfile])) {
                $pid = $teamProfile;
            } elseif ($role === 'hr' && isset($byKey['hiring'])) {
                $pid = $byKey['hiring'];
            } else {
                $pid = $default;
            }
            $map[(int) $u->user_id] = $pid;
        }
        return $map;
    }

    /** @return int[] */
    private function managerProfileIds(): array {
        $ids = [];
        foreach ($this->getProfiles(false) as $p) {
            if ((int) $p->is_manager === 1) {
                $ids[] = (int) $p->profile_id;
            }
        }
        return $ids;
    }

    /** Users on teams this user manages/leads, plus direct reports. */
    public function managedUserIds(int $uid): array {
        $this->query('SELECT DISTINCT e.user_id
                      FROM employees e
                      LEFT JOIN teams t ON e.team_id = t.team_id
                      WHERE e.user_id IS NOT NULL
                        AND (e.reporting_manager_id = :u1 OR t.team_leader_user_id = :u2 OR t.manager_user_id = :u3)');
        $this->bind(':u1', $uid);
        $this->bind(':u2', $uid);
        $this->bind(':u3', $uid);
        return array_map(fn($r) => (int) $r->user_id, $this->resultSet());
    }

    private function attendanceScore(int $uid, string $start, string $end): float {
        $days = max(1, $this->elapsedWorkdays($start, $end));
        $present = $this->scalar('SELECT COUNT(*) FROM attendance WHERE user_id = :uid AND work_date BETWEEN :start AND :end AND status IN ("present","half_day")', $uid, $start, $end);
        return min(100, round(($present / $days) * 100, 2));
    }

    private function punctualityScore(int $uid, string $start, string $end): float {
        $present = $this->scalar('SELECT COUNT(*) FROM attendance WHERE user_id = :uid AND work_date BETWEEN :start AND :end AND status IN ("present","half_day")', $uid, $start, $end);
        if ($present <= 0) { return 0.0; }
        $late = $this->scalar('SELECT COUNT(*) FROM attendance WHERE user_id = :uid AND work_date BETWEEN :start AND :end AND is_late = 1', $uid, $start, $end);
        return max(0, round((1 - ($late / $present)) * 100, 2));
    }

    private function activityScore(int $uid, string $start, string $end): float {
        $comms = $this->scalarDateTime('SELECT COUNT(*) FROM communications WHERE user_id = :uid AND happened_at BETWEEN :start AND :end', $uid, $start, $end);
        $tasks = $this->scalarDateTime('SELECT COUNT(*) FROM tasks WHERE (assigned_to_user_id = :uid OR team_id IN (SELECT team_id FROM employees WHERE user_id = :uid)) AND COALESCE(completed_at, updated_at, start_date, deadline) BETWEEN :start AND :end', $uid, $start, $end);
        $followups = $this->scalarDateTime('SELECT COUNT(*) FROM follow_ups WHERE assigned_to_user_id = :uid AND COALESCE(updated_at, due_at) BETWEEN :start AND :end', $uid, $start, $end);
        $leads = $this->scalarDateTime('SELECT COUNT(*) FROM leads WHERE (assigned_to_user_id = :uid OR created_by = :uid) AND COALESCE(updated_at, created_at) BETWEEN :start AND :end', $uid, $start, $end);

        $totalActivity = $comms + $tasks + $followups + $leads;
        if ($totalActivity <= 0) {
            return 0.0;
        }
        return min(100.0, round(($totalActivity / 10.0) * 100.0, 2));
    }

    private function targetScore(int $uid, string $start, string $end): float {
        return min(100, round($this->scalar('SELECT COALESCE(AVG(tp.completion_percent), 0)
                      FROM targets t
                      JOIN target_items ti ON t.target_id = ti.target_id
                      JOIN target_progress tp ON ti.target_item_id = tp.target_item_id
                      WHERE (t.owner_type = "employee" AND t.owner_user_id = :uid)
                        AND t.status IN ("approved", "completed") AND t.start_date <= :end AND t.end_date >= :start', $uid, $start, $end), 2));
    }

    private function leadScore(int $uid, string $start, string $end): float {
        $count = $this->scalarDateTime('SELECT COUNT(*) FROM leads WHERE assigned_to_user_id = :uid AND created_at BETWEEN :start AND :end', $uid, $start, $end);
        return min(100, round(($count / 20) * 100, 2));
    }

    private function followupScore(int $uid, string $start, string $end): float {
        $total = $this->scalarDateTime('SELECT COUNT(*) FROM follow_ups WHERE assigned_to_user_id = :uid AND due_at BETWEEN :start AND :end', $uid, $start, $end);
        if ($total <= 0) {
            $anyCompleted = $this->scalarDateTime('SELECT COUNT(*) FROM follow_ups WHERE assigned_to_user_id = :uid AND status = "completed" AND COALESCE(updated_at, due_at) BETWEEN :start AND :end', $uid, $start, $end);
            return $anyCompleted > 0 ? min(100.0, (float)($anyCompleted * 20)) : 0.0;
        }
        $good = $this->scalarDateTime('SELECT COUNT(*) FROM follow_ups WHERE assigned_to_user_id = :uid AND due_at BETWEEN :start AND :end AND status IN ("completed","scheduled")', $uid, $start, $end);
        return round(($good / $total) * 100, 2);
    }

    private function conversionScore(int $uid, string $start, string $end): float {
        $count = $this->scalarDateTime('SELECT COUNT(*) FROM leads WHERE assigned_to_user_id = :uid AND status = "converted" AND COALESCE(converted_at, updated_at) BETWEEN :start AND :end', $uid, $start, $end);
        return min(100, round(($count / 5) * 100, 2));
    }

    private function revenueScore(int $uid, string $start, string $end): float {
        $revenue = $this->scalarDateTime('SELECT COALESCE(SUM(lead_value),0) FROM leads WHERE assigned_to_user_id = :uid AND status = "converted" AND COALESCE(converted_at, updated_at) BETWEEN :start AND :end', $uid, $start, $end);
        return min(100, round(($revenue / 100000) * 100, 2));
    }

    private function meetingScore(int $uid, string $start, string $end, string $type): float {
        $type = $type === 'demo' ? 'demo' : 'meeting';
        $count = $this->scalarDateTime('SELECT COUNT(*) FROM meetings WHERE assigned_to_user_id = :uid AND type = "' . $type . '" AND status = "completed" AND scheduled_start BETWEEN :start AND :end', $uid, $start, $end);
        return min(100, round(($count / 8) * 100, 2));
    }

    /** Tasks completed vs tasks due in the period (plus anything finished early in the period). */
    private function taskScore(int $uid, string $start, string $end): float {
        $due = $this->scalarDateTime('SELECT COUNT(*) FROM tasks WHERE assigned_to_user_id = :uid AND deadline BETWEEN :start AND :end', $uid, $start, $end);
        $doneDue = $this->scalarDateTime('SELECT COUNT(*) FROM tasks WHERE assigned_to_user_id = :uid AND deadline BETWEEN :start AND :end AND status = "completed"', $uid, $start, $end);
        if ($due > 0) {
            return round(($doneDue / $due) * 100, 2);
        }
        $doneAny = $this->scalarDateTime('SELECT COUNT(*) FROM tasks WHERE assigned_to_user_id = :uid AND status = "completed" AND completed_at BETWEEN :start AND :end', $uid, $start, $end);
        return $doneAny > 0 ? 100.0 : 0.0;
    }

    private function onTimeScore(int $uid, string $start, string $end): float {
        $done = $this->scalarDateTime('SELECT COUNT(*) FROM tasks WHERE assigned_to_user_id = :uid AND status = "completed" AND completed_at BETWEEN :start AND :end', $uid, $start, $end);
        if ($done <= 0) { return 0.0; }
        $onTime = $this->scalarDateTime('SELECT COUNT(*) FROM tasks WHERE assigned_to_user_id = :uid AND status = "completed" AND completed_at BETWEEN :start AND :end AND completed_at <= deadline', $uid, $start, $end);
        return round(($onTime / $done) * 100, 2);
    }

    private function checkinScore(int $uid, string $start, string $end): float {
        $expectedMinutes = max(1, $this->elapsedWorkdays($start, $end)) * 6 * 60;
        $minutes = $this->scalarDateTime('SELECT COALESCE(SUM(minutes), 0) FROM task_checkins WHERE user_id = :uid AND created_at BETWEEN :start AND :end', $uid, $start, $end);
        return min(100.0, round(($minutes / $expectedMinutes) * 100, 2));
    }

    /** Average of sourcing (15 candidates), interviews run (8) and hires closed (2). */
    private function hiringScore(int $uid, string $start, string $end): float {
        $sourced = $this->scalarDateTime('SELECT COUNT(*) FROM recruitment_candidates WHERE candidate_owner_id = :uid AND created_at BETWEEN :start AND :end', $uid, $start, $end);
        $interviews = $this->scalarDateTime('SELECT COUNT(*) FROM recruitment_interviews WHERE coordinator_user_id = :uid AND status = "completed" AND scheduled_start BETWEEN :start AND :end', $uid, $start, $end);
        $hires = $this->scalarDateTime('SELECT COUNT(*) FROM recruitment_applications WHERE assigned_recruiter_id = :uid AND current_stage IN ("hired","offer_accepted") AND stage_updated_at BETWEEN :start AND :end', $uid, $start, $end);
        $parts = [min(100, $sourced / 15 * 100), min(100, $interviews / 8 * 100), min(100, $hires / 2 * 100)];
        return round(array_sum($parts) / 3, 2);
    }

    /** Average manager rating (1–5 → 20–100) for reviews overlapping the period; null when none. */
    private function reviewScore(int $uid, string $start, string $end): ?float {
        $count = $this->scalar('SELECT COUNT(rating) FROM manager_reviews WHERE user_id = :uid AND start_date <= :end AND end_date >= :start', $uid, $start, $end);
        if ($count <= 0) { return null; }
        $avg = $this->scalar('SELECT AVG(rating) FROM manager_reviews WHERE user_id = :uid AND start_date <= :end AND end_date >= :start AND rating IS NOT NULL', $uid, $start, $end);
        return min(100.0, round($avg * 20, 2));
    }

    private function scalar(string $sql, int $uid, string $start, string $end): float {
        $this->query($sql);
        if (!$this->stmt) {
            return 0.0;
        }
        $this->bind(':uid', $uid);
        $this->bind(':start', $start);
        $this->bind(':end', $end);
        if (!$this->execute()) {
            return 0.0; // e.g. optional module tables (recruitment, task_checkins) not installed
        }
        return (float) $this->stmt->fetchColumn();
    }

    private function scalarDateTime(string $sql, int $uid, string $start, string $end): float {
        return $this->scalar($sql, $uid, $start . ' 00:00:00', $end . ' 23:59:59');
    }

    private function updateRanks(string $period, string $start, string $end): void {
        $this->query('SELECT ps.score_id, ps.scoring_profile_id, e.team_id
                      FROM performance_scores ps
                      LEFT JOIN employees e ON ps.user_id = e.user_id
                      WHERE ps.period = :period AND ps.start_date = :start AND ps.end_date = :end
                      ORDER BY ps.overall_score DESC');
        $this->bind(':period', $period);
        $this->bind(':start', $start);
        $this->bind(':end', $end);
        $rows = $this->resultSet();
        $rankByTeam = [];
        $rankByProfile = [];
        foreach ($rows as $row) {
            $team = $row->team_id ?: 'none';
            $profile = $row->scoring_profile_id ?: 'none';
            $rankByTeam[$team] = ($rankByTeam[$team] ?? 0) + 1;
            $rankByProfile[$profile] = ($rankByProfile[$profile] ?? 0) + 1;
            $this->query('UPDATE performance_scores SET team_rank = :rank, profile_rank = :prank WHERE score_id = :id');
            $this->bind(':rank', $rankByTeam[$team]);
            $this->bind(':prank', $rankByProfile[$profile]);
            $this->bind(':id', (int) $row->score_id);
            $this->execute();
        }
    }

    /** Mon–Sat workdays in the range, counted only up to today so a running week isn't penalised. */
    private function elapsedWorkdays(string $start, string $end): int {
        $today = date('Y-m-d');
        if ($end > $today && $start <= $today) {
            $end = $today;
        }
        $days = 0;
        $cur = strtotime($start);
        $last = strtotime($end);
        while ($cur <= $last) {
            if ((int) date('N', $cur) <= 6) { $days++; }
            $cur = strtotime('+1 day', $cur);
        }
        return $days;
    }

    public function band(float $score): string {
        if ($score >= 85) { return 'excellent'; }
        if ($score >= 70) { return 'good'; }
        if ($score >= 50) { return 'average'; }
        return 'needs_attention';
    }

    private function roleList(array $roles): string {
        return implode(',', array_map(fn($r) => '"' . preg_replace('/[^a-z_]/', '', $r) . '"', $roles));
    }

    private function scopeWhere(?array $visibleUserIds, string $column): array {
        if ($visibleUserIds === null) { return [[], []]; }
        if (!$visibleUserIds) { return [['1 = 0'], []]; }
        $ids = implode(',', array_map('intval', $visibleUserIds));
        return [[$column . ' IN (' . $ids . ')'], []];
    }

    private function bindParams(array $params): void {
        foreach ($params as $key => $value) {
            $this->bind($key, $value);
        }
    }
}
