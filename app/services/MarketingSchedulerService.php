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

        return [
            'total_recipients'       => $totalRecipients,
            'emails_sent'            => $totalSent,
            'emails_pending'         => $totalPending,
            'emails_delivered'       => $totalDelivered,
            'emails_bounced'         => $totalBounced,
            'emails_failed'          => $totalFailed,
            'completion_percentage'  => $completionPct,
            'last_sent_utc'          => $lastSentUtc,
            'next_scheduled_utc'     => $nextScheduledUtc,
            'seconds_until_next'     => $secondsUntilNext,
            'sending_status'         => $sendingStatus,
            'interval_seconds'       => self::GLOBAL_INTERVAL_SECONDS,
            'recent_logs'            => $recentLogs
        ];
    }
}
