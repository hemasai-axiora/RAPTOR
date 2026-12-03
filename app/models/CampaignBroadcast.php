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
        try {
            $db = Database::getInstance()->getConnection();
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $hasQueueTable = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='campaign_email_queue'")->fetch();
            } else {
                $hasQueueTable = (bool)$db->query("SHOW TABLES LIKE 'campaign_email_queue'")->fetch();
            }
        } catch (Throwable $e) {
        }

        $queueSubquery = $hasQueueTable
            ? '(SELECT last_error FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.last_error IS NOT NULL AND q.last_error != "" ORDER BY q.queue_id DESC LIMIT 1) as latest_queue_error,
               (SELECT COUNT(*) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status = "pending") as pending_count,
               (SELECT MIN(q.scheduled_at) FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status = "pending") as next_scheduled_utc,
               COALESCE(
                   NULLIF((SELECT q.assigned_from_email FROM campaign_email_queue q WHERE q.campaign_id = c.campaign_id AND q.status IN ("pending", "processing") AND q.assigned_from_email IS NOT NULL AND TRIM(q.assigned_from_email) != "" ORDER BY q.scheduled_at ASC, q.queue_id ASC LIMIT 1), ""),
                   c.from_email
               ) as active_sender_email'
            : 'NULL as latest_queue_error, 0 as pending_count, NULL as next_scheduled_utc, c.from_email as active_sender_email';

        $sql = "SELECT c.*,
                       l.name as list_name,
                       s.name as segment_name,
                       t.name as template_name,
                       u.name as creator_name,
                       {$queueSubquery}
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

        if (!empty($rows) && class_exists('MarketingSchedulerService')) {
            $now = time();
            foreach ($rows as $row) {
                $pendingCount = (int)($row->pending_count ?? 0);
                $row->pending_count = $pendingCount;
                $senderEmail = strtolower(trim((string)($row->active_sender_email ?? $row->from_email ?? '')));
                $row->active_sender_email = $senderEmail;
                $row->pacing_remaining_seconds = 0;

                if (in_array($row->status ?? '', ['sending', 'queued'], true)) {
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
                        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_count,
                        SUM(sent_count) as sum_sent,
                        SUM(delivered_count) as sum_delivered,
                        SUM(opened_count) as sum_opened,
                        SUM(clicked_count) as sum_clicked
                    FROM campaigns_broadcast";
            $this->query($sql);
            $row = $this->single();
            if ($row) {
                $stats['total_campaigns'] = (int)($row->total_count ?? 0);
                $stats['active_campaigns'] = (int)($row->active_count ?? 0);
                $stats['scheduled_campaigns'] = (int)($row->scheduled_count ?? 0);
                $stats['completed_campaigns'] = (int)($row->completed_count ?? 0);
                $stats['total_sent'] = (int)($row->sum_sent ?? 0);
                $stats['total_delivered'] = (int)($row->sum_delivered ?? 0);
                $stats['total_opened'] = (int)($row->sum_opened ?? 0);
                $stats['total_clicked'] = (int)($row->sum_clicked ?? 0);

                if ($stats['total_sent'] > 0) {
                    $stats['avg_open_rate'] = round(($stats['total_opened'] / $stats['total_sent']) * 100, 1);
                }
                if ($stats['total_opened'] > 0) {
                    $stats['avg_click_rate'] = round(($stats['total_clicked'] / $stats['total_opened']) * 100, 1);
                }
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

        $pdfPath = class_exists('CampaignTemplate')
            ? CampaignTemplate::sanitizeAttachmentRelPath($data['pdf_attachment_path'] ?? null)
            : null;
        $pdfName = ($pdfPath !== null)
            ? (trim((string)($data['pdf_attachment_name'] ?? '')) ?: basename($pdfPath))
            : null;
        $videoUrl = trim((string)($data['video_url'] ?? '')) ?: null;
        if ($videoUrl !== null && !preg_match('/^(https?:\/\/|public\/uploads\/campaign_attachments\/)/i', $videoUrl)) {
            $videoUrl = null;
        }
        $videoTitle = trim((string)($data['video_title'] ?? '')) ?: null;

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
                $sql .= ', content_sha256 = :chash, approved_snapshot_hash = NULL';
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
            $this->bind(':id', $campaignId);
            $this->execute();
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
        $this->bind(':uid', $userId);
        $this->execute();

        return (int)$this->lastInsertId();
    }

    public function deleteCampaign(int $campaignId): bool
    {
        $this->query('DELETE FROM campaigns_broadcast WHERE campaign_id = :id AND status IN ("draft", "cancelled")');
        $this->bind(':id', $campaignId);
        return $this->execute();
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

        // 2. Cross-reference against Global Suppression List & Deduplicate
        $suppressionModel = new CampaignSuppression();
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

            if ($suppressionModel->isSuppressed($cleanEmail)) {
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

            $rIns = $db->prepare('INSERT INTO campaign_recipients
                                  (campaign_id, contact_id, email, subject_variant, status, unsubscribe_token)
                                  VALUES (:cid, :cntid, :email, :variant, "queued", :token)');

            $qInsCols = 'campaign_id, recipient_id, status, priority, scheduled_at';
            $qInsVals = ':cid, :rid, "pending", 10, :sched';
            $hasQueueAssignCols = $this->hasQueueColumn('assigned_domain') && $this->hasQueueColumn('assigned_from_email');
            if ($hasQueueAssignCols) {
                $qInsCols .= ', assigned_domain, assigned_from_email, assigned_from_name, assigned_reply_to';
                $qInsVals .= ', :adom, :afemail, :afname, :areply';
            }
            $hasQueueChannelCols = $this->hasQueueColumn('queue_channel') && $this->hasQueueColumn('ses_configuration_set') && $this->hasQueueColumn('idempotency_key');
            if ($hasQueueChannelCols) {
                $qInsCols .= ', queue_channel, ses_configuration_set, idempotency_key';
                $qInsVals .= ', :qchan, :qcset, :qidem';
            }

            $qIns = $db->prepare("INSERT INTO campaign_email_queue ({$qInsCols}) VALUES ({$qInsVals})");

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

            foreach ($recipients as $idx => $r) {
                $cleanEmail = strtolower(trim($r->email));
                $senderSlot = $senderPool[$idx % $poolCount];
                $assignedDomain = $senderSlot['domain_name'];
                $assignedSenderEmail = strtolower(trim((string)($senderSlot['from_email'] ?? '')));

                // Phase 3 Pre-Queue Intelligent Email Router Gate
                if (class_exists('EmailRouterService')) {
                    $routeCheck = EmailRouterService::evaluateEligibility([
                        'email'               => $cleanEmail,
                        'category'            => $campaignCategory,
                        'list_category'       => $listCategory,
                        'contact_status'      => $r->status ?? 'subscribed',
                        'consent_type'        => $r->consent_type ?? '',
                        'verification_status' => $r->verification_status ?? '',
                        'from_email'          => $senderSlot['from_email'],
                        'sending_domain'      => $assignedDomain,
                        'is_warmup_enabled'   => false // Daily warmup cap throttles at queue dispatch across multi-day campaigns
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

                $rIns->execute([
                    ':cid' => $campaignId,
                    ':cntid' => (int)$r->contact_id,
                    ':email' => $cleanEmail,
                    ':variant' => $variant,
                    ':token' => $unsubToken
                ]);

                $recipientId = (int)$db->lastInsertId();

                // Schedule independently per assigned sender email (works uniformly for 1-sender and N-sender pools)
                $baseForSender = $senderBaseTime[$assignedSenderEmail] ?? time();
                $sndStep = $senderCounters[$assignedSenderEmail] ?? 0;
                $slotSec = ($pacingSeconds > 0) ? ($baseForSender + ($sndStep * $pacingSeconds)) : $baseForSender;
                $scheduledAt = gmdate('Y-m-d H:i:s', $slotSec);
                $senderCounters[$assignedSenderEmail] = $sndStep + 1;

                $qParams = [
                    ':cid' => $campaignId,
                    ':rid' => $recipientId,
                    ':sched' => $scheduledAt
                ];
                if ($hasQueueAssignCols) {
                    $qParams[':adom']    = $assignedDomain;
                    $qParams[':afemail'] = $senderSlot['from_email'];
                    $qParams[':afname']  = $senderSlot['from_name'];
                    $qParams[':areply']  = $senderSlot['reply_to'];
                }
                if ($hasQueueChannelCols) {
                    $qParams[':qchan'] = $campaignCategory;
                    $qParams[':qcset'] = $senderSlot['ses_configuration_set'] ?? $configSet;
                    $qParams[':qidem'] = hash('sha256', $campaignId . '|' . $cleanEmail);
                }

                $qIns->execute($qParams);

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
