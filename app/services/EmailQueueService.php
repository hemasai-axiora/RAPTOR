<?php
/**
 * Raptor CRM - DB-Backed Queue Dispatcher & Deliverability Engine
 * 
 * Safe row locking (FOR UPDATE SKIP LOCKED), worker concurrency protection,
 * domain rate limiting, automated warm-up throttling, auto-pause safeguards,
 * exponential backoff retry, and RFC 8058 headers.
 */

class EmailQueueService {

    public const MAX_BOUNCE_RATE = 0.02;     // 2% bounce threshold
    public const MAX_COMPLAINT_RATE = 0.001; // 0.1% spam complaint threshold

    /**
     * Process a batch of pending queue items.
     * 
     * @param int $batchSize Number of items to process
     * @param int $rateLimitPerSec Throttling rate (emails per second)
     * @param string|null $workerId Unique ID of worker process
     * @return array [processed => int, sent => int, failed => int, suppressed => int, throttled => int]
     */
    public static function processBatch(int $batchSize = 50, int $rateLimitPerSec = 5, ?string $workerId = null): array {
        $worker = $workerId ?: ('worker_' . getmypid() . '_' . bin2hex(random_bytes(3)));
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

        if (!class_exists('EmailService')) {
            $emailServiceFile = defined('APPROOT') ? (APPROOT . '/services/EmailService.php') : (dirname(__DIR__) . '/EmailService.php');
            if (file_exists($emailServiceFile)) {
                require_once $emailServiceFile;
            }
        }
        if (!class_exists('TrackingService')) {
            $tsFile = defined('APPROOT') ? (APPROOT . '/services/TrackingService.php') : (dirname(__DIR__) . '/TrackingService.php');
            if (file_exists($tsFile)) {
                require_once $tsFile;
            }
        }
        if (!class_exists('MailerFactory')) {
            $mfFile = defined('APPROOT') ? (APPROOT . '/services/mailers/MailerFactory.php') : (__DIR__ . '/mailers/MailerFactory.php');
            if (file_exists($mfFile)) {
                require_once $mfFile;
            }
        }
        if (!class_exists('MailerSendResult')) {
            $msrFile = defined('APPROOT') ? (APPROOT . '/services/mailers/MailerSendResult.php') : (__DIR__ . '/mailers/MailerSendResult.php');
            if (file_exists($msrFile)) {
                require_once $msrFile;
            }
        }
        if (!interface_exists('MailerAdapterInterface')) {
            $maiFile = defined('APPROOT') ? (APPROOT . '/services/mailers/MailerAdapterInterface.php') : (__DIR__ . '/mailers/MailerAdapterInterface.php');
            if (file_exists($maiFile)) {
                require_once $maiFile;
            }
        }
        if (!class_exists('SmtpAdapter')) {
            $smtpFile = defined('APPROOT') ? (APPROOT . '/services/mailers/SmtpAdapter.php') : (__DIR__ . '/mailers/SmtpAdapter.php');
            if (file_exists($smtpFile)) {
                require_once $smtpFile;
            }
        }
        if (!class_exists('MarketingSchedulerService')) {
            $mssFile = defined('APPROOT') ? (APPROOT . '/services/MarketingSchedulerService.php') : (dirname(__DIR__) . '/MarketingSchedulerService.php');
            if (file_exists($mssFile)) {
                require_once $mssFile;
            }
        }

        // Multi-domain parallel dispatch mode: when pending items span >1 domain or a campaign
        // enables use_domain_rotation, each domain maintains its own independent 120s cooldown & lock.
        if ($rateLimitPerSec > 0 && class_exists('MarketingSchedulerService') && self::isMultiDomainDispatchPending($db, $nowSql)) {
            return self::processMultiDomainBatch($batchSize, $rateLimitPerSec, $worker, $db, $nowSql);
        }

        // Global 120-second dispatch interval enforcement with cross-process mutex lock (single-domain legacy mode)
        $acquiredGlobalLock = false;
        if ($rateLimitPerSec > 0 && class_exists('MarketingSchedulerService')) {
            $acquiredGlobalLock = MarketingSchedulerService::acquireLock($worker, $db);
            if (!$acquiredGlobalLock) {
                $waitSec = max(1, MarketingSchedulerService::getSecondsUntilNextDispatch($db));
                return [
                    'processed'    => 0,
                    'sent'         => 0,
                    'failed'       => 0,
                    'suppressed'   => 0,
                    'throttled'    => 1,
                    'wait_seconds' => $waitSec,
                    'reason'       => "Another worker is actively dispatching (retry in {$waitSec}s)"
                ];
            }

            if (!MarketingSchedulerService::canDispatchNow($db)) {
                $waitSec = MarketingSchedulerService::getSecondsUntilNextDispatch($db);
                MarketingSchedulerService::releaseLock($worker, $db);
                return [
                    'processed'    => 0,
                    'sent'         => 0,
                    'failed'       => 0,
                    'suppressed'   => 0,
                    'throttled'    => 1,
                    'wait_seconds' => $waitSec,
                    'reason'       => "Global 120-second sending interval active ({$waitSec}s remaining)"
                ];
            }
            // Enforce locking strictly 1 item per dispatch iteration in live/paced mode
            $batchSize = 1;
        }

        try {
        // 1. Safe Row Locking to prevent double sends across concurrent workers
        $lockedItemIds = self::lockPendingQueueItems($batchSize, $worker);
        if (empty($lockedItemIds)) {
            return ['processed' => 0, 'sent' => 0, 'failed' => 0, 'suppressed' => 0, 'throttled' => 0];
        }

        // 2. Fetch locked items with full campaign, recipient, and contact data
        $items = self::fetchLockedQueueItems($lockedItemIds, $db);

        $stats = [
            'processed' => 0,
            'sent' => 0,
            'failed' => 0,
            'suppressed' => 0,
            'throttled' => 0
        ];

        $mailer = MailerFactory::getAdapter();

        // Strict Routing Policy: If using SMTP and Marketing SMTP is disabled or unconfigured, halt batch
        if ($mailer instanceof SmtpAdapter) {
            $mktConfig = class_exists('EmailService') ? EmailService::getMarketingConfig() : ['enabled' => false];
            if (empty($mktConfig['enabled']) || empty($mktConfig['host'])) {
                $disabledErr = $mktConfig['error'] ?? 'Marketing SMTP is disabled or unconfigured in Global Settings. Delivery halted.';
                foreach ($items as $item) {
                    self::unlockQueueItem((int)$item->queue_id);
                    $db->prepare("UPDATE campaign_email_queue SET last_error = :err WHERE queue_id = :qid")
                       ->execute([':err' => $disabledErr, ':qid' => $item->queue_id]);
                }
                $stats['error'] = $disabledErr;
                return $stats;
            }
        }

        $suppressionModel = new CampaignSuppression();
        $delayMicroseconds = $rateLimitPerSec > 0 ? (int)(1000000 / $rateLimitPerSec) : 0;

        foreach ($items as $item) {
            self::dispatchLockedQueueItem($item, $mailer, $suppressionModel, $db, $driver, $nowSql, $stats, $delayMicroseconds);
        }

        // Finalize completed campaigns if queue is now empty
        self::checkAndMarkCompletedCampaigns();

        return $stats;
        } finally {
            if ($acquiredGlobalLock && class_exists('MarketingSchedulerService')) {
                MarketingSchedulerService::releaseLock($worker, $db);
            }
        }
    }

    /**
     * Lock batch of pending items with worker ID.
     */
    private static function lockPendingQueueItems(int $limit, string $worker): array {
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

        // Auto-recover stale locked items (> 5 minutes old from unexpected worker crash or restart)
        try {
            $staleThreshold = ($driver === 'sqlite') ? "datetime('now', '-5 minutes')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)";
            $db->exec("UPDATE campaign_email_queue 
                       SET status = 'pending', locked_at = NULL, locked_by = NULL 
                       WHERE status = 'processing' AND locked_at < {$staleThreshold}");
        } catch (Throwable $e) {}

        // In MySQL 8+: use SELECT ... FOR UPDATE SKIP LOCKED
        // In SQLite / fallback: atomic update then select locked by worker
        if ($driver === 'mysql') {
            try {
                $db->beginTransaction();
                $stmt = $db->prepare("SELECT q.queue_id FROM campaign_email_queue q
                                      JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                                      WHERE q.status = 'pending' AND q.scheduled_at <= UTC_TIMESTAMP()
                                        AND c.status NOT IN ('paused', 'cancelled')
                                      ORDER BY q.priority ASC, q.scheduled_at ASC
                                      LIMIT :lim FOR UPDATE SKIP LOCKED");
                $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
                $stmt->execute();
                $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($rows)) {
                    $in = implode(',', array_map('intval', $rows));
                    $db->exec("UPDATE campaign_email_queue SET status = 'processing', locked_at = UTC_TIMESTAMP(), locked_by = '{$worker}' WHERE queue_id IN ({$in})");
                }
                $db->commit();
                return $rows ?: [];
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
        }

        // Fallback atomic locking
        $up = $db->prepare("UPDATE campaign_email_queue 
                            SET status = 'processing', locked_at = {$nowSql}, locked_by = :worker 
                            WHERE queue_id IN (
                                SELECT q.queue_id FROM campaign_email_queue q
                                JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                                WHERE q.status = 'pending' AND q.scheduled_at <= {$nowSql}
                                  AND c.status NOT IN ('paused', 'cancelled')
                                ORDER BY q.priority ASC, q.scheduled_at ASC
                                LIMIT :lim
                            )");
        $up->bindValue(':worker', $worker, PDO::PARAM_STR);
        $up->bindValue(':lim', $limit, PDO::PARAM_INT);
        $up->execute();

        $sel = $db->prepare("SELECT queue_id FROM campaign_email_queue WHERE locked_by = :worker AND status = 'processing'");
        $sel->execute([':worker' => $worker]);
        return $sel->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }

    private static function unlockQueueItem(int $queueId): void {
        $db = Database::getInstance()->getConnection();
        $db->prepare("UPDATE campaign_email_queue SET status = 'pending', locked_at = NULL, locked_by = NULL WHERE queue_id = :id")
           ->execute([':id' => $queueId]);
    }

    private static function shouldAutoPauseCampaign(object $item): bool {
        $sent = (int)$item->sent_count;
        if ($sent < 100) {
            return false; // Require minimum sample size before evaluating ratios
        }

        $bounceRatePct = ((int)$item->bounced_count / $sent) * 100.0;
        $complaintRatePct = ((int)$item->complained_count / $sent) * 100.0;

        $bounceThresholdPct = isset($item->bounce_pause_threshold) && (float)$item->bounce_pause_threshold > 0
            ? (float)$item->bounce_pause_threshold
            : (self::MAX_BOUNCE_RATE * 100.0);
        $complaintThresholdPct = isset($item->complaint_pause_threshold) && (float)$item->complaint_pause_threshold > 0
            ? (float)$item->complaint_pause_threshold
            : (self::MAX_COMPLAINT_RATE * 100.0);

        return ($bounceRatePct >= $bounceThresholdPct || $complaintRatePct >= $complaintThresholdPct);
    }

    public static function autoPauseCampaign(int $campaignId, string $reason): void {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE campaigns_broadcast 
                              SET status = 'paused', paused_reason = :reason 
                              WHERE campaign_id = :id");
        $stmt->execute([':reason' => $reason, ':id' => $campaignId]);

        if (class_exists('CampaignAudit')) {
            CampaignAudit::log(null, 'campaign.auto_paused', 'campaign', $campaignId, [
                'reason' => $reason
            ]);
        }
    }

    private static function checkAndMarkCompletedCampaigns(): void {
        $db = Database::getInstance()->getConnection();
        
        // 1. Mark campaigns with successfully dispatched messages as completed when queue finishes
        $sqlCompleted = "UPDATE campaigns_broadcast c
                SET status = 'completed', completed_at = CURRENT_TIMESTAMP
                WHERE c.status IN ('queued', 'sending')
                  AND c.sent_count > 0
                  AND NOT EXISTS (
                      SELECT 1 FROM campaign_email_queue q 
                      WHERE q.campaign_id = c.campaign_id AND q.status IN ('pending', 'processing')
                  )";
        
        // 2. If sent_count is 0 and all queue items failed, mark as failed (or paused) with the provider failure reason
        $sqlFailed = "UPDATE campaigns_broadcast c
                SET status = 'failed', 
                    paused_reason = COALESCE(
                        (SELECT last_error FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status = 'failed' AND q.last_error IS NOT NULL AND q.last_error != '' LIMIT 1),
                        'Delivery failed: All recipient messages deferred or rejected by provider'
                    )
                WHERE c.status IN ('queued', 'sending')
                  AND c.sent_count = 0
                  AND NOT EXISTS (
                      SELECT 1 FROM campaign_email_queue q 
                      WHERE q.campaign_id = c.campaign_id AND q.status IN ('pending', 'processing')
                  )
                  AND EXISTS (
                      SELECT 1 FROM campaign_email_queue q 
                      WHERE q.campaign_id = c.campaign_id AND q.status = 'failed'
                  )";
        try {
            $db->exec($sqlCompleted);
            try {
                $db->exec($sqlFailed);
            } catch (Throwable $eFail) {
                // If 'failed' enum is not yet present on older schema, gracefully fall back to 'paused'
                $db->exec("UPDATE campaigns_broadcast c
                           SET status = 'paused', 
                               paused_reason = 'Delivery failed: Provider rejected or deferred all recipient messages'
                           WHERE c.status IN ('queued', 'sending')
                             AND c.sent_count = 0
                             AND NOT EXISTS (
                                 SELECT 1 FROM campaign_email_queue q 
                                 WHERE q.campaign_id = c.campaign_id AND q.status IN ('pending', 'processing')
                             )
                             AND EXISTS (
                                 SELECT 1 FROM campaign_email_queue q 
                                 WHERE q.campaign_id = c.campaign_id AND q.status = 'failed'
                             )");
            }
        } catch (Throwable $e) {}
    }

    private static function logQueueEvent(int $campId, int $recipId, string $eventType, array $payload): void {
        try {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("INSERT INTO campaign_email_events (campaign_id, recipient_id, event_type, payload_json) 
                                  VALUES (:cid, :rid, :type, :payload)");
            $stmt->execute([
                ':cid' => $campId,
                ':rid' => $recipId,
                ':type' => $eventType,
                ':payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)
            ]);
        } catch (Throwable $e) {}
    }

    private static array $schemaCache = [];

    public static function resetSchemaCache(): void {
        self::$schemaCache = [];
    }

    private static function hasTableColumn(string $table, string $column): bool {
        if (!isset(self::$schemaCache[$table])) {
            self::$schemaCache[$table] = [];
            try {
                $db = Database::getInstance()->getConnection();
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $stmt = $db->query("PRAGMA table_info({$table})");
                    if ($stmt) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                            self::$schemaCache[$table][$row['name']] = true;
                        }
                    }
                } else {
                    $stmt = $db->query("SHOW COLUMNS FROM {$table}");
                    if ($stmt) {
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                            self::$schemaCache[$table][$row['Field']] = true;
                        }
                    }
                }
            } catch (Throwable $e) {}
        }
        return isset(self::$schemaCache[$table][$column]);
    }

    private static function hasCampaignColumn(string $column): bool {
        return self::hasTableColumn('campaigns_broadcast', $column);
    }

    private static function hasQueueColumn(string $column): bool {
        return self::hasTableColumn('campaign_email_queue', $column);
    }

    private static function isMultiDomainDispatchPending(PDO $db, string $nowSql): bool {
        if (!self::hasQueueColumn('assigned_domain')) {
            return false;
        }
        if (MarketingSchedulerService::hasSenderDispatchStateTable($db)) {
            return true;
        }
        try {
            $hasRotCol = self::hasCampaignColumn('use_domain_rotation');
            $rotSelect = $hasRotCol ? 'MAX(COALESCE(c.use_domain_rotation, 0)) AS has_rot' : '0 AS has_rot';
            $hasFromCol = self::hasQueueColumn('assigned_from_email');
            $senderExpr = $hasFromCol
                ? "LOWER(COALESCE(NULLIF(q.assigned_from_email, ''), c.from_email))"
                : "LOWER(c.from_email)";
            $sql = "SELECT COUNT(DISTINCT LOWER(COALESCE(NULLIF(q.assigned_domain, ''), SUBSTR(c.from_email, INSTR(c.from_email, '@') + 1)))) AS dom_cnt,
                           COUNT(DISTINCT {$senderExpr}) AS sender_cnt,
                           {$rotSelect}
                    FROM campaign_email_queue q
                    JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                    WHERE q.status = 'pending' AND q.scheduled_at <= {$nowSql}
                      AND c.status NOT IN ('paused', 'cancelled')";
            $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
            if ($row && ((int)($row['dom_cnt'] ?? 0) > 1 || (int)($row['sender_cnt'] ?? 0) > 1 || (int)($row['has_rot'] ?? 0) > 0)) {
                return true;
            }
        } catch (Throwable $e) {}
        return false;
    }

    private static function processMultiDomainBatch(int $batchSize, int $rateLimitPerSec, string $worker, PDO $db, string $nowSql): array {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $stats = [
            'processed' => 0,
            'sent' => 0,
            'failed' => 0,
            'suppressed' => 0,
            'throttled' => 0
        ];

        $mailer = MailerFactory::getAdapter();
        if ($mailer instanceof SmtpAdapter) {
            $mktConfig = class_exists('EmailService') ? EmailService::getMarketingConfig() : ['enabled' => false];
            if (empty($mktConfig['enabled']) || empty($mktConfig['host'])) {
                $disabledErr = $mktConfig['error'] ?? 'Marketing SMTP is disabled or unconfigured in Global Settings. Delivery halted.';
                $stats['error'] = $disabledErr;
                return $stats;
            }
        }

        $hasPacingCol = self::hasCampaignColumn('send_interval_seconds');
        $pacingExpr = $hasPacingCol ? 'MIN(COALESCE(c.send_interval_seconds, 120))' : '120';
        $hasCatCol = self::hasCampaignColumn('campaign_category');
        $catExpr = $hasCatCol ? "MAX(COALESCE(c.campaign_category, 'cold_outreach'))" : "'cold_outreach'";
        $hasFromCol = self::hasQueueColumn('assigned_from_email');
        $hasSenderState = MarketingSchedulerService::hasSenderDispatchStateTable($db);

        $domExpr = "LOWER(COALESCE(NULLIF(q.assigned_domain, ''), SUBSTR(c.from_email, INSTR(c.from_email, '@') + 1)))";
        $senderExpr = $hasFromCol
            ? "LOWER(COALESCE(NULLIF(q.assigned_from_email, ''), c.from_email))"
            : "LOWER(c.from_email)";
        $useSenderLane = ($hasSenderState || $hasFromCol);
        $groupExpr = $useSenderLane ? $senderExpr : $domExpr;

        $dueLanes = $db->query("
            SELECT {$groupExpr} AS lane_key,
                   MAX({$domExpr}) AS eff_domain,
                   MAX({$senderExpr}) AS eff_sender,
                   {$pacingExpr} AS interval_sec,
                   {$catExpr} AS camp_category
            FROM campaign_email_queue q
            JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
            WHERE q.status = 'pending' AND q.scheduled_at <= {$nowSql}
              AND c.status NOT IN ('paused', 'cancelled')
            GROUP BY {$groupExpr}
            ORDER BY MIN(q.priority) ASC, MIN(q.scheduled_at) ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if (empty($dueLanes)) {
            return $stats;
        }

        $suppressionModel = new CampaignSuppression();
        $delayMicroseconds = $rateLimitPerSec > 0 ? (int)(1000000 / $rateLimitPerSec) : 0;
        $maxDispatch = max(1, $batchSize);
        $minWait = 0;

        foreach ($dueLanes as $laneRow) {
            if ($stats['sent'] >= $maxDispatch) {
                break;
            }
            $dom = trim((string)($laneRow['eff_domain'] ?? ''));
            $sender = trim((string)($laneRow['eff_sender'] ?? ''));
            if ($dom === '' && $sender === '') {
                continue;
            }

            $domCategory = trim((string)($laneRow['camp_category'] ?? 'cold_outreach'));
            $intervalSec = (int)($laneRow['interval_sec'] ?? 120);
            $acquired = $useSenderLane
                ? MarketingSchedulerService::acquireSenderLock($sender, $dom, $worker, $db)
                : MarketingSchedulerService::acquireDomainLock($dom, $worker, $db);
            if (!$acquired) {
                $minWait = ($minWait === 0) ? 5 : min($minWait, 5);
                continue;
            }

            try {
                $laneWait = $useSenderLane
                    ? MarketingSchedulerService::getSecondsUntilNextSenderDispatch($sender, $dom, $intervalSec, $db, $domCategory)
                    : MarketingSchedulerService::getSecondsUntilNextDomainDispatch($dom, $intervalSec, $db, $domCategory);
                if ($laneWait > 0) {
                    $minWait = ($minWait === 0) ? $laneWait : min($minWait, $laneWait);
                    continue;
                }

                $filterExpr = $useSenderLane ? $senderExpr : $domExpr;
                $filterVal  = $useSenderLane ? $sender : $dom;
                $lockedId = self::lockNextQueueItemByFilter($filterExpr, $filterVal, $worker, $db, $nowSql);
                if ($lockedId === null) {
                    continue;
                }

                $items = self::fetchLockedQueueItems([$lockedId], $db);
                foreach ($items as $item) {
                    self::dispatchLockedQueueItem($item, $mailer, $suppressionModel, $db, $driver, $nowSql, $stats, $delayMicroseconds);
                }
            } finally {
                if ($useSenderLane) {
                    MarketingSchedulerService::releaseSenderLock($sender, $dom, $worker, $db);
                } else {
                    MarketingSchedulerService::releaseDomainLock($dom, $worker, $db);
                }
            }
        }

        self::checkAndMarkCompletedCampaigns();

        if ($stats['sent'] === 0 && $stats['processed'] === 0 && $minWait > 0) {
            $stats['throttled'] = 1;
            $stats['wait_seconds'] = $minWait;
            $stats['reason'] = "Per-sender/domain pacing active (next slot ready in {$minWait}s)";
        }

        return $stats;
    }

    private static function lockNextQueueItemByFilter(string $filterExpr, string $filterVal, string $worker, PDO $db, string $nowSql): ?int {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            $staleThreshold = ($driver === 'sqlite') ? "datetime('now', '-5 minutes')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)";
            $db->exec("UPDATE campaign_email_queue SET status = 'pending', locked_at = NULL, locked_by = NULL WHERE status = 'processing' AND locked_at < {$staleThreshold}");
        } catch (Throwable $e) {}

        if ($driver === 'mysql') {
            try {
                $db->beginTransaction();
                $stmt = $db->prepare("SELECT q.queue_id FROM campaign_email_queue q
                                      JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                                      WHERE q.status = 'pending' AND q.scheduled_at <= UTC_TIMESTAMP()
                                        AND c.status NOT IN ('paused', 'cancelled')
                                        AND {$filterExpr} = :val
                                      ORDER BY q.priority ASC, q.scheduled_at ASC
                                      LIMIT 1 FOR UPDATE SKIP LOCKED");
                $stmt->execute([':val' => $filterVal]);
                $qid = $stmt->fetchColumn();
                if ($qid) {
                    $db->prepare("UPDATE campaign_email_queue SET status = 'processing', locked_at = UTC_TIMESTAMP(), locked_by = :worker WHERE queue_id = :qid")
                       ->execute([':worker' => $worker, ':qid' => $qid]);
                    $db->commit();
                    return (int)$qid;
                }
                $db->commit();
                return null;
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
        }

        $sel = $db->prepare("SELECT q.queue_id FROM campaign_email_queue q
                             JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                             WHERE q.status = 'pending' AND q.scheduled_at <= {$nowSql}
                               AND c.status NOT IN ('paused', 'cancelled')
                               AND {$filterExpr} = :val
                             ORDER BY q.priority ASC, q.scheduled_at ASC
                             LIMIT 1");
        $sel->execute([':val' => $filterVal]);
        $qid = $sel->fetchColumn();
        if (!$qid) {
            return null;
        }
        $up = $db->prepare("UPDATE campaign_email_queue SET status = 'processing', locked_at = {$nowSql}, locked_by = :worker WHERE queue_id = :qid AND status = 'pending'");
        $up->execute([':worker' => $worker, ':qid' => $qid]);
        return ($up->rowCount() > 0) ? (int)$qid : null;
    }

    private static function fetchLockedQueueItems(array $lockedItemIds, PDO $db): array {
        $inClause = implode(',', array_map('intval', $lockedItemIds));
        $hasWarmupCol = self::hasCampaignColumn('is_warmup_enabled');
        $warmupSelect = $hasWarmupCol ? 'c.is_warmup_enabled,' : '1 as is_warmup_enabled,';
        $hasPacingCol = self::hasCampaignColumn('send_interval_seconds');
        $pacingSelect = $hasPacingCol ? 'c.send_interval_seconds,' : '120 as send_interval_seconds,';
        $hasIntentCol = self::hasCampaignColumn('communication_intent');
        $intentSelect = $hasIntentCol ? 'c.communication_intent,' : "'promotional' as communication_intent,";
        $hasCategoryCol = self::hasCampaignColumn('campaign_category');
        $categorySelect = $hasCategoryCol ? 'c.campaign_category,' : "'marketing_optin' as campaign_category,";
        $hasDailyLimitCol = self::hasCampaignColumn('daily_send_limit');
        $dailyLimitSelect = $hasDailyLimitCol ? 'c.daily_send_limit,' : 'NULL as daily_send_limit,';
        $hasBThreshCol = self::hasCampaignColumn('bounce_pause_threshold');
        $bThreshSelect = $hasBThreshCol ? 'c.bounce_pause_threshold,' : '2.0 as bounce_pause_threshold,';
        $hasCThreshCol = self::hasCampaignColumn('complaint_pause_threshold');
        $cThreshSelect = $hasCThreshCol ? 'c.complaint_pause_threshold,' : '0.1 as complaint_pause_threshold,';
        $hasCampPdfCol = self::hasCampaignColumn('pdf_attachment_path');
        $hasTplPdfCol = self::hasTableColumn('campaign_templates', 'pdf_attachment_path');
        $hasCampAttJsonCol = self::hasCampaignColumn('attachments_json');
        $hasTplAttJsonCol = self::hasTableColumn('campaign_templates', 'attachments_json');
        $pdfPathSelect = ($hasCampPdfCol && $hasTplPdfCol)
            ? "COALESCE(NULLIF(c.pdf_attachment_path, ''), tpl.pdf_attachment_path) as pdf_attachment_path,"
            : ($hasCampPdfCol ? 'c.pdf_attachment_path,' : 'NULL as pdf_attachment_path,');
        $pdfNameSelect = ($hasCampPdfCol && $hasTplPdfCol)
            ? "COALESCE(NULLIF(c.pdf_attachment_name, ''), tpl.pdf_attachment_name) as pdf_attachment_name,"
            : ($hasCampPdfCol ? 'c.pdf_attachment_name,' : 'NULL as pdf_attachment_name,');
        $attJsonSelect = ($hasCampAttJsonCol && $hasTplAttJsonCol)
            ? "COALESCE(NULLIF(c.attachments_json, ''), tpl.attachments_json) as attachments_json,"
            : ($hasCampAttJsonCol ? 'c.attachments_json,' : ($hasTplAttJsonCol ? 'tpl.attachments_json,' : 'NULL as attachments_json,'));
        $tplJoin = ($hasTplPdfCol || $hasTplAttJsonCol) ? 'LEFT JOIN campaign_templates tpl ON c.template_id = tpl.template_id' : '';

        $sql = "SELECT q.*, 
                       r.email as recipient_email, 
                       r.subject_variant, 
                       r.unsubscribe_token,
                       r.status as recipient_status,
                       c.campaign_id,
                       c.name as campaign_name,
                       c.subject_a,
                       c.subject_b,
                       c.preheader,
                       c.from_name,
                       c.from_email,
                       c.reply_to,
                       c.html_content,
                       c.plain_text_content,
                       c.track_opens,
                       c.track_clicks,
                       {$warmupSelect}
                       {$pacingSelect}
                       {$intentSelect}
                       {$categorySelect}
                       {$dailyLimitSelect}
                       {$bThreshSelect}
                       {$cThreshSelect}
                       {$pdfPathSelect}
                       {$pdfNameSelect}
                       {$attJsonSelect}
                       c.status as campaign_status,
                       c.bounced_count,
                       c.complained_count,
                       c.sent_count,
                       cnt.first_name,
                       cnt.last_name,
                       cnt.company_name,
                       cnt.custom_fields
                FROM campaign_email_queue q
                JOIN campaign_recipients r ON q.recipient_id = r.recipient_id
                JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
                {$tplJoin}
                LEFT JOIN campaign_contacts cnt ON r.contact_id = cnt.contact_id
                WHERE q.queue_id IN ({$inClause})
                ORDER BY q.priority ASC, q.scheduled_at ASC";

        return $db->query($sql)->fetchAll(PDO::FETCH_OBJ) ?: [];
    }

    private static function dispatchLockedQueueItem(
        object $item,
        MailerAdapterInterface $mailer,
        CampaignSuppression $suppressionModel,
        PDO $db,
        string $driver,
        string $nowSql,
        array &$stats,
        int $delayMicroseconds
    ): void {
        $stats['processed']++;

        $effectiveFromEmail = !empty($item->assigned_from_email) ? trim((string)$item->assigned_from_email) : trim((string)$item->from_email);
        $effectiveFromName  = !empty($item->assigned_from_name) ? trim((string)$item->assigned_from_name) : trim((string)$item->from_name);
        $effectiveReplyTo   = !empty($item->assigned_reply_to) ? trim((string)$item->assigned_reply_to) : ($item->reply_to ?? '');
        $fromDomain = !empty($item->assigned_domain)
            ? strtolower(trim((string)$item->assigned_domain))
            : strtolower(trim((string)substr(strrchr($effectiveFromEmail, "@") ?: '', 1)));

        try {
            if ($item->campaign_status === CampaignBroadcast::STATUS_PAUSED || $item->campaign_status === CampaignBroadcast::STATUS_CANCELLED) {
                self::unlockQueueItem((int)$item->queue_id);
                return;
            }

            if (self::shouldAutoPauseCampaign($item)) {
                // Notify admins via CampaignAlertService without auto-pausing or quarantining
                try {
                    if (!class_exists('CampaignAlertService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAlertService.php')) {
                        require_once APPROOT . '/services/CampaignAlertService.php';
                    }
                    if (class_exists('CampaignAlertService')) {
                        CampaignAlertService::evaluateAllAlerts((int)$item->campaign_id);
                    }
                } catch (Throwable $ae) {}
            }

            // Domain Quarantine / Category Authorization Gate (never silently rotate past quarantined domains)
            $campaignCategory = !empty($item->campaign_category) ? (string)$item->campaign_category : (($item->communication_intent ?? '') === 'personal_style' ? 'cold_outreach' : 'marketing_optin');
            if ($fromDomain !== '' && class_exists('CampaignDomain')) {
                try {
                    $domAuth = (new CampaignDomain())->isDomainAuthorizedForCategory($fromDomain, $campaignCategory);
                    if (empty($domAuth['authorized'])) {
                        self::autoPauseCampaign((int)$item->campaign_id, $domAuth['reason'] ?? "Domain '{$fromDomain}' blocked/quarantined.");
                        self::unlockQueueItem((int)$item->queue_id);
                        return;
                    }
                } catch (Throwable $de) {}
            }

            // Per-campaign daily send limit guard
            if (!empty($item->daily_send_limit) && (int)$item->daily_send_limit > 0) {
                try {
                    $since24 = ($driver === 'sqlite') ? "datetime('now', '-24 hours')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)";
                    $cSentStmt = $db->prepare("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = :cid AND status = 'sent' AND dispatched_at >= {$since24}");
                    $cSentStmt->execute([':cid' => $item->campaign_id]);
                    if ((int)$cSentStmt->fetchColumn() >= (int)$item->daily_send_limit) {
                        $stats['throttled']++;
                        $tomorrow = gmdate('Y-m-d 09:00:00', strtotime('+1 day'));
                        $db->prepare("UPDATE campaign_email_queue SET status = 'pending', scheduled_at = :next, locked_at = NULL WHERE queue_id = :qid")
                           ->execute([':next' => $tomorrow, ':qid' => $item->queue_id]);
                        return;
                    }
                } catch (Throwable $ce) {}
            }

            // Account-level AWS SES 24h quota check (never keep sending once quota is exhausted)
            if (class_exists('EmailRouterService')) {
                $sesQuota = EmailRouterService::getSesQuotaStatus($db);
                if ($sesQuota['max_24_hour_send'] > 0 && $sesQuota['sent_last_24_hours'] >= $sesQuota['max_24_hour_send']) {
                    $stats['throttled']++;
                    $nextHour = gmdate('Y-m-d H:i:s', time() + 3600);
                    $db->prepare("UPDATE campaign_email_queue SET status = 'pending', scheduled_at = :next, locked_at = NULL WHERE queue_id = :qid")
                       ->execute([':next' => $nextHour, ':qid' => $item->queue_id]);
                    return;
                }
            }

            if ($item->recipient_status === 'sent' || $item->recipient_status === 'delivered') {
                $db->prepare("UPDATE campaign_email_queue SET status = 'sent', locked_at = NULL WHERE queue_id = :qid")
                   ->execute([':qid' => $item->queue_id]);
                return;
            }

            $cleanEmail = strtolower(trim($item->recipient_email));
            if ($suppressionModel->isSuppressed($cleanEmail)) {
                $stats['suppressed']++;
                $db->prepare("UPDATE campaign_email_queue SET status = 'cancelled', last_error = 'Globally Suppressed', locked_at = NULL WHERE queue_id = :qid")
                   ->execute([':qid' => $item->queue_id]);
                $db->prepare("UPDATE campaign_recipients SET status = 'failed' WHERE recipient_id = :rid")
                   ->execute([':rid' => $item->recipient_id]);
                return;
            }

            $isWarmup = !isset($item->is_warmup_enabled) || (bool)$item->is_warmup_enabled;
            if ($isWarmup && ($effectiveFromEmail !== '' || $fromDomain !== '')) {
                if (!WarmupScheduleService::canSendForSender($effectiveFromEmail, $fromDomain)) {
                    $stats['throttled']++;
                    $tomorrow = gmdate('Y-m-d 09:00:00', strtotime('+1 day'));
                    $db->prepare("UPDATE campaign_email_queue SET status = 'pending', scheduled_at = :next, locked_at = NULL WHERE queue_id = :qid")
                       ->execute([':next' => $tomorrow, ':qid' => $item->queue_id]);
                    return;
                }
            }

            $subject = ($item->subject_variant === 'B' && !empty($item->subject_b)) ? $item->subject_b : $item->subject_a;
            $unsubToken = $item->unsubscribe_token ?: UnsubscribeService::generateToken((int)$item->campaign_id, (int)$item->recipient_id, $cleanEmail);
            $unsubUrl = UnsubscribeService::buildUnsubscribeUrl($unsubToken, (int)$item->campaign_id);
            $oneClickUrl = UnsubscribeService::buildOneClickUrl($unsubToken);

            $contactData = [
                'first_name' => $item->first_name,
                'last_name' => $item->last_name,
                'company_name' => $item->company_name,
                'email' => $cleanEmail,
                'custom_fields' => $item->custom_fields
            ];
            $context = [
                'unsubscribe_url' => $unsubUrl,
                'company_address' => 'Axiora Global Solutions, Cyber City, Hyderabad, India'
            ];

            $renderedHtml = CampaignTemplate::renderMergeTags($item->html_content, $contactData, $context);
            $renderedPlain = CampaignTemplate::renderMergeTags($item->plain_text_content, $contactData, $context);
            $renderedSubject = CampaignTemplate::renderMergeTags($subject, $contactData, $context);

            $intent = $item->communication_intent ?? 'promotional';
            if ($intent !== 'personal_style' && class_exists('CampaignTemplate') && CampaignTemplate::isProtectedPersonalOutreach(($item->campaign_name ?? '') . ' ' . $renderedSubject, $renderedHtml)) {
                $intent = 'personal_style';
            }
            $isPersonalStyle = ($intent === 'personal_style');
            $isOperational = ($intent === 'operational');

            $trackOpens = isset($item->track_opens) ? (bool)$item->track_opens : (!$isPersonalStyle);
            $trackClicks = isset($item->track_clicks) ? (bool)$item->track_clicks : (!$isPersonalStyle);
            if ($trackOpens || $trackClicks) {
                $renderedHtml = TrackingService::injectTracking($renderedHtml, $unsubToken, $trackOpens, $trackClicks);
            }

            if (!$isPersonalStyle && !$isOperational) {
                $hasAddressInRendered = (stripos($renderedHtml, 'Cyber City') !== false ||
                                         stripos($renderedHtml, 'Hyderabad') !== false ||
                                         preg_match('/\b(?:suite|street|road|st|ave|blvd|lane|floor|building|box|city|india|usa|state|pin|zip)\b/i', $renderedHtml));
                if (!$hasAddressInRendered && !empty($context['company_address'])) {
                    $complianceFooter = '<div style="margin-top:24px;padding-top:12px;border-top:1px solid #e2e8f0;font-size:12px;color:#718096;text-align:center;">'
                        . htmlspecialchars($context['company_address'])
                        . ' | <a href="' . htmlspecialchars($unsubUrl) . '" style="color:#4a5568;text-decoration:underline;">Unsubscribe</a>'
                        . '</div>';
                    if (stripos($renderedHtml, '</body>') !== false) {
                        $renderedHtml = str_ireplace('</body>', $complianceFooter . '</body>', $renderedHtml);
                    } else {
                        $renderedHtml .= $complianceFooter;
                    }
                }
            }

            $effectiveConfigSet = !empty($item->ses_configuration_set)
                ? trim((string)$item->ses_configuration_set)
                : (class_exists('EmailRouterService') ? EmailRouterService::resolveConfigurationSet($campaignCategory) : null);

            if ($isPersonalStyle) {
                $headers = [];
            } else {
                $headers = [
                    'Feedback-ID' => "camp_{$item->campaign_id}:raptor:{$fromDomain}",
                    'X-Campaign-ID' => (string)$item->campaign_id,
                    'X-Recipient-ID' => (string)$item->recipient_id
                ];
                if (!$isOperational) {
                    $headers['List-Unsubscribe'] = "<{$oneClickUrl}>";
                    $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
                }
            }

            // Attach AWS SES Configuration Set & Message Tags when dispatching via SesAdapter
            if ($mailer instanceof SesAdapter && !empty($effectiveConfigSet)) {
                $headers['X-SES-CONFIGURATION-SET'] = $effectiveConfigSet;
                $headers['X-SES-MESSAGE-TAGS'] = "campaign_id={$item->campaign_id},category={$campaignCategory}";
            }

            $attachments = [];
            if (class_exists('CampaignTemplate')) {
                $attEntries = CampaignTemplate::normalizeAttachmentsList(
                    $item->attachments_json ?? null,
                    $item->pdf_attachment_path ?? null,
                    $item->pdf_attachment_name ?? null
                );
                $dispatchPlan = CampaignTemplate::prepareAttachmentsForDispatch($attEntries);
                $attachments = $dispatchPlan['mime_attachments'];
                if (!empty($dispatchPlan['hosted_links'])) {
                    $injected = CampaignTemplate::injectLargeAttachmentCardsIntoEmail(
                        $renderedHtml,
                        $renderedPlain,
                        $dispatchPlan['hosted_links']
                    );
                    $renderedHtml = $injected['html'];
                    $renderedPlain = $injected['text'];
                }
            }

            $messagePayload = [
                'to' => $cleanEmail,
                'to_name' => trim(($item->first_name ?? '') . ' ' . ($item->last_name ?? '')),
                'from_email' => $effectiveFromEmail,
                'from_name' => $effectiveFromName,
                'reply_to' => $effectiveReplyTo,
                'subject' => $renderedSubject,
                'html' => $renderedHtml,
                'text' => $renderedPlain,
                'headers' => $headers,
                'attachments' => $attachments
            ];

            $result = $mailer->send($messagePayload);

            if ($result->isSuccess()) {
                $stats['sent']++;
                if ($effectiveFromEmail !== '' || $fromDomain !== '') {
                    WarmupScheduleService::recordSenderSend($effectiveFromEmail, $fromDomain);
                }

                if (class_exists('MarketingSchedulerService')) {
                    if ($effectiveFromEmail !== '' || $fromDomain !== '') {
                        MarketingSchedulerService::recordSenderDispatch(
                            $effectiveFromEmail,
                            $fromDomain,
                            (int)$item->campaign_id,
                            (int)$item->recipient_id,
                            $cleanEmail,
                            $result->getMessageId(),
                            $db
                        );
                    }
                    MarketingSchedulerService::recordGlobalDispatch(
                        (int)$item->campaign_id,
                        (int)$item->recipient_id,
                        $cleanEmail,
                        $result->getMessageId(),
                        $db
                    );
                }

                $provMsgId = $result->getMessageId();
                try {
                    $db->prepare("UPDATE campaign_email_queue 
                                  SET status = 'sent', dispatched_at = {$nowSql}, provider_response = :resp, locked_at = NULL, locked_by = NULL 
                                  WHERE queue_id = :qid")
                       ->execute([':resp' => $provMsgId, ':qid' => $item->queue_id]);
                } catch (Throwable $t) {
                    $db->prepare("UPDATE campaign_email_queue SET status = 'sent', locked_at = NULL, locked_by = NULL WHERE queue_id = :qid")
                       ->execute([':qid' => $item->queue_id]);
                }

                $db->prepare("UPDATE campaign_recipients 
                              SET status = 'sent', sent_at = {$nowSql} 
                              WHERE recipient_id = :rid")
                   ->execute([':rid' => $item->recipient_id]);

                $db->prepare("UPDATE campaigns_broadcast 
                              SET sent_count = sent_count + 1, status = CASE WHEN status = 'queued' THEN 'sending' ELSE status END 
                              WHERE campaign_id = :cid")
                   ->execute([':cid' => $item->campaign_id]);

                self::logQueueEvent((int)$item->campaign_id, (int)$item->recipient_id, 'sent', [
                    'provider_message_id' => $result->getMessageId(),
                    'provider' => $mailer->getName(),
                    'from_email' => $effectiveFromEmail,
                    'domain' => $fromDomain,
                    'category' => $campaignCategory,
                    'configuration_set' => $effectiveConfigSet
                ]);

                // Record Send telemetry in ses_event_logs & increment ses_account_quotas counter when available
                try {
                    $recDom = strtolower(trim((string)substr(strrchr($cleanEmail, '@') ?: '', 1)));
                    $db->prepare("INSERT INTO ses_event_logs (event_type, campaign_id, queue_channel, domain_name, recipient_email, recipient_domain, provider_message_id, ses_configuration_set)
                                  VALUES ('Send', :cid, :chan, :dom, :rem, :rdom, :pmid, :cset)")
                       ->execute([
                           ':cid' => $item->campaign_id,
                           ':chan' => $campaignCategory,
                           ':dom' => $fromDomain,
                           ':rem' => $cleanEmail,
                           ':rdom' => $recDom,
                           ':pmid' => $provMsgId,
                           ':cset' => $effectiveConfigSet
                       ]);
                } catch (Throwable $se) {}
            } else {
                $stats['failed']++;
                $errorMsg = $result->getErrorMessage();
                $stats['last_error'] = $errorMsg;
                $isTransient = $result->isTransient();
                $newAttempts = (int)$item->attempts + 1;

                if ($isTransient && $newAttempts < (int)$item->max_attempts) {
                    $delayMinutes = match ($newAttempts) {
                        1 => 5,
                        2 => 30,
                        default => 120
                    };
                    $nextTry = ($driver === 'sqlite')
                        ? date('Y-m-d H:i:s', strtotime("+{$delayMinutes} minutes"))
                        : gmdate('Y-m-d H:i:s', strtotime("+{$delayMinutes} minutes"));

                    try {
                        $db->prepare("UPDATE campaign_email_queue 
                                      SET status = 'pending', attempts = :att, scheduled_at = :next, last_error = :err, provider_response = :resp, locked_at = NULL 
                                      WHERE queue_id = :qid")
                           ->execute([':att' => $newAttempts, ':next' => $nextTry, ':err' => $errorMsg, ':resp' => $errorMsg, ':qid' => $item->queue_id]);
                    } catch (Throwable $t) {
                        $db->prepare("UPDATE campaign_email_queue 
                                      SET status = 'pending', attempts = :att, scheduled_at = :next, last_error = :err, locked_at = NULL 
                                      WHERE queue_id = :qid")
                           ->execute([':att' => $newAttempts, ':next' => $nextTry, ':err' => $errorMsg, ':qid' => $item->queue_id]);
                    }
                } else {
                    try {
                        $db->prepare("UPDATE campaign_email_queue 
                                      SET status = 'failed', attempts = :att, last_error = :err, provider_response = :resp, locked_at = NULL 
                                      WHERE queue_id = :qid")
                           ->execute([':att' => $newAttempts, ':err' => $errorMsg, ':resp' => $errorMsg, ':qid' => $item->queue_id]);
                    } catch (Throwable $t) {
                        $db->prepare("UPDATE campaign_email_queue 
                                      SET status = 'failed', attempts = :att, last_error = :err, locked_at = NULL 
                                      WHERE queue_id = :qid")
                           ->execute([':att' => $newAttempts, ':err' => $errorMsg, ':qid' => $item->queue_id]);
                    }

                    $db->prepare("UPDATE campaign_recipients 
                                  SET status = 'failed', bounce_reason = :err 
                                  WHERE recipient_id = :rid")
                       ->execute([':err' => $errorMsg, ':rid' => $item->recipient_id]);
                }
            }
        } catch (Throwable $itemErr) {
            $stats['failed']++;
            $errorMsg = $itemErr->getMessage();
            $stats['last_error'] = $errorMsg;
            $db->prepare("UPDATE campaign_email_queue SET status = 'failed', last_error = :err, locked_at = NULL, locked_by = NULL WHERE queue_id = :qid")
               ->execute([':err' => $errorMsg, ':qid' => $item->queue_id]);
        }

        if ($delayMicroseconds > 0) {
            usleep($delayMicroseconds);
        }
    }

    // =========================================================================
    // DEDICATED TRANSACTIONAL EMAIL QUEUE (ISOLATED FROM MARKETING BURSTS)
    // =========================================================================

    /**
     * Enqueue a transactional email into the isolated transactional_email_queue table
     * with idempotency protection and 'transactional-emails' Configuration Set.
     */
    public static function enqueueTransactionalEmail(array $msg): array {
        $toEmail = strtolower(trim((string)($msg['to_email'] ?? '')));
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'error' => 'Invalid recipient email address'];
        }

        // Prevent sending to previously hard-bounced / complained recipients
        if (class_exists('EmailRouterService')) {
            $elig = EmailRouterService::evaluateEligibility([
                'email' => $toEmail,
                'category' => 'transactional',
                'from_email' => $msg['from_email'] ?? ''
            ]);
            if (!$elig['eligible']) {
                return ['success' => false, 'error' => implode('; ', $elig['reasons'])];
            }
        }

        $db = Database::getInstance()->getConnection();
        $idemKey = !empty($msg['idempotency_key']) ? substr(trim((string)$msg['idempotency_key']), 0, 64) : null;

        if ($idemKey !== null) {
            try {
                $dupStmt = $db->prepare("SELECT tx_queue_id, status FROM transactional_email_queue WHERE idempotency_key = :k LIMIT 1");
                $dupStmt->execute([':k' => $idemKey]);
                $existing = $dupStmt->fetch(PDO::FETCH_ASSOC);
                if ($existing) {
                    return ['success' => true, 'tx_queue_id' => (int)$existing['tx_queue_id'], 'duplicate_prevented' => true];
                }
            } catch (Throwable $e) {}
        }

        $fromEmail = trim((string)($msg['from_email'] ?? 'accounts@axioraglobalsolutions.com'));
        $stmt = $db->prepare("INSERT INTO transactional_email_queue
            (to_email, to_name, from_email, from_name, reply_to, subject, html_body, text_body, ses_configuration_set, idempotency_key, priority)
            VALUES (:to, :toname, :from, :fromname, :reply, :subj, :html, :txt, :cset, :idem, :prio)");
        $stmt->execute([
            ':to'       => $toEmail,
            ':toname'   => trim((string)($msg['to_name'] ?? '')) ?: null,
            ':from'     => $fromEmail,
            ':fromname' => trim((string)($msg['from_name'] ?? 'Axiora Global Solutions')),
            ':reply'    => trim((string)($msg['reply_to'] ?? '')) ?: $fromEmail,
            ':subj'     => (string)($msg['subject'] ?? 'Notification'),
            ':html'     => (string)($msg['html_body'] ?? ''),
            ':txt'      => (string)($msg['text_body'] ?? strip_tags((string)($msg['html_body'] ?? ''))),
            ':cset'     => 'transactional-emails',
            ':idem'     => $idemKey,
            ':prio'     => (int)($msg['priority'] ?? 1)
        ]);

        return ['success' => true, 'tx_queue_id' => (int)$db->lastInsertId(), 'duplicate_prevented' => false];
    }

    /**
     * Dispatch pending transactional queue items immediately (zero 120s marketing pacing).
     */
    public static function processTransactionalQueue(int $batchSize = 25, ?string $workerId = null): array {
        $worker = $workerId ?: ('tx_worker_' . getmypid());
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

        $stats = ['processed' => 0, 'sent' => 0, 'failed' => 0];

        try {
            $sel = $db->prepare("SELECT * FROM transactional_email_queue WHERE status = 'pending' AND scheduled_at <= {$nowSql} ORDER BY priority ASC, tx_queue_id ASC LIMIT :lim");
            $sel->bindValue(':lim', max(1, $batchSize), PDO::PARAM_INT);
            $sel->execute();
            $rows = $sel->fetchAll(PDO::FETCH_OBJ) ?: [];
        } catch (Throwable $e) {
            return $stats;
        }

        if (empty($rows)) {
            return $stats;
        }

        if (!class_exists('EmailService')) {
            require_once (defined('APPROOT') ? APPROOT : dirname(__DIR__)) . '/services/EmailService.php';
        }

        $mailer = MailerFactory::getAdapter();
        foreach ($rows as $row) {
            // Atomic claim per row
            $claim = $db->prepare("UPDATE transactional_email_queue SET status = 'processing', locked_at = {$nowSql}, locked_by = :w WHERE tx_queue_id = :id AND status = 'pending'");
            $claim->execute([':w' => $worker, ':id' => $row->tx_queue_id]);
            if ($claim->rowCount() === 0) {
                continue;
            }

            $stats['processed']++;
            $headers = [];
            if ($mailer instanceof SesAdapter) {
                $headers['X-SES-CONFIGURATION-SET'] = $row->ses_configuration_set ?: 'transactional-emails';
                $headers['X-SES-MESSAGE-TAGS'] = 'category=transactional';
            }

            // Use Mock/SesAdapter when non-SMTP or test harness active; otherwise EmailService::getConfig() (Corporate SMTP)
            $useAdapter = (!($mailer instanceof SmtpAdapter));
            if ($useAdapter) {
                $res = $mailer->send([
                    'to'         => $row->to_email,
                    'to_name'    => $row->to_name ?? '',
                    'from_email' => $row->from_email,
                    'from_name'  => $row->from_name ?? 'Axiora Global Solutions',
                    'reply_to'   => $row->reply_to ?: $row->from_email,
                    'subject'    => $row->subject,
                    'html'       => $row->html_body,
                    'text'       => $row->text_body ?? strip_tags($row->html_body),
                    'headers'    => $headers
                ]);
                $ok = $res->isSuccess();
                $errMsg = $res->getErrorMessage();
                $isTransient = $res->isTransient();
                $msgId = $res->getMessageId();
            } else {
                $cfg = EmailService::getConfig();
                $cfg['from_address'] = $row->from_email;
                $cfg['from_name'] = $row->from_name ?: ($cfg['from_name'] ?? 'Axiora Global Solutions');
                $cfg['reply_to'] = $row->reply_to ?: $row->from_email;
                $cfg['custom_headers'] = $headers;
                $sendRes = EmailService::send($row->to_email, $row->to_name ?? '', $row->subject, $row->html_body, $row->text_body ?? '', [], $cfg);
                $ok = !empty($sendRes['success']);
                $errMsg = (string)($sendRes['error'] ?? 'Transactional dispatch failed');
                $isTransient = SmtpAdapter::isTransientSmtpError($errMsg);
                $msgId = $sendRes['message_id'] ?? ('tx-' . bin2hex(random_bytes(8)));
            }

            if ($ok) {
                $stats['sent']++;
                $db->prepare("UPDATE transactional_email_queue SET status = 'sent', dispatched_at = {$nowSql}, provider_message_id = :mid, locked_at = NULL, locked_by = NULL WHERE tx_queue_id = :id")
                   ->execute([':mid' => $msgId, ':id' => $row->tx_queue_id]);
                try {
                    $rdom = strtolower(trim((string)substr(strrchr($row->to_email, '@') ?: '', 1)));
                    $fdom = strtolower(trim((string)substr(strrchr($row->from_email, '@') ?: '', 1)));
                    $db->prepare("INSERT INTO ses_event_logs (event_type, queue_channel, domain_name, recipient_email, recipient_domain, provider_message_id, ses_configuration_set)
                                  VALUES ('Send', 'transactional', :dom, :rem, :rdom, :pmid, :cset)")
                       ->execute([':dom' => $fdom, ':rem' => $row->to_email, ':rdom' => $rdom, ':pmid' => $msgId, ':cset' => $row->ses_configuration_set ?: 'transactional-emails']);
                } catch (Throwable $e) {}
            } else {
                $stats['failed']++;
                $nextAttempts = (int)$row->attempts + 1;
                if ($isTransient && $nextAttempts < (int)$row->max_attempts) {
                    $delayMin = match ($nextAttempts) { 1 => 2, 2 => 10, default => 30 };
                    $nextSched = ($driver === 'sqlite') ? date('Y-m-d H:i:s', strtotime("+{$delayMin} minutes")) : gmdate('Y-m-d H:i:s', strtotime("+{$delayMin} minutes"));
                    $db->prepare("UPDATE transactional_email_queue SET status = 'pending', attempts = :att, scheduled_at = :sched, last_error = :err, locked_at = NULL WHERE tx_queue_id = :id")
                       ->execute([':att' => $nextAttempts, ':sched' => $nextSched, ':err' => $errMsg, ':id' => $row->tx_queue_id]);
                } else {
                    $db->prepare("UPDATE transactional_email_queue SET status = 'failed', attempts = :att, last_error = :err, locked_at = NULL WHERE tx_queue_id = :id")
                       ->execute([':att' => $nextAttempts, ':err' => $errMsg, ':id' => $row->tx_queue_id]);
                }
            }
        }

        return $stats;
    }
}

