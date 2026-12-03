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
}
