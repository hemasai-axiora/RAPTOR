<?php
/**
 * Raptor CRM - Campaign Analytics & Reporting Engine
 * 
 * Provides:
 * 1. Global & Per-Campaign Key Performance Indicators (Sent, Delivered, Opens, Clicks, Bounces, Complaints)
 * 2. Deliverability health ratios (Delivery %, Open %, CTR %, CTOR %, Bounce %, Complaint %)
 * 3. Domain-level performance breakdown (Gmail, Outlook/Hotmail, Yahoo, Corporate)
 * 4. Top clicked URLs table
 * 5. Inactive subscriber re-engagement engine (flags 90-180 day inactive contacts)
 * 6. Export to CSV functionality
 */

class CampaignAnalyticsService {

    public static function getSummaryMetrics(?int $campaignId = null): array {
        $db = Database::getInstance()->getConnection();
        $where = ($campaignId > 0) ? 'WHERE campaign_id = ' . (int)$campaignId : '';

        if (class_exists('CampaignBroadcast') && method_exists('CampaignBroadcast', 'getReconciledTotals')) {
            $totals = CampaignBroadcast::getReconciledTotals($db, ($campaignId > 0 ? (int)$campaignId : null));
            $sent = (int)($totals['sent'] ?? 0);
            $delivered = (int)($totals['delivered'] ?? 0);
            $opened = (int)($totals['opened'] ?? 0);
            $clicked = (int)($totals['clicked'] ?? 0);
            $bounced = (int)($totals['bounced'] ?? 0);
            $complained = (int)($totals['complained'] ?? 0);
            $unsubscribed = (int)($totals['unsubscribed'] ?? 0);
        } else {
            $sql = "SELECT 
                        SUM(sent_count) as total_sent,
                        SUM(delivered_count) as total_delivered,
                        SUM(opened_count) as total_opened,
                        SUM(clicked_count) as total_clicked,
                        SUM(bounced_count) as total_bounced,
                        SUM(complained_count) as total_complained,
                        SUM(unsubscribed_count) as total_unsubscribed
                    FROM campaigns_broadcast {$where}";

            $stmt = $db->query($sql);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $sent = (int)($row['total_sent'] ?? 0);
            $delivered = (int)($row['total_delivered'] ?? 0);
            $opened = (int)($row['total_opened'] ?? 0);
            $clicked = (int)($row['total_clicked'] ?? 0);
            $bounced = (int)($row['total_bounced'] ?? 0);
            $complained = (int)($row['total_complained'] ?? 0);
            $unsubscribed = (int)($row['total_unsubscribed'] ?? 0);
        }

        // Calculate ratios
        $deliveryRate = $sent > 0 ? round(($delivered / $sent) * 100, 2) : 0.0;
        $openRate = $delivered > 0 ? round(($opened / $delivered) * 100, 2) : 0.0;
        $clickRate = $delivered > 0 ? round(($clicked / $delivered) * 100, 2) : 0.0;
        $ctor = $opened > 0 ? round(($clicked / $opened) * 100, 2) : 0.0;
        $bounceRate = $sent > 0 ? round(($bounced / $sent) * 100, 2) : 0.0;
        $complaintRate = $sent > 0 ? round(($complained / $sent) * 100, 3) : 0.0;

        // Apple Mail Privacy Protection (MPP) proxy opens count
        $mppOpens = 0;
        try {
            $mppSql = "SELECT COUNT(*) as mpp_count FROM campaign_email_events WHERE event_type = 'open' AND payload_json LIKE '%\"is_mpp\":true%'";
            if ($campaignId > 0) {
                $mppSql .= ' AND campaign_id = ' . (int)$campaignId;
            }
            $mppStmt = $db->query($mppSql);
            $mppRow = $mppStmt ? $mppStmt->fetch(PDO::FETCH_ASSOC) : [];
            $mppOpens = (int)($mppRow['mpp_count'] ?? 0);
        } catch (Throwable $e) {}

        // Queued & failed counts read strictly from indexed campaign_recipients without touching active send queue
        $queuedCount = 0;
        $failedCount = 0;
        try {
            $rfWhere = ($campaignId > 0) ? ('WHERE campaign_id = ' . (int)$campaignId . ' ') : '';
            $rfStmt = $db->query("SELECT status, COUNT(*) as cnt FROM campaign_recipients {$rfWhere}GROUP BY status");
            foreach ($rfStmt ? $rfStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $rfRow) {
                $st = strtolower((string)($rfRow['status'] ?? ''));
                if ($st === 'queued' || $st === 'pending') {
                    $queuedCount += (int)$rfRow['cnt'];
                } elseif ($st === 'failed') {
                    $failedCount += (int)$rfRow['cnt'];
                }
            }
        } catch (Throwable $e) {}

        return [
            'sent' => $sent,
            'delivered' => $delivered,
            'queued' => $queuedCount,
            'failed' => $failedCount,
            'opened' => $opened,
            'clicked' => $clicked,
            'bounced' => $bounced,
            'complained' => $complained,
            'unsubscribed' => $unsubscribed,
            'mpp_opens' => $mppOpens,
            'rates' => [
                'delivery_rate' => $deliveryRate,
                'open_rate' => $openRate,
                'click_rate' => $clickRate,
                'ctor' => $ctor,
                'bounce_rate' => $bounceRate,
                'complaint_rate' => $complaintRate
            ]
        ];
    }

    /**
     * Domain Family Breakdown (Gmail, Outlook, Yahoo, Corporate)
     * Note: Dispatched ('sent') counts actually sent recipients only, excluding pending/queued/unsent failed rows.
     */
    public static function getDomainBreakdown(?int $campaignId = null): array {
        $db = Database::getInstance()->getConnection();
        $where = ($campaignId > 0) ? 'WHERE r.campaign_id = ' . (int)$campaignId : '';

        $sql = "SELECT r.email, r.status, r.sent_at, r.open_count, r.click_count 
                FROM campaign_recipients r {$where}";
        $stmt = $db->query($sql);
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $families = [
            'Gmail / Google' => ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0],
            'Microsoft / Outlook' => ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0],
            'Yahoo / AOL' => ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0],
            'Corporate / Other' => ['sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0]
        ];

        foreach ($rows as $r) {
            $email = strtolower((string)($r['email'] ?? ''));
            $domain = substr(strrchr($email, "@") ?: '', 1);

            $family = self::classifyDomainFamily($domain);
            $status = strtolower((string)($r['status'] ?? ''));
            $wasSent = in_array($status, ['sent', 'delivered', 'bounced', 'complained'], true) || !empty($r['sent_at']);

            if ($wasSent) {
                $families[$family]['sent']++;
            }
            if ($status === 'delivered' || $status === 'sent') {
                $families[$family]['delivered']++;
            }
            if ((int)($r['open_count'] ?? 0) > 0) {
                $families[$family]['opened']++;
            }
            if ((int)($r['click_count'] ?? 0) > 0) {
                $families[$family]['clicked']++;
            }
            if ($status === 'bounced') {
                $families[$family]['bounced']++;
            }
        }

        return $families;
    }

    /**
     * Classify recipient email domain into ESP provider family.
     */
    public static function classifyDomainFamily(string $domain): string {
        $d = strtolower(trim($domain));
        if (in_array($d, ['gmail.com', 'googlemail.com'], true)) {
            return 'Gmail / Google';
        }
        if (in_array($d, ['outlook.com', 'hotmail.com', 'live.com', 'msn.com'], true)) {
            return 'Microsoft / Outlook';
        }
        if (in_array($d, ['yahoo.com', 'ymail.com', 'myyahoo.com', 'aol.com'], true)) {
            return 'Yahoo / AOL';
        }
        return 'Corporate / Other';
    }

    /**
     * Breakdown of "Corporate / Other" recipients grouped by exact domain (SELECT-only, capped by LIMIT).
     */
    public static function getCorporateDomainBreakdown(?int $campaignId = null, int $limit = 50): array {
        $db = Database::getInstance()->getConnection();
        $where = ($campaignId > 0) ? 'WHERE r.campaign_id = ' . (int)$campaignId : '';

        $sql = "SELECT r.email, r.status, r.sent_at, r.open_count, r.click_count
                FROM campaign_recipients r {$where}";
        $stmt = $db->query($sql);
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $byDomain = [];
        foreach ($rows as $r) {
            $email = strtolower(trim((string)($r['email'] ?? '')));
            $domain = substr(strrchr($email, "@") ?: '', 1);
            if ($domain === '' || self::classifyDomainFamily($domain) !== 'Corporate / Other') {
                continue;
            }
            if (!isset($byDomain[$domain])) {
                $byDomain[$domain] = ['domain' => $domain, 'sent' => 0, 'delivered' => 0, 'opened' => 0, 'clicked' => 0, 'bounced' => 0];
            }
            $status = strtolower((string)($r['status'] ?? ''));
            $wasSent = in_array($status, ['sent', 'delivered', 'bounced', 'complained'], true) || !empty($r['sent_at']);
            if ($wasSent) {
                $byDomain[$domain]['sent']++;
            }
            if ($status === 'delivered' || $status === 'sent') {
                $byDomain[$domain]['delivered']++;
            }
            if ((int)($r['open_count'] ?? 0) > 0) {
                $byDomain[$domain]['opened']++;
            }
            if ((int)($r['click_count'] ?? 0) > 0) {
                $byDomain[$domain]['clicked']++;
            }
            if ($status === 'bounced') {
                $byDomain[$domain]['bounced']++;
            }
        }

        uasort($byDomain, static function (array $a, array $b): int {
            return ($b['sent'] <=> $a['sent']) ?: ($b['opened'] <=> $a['opened']) ?: strcmp($a['domain'], $b['domain']);
        });

        return array_slice(array_values($byDomain), 0, max(1, $limit));
    }

    /**
     * Top Clicked URLs Table
     */
    public static function getTopClickedLinks(?int $campaignId = null, int $limit = 10): array {
        $db = Database::getInstance()->getConnection();
        $where = ($campaignId > 0) ? 'AND campaign_id = ' . (int)$campaignId : '';

        $sql = "SELECT target_url, COUNT(*) as click_count, COUNT(DISTINCT recipient_id) as unique_clicks 
                FROM campaign_email_events 
                WHERE event_type = 'click' AND target_url IS NOT NULL {$where}
                GROUP BY target_url 
                ORDER BY click_count DESC 
                LIMIT " . (int)$limit;

        $stmt = $db->query($sql);
        return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /**
     * Inactive Subscriber Re-Engagement Engine
     * Auto-flags contacts with no opens/clicks in X days (default 90 days).
     */
    public static function flagInactiveContacts(int $days = 90): int {
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $dateThreshold = date('Y-m-d H:i:s', strtotime("-{$days} days"));
            $sql = "UPDATE campaign_contacts 
                    SET status = 'unsubscribed' 
                    WHERE status = 'subscribed' 
                      AND ((last_engagement_at IS NOT NULL AND last_engagement_at < '{$dateThreshold}')
                           OR (last_engagement_at IS NULL AND created_at < '{$dateThreshold}'))";
        } else {
            $sql = "UPDATE campaign_contacts 
                    SET status = 'unsubscribed' 
                    WHERE status = 'subscribed' 
                      AND ((last_engagement_at IS NOT NULL AND last_engagement_at < DATE_SUB(NOW(), INTERVAL {$days} DAY))
                           OR (last_engagement_at IS NULL AND created_at < DATE_SUB(NOW(), INTERVAL {$days} DAY)))";
        }

        return (int)$db->exec($sql);
    }

    /**
     * Generate Downloadable Analytics CSV Export
     */
    public static function exportAnalyticsCsv(?int $campaignId = null): string {
        $db = Database::getInstance()->getConnection();
        $where = ($campaignId > 0) ? 'WHERE r.campaign_id = ' . (int)$campaignId : '';

        $sql = "SELECT r.email, r.subject_variant, r.status, r.sent_at, r.delivered_at, 
                       r.opened_at, r.open_count, r.clicked_at, r.click_count, r.bounce_type, r.bounce_reason
                FROM campaign_recipients r {$where} 
                ORDER BY r.recipient_id ASC";

        $stmt = $db->query($sql);
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $output = fopen('php://temp', 'r+');
        fputcsv($output, ['Email', 'Variant', 'Status', 'Sent At', 'Delivered At', 'First Opened', 'Open Count', 'First Clicked', 'Click Count', 'Bounce Type', 'Bounce Reason']);

        foreach ($rows as $r) {
            fputcsv($output, [
                $r['email'],
                $r['subject_variant'],
                $r['status'],
                $r['sent_at'] ?? 'N/A',
                $r['delivered_at'] ?? 'N/A',
                $r['opened_at'] ?? 'N/A',
                $r['open_count'],
                $r['clicked_at'] ?? 'N/A',
                $r['click_count'],
                $r['bounce_type'],
                $r['bounce_reason'] ?? ''
            ]);
        }

        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        return $csvContent;
    }

    /**
     * Phase 5/6: SES Event Monitoring Breakdown (Send, Delivery, Bounce, Complaint, Reject, DeliveryDelay, Subscription).
     * Gracefully returns zeroed metrics when ses_event_logs table is absent (e.g. minimal unit test fixtures).
     */
    public static function getSesEventBreakdown(?int $campaignId = null, int $hours = 168): array {
        $counts = [
            'Send' => 0,
            'Delivery' => 0,
            'Bounce' => 0,
            'HardBounce' => 0,
            'SoftBounce' => 0,
            'Complaint' => 0,
            'Reject' => 0,
            'DeliveryDelay' => 0,
            'Subscription' => 0,
        ];
        $recentErrors = [];

        try {
            $db = Database::getInstance()->getConnection();
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $since = gmdate('Y-m-d H:i:s', time() - max(1, $hours) * 3600);
            $params = [':since' => $since];
            $campWhere = '';
            if ($campaignId !== null && $campaignId > 0) {
                $campWhere = ' AND campaign_id = :cid';
                $params[':cid'] = $campaignId;
            }

            $sql = "SELECT event_type, bounce_type, COUNT(*) AS cnt
                    FROM ses_event_logs
                    WHERE created_at >= :since{$campWhere}
                    GROUP BY event_type, bounce_type";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $evt = (string)($row['event_type'] ?? '');
                $cnt = (int)($row['cnt'] ?? 0);
                if (array_key_exists($evt, $counts)) {
                    $counts[$evt] += $cnt;
                }
                if ($evt === 'Bounce') {
                    $bType = strtolower((string)($row['bounce_type'] ?? ''));
                    if ($bType === 'permanent' || $bType === 'hard') {
                        $counts['HardBounce'] += $cnt;
                    } else {
                        $counts['SoftBounce'] += $cnt;
                    }
                }
            }

            $errSql = "SELECT event_type, domain_name, recipient_email, bounce_type, diagnostic_code, created_at
                       FROM ses_event_logs
                       WHERE event_type IN ('Bounce','Complaint','Reject','DeliveryDelay'){$campWhere}
                       ORDER BY ses_event_id DESC
                       LIMIT 15";
            $errStmt = $db->prepare($errSql);
            if ($campaignId !== null && $campaignId > 0) {
                $errStmt->execute([':cid' => $campaignId]);
            } else {
                $errStmt->execute();
            }
            $recentErrors = $errStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            // Table not present in stripped unit test DB
        }

        return [
            'counts' => $counts,
            'recent_errors' => $recentErrors,
        ];
    }

    /**
     * Phase 6: Domain-level reputation & SES event summary.
     */
    public static function getDomainSendingStats(int $hours = 168): array {
        $rows = [];
        try {
            $db = Database::getInstance()->getConnection();
            $since = gmdate('Y-m-d H:i:s', time() - max(1, $hours) * 3600);
            $doms = $db->query('SELECT * FROM campaign_domains ORDER BY is_default DESC, domain_name ASC')->fetchAll(PDO::FETCH_OBJ) ?: [];

            $evtMap = [];
            try {
                $eStmt = $db->prepare("SELECT domain_name, event_type, bounce_type, COUNT(*) AS cnt
                                       FROM ses_event_logs
                                       WHERE created_at >= :since AND domain_name IS NOT NULL
                                       GROUP BY domain_name, event_type, bounce_type");
                $eStmt->execute([':since' => $since]);
                foreach ($eStmt->fetchAll(PDO::FETCH_ASSOC) as $er) {
                    $dn = strtolower((string)$er['domain_name']);
                    if (!isset($evtMap[$dn])) {
                        $evtMap[$dn] = ['sent' => 0, 'delivered' => 0, 'hard_bounce' => 0, 'soft_bounce' => 0, 'complaint' => 0, 'delay' => 0];
                    }
                    $cnt = (int)$er['cnt'];
                    if ($er['event_type'] === 'Send') {
                        $evtMap[$dn]['sent'] += $cnt;
                    } elseif ($er['event_type'] === 'Delivery') {
                        $evtMap[$dn]['delivered'] += $cnt;
                    } elseif ($er['event_type'] === 'Bounce') {
                        if (in_array(strtolower((string)$er['bounce_type']), ['permanent', 'hard'], true)) {
                            $evtMap[$dn]['hard_bounce'] += $cnt;
                        } else {
                            $evtMap[$dn]['soft_bounce'] += $cnt;
                        }
                    } elseif ($er['event_type'] === 'Complaint') {
                        $evtMap[$dn]['complaint'] += $cnt;
                    } elseif ($er['event_type'] === 'DeliveryDelay') {
                        $evtMap[$dn]['delay'] += $cnt;
                    }
                }
            } catch (Throwable $e) {}

            foreach ($doms as $d) {
                $dn = strtolower((string)$d->domain_name);
                $ev = $evtMap[$dn] ?? ['sent' => 0, 'delivered' => 0, 'hard_bounce' => 0, 'soft_bounce' => 0, 'complaint' => 0, 'delay' => 0];
                $rows[] = [
                    'domain_id' => (int)$d->domain_id,
                    'domain_name' => $d->domain_name,
                    'category_scope' => $d->category_scope ?? 'marketing_optin',
                    'reputation_status' => $d->reputation_status ?? 'healthy',
                    'quarantine_reason' => $d->quarantine_reason ?? null,
                    'ses_configuration_set' => $d->ses_configuration_set ?? null,
                    'sent' => $ev['sent'],
                    'delivered' => $ev['delivered'],
                    'hard_bounce' => $ev['hard_bounce'],
                    'soft_bounce' => $ev['soft_bounce'],
                    'complaint' => $ev['complaint'],
                    'delay' => $ev['delay'],
                ];
            }
        } catch (Throwable $e) {}

        return $rows;
    }

    /**
     * Phase 6: Retrieve stored Google Postmaster Tools metrics (API-ingested or admin-recorded).
     */
    public static function getPostmasterMetrics(int $limit = 14): array {
        try {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare('SELECT * FROM google_postmaster_metrics ORDER BY metric_date DESC, metric_id DESC LIMIT :lim');
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_OBJ) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Phase 4/9: Transactional + Marketing queue summary counts.
     */
    public static function getQueueHealthSummary(): array {
        $summary = ['marketing' => ['pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0], 'transactional' => ['pending' => 0, 'processing' => 0, 'sent' => 0, 'failed' => 0]];
        try {
            $db = Database::getInstance()->getConnection();
            $mStmt = $db->query('SELECT status, COUNT(*) AS cnt FROM campaign_email_queue GROUP BY status');
            foreach ($mStmt ? $mStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $st = (string)$r['status'];
                if (isset($summary['marketing'][$st])) {
                    $summary['marketing'][$st] = (int)$r['cnt'];
                }
            }
        } catch (Throwable $e) {}
        try {
            $db = Database::getInstance()->getConnection();
            $tStmt = $db->query('SELECT status, COUNT(*) AS cnt FROM transactional_email_queue GROUP BY status');
            foreach ($tStmt ? $tStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $st = (string)$r['status'];
                if (isset($summary['transactional'][$st])) {
                    $summary['transactional'][$st] = (int)$r['cnt'];
                }
            }
        } catch (Throwable $e) {}
        return $summary;
    }
}

