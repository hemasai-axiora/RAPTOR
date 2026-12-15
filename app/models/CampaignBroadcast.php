<?php

/**
 * Raptor CRM - Campaign Broadcast Model
 *
 * Manages email campaign records, A/B test variations, pre-send checklist enforcement,
 * target recipient resolution, and queue seeding.
 */

class CampaignBroadcast extends Model
{

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENDING = 'sending';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_FAILED = 'failed';

    private static array $schemaCache = [];

    public static function resetSchemaCache(): void {
        self::$schemaCache = [];
    }

    private function hasTableColumn(string $table, string $column): bool {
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
            } catch (Throwable $e) {
            }
        }
        return isset(self::$schemaCache[$table][$column]);
    }

    private function hasCampaignColumn(string $column): bool {
        return $this->hasTableColumn('campaigns_broadcast', $column);
    }

    private function hasQueueColumn(string $column): bool {
        return $this->hasTableColumn('campaign_email_queue', $column);
    }

    public function getAllCampaigns(array $filters = [], int $limit = 25, int $offset = 0): array
    {
        $hasQueueTable = false;
        $hasRecipientsTable = false;
        $db = Database::getInstance()->getConnection();
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $hasQueueTable = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='campaign_email_queue'")->fetch();
                $hasRecipientsTable = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='campaign_recipients'")->fetch();
            } else {
                $hasQueueTable = (bool)$db->query("SHOW TABLES LIKE 'campaign_email_queue'")->fetch();
                $hasRecipientsTable = (bool)$db->query("SHOW TABLES LIKE 'campaign_recipients'")->fetch();
            }
        } catch (Throwable $e) {
        }

        $queueSubquery = $hasQueueTable
            ? '(SELECT last_error FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.last_error IS NOT NULL AND q.last_error != "" ORDER BY q.queue_id DESC LIMIT 1) as latest_queue_error,
               (SELECT COUNT(*) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id) as queue_total_count,
               (SELECT COUNT(*) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status = "sent") as queue_sent_count,
               (SELECT COUNT(*) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status = "pending") as pending_count,
               (SELECT MIN(q.scheduled_at) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status = "pending") as next_scheduled_utc,
               COALESCE(
                   NULLIF((SELECT q.assigned_from_email FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status IN ("pending", "processing") AND q.assigned_from_email IS NOT NULL AND TRIM(q.assigned_from_email) != "" ORDER BY q.scheduled_at ASC, q.queue_id ASC LIMIT 1), ""),
                   c.from_email
               ) as active_sender_email'
            : 'NULL as latest_queue_error, 0 as queue_total_count, 0 as queue_sent_count, 0 as pending_count, NULL as next_scheduled_utc, c.from_email as active_sender_email';

        if ($hasQueueTable && $hasRecipientsTable) {
            $queueSubquery .= ',
               (SELECT r.email FROM campaign_email_queue q JOIN campaign_recipients r ON q.recipient_id = r.recipient_id WHERE q.campaign_id = c.campaign_id AND q.status = "pending" ORDER BY q.priority ASC, q.scheduled_at ASC, q.queue_id ASC LIMIT 1) as next_recipient_email';
        } else {
            $queueSubquery .= ', NULL as next_recipient_email';
        }

        $recipSubquery = $hasRecipientsTable
            ? ',
               (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id) as recip_total_count,
               (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND (r.status IN ("sent", "delivered", "bounced", "complained") OR r.sent_at IS NOT NULL)) as recip_sent_count,
               (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND r.status = "delivered") as recip_delivered_count,
               (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND r.status = "bounced") as recip_bounced_count,
               (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND (r.open_count > 0 OR r.opened_at IS NOT NULL)) as recip_opened_count,
               (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND (r.click_count > 0 OR r.clicked_at IS NOT NULL)) as recip_clicked_count'
            : ', 0 as recip_total_count, 0 as recip_sent_count, 0 as recip_delivered_count, 0 as recip_bounced_count, 0 as recip_opened_count, 0 as recip_clicked_count';

        $sql = "SELECT c.*,
                       l.name as list_name,
                       s.name as segment_name,
                       t.name as template_name,
                       u.name as creator_name,
                       {$queueSubquery}
                       {$recipSubquery}
                FROM campaigns_broadcast c
                LEFT JOIN campaign_lists l ON c.list_id = l.list_id
                LEFT JOIN campaign_segments s ON c.segment_id = s.segment_id
                LEFT JOIN campaign_templates t ON c.template_id = t.template_id
                LEFT JOIN users u ON c.created_by = u.user_id
                WHERE 1=1 ";
        $params = [];

        if (!empty($filters['status'])) {
            $sql .= 'AND c.status = :status ';
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['search'])) {
            $sql .= 'AND (c.name LIKE :s OR c.subject_a LIKE :s OR c.campaign_code LIKE :s) ';
            $params[':s'] = '%' . trim($filters['search']) . '%';
        }

        $sql .= 'ORDER BY c.created_at DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;

        $this->query($sql);
        foreach ($params as $k => $v) {
            $this->bind($k, $v);
        }
        $rows = $this->resultSet() ?: [];

        if (!empty($rows)) {
            $now = time();
            foreach ($rows as $row) {
                self::reconcileRowStats($row);

                $pendingCount = (int)($row->pending_count ?? 0);
                $row->pending_count = $pendingCount;
                $senderEmail = strtolower(trim((string)($row->active_sender_email ?? $row->from_email ?? '')));
                $row->active_sender_email = $senderEmail;
                $row->pacing_remaining_seconds = 0;

                if (class_exists('MarketingSchedulerService') && in_array($row->status ?? '', ['sending', 'queued'], true)) {
                    $dom = MarketingSchedulerService::normalizeDomain($senderEmail);
                    $cat = trim((string)($row->campaign_category ?? 'cold_outreach')) ?: 'cold_outreach';
                    $spacing = (int)($row->send_interval_seconds ?? MarketingSchedulerService::GLOBAL_INTERVAL_SECONDS);

                    $senderRemaining = ($senderEmail !== '' || $dom !== '')
                        ? MarketingSchedulerService::getSecondsUntilNextSenderDispatch($senderEmail, $dom, $spacing, $db, $cat)
                        : MarketingSchedulerService::getSecondsUntilNextDispatch($db);

                    $schedWait = 0;
                    if (!empty($row->next_scheduled_utc)) {
                        $schedTs = strtotime((string)$row->next_scheduled_utc . ' UTC');
                        if ($schedTs === false) {
                            $schedTs = strtotime((string)$row->next_scheduled_utc);
                        }
                        if ($schedTs !== false && $schedTs > $now) {
                            $schedWait = $schedTs - $now;
                        }
                    }

                    $row->pacing_remaining_seconds = ($pendingCount > 0)
                        ? max($senderRemaining, $schedWait)
                        : $senderRemaining;
                }
            }
        }

        return $rows;
    }

    /**
     * Reconcile a campaign row's Sent, Delivered, Bounced, Opened, Clicked & Rate metrics against
     * authoritative campaign_email_queue and campaign_recipients rows when available.
     */
    public static function reconcileRowStats(object $row): void
    {
        $qTotal = (int)($row->queue_total_count ?? 0);
        $qSent = (int)($row->queue_sent_count ?? 0);
        $rTotal = (int)($row->recip_total_count ?? 0);
        $rSent = (int)($row->recip_sent_count ?? 0);
        $rDeliv = (int)($row->recip_delivered_count ?? 0);
        $rBounced = (int)($row->recip_bounced_count ?? 0);
        $rOpened = (int)($row->recip_opened_count ?? 0);
        $rClicked = (int)($row->recip_clicked_count ?? 0);

        $rawSent = (int)($row->sent_count ?? 0);
        $rawDeliv = (int)($row->delivered_count ?? 0);
        $rawOpened = (int)($row->opened_count ?? ($row->open_count ?? 0));
        $rawClicked = (int)($row->clicked_count ?? ($row->click_count ?? 0));
        $rawBounced = (int)($row->bounced_count ?? 0);

        $useQueueAndRecip = ($qTotal > 0 && ($qTotal >= $rawSent || $qTotal === $rTotal))
            || ($rTotal > 0 && $rTotal >= $rawSent && $rTotal >= $rawDeliv && $rTotal >= $rawOpened);

        if ($useQueueAndRecip) {
            if ($qTotal > 0) {
                $sent = max($qSent, $rSent);
            } else {
                $sent = $rSent;
            }
            $bounced = max($rawBounced, $rBounced);
            $explicitDeliv = ($rDeliv > 0) ? max($rawDeliv, $rDeliv) : $rawDeliv;
            $opened = ($rTotal > 0) ? $rOpened : $rawOpened;
            $clicked = ($rTotal > 0) ? $rClicked : $rawClicked;
        } else {
            $sent = $rawSent;
            $bounced = $rawBounced;
            $explicitDeliv = $rawDeliv;
            $opened = $rawOpened;
            $clicked = $rawClicked;
        }

        if ($explicitDeliv > 0 && $opened <= $explicitDeliv) {
            $delivered = ($sent > 0) ? min($sent, $explicitDeliv) : $explicitDeliv;
            $row->delivery_source = 'webhook_confirmed';
        } elseif ($sent > 0) {
            $delivered = max($explicitDeliv, max(0, $sent - $bounced));
            $row->delivery_source = ($explicitDeliv > 0) ? 'mixed_confirmed_and_smtp' : 'smtp_accepted';
        } else {
            $delivered = 0;
            $row->delivery_source = 'none';
        }

        if ($sent > 0) {
            $opened = min($sent, $opened);
            $clicked = min($sent, $clicked);
        }

        $rateBase = ($delivered > 0 && $opened <= $delivered) ? $delivered : (($sent > 0) ? max(0, $sent - $bounced) : $delivered);
        $openRate = ($rateBase > 0) ? min(100.0, round(($opened / $rateBase) * 100, 1)) : 0.0;
        $clickRate = ($rateBase > 0) ? min(100.0, round(($clicked / $rateBase) * 100, 1)) : 0.0;
        $ctorRate = ($opened > 0) ? min(100.0, round(($clicked / $opened) * 100, 1)) : 0.0;

        $row->sent_count = $sent;
        $row->delivered_count = $delivered;
        $row->bounced_count = $bounced;
        $row->opened_count = $opened;
        $row->clicked_count = $clicked;
        $row->open_rate = $openRate;
        $row->click_rate = $clickRate;
        $row->ctor_rate = $ctorRate;
    }

    /**
     * Compute reconciled totals across all campaigns or a single campaign.
     */
    public static function getReconciledTotals(PDO $db, ?int $campaignId = null): array
    {
        $totals = [
            'sent' => 0,
            'delivered' => 0,
            'opened' => 0,
            'clicked' => 0,
            'bounced' => 0,
            'complained' => 0,
            'unsubscribed' => 0,
        ];

        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $hasQueue = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='campaign_email_queue'")->fetch();
                $hasRecip = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='campaign_recipients'")->fetch();
            } else {
                $hasQueue = (bool)$db->query("SHOW TABLES LIKE 'campaign_email_queue'")->fetch();
                $hasRecip = (bool)$db->query("SHOW TABLES LIKE 'campaign_recipients'")->fetch();
            }

            $qSelect = $hasQueue
                ? "(SELECT COUNT(*) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id) as queue_total_count,
                   (SELECT COUNT(*) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status = 'sent') as queue_sent_count"
                : "0 as queue_total_count, 0 as queue_sent_count";

            $rSelect = $hasRecip
                ? "(SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id) as recip_total_count,
                   (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND (r.status IN ('sent', 'delivered', 'bounced', 'complained') OR r.sent_at IS NOT NULL)) as recip_sent_count,
                   (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND r.status = 'delivered') as recip_delivered_count,
                   (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND r.status = 'bounced') as recip_bounced_count,
                   (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND (r.open_count > 0 OR r.opened_at IS NOT NULL)) as recip_opened_count,
                   (SELECT COUNT(*) FROM campaign_recipients r WHERE r.campaign_id = c.campaign_id AND (r.click_count > 0 OR r.clicked_at IS NOT NULL)) as recip_clicked_count"
                : "0 as recip_total_count, 0 as recip_sent_count, 0 as recip_delivered_count, 0 as recip_bounced_count, 0 as recip_opened_count, 0 as recip_clicked_count";

            $where = ($campaignId !== null && $campaignId > 0) ? (' WHERE c.campaign_id = ' . (int)$campaignId) : '';
            $sql = "SELECT c.*,
                           {$qSelect}, {$rSelect}
                    FROM campaigns_broadcast c{$where}";
            $rows = $db->query($sql)->fetchAll(PDO::FETCH_OBJ) ?: [];
            foreach ($rows as $row) {
                self::reconcileRowStats($row);
                $totals['sent'] += (int)$row->sent_count;
                $totals['delivered'] += (int)$row->delivered_count;
                $totals['opened'] += (int)$row->opened_count;
                $totals['clicked'] += (int)$row->clicked_count;
                $totals['bounced'] += (int)$row->bounced_count;
                $totals['complained'] += (int)($row->complained_count ?? 0);
                $totals['unsubscribed'] += (int)($row->unsubscribed_count ?? 0);
            }
        } catch (Throwable $e) {
        }

        return $totals;
    }

    /**
     * Retrieve aggregated statistics for top KPI metric cards
     */
    public function getBroadcastStats(): array
    {
        $stats = [
            'total_campaigns' => 0,
            'active_campaigns' => 0,
            'scheduled_campaigns' => 0,
            'completed_campaigns' => 0,
            'total_sent' => 0,
            'total_delivered' => 0,
            'total_opened' => 0,
            'total_clicked' => 0,
            'avg_open_rate' => 0.0,
            'avg_click_rate' => 0.0
        ];

        try {
            $sql = "SELECT
                        COUNT(*) as total_count,
                        SUM(CASE WHEN status IN ('sending', 'queued') THEN 1 ELSE 0 END) as active_count,
                        SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_count,
                        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_count
                    FROM campaigns_broadcast";
            $this->query($sql);
            $row = $this->single();
            if ($row) {
                $stats['total_campaigns'] = (int)($row->total_count ?? 0);
                $stats['active_campaigns'] = (int)($row->active_count ?? 0);
                $stats['scheduled_campaigns'] = (int)($row->scheduled_count ?? 0);
                $stats['completed_campaigns'] = (int)($row->completed_count ?? 0);
            }

            $totals = self::getReconciledTotals(Database::getInstance()->getConnection());
            $stats['total_sent'] = $totals['sent'];
            $stats['total_delivered'] = $totals['delivered'];
            $stats['total_opened'] = $totals['opened'];
            $stats['total_clicked'] = $totals['clicked'];

            $rateBase = ($stats['total_delivered'] > 0) ? $stats['total_delivered'] : $stats['total_sent'];
            if ($rateBase > 0) {
                $stats['avg_open_rate'] = min(100.0, round(($stats['total_opened'] / $rateBase) * 100, 1));
                $stats['avg_click_rate'] = min(100.0, round(($stats['total_clicked'] / $rateBase) * 100, 1));
            }
        } catch (Throwable $e) {
        }

        return $stats;
    }

    public function countCampaigns(array $filters = []): int
    {
        $sql = 'SELECT COUNT(*) FROM campaigns_broadcast WHERE 1=1 ';
        $params = [];

        if (!empty($filters['status'])) {
            $sql .= 'AND status = :status ';
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['search'])) {
            $sql .= 'AND (name LIKE :s OR subject_a LIKE :s OR campaign_code LIKE :s) ';
            $params[':s'] = '%' . trim($filters['search']) . '%';
        }

        $this->query($sql);
        foreach ($params as $k => $v) {
            $this->bind($k, $v);
        }
        $row = $this->single();
        return (int)($row ? current((array)$row) : 0);
    }

    public function getById(int $campaignId)
    {
        $this->query('SELECT c.*,
                             l.name as list_name,
                             s.name as segment_name,
                             t.name as template_name,
                             u.name as creator_name
                      FROM campaigns_broadcast c
                      LEFT JOIN campaign_lists l ON c.list_id = l.list_id
                      LEFT JOIN campaign_segments s ON c.segment_id = s.segment_id
                      LEFT JOIN campaign_templates t ON c.template_id = t.template_id
                      LEFT JOIN users u ON c.created_by = u.user_id
                      WHERE c.campaign_id = :id');
        $this->bind(':id', $campaignId);
        $camp = $this->single();
        if ($camp && !empty($camp->pre_send_checklist_json)) {
            $camp->checklist = json_decode($camp->pre_send_checklist_json, true) ?: [];
        } elseif ($camp) {
            $camp->checklist = [];
        }
        return $camp;
    }

    public function saveCampaign(array $data, ?int $userId = null): int
    {
        $name = trim($data['name'] ?? '');
        $subjectA = trim($data['subject_a'] ?? '');
        $subjectB = trim($data['subject_b'] ?? '');
        $abSplit = max(0, min(50, (int)($data['ab_split_percent'] ?? 0)));
        $abWinnerMetric = in_array($data['ab_winner_metric'] ?? '', ['opens', 'clicks'], true) ? $data['ab_winner_metric'] : 'opens';
        $preheader = trim($data['preheader'] ?? '');
        $fromName = trim($data['from_name'] ?? 'Axiora Global');
        $fromEmail = strtolower(trim($data['from_email'] ?? 'noreply@axiora.in'));
        $replyTo = trim($data['reply_to'] ?? '');
        $listId = !empty($data['list_id']) ? (int)$data['list_id'] : null;
        $segmentId = !empty($data['segment_id']) ? (int)$data['segment_id'] : null;
        $templateId = !empty($data['template_id']) ? (int)$data['template_id'] : null;
        $communicationIntent = in_array($data['communication_intent'] ?? '', ['personal_style', 'promotional', 'operational'], true) ? $data['communication_intent'] : 'promotional';
        $htmlContent = $data['html_content'] ?? '';
        $plainTextContent = $data['plain_text_content'] ?? '';

        if ($communicationIntent === 'promotional' && class_exists('CampaignTemplate') && CampaignTemplate::isProtectedPersonalOutreach($name . ' ' . $subjectA, $htmlContent)) {
            $communicationIntent = 'personal_style';
        }

        if (empty($name)) {
            throw new InvalidArgumentException('Campaign name is required');
        }
        if (empty($subjectA)) {
            throw new InvalidArgumentException('Primary subject line (Subject A) is required');
        }

        // Auto-generate plain-text alternative if missing
        if (empty(trim($plainTextContent))) {
            $plainTextContent = CampaignTemplate::htmlToPlainText($htmlContent);
        }

        // Auto-attach compliance footer ONLY for promotional/marketing broadcasts (exempt personal_style & operational)
        if ($communicationIntent === 'promotional') {
            $hasUnsubHtml = (strpos($htmlContent, '{{unsubscribe_url}}') !== false) ||
                (stripos($htmlContent, 'unsubscribe') !== false && preg_match('/<a[^>]*href=[^>]*>.*?unsubscribe.*?<\/a>/is', $htmlContent));
            if (!$hasUnsubHtml && !empty($htmlContent)) {
                $complianceFooter = '<div style="margin-top:24px;padding-top:16px;border-top:1px solid #e2e8f0;font-size:12px;color:#718096;text-align:center;">'
                    . 'Axiora Global Solutions, Cyber City, Hyderabad, India | <a href="{{unsubscribe_url}}" style="color:#4a5568;text-decoration:underline;">Unsubscribe</a>'
                    . '</div>';
                if (stripos($htmlContent, '</body>') !== false) {
                    $htmlContent = str_ireplace('</body>', $complianceFooter . '</body>', $htmlContent);
                } else {
                    $htmlContent .= "\n\n" . $complianceFooter;
                }
            }

            if (!empty($plainTextContent) && strpos($plainTextContent, '{{unsubscribe_url}}') === false && stripos($plainTextContent, 'unsubscribe') === false) {
                $plainTextContent = rtrim($plainTextContent) . "\n\nAxiora Global Solutions, Cyber City, Hyderabad, India | Unsubscribe: {{unsubscribe_url}}";
            }
        }

        // Sanitize HTML
        $htmlContent = CampaignTemplate::sanitizeHtml($htmlContent);

        // Compute content hash
        $contentHash = hash('sha256', (string)json_encode([
            'name' => $name,
            'subject_a' => $subjectA,
            'subject_b' => $subjectB,
            'html' => $htmlContent,
            'plain' => $plainTextContent,
            'from_email' => $fromEmail,
            'intent' => $communicationIntent
        ]));

        $hasIntent = $this->hasCampaignColumn('communication_intent');
        $hasCHash = $this->hasCampaignColumn('content_sha256');
        $hasApprovedHash = $this->hasCampaignColumn('approved_snapshot_hash');
        $hasWarmup = $this->hasCampaignColumn('is_warmup_enabled');
        $hasPacing = $this->hasCampaignColumn('send_interval_seconds');
        $hasRotation = $this->hasCampaignColumn('use_domain_rotation');
        $hasSenderPool = $this->hasCampaignColumn('sender_pool_json');
        $hasCategory = $this->hasCampaignColumn('campaign_category');
        $hasDailyLimit = $this->hasCampaignColumn('daily_send_limit');
        $hasBounceThresh = $this->hasCampaignColumn('bounce_pause_threshold');
        $hasComplaintThresh = $this->hasCampaignColumn('complaint_pause_threshold');
        $hasTrackOpens = $this->hasCampaignColumn('track_opens');
        $hasTrackClicks = $this->hasCampaignColumn('track_clicks');
        $hasPdfPath = $this->hasCampaignColumn('pdf_attachment_path');
        $hasPdfName = $this->hasCampaignColumn('pdf_attachment_name');
        $hasVideoUrl = $this->hasCampaignColumn('video_url');
        $hasVideoTitle = $this->hasCampaignColumn('video_title');
        $hasAttJson = $this->hasCampaignColumn('attachments_json');
        $hasVidJson = $this->hasCampaignColumn('video_links_json');

        if (class_exists('CampaignTemplate')) {
            $normAtt = CampaignTemplate::normalizeAttachmentsList(
                $data['attachments_json'] ?? null,
                $data['pdf_attachment_path'] ?? null,
                $data['pdf_attachment_name'] ?? null
            );
            $pdfPath = $normAtt[0]['path'] ?? null;
            $pdfName = $normAtt[0]['name'] ?? null;
            $attachmentsJson = !empty($normAtt)
                ? json_encode($normAtt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null;

            $normVid = CampaignTemplate::normalizeVideoLinksList(
                $data['video_links_json'] ?? null,
                $data['video_url'] ?? null,
                $data['video_title'] ?? null
            );
            $videoUrl = $normVid[0]['url'] ?? null;
            $videoTitle = $normVid[0]['title'] ?? null;
            $videoLinksJson = !empty($normVid)
                ? json_encode($normVid, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null;
        } else {
            $pdfPath = null;
            $pdfName = null;
            $attachmentsJson = null;
            $videoUrl = trim((string)($data['video_url'] ?? '')) ?: null;
            if ($videoUrl !== null && !preg_match('/^(https?:\/\/|public\/uploads\/campaign_attachments\/)/i', $videoUrl)) {
                $videoUrl = null;
            }
            $videoTitle = trim((string)($data['video_title'] ?? '')) ?: null;
            $videoLinksJson = null;
        }

        $trackOpensVal = array_key_exists('track_opens', $data)
            ? (!empty($data['track_opens']) ? 1 : 0)
            : (($communicationIntent === 'personal_style') ? 0 : 1);
        $trackClicksVal = array_key_exists('track_clicks', $data)
            ? (!empty($data['track_clicks']) ? 1 : 0)
            : (($communicationIntent === 'personal_style') ? 0 : 1);

        $campaignCategory = in_array($data['campaign_category'] ?? '', ['transactional', 'marketing_optin', 'cold_outreach'], true)
            ? $data['campaign_category']
            : (($communicationIntent === 'operational') ? 'transactional' : (($communicationIntent === 'personal_style') ? 'cold_outreach' : 'marketing_optin'));

        $isWarmup = isset($data['is_warmup_enabled']) ? (int)$data['is_warmup_enabled'] : 1;
        $minAllowedPacing = ($campaignCategory === 'marketing_optin') ? 15 : 120;
        $pacingSec = isset($data['send_interval_seconds']) ? max($minAllowedPacing, (int)$data['send_interval_seconds']) : 120;
        $useRotation = !empty($data['use_domain_rotation']) ? 1 : 0;
        $dailySendLimit = !empty($data['daily_send_limit']) ? max(1, (int)$data['daily_send_limit']) : null;
        $bounceThresh = isset($data['bounce_pause_threshold']) ? max(0.5, min(20.0, (float)$data['bounce_pause_threshold'])) : 2.0;
        $complaintThresh = isset($data['complaint_pause_threshold']) ? max(0.05, min(5.0, (float)$data['complaint_pause_threshold'])) : 0.1;

        $poolJson = null;
        if (!empty($data['sender_pool_emails']) && is_array($data['sender_pool_emails'])) {
            $cleanPoolEmails = array_values(array_unique(array_filter(array_map(
                fn($e) => strtolower(trim((string)$e)),
                $data['sender_pool_emails']
            ), fn($e) => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL))));
            if (!empty($cleanPoolEmails)) {
                $poolJson = json_encode($cleanPoolEmails, JSON_UNESCAPED_UNICODE);
            }
        } elseif (!empty($data['sender_pool_json'])) {
            $poolJson = is_string($data['sender_pool_json']) ? $data['sender_pool_json'] : json_encode($data['sender_pool_json'], JSON_UNESCAPED_UNICODE);
        }

        $campaignId = (int)($data['campaign_id'] ?? 0);
        if ($campaignId > 0) {
            $sql = 'UPDATE campaigns_broadcast
                    SET name = :name, subject_a = :sub_a, subject_b = :sub_b, ab_split_percent = :ab_split,
                        ab_winner_metric = :ab_metric, preheader = :preheader, from_name = :from_name,
                        from_email = :from_email, reply_to = :reply_to, list_id = :list_id,
                        segment_id = :segment_id, template_id = :template_id, html_content = :html,
                        plain_text_content = :plain';
            if ($hasIntent) {
                $sql .= ', communication_intent = :intent';
            }
            if ($hasCHash) {
                $sql .= ', content_sha256 = :chash';
                if ($hasApprovedHash) {
                    $sql .= ', approved_snapshot_hash = NULL';
                }
            }
            if ($hasWarmup) {
                $sql .= ', is_warmup_enabled = :warmup';
            }
            if ($hasPacing) {
                $sql .= ', send_interval_seconds = :pacing';
            }
            if ($hasRotation) {
                $sql .= ', use_domain_rotation = :rot';
            }
            if ($hasSenderPool) {
                $sql .= ', sender_pool_json = :spool';
            }
            if ($hasCategory) {
                $sql .= ', campaign_category = :ccat';
            }
            if ($hasDailyLimit) {
                $sql .= ', daily_send_limit = :dlimit';
            }
            if ($hasBounceThresh) {
                $sql .= ', bounce_pause_threshold = :bthresh';
            }
            if ($hasComplaintThresh) {
                $sql .= ', complaint_pause_threshold = :cthresh';
            }
            if ($hasTrackOpens) {
                $sql .= ', track_opens = :topens';
            }
            if ($hasTrackClicks) {
                $sql .= ', track_clicks = :tclicks';
            }
            if ($hasPdfPath) {
                $sql .= ', pdf_attachment_path = :pdf_path';
            }
            if ($hasPdfName) {
                $sql .= ', pdf_attachment_name = :pdf_name';
            }
            if ($hasVideoUrl) {
                $sql .= ', video_url = :vid_url';
            }
            if ($hasVideoTitle) {
                $sql .= ', video_title = :vid_title';
            }
            if ($hasAttJson) {
                $sql .= ', attachments_json = :att_json';
            }
            if ($hasVidJson) {
                $sql .= ', video_links_json = :vid_json';
            }
            $sql .= ', updated_at = CURRENT_TIMESTAMP WHERE campaign_id = :id';

            $this->query($sql);
            $this->bind(':name', $name);
            $this->bind(':sub_a', $subjectA);
            $this->bind(':sub_b', $subjectB ?: null);
            $this->bind(':ab_split', $abSplit);
            $this->bind(':ab_metric', $abWinnerMetric);
            $this->bind(':preheader', $preheader ?: null);
            $this->bind(':from_name', $fromName);
            $this->bind(':from_email', $fromEmail);
            $this->bind(':reply_to', $replyTo ?: null);
            $this->bind(':list_id', $listId);
            $this->bind(':segment_id', $segmentId);
            $this->bind(':template_id', $templateId);
            $this->bind(':html', $htmlContent);
            $this->bind(':plain', $plainTextContent);
            if ($hasIntent) {
                $this->bind(':intent', $communicationIntent);
            }
            if ($hasCHash) {
                $this->bind(':chash', $contentHash);
            }
            if ($hasWarmup) {
                $this->bind(':warmup', $isWarmup);
            }
            if ($hasPacing) {
                $this->bind(':pacing', $pacingSec);
            }
            if ($hasRotation) {
                $this->bind(':rot', $useRotation);
            }
            if ($hasSenderPool) {
                $this->bind(':spool', $poolJson);
            }
            if ($hasCategory) {
                $this->bind(':ccat', $campaignCategory);
            }
            if ($hasDailyLimit) {
                $this->bind(':dlimit', $dailySendLimit);
            }
            if ($hasBounceThresh) {
                $this->bind(':bthresh', $bounceThresh);
            }
            if ($hasComplaintThresh) {
                $this->bind(':cthresh', $complaintThresh);
            }
            if ($hasTrackOpens) {
                $this->bind(':topens', $trackOpensVal);
            }
            if ($hasTrackClicks) {
                $this->bind(':tclicks', $trackClicksVal);
            }
            if ($hasPdfPath) {
                $this->bind(':pdf_path', $pdfPath);
            }
            if ($hasPdfName) {
                $this->bind(':pdf_name', $pdfName);
            }
            if ($hasVideoUrl) {
                $this->bind(':vid_url', $videoUrl);
            }
            if ($hasVideoTitle) {
                $this->bind(':vid_title', $videoTitle);
            }
            if ($hasAttJson) {
                $this->bind(':att_json', $attachmentsJson);
            }
            if ($hasVidJson) {
                $this->bind(':vid_json', $videoLinksJson);
            }
            $this->bind(':id', $campaignId);
            $this->execute();
            if (class_exists('CampaignAudit')) {
                CampaignAudit::log($userId, 'campaign.edited', 'campaign', $campaignId, ['name' => $name]);
            }
            return $campaignId;
        }

        // Generate clean campaign code
        $campaignCode = 'CAMP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

        $insCols = 'campaign_code, name, subject_a, subject_b, ab_split_percent, ab_winner_metric,
                    preheader, from_name, from_email, reply_to, list_id, segment_id, template_id,
                    html_content, plain_text_content';
        $insVals = ':code, :name, :sub_a, :sub_b, :ab_split, :ab_metric, :preheader, :from_name,
                    :from_email, :reply_to, :list_id, :segment_id, :template_id, :html, :plain';

        if ($hasIntent) {
            $insCols .= ', communication_intent';
            $insVals .= ', :intent';
        }
        if ($hasCHash) {
            $insCols .= ', content_sha256';
            $insVals .= ', :chash';
        }
        if ($hasWarmup) {
            $insCols .= ', is_warmup_enabled';
            $insVals .= ', :warmup';
        }
        if ($hasPacing) {
            $insCols .= ', send_interval_seconds';
            $insVals .= ', :pacing';
        }
        if ($hasRotation) {
            $insCols .= ', use_domain_rotation';
            $insVals .= ', :rot';
        }
        if ($hasSenderPool) {
            $insCols .= ', sender_pool_json';
            $insVals .= ', :spool';
        }
        if ($hasCategory) {
            $insCols .= ', campaign_category';
            $insVals .= ', :ccat';
        }
        if ($hasDailyLimit) {
            $insCols .= ', daily_send_limit';
            $insVals .= ', :dlimit';
        }
        if ($hasBounceThresh) {
            $insCols .= ', bounce_pause_threshold';
            $insVals .= ', :bthresh';
        }
        if ($hasComplaintThresh) {
            $insCols .= ', complaint_pause_threshold';
            $insVals .= ', :cthresh';
        }
        if ($hasTrackOpens) {
            $insCols .= ', track_opens';
            $insVals .= ', :topens';
        }
        if ($hasTrackClicks) {
            $insCols .= ', track_clicks';
            $insVals .= ', :tclicks';
        }
        if ($hasPdfPath) {
            $insCols .= ', pdf_attachment_path';
            $insVals .= ', :pdf_path';
        }
        if ($hasPdfName) {
            $insCols .= ', pdf_attachment_name';
            $insVals .= ', :pdf_name';
        }
        if ($hasVideoUrl) {
            $insCols .= ', video_url';
            $insVals .= ', :vid_url';
        }
        if ($hasVideoTitle) {
            $insCols .= ', video_title';
            $insVals .= ', :vid_title';
        }
        if ($hasAttJson) {
            $insCols .= ', attachments_json';
            $insVals .= ', :att_json';
        }
        if ($hasVidJson) {
            $insCols .= ', video_links_json';
            $insVals .= ', :vid_json';
        }

        $insCols .= ', status, created_by';
        $insVals .= ', "draft", :uid';

        $this->query("INSERT INTO campaigns_broadcast ({$insCols}) VALUES ({$insVals})");
        $this->bind(':code', $campaignCode);
        $this->bind(':name', $name);
        $this->bind(':sub_a', $subjectA);
        $this->bind(':sub_b', $subjectB ?: null);
        $this->bind(':ab_split', $abSplit);
        $this->bind(':ab_metric', $abWinnerMetric);
        $this->bind(':preheader', $preheader ?: null);
        $this->bind(':from_name', $fromName);
        $this->bind(':from_email', $fromEmail);
        $this->bind(':reply_to', $replyTo ?: null);
        $this->bind(':list_id', $listId);
        $this->bind(':segment_id', $segmentId);
        $this->bind(':template_id', $templateId);
        $this->bind(':html', $htmlContent);
        $this->bind(':plain', $plainTextContent);
        if ($hasIntent) {
            $this->bind(':intent', $communicationIntent);
        }
        if ($hasCHash) {
            $this->bind(':chash', $contentHash);
        }
        if ($hasWarmup) {
            $this->bind(':warmup', $isWarmup);
        }
        if ($hasPacing) {
            $this->bind(':pacing', $pacingSec);
        }
        if ($hasRotation) {
            $this->bind(':rot', $useRotation);
        }
        if ($hasSenderPool) {
            $this->bind(':spool', $poolJson);
        }
        if ($hasCategory) {
            $this->bind(':ccat', $campaignCategory);
        }
        if ($hasDailyLimit) {
            $this->bind(':dlimit', $dailySendLimit);
        }
        if ($hasBounceThresh) {
            $this->bind(':bthresh', $bounceThresh);
        }
        if ($hasComplaintThresh) {
            $this->bind(':cthresh', $complaintThresh);
        }
        if ($hasTrackOpens) {
            $this->bind(':topens', $trackOpensVal);
        }
        if ($hasTrackClicks) {
            $this->bind(':tclicks', $trackClicksVal);
        }
        if ($hasPdfPath) {
            $this->bind(':pdf_path', $pdfPath);
        }
        if ($hasPdfName) {
            $this->bind(':pdf_name', $pdfName);
        }
        if ($hasVideoUrl) {
            $this->bind(':vid_url', $videoUrl);
        }
        if ($hasVideoTitle) {
            $this->bind(':vid_title', $videoTitle);
        }
        if ($hasAttJson) {
            $this->bind(':att_json', $attachmentsJson);
        }
        if ($hasVidJson) {
            $this->bind(':vid_json', $videoLinksJson);
        }
        $this->bind(':uid', $userId);
        $this->execute();

        return (int)$this->lastInsertId();
    }

    private function campaignTableExists(PDO $db, string $table): bool
    {
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $st = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :tbl");
                $st->execute([':tbl' => $table]);
                return (bool)$st->fetchColumn();
            }
            $st = $db->prepare('SHOW TABLES LIKE :tbl');
            $st->execute([':tbl' => $table]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    public function deleteCampaign(int $campaignId): bool
    {
        if ($campaignId <= 0) {
            return false;
        }

        $db = Database::getInstance()->getConnection();
        $st = $db->prepare('SELECT campaign_id, status FROM campaigns_broadcast WHERE campaign_id = :id LIMIT 1');
        $st->execute([':id' => $campaignId]);
        $row = $st->fetch(PDO::FETCH_OBJ);
        if (!$row) {
            return false;
        }

        $deletableStatuses = ['draft', 'cancelled', 'completed', 'failed'];
        if (!in_array((string)$row->status, $deletableStatuses, true)) {
            return false;
        }

        // Extra safeguard: never delete a campaign that still has active queue items
        if ($this->campaignTableExists($db, 'campaign_email_queue')) {
            $qSt = $db->prepare('SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = :id AND status IN ("pending", "processing")');
            $qSt->execute([':id' => $campaignId]);
            if ((int)$qSt->fetchColumn() > 0) {
                return false;
            }
        }

        $startedTx = !$db->inTransaction();
        if ($startedTx) {
            $db->beginTransaction();
        }

        try {
            // Preserve suppression history while detaching deleted source campaign FK
            if ($this->campaignTableExists($db, 'campaign_suppressions')) {
                $db->prepare('UPDATE campaign_suppressions SET source_campaign_id = NULL WHERE source_campaign_id = :id')
                    ->execute([':id' => $campaignId]);
            }

            // Preserve webhook/audit logs while detaching campaign reference if present
            foreach (['ses_event_logs', 'ses_webhook_events', 'campaign_audit_log'] as $logTable) {
                if ($this->campaignTableExists($db, $logTable)) {
                    $db->prepare("UPDATE {$logTable} SET campaign_id = NULL WHERE campaign_id = :id")
                        ->execute([':id' => $campaignId]);
                }
            }

            $childTables = [
                'campaign_email_events',
                'campaign_email_queue',
                'campaign_recipients',
                'campaign_alerts',
                'campaign_recipient_cancellations',
                'campaign_recipient_retries',
                'marketing_campaign_snapshots',
                'marketing_preflight_runs',
            ];
            foreach ($childTables as $childTable) {
                if ($this->campaignTableExists($db, $childTable)) {
                    $db->prepare("DELETE FROM {$childTable} WHERE campaign_id = :id")
                        ->execute([':id' => $campaignId]);
                }
            }

            $del = $db->prepare('DELETE FROM campaigns_broadcast WHERE campaign_id = :id AND status IN ("draft", "cancelled", "completed", "failed")');
            $del->execute([':id' => $campaignId]);
            $deleted = $del->rowCount() > 0;

            if ($startedTx && $db->inTransaction()) {
                $db->commit();
            }
            return $deleted;
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            return false;
        }
    }

    /**
     * Resolve eligible recipients for a campaign, strictly excluding global suppressions.
     *
     * @param int $campaignId
     * @return array [total_subscribers => int, reachable_count => int, suppressed_count => int, contacts => array]
     */
    public function resolveEligibleRecipients(int $campaignId): array
    {
        $camp = $this->getById($campaignId);
        if (!$camp) {
            return [
                'total_subscribers' => 0,
                'reachable_count' => 0,
                'suppressed_count' => 0,
                'raw_member_count' => 0,
                'audience_missing' => true,
                'status_breakdown' => [],
                'contacts' => []
            ];
        }

        $db = Database::getInstance()->getConnection();

        $audienceMissing = empty($camp->segment_id) && empty($camp->list_id);
        $rawMemberCount = 0;
        $statusBreakdown = [];

        // 1. Get raw subscriber contacts from assigned list or segment
        $contacts = [];
        $extraContactCols = '';
        if ($this->hasTableColumn('campaign_contacts', 'consent_type')) {
            $extraContactCols .= ', c.consent_type';
        }
        if ($this->hasTableColumn('campaign_contacts', 'verification_status')) {
            $extraContactCols .= ', c.verification_status';
        }
        if (!empty($camp->segment_id)) {
            $segmentModel = new CampaignSegment();
            $seg = $segmentModel->getById((int)$camp->segment_id);
            if ($seg) {
                $compiled = $segmentModel->compileSegmentSql($seg->rules, $seg->match_type ?? 'all');
                $sql = "SELECT c.contact_id, c.email, c.first_name, c.last_name, c.company_name, c.custom_fields, c.status{$extraContactCols}
                        FROM campaign_contacts c
                        WHERE c.status = 'subscribed' AND " . $compiled['where'];
                $stmt = $db->prepare($sql);
                foreach ($compiled['params'] as $k => $v) {
                    $stmt->bindValue($k, $v);
                }
                $stmt->execute();
                $contacts = $stmt->fetchAll(PDO::FETCH_OBJ);

                if (empty($contacts)) {
                    $diagSql = "SELECT c.status, COUNT(*) AS cnt FROM campaign_contacts c WHERE " . $compiled['where'] . " GROUP BY c.status";
                    $dStmt = $db->prepare($diagSql);
                    foreach ($compiled['params'] as $k => $v) {
                        $dStmt->bindValue($k, $v);
                    }
                    $dStmt->execute();
                    foreach ($dStmt->fetchAll(PDO::FETCH_ASSOC) as $dRow) {
                        $cnt = (int)($dRow['cnt'] ?? 0);
                        $rawMemberCount += $cnt;
                        $st = (string)($dRow['status'] ?? 'unknown');
                        if ($st !== 'subscribed' && $cnt > 0) {
                            $statusBreakdown[$st] = ($statusBreakdown[$st] ?? 0) + $cnt;
                        }
                    }
                } else {
                    $rawMemberCount = count($contacts);
                }
            }
        } elseif (!empty($camp->list_id)) {
            if ((int)$camp->list_id === -1) {
                $stmt = $db->query("SELECT c.contact_id, c.email, c.first_name, c.last_name, c.company_name, c.custom_fields, c.status{$extraContactCols}
                                    FROM campaign_contacts c
                                    WHERE c.status = \"subscribed\"");
                $contacts = $stmt->fetchAll(PDO::FETCH_OBJ);

                if (empty($contacts)) {
                    $dStmt = $db->query("SELECT c.status, COUNT(*) AS cnt FROM campaign_contacts c GROUP BY c.status");
                    foreach ($dStmt->fetchAll(PDO::FETCH_ASSOC) as $dRow) {
                        $cnt = (int)($dRow['cnt'] ?? 0);
                        $rawMemberCount += $cnt;
                        $st = (string)($dRow['status'] ?? 'unknown');
                        if ($st !== 'subscribed' && $cnt > 0) {
                            $statusBreakdown[$st] = ($statusBreakdown[$st] ?? 0) + $cnt;
                        }
                    }
                } else {
                    $rawMemberCount = count($contacts);
                }
            } else {
                $stmt = $db->prepare("SELECT c.contact_id, c.email, c.first_name, c.last_name, c.company_name, c.custom_fields, c.status{$extraContactCols}
                                      FROM campaign_contacts c
                                      JOIN campaign_list_contacts lc ON c.contact_id = lc.contact_id
                                      WHERE lc.list_id = :lid AND lc.status = \"active\" AND c.status = \"subscribed\"");
                $stmt->execute([':lid' => (int)$camp->list_id]);
                $contacts = $stmt->fetchAll(PDO::FETCH_OBJ);

                if (empty($contacts)) {
                    $dStmt = $db->prepare("SELECT c.status AS contact_status, lc.status AS list_status, COUNT(*) AS cnt
                                           FROM campaign_list_contacts lc
                                           JOIN campaign_contacts c ON c.contact_id = lc.contact_id
                                           WHERE lc.list_id = :lid
                                           GROUP BY c.status, lc.status");
                    $dStmt->execute([':lid' => (int)$camp->list_id]);
                    foreach ($dStmt->fetchAll(PDO::FETCH_ASSOC) as $dRow) {
                        $cnt = (int)($dRow['cnt'] ?? 0);
                        $rawMemberCount += $cnt;
                        $cSt = (string)($dRow['contact_status'] ?? 'unknown');
                        $lSt = (string)($dRow['list_status'] ?? 'unknown');
                        if ($cSt !== 'subscribed') {
                            $statusBreakdown[$cSt] = ($statusBreakdown[$cSt] ?? 0) + $cnt;
                        } elseif ($lSt !== 'active') {
                            $statusBreakdown['list_' . $lSt] = ($statusBreakdown['list_' . $lSt] ?? 0) + $cnt;
                        }
                    }
                } else {
                    $rawMemberCount = count($contacts);
                }
            }
        }

        // 2. Cross-reference against Global Suppression List & Deduplicate (single hash-set load)
        $dbConn = Database::getInstance()->getConnection();
        $suppressedSet = class_exists('CampaignSuppression')
            ? CampaignSuppression::getSuppressedEmailSet($dbConn)
            : [];
        $reachable = [];
        $seenEmails = [];
        $suppressedCount = 0;

        foreach ($contacts as $c) {
            $cleanEmail = strtolower(trim($c->email));
            if (empty($cleanEmail) || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if (isset($seenEmails[$cleanEmail])) {
                continue; // Prevent duplicates in broadcast
            }
            $seenEmails[$cleanEmail] = true;

            if (isset($suppressedSet[$cleanEmail])) {
                $suppressedCount++;
                continue;
            }
            $reachable[] = $c;
        }

        return [
            'total_subscribers' => count($contacts),
            'reachable_count' => count($reachable),
            'suppressed_count' => $suppressedCount,
            'raw_member_count' => $rawMemberCount,
            'audience_missing' => $audienceMissing,
            'status_breakdown' => $statusBreakdown,
            'contacts' => $reachable
        ];
    }

    /**
     * Launch Campaign: Enforces Pre-Send Quality Gate & Seeds Queue
     */
    public function launchCampaign(int $campaignId, ?int $userId = null): array
    {
        $camp = $this->getById($campaignId);
        if (!$camp) {
            return ['success' => false, 'error' => 'Campaign not found'];
        }

        if (
            $camp->status !== self::STATUS_DRAFT &&
            $camp->status !== self::STATUS_SCHEDULED &&
            $camp->status !== 'approved' &&
            $camp->status !== self::STATUS_PAUSED &&
            $camp->status !== self::STATUS_FAILED &&
            !($camp->status === self::STATUS_COMPLETED && (int)$camp->sent_count === 0)
        ) {
            return ['success' => false, 'error' => 'Campaign is not in a launchable state (status: ' . $camp->status . ')'];
        }

        // Verify cryptographic approval snapshot if approved_snapshot_hash was recorded
        if (!empty($camp->approved_snapshot_hash) && class_exists('CampaignSnapshotService')) {
            if (!CampaignSnapshotService::verifySnapshot($campaignId)) {
                return [
                    'success' => false,
                    'error' => 'Campaign approved content hash mismatch (Rule D-017). Approval invalidated because content was edited after sign-off. Please re-run preflight and re-approve.'
                ];
            }
        }

        // 0. Verify Dedicated Marketing SMTP is Enabled & Configured
        $isExplicitlyDisabled = false;
        try {
            $dbCheck = Database::getInstance()->getConnection();
            $stmt = $dbCheck->query("SELECT setting_value FROM settings WHERE setting_key = 'mail.marketing.enabled'");
            $val = $stmt->fetchColumn();
            if ($val !== false && ($val === '0' || $val === 0)) {
                $isExplicitlyDisabled = true;
            }
        } catch (Throwable $t) {
            // Table doesn't exist or not queryable (e.g. isolated mock test)
        }

        if ($isExplicitlyDisabled) {
            return [
                'success' => false,
                'error' => 'Launch Blocked: Dedicated Marketing SMTP is disabled or unconfigured in Global Settings. Configure and enable Marketing SMTP in Settings before launching bulk campaigns to protect Corporate SMTP reputation.'
            ];
        }

        // Auto-ensure compliance unsubscribe and postal address footer on launch ONLY for promotional broadcasts
        if (($camp->communication_intent ?? 'promotional') === 'promotional') {
            $hasUnsub = (strpos($camp->html_content, '{{unsubscribe_url}}') !== false) ||
                (stripos($camp->html_content, 'unsubscribe') !== false && preg_match('/<a[^>]*href=[^>]*>.*?unsubscribe.*?<\/a>/is', $camp->html_content));
            $hasAddress = (strpos($camp->html_content, '{{company_address}}') !== false) ||
                (strpos($camp->html_content, '{{company_postal_address}}') !== false) ||
                (preg_match('/\b(?:suite|street|road|st|ave|blvd|lane|floor|building|box|city|india|usa|state|pin|zip|hyderabad|telangana|address)\b/i', $camp->html_content));

            if (!$hasUnsub || !$hasAddress) {
                $footerParts = [];
                if (!$hasAddress) {
                    $footerParts[] = 'Axiora Global Solutions, Cyber City, Hyderabad, India';
                }
                if (!$hasUnsub) {
                    $footerParts[] = '<a href="{{unsubscribe_url}}" style="color:#4a5568;text-decoration:underline;">Unsubscribe</a>';
                }
                $complianceFooter = '<div style="margin-top:24px;padding-top:16px;border-top:1px solid #e2e8f0;font-size:12px;color:#718096;text-align:center;">'
                    . implode(' | ', $footerParts)
                    . '</div>';
                $updatedHtml = (stripos($camp->html_content, '</body>') !== false)
                    ? str_ireplace('</body>', $complianceFooter . '</body>', $camp->html_content)
                    : ($camp->html_content . "\n\n" . $complianceFooter);

                $updatedPlain = rtrim($camp->plain_text_content ?? '');
                if (!$hasAddress) {
                    $updatedPlain .= "\n\nAxiora Global Solutions, Cyber City, Hyderabad, India";
                }
                if (!$hasUnsub) {
                    $updatedPlain .= "\n\nUnsubscribe: {{unsubscribe_url}}";
                }

                try {
                    $dbFix = Database::getInstance()->getConnection();
                    $dbFix->prepare("UPDATE campaigns_broadcast SET html_content = :html, plain_text_content = :plain WHERE campaign_id = :id")
                        ->execute([':html' => $updatedHtml, ':plain' => $updatedPlain, ':id' => $campaignId]);
                    $camp->html_content = $updatedHtml;
                    $camp->plain_text_content = $updatedPlain;
                } catch (Throwable $t) {
                }
            }
        }

        // 1. Run Pre-Send Deliverability & Compliance Checklist
        $checklistResult = PreSendChecklistService::run((array)$camp);

        $db = Database::getInstance()->getConnection();
        $cStmt = $db->prepare('UPDATE campaigns_broadcast
                               SET pre_send_checklist_passed = :passed,
                                   pre_send_checklist_json = :json
                               WHERE campaign_id = :id');
        $cStmt->execute([
            ':passed' => $checklistResult['passed'] ? 1 : 0,
            ':json' => json_encode($checklistResult, JSON_UNESCAPED_UNICODE),
            ':id' => $campaignId
        ]);

        if (!$checklistResult['passed']) {
            return [
                'success' => false,
                'error' => 'Pre-Send Deliverability Checklist Failed. Resolve blockers before launch.',
                'blockers' => $checklistResult['blockers']
            ];
        }

        // 2. Resolve eligible recipients
        $recipientData = $this->resolveEligibleRecipients($campaignId);
        $recipients = $recipientData['contacts'];

        if (empty($recipients)) {
            $errMsg = 'Target audience has 0 reachable subscribers';
            if (!empty($recipientData['audience_missing'])) {
                $errMsg .= ': no Subscriber List or Dynamic Segment is selected on this campaign. Select an audience list or segment before launching.';
            } elseif (($recipientData['total_subscribers'] ?? 0) > 0 && ($recipientData['suppressed_count'] ?? 0) > 0) {
                $errMsg .= sprintf(
                    ': all %d active subscriber(s) are blocked on the Global Suppression List (%d suppressed).',
                    (int)$recipientData['total_subscribers'],
                    (int)$recipientData['suppressed_count']
                );
            } elseif (($recipientData['raw_member_count'] ?? 0) === 0) {
                $errMsg .= ': the selected Subscriber List or Segment currently contains 0 contacts. Add or import contacts first.';
            } else {
                $breakdownParts = [];
                foreach ((array)($recipientData['status_breakdown'] ?? []) as $st => $cnt) {
                    $breakdownParts[] = "{$cnt} {$st}";
                }
                $detail = !empty($breakdownParts) ? implode(', ', $breakdownParts) : 'none subscribed';
                $errMsg .= sprintf(
                    ' out of %d contact(s) in this audience (%s). Review contact statuses in Contacts or remove test addresses from Global Suppression.',
                    (int)$recipientData['raw_member_count'],
                    $detail
                );
            }
            return [
                'success' => false,
                'error' => $errMsg
            ];
        }

        // 3. Seed campaign_recipients & campaign_email_queue in transaction
        try {
            $db->beginTransaction();

            // Clear any prior queue items and recipient rows if re-launching
            $db->prepare('DELETE FROM campaign_email_queue WHERE campaign_id = :cid')->execute([':cid' => $campaignId]);
            $db->prepare('DELETE FROM campaign_recipients WHERE campaign_id = :cid')->execute([':cid' => $campaignId]);

            $qInsCols = 'campaign_id, recipient_id, status, priority, scheduled_at';
            $hasQueueAssignCols = $this->hasQueueColumn('assigned_domain') && $this->hasQueueColumn('assigned_from_email');
            if ($hasQueueAssignCols) {
                $qInsCols .= ', assigned_domain, assigned_from_email, assigned_from_name, assigned_reply_to';
            }
            $hasQueueChannelCols = $this->hasQueueColumn('queue_channel') && $this->hasQueueColumn('ses_configuration_set') && $this->hasQueueColumn('idempotency_key');
            if ($hasQueueChannelCols) {
                $qInsCols .= ', queue_channel, ses_configuration_set, idempotency_key';
            }

            $hasAb = (!empty($camp->subject_b) && $camp->ab_split_percent > 0);
            $abSplitCount = $hasAb ? (int)ceil(count($recipients) * ($camp->ab_split_percent / 100)) : 0;
            $seededCount = 0;
            $ineligibleSkipped = 0;
            $hasPacingCol = $this->hasCampaignColumn('send_interval_seconds');
            $pacingSeconds = $hasPacingCol
                ? ((isset($camp->send_interval_seconds) && (int)$camp->send_interval_seconds > 0) ? (int)$camp->send_interval_seconds : 120)
                : 0;

            if ($hasPacingCol && !class_exists('MarketingSchedulerService')) {
                $mssFile = defined('APPROOT') ? (APPROOT . '/services/MarketingSchedulerService.php') : (dirname(__DIR__) . '/services/MarketingSchedulerService.php');
                if (file_exists($mssFile)) {
                    require_once $mssFile;
                }
            }
            if (!class_exists('EmailRouterService')) {
                $erFile = defined('APPROOT') ? (APPROOT . '/services/EmailRouterService.php') : (dirname(__DIR__) . '/services/EmailRouterService.php');
                if (file_exists($erFile)) {
                    require_once $erFile;
                }
            }

            $campaignCategory = !empty($camp->campaign_category)
                ? (string)$camp->campaign_category
                : ((($camp->communication_intent ?? '') === 'operational') ? 'transactional' : ((($camp->communication_intent ?? '') === 'personal_style') ? 'cold_outreach' : 'marketing_optin'));

            $senderPool = $this->resolveCampaignSenderPool($camp, $db, $campaignCategory);
            if (empty($senderPool)) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                return [
                    'success' => false,
                    'error' => "Launch Blocked: Sending domain is quarantined or unauthorized for '{$campaignCategory}' campaigns."
                ];
            }

            $poolCount = count($senderPool);
            $isRotatingPool = ($poolCount > 1);
            $configSet = class_exists('EmailRouterService') ? EmailRouterService::resolveConfigurationSet($campaignCategory) : 'marketing-optin';

            // Look up optional list category for strict cold outreach vs opted-in segmentation enforcement
            $listCategory = '';
            if (!empty($camp->list_id) && (int)$camp->list_id > 0) {
                try {
                    $lcStmt = $db->prepare("SELECT list_category FROM campaign_lists WHERE list_id = :lid LIMIT 1");
                    $lcStmt->execute([':lid' => (int)$camp->list_id]);
                    $listCategory = (string)($lcStmt->fetchColumn() ?: '');
                } catch (Throwable $e) {}
            }

            $senderBaseTime = [];
            $senderCounters = [];
            $hasSenderStateTable = class_exists('MarketingSchedulerService') && MarketingSchedulerService::hasSenderDispatchStateTable($db);

            if (class_exists('MarketingSchedulerService')) {
                foreach ($senderPool as $sEntry) {
                    $sEmail = strtolower(trim((string)($sEntry['from_email'] ?? '')));
                    $dName  = $sEntry['domain_name'];
                    if (!isset($senderBaseTime[$sEmail])) {
                        if ($hasSenderStateTable) {
                            $senderBaseTime[$sEmail] = MarketingSchedulerService::calculateNextAvailableSlotForSender(
                                $sEmail,
                                $dName,
                                $campaignId,
                                $pacingSeconds ?: 120,
                                $db,
                                $campaignCategory
                            );
                        } elseif ($isRotatingPool) {
                            $senderBaseTime[$sEmail] = MarketingSchedulerService::calculateNextAvailableSlotForDomain(
                                $dName,
                                $campaignId,
                                $pacingSeconds ?: 120,
                                $db,
                                $campaignCategory
                            );
                        } else {
                            $senderBaseTime[$sEmail] = $hasPacingCol
                                ? MarketingSchedulerService::calculateNextAvailableSlot($campaignId, $db)
                                : time();
                        }
                        $senderCounters[$sEmail] = 0;
                    }
                }
            }

            // Preload loop-invariant suppression set, domain authorizations, warmup states, and SES quota ONCE
            $suppressedSet = class_exists('CampaignSuppression')
                ? CampaignSuppression::getSuppressedEmailSet($db)
                : [];
            $preloadedQuota = class_exists('EmailRouterService')
                ? EmailRouterService::getSesQuotaStatus($db)
                : [];
            $domainAuthCache = [];
            $domainWarmupCache = [];
            $domModel = class_exists('CampaignDomain') ? new CampaignDomain() : null;
            foreach ($senderPool as $sEntry) {
                $domKey = strtolower(trim((string)($sEntry['domain_name'] ?? '')));
                if ($domKey !== '' && !isset($domainAuthCache[$domKey])) {
                    if ($domModel) {
                        try {
                            $domainAuthCache[$domKey] = $domModel->isDomainAuthorizedForCategory($domKey, $campaignCategory);
                        } catch (Throwable $e) {
                            $domainAuthCache[$domKey] = ['authorized' => true];
                        }
                    } else {
                        $domainAuthCache[$domKey] = ['authorized' => true];
                    }
                    if ($campaignCategory !== 'transactional' && class_exists('WarmupScheduleService')) {
                        try {
                            $domainWarmupCache[$domKey] = WarmupScheduleService::canSend($domKey);
                        } catch (Throwable $e) {
                            $domainWarmupCache[$domKey] = true;
                        }
                    } else {
                        $domainWarmupCache[$domKey] = true;
                    }
                }
            }

            $eligibleRecipients = [];
            $queueMetaByEmail = [];

            foreach ($recipients as $idx => $r) {
                $cleanEmail = strtolower(trim($r->email));
                $senderSlot = $senderPool[$idx % $poolCount];
                $assignedDomain = $senderSlot['domain_name'];
                $domKey = strtolower(trim((string)$assignedDomain));
                $assignedSenderEmail = strtolower(trim((string)($senderSlot['from_email'] ?? '')));

                // Phase 3 Pre-Queue Intelligent Email Router Gate (using preloaded caches)
                if (class_exists('EmailRouterService')) {
                    $routeCheck = EmailRouterService::evaluateEligibility([
                        'email'                     => $cleanEmail,
                        'category'                  => $campaignCategory,
                        'list_category'             => $listCategory,
                        'contact_status'            => $r->status ?? 'subscribed',
                        'consent_type'              => $r->consent_type ?? '',
                        'verification_status'       => $r->verification_status ?? '',
                        'from_email'                => $senderSlot['from_email'],
                        'sending_domain'            => $assignedDomain,
                        'is_warmup_enabled'         => false, // Daily warmup cap throttles at queue dispatch across multi-day campaigns
                        'preloaded_is_suppressed'   => isset($suppressedSet[$cleanEmail]),
                        'preloaded_domain_auth'     => $domainAuthCache[$domKey] ?? ['authorized' => true],
                        'preloaded_warmup_can_send' => $domainWarmupCache[$domKey] ?? true,
                        'preloaded_ses_quota'       => $preloadedQuota,
                    ]);
                    if (!$routeCheck['eligible']) {
                        $ineligibleSkipped++;
                        continue;
                    }
                }

                // A/B test subject split
                $variant = 'A';
                if ($hasAb && $idx < $abSplitCount) {
                    $variant = ($idx % 2 === 0) ? 'A' : 'B';
                }

                // Generate secure HMAC unsubscribe token
                $unsubToken = UnsubscribeService::generateToken($campaignId, (int)$r->contact_id, $cleanEmail);

                // Schedule independently per assigned sender email (works uniformly for 1-sender and N-sender pools)
                $baseForSender = $senderBaseTime[$assignedSenderEmail] ?? time();
                $sndStep = $senderCounters[$assignedSenderEmail] ?? 0;
                $slotSec = ($pacingSeconds > 0) ? ($baseForSender + ($sndStep * $pacingSeconds)) : $baseForSender;
                $scheduledAt = gmdate('Y-m-d H:i:s', $slotSec);
                $senderCounters[$assignedSenderEmail] = $sndStep + 1;

                $eligibleRecipients[] = [
                    'contact_id' => (int)$r->contact_id,
                    'email'      => $cleanEmail,
                    'variant'    => $variant,
                    'token'      => $unsubToken,
                ];

                $queueMetaByEmail[$cleanEmail] = [
                    'sched'   => $scheduledAt,
                    'adom'    => $assignedDomain,
                    'afemail' => $senderSlot['from_email'],
                    'afname'  => $senderSlot['from_name'],
                    'areply'  => $senderSlot['reply_to'],
                    'qchan'   => $campaignCategory,
                    'qcset'   => $senderSlot['ses_configuration_set'] ?? $configSet,
                    'qidem'   => hash('sha256', $campaignId . '|' . $cleanEmail),
                ];

                $seededCount++;
            }

            if ($seededCount === 0) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                return [
                    'success' => false,
                    'error' => "Launch Blocked: 0 eligible recipients passed Email Router checks ({$ineligibleSkipped} blocked by consent/segmentation/verification/suppression)."
                ];
            }

            // Batched multi-row inserts keep 50k+ launches fast (<2s vs 250k individual SQL queries)
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $batchSize = ($driver === 'sqlite') ? 50 : 500;

            foreach (array_chunk($eligibleRecipients, $batchSize) as $recChunk) {
                $placeholders = [];
                $params = [];
                foreach ($recChunk as $row) {
                    $placeholders[] = '(?, ?, ?, ?, "queued", ?)';
                    $params[] = $campaignId;
                    $params[] = $row['contact_id'];
                    $params[] = $row['email'];
                    $params[] = $row['variant'];
                    $params[] = $row['token'];
                }
                $rStmt = $db->prepare(
                    'INSERT INTO campaign_recipients (campaign_id, contact_id, email, subject_variant, status, unsubscribe_token) VALUES '
                    . implode(', ', $placeholders)
                );
                $rStmt->execute($params);
            }

            // Resolve newly inserted recipient_id values in a single sequential scan
            $mapStmt = $db->prepare('SELECT recipient_id, email FROM campaign_recipients WHERE campaign_id = :cid ORDER BY recipient_id ASC');
            $mapStmt->execute([':cid' => $campaignId]);
            $insertedRecipients = $mapStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach (array_chunk($insertedRecipients, $batchSize) as $qChunk) {
                $qPlaceholders = [];
                $qParams = [];
                foreach ($qChunk as $ir) {
                    $em = strtolower(trim((string)$ir['email']));
                    $meta = $queueMetaByEmail[$em] ?? null;
                    if ($meta === null) {
                        continue;
                    }
                    $rowPh = '?, ?, "pending", 10, ?';
                    $qParams[] = $campaignId;
                    $qParams[] = (int)$ir['recipient_id'];
                    $qParams[] = $meta['sched'];
                    if ($hasQueueAssignCols) {
                        $rowPh .= ', ?, ?, ?, ?';
                        $qParams[] = $meta['adom'];
                        $qParams[] = $meta['afemail'];
                        $qParams[] = $meta['afname'];
                        $qParams[] = $meta['areply'];
                    }
                    if ($hasQueueChannelCols) {
                        $rowPh .= ', ?, ?, ?';
                        $qParams[] = $meta['qchan'];
                        $qParams[] = $meta['qcset'];
                        $qParams[] = $meta['qidem'];
                    }
                    $qPlaceholders[] = '(' . $rowPh . ')';
                }
                if (!empty($qPlaceholders)) {
                    $qStmt = $db->prepare(
                        "INSERT INTO campaign_email_queue ({$qInsCols}) VALUES " . implode(', ', $qPlaceholders)
                    );
                    $qStmt->execute($qParams);
                }
            }

            // Update campaign status to queued
            $uStmt = $db->prepare('UPDATE campaigns_broadcast
                                   SET status = "queued", total_recipients = :total, started_at = CURRENT_TIMESTAMP
                                   WHERE campaign_id = :id');
            $uStmt->execute([':total' => $seededCount, ':id' => $campaignId]);

            $db->commit();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::log($userId, 'campaign.launched', 'campaign', $campaignId, [
                    'name' => $camp->name,
                    'total_queued' => $seededCount,
                    'ab_test' => $hasAb
                ]);
            }

            return [
                'success' => true,
                'queued_count' => $seededCount,
                'message' => "Campaign successfully validated and {$seededCount} recipient messages queued for worker dispatch."
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return [
                'success' => false,
                'error' => 'Failed to queue campaign: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Pause an active or queued campaign
     */
    public function pauseCampaign(int $campaignId, string $reason = '', ?int $userId = null): array
    {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE campaigns_broadcast SET status = 'paused', paused_reason = :reason WHERE campaign_id = :id AND status IN ('queued', 'sending')");
        $stmt->execute([':reason' => $reason, ':id' => $campaignId]);
        if ($stmt->rowCount() > 0) {
            if (class_exists('CampaignAudit')) {
                CampaignAudit::log($userId, 'campaign.paused', 'campaign', $campaignId, ['reason' => $reason]);
            }
            return ['success' => true];
        }
        return ['success' => false, 'error' => 'Campaign is not currently in an active or queued state.'];
    }

    /**
     * Resume a paused campaign
     */
    public function resumeCampaign(int $campaignId, ?int $userId = null): array
    {
        $db = Database::getInstance()->getConnection();
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("UPDATE campaigns_broadcast SET status = 'queued', paused_reason = NULL WHERE campaign_id = :id AND status = 'paused'");
            $stmt->execute([':id' => $campaignId]);
            if ($stmt->rowCount() > 0) {
                // Re-align pending queue items to maintain strict 120s global pacing from current slot (if queue table supports scheduled_at)
                $hasSchedCol = false;
                try {
                    $chk = $db->query("SELECT scheduled_at FROM campaign_email_queue LIMIT 0");
                    $hasSchedCol = ($chk !== false);
                } catch (Throwable $ignore) {
                    $hasSchedCol = false;
                }

                if ($hasSchedCol) {
                    if (!class_exists('MarketingSchedulerService')) {
                        $mssFile = defined('APPROOT') ? (APPROOT . '/services/MarketingSchedulerService.php') : (dirname(__DIR__) . '/services/MarketingSchedulerService.php');
                        if (file_exists($mssFile)) {
                            require_once $mssFile;
                        }
                    }

                    $hasAssignedCol = $this->hasQueueColumn('assigned_domain');
                    if ($hasAssignedCol) {
                        $hasSenderCol = $this->hasQueueColumn('assigned_from_email');
                        $selCols = $hasSenderCol ? 'queue_id, assigned_domain, assigned_from_email' : 'queue_id, assigned_domain';
                        $pStmt = $db->prepare("SELECT {$selCols} FROM campaign_email_queue WHERE campaign_id = :id AND status = 'pending' ORDER BY queue_id ASC");
                        $pStmt->execute([':id' => $campaignId]);
                        $pendingRows = $pStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                        $laneKeyOf = fn(array $r): string => ($hasSenderCol && !empty($r['assigned_from_email']))
                            ? strtolower(trim((string)$r['assigned_from_email']))
                            : strtolower(trim((string)($r['assigned_domain'] ?? '')));
                        $distinctLanes = array_values(array_unique(array_filter(array_map($laneKeyOf, $pendingRows))));

                        $upStmt = $db->prepare("UPDATE campaign_email_queue SET scheduled_at = :sched, locked_at = NULL, locked_by = NULL WHERE queue_id = :qid");
                        if (count($distinctLanes) > 1 && class_exists('MarketingSchedulerService')) {
                            $laneSlots = [];
                            $laneIdx = [];
                            $hasSenderState = MarketingSchedulerService::hasSenderDispatchStateTable($db);
                            foreach ($pendingRows as $pRow) {
                                $lk = $laneKeyOf($pRow);
                                $dom = strtolower(trim((string)($pRow['assigned_domain'] ?? '')));
                                if (!isset($laneSlots[$lk])) {
                                    $laneSlots[$lk] = ($hasSenderState && str_contains($lk, '@'))
                                        ? MarketingSchedulerService::calculateNextAvailableSlotForSender($lk, $dom, $campaignId, 120, $db)
                                        : MarketingSchedulerService::calculateNextAvailableSlotForDomain($dom ?: $lk, $campaignId, 120, $db);
                                    $laneIdx[$lk] = 0;
                                }
                            }
                            foreach ($pendingRows as $pRow) {
                                $lk = $laneKeyOf($pRow);
                                $base = $laneSlots[$lk] ?? time();
                                $step = $laneIdx[$lk] ?? 0;
                                $slotTime = gmdate('Y-m-d H:i:s', $base + ($step * 120));
                                $upStmt->execute([':sched' => $slotTime, ':qid' => $pRow['queue_id']]);
                                $laneIdx[$lk] = $step + 1;
                            }
                        } else {
                            $startSlot = class_exists('MarketingSchedulerService')
                                ? MarketingSchedulerService::calculateNextAvailableSlot($campaignId, $db)
                                : time();
                            $offset = 0;
                            foreach ($pendingRows as $pRow) {
                                $slotTime = gmdate('Y-m-d H:i:s', $startSlot + ($offset * 120));
                                $upStmt->execute([':sched' => $slotTime, ':qid' => $pRow['queue_id']]);
                                $offset++;
                            }
                        }
                    } else {
                        $startSlot = class_exists('MarketingSchedulerService')
                            ? MarketingSchedulerService::calculateNextAvailableSlot($campaignId, $db)
                            : time();

                        $pStmt = $db->prepare("SELECT queue_id FROM campaign_email_queue WHERE campaign_id = :id AND status = 'pending' ORDER BY queue_id ASC");
                        $pStmt->execute([':id' => $campaignId]);
                        $pendingIds = $pStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

                        $upStmt = $db->prepare("UPDATE campaign_email_queue SET scheduled_at = :sched, locked_at = NULL, locked_by = NULL WHERE queue_id = :qid");
                        $offset = 0;
                        foreach ($pendingIds as $qid) {
                            $slotTime = gmdate('Y-m-d H:i:s', $startSlot + ($offset * 120));
                            $upStmt->execute([':sched' => $slotTime, ':qid' => $qid]);
                            $offset++;
                        }
                    }
                }

                $db->commit();
                if (class_exists('CampaignAudit')) {
                    CampaignAudit::log($userId, 'campaign.resumed', 'campaign', $campaignId);
                }
                return ['success' => true];
            }
            $db->rollBack();
            return ['success' => false, 'error' => 'Campaign is not currently paused.'];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Cancel a campaign and flush remaining pending queue items
     */
    public function cancelCampaign(int $campaignId, ?int $userId = null): array
    {
        $db = Database::getInstance()->getConnection();
        try {
            $db->beginTransaction();
            $stmt = $db->prepare("UPDATE campaigns_broadcast SET status = 'cancelled' WHERE campaign_id = :id AND status IN ('draft', 'scheduled', 'queued', 'sending', 'paused')");
            $stmt->execute([':id' => $campaignId]);

            $db->prepare("UPDATE campaign_email_queue SET status = 'cancelled', last_error = 'Campaign cancelled by user' WHERE campaign_id = :id AND status IN ('pending', 'processing')")
                ->execute([':id' => $campaignId]);

            $db->commit();
            if (class_exists('CampaignAudit')) {
                CampaignAudit::log($userId, 'campaign.cancelled', 'campaign', $campaignId);
            }
            return ['success' => true];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Resolve the ordered list of sender identities for a campaign.
     * Returns single default sender unless multi-domain rotation is enabled with >1 active senders.
     *
     * @return array<int, array{domain_name:string, from_email:string, from_name:string, reply_to:?string}>
     */
    private function resolveCampaignSenderPool(object $camp, PDO $db, string $campaignCategory = 'marketing_optin'): array {
        $fallbackEmail = strtolower(trim((string)($camp->from_email ?? 'contacts@axioraglobalsolutions.in')));
        $fallbackDomain = strtolower(trim((string)substr(strrchr($fallbackEmail, '@') ?: '', 1))) ?: 'axioraglobalsolutions.in';
        $fallbackName = trim((string)($camp->from_name ?? 'Axiora Global'));
        $fallbackReply = !empty($camp->reply_to) ? trim((string)$camp->reply_to) : null;

        $domModel = class_exists('CampaignDomain') ? new CampaignDomain() : null;
        $isAllowedDomain = function (string $dom) use ($domModel, $campaignCategory): bool {
            if ($domModel && method_exists($domModel, 'isDomainAuthorizedForCategory')) {
                $res = $domModel->isDomainAuthorizedForCategory($dom, $campaignCategory);
                return !empty($res['authorized']);
            }
            return true;
        };

        $defaultConfigSet = class_exists('EmailRouterService') ? EmailRouterService::resolveConfigurationSet($campaignCategory) : 'marketing-optin';

        $fallbackPool = $isAllowedDomain($fallbackDomain) ? [[
            'domain_name'           => $fallbackDomain,
            'from_email'            => $fallbackEmail,
            'from_name'             => $fallbackName,
            'reply_to'              => $fallbackReply,
            'ses_configuration_set' => $defaultConfigSet
        ]] : [];

        if (empty($camp->use_domain_rotation)) {
            return $fallbackPool;
        }

        $selectedFilter = [];
        if (!empty($camp->sender_pool_json)) {
            $decoded = json_decode((string)$camp->sender_pool_json, true);
            if (is_array($decoded)) {
                foreach ($decoded as $entry) {
                    if (is_string($entry) && filter_var(trim($entry), FILTER_VALIDATE_EMAIL)) {
                        $selectedFilter[strtolower(trim($entry))] = true;
                    }
                }
            }
        }

        $pool = [];
        try {
            $stmt = $db->query("SELECT * FROM campaign_sender_pool WHERE is_active = 1 ORDER BY sender_id ASC");
            $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
            foreach ($rows as $row) {
                $email = strtolower(trim((string)($row['from_email'] ?? '')));
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                if (!empty($selectedFilter) && !isset($selectedFilter[$email])) {
                    continue;
                }
                $dom = strtolower(trim((string)($row['domain_name'] ?? '')));
                if ($dom === '') {
                    $dom = strtolower(trim((string)substr(strrchr($email, '@') ?: '', 1)));
                }
                if (!$isAllowedDomain($dom)) {
                    continue; // Never bypass quarantined or category-restricted domains
                }
                $pool[$email] = [
                    'domain_name'           => $dom,
                    'from_email'            => $email,
                    'from_name'             => trim((string)($row['from_name'] ?? '')) ?: $fallbackName,
                    'reply_to'              => !empty($row['reply_to']) ? trim((string)$row['reply_to']) : $fallbackReply,
                    'ses_configuration_set' => !empty($row['ses_configuration_set']) ? trim((string)$row['ses_configuration_set']) : $defaultConfigSet
                ];
            }
        } catch (Throwable $e) {}

        // Support inline selected emails even if not explicitly seeded into campaign_sender_pool
        foreach (array_keys($selectedFilter) as $selEmail) {
            if (!isset($pool[$selEmail])) {
                $dom = strtolower(trim((string)substr(strrchr($selEmail, '@') ?: '', 1)));
                if ($dom !== '' && $isAllowedDomain($dom)) {
                    $pool[$selEmail] = [
                        'domain_name'           => $dom,
                        'from_email'            => $selEmail,
                        'from_name'             => $fallbackName,
                        'reply_to'              => $fallbackReply,
                        'ses_configuration_set' => $defaultConfigSet
                    ];
                }
            }
        }

        return !empty($pool) ? array_values($pool) : $fallbackPool;
    }
}
