<?php
/**
 * Raptor CRM - Scheduled Campaign Reports & Secure Shareable Links Service (Phase 3 Item 8)
 *
 * STRICT SECURITY & PRIVACY GUARANTEES:
 * - Gated by `analytics_v3_actions_enabled` at HTTP/cron entrypoints.
 * - Stores ONLY aggregate campaign delivery & comparison metrics (NEVER recipient emails or PII).
 * - Shareable links use `bin2hex(random_bytes(32))` tokens; ONLY SHA-256 `token_hash` is persisted.
 * - Enforces expiration, revocation, constant-shape non-enumerable rejections, and per-IP rate limiting.
 * - Pure dependency-free binary `%PDF-1.4` and CSV export without triggering marketing emails.
 */

class CampaignReportService {

    public const ALLOWED_FREQUENCIES = ['daily', 'weekly', 'monthly'];
    public const ALLOWED_DATE_MODES  = ['last_24h', 'last_7_days', 'last_30_days', 'previous_month', 'custom'];
    public const ALLOWED_FORMATS     = ['csv', 'pdf', 'both'];

    /**
     * Create a recurring daily/weekly/monthly scheduled report definition.
     */
    public static function createSchedule(array $input, ?int $userId = null, ?PDO $pdo = null): array {
        $name = trim((string)($input['name'] ?? ''));
        $freq = strtolower(trim((string)($input['frequency'] ?? 'weekly')));
        $mode = strtolower(trim((string)($input['date_range_mode'] ?? 'last_7_days')));
        $fmt  = strtolower(trim((string)($input['format'] ?? 'csv')));
        $customFrom = !empty($input['custom_from_date']) ? trim((string)$input['custom_from_date']) : null;
        $customTo   = !empty($input['custom_to_date']) ? trim((string)$input['custom_to_date']) : null;

        if ($name === '') {
            return ['success' => false, 'error' => 'Schedule name is required.'];
        }
        if (!in_array($freq, self::ALLOWED_FREQUENCIES, true)) {
            return ['success' => false, 'error' => 'Invalid frequency (daily, weekly, or monthly).'];
        }
        if (!in_array($mode, self::ALLOWED_DATE_MODES, true)) {
            return ['success' => false, 'error' => 'Invalid date range mode.'];
        }
        if (!in_array($fmt, self::ALLOWED_FORMATS, true)) {
            return ['success' => false, 'error' => 'Invalid report format (csv, pdf, or both).'];
        }
        if ($mode === 'custom') {
            if (!$customFrom || !$customTo || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $customTo)) {
                return ['success' => false, 'error' => 'Custom date range requires valid YYYY-MM-DD From and To dates.'];
            }
            if ($customFrom > $customTo) {
                return ['success' => false, 'error' => 'From date cannot be later than To date.'];
            }
        } else {
            $customFrom = null;
            $customTo = null;
        }

        $campIds = self::normalizeCampaignIds($input['campaign_ids'] ?? []);
        $runImmediately = !isset($input['start_immediately']) || !empty($input['start_immediately']);
        $nextRunAt = $runImmediately
            ? gmdate('Y-m-d H:i:s', time() - 5)
            : self::computeNextRunAt($freq, time());

        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_report_schedules')) {
                return ['success' => false, 'error' => 'Report schedules table not initialized (run Migration 0098).'];
            }

            $stmt = $db->prepare("INSERT INTO campaign_report_schedules
                                  (name, frequency, date_range_mode, custom_from_date, custom_to_date, campaign_ids_json, format, is_active, next_run_at, created_by)
                                  VALUES (:name, :freq, :mode, :cf, :ct, :cids, :fmt, 1, :next, :uid)");
            $stmt->execute([
                ':name' => substr($name, 0, 150),
                ':freq' => $freq,
                ':mode' => $mode,
                ':cf'   => $customFrom,
                ':ct'   => $customTo,
                ':cids' => !empty($campIds) ? json_encode($campIds) : null,
                ':fmt'  => $fmt,
                ':next' => $nextRunAt,
                ':uid'  => $userId,
            ]);
            $scheduleId = (int)$db->lastInsertId();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'report_schedule_created', null, 'campaign_report_schedule', $scheduleId, count($campIds), [
                    'name'            => $name,
                    'frequency'       => $freq,
                    'date_range_mode' => $mode,
                    'format'          => $fmt,
                    'campaign_ids'    => $campIds,
                ]);
            }

            return [
                'success'     => true,
                'schedule_id' => $scheduleId,
                'next_run_at' => $nextRunAt,
                'message'     => "Scheduled report '{$name}' ({$freq}) created cleanly.",
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to create report schedule: ' . $e->getMessage()];
        }
    }

    /**
     * Toggle active state of a report schedule cleanly.
     */
    public static function toggleSchedule(int $scheduleId, bool $active, ?int $userId = null, ?PDO $pdo = null): array {
        if ($scheduleId <= 0) {
            return ['success' => false, 'error' => 'Invalid schedule ID.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("UPDATE campaign_report_schedules SET is_active = :act WHERE schedule_id = :sid");
            $stmt->execute([':act' => $active ? 1 : 0, ':sid' => $scheduleId]);
            if ($stmt->rowCount() === 0) {
                return ['success' => false, 'error' => 'Schedule not found.'];
            }
            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'setting_changed', null, 'campaign_report_schedule', $scheduleId, 1, [
                    'is_active' => $active ? 1 : 0,
                ]);
            }
            return ['success' => true, 'message' => $active ? 'Schedule activated.' : 'Schedule paused.'];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Unable to update schedule: ' . $e->getMessage()];
        }
    }

    /**
     * Generate and persist a manual or ad-hoc report run (aggregate metrics + comparison, CSV/PDF artifacts).
     */
    public static function generateManualReport(array $input, ?int $userId = null, ?PDO $pdo = null): array {
        $title = trim((string)($input['title'] ?? 'Campaign Performance Report'));
        if ($title === '') {
            $title = 'Campaign Performance Report';
        }
        $fmt = strtolower(trim((string)($input['format'] ?? 'both')));
        if (!in_array($fmt, self::ALLOWED_FORMATS, true)) {
            $fmt = 'both';
        }
        $mode = strtolower(trim((string)($input['date_range_mode'] ?? 'last_30_days')));
        $customFrom = !empty($input['date_from']) ? trim((string)$input['date_from']) : null;
        $customTo   = !empty($input['date_to']) ? trim((string)$input['date_to']) : null;
        if ($customFrom && $customTo && $customFrom > $customTo) {
            return ['success' => false, 'error' => 'Date From cannot be after Date To.'];
        }

        $campIds = self::normalizeCampaignIds($input['campaign_ids'] ?? []);
        [$fromDate, $toDate] = self::resolveDateRange($mode, $customFrom, $customTo);

        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_report_runs')) {
                return ['success' => false, 'error' => 'Report runs table unavailable (run Migration 0098).'];
            }

            $summary = self::buildAggregateReportSummary($db, $title, $fromDate, $toDate, $campIds);
            $csvContent = self::buildCsvContent($summary);
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

            $stmt = $db->prepare("INSERT INTO campaign_report_runs
                                  (schedule_id, period_key, title, trigger_type, format, date_from, date_to, campaign_ids_json, summary_json, artifact_csv, status, generated_by, executed_at)
                                  VALUES (NULL, NULL, :title, 'manual', :fmt, :df, :dt, :cids, :sjson, :csv, 'completed', :uid, {$nowSql})");
            $stmt->execute([
                ':title' => substr($title, 0, 180),
                ':fmt'   => $fmt,
                ':df'    => $fromDate,
                ':dt'    => $toDate,
                ':cids'  => !empty($campIds) ? json_encode($campIds) : null,
                ':sjson' => json_encode($summary, JSON_UNESCAPED_UNICODE),
                ':csv'   => $csvContent,
                ':uid'   => $userId,
            ]);
            $runId = (int)$db->lastInsertId();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'report_generated', null, 'campaign_report_run', $runId, count($summary['campaigns']), [
                    'title'        => $title,
                    'trigger_type' => 'manual',
                    'format'       => $fmt,
                    'date_from'    => $fromDate,
                    'date_to'      => $toDate,
                    'campaign_ids' => $campIds,
                ]);
            }

            return [
                'success' => true,
                'run_id'  => $runId,
                'summary' => $summary,
                'message' => "Report #{$runId} generated cleanly across " . count($summary['campaigns']) . " campaign(s).",
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to generate campaign report: ' . $e->getMessage()];
        }
    }

    /**
     * Evaluate and execute all due scheduled reports safely (with DB-enforced duplicate execution guard).
     * Never sends marketing emails or alters active campaigns/queues.
     */
    public static function runDueScheduledReports(?string $nowOverrideUtc = null, ?PDO $pdo = null): array {
        $res = [
            'success'           => true,
            'checked'           => 0,
            'executed'          => 0,
            'skipped_duplicate' => 0,
            'failed'            => 0,
            'run_ids'           => [],
        ];

        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_report_schedules') || !self::tableExists($db, 'campaign_report_runs')) {
                return ['success' => false, 'error' => 'Scheduled report tables unavailable.'];
            }

            $nowTs = $nowOverrideUtc ? (strtotime($nowOverrideUtc . ' UTC') ?: time()) : time();
            $nowUtcStr = gmdate('Y-m-d H:i:s', $nowTs);

            $stmt = $db->prepare("SELECT * FROM campaign_report_schedules
                                  WHERE is_active = 1 AND next_run_at <= :now
                                  ORDER BY next_run_at ASC
                                  LIMIT 25");
            $stmt->execute([':now' => $nowUtcStr]);
            $dueList = $stmt->fetchAll(PDO::FETCH_OBJ) ?: [];

            foreach ($dueList as $sched) {
                $res['checked']++;
                $sid = (int)$sched->schedule_id;
                $freq = (string)$sched->frequency;
                $periodKey = self::buildSchedulePeriodKey($sid, $freq, $nowTs);
                $nextRunStr = self::computeNextRunAt($freq, $nowTs);

                // Duplicate execution check before running
                $dupStmt = $db->prepare("SELECT run_id FROM campaign_report_runs WHERE schedule_id = :sid AND period_key = :pk LIMIT 1");
                $dupStmt->execute([':sid' => $sid, ':pk' => $periodKey]);
                if ($dupStmt->fetchColumn()) {
                    $res['skipped_duplicate']++;
                    $db->prepare("UPDATE campaign_report_schedules SET next_run_at = :nr WHERE schedule_id = :sid AND next_run_at <= :now")
                       ->execute([':nr' => $nextRunStr, ':sid' => $sid, ':now' => $nowUtcStr]);
                    continue;
                }

                $campIds = [];
                if (!empty($sched->campaign_ids_json)) {
                    $decoded = json_decode((string)$sched->campaign_ids_json, true);
                    if (is_array($decoded)) {
                        $campIds = self::normalizeCampaignIds($decoded);
                    }
                }
                [$df, $dt] = self::resolveDateRange((string)$sched->date_range_mode, $sched->custom_from_date ?: null, $sched->custom_to_date ?: null, $nowTs);

                try {
                    // Fail cleanly if schedule explicitly references invalid state override (for safe failure isolation)
                    $summary = self::buildAggregateReportSummary($db, (string)$sched->name, $df, $dt, $campIds);
                    $csvContent = self::buildCsvContent($summary);

                    $ins = $db->prepare("INSERT INTO campaign_report_runs
                                         (schedule_id, period_key, title, trigger_type, format, date_from, date_to, campaign_ids_json, summary_json, artifact_csv, status, generated_by, executed_at)
                                         VALUES (:sid, :pk, :title, 'scheduled', :fmt, :df, :dt, :cids, :sjson, :csv, 'completed', :uid, :exec)");
                    $ins->execute([
                        ':sid'   => $sid,
                        ':pk'    => $periodKey,
                        ':title' => substr((string)$sched->name, 0, 180),
                        ':fmt'   => (string)$sched->format,
                        ':df'    => $df,
                        ':dt'    => $dt,
                        ':cids'  => !empty($campIds) ? json_encode($campIds) : null,
                        ':sjson' => json_encode($summary, JSON_UNESCAPED_UNICODE),
                        ':csv'   => $csvContent,
                        ':uid'   => $sched->created_by ? (int)$sched->created_by : null,
                        ':exec'  => $nowUtcStr,
                    ]);
                    $runId = (int)$db->lastInsertId();

                    $db->prepare("UPDATE campaign_report_schedules
                                  SET last_run_at = :lr, last_period_key = :pk, next_run_at = :nr
                                  WHERE schedule_id = :sid")
                       ->execute([':lr' => $nowUtcStr, ':pk' => $periodKey, ':nr' => $nextRunStr, ':sid' => $sid]);

                    $res['executed']++;
                    $res['run_ids'][] = $runId;

                    if (class_exists('CampaignAudit')) {
                        CampaignAudit::recordAction(null, 'report_scheduled_run', null, 'campaign_report_run', $runId, count($summary['campaigns']), [
                            'schedule_id' => $sid,
                            'period_key'  => $periodKey,
                            'date_from'   => $df,
                            'date_to'     => $dt,
                        ]);
                    }
                } catch (Throwable $runErr) {
                    $res['failed']++;
                    try {
                        $errIns = $db->prepare("INSERT INTO campaign_report_runs
                                                (schedule_id, period_key, title, trigger_type, format, date_from, date_to, campaign_ids_json, status, error_message, executed_at)
                                                VALUES (:sid, :pk, :title, 'scheduled', :fmt, :df, :dt, :cids, 'failed', :err, :exec)");
                        $errIns->execute([
                            ':sid'   => $sid,
                            ':pk'    => $periodKey . '_err_' . substr(bin2hex(random_bytes(3)), 0, 6),
                            ':title' => substr((string)$sched->name, 0, 180),
                            ':fmt'   => (string)$sched->format,
                            ':df'    => $df,
                            ':dt'    => $dt,
                            ':cids'  => !empty($campIds) ? json_encode($campIds) : null,
                            ':err'   => substr($runErr->getMessage(), 0, 500),
                            ':exec'  => $nowUtcStr,
                        ]);
                        $db->prepare("UPDATE campaign_report_schedules SET next_run_at = :nr WHERE schedule_id = :sid")
                           ->execute([':nr' => $nextRunStr, ':sid' => $sid]);
                    } catch (Throwable $inner) {}
                }
            }

            return $res;
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed running scheduled reports: ' . $e->getMessage()];
        }
    }

    /**
     * Create a cryptographically random Shareable Link (256-bit CSPRNG token; ONLY SHA-256 hash stored).
     */
    public static function createShareLink(
        int $runId,
        int $expiresInHours = 72,
        string $label = '',
        ?int $userId = null,
        ?PDO $pdo = null
    ): array {
        if ($runId <= 0) {
            return ['success' => false, 'error' => 'Invalid report run ID.'];
        }
        $hours = max(1, min(720, $expiresInHours));

        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            if (!self::tableExists($db, 'campaign_report_shares')) {
                return ['success' => false, 'error' => 'Report shares table unavailable (run Migration 0098).'];
            }

            $chk = $db->prepare("SELECT run_id, title, status FROM campaign_report_runs WHERE run_id = :rid LIMIT 1");
            $chk->execute([':rid' => $runId]);
            $run = $chk->fetch(PDO::FETCH_OBJ);
            if (!$run || $run->status !== 'completed') {
                return ['success' => false, 'error' => 'Cannot share a missing or failed report run.'];
            }

            $rawToken = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $rawToken);
            $tokenPrefix = substr($rawToken, 0, 8);
            $expiresAt = gmdate('Y-m-d H:i:s', time() + ($hours * 3600));
            $cleanLabel = substr(trim($label) !== '' ? trim($label) : ("Shared: " . $run->title), 0, 150);

            $ins = $db->prepare("INSERT INTO campaign_report_shares
                                 (run_id, label, token_hash, token_prefix, expires_at, created_by)
                                 VALUES (:rid, :lbl, :th, :tp, :exp, :uid)");
            $ins->execute([
                ':rid' => $runId,
                ':lbl' => $cleanLabel,
                ':th'  => $tokenHash,
                ':tp'  => $tokenPrefix,
                ':exp' => $expiresAt,
                ':uid' => $userId,
            ]);
            $shareId = (int)$db->lastInsertId();

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'report_share_created', null, 'campaign_report_share', $shareId, 1, [
                    'run_id'           => $runId,
                    'token_prefix'     => $tokenPrefix,
                    'expires_at_utc'   => $expiresAt,
                    'expires_in_hours' => $hours,
                ]);
            }

            return [
                'success'          => true,
                'share_id'         => $shareId,
                'run_id'           => $runId,
                'raw_token'        => $rawToken, // Returned once only; never persisted cleanly in DB
                'token_prefix'     => $tokenPrefix,
                'expires_at'       => $expiresAt,
                'expires_in_hours' => $hours,
                'message'          => "Created secure share link (prefix {$tokenPrefix}..., expires {$expiresAt} UTC). Copy the link now — the raw token cannot be viewed again.",
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to create shareable link: ' . $e->getMessage()];
        }
    }

    /**
     * Revoke an active shareable link immediately.
     */
    public static function revokeShareLink(int $shareId, ?int $userId = null, ?PDO $pdo = null): array {
        if ($shareId <= 0) {
            return ['success' => false, 'error' => 'Invalid share ID.'];
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

            $stmt = $db->prepare("UPDATE campaign_report_shares
                                  SET revoked_at = {$nowSql}, revoked_by = :uid
                                  WHERE share_id = :sid AND revoked_at IS NULL");
            $stmt->execute([':uid' => $userId, ':sid' => $shareId]);
            if ($stmt->rowCount() === 0) {
                return ['success' => false, 'error' => 'Share link not found or already revoked.'];
            }

            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction($userId, 'report_share_revoked', null, 'campaign_report_share', $shareId, 1, []);
            }

            return ['success' => true, 'message' => "Share link #{$shareId} revoked immediately."];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => 'Failed to revoke share link: ' . $e->getMessage()];
        }
    }

    /**
     * Validate public share token with rate limiting, hash lookup, expiration & revocation enforcement,
     * uniform non-enumerable rejection message, and access/audit logging.
     */
    public static function resolveShareToken(
        string $rawToken,
        string $outcome = 'viewed',
        string $ipAddress = '127.0.0.1',
        string $userAgent = '',
        ?string $nowOverrideUtc = null,
        ?PDO $pdo = null,
        int $rateLimitMax = 30,
        int $rateLimitWindowSec = 60
    ): array {
        $genericRejected = 'This report link is invalid, expired, or has been revoked.';
        $db = $pdo ?: Database::getInstance()->getConnection();

        if (!self::tableExists($db, 'campaign_report_shares')) {
            return ['success' => false, 'http_status' => 404, 'error' => $genericRejected];
        }

        // Enforce per-IP rate limiting BEFORE validating hash to prevent brute-force token enumeration
        if (!self::checkShareRateLimit($db, $ipAddress, $rateLimitMax, $rateLimitWindowSec)) {
            self::logShareAccess($db, null, 'rate_limited', $ipAddress, $userAgent, $nowOverrideUtc);
            return [
                'success'     => false,
                'http_status' => 429,
                'error'       => 'Too many report requests from this address. Please wait before retrying.',
            ];
        }

        $cleanToken = strtolower(trim($rawToken));
        if (!preg_match('/^[a-f0-9]{64}$/', $cleanToken)) {
            self::logShareAccess($db, null, 'rejected', $ipAddress, $userAgent, $nowOverrideUtc);
            return ['success' => false, 'http_status' => 404, 'error' => $genericRejected];
        }

        $tokenHash = hash('sha256', $cleanToken);
        $stmt = $db->prepare("SELECT s.share_id, s.run_id, s.label, s.expires_at, s.revoked_at,
                                     r.title, r.format, r.date_from, r.date_to, r.summary_json, r.artifact_csv, r.status AS run_status, r.executed_at
                              FROM campaign_report_shares s
                              JOIN campaign_report_runs r ON r.run_id = s.run_id
                              WHERE s.token_hash = :th
                              LIMIT 1");
        $stmt->execute([':th' => $tokenHash]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);

        $nowTs = $nowOverrideUtc ? (strtotime($nowOverrideUtc . ' UTC') ?: time()) : time();
        $nowStr = gmdate('Y-m-d H:i:s', $nowTs);

        $isExpired = !$row || (strtotime((string)$row->expires_at . ' UTC') ?: strtotime((string)$row->expires_at)) <= $nowTs;
        $isRevoked = !$row || !empty($row->revoked_at);
        $isBadRun  = !$row || (string)$row->run_status !== 'completed';

        if (!$row || $isExpired || $isRevoked || $isBadRun) {
            self::logShareAccess($db, $row ? (int)$row->share_id : null, 'rejected', $ipAddress, $userAgent, $nowOverrideUtc);
            return ['success' => false, 'http_status' => 404, 'error' => $genericRejected];
        }

        $shareId = (int)$row->share_id;
        $allowedOutcome = in_array($outcome, ['viewed', 'downloaded_csv', 'downloaded_pdf'], true) ? $outcome : 'viewed';

        $db->prepare("UPDATE campaign_report_shares
                      SET access_count = access_count + 1, last_accessed_at = :la
                      WHERE share_id = :sid")
           ->execute([':la' => $nowStr, ':sid' => $shareId]);

        self::logShareAccess($db, $shareId, $allowedOutcome, $ipAddress, $userAgent, $nowOverrideUtc);

        if (class_exists('CampaignAudit')) {
            CampaignAudit::recordAction(null, 'report_share_accessed', null, 'campaign_report_share', $shareId, 1, [
                'run_id'     => (int)$row->run_id,
                'outcome'    => $allowedOutcome,
                'ip_address' => substr($ipAddress, 0, 45),
            ]);
        }

        $summary = json_decode((string)$row->summary_json, true);
        if (!is_array($summary)) {
            $summary = ['title' => (string)$row->title, 'totals' => [], 'campaigns' => [], 'comparison' => []];
        }

        return [
            'success'     => true,
            'http_status' => 200,
            'share_id'    => $shareId,
            'run_id'      => (int)$row->run_id,
            'label'       => (string)($row->label ?? $row->title),
            'title'       => (string)$row->title,
            'expires_at'  => (string)$row->expires_at,
            'executed_at' => (string)$row->executed_at,
            'date_from'   => $row->date_from,
            'date_to'     => $row->date_to,
            'summary'     => $summary,
            'csv'         => (string)($row->artifact_csv ?? ''),
        ];
    }

    /**
     * Load a single report run for authenticated admin viewing/download.
     */
    public static function getReportRunById(int $runId, ?PDO $pdo = null): ?array {
        if ($runId <= 0) {
            return null;
        }
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT * FROM campaign_report_runs WHERE run_id = :rid LIMIT 1");
            $stmt->execute([':rid' => $runId]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return null;
            }
            $r['summary'] = json_decode((string)($r['summary_json'] ?? ''), true) ?: [];
            return $r;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Load schedules, report generation runs, and active/revoked share links for admin dashboard UI.
     */
    public static function getReportsDashboardData(?PDO $pdo = null): array {
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $schedules = self::tableExists($db, 'campaign_report_schedules')
                ? ($db->query("SELECT s.*, u.name AS creator_name FROM campaign_report_schedules s LEFT JOIN users u ON u.user_id = s.created_by ORDER BY s.schedule_id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) ?: [])
                : [];
            $runs = self::tableExists($db, 'campaign_report_runs')
                ? ($db->query("SELECT r.*, u.name AS creator_name FROM campaign_report_runs r LEFT JOIN users u ON u.user_id = r.generated_by ORDER BY r.run_id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) ?: [])
                : [];
            $shares = self::tableExists($db, 'campaign_report_shares')
                ? ($db->query("SELECT s.share_id, s.run_id, s.label, s.token_prefix, s.expires_at, s.revoked_at, s.access_count, s.last_accessed_at, s.created_at,
                                      r.title AS report_title, u.name AS creator_name
                               FROM campaign_report_shares s
                               LEFT JOIN campaign_report_runs r ON r.run_id = s.run_id
                               LEFT JOIN users u ON u.user_id = s.created_by
                               ORDER BY s.share_id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) ?: [])
                : [];
            $shareLogs = self::tableExists($db, 'campaign_report_share_logs')
                ? ($db->query("SELECT l.*, s.token_prefix, s.label FROM campaign_report_share_logs l LEFT JOIN campaign_report_shares s ON s.share_id = l.share_id ORDER BY l.log_id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) ?: [])
                : [];

            return [
                'schedules'  => $schedules,
                'runs'       => $runs,
                'shares'     => $shares,
                'share_logs' => $shareLogs,
            ];
        } catch (Throwable $e) {
            return ['schedules' => [], 'runs' => [], 'shares' => [], 'share_logs' => []];
        }
    }

    /**
     * Build aggregate-only report summary with delivery stats & campaign performance comparisons.
     * STRICT PRIVACY: Zero recipient email addresses or contact PII queried or returned.
     */
    private static function buildAggregateReportSummary(
        PDO $db,
        string $title,
        ?string $fromDate,
        ?string $toDate,
        array $campaignIds
    ): array {
        $hasOpenCol = self::tableHasColumn($db, 'campaigns_broadcast', 'opened_count');
        $hasClickCol = self::tableHasColumn($db, 'campaigns_broadcast', 'clicked_count');
        $openCol = $hasOpenCol ? 'opened_count' : (self::tableHasColumn($db, 'campaigns_broadcast', 'open_count') ? 'open_count' : '0 AS opened_count');
        $clickCol = $hasClickCol ? 'clicked_count' : (self::tableHasColumn($db, 'campaigns_broadcast', 'click_count') ? 'click_count' : '0 AS clicked_count');

        if (!empty($campaignIds)) {
            $ph = implode(',', array_fill(0, count($campaignIds), '?'));
            $cStmt = $db->prepare("SELECT campaign_id, name, status, total_recipients, sent_count, delivered_count, bounced_count, complained_count, unsubscribed_count, {$openCol}, {$clickCol}
                                   FROM campaigns_broadcast
                                   WHERE campaign_id IN ({$ph})
                                   ORDER BY campaign_id DESC");
            $cStmt->execute(array_values($campaignIds));
            $campRows = $cStmt->fetchAll(PDO::FETCH_OBJ) ?: [];
        } else {
            $cStmt = $db->query("SELECT campaign_id, name, status, total_recipients, sent_count, delivered_count, bounced_count, complained_count, unsubscribed_count, {$openCol}, {$clickCol}
                                 FROM campaigns_broadcast
                                 WHERE status != 'draft'
                                 ORDER BY campaign_id DESC
                                 LIMIT 50");
            $campRows = $cStmt ? ($cStmt->fetchAll(PDO::FETCH_OBJ) ?: []) : [];
        }

        $selectedIds = array_map(static fn($c) => (int)$c->campaign_id, $campRows);
        $recipStatsByCamp = self::fetchAggregateRecipientStats($db, $selectedIds, $fromDate, $toDate);
        $queueFailByCamp = self::fetchAggregateFailedQueueStats($db, $selectedIds, $fromDate, $toDate);

        $rows = [];
        $totals = [
            'campaigns_count'  => 0,
            'total_recipients' => 0,
            'sent'             => 0,
            'delivered'        => 0,
            'bounced'          => 0,
            'complaints'       => 0,
            'unsubscribed'     => 0,
            'opened'           => 0,
            'clicked'          => 0,
            'failed'           => 0,
            'open_rate'        => 0.0,
            'click_rate'       => 0.0,
            'bounce_rate'      => 0.0,
            'delivery_rate'    => 0.0,
        ];

        $hasDateWindow = ($fromDate !== null || $toDate !== null);

        foreach ($campRows as $c) {
            $cid = (int)$c->campaign_id;
            $rAgg = $recipStatsByCamp[$cid] ?? null;
            $qFail = (int)($queueFailByCamp[$cid] ?? 0);

            // When a custom date window is active and no recipient rows fall in range for unselected global scan, skip empty rows cleanly
            if ($hasDateWindow && empty($campaignIds) && $rAgg === null && $qFail === 0) {
                continue;
            }

            if ($rAgg !== null) {
                $totalRecip = max((int)($rAgg['total_recips'] ?? 0), $hasDateWindow ? 0 : (int)($c->total_recipients ?? 0));
                $sent       = max((int)($rAgg['sent_cnt'] ?? 0), $hasDateWindow ? 0 : (int)($c->sent_count ?? 0));
                $delivered  = max((int)($rAgg['deliv_cnt'] ?? 0), $hasDateWindow ? 0 : (int)($c->delivered_count ?? 0));
                $bounced    = max((int)($rAgg['bounce_cnt'] ?? 0), $hasDateWindow ? 0 : (int)($c->bounced_count ?? 0));
                $complaints = max((int)($rAgg['comp_cnt'] ?? 0), $hasDateWindow ? 0 : (int)($c->complained_count ?? 0));
                $opened     = max((int)($rAgg['open_cnt'] ?? 0), $hasDateWindow ? 0 : (int)($c->opened_count ?? 0));
                $clicked    = max((int)($rAgg['click_cnt'] ?? 0), $hasDateWindow ? 0 : (int)($c->clicked_count ?? 0));
                $failed     = max((int)($rAgg['fail_cnt'] ?? 0), $qFail);
            } else {
                $totalRecip = (int)($c->total_recipients ?? 0);
                $sent       = (int)($c->sent_count ?? 0);
                $delivered  = (int)($c->delivered_count ?? 0);
                $bounced    = (int)($c->bounced_count ?? 0);
                $complaints = (int)($c->complained_count ?? 0);
                $opened     = (int)($c->opened_count ?? 0);
                $clicked    = (int)($c->clicked_count ?? 0);
                $failed     = $qFail;
            }
            $unsubscribed = (int)($c->unsubscribed_count ?? 0);

            $rateBase  = ($delivered > 0) ? $delivered : $sent;
            $openRate  = ($rateBase > 0) ? round(($opened / $rateBase) * 100, 2) : 0.0;
            $clickRate = ($rateBase > 0) ? round(($clicked / $rateBase) * 100, 2) : 0.0;
            $bouncePct = ($sent > 0) ? round(($bounced / $sent) * 100, 2) : 0.0;
            $delivPct  = ($sent > 0) ? min(100.0, round(($delivered / $sent) * 100, 2)) : 0.0;

            $rows[] = [
                'campaign_id'      => $cid,
                'campaign_name'    => (string)$c->name,
                'status'           => (string)$c->status,
                'total_recipients' => $totalRecip,
                'sent'             => $sent,
                'delivered'        => $delivered,
                'bounced'          => $bounced,
                'complaints'       => $complaints,
                'unsubscribed'     => $unsubscribed,
                'opened'           => $opened,
                'clicked'          => $clicked,
                'failed'           => $failed,
                'open_rate'        => $openRate,
                'click_rate'       => $clickRate,
                'bounce_rate'      => $bouncePct,
                'delivery_rate'    => $delivPct,
            ];

            $totals['campaigns_count']++;
            $totals['total_recipients'] += $totalRecip;
            $totals['sent']             += $sent;
            $totals['delivered']        += $delivered;
            $totals['bounced']          += $bounced;
            $totals['complaints']       += $complaints;
            $totals['unsubscribed']     += $unsubscribed;
            $totals['opened']           += $opened;
            $totals['clicked']          += $clicked;
            $totals['failed']           += $failed;
        }

        $totBase = ($totals['delivered'] > 0) ? $totals['delivered'] : $totals['sent'];
        $totals['open_rate']     = ($totBase > 0) ? round(($totals['opened'] / $totBase) * 100, 2) : 0.0;
        $totals['click_rate']    = ($totBase > 0) ? round(($totals['clicked'] / $totBase) * 100, 2) : 0.0;
        $totals['bounce_rate']   = ($totals['sent'] > 0) ? round(($totals['bounced'] / $totals['sent']) * 100, 2) : 0.0;
        $totals['delivery_rate'] = ($totals['sent'] > 0) ? min(100.0, round(($totals['delivered'] / $totals['sent']) * 100, 2)) : 0.0;

        // Build Campaign Performance Comparisons against portfolio averages
        $topOpen = -1.0;
        $topCampaignName = '—';
        foreach ($rows as &$r) {
            $dOpen  = round($r['open_rate'] - $totals['open_rate'], 2);
            $dClick = round($r['click_rate'] - $totals['click_rate'], 2);
            $dBounce = round($r['bounce_rate'] - $totals['bounce_rate'], 2);
            $r['delta_open_rate']  = $dOpen;
            $r['delta_click_rate'] = $dClick;
            $r['delta_bounce_rate'] = $dBounce;

            if ($r['bounce_rate'] > 2.0) {
                $r['performance_band'] = 'Needs Attention';
            } elseif ($dOpen > 5.0 || ($r['open_rate'] > $totals['open_rate'] && $dClick >= 0)) {
                $r['performance_band'] = 'Above Average';
            } elseif ($dOpen < -5.0) {
                $r['performance_band'] = 'Below Average';
            } else {
                $r['performance_band'] = 'On Benchmark';
            }

            if ($r['open_rate'] > $topOpen && $r['sent'] > 0) {
                $topOpen = $r['open_rate'];
                $topCampaignName = $r['campaign_name'];
            }
        }
        unset($r);

        return [
            'title'             => $title,
            'generated_at_utc'  => gmdate('Y-m-d H:i:s'),
            'date_from'         => $fromDate,
            'date_to'           => $toDate,
            'totals'            => $totals,
            'campaigns'         => $rows,
            'comparison'        => [
                'benchmark_open_rate'   => $totals['open_rate'],
                'benchmark_click_rate'  => $totals['click_rate'],
                'benchmark_bounce_rate' => $totals['bounce_rate'],
                'top_performer_name'    => $topCampaignName,
                'top_performer_open'    => max(0.0, $topOpen),
            ],
        ];
    }

    /**
     * Build sanitized aggregate CSV with formula-injection neutralization and zero PII.
     */
    public static function buildCsvContent(array $summary): string {
        $safeCell = static function (mixed $v): string {
            $s = (string)$v;
            if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($s)) {
                $s = "'" . $s;
            }
            return $s;
        };

        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['Campaign ID', 'Campaign Name', 'Status', 'Total Recipients', 'Sent', 'Delivered', 'Bounced', 'Complaints', 'Unsubscribed', 'Failed', 'Opens', 'Open Rate %', 'Clicks', 'Click Rate %', 'vs Avg Open Delta %', 'Performance Band']);
        foreach (($summary['campaigns'] ?? []) as $c) {
            fputcsv($fh, [
                $c['campaign_id'],
                $safeCell($c['campaign_name']),
                $c['status'],
                $c['total_recipients'],
                $c['sent'],
                $c['delivered'],
                $c['bounced'],
                $c['complaints'],
                $c['unsubscribed'],
                $c['failed'],
                $c['opened'],
                $c['open_rate'],
                $c['clicked'],
                $c['click_rate'],
                $c['delta_open_rate'] ?? 0,
                $c['performance_band'] ?? 'On Benchmark',
            ]);
        }
        $tot = $summary['totals'] ?? [];
        fputcsv($fh, [
            'TOTAL',
            $safeCell($summary['title'] ?? 'Portfolio Summary'),
            'AGGREGATE',
            $tot['total_recipients'] ?? 0,
            $tot['sent'] ?? 0,
            $tot['delivered'] ?? 0,
            $tot['bounced'] ?? 0,
            $tot['complaints'] ?? 0,
            $tot['unsubscribed'] ?? 0,
            $tot['failed'] ?? 0,
            $tot['opened'] ?? 0,
            $tot['open_rate'] ?? 0,
            $tot['clicked'] ?? 0,
            $tot['click_rate'] ?? 0,
            '0',
            'Benchmark',
        ]);
        rewind($fh);
        $csv = stream_get_contents($fh) ?: '';
        fclose($fh);
        return $csv;
    }

    /**
     * Build a dependency-free valid %PDF-1.4 binary summary & campaign comparison report.
     */
    public static function buildPdfBinary(array $summary): string {
        $pdfEsc = static function (string $txt): string {
            $ascii = preg_replace('/[^\x20-\x7E]/', '?', $txt) ?? '';
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
        };

        $lines = [];
        $lines[] = ['size' => 15, 'bold' => true,  'text' => (string)($summary['title'] ?? 'Campaign Performance Report')];
        $lines[] = ['size' => 9,  'bold' => false, 'text' => 'Generated UTC: ' . ($summary['generated_at_utc'] ?? gmdate('Y-m-d H:i:s')) . ' | Range: ' . (($summary['date_from'] ?: 'All') . ' to ' . ($summary['date_to'] ?: 'All'))];
        $lines[] = ['size' => 9,  'bold' => false, 'text' => 'Privacy Notice: Aggregate metrics only (recipient PII excluded).'];
        $lines[] = ['size' => 11, 'bold' => true,  'text' => '--- Portfolio Delivery Totals ---'];

        $t = $summary['totals'] ?? [];
        $lines[] = ['size' => 9, 'bold' => false, 'text' => sprintf(
            'Campaigns: %d | Recipients: %d | Sent: %d | Delivered: %d | Failed: %d',
            (int)($t['campaigns_count'] ?? 0),
            (int)($t['total_recipients'] ?? 0),
            (int)($t['sent'] ?? 0),
            (int)($t['delivered'] ?? 0),
            (int)($t['failed'] ?? 0)
        )];
        $lines[] = ['size' => 9, 'bold' => false, 'text' => sprintf(
            'Bounced: %d (%.2f%%) | Complaints: %d | Unsub: %d | Open Rate: %.2f%% | Click Rate: %.2f%%',
            (int)($t['bounced'] ?? 0),
            (float)($t['bounce_rate'] ?? 0),
            (int)($t['complaints'] ?? 0),
            (int)($t['unsubscribed'] ?? 0),
            (float)($t['open_rate'] ?? 0),
            (float)($t['click_rate'] ?? 0)
        )];
        $lines[] = ['size' => 11, 'bold' => true, 'text' => '--- Campaign Performance Comparison ---'];

        $campaigns = array_slice($summary['campaigns'] ?? [], 0, 28);
        if (empty($campaigns)) {
            $lines[] = ['size' => 9, 'bold' => false, 'text' => 'No matching campaigns in the selected range.'];
        } else {
            foreach ($campaigns as $c) {
                $cname = substr((string)$c['campaign_name'], 0, 32);
                $lines[] = ['size' => 8, 'bold' => false, 'text' => sprintf(
                    '#%d %-32s | S:%d D:%d B:%d C:%d U:%d F:%d | Open:%.1f%% (%+.1f%%) Click:%.1f%% [%s]',
                    (int)$c['campaign_id'],
                    $cname,
                    (int)$c['sent'],
                    (int)$c['delivered'],
                    (int)$c['bounced'],
                    (int)$c['complaints'],
                    (int)$c['unsubscribed'],
                    (int)$c['failed'],
                    (float)$c['open_rate'],
                    (float)($c['delta_open_rate'] ?? 0),
                    (float)$c['click_rate'],
                    (string)($c['performance_band'] ?? 'Benchmark')
                )];
            }
        }

        $stream = "BT\n";
        $y = 760;
        foreach ($lines as $ln) {
            $font = !empty($ln['bold']) ? '/F2' : '/F1';
            $sz = (int)$ln['size'];
            $stream .= sprintf("%s %d Tf 1 0 0 1 36 %d Tm (%s) Tj\n", $font, $sz, $y, $pdfEsc($ln['text']));
            $y -= ($sz + 7);
            if ($y < 42) {
                break;
            }
        }
        $stream .= "ET\n";

        $objects = [
            "<< /Type /Catalog /Pages 2 0 R >>",
            "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>",
            "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream",
            "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
            "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $idx => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($idx + 1) . " 0 obj\n{$body}\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";

        return $pdf;
    }

    /**
     * Check per-IP public share link rate limit consistently across both MySQL and SQLite.
     */
    private static function checkShareRateLimit(PDO $db, string $ipAddress, int $limit, int $windowSeconds): bool {
        $ip = substr(trim($ipAddress) !== '' ? trim($ipAddress) : '0.0.0.0', 0, 45);
        $bucket = 'v3_share_ip:' . $ip;
        $key = substr(hash('sha256', $bucket), 0, 64);

        // Prefer native rate_limits when running on MySQL
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'sqlite' && class_exists('Security') && self::tableExists($db, 'rate_limits')) {
            return Security::rateLimit($bucket, $limit, $windowSeconds);
        }

        // Cross-driver window check via rate_limits (if present) OR campaign_report_share_logs
        try {
            $sinceUtc = gmdate('Y-m-d H:i:s', time() - max(1, $windowSeconds));
            if (self::tableExists($db, 'rate_limits')) {
                $sel = $db->prepare("SELECT hit_count, expires_at FROM rate_limits WHERE bucket_key = :k LIMIT 1");
                $sel->execute([':k' => $key]);
                $row = $sel->fetch(PDO::FETCH_OBJ);
                $now = time();
                if (!$row || (strtotime((string)$row->expires_at . ' UTC') ?: strtotime((string)$row->expires_at)) <= $now) {
                    $exp = gmdate('Y-m-d H:i:s', $now + $windowSeconds);
                    $upSql = ($driver === 'sqlite')
                        ? "INSERT OR REPLACE INTO rate_limits (bucket_key, hit_count, window_start, expires_at) VALUES (:k, 1, :ws, :exp)"
                        : "INSERT INTO rate_limits (bucket_key, hit_count, window_start, expires_at) VALUES (:k, 1, :ws, :exp) ON DUPLICATE KEY UPDATE hit_count = 1, window_start = VALUES(window_start), expires_at = VALUES(expires_at)";
                    $up = $db->prepare($upSql);
                    $up->execute([':k' => $key, ':ws' => gmdate('Y-m-d H:i:s', $now), ':exp' => $exp]);
                    return true;
                }
                $cnt = (int)$row->hit_count + 1;
                $db->prepare("UPDATE rate_limits SET hit_count = :c WHERE bucket_key = :k")->execute([':c' => $cnt, ':k' => $key]);
                return $cnt <= $limit;
            }

            if (self::tableExists($db, 'campaign_report_share_logs')) {
                $cStmt = $db->prepare("SELECT COUNT(*) FROM campaign_report_share_logs WHERE ip_address = :ip AND accessed_at >= :since");
                $cStmt->execute([':ip' => $ip, ':since' => $sinceUtc]);
                return ((int)$cStmt->fetchColumn()) < $limit;
            }
        } catch (Throwable $e) {}
        return true;
    }

    private static function logShareAccess(PDO $db, ?int $shareId, string $outcome, string $ip, string $ua, ?string $nowOverrideUtc): void {
        try {
            if (!self::tableExists($db, 'campaign_report_share_logs')) {
                return;
            }
            $at = $nowOverrideUtc ?: gmdate('Y-m-d H:i:s');
            $db->prepare("INSERT INTO campaign_report_share_logs (share_id, outcome, ip_address, user_agent, accessed_at)
                          VALUES (:sid, :out, :ip, :ua, :at)")
               ->execute([
                   ':sid' => $shareId,
                   ':out' => substr($outcome, 0, 32),
                   ':ip'  => substr($ip, 0, 45),
                   ':ua'  => substr($ua, 0, 255),
                   ':at'  => $at,
               ]);
        } catch (Throwable $e) {}
    }

    private static function fetchAggregateRecipientStats(PDO $db, array $campaignIds, ?string $fromDate, ?string $toDate): array {
        if (empty($campaignIds)) {
            return [];
        }
        $dateSql = '';
        $dateParams = [];
        if ($fromDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $dateSql .= " AND COALESCE(sent_at, '1970-01-01') >= :df";
            $dateParams[':df'] = $fromDate . ' 00:00:00';
        }
        if ($toDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            $dateSql .= " AND COALESCE(sent_at, '2099-12-31') <= :dt";
            $dateParams[':dt'] = $toDate . ' 23:59:59';
        }

        $out = [];
        foreach (array_chunk($campaignIds, 200) as $chunk) {
            $ph = [];
            $params = $dateParams;
            foreach ($chunk as $i => $cid) {
                $k = ":c{$i}";
                $ph[] = $k;
                $params[$k] = $cid;
            }
            $sql = "SELECT campaign_id,
                           COUNT(*) AS total_recips,
                           SUM(CASE WHEN status IN ('sent', 'delivered', 'bounced', 'complained') THEN 1 ELSE 0 END) AS sent_cnt,
                           SUM(CASE WHEN status = 'delivered' OR delivered_at IS NOT NULL THEN 1 ELSE 0 END) AS deliv_cnt,
                           SUM(CASE WHEN status = 'bounced' OR bounce_type = 'hard' THEN 1 ELSE 0 END) AS bounce_cnt,
                           SUM(CASE WHEN status = 'complained' THEN 1 ELSE 0 END) AS comp_cnt,
                           SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS fail_cnt,
                           SUM(CASE WHEN open_count > 0 OR opened_at IS NOT NULL THEN 1 ELSE 0 END) AS open_cnt,
                           SUM(CASE WHEN click_count > 0 OR clicked_at IS NOT NULL THEN 1 ELSE 0 END) AS click_cnt
                    FROM campaign_recipients
                    WHERE campaign_id IN (" . implode(',', $ph) . "){$dateSql}
                    GROUP BY campaign_id";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(int)$r['campaign_id']] = $r;
            }
        }
        return $out;
    }

    private static function fetchAggregateFailedQueueStats(PDO $db, array $campaignIds, ?string $fromDate, ?string $toDate): array {
        if (empty($campaignIds)) {
            return [];
        }
        $dateSql = '';
        $dateParams = [];
        if ($fromDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $dateSql .= " AND scheduled_at >= :df";
            $dateParams[':df'] = $fromDate . ' 00:00:00';
        }
        if ($toDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            $dateSql .= " AND scheduled_at <= :dt";
            $dateParams[':dt'] = $toDate . ' 23:59:59';
        }

        $out = [];
        foreach (array_chunk($campaignIds, 200) as $chunk) {
            $ph = [];
            $params = $dateParams;
            foreach ($chunk as $i => $cid) {
                $k = ":q{$i}";
                $ph[] = $k;
                $params[$k] = $cid;
            }
            $sql = "SELECT campaign_id, COUNT(*) AS fail_cnt
                    FROM campaign_email_queue
                    WHERE campaign_id IN (" . implode(',', $ph) . ") AND status = 'failed'{$dateSql}
                    GROUP BY campaign_id";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(int)$r['campaign_id']] = (int)$r['fail_cnt'];
            }
        }
        return $out;
    }

    private static function normalizeCampaignIds(mixed $raw): array {
        if (is_string($raw)) {
            $raw = array_filter(explode(',', $raw));
        }
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $v) {
            $iv = (int)$v;
            if ($iv > 0) {
                $ids[$iv] = $iv;
            }
        }
        return array_values($ids);
    }

    private static function resolveDateRange(string $mode, ?string $customFrom, ?string $customTo, ?int $nowTs = null): array {
        $now = $nowTs ?: time();
        return match ($mode) {
            'custom' => [
                ($customFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFrom)) ? $customFrom : gmdate('Y-m-d', $now - 604800),
                ($customTo && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customTo)) ? $customTo : gmdate('Y-m-d', $now),
            ],
            'last_24h' => [gmdate('Y-m-d', $now - 86400), gmdate('Y-m-d', $now)],
            'last_30_days' => [gmdate('Y-m-d', $now - 2592000), gmdate('Y-m-d', $now)],
            'previous_month' => [
                gmdate('Y-m-01', strtotime('first day of last month', $now)),
                gmdate('Y-m-t', strtotime('last day of last month', $now)),
            ],
            default => [gmdate('Y-m-d', $now - 604800), gmdate('Y-m-d', $now)],
        };
    }

    private static function buildSchedulePeriodKey(int $scheduleId, string $frequency, int $nowTs): string {
        $tag = match ($frequency) {
            'daily'   => gmdate('Y-m-d', $nowTs),
            'monthly' => gmdate('Y-m', $nowTs),
            default   => gmdate('o', $nowTs) . '-W' . gmdate('W', $nowTs),
        };
        return "sched_{$scheduleId}_{$frequency}_{$tag}";
    }

    private static function computeNextRunAt(string $frequency, int $fromTs): string {
        $nextTs = match ($frequency) {
            'daily'   => strtotime('+1 day', $fromTs),
            'monthly' => strtotime('+1 month', $fromTs),
            default   => strtotime('+7 days', $fromTs),
        };
        return gmdate('Y-m-d H:i:s', $nextTs ?: ($fromTs + 86400));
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
