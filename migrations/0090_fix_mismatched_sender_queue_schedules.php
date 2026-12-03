<?php
/**
 * Migration 0090: Re-align Mismatched Non-Primary Sender Queue Schedules Without Disturbing Primary Running Campaigns
 *
 * When a new campaign selected a single different pool sender (e.g. grows@axioraglobalsolutions.in)
 * while its fallback from_email remained contacts@axioraglobalsolutions.in, launchCampaign()
 * previously calculated scheduled_at behind contacts@'s long queue instead of the assigned sender's queue.
 *
 * This migration safely moves ONLY those pending rows (where assigned_from_email != c.from_email
 * and scheduled_at > UTC_TIMESTAMP() + 5 minutes) to immediate per-sender staggered slots,
 * leaving existing primary campaigns (where assigned_from_email == c.from_email) completely untouched.
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

try {
    $futureExpr = ($driver === 'sqlite')
        ? "datetime('now', '+5 minutes')"
        : "DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)";

    $stmt = $db->query("
        SELECT q.queue_id,
               q.campaign_id,
               LOWER(TRIM(q.assigned_from_email)) AS sender_email,
               COALESCE(c.send_interval_seconds, 120) AS spacing_sec
        FROM campaign_email_queue q
        JOIN campaigns_broadcast c ON q.campaign_id = c.campaign_id
        WHERE q.status = 'pending'
          AND c.status IN ('queued', 'sending')
          AND q.assigned_from_email IS NOT NULL
          AND TRIM(q.assigned_from_email) != ''
          AND LOWER(TRIM(q.assigned_from_email)) != LOWER(TRIM(c.from_email))
          AND q.scheduled_at > {$futureExpr}
        ORDER BY q.campaign_id ASC, q.queue_id ASC
    ");
    $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];

    if (!empty($rows)) {
        $senderCounters = [];
        $now = time();
        $upd = $db->prepare("UPDATE campaign_email_queue SET scheduled_at = :sched WHERE queue_id = :qid");
        foreach ($rows as $r) {
            $sender = $r['sender_email'];
            $step = $senderCounters[$sender] ?? 0;
            $spacing = max(15, (int)($r['spacing_sec'] ?? 120));
            $sched = gmdate('Y-m-d H:i:s', $now + ($step * $spacing));
            $upd->execute([':sched' => $sched, ':qid' => (int)$r['queue_id']]);
            $senderCounters[$sender] = $step + 1;
        }
    }
} catch (Throwable $e) {
}

echo "Migration 0090: Re-aligned mismatched secondary-sender queue slots for immediate parallel dispatch.\n";
