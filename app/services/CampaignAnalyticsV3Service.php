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
