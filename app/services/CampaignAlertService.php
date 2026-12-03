<?php
/**
 * Raptor CRM - Campaign Alert & Notification Service (Phase 3 Item 7)
 *
 * Read-only evaluator over campaign, queue, recipient, and SES quota telemetry.
 * STRICT SAFEGUARDS:
 * - Never pauses, resumes, cancels, or modifies campaigns or queue rows.
 * - Never dispatches marketing emails as notifications (writes only to `campaign_alerts`
 *   and in-app Admin Dashboard `notifications` when enabled).
 * - Deduplicates every incident via deterministic `dedup_key` so repeated checks never
 *   create duplicate alerts or notification spam.
 */

class CampaignAlertService {

    public const SEVERITY_CRITICAL = 'critical';
    public const SEVERITY_WARNING  = 'warning';
    public const SEVERITY_INFO     = 'informational';

    public const ALLOWED_SEVERITIES = [
        self::SEVERITY_CRITICAL,
        self::SEVERITY_WARNING,
        self::SEVERITY_INFO,
    ];

    public const ALLOWED_STATUSES = ['unread', 'read', 'resolved'];

    public const DEFAULT_SETTINGS = [
        'bounce_warning_pct'            => 1.50,
        'bounce_critical_pct'           => 2.00,
        'complaint_warning_pct'         => 0.080,
        'complaint_critical_pct'        => 0.100,
        'delivery_failure_warning_pct'  => 5.00,
        'delivery_failure_critical_pct' => 10.00,
        'ses_quota_warning_pct'         => 80.00,
        'ses_quota_critical_pct'        => 95.00,
        'min_sample_size'               => 20,
        'notify_in_app'                 => 1,
        'notify_email_recipients'       => '',
    ];

    /**
     * Load configured campaign alert thresholds and notification preferences.
     */
    public static function getSettings(?PDO $pdo = null): array {
        $defaults = self::DEFAULT_SETTINGS;
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_alert_settings')) {
                return $defaults;
            }
            $row = $db->query("SELECT * FROM campaign_alert_settings WHERE setting_id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return $defaults;
            }
            return [
                'bounce_warning_pct'            => (float)($row['bounce_warning_pct'] ?? $defaults['bounce_warning_pct']),
                'bounce_critical_pct'           => (float)($row['bounce_critical_pct'] ?? $defaults['bounce_critical_pct']),
                'complaint_warning_pct'         => (float)($row['complaint_warning_pct'] ?? $defaults['complaint_warning_pct']),
                'complaint_critical_pct'        => (float)($row['complaint_critical_pct'] ?? $defaults['complaint_critical_pct']),
                'delivery_failure_warning_pct'  => (float)($row['delivery_failure_warning_pct'] ?? $defaults['delivery_failure_warning_pct']),
                'delivery_failure_critical_pct' => (float)($row['delivery_failure_critical_pct'] ?? $defaults['delivery_failure_critical_pct']),
                'ses_quota_warning_pct'         => (float)($row['ses_quota_warning_pct'] ?? $defaults['ses_quota_warning_pct']),
                'ses_quota_critical_pct'        => (float)($row['ses_quota_critical_pct'] ?? $defaults['ses_quota_critical_pct']),
                'min_sample_size'               => max(1, (int)($row['min_sample_size'] ?? $defaults['min_sample_size'])),
                'notify_in_app'                 => (int)($row['notify_in_app'] ?? $defaults['notify_in_app']),
                'notify_email_recipients'       => (string)($row['notify_email_recipients'] ?? ''),
            ];
        } catch (Throwable $e) {
            return $defaults;
        }
    }

    /**
     * Validate and save campaign alert thresholds and notification preferences.
     */
    public static function saveSettings(array $input, ?int $userId = null, ?PDO $pdo = null): array {
        $bounceWarn = round((float)($input['bounce_warning_pct'] ?? 1.5), 2);
        $bounceCrit = round((float)($input['bounce_critical_pct'] ?? 2.0), 2);
        $compWarn   = round((float)($input['complaint_warning_pct'] ?? 0.08), 3);
        $compCrit   = round((float)($input['complaint_critical_pct'] ?? 0.10), 3);
        $failWarn   = round((float)($input['delivery_failure_warning_pct'] ?? 5.0), 2);
        $failCrit   = round((float)($input['delivery_failure_critical_pct'] ?? 10.0), 2);
        $quotaWarn  = round((float)($input['ses_quota_warning_pct'] ?? 80.0), 2);
        $quotaCrit  = round((float)($input['ses_quota_critical_pct'] ?? 95.0), 2);
        $minSample  = max(1, min(10000, (int)($input['min_sample_size'] ?? 20)));
        $notifyApp  = !empty($input['notify_in_app']) ? 1 : 0;

        if ($bounceWarn <= 0 || $bounceWarn >= $bounceCrit || $bounceCrit > 100) {
            return ['success' => false, 'error' => 'Bounce thresholds must satisfy 0 < Warning < Critical <= 100%.'];
        }
        if ($compWarn <= 0 || $compWarn >= $compCrit || $compCrit > 100) {
            return ['success' => false, 'error' => 'Complaint thresholds must satisfy 0 < Warning < Critical <= 100%.'];
        }
        if ($failWarn <= 0 || $failWarn >= $failCrit || $failCrit > 100) {
            return ['success' => false, 'error' => 'Delivery failure thresholds must satisfy 0 < Warning < Critical <= 100%.'];
        }
        if ($quotaWarn <= 0 || $quotaWarn >= $quotaCrit || $quotaCrit > 100) {
            return ['success' => false, 'error' => 'AWS SES quota thresholds must satisfy 0 < Warning < Critical <= 100%.'];
        }

        $rawEmails = trim((string)($input['notify_email_recipients'] ?? ''));
        $cleanEmails = [];
        if ($rawEmails !== '') {
            foreach (explode(',', $rawEmails) as $part) {
                $em = strtolower(trim($part));
                if ($em === '') {
                    continue;
                }
                if (!filter_var($em, FILTER_VALIDATE_EMAIL)) {
                    return ['success' => false, 'error' => "Invalid notification recipient email: '{$em}'."];
                }
                $cleanEmails[$em] = true;
            }
        }
        $emailStr = implode(', ', array_keys($cleanEmails));

        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_alert_settings')) {
                return ['success' => false, 'error' => 'Campaign alert settings table not initialized (run Migration 0097).'];
            }

            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

            $stmt = $db->prepare("UPDATE campaign_alert_settings
                                  SET bounce_warning_pct = :bw,
                                      bounce_critical_pct = :bc,
                                      complaint_warning_pct = :cw,
                                      complaint_critical_pct = :cc,
                                      delivery_failure_warning_pct = :fw,
                                      delivery_failure_critical_pct = :fc,
                                      ses_quota_warning_pct = :qw,
                                      ses_quota_critical_pct = :qc,
                                      min_sample_size = :ms,
                                      notify_in_app = :na,
                                      notify_email_recipients = :ne,
                                      updated_by = :uid,
                                      updated_at = {$nowSql}
                                  WHERE setting_id = 1");
            $stmt->execute([
                ':bw'  => $bounceWarn,
                ':bc'  => $bounceCrit,
                ':cw'  => $compWarn,
                ':cc'  => $compCrit,
                ':fw'  => $failWarn,
                ':fc'  => $failCrit,
                ':qw'  => $quotaWarn,
                ':qc'  => $quotaCrit,
                ':ms'  => $minSample,
                ':na'  => $notifyApp,
                ':ne'  => $emailStr !== '' ? $emailStr : null,
                ':uid' => $userId,
            ]);

            if ($stmt->rowCount() === 0) {
                $insSql = ($driver === 'sqlite')
                    ? "INSERT OR IGNORE INTO campaign_alert_settings (setting_id) VALUES (1)"
                    : "INSERT IGNORE INTO campaign_alert_settings (setting_id) VALUES (1)";
                $db->exec($insSql);
                $stmt->execute([
                    ':bw'  => $bounceWarn,
                    ':bc'  => $bounceCrit,
                    ':cw'  => $compWarn,
                    ':cc'  => $compCrit,
                    ':fw'  => $failWarn,
                    ':fc'  => $failCrit,
                    ':qw'  => $quotaWarn,
                    ':qc'  => $quotaCrit,
                    ':ms'  => $minSample,
                    ':na'  => $notifyApp,
                    ':ne'  => $emailStr !== '' ? $emailStr : null,
                    ':uid' => $userId,
                ]);
            }

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'setting_changed', null, 'campaign_alert_settings', 1, 1, [
                    'bounce_warning_pct'            => $bounceWarn,
                    'bounce_critical_pct'           => $bounceCrit,
                    'complaint_warning_pct'         => $compWarn,
                    'complaint_critical_pct'        => $compCrit,
                    'delivery_failure_warning_pct'  => $failWarn,
                    'delivery_failure_critical_pct' => $failCrit,
                    'ses_quota_warning_pct'         => $quotaWarn,
                    'ses_quota_critical_pct'        => $quotaCrit,
                    'min_sample_size'               => $minSample,
                    'notify_in_app'                 => $notifyApp,
                ]);
            }

            return ['success' => true, 'message' => 'Campaign alert thresholds and notification preferences saved cleanly.'];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to save alert settings: ' . $e->getMessage()];
        }
    }

    /**
     * Evaluate all campaign alert conditions safely using lightweight indexed queries.
     * Read-only on campaigns/queues/tracking; writes deduplicated rows to `campaign_alerts`
     * and in-app `notifications` only. Never pauses/resumes/modifies any campaign.
     */
    public static function evaluateAllAlerts(
        ?int $campaignIdFilter = null,
        ?array $sesQuotaOverride = null,
        ?PDO $pdo = null
    ): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        if (!self::tableExists($db, 'campaign_alerts')) {
            return ['success' => false, 'error' => 'Campaign alerts table unavailable.', 'created' => 0, 'deduped' => 0];
        }

        $settings = self::getSettings($db);
        $stats = [
            'success'             => true,
            'evaluated_campaigns' => 0,
            'created'             => 0,
            'deduped'             => 0,
            'notifications_sent'  => 0,
            'created_alert_ids'   => [],
        ];

        // 1. Account-level AWS SES Quota & Sending Limit Check
        if ($campaignIdFilter === null || $campaignIdFilter <= 0) {
            self::evaluateSesQuotaAlert($db, $settings, $sesQuotaOverride, $stats);
        }

        // 2. Campaign-level evaluations (recent/active up to LIMIT 100, or exact targeted campaign)
        $hasDailyLimit = self::tableHasColumn($db, 'campaigns_broadcast', 'daily_send_limit');
        $hasOpenCount  = self::tableHasColumn($db, 'campaigns_broadcast', 'opened_count');
        $openCol = $hasOpenCount ? 'opened_count' : (self::tableHasColumn($db, 'campaigns_broadcast', 'open_count') ? 'open_count' : '0 AS opened_count');

        if ($campaignIdFilter !== null && $campaignIdFilter > 0) {
            $cStmt = $db->prepare("SELECT campaign_id, name, status, paused_reason, total_recipients, sent_count, delivered_count, bounced_count, complained_count, unsubscribed_count, {$openCol}"
                . ($hasDailyLimit ? ", daily_send_limit" : ", NULL AS daily_send_limit")
                . " FROM campaigns_broadcast WHERE campaign_id = :cid LIMIT 1");
            $cStmt->execute([':cid' => $campaignIdFilter]);
            $campaigns = $cStmt->fetchAll(PDO::FETCH_OBJ) ?: [];
        } else {
            $cStmt = $db->query("SELECT campaign_id, name, status, paused_reason, total_recipients, sent_count, delivered_count, bounced_count, complained_count, unsubscribed_count, {$openCol}"
                . ($hasDailyLimit ? ", daily_send_limit" : ", NULL AS daily_send_limit")
                . " FROM campaigns_broadcast WHERE status != 'draft' ORDER BY campaign_id DESC LIMIT 100");
            $campaigns = $cStmt ? ($cStmt->fetchAll(PDO::FETCH_OBJ) ?: []) : [];
        }

        if (empty($campaigns)) {
            return $stats;
        }

        $cids = array_map(static fn($c) => (int)$c->campaign_id, $campaigns);
        $recipAgg = self::fetchRecipientAggregates($db, $cids);
        $queueAgg = self::fetchQueueAggregates($db, $cids);

        foreach ($campaigns as $camp) {
            $stats['evaluated_campaigns']++;
            $cid = (int)$camp->campaign_id;
            $rMap = $recipAgg[$cid] ?? [];
            $qMap = $queueAgg[$cid] ?? [];

            $incidents = self::detectCampaignIncidents($camp, $rMap, $qMap, $settings);
            foreach ($incidents as $inc) {
                self::recordIncident($db, $inc, $settings, $stats);
            }
        }

        return $stats;
    }

    /**
     * Evaluate AWS SES 24-hour sending quota thresholds.
     */
    private static function evaluateSesQuotaAlert(PDO $db, array $settings, ?array $quotaOverride, array &$stats): void {
        $quota = $quotaOverride;
        if ($quota === null && class_exists('EmailRouterService')) {
            try {
                $quota = EmailRouterService::getSesQuotaStatus($db);
            } catch (Throwable $e) {
                return;
            }
        }
        if (!is_array($quota)) {
            return;
        }
        $max24 = (float)($quota['max_24_hour_send'] ?? 0);
        $sent24 = (float)($quota['sent_last_24_hours'] ?? 0);
        if ($max24 <= 0) {
            return;
        }

        $usagePct = round(($sent24 / $max24) * 100, 2);
        $dayKey = gmdate('Y-m-d');

        if ($usagePct >= (float)$settings['ses_quota_critical_pct']) {
            self::recordIncident($db, [
                'campaign_id'        => null,
                'alert_type'         => 'ses_quota_warning',
                'severity'           => self::SEVERITY_CRITICAL,
                'dedup_key'          => "global:ses_quota_warning:critical:{$dayKey}",
                'title'              => "AWS SES 24h Quota Critical ({$usagePct}% used)",
                'message'            => sprintf("AWS SES daily quota reached %.0f / %.0f emails (%.2f%%). Active campaigns will throttle if quota hits 100%%.", $sent24, $max24, $usagePct),
                'recommended_action' => 'Pause low-priority broadcasts or request an AWS SES quota increase before launching additional campaigns.',
                'metrics'            => ['sent_last_24_hours' => $sent24, 'max_24_hour_send' => $max24, 'usage_pct' => $usagePct],
            ], $settings, $stats);
        } elseif ($usagePct >= (float)$settings['ses_quota_warning_pct']) {
            self::recordIncident($db, [
                'campaign_id'        => null,
                'alert_type'         => 'ses_quota_warning',
                'severity'           => self::SEVERITY_WARNING,
                'dedup_key'          => "global:ses_quota_warning:warning:{$dayKey}",
                'title'              => "AWS SES 24h Quota Approaching Limit ({$usagePct}% used)",
                'message'            => sprintf("AWS SES 24h usage is %.0f / %.0f emails (%.2f%%, warning threshold %.1f%%).", $sent24, $max24, $usagePct, $settings['ses_quota_warning_pct']),
                'recommended_action' => 'Stagger new campaign schedules and monitor queue throughput to avoid daily quota throttling.',
                'metrics'            => ['sent_last_24_hours' => $sent24, 'max_24_hour_send' => $max24, 'usage_pct' => $usagePct],
            ], $settings, $stats);
        }
    }

    /**
     * Evaluate all per-campaign incident detectors safely from aggregate metrics.
     */
    private static function detectCampaignIncidents(object $camp, array $rMap, array $qMap, array $settings): array {
        $cid = (int)$camp->campaign_id;
        $cName = trim((string)$camp->name);
        $cStatus = strtolower((string)$camp->status);
        $minSample = max(1, (int)$settings['min_sample_size']);

        $sentCount = max((int)($camp->sent_count ?? 0), (int)($rMap['sent_or_further'] ?? 0));
        $deliveredCount = max((int)($camp->delivered_count ?? 0), (int)($rMap['delivered'] ?? 0));
        $bouncedCount = max((int)($camp->bounced_count ?? 0), (int)($rMap['bounced'] ?? 0));
        $complainedCount = max((int)($camp->complained_count ?? 0), (int)($rMap['complained'] ?? 0));
        $unsubCount = (int)($camp->unsubscribed_count ?? 0);
        $openedCount = max((int)($camp->opened_count ?? 0), (int)($rMap['opened'] ?? 0));
        $failedRecips = max((int)($rMap['failed'] ?? 0), (int)($qMap['failed'] ?? 0));
        $pendingRecips = (int)($qMap['pending'] ?? 0);
        $overduePending = (int)($qMap['overdue_pending'] ?? 0);

        $incidents = [];

        // 1. Campaign Sending Failure Alerts (`sending_failure` - Critical)
        if ($cStatus === 'failed' || ($sentCount === 0 && $failedRecips > 0 && $pendingRecips === 0)) {
            $incidents[] = [
                'campaign_id'        => $cid,
                'alert_type'         => 'sending_failure',
                'severity'           => self::SEVERITY_CRITICAL,
                'dedup_key'          => "camp:{$cid}:sending_failure:critical",
                'title'              => "Sending Failure on '{$cName}' (#{$cid})",
                'message'            => "Campaign '#{$cid} {$cName}' failed during dispatch ({$failedRecips} failed, 0 sent)."
                    . (!empty($camp->paused_reason) ? (' Reason: ' . $camp->paused_reason) : ''),
                'recommended_action' => 'Open Domains & DNS Health and inspect grouped Retry Failed errors; resolve SMTP/SES auth before retrying.',
                'metrics'            => ['status' => $cStatus, 'sent' => $sentCount, 'failed' => $failedRecips],
            ];
        }

        // 2. Campaign Delivery Failure Rate Alerts (`delivery_failure` - Critical / Warning)
        $attempted = $sentCount + $failedRecips;
        if ($attempted >= $minSample && $failedRecips > 0) {
            $failPct = round(($failedRecips / $attempted) * 100, 2);
            if ($failPct >= (float)$settings['delivery_failure_critical_pct'] || $failedRecips >= 25) {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'delivery_failure',
                    'severity'           => self::SEVERITY_CRITICAL,
                    'dedup_key'          => "camp:{$cid}:delivery_failure:critical",
                    'title'              => "Critical Delivery Failures on '{$cName}' ({$failPct}%)",
                    'message'            => "Campaign '{$cName}' (#{$cid}) has {$failedRecips} failed sends out of {$attempted} attempts ({$failPct}%).",
                    'recommended_action' => 'Open Retry Failed Emails to review grouped error reasons and skip hard bounces/suppressions.',
                    'metrics'            => ['failed' => $failedRecips, 'attempted' => $attempted, 'failure_pct' => $failPct],
                ];
            } elseif ($failPct >= (float)$settings['delivery_failure_warning_pct']) {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'delivery_failure',
                    'severity'           => self::SEVERITY_WARNING,
                    'dedup_key'          => "camp:{$cid}:delivery_failure:warning",
                    'title'              => "Elevated Delivery Failures on '{$cName}' ({$failPct}%)",
                    'message'            => "Campaign '{$cName}' (#{$cid}) recorded {$failedRecips} failed sends out of {$attempted} attempts ({$failPct}%).",
                    'recommended_action' => 'Inspect failure reasons in Analytics and verify recipient domain health or SMTP throttling.',
                    'metrics'            => ['failed' => $failedRecips, 'attempted' => $attempted, 'failure_pct' => $failPct],
                ];
            }
        }

        // 3. High Bounce-Rate Alerts (`high_bounce_rate` - Critical / Warning)
        if ($sentCount >= $minSample && $bouncedCount > 0) {
            $bouncePct = round(($bouncedCount / $sentCount) * 100, 2);
            if ($bouncePct >= (float)$settings['bounce_critical_pct']) {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'high_bounce_rate',
                    'severity'           => self::SEVERITY_CRITICAL,
                    'dedup_key'          => "camp:{$cid}:high_bounce_rate:critical",
                    'title'              => "Critical Bounce Rate on '{$cName}' ({$bouncePct}%)",
                    'message'            => "Campaign '{$cName}' (#{$cid}) reached a {$bouncePct}% bounce rate ({$bouncedCount}/{$sentCount}), above the {$settings['bounce_critical_pct']}% critical threshold.",
                    'recommended_action' => 'Pause the campaign immediately, scrub invalid addresses from the source list, and verify SPF/DKIM alignment.',
                    'metrics'            => ['bounced' => $bouncedCount, 'sent' => $sentCount, 'bounce_pct' => $bouncePct],
                ];
            } elseif ($bouncePct >= (float)$settings['bounce_warning_pct']) {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'high_bounce_rate',
                    'severity'           => self::SEVERITY_WARNING,
                    'dedup_key'          => "camp:{$cid}:high_bounce_rate:warning",
                    'title'              => "High Bounce Rate Warning on '{$cName}' ({$bouncePct}%)",
                    'message'            => "Campaign '{$cName}' (#{$cid}) has a {$bouncePct}% bounce rate ({$bouncedCount}/{$sentCount}), exceeding the {$settings['bounce_warning_pct']}% warning threshold.",
                    'recommended_action' => 'Monitor bounce webhook logs and tighten list verification rules before future sends.',
                    'metrics'            => ['bounced' => $bouncedCount, 'sent' => $sentCount, 'bounce_pct' => $bouncePct],
                ];
            }
        }

        // 4. High Complaint-Rate Alerts (`high_complaint_rate` - Critical / Warning)
        if ($sentCount >= $minSample && $complainedCount > 0) {
            $compPct = round(($complainedCount / $sentCount) * 100, 3);
            if ($compPct >= (float)$settings['complaint_critical_pct']) {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'high_complaint_rate',
                    'severity'           => self::SEVERITY_CRITICAL,
                    'dedup_key'          => "camp:{$cid}:high_complaint_rate:critical",
                    'title'              => "Critical Spam Complaint Rate on '{$cName}' ({$compPct}%)",
                    'message'            => "Campaign '{$cName}' (#{$cid}) exceeded the {$settings['complaint_critical_pct']}% complaint limit with {$compPct}% ({$complainedCount}/{$sentCount}).",
                    'recommended_action' => 'Halt sending on this audience, verify opt-in consent & unsubscribe visibility, and exclude unengaged contacts.',
                    'metrics'            => ['complained' => $complainedCount, 'sent' => $sentCount, 'complaint_pct' => $compPct],
                ];
            } elseif ($compPct >= (float)$settings['complaint_warning_pct']) {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'high_complaint_rate',
                    'severity'           => self::SEVERITY_WARNING,
                    'dedup_key'          => "camp:{$cid}:high_complaint_rate:warning",
                    'title'              => "Elevated Complaint Rate on '{$cName}' ({$compPct}%)",
                    'message'            => "Campaign '{$cName}' (#{$cid}) reached a {$compPct}% complaint rate ({$complainedCount}/{$sentCount}), exceeding {$settings['complaint_warning_pct']}%.",
                    'recommended_action' => 'Review campaign subject line expectations and ensure prominent one-click unsubscribe headers.',
                    'metrics'            => ['complained' => $complainedCount, 'sent' => $sentCount, 'complaint_pct' => $compPct],
                ];
            }
        }

        // 5. Campaign Pause & Cancellation Alerts (`campaign_paused`, `campaign_cancelled`)
        if ($cStatus === 'paused') {
            $reasonText = trim((string)($camp->paused_reason ?? ''));
            $isSafeguard = (stripos($reasonText, 'safeguard') !== false
                || stripos($reasonText, 'threshold') !== false
                || stripos($reasonText, 'quarantine') !== false
                || stripos($reasonText, 'breach') !== false);
            $sev = $isSafeguard ? self::SEVERITY_WARNING : self::SEVERITY_INFO;
            $incidents[] = [
                'campaign_id'        => $cid,
                'alert_type'         => 'campaign_paused',
                'severity'           => $sev,
                'dedup_key'          => "camp:{$cid}:campaign_paused:{$sev}",
                'title'              => $isSafeguard ? "Safeguard Auto-Paused '{$cName}' (#{$cid})" : "Campaign Paused: '{$cName}' (#{$cid})",
                'message'            => "Campaign '{$cName}' (#{$cid}) is currently Paused."
                    . ($reasonText !== '' ? (" Reason: {$reasonText}") : ''),
                'recommended_action' => $isSafeguard
                    ? 'Inspect bounce/complaint & domain quarantine diagnostics before manually resuming.'
                    : 'Resume manually from Analytics Overview when ready (campaigns are never auto-resumed).',
                'metrics'            => ['status' => 'paused', 'paused_reason' => $reasonText, 'queued_remaining' => $pendingRecips],
            ];
        } elseif ($cStatus === 'cancelled') {
            $incidents[] = [
                'campaign_id'        => $cid,
                'alert_type'         => 'campaign_cancelled',
                'severity'           => self::SEVERITY_INFO,
                'dedup_key'          => "camp:{$cid}:campaign_cancelled:informational",
                'title'              => "Campaign Cancelled: '{$cName}' (#{$cid})",
                'message'            => "Campaign '{$cName}' (#{$cid}) was cancelled. Historical telemetry remains preserved.",
                'recommended_action' => 'No further sends will dispatch for this campaign. Use Duplicate Campaign if you need a fresh draft.',
                'metrics'            => ['status' => 'cancelled', 'sent' => $sentCount],
            ];
        }

        // 6. Per-Campaign Daily Limit Warning (`ses_quota_warning`)
        if (!empty($camp->daily_send_limit) && (int)$camp->daily_send_limit > 0 && in_array($cStatus, ['queued', 'sending'], true)) {
            $dLimit = (int)$camp->daily_send_limit;
            $dPct = round(($sentCount / $dLimit) * 100, 1);
            if ($dPct >= (float)$settings['ses_quota_warning_pct']) {
                $sev = ($dPct >= (float)$settings['ses_quota_critical_pct']) ? self::SEVERITY_CRITICAL : self::SEVERITY_WARNING;
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'ses_quota_warning',
                    'severity'           => $sev,
                    'dedup_key'          => "camp:{$cid}:daily_limit:{$sev}",
                    'title'              => "Campaign Daily Send Limit Reached ({$dPct}%) on '{$cName}'",
                    'message'            => "Campaign '{$cName}' (#{$cid}) reached {$sentCount}/{$dLimit} sends against its configured daily campaign cap.",
                    'recommended_action' => 'Remaining queued recipients will wait until the next 24-hour window or increase daily cap deliberately.',
                    'metrics'            => ['sent' => $sentCount, 'daily_send_limit' => $dLimit, 'usage_pct' => $dPct],
                ];
            }
        }

        // 7. Unusual Delivery Performance Alerts (`unusual_performance`)
        $perfBase = $deliveredCount > 0 ? $deliveredCount : $sentCount;
        if ($cStatus === 'sending' && $overduePending >= 5) {
            $incidents[] = [
                'campaign_id'        => $cid,
                'alert_type'         => 'unusual_performance',
                'severity'           => self::SEVERITY_WARNING,
                'dedup_key'          => "camp:{$cid}:unusual_performance:queue_stall",
                'title'              => "Unusual Queue Delay on '{$cName}' (#{$cid})",
                'message'            => "Campaign '{$cName}' (#{$cid}) has {$overduePending} pending emails scheduled >30 minutes ago awaiting dispatch.",
                'recommended_action' => 'Check cron worker execution, per-domain 120s pacing locks, and warmup daily quotas.',
                'metrics'            => ['overdue_pending' => $overduePending, 'pending' => $pendingRecips],
            ];
        } elseif ($perfBase >= max(20, $minSample)) {
            $openPct = round(($openedCount / $perfBase) * 100, 2);
            $unsubPct = round(($unsubCount / $perfBase) * 100, 2);
            if ($unsubPct >= 2.0) {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'unusual_performance',
                    'severity'           => self::SEVERITY_WARNING,
                    'dedup_key'          => "camp:{$cid}:unusual_performance:unsub_spike",
                    'title'              => "High Unsubscribe Spike on '{$cName}' ({$unsubPct}%)",
                    'message'            => "Campaign '{$cName}' (#{$cid}) shows an unusual {$unsubPct}% unsubscribe rate ({$unsubCount}/{$perfBase}).",
                    'recommended_action' => 'Review audience targeting relevance and send cadence before queuing follow-up broadcasts.',
                    'metrics'            => ['unsubscribed' => $unsubCount, 'base' => $perfBase, 'unsubscribe_pct' => $unsubPct],
                ];
            } elseif ($openPct < 2.0 && $cStatus === 'completed') {
                $incidents[] = [
                    'campaign_id'        => $cid,
                    'alert_type'         => 'unusual_performance',
                    'severity'           => self::SEVERITY_INFO,
                    'dedup_key'          => "camp:{$cid}:unusual_performance:low_open_rate",
                    'title'              => "Unusually Low Engagement on '{$cName}' ({$openPct}% opens)",
                    'message'            => "Completed campaign '{$cName}' (#{$cid}) recorded only {$openPct}% opens ({$openedCount}/{$perfBase}).",
                    'recommended_action' => 'Verify tracking pixel health, inbox placement (Primary vs Spam/Promotions), and subject line relevance.',
                    'metrics'            => ['opened' => $openedCount, 'base' => $perfBase, 'open_pct' => $openPct],
                ];
            }
        }

        return $incidents;
    }

    /**
     * Record a deduplicated alert and trigger in-app Admin Dashboard notifications only on initial creation.
     */
    private static function recordIncident(PDO $db, array $incident, array $settings, array &$stats): void {
        $dedupKey = substr((string)$incident['dedup_key'], 0, 160);
        $severity = in_array($incident['severity'], self::ALLOWED_SEVERITIES, true)
            ? $incident['severity']
            : self::SEVERITY_WARNING;

        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

        $chk = $db->prepare("SELECT alert_id, status FROM campaign_alerts WHERE dedup_key = :dk LIMIT 1");
        $chk->execute([':dk' => $dedupKey]);
        $existing = $chk->fetch(PDO::FETCH_OBJ);

        if ($existing) {
            $db->prepare("UPDATE campaign_alerts
                          SET occurrence_count = occurrence_count + 1,
                              last_detected_at = {$nowSql},
                              metrics_json = :m
                          WHERE alert_id = :aid")
               ->execute([
                   ':m'   => json_encode($incident['metrics'] ?? [], JSON_UNESCAPED_UNICODE),
                   ':aid' => (int)$existing->alert_id,
               ]);
            $stats['deduped']++;
            return;
        }

        $ins = $db->prepare("INSERT INTO campaign_alerts
                             (campaign_id, alert_type, severity, dedup_key, title, message, recommended_action, metrics_json, status, occurrence_count, first_detected_at, last_detected_at)
                             VALUES (:cid, :atype, :sev, :dk, :title, :msg, :rec, :m, 'unread', 1, {$nowSql}, {$nowSql})");
        $ins->execute([
            ':cid'   => $incident['campaign_id'] ?? null,
            ':atype' => substr((string)$incident['alert_type'], 0, 64),
            ':sev'   => $severity,
            ':dk'    => $dedupKey,
            ':title' => substr((string)$incident['title'], 0, 180),
            ':msg'   => (string)$incident['message'],
            ':rec'   => (string)$incident['recommended_action'],
            ':m'     => json_encode($incident['metrics'] ?? [], JSON_UNESCAPED_UNICODE),
        ]);
        $alertId = (int)$db->lastInsertId();
        $stats['created']++;
        $stats['created_alert_ids'][] = $alertId;

        if (!empty($settings['notify_in_app'])) {
            $stats['notifications_sent'] += self::dispatchDashboardNotifications($db, $alertId, $incident, $severity, $dedupKey);
        }
    }

    /**
     * Push deduplicated in-app notifications to the global top-bar Admin Dashboard `notifications` table.
     */
    private static function dispatchDashboardNotifications(PDO $db, int $alertId, array $incident, string $severity, string $dedupKey): int {
        if (!self::tableExists($db, 'notifications')) {
            return 0;
        }

        $adminIds = self::findAdminUserIds($db);
        if (empty($adminIds)) {
            return 0;
        }

        // Existing `notifications.severity` MySQL ENUM accepts 'info' | 'warning' | 'critical'
        $notifSeverity = ($severity === self::SEVERITY_CRITICAL)
            ? 'critical'
            : (($severity === self::SEVERITY_WARNING) ? 'warning' : 'info');

        $campId = !empty($incident['campaign_id']) ? (int)$incident['campaign_id'] : null;
        $actionUrl = 'index.php?route=email_campaigns/analyticsAlerts'
            . ($campId ? ('&campaign_id=' . $campId) : '');
        $title = substr((string)$incident['title'], 0, 150);
        $message = (string)$incident['message'] . ' Action: ' . (string)$incident['recommended_action'];

        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = ($driver === 'sqlite')
            ? "INSERT OR IGNORE INTO notifications (user_id, title, message, type, action_url, severity, category, dedupe_key)
               VALUES (:uid, :title, :msg, 'campaign_alert', :url, :sev, 'email_campaigns', :dk)"
            : "INSERT IGNORE INTO notifications (user_id, title, message, type, action_url, severity, category, dedupe_key)
               VALUES (:uid, :title, :msg, 'campaign_alert', :url, :sev, 'email_campaigns', :dk)";
        $stmt = $db->prepare($sql);

        $sent = 0;
        foreach ($adminIds as $uid) {
            $userDedup = 'v3ca_' . substr(hash('sha256', $dedupKey . '|' . $uid), 0, 48);
            try {
                $stmt->execute([
                    ':uid'   => $uid,
                    ':title' => $title,
                    ':msg'   => $message,
                    ':url'   => $actionUrl,
                    ':sev'   => $notifSeverity,
                    ':dk'    => $userDedup,
                ]);
                if ($stmt->rowCount() > 0) {
                    $sent++;
                }
            } catch (Throwable $e) {
                // Skip if schema omits a column cleanly
            }
        }
        return $sent;
    }

    /**
     * Resolve recipient user IDs for Admin Dashboard notifications (admin, ceo, manager).
     */
    private static function findAdminUserIds(PDO $db): array {
        try {
            if (self::tableExists($db, 'roles') && self::tableHasColumn($db, 'users', 'role_id')) {
                $activeCond = self::tableHasColumn($db, 'users', 'status') ? " AND u.status = 'active'" : '';
                $stmt = $db->query("SELECT u.user_id FROM users u
                                    JOIN roles r ON u.role_id = r.role_id
                                    WHERE r.role_name IN ('admin', 'ceo', 'manager'){$activeCond}
                                    ORDER BY u.user_id ASC LIMIT 25");
                $ids = $stmt ? ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
                if (!empty($ids)) {
                    return array_values(array_unique(array_map('intval', $ids)));
                }
            }
            $fallback = $db->query("SELECT user_id FROM users WHERE user_id > 0 ORDER BY user_id ASC LIMIT 10");
            return array_values(array_unique(array_map('intval', ($fallback ? ($fallback->fetchAll(PDO::FETCH_COLUMN) ?: []) : []))));
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Fetch indexed aggregate recipient counts grouped by campaign_id.
     */
    private static function fetchRecipientAggregates(PDO $db, array $campaignIds): array {
        $map = [];
        foreach (array_chunk($campaignIds, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->prepare("SELECT campaign_id,
                                         SUM(CASE WHEN status IN ('sent', 'delivered', 'bounced', 'complained') THEN 1 ELSE 0 END) AS sent_or_further,
                                         SUM(CASE WHEN status = 'delivered' OR delivered_at IS NOT NULL THEN 1 ELSE 0 END) AS delivered,
                                         SUM(CASE WHEN status = 'bounced' OR bounce_type = 'hard' THEN 1 ELSE 0 END) AS bounced,
                                         SUM(CASE WHEN status = 'complained' THEN 1 ELSE 0 END) AS complained,
                                         SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                                         SUM(CASE WHEN open_count > 0 OR opened_at IS NOT NULL THEN 1 ELSE 0 END) AS opened
                                  FROM campaign_recipients
                                  WHERE campaign_id IN ({$ph})
                                  GROUP BY campaign_id");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $map[(int)$row['campaign_id']] = $row;
            }
        }
        return $map;
    }

    /**
     * Fetch indexed aggregate queue counts grouped by campaign_id (including overdue stalls >30m).
     */
    private static function fetchQueueAggregates(PDO $db, array $campaignIds): array {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $overdueSql = ($driver === 'sqlite')
            ? "datetime('now', '-30 minutes')"
            : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)";
        $map = [];
        foreach (array_chunk($campaignIds, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $db->prepare("SELECT campaign_id,
                                         SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending,
                                         SUM(CASE WHEN status = 'pending' AND scheduled_at <= {$overdueSql} THEN 1 ELSE 0 END) AS overdue_pending,
                                         SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed
                                  FROM campaign_email_queue
                                  WHERE campaign_id IN ({$ph})
                                  GROUP BY campaign_id");
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $map[(int)$row['campaign_id']] = $row;
            }
        }
        return $map;
    }

    /**
     * Query campaign alert history with pagination and filtering by campaign, severity, status, and type.
     */
    public static function getAlerts(array $filters = [], int $page = 1, int $perPage = 30, ?PDO $pdo = null): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_alerts')) {
                return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
            }

            $where = ['1=1'];
            $params = [];
            if (!empty($filters['campaign_id'])) {
                $where[] = 'a.campaign_id = :cid';
                $params[':cid'] = (int)$filters['campaign_id'];
            }
            if (!empty($filters['severity']) && in_array(strtolower((string)$filters['severity']), self::ALLOWED_SEVERITIES, true)) {
                $where[] = 'a.severity = :sev';
                $params[':sev'] = strtolower((string)$filters['severity']);
            }
            if (!empty($filters['status']) && in_array(strtolower((string)$filters['status']), self::ALLOWED_STATUSES, true)) {
                $where[] = 'a.status = :st';
                $params[':st'] = strtolower((string)$filters['status']);
            }
            if (!empty($filters['alert_type'])) {
                $where[] = 'a.alert_type = :atype';
                $params[':atype'] = trim((string)$filters['alert_type']);
            }

            $whereSql = implode(' AND ', $where);
            $cntStmt = $db->prepare("SELECT COUNT(*) FROM campaign_alerts a WHERE {$whereSql}");
            $cntStmt->execute($params);
            $total = (int)$cntStmt->fetchColumn();

            $sql = "SELECT a.*, cb.name AS campaign_name,
                           ru.name AS read_by_name, resu.name AS resolved_by_name
                    FROM campaign_alerts a
                    LEFT JOIN campaigns_broadcast cb ON cb.campaign_id = a.campaign_id
                    LEFT JOIN users ru ON ru.user_id = a.read_by
                    LEFT JOIN users resu ON resu.user_id = a.resolved_by
                    WHERE {$whereSql}
                    ORDER BY CASE a.status WHEN 'unread' THEN 0 WHEN 'read' THEN 1 ELSE 2 END ASC,
                             CASE a.severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END ASC,
                             a.last_detected_at DESC,
                             a.alert_id DESC
                    LIMIT :lim OFFSET :off";
            $stmt = $db->prepare($sql);
            foreach ($params as $k => $v) {
                $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
            $stmt->execute();

            return [
                'rows'        => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => max(1, (int)ceil($total / $perPage)),
            ];
        } catch (Throwable $e) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }
    }

    /**
     * Count active and historical campaign alerts for badges & dashboard summary cards.
     */
    public static function getAlertSummaryCounts(?int $campaignId = null, ?PDO $pdo = null): array {
        $empty = [
            'critical'      => 0,
            'warning'       => 0,
            'informational' => 0,
            'unread'        => 0,
            'read'          => 0,
            'resolved'      => 0,
            'active_total'  => 0,
            'total'         => 0,
        ];
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_alerts')) {
                return $empty;
            }
            $where = ($campaignId && $campaignId > 0) ? 'WHERE campaign_id = :cid' : '';
            $sql = "SELECT COUNT(*) AS total,
                           SUM(CASE WHEN status = 'unread' THEN 1 ELSE 0 END) AS unread,
                           SUM(CASE WHEN status = 'read' THEN 1 ELSE 0 END) AS read_cnt,
                           SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) AS resolved_cnt,
                           SUM(CASE WHEN status != 'resolved' AND severity = 'critical' THEN 1 ELSE 0 END) AS crit_active,
                           SUM(CASE WHEN status != 'resolved' AND severity = 'warning' THEN 1 ELSE 0 END) AS warn_active,
                           SUM(CASE WHEN status != 'resolved' AND severity = 'informational' THEN 1 ELSE 0 END) AS info_active
                    FROM campaign_alerts {$where}";
            $stmt = $db->prepare($sql);
            if ($campaignId && $campaignId > 0) {
                $stmt->bindValue(':cid', $campaignId, PDO::PARAM_INT);
            }
            $stmt->execute();
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return $empty;
            }
            $crit = (int)($r['crit_active'] ?? 0);
            $warn = (int)($r['warn_active'] ?? 0);
            $info = (int)($r['info_active'] ?? 0);
            return [
                'critical'      => $crit,
                'warning'       => $warn,
                'informational' => $info,
                'unread'        => (int)($r['unread'] ?? 0),
                'read'          => (int)($r['read_cnt'] ?? 0),
                'resolved'      => (int)($r['resolved_cnt'] ?? 0),
                'active_total'  => $crit + $warn + $info,
                'total'         => (int)($r['total'] ?? 0),
            ];
        } catch (Throwable $e) {
            return $empty;
        }
    }

    /**
     * Mark a single campaign alert as read (only if currently unread).
     */
    public static function markAlertRead(int $alertId, ?int $userId = null, ?PDO $pdo = null): array {
        if ($alertId <= 0) {
            return ['success' => false, 'error' => 'Invalid alert ID.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $chk = $db->prepare("SELECT alert_id, campaign_id, status FROM campaign_alerts WHERE alert_id = :aid LIMIT 1");
            $chk->execute([':aid' => $alertId]);
            $row = $chk->fetch(PDO::FETCH_OBJ);
            if (!$row) {
                return ['success' => false, 'error' => 'Alert not found.'];
            }
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

            if ($row->status === 'unread') {
                $db->prepare("UPDATE campaign_alerts SET status = 'read', read_by = :uid, read_at = {$nowSql} WHERE alert_id = :aid")
                   ->execute([':uid' => $userId, ':aid' => $alertId]);
                if (class_exists('CampaignAudit')) {
                    CampaignAudit::recordAction($userId, 'alert_read', $row->campaign_id ? (int)$row->campaign_id : null, 'campaign_alert', $alertId, 1, []);
                }
            }
            return ['success' => true, 'message' => "Alert #{$alertId} marked as read."];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to mark alert read: ' . $e->getMessage()];
        }
    }

    /**
     * Mark a single campaign alert as resolved with an optional resolution note.
     */
    public static function resolveAlert(int $alertId, ?int $userId = null, string $note = '', ?PDO $pdo = null): array {
        if ($alertId <= 0) {
            return ['success' => false, 'error' => 'Invalid alert ID.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $chk = $db->prepare("SELECT alert_id, campaign_id, status FROM campaign_alerts WHERE alert_id = :aid LIMIT 1");
            $chk->execute([':aid' => $alertId]);
            $row = $chk->fetch(PDO::FETCH_OBJ);
            if (!$row) {
                return ['success' => false, 'error' => 'Alert not found.'];
            }
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";
            $cleanNote = substr(trim($note), 0, 250);

            $db->prepare("UPDATE campaign_alerts
                          SET status = 'resolved',
                              read_by = COALESCE(read_by, :uid1),
                              read_at = COALESCE(read_at, {$nowSql}),
                              resolved_by = :uid2,
                              resolved_at = {$nowSql},
                              resolution_note = :note
                          WHERE alert_id = :aid")
               ->execute([
                   ':uid1' => $userId,
                   ':uid2' => $userId,
                   ':note' => $cleanNote !== '' ? $cleanNote : null,
                   ':aid'  => $alertId,
               ]);

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'alert_resolved', $row->campaign_id ? (int)$row->campaign_id : null, 'campaign_alert', $alertId, 1, [
                    'resolution_note' => $cleanNote,
                    'previous_status' => $row->status,
                ]);
            }

            return ['success' => true, 'message' => "Alert #{$alertId} marked as resolved."];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to resolve alert: ' . $e->getMessage()];
        }
    }

    /**
     * Mark all unread alerts (globally or for one campaign) as read.
     */
    public static function markAllAlertsRead(?int $campaignId = null, ?int $userId = null, ?PDO $pdo = null): array {
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_alerts')) {
                return ['success' => false, 'error' => 'Campaign alerts table unavailable.', 'affected_count' => 0];
            }
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

            $sql = "UPDATE campaign_alerts SET status = 'read', read_by = :uid, read_at = {$nowSql} WHERE status = 'unread'";
            $params = [':uid' => $userId];
            if ($campaignId && $campaignId > 0) {
                $sql .= " AND campaign_id = :cid";
                $params[':cid'] = $campaignId;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $cnt = (int)$stmt->rowCount();

            return ['success' => true, 'affected_count' => $cnt, 'message' => "Marked {$cnt} alert(s) as read."];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to mark alerts read: ' . $e->getMessage(), 'affected_count' => 0];
        }
    }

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
}
