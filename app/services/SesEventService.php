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

    /** @var array<string, string> In-process certificate cache for verified AWS SNS PEMs */
    private static array $certCache = [];

    /**
     * Validate that an AWS SNS URL belongs strictly to an official Amazon SNS HTTPS endpoint.
     */
    public static function isOfficialAwsSnsUrl(string $url): bool {
        $parts = parse_url(trim($url));
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        if (!empty($parts['port']) || !empty($parts['user']) || !empty($parts['pass'])) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        return (bool)preg_match('/^sns\.[a-z0-9-]+\.amazonaws\.com$/', $host);
    }

    /**
     * Fetch an HTTPS AWS SNS URL securely using cURL with strict TLS certificate verification.
     *
     * @return array{ok:bool, http_code:int, body:string, error:?string}
     */
    private static function fetchHttpsUrl(string $url, int $timeout = 5): array {
        if (!self::isOfficialAwsSnsUrl($url)) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'error' => 'Non-official AWS SNS URL'];
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            if (defined('CURLPROTO_HTTPS')) {
                curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            }
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            $ok = is_string($body) && $body !== '' && $code >= 200 && $code < 300;
            return ['ok' => $ok, 'http_code' => $code, 'body' => is_string($body) ? $body : '', 'error' => $err ?: null];
        }

        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => $timeout, 'ignore_errors' => true],
            'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true]
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 200;
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int)$m[1];
        }
        $ok = is_string($body) && $code >= 200 && $code < 300;
        return ['ok' => $ok, 'http_code' => $code, 'body' => is_string($body) ? $body : '', 'error' => $ok ? null : 'HTTP ' . $code];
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
        $certUrl  = trim((string)($msg['SigningCertURL'] ?? ''));
        $sigB64   = trim((string)($msg['Signature'] ?? ''));
        $type     = trim((string)($msg['Type'] ?? ''));
        $topicArn = trim((string)($msg['TopicArn'] ?? ''));

        if ($certUrl === '' || $sigB64 === '' || $type === '') {
            return false;
        }
        if (!self::isOfficialAwsSnsUrl($certUrl)) {
            return false;
        }
        $certPath = parse_url($certUrl, PHP_URL_PATH) ?: '';
        if ($certPath === '' || !str_ends_with(strtolower($certPath), '.pem')) {
            return false;
        }
        if ($topicArn !== '' && !preg_match('/^arn:aws:sns:[a-z0-9-]+:\d{12}:[A-Za-z0-9_.-]+$/', $topicArn)) {
            return false;
        }

        // Enforce optional configured TopicArn allowlist when explicitly set in settings or env
        $allowedTopic = self::getAllowedTopicArn();
        if ($allowedTopic !== '' && $topicArn !== '' && !hash_equals($allowedTopic, $topicArn)) {
            return false;
        }

        $pem = null;
        if ($certFetcher) {
            $pem = $certFetcher($certUrl);
        } elseif (isset(self::$certCache[$certUrl])) {
            $pem = self::$certCache[$certUrl];
        } else {
            $res = self::fetchHttpsUrl($certUrl, 5);
            if ($res['ok']) {
                $pem = $res['body'];
                self::$certCache[$certUrl] = $pem;
            }
        }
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

    /**
     * Resolve optional allowed SNS TopicArn allowlist from env or DB settings.
     */
    private static function getAllowedTopicArn(): string {
        $envArn = trim((string)($_ENV['SNS_ALLOWED_TOPIC_ARN'] ?? (getenv('SNS_ALLOWED_TOPIC_ARN') ?: '')));
        if ($envArn !== '') {
            return $envArn;
        }
        try {
            if (class_exists('Database')) {
                $db = Database::getInstance()->getConnection();
                $val = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'mail.ses.allowed_topic_arn' LIMIT 1")->fetchColumn();
                return trim((string)($val ?: ''));
            }
        } catch (Throwable $e) {}
        return '';
    }

    /**
     * Confirm an AWS SNS SubscriptionConfirmation securely over HTTPS.
     *
     * @return array{ok:bool, http_code:int, error:?string}
     */
    public static function confirmSnsSubscription(string $subscribeUrl, ?callable $httpFetcher = null): array {
        if (!self::isOfficialAwsSnsUrl($subscribeUrl)) {
            return ['ok' => false, 'http_code' => 403, 'error' => 'Rejected non-SNS SubscribeURL'];
        }
        if ($httpFetcher !== null) {
            $ok = (bool)$httpFetcher($subscribeUrl);
            return ['ok' => $ok, 'http_code' => $ok ? 200 : 500, 'error' => $ok ? null : 'Subscription callback failed'];
        }
        $res = self::fetchHttpsUrl($subscribeUrl, 10);
        return ['ok' => $res['ok'], 'http_code' => $res['http_code'], 'error' => $res['error']];
    }

    /**
     * Handle an inbound Amazon SNS HTTP payload (SubscriptionConfirmation or SES Event Notification).
     */
    public static function processSnsEnvelope(array $data, bool $requireSignature = true, ?callable $certFetcher = null, ?callable $httpFetcher = null): array {
        $type = trim((string)($data['Type'] ?? ''));
        if ($type === '') {
            return ['success' => false, 'http_code' => 400, 'error' => 'Missing SNS message Type'];
        }

        if ($requireSignature && !self::verifySnsSignature($data, $certFetcher)) {
            return ['success' => false, 'http_code' => 403, 'error' => 'Invalid or forged AWS SNS cryptographic signature'];
        }

        $snsMsgId = trim((string)($data['MessageId'] ?? ''));
        $topicArn = trim((string)($data['TopicArn'] ?? ''));

        if ($type === 'SubscriptionConfirmation') {
            $subUrl = trim((string)($data['SubscribeURL'] ?? ''));
            if ($subUrl === '' || !self::isOfficialAwsSnsUrl($subUrl)) {
                return ['success' => false, 'http_code' => 403, 'error' => 'Rejected non-SNS SubscribeURL'];
            }
            $confirm = self::confirmSnsSubscription($subUrl, $httpFetcher);
            try {
                if (class_exists('Database')) {
                    $db = Database::getInstance()->getConnection();
                    self::recordLifecycleWebhookEvent($db, 'SubscriptionConfirmation', $snsMsgId, $topicArn, $data, $confirm['ok'] ? 'processed' : 'failed', $confirm['error']);
                }
            } catch (Throwable $ignored) {}
            if (!$confirm['ok']) {
                error_log('[SesEventService] SubscriptionConfirmation HTTP failure: ' . ($confirm['error'] ?? 'unknown'));
                return ['success' => false, 'http_code' => 500, 'error' => 'Failed confirming SNS subscription: ' . ($confirm['error'] ?? 'unknown')];
            }
            return ['success' => true, 'http_code' => 200, 'action' => 'sns_subscription_confirmed', 'sns_message_id' => $snsMsgId];
        }

        if ($type === 'UnsubscribeConfirmation') {
            try {
                if (class_exists('Database')) {
                    $db = Database::getInstance()->getConnection();
                    self::recordLifecycleWebhookEvent($db, 'UnsubscribeConfirmation', $snsMsgId, $topicArn, $data, 'processed', null);
                }
            } catch (Throwable $ignored) {}
            error_log('[SesEventService] Received SNS UnsubscribeConfirmation for topic ' . $topicArn);
            return ['success' => true, 'http_code' => 200, 'action' => 'sns_unsubscribe_logged', 'sns_message_id' => $snsMsgId];
        }

        if ($type === 'Notification') {
            $inner = is_string($data['Message'] ?? null)
                ? json_decode($data['Message'], true)
                : (is_array($data['Message'] ?? null) ? $data['Message'] : null);
            if (!is_array($inner)) {
                error_log('[SesEventService] Malformed Notification inner JSON sns_message_id=' . $snsMsgId);
                return ['success' => false, 'http_code' => 400, 'error' => 'Malformed SNS Notification inner SES payload'];
            }
            $res = self::processSesEvent($inner, [
                'sns_message_id' => $snsMsgId,
                'topic_arn'      => $topicArn,
            ]);
            $res['http_code'] = !empty($res['success']) ? 200 : 400;
            $res['sns_message_id'] = $snsMsgId;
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
            return self::processSesEvent(is_array($inner) ? $inner : [], [
                'sns_message_id' => trim((string)($decoded['MessageId'] ?? '')),
                'topic_arn'      => trim((string)($decoded['TopicArn'] ?? '')),
            ]);
        }
        return self::processSesEvent($decoded);
    }

    /**
     * Normalize & process any AWS SES v1 notificationType or SES v2 eventType payload.
     */
    public static function processSesEvent(array $event, array $meta = []): array {
        $eventType = trim((string)($event['eventType'] ?? ($event['notificationType'] ?? '')));
        if ($eventType === '') {
            return ['success' => false, 'error' => 'Missing SES eventType or notificationType'];
        }

        $mail = is_array($event['mail'] ?? null) ? $event['mail'] : [];
        $tags = is_array($mail['tags'] ?? null) ? $mail['tags'] : [];
        $tagCampaignId = null;
        if (!empty($tags['campaign_id'][0])) {
            $tagCampaignId = (int)$tags['campaign_id'][0];
        }
        $category = !empty($tags['category'][0]) ? (string)$tags['category'][0] : 'marketing_optin';
        $configSet = !empty($tags['ses:configuration-set'][0])
            ? (string)$tags['ses:configuration-set'][0]
            : (class_exists('EmailRouterService') ? EmailRouterService::resolveConfigurationSet($category) : 'marketing-optin');

        $sourceEmail = strtolower(trim((string)($mail['source'] ?? '')));
        $sendingDomain = str_contains($sourceEmail, '@') ? strtolower(trim((string)substr(strrchr($sourceEmail, '@') ?: '', 1))) : null;
        $providerMsgId = trim((string)($mail['messageId'] ?? ''));
        $snsMsgId = trim((string)($meta['sns_message_id'] ?? ''));
        $topicArn = trim((string)($meta['topic_arn'] ?? ''));

        $db = Database::getInstance()->getConnection();
        $autoSuppress = self::isAutoSuppressEnabled($db, $meta);
        $processed = [];
        $skippedDuplicates = 0;
        $correlations = [];
        $typeLower = strtolower($eventType);
        $lastCampaignId = $tagCampaignId;

        if ($typeLower === 'bounce') {
            $bounce = is_array($event['bounce'] ?? null) ? $event['bounce'] : [];
            $bounceType = (string)($bounce['bounceType'] ?? 'Permanent');
            $bounceSubType = (string)($bounce['bounceSubType'] ?? '');
            $feedbackId = trim((string)($bounce['feedbackId'] ?? ''));
            $isHard = (strtolower($bounceType) === 'permanent' || strtolower($bounceType) === 'hard');
            $logEventType = $isHard ? 'HardBounce' : 'SoftBounce';
            $anyNonShadow = false;

            foreach (($bounce['bouncedRecipients'] ?? []) as $rec) {
                $email = strtolower(trim((string)($rec['emailAddress'] ?? '')));
                if ($email === '') {
                    continue;
                }
                $diagParts = array_filter([
                    !empty($rec['status']) ? 'SMTP ' . trim((string)$rec['status']) : '',
                    trim((string)($rec['diagnosticCode'] ?? '')),
                    $bounceSubType !== '' ? 'SubType: ' . $bounceSubType : '',
                ]);
                $diag = !empty($diagParts) ? implode(' | ', $diagParts) : 'SES Bounce';

                $corr = self::correlateSesRecipient($db, $tagCampaignId, $providerMsgId, $email);
                $resolvedCid = $corr['campaign_id'];
                $resolvedRid = $corr['recipient_id'];
                if ($resolvedCid !== null) {
                    $lastCampaignId = $resolvedCid;
                }
                $correlations[$email] = $corr;

                if (self::isDuplicateEvent($db, $logEventType, $snsMsgId, $providerMsgId, $feedbackId, $email)) {
                    $skippedDuplicates++;
                    continue;
                }

                $claimed = self::claimWebhookEvent($db, [
                    'event_type' => $logEventType,
                    'sns_message_id' => $snsMsgId,
                    'ses_message_id' => $providerMsgId,
                    'feedback_id' => $feedbackId,
                    'topic_arn' => $topicArn,
                    'bounce_type' => $bounceType,
                    'bounce_subtype' => $bounceSubType,
                    'diagnostic_code' => $diag,
                    'recipient_email' => $email,
                    'campaign_id' => $resolvedCid,
                    'recipient_id' => $resolvedRid,
                    'correlation_method' => $corr['method'],
                    'processing_status' => $autoSuppress ? 'processed' : 'shadow_logged',
                    'auto_suppressed' => $autoSuppress ? 1 : 0,
                    'payload' => $event,
                ]);
                if ($claimed === 'duplicate') {
                    $skippedDuplicates++;
                    continue;
                }

                if ($autoSuppress) {
                    $anyNonShadow = true;
                    WebhookProcessorService::processBounce($email, $isHard ? 'hard' : 'soft', $diag, $resolvedCid, $event, $resolvedRid, $providerMsgId ?: null);
                }
                self::recordSesLog($db, $logEventType, $resolvedCid, $category, $sendingDomain, $email, $providerMsgId, $configSet, $bounceType, $diag, $event);
                $processed[] = $email;
            }
            if ($sendingDomain && $anyNonShadow && $autoSuppress) {
                self::evaluateDomainReputationThresholds($db, $sendingDomain);
            }
        } elseif ($typeLower === 'complaint') {
            $comp = is_array($event['complaint'] ?? null) ? $event['complaint'] : [];
            $feedbackType = (string)($comp['complaintFeedbackType'] ?? 'abuse');
            $feedbackId = trim((string)($comp['feedbackId'] ?? ''));
            $compDiag = trim('FeedbackType: ' . $feedbackType . (!empty($comp['userAgent']) ? ' | UA: ' . $comp['userAgent'] : ''));
            $anyNonShadow = false;

            foreach (($comp['complainedRecipients'] ?? []) as $rec) {
                $email = strtolower(trim((string)($rec['emailAddress'] ?? '')));
                if ($email === '') {
                    continue;
                }
                $corr = self::correlateSesRecipient($db, $tagCampaignId, $providerMsgId, $email);
                $resolvedCid = $corr['campaign_id'];
                $resolvedRid = $corr['recipient_id'];
                if ($resolvedCid !== null) {
                    $lastCampaignId = $resolvedCid;
                }
                $correlations[$email] = $corr;

                if (self::isDuplicateEvent($db, 'Complaint', $snsMsgId, $providerMsgId, $feedbackId, $email)) {
                    $skippedDuplicates++;
                    continue;
                }

                $claimed = self::claimWebhookEvent($db, [
                    'event_type' => 'Complaint',
                    'sns_message_id' => $snsMsgId,
                    'ses_message_id' => $providerMsgId,
                    'feedback_id' => $feedbackId,
                    'topic_arn' => $topicArn,
                    'bounce_type' => null,
                    'bounce_subtype' => $feedbackType,
                    'diagnostic_code' => $compDiag,
                    'recipient_email' => $email,
                    'campaign_id' => $resolvedCid,
                    'recipient_id' => $resolvedRid,
                    'correlation_method' => $corr['method'],
                    'processing_status' => $autoSuppress ? 'processed' : 'shadow_logged',
                    'auto_suppressed' => $autoSuppress ? 1 : 0,
                    'payload' => $event,
                ]);
                if ($claimed === 'duplicate') {
                    $skippedDuplicates++;
                    continue;
                }

                if ($autoSuppress) {
                    $anyNonShadow = true;
                    WebhookProcessorService::processComplaint($email, $feedbackType, $resolvedCid, $event, $resolvedRid, $providerMsgId ?: null);
                }
                self::recordSesLog($db, 'Complaint', $resolvedCid, $category, $sendingDomain, $email, $providerMsgId, $configSet, null, $compDiag, $event);
                $processed[] = $email;
            }
            if ($sendingDomain && $anyNonShadow && $autoSuppress) {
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
                $corr = self::correlateSesRecipient($db, $tagCampaignId, $providerMsgId, $clean);
                $resolvedCid = $corr['campaign_id'];
                $resolvedRid = $corr['recipient_id'];
                if ($resolvedCid !== null) {
                    $lastCampaignId = $resolvedCid;
                }
                $correlations[$clean] = $corr;

                if (self::isDuplicateEvent($db, 'Delivery', $snsMsgId, $providerMsgId, '', $clean)) {
                    $skippedDuplicates++;
                    continue;
                }

                $claimed = self::claimWebhookEvent($db, [
                    'event_type' => 'Delivery',
                    'sns_message_id' => $snsMsgId,
                    'ses_message_id' => $providerMsgId,
                    'feedback_id' => '',
                    'topic_arn' => $topicArn,
                    'bounce_type' => null,
                    'bounce_subtype' => null,
                    'diagnostic_code' => $smtpResp,
                    'recipient_email' => $clean,
                    'campaign_id' => $resolvedCid,
                    'recipient_id' => $resolvedRid,
                    'correlation_method' => $corr['method'],
                    'processing_status' => $autoSuppress ? 'processed' : 'shadow_logged',
                    'auto_suppressed' => 0,
                    'payload' => $event,
                ]);
                if ($claimed === 'duplicate') {
                    $skippedDuplicates++;
                    continue;
                }

                if ($autoSuppress) {
                    WebhookProcessorService::processDelivery($clean, $providerMsgId, $resolvedCid, $resolvedRid);
                }
                self::recordSesLog($db, 'Delivery', $resolvedCid, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, $smtpResp, $event);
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
                $corr = self::correlateSesRecipient($db, $tagCampaignId, $providerMsgId, $clean);
                $resolvedCid = $corr['campaign_id'];
                $resolvedRid = $corr['recipient_id'];
                if ($resolvedCid !== null) {
                    $lastCampaignId = $resolvedCid;
                }
                $correlations[$clean] = $corr;

                if (self::isDuplicateEvent($db, 'Reject', $snsMsgId, $providerMsgId, '', $clean)) {
                    $skippedDuplicates++;
                    continue;
                }
                $claimed = self::claimWebhookEvent($db, [
                    'event_type' => 'Reject',
                    'sns_message_id' => $snsMsgId,
                    'ses_message_id' => $providerMsgId,
                    'feedback_id' => '',
                    'topic_arn' => $topicArn,
                    'bounce_type' => null,
                    'bounce_subtype' => null,
                    'diagnostic_code' => $reason,
                    'recipient_email' => $clean,
                    'campaign_id' => $resolvedCid,
                    'recipient_id' => $resolvedRid,
                    'correlation_method' => $corr['method'],
                    'processing_status' => $autoSuppress ? 'processed' : 'shadow_logged',
                    'auto_suppressed' => 0,
                    'payload' => $event,
                ]);
                if ($claimed === 'duplicate') {
                    $skippedDuplicates++;
                    continue;
                }

                if ($autoSuppress) {
                    WebhookProcessorService::processReject($clean, $reason, $resolvedCid, $event);
                }
                self::recordSesLog($db, 'Reject', $resolvedCid, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, $reason, $event);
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
                $corr = self::correlateSesRecipient($db, $tagCampaignId, $providerMsgId, $email);
                $resolvedCid = $corr['campaign_id'];
                $resolvedRid = $corr['recipient_id'];
                if ($resolvedCid !== null) {
                    $lastCampaignId = $resolvedCid;
                }
                $correlations[$email] = $corr;

                if (self::isDuplicateEvent($db, 'DeliveryDelay', $snsMsgId, $providerMsgId, '', $email)) {
                    $skippedDuplicates++;
                    continue;
                }
                $claimed = self::claimWebhookEvent($db, [
                    'event_type' => 'DeliveryDelay',
                    'sns_message_id' => $snsMsgId,
                    'ses_message_id' => $providerMsgId,
                    'feedback_id' => '',
                    'topic_arn' => $topicArn,
                    'bounce_type' => null,
                    'bounce_subtype' => $delayType,
                    'diagnostic_code' => $delayType,
                    'recipient_email' => $email,
                    'campaign_id' => $resolvedCid,
                    'recipient_id' => $resolvedRid,
                    'correlation_method' => $corr['method'],
                    'processing_status' => $autoSuppress ? 'processed' : 'shadow_logged',
                    'auto_suppressed' => 0,
                    'payload' => $event,
                ]);
                if ($claimed === 'duplicate') {
                    $skippedDuplicates++;
                    continue;
                }

                if ($autoSuppress) {
                    WebhookProcessorService::processDeliveryDelay($email, $delayType, $resolvedCid, $event);
                }
                self::recordSesLog($db, 'DeliveryDelay', $resolvedCid, $category, $sendingDomain, $email, $providerMsgId, $configSet, null, $delayType, $event);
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
                $corr = self::correlateSesRecipient($db, $tagCampaignId, $providerMsgId, $clean);
                $resolvedCid = $corr['campaign_id'];
                $resolvedRid = $corr['recipient_id'];
                if ($resolvedCid !== null) {
                    $lastCampaignId = $resolvedCid;
                }
                $correlations[$clean] = $corr;

                if (self::isDuplicateEvent($db, 'Subscription', $snsMsgId, $providerMsgId, '', $clean)) {
                    $skippedDuplicates++;
                    continue;
                }
                $claimed = self::claimWebhookEvent($db, [
                    'event_type' => 'Subscription',
                    'sns_message_id' => $snsMsgId,
                    'ses_message_id' => $providerMsgId,
                    'feedback_id' => '',
                    'topic_arn' => $topicArn,
                    'bounce_type' => null,
                    'bounce_subtype' => $contactList,
                    'diagnostic_code' => $contactList,
                    'recipient_email' => $clean,
                    'campaign_id' => $resolvedCid,
                    'recipient_id' => $resolvedRid,
                    'correlation_method' => $corr['method'],
                    'processing_status' => $autoSuppress ? 'processed' : 'shadow_logged',
                    'auto_suppressed' => 0,
                    'payload' => $event,
                ]);
                if ($claimed === 'duplicate') {
                    $skippedDuplicates++;
                    continue;
                }

                if ($autoSuppress) {
                    WebhookProcessorService::processSubscription($clean, $contactList, $resolvedCid, $event);
                }
                self::recordSesLog($db, 'Subscription', $resolvedCid, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, $contactList, $event);
                $processed[] = $clean;
            }
        } elseif ($typeLower === 'send') {
            foreach (($mail['destination'] ?? []) as $email) {
                $clean = strtolower(trim((string)$email));
                if ($clean === '') {
                    continue;
                }
                $corr = self::correlateSesRecipient($db, $tagCampaignId, $providerMsgId, $clean);
                $resolvedCid = $corr['campaign_id'];
                if ($resolvedCid !== null) {
                    $lastCampaignId = $resolvedCid;
                }
                if (self::hasExistingSendLog($db, $providerMsgId, $clean)) {
                    $skippedDuplicates++;
                    continue;
                }
                self::recordSesLog($db, 'Send', $resolvedCid, $category, $sendingDomain, $clean, $providerMsgId, $configSet, null, 'SES Send Accepted', $event);
                $processed[] = $clean;
            }
            if ($skippedDuplicates > 0 && empty($processed)) {
                return [
                    'success' => true,
                    'event_type' => $eventType,
                    'campaign_id' => $lastCampaignId,
                    'domain' => $sendingDomain,
                    'processed_count' => 0,
                    'skipped_duplicates' => $skippedDuplicates,
                    'recipients' => []
                ];
            }
        }

        return [
            'success' => true,
            'event_type' => $eventType,
            'campaign_id' => $lastCampaignId,
            'domain' => $sendingDomain,
            'shadow_mode' => !$autoSuppress,
            'processed_count' => count($processed),
            'skipped_duplicates' => $skippedDuplicates,
            'correlations' => $correlations,
            'recipients' => $processed
        ];
    }

    /**
     * Check whether automatic bounce/complaint suppression is enabled.
     * Defaults to true when unconfigured (preserves existing automated test behavior);
     * setting `mail.ses.auto_suppress_bounces = '0'` enables non-destructive Shadow Mode.
     */
    public static function isAutoSuppressEnabled(PDO $db, array $meta = []): bool {
        if (!empty($meta['shadow'])) {
            return false;
        }
        try {
            $val = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'mail.ses.auto_suppress_bounces' LIMIT 1")->fetchColumn();
            if ($val !== false && $val !== null) {
                $norm = strtolower(trim((string)$val));
                if ($norm === '0' || $norm === 'false' || $norm === 'off') {
                    return false;
                }
            }
        } catch (Throwable $e) {
            // Table/key may not exist in isolated test fixtures -> preserve default enabled behavior
        }
        return true;
    }

    /**
     * Correlate an inbound SES event to the exact campaign and recipient record.
     * Order of precedence:
     * 1. `campaign_recipients.provider_message_id` (raw / stripped / bare SES ID)
     * 2. `campaign_email_queue.provider_response` (captures queue sends missing recipient provider_message_id)
     * 3. `ses_event_logs.provider_message_id` (with non-null `campaign_id`)
     * 4. SES message tag `campaign_id` + recipient email match
     * 5. Safe fallback by recent `campaign_recipients` email match, or null when unmatched
     *
     * @return array{campaign_id:?int, recipient_id:?int, method:string}
     */
    public static function correlateSesRecipient(PDO $db, ?int $tagCampaignId, string $providerMsgId, string $recipientEmail): array {
        $cleanEmail = strtolower(trim($recipientEmail));
        $raw = trim($providerMsgId);
        $stripped = trim($raw, "<> \t\r\n");
        $bare = ($stripped !== '' && str_contains($stripped, '@')) ? (strstr($stripped, '@', true) ?: $stripped) : $stripped;

        if ($stripped !== '') {
            $msgParams = [
                ':raw'           => $raw,
                ':stripped'      => $stripped,
                ':bare'          => $bare,
                ':bracketed'     => '<' . $stripped . '>',
                ':bareAt'        => $bare . '@%',
                ':bracketBareAt' => '<' . $bare . '@%',
            ];

            // 1. campaign_recipients.provider_message_id
            try {
                $sql = "SELECT recipient_id, campaign_id FROM campaign_recipients
                        WHERE provider_message_id IS NOT NULL
                          AND (" . ($cleanEmail !== '' ? "LOWER(email) = :rem AND " : "") . "(
                              provider_message_id = :raw OR provider_message_id = :stripped
                              OR provider_message_id = :bare OR provider_message_id = :bracketed
                              OR provider_message_id LIKE :bareAt OR provider_message_id LIKE :bracketBareAt
                          ))
                        ORDER BY recipient_id DESC LIMIT 1";
                $stmt = $db->prepare($sql);
                $execParams = $msgParams;
                if ($cleanEmail !== '') {
                    $execParams[':rem'] = $cleanEmail;
                }
                $stmt->execute($execParams);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    return [
                        'campaign_id' => !empty($row['campaign_id']) ? (int)$row['campaign_id'] : null,
                        'recipient_id' => (int)$row['recipient_id'],
                        'method' => 'recipient_message_id'
                    ];
                }
            } catch (Throwable $e) {}

            // 2. campaign_email_queue.provider_response
            try {
                $sql = "SELECT q.campaign_id, q.recipient_id
                        FROM campaign_email_queue q
                        LEFT JOIN campaign_recipients r ON q.recipient_id = r.recipient_id
                        WHERE q.provider_response IS NOT NULL
                          AND (
                              q.provider_response = :raw OR q.provider_response = :stripped
                              OR q.provider_response = :bare OR q.provider_response = :bracketed
                              OR q.provider_response LIKE :bareAt OR q.provider_response LIKE :bracketBareAt
                          )
                          " . ($cleanEmail !== '' ? "ORDER BY CASE WHEN LOWER(r.email) = :rem THEN 0 ELSE 1 END, q.queue_id DESC" : "ORDER BY q.queue_id DESC") . "
                        LIMIT 1";
                $stmt = $db->prepare($sql);
                $execParams = $msgParams;
                if ($cleanEmail !== '') {
                    $execParams[':rem'] = $cleanEmail;
                }
                $stmt->execute($execParams);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && !empty($row['campaign_id'])) {
                    return [
                        'campaign_id' => (int)$row['campaign_id'],
                        'recipient_id' => !empty($row['recipient_id']) ? (int)$row['recipient_id'] : null,
                        'method' => 'queue_message_id'
                    ];
                }
            } catch (Throwable $e) {}

            // 3. ses_event_logs.provider_message_id
            try {
                $sql = "SELECT campaign_id FROM ses_event_logs
                        WHERE campaign_id IS NOT NULL AND provider_message_id IS NOT NULL
                          AND (" . ($cleanEmail !== '' ? "LOWER(recipient_email) = :rem AND " : "") . "(
                              provider_message_id = :raw OR provider_message_id = :stripped
                              OR provider_message_id = :bare OR provider_message_id = :bracketed
                              OR provider_message_id LIKE :bareAt OR provider_message_id LIKE :bracketBareAt
                          ))
                        ORDER BY ses_event_id DESC LIMIT 1";
                $stmt = $db->prepare($sql);
                $execParams = $msgParams;
                if ($cleanEmail !== '') {
                    $execParams[':rem'] = $cleanEmail;
                }
                $stmt->execute($execParams);
                $cid = $stmt->fetchColumn();
                if ($cid) {
                    $rid = null;
                    if ($cleanEmail !== '') {
                        $rStmt = $db->prepare("SELECT recipient_id FROM campaign_recipients WHERE campaign_id = :cid AND LOWER(email) = :rem ORDER BY recipient_id DESC LIMIT 1");
                        $rStmt->execute([':cid' => (int)$cid, ':rem' => $cleanEmail]);
                        $rVal = $rStmt->fetchColumn();
                        $rid = $rVal ? (int)$rVal : null;
                    }
                    return [
                        'campaign_id' => (int)$cid,
                        'recipient_id' => $rid,
                        'method' => 'ses_log_message_id'
                    ];
                }
            } catch (Throwable $e) {}
        }

        // 4. Tag-based campaign_id + email lookup
        if ($tagCampaignId !== null && $tagCampaignId > 0) {
            $rid = null;
            if ($cleanEmail !== '') {
                try {
                    $rStmt = $db->prepare("SELECT recipient_id FROM campaign_recipients WHERE campaign_id = :cid AND LOWER(email) = :rem ORDER BY recipient_id DESC LIMIT 1");
                    $rStmt->execute([':cid' => $tagCampaignId, ':rem' => $cleanEmail]);
                    $rVal = $rStmt->fetchColumn();
                    $rid = $rVal ? (int)$rVal : null;
                } catch (Throwable $e) {}
            }
            return [
                'campaign_id' => $tagCampaignId,
                'recipient_id' => $rid,
                'method' => 'ses_tag_campaign_id'
            ];
        }

        // 5. Safe fallback when both Message-ID and campaign tag are missing
        if ($cleanEmail !== '') {
            try {
                $fStmt = $db->prepare("SELECT recipient_id, campaign_id FROM campaign_recipients
                                       WHERE LOWER(email) = :rem AND campaign_id IS NOT NULL
                                       ORDER BY CASE WHEN sent_at IS NOT NULL THEN 0 ELSE 1 END, recipient_id DESC
                                       LIMIT 1");
                $fStmt->execute([':rem' => $cleanEmail]);
                $row = $fStmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    return [
                        'campaign_id' => (int)$row['campaign_id'],
                        'recipient_id' => (int)$row['recipient_id'],
                        'method' => 'recipient_email_fallback'
                    ];
                }
            } catch (Throwable $e) {}
        }

        return [
            'campaign_id' => null,
            'recipient_id' => null,
            'method' => 'unmatched_safe_fallback'
        ];
    }

    /**
     * Build a deterministic deduplication key for an SNS/SES webhook delivery.
     */
    private static function buildDedupKey(string $eventType, string $snsMsgId, string $providerMsgId, string $feedbackId, string $recipientEmail): string {
        $anchor = $feedbackId !== '' ? ('fb:' . $feedbackId) : ($providerMsgId !== '' ? ('ses:' . $providerMsgId) : ('sns:' . $snsMsgId));
        return hash('sha256', strtolower(trim($eventType)) . '|' . $anchor . '|' . strtolower(trim($recipientEmail)));
    }

    /**
     * Check whether this non-Send SES event was already recorded (using ses_webhook_events or ses_event_logs).
     */
    private static function isDuplicateEvent(PDO $db, string $eventType, string $snsMsgId, string $providerMsgId, string $feedbackId, string $recipientEmail): bool {
        if ($snsMsgId === '' && $providerMsgId === '' && $feedbackId === '') {
            return false;
        }
        $dedupKey = self::buildDedupKey($eventType, $snsMsgId, $providerMsgId, $feedbackId, $recipientEmail);
        try {
            $stmt = $db->prepare("SELECT 1 FROM ses_webhook_events WHERE dedup_key = :dk LIMIT 1");
            $stmt->execute([':dk' => $dedupKey]);
            if ($stmt->fetchColumn()) {
                return true;
            }
        } catch (Throwable $e) {
            // Table may not exist in older SQLite fixtures -> fall back to ses_event_logs below
            if ($providerMsgId !== '') {
                try {
                    $s2 = $db->prepare("SELECT 1 FROM ses_event_logs WHERE event_type = :et AND provider_message_id = :pmid AND LOWER(recipient_email) = :rem LIMIT 1");
                    $s2->execute([':et' => $eventType, ':pmid' => $providerMsgId, ':rem' => strtolower($recipientEmail)]);
                    if ($s2->fetchColumn()) {
                        return true;
                    }
                } catch (Throwable $ignored) {}
            }
        }
        return false;
    }

    /**
     * Atomically record an inbound webhook event in `ses_webhook_events` to prevent race duplicates.
     *
     * @return string 'claimed' | 'duplicate' | 'skipped'
     */
    private static function claimWebhookEvent(PDO $db, array $record): string {
        $snsId = trim((string)($record['sns_message_id'] ?? ''));
        $sesId = trim((string)($record['ses_message_id'] ?? ''));
        $fbId  = trim((string)($record['feedback_id'] ?? ''));
        $email = strtolower(trim((string)($record['recipient_email'] ?? '')));
        $etype = trim((string)($record['event_type'] ?? ''));

        $anchor = ($fbId !== '' || $sesId !== '' || $snsId !== '')
            ? self::buildDedupKey($etype, $snsId, $sesId, $fbId, $email)
            : hash('sha256', strtolower($etype) . '|anon:' . sha1((string)json_encode($record['payload'] ?? [])) . '|' . $email);

        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $insertVerb = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
            $sql = "{$insertVerb} INTO ses_webhook_events
                (dedup_key, sns_message_id, ses_message_id, feedback_id, topic_arn, event_type, bounce_type, bounce_subtype, diagnostic_code, recipient_email, campaign_id, recipient_id, correlation_method, processing_status, auto_suppressed, payload_json)
                VALUES (:dk, :sns, :ses, :fb, :topic, :et, :bt, :bst, :diag, :rem, :cid, :rid, :cmeth, :pstat, :asup, :pj)";
            $stmt = $db->prepare($sql);
            $stmt->execute([
                ':dk'    => $anchor,
                ':sns'   => $snsId !== '' ? $snsId : null,
                ':ses'   => $sesId !== '' ? $sesId : null,
                ':fb'    => $fbId !== '' ? $fbId : null,
                ':topic' => !empty($record['topic_arn']) ? substr((string)$record['topic_arn'], 0, 255) : null,
                ':et'    => $etype,
                ':bt'    => $record['bounce_type'] ?? null,
                ':bst'   => !empty($record['bounce_subtype']) ? substr((string)$record['bounce_subtype'], 0, 80) : null,
                ':diag'  => !empty($record['diagnostic_code']) ? substr((string)$record['diagnostic_code'], 0, 1000) : null,
                ':rem'   => $email !== '' ? $email : null,
                ':cid'   => $record['campaign_id'] ?? null,
                ':rid'   => $record['recipient_id'] ?? null,
                ':cmeth' => $record['correlation_method'] ?? null,
                ':pstat' => $record['processing_status'] ?? 'processed',
                ':asup'  => (int)($record['auto_suppressed'] ?? 0),
                ':pj'    => json_encode($record['payload'] ?? [], JSON_UNESCAPED_UNICODE)
            ]);
            return ($stmt->rowCount() > 0) ? 'claimed' : 'duplicate';
        } catch (Throwable $e) {
            return 'skipped';
        }
    }

    /**
     * Record SNS SubscriptionConfirmation / UnsubscribeConfirmation lifecycle audit entry.
     */
    private static function recordLifecycleWebhookEvent(PDO $db, string $eventType, string $snsMsgId, string $topicArn, array $payload, string $status, ?string $error): void {
        $dk = hash('sha256', strtolower($eventType) . '|' . ($snsMsgId !== '' ? $snsMsgId : sha1((string)json_encode($payload))));
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $insertVerb = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $db->prepare("{$insertVerb} INTO ses_webhook_events
            (dedup_key, sns_message_id, topic_arn, event_type, processing_status, error_message, payload_json)
            VALUES (:dk, :sns, :topic, :et, :pstat, :err, :pj)")
           ->execute([
               ':dk'    => $dk,
               ':sns'   => $snsMsgId !== '' ? $snsMsgId : null,
               ':topic' => $topicArn !== '' ? substr($topicArn, 0, 255) : null,
               ':et'    => $eventType,
               ':pstat' => $status,
               ':err'   => $error,
               ':pj'    => json_encode($payload, JSON_UNESCAPED_UNICODE)
           ]);
    }

    /**
     * Check whether a Send log already exists for this message ID and recipient (preventing local + SNS double-count).
     */
    private static function hasExistingSendLog(PDO $db, string $providerMsgId, string $recipientEmail): bool {
        $raw = trim($providerMsgId);
        if ($raw === '' || $recipientEmail === '') {
            return false;
        }
        $stripped = trim($raw, "<> \t\r\n");
        $bare = str_contains($stripped, '@') ? strstr($stripped, '@', true) : $stripped;

        try {
            $stmt = $db->prepare("
                SELECT 1
                FROM ses_event_logs
                WHERE event_type = 'Send'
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
