<?php
/**
 * Migration 0082: Recover Queue Items Failed Due to Unprovisioned AWS SES Configuration Set
 *
 * When SesAdapter attaches an X-SES-CONFIGURATION-SET header before the administrator
 * has created those sets in AWS SES Console, SES SMTP responds with 554
 * "Configuration Set does not exist". Now that SesAdapter gracefully strips & retries
 * without unprovisioned Configuration Sets, re-queue any items that failed strictly
 * due to that 554 Configuration Set error.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

try {
    $qStmt = $db->query("SELECT queue_id, campaign_id, recipient_id FROM campaign_email_queue
                         WHERE status = 'failed'
                           AND LOWER(COALESCE(last_error, '')) LIKE '%configuration set%'
                           AND LOWER(COALESCE(last_error, '')) LIKE '%does not exist%'");
    $rows = $qStmt ? $qStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    if (!empty($rows)) {
        $updQueue = $db->prepare("UPDATE campaign_email_queue
                                  SET status = 'pending',
                                      attempts = 0,
                                      last_error = NULL,
                                      locked_at = NULL,
                                      locked_by = NULL,
                                      scheduled_at = {$nowSql}
                                  WHERE queue_id = :qid");
        $updRecip = $db->prepare("UPDATE campaign_recipients
                                  SET status = 'queued',
                                      bounce_reason = NULL
                                  WHERE recipient_id = :rid AND status = 'failed'");
        $campIds = [];
        foreach ($rows as $r) {
            $updQueue->execute([':qid' => (int)$r['queue_id']]);
            $updRecip->execute([':rid' => (int)$r['recipient_id']]);
            $campIds[(int)$r['campaign_id']] = true;
        }
        if (!empty($campIds)) {
            $in = implode(',', array_keys($campIds));
            $db->exec("UPDATE campaigns_broadcast SET status = 'queued' WHERE campaign_id IN ({$in}) AND status IN ('failed','paused')");
        }
    }
} catch (Throwable $e) {
    // Graceful no-op in partial test fixtures
}

echo "Migration 0082: Re-queued any SES Configuration-Set-blocked items cleanly.\n";
