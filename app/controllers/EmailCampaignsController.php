<?php
/**
 * Raptor CRM - Email Campaigns Controller
 * 
 * Orchestrates Contacts, Lists, Segments, Import Validation,
 * Reusable Templates, Campaign Builder, Pre-Send Deliverability Quality Gate,
 * Internal Payroll Employee Synchronization, and Global Suppression.
 */

require_once APPROOT . '/services/PreflightEngine.php';
require_once APPROOT . '/services/PreSendChecklistService.php';

class EmailCampaignsController extends Controller {

    private CampaignContact $contactModel;
    private CampaignList $listModel;
    private CampaignTag $tagModel;
    private CampaignSegment $segmentModel;
    private CampaignSuppression $suppressionModel;
    private CampaignTemplate $templateModel;
    private CampaignBroadcast $campaignModel;
    private CampaignDomain $domainModel;

    public function __construct() {
        $this->requireAuth();

        // RBAC check: admin, ceo, manager, hr, or users with email_campaigns permission
        $role = $_SESSION['user_role'] ?? '';
        $allowedRoles = ['admin', 'ceo', 'manager', 'hr'];
        if ($role === 'hr_only' || !in_array($role, $allowedRoles, true)) {
            if ($role === 'hr_only' || (class_exists('Policy') && !Policy::can('email_campaigns', 'view'))) {
                http_response_code(403);
                if (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
                    header('Content-Type: application/json');
                    echo json_encode(['error' => 'Forbidden: HR-only role has no access to Marketing Workspace', 'code' => 403]);
                    exit();
                }
                $_SESSION['flash_error'] = 'Access denied. You do not have permission to access Email Campaigns.';
                $this->redirect('index.php?route=home');
                exit();
            }
        }

        $this->contactModel = new CampaignContact();
        $this->listModel = new CampaignList();
        $this->tagModel = new CampaignTag();
        $this->segmentModel = new CampaignSegment();
        $this->suppressionModel = new CampaignSuppression();
        $this->templateModel = new CampaignTemplate();
        $this->campaignModel = new CampaignBroadcast();
        $this->domainModel = new CampaignDomain();

        // Ensure default prebuilt templates exist
        try {
            $this->templateModel->ensurePrebuiltTemplates();
        } catch (Throwable $e) {}
    }

    /**
     * Default index: redirects to campaigns dashboard
     */
    public function index() {
        $this->campaigns();
    }

    // =========================================================================
    // ANALYTICS & DELIVERABILITY REPORTING (PHASE 5)
    // =========================================================================

    public function analytics() {
        $campaignId = !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null;
        $campaigns = $this->campaignModel->getAllCampaigns([], 100, 0);

        $metrics = CampaignAnalyticsService::getSummaryMetrics($campaignId);
        $domainBreakdown = CampaignAnalyticsService::getDomainBreakdown($campaignId);
        $corporateBreakdown = CampaignAnalyticsService::getCorporateDomainBreakdown($campaignId, 50);
        $topLinks = CampaignAnalyticsService::getTopClickedLinks($campaignId, 10);
        $sesEvents = CampaignAnalyticsService::getSesEventBreakdown($campaignId, 168);
        $domainStats = CampaignAnalyticsService::getDomainSendingStats(168);
        $postmasterMetrics = CampaignAnalyticsService::getPostmasterMetrics(14);
        $queueHealth = CampaignAnalyticsService::getQueueHealthSummary();
        $sesQuota = null;
        if (class_exists('EmailRouterService')) {
            try {
                $sesQuota = EmailRouterService::getSesQuotaStatus();
            } catch (Throwable $e) {
                error_log('[EmailCampaignsController::analytics] SES quota check failed: ' . $e->getMessage());
                $sesQuota = ['quota_available' => false, 'error' => $e->getMessage()];
            }
        }

        $selectedCampaign = null;
        if ($campaignId > 0) {
            $selectedCampaign = $this->campaignModel->getById($campaignId);
        }

        if (!class_exists('CampaignAnalyticsV2Service') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAnalyticsV2Service.php')) {
            require_once APPROOT . '/services/CampaignAnalyticsV2Service.php';
        }
        $v2Enabled = class_exists('CampaignAnalyticsV2Service') && CampaignAnalyticsV2Service::isV2Enabled();
        $v2Data = null;
        $v2Filters = [
            'from_date' => trim((string)($_GET['from_date'] ?? '')),
            'to_date' => trim((string)($_GET['to_date'] ?? '')),
            'recip_filter' => trim((string)($_GET['recip_filter'] ?? 'all')),
            'recip_page' => max(1, (int)($_GET['recip_page'] ?? 1)),
        ];
        if ($v2Enabled) {
            $v2Data = CampaignAnalyticsV2Service::getV2DashboardData($campaignId, $selectedCampaign, $metrics, $v2Filters);
        }

        $v3Enabled = false;
        $v3AlertCounts = ['critical' => 0, 'warning' => 0, 'informational' => 0, 'unread' => 0, 'active_total' => 0, 'total' => 0];
        if (!class_exists('CampaignAnalyticsV3Service') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAnalyticsV3Service.php')) {
            require_once APPROOT . '/services/CampaignAnalyticsV3Service.php';
        }
        if (class_exists('CampaignAnalyticsV3Service')) {
            $v3Enabled = CampaignAnalyticsV3Service::isV3Enabled();
        }
        if ($v3Enabled) {
            if (!class_exists('CampaignAlertService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAlertService.php')) {
                require_once APPROOT . '/services/CampaignAlertService.php';
            }
            if (class_exists('CampaignAlertService')) {
                $v3AlertCounts = CampaignAlertService::getAlertSummaryCounts($campaignId);
            }
        }

        $data = [
            'title' => 'Campaign Analytics & Deliverability Health | Raptor CRM',
            'active_tab' => 'email_campaigns_analytics',
            'campaigns' => $campaigns,
            'campaign_id' => $campaignId,
            'selected_campaign' => $selectedCampaign,
            'metrics' => $metrics,
            'domain_breakdown' => $domainBreakdown,
            'corporate_breakdown' => $corporateBreakdown,
            'top_links' => $topLinks,
            'ses_events' => $sesEvents,
            'domain_stats' => $domainStats,
            'postmaster_metrics' => $postmasterMetrics,
            'queue_health' => $queueHealth,
            'ses_quota' => $sesQuota,
            'analytics_v2_enabled' => $v2Enabled,
            'analytics_v3_enabled' => $v3Enabled,
            'v3_alert_counts' => $v3AlertCounts,
            'v2_data' => $v2Data,
            'v2_filters' => $v2Filters
        ];

        $this->viewWithLayout('email_campaigns/analytics/index', 'main', $data);
    }

    /**
     * Read-only Audit Log Page (gated behind `analytics_v3_actions_enabled` flag + RBAC view permission).
     */
    public function auditLog() {
        if (!class_exists('CampaignAnalyticsV3Service') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAnalyticsV3Service.php')) {
            require_once APPROOT . '/services/CampaignAnalyticsV3Service.php';
        }
        if (!class_exists('CampaignAnalyticsV3Service') || !CampaignAnalyticsV3Service::isV3Enabled()) {
            http_response_code(404);
            echo 'Audit log feature is disabled.';
            exit();
        }

        $this->requirePermission('email_campaigns', 'view');

        $filters = [
            'campaign_id' => !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null,
            'user_id'     => !empty($_GET['user_id']) ? (int)$_GET['user_id'] : null,
            'action'      => trim((string)($_GET['action'] ?? '')),
            'from_date'   => trim((string)($_GET['from_date'] ?? '')),
            'to_date'     => trim((string)($_GET['to_date'] ?? '')),
        ];
        $page = max(1, (int)($_GET['page'] ?? 1));

        $logsData = CampaignAnalyticsV3Service::getAuditLogPage($filters, $page, 50);
        $options = class_exists('CampaignAudit') ? CampaignAudit::getFilterOptions() : ['users' => [], 'actions' => []];
        $campaigns = $this->campaignModel->getAllCampaigns([], 100, 0);

        $data = [
            'title'       => 'Campaign Audit Log | Raptor CRM',
            'active_tab'  => 'email_campaigns_analytics',
            'logs_data'   => $logsData,
            'filters'     => $filters,
            'campaigns'   => $campaigns,
            'users'       => $options['users'] ?? [],
            'actions'     => $options['actions'] ?? [],
        ];

        $this->viewWithLayout('email_campaigns/analytics/audit_log', 'main', $data);
    }

    /**
     * Guard helper: returns 404 immediately when `analytics_v3_actions_enabled` is OFF.
     */
    private function requireV3ActionsFlagOr404(): void {
        if (!class_exists('CampaignAnalyticsV3Service') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAnalyticsV3Service.php')) {
            require_once APPROOT . '/services/CampaignAnalyticsV3Service.php';
        }
        if (!class_exists('CampaignAnalyticsV3Service') || !CampaignAnalyticsV3Service::isV3Enabled()) {
            http_response_code(404);
            echo 'Analytics V3 actions are disabled.';
            exit();
        }
    }

    /**
     * AJAX preview returning exact affected queued/unsent counts before Pause/Resume/Cancel confirmation.
     */
    public function analyticsActionPreview() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        header('Content-Type: application/json');
        $campaignId = (int)($_GET['campaign_id'] ?? 0);
        echo json_encode(CampaignAnalyticsV3Service::getCampaignActionImpact($campaignId));
        exit();
    }

    /**
     * V3 Action: Pause selected campaign only (`queued`/`sending` -> `paused`).
     */
    public function analyticsPauseCampaign() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? 'Paused from Analytics dashboard'));
        $res = CampaignAnalyticsV3Service::pauseSelectedCampaign($campaignId, (int)($_SESSION['user_id'] ?? 0), $reason);
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Unable to pause campaign.');
        $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
    }

    /**
     * V3 Action: Resume selected paused campaign only (`paused` -> `queued`).
     */
    public function analyticsResumeCampaign() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $res = CampaignAnalyticsV3Service::resumeSelectedCampaign($campaignId, (int)($_SESSION['user_id'] ?? 0));
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Unable to resume campaign.');
        $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
    }

    /**
     * V3 Action: Cancel selected campaign only (typed confirmation required, zero row deletions).
     */
    public function analyticsCancelCampaign() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $typedConfirm = (string)($_POST['typed_confirm'] ?? '');
        $res = CampaignAnalyticsV3Service::cancelSelectedCampaign($campaignId, (int)($_SESSION['user_id'] ?? 0), $typedConfirm);
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Unable to cancel campaign.');
        $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
    }

    /**
     * AJAX preview returning failure reasons grouped by reason and exact eligible/skipped counts before retry.
     */
    public function analyticsRetryPreview() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        header('Content-Type: application/json');
        $campaignId = (int)($_GET['campaign_id'] ?? 0);
        $includeAlreadyRetried = !empty($_GET['include_already_retried']) && $_GET['include_already_retried'] !== '0';
        echo json_encode(CampaignAnalyticsV3Service::getRetryFailedPreview($campaignId, $includeAlreadyRetried));
        exit();
    }

    /**
     * V3 Action: Retry failed recipients of the selected campaign via the normal paced queue.
     */
    public function analyticsRetryFailed() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $includeAlreadyRetried = !empty($_POST['include_already_retried']);
        $confirmRepeatRetry = (strtoupper(trim((string)($_POST['confirm_repeat_retry'] ?? ''))) === 'YES');

        $res = CampaignAnalyticsV3Service::retryFailedRecipients(
            $campaignId,
            (int)($_SESSION['user_id'] ?? 0),
            $includeAlreadyRetried,
            $confirmRepeatRetry
        );
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Unable to retry failed emails.');
        $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
    }

    /**
     * AJAX preview returning delivered/opened/non-opener counts, exclusions breakdown, and selectable eligible list.
     */
    public function analyticsResendNonOpenersPreview() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        header('Content-Type: application/json');
        $campaignId = (int)($_GET['campaign_id'] ?? 0);
        echo json_encode(CampaignAnalyticsV3Service::getResendNonOpenersPreview($campaignId));
        exit();
    }

    /**
     * V3 Action: Create a new Draft campaign targeting admin-selected non-openers (no inline sending).
     */
    public function analyticsResendNonOpeners() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        if (empty($_POST['confirm_resend']) || (string)$_POST['confirm_resend'] !== '1') {
            $_SESSION['flash_error'] = 'Resend confirmation is required before creating a draft campaign.';
            $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
            return;
        }

        $newSubject = (string)($_POST['new_subject'] ?? '');
        $newName = isset($_POST['new_campaign_name']) ? (string)$_POST['new_campaign_name'] : null;
        $rawSelected = $_POST['selected_recipient_ids'] ?? [];
        if (is_string($rawSelected)) {
            $rawSelected = array_filter(explode(',', $rawSelected));
        }

        $res = CampaignAnalyticsV3Service::createNonOpenerResendDraft(
            $campaignId,
            $newSubject,
            is_array($rawSelected) ? $rawSelected : [],
            $newName,
            (int)($_SESSION['user_id'] ?? 0)
        );
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Unable to create non-opener resend draft.');
        $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
    }

    /**
     * AJAX preview returning campaign openers/clickers/both counts, bot filtering, exclusions, and compatible lists.
     */
    public function analyticsSaveListPreview() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        header('Content-Type: application/json');
        $campaignId = (int)($_GET['campaign_id'] ?? 0);
        $segment = strtolower(trim((string)($_GET['segment'] ?? 'both')));
        $excludeBots = !isset($_GET['exclude_bots']) || !in_array(strtolower((string)$_GET['exclude_bots']), ['0', 'false', 'no', 'off'], true);
        $existingListId = !empty($_GET['existing_list_id']) ? (int)$_GET['existing_list_id'] : null;
        echo json_encode(CampaignAnalyticsV3Service::getEngagedListPreview($campaignId, $segment, $excludeBots, $existingListId));
        exit();
    }

    /**
     * V3 Action: Save selected openers/clickers to a new or category-compatible existing contact list.
     */
    public function analyticsSaveEngagedList() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $segment = strtolower(trim((string)($_POST['segment'] ?? 'both')));
        $excludeBots = !empty($_POST['exclude_bots']);
        $targetMode = strtolower(trim((string)($_POST['target_mode'] ?? 'new')));
        $rawSelected = $_POST['selected_contact_ids'] ?? [];
        if (is_string($rawSelected)) {
            $rawSelected = array_filter(explode(',', $rawSelected));
        }

        $res = CampaignAnalyticsV3Service::saveEngagedContactsToList(
            $campaignId,
            $segment,
            is_array($rawSelected) ? $rawSelected : [],
            [
                'target_mode'          => $targetMode,
                'new_list_name'        => (string)($_POST['new_list_name'] ?? ''),
                'new_list_description' => (string)($_POST['new_list_description'] ?? ''),
                'existing_list_id'     => (int)($_POST['existing_list_id'] ?? 0),
            ],
            $excludeBots,
            (int)($_SESSION['user_id'] ?? 0)
        );
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Unable to save engaged contacts to list.');
        $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
    }

    /**
     * AJAX preview returning campaign settings that will be cloned into a fresh Draft.
     */
    public function analyticsDuplicatePreview() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        header('Content-Type: application/json');
        $campaignId = (int)($_GET['campaign_id'] ?? 0);
        echo json_encode(CampaignAnalyticsV3Service::getDuplicateCampaignPreview($campaignId));
        exit();
    }

    /**
     * V3 Action: Duplicate campaign (`draft`, `queued`, `sending`, `paused`, `scheduled`, `completed`, `failed`, `cancelled`)
     * into a brand-new Draft with zero stats/recipients copied, then redirect to campaignEdit for review.
     */
    public function analyticsDuplicateCampaign() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $newName = isset($_POST['new_name']) ? (string)$_POST['new_name'] : null;
        $returnTo = trim((string)($_POST['return_to'] ?? 'analytics'));

        $res = CampaignAnalyticsV3Service::duplicateSelectedCampaign(
            $campaignId,
            $newName,
            (int)($_SESSION['user_id'] ?? 0)
        );
        if (!empty($res['success']) && !empty($res['new_campaign_id'])) {
            $_SESSION['flash_success'] = (string)$res['message'];
            $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . (int)$res['new_campaign_id']);
            return;
        }

        $_SESSION['flash_error'] = (string)($res['error'] ?? 'Unable to duplicate campaign.');
        if ($returnTo === 'campaigns') {
            $this->redirect('index.php?route=email_campaigns/campaigns');
        } else {
            $this->redirect('index.php?route=email_campaigns/analytics' . ($campaignId > 0 ? '&campaign_id=' . $campaignId : ''));
        }
    }

    /**
     * Item 7: Flag-gated Campaign Alerts Center, history filter, and threshold settings page.
     */
    public function analyticsAlerts() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'view');
        if (!class_exists('CampaignAlertService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAlertService.php')) {
            require_once APPROOT . '/services/CampaignAlertService.php';
        }

        $filters = [
            'campaign_id' => !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null,
            'severity'    => trim((string)($_GET['severity'] ?? '')),
            'status'      => trim((string)($_GET['status'] ?? '')),
            'alert_type'  => trim((string)($_GET['alert_type'] ?? '')),
        ];
        $page = max(1, (int)($_GET['page'] ?? 1));

        $alertsData = CampaignAlertService::getAlerts($filters, $page, 30);
        $counts = CampaignAlertService::getAlertSummaryCounts($filters['campaign_id']);
        $settings = CampaignAlertService::getSettings();
        $campaigns = $this->campaignModel->getAllCampaigns([], 100, 0);

        $this->viewWithLayout('email_campaigns/analytics/alerts_v3', 'main', [
            'title'          => 'Campaign Alerts Center | Raptor CRM',
            'active_tab'     => 'email_campaigns_analytics',
            'alerts_data'    => $alertsData,
            'counts'         => $counts,
            'alert_settings' => $settings,
            'filters'        => $filters,
            'campaigns'      => $campaigns,
        ]);
    }

    /**
     * Item 7: Trigger a lightweight, deduplicated alert evaluation across recent/selected campaigns.
     */
    public function analyticsRunAlertCheck() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignAlertService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAlertService.php')) {
            require_once APPROOT . '/services/CampaignAlertService.php';
        }

        $campaignId = !empty($_POST['campaign_id']) ? (int)$_POST['campaign_id'] : null;
        $stats = CampaignAlertService::evaluateAllAlerts($campaignId ?: null);
        if (!empty($stats['success'])) {
            $_SESSION['flash_success'] = sprintf(
                'Alert scan complete: %d campaign(s) evaluated, %d new alert(s) created, %d existing incident(s) deduplicated.',
                (int)$stats['evaluated_campaigns'],
                (int)$stats['created'],
                (int)$stats['deduped']
            );
        } else {
            $_SESSION['flash_error'] = (string)($stats['error'] ?? 'Unable to run campaign alert scan.');
        }
        $this->redirect('index.php?route=email_campaigns/analyticsAlerts' . ($campaignId ? ('&campaign_id=' . $campaignId) : ''));
    }

    /**
     * Item 7: Mark campaign alerts as read or resolved (CSRF + RBAC protected).
     */
    public function analyticsCampaignAlertAction() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignAlertService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAlertService.php')) {
            require_once APPROOT . '/services/CampaignAlertService.php';
        }

        $op = trim((string)($_POST['op'] ?? ''));
        $alertId = (int)($_POST['alert_id'] ?? 0);
        $campaignId = !empty($_POST['campaign_id']) ? (int)$_POST['campaign_id'] : null;
        $userId = (int)($_SESSION['user_id'] ?? 0);

        if ($op === 'mark_all_read') {
            $res = CampaignAlertService::markAllAlertsRead($campaignId, $userId);
        } elseif ($op === 'resolve') {
            $note = trim((string)($_POST['resolution_note'] ?? 'Resolved by administrator'));
            $res = CampaignAlertService::resolveAlert($alertId, $userId, $note);
        } elseif ($op === 'mark_read') {
            $res = CampaignAlertService::markAlertRead($alertId, $userId);
        } else {
            $res = ['success' => false, 'error' => 'Invalid alert action.'];
        }

        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Unable to update alert status.');
        $this->redirect('index.php?route=email_campaigns/analyticsAlerts' . ($campaignId ? ('&campaign_id=' . $campaignId) : ''));
    }

    /**
     * Item 7: Save configurable campaign alert thresholds & notification preferences.
     */
    public function analyticsSaveAlertSettings() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignAlertService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAlertService.php')) {
            require_once APPROOT . '/services/CampaignAlertService.php';
        }

        $campaignId = !empty($_POST['campaign_id']) ? (int)$_POST['campaign_id'] : null;
        $res = CampaignAlertService::saveSettings($_POST, (int)($_SESSION['user_id'] ?? 0));
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Failed to save alert settings.');
        $this->redirect('index.php?route=email_campaigns/analyticsAlerts' . ($campaignId ? ('&campaign_id=' . $campaignId) : ''));
    }

    /**
     * Item 8: Scheduled Reports & Shareable Links console (flag + RBAC gated).
     */
    public function analyticsReports() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'view');
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $campaignId = !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null;
        $reportsData = CampaignReportService::getReportsDashboardData();
        $campaigns = $this->campaignModel->getAllCampaigns([], 100, 0);

        $this->viewWithLayout('email_campaigns/analytics/reports_v3', 'main', [
            'title'        => 'Scheduled Reports & Share Links | Raptor CRM',
            'active_tab'   => 'email_campaigns_analytics',
            'campaign_id'  => $campaignId,
            'reports_data' => $reportsData,
            'campaigns'    => $campaigns,
        ]);
    }

    public function analyticsCreateReportSchedule() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $retCid = !empty($_POST['return_campaign_id']) ? (int)$_POST['return_campaign_id'] : 0;
        $res = CampaignReportService::createSchedule($_POST, (int)($_SESSION['user_id'] ?? 0));
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Failed to create report schedule.');
        $this->redirect('index.php?route=email_campaigns/analyticsReports' . ($retCid > 0 ? '&campaign_id=' . $retCid : ''));
    }

    public function analyticsToggleReportSchedule() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $retCid = !empty($_POST['return_campaign_id']) ? (int)$_POST['return_campaign_id'] : 0;
        $sid = (int)($_POST['schedule_id'] ?? 0);
        $active = !empty($_POST['active']);
        $res = CampaignReportService::toggleSchedule($sid, $active, (int)($_SESSION['user_id'] ?? 0));
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Failed to update schedule.');
        $this->redirect('index.php?route=email_campaigns/analyticsReports' . ($retCid > 0 ? '&campaign_id=' . $retCid : ''));
    }

    public function analyticsGenerateManualReport() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $retCid = !empty($_POST['return_campaign_id']) ? (int)$_POST['return_campaign_id'] : 0;
        $res = CampaignReportService::generateManualReport($_POST, (int)($_SESSION['user_id'] ?? 0));
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Failed to generate campaign report.');
        $this->redirect('index.php?route=email_campaigns/analyticsReports' . ($retCid > 0 ? '&campaign_id=' . $retCid : ''));
    }

    public function analyticsRunDueReports() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $retCid = !empty($_POST['campaign_id']) ? (int)$_POST['campaign_id'] : 0;
        $stats = CampaignReportService::runDueScheduledReports();
        if (!empty($stats['success'])) {
            $_SESSION['flash_success'] = sprintf(
                'Scheduled report check finished: %d checked, %d executed, %d skipped (duplicate), %d failed.',
                (int)$stats['checked'],
                (int)$stats['executed'],
                (int)$stats['skipped_duplicate'],
                (int)$stats['failed']
            );
        } else {
            $_SESSION['flash_error'] = (string)($stats['error'] ?? 'Failed running scheduled reports.');
        }
        $this->redirect('index.php?route=email_campaigns/analyticsReports' . ($retCid > 0 ? '&campaign_id=' . $retCid : ''));
    }

    public function analyticsDownloadReportRun() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'view');
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $runId = (int)($_GET['run_id'] ?? 0);
        $fmt = strtolower(trim((string)($_GET['format'] ?? 'csv')));
        $run = CampaignReportService::getReportRunById($runId);
        if (!$run || $run['status'] !== 'completed') {
            http_response_code(404);
            echo 'Report run not found.';
            exit();
        }
        $base = 'campaign_report_' . $runId . '_' . date('Ymd_His');
        if ($fmt === 'pdf') {
            $pdf = CampaignReportService::buildPdfBinary($run['summary']);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . $base . '.pdf"');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
            exit();
        }
        $csv = (string)($run['artifact_csv'] ?? '');
        if ($csv === '') {
            $csv = CampaignReportService::buildCsvContent($run['summary']);
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $base . '.csv"');
        echo $csv;
        exit();
    }

    public function analyticsCreateShareLink() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $retCid = !empty($_POST['return_campaign_id']) ? (int)$_POST['return_campaign_id'] : 0;
        $runId = (int)($_POST['run_id'] ?? 0);
        $hours = (int)($_POST['expires_in_hours'] ?? 72);
        $label = (string)($_POST['label'] ?? '');
        $res = CampaignReportService::createShareLink($runId, $hours, $label, (int)($_SESSION['user_id'] ?? 0));
        if (!empty($res['success']) && !empty($res['raw_token'])) {
            $_SESSION['flash_success'] = (string)$res['message'];
            $_SESSION['flash_share_url'] = 'index.php?route=shared_report/view&token=' . $res['raw_token'];
        } else {
            $_SESSION['flash_error'] = (string)($res['error'] ?? 'Failed to create shareable link.');
        }
        $this->redirect('index.php?route=email_campaigns/analyticsReports' . ($retCid > 0 ? '&campaign_id=' . $retCid : ''));
    }

    public function analyticsRevokeShareLink() {
        $this->requireV3ActionsFlagOr404();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            exit();
        }
        $this->validateCsrf();
        if (!class_exists('CampaignReportService') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignReportService.php')) {
            require_once APPROOT . '/services/CampaignReportService.php';
        }
        $retCid = !empty($_POST['return_campaign_id']) ? (int)$_POST['return_campaign_id'] : 0;
        $shareId = (int)($_POST['share_id'] ?? 0);
        $res = CampaignReportService::revokeShareLink($shareId, (int)($_SESSION['user_id'] ?? 0));
        $_SESSION[!empty($res['success']) ? 'flash_success' : 'flash_error'] = !empty($res['success'])
            ? (string)$res['message']
            : (string)($res['error'] ?? 'Failed to revoke shareable link.');
        $this->redirect('index.php?route=email_campaigns/analyticsReports' . ($retCid > 0 ? '&campaign_id=' . $retCid : ''));
    }

    public function analyticsExport() {
        $campaignId = !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null;
        $csv = CampaignAnalyticsService::exportAnalyticsCsv($campaignId);

        $filename = 'campaign_analytics_' . ($campaignId ? "camp_{$campaignId}_" : 'global_') . date('Ymd_His') . '.csv';
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $csv;
        exit();
    }

    public function analyticsSectionExport() {
        if (!class_exists('CampaignAnalyticsV2Service') || !CampaignAnalyticsV2Service::isV2Enabled()) {
            http_response_code(404);
            echo 'Analytics V2 feature flag is disabled.';
            exit();
        }
        $campaignId = !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null;
        $section = trim((string)($_GET['section'] ?? 'recipients'));
        $allowed = ['recipients', 'links', 'domains', 'corporate', 'timeseries'];
        if (!in_array($section, $allowed, true)) {
            $section = 'recipients';
        }
        $filters = [
            'from_date' => trim((string)($_GET['from_date'] ?? '')),
            'to_date' => trim((string)($_GET['to_date'] ?? '')),
            'recip_filter' => trim((string)($_GET['recip_filter'] ?? 'all')),
        ];
        $res = CampaignAnalyticsV2Service::exportSectionCsv($section, $campaignId, $filters);
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $res['filename'] . '"');
        echo $res['csv'];
        exit();
    }

    public function reengageInactive() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/analytics');
            return;
        }

        $days = max(30, (int)($_POST['inactive_days'] ?? 90));
        $count = CampaignAnalyticsService::flagInactiveContacts($days);

        if (class_exists('CampaignAudit')) {
            CampaignAudit::log((int)($_SESSION['user_id'] ?? 0), 'contacts.reengagement_flagged', 'contacts', null, [
                'inactivity_days' => $days,
                'flagged_count' => $count
            ]);
        }

        $_SESSION['flash_success'] = sprintf('Re-engagement cleanup complete: %d inactive subscribers (no opens/clicks in %d days) have been flagged and excluded from regular sends.', $count, $days);
        $this->redirect('index.php?route=email_campaigns/analytics');
    }

    // =========================================================================
    // DOMAINS, DNS AUTHENTICATION & DELIVERABILITY HEALTH (PHASE 6)
    // =========================================================================

    public function domains() {
        $domains = $this->domainModel->getAllDomains();
        $senderPool = $this->domainModel->getSenderPool();
        $domainTelemetry = class_exists('MarketingSchedulerService')
            ? MarketingSchedulerService::getDomainPacingTelemetry()
            : [];
        $senderTelemetry = class_exists('MarketingSchedulerService')
            ? MarketingSchedulerService::getSenderPoolTelemetry()
            : [];
        $sesQuota = class_exists('EmailRouterService')
            ? EmailRouterService::getSesQuotaStatus()
            : null;

        $data = [
            'title' => 'Sending Domains & DNS Authentication | Raptor CRM',
            'active_tab' => 'email_campaigns_domains',
            'domains' => $domains,
            'sender_pool' => $senderPool,
            'domain_sender_map' => $this->domainModel->getDomainsWithSenders(false),
            'domain_telemetry' => $domainTelemetry,
            'sender_telemetry' => $senderTelemetry,
            'ses_quota' => $sesQuota
        ];

        $this->viewWithLayout('email_campaigns/domains/index', 'main', $data);
    }

    public function senderPoolAdd() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }
        $this->validateCsrf();

        $fromEmailRaw  = trim((string)($_POST['from_email'] ?? ''));
        $selectedDomain = strtolower(trim((string)($_POST['domain_name'] ?? '')));
        $fromName      = trim((string)($_POST['from_name'] ?? 'Axiora Global Solutions'));
        $replyTo       = trim((string)($_POST['reply_to'] ?? ''));
        $capOverride   = !empty($_POST['daily_cap_override']) ? (int)$_POST['daily_cap_override'] : null;
        $categoryScope = trim((string)($_POST['category_scope'] ?? 'marketing_optin'));
        $configSet     = trim((string)($_POST['ses_configuration_set'] ?? ''));

        $candidates = CampaignDomain::parsePoolEmailCandidates($fromEmailRaw, $selectedDomain);
        if (empty($candidates)) {
            $candidates = [$fromEmailRaw];
        }

        $added = [];
        $errors = [];
        foreach ($candidates as $candidateEmail) {
            try {
                $this->domainModel->addPoolSender(
                    $candidateEmail,
                    $fromName,
                    $replyTo,
                    $capOverride,
                    $categoryScope,
                    $configSet !== '' ? $configSet : null
                );
                $added[] = $candidateEmail;
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }

        if (!empty($added)) {
            $msg = count($added) === 1
                ? "Added '{$added[0]}' ({$categoryScope}) to the Multi-Domain Sender Rotation Pool."
                : 'Added ' . count($added) . ' sender email(s) (' . implode(', ', $added) . ') to the Rotation Pool.';
            if (!empty($errors)) {
                $msg .= ' Skipped ' . count($errors) . ': ' . implode('; ', $errors);
            }
            $_SESSION['flash_success'] = $msg;
        } else {
            $_SESSION['flash_error'] = 'Could not add pool sender: ' . implode('; ', $errors);
        }
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function senderPoolCapSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }
        $this->validateCsrf();

        $senderId = (int)($_POST['sender_id'] ?? 0);
        $rawCap = trim((string)($_POST['daily_cap_override'] ?? ''));
        $capOverride = ($rawCap !== '') ? (int)$rawCap : null;

        if ($senderId > 0 && $this->domainModel->updatePoolSenderDailyCap($senderId, $capOverride)) {
            if (class_exists('CampaignAudit')) {
                CampaignAudit::recordAction((int)($_SESSION['user_id'] ?? 0), 'setting_changed', null, 'sender_pool', $senderId, 1, [
                    'setting' => 'daily_cap_override',
                    'value' => $capOverride,
                ]);
            }
            $_SESSION['flash_success'] = $capOverride !== null
                ? 'Sender daily quota override updated to ' . number_format(max(10, min(50000, $capOverride))) . '/day.'
                : 'Sender daily quota reset to automatic progressive warm-up stage cap.';
        } else {
            $_SESSION['flash_error'] = 'Failed to update sender daily quota override.';
        }
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function domainGovernanceSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }
        $this->validateCsrf();

        $domainId = (int)($_POST['domain_id'] ?? 0);
        if ($domainId > 0) {
            $ok = $this->domainModel->configureDomainGovernance($domainId, [
                'category_scope' => trim($_POST['category_scope'] ?? 'marketing_optin'),
                'ses_configuration_set' => trim($_POST['ses_configuration_set'] ?? ''),
                'custom_mail_from_domain' => trim($_POST['custom_mail_from_domain'] ?? ''),
                'daily_limit_override' => $_POST['daily_limit_override'] ?? null
            ]);
            if ($ok && class_exists('SesAdapter')) {
                SesAdapter::clearMissingConfigSetCache();
            }
            $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $ok
                ? 'Domain governance & AWS SES Configuration Set policy updated.'
                : 'Failed to update domain governance.';
        }
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function domainUnquarantine() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }
        $this->validateCsrf();

        $domainId = (int)($_POST['domain_id'] ?? 0);
        if ($domainId > 0 && $this->domainModel->unquarantineDomain($domainId)) {
            $_SESSION['flash_success'] = 'Sending domain restored from quarantine. Monitor bounce & complaint rates closely.';
        } else {
            $_SESSION['flash_error'] = 'Could not unquarantine sending domain.';
        }
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function sesQuotaSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }
        $this->validateCsrf();

        $max24h = max(200, (int)($_POST['max_24_hour_send'] ?? 50000));
        $maxRate = max(1.0, (float)($_POST['max_send_rate'] ?? 14.0));
        $optinInterval = max(5, (int)($_POST['per_domain_min_interval_optin'] ?? 15));
        $outreachInterval = max(60, (int)($_POST['per_domain_min_interval_outreach'] ?? 120));

        try {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare('UPDATE ses_account_quotas
                                  SET max_24_hour_send = :m24,
                                      max_send_rate = :msr,
                                      per_domain_min_interval_optin = :optin,
                                      per_domain_min_interval_outreach = :outreach,
                                      updated_at = CURRENT_TIMESTAMP
                                  WHERE quota_id = 1');
            $stmt->execute([
                ':m24' => $max24h,
                ':msr' => $maxRate,
                ':optin' => $optinInterval,
                ':outreach' => $outreachInterval
            ]);
            $_SESSION['flash_success'] = 'AWS SES Quota & Category Pacing thresholds updated.';
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Failed to update SES quotas: ' . $e->getMessage();
        }
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function postmasterSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/analytics');
            return;
        }
        $this->validateCsrf();

        $domainName = strtolower(trim($_POST['domain_name'] ?? ''));
        $metricDate = trim($_POST['metric_date'] ?? date('Y-m-d'));
        $spamRate   = max(0.0, (float)($_POST['spam_rate'] ?? 0.0));
        $domRep     = in_array($_POST['domain_reputation'] ?? '', ['HIGH', 'MEDIUM', 'LOW', 'BAD'], true) ? $_POST['domain_reputation'] : 'MEDIUM';
        $ipRep      = in_array($_POST['ip_reputation'] ?? '', ['HIGH', 'MEDIUM', 'LOW', 'BAD'], true) ? $_POST['ip_reputation'] : 'MEDIUM';
        $spfRate    = min(100.0, max(0.0, (float)($_POST['spf_success_rate'] ?? 100.0)));
        $dkimRate   = min(100.0, max(0.0, (float)($_POST['dkim_success_rate'] ?? 100.0)));
        $dmarcRate  = min(100.0, max(0.0, (float)($_POST['dmarc_success_rate'] ?? 100.0)));
        $notes      = trim($_POST['notes'] ?? '');

        if ($domainName !== '') {
            try {
                $db = Database::getInstance()->getConnection();
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $sql = 'INSERT INTO google_postmaster_metrics
                            (domain_name, metric_date, spam_rate, domain_reputation, ip_reputation, spf_success_rate, dkim_success_rate, dmarc_success_rate, notes)
                            VALUES (:dom, :dt, :sr, :drep, :irep, :spf, :dkim, :dmarc, :notes)
                            ON CONFLICT(domain_name, metric_date) DO UPDATE SET
                                spam_rate = excluded.spam_rate, domain_reputation = excluded.domain_reputation,
                                ip_reputation = excluded.ip_reputation, spf_success_rate = excluded.spf_success_rate,
                                dkim_success_rate = excluded.dkim_success_rate, dmarc_success_rate = excluded.dmarc_success_rate, notes = excluded.notes';
                } else {
                    $sql = 'INSERT INTO google_postmaster_metrics
                            (domain_name, metric_date, spam_rate, domain_reputation, ip_reputation, spf_success_rate, dkim_success_rate, dmarc_success_rate, notes)
                            VALUES (:dom, :dt, :sr, :drep, :irep, :spf, :dkim, :dmarc, :notes)
                            ON DUPLICATE KEY UPDATE
                                spam_rate = VALUES(spam_rate), domain_reputation = VALUES(domain_reputation),
                                ip_reputation = VALUES(ip_reputation), spf_success_rate = VALUES(spf_success_rate),
                                dkim_success_rate = VALUES(dkim_success_rate), dmarc_success_rate = VALUES(dmarc_success_rate), notes = VALUES(notes)';
                }
                $stmt = $db->prepare($sql);
                $stmt->execute([
                    ':dom' => $domainName, ':dt' => $metricDate, ':sr' => $spamRate,
                    ':drep' => $domRep, ':irep' => $ipRep, ':spf' => $spfRate,
                    ':dkim' => $dkimRate, ':dmarc' => $dmarcRate, ':notes' => $notes ?: null
                ]);
                $_SESSION['flash_success'] = "Recorded Google Postmaster snapshot for {$domainName} ({$metricDate}).";
            } catch (Throwable $e) {
                $_SESSION['flash_error'] = 'Failed to save Postmaster metrics: ' . $e->getMessage();
            }
        }
        $this->redirect('index.php?route=email_campaigns/analytics');
    }

    public function senderPoolToggle() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }
        $this->validateCsrf();

        $senderId = (int)($_POST['sender_id'] ?? 0);
        if ($senderId > 0) {
            $this->domainModel->togglePoolSender($senderId);
            $_SESSION['flash_success'] = 'Updated sender pool status.';
        }
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function senderPoolDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }
        $this->validateCsrf();

        $senderId = (int)($_POST['sender_id'] ?? 0);
        if ($senderId > 0) {
            $this->domainModel->deletePoolSender($senderId);
            $_SESSION['flash_success'] = 'Removed sender from rotation pool.';
        }
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function domainCreate() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }

        $domainName = trim($_POST['domain_name'] ?? '');
        $selector = trim($_POST['dkim_selector'] ?? 'raptor');
        $isDefault = !empty($_POST['is_default']);

        try {
            $domainId = $this->domainModel->createDomain($domainName, $selector, $isDefault);
            $_SESSION['flash_success'] = "Sending domain '{$domainName}' created with 2048-bit DKIM keys! Please configure the DNS records below.";
            $this->redirect("index.php?route=email_campaigns/domainShow&id={$domainId}");
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Failed to create domain: ' . $e->getMessage();
            $this->redirect('index.php?route=email_campaigns/domains');
        }
    }

    public function domainShow() {
        $id = (int)($_GET['id'] ?? 0);
        $domain = $this->domainModel->getById($id);

        if (!$domain) {
            $_SESSION['flash_error'] = 'Sending domain not found.';
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }

        $records = DomainVerificationService::getRequiredDnsRecords($domain);
        $blacklist = BlacklistMonitorService::checkDomain($domain->domain_name);

        $data = [
            'title' => "Domain Setup: {$domain->domain_name} | Raptor CRM",
            'active_tab' => 'email_campaigns_domains',
            'domain' => $domain,
            'records' => $records,
            'blacklist' => $blacklist
        ];

        $this->viewWithLayout('email_campaigns/domains/show', 'main', $data);
    }

    public function domainVerify() {
        $id = (int)($_GET['id'] ?? 0);
        $domain = $this->domainModel->getById($id);

        if (!$domain) {
            $_SESSION['flash_error'] = 'Sending domain not found.';
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }

        $res = DomainVerificationService::verifyDomain($domain);

        if ($res['all_passed']) {
            $_SESSION['flash_success'] = "Domain '{$domain->domain_name}' passed all live DNS checks (SPF, DKIM, DMARC, MX)! Ready for production sending.";
        } else {
            $_SESSION['flash_warning'] = "DNS verification updated. Some records are still unverified or propagating. Please review red/yellow items.";
        }

        $this->redirect("index.php?route=email_campaigns/domainShow&id={$id}");
    }

    public function domainDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/domains');
            return;
        }

        $id = (int)($_POST['domain_id'] ?? 0);
        $this->domainModel->deleteDomain($id);
        $_SESSION['flash_success'] = 'Sending domain deleted.';
        $this->redirect('index.php?route=email_campaigns/domains');
    }

    public function deliverabilityGuidance() {
        $data = [
            'title' => 'Deliverability Tooling & Reputation Guidance | Raptor CRM',
            'active_tab' => 'email_campaigns_guidance'
        ];

        $this->viewWithLayout('email_campaigns/domains/guidance', 'main', $data);
    }

    public function healthReport() {
        $healthData = DeliverabilityHealthReportService::collectHealthData();

        $data = [
            'title' => 'Deliverability Health Report | Raptor CRM',
            'active_tab' => 'email_campaigns_health',
            'health' => $healthData
        ];

        $this->viewWithLayout('email_campaigns/domains/health', 'main', $data);
    }

    public function healthReportSendTest() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/healthReport');
            return;
        }

        $email = trim($_POST['email'] ?? ($_SESSION['user_email'] ?? ''));
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = 'Invalid email address provided.';
            $this->redirect('index.php?route=email_campaigns/healthReport');
            return;
        }

        $sent = DeliverabilityHealthReportService::dispatchReport($email);
        if ($sent) {
            $_SESSION['flash_success'] = "Daily health report successfully dispatched to {$email}.";
        } else {
            $_SESSION['flash_error'] = "Failed to dispatch test health report. Check mailer adapter configuration.";
        }

        $this->redirect('index.php?route=email_campaigns/healthReport');
    }

    // =========================================================================
    // 1. CAMPAIGNS MANAGEMENT & BUILDER (PHASE 3)
    // =========================================================================

    public function campaigns() {
        $filters = [
            'search' => trim($_GET['search'] ?? ''),
            'status' => trim($_GET['status'] ?? '')
        ];

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = 20;
        $offset = ($page - 1) * $limit;

        $totalCount = $this->campaignModel->countCampaigns($filters);
        $campaigns = $this->campaignModel->getAllCampaigns($filters, $limit, $offset);
        $totalPages = (int)ceil($totalCount / $limit);
        $broadcastStats = $this->campaignModel->getBroadcastStats();

        if (!class_exists('MarketingSchedulerService')) {
            $mss = defined('APPROOT') ? (APPROOT . '/services/MarketingSchedulerService.php') : (__DIR__ . '/../services/MarketingSchedulerService.php');
            if (file_exists($mss)) {
                require_once $mss;
            }
        }
        $monitoringData = class_exists('MarketingSchedulerService')
            ? MarketingSchedulerService::getGlobalMonitoringData()
            : [];

        $v3Enabled = false;
        if (!class_exists('CampaignAnalyticsV3Service') && defined('APPROOT') && file_exists(APPROOT . '/services/CampaignAnalyticsV3Service.php')) {
            require_once APPROOT . '/services/CampaignAnalyticsV3Service.php';
        }
        if (class_exists('CampaignAnalyticsV3Service')) {
            $v3Enabled = CampaignAnalyticsV3Service::isV3Enabled();
        }

        $data = [
            'title' => 'Email Campaigns & Broadcasts | Raptor CRM',
            'active_tab' => 'email_campaigns_broadcasts',
            'campaigns' => $campaigns,
            'stats' => $broadcastStats,
            'monitoring' => $monitoringData,
            'total_count' => $totalCount,
            'current_page' => $page,
            'total_pages' => $totalPages,
            'filters' => $filters,
            'analytics_v3_enabled' => $v3Enabled
        ];

        $this->viewWithLayout('email_campaigns/campaigns/index', 'main', $data);
    }

    /**
     * Live AJAX Endpoint: Inspect Next Mail Going Out, Upcoming Queue, and Recently Sent Mails for a Campaign.
     */
    public function campaignQueuePreview() {
        header('Content-Type: application/json');
        $campaignId = (int)($_GET['id'] ?? 0);
        if ($campaignId <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid campaign ID']);
            exit();
        }

        $campaign = $this->campaignModel->getById($campaignId);
        if (!$campaign) {
            echo json_encode(['success' => false, 'error' => 'Campaign not found']);
            exit();
        }

        try {
            $db = Database::getInstance()->getConnection();

            $upStmt = $db->prepare("
                SELECT q.queue_id,
                       q.status,
                       q.attempts,
                       q.scheduled_at,
                       q.assigned_from_email,
                       r.email AS recipient_email,
                       r.subject_variant,
                       cnt.first_name,
                       cnt.last_name,
                       cnt.company_name
                FROM campaign_email_queue q
                JOIN campaign_recipients r ON q.recipient_id = r.recipient_id
                LEFT JOIN campaign_contacts cnt ON r.contact_id = cnt.contact_id
                WHERE q.campaign_id = :cid
                  AND q.status IN ('processing', 'pending')
                ORDER BY CASE WHEN q.status = 'processing' THEN 0 ELSE 1 END ASC,
                         q.priority ASC,
                         q.scheduled_at ASC,
                         q.queue_id ASC
                LIMIT 25
            ");
            $upStmt->execute([':cid' => $campaignId]);
            $upcomingRaw = $upStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $sentStmt = $db->prepare("
                SELECT q.queue_id,
                       q.status,
                       q.attempts,
                       q.dispatched_at,
                       q.scheduled_at,
                       q.assigned_from_email,
                       q.provider_response,
                       q.last_error,
                       r.email AS recipient_email,
                       r.open_count,
                       r.click_count,
                       cnt.first_name,
                       cnt.last_name
                FROM campaign_email_queue q
                JOIN campaign_recipients r ON q.recipient_id = r.recipient_id
                LEFT JOIN campaign_contacts cnt ON r.contact_id = cnt.contact_id
                WHERE q.campaign_id = :cid
                  AND q.status IN ('sent', 'failed')
                ORDER BY COALESCE(q.dispatched_at, q.scheduled_at) DESC, q.queue_id DESC
                LIMIT 15
            ");
            $sentStmt->execute([':cid' => $campaignId]);
            $recentRaw = $sentStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $cntStmt = $db->prepare("
                SELECT SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_cnt,
                       SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) AS processing_cnt,
                       SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS sent_cnt,
                       SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_cnt
                FROM campaign_email_queue
                WHERE campaign_id = :cid
            ");
            $cntStmt->execute([':cid' => $campaignId]);
            $counts = $cntStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            $istTz = new DateTimeZone(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Asia/Kolkata');
            $utcTz = new DateTimeZone('UTC');
            $formatUtcToIst = static function (?string $utcVal) use ($istTz, $utcTz): string {
                $raw = trim((string)$utcVal);
                if ($raw === '') {
                    return '';
                }
                try {
                    $dt = new DateTime($raw, $utcTz);
                    $dt->setTimezone($istTz);
                    return $dt->format('Y-m-d h:i:s A') . ' IST';
                } catch (Throwable $e) {
                    return $raw;
                }
            };

            $formatRow = static function (array $r) use ($campaign, $formatUtcToIst): array {
                $name = trim((string)($r['first_name'] ?? '') . ' ' . (string)($r['last_name'] ?? ''));
                $variant = strtoupper(trim((string)($r['subject_variant'] ?? 'A')));
                $subject = ($variant === 'B' && !empty($campaign->subject_b))
                    ? (string)$campaign->subject_b
                    : (string)($campaign->subject_a ?? '');
                $sender = trim((string)($r['assigned_from_email'] ?? '')) ?: (string)($campaign->from_email ?? '');
                $schedRaw = (string)($r['scheduled_at'] ?? '');
                $dispRaw  = (string)($r['dispatched_at'] ?? '');
                return [
                    'queue_id' => (int)$r['queue_id'],
                    'recipient_email' => (string)$r['recipient_email'],
                    'recipient_name' => $name,
                    'company_name' => (string)($r['company_name'] ?? ''),
                    'sender_email' => strtolower($sender),
                    'subject' => $subject,
                    'subject_variant' => $variant,
                    'status' => (string)$r['status'],
                    'attempts' => (int)($r['attempts'] ?? 0),
                    'scheduled_at' => $schedRaw,
                    'scheduled_at_ist' => $formatUtcToIst($schedRaw),
                    'dispatched_at' => $dispRaw,
                    'dispatched_at_ist' => $formatUtcToIst($dispRaw),
                    'provider_response' => (string)($r['provider_response'] ?? ''),
                    'last_error' => (string)($r['last_error'] ?? ''),
                    'open_count' => (int)($r['open_count'] ?? 0),
                    'click_count' => (int)($r['click_count'] ?? 0),
                ];
            };

            $upcoming = array_map($formatRow, $upcomingRaw);
            $recentSent = array_map($formatRow, $recentRaw);
            $nextItem = $upcoming[0] ?? null;

            $remainingSeconds = 0;
            $activeSender = $nextItem ? $nextItem['sender_email'] : strtolower(trim((string)($campaign->from_email ?? '')));
            if (class_exists('MarketingSchedulerService') && in_array($campaign->status ?? '', ['sending', 'queued'], true)) {
                $dom = MarketingSchedulerService::normalizeDomain($activeSender);
                $cat = trim((string)($campaign->campaign_category ?? 'cold_outreach')) ?: 'cold_outreach';
                $spacing = (int)($campaign->send_interval_seconds ?? MarketingSchedulerService::GLOBAL_INTERVAL_SECONDS);
                $senderRem = ($activeSender !== '' || $dom !== '')
                    ? MarketingSchedulerService::getSecondsUntilNextSenderDispatch($activeSender, $dom, $spacing, $db, $cat)
                    : MarketingSchedulerService::getSecondsUntilNextDispatch($db);
                $schedWait = 0;
                if ($nextItem && !empty($nextItem['scheduled_at'])) {
                    $ts = strtotime($nextItem['scheduled_at'] . ' UTC') ?: strtotime($nextItem['scheduled_at']);
                    if ($ts && $ts > time()) {
                        $schedWait = $ts - time();
                    }
                }
                $remainingSeconds = max($senderRem, $schedWait);
            }

            echo json_encode([
                'success' => true,
                'campaign' => [
                    'campaign_id' => (int)$campaign->campaign_id,
                    'name' => (string)$campaign->name,
                    'status' => (string)$campaign->status,
                    'active_sender_email' => $activeSender,
                    'pacing_remaining_seconds' => $remainingSeconds,
                ],
                'counts' => [
                    'pending' => (int)($counts['pending_cnt'] ?? 0),
                    'processing' => (int)($counts['processing_cnt'] ?? 0),
                    'sent' => (int)($counts['sent_cnt'] ?? 0),
                    'failed' => (int)($counts['failed_cnt'] ?? 0),
                ],
                'next_item' => $nextItem,
                'upcoming' => $upcoming,
                'recent_sent' => $recentSent,
            ]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    public function campaignCreate() {
        $lists = $this->listModel->getAllLists();
        $segments = $this->segmentModel->getAllSegments();
        $templates = $this->templateModel->getAllTemplates();

        require_once APPROOT . '/services/EmailService.php';
        $mConfig = EmailService::getMarketingConfig();
        $cConfig = EmailService::getConfig();

        $defaultFromEmail = !empty($mConfig['from_address']) ? $mConfig['from_address'] : 'contacts@axioraglobalsolutions.in';
        $defaultFromName = !empty($mConfig['from_name']) ? $mConfig['from_name'] : 'Axiora Global';
        $defaultReplyTo = !empty($mConfig['reply_to']) ? $mConfig['reply_to'] : (!empty($cConfig['from_address']) ? $cConfig['from_address'] : 'contacts@axioraglobalsolutions.com');

        $senderPool = $this->domainModel->getSenderPool(true);
        $domains = $this->domainModel->getAllDomains();
        $domainSenderMap = $this->domainModel->getDomainsWithSenders(true);

        $data = [
            'title' => 'Create Email Campaign | Raptor CRM',
            'active_tab' => 'email_campaigns_broadcasts',
            'lists' => $lists,
            'segments' => $segments,
            'templates' => $templates,
            'merge_tags' => CampaignTemplate::MERGE_TAGS,
            'campaign' => null,
            'domains' => $domains,
            'sender_pool' => $senderPool,
            'domain_sender_map' => $domainSenderMap,
            'default_from_email' => $defaultFromEmail,
            'default_from_name' => $defaultFromName,
            'default_reply_to' => $defaultReplyTo
        ];

        $this->viewWithLayout('email_campaigns/campaigns/create', 'main', $data);
    }

    public function campaignEdit() {
        $campaignId = (int)($_GET['id'] ?? 0);
        $campaign = $this->campaignModel->getById($campaignId);

        if (!$campaign) {
            $_SESSION['flash_error'] = 'Campaign not found.';
            $this->redirect('index.php?route=email_campaigns/campaigns');
            return;
        }

        $lists = $this->listModel->getAllLists();
        $segments = $this->segmentModel->getAllSegments();
        $templates = $this->templateModel->getAllTemplates();
        $senderPool = $this->domainModel->getSenderPool(true);
        $domains = $this->domainModel->getAllDomains();
        $domainSenderMap = $this->domainModel->getDomainsWithSenders(true);

        $data = [
            'title' => 'Edit Campaign: ' . htmlspecialchars($campaign->name) . ' | Raptor CRM',
            'active_tab' => 'email_campaigns_broadcasts',
            'lists' => $lists,
            'segments' => $segments,
            'templates' => $templates,
            'merge_tags' => CampaignTemplate::MERGE_TAGS,
            'campaign' => $campaign,
            'domains' => $domains,
            'sender_pool' => $senderPool,
            'domain_sender_map' => $domainSenderMap
        ];

        $this->viewWithLayout('email_campaigns/campaigns/create', 'main', $data);
    }

    /**
     * AJAX Media Upload for Campaign & Template Builders (supports PDF <= 5 MB and MP4/WebM/MOV <= 100 MB).
     */
    public function uploadMediaAjax() {
        $this->requireAuth();
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Method not allowed']);
            exit();
        }
        $this->validateCsrf();
        header('Content-Type: application/json');
        try {
            $media = class_exists('CampaignTemplate')
                ? CampaignTemplate::handleMediaUpload($_FILES ?? [], $_POST)
                : [];
            $videoUrl = (string)($media['video_url'] ?? '');
            $videoTitle = (string)($media['video_title'] ?? '');
            $cardHtml = $videoUrl !== '' ? CampaignTemplate::renderVideoCardHtml($videoUrl, $videoTitle) : '';
            echo json_encode([
                'success'             => true,
                'video_url'           => $videoUrl,
                'video_title'         => $videoTitle !== '' ? $videoTitle : 'Watch Video Presentation',
                'card_html'           => $cardHtml,
                'pdf_attachment_path' => (string)($media['pdf_attachment_path'] ?? ''),
                'pdf_attachment_name' => (string)($media['pdf_attachment_name'] ?? ''),
            ]);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    public function campaignSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/campaigns');
            return;
        }

        try {
            $userId = (int)($_SESSION['user_id'] ?? 0);
            $editCampId = (int)($_POST['campaign_id'] ?? 0);
            $existingCamp = $editCampId > 0 ? $this->campaignModel->getById($editCampId) : null;
            $media = class_exists('CampaignTemplate')
                ? CampaignTemplate::handleMediaUpload($_FILES ?? [], $_POST, $existingCamp ?: null)
                : [];
            $payload = array_merge($_POST, $media);
            $prevVideoUrl = $existingCamp ? trim((string)($existingCamp->video_url ?? '')) : '';
            $isNewVideoLink = !empty($media['video_url']) && (
                !empty($_FILES['video_file']['tmp_name'])
                || $prevVideoUrl !== (string)$media['video_url']
            );
            if ($isNewVideoLink && empty($_POST['remove_video'])
                && stripos((string)($payload['html_content'] ?? ''), (string)$media['video_url']) === false) {
                $cardHtml = CampaignTemplate::renderVideoCardHtml((string)$media['video_url'], (string)($media['video_title'] ?? ''));
                $html = (string)($payload['html_content'] ?? '');
                $payload['html_content'] = (stripos($html, '</body>') !== false)
                    ? str_ireplace('</body>', $cardHtml . '</body>', $html)
                    : ($html . "\n" . $cardHtml);
            }

            $campaignId = $this->campaignModel->saveCampaign($payload, $userId);
            if (!empty($_POST['launch_after_save'])) {
                $this->executeAndRedirectLaunch($campaignId, $userId);
                return;
            }
            $_SESSION['flash_success'] = 'Campaign draft saved successfully.';
            $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . $campaignId);
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Error saving campaign: ' . $e->getMessage();
            $this->redirect('index.php?route=email_campaigns/campaignCreate');
        }
    }

    public function campaignDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/campaigns');
            return;
        }

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        if ($campaignId > 0) {
            $this->campaignModel->deleteCampaign($campaignId);
            $_SESSION['flash_success'] = 'Campaign deleted successfully.';
        }

        $this->redirect('index.php?route=email_campaigns/campaigns');
    }

    /**
     * Run Pre-Send Deliverability & Compliance Checklist (AJAX)
     */
    public function campaignChecklist() {
        $campaignId = (int)($_GET['id'] ?? 0);
        $campaign = $this->campaignModel->getById($campaignId);

        if (!$campaign) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Campaign not found']);
            exit();
        }

        $result = PreSendChecklistService::run((array)$campaign);
        $recipientData = $this->campaignModel->resolveEligibleRecipients($campaignId);

        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'checklist' => $result,
            'recipients' => [
                'total' => $recipientData['total_subscribers'],
                'reachable' => $recipientData['reachable_count'],
                'suppressed' => $recipientData['suppressed_count']
            ]
        ]);
        exit();
    }

    /**
     * Send Test Email to Self / Administrator
     */
    public function campaignTestSend() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/campaigns');
            return;
        }

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $testEmail = strtolower(trim($_POST['test_email'] ?? ''));
        $campaign = $campaignId > 0 ? $this->campaignModel->getById($campaignId) : null;

        $liveHtml = trim((string)($_POST['html_content'] ?? ''));
        if (!$campaign && empty($liveHtml)) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Campaign not found or content is empty.']);
            exit();
        }

        if (empty($testEmail) || !filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Please provide a valid test recipient email address.']);
            exit();
        }

        $effectiveHtml    = !empty($liveHtml) ? $_POST['html_content'] : ($campaign->html_content ?? '');
        $effectivePlain   = !empty(trim((string)($_POST['plain_text_content'] ?? '')))
            ? $_POST['plain_text_content']
            : (!empty($liveHtml) ? CampaignTemplate::htmlToPlainText($effectiveHtml) : ($campaign->plain_text_content ?? ''));
        $effectiveSubject = !empty(trim((string)($_POST['subject_a'] ?? ''))) ? trim($_POST['subject_a']) : ($campaign->subject_a ?? 'Test Campaign Email');
        $effectiveFrom    = !empty(trim((string)($_POST['from_email'] ?? ''))) ? trim($_POST['from_email']) : ($campaign->from_email ?? 'contacts@axioraglobalsolutions.in');
        $effectiveName    = !empty(trim((string)($_POST['from_name'] ?? ''))) ? trim($_POST['from_name']) : ($campaign->from_name ?? 'Axiora Global Solutions');
        $effectiveReplyTo = !empty(trim((string)($_POST['reply_to'] ?? ''))) ? trim($_POST['reply_to']) : ($campaign->reply_to ?? 'contacts@axioraglobalsolutions.com');
        $effectiveIntent  = trim((string)($_POST['communication_intent'] ?? ($campaign->communication_intent ?? 'promotional')));
        $isPersonalStyle  = ($effectiveIntent === 'personal_style')
            || (class_exists('CampaignTemplate') && CampaignTemplate::isProtectedPersonalOutreach($effectiveSubject . ' ' . ($campaign->name ?? ''), $effectiveHtml));

        // Render sample merge tags for test preview
        $sampleContact = [
            'first_name' => 'TestFirstName',
            'last_name' => 'TestLastName',
            'company_name' => 'Sample Corporation',
            'email' => $testEmail
        ];

        // Generate safe test preview unsubscribe token
        $testToken = UnsubscribeService::generateToken($campaignId, 0, 'test-preview@raptor.internal');
        $testUnsubUrl = UnsubscribeService::buildUnsubscribeUrl($testToken, $campaignId);
        $testOneClickUrl = UnsubscribeService::buildOneClickUrl($testToken);

        $renderedHtml = CampaignTemplate::renderMergeTags($effectiveHtml, $sampleContact, [
            'unsubscribe_url' => $testUnsubUrl,
            'company_address' => 'Axiora Global Solutions, Cyber City, Hyderabad, India'
        ]);

        $renderedPlain = CampaignTemplate::renderMergeTags($effectivePlain, $sampleContact, [
            'unsubscribe_url' => $testUnsubUrl,
            'company_address' => 'Axiora Global Solutions, Cyber City, Hyderabad, India'
        ]);

        // Dispatch test email via configured Mailer Adapter
        $sent = false;
        $sendError = null;
        $messageId = null;
        $mailer = MailerFactory::getAdapter();

        try {
            $headers = ($isPersonalStyle || $effectiveIntent === 'operational')
                ? []
                : [
                    'X-Raptor-Test-Send' => '1',
                    'List-Unsubscribe' => "<{$testOneClickUrl}>",
                    'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'
                ];

            $messagePayload = [
                'to' => $testEmail,
                'to_name' => 'Test Recipient',
                'from_email' => $effectiveFrom,
                'from_name' => $effectiveName,
                'reply_to' => $effectiveReplyTo,
                'subject' => ($isPersonalStyle ? $effectiveSubject : ('[TEST] ' . $effectiveSubject)),
                'html' => $renderedHtml,
                'text' => $renderedPlain,
                'headers' => $headers
            ];

            $result = $mailer->send($messagePayload);
            if ($result->isSuccess()) {
                $sent = true;
                $messageId = $result->getMessageId();
            } else {
                $sent = false;
                $sendError = $result->getErrorMessage();
            }
        } catch (Throwable $e) {
            $sent = false;
            $sendError = $e->getMessage();
        }

        if ($sent && $campaignId > 0 && $campaign) {
            // Record test send in campaign checklist
            $db = Database::getInstance()->getConnection();
            $db->prepare('UPDATE campaigns_broadcast 
                          SET pre_send_checklist_json = JSON_SET(COALESCE(pre_send_checklist_json, "{}"), "$.checks.test_email_sent.passed", true, "$.test_sent_at", NOW(), "$.test_recipient", :email)
                          WHERE campaign_id = :id')
               ->execute([':email' => $testEmail, ':id' => $campaignId]);
        }

        header('Content-Type: application/json');
        echo json_encode([
            'success' => $sent,
            'message' => $sent 
                ? "Test email successfully dispatched to {$testEmail}. Check your inbox! (Provider: {$mailer->getName()}, Message ID: {$messageId})" 
                : "Failed to dispatch test email: {$sendError}",
            'error' => $sent ? null : $sendError
        ]);
        exit();
    }

    /**
     * Real-time Spam-Free Content Verification (AJAX)
     */
    public function scanSpam() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit();
        }

        $subject = trim($_POST['subject'] ?? ($_POST['subject_a'] ?? ''));
        $html = $_POST['html_content'] ?? '';
        $plain = $_POST['plain_text_content'] ?? '';

        $analysis = PreSendChecklistService::scanContentForSpam($subject, $html, $plain);

        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'analysis' => $analysis
        ]);
        exit();
    }

    /**
     * Launch Campaign (Final Execution: Quality Gate & Queue Seeding)
     */
    public function campaignLaunch() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/campaigns');
            return;
        }

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $this->executeAndRedirectLaunch($campaignId, $userId);
    }

    /**
     * Launch a campaign and immediately attempt the first eligible queue batch dispatch.
     */
    private function executeAndRedirectLaunch(int $campaignId, int $userId): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $res = $this->campaignModel->launchCampaign($campaignId, $userId);

        if ($res['success']) {
            // Process the first queued item immediately if the dispatch window is open
            $batchResult = EmailQueueService::processBatch(1, 1);
            $dispatchedCount = (int)($batchResult['sent'] ?? 0);
            $failedCount = (int)($batchResult['failed'] ?? 0);
            $lastErr = $batchResult['last_error'] ?? ($batchResult['error'] ?? null);

            if ($dispatchedCount > 0 && $failedCount === 0) {
                $_SESSION['flash_success'] = "Campaign verified & launched! 1st message dispatched safely via SMTP/SES. Remaining recipients are scheduled with category pacing.";
            } elseif ($dispatchedCount > 0 && $failedCount > 0) {
                $errNote = $lastErr ? " (Provider message: {$lastErr})" : "";
                $_SESSION['flash_warning'] = "Campaign launched with partial delivery: {$dispatchedCount} message(s) dispatched, but {$failedCount} deferred/rejected by provider{$errNote}. Review Deliverability Health.";
            } elseif ($failedCount === 0 && empty($batchResult['error'])) {
                $waitSec = (int)($batchResult['wait_seconds'] ?? 0);
                if ($waitSec <= 0 && class_exists('MarketingSchedulerService')) {
                    $waitSec = MarketingSchedulerService::getSecondsUntilNextDispatch();
                }
                $waitNote = $waitSec > 0 ? " ({$waitSec}s remaining until next dispatch)" : "";
                $_SESSION['flash_success'] = "Campaign verified & queued! Controlled scheduler is active{$waitNote} — emails will dispatch automatically.";
            } else {
                $errNote = $lastErr ? ": {$lastErr}" : " - recipient messages rejected or deferred by provider";
                $_SESSION['flash_error'] = "Campaign was launched, but email dispatch failed{$errNote}. Please verify your SMTP credentials in Settings > Marketing SMTP.";
            }

            $this->redirect('index.php?route=email_campaigns/campaigns');
        } else {
            $errMsg = $res['error'] ?? 'Unknown error';
            if (!empty($res['blockers']) && is_array($res['blockers'])) {
                $errMsg .= ' [' . implode(' | ', $res['blockers']) . ']';
            }
            $_SESSION['flash_error'] = 'Launch Blocked: ' . $errMsg;
            $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . $campaignId);
        }
    }

    /**
     * Process pending queue batch on-demand (Manual Admin trigger or Cron hook)
     */
    public function queueProcess() {
        $this->requireAuth();
        $this->requirePermission('marketing.campaigns.manage');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->validateCsrf();
        }

        $batchSize = max(1, min(200, (int)($_REQUEST['batch_size'] ?? 100)));
        $stats = EmailQueueService::processBatch($batchSize, 10);

        $msg = sprintf(
            "Queue processed: %d sent, %d failed, %d suppressed, %d throttled (out of %d processed).",
            $stats['sent'],
            $stats['failed'],
            $stats['suppressed'],
            $stats['throttled'],
            $stats['processed']
        );
        if ((int)$stats['sent'] === 0 && (int)$stats['throttled'] > 0 && !empty($stats['reason'])) {
            $msg .= ' ' . $stats['reason'];
        }

        if ($this->isAjax()) {
            header('Content-Type: application/json');
            echo json_encode(array_merge(['success' => true, 'message' => $msg], $stats));
            exit();
        }

        $flashType = ((int)$stats['sent'] === 0 && (int)$stats['throttled'] > 0) ? 'flash_warning' : 'flash_success';
        $_SESSION[$flashType] = $msg;
        $campaignId = (int)($_REQUEST['campaign_id'] ?? 0);
        if ($campaignId > 0) {
            $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . $campaignId);
        } else {
            $this->redirect('index.php?route=email_campaigns/campaigns');
        }
    }

    /**
     * Pause an active / sending campaign
     */
    public function campaignPause() {
        $this->requireAuth();
        $this->requirePermission('marketing.campaigns.manage');
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? 'Manually paused by administrator');
        $res = $this->campaignModel->pauseCampaign($campaignId, $reason, (int)($_SESSION['user_id'] ?? 0));

        if ($res['success']) {
            $_SESSION['flash_success'] = 'Campaign paused successfully.';
        } else {
            $_SESSION['flash_error'] = 'Failed to pause campaign: ' . ($res['error'] ?? 'Unknown error');
        }
        $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . $campaignId);
    }

    /**
     * Resume a paused campaign
     */
    public function campaignResume() {
        $this->requireAuth();
        $this->requirePermission('marketing.campaigns.manage');
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $res = $this->campaignModel->resumeCampaign($campaignId, (int)($_SESSION['user_id'] ?? 0));

        if ($res['success']) {
            $_SESSION['flash_success'] = 'Campaign resumed successfully. Strict 120s global dispatch interval will continue processing queued emails.';
            EmailQueueService::processBatch(1, 1);
        } else {
            $_SESSION['flash_error'] = 'Failed to resume campaign: ' . ($res['error'] ?? 'Unknown error');
        }
        $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . $campaignId);
    }

    /**
     * AJAX Endpoint: Live Marketing Email Monitoring Telemetry
     */
    public function queueMonitor() {
        $this->requireAuth();
        header('Content-Type: application/json');

        if (!class_exists('MarketingSchedulerService')) {
            $mss = defined('APPROOT') ? (APPROOT . '/services/MarketingSchedulerService.php') : (__DIR__ . '/../services/MarketingSchedulerService.php');
            if (file_exists($mss)) {
                require_once $mss;
            }
        }

        $campaignId = isset($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : null;
        $data = class_exists('MarketingSchedulerService')
            ? MarketingSchedulerService::getGlobalMonitoringData($campaignId)
            : [];

        echo json_encode(array_merge(['success' => true], $data));
        exit();
    }

    /**
     * Cancel an active campaign
     */
    public function campaignCancel() {
        $this->requireAuth();
        $this->requirePermission('marketing.campaigns.manage');
        $this->validateCsrf();

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $res = $this->campaignModel->cancelCampaign($campaignId, (int)($_SESSION['user_id'] ?? 0));

        if ($res['success']) {
            $_SESSION['flash_success'] = 'Campaign cancelled and remaining queued messages discarded.';
        } else {
            $_SESSION['flash_error'] = 'Failed to cancel campaign: ' . ($res['error'] ?? 'Unknown error');
        }
        $this->redirect('index.php?route=email_campaigns/campaigns');
    }

    /**
     * Maker-Checker Campaign Approval Endpoint
     */
    public function campaignApprove() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/campaigns');
            return;
        }

        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        $campaign = $this->campaignModel->getById($campaignId);
        if (!$campaign) {
            $_SESSION['flash_error'] = 'Campaign not found.';
            $this->redirect('index.php?route=email_campaigns/campaigns');
            return;
        }

        $userId = (int)($_SESSION['user_id'] ?? 0);

        // Run preflight
        $domainAuth = PreSendChecklistService::checkDomainAuthStatus($campaign->from_email ?? '');
        $context = new PreflightContext(
            campaign: (array)$campaign,
            communicationIntent: $campaign->communication_intent ?? 'promotional',
            domain: $domainAuth['details'] ?? []
        );
        $engine = new PreflightEngine();
        $preflight = $engine->evaluate($context);

        if ($preflight['status'] === 'blocked') {
            $_SESSION['flash_error'] = 'Campaign cannot be approved: Preflight engine identified release-blocking findings.';
            $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . $campaignId);
            return;
        }

        // Create immutable cryptographic snapshot
        $hash = CampaignSnapshotService::createSnapshot($campaignId, $userId, (array)$campaign);

        // Update campaign approval record and cryptographic snapshot
        $db = Database::getInstance()->getConnection();
        $hasApprovedEnum = false;
        try {
            $colCheck = $db->query("SHOW COLUMNS FROM campaigns_broadcast LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
            $hasApprovedEnum = (strpos($colCheck['Type'] ?? '', "'approved'") !== false);
        } catch (Throwable $e) {}

        $statusSql = $hasApprovedEnum ? 'status = "approved",' : '';

        $db->prepare("UPDATE campaigns_broadcast 
                      SET {$statusSql} approved_by = :uid, approved_at = NOW(), 
                          approved_snapshot_hash = :hash, content_sha256 = :hash 
                      WHERE campaign_id = :cid")
           ->execute([':uid' => $userId, ':hash' => $hash, ':cid' => $campaignId]);

        $_SESSION['flash_success'] = 'Campaign approved successfully with immutable cryptographic snapshot (' . substr($hash, 0, 12) . '...). Ready to queue or schedule.';
        $this->redirect('index.php?route=email_campaigns/campaignEdit&id=' . $campaignId);
    }

    /**
     * Preflight Evaluation Endpoint (JSON API)
     */
    public function preflightAjax() {
        $campaignId = (int)($_GET['campaign_id'] ?? ($_POST['campaign_id'] ?? 0));
        $camp = $campaignId > 0 ? (array)$this->campaignModel->getById($campaignId) : $_POST;

        $domainAuth = PreSendChecklistService::checkDomainAuthStatus($camp['from_email'] ?? '');
        $context = new PreflightContext(
            campaign: $camp,
            communicationIntent: $camp['communication_intent'] ?? 'promotional',
            domain: $domainAuth['details'] ?? []
        );

        $engine = new PreflightEngine();
        $res = $engine->evaluate($context);

        if ($campaignId > 0 && class_exists('AlertService')) {
            AlertService::syncFindingsToAlerts('campaign', $campaignId, $res['findings']);
        }

        header('Content-Type: application/json');
        echo json_encode($res);
        exit();
    }

    /**
     * AI Subject Line & Pre-Check Copilot Generator (Sprint 4)
     * Calls AiService::generate() to generate 5 high-converting, spam-free subject lines
     * and preview texts with open-rate rationale, backed by a deterministic fallback matrix.
     */
    public function aiSubjectLines() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Method not allowed']);
            exit();
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $topic = trim((string)($input['topic'] ?? ''));
        $intent = trim((string)($input['intent'] ?? 'promotional'));
        $tone = trim((string)($input['tone'] ?? 'compelling'));
        $audience = trim((string)($input['audience'] ?? 'General Subscribers'));

        if ($topic === '') {
            $topic = 'Product Update and Exclusive Offer';
        }

        $prompt = <<<PROMPT
You are an expert enterprise email deliverability and copywriting specialist.
Generate 5 high-performing, spam-free email subject lines and matching preview texts.

Topic: {$topic}
Communication Intent: {$intent}
Desired Tone: {$tone}
Target Audience: {$audience}

Strict Requirements:
1. Avoid ALL known spam trigger words (e.g., "100% free", "guaranteed", "act now", "make money", excessive punctuation, ALL CAPS).
2. Keep subject lines between 30 and 55 characters for optimal mobile rendering.
3. Keep preview texts between 50 and 85 characters.
4. Output MUST be valid JSON with this exact structure:
{
  "suggestions": [
    {
      "subject": "Compelling subject line here",
      "preview": "Complementary preview snippet text",
      "angle": "Curiosity / Benefit / Urgent / Social Proof / Direct",
      "predicted_strength": "High / Very High"
    }
  ]
}
Return only JSON, no markdown formatting, no code blocks.
PROMPT;

        $suggestions = [];
        $provider = 'rule_engine_fallback';
        $aiError = null;

        if (class_exists('AiService')) {
            try {
                $res = AiService::generate($prompt, ['temperature' => 0.7, 'max_tokens' => 1024]);
                if (!empty($res['success']) && !empty($res['content'])) {
                    $provider = $res['provider'] ?? 'ai';
                    $cleaned = trim($res['content']);
                    $cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned);
                    $cleaned = preg_replace('/\s*```$/', '', $cleaned);
                    $decoded = json_decode(trim($cleaned), true);
                    if (is_array($decoded) && !empty($decoded['suggestions']) && is_array($decoded['suggestions'])) {
                        foreach ($decoded['suggestions'] as $item) {
                            if (!empty($item['subject'])) {
                                $suggestions[] = [
                                    'subject' => (string)$item['subject'],
                                    'preview' => (string)($item['preview'] ?? ''),
                                    'angle' => (string)($item['angle'] ?? 'Optimized'),
                                    'predicted_strength' => (string)($item['predicted_strength'] ?? 'High')
                                ];
                            }
                        }
                    }
                } else {
                    $aiError = $res['error'] ?? 'AI generation returned empty response';
                }
            } catch (\Throwable $e) {
                $aiError = $e->getMessage();
            }
        }

        // If AI returned fewer than 3 suggestions or wasn't configured, use deliverability-optimized deterministic templates
        if (count($suggestions) < 3) {
            $suggestions = self::generateFallbackSubjectLines($topic, $intent, $tone);
        }

        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'topic' => $topic,
            'intent' => $intent,
            'tone' => $tone,
            'provider' => $provider,
            'ai_error' => $aiError,
            'suggestions' => $suggestions
        ]);
        exit();
    }

    /**
     * Fallback Subject Line Generator Matrix
     */
    public static function generateFallbackSubjectLines(string $topic, string $intent, string $tone): array {
        $cleanTopic = rtrim(trim($topic), '.!');
        switch ($tone) {
            case 'urgent':
                return [
                    [
                        'subject' => "Important timeline: {$cleanTopic}",
                        'preview' => "Review the key milestones and deadline details inside.",
                        'angle' => 'Time-Sensitive',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Action needed before Friday: {$cleanTopic}",
                        'preview' => "A quick reminder regarding upcoming updates for your team.",
                        'angle' => 'Direct Action',
                        'predicted_strength' => 'Very High'
                    ],
                    [
                        'subject' => "Closing soon: Updates regarding {$cleanTopic}",
                        'preview' => "Make sure your preferences are saved before the cutoff.",
                        'angle' => 'Deadline Alert',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Final reminder: Important details on {$cleanTopic}",
                        'preview' => "Here is everything you need to review before tomorrow.",
                        'angle' => 'Clarified Urgency',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Don't miss the window for {$cleanTopic}",
                        'preview' => "Open to see steps to keep your account in sync.",
                        'angle' => 'Opportunity',
                        'predicted_strength' => 'High'
                    ]
                ];
            case 'curiosity':
                return [
                    [
                        'subject' => "What changes with {$cleanTopic}?",
                        'preview' => "Here is what our latest benchmark numbers show.",
                        'angle' => 'Curiosity Hook',
                        'predicted_strength' => 'Very High'
                    ],
                    [
                        'subject' => "A different perspective on {$cleanTopic}",
                        'preview' => "Three things most teams overlook, and how to fix them.",
                        'angle' => 'Insight Driven',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Behind the scenes: How we approached {$cleanTopic}",
                        'preview' => "A walkthrough of decisions, tradeoffs, and key findings.",
                        'angle' => 'Storytelling',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "The hidden pattern behind {$cleanTopic}",
                        'preview' => "See the breakdown and how it impacts your daily operations.",
                        'angle' => 'Deep Dive',
                        'predicted_strength' => 'Very High'
                    ],
                    [
                        'subject' => "What we learned from testing {$cleanTopic}",
                        'preview' => "Key metrics, takeaways, and what you can apply right now.",
                        'angle' => 'Case Study',
                        'predicted_strength' => 'High'
                    ]
                ];
            case 'b2b':
            case 'professional':
                return [
                    [
                        'subject' => "Executive summary: {$cleanTopic}",
                        'preview' => "Briefing on recent enhancements and enterprise capabilities.",
                        'angle' => 'B2B Briefing',
                        'predicted_strength' => 'Very High'
                    ],
                    [
                        'subject' => "Strategy update regarding {$cleanTopic}",
                        'preview' => "Recommended steps to optimize efficiency and compliance.",
                        'angle' => 'Operational',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Resource guide: Best practices for {$cleanTopic}",
                        'preview' => "Actionable framework tailored for enterprise teams.",
                        'angle' => 'Value Add',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Quarterly insights: Navigating {$cleanTopic}",
                        'preview' => "Data-backed recommendations from our solution architects.",
                        'angle' => 'Thought Leadership',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Technical notes: Key considerations for {$cleanTopic}",
                        'preview' => "Review release notes and system readiness recommendations.",
                        'angle' => 'Technical',
                        'predicted_strength' => 'High'
                    ]
                ];
            case 'compelling':
            default:
                return [
                    [
                        'subject' => "New release: Explore {$cleanTopic}",
                        'preview' => "Discover the newest enhancements built to streamline your workflow.",
                        'angle' => 'Direct Benefit',
                        'predicted_strength' => 'Very High'
                    ],
                    [
                        'subject' => "Streamline your results with {$cleanTopic}",
                        'preview' => "See how modern teams save hours every week.",
                        'angle' => 'Outcome Focused',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "A smarter way to handle {$cleanTopic}",
                        'preview' => "Practical guidance and new tools now available in your portal.",
                        'angle' => 'Value Proposition',
                        'predicted_strength' => 'Very High'
                    ],
                    [
                        'subject' => "Everything you need to know about {$cleanTopic}",
                        'preview' => "A concise overview of what is new and how to get started.",
                        'angle' => 'Comprehensive Guide',
                        'predicted_strength' => 'High'
                    ],
                    [
                        'subject' => "Your guide to faster {$cleanTopic}",
                        'preview' => "Simple adjustments that make a measurable difference today.",
                        'angle' => 'Efficiency',
                        'predicted_strength' => 'High'
                    ]
                ];
        }
    }

    /**
     * 1-Click Test Broadcast Preview with Automated Spam Trigger Word Highlighting (Sprint 4)
     */
    public function testPreview() {
        $campaignId = (int)($_GET['campaign_id'] ?? ($_POST['campaign_id'] ?? 0));
        
        if ($campaignId > 0) {
            $camp = (array)$this->campaignModel->getById($campaignId);
        } else {
            $camp = $_POST;
        }

        if (empty($camp)) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'No campaign data provided.']);
            exit();
        }

        $subject = (string)($camp['subject_a'] ?? ($camp['name'] ?? 'Campaign Preview'));
        $html = (string)($camp['html_content'] ?? '');
        $plain = (string)($camp['plain_text_content'] ?? '');

        // Render sample merge variables for realistic preview
        $sampleContact = [
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'company_name' => 'Acme Corporation',
            'email' => 'jane.doe@example.com'
        ];
        $sampleOptions = [
            'unsubscribe_url' => URLROOT . '/index.php?route=unsubscribe/view&token=test_preview_sample_token',
            'company_address' => 'Axiora Global Solutions, Cyber City, Hyderabad, India'
        ];

        $renderedHtml = CampaignTemplate::renderMergeTags($html, $sampleContact, $sampleOptions);
        $renderedPlain = CampaignTemplate::renderMergeTags($plain, $sampleContact, $sampleOptions);

        // Calculate heuristic spam score and identify triggers
        $spamAnalysis = PreSendChecklistService::calculateSpamScore($subject, $renderedHtml);
        $score = is_array($spamAnalysis) ? ($spamAnalysis['score'] ?? 0.0) : 0.0;
        $rawTriggers = is_array($spamAnalysis) ? ($spamAnalysis['triggers'] ?? []) : [];

        // Clean trigger strings
        $cleanTriggers = [];
        foreach ($rawTriggers as $trig) {
            $clean = trim((string)$trig, '"\' ');
            if ($clean !== '') {
                $cleanTriggers[] = $clean;
            }
        }

        // Automated Spam Trigger Word Highlighting in HTML and Subject
        $highlightedHtml = $renderedHtml;
        $highlightedSubject = htmlspecialchars($subject);

        $spamWordMatches = [];
        foreach (PreSendChecklistService::SPAM_TRIGGER_WORDS as $phrase) {
            if (stripos($renderedHtml, $phrase) !== false) {
                $spamWordMatches[] = $phrase;
                $pattern = '/(?!(?:[^<]+>|[^>]+<\/a>))\b(' . preg_quote($phrase, '/') . ')\b/i';
                $replacement = '<mark class="raptor-spam-highlight" style="background:#fee2e2;color:#991b1b;padding:2px 4px;border-radius:3px;font-weight:600;text-decoration:underline wavy #ef4444;" title="Spam Trigger Word: \'$1\'">$1</mark>';
                $highlightedHtml = (string)preg_replace($pattern, $replacement, $highlightedHtml);
            }

            if (stripos($subject, $phrase) !== false) {
                $pattern = '/\b(' . preg_quote($phrase, '/') . ')\b/i';
                $replacement = '<mark class="raptor-spam-highlight" style="background:#fee2e2;color:#991b1b;padding:2px 4px;border-radius:3px;font-weight:600;text-decoration:underline wavy #ef4444;" title="Spam Trigger Word">$1</mark>';
                $highlightedSubject = (string)preg_replace($pattern, $replacement, $highlightedSubject);
            }
        }

        $allTriggers = array_values(array_unique(array_merge($cleanTriggers, $spamWordMatches)));

        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'campaign_id' => $campaignId,
            'subject' => $subject,
            'highlighted_subject' => $highlightedSubject,
            'rendered_html' => $renderedHtml,
            'highlighted_html' => $highlightedHtml,
            'rendered_plain' => $renderedPlain,
            'spam_score' => $score,
            'spam_triggers' => $allTriggers,
            'trigger_count' => count($allTriggers),
            'from_name' => $camp['from_name'] ?? 'Axiora Global',
            'from_email' => $camp['from_email'] ?? 'broadcast@mail.axiora.com'
        ]);
        exit();
    }

    /**
     * Alert Center View
     */
    public function alerts() {
        $severity = !empty($_GET['severity']) ? trim($_GET['severity']) : null;
        $alerts = class_exists('AlertService') ? AlertService::getActiveAlerts(100, $severity) : [];
        $counts = class_exists('AlertService') ? AlertService::countActiveAlerts() : ['block' => 0, 'high' => 0, 'warning' => 0, 'info' => 0, 'total' => 0];

        $data = [
            'title' => 'Deliverability Alerts Center | Raptor CRM',
            'active_tab' => 'email_campaigns_alerts',
            'alerts' => $alerts,
            'counts' => $counts,
            'current_severity' => $severity
        ];

        $this->viewWithLayout('email_campaigns/alerts/index', 'main', $data);
    }

    /**
     * Alert Action (Acknowledge, Resolve, Waive)
     */
    public function alertAction() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/alerts');
            return;
        }

        $alertId = (int)($_POST['alert_id'] ?? 0);
        $action = trim($_POST['action'] ?? '');
        $userId = (int)($_SESSION['user_id'] ?? 0);

        if ($alertId > 0 && class_exists('AlertService')) {
            if ($action === 'acknowledge') {
                AlertService::acknowledgeAlert($alertId, $userId);
                $_SESSION['flash_success'] = "Alert #{$alertId} acknowledged.";
            } elseif ($action === 'resolve') {
                $note = trim($_POST['resolution_note'] ?? 'Resolved by operator');
                AlertService::resolveAlert($alertId, $userId, $note);
                $_SESSION['flash_success'] = "Alert #{$alertId} marked as resolved.";
            } elseif ($action === 'waive') {
                $reason = trim($_POST['waiver_reason'] ?? 'Approved policy exception');
                $expiry = trim($_POST['waiver_expiry'] ?? date('Y-m-d H:i:s', strtotime('+7 days')));
                $ok = AlertService::waiveAlert($alertId, $userId, $reason, $expiry);
                if ($ok) {
                    $_SESSION['flash_success'] = "Alert #{$alertId} waived until {$expiry}.";
                } else {
                    $_SESSION['flash_error'] = "Cannot waive BLOCK severity alert. The underlying issue must be resolved.";
                }
            }
        }

        $this->redirect('index.php?route=email_campaigns/alerts');
    }

    // =========================================================================
    // 2. TEMPLATES MANAGEMENT (PHASE 3)
    // =========================================================================

    public function templates() {
        $templates = $this->templateModel->getAllTemplates();

        $data = [
            'title' => 'Email Templates & Starter Layouts | Raptor CRM',
            'active_tab' => 'email_campaigns_templates',
            'templates' => $templates
        ];

        $this->viewWithLayout('email_campaigns/templates/index', 'main', $data);
    }

    public function templateCreate() {
        $data = [
            'title' => 'Create Email Template | Raptor CRM',
            'active_tab' => 'email_campaigns_templates',
            'merge_tags' => CampaignTemplate::MERGE_TAGS,
            'template' => null
        ];

        $this->viewWithLayout('email_campaigns/templates/create', 'main', $data);
    }

    public function templateEdit() {
        $templateId = (int)($_GET['id'] ?? 0);
        $template = $this->templateModel->getById($templateId);

        if (!$template) {
            $_SESSION['flash_error'] = 'Template not found.';
            $this->redirect('index.php?route=email_campaigns/templates');
            return;
        }

        $data = [
            'title' => 'Edit Template: ' . htmlspecialchars($template->name) . ' | Raptor CRM',
            'active_tab' => 'email_campaigns_templates',
            'merge_tags' => CampaignTemplate::MERGE_TAGS,
            'template' => $template
        ];

        $this->viewWithLayout('email_campaigns/templates/create', 'main', $data);
    }

    public function templateSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/templates');
            return;
        }

        $editId = (int)($_POST['template_id'] ?? 0);
        try {
            $existing = $editId > 0 ? $this->templateModel->getById($editId) : null;
            $media = CampaignTemplate::handleMediaUpload($_FILES ?? [], $_POST, $existing ?: null);
            $payload = array_merge($_POST, $media);
            $prevVideoUrl = $existing ? trim((string)($existing->video_url ?? '')) : '';
            $isNewVideoLink = !empty($media['video_url']) && (
                !empty($_FILES['video_file']['tmp_name'])
                || $prevVideoUrl !== (string)$media['video_url']
            );
            if ($isNewVideoLink && empty($_POST['remove_video'])
                && stripos((string)($payload['html_content'] ?? ''), (string)$media['video_url']) === false) {
                $cardHtml = CampaignTemplate::renderVideoCardHtml((string)$media['video_url'], (string)($media['video_title'] ?? ''));
                $html = (string)($payload['html_content'] ?? '');
                $payload['html_content'] = (stripos($html, '</body>') !== false)
                    ? str_ireplace('</body>', $cardHtml . '</body>', $html)
                    : ($html . "\n" . $cardHtml);
            }

            $this->templateModel->saveTemplate($payload, (int)($_SESSION['user_id'] ?? 0));
            $_SESSION['flash_success'] = 'Email template saved successfully.';
            $this->redirect('index.php?route=email_campaigns/templates');
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Error saving template: ' . $e->getMessage();
            $target = $editId > 0
                ? 'index.php?route=email_campaigns/templateEdit&id=' . $editId
                : 'index.php?route=email_campaigns/templateCreate';
            $this->redirect($target);
        }
    }

    public function templateDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/templates');
            return;
        }

        $templateId = (int)($_POST['template_id'] ?? 0);
        if ($templateId > 0) {
            $this->templateModel->deleteTemplate($templateId);
            $_SESSION['flash_success'] = 'Template deleted successfully.';
        }

        $this->redirect('index.php?route=email_campaigns/templates');
    }

    public function templateDuplicate() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/templates');
            return;
        }

        $templateId = (int)($_POST['template_id'] ?? 0);
        $template = $this->templateModel->getById($templateId);

        if (!$template) {
            $_SESSION['flash_error'] = 'Template not found.';
            $this->redirect('index.php?route=email_campaigns/templates');
            return;
        }

        try {
            $newId = $this->templateModel->saveTemplate([
                'name' => $template->name . ' (Copy)',
                'category' => $template->category,
                'communication_intent' => $template->communication_intent ?? 'promotional',
                'subject_default' => $template->subject_default,
                'html_content' => $template->html_content,
                'plain_text_content' => $template->plain_text_content,
                'pdf_attachment_path' => $template->pdf_attachment_path ?? null,
                'pdf_attachment_name' => $template->pdf_attachment_name ?? null,
                'video_url' => $template->video_url ?? null,
                'video_title' => $template->video_title ?? null
            ], (int)($_SESSION['user_id'] ?? 0));

            $_SESSION['flash_success'] = 'Template duplicated successfully.';
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Error duplicating template: ' . $e->getMessage();
        }

        $this->redirect('index.php?route=email_campaigns/templates');
    }

    // =========================================================================
    // 3. CONTACTS MANAGEMENT (PHASE 2)
    // =========================================================================

    public function contacts() {
        $filters = [
            'search' => trim($_GET['search'] ?? ''),
            'status' => trim($_GET['status'] ?? ''),
            'list_id' => !empty($_GET['list_id']) ? (int)$_GET['list_id'] : null,
            'tag_id' => !empty($_GET['tag_id']) ? (int)$_GET['tag_id'] : null,
            'source' => trim($_GET['source'] ?? '')
        ];

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = 25;
        $offset = ($page - 1) * $limit;

        $totalCount = $this->contactModel->countContacts($filters);
        $contacts = $this->contactModel->getContacts($filters, $limit, $offset);
        $totalPages = (int)ceil($totalCount / $limit);

        $lists = $this->listModel->getAllLists();
        $tags = $this->tagModel->getAllTags();

        $data = [
            'title' => 'Email Contacts | Raptor CRM',
            'active_tab' => 'email_campaigns_contacts',
            'contacts' => $contacts,
            'total_count' => $totalCount,
            'current_page' => $page,
            'total_pages' => $totalPages,
            'filters' => $filters,
            'lists' => $lists,
            'tags' => $tags
        ];

        $this->viewWithLayout('email_campaigns/contacts/index', 'main', $data);
    }

    public function contactCreate() {
        $lists = $this->listModel->getAllLists();
        $tags = $this->tagModel->getAllTags();

        $data = [
            'title' => 'Add Contact | Raptor CRM',
            'active_tab' => 'email_campaigns_contacts',
            'lists' => $lists,
            'tags' => $tags,
            'contact' => null
        ];

        $this->viewWithLayout('email_campaigns/contacts/create', 'main', $data);
    }

    public function contactEdit() {
        $contactId = (int)($_GET['id'] ?? 0);
        $contact = $this->contactModel->getById($contactId);

        if (!$contact) {
            $_SESSION['flash_error'] = 'Contact not found.';
            $this->redirect('index.php?route=email_campaigns/contacts');
            return;
        }

        $lists = $this->listModel->getAllLists();
        $tags = $this->tagModel->getAllTags();

        $data = [
            'title' => 'Edit Contact | Raptor CRM',
            'active_tab' => 'email_campaigns_contacts',
            'lists' => $lists,
            'tags' => $tags,
            'contact' => $contact
        ];

        $this->viewWithLayout('email_campaigns/contacts/create', 'main', $data);
    }

    public function contactSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/contacts');
            return;
        }

        $email = strtolower(trim($_POST['email'] ?? ''));
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = 'Please provide a valid email address.';
            $this->redirect('index.php?route=email_campaigns/contactCreate');
            return;
        }

        $listIds = isset($_POST['list_ids']) && is_array($_POST['list_ids']) ? array_map('intval', $_POST['list_ids']) : [];
        $tagIds = isset($_POST['tag_ids']) && is_array($_POST['tag_ids']) ? array_map('intval', $_POST['tag_ids']) : [];

        // Custom fields from form
        $customFields = [];
        if (!empty($_POST['cf_key']) && is_array($_POST['cf_key'])) {
            foreach ($_POST['cf_key'] as $idx => $key) {
                $k = trim($key);
                $v = trim($_POST['cf_val'][$idx] ?? '');
                if ($k !== '') {
                    $customFields[$k] = $v;
                }
            }
        }

        try {
            $contactId = $this->contactModel->upsertContact([
                'email' => $email,
                'first_name' => trim($_POST['first_name'] ?? ''),
                'last_name' => trim($_POST['last_name'] ?? ''),
                'company_name' => trim($_POST['company_name'] ?? ''),
                'status' => in_array($_POST['status'] ?? '', ['subscribed', 'unsubscribed'], true) ? $_POST['status'] : 'subscribed',
                'source' => trim($_POST['source'] ?? 'manual_entry'),
                'consent_type' => trim($_POST['consent_type'] ?? 'explicit_optin'),
                'consent_notes' => trim($_POST['consent_notes'] ?? ''),
                'consent_ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
                'custom_fields' => $customFields,
                'list_ids' => $listIds,
                'tag_ids' => $tagIds,
                'allow_resubscribe' => (($_POST['status'] ?? '') === 'subscribed')
            ]);

            CampaignAudit::log((int)($_SESSION['user_id'] ?? 0), 'contact.saved', 'contact', $contactId, [
                'email' => $email
            ]);

            $_SESSION['flash_success'] = 'Contact saved successfully.';
            $this->redirect('index.php?route=email_campaigns/contacts');
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Failed to save contact: ' . $e->getMessage();
            $this->redirect('index.php?route=email_campaigns/contactCreate');
        }
    }

    public function contactDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/contacts');
            return;
        }

        $contactId = (int)($_POST['contact_id'] ?? 0);
        if ($contactId > 0) {
            $this->contactModel->deleteContact($contactId, (int)($_SESSION['user_id'] ?? 0));
            $_SESSION['flash_success'] = 'Contact and all associated data permanently deleted.';
        }

        $this->redirect('index.php?route=email_campaigns/contacts');
    }

    public function contactExport() {
        $contactId = (int)($_GET['id'] ?? 0);
        $exportData = $this->contactModel->exportGdprData($contactId);

        if (!$exportData) {
            $_SESSION['flash_error'] = 'Contact not found for export.';
            $this->redirect('index.php?route=email_campaigns/contacts');
            return;
        }

        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="gdpr_export_contact_' . $contactId . '.json"');
        echo json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit();
    }

    // =========================================================================
    // 4. CSV IMPORT & DELIVERABILITY VALIDATION (PHASE 2)
    // =========================================================================

    public function import() {
        $lists = $this->listModel->getAllLists();
        $tags = $this->tagModel->getAllTags();

        $data = [
            'title' => 'Import Contacts via CSV | Raptor CRM',
            'active_tab' => 'email_campaigns_contacts',
            'lists' => $lists,
            'tags' => $tags,
            'consent_types' => CampaignContact::CONSENT_TYPES
        ];

        $this->viewWithLayout('email_campaigns/contacts/import', 'main', $data);
    }

    /**
     * Download a ready-to-fill sample CSV template (email-only or full fields).
     */
    public function downloadSampleCsv() {
        $format = trim($_GET['format'] ?? 'email_only');
        $sample = ContactImportService::getSampleCsvContent($format);

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $sample['filename'] . '"');
        header('Cache-Control: no-store, no-cache');
        echo $sample['content'];
        exit();
    }

    public function importProcess() {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/import');
            return;
        }

        if (empty($_FILES['csv_file']['tmp_name']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash_error'] = 'Please upload a valid CSV file.';
            $this->redirect('index.php?route=email_campaigns/import');
            return;
        }

        $uploadedFile = $_FILES['csv_file']['tmp_name'];
        $origName = $_FILES['csv_file']['name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        if ($ext !== 'csv') {
            $_SESSION['flash_error'] = 'Invalid file format. Only .csv files are supported.';
            $this->redirect('index.php?route=email_campaigns/import');
            return;
        }

        // Require consent acknowledgement checkbox
        if (empty($_POST['confirm_consent'])) {
            $_SESSION['flash_error'] = 'Compliance Error: You must confirm that you have valid, lawful consent to send emails to these contacts.';
            $this->redirect('index.php?route=email_campaigns/import');
            return;
        }

        $listIds = isset($_POST['list_ids']) && is_array($_POST['list_ids']) ? array_map('intval', $_POST['list_ids']) : [];
        $tagIds = isset($_POST['tag_ids']) && is_array($_POST['tag_ids']) ? array_map('intval', $_POST['tag_ids']) : [];
        $checkMx = !empty($_POST['check_mx']);
        $consentType = trim($_POST['consent_type'] ?? 'explicit_optin');
        $consentSource = trim($_POST['consent_source'] ?? 'csv_import');

        $options = [
            'list_ids' => $listIds,
            'tag_ids' => $tagIds,
            'check_mx' => $checkMx,
            'consent_type' => $consentType,
            'consent_source' => $consentSource,
            'consent_notes' => 'Imported via CSV: ' . htmlspecialchars($origName)
        ];

        $res = ContactImportService::processCsv($uploadedFile, $options, (int)($_SESSION['user_id'] ?? 0));

        if (!$res['success']) {
            $_SESSION['flash_error'] = 'CSV Import Failed: ' . ($res['error'] ?? 'Unknown error');
            $this->redirect('index.php?route=email_campaigns/import');
            return;
        }

        $msg = sprintf(
            'Import complete! Successfully imported: %d, Skipped/Duplicates: %d, Rejected (invalid/role/disposable): %d.',
            $res['imported'],
            $res['skipped'],
            $res['rejected']
        );

        if (!empty($res['reject_report_url'])) {
            $msg .= ' <a href="' . htmlspecialchars($res['reject_report_url']) . '" class="btn btn-sm btn-outline-danger ms-2" download><i class="fa-solid fa-download me-1"></i>Download Error Report</a>';
        }

        $_SESSION['flash_success'] = $msg;
        $this->redirect('index.php?route=email_campaigns/contacts');
    }

    // =========================================================================
    // 5. INTERNAL PAYROLL EMPLOYEE SYNCHRONIZATION (PHASE 2)
    // =========================================================================

    public function syncInternal() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/lists');
            return;
        }

        $listId = (int)($_POST['list_id'] ?? 0);
        if ($listId <= 0) {
            $_SESSION['flash_error'] = 'Invalid list ID for employee sync.';
            $this->redirect('index.php?route=email_campaigns/lists');
            return;
        }

        $res = $this->contactModel->syncInternalEmployees($listId, (int)($_SESSION['user_id'] ?? 0));

        if ($res['success']) {
            $_SESSION['flash_success'] = sprintf(
                'Successfully synced %d internal employees to the list! (Strictly name and email projected; zero payroll/financial data exposed).',
                $res['synced_count']
            );
        } else {
            $_SESSION['flash_error'] = 'Failed to sync internal employees: ' . ($res['error'] ?? 'Unknown error');
        }

        $this->redirect('index.php?route=email_campaigns/lists');
    }

    // =========================================================================
    // 6. LISTS MANAGEMENT (PHASE 2)
    // =========================================================================

    public function lists() {
        $lists = $this->listModel->getAllLists();

        $data = [
            'title' => 'Email Lists & Subscriber Audiences | Raptor CRM',
            'active_tab' => 'email_campaigns_lists',
            'lists' => $lists
        ];

        $this->viewWithLayout('email_campaigns/lists/index', 'main', $data);
    }

    public function listSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/lists');
            return;
        }
        $this->validateCsrf();

        $listId = (int)($_POST['list_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $isInternal = !empty($_POST['is_internal']);
        $optinMode = in_array($_POST['optin_mode'] ?? '', ['single', 'double'], true) ? $_POST['optin_mode'] : 'single';
        $listCategory = in_array($_POST['list_category'] ?? '', ['marketing_optin', 'cold_outreach'], true)
            ? $_POST['list_category']
            : 'marketing_optin';

        if (empty($name)) {
            $_SESSION['flash_error'] = 'List name cannot be empty.';
            $this->redirect('index.php?route=email_campaigns/lists');
            return;
        }

        try {
            if ($listId > 0) {
                $this->listModel->updateList($listId, $name, $desc, $optinMode, $listCategory);
                $_SESSION['flash_success'] = 'List updated successfully.';
            } else {
                $newListId = $this->listModel->createList($name, $desc, $isInternal, $optinMode, (int)($_SESSION['user_id'] ?? 0), $listCategory);
                $_SESSION['flash_success'] = 'List created successfully.';
            }
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Error saving list: ' . $e->getMessage();
        }

        $this->redirect('index.php?route=email_campaigns/lists');
    }

    public function listDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/lists');
            return;
        }

        $listId = (int)($_POST['list_id'] ?? 0);
        if ($listId > 0) {
            $this->listModel->deleteList($listId);
            $_SESSION['flash_success'] = 'List deleted successfully.';
        }

        $this->redirect('index.php?route=email_campaigns/lists');
    }

    // =========================================================================
    // 7. DYNAMIC SEGMENTS & FILTER BUILDER (PHASE 2)
    // =========================================================================

    public function segments() {
        $segments = $this->segmentModel->getAllSegments();
        $lists = $this->listModel->getAllLists();
        $tags = $this->tagModel->getAllTags();

        $data = [
            'title' => 'Audience Segments & Filter Builder | Raptor CRM',
            'active_tab' => 'email_campaigns_segments',
            'segments' => $segments,
            'lists' => $lists,
            'tags' => $tags,
            'operators' => CampaignSegment::OPERATORS
        ];

        $this->viewWithLayout('email_campaigns/segments/index', 'main', $data);
    }

    public function segmentSave() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/segments');
            return;
        }

        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $matchType = in_array($_POST['match_type'] ?? '', ['all', 'any'], true) ? $_POST['match_type'] : 'all';

        // Parse dynamic rules
        $rules = [];
        if (!empty($_POST['rule_field']) && is_array($_POST['rule_field'])) {
            foreach ($_POST['rule_field'] as $idx => $field) {
                $f = trim($field);
                $op = trim($_POST['rule_operator'][$idx] ?? 'equals');
                $val = trim($_POST['rule_value'][$idx] ?? '');
                if ($f !== '') {
                    $rules[] = [
                        'field' => $f,
                        'operator' => $op,
                        'value' => $val
                    ];
                }
            }
        }

        try {
            $segmentId = (int)($_POST['segment_id'] ?? 0);
            $this->segmentModel->saveSegment([
                'segment_id' => $segmentId,
                'name' => $name,
                'description' => $description,
                'match_type' => $matchType,
                'rules' => $rules
            ], (int)($_SESSION['user_id'] ?? 0));

            $_SESSION['flash_success'] = 'Audience segment saved successfully.';
        } catch (Throwable $e) {
            $_SESSION['flash_error'] = 'Failed to save segment: ' . $e->getMessage();
        }

        $this->redirect('index.php?route=email_campaigns/segments');
    }

    public function segmentDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/segments');
            return;
        }

        $segmentId = (int)($_POST['segment_id'] ?? 0);
        if ($segmentId > 0) {
            $this->segmentModel->deleteSegment($segmentId);
            $_SESSION['flash_success'] = 'Segment deleted successfully.';
        }

        $this->redirect('index.php?route=email_campaigns/segments');
    }

    public function segmentPreview() {
        $segmentId = (int)($_GET['id'] ?? 0);
        $count = $this->segmentModel->countMatchingContacts($segmentId);

        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'count' => $count]);
        exit();
    }

    // =========================================================================
    // 8. GLOBAL SUPPRESSION LIST (PHASE 2)
    // =========================================================================

    public function suppressions() {
        $filters = [
            'search' => trim($_GET['search'] ?? ''),
            'reason' => trim($_GET['reason'] ?? '')
        ];

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = 50;
        $offset = ($page - 1) * $limit;

        $totalCount = $this->suppressionModel->countSuppressions($filters);
        $suppressions = $this->suppressionModel->getSuppressions($filters, $limit, $offset);
        $totalPages = (int)ceil($totalCount / $limit);

        $data = [
            'title' => 'Global Suppression List | Raptor CRM',
            'active_tab' => 'email_campaigns_suppressions',
            'suppressions' => $suppressions,
            'total_count' => $totalCount,
            'current_page' => $page,
            'total_pages' => $totalPages,
            'filters' => $filters,
            'reasons' => CampaignSuppression::REASONS
        ];

        $this->viewWithLayout('email_campaigns/suppressions/index', 'main', $data);
    }

    public function suppressionAdd() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/suppressions');
            return;
        }

        $email = strtolower(trim($_POST['email'] ?? ''));
        $reason = trim($_POST['reason'] ?? 'admin_manual');
        $notes = trim($_POST['notes'] ?? 'Manually added by administrator');

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $_SESSION['flash_error'] = 'Invalid email address provided.';
            $this->redirect('index.php?route=email_campaigns/suppressions');
            return;
        }

        $res = $this->suppressionModel->suppress($email, $reason, $notes);
        if ($res) {
            CampaignAudit::log((int)($_SESSION['user_id'] ?? 0), 'suppression.manual_added', 'suppression', null, [
                'email' => $email,
                'reason' => $reason
            ]);
            $_SESSION['flash_success'] = 'Email successfully added to the Global Suppression List. It will never be emailed again.';
        } else {
            $_SESSION['flash_error'] = 'Failed to add email to suppression list.';
        }

        $this->redirect('index.php?route=email_campaigns/suppressions');
    }

    public function suppressionRemove() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('index.php?route=email_campaigns/suppressions');
            return;
        }

        // Only Admin or CEO can remove an email from suppression
        $role = $_SESSION['user_role'] ?? '';
        if (!in_array($role, ['admin', 'ceo'], true)) {
            $_SESSION['flash_error'] = 'Deliverability Protection: Only Super Administrators can un-suppress an address.';
            $this->redirect('index.php?route=email_campaigns/suppressions');
            return;
        }

        $email = strtolower(trim($_POST['email'] ?? ''));
        $retRoute = (($_POST['return_to'] ?? '') === 'bounced') ? 'email_campaigns/bounced' : 'email_campaigns/suppressions';
        if (!empty($email)) {
            $this->suppressionModel->remove($email);
            CampaignAudit::log((int)($_SESSION['user_id'] ?? 0), 'suppression.removed', 'suppression', null, [
                'email' => $email
            ]);
            $_SESSION['flash_success'] = 'Address removed from suppression list.';
        }

        $this->redirect('index.php?route=' . $retRoute);
    }

    /**
     * Separate Bounced Emails directory view (Hard Bounces & Repeated Soft Bounces).
     */
    public function bounced() {
        $filters = [
            'search'      => trim($_GET['search'] ?? ''),
            'bounce_type' => trim($_GET['bounce_type'] ?? ''),
            'campaign_id' => !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : 0,
        ];

        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = 50;
        $offset = ($page - 1) * $limit;

        $totalCount = $this->suppressionModel->countBouncedEmails($filters);
        $bounced = $this->suppressionModel->getBouncedEmails($filters, $limit, $offset);
        $summary = $this->suppressionModel->getBouncedSummary();
        $totalPages = max(1, (int)ceil($totalCount / $limit));

        $campaigns = [];
        try {
            $db = Database::getInstance()->getConnection();
            $campaigns = $db->query('SELECT campaign_id, name FROM campaigns_broadcast ORDER BY campaign_id DESC LIMIT 100')->fetchAll(PDO::FETCH_OBJ) ?: [];
        } catch (Throwable $e) {
        }

        $this->viewWithLayout('email_campaigns/bounced/index', 'main', [
            'title'         => 'Bounced Emails | Raptor CRM',
            'active_tab'    => 'email_campaigns_bounced',
            'bounced'       => $bounced,
            'summary'       => $summary,
            'total_count'   => $totalCount,
            'current_page'  => $page,
            'total_pages'   => $totalPages,
            'filters'       => $filters,
            'campaigns'     => $campaigns,
        ]);
    }

    /**
     * Export filtered bounced email list as RFC-safe CSV.
     */
    public function bouncedExport() {
        $filters = [
            'search'      => trim($_GET['search'] ?? ''),
            'bounce_type' => trim($_GET['bounce_type'] ?? ''),
            'campaign_id' => !empty($_GET['campaign_id']) ? (int)$_GET['campaign_id'] : 0,
        ];
        $rows = $this->suppressionModel->getBouncedEmails($filters, 1000, 0);

        $safeCsvCell = static function(string $val): string {
            if ($val !== '' && preg_match('/^[=+\-@\t\r]/', $val)) {
                return "'" . $val;
            }
            return $val;
        };

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="raptor_bounced_emails_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Email', 'Contact Name', 'Company', 'Bounce Type', 'Source Campaign', 'Diagnostic / Notes', 'Bounced At']);
        foreach ($rows as $r) {
            $fullName = trim((string)($r->first_name ?? '') . ' ' . (string)($r->last_name ?? ''));
            fputcsv($out, [
                $safeCsvCell((string)($r->email ?? '')),
                $safeCsvCell($fullName),
                $safeCsvCell((string)($r->company_name ?? '')),
                $safeCsvCell((string)($r->reason ?? 'hard_bounce')),
                $safeCsvCell((string)($r->campaign_name ?? ($r->source_campaign_id ? ('Campaign #' . $r->source_campaign_id) : 'SES Sync / Import'))),
                $safeCsvCell((string)($r->notes ?? '')),
                $safeCsvCell((string)($r->created_at ?? '')),
            ]);
        }
        fclose($out);
        exit();
    }

    /**
     * Pre-Campaign Email Verification Check (AJAX): checks syntax, disposable domains,
     * domain typos, no-reply traps, suppression history, and live DNS MX before launch.
     */
    public function verifyAudienceAjax() {
        $this->requirePermission('email_campaigns', 'view');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Method not allowed']);
            exit();
        }
        $this->validateCsrf();
        header('Content-Type: application/json');

        $listId = (int)($_POST['list_id'] ?? 0);
        $segmentId = (int)($_POST['segment_id'] ?? 0);
        $forceRecheck = !empty($_POST['force_recheck']);

        if ($listId === 0 && $segmentId <= 0) {
            echo json_encode(['success' => false, 'error' => 'Please select a Subscriber List or Dynamic Segment first.']);
            exit();
        }

        if (!class_exists('AudienceVerificationService') && file_exists(APPROOT . '/services/AudienceVerificationService.php')) {
            require_once APPROOT . '/services/AudienceVerificationService.php';
        }
        if (!class_exists('ContactImportService') && file_exists(APPROOT . '/services/ContactImportService.php')) {
            require_once APPROOT . '/services/ContactImportService.php';
        }

        try {
            $db = Database::getInstance()->getConnection();
            $res = AudienceVerificationService::verifyTargetAudience($db, $listId, $segmentId, [
                'force_recheck' => $forceRecheck,
                'persist_status' => true,
            ]);
            echo json_encode($res);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    /**
     * Exclude risky/dead-domain contacts identified by pre-campaign verification.
     */
    public function suppressInvalidAudienceAjax() {
        $this->requirePermission('email_campaigns', 'edit');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Method not allowed']);
            exit();
        }
        $this->validateCsrf();
        header('Content-Type: application/json');

        $rawIds = $_POST['contact_ids'] ?? '';
        $ids = is_array($rawIds) ? $rawIds : explode(',', (string)$rawIds);

        if (!class_exists('AudienceVerificationService') && file_exists(APPROOT . '/services/AudienceVerificationService.php')) {
            require_once APPROOT . '/services/AudienceVerificationService.php';
        }

        try {
            $db = Database::getInstance()->getConnection();
            $updated = AudienceVerificationService::markContactsExcluded($db, $ids);
            echo json_encode(['success' => true, 'excluded_count' => $updated]);
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }
}
