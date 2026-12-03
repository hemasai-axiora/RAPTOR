<?php
/**
 * Raptor CRM - Campaign Analytics V3 Actions Service (Phase 3)
 *
 * Strictly governed by `analytics_v3_actions_enabled` (default OFF).
 * Every mutating action operates ONLY on the explicitly targeted campaign ID
 * and writes a structured `campaign_audit_log` record.
 */

class CampaignAnalyticsV3Service {

    /**
     * Check whether Analytics V3 Actions are enabled in `settings` (default OFF).
     */
    public static function isV3Enabled(?PDO $pdo = null): bool {
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = 'analytics_v3_actions_enabled' LIMIT 1");
            $stmt->execute();
            $val = strtolower(trim((string)$stmt->fetchColumn()));
            return in_array($val, ['1', 'true', 'yes', 'on'], true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Load paginated audit logs cleanly through CampaignAudit.
     */
    public static function getAuditLogPage(array $filters = [], int $page = 1, int $perPage = 50, ?PDO $pdo = null): array {
        if (!class_exists('CampaignAudit')) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }
        return CampaignAudit::getAuditLogs($filters, $page, $perPage, $pdo);
    }

    /**
     * Count exact affected queued/unsent emails for confirmation dialogs (SELECT-only, indexed by campaign_id).
     */
    public static function getCampaignActionImpact(int $campaignId, ?PDO $pdo = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.'];
        }
        $db = $pdo ?: Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT campaign_id, name, status FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
        $stmt->execute([':cid' => $campaignId]);
        $camp = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }

        $pendingQueueCount = 0;
        $unsentRecipientCount = 0;
        try {
            $qStmt = $db->prepare("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = :cid AND status IN ('pending', 'processing')");
            $qStmt->execute([':cid' => $campaignId]);
            $pendingQueueCount = (int)$qStmt->fetchColumn();
        } catch (Throwable $e) {}

        try {
            $rStmt = $db->prepare("SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = :cid AND status = 'queued'");
            $rStmt->execute([':cid' => $campaignId]);
            $unsentRecipientCount = (int)$rStmt->fetchColumn();
        } catch (Throwable $e) {}

        return [
            'success'                => true,
            'campaign_id'            => (int)$camp->campaign_id,
            'name'                   => (string)$camp->name,
            'status'                 => (string)$camp->status,
            'pending_queue_count'    => $pendingQueueCount,
            'unsent_recipient_count' => max($pendingQueueCount, $unsentRecipientCount),
        ];
    }

    /**
     * Item 2a: Pause only the selected campaign (`queued` or `sending`). Keeps queued rows untouched.
     */
    public static function pauseSelectedCampaign(int $campaignId, ?int $userId = null, string $reason = '', ?PDO $pdo = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.', 'affected_count' => 0];
        }
        $db = $pdo ?: Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT campaign_id, name, status FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
        $stmt->execute([':cid' => $campaignId]);
        $camp = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.', 'affected_count' => 0];
        }
        if (!in_array((string)$camp->status, ['queued', 'sending'], true)) {
            return [
                'success'        => false,
                'error'          => "Campaign cannot be paused because its current status is '" . $camp->status . "'.",
                'affected_count' => 0
            ];
        }

        $qCntStmt = $db->prepare("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = :cid AND status IN ('pending', 'processing')");
        $qCntStmt->execute([':cid' => $campaignId]);
        $affectedCount = (int)$qCntStmt->fetchColumn();

        $cleanReason = trim($reason) !== '' ? substr(trim($reason), 0, 250) : 'Paused from Campaign Analytics V3';

        try {
            $db->beginTransaction();
            $up = $db->prepare("UPDATE campaigns_broadcast SET status = 'paused', paused_reason = :reason WHERE campaign_id = :cid AND status IN ('queued', 'sending')");
            $up->execute([':reason' => $cleanReason, ':cid' => $campaignId]);
            if ($up->rowCount() === 0) {
                $db->rollBack();
                return ['success' => false, 'error' => 'Campaign state changed concurrently; pause was not applied.', 'affected_count' => 0];
            }
            $db->commit();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'paused', $campaignId, 'campaign', $campaignId, $affectedCount, [
                    'reason' => $cleanReason,
                    'previous_status' => $camp->status,
                ]);
            }

            return [
                'success'        => true,
                'campaign_id'    => $campaignId,
                'affected_count' => $affectedCount,
                'message'        => "Campaign paused cleanly. {$affectedCount} pending emails remain paused in queue."
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => 'Failed to pause campaign: ' . $e->getMessage(), 'affected_count' => 0];
        }
    }

    /**
     * Item 2b: Resume only the selected paused campaign using existing status & scheduler logic.
     * Does NOT send inline during HTTP request and NEVER re-sends already-sent recipients.
     */
    public static function resumeSelectedCampaign(int $campaignId, ?int $userId = null, ?PDO $pdo = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.', 'affected_count' => 0];
        }
        $db = $pdo ?: Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT campaign_id, name, status FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
        $stmt->execute([':cid' => $campaignId]);
        $camp = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.', 'affected_count' => 0];
        }
        if ((string)$camp->status !== 'paused') {
            return [
                'success'        => false,
                'error'          => "Campaign cannot be resumed because its current status is '" . $camp->status . "'.",
                'affected_count' => 0
            ];
        }

        $qCntStmt = $db->prepare("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = :cid AND status = 'pending'");
        $qCntStmt->execute([':cid' => $campaignId]);
        $pendingCount = (int)$qCntStmt->fetchColumn();

        if (!class_exists('CampaignBroadcast')) {
            return ['success' => false, 'error' => 'CampaignBroadcast model unavailable.', 'affected_count' => 0];
        }
        $bModel = new CampaignBroadcast();
        $res = $bModel->resumeCampaign($campaignId, $userId);
        if (empty($res['success'])) {
            return ['success' => false, 'error' => $res['error'] ?? 'Failed to resume campaign.', 'affected_count' => 0];
        }

        if (class_exists('CampaignAudit')) {
            CampaignAudit::recordAction($userId, 'resumed', $campaignId, 'campaign', $campaignId, $pendingCount, [
                'pending_requeued' => $pendingCount,
            ]);
        }

        return [
            'success'        => true,
            'campaign_id'    => $campaignId,
            'affected_count' => $pendingCount,
            'message'        => "Campaign resumed cleanly. {$pendingCount} unsent emails will be processed by the normal worker."
        ];
    }

    /**
     * Item 2c: Cancel only the selected campaign with strict typed confirmation.
     * Marks unsent queue items as 'cancelled' and records unsent recipients in `campaign_recipient_cancellations`
     * without deleting any rows or locking/altering `campaign_recipients`.
     */
    public static function cancelSelectedCampaign(int $campaignId, ?int $userId = null, string $typedConfirm = '', ?PDO $pdo = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.', 'affected_count' => 0];
        }
        $db = $pdo ?: Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT campaign_id, name, status FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
        $stmt->execute([':cid' => $campaignId]);
        $camp = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.', 'affected_count' => 0];
        }

        if (!in_array((string)$camp->status, ['draft', 'scheduled', 'queued', 'sending', 'paused'], true)) {
            return [
                'success'        => false,
                'error'          => "Campaign cannot be cancelled because its current status is '" . $camp->status . "'.",
                'affected_count' => 0
            ];
        }

        $confirm = trim($typedConfirm);
        $validConfirm = ($confirm === 'CANCEL' || ($camp->name !== '' && $confirm === trim((string)$camp->name)));
        if (!$validConfirm) {
            return [
                'success'        => false,
                'error'          => "Typed confirmation failed. Type CANCEL or the exact campaign name to cancel.",
                'affected_count' => 0
            ];
        }

        try {
            $db->beginTransaction();

            $upCamp = $db->prepare("UPDATE campaigns_broadcast
                                    SET status = 'cancelled', paused_reason = 'Cancelled by administrator'
                                    WHERE campaign_id = :cid AND status IN ('draft', 'scheduled', 'queued', 'sending', 'paused')");
            $upCamp->execute([':cid' => $campaignId]);
            if ($upCamp->rowCount() === 0) {
                $db->rollBack();
                return ['success' => false, 'error' => 'Campaign status changed concurrently; cancel aborted.', 'affected_count' => 0];
            }

            $qStmt = $db->prepare("UPDATE campaign_email_queue
                                   SET status = 'cancelled', last_error = 'Campaign cancelled by user', locked_at = NULL, locked_by = NULL
                                   WHERE campaign_id = :cid AND status IN ('pending', 'processing')");
            $qStmt->execute([':cid' => $campaignId]);
            $cancelledQueueCount = (int)$qStmt->rowCount();

            $cancelledRecipCount = 0;
            try {
                $unsentStmt = $db->prepare("SELECT recipient_id FROM campaign_recipients WHERE campaign_id = :cid AND status = 'queued'");
                $unsentStmt->execute([':cid' => $campaignId]);
                $unsentIds = $unsentStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

                if (!empty($unsentIds)) {
                    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $insSql = ($driver === 'sqlite')
                        ? "INSERT OR IGNORE INTO campaign_recipient_cancellations (recipient_id, campaign_id, cancelled_by) VALUES (:rid, :cid, :uid)"
                        : "INSERT IGNORE INTO campaign_recipient_cancellations (recipient_id, campaign_id, cancelled_by) VALUES (:rid, :cid, :uid)";
                    $ins = $db->prepare($insSql);
                    foreach ($unsentIds as $rid) {
                        $ins->execute([':rid' => (int)$rid, ':cid' => $campaignId, ':uid' => $userId]);
                        $cancelledRecipCount++;
                    }
                }
            } catch (Throwable $crcErr) {
                // Table may be absent before Migration 0094
            }

            $affectedCount = max($cancelledQueueCount, $cancelledRecipCount);
            $db->commit();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'cancelled', $campaignId, 'campaign', $campaignId, $affectedCount, [
                    'cancelled_queue_rows'     => $cancelledQueueCount,
                    'cancelled_recipient_rows' => $cancelledRecipCount,
                    'previous_status'          => $camp->status,
                ]);
            }

            return [
                'success'        => true,
                'campaign_id'    => $campaignId,
                'affected_count' => $affectedCount,
                'message'        => "Campaign cancelled cleanly. {$affectedCount} unsent recipients marked cancelled (all records preserved)."
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => 'Failed to cancel campaign: ' . $e->getMessage(), 'affected_count' => 0];
        }
    }

    /**
     * Item 3a: Preview failed recipients grouped by failure reason and exact eligible/skipped counts.
     */
    public static function getRetryFailedPreview(int $campaignId, bool $includeAlreadyRetried = false, ?PDO $pdo = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $cls = self::classifyFailedRecipients($db, $campaignId, $includeAlreadyRetried);
            if (empty($cls['success'])) {
                return $cls;
            }
            return [
                'success'                 => true,
                'campaign_id'             => $cls['campaign_id'],
                'name'                    => $cls['name'],
                'status'                  => $cls['status'],
                'can_retry'               => $cls['can_retry'],
                'blocked_reason'          => $cls['blocked_reason'],
                'total_failed'            => $cls['total_failed'],
                'eligible_count'          => count($cls['eligible']),
                'skipped_total'           => $cls['skipped_total'],
                'skipped_breakdown'       => $cls['skipped_breakdown'],
                'failure_reasons'         => $cls['failure_reasons'],
                'include_already_retried' => $includeAlreadyRetried,
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Unable to load failed recipients preview: ' . $e->getMessage()];
        }
    }

    /**
     * Item 3b: Re-queue eligible failed recipients of the selected campaign through the normal queue.
     * Enforces campaign status, suppression/bounce/complaint exclusions, duplicate-send guards,
     * 1-retry default limit (unless explicitly re-confirmed), transaction atomicity, and audit logging.
     * Does NOT invoke inline sending workers; normal cron pacing/rate limits remain authoritative.
     */
    public static function retryFailedRecipients(
        int $campaignId,
        ?int $userId = null,
        bool $includeAlreadyRetried = false,
        bool $confirmRepeatRetry = false,
        ?PDO $pdo = null
    ): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.', 'affected_count' => 0];
        }
        if ($includeAlreadyRetried && !$confirmRepeatRetry) {
            return [
                'success'        => false,
                'error'          => 'Retrying recipients beyond the 1-retry limit requires explicit secondary confirmation.',
                'affected_count' => 0,
            ];
        }

        $db = $pdo ?: Database::getInstance()->getConnection();

        try {
            $cls = self::classifyFailedRecipients($db, $campaignId, $includeAlreadyRetried);
            if (empty($cls['success'])) {
                return array_merge($cls, ['affected_count' => 0]);
            }
            if (empty($cls['can_retry'])) {
                return [
                    'success'        => false,
                    'error'          => $cls['blocked_reason'] ?: 'Campaign status does not permit retrying failed recipients.',
                    'affected_count' => 0,
                    'skipped_total'  => $cls['skipped_total'],
                    'skipped_breakdown' => $cls['skipped_breakdown'],
                    'failure_reasons' => $cls['failure_reasons'],
                ];
            }

            $eligible = $cls['eligible'];
            if (empty($eligible)) {
                return [
                    'success'           => false,
                    'error'             => 'No eligible failed recipients to retry after applying suppression, bounce, complaint, duplicate, and retry-limit checks.',
                    'affected_count'    => 0,
                    'skipped_total'     => $cls['skipped_total'],
                    'skipped_breakdown' => $cls['skipped_breakdown'],
                    'failure_reasons'   => $cls['failure_reasons'],
                ];
            }

            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
            $hasRetriesTable = self::tableExists($db, 'campaign_recipient_retries');

            $db->beginTransaction();

            $updRecip = $db->prepare("UPDATE campaign_recipients
                                      SET status = 'queued', bounce_reason = NULL
                                      WHERE recipient_id = :rid AND campaign_id = :cid AND status = 'failed'");
            $chkActiveQ = $db->prepare("SELECT COUNT(*) FROM campaign_email_queue
                                        WHERE campaign_id = :cid AND recipient_id = :rid AND status IN ('pending', 'processing', 'sent')");
            $updQ = $db->prepare("UPDATE campaign_email_queue
                                  SET status = 'pending', attempts = 0, scheduled_at = {$nowSql}, locked_at = NULL, locked_by = NULL,
                                      last_error = NULL
                                  WHERE queue_id = :qid AND status IN ('failed', 'cancelled')");
            $insQ = $db->prepare("INSERT INTO campaign_email_queue
                                  (campaign_id, recipient_id, status, priority, attempts, max_attempts, scheduled_at)
                                  VALUES (:cid, :rid, 'pending', 10, 0, 3, {$nowSql})");

            $retryUpsertStmt = null;
            if ($hasRetriesTable) {
                $retrySql = ($driver === 'sqlite')
                    ? "INSERT INTO campaign_recipient_retries (campaign_id, recipient_id, retry_count, last_retried_by, last_retried_at, last_failure_reason)
                       VALUES (:cid, :rid, 1, :uid, {$nowSql}, :reason)
                       ON CONFLICT(campaign_id, recipient_id) DO UPDATE SET
                           retry_count = campaign_recipient_retries.retry_count + 1,
                           last_retried_by = excluded.last_retried_by,
                           last_retried_at = {$nowSql},
                           last_failure_reason = excluded.last_failure_reason"
                    : "INSERT INTO campaign_recipient_retries (campaign_id, recipient_id, retry_count, last_retried_by, last_retried_at, last_failure_reason)
                       VALUES (:cid, :rid, 1, :uid, {$nowSql}, :reason)
                       ON DUPLICATE KEY UPDATE
                           retry_count = retry_count + 1,
                           last_retried_by = VALUES(last_retried_by),
                           last_retried_at = {$nowSql},
                           last_failure_reason = VALUES(last_failure_reason)";
                $retryUpsertStmt = $db->prepare($retrySql);
            }

            $retriedCount = 0;
            $duplicatePrevented = 0;

            foreach ($eligible as $cand) {
                $rid = (int)$cand['recipient_id'];

                // Concurrency + idempotency double-check: never enqueue if an active/sent row exists
                $chkActiveQ->execute([':cid' => $campaignId, ':rid' => $rid]);
                if ((int)$chkActiveQ->fetchColumn() > 0) {
                    $duplicatePrevented++;
                    continue;
                }

                $updRecip->execute([':rid' => $rid, ':cid' => $campaignId]);
                if ($updRecip->rowCount() === 0) {
                    continue;
                }

                $qRequeued = false;
                if (!empty($cand['latest_queue_id'])) {
                    $updQ->execute([':qid' => (int)$cand['latest_queue_id']]);
                    $qRequeued = ($updQ->rowCount() > 0);
                }
                if (!$qRequeued) {
                    $insQ->execute([':cid' => $campaignId, ':rid' => $rid]);
                }

                if ($retryUpsertStmt) {
                    $retryUpsertStmt->execute([
                        ':cid'    => $campaignId,
                        ':rid'    => $rid,
                        ':uid'    => $userId,
                        ':reason' => substr((string)$cand['reason'], 0, 250),
                    ]);
                }

                $retriedCount++;
            }

            if ($retriedCount === 0) {
                $db->rollBack();
                return [
                    'success'           => false,
                    'error'             => 'No failed recipients were re-queued (concurrent update or duplicate guard prevented dispatch).',
                    'affected_count'    => 0,
                    'skipped_total'     => $cls['skipped_total'] + $duplicatePrevented,
                    'skipped_breakdown' => $cls['skipped_breakdown'],
                    'failure_reasons'   => $cls['failure_reasons'],
                ];
            }

            // Re-open completed or failed campaign to 'queued' so the normal worker picks it up; preserve 'paused' or active states.
            $campStatusLower = strtolower((string)$cls['status']);
            if (in_array($campStatusLower, ['completed', 'failed'], true)) {
                $db->prepare("UPDATE campaigns_broadcast
                              SET status = 'queued', completed_at = NULL, paused_reason = NULL
                              WHERE campaign_id = :cid AND status IN ('completed', 'failed')")
                   ->execute([':cid' => $campaignId]);
            }

            $db->commit();
            self::invalidateCampaignV2Cache($db, $campaignId);

            $skippedSummary = $cls['skipped_breakdown'];
            if ($duplicatePrevented > 0) {
                $skippedSummary['already_queued_or_sent'] = ($skippedSummary['already_queued_or_sent'] ?? 0) + $duplicatePrevented;
            }
            $totalSkippedFinal = array_sum($skippedSummary);

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'retried', $campaignId, 'campaign', $campaignId, $retriedCount, [
                    'retried_count'           => $retriedCount,
                    'skipped_total'           => $totalSkippedFinal,
                    'skipped_breakdown'       => $skippedSummary,
                    'include_already_retried' => $includeAlreadyRetried,
                    'previous_status'         => $cls['status'],
                ]);
            }

            return [
                'success'           => true,
                'campaign_id'       => $campaignId,
                'affected_count'    => $retriedCount,
                'skipped_total'     => $totalSkippedFinal,
                'skipped_breakdown' => $skippedSummary,
                'failure_reasons'   => $cls['failure_reasons'],
                'message'           => "Re-queued {$retriedCount} failed email(s) via normal pacing queue ({$totalSkippedFinal} skipped).",
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => 'Failed to retry emails: ' . $e->getMessage(), 'affected_count' => 0];
        }
    }

    /**
     * Classify failed recipients of a single campaign into eligible vs safety/limit exclusions.
     * Read-only (SELECT only) and chunked to stay compatible with both SQLite and MySQL bind limits.
     */
    private static function classifyFailedRecipients(PDO $db, int $campaignId, bool $includeAlreadyRetried): array {
        $stmt = $db->prepare("SELECT campaign_id, name, status FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
        $stmt->execute([':cid' => $campaignId]);
        $camp = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }

        $campStatus = strtolower((string)$camp->status);
        $canRetry = !in_array($campStatus, ['draft', 'cancelled'], true);
        $blockedReason = $canRetry ? null : "Cannot retry failed emails while campaign status is '{$camp->status}'.";

        $recStmt = $db->prepare("SELECT r.recipient_id, r.email, r.bounce_type, r.bounce_reason,
                                        LOWER(COALESCE(cnt.status, '')) AS contact_status
                                 FROM campaign_recipients r
                                 LEFT JOIN campaign_contacts cnt ON r.contact_id = cnt.contact_id
                                 WHERE r.campaign_id = :cid AND r.status = 'failed'
                                 ORDER BY r.recipient_id ASC
                                 LIMIT 10000");
        $recStmt->execute([':cid' => $campaignId]);
        $failedRows = $recStmt->fetchAll(PDO::FETCH_OBJ) ?: [];

        $skippedBreakdown = [
            'global_suppression'     => 0,
            'hard_bounce'            => 0,
            'complained'             => 0,
            'already_retried'        => 0,
            'already_queued_or_sent' => 0,
            'cancelled'              => 0,
        ];

        if (empty($failedRows)) {
            return [
                'success'           => true,
                'campaign_id'       => (int)$camp->campaign_id,
                'name'              => (string)$camp->name,
                'status'            => (string)$camp->status,
                'can_retry'         => $canRetry,
                'blocked_reason'    => $blockedReason,
                'total_failed'      => 0,
                'eligible'          => [],
                'skipped_total'     => 0,
                'skipped_breakdown' => $skippedBreakdown,
                'failure_reasons'   => [],
            ];
        }

        $rids = [];
        $emailsMap = [];
        foreach ($failedRows as $fr) {
            $rids[] = (int)$fr->recipient_id;
            $em = strtolower(trim((string)$fr->email));
            if ($em !== '') {
                $emailsMap[$em] = true;
            }
        }
        $uniqueEmails = array_keys($emailsMap);

        // 1. Batch-load queue state per recipient_id (latest queue row + any active/sent safeguard)
        $activeQueueMap = [];
        $latestFailedQueueMap = [];
        foreach (array_chunk($rids, 400) as $ridChunk) {
            $ph = implode(',', array_fill(0, count($ridChunk), '?'));
            $qStmt = $db->prepare("SELECT queue_id, recipient_id, status, last_error
                                   FROM campaign_email_queue
                                   WHERE campaign_id = ? AND recipient_id IN ({$ph})
                                   ORDER BY queue_id DESC");
            $qStmt->execute(array_merge([$campaignId], $ridChunk));
            foreach ($qStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $qr) {
                $qRid = (int)$qr->recipient_id;
                $qSt = strtolower((string)$qr->status);
                if (in_array($qSt, ['pending', 'processing', 'sent'], true)) {
                    $activeQueueMap[$qRid] = true;
                }
                if (!isset($latestFailedQueueMap[$qRid]) && in_array($qSt, ['failed', 'cancelled'], true)) {
                    $latestFailedQueueMap[$qRid] = $qr;
                }
            }
        }

        // 2. Batch-load cancellations (Item 2 table) and prior manual retries (Item 3 table)
        $cancelledMap = [];
        if (self::tableExists($db, 'campaign_recipient_cancellations')) {
            foreach (array_chunk($rids, 400) as $ridChunk) {
                $ph = implode(',', array_fill(0, count($ridChunk), '?'));
                $cStmt = $db->prepare("SELECT recipient_id FROM campaign_recipient_cancellations WHERE campaign_id = ? AND recipient_id IN ({$ph})");
                $cStmt->execute(array_merge([$campaignId], $ridChunk));
                foreach ($cStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $crid) {
                    $cancelledMap[(int)$crid] = true;
                }
            }
        }

        $retryCountMap = [];
        if (self::tableExists($db, 'campaign_recipient_retries')) {
            foreach (array_chunk($rids, 400) as $ridChunk) {
                $ph = implode(',', array_fill(0, count($ridChunk), '?'));
                $rtStmt = $db->prepare("SELECT recipient_id, retry_count FROM campaign_recipient_retries WHERE campaign_id = ? AND recipient_id IN ({$ph})");
                $rtStmt->execute(array_merge([$campaignId], $ridChunk));
                foreach ($rtStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $rtr) {
                    $retryCountMap[(int)$rtr->recipient_id] = (int)$rtr->retry_count;
                }
            }
        }

        // 3. Batch-load Global Suppression list + SES/Event hard-bounce & complaint telemetry
        $suppressedReasonMap = [];
        if (!empty($uniqueEmails) && self::tableExists($db, 'campaign_suppressions')) {
            foreach (array_chunk($uniqueEmails, 400) as $emChunk) {
                $ph = implode(',', array_fill(0, count($emChunk), '?'));
                $sStmt = $db->prepare("SELECT LOWER(TRIM(email)) AS em, reason FROM campaign_suppressions WHERE LOWER(TRIM(email)) IN ({$ph})");
                $sStmt->execute($emChunk);
                foreach ($sStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $sr) {
                    $suppressedReasonMap[(string)$sr->em] = strtolower((string)$sr->reason);
                }
            }
        }

        $sesHardBounceMap = [];
        $sesComplaintMap = [];
        if (!empty($uniqueEmails) && self::tableExists($db, 'ses_event_logs')) {
            foreach (array_chunk($uniqueEmails, 400) as $emChunk) {
                $ph = implode(',', array_fill(0, count($emChunk), '?'));
                $seStmt = $db->prepare("SELECT LOWER(TRIM(recipient_email)) AS em, event_type
                                        FROM ses_event_logs
                                        WHERE LOWER(TRIM(recipient_email)) IN ({$ph})
                                          AND event_type IN ('HardBounce', 'Complaint')");
                $seStmt->execute($emChunk);
                foreach ($seStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $ser) {
                    if ($ser->event_type === 'HardBounce') {
                        $sesHardBounceMap[(string)$ser->em] = true;
                    } elseif ($ser->event_type === 'Complaint') {
                        $sesComplaintMap[(string)$ser->em] = true;
                    }
                }
            }
        }

        $evHardBounceMap = [];
        $evComplaintMap = [];
        if (self::tableExists($db, 'campaign_email_events')) {
            foreach (array_chunk($rids, 400) as $ridChunk) {
                $ph = implode(',', array_fill(0, count($ridChunk), '?'));
                $evStmt = $db->prepare("SELECT recipient_id, event_type
                                        FROM campaign_email_events
                                        WHERE recipient_id IN ({$ph})
                                          AND event_type IN ('hard_bounce', 'complaint')");
                $evStmt->execute($ridChunk);
                foreach ($evStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $evr) {
                    if ($evr->event_type === 'hard_bounce') {
                        $evHardBounceMap[(int)$evr->recipient_id] = true;
                    } elseif ($evr->event_type === 'complaint') {
                        $evComplaintMap[(int)$evr->recipient_id] = true;
                    }
                }
            }
        }

        // 4. Classify each failed recipient and aggregate failure reasons
        $eligible = [];
        $reasonGroups = [];

        foreach ($failedRows as $fr) {
            $rid = (int)$fr->recipient_id;
            $em = strtolower(trim((string)$fr->email));
            $qRow = $latestFailedQueueMap[$rid] ?? null;

            $rawReason = trim((string)($qRow->last_error ?? ''));
            if ($rawReason === '') {
                $rawReason = trim((string)($fr->bounce_reason ?? ''));
            }
            if ($rawReason === '') {
                $rawReason = 'Unknown failure reason';
            }
            $reasonKey = strlen($rawReason) > 160 ? substr($rawReason, 0, 157) . '...' : $rawReason;

            if (!isset($reasonGroups[$reasonKey])) {
                $reasonGroups[$reasonKey] = [
                    'reason'         => $reasonKey,
                    'count'          => 0,
                    'eligible_count' => 0,
                    'skipped_count'  => 0,
                ];
            }
            $reasonGroups[$reasonKey]['count']++;

            $suppReason = $suppressedReasonMap[$em] ?? null;
            $isComplained = ($fr->contact_status === 'complained' || isset($sesComplaintMap[$em]) || isset($evComplaintMap[$rid]) || $suppReason === 'spam_complaint');
            $isHardBounce = (strtolower((string)$fr->bounce_type) === 'hard' || $fr->contact_status === 'bounced' || isset($sesHardBounceMap[$em]) || isset($evHardBounceMap[$rid]) || $suppReason === 'hard_bounce');
            $isSuppressed = ($suppReason !== null || $fr->contact_status === 'unsubscribed');

            $skipBucket = null;
            if (isset($cancelledMap[$rid])) {
                $skipBucket = 'cancelled';
            } elseif (isset($activeQueueMap[$rid])) {
                $skipBucket = 'already_queued_or_sent';
            } elseif ($isComplained) {
                $skipBucket = 'complained';
            } elseif ($isHardBounce) {
                $skipBucket = 'hard_bounce';
            } elseif ($isSuppressed) {
                $skipBucket = 'global_suppression';
            } elseif (!$includeAlreadyRetried && ($retryCountMap[$rid] ?? 0) >= 1) {
                $skipBucket = 'already_retried';
            }

            if ($skipBucket !== null) {
                $skippedBreakdown[$skipBucket]++;
                $reasonGroups[$reasonKey]['skipped_count']++;
            } else {
                $reasonGroups[$reasonKey]['eligible_count']++;
                $eligible[] = [
                    'recipient_id'    => $rid,
                    'email'           => $em,
                    'reason'          => $reasonKey,
                    'latest_queue_id' => $qRow ? (int)$qRow->queue_id : null,
                ];
            }
        }

        usort($reasonGroups, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'success'           => true,
            'campaign_id'       => (int)$camp->campaign_id,
            'name'              => (string)$camp->name,
            'status'            => (string)$camp->status,
            'can_retry'         => $canRetry,
            'blocked_reason'    => $blockedReason,
            'total_failed'      => count($failedRows),
            'eligible'          => $eligible,
            'skipped_total'     => array_sum($skippedBreakdown),
            'skipped_breakdown' => $skippedBreakdown,
            'failure_reasons'   => array_values($reasonGroups),
        ];
    }

    /**
     * Item 4a: Preview eligible non-openers for the selected campaign without modifying any data.
     */
    public static function getResendNonOpenersPreview(int $campaignId, ?PDO $pdo = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $cls = self::classifyNonOpenerRecipients($db, $campaignId);
            if (empty($cls['success'])) {
                return $cls;
            }
            return [
                'success'                   => true,
                'campaign_id'               => $cls['campaign_id'],
                'name'                      => $cls['name'],
                'status'                    => $cls['status'],
                'original_subject'          => $cls['original_subject'],
                'can_resend'                => $cls['can_resend'],
                'blocked_reason'            => $cls['blocked_reason'],
                'accuracy_warning'          => 'Apple Mail Privacy Protection (MPP) and security scanners prefetch pixels, which can mark opens inaccurately.',
                'total_original_recipients' => $cls['total_original_recipients'],
                'total_delivered'           => $cls['total_delivered'],
                'total_opened'              => $cls['total_opened'],
                'total_non_openers'         => $cls['total_non_openers'],
                'total_eligible'            => count($cls['eligible']),
                'total_excluded'            => $cls['total_excluded'],
                'excluded_breakdown'        => $cls['excluded_breakdown'],
                'not_delivered_sent_only'   => $cls['not_delivered_sent_only'],
                'eligible_recipients'       => $cls['eligible'],
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Unable to load non-openers preview: ' . $e->getMessage()];
        }
    }

    /**
     * Item 4b: Create a NEW Draft campaign targeting only admin-selected eligible non-openers.
     * Never modifies the original campaign, never touches Global Suppression, and NEVER dispatches inline.
     */
    public static function createNonOpenerResendDraft(
        int $campaignId,
        string $newSubject,
        array $selectedRecipientIds = [],
        ?string $newCampaignName = null,
        ?int $userId = null,
        ?PDO $pdo = null
    ): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.', 'affected_count' => 0];
        }

        $cleanSubject = trim($newSubject);
        if ($cleanSubject === '') {
            return ['success' => false, 'error' => 'A new subject line is required.', 'affected_count' => 0];
        }

        $selectedLookup = [];
        foreach ($selectedRecipientIds as $rawRid) {
            $idVal = (int)$rawRid;
            if ($idVal > 0) {
                $selectedLookup[$idVal] = true;
            }
        }
        if (empty($selectedLookup)) {
            return ['success' => false, 'error' => 'Select at least one eligible non-opener recipient before creating the resend draft.', 'affected_count' => 0];
        }

        $db = $pdo ?: Database::getInstance()->getConnection();

        try {
            $cls = self::classifyNonOpenerRecipients($db, $campaignId);
            if (empty($cls['success'])) {
                return array_merge($cls, ['affected_count' => 0]);
            }
            if (empty($cls['can_resend'])) {
                return [
                    'success'        => false,
                    'error'          => $cls['blocked_reason'] ?: 'Resend to non-openers is not permitted for this campaign state.',
                    'affected_count' => 0,
                ];
            }

            $origCamp = $cls['campaign_row'];
            if (mb_strtolower($cleanSubject) === mb_strtolower(trim((string)($origCamp->subject_a ?? '')))) {
                return [
                    'success'        => false,
                    'error'          => 'The new subject line must differ from the original campaign subject.',
                    'affected_count' => 0,
                ];
            }

            $eligibleByRid = [];
            foreach ($cls['eligible'] as $el) {
                $eligibleByRid[(int)$el['recipient_id']] = $el;
            }

            $chosen = [];
            $seenEmails = [];
            foreach (array_keys($selectedLookup) as $selRid) {
                if (!isset($eligibleByRid[$selRid])) {
                    continue;
                }
                $item = $eligibleByRid[$selRid];
                if ((int)$item['contact_id'] <= 0 || isset($seenEmails[$item['email']])) {
                    continue;
                }
                $seenEmails[$item['email']] = true;
                $chosen[] = $item;
            }

            if (empty($chosen)) {
                return [
                    'success'        => false,
                    'error'          => 'None of the selected recipients remain eligible (they may be opened, suppressed, unsubscribed, bounced, complained, or already resent).',
                    'affected_count' => 0,
                ];
            }

            if (!class_exists('CampaignBroadcast')) {
                return ['success' => false, 'error' => 'CampaignBroadcast model unavailable.', 'affected_count' => 0];
            }

            $cleanName = trim((string)$newCampaignName);
            if ($cleanName === '') {
                $cleanName = 'Resend (Non-Openers): ' . substr((string)$origCamp->name, 0, 115);
            } else {
                $cleanName = substr($cleanName, 0, 150);
            }

            $hasResendRecipTbl = self::tableExists($db, 'campaign_resend_recipients');
            $hasResendCampTbl = self::tableExists($db, 'campaign_resend_campaigns');
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

            $db->beginTransaction();

            // Re-verify inside transaction that no concurrent resend claimed any selected recipient
            if ($hasResendRecipTbl) {
                $dupChk = $db->prepare("SELECT 1 FROM campaign_resend_recipients crr
                                        LEFT JOIN campaigns_broadcast cb ON cb.campaign_id = crr.target_campaign_id
                                        WHERE crr.source_campaign_id = :scid
                                          AND (crr.source_recipient_id = :srid OR LOWER(TRIM(crr.email)) = :email)
                                          AND crr.status != 'cancelled'
                                          AND COALESCE(cb.status, 'draft') != 'cancelled'
                                        LIMIT 1");
                foreach ($chosen as $cItem) {
                    $dupChk->execute([
                        ':scid'  => $campaignId,
                        ':srid'  => (int)$cItem['recipient_id'],
                        ':email' => $cItem['email'],
                    ]);
                    if ($dupChk->fetchColumn()) {
                        $db->rollBack();
                        return [
                            'success'        => false,
                            'error'          => 'One or more selected recipients were already included in another resend campaign. Refresh the preview and try again.',
                            'affected_count' => 0,
                        ];
                    }
                }
            }

            // Determine list category inherited from source campaign
            $sourceCategory = !empty($origCamp->campaign_category)
                ? (string)$origCamp->campaign_category
                : ((($origCamp->communication_intent ?? '') === 'personal_style') ? 'cold_outreach' : 'marketing_optin');
            $listCategory = ($sourceCategory === 'cold_outreach') ? 'cold_outreach' : 'marketing_optin';

            // 1. Create dedicated target list containing ONLY selected non-openers (existing lists/contacts stay untouched)
            $listName = substr('Resend Non-Openers #' . $campaignId . ' (' . gmdate('Y-m-d H:i') . ' UTC)', 0, 150);
            $listDesc = "Snapshot list for Resend-to-Non-Openers from campaign #{$campaignId}.";
            $hasListCatCol = self::tableHasColumn($db, 'campaign_lists', 'list_category');
            if ($hasListCatCol) {
                $lStmt = $db->prepare("INSERT INTO campaign_lists (name, description, is_internal, optin_mode, list_category, created_by)
                                       VALUES (:name, :desc, 1, 'single', :cat, :uid)");
                $lStmt->execute([
                    ':name' => $listName,
                    ':desc' => $listDesc,
                    ':cat'  => $listCategory,
                    ':uid'  => $userId,
                ]);
            } else {
                $lStmt = $db->prepare("INSERT INTO campaign_lists (name, description, is_internal, optin_mode, created_by)
                                       VALUES (:name, :desc, 1, 'single', :uid)");
                $lStmt->execute([
                    ':name' => $listName,
                    ':desc' => $listDesc,
                    ':uid'  => $userId,
                ]);
            }
            $resendListId = (int)$db->lastInsertId();

            $lcSql = ($driver === 'sqlite')
                ? "INSERT OR IGNORE INTO campaign_list_contacts (list_id, contact_id, status) VALUES (:lid, :cid, 'active')"
                : "INSERT IGNORE INTO campaign_list_contacts (list_id, contact_id, status) VALUES (:lid, :cid, 'active')";
            $lcStmt = $db->prepare($lcSql);
            foreach ($chosen as $cItem) {
                $lcStmt->execute([':lid' => $resendListId, ':cid' => (int)$cItem['contact_id']]);
            }

            // 2. Create NEW Draft campaign preserving sender/pool/throttling/compliance settings
            $bModel = new CampaignBroadcast();
            $copyPayload = [
                'name'                      => $cleanName,
                'subject_a'                 => $cleanSubject,
                'subject_b'                 => '',
                'ab_split_percent'          => 0,
                'preheader'                 => (string)($origCamp->preheader ?? ''),
                'from_name'                 => (string)$origCamp->from_name,
                'from_email'                => (string)$origCamp->from_email,
                'reply_to'                  => (string)($origCamp->reply_to ?? ''),
                'list_id'                   => $resendListId,
                'segment_id'                => null,
                'template_id'               => !empty($origCamp->template_id) ? (int)$origCamp->template_id : null,
                'communication_intent'      => (string)($origCamp->communication_intent ?? 'promotional'),
                'campaign_category'         => $sourceCategory,
                'html_content'              => (string)$origCamp->html_content,
                'plain_text_content'        => (string)($origCamp->plain_text_content ?? ''),
                'is_warmup_enabled'         => isset($origCamp->is_warmup_enabled) ? (int)$origCamp->is_warmup_enabled : 1,
                'send_interval_seconds'     => isset($origCamp->send_interval_seconds) ? (int)$origCamp->send_interval_seconds : 120,
                'use_domain_rotation'       => !empty($origCamp->use_domain_rotation) ? 1 : 0,
                'sender_pool_json'          => $origCamp->sender_pool_json ?? null,
                'daily_send_limit'          => !empty($origCamp->daily_send_limit) ? (int)$origCamp->daily_send_limit : null,
                'bounce_pause_threshold'    => isset($origCamp->bounce_pause_threshold) ? (float)$origCamp->bounce_pause_threshold : 2.0,
                'complaint_pause_threshold' => isset($origCamp->complaint_pause_threshold) ? (float)$origCamp->complaint_pause_threshold : 0.1,
                'track_opens'               => isset($origCamp->track_opens) ? (int)$origCamp->track_opens : 1,
                'track_clicks'              => isset($origCamp->track_clicks) ? (int)$origCamp->track_clicks : 1,
                'pdf_attachment_path'       => $origCamp->pdf_attachment_path ?? null,
                'pdf_attachment_name'       => $origCamp->pdf_attachment_name ?? null,
                'video_url'                 => $origCamp->video_url ?? null,
                'video_title'               => $origCamp->video_title ?? null,
            ];

            $newCampaignId = $bModel->saveCampaign($copyPayload, $userId);
            $chosenCount = count($chosen);

            // Set draft status & target count explicitly (zero queue rows yet; user reviews and launches manually)
            $db->prepare("UPDATE campaigns_broadcast SET status = 'draft', total_recipients = :tot WHERE campaign_id = :cid")
               ->execute([':tot' => $chosenCount, ':cid' => $newCampaignId]);

            // 3. Record resend lineage & recipient reservations to block duplicate resends
            if ($hasResendCampTbl) {
                $rcStmt = $db->prepare("INSERT INTO campaign_resend_campaigns
                                        (source_campaign_id, target_campaign_id, resend_list_id, new_subject, selected_count, created_by)
                                        VALUES (:scid, :tcid, :lid, :subj, :cnt, :uid)");
                $rcStmt->execute([
                    ':scid' => $campaignId,
                    ':tcid' => $newCampaignId,
                    ':lid'  => $resendListId,
                    ':subj' => $cleanSubject,
                    ':cnt'  => $chosenCount,
                    ':uid'  => $userId,
                ]);
            }

            if ($hasResendRecipTbl) {
                $rrSql = ($driver === 'sqlite')
                    ? "INSERT OR IGNORE INTO campaign_resend_recipients (source_campaign_id, target_campaign_id, source_recipient_id, contact_id, email, status, created_by)
                       VALUES (:scid, :tcid, :srid, :ctid, :email, 'reserved', :uid)"
                    : "INSERT IGNORE INTO campaign_resend_recipients (source_campaign_id, target_campaign_id, source_recipient_id, contact_id, email, status, created_by)
                       VALUES (:scid, :tcid, :srid, :ctid, :email, 'reserved', :uid)";
                $rrStmt = $db->prepare($rrSql);
                foreach ($chosen as $cItem) {
                    $rrStmt->execute([
                        ':scid'  => $campaignId,
                        ':tcid'  => $newCampaignId,
                        ':srid'  => (int)$cItem['recipient_id'],
                        ':ctid'  => (int)$cItem['contact_id'],
                        ':email' => $cItem['email'],
                        ':uid'   => $userId,
                    ]);
                }
            }

            $db->commit();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'resent', $campaignId, 'campaign', $newCampaignId, $chosenCount, [
                    'source_campaign_id' => $campaignId,
                    'target_campaign_id' => $newCampaignId,
                    'resend_list_id'     => $resendListId,
                    'original_subject'   => (string)($origCamp->subject_a ?? ''),
                    'new_subject'        => $cleanSubject,
                    'selected_count'     => $chosenCount,
                    'excluded_total'     => $cls['total_excluded'],
                    'excluded_breakdown' => $cls['excluded_breakdown'],
                ]);
            }

            return [
                'success'            => true,
                'source_campaign_id' => $campaignId,
                'new_campaign_id'    => $newCampaignId,
                'resend_list_id'     => $resendListId,
                'new_subject'        => $cleanSubject,
                'affected_count'     => $chosenCount,
                'message'            => "Created Draft campaign #{$newCampaignId} ('{$cleanName}') targeting {$chosenCount} non-opener recipient(s). Review and launch it from Email Broadcasts when ready.",
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => 'Failed to create non-opener resend draft: ' . $e->getMessage(), 'affected_count' => 0];
        }
    }

    /**
     * Classify all original recipients of a campaign into delivered, opened, eligible non-openers,
     * and excluded non-openers (unsubscribed, complained, hard-bounced, suppressed, bot opens, already resent).
     */
    private static function classifyNonOpenerRecipients(PDO $db, int $campaignId): array {
        $stmt = $db->prepare("SELECT * FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
        $stmt->execute([':cid' => $campaignId]);
        $camp = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }

        $campStatus = strtolower((string)$camp->status);
        $canResend = !in_array($campStatus, ['draft', 'cancelled'], true);
        $blockedReason = $canResend ? null : "Cannot resend to non-openers when original campaign status is '{$camp->status}'.";

        $recStmt = $db->prepare("SELECT r.recipient_id, r.contact_id, r.email,
                                        LOWER(COALESCE(r.status, '')) AS recipient_status,
                                        r.open_count, r.opened_at, r.delivered_at, r.sent_at, r.bounce_type,
                                        COALESCE(cnt.first_name, '') AS first_name,
                                        COALESCE(cnt.last_name, '') AS last_name,
                                        LOWER(COALESCE(cnt.status, '')) AS contact_status
                                 FROM campaign_recipients r
                                 LEFT JOIN campaign_contacts cnt ON r.contact_id = cnt.contact_id
                                 WHERE r.campaign_id = :cid
                                 ORDER BY r.recipient_id ASC
                                 LIMIT 10000");
        $recStmt->execute([':cid' => $campaignId]);
        $rows = $recStmt->fetchAll(PDO::FETCH_OBJ) ?: [];

        $excludedBreakdown = [
            'already_resent'     => 0,
            'unsubscribed'       => 0,
            'complained'         => 0,
            'hard_bounced'       => 0,
            'global_suppression' => 0,
            'likely_bot_open'    => 0,
        ];

        if (empty($rows)) {
            return [
                'success'                   => true,
                'campaign_id'               => (int)$camp->campaign_id,
                'name'                      => (string)$camp->name,
                'status'                    => (string)$camp->status,
                'original_subject'          => (string)($camp->subject_a ?? ''),
                'campaign_row'              => $camp,
                'can_resend'                => false,
                'blocked_reason'            => $blockedReason ?: 'This campaign has no recipients yet.',
                'total_original_recipients' => 0,
                'total_delivered'           => 0,
                'total_opened'              => 0,
                'total_non_openers'         => 0,
                'total_excluded'            => 0,
                'excluded_breakdown'        => $excludedBreakdown,
                'not_delivered_sent_only'   => 0,
                'eligible'                  => [],
            ];
        }

        $rids = [];
        $emailsMap = [];
        $recipTimeRef = [];
        foreach ($rows as $row) {
            $rid = (int)$row->recipient_id;
            $rids[] = $rid;
            $em = strtolower(trim((string)$row->email));
            if ($em !== '') {
                $emailsMap[$em] = true;
            }
            $recipTimeRef[$rid] = !empty($row->delivered_at) ? (string)$row->delivered_at : (string)($row->sent_at ?? '');
        }
        $uniqueEmails = array_keys($emailsMap);

        // Batch-load suppression, SES events, tracking events, cancellations & prior resends
        $suppressedReasonMap = [];
        if (!empty($uniqueEmails) && self::tableExists($db, 'campaign_suppressions')) {
            foreach (array_chunk($uniqueEmails, 400) as $emChunk) {
                $ph = implode(',', array_fill(0, count($emChunk), '?'));
                $sStmt = $db->prepare("SELECT LOWER(TRIM(email)) AS em, reason FROM campaign_suppressions WHERE LOWER(TRIM(email)) IN ({$ph})");
                $sStmt->execute($emChunk);
                foreach ($sStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $sr) {
                    $suppressedReasonMap[(string)$sr->em] = strtolower((string)$sr->reason);
                }
            }
        }

        $sesDeliveredEmailMap = [];
        $sesHardBounceMap = [];
        $sesComplaintMap = [];
        if (!empty($uniqueEmails) && self::tableExists($db, 'ses_event_logs')) {
            foreach (array_chunk($uniqueEmails, 400) as $emChunk) {
                $ph = implode(',', array_fill(0, count($emChunk), '?'));
                $seStmt = $db->prepare("SELECT campaign_id, LOWER(TRIM(recipient_email)) AS em, event_type
                                        FROM ses_event_logs
                                        WHERE LOWER(TRIM(recipient_email)) IN ({$ph})
                                          AND event_type IN ('Delivery', 'HardBounce', 'Complaint')");
                $seStmt->execute($emChunk);
                foreach ($seStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $ser) {
                    if ($ser->event_type === 'Delivery' && (int)$ser->campaign_id === $campaignId) {
                        $sesDeliveredEmailMap[(string)$ser->em] = true;
                    } elseif ($ser->event_type === 'HardBounce') {
                        $sesHardBounceMap[(string)$ser->em] = true;
                    } elseif ($ser->event_type === 'Complaint') {
                        $sesComplaintMap[(string)$ser->em] = true;
                    }
                }
            }
        }

        $evDeliveredMap = [];
        $evHumanOpenMap = [];
        $evBotOpenMap = [];
        $evHardBounceMap = [];
        $evComplaintMap = [];
        $evUnsubMap = [];
        if (self::tableExists($db, 'campaign_email_events')) {
            foreach (array_chunk($rids, 400) as $ridChunk) {
                $ph = implode(',', array_fill(0, count($ridChunk), '?'));
                $evStmt = $db->prepare("SELECT recipient_id, event_type, user_agent, created_at
                                        FROM campaign_email_events
                                        WHERE recipient_id IN ({$ph})
                                          AND event_type IN ('delivered', 'open', 'hard_bounce', 'complaint', 'unsubscribe')");
                $evStmt->execute($ridChunk);
                foreach ($evStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $evr) {
                    $erid = (int)$evr->recipient_id;
                    if ($evr->event_type === 'delivered') {
                        $evDeliveredMap[$erid] = true;
                    } elseif ($evr->event_type === 'open') {
                        $ua = (string)($evr->user_agent ?? '');
                        $isScanner = class_exists('CampaignAnalyticsV2Service') && CampaignAnalyticsV2Service::isLikelyScannerUserAgent($ua);
                        if (!$isScanner && !empty($evr->created_at) && !empty($recipTimeRef[$erid])) {
                            $evTs = strtotime((string)$evr->created_at . ' UTC') ?: strtotime((string)$evr->created_at);
                            $refTs = strtotime($recipTimeRef[$erid] . ' UTC') ?: strtotime($recipTimeRef[$erid]);
                            if ($evTs && $refTs && ($evTs - $refTs) >= 0 && ($evTs - $refTs) <= 3) {
                                $isScanner = true;
                            }
                        }
                        if ($isScanner) {
                            $evBotOpenMap[$erid] = true;
                        } else {
                            $evHumanOpenMap[$erid] = true;
                        }
                    } elseif ($evr->event_type === 'hard_bounce') {
                        $evHardBounceMap[$erid] = true;
                    } elseif ($evr->event_type === 'complaint') {
                        $evComplaintMap[$erid] = true;
                    } elseif ($evr->event_type === 'unsubscribe') {
                        $evUnsubMap[$erid] = true;
                    }
                }
            }
        }

        $cancelledMap = [];
        if (self::tableExists($db, 'campaign_recipient_cancellations')) {
            foreach (array_chunk($rids, 400) as $ridChunk) {
                $ph = implode(',', array_fill(0, count($ridChunk), '?'));
                $cStmt = $db->prepare("SELECT recipient_id FROM campaign_recipient_cancellations WHERE campaign_id = ? AND recipient_id IN ({$ph})");
                $cStmt->execute(array_merge([$campaignId], $ridChunk));
                foreach ($cStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $crid) {
                    $cancelledMap[(int)$crid] = true;
                }
            }
        }

        $alreadyResentRidMap = [];
        $alreadyResentEmailMap = [];
        if (self::tableExists($db, 'campaign_resend_recipients')) {
            $rrStmt = $db->prepare("SELECT crr.source_recipient_id, LOWER(TRIM(crr.email)) AS em
                                    FROM campaign_resend_recipients crr
                                    LEFT JOIN campaigns_broadcast cb ON cb.campaign_id = crr.target_campaign_id
                                    WHERE crr.source_campaign_id = :scid
                                      AND crr.status != 'cancelled'
                                      AND COALESCE(cb.status, 'draft') != 'cancelled'");
            $rrStmt->execute([':scid' => $campaignId]);
            foreach ($rrStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $rr) {
                $alreadyResentRidMap[(int)$rr->source_recipient_id] = true;
                if ($rr->em !== '') {
                    $alreadyResentEmailMap[(string)$rr->em] = true;
                }
            }
        }

        if (self::tableExists($db, 'campaign_resend_campaigns')) {
            $childStmt = $db->prepare("SELECT LOWER(TRIM(r2.email)) AS em
                                       FROM campaign_resend_campaigns crc
                                       JOIN campaign_recipients r2 ON r2.campaign_id = crc.target_campaign_id
                                       WHERE crc.source_campaign_id = :scid
                                         AND r2.status IN ('queued', 'sent', 'delivered')");
            $childStmt->execute([':scid' => $campaignId]);
            foreach ($childStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cem) {
                if ($cem !== '') {
                    $alreadyResentEmailMap[(string)$cem] = true;
                }
            }
        }

        $totalDelivered = 0;
        $totalOpened = 0;
        $totalNonOpeners = 0;
        $notDeliveredSentOnly = 0;
        $eligible = [];

        foreach ($rows as $row) {
            $rid = (int)$row->recipient_id;
            $em = strtolower(trim((string)$row->email));
            $rStatus = (string)$row->recipient_status;

            if (isset($cancelledMap[$rid])) {
                continue;
            }

            $isDelivered = ($rStatus === 'delivered' || !empty($row->delivered_at) || isset($sesDeliveredEmailMap[$em]) || isset($evDeliveredMap[$rid]));
            if (!$isDelivered) {
                if ($rStatus === 'sent') {
                    $notDeliveredSentOnly++;
                }
                continue;
            }

            $totalDelivered++;

            $isBotOpen = isset($evBotOpenMap[$rid]);
            $hasOpen = isset($evHumanOpenMap[$rid])
                || (!$isBotOpen && ((int)($row->open_count ?? 0) > 0 || !empty($row->opened_at)));

            if ($hasOpen) {
                $totalOpened++;
                continue;
            }

            $totalNonOpeners++;

            $suppReason = $suppressedReasonMap[$em] ?? null;
            $isAlreadyResent = isset($alreadyResentRidMap[$rid]) || isset($alreadyResentEmailMap[$em]);
            $isComplained = ($rStatus === 'complained' || $row->contact_status === 'complained' || isset($sesComplaintMap[$em]) || isset($evComplaintMap[$rid]) || $suppReason === 'spam_complaint');
            $isUnsubscribed = ($row->contact_status === 'unsubscribed' || isset($evUnsubMap[$rid]) || $suppReason === 'unsubscribe');
            $isHardBounced = (strtolower((string)$row->bounce_type) === 'hard' || $rStatus === 'bounced' || $row->contact_status === 'bounced' || isset($sesHardBounceMap[$em]) || isset($evHardBounceMap[$rid]) || $suppReason === 'hard_bounce');
            $isSuppressed = ($suppReason !== null);

            if ($isAlreadyResent) {
                $excludedBreakdown['already_resent']++;
            } elseif ($isComplained) {
                $excludedBreakdown['complained']++;
            } elseif ($isUnsubscribed) {
                $excludedBreakdown['unsubscribed']++;
            } elseif ($isHardBounced) {
                $excludedBreakdown['hard_bounced']++;
            } elseif ($isSuppressed) {
                $excludedBreakdown['global_suppression']++;
            } elseif ($isBotOpen) {
                $excludedBreakdown['likely_bot_open']++;
            } else {
                $eligible[] = [
                    'recipient_id' => $rid,
                    'contact_id'   => (int)($row->contact_id ?? 0),
                    'email'        => $em,
                    'first_name'   => (string)($row->first_name ?? ''),
                    'last_name'    => (string)($row->last_name ?? ''),
                ];
            }
        }

        return [
            'success'                   => true,
            'campaign_id'               => (int)$camp->campaign_id,
            'name'                      => (string)$camp->name,
            'status'                    => (string)$camp->status,
            'original_subject'          => (string)($camp->subject_a ?? ''),
            'campaign_row'              => $camp,
            'can_resend'                => $canResend,
            'blocked_reason'            => $blockedReason,
            'total_original_recipients' => count($rows),
            'total_delivered'           => $totalDelivered,
            'total_opened'              => $totalOpened,
            'total_non_openers'         => $totalNonOpeners,
            'total_excluded'            => array_sum($excludedBreakdown),
            'excluded_breakdown'        => $excludedBreakdown,
            'not_delivered_sent_only'   => $notDeliveredSentOnly,
            'eligible'                  => $eligible,
        ];
    }

    /**
     * Check whether a table contains a specific column across SQLite and MySQL.
     */
    private static function tableHasColumn(PDO $db, string $table, string $column): bool {
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $s = $db->prepare("PRAGMA table_info({$table})");
                $s->execute();
                foreach ($s->fetchAll(PDO::FETCH_OBJ) ?: [] as $col) {
                    if (strcasecmp((string)$col->name, $column) === 0) {
                        return true;
                    }
                }
                return false;
            }
            $s = $db->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c LIMIT 1");
            $s->execute([':t' => $table, ':c' => $column]);
            return (bool)$s->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Item 5a: Preview campaign openers, clickers, or both with bot filtering, compliance exclusions,
     * duplicate prevention against existing target lists, and category-compatible list options.
     */
    public static function getEngagedListPreview(
        int $campaignId,
        string $segment = 'both',
        bool $excludeBots = true,
        ?int $existingListId = null,
        ?PDO $pdo = null
    ): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.'];
        }
        $cleanSegment = strtolower(trim($segment));
        if (!in_array($cleanSegment, ['openers', 'clickers', 'both'], true)) {
            return ['success' => false, 'error' => 'Invalid segment option. Choose openers, clickers, or both.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $cls = self::classifyEngagedContacts($db, $campaignId, $cleanSegment, $excludeBots, $existingListId);
            if (empty($cls['success'])) {
                return $cls;
            }
            return [
                'success'                   => true,
                'campaign_id'               => $cls['campaign_id'],
                'name'                      => $cls['name'],
                'source_category'           => $cls['source_category'],
                'segment'                   => $cleanSegment,
                'exclude_bots'              => $excludeBots,
                'existing_list_id'          => $cls['existing_list_id'],
                'target_list_compatible'    => $cls['target_list_compatible'],
                'target_list_error'         => $cls['target_list_error'],
                'total_openers_raw'         => $cls['total_openers_raw'],
                'total_clickers_raw'        => $cls['total_clickers_raw'],
                'total_both_raw'            => $cls['total_both_raw'],
                'total_openers_human'       => $cls['total_openers_human'],
                'total_clickers_human'      => $cls['total_clickers_human'],
                'total_both_human'          => $cls['total_both_human'],
                'matched_raw_count'         => $cls['matched_raw_count'],
                'eligible_count'            => count($cls['eligible']),
                'excluded_total'            => $cls['excluded_total'],
                'excluded_counts'           => $cls['excluded_counts'],
                'eligible_contacts'         => $cls['eligible'],
                'compatible_existing_lists' => $cls['compatible_existing_lists'],
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Unable to load engaged contacts preview: ' . $e->getMessage()];
        }
    }

    /**
     * Item 5b: Save selected openers/clickers into a new list or a category-compatible existing list.
     * Never modifies existing campaigns/queues, triggers zero emails, deduplicates strictly,
     * enforces category isolation & suppression rules, and writes a `list_saved` audit record.
     */
    public static function saveEngagedContactsToList(
        int $campaignId,
        string $segment,
        array $selectedContactIds,
        array $targetConfig,
        bool $excludeBots = true,
        ?int $userId = null,
        ?PDO $pdo = null
    ): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.', 'affected_count' => 0];
        }
        $cleanSegment = strtolower(trim($segment));
        if (!in_array($cleanSegment, ['openers', 'clickers', 'both'], true)) {
            return ['success' => false, 'error' => 'Invalid engagement selection (must be openers, clickers, or both).', 'affected_count' => 0];
        }

        $targetMode = strtolower(trim((string)($targetConfig['target_mode'] ?? 'new')));
        if (!in_array($targetMode, ['new', 'existing'], true)) {
            return ['success' => false, 'error' => 'Invalid target list mode.', 'affected_count' => 0];
        }

        $newListName = trim((string)($targetConfig['new_list_name'] ?? ''));
        $newListDesc = trim((string)($targetConfig['new_list_description'] ?? ''));
        $existingListId = ($targetMode === 'existing') ? (int)($targetConfig['existing_list_id'] ?? 0) : null;

        if ($targetMode === 'new' && $newListName === '') {
            return ['success' => false, 'error' => 'A list name is required when creating a new contact list.', 'affected_count' => 0];
        }
        if ($targetMode === 'existing' && (!$existingListId || $existingListId <= 0)) {
            return ['success' => false, 'error' => 'Select a compatible existing contact list.', 'affected_count' => 0];
        }

        $selectedLookup = [];
        foreach ($selectedContactIds as $rawCid) {
            $cidVal = (int)$rawCid;
            if ($cidVal > 0) {
                $selectedLookup[$cidVal] = true;
            }
        }
        if (empty($selectedLookup)) {
            return ['success' => false, 'error' => 'Select at least one eligible contact to save to the list.', 'affected_count' => 0];
        }

        $db = $pdo ?: Database::getInstance()->getConnection();

        try {
            $cls = self::classifyEngagedContacts($db, $campaignId, $cleanSegment, $excludeBots, $existingListId);
            if (empty($cls['success'])) {
                return array_merge($cls, ['affected_count' => 0]);
            }
            if ($targetMode === 'existing' && empty($cls['target_list_compatible'])) {
                return [
                    'success'        => false,
                    'error'          => $cls['target_list_error'] ?: 'Selected existing list does not permit these contacts under category/isolation rules.',
                    'affected_count' => 0,
                ];
            }

            $sourceCategory = (string)$cls['source_category'];
            $eligibleByContactId = [];
            foreach ($cls['eligible'] as $el) {
                $eligibleByContactId[(int)$el['contact_id']] = $el;
            }

            $chosen = [];
            $seenEmails = [];
            foreach (array_keys($selectedLookup) as $selCid) {
                if (!isset($eligibleByContactId[$selCid])) {
                    continue;
                }
                $cItem = $eligibleByContactId[$selCid];
                if (isset($seenEmails[$cItem['email']])) {
                    continue;
                }
                $seenEmails[$cItem['email']] = true;
                $chosen[] = $cItem;
            }

            if (empty($chosen)) {
                return [
                    'success'        => false,
                    'error'          => 'No eligible contacts remain from your selection (contacts may be unsubscribed, complained, hard-bounced, suppressed, bot-only, category-incompatible, or already in the list).',
                    'affected_count' => 0,
                ];
            }

            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $hasListCatCol = self::tableHasColumn($db, 'campaign_lists', 'list_category');

            $db->beginTransaction();

            $targetListId = 0;
            $targetListName = '';

            if ($targetMode === 'new') {
                $cleanListName = substr($newListName, 0, 150);
                $cleanDesc = $newListDesc !== ''
                    ? substr($newListDesc, 0, 500)
                    : "Saved {$cleanSegment} from campaign #{$campaignId}.";
                if ($hasListCatCol) {
                    $lStmt = $db->prepare("INSERT INTO campaign_lists (name, description, is_internal, optin_mode, list_category, created_by)
                                           VALUES (:name, :desc, 0, 'single', :cat, :uid)");
                    $lStmt->execute([
                        ':name' => $cleanListName,
                        ':desc' => $cleanDesc,
                        ':cat'  => $sourceCategory,
                        ':uid'  => $userId,
                    ]);
                } else {
                    $lStmt = $db->prepare("INSERT INTO campaign_lists (name, description, is_internal, optin_mode, created_by)
                                           VALUES (:name, :desc, 0, 'single', :uid)");
                    $lStmt->execute([
                        ':name' => $cleanListName,
                        ':desc' => $cleanDesc,
                        ':uid'  => $userId,
                    ]);
                }
                $targetListId = (int)$db->lastInsertId();
                $targetListName = $cleanListName;
            } else {
                $valCheck = self::validateTargetExistingList($db, (int)$existingListId, $sourceCategory);
                if (empty($valCheck['compatible'])) {
                    $db->rollBack();
                    return [
                        'success'        => false,
                        'error'          => $valCheck['error'] ?: 'Selected list is incompatible with source campaign category.',
                        'affected_count' => 0,
                    ];
                }
                $targetListId = (int)$existingListId;
                $targetListName = (string)$valCheck['name'];
            }

            // Load current list emails inside transaction to prevent cross-contact_id email duplicates too
            $curEmailsStmt = $db->prepare("SELECT LOWER(TRIM(c.email))
                                           FROM campaign_list_contacts lc
                                           JOIN campaign_contacts c ON lc.contact_id = c.contact_id
                                           WHERE lc.list_id = :lid");
            $curEmailsStmt->execute([':lid' => $targetListId]);
            $curEmailSet = [];
            foreach ($curEmailsStmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cem) {
                $curEmailSet[(string)$cem] = true;
            }

            $insSql = ($driver === 'sqlite')
                ? "INSERT OR IGNORE INTO campaign_list_contacts (list_id, contact_id, status) VALUES (:lid, :cid, 'active')"
                : "INSERT IGNORE INTO campaign_list_contacts (list_id, contact_id, status) VALUES (:lid, :cid, 'active')";
            $insStmt = $db->prepare($insSql);

            $addedCount = 0;
            $dupSkipped = 0;
            foreach ($chosen as $cItem) {
                if (isset($curEmailSet[$cItem['email']])) {
                    $dupSkipped++;
                    continue;
                }
                $insStmt->execute([
                    ':lid' => $targetListId,
                    ':cid' => (int)$cItem['contact_id'],
                ]);
                if ($insStmt->rowCount() > 0) {
                    $curEmailSet[$cItem['email']] = true;
                    $addedCount++;
                } else {
                    $dupSkipped++;
                }
            }

            if ($targetMode === 'existing') {
                try {
                    $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "CURRENT_TIMESTAMP";
                    $db->prepare("UPDATE campaign_lists SET updated_at = {$nowSql} WHERE list_id = :lid")
                       ->execute([':lid' => $targetListId]);
                } catch (Throwable $e) {}
            }

            $db->commit();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'list_saved', $campaignId, 'list', $targetListId, $addedCount, [
                    'source_campaign_id' => $campaignId,
                    'target_list_id'     => $targetListId,
                    'target_list_name'   => $targetListName,
                    'target_mode'        => $targetMode,
                    'list_category'      => $sourceCategory,
                    'segment'            => $cleanSegment,
                    'exclude_bots'       => $excludeBots,
                    'added_count'        => $addedCount,
                    'duplicate_skipped'  => $dupSkipped,
                    'excluded_counts'    => $cls['excluded_counts'],
                ]);
            }

            $actionVerb = ($targetMode === 'new') ? 'Created list' : 'Updated list';
            $msg = "{$actionVerb} '{$targetListName}' (#{$targetListId}) with {$addedCount} contact(s).";
            if ($dupSkipped > 0) {
                $msg .= " {$dupSkipped} duplicate(s) skipped.";
            }

            return [
                'success'           => true,
                'campaign_id'       => $campaignId,
                'target_list_id'    => $targetListId,
                'target_list_name'  => $targetListName,
                'target_mode'       => $targetMode,
                'list_category'     => $sourceCategory,
                'affected_count'    => $addedCount,
                'duplicate_skipped' => $dupSkipped,
                'message'           => $msg,
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => 'Failed to save contact list: ' . $e->getMessage(), 'affected_count' => 0];
        }
    }

    /**
     * Classify campaign recipients into engaged (openers/clickers/both) with bot-open/click detection,
     * suppression/unsubscribe/bounce/complaint checks, category isolation checks, and list deduplication.
     */
    private static function classifyEngagedContacts(
        PDO $db,
        int $campaignId,
        string $segment,
        bool $excludeBots,
        ?int $existingListId
    ): array {
        $stmt = $db->prepare("SELECT campaign_id, name, status, list_id, communication_intent"
            . (self::tableHasColumn($db, 'campaigns_broadcast', 'campaign_category') ? ', campaign_category' : '')
            . " FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
        $stmt->execute([':cid' => $campaignId]);
        $camp = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found.'];
        }

        // Determine canonical campaign category ('marketing_optin' | 'cold_outreach')
        $rawCat = trim((string)($camp->campaign_category ?? ''));
        if ($rawCat === 'cold_outreach' || ($rawCat === '' && ($camp->communication_intent ?? '') === 'personal_style')) {
            $sourceCategory = 'cold_outreach';
        } elseif (!empty($camp->list_id) && self::tableHasColumn($db, 'campaign_lists', 'list_category')) {
            $lcStmt = $db->prepare("SELECT list_category FROM campaign_lists WHERE list_id = :lid LIMIT 1");
            $lcStmt->execute([':lid' => (int)$camp->list_id]);
            $lcVal = trim((string)$lcStmt->fetchColumn());
            $sourceCategory = ($lcVal === 'cold_outreach') ? 'cold_outreach' : 'marketing_optin';
        } else {
            $sourceCategory = 'marketing_optin';
        }

        $targetListCompatible = true;
        $targetListError = null;
        $existingMemberCids = [];
        $existingMemberEmails = [];

        if ($existingListId !== null && $existingListId > 0) {
            $valCheck = self::validateTargetExistingList($db, $existingListId, $sourceCategory);
            $targetListCompatible = !empty($valCheck['compatible']);
            $targetListError = $valCheck['error'] ?? null;
            if ($targetListCompatible) {
                $mStmt = $db->prepare("SELECT lc.contact_id, LOWER(TRIM(COALESCE(c.email, ''))) AS em
                                       FROM campaign_list_contacts lc
                                       LEFT JOIN campaign_contacts c ON lc.contact_id = c.contact_id
                                       WHERE lc.list_id = :lid");
                $mStmt->execute([':lid' => $existingListId]);
                foreach ($mStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $mr) {
                    $existingMemberCids[(int)$mr->contact_id] = true;
                    if ($mr->em !== '') {
                        $existingMemberEmails[(string)$mr->em] = true;
                    }
                }
            }
        }

        $compatibleExistingLists = self::getCompatibleExistingLists($db, $sourceCategory);

        $hasSourceCol = self::tableHasColumn($db, 'campaign_contacts', 'source');
        $hasConsentCol = self::tableHasColumn($db, 'campaign_contacts', 'consent_type');
        $recStmt = $db->prepare("SELECT r.recipient_id, r.contact_id, r.email,
                                        LOWER(COALESCE(r.status, '')) AS recipient_status,
                                        r.open_count, r.opened_at, r.click_count, r.clicked_at,
                                        r.sent_at, r.delivered_at, r.bounce_type,
                                        cnt.contact_id AS existing_contact_id,
                                        COALESCE(cnt.first_name, '') AS first_name,
                                        COALESCE(cnt.last_name, '') AS last_name,
                                        LOWER(COALESCE(cnt.status, '')) AS contact_status,"
                                        . ($hasConsentCol ? " LOWER(COALESCE(cnt.consent_type, '')) AS consent_type," : " '' AS consent_type,")
                                        . ($hasSourceCol ? " LOWER(COALESCE(cnt.source, '')) AS contact_source" : " '' AS contact_source")
                                 . " FROM campaign_recipients r
                                 LEFT JOIN campaign_contacts cnt ON r.contact_id = cnt.contact_id
                                 WHERE r.campaign_id = :cid
                                 ORDER BY r.recipient_id ASC
                                 LIMIT 10000");
        $recStmt->execute([':cid' => $campaignId]);
        $rows = $recStmt->fetchAll(PDO::FETCH_OBJ) ?: [];

        $excludedCounts = [
            'likely_bot_excluded'   => 0,
            'unsubscribed'          => 0,
            'complained'            => 0,
            'hard_bounced'          => 0,
            'global_suppression'    => 0,
            'category_isolation'    => 0,
            'already_in_target_list'=> 0,
            'duplicate_contact'     => 0,
            'missing_contact'       => 0,
        ];

        if (empty($rows)) {
            return [
                'success'                   => true,
                'campaign_id'               => (int)$camp->campaign_id,
                'name'                      => (string)$camp->name,
                'source_category'           => $sourceCategory,
                'existing_list_id'          => $existingListId,
                'target_list_compatible'    => $targetListCompatible,
                'target_list_error'         => $targetListError,
                'total_openers_raw'         => 0,
                'total_clickers_raw'        => 0,
                'total_both_raw'            => 0,
                'total_openers_human'       => 0,
                'total_clickers_human'      => 0,
                'total_both_human'          => 0,
                'matched_raw_count'         => 0,
                'excluded_total'            => 0,
                'excluded_counts'           => $excludedCounts,
                'eligible'                  => [],
                'compatible_existing_lists' => $compatibleExistingLists,
            ];
        }

        $rids = [];
        $emailsMap = [];
        $recipTimeRef = [];
        foreach ($rows as $row) {
            $rid = (int)$row->recipient_id;
            $rids[] = $rid;
            $em = strtolower(trim((string)$row->email));
            if ($em !== '') {
                $emailsMap[$em] = true;
            }
            $recipTimeRef[$rid] = !empty($row->delivered_at) ? (string)$row->delivered_at : (string)($row->sent_at ?? '');
        }
        $uniqueEmails = array_keys($emailsMap);

        // Batch-load suppression, SES events & open/click events
        $suppressedReasonMap = [];
        if (!empty($uniqueEmails) && self::tableExists($db, 'campaign_suppressions')) {
            foreach (array_chunk($uniqueEmails, 400) as $emChunk) {
                $ph = implode(',', array_fill(0, count($emChunk), '?'));
                $sStmt = $db->prepare("SELECT LOWER(TRIM(email)) AS em, reason FROM campaign_suppressions WHERE LOWER(TRIM(email)) IN ({$ph})");
                $sStmt->execute($emChunk);
                foreach ($sStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $sr) {
                    $suppressedReasonMap[(string)$sr->em] = strtolower((string)$sr->reason);
                }
            }
        }

        $sesHardBounceMap = [];
        $sesComplaintMap = [];
        if (!empty($uniqueEmails) && self::tableExists($db, 'ses_event_logs')) {
            foreach (array_chunk($uniqueEmails, 400) as $emChunk) {
                $ph = implode(',', array_fill(0, count($emChunk), '?'));
                $seStmt = $db->prepare("SELECT LOWER(TRIM(recipient_email)) AS em, event_type
                                        FROM ses_event_logs
                                        WHERE LOWER(TRIM(recipient_email)) IN ({$ph})
                                          AND event_type IN ('HardBounce', 'Complaint')");
                $seStmt->execute($emChunk);
                foreach ($seStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $ser) {
                    if ($ser->event_type === 'HardBounce') {
                        $sesHardBounceMap[(string)$ser->em] = true;
                    } elseif ($ser->event_type === 'Complaint') {
                        $sesComplaintMap[(string)$ser->em] = true;
                    }
                }
            }
        }

        $evHumanOpenMap = [];
        $evBotOpenMap = [];
        $evHumanClickMap = [];
        $evBotClickMap = [];
        $evHardBounceMap = [];
        $evComplaintMap = [];
        $evUnsubMap = [];
        if (self::tableExists($db, 'campaign_email_events')) {
            foreach (array_chunk($rids, 400) as $ridChunk) {
                $ph = implode(',', array_fill(0, count($ridChunk), '?'));
                $evStmt = $db->prepare("SELECT recipient_id, event_type, user_agent, created_at
                                        FROM campaign_email_events
                                        WHERE recipient_id IN ({$ph})
                                          AND event_type IN ('open', 'click', 'hard_bounce', 'complaint', 'unsubscribe')");
                $evStmt->execute($ridChunk);
                foreach ($evStmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $evr) {
                    $erid = (int)$evr->recipient_id;
                    $etype = (string)$evr->event_type;
                    if ($etype === 'open' || $etype === 'click') {
                        $ua = (string)($evr->user_agent ?? '');
                        $isScanner = class_exists('CampaignAnalyticsV2Service') && CampaignAnalyticsV2Service::isLikelyScannerUserAgent($ua);
                        if (!$isScanner && !empty($evr->created_at) && !empty($recipTimeRef[$erid])) {
                            $evTs = strtotime((string)$evr->created_at . ' UTC') ?: strtotime((string)$evr->created_at);
                            $refTs = strtotime($recipTimeRef[$erid] . ' UTC') ?: strtotime($recipTimeRef[$erid]);
                            if ($evTs && $refTs && ($evTs - $refTs) >= 0 && ($evTs - $refTs) <= 3) {
                                $isScanner = true;
                            }
                        }
                        if ($etype === 'open') {
                            if ($isScanner) {
                                $evBotOpenMap[$erid] = true;
                            } else {
                                $evHumanOpenMap[$erid] = true;
                            }
                        } else {
                            if ($isScanner) {
                                $evBotClickMap[$erid] = true;
                            } else {
                                $evHumanClickMap[$erid] = true;
                            }
                        }
                    } elseif ($etype === 'hard_bounce') {
                        $evHardBounceMap[$erid] = true;
                    } elseif ($etype === 'complaint') {
                        $evComplaintMap[$erid] = true;
                    } elseif ($etype === 'unsubscribe') {
                        $evUnsubMap[$erid] = true;
                    }
                }
            }
        }

        $totalOpenersRaw = 0;
        $totalClickersRaw = 0;
        $totalBothRaw = 0;
        $totalOpenersHuman = 0;
        $totalClickersHuman = 0;
        $totalBothHuman = 0;
        $matchedRawCount = 0;

        $seenContactIds = [];
        $seenEmails = [];
        $eligible = [];

        foreach ($rows as $row) {
            $rid = (int)$row->recipient_id;
            $cid = (int)($row->contact_id ?? 0);
            $em = strtolower(trim((string)$row->email));
            $rStatus = (string)$row->recipient_status;

            $isRawOpener = ((int)($row->open_count ?? 0) > 0 || !empty($row->opened_at) || isset($evHumanOpenMap[$rid]) || isset($evBotOpenMap[$rid]));
            $isRawClicker = ((int)($row->click_count ?? 0) > 0 || !empty($row->clicked_at) || isset($evHumanClickMap[$rid]) || isset($evBotClickMap[$rid]));

            $isHumanOpener = isset($evHumanOpenMap[$rid])
                || (((int)($row->open_count ?? 0) > 0 || !empty($row->opened_at)) && !isset($evBotOpenMap[$rid]));
            $isHumanClicker = isset($evHumanClickMap[$rid])
                || (((int)($row->click_count ?? 0) > 0 || !empty($row->clicked_at)) && !isset($evBotClickMap[$rid]));

            if ($isRawOpener) {
                $totalOpenersRaw++;
            }
            if ($isRawClicker) {
                $totalClickersRaw++;
            }
            if ($isRawOpener || $isRawClicker) {
                $totalBothRaw++;
            }
            if ($isHumanOpener) {
                $totalOpenersHuman++;
            }
            if ($isHumanClicker) {
                $totalClickersHuman++;
            }
            if ($isHumanOpener || $isHumanClicker) {
                $totalBothHuman++;
            }

            $matchesRaw = match ($segment) {
                'openers'  => $isRawOpener,
                'clickers' => $isRawClicker,
                default    => ($isRawOpener || $isRawClicker),
            };
            if (!$matchesRaw) {
                continue;
            }
            $matchedRawCount++;

            $matchesEngaged = match ($segment) {
                'openers'  => ($excludeBots ? $isHumanOpener : $isRawOpener),
                'clickers' => ($excludeBots ? $isHumanClicker : $isRawClicker),
                default    => ($excludeBots ? ($isHumanOpener || $isHumanClicker) : ($isRawOpener || $isRawClicker)),
            };
            if ($excludeBots && !$matchesEngaged) {
                $excludedCounts['likely_bot_excluded']++;
                continue;
            }

            if ($cid <= 0 || empty($row->existing_contact_id)) {
                $excludedCounts['missing_contact']++;
                continue;
            }
            if (isset($seenContactIds[$cid]) || ($em !== '' && isset($seenEmails[$em]))) {
                $excludedCounts['duplicate_contact']++;
                continue;
            }
            $seenContactIds[$cid] = true;
            if ($em !== '') {
                $seenEmails[$em] = true;
            }

            $suppReason = $suppressedReasonMap[$em] ?? null;
            $isComplained = ($rStatus === 'complained' || $row->contact_status === 'complained' || isset($sesComplaintMap[$em]) || isset($evComplaintMap[$rid]) || $suppReason === 'spam_complaint');
            $isUnsubscribed = ($row->contact_status === 'unsubscribed' || isset($evUnsubMap[$rid]) || $suppReason === 'unsubscribe');
            $isHardBounced = (strtolower((string)$row->bounce_type) === 'hard' || $rStatus === 'bounced' || $row->contact_status === 'bounced' || isset($sesHardBounceMap[$em]) || isset($evHardBounceMap[$rid]) || $suppReason === 'hard_bounce');
            $isSuppressed = ($suppReason !== null);

            if ($isComplained) {
                $excludedCounts['complained']++;
                continue;
            }
            if ($isUnsubscribed) {
                $excludedCounts['unsubscribed']++;
                continue;
            }
            if ($isHardBounced) {
                $excludedCounts['hard_bounced']++;
                continue;
            }
            if ($isSuppressed) {
                $excludedCounts['global_suppression']++;
                continue;
            }

            // Enforce Contact-to-List Category Isolation Rules (never mix cold B2B with explicit opt-in marketing lists)
            $isColdContact = ($row->consent_type === 'legitimate_interest' || $row->contact_source === 'b2b_outreach');
            if ($sourceCategory === 'marketing_optin' && $isColdContact) {
                $excludedCounts['category_isolation']++;
                continue;
            }
            if ($sourceCategory === 'cold_outreach' && $row->consent_type === 'explicit_optin') {
                $excludedCounts['category_isolation']++;
                continue;
            }

            if ($existingListId && $targetListCompatible && (isset($existingMemberCids[$cid]) || ($em !== '' && isset($existingMemberEmails[$em])))) {
                $excludedCounts['already_in_target_list']++;
                continue;
            }

            $engLabel = ($isRawOpener && $isRawClicker)
                ? 'Opened + Clicked'
                : ($isRawClicker ? 'Clicked' : 'Opened');

            $eligible[] = [
                'recipient_id'    => $rid,
                'contact_id'      => $cid,
                'email'           => $em,
                'first_name'      => (string)($row->first_name ?? ''),
                'last_name'       => (string)($row->last_name ?? ''),
                'open_count'      => (int)($row->open_count ?? 0),
                'click_count'     => (int)($row->click_count ?? 0),
                'engagement_type' => $engLabel,
            ];
        }

        return [
            'success'                   => true,
            'campaign_id'               => (int)$camp->campaign_id,
            'name'                      => (string)$camp->name,
            'source_category'           => $sourceCategory,
            'existing_list_id'          => $existingListId,
            'target_list_compatible'    => $targetListCompatible,
            'target_list_error'         => $targetListError,
            'total_openers_raw'         => $totalOpenersRaw,
            'total_clickers_raw'        => $totalClickersRaw,
            'total_both_raw'            => $totalBothRaw,
            'total_openers_human'       => $totalOpenersHuman,
            'total_clickers_human'      => $totalClickersHuman,
            'total_both_human'          => $totalBothHuman,
            'matched_raw_count'         => $matchedRawCount,
            'excluded_total'            => array_sum($excludedCounts),
            'excluded_counts'           => $excludedCounts,
            'eligible'                  => $eligible,
            'compatible_existing_lists' => $compatibleExistingLists,
        ];
    }

    /**
     * Load existing non-internal contact lists matching the allowed category isolation rules.
     */
    private static function getCompatibleExistingLists(PDO $db, string $sourceCategory): array {
        $hasCat = self::tableHasColumn($db, 'campaign_lists', 'list_category');
        $sql = "SELECT l.list_id, l.name, l.is_internal,"
             . ($hasCat ? " COALESCE(l.list_category, 'marketing_optin') AS list_category," : " 'marketing_optin' AS list_category,")
             . " COUNT(DISTINCT lc.contact_id) AS total_contacts
                FROM campaign_lists l
                LEFT JOIN campaign_list_contacts lc ON lc.list_id = l.list_id
                WHERE COALESCE(l.is_internal, 0) = 0";
        $params = [];
        if ($hasCat) {
            $sql .= " AND COALESCE(l.list_category, 'marketing_optin') = :cat";
            $params[':cat'] = $sourceCategory;
        }
        $sql .= " GROUP BY l.list_id ORDER BY l.name ASC LIMIT 200";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_OBJ) ?: [] as $row) {
            $out[] = [
                'list_id'        => (int)$row->list_id,
                'name'           => (string)$row->name,
                'list_category'  => (string)$row->list_category,
                'total_contacts' => (int)$row->total_contacts,
            ];
        }
        return $out;
    }

    /**
     * Validate that an existing list exists, is non-internal, and matches category isolation rules.
     */
    private static function validateTargetExistingList(PDO $db, int $listId, string $sourceCategory): array {
        $hasCat = self::tableHasColumn($db, 'campaign_lists', 'list_category');
        $sql = "SELECT list_id, name, COALESCE(is_internal, 0) AS is_internal"
             . ($hasCat ? ", COALESCE(list_category, 'marketing_optin') AS list_category" : "")
             . " FROM campaign_lists WHERE list_id = :lid LIMIT 1";
        $stmt = $db->prepare($sql);
        $stmt->execute([':lid' => $listId]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        if (!$row) {
            return ['compatible' => false, 'name' => '', 'error' => 'Selected target list was not found.'];
        }
        if ((int)$row->is_internal === 1) {
            return ['compatible' => false, 'name' => (string)$row->name, 'error' => "Isolation Policy Violation: Internal list '{$row->name}' cannot accept campaign engagement exports."];
        }
        if ($hasCat) {
            $tCat = (string)$row->list_category;
            if ($tCat !== $sourceCategory) {
                return [
                    'compatible' => false,
                    'name'       => (string)$row->name,
                    'error'      => "Category Isolation Violation: List '{$row->name}' ({$tCat}) cannot accept '{$sourceCategory}' campaign contacts."
                ];
            }
        }
        return ['compatible' => true, 'name' => (string)$row->name, 'error' => null];
    }

    /**
     * Item 6a: Preview campaign settings that will be copied into a fresh Draft before confirmation.
     */
    public static function getDuplicateCampaignPreview(int $campaignId, ?PDO $pdo = null): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT * FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
            $stmt->execute([':cid' => $campaignId]);
            $camp = $stmt->fetch(PDO::FETCH_OBJ);
            if (!$camp) {
                return ['success' => false, 'error' => 'Campaign not found.'];
            }

            $listName = null;
            if (!empty($camp->list_id)) {
                $lStmt = $db->prepare("SELECT name FROM campaign_lists WHERE list_id = :lid LIMIT 1");
                $lStmt->execute([':lid' => (int)$camp->list_id]);
                $listName = $lStmt->fetchColumn() ?: null;
            }
            $segmentName = null;
            if (!empty($camp->segment_id)) {
                $sStmt = $db->prepare("SELECT name FROM campaign_segments WHERE segment_id = :sid LIMIT 1");
                $sStmt->execute([':sid' => (int)$camp->segment_id]);
                $segmentName = $sStmt->fetchColumn() ?: null;
            }

            $suggestedName = substr(trim((string)$camp->name), 0, 145) . ' Copy';
            $category = !empty($camp->campaign_category)
                ? (string)$camp->campaign_category
                : ((($camp->communication_intent ?? '') === 'personal_style') ? 'cold_outreach' : 'marketing_optin');

            return [
                'success'               => true,
                'campaign_id'           => (int)$camp->campaign_id,
                'name'                  => (string)$camp->name,
                'status'                => (string)$camp->status,
                'suggested_name'        => $suggestedName,
                'subject_a'             => (string)($camp->subject_a ?? ''),
                'from_name'             => (string)($camp->from_name ?? ''),
                'from_email'            => (string)($camp->from_email ?? ''),
                'campaign_category'     => $category,
                'communication_intent'  => (string)($camp->communication_intent ?? 'promotional'),
                'audience_label'        => $segmentName ? ('Segment: ' . $segmentName) : ($listName ? ('List: ' . $listName) : 'None assigned'),
                'send_interval_seconds' => (int)($camp->send_interval_seconds ?? 120),
                'use_domain_rotation'   => !empty($camp->use_domain_rotation),
                'is_warmup_enabled'     => !isset($camp->is_warmup_enabled) || (bool)$camp->is_warmup_enabled,
                'track_opens'           => !isset($camp->track_opens) || (bool)$camp->track_opens,
                'track_clicks'          => !isset($camp->track_clicks) || (bool)$camp->track_clicks,
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Unable to load duplicate campaign preview: ' . $e->getMessage()];
        }
    }

    /**
     * Item 6b: Duplicate a campaign (`draft`, `queued`, `sending`, `paused`, `scheduled`, `completed`, `failed`, `cancelled`)
     * into a brand-new Draft campaign (`status = 'draft'`) with a unique ID and zero recipient/delivery history.
     * Preserves original campaign completely and never triggers automatic scheduling or sending.
     */
    public static function duplicateSelectedCampaign(
        int $campaignId,
        ?string $newName = null,
        ?int $userId = null,
        ?PDO $pdo = null
    ): array {
        if ($campaignId <= 0) {
            return ['success' => false, 'error' => 'Invalid campaign ID.', 'affected_count' => 0];
        }

        $db = $pdo ?: Database::getInstance()->getConnection();

        try {
            $stmt = $db->prepare("SELECT * FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
            $stmt->execute([':cid' => $campaignId]);
            $orig = $stmt->fetch(PDO::FETCH_OBJ);
            if (!$orig) {
                return ['success' => false, 'error' => 'Source campaign not found.', 'affected_count' => 0];
            }

            if (!class_exists('CampaignBroadcast')) {
                return ['success' => false, 'error' => 'CampaignBroadcast model unavailable.', 'affected_count' => 0];
            }

            $cleanNewName = trim((string)$newName);
            if ($cleanNewName === '') {
                $cleanNewName = substr(trim((string)$orig->name), 0, 145) . ' Copy';
            } else {
                $cleanNewName = substr($cleanNewName, 0, 150);
            }

            $sourceCategory = !empty($orig->campaign_category)
                ? (string)$orig->campaign_category
                : ((($orig->communication_intent ?? '') === 'personal_style') ? 'cold_outreach' : 'marketing_optin');

            $bModel = new CampaignBroadcast();
            $copyPayload = [
                'name'                      => $cleanNewName,
                'subject_a'                 => (string)($orig->subject_a ?? ''),
                'subject_b'                 => (string)($orig->subject_b ?? ''),
                'ab_split_percent'          => (int)($orig->ab_split_percent ?? 0),
                'ab_winner_metric'          => (string)($orig->ab_winner_metric ?? 'opens'),
                'preheader'                 => (string)($orig->preheader ?? ''),
                'from_name'                 => (string)($orig->from_name ?? 'Axiora Global'),
                'from_email'                => (string)($orig->from_email ?? 'noreply@axiora.in'),
                'reply_to'                  => (string)($orig->reply_to ?? ''),
                'list_id'                   => !empty($orig->list_id) ? (int)$orig->list_id : null,
                'segment_id'                => !empty($orig->segment_id) ? (int)$orig->segment_id : null,
                'template_id'               => !empty($orig->template_id) ? (int)$orig->template_id : null,
                'communication_intent'      => (string)($orig->communication_intent ?? 'promotional'),
                'campaign_category'         => $sourceCategory,
                'html_content'              => (string)($orig->html_content ?? ''),
                'plain_text_content'        => (string)($orig->plain_text_content ?? ''),
                'is_warmup_enabled'         => isset($orig->is_warmup_enabled) ? (int)$orig->is_warmup_enabled : 1,
                'send_interval_seconds'     => isset($orig->send_interval_seconds) ? (int)$orig->send_interval_seconds : 120,
                'use_domain_rotation'       => !empty($orig->use_domain_rotation) ? 1 : 0,
                'sender_pool_json'          => $orig->sender_pool_json ?? null,
                'daily_send_limit'          => !empty($orig->daily_send_limit) ? (int)$orig->daily_send_limit : null,
                'bounce_pause_threshold'    => isset($orig->bounce_pause_threshold) ? (float)$orig->bounce_pause_threshold : 2.0,
                'complaint_pause_threshold' => isset($orig->complaint_pause_threshold) ? (float)$orig->complaint_pause_threshold : 0.1,
                'track_opens'               => isset($orig->track_opens) ? (int)$orig->track_opens : 1,
                'track_clicks'              => isset($orig->track_clicks) ? (int)$orig->track_clicks : 1,
                'pdf_attachment_path'       => $orig->pdf_attachment_path ?? null,
                'pdf_attachment_name'       => $orig->pdf_attachment_name ?? null,
                'video_url'                 => $orig->video_url ?? null,
                'video_title'               => $orig->video_title ?? null,
            ];

            $db->beginTransaction();

            $newCampaignId = $bModel->saveCampaign($copyPayload, $userId);

            // Guarantee clean Draft state, cleared schedule/stats, zero copied recipients/queue rows
            $db->prepare("UPDATE campaigns_broadcast
                          SET status = 'draft',
                              scheduled_at = NULL,
                              started_at = NULL,
                              completed_at = NULL,
                              paused_reason = NULL,
                              pre_send_checklist_passed = 0,
                              pre_send_checklist_json = NULL,
                              total_recipients = 0,
                              sent_count = 0,
                              delivered_count = 0,
                              bounced_count = 0,
                              complained_count = 0,
                              unsubscribed_count = 0
                          WHERE campaign_id = :cid")
               ->execute([':cid' => $newCampaignId]);

            $db->commit();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'duplicated', $campaignId, 'campaign', $newCampaignId, 1, [
                    'source_campaign_id' => $campaignId,
                    'new_campaign_id'    => $newCampaignId,
                    'source_name'        => (string)$orig->name,
                    'new_name'           => $cleanNewName,
                    'source_status'      => (string)$orig->status,
                    'campaign_category'  => $sourceCategory,
                    'list_id'            => !empty($orig->list_id) ? (int)$orig->list_id : null,
                    'segment_id'         => !empty($orig->segment_id) ? (int)$orig->segment_id : null,
                ]);
            }

            return [
                'success'            => true,
                'source_campaign_id' => $campaignId,
                'new_campaign_id'    => $newCampaignId,
                'new_name'           => $cleanNewName,
                'affected_count'     => 1,
                'message'            => "Duplicated campaign '{$orig->name}' into new Draft #{$newCampaignId} ('{$cleanNewName}'). Edit or review before launching.",
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => 'Failed to duplicate campaign: ' . $e->getMessage(), 'affected_count' => 0];
        }
    }

    /**
     * Check whether an additive table exists on the active PDO driver without side effects.
     */
    private static function tableExists(PDO $db, string $table): bool {
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $s = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1");
                $s->execute([':t' => $table]);
                return (bool)$s->fetchColumn();
            }
            $s = $db->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1");
            $s->execute([':t' => $table]);
            return (bool)$s->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Invalidate short-lived V2 progress/KPI cache keys for a single campaign after a state change.
     */
    private static function invalidateCampaignV2Cache(PDO $db, int $campaignId): void {
        try {
            if (self::tableExists($db, 'analytics_cache')) {
                $stmt = $db->prepare("DELETE FROM analytics_cache WHERE cache_key IN (:k1, :k2, :k3, :k4)");
                $stmt->execute([
                    ':k1' => "v2_progress_{$campaignId}",
                    ':k2' => "v2_kpis_{$campaignId}",
                    ':k3' => 'v2_progress_all',
                    ':k4' => 'v2_kpis_all',
                ]);
            }
            if (class_exists('CampaignAnalyticsV2Service')) {
                CampaignAnalyticsV2Service::clearMemoryCache();
            }
        } catch (Throwable $e) {}
    }
}
