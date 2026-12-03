<?php
/**
 * Raptor CRM - Campaign Analytics V3 Actions Service (Phase 3)
 *
 * Strictly governed by `analytics_v3_actions_enabled` (default OFF).
 * Every mutating action operates ONLY on the explicitly targeted campaign ID
 * and writes a structured `campaign_audit_log` record.
 */

class CampaignAnalyticsV3Service {

    /**
     * Check whether Analytics V3 Actions are enabled in `settings` (default OFF).
     */
    public static function isV3Enabled(?PDO $pdo = null): bool {
        try {
            $db = $pdo ?: Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = 'analytics_v3_actions_enabled' LIMIT 1");
            $stmt->execute();
            $val = strtolower(trim((string)$stmt->fetchColumn()));
            return in_array($val, ['1', 'true', 'yes', 'on'], true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Load paginated audit logs cleanly through CampaignAudit.
     */
    public static function getAuditLogPage(array $filters = [], int $page = 1, int $perPage = 50, ?PDO $pdo = null): array {
        if (!class_exists('CampaignAudit')) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $perPage, 'total_pages' => 1];
        }
        return CampaignAudit::getAuditLogs($filters, $page, $perPage, $pdo);
    }
}
