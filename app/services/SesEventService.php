<?php
/**
 * Raptor CRM - AWS SES Event Publishing, SNS Verification & SQS Processor Service
 *
 * Supports all 7 AWS SES Configuration Set event types:
 * - Send, Delivery, Bounce (Hard/Soft), Complaint, Reject, DeliveryDelay, Subscription
 *
 * Security:
 * - Strict AWS SNS SigningCertURL validation (*.amazonaws.com over HTTPS only)
 * - Cryptographic OpenSSL RSA verification (SignatureVersion 1/2)
 * - SSRF-safe SNS SubscribeURL domain validation
 */

class SesEventService {

    /**
     * Validate that an AWS SNS URL belongs strictly to an official Amazon SNS HTTPS endpoint.
     */
    public static function isOfficialAwsSnsUrl(string $url): bool {
        $parts = parse_url(trim($url));
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        return (bool)preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host);
    }

    /**
     * Build the exact canonical signing payload per AWS SNS signature specification.
     */
    public static function buildSnsCanonicalString(array $msg): string {
        $type = $msg['Type'] ?? '';
        if ($type === 'Notification') {
            $keys = ['Message', 'MessageId'];
            if (isset($msg['Subject']) && $msg['Subject'] !== '') {
                $keys[] = 'Subject';
            }
            $keys = array_merge($keys, ['Timestamp', 'TopicArn', 'Type']);
        } else {
            $keys = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];
        }

        $out = '';
        foreach ($keys as $k) {
            if (isset($msg[$k])) {
                $out .= $k . "\n" . $msg[$k] . "\n";
            }
        }
        return $out;
    }

    /**
     * Verify Amazon SNS cryptographic RSA signature against AWS certificate.
     */
    public static function verifySnsSignature(array $msg, ?callable $certFetcher = null): bool {
        $certUrl = trim((string)($msg['SigningCertURL'] ?? ''));
        $sigB64  = trim((string)($msg['Signature'] ?? ''));
        $type    = trim((string)($msg['Type'] ?? ''));

        if ($certUrl === '' || $sigB64 === '' || $type === '') {
            return false;
        }
        if (!self::isOfficialAwsSnsUrl($certUrl)) {
            return false;
        }

        $pem = $certFetcher ? $certFetcher($certUrl) : @file_get_contents($certUrl);
        if (empty($pem)) {
            return false;
        }

        $pubKey = @openssl_pkey_get_public($pem);
        if (!$pubKey) {
            return false;
        }

        $sigRaw = base64_decode($sigB64, true);
        if ($sigRaw === false) {
            return false;
        }

        $canonical = self::buildSnsCanonicalString($msg);
        $algo = ((string)($msg['SignatureVersion'] ?? '1') === '2') ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;

        return openssl_verify($canonical, $sigRaw, $pubKey, $algo) === 1;
    }

    private static function getAllowedTopicArn(?PDO $db = null): string {
        try {
            $db = $db ?: (class_exists('Database') ? Database::getInstance()->getConnection() : null);
            if ($db) {
                $val = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'mail.ses.allowed_topic_arn' LIMIT 1")->fetchColumn();
                if ($val !== false && trim((string)$val) !== '') {
                    return trim((string)$val);
                }
            }
        } catch (Throwable $e) {}
        return trim((string)(getenv('SES_ALLOWED_TOPIC_ARN') ?: ''));
    }

    private static function hasWebhookEventsTable(PDO $db): bool {
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                return (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='ses_webhook_events'")->fetchColumn();
            }
            return (bool)$db->query("SHOW TABLES LIKE 'ses_webhook_events'")->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function isDuplicateSnsNotification(PDO $db, string $snsMessageId): bool {
        if ($snsMessageId === '' || !self::hasWebhookEventsTable($db)) {
            return false;
        }
        try {
            $stmt = $db->prepare("SELECT 1 FROM ses_webhook_events WHERE dedup_key = :dk OR sns_message_id = :mid LIMIT 1");
            $stmt->execute([':dk' => 'sns:' . $snsMessageId, ':mid' => $snsMessageId]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function recordSnsWebhookEvent(PDO $db, array $data, array $inner, array $res): void {
        $snsMessageId = trim((string)($data['MessageId'] ?? ''));
        if ($snsMessageId === '' || !self::hasWebhookEventsTable($db)) {
            return;
        }
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sesMsgId = trim((string)($inner['mail']['messageId'] ?? ''));
            $eventType = trim((string)($res['event_type'] ?? ($inner['eventType'] ?? ($inner['notificationType'] ?? 'Notification'))));
            $topicArn = trim((string)($data['TopicArn'] ?? ''));
            $campaignId = !empty($res['campaign_id']) ? (int)$res['campaign_id'] : null;
            $firstRec = !empty($res['recipients'][0]) ? (string)$res['recipients'][0] : null;
            $sqlPrefix = ($driver === 'sqlite') ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
            $stmt = $db->prepare("{$sqlPrefix} ses_webhook_events (dedup_key, sns_message_id, ses_message_id, topic_arn, event_type, recipient_email, campaign_id, processing_status, payload_json) VALUES (:dk, :mid, :smid, :tarn, :et, :rem, :cid, :pst, :pj)");
            $stmt->execute([
                ':dk'   => 'sns:' . substr($snsMessageId, 0, 180),
                ':mid'  => substr($snsMessageId, 0, 128),
                ':smid' => $sesMsgId !== '' ? substr($sesMsgId, 0, 255) : null,
                ':tarn' => $topicArn !== '' ? substr($topicArn, 0, 255) : null,
                ':et'   => substr($eventType !== '' ? $eventType : 'Notification', 0, 50),
                ':rem'  => $firstRec ? substr($firstRec, 0, 255) : null,
                ':cid'  => $campaignId,
                ':pst'  => !empty($res['skipped_duplicates']) && empty($res['processed_count']) ? 'duplicate_skipped' : 'processed',
                ':pj'   => json_encode($data, JSON_UNESCAPED_UNICODE)
            ]);
        } catch (Throwable $e) {}
    }

    /**
     * Handle an inbound Amazon SNS HTTP payload (SubscriptionConfirmation or SES Event Notification).
     */
    public static function processSnsEnvelope(array $data, bool $requireSignature = true, ?callable $certFetcher = null): array {
        $type = trim((string)($data['Type'] ?? ''));
        if ($type === '') {
            return ['success' => false, 'http_code' => 400, 'error' => 'Missing SNS message Type'];
        }

        if ($requireSignature && !self::verifySnsSignature($data, $certFetcher)) {
            return ['success' => false, 'http_code' => 403, 'error' => 'Invalid or forged AWS SNS cryptographic signature'];
        }

        $db = null;
        try {
            $db = class_exists('Database') ? Database::getInstance()->getConnection() : null;
        } catch (Throwable $e) {}

        $allowedTopicArn = self::getAllowedTopicArn($db);
        if ($allowedTopicArn !== '') {
            $incomingTopicArn = trim((string)($data['TopicArn'] ?? ''));
            if ($incomingTopicArn === '' || !hash_equals($allowedTopicArn, $incomingTopicArn)) {
                return ['success' => false, 'http_code' => 403, 'error' => 'Rejected SNS notification from unauthorized TopicArn'];
            }
        }

        if ($type === 'SubscriptionConfirmation') {
            $subUrl = trim((string)($data['SubscribeURL'] ?? ''));
            if ($subUrl === '' || !self::isOfficialAwsSnsUrl($subUrl)) {
                return ['success' => false, 'http_code' => 403, 'error' => 'Rejected non-SNS SubscribeURL'];
            }
            @file_get_contents($subUrl);
            return ['success' => true, 'http_code' => 200, 'action' => 'sns_subscription_confirmed'];
        }

        if ($type === 'Notification') {
            $snsMessageId = trim((string)($data['MessageId'] ?? ''));
            if ($db && $snsMessageId !== '' && self::isDuplicateSnsNotification($db, $snsMessageId)) {
                return ['success' => true, 'http_code' => 200, 'action' => 'duplicate_sns_notification_ignored', 'skipped_duplicates' => 1, 'processed_count' => 0];
            }
            $inner = is_string($data['Message'] ?? null)
                ? (json_decode($data['Message'], true) ?: [])
                : (is_array($data['Message'] ?? null) ? $data['Message'] : []);
            $res = self::processSesEvent($inner);
            if ($db && $snsMessageId !== '') {
                self::recordSnsWebhookEvent($db, $data, $inner, $res);
            }
            $res['http_code'] = 200;
            return $res;
        }

        return ['success' => true, 'http_code' => 200, 'action' => 'ignored_sns_type', 'type' => $type];
    }

    /**
     * Process an SQS message body (either SNS-wrapped Notification JSON or direct SES event JSON).
     */
    public static function processSqsMessageBody(string $bodyJson): array {
        $decoded = json_decode($bodyJson, true);
        if (!is_array($decoded)) {
            return ['success' => false, 'error' => 'Malformed JSON in SQS message body'];
        }
        if (isset($decoded['Type']) && $decoded['Type'] === 'Notification' && isset($decoded['Message'])) {
            $inner = is_string($decoded['Message']) ? (json_decode($decoded['Message'], true) ?: []) : $decoded['Message'];
            return self::processSesEvent(is_array($inner) ? $inner : []);
        }
        return self::processSesEvent($decoded);
    }

    /**
     * Normalize & process any AWS SES v1 notificationType or SES v2 eventType payload.
     */
    public static function processSesEvent(array $event): array {
        $eventType = trim((string)($event['eventType'] ?? ($event['notificationType'] ?? '')));
        if ($eventType === '') {
            return ['success' => false, 'error' => 'Missing SES eventType or notificationType'];
        }

        $mail = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        $tags = is_array($mail['tags'] ?? null) ? $mail['tags'] : [];
        $campaignId = null;
        if (!empty($tags['campaign_id'][0])) {
            $campaignId = (int)$tags['campaign_id'][0];
        }
        $category = !empty($tags['category'][0]) ? (string)$tags['category'][0] : 'marketing_optin';
        $configSet = !empty($tags['ses:configuration-set'][0])
            ? (string)$tags['ses:configuration-set'][0]
            : (class_exists('EmailRouterService') ? EmailRouterService::resolveConfigurationSet($category) : 'marketing-optin');

        $sourceEmail = strtolower(trim((string)($mail['source'] ?? '')));
        $sendingDomain = str_contains($sourceEmail, '@') ? strtolower(trim((string)substr(strrchr($sourceEmail, '@') ?: '', 1))) : null;
        $providerMsgId = (string)($mail['messageId'] ?? '');

        $db = Database::getInstance()->getConnection();
        $processed = [];
        $skippedDuplicates = 0;
        $typeLower = strtolower($eventType);

        if ($typeLower === 'bounce') {
            $bounce = is_array($event['bounce'] ?? null) ? $event['bounce'] : [];
            $bounceType = (string)($bounce['bounceType'] ?? 'Permanent');
            $isHard = (strtolower($bounceType) === 'permanent' || strtolower($bounceType) === 'hard');
            $logType = $isHard ? 'HardBounce' : 'SoftBounce';
            foreach (($bounce['bouncedRecipients'] ?? []) as $rec) {
                $email = strtolower(trim((string)($rec['emailAddress'] ?? '')));
                if ($email === '') {
                    continue;
                }
                if (self::hasExistingSesEventLog($db, $logType, $providerMsgId, $email)) {
                    $skippedDuplicates++;
                    continue;
                }
                $diag = (string)($rec['diagnosticCode'] ?? ($bounce['bounceSubType'] ?? 'SES Bounce'));
                WebhookProcessorService::processBounce($email, $isHard ? 'hard' : 'soft', $diag, $campaignId, $event);
                self::recordSesLog($db, $logType, $campaignId, $category, $sendingDomain, $email, $providerMsgId, $configSet, $bounceType, $diag, $event);
                $processed[] = $email;
            }
            if ($sendingDomain && !empty($processed)) {
                self::evaluateDomainReputationThresholds($db, $sendingDomain);
            }
        } elseif ($typeLower === 'complaint') {
            $comp = is_array($event['complaint'] ?? null) ? $event['complaint'] : [];
            $feedbackType = (string)($comp['complaintFeedbackType'] ?? 'abuse');
            foreach (($comp['complainedRecipients'] ?? []) as $rec) {
                $email = strtolower(trim((string)($rec['emailAddress'] ?? '')));
                if ($email === '') {
                    continue;
                }
                if (self::hasExistingSesEventLog($db, 'Complaint', $providerMsgId, $email)) {
                    $skippedDuplicates++;
                    continue;
                }
                WebhookProcessorService::processComplaint($email, $feedbackType, $campaignId, $event);
                self::recordSesLog($db, 'Complaint', $campaignId, $category, $sendingDomain, $email, $providerMsgId, $configSet, null, $feedbackType, $event);
                $processed[] = $email;
            }
            if ($sendingDomain && !empty($processed)) {
                self::evaluateDomainReputationThresholds($db, $sendingDomain);
            }
        } elseif ($typeLower === 'delivery') {
            $deliv = is_array($event['delivery'] ?? null) ? $event['delivery'] : [];
            $smtpResp = (string)($deliv['smtpResponse'] ?? '250 Ok');
            foreach (($deliv['recipients'] ?? ($mail['destination'] ?? [])) as $email) {
                $clean = strtolower(trim((string)$email));
                if ($clean === '') {
                    continue;
                }
                if (self::hasExistingSesEventLog($db, 'Delivery', $providerMsgId, $clean)) {
                    $skippedDuplicates++;
                    continue;
                }
                WebhookProcessorService::processDelivery($clean, $providerMsgId, $campaignId);
                self::recordSesLog($db, 'Delivery', $campaignId, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, $smtpResp, $event);
                $processed[] = $clean;
            }
        } elseif ($typeLower === 'reject') {
            $reject = is_array($event['reject'] ?? null) ? $event['reject'] : [];
            $reason = (string)($reject['reason'] ?? 'SES Reject');
            foreach (($mail['destination'] ?? []) as $email) {
                $clean = strtolower(trim((string)$email));
                if ($clean === '') {
                    continue;
                }
                if (self::hasExistingSesEventLog($db, 'Reject', $providerMsgId, $clean)) {
                    $skippedDuplicates++;
                    continue;
                }
                WebhookProcessorService::processReject($clean, $reason, $campaignId, $event);
                self::recordSesLog($db, 'Reject', $campaignId, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, $reason, $event);
                $processed[] = $clean;
            }
        } elseif ($typeLower === 'deliverydelay') {
            $delay = is_array($event['deliveryDelay'] ?? null) ? $event['deliveryDelay'] : [];
            $delayType = (string)($delay['delayType'] ?? 'TransientDelay');
            foreach (($delay['delayedRecipients'] ?? []) as $rec) {
                $email = strtolower(trim((string)($rec['emailAddress'] ?? '')));
                if ($email === '') {
                    continue;
                }
                if (self::hasExistingSesEventLog($db, 'DeliveryDelay', $providerMsgId, $email)) {
                    $skippedDuplicates++;
                    continue;
                }
                WebhookProcessorService::processDeliveryDelay($email, $delayType, $campaignId, $event);
                self::recordSesLog($db, 'DeliveryDelay', $campaignId, $category, $sendingDomain, $email, $providerMsgId, $configSet, null, $delayType, $event);
                $processed[] = $email;
            }
        } elseif ($typeLower === 'subscription') {
            $sub = is_array($event['subscription'] ?? null) ? $event['subscription'] : [];
            $contactList = (string)($sub['contactList'] ?? 'ses-subscription');
            foreach (($mail['destination'] ?? []) as $email) {
                $clean = strtolower(trim((string)$email));
                if ($clean === '') {
                    continue;
                }
                if (self::hasExistingSesEventLog($db, 'Subscription', $providerMsgId, $clean)) {
                    $skippedDuplicates++;
                    continue;
                }
                WebhookProcessorService::processSubscription($clean, $contactList, $campaignId, $event);
                self::recordSesLog($db, 'Subscription', $campaignId, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, $contactList, $event);
                $processed[] = $clean;
            }
        } elseif ($typeLower === 'send') {
            foreach (($mail['destination'] ?? []) as $email) {
                $clean = strtolower(trim((string)$email));
                if ($clean === '') {
                    continue;
                }
                if (self::hasExistingSesEventLog($db, 'Send', $providerMsgId, $clean)) {
                    $skippedDuplicates++;
                    continue;
                }
                self::recordSesLog($db, 'Send', $campaignId, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, 'SES Send Accepted', $event);
                $processed[] = $clean;
            }
        }

        return [
            'success' => true,
            'event_type' => $eventType,
            'campaign_id' => $campaignId,
            'domain' => $sendingDomain,
            'processed_count' => count($processed),
            'skipped_duplicates' => $skippedDuplicates,
            'recipients' => $processed
        ];
    }

    /**
     * Check whether an SES event log already exists for this event type, message ID, and recipient.
     */
    private static function hasExistingSesEventLog(PDO $db, string $eventType, string $providerMsgId, string $recipientEmail): bool {
        $raw = trim($providerMsgId);
        if ($raw === '' || $recipientEmail === '' || $eventType === '') {
            return false;
        }
        $stripped = trim($raw, "<> \t\r\n");
        $bare = str_contains($stripped, '@') ? strstr($stripped, '@', true) : $stripped;

        try {
            $stmt = $db->prepare("
                SELECT 1
                FROM ses_event_logs
                WHERE event_type = :et
                  AND LOWER(recipient_email) = :rem
                  AND provider_message_id IS NOT NULL
                  AND (
                      provider_message_id = :raw
                      OR provider_message_id = :stripped
                      OR provider_message_id = :bare
                      OR provider_message_id = :bracketed
                      OR provider_message_id LIKE :bareAt
                      OR provider_message_id LIKE :bracketBareAt
                  )
                LIMIT 1
            ");
            $stmt->execute([
                ':et'            => $eventType,
                ':rem'           => strtolower($recipientEmail),
                ':raw'           => $raw,
                ':stripped'      => $stripped,
                ':bare'          => $bare,
                ':bracketed'     => '<' . $stripped . '>',
                ':bareAt'        => $bare . '@%',
                ':bracketBareAt' => '<' . $bare . '@%',
            ]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function recordSesLog(
        PDO $db,
        string $eventType,
        ?int $campaignId,
        string $channel,
        ?string $domainName,
        string $recipientEmail,
        string $providerMsgId,
        ?string $configSet,
        ?string $bounceType,
        ?string $diag,
        array $payload
    ): void {
        if ($recipientEmail === '') {
            return;
        }
        $recDom = str_contains($recipientEmail, '@') ? strtolower(trim((string)substr(strrchr($recipientEmail, '@') ?: '', 1))) : null;
        try {
            $db->prepare("INSERT INTO ses_event_logs
                (event_type, campaign_id, queue_channel, domain_name, recipient_email, recipient_domain, provider_message_id, ses_configuration_set, bounce_type, diagnostic_code, payload_json)
                VALUES (:et, :cid, :chan, :dom, :rem, :rdom, :pmid, :cset, :bt, :diag, :pj)")
               ->execute([
                   ':et'   => $eventType,
                   ':cid'  => $campaignId,
                   ':chan' => $channel,
                   ':dom'  => $domainName,
                   ':rem'  => $recipientEmail,
                   ':rdom' => $recDom,
                   ':pmid' => $providerMsgId ?: null,
                   ':cset' => $configSet,
                   ':bt'   => $bounceType,
                   ':diag' => $diag ? substr($diag, 0, 500) : null,
                   ':pj'   => json_encode($payload, JSON_UNESCAPED_UNICODE)
               ]);
        } catch (Throwable $e) {}
    }

    /**
     * Automatically quarantine a domain & pause its active campaigns if SES bounces >= 2% or complaints >= 0.1%.
     */
    public static function evaluateDomainReputationThresholds(PDO $db, string $domainName): void {
        $cleanDom = strtolower(trim($domainName));
        if ($cleanDom === '') {
            return;
        }
        try {
            $stmt = $db->prepare("SELECT
                SUM(CASE WHEN event_type = 'Send' THEN 1 ELSE 0 END) as sends,
                SUM(CASE WHEN event_type = 'HardBounce' THEN 1 ELSE 0 END) as hard_bounces,
                SUM(CASE WHEN event_type = 'Complaint' THEN 1 ELSE 0 END) as complaints
                FROM ses_event_logs WHERE domain_name = :dom");
            $stmt->execute([':dom' => $cleanDom]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $sends = (int)($row['sends'] ?? 0);
            if ($sends < 20) {
                return;
            }

            $bouncePct = ((int)$row['hard_bounces'] / $sends) * 100.0;
            $compPct   = ((int)$row['complaints'] / $sends) * 100.0;

            if ($bouncePct >= 2.0 || $compPct >= 0.1) {
                $reason = sprintf('SES Reputation Breach (%s): %.2f%% hard bounce, %.3f%% complaint across %d sends', $cleanDom, $bouncePct, $compPct, $sends);
                if (class_exists('CampaignDomain')) {
                    (new CampaignDomain())->quarantineDomain($cleanDom, $reason);
                }
                // Pause active queued/sending campaigns assigned to this domain
                $db->prepare("UPDATE campaigns_broadcast SET status = 'paused', paused_reason = :r
                              WHERE status IN ('queued','sending') AND LOWER(from_email) LIKE :dlike")
                   ->execute([':r' => $reason, ':dlike' => '%@' . $cleanDom]);
            }
        } catch (Throwable $e) {}
    }
}
