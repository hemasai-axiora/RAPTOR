<?php
/**
 * Recruitment (ATS) regression tests (offline, in-memory SQLite).
 *  - The whole flow: requisition, approval, posting, application, screening, interview, offer, checks, conversion
 *  - What must be refused at each step
 *  - Hub and Analytics figures against separately written SQL, and what a manager may see
 *  - Candidate emails (nothing is really sent), finance access, no approval of your own requisition
 *  - Every status the code writes is allowed by the MySQL columns
 *  - Source guards for the page bugs found in December 2026
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/config/config.php';
require_once $root . '/app/core/Database.php';
require_once $root . '/app/core/Model.php';
require_once $root . '/app/core/Policy.php';
require_once $root . '/app/models/Recruitment.php';
foreach (glob($root . '/app/services/recruitment/*.php') as $file) {
    require_once $file;
}

$passed = 0;
$failed = 0;
function ats_assert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) { $passed++; } else { $failed++; echo "  [FAIL] {$label}\n"; }
}
/** The action must be refused with a readable reason (not a database error). */
function ats_refused(callable $action, string $label): void {
    try {
        $action();
        ats_assert(false, $label . ' (was accepted)');
    } catch (PDOException $e) {
        ats_assert(false, $label . ' (database error: ' . $e->getMessage() . ')');
    } catch (RuntimeException | InvalidArgumentException $e) {
        ats_assert(trim($e->getMessage()) !== '', $label);
    }
}

echo "=== RECRUITMENT (ATS) TESTS ===\n";

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("
    CREATE TABLE users (user_id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, password TEXT NOT NULL DEFAULT 'x', role_id INT,
        status TEXT DEFAULT 'active', is_archived INT DEFAULT 0, force_password_reset INT DEFAULT 0, created_at TEXT);
    CREATE TABLE roles (role_id INTEGER PRIMARY KEY, role_name TEXT);
    CREATE TABLE permissions (permission_id INTEGER PRIMARY KEY AUTOINCREMENT, module TEXT, action TEXT, permission_name TEXT UNIQUE, description TEXT);
    CREATE TABLE role_permissions (role_id INT, permission_id INT, scope TEXT, PRIMARY KEY(role_id, permission_id));
    CREATE TABLE teams (team_id INTEGER PRIMARY KEY, name TEXT, team_leader_user_id INT, manager_user_id INT);
    CREATE TABLE branches (branch_id INTEGER PRIMARY KEY, name TEXT);
    CREATE TABLE employees (employee_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, employee_code TEXT, department TEXT, job_title TEXT,
        date_of_joining TEXT, hire_date TEXT, salary REAL, work_location TEXT, employment_type TEXT, phone_number TEXT, reporting_manager_id INT,
        team_id INT, pf_applicable INT, status TEXT DEFAULT 'active', is_archived INT DEFAULT 0, probation_end_date TEXT);
    INSERT INTO roles VALUES (1, 'admin'), (2, 'hr'), (3, 'manager'), (4, 'team_leader'), (5, 'employee'), (6, 'finance');
    INSERT INTO users (user_id, name, email, role_id) VALUES (1, 'Admin', 'admin@raptor.test', 1), (2, 'Hr', 'hr@raptor.test', 2),
        (3, 'Manager', 'manager@raptor.test', 3), (4, 'Other manager', 'other@raptor.test', 3), (5, 'Employee', 'employee@raptor.test', 5),
        (6, 'Finance', 'finance@raptor.test', 6);
    INSERT INTO employees (user_id, employee_code, reporting_manager_id) VALUES (3, 'E3', NULL), (4, 'E4', NULL), (5, 'E5', 3);
");
ob_start();
foreach (['0059_recruitment_core_schema', '0060_recruitment_evaluations_and_interviews', '0061_recruitment_offers_and_onboarding',
          '0062_recruitment_queue_and_communications', '0063_recruitment_rbac_permissions', '0064_recruitment_default_templates',
          '0117_recruitment_status_values', '0118_recruitment_finance_access'] as $migration) {
    (static function () use ($db, $root, $migration) { require "{$root}/migrations/{$migration}.php"; })();
}
ob_end_clean();
Database::setMockConnection($db);

$value = static function (string $sql, array $params = []) use ($db) {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};
$stage = static fn(int $app) => $value('SELECT current_stage FROM recruitment_applications WHERE application_id = ?', [$app]);
$day = static fn(int $n) => date('Y-m-d', strtotime("+{$n} days"));

// ─── Requisition ───
$requisitions = new RequisitionService();
$approvals = new RequisitionApprovalService();
$terms = ['title' => 'Backend Engineer', 'department' => 'Engineering', 'vacancies' => 2, 'min_salary' => 600000, 'max_salary' => 1200000,
          'job_description' => 'Build things', 'hiring_manager_id' => 3];
ats_refused(fn() => $requisitions->createRequisition($db, ['title' => ''] + $terms, 3), 'a requisition needs a title');
ats_refused(fn() => $requisitions->createRequisition($db, ['min_salary' => 9000000] + $terms, 3), 'minimum salary above maximum is refused');
$req = (int) $requisitions->createRequisition($db, $terms, 3)['requisition_id'];
$requisitions->updateRequisition($db, $req, ['title' => 'Senior Backend Engineer'] + $terms, 3);
ats_assert($value('SELECT title FROM recruitment_requisitions WHERE requisition_id = ?', [$req]) === 'Senior Backend Engineer', 'a draft can be edited');
$requisitions->submitForApproval($db, $req, 3);
ats_refused(fn() => $requisitions->updateRequisition($db, $req, $terms, 3), 'a requisition under approval cannot be edited');
ats_refused(fn() => $approvals->actionApproval($db, $req, 5, 'employee', 'approved', null), 'an employee cannot approve');
ats_refused(fn() => $approvals->actionApproval($db, $req, 3, 'manager', 'rejected', ''), 'rejecting needs a reason');
$jobs = new JobPublishingService();
ats_refused(fn() => $jobs->publishJob($db, $req, [], 2), 'an unapproved requisition cannot be published');
$approvals->actionApproval($db, $req, 3, 'manager', 'approved', null);
ats_refused(fn() => $approvals->actionApproval($db, $req, 3, 'manager', 'approved', null), 'a manager cannot take the HR step');
$approvals->actionApproval($db, $req, 2, 'hr', 'approved', null);
ats_assert($value('SELECT status FROM recruitment_requisitions WHERE requisition_id = ?', [$req]) === 'approved', 'approved after both steps');

// ─── Job posting ───
$job = (int) $jobs->publishJob($db, $req, [], 2)['job_id'];
ats_refused(fn() => $jobs->publishJob($db, $req, [], 2), 'no second posting for one requisition');

// ─── Candidates and pipeline ───
$candidates = new CandidateService();
$pipeline = new ApplicationStageService();
$person = static fn(string $name, int $n) => ['first_name' => $name, 'last_name' => 'Test', 'email' => strtolower($name) . '@example.com',
    'phone' => '98000000' . sprintf('%02d', $n), 'source' => 'referral'];
$apps = [];
foreach (['Asha', 'Bhanu', 'Chitra', 'Dev'] as $n => $name) {
    $cid = (int) $candidates->createOrUpdateCandidate($db, $person($name, $n), 2)['candidate_id'];
    $apps[$name] = (int) $pipeline->createApplication($db, $cid, $job, 2)['application_id'];
}
ats_refused(fn() => $pipeline->createApplication($db, $cid, $job, 2), 'one application per candidate and job');
$first = $candidates->createOrUpdateCandidate($db, ['first_name' => 'Same', 'last_name' => 'Name'] + $person('SameA', 20), 2);
$second = $candidates->createOrUpdateCandidate($db, ['first_name' => 'Same', 'last_name' => 'Name'] + $person('SameB', 21), 2);
ats_assert($first['candidate_id'] !== $second['candidate_id'], 'two people with one name stay two candidates');
$candidates->blacklistCandidate($db, (int) $first['candidate_id'], 'test', 2);
ats_refused(fn() => $pipeline->createApplication($db, (int) $first['candidate_id'], $job, 2), 'a blacklisted candidate cannot be put forward');
ats_refused(fn() => $pipeline->moveByHand($db, $apps['Asha'], 'hired', 2), 'nobody is dragged to Hired');
ats_refused(fn() => $pipeline->moveByHand($db, $apps['Asha'], 'offer_released', 2), 'offer stages follow the offer');
ats_refused(fn() => $pipeline->moveByHand($db, $apps['Dev'], 'rejected', 2), 'rejecting a candidate needs a reason');
$pipeline->moveByHand($db, $apps['Dev'], 'rejected', 2, 'Not a fit');
ats_assert(count($pipeline->getClosedApplications($db)) === 1, 'a rejected application is listed as closed');
(new ScreeningService())->submitScreening($db, $apps['Asha'], 2, ['skills_rating' => 4, 'experience_rating' => 4, 'communication_rating' => 4, 'recommendation' => 'shortlist']);
ats_assert($stage($apps['Asha']) === 'shortlisted', 'a good screening shortlists');

// ─── Interviews ───
$interviews = new InterviewService();
$scores = new InterviewEvaluationService();
$slot = ['application_id' => $apps['Asha'], 'round_number' => 1, 'round_name' => 'Technical', 'interview_type' => 'technical', 'interview_mode' => 'video',
         'scheduled_start' => $day(1) . ' 10:00:00', 'scheduled_end' => $day(1) . ' 11:00:00'];
ats_refused(fn() => $interviews->scheduleInterview($db, $slot, [], 2), 'an interview needs a panel');
$interview = (int) $interviews->scheduleInterview($db, $slot, [3, 5], 2)['interview_id'];
ats_assert($stage($apps['Asha']) === 'technical_interview', 'booking an interview moves the candidate on');
ats_refused(fn() => $interviews->scheduleInterview($db, ['application_id' => $apps['Bhanu']] + $slot, [3], 2), 'an interviewer cannot be in two interviews');
$rating = ['technical_rating' => 4, 'problem_solving_rating' => 4, 'communication_rating' => 4, 'cultural_fit_rating' => 4, 'overall_rating' => 4,
           'recommendation' => 'recommend', 'detailed_comments' => 'Good'];
$scores->submitFeedback($db, $interview, 5, $rating);
ats_assert(!empty($scores->getInterviewFeedback($db, $interview, 3, 'manager')['blind_lock_active']), 'other scorecards stay hidden until you submit yours');
$scores->submitFeedback($db, $interview, 3, $rating);
ats_assert(count($scores->getInterviewFeedback($db, $interview, 3, 'manager')['feedbacks']) === 2, 'and are shown afterwards');
ats_assert($value('SELECT status FROM recruitment_interviews WHERE interview_id = ?', [$interview]) === 'completed', 'the interview completes with the last scorecard');
$cancelled = (int) $interviews->scheduleInterview($db, ['application_id' => $apps['Bhanu'], 'scheduled_start' => $day(3) . ' 10:00:00', 'scheduled_end' => $day(3) . ' 11:00:00'] + $slot, [3], 2)['interview_id'];
$interviews->cancelInterview($db, $cancelled, 'ill', 2);
ats_refused(fn() => $scores->submitFeedback($db, $cancelled, 3, $rating), 'a cancelled interview cannot be scored');

// ─── Offers ───
$offers = new OfferService();
$decisions = new OfferApprovalService();
$package = ['job_title' => 'Backend Engineer', 'department' => 'Engineering', 'work_location' => 'Hyderabad', 'employment_type' => 'full_time',
            'reporting_manager_id' => 3, 'annual_ctc' => 960000, 'fixed_salary' => 860000, 'variable_pay' => 100000, 'joining_bonus' => 0,
            'proposed_joining_date' => $day(30), 'offer_expiry_date' => $day(10), 'probation_period_months' => 3, 'notice_period_days' => 30];
$status = static fn(int $offer) => $value('SELECT status FROM recruitment_offers WHERE offer_id = ?', [$offer]);
ats_refused(fn() => $offers->createOffer($db, ['application_id' => $apps['Asha'], 'fixed_salary' => 2000000] + $package, 2), 'parts of the pay cannot exceed the CTC');
$offer = (int) $offers->createOffer($db, ['application_id' => $apps['Asha']] + $package, 2)['offer_id'];
ats_refused(fn() => $offers->createOffer($db, ['application_id' => $apps['Asha']] + $package, 2), 'one open offer per candidate');
ats_refused(fn() => $pipeline->moveByHand($db, $apps['Asha'], 'screening', 2), 'a candidate with an open offer cannot be moved back');
ats_refused(fn() => $offers->releaseOffer($db, $offer, 2), 'an unapproved offer cannot be released');
$decisions->actionApproval($db, $offer, 3, 'manager', 'changes_requested', 'Raise the fixed part');
ats_assert($status($offer) === 'changes_requested', 'an approver can ask for changes');
$offers->reviseOffer($db, $offer, ['application_id' => $apps['Asha']] + $package, 2);
ats_assert($status($offer) === 'pending_approval', 'a revised offer goes through approval again');
ats_refused(fn() => $decisions->actionApproval($db, $offer, 5, 'employee', 'approved', null), 'an employee cannot approve an offer');
for ($i = 0; $i < 5 && $status($offer) === 'pending_approval'; $i++) {
    $decisions->actionApproval($db, $offer, 1, 'admin', 'approved', null);
}
$offers->releaseOffer($db, $offer, 2);
$offers->candidateResponse($db, $offer, 'accepted', null);
ats_assert($stage($apps['Asha']) === 'offer_accepted', 'accepting moves the candidate to offer accepted');
ats_assert(!empty($offers->getOfferById($db, $offer, 'manager')['is_salary_masked']), 'managers do not see the salary');
$pipeline->moveByHand($db, $apps['Chitra'], 'shortlisted', 2);
$refused = (int) $offers->createOffer($db, ['application_id' => $apps['Chitra']] + $package, 2)['offer_id'];
$decisions->actionApproval($db, $refused, 1, 'admin', 'rejected', 'No budget');
ats_assert($status($refused) === 'rejected', 'an offer can be rejected');

// ─── Background checks and joining ───
$checks = new BackgroundVerificationService();
$convert = new EmployeeConversionService();
$checks->initiateChecks($db, $apps['Asha'], ['employment', 'address'], 'Agency');
ats_refused(fn() => $checks->initiateChecks($db, $apps['Asha'], ['address']), 'a check is not started twice');
ats_assert(count($checks->openPoints($db, $apps['Asha'])) > 2, 'open checks and documents are listed');
$list = $checks->getChecksForApplication($db, $apps['Asha']);
ats_refused(fn() => $checks->updateCheckStatus($db, (int) $list[0]['bgv_id'], 'failed', '', 2), 'a failed check needs findings');
foreach ($list as $check) { $checks->updateCheckStatus($db, (int) $check['bgv_id'], 'passed', null, 2); }
foreach ($checks->getPreJoiningChecklist($db, $apps['Asha']) as $item) { $checks->verifyChecklistItem($db, (int) $item['item_id'], 2); }
ats_assert($checks->openPoints($db, $apps['Asha']) === [], 'nothing is open once all is done');
ats_refused(fn() => $convert->convertCandidateToEmployee($db, $apps['Asha'], ['temporary_password' => 'abc'], 2), 'a short temporary password is refused');
$hire = $convert->convertCandidateToEmployee($db, $apps['Asha'], ['monthly_salary' => 80000.0, 'temporary_password' => 'Welcome@2026'], 2);
$login = $db->query('SELECT * FROM users WHERE user_id = ' . (int) $hire['user_id'])->fetch(PDO::FETCH_ASSOC);
ats_assert(password_verify('Welcome@2026', $login['password']), 'the new employee can sign in');
ats_assert((float) $value('SELECT salary FROM employees WHERE employee_id = ?', [$hire['employee_id']]) === 80000.0, 'the monthly salary is stored');
ats_assert($value('SELECT status FROM recruitment_requisitions WHERE requisition_id = ?', [$req]) === 'partially_filled', 'one of two positions is filled');
ats_assert($convert->convertCandidateToEmployee($db, $apps['Asha'], [], 2)['already_converted'] === true, 'converting twice changes nothing');
ats_refused(fn() => $pipeline->moveByHand($db, $apps['Asha'], 'rejected', 2, 'x'), 'a hired person cannot be rejected');

// ─── Figures ───
$interviews->scheduleInterview($db, ['application_id' => $apps['Bhanu'], 'scheduled_start' => date('Y-m-d') . ' 23:58:00', 'scheduled_end' => date('Y-m-d') . ' 23:59:00'] + $slot, [3], 2);
$hub = (new Recruitment())->getDashboardStats('hr', 2);
$expected = [
    'active_requisitions' => $value("SELECT COUNT(*) FROM recruitment_requisitions WHERE status IN ('approved', 'open', 'partially_filled')"),
    'open_vacancies'      => 1,
    'total_candidates'    => $value('SELECT COUNT(*) FROM recruitment_candidates WHERE is_blacklisted = 0'),
    'active_applications' => $value("SELECT COUNT(*) FROM recruitment_applications WHERE current_stage NOT IN ('hired', 'rejected', 'withdrawn', 'offer_declined')"),
    'interviews_today'    => 1,
    'hired_count'         => 1,
];
ats_assert($hub['error'] === false, 'the Hub loads without an error');
foreach ($expected as $key => $number) {
    ats_assert((int) $hub[$key] === (int) $number, "Hub {$key} is {$number} (shown: {$hub[$key]})");
}
$analytics = new RecruitmentAnalyticsService();
$counts = array_column($analytics->getFunnelMetrics($db)['funnel_stages'], 'candidate_count');
ats_assert($counts[0] == 4 && end($counts) == 1, 'the funnel starts with all applications and ends with hires');
ats_assert($counts[4] == 1, 'one offer was released (shown: ' . $counts[4] . ')');
$sorted = $counts;
rsort($sorted);
ats_assert($sorted === $counts, 'the funnel never grows from one step to the next');
ats_assert((float) $analytics->getExecutiveKpis($db)['offer_acceptance_rate'] === 100.0, 'offer acceptance counts answered offers');

// ─── Who sees what ───
$own = Policy::recruitmentScopeIds(3, 'manager');
$other = Policy::recruitmentScopeIds(4, 'manager');
ats_assert(Policy::recruitmentScopeIds(2, 'hr') === null, 'HR sees the whole organisation');
ats_assert(in_array(5, $own, true) && !in_array(4, $own, true), 'a manager sees their own team');
ats_assert(RecruitmentScope::allows($db, $own, 'offer', $offer) && !RecruitmentScope::allows($db, $other, 'offer', $offer), 'offers of another team are closed');
ats_assert(!RecruitmentScope::allows($db, null, 'candidate', 999999), 'a record that does not exist is not found, also for HR');
ats_assert((int) (new Recruitment())->getDashboardStats('manager', 4)['total_candidates'] === 0, "another manager's Hub does not count these candidates");

// A broken query must show as an error, never as zeros
$db->exec('ALTER TABLE recruitment_offers RENAME TO recruitment_offers_gone');
$log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
ats_assert((new Recruitment())->getDashboardStats('hr', 2)['error'] === true, 'the Hub reports a failed query');
ini_set('error_log', (string) $log);

// ─── Candidate emails: a stand-in mailer records what would be sent ───
$db->exec('ALTER TABLE recruitment_offers_gone RENAME TO recruitment_offers');
require_once $root . '/bin/recruitment_worker.php';
$outbox = [];
$serverUp = true;
$mailer = new CandidateMailer($db, function ($to, $name, $subject, $html, $text, $files, $config) use (&$outbox, &$serverUp) {
    if (!$serverUp) { return ['success' => false, 'error' => 'Server is down']; }
    $outbox[] = compact('to', 'subject', 'html', 'text', 'config');
    return ['success' => true, 'message_id' => 'm1'];
}, ['from_name' => 'Test Company']);
$worker = new RecruitmentQueueWorker($db, 50, 3, $mailer);
$queue = static function (string $type, array $payload, string $age = '0 days') use ($db): int {
    $db->prepare("INSERT INTO recruitment_queue (job_type, payload_json, status, scheduled_at, created_at) VALUES (?, ?, 'pending', datetime('now'), datetime('now', ?))")
       ->execute([$type, json_encode($payload), '-' . $age]);
    return (int) $db->lastInsertId();
};
$job = static fn(int $id) => $db->query("SELECT status, last_error FROM recruitment_queue WHERE queue_id = {$id}")->fetch(PDO::FETCH_ASSOC);
$fresh = static function () use (&$outbox, $worker): array { $outbox = []; $worker->processBatch(); return array_column($outbox, 'subject'); };

ats_assert(in_array('Welcome to Test Company', $fresh(), true), 'the new employee is welcomed');
ats_assert(strpos(json_encode($outbox), 'Welcome@2026') === false, 'the temporary password is never emailed');
ats_assert($value("SELECT COUNT(*) FROM recruitment_queue WHERE status = 'pending'") == 0, 'every kind of job the services queue is handled');

$planned = (int) $interviews->scheduleInterview($db, ['application_id' => $apps['Bhanu'], 'round_name' => '<b>HR</b>', 'interview_type' => 'hr', 'meeting_link' => 'https://meet.example.com/x',
    'scheduled_start' => $day(5) . ' 10:00:00', 'scheduled_end' => $day(5) . ' 11:00:00'] + $slot, [3], 2)['interview_id'];
$fresh();
ats_assert(count($outbox) === 1 && $outbox[0]['to'] === 'bhanu@example.com', 'the candidate is invited to the interview');
ats_assert(strpos($outbox[0]['text'], '10:00 AM') !== false && strpos($outbox[0]['html'], 'href="https://meet.example.com/x"') !== false, 'with the time and the link');
ats_assert(strpos($outbox[0]['html'], '<b>HR</b>') === false, 'text from the forms is escaped');
ats_assert($outbox[0]['config']['reply_to'] === 'hr@raptor.test', 'replies go to the colleague who planned it');
$interviews->rescheduleInterview($db, $planned, $day(6) . ' 10:00:00', $day(6) . ' 11:00:00', 'private reason', 2);
$interviews->rescheduleInterview($db, $planned, $day(7) . ' 15:00:00', $day(7) . ' 16:00:00', 'private reason', 2);
ats_assert(count($fresh()) === 1 && strpos($outbox[0]['text'], '03:00 PM') !== false, 'moving it twice sends only the latest time');
ats_assert(strpos($outbox[0]['text'], 'private reason') === false, 'the internal reason stays internal');
$interviews->cancelInterview($db, $planned, 'private reason', 2);
ats_assert($fresh() === ["Interview cancelled: Senior Backend Engineer"], 'a cancelled interview is announced');

$old = $queue('interview_cancelled', ['interview_id' => $planned], '4 days');
ats_assert($fresh() === [] && $job($old)['status'] === 'completed' && strpos($job($old)['last_error'], 'Not sent') === 0, 'old queued emails are left out');
ats_assert($queue('offer_released', ['offer_id' => $refused]) && $fresh() === [], 'an offer that is not open is not emailed');

$pipeline->moveByHand($db, $apps['Bhanu'], 'final_interview', 2);
$second = (int) $offers->createOffer($db, ['application_id' => $apps['Bhanu']] + $package, 2)['offer_id'];
while ($status($second) === 'pending_approval') { $decisions->actionApproval($db, $second, 1, 'admin', 'approved', null); }
$offers->releaseOffer($db, $second, 2);
$serverUp = false;
$fresh();
$offerJob = (int) $value("SELECT MAX(queue_id) FROM recruitment_queue WHERE job_type = 'offer_released'");
ats_assert($job($offerJob)['status'] === 'pending' && strpos($job($offerJob)['last_error'], 'Server is down') !== false, 'a failed email is tried again later');
$serverUp = true;
$db->exec("UPDATE recruitment_queue SET scheduled_at = datetime('now') WHERE queue_id = {$offerJob}");
ats_assert(count($fresh()) === 1 && strpos($outbox[0]['html'], '960,000.00') !== false && strpos($outbox[0]['html'], 'Test Company') !== false, 'the offer letter is in the email');
ats_assert($value("SELECT COUNT(*) FROM recruitment_communications WHERE body_excerpt LIKE '%960%'") == 0, 'pay is not kept in the email log');
$mails = $candidates->getCandidateById($db, (int) $value('SELECT candidate_id FROM recruitment_applications WHERE application_id = ?', [$apps['Bhanu']]), 2, 'hr')['emails'];
ats_assert($mails[0]['status'] === 'sent' && $mails[1]['status'] === 'failed', 'the profile lists sent and failed emails');
$db->exec("UPDATE recruitment_application_stages SET comments = 'Generated offer #OFF-1 with CTC ₹ 960,000.00' WHERE to_stage = 'offer_preparation'");
$bhanu = (int) $value('SELECT candidate_id FROM recruitment_applications WHERE application_id = ?', [$apps['Bhanu']]);
$asManager = json_encode($candidates->getCandidateById($db, $bhanu, 3, 'manager', [3])['stage_history'], JSON_UNESCAPED_UNICODE);
ats_assert(strpos($asManager, 'Generated offer') !== false && strpos($asManager, '960') === false, 'managers do not read the pay in the stage history');
$stuck = $queue('interview_cancelled', ['interview_id' => $planned]);
$db->exec("UPDATE recruitment_queue SET status = 'processing', locked_at = datetime('now', '-1 hour') WHERE queue_id = {$stuck}");
ats_assert(count($fresh()) === 1 && $job($stuck)['status'] === 'completed', 'a job left behind by a stopped worker is picked up');
ats_assert(strpos(file_get_contents($root . '/bin/scheduler.php'), "'recruitment_worker.php'") !== false, 'the scheduler runs the worker');

// ─── Finance ───
$grants = $db->query("SELECT p.permission_name FROM role_permissions rp JOIN permissions p ON p.permission_id = rp.permission_id WHERE rp.role_id = 6 ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
ats_assert($grants === ['recruitment.offer.approve', 'recruitment.offer.view_salary', 'recruitment.requisition.approve', 'recruitment.requisition.view'], 'finance gets approvals only');
$urgent = (int) $requisitions->createRequisition($db, ['hiring_priority' => 'urgent'] + $terms, 3)['requisition_id'];
$requisitions->submitForApproval($db, $urgent, 3);
$history = $approvals->getApprovalHistory($db, $urgent);
$raised = $requisitions->getRequisition($db, $urgent, 6, 'finance');
ats_assert($raised !== null && $raised['salary_masked'] === false, 'finance opens any requisition with its budget');
ats_refused(fn() => $approvals->actionApproval($db, $urgent, 6, 'finance', 'approved', null), 'finance waits for its own step');

// ─── Nobody approves their own requisition ───
ats_assert(RequisitionApprovalService::isOwnRequest($history[0], $raised, 'manager', 3), 'the manager who raised it cannot take the department head step');
ats_assert(!RequisitionApprovalService::isOwnRequest($history[0], $raised, 'manager', 4), 'another manager can');
ats_assert(!RequisitionApprovalService::isOwnRequest($history[1], ['created_by' => 2], 'hr', 2), 'HR keeps the HR step, so nothing gets stuck');
ats_assert(!RequisitionApprovalService::isOwnRequest($history[0], ['created_by' => 1], 'admin', 1), 'admin stands above the rule');
ats_assert(substr_count(file_get_contents($root . '/app/controllers/RecruitmentRequisitionController.php'), 'isOwnRequest(') === 2, 'the page and the action both check it');
$approvals->actionApproval($db, $urgent, 2, 'hr', 'approved', null);
$approvals->actionApproval($db, $urgent, 2, 'hr', 'approved', null);
$approvals->actionApproval($db, $urgent, 6, 'finance', 'approved', null);
ats_assert($value('SELECT status FROM recruitment_requisitions WHERE requisition_id = ?', [$urgent]) === 'approved', 'finance finishes the approval');

// ─── Statuses the code writes are allowed by the MySQL columns ───
$migration = file_get_contents($root . '/migrations/0117_recruitment_status_values.php');
foreach (array_merge(array_keys(BackgroundVerificationService::STATUSES), array_keys(BackgroundVerificationService::CHECK_TYPES), OfferService::OPEN_STATUSES, array_keys(AssessmentService::TYPES), ['submitted_late', 'rejected', 'declined', 'withdrawn', 'internship']) as $word) {
    ats_assert(strpos($migration, "'{$word}'") !== false, "MySQL accepts '{$word}'");
}
$core = file_get_contents($root . '/migrations/0059_recruitment_core_schema.php');
foreach (array_keys(ApplicationStageService::STAGES) as $word) {
    ats_assert(strpos($core, "'{$word}'") !== false, "MySQL accepts stage '{$word}'");
}

// ─── Page guards ───
$views = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/app/views/recruitment', FilesystemIterator::SKIP_DOTS)) as $file) {
    $source = file_get_contents($file->getPathname());
    $views .= $source;
    ats_assert(preg_match_all('/<form method="POST"/', $source) <= substr_count($source, 'name="csrf_token"'), 'every form has a CSRF field: ' . $file->getFilename());
}
ats_assert(strpos($views, 'class="bi ') === false, 'no icons from a font that is not loaded');
ats_assert(!preg_match('/\$active(Applications|Jobs)\b/', $views), 'dropdowns read the names the controllers send');
ats_assert(!preg_match('/href="[^"]*recruitment_job\/(pause|close|resume|publish)/', $views), 'job changes are not plain links');
foreach (glob($root . '/app/controllers/Recruitment*Controller.php') as $file) {
    ats_assert(strpos(file_get_contents($file), 'die(') === false, 'errors are shown on the page: ' . basename($file));
}

echo "\nSUMMARY: {$passed} PASSED, {$failed} FAILED\n";
exit($failed > 0 ? 1 : 0);
