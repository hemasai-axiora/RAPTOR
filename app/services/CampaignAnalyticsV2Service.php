<?php
/**
 * Raptor CRM - Campaign Analytics V2 Read-Only Engine (Phase 2)
 *
 * Strictly governed by `analytics_v2_enabled` (default OFF).
 * All queries are SELECT-only, indexed, LIMIT-bounded, exception-isolated,
 * and backed by short caching (30-60s aggregates, 3600s DNS lookups) so active
 * campaign queues experience zero lock contention.
 */

class CampaignAnalyticsV2Service {

    private static array $requestCache = [];

    private const SCANNER_UA_PATTERNS = [
        'Barracuda', 'Proofpoint', 'Mimecast', 'SafeLinks', 'ATP',
        'Symantec', 'TrendMicro', 'FireEye', 'SpamTitan', 'Sophos',
        'Googlebot', 'bingbot', 'Bytespider', 'AhrefsBot', 'SemrushBot',
        'curl/', 'Wget/', 'python-requests', 'HeadlessChrome'
    ];

    /**
     * Check whether Analytics V2 is enabled in `settings` (default OFF).
     */
    public static function isV2Enabled(?PDO $pdo = null): bool {
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = 'analytics_v2_enabled' LIMIT 1");
            $stmt->execute();
            $val = strtolower(trim((string)$stmt->fetchColumn()));
            return in_array($val, ['1', 'true', 'yes', 'on'], true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Clear in-process cache (useful across isolated unit test runs).
     */
    public static function clearMemoryCache(): void {
        self::$requestCache = [];
    }

    /**
     * Short-lived read cache backed by `analytics_cache` (gracefully degrades to memory-only if table absent).
     */
    public static function remember(string $cacheKey, int $ttlSeconds, callable $loader, ?PDO $pdo = null): mixed {
        $now = time();
        if (isset(self::$requestCache[$cacheKey]) && self::$requestCache[$cacheKey]['exp'] > $now) {
            return self::$requestCache[$cacheKey]['val'];
        }

        $db = null;
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT payload_json, expires_at FROM analytics_cache WHERE cache_key = :k LIMIT 1");
            $stmt->execute([':k' => $cacheKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['expires_at'])) {
                $expTs = strtotime((string)$row['expires_at'] . ' UTC') ?: strtotime((string)$row['expires_at']);
                if ($expTs > $now) {
                    $decoded = json_decode((string)$row['payload_json'], true);
                    if (is_array($decoded) && array_key_exists('v', $decoded)) {
                        self::$requestCache[$cacheKey] = ['val' => $decoded['v'], 'exp' => $expTs];
                        return $decoded['v'];
                    }
                }
            }
        } catch (Throwable $e) {
            // Table absent before Migration 0092 — continue cleanly without cache persistence
        }

        $value = $loader();
        $expTime = $now + max(5, $ttlSeconds);
        self::$requestCache[$cacheKey] = ['val' => $value, 'exp' => $expTime];

        if ($db) {
            try {
                $expStr = gmdate('Y-m-d H:i:s', $expTime);
                $json = json_encode(['v' => $value], JSON_UNESCAPED_UNICODE);
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $up = $db->prepare("INSERT OR REPLACE INTO analytics_cache (cache_key, payload_json, expires_at, updated_at) VALUES (:k, :p, :e, datetime('now'))");
                } else {
                    $up = $db->prepare("INSERT INTO analytics_cache (cache_key, payload_json, expires_at) VALUES (:k, :p, :e)
                                        ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), expires_at = VALUES(expires_at)");
                }
                $up->execute([':k' => $cacheKey, ':p' => $json, ':e' => $expStr]);
            } catch (Throwable $e) {}
        }

        return $value;
    }

    /**
     * Evaluate whether an engagement User-Agent matches known security-scanner / crawler signatures.
     */
    public static function isLikelyScannerUserAgent(?string $ua): bool {
        $uaStr = trim((string)$ua);
        if ($uaStr === '') {
            return false;
        }
        foreach (self::SCANNER_UA_PATTERNS as $sig) {
            if (stripos($uaStr, $sig) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Build complete Phase 2 read-only payload with per-panel error isolation.
     */
    public static function getV2DashboardData(?int $campaignId, ?object $selectedCampaign, array $metrics, array $filters = []): array {
        $db = Database::getInstance()->getConnection();
        $fromDate = !empty($filters['from_date']) ? trim((string)$filters['from_date']) : null;
        $toDate = !empty($filters['to_date']) ? trim((string)$filters['to_date']) : null;
        $recipFilter = trim((string)($filters['recip_filter'] ?? 'all'));
        $recipPage = max(1, (int)($filters['recip_page'] ?? 1));

        $safeCall = static function (callable $fn, mixed $fallback, string $label): array {
            try {
                return ['ok' => true, 'data' => $fn(), 'error' => null];
            } catch (Throwable $e) {
                error_log("[CampaignAnalyticsV2Service::{$label}] " . $e->getMessage());
                return ['ok' => false, 'data' => $fallback, 'error' => "Unable to load {$label} right now."];
            }
        };

        $details = $safeCall(
            fn() => self::getCampaignDetailsCard($campaignId, $selectedCampaign, $metrics, $db),
            null,
            'campaign details'
        );

        $progress = $safeCall(
            fn() => self::getSendProgressAndEta($campaignId, $db),
            ['sent' => 0, 'queued' => 0, 'failed' => 0, 'total' => 0, 'percent' => 0.0, 'rate_per_min' => 0.0, 'eta_minutes' => null, 'estimated_finish_utc' => null],
            'send progress'
        );

        $extendedKpis = $safeCall(
            fn() => self::getExtendedKpis($campaignId, $metrics, $db),
            [
                'unsubscribe_count' => 0, 'unsubscribe_rate' => 0.0,
                'failed_count' => 0, 'queued_count' => 0, 'suppressed_count' => 0,
                'replies_goals_count' => 0,
                'unique_opens' => (int)($metrics['opened'] ?? 0), 'total_opens' => (int)($metrics['opened'] ?? 0),
                'unique_clicks' => (int)($metrics['clicked'] ?? 0), 'total_clicks' => (int)($metrics['clicked'] ?? 0),
                'likely_bot_opens' => 0, 'likely_bot_clicks' => 0,
                'human_opens' => (int)($metrics['opened'] ?? 0), 'human_clicks' => (int)($metrics['clicked'] ?? 0),
                'human_open_rate' => (float)($metrics['rates']['open_rate'] ?? 0), 'human_click_rate' => (float)($metrics['rates']['click_rate'] ?? 0),
                'total_open_rate' => (float)($metrics['rates']['open_rate'] ?? 0), 'total_click_rate' => (float)($metrics['rates']['click_rate'] ?? 0),
                'total_ctor' => (float)($metrics['rates']['ctor'] ?? 0),
            ],
            'KPI telemetry'
        );

        $timeSeries = $safeCall(
            fn() => self::getEngagementTimeSeries($campaignId, $selectedCampaign, $fromDate, $toDate, $db),
            ['granularity' => 'hourly', 'buckets' => []],
            'engagement chart'
        );

        $recipients = $safeCall(
            fn() => self::getRecipientDrilldown($campaignId, $recipFilter, $recipPage, 25, $db),
            ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'total_pages' => 1, 'filter' => $recipFilter],
            'recipient drill-down'
        );

        $linkReport = $safeCall(
            fn() => self::getLinkReport($campaignId, $selectedCampaign, $fromDate, $toDate, 50, $db),
            ['link_tracking_enabled' => true, 'links' => []],
            'link report'
        );

        $sendingDomain = '';
        if ($selectedCampaign && !empty($selectedCampaign->from_email) && str_contains((string)$selectedCampaign->from_email, '@')) {
            $sendingDomain = strtolower(trim((string)substr(strrchr((string)$selectedCampaign->from_email, '@') ?: '', 1)));
        }
        $domainAuth = $safeCall(
            fn() => self::getDomainAuthAndBlocklist($sendingDomain, $db),
            ['domain' => $sendingDomain, 'spf' => 'unknown', 'dkim' => 'unknown', 'dmarc' => 'unknown', 'blocklist_status' => 'unavailable', 'blocklist_hits' => []],
            'domain authentication'
        );

        $sesReputation = $safeCall(
            fn() => self::getSesAccountReputation($db),
            ['sent' => 0, 'delivered' => 0, 'bounced' => 0, 'complained' => 0, 'bounce_rate' => 0.0, 'complaint_rate' => 0.0, 'status' => 'healthy'],
            'SES account reputation'
        );

        return [
            'generated_at_utc' => gmdate('Y-m-d H:i:s'),
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'details' => $details,
            'progress' => $progress,
            'kpis' => $extendedKpis,
            'timeseries' => $timeSeries,
            'recipients' => $recipients,
            'links' => $linkReport,
            'domain_auth' => $domainAuth,
            'ses_reputation' => $sesReputation,
        ];
    }

    /**
     * 1. Campaign Details Card + Dynamic Health Badge
     */
    public static function getCampaignDetailsCard(?int $campaignId, ?object $selectedCampaign, array $metrics, ?PDO $pdo = null): ?array {
        if (!$campaignId || !$selectedCampaign) {
            return null;
        }
        $bounceRate = (float)($metrics['rates']['bounce_rate'] ?? 0.0);
        $compRate = (float)($metrics['rates']['complaint_rate'] ?? 0.0);

        if ($bounceRate > 2.0 || $compRate > 0.1) {
            $health = ['label' => 'Critical', 'badge' => 'danger'];
        } elseif ($bounceRate > 1.5 || $compRate > 0.08) {
            $health = ['label' => 'Warning', 'badge' => 'warning'];
        } else {
            $health = ['label' => 'Healthy', 'badge' => 'success'];
        }

        $audienceLabel = 'All Eligible Contacts';
        if (!empty($selectedCampaign->segment_name)) {
            $audienceLabel = 'Segment: ' . $selectedCampaign->segment_name;
        } elseif (!empty($selectedCampaign->list_name)) {
            $audienceLabel = 'List: ' . $selectedCampaign->list_name;
        }

        return [
            'campaign_id' => (int)$selectedCampaign->campaign_id,
            'name' => (string)$selectedCampaign->name,
            'subject' => (string)($selectedCampaign->subject_a ?? ''),
            'from_name' => (string)($selectedCampaign->from_name ?? ''),
            'from_email' => (string)($selectedCampaign->from_email ?? ''),
            'template_name' => (string)($selectedCampaign->template_name ?? 'Custom HTML'),
            'audience' => $audienceLabel,
            'started_at' => (string)($selectedCampaign->started_at ?? $selectedCampaign->created_at ?? ''),
            'created_by' => (string)($selectedCampaign->creator_name ?? 'System'),
            'status' => (string)($selectedCampaign->status ?? 'draft'),
            'health' => $health,
            'bounce_rate' => $bounceRate,
            'complaint_rate' => $compRate,
        ];
    }

    /**
     * 2. Send Progress Bar & ETA (queries indexed campaign_recipients — never locks live send queue).
     */
    public static function getSendProgressAndEta(?int $campaignId, ?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $cidKey = $campaignId ? (string)(int)$campaignId : 'all';

        return self::remember("v2_progress_{$cidKey}", 30, function () use ($db, $campaignId): array {
            $where = $campaignId ? ('WHERE campaign_id = ' . (int)$campaignId . ' ') : '';
            $sent = 0;
            $queued = 0;
            $failed = 0;
            $stmt = $db->query("SELECT status, COUNT(*) AS cnt FROM campaign_recipients {$where}GROUP BY status");
            foreach ($stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $st = strtolower((string)($r['status'] ?? ''));
                $cnt = (int)$r['cnt'];
                if (in_array($st, ['sent', 'delivered', 'bounced', 'complained'], true)) {
                    $sent += $cnt;
                } elseif ($st === 'queued' || $st === 'pending') {
                    $queued += $cnt;
                } elseif ($st === 'failed') {
                    $failed += $cnt;
                }
            }

            $total = $sent + $queued + $failed;
            $percent = ($total > 0) ? min(100.0, round((($sent + $failed) / $total) * 100, 1)) : 0.0;

            // Average send rate over last 15 minutes using recipient sent_at timestamps
            $since15m = gmdate('Y-m-d H:i:s', time() - 900);
            $rSql = "SELECT COUNT(*) FROM campaign_recipients WHERE sent_at >= :since";
            $params = [':since' => $since15m];
            if ($campaignId) {
                $rSql .= " AND campaign_id = :cid";
                $params[':cid'] = (int)$campaignId;
            }
            $rStmt = $db->prepare($rSql);
            $rStmt->execute($params);
            $sentLast15m = (int)$rStmt->fetchColumn();
            $ratePerMin = round($sentLast15m / 15.0, 2);

            $etaMinutes = null;
            $estFinishUtc = null;
            if ($queued > 0 && $ratePerMin > 0) {
                $etaMinutes = (int)ceil($queued / $ratePerMin);
                $estFinishUtc = gmdate('Y-m-d H:i:s', time() + ($etaMinutes * 60));
            }

            return [
                'sent' => $sent,
                'queued' => $queued,
                'failed' => $failed,
                'total' => $total,
                'percent' => $percent,
                'sent_last_15m' => $sentLast15m,
                'rate_per_min' => $ratePerMin,
                'eta_minutes' => $etaMinutes,
                'estimated_finish_utc' => $estFinishUtc,
            ];
        }, $db);
    }

    /**
     * 3, 4 & 10. Extended KPIs, Unique/Total Metrics & Read-Only Bot/Scanner Classification.
     */
    public static function getExtendedKpis(?int $campaignId, array $metrics, ?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $cidKey = $campaignId ? (string)(int)$campaignId : 'all';

        return self::remember("v2_kpis_{$cidKey}", 30, function () use ($db, $campaignId, $metrics): array {
            $sent = (int)($metrics['sent'] ?? 0);
            $delivered = (int)($metrics['delivered'] ?? 0);
            $uniqueOpens = (int)($metrics['opened'] ?? 0);
            $uniqueClicks = (int)($metrics['clicked'] ?? 0);
            $unsubCount = (int)($metrics['unsubscribed'] ?? 0);
            $queuedCount = (int)($metrics['queued'] ?? 0);
            $failedCount = (int)($metrics['failed'] ?? 0);

            $totalOpens = $uniqueOpens;
            $totalClicks = $uniqueClicks;
            $suppressedCount = 0;

            try {
                $where = $campaignId ? ('WHERE campaign_id = ' . (int)$campaignId . ' ') : '';
                $sumStmt = $db->query("SELECT COALESCE(SUM(open_count), 0) AS t_opens, COALESCE(SUM(click_count), 0) AS t_clicks FROM campaign_recipients {$where}");
                $sumRow = $sumStmt ? $sumStmt->fetch(PDO::FETCH_ASSOC) : null;
                if ($sumRow) {
                    $totalOpens = max($uniqueOpens, (int)($sumRow['t_opens'] ?? 0));
                    $totalClicks = max($uniqueClicks, (int)($sumRow['t_clicks'] ?? 0));
                }
            } catch (Throwable $e) {}

            // Count suppressed contacts cleanly via indexed campaign_suppressions
            try {
                if ($campaignId) {
                    $sStmt = $db->prepare("SELECT COUNT(*) FROM campaign_recipients r INNER JOIN campaign_suppressions s ON s.email = r.email WHERE r.campaign_id = :cid");
                    $sStmt->execute([':cid' => (int)$campaignId]);
                    $suppressedCount = (int)$sStmt->fetchColumn();
                } else {
                    $suppressedCount = (int)$db->query("SELECT COUNT(*) FROM campaign_suppressions")->fetchColumn();
                }
            } catch (Throwable $e) {}

            // Read-only Bot / Scanner detection (within 3 seconds of send/delivery OR known scanner UA)
            $botOpens = 0;
            $botClicks = 0;
            $botOpenRecips = [];
            $botClickRecips = [];
            try {
                $evSql = "SELECT e.event_id, e.recipient_id, e.event_type, e.user_agent, e.created_at,
                                 r.sent_at, r.delivered_at
                          FROM campaign_email_events e
                          LEFT JOIN campaign_recipients r ON e.recipient_id = r.recipient_id
                          WHERE e.event_type IN ('open', 'click')";
                $params = [];
                if ($campaignId) {
                    $evSql .= " AND e.campaign_id = :cid";
                    $params[':cid'] = (int)$campaignId;
                }
                $evSql .= " ORDER BY e.event_id DESC LIMIT 10000";
                $evStmt = $db->prepare($evSql);
                $evStmt->execute($params);
                foreach ($evStmt->fetchAll(PDO::FETCH_ASSOC) as $ev) {
                    $isBot = self::isLikelyScannerUserAgent($ev['user_agent'] ?? '');
                    if (!$isBot && !empty($ev['created_at'])) {
                        $refTsStr = !empty($ev['delivered_at']) ? $ev['delivered_at'] : ($ev['sent_at'] ?? '');
                        if ($refTsStr !== '') {
                            $evTs = strtotime((string)$ev['created_at'] . ' UTC') ?: strtotime((string)$ev['created_at']);
                            $refTs = strtotime((string)$refTsStr . ' UTC') ?: strtotime((string)$refTsStr);
                            if ($evTs && $refTs && ($evTs - $refTs) >= 0 && ($evTs - $refTs) <= 3) {
                                $isBot = true;
                            }
                        }
                    }
                    if ($isBot) {
                        $rid = (int)($ev['recipient_id'] ?? 0);
                        if (($ev['event_type'] ?? '') === 'open') {
                            $botOpens++;
                            if ($rid > 0) {
                                $botOpenRecips[$rid] = true;
                            }
                        } else {
                            $botClicks++;
                            if ($rid > 0) {
                                $botClickRecips[$rid] = true;
                            }
                        }
                    }
                }
            } catch (Throwable $e) {}

            // Replies / goal conversions (read-only count from campaign_email_events or crm inbox if present)
            $repliesGoals = 0;
            try {
                if ($campaignId) {
                    $gStmt = $db->prepare("SELECT COUNT(*) FROM campaign_email_events WHERE campaign_id = :cid AND event_type IN ('reply', 'goal')");
                    $gStmt->execute([':cid' => (int)$campaignId]);
                    $repliesGoals = (int)$gStmt->fetchColumn();
                }
            } catch (Throwable $e) {}

            $rateBase = ($delivered > 0) ? $delivered : $sent;
            $humanOpens = max(0, $uniqueOpens - count($botOpenRecips));
            $humanClicks = max(0, $uniqueClicks - count($botClickRecips));

            return [
                'unsubscribe_count' => $unsubCount,
                'unsubscribe_rate' => ($rateBase > 0) ? round(($unsubCount / $rateBase) * 100, 2) : 0.0,
                'failed_count' => $failedCount,
                'queued_count' => $queuedCount,
                'suppressed_count' => $suppressedCount,
                'replies_goals_count' => $repliesGoals,
                'unique_opens' => $uniqueOpens,
                'total_opens' => $totalOpens,
                'unique_clicks' => $uniqueClicks,
                'total_clicks' => $totalClicks,
                'likely_bot_opens' => $botOpens,
                'likely_bot_clicks' => $botClicks,
                'human_opens' => $humanOpens,
                'human_clicks' => $humanClicks,
                'human_open_rate' => ($rateBase > 0) ? min(100.0, round(($humanOpens / $rateBase) * 100, 1)) : 0.0,
                'human_click_rate' => ($rateBase > 0) ? min(100.0, round(($humanClicks / $rateBase) * 100, 1)) : 0.0,
                'total_open_rate' => ($rateBase > 0) ? round(($totalOpens / $rateBase) * 100, 1) : 0.0,
                'total_click_rate' => ($rateBase > 0) ? round(($totalClicks / $rateBase) * 100, 1) : 0.0,
                'total_ctor' => ($totalOpens > 0) ? round(($totalClicks / $totalOpens) * 100, 1) : 0.0,
            ];
        }, $db);
    }

    /**
     * 5. Opens & Clicks Over Time (Hourly for first 48h, Daily thereafter; SELECT-only with LIMIT 10000).
     */
    public static function getEngagementTimeSeries(?int $campaignId, ?object $selectedCampaign = null, ?string $fromDate = null, ?string $toDate = null, ?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $cidKey = ($campaignId ? (int)$campaignId : 'all') . '_' . ($fromDate ?: 'none') . '_' . ($toDate ?: 'none');

        return self::remember("v2_ts_{$cidKey}", 60, function () use ($db, $campaignId, $selectedCampaign, $fromDate, $toDate): array {
            $sql = "SELECT event_type, created_at FROM campaign_email_events WHERE event_type IN ('open', 'click')";
            $params = [];
            if ($campaignId) {
                $sql .= " AND campaign_id = :cid";
                $params[':cid'] = (int)$campaignId;
            }
            if ($fromDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
                $sql .= " AND created_at >= :fdate";
                $params[':fdate'] = $fromDate . ' 00:00:00';
            }
            if ($toDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
                $sql .= " AND created_at <= :tdate";
                $params[':tdate'] = $toDate . ' 23:59:59';
            }
            $sql .= " ORDER BY created_at ASC LIMIT 10000";

            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $startTs = null;
            if ($selectedCampaign && !empty($selectedCampaign->started_at)) {
                $startTs = strtotime((string)$selectedCampaign->started_at . ' UTC') ?: strtotime((string)$selectedCampaign->started_at);
            }
            if (!$startTs && !empty($rows[0]['created_at'])) {
                $startTs = strtotime((string)$rows[0]['created_at'] . ' UTC') ?: strtotime((string)$rows[0]['created_at']);
            }
            if (!$startTs) {
                $startTs = time();
            }

            $buckets = [];
            foreach ($rows as $row) {
                $ts = strtotime((string)$row['created_at'] . ' UTC') ?: strtotime((string)$row['created_at']);
                if (!$ts) {
                    continue;
                }
                $ageHours = max(0, ($ts - $startTs) / 3600);
                if ($ageHours <= 48) {
                    $key = gmdate('Y-m-d H:00', $ts);
                    $label = gmdate('M j H:00', $ts);
                    $mode = 'hourly';
                } else {
                    $key = gmdate('Y-m-d', $ts);
                    $label = gmdate('M j', $ts);
                    $mode = 'daily';
                }
                if (!isset($buckets[$key])) {
                    $buckets[$key] = ['key' => $key, 'label' => $label, 'mode' => $mode, 'opens' => 0, 'clicks' => 0];
                }
                if ($row['event_type'] === 'open') {
                    $buckets[$key]['opens']++;
                } else {
                    $buckets[$key]['clicks']++;
                }
            }

            ksort($buckets);
            return [
                'start_utc' => gmdate('Y-m-d H:i:s', $startTs),
                'buckets' => array_values($buckets),
            ];
        }, $db);
    }

    /**
     * 6. Recipient Drill-Down Table (Paginated, Indexed SELECT with LIMIT 25 + CRM Contact link).
     */
    public static function getRecipientDrilldown(?int $campaignId, string $filter = 'all', int $page = 1, int $perPage = 25, ?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $allowedFilters = ['all', 'opened', 'clicked', 'bounced', 'failed'];
        $cleanFilter = in_array($filter, $allowedFilters, true) ? $filter : 'all';
        $page = max(1, $page);
        $perPage = max(5, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $whereParts = [];
        $params = [];
        if ($campaignId && $campaignId > 0) {
            $whereParts[] = 'r.campaign_id = :cid';
            $params[':cid'] = (int)$campaignId;
        }
        if ($cleanFilter === 'opened') {
            $whereParts[] = '(r.open_count > 0 OR r.opened_at IS NOT NULL)';
        } elseif ($cleanFilter === 'clicked') {
            $whereParts[] = '(r.click_count > 0 OR r.clicked_at IS NOT NULL)';
        } elseif ($cleanFilter === 'bounced') {
            $whereParts[] = "r.status = 'bounced'";
        } elseif ($cleanFilter === 'failed') {
            $whereParts[] = "r.status = 'failed'";
        }

        $whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';

        $cntStmt = $db->prepare("SELECT COUNT(*) FROM campaign_recipients r {$whereSql}");
        $cntStmt->execute($params);
        $total = (int)$cntStmt->fetchColumn();
        $totalPages = max(1, (int)ceil($total / $perPage));

        $hasCancelTable = false;
        try {
            $drv = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $hasCancelTable = ($drv === 'sqlite')
                ? (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='campaign_recipient_cancellations'")->fetch()
                : (bool)$db->query("SHOW TABLES LIKE 'campaign_recipient_cancellations'")->fetch();
        } catch (Throwable $e) {}

        $statusExpr = $hasCancelTable
            ? "CASE WHEN crc.recipient_id IS NOT NULL THEN 'cancelled' ELSE r.status END AS status"
            : "r.status";
        $crcJoin = $hasCancelTable
            ? "LEFT JOIN campaign_recipient_cancellations crc ON crc.recipient_id = r.recipient_id"
            : "";

        $sql = "SELECT r.recipient_id, r.campaign_id, r.contact_id, r.email, r.subject_variant,
                       {$statusExpr}, r.sent_at, r.delivered_at, r.opened_at, r.open_count,
                       r.clicked_at, r.click_count, r.bounce_type, r.bounce_reason,
                       cnt.first_name, cnt.last_name, cnt.company_name
                FROM campaign_recipients r
                LEFT JOIN campaign_contacts cnt ON r.contact_id = cnt.contact_id
                {$crcJoin}
                {$whereSql}
                ORDER BY r.recipient_id DESC
                LIMIT {$perPage} OFFSET {$offset}";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['contact_name'] = trim((string)($r['first_name'] ?? '') . ' ' . (string)($r['last_name'] ?? ''));
            $r['crm_url'] = 'index.php?route=email_campaigns/contacts&search=' . urlencode((string)$r['email']);
        }
        unset($r);

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'filter' => $cleanFilter,
        ];
    }

    /**
     * 7. Link Report (Unique + Total clicks per URL, UTM tags parsed, Track Clicks status label).
     */
    public static function getLinkReport(?int $campaignId, ?object $selectedCampaign = null, ?string $fromDate = null, ?string $toDate = null, int $limit = 50, ?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $linkTrackingEnabled = true;
        if ($selectedCampaign && property_exists($selectedCampaign, 'track_clicks')) {
            $linkTrackingEnabled = ((int)$selectedCampaign->track_clicks === 1);
        }

        $sql = "SELECT target_url, COUNT(*) AS total_clicks, COUNT(DISTINCT recipient_id) AS unique_clicks
                FROM campaign_email_events
                WHERE event_type = 'click' AND target_url IS NOT NULL AND target_url != ''";
        $params = [];
        if ($campaignId) {
            $sql .= " AND campaign_id = :cid";
            $params[':cid'] = (int)$campaignId;
        }
        if ($fromDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $sql .= " AND created_at >= :fdate";
            $params[':fdate'] = $fromDate . ' 00:00:00';
        }
        if ($toDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            $sql .= " AND created_at <= :tdate";
            $params[':tdate'] = $toDate . ' 23:59:59';
        }
        $sql .= " GROUP BY target_url ORDER BY total_clicks DESC LIMIT " . max(1, min(100, $limit));

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $raw = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $links = [];
        foreach ($raw as $row) {
            $url = (string)$row['target_url'];
            $utm = [];
            $queryStr = parse_url($url, PHP_URL_QUERY);
            if (is_string($queryStr) && $queryStr !== '') {
                parse_str($queryStr, $qArr);
                foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $uk) {
                    if (!empty($qArr[$uk])) {
                        $utm[$uk] = (string)$qArr[$uk];
                    }
                }
            }
            $links[] = [
                'target_url' => $url,
                'unique_clicks' => (int)$row['unique_clicks'],
                'total_clicks' => (int)$row['total_clicks'],
                'utm' => $utm,
            ];
        }

        return [
            'link_tracking_enabled' => $linkTrackingEnabled,
            'links' => $links,
        ];
    }

    /**
     * Variant of remember() allowing TTL selection from the computed value (e.g., 420s for unavailable DNSBL vs 3600s).
     */
    private static function rememberDynamic(string $cacheKey, callable $loader, callable $ttlSelector, ?PDO $pdo = null): mixed {
        $now = time();
        if (isset(self::$requestCache[$cacheKey]) && self::$requestCache[$cacheKey]['exp'] > $now) {
            return self::$requestCache[$cacheKey]['val'];
        }

        $db = null;
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT payload_json, expires_at FROM analytics_cache WHERE cache_key = :k LIMIT 1");
            $stmt->execute([':k' => $cacheKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['expires_at'])) {
                $expTs = strtotime((string)$row['expires_at'] . ' UTC') ?: strtotime((string)$row['expires_at']);
                if ($expTs > $now) {
                    $decoded = json_decode((string)$row['payload_json'], true);
                    if (is_array($decoded) && array_key_exists('v', $decoded)) {
                        self::$requestCache[$cacheKey] = ['val' => $decoded['v'], 'exp' => $expTs];
                        return $decoded['v'];
                    }
                }
            }
        } catch (Throwable $e) {}

        $value = $loader();
        $ttl = max(5, (int)$ttlSelector($value));
        $expTime = $now + $ttl;
        self::$requestCache[$cacheKey] = ['val' => $value, 'exp' => $expTime];

        if ($db) {
            try {
                $expStr = gmdate('Y-m-d H:i:s', $expTime);
                $json = json_encode(['v' => $value], JSON_UNESCAPED_UNICODE);
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $up = $db->prepare("INSERT OR REPLACE INTO analytics_cache (cache_key, payload_json, expires_at, updated_at) VALUES (:k, :p, :e, datetime('now'))");
                } else {
                    $up = $db->prepare("INSERT INTO analytics_cache (cache_key, payload_json, expires_at) VALUES (:k, :p, :e)
                                        ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json), expires_at = VALUES(expires_at)");
                }
                $up->execute([':k' => $cacheKey, ':p' => $json, ':e' => $expStr]);
            } catch (Throwable $e) {}
        }

        return $value;
    }

    /**
     * Classify raw Spamhaus DBL A-record IPv4 replies strictly:
     * - 127.255.255.x (public resolver error / query refusal) -> 'unavailable' (NEVER 'listed')
     * - 127.0.1.x (real Spamhaus DBL listing) -> 'listed'
     * - empty -> 'clean'
     */
    public static function classifySpamhausResult(array $records): array {
        $realHits = [];
        $hasErrorReply = false;

        foreach ($records as $rec) {
            $ip = is_array($rec) ? trim((string)($rec['ip'] ?? '')) : trim((string)$rec);
            if ($ip === '') {
                continue;
            }
            if (str_starts_with($ip, '127.255.255.')) {
                $hasErrorReply = true;
                continue;
            }
            if (preg_match('/^127\.0\.(1|25[0-4]|\d{1,3})\.\d{1,3}$/', $ip)) {
                $realHits[] = $ip;
            }
        }

        if (!empty($realHits)) {
            return ['status' => 'listed', 'hits' => array_values(array_unique($realHits)), 'ttl' => 3600];
        }
        if ($hasErrorReply) {
            return ['status' => 'unavailable', 'hits' => [], 'ttl' => 420];
        }
        return ['status' => 'clean', 'hits' => [], 'ttl' => 3600];
    }

    /**
     * 8. Domain Authentication & Blocklist Check (SPF, DKIM, DMARC cached 1h; DNSBL cached 1h valid or 7m when unavailable).
     */
    public static function getDomainAuthAndBlocklist(
        string $domain,
        ?PDO $pdo = null,
        ?callable $dnsLookup = null,
        ?callable $dnsblLookup = null
    ): array {
        $cleanDomain = strtolower(trim($domain));
        $db = $pdo ?: Database::getInstance()->getConnection();

        if ($cleanDomain === '') {
            try {
                $cleanDomain = strtolower(trim((string)$db->query("SELECT domain_name FROM campaign_domains ORDER BY is_default DESC, domain_id ASC LIMIT 1")->fetchColumn()));
            } catch (Throwable $e) {}
        }
        if ($cleanDomain === '') {
            return [
                'domain' => '',
                'spf' => 'unavailable',
                'dkim' => 'unavailable',
                'dmarc' => 'unavailable',
                'blocklist_status' => 'unavailable',
                'blocklist_hits' => [],
                'cached_for_seconds' => 420,
            ];
        }

        $dnsAuth = self::remember("v2_dns_auth_records_{$cleanDomain}", 3600, function () use ($cleanDomain, $db, $dnsLookup): array {
            $selector = 'raptor';
            try {
                $dStmt = $db->prepare("SELECT dkim_selector, spf_status, dkim_status, dmarc_status FROM campaign_domains WHERE domain_name = :d LIMIT 1");
                $dStmt->execute([':d' => $cleanDomain]);
                $dRow = $dStmt->fetch(PDO::FETCH_ASSOC);
                if ($dRow && !empty($dRow['dkim_selector'])) {
                    $selector = (string)$dRow['dkim_selector'];
                }
            } catch (Throwable $e) {}

            $resolveTxt = $dnsLookup ?: static function (string $host): array {
                $res = @dns_get_record($host, DNS_TXT);
                return is_array($res) ? $res : [];
            };

            $spf = 'missing';
            try {
                foreach ($resolveTxt($cleanDomain) as $r) {
                    $txt = strtolower(trim((string)($r['txt'] ?? ($r['entries'][0] ?? ''))));
                    if (str_starts_with($txt, 'v=spf1')) {
                        $spf = 'valid';
                        break;
                    }
                }
            } catch (Throwable $e) {
                $spf = 'unavailable';
            }

            $dkim = 'missing';
            try {
                foreach ($resolveTxt("{$selector}._domainkey.{$cleanDomain}") as $r) {
                    $cleanTxt = str_replace(["\r", "\n", ' '], '', (string)($r['txt'] ?? ($r['entries'][0] ?? '')));
                    if (str_contains($cleanTxt, 'v=DKIM1') || str_contains($cleanTxt, 'p=')) {
                        $dkim = 'valid';
                        break;
                    }
                }
            } catch (Throwable $e) {
                $dkim = 'unavailable';
            }

            $dmarc = 'missing';
            try {
                foreach ($resolveTxt("_dmarc.{$cleanDomain}") as $r) {
                    $txt = strtolower(trim((string)($r['txt'] ?? ($r['entries'][0] ?? ''))));
                    if (str_starts_with($txt, 'v=dmarc1')) {
                        $dmarc = 'valid';
                        break;
                    }
                }
            } catch (Throwable $e) {
                $dmarc = 'unavailable';
            }

            return [
                'selector' => $selector,
                'spf' => $spf,
                'dkim' => $dkim,
                'dmarc' => $dmarc,
                'checked_at_utc' => gmdate('Y-m-d H:i:s'),
            ];
        }, $db);

        // Domain blocklist lookup (Spamhaus DBL A-record IP check; 127.255.255.x / timeout / error -> 'unavailable' cached 7m)
        $blInfo = self::rememberDynamic("v2_dnsbl_{$cleanDomain}", function () use ($cleanDomain, $dnsblLookup): array {
            $dblHost = "{$cleanDomain}.dbl.spamhaus.org";
            try {
                if ($dnsblLookup !== null) {
                    $raw = $dnsblLookup($dblHost);
                } elseif (function_exists('dns_get_record')) {
                    $prevHandler = set_error_handler(static function (): bool {
                        return true;
                    });
                    try {
                        $raw = dns_get_record($dblHost, DNS_A);
                    } finally {
                        restore_error_handler();
                    }
                    if ($raw === false) {
                        return ['status' => 'unavailable', 'hits' => [], 'ttl' => 420];
                    }
                } else {
                    return ['status' => 'unavailable', 'hits' => [], 'ttl' => 420];
                }

                if (!is_array($raw)) {
                    return ['status' => 'unavailable', 'hits' => [], 'ttl' => 420];
                }

                return self::classifySpamhausResult($raw);
            } catch (Throwable $e) {
                error_log("[CampaignAnalyticsV2Service::dnsbl] Blocklist check unavailable for {$cleanDomain}: " . $e->getMessage());
                return ['status' => 'unavailable', 'hits' => [], 'ttl' => 420];
            }
        }, static fn(array $v): int => (int)($v['ttl'] ?? 3600), $db);

        return [
            'domain' => $cleanDomain,
            'selector' => $dnsAuth['selector'] ?? 'raptor',
            'spf' => $dnsAuth['spf'] ?? 'unavailable',
            'dkim' => $dnsAuth['dkim'] ?? 'unavailable',
            'dmarc' => $dnsAuth['dmarc'] ?? 'unavailable',
            'blocklist_status' => $blInfo['status'] ?? 'unavailable',
            'blocklist_hits' => $blInfo['hits'] ?? [],
            'blocklist_cache_ttl' => (int)($blInfo['ttl'] ?? 420),
            'checked_at_utc' => $dnsAuth['checked_at_utc'] ?? gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * 9. Account-Level AWS SES Reputation Panel (cached 60s).
     */
    public static function getSesAccountReputation(?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();

        return self::remember('v2_ses_acct_reputation', 60, function () use ($db): array {
            $sent = 0;
            $delivered = 0;
            $hardBounces = 0;
            $softBounces = 0;
            $complaints = 0;

            try {
                $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
                $stmt = $db->prepare("SELECT event_type, bounce_type, COUNT(*) AS cnt FROM ses_event_logs WHERE created_at >= :s GROUP BY event_type, bounce_type");
                $stmt->execute([':s' => $since]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $et = (string)($r['event_type'] ?? '');
                    $cnt = (int)$r['cnt'];
                    if ($et === 'Send') {
                        $sent += $cnt;
                    } elseif ($et === 'Delivery') {
                        $delivered += $cnt;
                    } elseif ($et === 'Complaint') {
                        $complaints += $cnt;
                    } elseif ($et === 'Bounce') {
                        $bt = strtolower((string)($r['bounce_type'] ?? ''));
                        if ($bt === 'permanent' || $bt === 'hard') {
                            $hardBounces += $cnt;
                        } else {
                            $softBounces += $cnt;
                        }
                    }
                }
            } catch (Throwable $e) {}

            if ($sent === 0 && class_exists('CampaignBroadcast')) {
                $totals = CampaignBroadcast::getReconciledTotals($db, null);
                $sent = (int)($totals['sent'] ?? 0);
                $delivered = (int)($totals['delivered'] ?? 0);
                $hardBounces = (int)($totals['bounced'] ?? 0);
                $complaints = (int)($totals['complained'] ?? 0);
            }

            $bounceRate = ($sent > 0) ? round(($hardBounces / $sent) * 100, 2) : 0.0;
            $complaintRate = ($sent > 0) ? round(($complaints / $sent) * 100, 3) : 0.0;

            $status = 'healthy';
            if ($bounceRate >= 5.0 || $complaintRate >= 0.1) {
                $status = 'critical';
            } elseif ($bounceRate >= 2.0 || $complaintRate >= 0.08) {
                $status = 'warning';
            }

            return [
                'sent' => $sent,
                'delivered' => $delivered,
                'bounced' => $hardBounces,
                'soft_bounced' => $softBounces,
                'complained' => $complaints,
                'bounce_rate' => $bounceRate,
                'complaint_rate' => $complaintRate,
                'status' => $status,
            ];
        }, $db);
    }

    /**
     * 12. Per-Section CSV Export (SELECT-only, whitelisted sections).
     */
    public static function exportSectionCsv(string $section, ?int $campaignId, array $filters = [], ?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $out = fopen('php://temp', 'r+');
        $prefix = $campaignId ? "camp_{$campaignId}" : 'global';

        if ($section === 'links') {
            fputcsv($out, ['Target URL', 'Unique Clicks', 'Total Clicks', 'UTM Tags']);
            $rep = self::getLinkReport($campaignId, null, $filters['from_date'] ?? null, $filters['to_date'] ?? null, 100, $db);
            foreach ($rep['links'] as $l) {
                fputcsv($out, [$l['target_url'], $l['unique_clicks'], $l['total_clicks'], json_encode($l['utm'])]);
            }
            $fname = "analytics_links_{$prefix}_" . date('Ymd_His') . '.csv';
        } elseif ($section === 'corporate') {
            fputcsv($out, ['Domain', 'Dispatched', 'Delivered', 'Opens', 'Clicks', 'Bounces']);
            foreach (CampaignAnalyticsService::getCorporateDomainBreakdown($campaignId, 100) as $cr) {
                fputcsv($out, [$cr['domain'], $cr['sent'], $cr['delivered'], $cr['opened'], $cr['clicked'], $cr['bounced']]);
            }
            $fname = "analytics_corporate_domains_{$prefix}_" . date('Ymd_His') . '.csv';
        } elseif ($section === 'domains') {
            fputcsv($out, ['Provider Family', 'Dispatched', 'Delivered', 'Opens', 'Clicks', 'Bounces']);
            foreach (CampaignAnalyticsService::getDomainBreakdown($campaignId) as $fam => $st) {
                fputcsv($out, [$fam, $st['sent'], $st['delivered'], $st['opened'], $st['clicked'], $st['bounced']]);
            }
            $fname = "analytics_providers_{$prefix}_" . date('Ymd_His') . '.csv';
        } elseif ($section === 'timeseries') {
            fputcsv($out, ['Bucket', 'Granularity', 'Opens', 'Clicks']);
            $ts = self::getEngagementTimeSeries($campaignId, null, $filters['from_date'] ?? null, $filters['to_date'] ?? null, $db);
            foreach ($ts['buckets'] as $b) {
                fputcsv($out, [$b['label'], $b['mode'], $b['opens'], $b['clicks']]);
            }
            $fname = "analytics_timeseries_{$prefix}_" . date('Ymd_His') . '.csv';
        } else {
            fputcsv($out, ['Email', 'Contact Name', 'Status', 'Variant', 'Sent At', 'Opened At', 'Open Count', 'Clicked At', 'Click Count', 'Bounce Reason']);
            $rec = self::getRecipientDrilldown($campaignId, (string)($filters['recip_filter'] ?? 'all'), 1, 100, $db);
            foreach ($rec['rows'] as $r) {
                fputcsv($out, [
                    $r['email'],
                    $r['contact_name'],
                    $r['status'],
                    $r['subject_variant'],
                    $r['sent_at'] ?? '',
                    $r['opened_at'] ?? '',
                    $r['open_count'],
                    $r['clicked_at'] ?? '',
                    $r['click_count'],
                    $r['bounce_reason'] ?? ''
                ]);
            }
            $fname = "analytics_recipients_{$prefix}_" . date('Ymd_His') . '.csv';
        }

        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);
        return ['filename' => $fname, 'csv' => $csv];
    }
}
