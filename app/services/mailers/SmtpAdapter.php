<?php
/**
 * Raptor CRM - SMTP Mailer Adapter (via PHPMailer)
 * 
 * Production-grade SMTP dispatch with secure authentication, TLS/STARTTLS,
 * custom deliverability headers, and 4xx vs 5xx error classification.
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

class SmtpAdapter implements MailerAdapterInterface {

    private array $config;
    private bool $enabled = true;
    private string $disabledReason = '';

    public function __construct(array $config = []) {
        if (!empty($config)) {
            $this->config = [
                'host' => trim($config['host'] ?? ''),
                'port' => (int)($config['port'] ?? 587),
                'username' => $config['username'] ?? '',
                'password' => $config['password'] ?? '',
                'encryption' => $config['encryption'] ?? 'tls',
                'timeout' => (int)($config['timeout'] ?? $_ENV['SMTP_TIMEOUT'] ?? 15),
                'keepalive' => true
            ];
            if (empty($this->config['host'])) {
                $this->enabled = false;
                $this->disabledReason = 'Marketing SMTP host is empty or unconfigured.';
            }
        } else {
            if (!class_exists('EmailService')) {
                $emailServiceFile = defined('APPROOT') ? (APPROOT . '/services/EmailService.php') : (dirname(__DIR__) . '/EmailService.php');
                if (file_exists($emailServiceFile)) {
                    require_once $emailServiceFile;
                }
            }
            $mailConfig = class_exists('EmailService') ? EmailService::getMarketingConfig() : ['enabled' => false];
            if (empty($mailConfig['enabled']) || empty($mailConfig['host'])) {
                $this->enabled = false;
                $this->disabledReason = $mailConfig['error'] ?? 'Dedicated Marketing SMTP is disabled or unconfigured in Global Settings. Delivery aborted to protect Corporate SMTP reputation.';
                $this->config = [
                    'host' => '',
                    'port' => 587,
                    'username' => '',
                    'password' => '',
                    'encryption' => 'tls',
                    'timeout' => 15,
                    'keepalive' => true
                ];
            } else {
                $this->enabled = true;
                $this->config = [
                    'host' => $mailConfig['host'],
                    'port' => (int)($mailConfig['port'] ?? 587),
                    'username' => $mailConfig['username'] ?? '',
                    'password' => $mailConfig['password'] ?? '',
                    'encryption' => $mailConfig['encryption'] ?? 'tls',
                    'from_address' => $mailConfig['from_address'] ?? 'contacts@axioraglobalsolutions.com',
                    'timeout' => (int)($mailConfig['timeout'] ?? 15),
                    'keepalive' => true
                ];
            }
        }
    }

    public function getName(): string {
        return 'smtp';
    }

    /**
     * Normalize and safely read attachments from $message['attachments'].
     * Supports ['content' => ..., 'name' => ..., 'type' => ...] or ['path' => ..., 'name' => ..., 'type' => ...].
     * Enforces 8 MB max raw payload per file to remain within AWS SES 10 MB MIME limits after base64 expansion.
     */
    private function resolveAttachments(array $message): array {
        if (empty($message['attachments']) || !is_array($message['attachments'])) {
            return [];
        }
        $resolved = [];
        $maxBytes = 8 * 1024 * 1024;
        foreach ($message['attachments'] as $att) {
            if (!is_array($att)) {
                continue;
            }
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($att['name'] ?? 'attachment.pdf'));
            if ($name === '' || $name === '.' || $name === '..') {
                $name = 'attachment.pdf';
            }
            $type = trim((string)($att['type'] ?? 'application/pdf')) ?: 'application/pdf';

            $content = null;
            if (isset($att['content']) && is_string($att['content']) && $att['content'] !== '') {
                if (strlen($att['content']) <= $maxBytes) {
                    $content = $att['content'];
                }
            } elseif (!empty($att['path']) && is_string($att['path']) && is_file($att['path'])) {
                $size = @filesize($att['path']);
                if ($size !== false && $size > 0 && $size <= $maxBytes) {
                    $raw = @file_get_contents($att['path']);
                    if (is_string($raw) && $raw !== '') {
                        $content = $raw;
                    }
                }
            }

            if ($content !== null) {
                $resolved[] = [
                    'name'    => $name,
                    'content' => $content,
                    'type'    => $type,
                ];
            }
        }
        return $resolved;
    }

    /**
     * Classify transient 4xx / SES throttling / temporary network SMTP failures for safe retry backoff.
     */
    public static function isTransientSmtpError(string $err): bool {
        $needles = [
            'timeout', 'connection refused', 'rate limit', 'throttl',
            'maximum sending rate', 'daily message quota', 'temporarily deferred',
            'try again', '421', '450', '451', '454'
        ];
        foreach ($needles as $n) {
            if (stripos($err, $n) !== false) {
                return true;
            }
        }
        return false;
    }

    public function send(array $message): MailerSendResult {
        if (!$this->enabled || empty($this->config['host'])) {
            return MailerSendResult::failure(
                $this->disabledReason ?: 'Dedicated Marketing SMTP is disabled or unconfigured in Global Settings. Delivery aborted to protect Corporate SMTP reputation.',
                'MARKETING_SMTP_DISABLED',
                true
            );
        }

        $resolvedAttachments = $this->resolveAttachments($message);

        if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            $fromEmail = str_replace(["\r", "\n"], '', $message['from_email'] ?? $this->config['username'] ?? '');
            $fromName = str_replace(["\r", "\n"], '', $message['from_name'] ?? 'Axiora Global Solutions');
            $toEmail = str_replace(["\r", "\n"], '', $message['to'] ?? '');
            $toName = !empty($message['to_name']) ? str_replace(["\r", "\n"], '', $message['to_name']) : '';
            $subject = str_replace(["\r", "\n"], '', $message['subject'] ?? '');

            $authFrom = $this->config['from_address'] ?? $this->config['username'] ?? 'contacts@axioraglobalsolutions.com';
            $effectiveFrom = $fromEmail;
            $effectiveReplyTo = !empty($message['reply_to']) ? $message['reply_to'] : $fromEmail;

            // Anti-relay safeguard: If SMTP host is Zoho Mail or domain differs from authenticated sender,
            // automatically route transport From via verified address to prevent 550 5.7.1 relay errors.
            $isZoho = (stripos($this->config['host'] ?? '', 'zoho') !== false);
            $fromDomain = substr(strrchr($fromEmail, "@"), 1);
            $authDomain = substr(strrchr($authFrom, "@"), 1);

            if (($isZoho || (!empty($fromDomain) && !empty($authDomain) && strcasecmp($fromDomain, $authDomain) !== 0)) && !empty($authFrom)) {
                $effectiveFrom = $authFrom;
            }

            $customConfig = [
                'driver' => 'smtp',
                'host' => $this->config['host'] ?? '',
                'port' => (int)($this->config['port'] ?? 587),
                'username' => $this->config['username'] ?? '',
                'password' => $this->config['password'] ?? '',
                'encryption' => $this->config['encryption'] ?? 'tls',
                'from_address' => $effectiveFrom,
                'from_name' => $fromName,
                'authenticated_from' => $authFrom,
                'reply_to' => $effectiveReplyTo,
                'custom_headers' => $message['headers'] ?? [],
                'timeout' => (int)($this->config['timeout'] ?? 15)
            ];

            try {
                $res = EmailService::send(
                    $toEmail,
                    $toName,
                    $subject,
                    $message['html'] ?? '',
                    $message['text'] ?? strip_tags($message['html'] ?? ''),
                    $resolvedAttachments,
                    $customConfig
                );

                if (!empty($res['success'])) {
                    return MailerSendResult::success($res['message_id'] ?? ('smtp-' . bin2hex(random_bytes(10))));
                }

                $err = $res['error'] ?? 'SMTP delivery failed';
                $isTransient = self::isTransientSmtpError($err);

                return MailerSendResult::failure($err, 'SMTP_ERROR', $isTransient);
            } catch (Throwable $t) {
                return MailerSendResult::failure($t->getMessage(), 'SYSTEM_ERROR', true);
            }
        }

        $mail = new PHPMailer(true);

        try {
            // Server configuration
            $mail->isSMTP();
            $mail->Host = $this->config['host'];
            $mail->SMTPAuth = !empty($this->config['username']);
            $mail->Username = $this->config['username'];
            $mail->Password = $this->config['password'];

            $enc = strtolower(trim((string)($this->config['encryption'] ?? '')));
            if ($enc === 'ssl' || $this->config['port'] === 465) {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($enc === 'tls' || $this->config['port'] === 587) {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            } else {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            }

            $mail->Port = $this->config['port'];
            $mail->Timeout = $this->config['timeout'];
            $mail->CharSet = 'UTF-8';
            $mail->Encoding = 'quoted-printable';
            $mail->XMailer = ' ';

            // Clean header injection (strip \r and \n)
            $fromEmail = str_replace(["\r", "\n"], '', $message['from_email']);
            $fromName = str_replace(["\r", "\n"], '', $message['from_name']);
            $toEmail = str_replace(["\r", "\n"], '', $message['to']);
            $toName = !empty($message['to_name']) ? str_replace(["\r", "\n"], '', $message['to_name']) : '';
            $subject = str_replace(["\r", "\n"], '', $message['subject']);

            // Sender & Recipient
            $mail->setFrom($fromEmail, $fromName);
            $mail->addAddress($toEmail, $toName);

            if (!empty($message['reply_to'])) {
                $replyTo = str_replace(["\r", "\n"], '', $message['reply_to']);
                if (strcasecmp($replyTo, $fromEmail) !== 0) {
                    $mail->addReplyTo($replyTo);
                }
            }

            // Custom deliverability headers
            if (!empty($message['headers']) && is_array($message['headers'])) {
                foreach ($message['headers'] as $hName => $hVal) {
                    $cleanName = str_replace(["\r", "\n"], '', $hName);
                    $cleanVal = str_replace(["\r", "\n"], '', $hVal);
                    $mail->addCustomHeader($cleanName, $cleanVal);
                }
            }

            // Multipart Content
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $message['html'];
            $mail->AltBody = $message['text'] ?? strip_tags($message['html']);

            foreach ($resolvedAttachments as $att) {
                $mail->addStringAttachment($att['content'], $att['name'], PHPMailer::ENCODING_BASE64, $att['type']);
            }

            $mail->send();
            $fallbackId = $mail->getLastMessageID() ?: ('smtp-' . bin2hex(random_bytes(10)));
            $lastReply = '';
            try {
                $smtpObj = $mail->getSMTPInstance();
                if ($smtpObj && method_exists($smtpObj, 'getLastReply')) {
                    $lastReply = (string)$smtpObj->getLastReply();
                }
            } catch (Throwable $ignored) {}
            $messageId = class_exists('EmailService')
                ? EmailService::extractSmtpMessageId($lastReply, $fallbackId)
                : $fallbackId;

            return MailerSendResult::success($messageId);
        } catch (PHPMailerException $e) {
            $err = $e->getMessage();
            $isTransient = self::isTransientSmtpError($err);

            return MailerSendResult::failure($err, 'SMTP_ERROR', $isTransient);
        } catch (Throwable $t) {
            return MailerSendResult::failure($t->getMessage(), 'SYSTEM_ERROR', true);
        }
    }
}

