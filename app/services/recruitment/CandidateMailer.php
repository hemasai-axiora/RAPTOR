<?php
/**
 * Raptor CRM — recruitment emails to candidates and new employees.
 * -------------------------------------------------------------------------
 * Called by bin/recruitment_worker.php. Every message is built from the records as they are now, not from
 * the queued copy, and is left out when it no longer applies (interview moved, offer withdrawn, ...).
 * Each attempt is logged in recruitment_communications, which the candidate profile shows. Pay is never logged.
 */

declare(strict_types=1);

require_once __DIR__ . '/OfferService.php';

class CandidateMailer {

    /** Queue job type => what the profile calls it. */
    public const MESSAGES = [
        'application_acknowledgement' => 'Application received',
        'interview_invitation'        => 'Interview invitation',
        'interview_scheduled'         => 'Interview invitation',
        'interview_rescheduled'       => 'Interview moved',
        'interview_cancelled'         => 'Interview cancelled',
        'assessment_assigned'         => 'Assessment invitation',
        'assessment_invitation'       => 'Assessment invitation',
        'offer_released'              => 'Offer letter',
        'employee_welcome'            => 'Welcome and sign-in details',
    ];

    private const CLOSED_STAGES = ['rejected', 'withdrawn', 'offer_declined'];

    private PDO $db;
    /** @var callable(string $to, string $name, string $subject, string $html, string $text, array $files, ?array $config): array */
    private $send;
    private array $config;
    private string $company;

    public function __construct(PDO $db, callable $send, array $mailConfig) {
        $this->db = $db;
        $this->send = $send;
        $this->config = $mailConfig;
        $this->company = (string) (($mailConfig['from_name'] ?? '') ?: 'Axiora Global Solutions');
    }

    /**
     * Send the message for one queue job.
     * @return string|null null when sent, otherwise why it was left out
     * @throws RuntimeException when sending failed and should be tried again
     */
    public function deliver(string $jobType, array $payload): ?string {
        $mail = match ($jobType) {
            'application_acknowledgement' => $this->acknowledgement($payload),
            'interview_invitation', 'interview_scheduled', 'interview_rescheduled', 'interview_cancelled' => $this->interview($jobType, $payload),
            'assessment_assigned', 'assessment_invitation' => $this->assessment($payload),
            'offer_released'   => $this->offer($payload),
            'employee_welcome' => $this->welcome($payload),
            default            => throw new InvalidArgumentException("Unknown candidate message: {$jobType}"),
        };
        if (is_string($mail)) {
            return $mail;
        }

        $config = $this->config;
        if (filter_var((string) ($mail['reply_to'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            $config['reply_to'] = $mail['reply_to'];
        }
        $text = implode("\n\n", $mail['lines']);
        $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.6;color:#222;max-width:680px;margin:0 auto;padding:24px">'
            . implode('', array_map(fn($line) => '<p>' . nl2br($this->link($line)) . '</p>', $mail['lines'])) . '</div>' . ($mail['letter'] ?? '');

        try {
            $result = ($this->send)($mail['to'], $mail['name'], $mail['subject'], $html, $text . (isset($mail['letter_text']) ? "\n\n" . $mail['letter_text'] : ''), [], $config);
        } catch (Throwable $e) {
            $result = ['success' => false, 'error' => $e->getMessage()];
        }
        $error = empty($result['success']) ? mb_substr((string) (($result['error'] ?? '') ?: 'The mail server did not accept the message.'), 0, 500) : null;
        $this->log($jobType, $mail, $text, $error, (string) ($result['message_id'] ?? ''));
        if ($error !== null) {
            throw new RuntimeException($error);
        }
        return null;
    }

    // ── Messages: an array to send, or a sentence saying why not ───────────

    private function acknowledgement(array $payload): array|string {
        $a = $this->application((int) ($payload['application_id'] ?? 0));
        if (in_array($a['current_stage'], self::CLOSED_STAGES, true)) {
            return 'The application is already closed.';
        }
        return $this->mail($a, "We received your application for {$a['job_title']}", [
            "Thank you for applying for the position of {$a['job_title']}. Your application number is {$a['application_code']}.",
            'We will read it carefully and contact you about the next step.',
        ]);
    }

    private function interview(string $jobType, array $payload): array|string {
        $stmt = $this->db->prepare('SELECT * FROM recruitment_interviews WHERE interview_id = :id');
        $stmt->execute([':id' => (int) ($payload['interview_id'] ?? 0)]);
        $i = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$i) {
            throw new InvalidArgumentException('Invalid interview_id in payload.');
        }
        if (strtotime($i['scheduled_start']) <= time()) {
            return 'The interview time has passed.';
        }
        $a = $this->application((int) $i['application_id'], (int) $i['coordinator_user_id']);
        $when = date('l, d F Y, h:i A', strtotime($i['scheduled_start'])) . ' to ' . date('h:i A', strtotime($i['scheduled_end'])) . ' (' . date('T') . ')';

        if ($jobType === 'interview_cancelled') {
            if ($i['status'] !== 'cancelled') {
                return 'The interview is no longer cancelled.';
            }
            return $this->mail($a, "Interview cancelled: {$a['job_title']}", [
                "Your interview \"{$i['round_name']}\" for the position of {$a['job_title']}, planned for {$when}, has been cancelled.",
                'We will contact you if a new time is arranged. We are sorry for the inconvenience.',
            ]);
        }
        if (!in_array($i['status'], ['scheduled', 'rescheduled'], true)) {
            return 'The interview is no longer planned.';
        }
        if (!empty($payload['scheduled_start']) && strtotime((string) $payload['scheduled_start']) !== strtotime($i['scheduled_start'])) {
            return 'The interview was moved again; a newer message has the right time.';
        }
        if (in_array($a['current_stage'], self::CLOSED_STAGES, true)) {
            return 'The application is already closed.';
        }
        $moved = $jobType === 'interview_rescheduled';
        $where = match ($i['interview_mode']) {
            'video'     => $i['meeting_link'] ? "Video call: {$i['meeting_link']}" : 'Video call. We will send you the link before the interview.',
            'telephone' => 'By phone. We will call you on the number in your application.',
            default     => 'In person' . (!empty($i['location']) ? ": {$i['location']}" : '. We will send you the address before the interview.'),
        };
        return $this->mail($a, ($moved ? 'New interview time: ' : 'Interview invitation: ') . $a['job_title'], [
            $moved ? "Your interview for the position of {$a['job_title']} has been moved to a new time."
                   : "We would like to invite you to an interview for the position of {$a['job_title']}.",
            "Round: {$i['round_name']}\nWhen: {$when}\nWhere: {$where}",
            'If you cannot attend at this time, please reply to this email.',
        ]);
    }

    private function assessment(array $payload): array|string {
        $stmt = $this->db->prepare('SELECT s.application_id, s.status, s.due_date, t.title, t.instructions, t.duration_minutes
                                    FROM recruitment_assessment_submissions s JOIN recruitment_assessments t ON t.assessment_id = s.assessment_id
                                    WHERE s.submission_id = :id');
        $stmt->execute([':id' => (int) ($payload['submission_id'] ?? $payload['assignment_id'] ?? 0)]);
        $s = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$s) {
            throw new InvalidArgumentException('Invalid submission_id in payload.');
        }
        if ($s['status'] !== 'assigned' || strtotime($s['due_date']) <= time()) {
            return 'The assessment is already handed in or past its due date.';
        }
        $a = $this->application((int) $s['application_id']);
        if (in_array($a['current_stage'], self::CLOSED_STAGES, true)) {
            return 'The application is already closed.';
        }
        return $this->mail($a, "Assessment for {$a['job_title']}: {$s['title']}", array_filter([
            "The next step for the position of {$a['job_title']} is an assessment: {$s['title']}.",
            'Please hand it in by ' . date('l, d F Y, h:i A', strtotime($s['due_date'])) . ' (' . date('T') . "). Expected time: about {$s['duration_minutes']} minutes.",
            trim((string) $s['instructions']) !== '' ? "Instructions:\n" . trim((string) $s['instructions']) : '',
            'Send your work, or a link to it, by replying to this email.',
        ]));
    }

    private function offer(array $payload): array|string {
        $service = new OfferService();
        $offer = $service->getOfferById($this->db, (int) ($payload['offer_id'] ?? 0), 'hr');
        if (!$offer) {
            throw new InvalidArgumentException('Invalid offer_id in payload.');
        }
        if ($offer['status'] !== 'released' || $offer['offer_expiry_date'] < date('Y-m-d')) {
            return 'The offer is no longer open.';
        }
        $a = $this->application((int) $offer['application_id'], (int) $offer['created_by']);
        $mail = $this->mail($a, "Your offer from {$this->company}: {$offer['job_title']}", [
            "Congratulations! We are pleased to offer you the position of {$offer['job_title']}. Your offer letter ({$offer['offer_code']}) is below.",
            'The offer is open until ' . date('d F Y', strtotime($offer['offer_expiry_date'])) . '. To accept it, or if you have a question, please reply to this email.',
        ]);
        $mail['letter'] = $service->generateOfferLetterHtml($offer, $offer, $this->company);
        // Readers without HTML get the terms as text. They are not logged.
        $mail['letter_text'] = 'Annual CTC: INR ' . number_format((float) $offer['annual_ctc'], 2) . "\nFixed salary: INR " . number_format((float) $offer['fixed_salary'], 2)
            . "\nLocation: {$offer['work_location']}\nJoining date: " . date('d F Y', strtotime($offer['proposed_joining_date']));
        return $mail;
    }

    private function welcome(array $payload): array|string {
        $stmt = $this->db->prepare('SELECT u.email, u.status, e.employee_code, e.job_title, a.application_id
                                    FROM employees e JOIN users u ON u.user_id = e.user_id
                                    LEFT JOIN recruitment_applications a ON a.application_id = :aid
                                    WHERE e.employee_id = :id');
        $stmt->execute([':id' => (int) ($payload['employee_id'] ?? 0), ':aid' => (int) ($payload['application_id'] ?? 0)]);
        $e = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$e) {
            throw new InvalidArgumentException('Invalid employee_id in payload.');
        }
        if ($e['status'] !== 'active' || !$e['application_id']) {
            return 'The new account is not active.';
        }
        $a = $this->application((int) $e['application_id']);
        $a['email'] = $e['email'];
        $joining = !empty($payload['joining_date']) ? ' from ' . date('d F Y', strtotime((string) $payload['joining_date'])) : '';
        return $this->mail($a, "Welcome to {$this->company}", [
            "Welcome to the team! You join us as {$e['job_title']}{$joining}. Your employee number is {$e['employee_code']}.",
            'Sign in here: ' . URLROOT . "/index.php?route=auth/login\nYour user name: {$e['email']}",
            'HR gives you your temporary password separately. You choose your own the first time you sign in.',
        ]);
    }

    // ── Shared parts ───────────────────────────────────────────────────────

    /** The application with its candidate, and the colleague who answers replies. */
    private function application(int $applicationId, int $contactUserId = 0): array {
        $stmt = $this->db->prepare('SELECT a.application_id, a.candidate_id, a.application_code, a.current_stage, c.first_name, c.last_name, c.email,
                                           j.title AS job_title, u.name AS contact_name, u.email AS contact_email
                                    FROM recruitment_applications a
                                    JOIN recruitment_candidates c ON c.candidate_id = a.candidate_id
                                    JOIN recruitment_jobs j ON j.job_id = a.job_id
                                    JOIN recruitment_requisitions r ON r.requisition_id = j.requisition_id
                                    LEFT JOIN users u ON u.user_id = COALESCE(:contact, a.assigned_recruiter_id, r.assigned_recruiter_id, r.created_by)
                                    WHERE a.application_id = :id');
        $stmt->bindValue(':contact', $contactUserId ?: null, $contactUserId ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':id', $applicationId, PDO::PARAM_INT);
        $stmt->execute();
        $a = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$a) {
            throw new InvalidArgumentException("Application #{$applicationId} not found.");
        }
        return $a;
    }

    private function mail(array $a, string $subject, array $lines): array {
        $name = trim("{$a['first_name']} {$a['last_name']}");
        return [
            'to' => (string) $a['email'], 'name' => $name, 'subject' => mb_substr(str_replace(["\r", "\n"], ' ', $subject), 0, 200),
            'candidate_id' => (int) $a['candidate_id'], 'application_id' => (int) $a['application_id'], 'reply_to' => $a['contact_email'],
            'lines' => array_values(array_merge(["Dear {$name},"], $lines, ["Kind regards,\n" . ($a['contact_name'] ? "{$a['contact_name']}\n" : '') . $this->company])),
        ];
    }

    /** Escaped text; web addresses become links. */
    private function link(string $text): string {
        return (string) preg_replace('~https?://[^\s<]+~', '<a href="$0">$0</a>', htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    }

    private function log(string $jobType, array $mail, string $text, ?string $error, string $messageId): void {
        try {
            $this->db->prepare("INSERT INTO recruitment_communications (candidate_id, application_id, channel, template_key, recipient_address, subject, body_excerpt, status, provider_message_id, error_message, sent_at)
                                VALUES (:cid, :aid, 'email', :type, :address, :subject, :body, :status, :mid, :error, :sent)")->execute([
                ':cid' => $mail['candidate_id'], ':aid' => $mail['application_id'], ':type' => $jobType, ':address' => mb_substr($mail['to'], 0, 150),
                ':subject' => $mail['subject'], ':body' => mb_substr($text, 0, 1000), ':status' => $error === null ? 'sent' : 'failed',
                ':mid' => $messageId !== '' ? mb_substr($messageId, 0, 255) : null, ':error' => $error, ':sent' => $error === null ? date('Y-m-d H:i:s') : null,
            ]);
        } catch (Throwable $e) {
            // The email itself is out; failing here would send it a second time.
            error_log('Recruitment email not logged: ' . $e->getMessage());
        }
    }
}
