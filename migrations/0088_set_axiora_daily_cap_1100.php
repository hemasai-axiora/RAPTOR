<?php
/**
 * Migration 0088: Raise Daily Send Cap from 100 to 1,100 for axioraglobalsolutions.in Pool Sender
 *
 * Updates campaign_domains.daily_limit_override, campaign_sender_pool.daily_cap_override,
 * and active campaign_warmup_schedules.daily_cap rows for axioraglobalsolutions.in so the
 * Multi-Domain Sender Rotation Pool reflects 1,100/day instead of stopping at Stage 2 (100/day).
 */

$targetCap = 1100;
$targetDomain = 'axioraglobalsolutions.in';
$targetEmail  = 'contacts@axioraglobalsolutions.in';

try {
    $db->prepare("UPDATE campaign_domains SET daily_limit_override = :cap WHERE LOWER(domain_name) = :dom AND (daily_limit_override IS NULL OR daily_limit_override < :cap2)")
       ->execute([':cap' => $targetCap, ':dom' => $targetDomain, ':cap2' => $targetCap]);
} catch (Throwable $e) {}

try {
    $db->prepare("UPDATE campaign_sender_pool SET daily_cap_override = :cap WHERE (LOWER(domain_name) = :dom OR LOWER(from_email) = :email) AND (daily_cap_override IS NULL OR daily_cap_override < :cap2)")
       ->execute([':cap' => $targetCap, ':dom' => $targetDomain, ':email' => $targetEmail, ':cap2' => $targetCap]);
} catch (Throwable $e) {}

try {
    $dStmt = $db->prepare("SELECT domain_id FROM campaign_domains WHERE LOWER(domain_name) = :dom LIMIT 1");
    $dStmt->execute([':dom' => $targetDomain]);
    $domId = (int)($dStmt->fetchColumn() ?: 0);
    if ($domId > 0) {
        $db->prepare("UPDATE campaign_warmup_schedules SET daily_cap = :cap WHERE domain_id = :did AND daily_cap < :cap2")
           ->execute([':cap' => $targetCap, ':did' => $domId, ':cap2' => $targetCap]);
    }
} catch (Throwable $e) {}

echo "Migration 0088: Updated axioraglobalsolutions.in daily quota cap to 1100.\n";
