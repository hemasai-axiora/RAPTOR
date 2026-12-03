<?php
/**
 * Raptor CRM - Global Marketing Email Sending Scheduler & Rate Engine
 * 
 * Enforces a strict, database-backed 120-second (2-minute) dispatch interval
 * globally across all marketing campaigns, workers, and processes.
 * 
 * Features:
 * - Persistent across application and server restarts via `campaign_global_dispatch_state`
 * - Staggered queue slot calculation when multiple campaigns are queued
 * - Concurrency protection preventing multiple workers from sending simultaneously
 * - Accurate time-to-next-dispatch calculations in UTC with local conversion
 * - Comprehensive monitoring telemetry
 */

declare(strict_types=1);

class MarketingSchedulerService {

    public const GLOBAL_INTERVAL_SECONDS = 120;

    /**
     * Get the active database connection.
     */
    private static function getDb(?PDO $pdo = null): PDO {
        return $pdo ?: Database::getInstance()->getConnection();
    }

    /**
     * Retrieve the UTC timestamp of the last dispatched marketing email.
     */
    public static function getLastDispatchedAt(?PDO $pdo = null): ?string {
        $db = self::getDb($pdo);
        try {
            $stmt = $db->query("SELECT last_dispatched_at FROM campaign_global_dispatch_state WHERE state_id = 1");
            $val = $stmt ? $stmt->fetchColumn() : null;
            if ($val) {
                return (string)$val;
            }
        } catch (Throwable $e) {}

        // Fallback: check most recent dispatched queue item
        try {
            $stmt = $db->query("SELECT MAX(dispatched_at) FROM campaign_email_queue WHERE status = 'sent'");
            $val = $stmt ? $stmt->fetchColumn() : null;
            if ($val) {
                return (string)$val;
            }
        } catch (Throwable $e) {}

        // Fallback: check settings table
        try {
            $stmt = $db->query("SELECT setting_value FROM settings WHERE setting_key = 'mail.marketing.last_dispatched_at'");
            $val = $stmt ? $stmt->fetchColumn() : null;
            if ($val) {
                return (string)$val;
            }
        } catch (Throwable $e) {}

        return null;
    }

    /**
     * Returns the remaining seconds until the next marketing email can be dispatched globally.
     * Returns 0 if 120 seconds have elapsed or no email has been sent yet.
     */
    public static function getSecondsUntilNextDispatch(?PDO $pdo = null): int {
        $lastSent = self::getLastDispatchedAt($pdo);
        if (!$lastSent) {
            return 0; // First email can send immediately
        }

        $lastTimestamp = strtotime($lastSent . ' UTC');
        if ($lastTimestamp === false) {
            $lastTimestamp = strtotime($lastSent);
        }

        $now = time();
        $elapsed = $now - $lastTimestamp;

        if ($elapsed >= self::GLOBAL_INTERVAL_SECONDS) {
            return 0;
        }

        return max(0, self::GLOBAL_INTERVAL_SECONDS - $elapsed);
    }

    /**
     * Determine if a marketing email is permitted to be dispatched right now.
     */
    public static function canDispatchNow(?PDO $pdo = null): bool {
        return self::getSecondsUntilNextDispatch($pdo) === 0;
    }

    /**
     * Atomically record that a marketing email was dispatched globally.
     */
    public static function recordGlobalDispatch(
        int $campaignId, 
        int $recipientId, 
        string $email, 
        ?string $providerResponse = null, 
        ?PDO $pdo = null
    ): void {
        $db = self::getDb($pdo);
        $nowUtc = gmdate('Y-m-d H:i:s');

        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $db->prepare("
                    INSERT INTO campaign_global_dispatch_state 
                        (state_id, last_dispatched_at, last_campaign_id, last_recipient_id, last_recipient_email, consecutive_sent_count, is_locked, locked_by, locked_at)
                    VALUES 
                        (1, :now_ts, :cid, :rid, :email, 1, 0, NULL, NULL)
                    ON CONFLICT(state_id) DO UPDATE SET 
                        last_dispatched_at = :now_ts2,
                        last_campaign_id = :cid2,
                        last_recipient_id = :rid2,
                        last_recipient_email = :email2,
                        consecutive_sent_count = consecutive_sent_count + 1,
                        is_locked = 0,
                        locked_by = NULL,
                        locked_at = NULL
                ");
                $stmt->execute([
                    ':now_ts' => $nowUtc,
                    ':cid' => $campaignId,
                    ':rid' => $recipientId,
                    ':email' => $email,
                    ':now_ts2' => $nowUtc,
                    ':cid2' => $campaignId,
                    ':rid2' => $recipientId,
                    ':email2' => $email
                ]);
            } else {
                $stmt = $db->prepare("
                    INSERT INTO campaign_global_dispatch_state 
                        (state_id, last_dispatched_at, last_campaign_id, last_recipient_id, last_recipient_email, consecutive_sent_count, is_locked, locked_by, locked_at)
                    VALUES 
                        (1, :now_ts, :cid, :rid, :email, 1, 0, NULL, NULL)
                    ON DUPLICATE KEY UPDATE 
                        last_dispatched_at = VALUES(last_dispatched_at),
                        last_campaign_id = VALUES(last_campaign_id),
                        last_recipient_id = VALUES(last_recipient_id),
                        last_recipient_email = VALUES(last_recipient_email),
                        consecutive_sent_count = consecutive_sent_count + 1,
                        is_locked = 0,
                        locked_by = NULL,
                        locked_at = NULL
                ");
                $stmt->execute([
                    ':now_ts' => $nowUtc,
                    ':cid' => $campaignId,
                    ':rid' => $recipientId,
                    ':email' => $email
                ]);
            }
        } catch (Throwable $e) {}

        // Record in settings table as secondary persistence fallback
        try {
            $stmtSettings = $db->prepare("
                INSERT INTO settings (setting_key, setting_value) 
                VALUES ('mail.marketing.last_dispatched_at', :val)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ");
            $stmtSettings->execute([':val' => $nowUtc]);
        } catch (Throwable $e) {
            try {
                $db->prepare("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('mail.marketing.last_dispatched_at', :val)")
                   ->execute([':val' => $nowUtc]);
            } catch (Throwable $e2) {}
        }
    }

    /**
     * Calculate the next available global dispatch timestamp for a newly queued campaign.
     * If other campaigns already have pending emails, slots will be scheduled after them.
     * 
     * @param int|null $excludeCampaignId Ignore pending items from this campaign (useful when re-launching)
     * @return int Unix epoch timestamp
     */
    public static function calculateNextAvailableSlot(?int $excludeCampaignId = null, ?PDO $pdo = null): int {
        $db = self::getDb($pdo);
        $now = time();

        // 1. Check when the last email was dispatched
        $lastSent = self::getLastDispatchedAt($db);
        $earliestSlot = $now;
        if ($lastSent) {
            $lastTime = strtotime($lastSent . ' UTC');
            if ($lastTime === false) {
                $lastTime = strtotime($lastSent);
            }
            if ($lastTime && ($now - $lastTime) < self::GLOBAL_INTERVAL_SECONDS) {
                $earliestSlot = $lastTime + self::GLOBAL_INTERVAL_SECONDS;
            }
        }

        // 2. Check maximum scheduled_at among currently pending queue items across active campaigns
        try {
            $sql = "SELECT MAX(q.scheduled_at) FROM campaign_email_queue q
                    JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                    WHERE q.status = 'pending' AND c.status NOT IN ('paused', 'cancelled', 'failed', 'completed')";
            if ($excludeCampaignId !== null && $excludeCampaignId > 0) {
                $sql .= " AND q.campaign_id != " . (int)$excludeCampaignId;
            }
            $stmt = $db->query($sql);
            $maxPending = $stmt ? $stmt->fetchColumn() : null;
            if ($maxPending) {
                $maxPendingTime = strtotime($maxPending . ' UTC');
                if ($maxPendingTime === false) {
                    $maxPendingTime = strtotime($maxPending);
                }
                if ($maxPendingTime && $maxPendingTime >= $earliestSlot) {
                    $earliestSlot = $maxPendingTime + self::GLOBAL_INTERVAL_SECONDS;
                }
            }
        } catch (Throwable $e) {}

        return max($now, $earliestSlot);
    }

    /**
     * Concurrency Lock: Try to acquire exclusive global dispatch lock for this worker.
     */
    public static function acquireLock(string $workerId, ?PDO $pdo = null): bool {
        $db = self::getDb($pdo);
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
        $staleThreshold = ($driver === 'sqlite') ? "datetime('now', '-2 minutes')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)";

        try {
            // Auto-recover stale locks
            $db->exec("UPDATE campaign_global_dispatch_state 
                       SET is_locked = 0, locked_by = NULL, locked_at = NULL 
                       WHERE is_locked = 1 AND locked_at < {$staleThreshold}");

            $stmt = $db->prepare("UPDATE campaign_global_dispatch_state 
                                  SET is_locked = 1, locked_by = :worker, locked_at = {$nowSql} 
                                  WHERE state_id = 1 AND is_locked = 0");
            $stmt->execute([':worker' => $workerId]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            return true; // Fallback permit
        }
    }

    /**
     * Release exclusive global dispatch lock.
     */
    public static function releaseLock(string $workerId, ?PDO $pdo = null): void {
        $db = self::getDb($pdo);
        try {
            $stmt = $db->prepare("UPDATE campaign_global_dispatch_state 
                                  SET is_locked = 0, locked_by = NULL, locked_at = NULL 
                                  WHERE state_id = 1 AND locked_by = :worker");
            $stmt->execute([':worker' => $workerId]);
        } catch (Throwable $e) {}
    }

    /**
     * Gather comprehensive telemetry for the Admin Marketing Email Monitoring Dashboard.
     */
    public static function getGlobalMonitoringData(?int $campaignId = null, ?PDO $pdo = null): array {
        $db = self::getDb($pdo);

        // Global metrics across all campaigns or specific campaign
        $whereQueue = "1=1";
        $whereCamp = "1=1";
        if ($campaignId !== null && $campaignId > 0) {
            $whereQueue = "campaign_id = " . (int)$campaignId;
            $whereCamp = "campaign_id = " . (int)$campaignId;
        }

        $totalRecipients = 0;
        $totalSent = 0;
        $totalDelivered = 0;
        $totalBounced = 0;
        $totalFailed = 0;
        $totalPending = 0;

        try {
            $stmt = $db->query("
                SELECT 
                    COALESCE(SUM(total_recipients), 0) as total_recipients,
                    COALESCE(SUM(sent_count), 0) as sent_count,
                    COALESCE(SUM(delivered_count), 0) as delivered_count,
                    COALESCE(SUM(bounced_count), 0) as bounced_count
                FROM campaigns_broadcast 
                WHERE {$whereCamp}
            ");
            $campRow = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            if ($campRow) {
                $totalRecipients = (int)$campRow['total_recipients'];
                $totalSent = (int)$campRow['sent_count'];
                $totalDelivered = (int)$campRow['delivered_count'];
                $totalBounced = (int)$campRow['bounced_count'];
            }
            if (class_exists('CampaignBroadcast') && method_exists('CampaignBroadcast', 'getReconciledTotals')) {
                $reconciled = CampaignBroadcast::getReconciledTotals($db, ($campaignId !== null && $campaignId > 0) ? (int)$campaignId : null);
                $totalSent = (int)($reconciled['sent'] ?? $totalSent);
                $totalDelivered = (int)($reconciled['delivered'] ?? $totalDelivered);
                $totalBounced = (int)($reconciled['bounced'] ?? $totalBounced);
            }
        } catch (Throwable $e) {}

        try {
            $stmt = $db->query("
                SELECT 
                    SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_count
                FROM campaign_email_queue 
                WHERE {$whereQueue}
            ");
            $queueRow = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            if ($queueRow) {
                $totalPending = (int)($queueRow['pending_count'] ?? 0);
                $totalFailed = (int)($queueRow['failed_count'] ?? 0);
            }
        } catch (Throwable $e) {}

        // Completion percentage
        $completionPct = ($totalRecipients > 0) 
            ? min(100.0, round((($totalSent + $totalFailed) / $totalRecipients) * 100, 1))
            : ($totalSent > 0 ? 100.0 : 0.0);

        // Last email sent time
        $lastSentUtc = self::getLastDispatchedAt($db);

        // Next scheduled email
        $nextScheduledUtc = null;
        try {
            $stmt = $db->query("SELECT MIN(scheduled_at) FROM campaign_email_queue WHERE status = 'pending'");
            $nextScheduledUtc = $stmt ? $stmt->fetchColumn() : null;
        } catch (Throwable $e) {}

        $secondsUntilNext = self::getSecondsUntilNextDispatch($db);

        // Scheduler Sending Status
        $sendingStatus = 'idle';
        if ($totalPending > 0) {
            if ($secondsUntilNext > 0) {
                $sendingStatus = 'pacing'; // Actively enforcing 120s pause
            } else {
                $sendingStatus = 'dispatching'; // Ready or dispatching now
            }
        }

        // Recent dispatch log entries (latest 10)
        $recentLogs = [];
        try {
            $sql = "
                SELECT 
                    q.queue_id,
                    q.campaign_id,
                    q.recipient_id,
                    r.email as recipient_email,
                    c.name as campaign_name,
                    q.status,
                    q.attempts,
                    q.scheduled_at,
                    COALESCE(q.dispatched_at, q.locked_at) as dispatch_timestamp,
                    q.provider_response,
                    q.last_error
                FROM campaign_email_queue q
                JOIN campaign_recipients r ON q.recipient_id = r.recipient_id
                JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                ORDER BY q.queue_id DESC
                LIMIT 10
            ";
            $recentLogs = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}

        $domainTelemetry = self::getDomainPacingTelemetry($db);

        $activeCampaignsSummary = [];
        try {
            $actRows = $db->query("
                SELECT c.campaign_id, c.name, c.from_email, c.campaign_category, c.send_interval_seconds,
                       COUNT(q.queue_id) as pending_count,
                       MIN(q.scheduled_at) as next_scheduled_utc,
                       COALESCE(NULLIF(MIN(q.assigned_from_email), ''), c.from_email) as active_sender_email
                FROM campaigns_broadcast c
                LEFT JOIN campaign_email_queue q ON q.campaign_id = c.campaign_id AND q.status = 'pending'
                WHERE c.status IN ('sending', 'queued')
                GROUP BY c.campaign_id, c.name, c.from_email, c.campaign_category, c.send_interval_seconds
                ORDER BY c.campaign_id DESC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $now = time();
            foreach ($actRows as $ar) {
                $pending = (int)($ar['pending_count'] ?? 0);
                $senderEmail = strtolower(trim((string)($ar['active_sender_email'] ?? $ar['from_email'] ?? '')));
                $dom = self::normalizeDomain($senderEmail);
                $cat = trim((string)($ar['campaign_category'] ?? 'cold_outreach')) ?: 'cold_outreach';
                $spacing = (int)($ar['send_interval_seconds'] ?? self::GLOBAL_INTERVAL_SECONDS);
                $senderRem = ($senderEmail !== '' || $dom !== '')
                    ? self::getSecondsUntilNextSenderDispatch($senderEmail, $dom, $spacing, $db, $cat)
                    : $secondsUntilNext;
                $schedWait = 0;
                if (!empty($ar['next_scheduled_utc'])) {
                    $ts = strtotime((string)$ar['next_scheduled_utc'] . ' UTC') ?: strtotime((string)$ar['next_scheduled_utc']);
                    if ($ts && $ts > $now) {
                        $schedWait = $ts - $now;
                    }
                }
                $activeCampaignsSummary[] = [
                    'campaign_id' => (int)$ar['campaign_id'],
                    'name' => (string)$ar['name'],
                    'sender_email' => $senderEmail,
                    'pending_count' => $pending,
                    'remaining_seconds' => ($pending > 0) ? max($senderRem, $schedWait) : $senderRem,
                ];
            }
        } catch (Throwable $e) {}

        return [
            'total_recipients'        => $totalRecipients,
            'emails_sent'             => $totalSent,
            'emails_pending'          => $totalPending,
            'emails_delivered'        => $totalDelivered,
            'emails_bounced'          => $totalBounced,
            'emails_failed'           => $totalFailed,
            'completion_percentage'   => $completionPct,
            'last_sent_utc'           => $lastSentUtc,
            'next_scheduled_utc'      => $nextScheduledUtc,
            'seconds_until_next'      => $secondsUntilNext,
            'sending_status'          => $sendingStatus,
            'interval_seconds'        => self::GLOBAL_INTERVAL_SECONDS,
            'recent_logs'             => $recentLogs,
            'domain_telemetry'        => $domainTelemetry,
            'active_domain_count'     => count($domainTelemetry),
            'active_campaigns'        => $activeCampaignsSummary
        ];
    }

    // =========================================================================
    // PER-DOMAIN PARALLEL PACING & ATOMIC DOMAIN DISPATCH LOCKS
    // =========================================================================

    public static function normalizeDomain(string $domain): string {
        $d = strtolower(trim($domain));
        if (str_contains($d, '@')) {
            $d = strtolower(trim((string)substr(strrchr($d, '@') ?: '', 1)));
        }
        return $d;
    }

    public static function getLastDomainDispatchedAt(string $domain, ?PDO $pdo = null): ?string {
        $cleanDomain = self::normalizeDomain($domain);
        if ($cleanDomain === '') {
            return null;
        }
        $db = self::getDb($pdo);

        try {
            $stmt = $db->prepare("SELECT last_dispatched_at FROM campaign_domain_dispatch_state WHERE domain_name = :dom LIMIT 1");
            $stmt->execute([':dom' => $cleanDomain]);
            $val = $stmt->fetchColumn();
            if ($val) {
                return (string)$val;
            }
        } catch (Throwable $e) {}

        try {
            $stmt = $db->prepare("SELECT MAX(dispatched_at) FROM campaign_email_queue WHERE status = 'sent' AND LOWER(assigned_domain) = :dom");
            $stmt->execute([':dom' => $cleanDomain]);
            $val = $stmt->fetchColumn();
            if ($val) {
                return (string)$val;
            }
        } catch (Throwable $e) {}

        return null;
    }

    /**
     * Resolve effective per-domain interval seconds based on campaign category policy:
     * - transactional   : 0s (immediate via dedicated transactional queue)
     * - marketing_optin : configurable down to SES quota per_domain_min_interval_optin (default 15s)
     * - cold_outreach   : conservative human cadence >= per_domain_min_interval_outreach (default 120s)
     */
    public static function getEffectiveCategoryInterval(string $category, int $requestedSeconds = self::GLOBAL_INTERVAL_SECONDS, ?PDO $pdo = null): int {
        if ($category === 'transactional') {
            return 0;
        }

        $optinMin = 15;
        $outreachMin = self::GLOBAL_INTERVAL_SECONDS;
        try {
            $db = self::getDb($pdo);
            $qRow = $db->query("SELECT per_domain_min_interval_optin, per_domain_min_interval_outreach FROM ses_account_quotas WHERE quota_id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($qRow) {
                $optinMin = max(5, (int)($qRow['per_domain_min_interval_optin'] ?? 15));
                $outreachMin = max(60, (int)($qRow['per_domain_min_interval_outreach'] ?? 120));
            }
        } catch (Throwable $e) {}

        if ($category === 'marketing_optin') {
            return max($optinMin, $requestedSeconds > 0 ? $requestedSeconds : $optinMin);
        }
        return max($outreachMin, $requestedSeconds > 0 ? $requestedSeconds : $outreachMin);
    }

    public static function getSecondsUntilNextDomainDispatch(
        string $domain,
        int $intervalSeconds = self::GLOBAL_INTERVAL_SECONDS,
        ?PDO $pdo = null,
        string $category = 'cold_outreach'
    ): int {
        $interval = self::getEffectiveCategoryInterval($category, $intervalSeconds, $pdo);
        if ($interval <= 0) {
            return 0;
        }
        $lastSent = self::getLastDomainDispatchedAt($domain, $pdo);
        if (!$lastSent) {
            return 0;
        }

        $lastTimestamp = strtotime($lastSent . ' UTC');
        if ($lastTimestamp === false) {
            $lastTimestamp = strtotime($lastSent);
        }

        $elapsed = time() - (int)$lastTimestamp;
        if ($elapsed >= $interval) {
            return 0;
        }
        return max(0, $interval - $elapsed);
    }

    public static function canDispatchDomainNow(string $domain, int $intervalSeconds = self::GLOBAL_INTERVAL_SECONDS, ?PDO $pdo = null, string $category = 'cold_outreach'): bool {
        return self::getSecondsUntilNextDomainDispatch($domain, $intervalSeconds, $pdo, $category) === 0;
    }

    public static function acquireDomainLock(string $domain, string $workerId, ?PDO $pdo = null): bool {
        $cleanDomain = self::normalizeDomain($domain);
        if ($cleanDomain === '') {
            return false;
        }
        $db = self::getDb($pdo);
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
        $staleThreshold = ($driver === 'sqlite') ? "datetime('now', '-2 minutes')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)";

        try {
            if ($driver === 'sqlite') {
                $db->prepare("INSERT OR IGNORE INTO campaign_domain_dispatch_state (domain_name, is_locked) VALUES (:dom, 0)")
                   ->execute([':dom' => $cleanDomain]);
            } else {
                $db->prepare("INSERT INTO campaign_domain_dispatch_state (domain_name, is_locked) VALUES (:dom, 0) ON DUPLICATE KEY UPDATE domain_name = domain_name")
                   ->execute([':dom' => $cleanDomain]);
            }

            $db->exec("UPDATE campaign_domain_dispatch_state SET is_locked = 0, locked_by = NULL, locked_at = NULL WHERE is_locked = 1 AND locked_at < {$staleThreshold}");

            $stmt = $db->prepare("UPDATE campaign_domain_dispatch_state
                                  SET is_locked = 1, locked_by = :worker, locked_at = {$nowSql}
                                  WHERE domain_name = :dom AND is_locked = 0");
            $stmt->execute([':worker' => $workerId, ':dom' => $cleanDomain]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            return true;
        }
    }

    public static function releaseDomainLock(string $domain, string $workerId, ?PDO $pdo = null): void {
        $cleanDomain = self::normalizeDomain($domain);
        if ($cleanDomain === '') {
            return;
        }
        $db = self::getDb($pdo);
        try {
            $stmt = $db->prepare("UPDATE campaign_domain_dispatch_state
                                  SET is_locked = 0, locked_by = NULL, locked_at = NULL
                                  WHERE domain_name = :dom AND locked_by = :worker");
            $stmt->execute([':dom' => $cleanDomain, ':worker' => $workerId]);
        } catch (Throwable $e) {}
    }

    public static function recordDomainDispatch(
        string $domain,
        int $campaignId,
        int $recipientId,
        string $email,
        ?string $providerResponse = null,
        ?PDO $pdo = null
    ): void {
        $cleanDomain = self::normalizeDomain($domain);
        if ($cleanDomain === '') {
            return;
        }
        $db = self::getDb($pdo);
        $nowUtc = gmdate('Y-m-d H:i:s');
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        try {
            if ($driver === 'sqlite') {
                $stmt = $db->prepare("
                    INSERT INTO campaign_domain_dispatch_state
                        (domain_name, last_dispatched_at, last_campaign_id, last_recipient_id, last_recipient_email, consecutive_sent_count, is_locked, locked_by, locked_at)
                    VALUES
                        (:dom, :now_ts, :cid, :rid, :email, 1, 0, NULL, NULL)
                    ON CONFLICT(domain_name) DO UPDATE SET
                        last_dispatched_at = :now_ts2,
                        last_campaign_id = :cid2,
                        last_recipient_id = :rid2,
                        last_recipient_email = :email2,
                        consecutive_sent_count = consecutive_sent_count + 1,
                        is_locked = 0,
                        locked_by = NULL,
                        locked_at = NULL
                ");
                $stmt->execute([
                    ':dom' => $cleanDomain, ':now_ts' => $nowUtc, ':cid' => $campaignId, ':rid' => $recipientId, ':email' => $email,
                    ':now_ts2' => $nowUtc, ':cid2' => $campaignId, ':rid2' => $recipientId, ':email2' => $email
                ]);
            } else {
                $stmt = $db->prepare("
                    INSERT INTO campaign_domain_dispatch_state
                        (domain_name, last_dispatched_at, last_campaign_id, last_recipient_id, last_recipient_email, consecutive_sent_count, is_locked, locked_by, locked_at)
                    VALUES
                        (:dom, :now_ts, :cid, :rid, :email, 1, 0, NULL, NULL)
                    ON DUPLICATE KEY UPDATE
                        last_dispatched_at = VALUES(last_dispatched_at),
                        last_campaign_id = VALUES(last_campaign_id),
                        last_recipient_id = VALUES(last_recipient_id),
                        last_recipient_email = VALUES(last_recipient_email),
                        consecutive_sent_count = consecutive_sent_count + 1,
                        is_locked = 0,
                        locked_by = NULL,
                        locked_at = NULL
                ");
                $stmt->execute([
                    ':dom' => $cleanDomain, ':now_ts' => $nowUtc, ':cid' => $campaignId, ':rid' => $recipientId, ':email' => $email
                ]);
            }
        } catch (Throwable $e) {}
    }

    public static function calculateNextAvailableSlotForDomain(
        string $domain,
        ?int $excludeCampaignId = null,
        int $intervalSeconds = self::GLOBAL_INTERVAL_SECONDS,
        ?PDO $pdo = null,
        string $category = 'cold_outreach'
    ): int {
        $cleanDomain = self::normalizeDomain($domain);
        $interval = self::getEffectiveCategoryInterval($category, $intervalSeconds, $pdo);
        $db = self::getDb($pdo);
        $now = time();
        $earliestSlot = $now;

        $lastSent = self::getLastDomainDispatchedAt($cleanDomain, $db);
        if ($lastSent) {
            $lastTime = strtotime($lastSent . ' UTC') ?: strtotime($lastSent);
            if ($lastTime && ($now - $lastTime) < $interval) {
                $earliestSlot = $lastTime + $interval;
            }
        }

        try {
            $sql = "SELECT MAX(q.scheduled_at) FROM campaign_email_queue q
                    JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                    WHERE q.status = 'pending'
                      AND c.status NOT IN ('paused', 'cancelled', 'failed', 'completed')
                      AND LOWER(COALESCE(NULLIF(q.assigned_domain, ''), SUBSTR(c.from_email, INSTR(c.from_email, '@') + 1))) = :dom";
            if ($excludeCampaignId !== null && $excludeCampaignId > 0) {
                $sql .= " AND q.campaign_id != " . (int)$excludeCampaignId;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute([':dom' => $cleanDomain]);
            $maxPending = $stmt->fetchColumn();
            if ($maxPending) {
                $maxPendingTime = strtotime($maxPending . ' UTC') ?: strtotime($maxPending);
                if ($maxPendingTime && $maxPendingTime >= $earliestSlot) {
                    $earliestSlot = $maxPendingTime + $interval;
                }
            }
        } catch (Throwable $e) {}

        return max($now, $earliestSlot);
    }

    public static function getDomainPacingTelemetry(?PDO $pdo = null): array {
        $db = self::getDb($pdo);
        $domains = [];

        try {
            $rows = $db->query("SELECT domain_name, last_dispatched_at, consecutive_sent_count FROM campaign_domain_dispatch_state ORDER BY domain_name ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $dom = self::normalizeDomain((string)$r['domain_name']);
                if ($dom === '') continue;
                $warmup = class_exists('WarmupScheduleService') ? WarmupScheduleService::getDailyStatus($dom) : ['stage' => 1, 'daily_cap' => 50, 'sent_today' => 0, 'remaining_today' => 50];
                $domains[$dom] = [
                    'domain_name'        => $dom,
                    'last_sent_utc'      => $r['last_dispatched_at'],
                    'seconds_until_next' => self::getSecondsUntilNextDomainDispatch($dom, self::GLOBAL_INTERVAL_SECONDS, $db),
                    'warmup_stage'       => $warmup['stage'],
                    'daily_cap'          => $warmup['daily_cap'],
                    'sent_today'         => $warmup['sent_today'],
                    'remaining_today'    => $warmup['remaining_today']
                ];
            }
        } catch (Throwable $e) {}

        try {
            $poolRows = $db->query("SELECT DISTINCT domain_name FROM campaign_sender_pool WHERE is_active = 1 ORDER BY domain_name ASC")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($poolRows as $pDom) {
                $dom = self::normalizeDomain((string)$pDom);
                if ($dom === '' || isset($domains[$dom])) continue;
                $warmup = class_exists('WarmupScheduleService') ? WarmupScheduleService::getDailyStatus($dom) : ['stage' => 1, 'daily_cap' => 50, 'sent_today' => 0, 'remaining_today' => 50];
                $domains[$dom] = [
                    'domain_name'        => $dom,
                    'last_sent_utc'      => self::getLastDomainDispatchedAt($dom, $db),
                    'seconds_until_next' => self::getSecondsUntilNextDomainDispatch($dom, self::GLOBAL_INTERVAL_SECONDS, $db),
                    'warmup_stage'       => $warmup['stage'],
                    'daily_cap'          => $warmup['daily_cap'],
                    'sent_today'         => $warmup['sent_today'],
                    'remaining_today'    => $warmup['remaining_today']
                ];
            }
        } catch (Throwable $e) {}

        return array_values($domains);
    }

    public static function hasSenderDispatchStateTable(?PDO $pdo = null): bool {
        try {
            $db = self::getDb($pdo);
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                return (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='campaign_sender_dispatch_state'")->fetchColumn();
            }
            return (bool)$db->query("SHOW TABLES LIKE 'campaign_sender_dispatch_state'")->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function getLastSenderDispatchedAt(string $senderEmail, ?PDO $pdo = null): ?string {
        $cleanSender = strtolower(trim($senderEmail));
        if ($cleanSender === '') {
            return null;
        }
        $db = self::getDb($pdo);
        if (self::hasSenderDispatchStateTable($db)) {
            try {
                $stmt = $db->prepare("SELECT last_dispatched_at FROM campaign_sender_dispatch_state WHERE LOWER(sender_email) = :email LIMIT 1");
                $stmt->execute([':email' => $cleanSender]);
                $val = $stmt->fetchColumn();
                if ($val) {
                    return (string)$val;
                }
                return null;
            } catch (Throwable $e) {}
        }

        try {
            $stmt = $db->prepare("SELECT MAX(q.dispatched_at) FROM campaign_email_queue q
                                  JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                                  WHERE q.status = 'sent'
                                    AND LOWER(COALESCE(NULLIF(q.assigned_from_email, ''), c.from_email)) = :email");
            $stmt->execute([':email' => $cleanSender]);
            $val = $stmt->fetchColumn();
            if ($val) {
                return (string)$val;
            }
        } catch (Throwable $e) {}

        return null;
    }

    public static function getSecondsUntilNextSenderDispatch(
        string $senderEmail,
        string $domain = '',
        int $intervalSeconds = self::GLOBAL_INTERVAL_SECONDS,
        ?PDO $pdo = null,
        string $category = 'cold_outreach'
    ): int {
        $interval = self::getEffectiveCategoryInterval($category, $intervalSeconds, $pdo);
        if ($interval <= 0) {
            return 0;
        }
        $db = self::getDb($pdo);
        if (!self::hasSenderDispatchStateTable($db)) {
            $cleanDom = self::normalizeDomain($domain ?: (string)substr(strrchr($senderEmail, '@') ?: '', 1));
            return self::getSecondsUntilNextDomainDispatch($cleanDom, $intervalSeconds, $db, $category);
        }

        $lastSent = self::getLastSenderDispatchedAt($senderEmail, $db);
        if (!$lastSent) {
            return 0;
        }
        $lastTimestamp = strtotime($lastSent . ' UTC');
        if ($lastTimestamp === false) {
            $lastTimestamp = strtotime($lastSent);
        }
        $elapsed = time() - (int)$lastTimestamp;
        return ($elapsed >= $interval) ? 0 : max(0, $interval - $elapsed);
    }

    public static function acquireSenderLock(string $senderEmail, string $domain, string $workerId, ?PDO $pdo = null): bool {
        $cleanSender = strtolower(trim($senderEmail));
        $cleanDom = self::normalizeDomain($domain ?: (string)substr(strrchr($cleanSender, '@') ?: '', 1));
        $db = self::getDb($pdo);

        if ($cleanSender === '' || !self::hasSenderDispatchStateTable($db)) {
            return self::acquireDomainLock($cleanDom, $workerId, $db);
        }

        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
        $staleThreshold = ($driver === 'sqlite') ? "datetime('now', '-2 minutes')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)";

        try {
            if ($driver === 'sqlite') {
                $db->prepare("INSERT OR IGNORE INTO campaign_sender_dispatch_state (sender_email, domain_name, is_locked) VALUES (:email, :dom, 0)")
                   ->execute([':email' => $cleanSender, ':dom' => $cleanDom]);
            } else {
                $db->prepare("INSERT INTO campaign_sender_dispatch_state (sender_email, domain_name, is_locked) VALUES (:email, :dom, 0) ON DUPLICATE KEY UPDATE domain_name = VALUES(domain_name)")
                   ->execute([':email' => $cleanSender, ':dom' => $cleanDom]);
            }

            $db->exec("UPDATE campaign_sender_dispatch_state SET is_locked = 0, locked_by = NULL, locked_at = NULL WHERE is_locked = 1 AND locked_at < {$staleThreshold}");

            $stmt = $db->prepare("UPDATE campaign_sender_dispatch_state
                                  SET is_locked = 1, locked_by = :worker, locked_at = {$nowSql}
                                  WHERE LOWER(sender_email) = :email AND is_locked = 0");
            $stmt->execute([':worker' => $workerId, ':email' => $cleanSender]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            return true;
        }
    }

    public static function releaseSenderLock(string $senderEmail, string $domain, string $workerId, ?PDO $pdo = null): void {
        $cleanSender = strtolower(trim($senderEmail));
        $cleanDom = self::normalizeDomain($domain ?: (string)substr(strrchr($cleanSender, '@') ?: '', 1));
        $db = self::getDb($pdo);
        if ($cleanSender === '' || !self::hasSenderDispatchStateTable($db)) {
            self::releaseDomainLock($cleanDom, $workerId, $db);
            return;
        }
        try {
            $db->prepare("UPDATE campaign_sender_dispatch_state SET is_locked = 0, locked_by = NULL, locked_at = NULL WHERE LOWER(sender_email) = :email AND locked_by = :worker")
               ->execute([':email' => $cleanSender, ':worker' => $workerId]);
        } catch (Throwable $e) {}
    }

    public static function recordSenderDispatch(
        string $senderEmail,
        string $domain,
        int $campaignId,
        int $recipientId,
        string $email,
        ?string $providerResponse = null,
        ?PDO $pdo = null
    ): void {
        $cleanSender = strtolower(trim($senderEmail));
        $cleanDom = self::normalizeDomain($domain ?: (string)substr(strrchr($cleanSender, '@') ?: '', 1));
        $db = self::getDb($pdo);

        if ($cleanDom !== '') {
            self::recordDomainDispatch($cleanDom, $campaignId, $recipientId, $email, $providerResponse, $db);
        }
        if ($cleanSender === '' || !self::hasSenderDispatchStateTable($db)) {
            return;
        }

        $nowUtc = gmdate('Y-m-d H:i:s');
        $today = date('Y-m-d');
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        try {
            if ($driver === 'sqlite') {
                $stmt = $db->prepare("
                    INSERT INTO campaign_sender_dispatch_state
                        (sender_email, domain_name, last_dispatched_at, last_campaign_id, last_recipient_id, last_recipient_email, sent_today, date_stamp, consecutive_sent_count, is_locked, locked_by, locked_at)
                    VALUES
                        (:email, :dom, :now_ts, :cid, :rid, :remail, 0, :today, 1, 0, NULL, NULL)
                    ON CONFLICT(sender_email) DO UPDATE SET
                        domain_name = :dom2,
                        last_dispatched_at = :now_ts2,
                        last_campaign_id = :cid2,
                        last_recipient_id = :rid2,
                        last_recipient_email = :remail2,
                        consecutive_sent_count = consecutive_sent_count + 1,
                        is_locked = 0,
                        locked_by = NULL,
                        locked_at = NULL
                ");
                $stmt->execute([
                    ':email' => $cleanSender, ':dom' => $cleanDom, ':now_ts' => $nowUtc, ':cid' => $campaignId, ':rid' => $recipientId, ':remail' => $email, ':today' => $today,
                    ':dom2' => $cleanDom, ':now_ts2' => $nowUtc, ':cid2' => $campaignId, ':rid2' => $recipientId, ':remail2' => $email
                ]);
            } else {
                $stmt = $db->prepare("
                    INSERT INTO campaign_sender_dispatch_state
                        (sender_email, domain_name, last_dispatched_at, last_campaign_id, last_recipient_id, last_recipient_email, sent_today, date_stamp, consecutive_sent_count, is_locked, locked_by, locked_at)
                    VALUES
                        (:email, :dom, :now_ts, :cid, :rid, :remail, 0, :today, 1, 0, NULL, NULL)
                    ON DUPLICATE KEY UPDATE
                        domain_name = VALUES(domain_name),
                        last_dispatched_at = VALUES(last_dispatched_at),
                        last_campaign_id = VALUES(last_campaign_id),
                        last_recipient_id = VALUES(last_recipient_id),
                        last_recipient_email = VALUES(last_recipient_email),
                        consecutive_sent_count = consecutive_sent_count + 1,
                        is_locked = 0,
                        locked_by = NULL,
                        locked_at = NULL
                ");
                $stmt->execute([
                    ':email' => $cleanSender, ':dom' => $cleanDom, ':now_ts' => $nowUtc, ':cid' => $campaignId, ':rid' => $recipientId, ':remail' => $email, ':today' => $today
                ]);
            }
        } catch (Throwable $e) {}
    }

    public static function calculateNextAvailableSlotForSender(
        string $senderEmail,
        string $domain = '',
        ?int $excludeCampaignId = null,
        int $intervalSeconds = self::GLOBAL_INTERVAL_SECONDS,
        ?PDO $pdo = null,
        string $category = 'cold_outreach'
    ): int {
        $cleanSender = strtolower(trim($senderEmail));
        $cleanDom = self::normalizeDomain($domain ?: (string)substr(strrchr($cleanSender, '@') ?: '', 1));
        $db = self::getDb($pdo);

        if ($cleanSender === '' || !self::hasSenderDispatchStateTable($db)) {
            return self::calculateNextAvailableSlotForDomain($cleanDom, $excludeCampaignId, $intervalSeconds, $db, $category);
        }

        $interval = self::getEffectiveCategoryInterval($category, $intervalSeconds, $db);
        $now = time();
        $earliestSlot = $now;

        $lastSent = self::getLastSenderDispatchedAt($cleanSender, $db);
        if ($lastSent) {
            $lastTime = strtotime($lastSent . ' UTC') ?: strtotime($lastSent);
            if ($lastTime && ($now - $lastTime) < $interval) {
                $earliestSlot = $lastTime + $interval;
            }
        }

        try {
            $sql = "SELECT MAX(q.scheduled_at) FROM campaign_email_queue q
                    JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                    WHERE q.status = 'pending'
                      AND c.status NOT IN ('paused', 'cancelled', 'failed', 'completed')
                      AND LOWER(COALESCE(NULLIF(q.assigned_from_email, ''), c.from_email)) = :email";
            if ($excludeCampaignId !== null && $excludeCampaignId > 0) {
                $sql .= " AND q.campaign_id != " . (int)$excludeCampaignId;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute([':email' => $cleanSender]);
            $maxPending = $stmt->fetchColumn();
            if ($maxPending) {
                $maxPendingTime = strtotime($maxPending . ' UTC') ?: strtotime($maxPending);
                if ($maxPendingTime && $maxPendingTime >= $earliestSlot) {
                    $earliestSlot = $maxPendingTime + $interval;
                }
            }
        } catch (Throwable $e) {}

        return max($now, $earliestSlot);
    }

    /**
     * Retrieve individual pacing & quota telemetry keyed by lowercase sender email for Multi-Domain Sender Rotation Pool UI.
     */
    public static function getSenderPoolTelemetry(?PDO $pdo = null): array {
        $db = self::getDb($pdo);
        $byEmail = [];

        try {
            $poolRows = $db->query("SELECT * FROM campaign_sender_pool ORDER BY sender_id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($poolRows as $pr) {
                $email = strtolower(trim((string)($pr['from_email'] ?? '')));
                if ($email === '') {
                    continue;
                }
                $dom = self::normalizeDomain((string)($pr['domain_name'] ?? '')) ?: self::normalizeDomain((string)substr(strrchr($email, '@') ?: '', 1));
                $cat = trim((string)($pr['category_scope'] ?? 'cold_outreach')) ?: 'cold_outreach';
                $warmup = class_exists('WarmupScheduleService')
                    ? WarmupScheduleService::getSenderDailyStatus($email, $dom)
                    : ['stage' => 1, 'daily_cap' => 50, 'sent_today' => 0, 'remaining_today' => 50];

                $byEmail[$email] = [
                    'from_email'         => $email,
                    'domain_name'        => $dom,
                    'last_sent_utc'      => self::getLastSenderDispatchedAt($email, $db),
                    'seconds_until_next' => self::getSecondsUntilNextSenderDispatch($email, $dom, self::GLOBAL_INTERVAL_SECONDS, $db, $cat),
                    'warmup_stage'       => $warmup['stage'],
                    'daily_cap'          => $warmup['daily_cap'],
                    'sent_today'         => $warmup['sent_today'],
                    'remaining_today'    => $warmup['remaining_today']
                ];
            }
        } catch (Throwable $e) {}

        return $byEmail;
    }
}
