<?php
/**
 * Raptor CRM - Webhook Processor Service
 * 
 * Ingests, authenticates, and routes bounce, complaint, unsubscribe, and delivery
 * webhooks from Amazon SES, Postmark, SendGrid, and Mailgun.
 * 
 * Deliverability Safeguards:
 * - Hard Bounce -> Immediately suppress & cascade status
 * - Soft Bounce 3 times -> Auto-suppress with soft_bounce_repeat
 * - Spam Complaint -> Immediately suppress & cascade status
 * - Delivered -> Updates recipient delivery timestamp and campaign stats
 */

class WebhookProcessorService {

    /**
     * Process an incoming bounce notification.
     */
    public static function processBounce(
        string $email,
        string $bounceType,
        ?string $reason = null,
        ?int $campaignId = null,
        array $rawPayload = [],
        ?int $recipientId = null,
        ?string $providerMessageId = null
    ): array {
        $cleanEmail = strtolower(trim($email));
        if (empty($cleanEmail)) {
            return ['success' => false, 'error' => 'Missing email address'];
        }

        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "NOW()";

        $suppressionModel = new CampaignSuppression();
        $isHard = (strtolower($bounceType) === 'hard' || strtolower($bounceType) === 'permanent');

        if ($isHard) {
            // Immediate global suppression for hard bounces (preserves prior unsubscribe/complaint records)
            $suppressionModel->suppress($cleanEmail, 'hard_bounce', $reason ?: 'Permanent Delivery Failure', $campaignId);

            // Update contact status (preserve existing unsubscribed and complained records)
            $db->prepare("UPDATE campaign_contacts SET status = 'bounced', updated_at = {$nowSql} WHERE LOWER(email) = :email AND status NOT IN ('unsubscribed', 'complained')")
               ->execute([':email' => $cleanEmail]);

            // Update campaign counter and recipient bounce status
            if ($campaignId > 0) {
                $db->prepare("UPDATE campaigns_broadcast SET bounced_count = bounced_count + 1 WHERE campaign_id = :cid")
                   ->execute([':cid' => $campaignId]);
            }
            if ($recipientId > 0) {
                $db->prepare("UPDATE campaign_recipients SET status = 'bounced', bounce_type = 'hard', bounce_reason = :r WHERE recipient_id = :rid")
                   ->execute([':r' => $reason ? substr($reason, 0, 255) : null, ':rid' => $recipientId]);
            } elseif ($campaignId > 0) {
                $db->prepare("UPDATE campaign_recipients SET status = 'bounced', bounce_type = 'hard', bounce_reason = :r WHERE campaign_id = :cid AND LOWER(email) = :email")
                   ->execute([':r' => $reason ? substr($reason, 0, 255) : null, ':cid' => $campaignId, ':email' => $cleanEmail]);
            }

            self::logEvent($campaignId, $cleanEmail, 'hard_bounce', [
                'reason' => $reason,
                'provider_message_id' => $providerMessageId,
                'raw' => $rawPayload
            ], $recipientId, $providerMessageId);

            return ['success' => true, 'action' => 'hard_bounced_and_suppressed', 'email' => $cleanEmail];
        }

        // Soft Bounce Handling
        self::logEvent($campaignId, $cleanEmail, 'soft_bounce', [
            'reason' => $reason,
            'provider_message_id' => $providerMessageId,
            'raw' => $rawPayload
        ], $recipientId, $providerMessageId);

        if ($recipientId > 0) {
            $db->prepare("UPDATE campaign_recipients SET bounce_type = 'soft', bounce_reason = :r WHERE recipient_id = :rid")
               ->execute([':r' => $reason ? substr($reason, 0, 255) : null, ':rid' => $recipientId]);
        } elseif ($campaignId > 0) {
            $db->prepare("UPDATE campaign_recipients SET bounce_type = 'soft', bounce_reason = :r WHERE campaign_id = :cid AND LOWER(email) = :email")
               ->execute([':r' => $reason ? substr($reason, 0, 255) : null, ':cid' => $campaignId, ':email' => $cleanEmail]);
        }

        // Count previous soft bounces
        $cntStmt = $db->prepare('SELECT COUNT(*) FROM campaign_email_events e 
                                 JOIN campaign_recipients r ON e.recipient_id = r.recipient_id 
                                 WHERE LOWER(r.email) = :email AND e.event_type = "soft_bounce"');
        $cntStmt->execute([':email' => $cleanEmail]);
        $softCount = (int)$cntStmt->fetchColumn();

        if ($softCount >= 3) {
            // 3rd soft bounce -> auto-suppress
            $suppressionModel->suppress($cleanEmail, 'soft_bounce_repeat', "Auto-suppressed after {$softCount} repeated soft bounces", $campaignId);
            return ['success' => true, 'action' => 'soft_bounce_threshold_suppressed', 'email' => $cleanEmail];
        }

        return ['success' => true, 'action' => 'soft_bounce_logged', 'email' => $cleanEmail, 'total_soft' => $softCount];
    }

    /**
     * Process an incoming spam complaint.
     */
    public static function processComplaint(
        string $email,
        ?string $feedbackType = null,
        ?int $campaignId = null,
        array $rawPayload = [],
        ?int $recipientId = null,
        ?string $providerMessageId = null
    ): array {
        $cleanEmail = strtolower(trim($email));
        if (empty($cleanEmail)) {
            return ['success' => false, 'error' => 'Missing email address'];
        }

        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "NOW()";

        $suppressionModel = new CampaignSuppression();
        $suppressionModel->suppress($cleanEmail, 'spam_complaint', 'Spam complaint via provider webhook: ' . ($feedbackType ?: 'abuse'), $campaignId);

        // Update contact status (preserve explicit unsubscribed if already set)
        $db->prepare("UPDATE campaign_contacts SET status = 'complained', updated_at = {$nowSql} WHERE LOWER(email) = :email AND status != 'unsubscribed'")
           ->execute([':email' => $cleanEmail]);

        // Update campaign counter
        if ($campaignId > 0) {
            $db->prepare("UPDATE campaigns_broadcast SET complained_count = complained_count + 1 WHERE campaign_id = :cid")
               ->execute([':cid' => $campaignId]);
        }
        if ($recipientId > 0) {
            $db->prepare("UPDATE campaign_recipients SET status = 'complained' WHERE recipient_id = :rid")
               ->execute([':rid' => $recipientId]);
        } elseif ($campaignId > 0) {
            $db->prepare("UPDATE campaign_recipients SET status = 'complained' WHERE campaign_id = :cid AND LOWER(email) = :email")
               ->execute([':cid' => $campaignId, ':email' => $cleanEmail]);
        }

        self::logEvent($campaignId, $cleanEmail, 'complaint', [
            'feedback_type' => $feedbackType,
            'provider_message_id' => $providerMessageId,
            'raw' => $rawPayload
        ], $recipientId, $providerMessageId);

        return ['success' => true, 'action' => 'complaint_suppressed', 'email' => $cleanEmail];
    }

    /**
     * Process successful delivery event.
     */
    public static function processDelivery(string $email, ?string $providerMessageId = null, ?int $campaignId = null, ?int $recipientId = null): array {
        $cleanEmail = strtolower(trim($email));
        if (empty($cleanEmail)) return ['success' => false];

        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "NOW()";

        if ($campaignId > 0) {
            $db->prepare("UPDATE campaigns_broadcast SET delivered_count = delivered_count + 1 WHERE campaign_id = :cid")
               ->execute([':cid' => $campaignId]);
        }
        if ($recipientId > 0) {
            $db->prepare("UPDATE campaign_recipients SET status = 'delivered', delivered_at = {$nowSql} WHERE recipient_id = :rid")
               ->execute([':rid' => $recipientId]);
        } elseif ($campaignId > 0) {
            $db->prepare("UPDATE campaign_recipients SET status = 'delivered', delivered_at = {$nowSql} WHERE campaign_id = :cid AND LOWER(email) = :email")
               ->execute([':cid' => $campaignId, ':email' => $cleanEmail]);
        }

        self::logEvent($campaignId, $cleanEmail, 'delivered', [
            'provider_message_id' => $providerMessageId
        ], $recipientId, $providerMessageId);

        return ['success' => true, 'action' => 'delivered', 'email' => $cleanEmail];
    }

    /**
     * Process an SES Reject event (e.g., virus/policy block by SES before transmission).
     */
    public static function processReject(string $email, ?string $reason = null, ?int $campaignId = null, array $rawPayload = []): array {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '') {
            return ['success' => false, 'error' => 'Missing email address'];
        }
        self::logEvent($campaignId, $cleanEmail, 'reject', [
            'reason' => $reason ?: 'SES Reject',
            'raw' => $rawPayload
        ]);
        if ($campaignId > 0) {
            try {
                $db = Database::getInstance()->getConnection();
                $db->prepare("UPDATE campaign_recipients SET status = 'failed', bounce_reason = :r WHERE campaign_id = :cid AND email = :email")
                   ->execute([':r' => $reason ?: 'SES Reject', ':cid' => $campaignId, ':email' => $cleanEmail]);
            } catch (Throwable $e) {}
        }
        return ['success' => true, 'action' => 'rejected_logged', 'email' => $cleanEmail];
    }

    /**
     * Process an SES DeliveryDelay event (ISP throttling / temporary deferral).
     */
    public static function processDeliveryDelay(string $email, ?string $delayType = null, ?int $campaignId = null, array $rawPayload = []): array {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '') {
            return ['success' => false, 'error' => 'Missing email address'];
        }
        self::logEvent($campaignId, $cleanEmail, 'delivery_delay', [
            'delay_type' => $delayType ?: 'TransientDelay',
            'raw' => $rawPayload
        ]);
        return ['success' => true, 'action' => 'delivery_delay_logged', 'email' => $cleanEmail];
    }

    /**
     * Process an SES Subscription / List-Management Unsubscribe event.
     */
    public static function processSubscription(string $email, ?string $source = null, ?int $campaignId = null, array $rawPayload = []): array {
        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '') {
            return ['success' => false, 'error' => 'Missing email address'];
        }
        $db = Database::getInstance()->getConnection();
        (new CampaignSuppression())->suppress($cleanEmail, 'unsubscribe', 'SES Subscription Unsubscribe: ' . ($source ?: 'SES'), $campaignId);
        $db->prepare("UPDATE campaign_contacts SET status = 'unsubscribed' WHERE email = :email")
           ->execute([':email' => $cleanEmail]);
        if ($campaignId > 0) {
            try {
                $db->prepare("UPDATE campaigns_broadcast SET unsubscribed_count = unsubscribed_count + 1 WHERE campaign_id = :cid")
                   ->execute([':cid' => $campaignId]);
            } catch (Throwable $e) {}
        }
        self::logEvent($campaignId, $cleanEmail, 'unsubscribe', ['source' => $source, 'raw' => $rawPayload]);
        return ['success' => true, 'action' => 'subscription_unsubscribed', 'email' => $cleanEmail];
    }

    private static function logEvent(?int $campId, string $email, string $eventType, array $payload, ?int $recipientId = null, ?string $providerMessageId = null): void {
        try {
            $db = Database::getInstance()->getConnection();
            $recip = null;
            if ($recipientId > 0) {
                $rStmt = $db->prepare('SELECT recipient_id, contact_id, campaign_id FROM campaign_recipients WHERE recipient_id = :rid LIMIT 1');
                $rStmt->execute([':rid' => $recipientId]);
                $recip = $rStmt->fetch(PDO::FETCH_OBJ) ?: null;
            }
            if (!$recip && $campId > 0) {
                $rStmt = $db->prepare('SELECT recipient_id, contact_id, campaign_id FROM campaign_recipients WHERE LOWER(email) = :email AND campaign_id = :cid ORDER BY recipient_id DESC LIMIT 1');
                $rStmt->execute([':email' => $email, ':cid' => $campId]);
                $recip = $rStmt->fetch(PDO::FETCH_OBJ) ?: null;
            }
            if (!$recip) {
                $rStmt = $db->prepare('SELECT recipient_id, contact_id, campaign_id FROM campaign_recipients WHERE LOWER(email) = :email ORDER BY recipient_id DESC LIMIT 1');
                $rStmt->execute([':email' => $email]);
                $recip = $rStmt->fetch(PDO::FETCH_OBJ) ?: null;
            }

            $resolvedCid = $campId ?: ($recip && !empty($recip->campaign_id) ? (int)$recip->campaign_id : null);
            $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

            try {
                $stmt = $db->prepare('INSERT INTO campaign_email_events (campaign_id, recipient_id, contact_id, event_type, provider_message_id, payload_json) 
                                      VALUES (:cid, :rid, :cntid, :type, :pmid, :payload)');
                $stmt->execute([
                    ':cid' => $resolvedCid,
                    ':rid' => $recip ? (int)$recip->recipient_id : ($recipientId ?: null),
                    ':cntid' => $recip ? (int)$recip->contact_id : null,
                    ':type' => $eventType,
                    ':pmid' => $providerMessageId ?: null,
                    ':payload' => $encodedPayload
                ]);
            } catch (Throwable $colErr) {
                // Fallback for minimal test schemas without provider_message_id column
                $stmt = $db->prepare('INSERT INTO campaign_email_events (campaign_id, recipient_id, contact_id, event_type, payload_json) 
                                      VALUES (:cid, :rid, :cntid, :type, :payload)');
                $stmt->execute([
                    ':cid' => $resolvedCid,
                    ':rid' => $recip ? (int)$recip->recipient_id : ($recipientId ?: null),
                    ':cntid' => $recip ? (int)$recip->contact_id : null,
                    ':type' => $eventType,
                    ':payload' => $encodedPayload
                ]);
            }
        } catch (Throwable $e) {
            error_log('[WebhookProcessorService::logEvent] Failed logging event: ' . $e->getMessage());
        }
    }

    /**
     * Mailgun Webhook Signature Verifier.
     */
    public static function verifyMailgunSignature(string $token, string $timestamp, string $signature): bool {
        $key = $_ENV['MAILGUN_WEBHOOK_KEY'] ?? ($_ENV['MAILGUN_API_KEY'] ?? '');
        if (empty($key)) return true; // dev fallback if not configured
        if (abs(time() - (int)$timestamp) > 900) return false; // 15-minute tolerance
        $expected = hash_hmac('sha256', $timestamp . $token, $key);
        return hash_equals($expected, $signature);
    }
}

