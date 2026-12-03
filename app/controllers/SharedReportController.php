<?php
/**
 * Raptor CRM - Public Read-Only Shareable Report Controller (Phase 3 Item 8)
 *
 * Intentionally does NOT require session authentication (`requireAuth`), enabling external
 * stakeholders with a valid cryptographically random token to view aggregate campaign metrics.
 * Enforces feature flag (`analytics_v3_actions_enabled`), per-IP rate limiting, SHA-256 hash lookup,
 * expiration, revocation, non-enumerable 404/429 responses, and zero recipient PII exposure.
 */

class SharedReportController {

    private function guardFeatureEnabled(): void {
        if (!class_exists('CampaignAnalyticsV3Service') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAnalyticsV3Service.php')) {
            require_once APPROOT . '/services/CampaignAnalyticsV3Service.php';
        }
        if (!class_exists('CampaignAnalyticsV3Service') || !CampaignAnalyticsV3Service::isV3Enabled()) {
            http_response_code(404);
            echo 'Shared report feature is disabled.';
            exit();
        }
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
    }

    private function sendSecurityHeaders(): void {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
    }

    private function clientIp(): string {
        return class_exists('Security') ? Security::clientIp() : substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    }

    public function index(): void {
        $this->view();
    }

    public function view(): void {
        $this->guardFeatureEnabled();
        $this->sendSecurityHeaders();

        $token = (string)($_GET['token'] ?? '');
        $res = CampaignReportService::resolveShareToken(
            $token,
            'viewed',
            $this->clientIp(),
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)
        );

        if (empty($res['success'])) {
            http_response_code((int)($res['http_status'] ?? 404));
            $errorMsg = (string)($res['error'] ?? 'This report link is invalid, expired, or has been revoked.');
            require APPROOT . '/views/shared_report/view.php';
            return;
        }

        $report = $res;
        $rawToken = strtolower(trim($token));
        require APPROOT . '/views/shared_report/view.php';
    }

    public function download(): void {
        $this->guardFeatureEnabled();
        $this->sendSecurityHeaders();

        $token = (string)($_GET['token'] ?? '');
        $fmt = strtolower(trim((string)($_GET['format'] ?? 'csv')));
        if (!in_array($fmt, ['csv', 'pdf'], true)) {
            $fmt = 'csv';
        }
        $outcome = ($fmt === 'pdf') ? 'downloaded_pdf' : 'downloaded_csv';

        $res = CampaignReportService::resolveShareToken(
            $token,
            $outcome,
            $this->clientIp(),
            substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)
        );

        if (empty($res['success'])) {
            http_response_code((int)($res['http_status'] ?? 404));
            echo htmlspecialchars((string)($res['error'] ?? 'This report link is invalid, expired, or has been revoked.'), ENT_QUOTES, 'UTF-8');
            exit();
        }

        $safeBase = 'campaign_report_' . (int)$res['run_id'] . '_' . date('Ymd_His');
        if ($fmt === 'pdf') {
            $pdf = CampaignReportService::buildPdfBinary($res['summary']);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $safeBase . '.pdf"');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
            exit();
        }

        $csv = (string)($res['csv'] ?? '');
        if ($csv === '') {
            $csv = CampaignReportService::buildCsvContent($res['summary']);
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safeBase . '.csv"');
        echo $csv;
        exit();
    }
}
