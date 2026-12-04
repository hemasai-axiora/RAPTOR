<?php
/**
 * Raptor CRM - Campaign Compliance Audit Logger
 *
 * Logs campaign & governance actions to both legacy `campaign_audit_logs`
 * and V3 `campaign_audit_log` (when present) for full compliance traceability.
 */

class CampaignAudit extends Model {

    public const ACTION_MAP = [
        'campaign.launched'          => 'started',
        'campaign.started'           => 'started',
        'campaign.paused'            => 'paused',
        'campaign.auto_paused'       => 'paused',
        'campaign.resumed'           => 'resumed',
        'campaign.cancelled'         => 'cancelled',
        'campaign.edited'            => 'edited',
        'campaign.retried'           => 'retried',
        'campaign.resent'            => 'resent',
        'campaign.list_saved'        => 'list_saved',
        'campaign.duplicated'        => 'duplicated',
        'suppression.manual_added'   => 'suppression_added',
        'suppression.added'          => 'suppression_added',
        'setting.changed'            => 'setting_changed',
        'setting_changed'            => 'setting_changed',
    ];

    /**
     * Backward-compatible static logger used across the codebase.
     * Supports nullable $entityId and mirrors structured events into `campaign_audit_log` when present.
     */
    public static function log(?int $userId, string $action, string $entityType, ?int $entityId, array $details = []): void {
        try {
            $db = Database::getInstance()->getConnection();
            $ip = $_SERVER['REMOTE_ADDR'] ?? (php_sapi_name() === 'cli' ? '127.0.0.1' : null);
            $encoded = json_encode($details, JSON_UNESCAPED_UNICODE);

            if ($entityId !== null) {
                try {
                    $stmt = $db->prepare('INSERT INTO campaign_audit_logs (user_id, action, entity_type, entity_id, details_json, ip_address)
                                          VALUES (:uid, :act, :etype, :eid, :details, :ip)');
                    $stmt->execute([
                        ':uid'     => $userId,
                        ':act'     => $action,
                        ':etype'   => $entityType,
                        ':eid'     => $entityId,
                        ':details' => $encoded,
                        ':ip'      => $ip
                    ]);
                } catch (Throwable $legacyErr) {
                    // Legacy audit table may be absent in minimal unit tests
                }
            }

            $normalized = self::ACTION_MAP[$action] ?? $action;
            $campaignId = ($entityType === 'campaign' && $entityId !== null)
                ? (int)$entityId
                : (isset($details['campaign_id']) ? (int)$details['campaign_id'] : null);
            $affectedCount = (int)($details['affected_count'] ?? 0);

            self::writeV3Log($db, $userId, $normalized, $campaignId, $entityType, $entityId, $affectedCount, $encoded, $ip);
        } catch (Throwable $t) {
            error_log('CampaignAudit log failed: ' . $t->getMessage());
        }
    }

    /**
     * Explicit V3 Audit Action Recorder (who, when, campaign_id, action, affected_count, details).
     */
    public static function recordAction(
        ?int $userId,
        string $action,
        ?int $campaignId,
        string $entityType = 'campaign',
        ?int $entityId = null,
        int $affectedCount = 0,
        array $details = []
    ): bool {
        try {
            $db = Database::getInstance()->getConnection();
            $ip = $_SERVER['REMOTE_ADDR'] ?? (php_sapi_name() === 'cli' ? '127.0.0.1' : null);
            $details['affected_count'] = $affectedCount;
            $encoded = json_encode($details, JSON_UNESCAPED_UNICODE);
            $normalized = self::ACTION_MAP[$action] ?? $action;

            return self::writeV3Log($db, $userId, $normalized, $campaignId, $entityType, $entityId ?? $campaignId, $affectedCount, $encoded, $ip);
        } catch (Throwable $t) {
            error_log('CampaignAudit recordAction failed: ' . $t->getMessage());
            return false;
        }
    }

    private static function writeV3Log(
        PDO $db,
        ?int $userId,
        string $action,
        ?int $campaignId,
        string $entityType,
        ?int $entityId,
        int $affectedCount,
        ?string $detailsJson,
        ?string $ip
    ): bool {
        try {
            $stmt = $db->prepare('INSERT INTO campaign_audit_log (campaign_id, user_id, action, entity_type, entity_id, affected_count, details_json, ip_address)
                                  VALUES (:cid, :uid, :act, :etype, :eid, :cnt, :details, :ip)');
            return $stmt->execute([
                ':cid'     => $campaignId,
                ':uid'     => $userId,
                ':act'     => substr($action, 0, 64),
                ':etype'   => substr($entityType, 0, 50),
                ':eid'     => $entityId,
                ':cnt'     => max(0, $affectedCount),
                ':details' => $detailsJson,
                ':ip'      => $ip
            ]);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Read-only paginated query for `campaign_audit_log` with filters by campaign, user, action, and date range.
     */
    public static function getAuditLogs(array $filters = [], int $page = 1, int $perPage = 50, ?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $page = max(1, $page);
        $perPage = max(10, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];

        if (!empty($filters['campaign_id'])) {
            $where[] = 'a.campaign_id = :cid';
            $params[':cid'] = (int)$filters['campaign_id'];
        }
        if (!empty($filters['user_id'])) {
            $where[] = 'a.user_id = :uid';
            $params[':uid'] = (int)$filters['user_id'];
        }
        if (!empty($filters['action'])) {
            $where[] = 'a.action = :act';
            $params[':act'] = trim((string)$filters['action']);
        }
        if (!empty($filters['from_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['from_date'])) {
            $where[] = 'a.created_at >= :fdate';
            $params[':fdate'] = $filters['from_date'] . ' 00:00:00';
        }
        if (!empty($filters['to_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$filters['to_date'])) {
            $where[] = 'a.created_at <= :tdate';
            $params[':tdate'] = $filters['to_date'] . ' 23:59:59';
        }

        $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';

        try {
            $cntStmt = $db->prepare("SELECT COUNT(*) FROM campaign_audit_log a {$whereSql}");
            $cntStmt->execute($params);
            $total = (int)$cntStmt->fetchColumn();
            $totalPages = max(1, (int)ceil($total / $perPage));

            $sql = "SELECT a.*, u.name AS user_name, u.email AS user_email, c.name AS campaign_name
                    FROM campaign_audit_log a
                    LEFT JOIN users u ON a.user_id = u.user_id
                    LEFT JOIN campaigns_broadcast c ON a.campaign_id = c.campaign_id
                    {$whereSql}
                    ORDER BY a.audit_id DESC
                    LIMIT {$perPage} OFFSET {$offset}";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            return [
                'rows'        => $rows,
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => $totalPages,
            ];
        } catch (Throwable $e) {
            error_log('[CampaignAudit::getAuditLogs] ' . $e->getMessage());
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1, 'error' => 'Audit log table unavailable'];
        }
    }

    /**
     * Load distinct dropdown filter choices for Audit Log view.
     */
    public static function getFilterOptions(?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $users = [];
        $actions = [];
        try {
            $users = $db->query("SELECT DISTINCT u.user_id, u.name FROM campaign_audit_log a JOIN users u ON a.user_id = u.user_id ORDER BY u.name ASC LIMIT 100")
                        ->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}
        try {
            $actions = $db->query("SELECT DISTINCT action FROM campaign_audit_log ORDER BY action ASC LIMIT 50")
                          ->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Throwable $e) {}

        return ['users' => $users, 'actions' => $actions];
    }
}
