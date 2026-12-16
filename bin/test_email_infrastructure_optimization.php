<?php
/**
 * Raptor CRM — Phase 10 Production Readiness & Email Infrastructure Optimization Suite
 *
 * Verifies all 12 core requirements:
 *  1. SMTP configuration & 454 throttling / transient classification
 *  2. Dedicated transactional email queue isolation & instant dispatch
 *  3. Category-aware campaign scheduling (marketing_optin vs cold_outreach) & daily_send_limit
 *  4. Duplicate prevention (idempotency keys & deduplication)
 *  5. AWS SNS RSA cryptographic signature verification & SSRF protection
 *  6. All 7 AWS SES events (Send, Delivery, Hard/Soft Bounce, Complaint, Reject, DeliveryDelay, Subscription)
 *  7. Domain auto-quarantine at >=2% bounce or >=0.1% complaint (no automatic bypass failover)
 *  8. Unsubscribe & suppression eligibility enforcement
 *  9. Queue worker recovery of stale processing locks
 * 10. Campaign pause / resume lifecycle & SES throttling retry with exponential backoff
 * 11. Contact import verification_status, consent_source & cold vs opt-in list isolation
 * 12. Domain governance, custom MAIL FROM tracking, analytics & Postmaster metrics
 */

declare(strict_types=1);

define('APPROOT', dirname(__DIR__) . '/app');

require_once APPROOT . '/core/Database.php';
require_once APPROOT . '/core/Model.php';
require_once APPROOT . '/models/CampaignDomain.php';
require_once APPROOT . '/models/CampaignSuppression.php';
require_once APPROOT . '/models/CampaignList.php';
require_once APPROOT . '/models/CampaignContact.php';
require_once APPROOT . '/models/CampaignSegment.php';
require_once APPROOT . '/models/CampaignTemplate.php';
require_once APPROOT . '/models/CampaignBroadcast.php';
require_once APPROOT . '/services/EmailService.php';
require_once APPROOT . '/services/PreSendChecklistService.php';
require_once APPROOT . '/services/BlacklistMonitorService.php';
require_once APPROOT . '/services/mailers/MailerAdapterInterface.php';
require_once APPROOT . '/services/mailers/MailerSendResult.php';
require_once APPROOT . '/services/mailers/SmtpAdapter.php';
require_once APPROOT . '/services/mailers/SesAdapter.php';
require_once APPROOT . '/services/mailers/MockMailerAdapter.php';
require_once APPROOT . '/services/mailers/MailerFactory.php';
require_once APPROOT . '/services/WarmupScheduleService.php';
require_once APPROOT . '/services/MarketingSchedulerService.php';
require_once APPROOT . '/services/EmailRouterService.php';
require_once APPROOT . '/services/EmailQueueService.php';
require_once APPROOT . '/services/WebhookProcessorService.php';
require_once APPROOT . '/services/SesEventService.php';
require_once APPROOT . '/services/ContactImportService.php';
require_once APPROOT . '/services/ConsentService.php';
require_once APPROOT . '/services/DomainVerificationService.php';
require_once APPROOT . '/services/CampaignAnalyticsService.php';
require_once APPROOT . '/services/DeliverabilityHealthReportService.php';
require_once APPROOT . '/services/TrackingService.php';
require_once APPROOT . '/services/UnsubscribeService.php';

$passed = 0;
$failed = 0;

function assertOpt(bool $condition, string $label): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "====================================================================\n";
echo "  RAPTOR CRM: EMAIL INFRASTRUCTURE OPTIMIZATION (20K/DAY) TEST SUITE \n";
echo "====================================================================\n\n";

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_OBJ);
Database::setMockConnection($db);

// Base schema
$db->exec("
    CREATE TABLE settings (setting_key TEXT PRIMARY KEY, setting_value TEXT);
    CREATE TABLE users (user_id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT);
    INSERT INTO users (user_id, name, email) VALUES (1, 'Admin User', 'admin@axiora.test');

    CREATE TABLE campaign_domains (
        domain_id INTEGER PRIMARY KEY AUTOINCREMENT,
        domain_name TEXT UNIQUE NOT NULL,
        is_default INTEGER DEFAULT 0,
        spf_status TEXT DEFAULT 'unverified',
        spf_record_expected TEXT,
        dkim_status TEXT DEFAULT 'unverified',
        dkim_selector TEXT DEFAULT 'raptor',
        dkim_public_key TEXT,
        dkim_private_key_encrypted TEXT,
        dmarc_status TEXT DEFAULT 'unverified',
        dmarc_policy TEXT DEFAULT 'none',
        mx_status TEXT DEFAULT 'unverified',
        last_checked_at DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE campaign_sender_pool (
        sender_id INTEGER PRIMARY KEY AUTOINCREMENT,
        domain_id INTEGER NULL,
        domain_name TEXT NOT NULL,
        from_name TEXT NOT NULL DEFAULT 'Axiora Global Solutions',
        from_email TEXT NOT NULL UNIQUE,
        reply_to TEXT NULL,
        daily_cap_override INTEGER NULL,
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE campaign_warmup_schedules (
        warmup_id INTEGER PRIMARY KEY AUTOINCREMENT,
        domain_id INTEGER NOT NULL,
        current_stage INTEGER DEFAULT 1,
        daily_cap INTEGER DEFAULT 50,
        sent_today INTEGER DEFAULT 0,
        date_stamp DATE NOT NULL,
        is_active INTEGER DEFAULT 1,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (domain_id, date_stamp)
    );

    CREATE TABLE campaign_lists (
        list_id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        description TEXT,
        is_internal INTEGER DEFAULT 0,
        optin_mode TEXT DEFAULT 'single',
        created_by INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE campaign_contacts (
        contact_id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        first_name TEXT,
        last_name TEXT,
        company_name TEXT,
        custom_fields TEXT,
        status TEXT DEFAULT 'subscribed',
        source TEXT DEFAULT 'manual',
        consent_type TEXT DEFAULT 'explicit_optin',
        consent_timestamp DATETIME,
        consent_ip TEXT,
        consent_notes TEXT,
        is_role_account INTEGER DEFAULT 0,
        is_disposable INTEGER DEFAULT 0,
        open_count INTEGER DEFAULT 0,
        click_count INTEGER DEFAULT 0,
        last_engagement_at DATETIME,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE campaign_list_contacts (
        list_id INTEGER NOT NULL,
        contact_id INTEGER NOT NULL,
        status TEXT DEFAULT 'active',
        unsubscribed_at DATETIME,
        PRIMARY KEY (list_id, contact_id)
    );

    CREATE TABLE campaign_tags (
        tag_id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL UNIQUE
    );

    CREATE TABLE campaign_contact_tags (
        contact_id INTEGER NOT NULL,
        tag_id INTEGER NOT NULL,
        PRIMARY KEY (contact_id, tag_id)
    );

    CREATE TABLE campaign_segments (
        segment_id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        match_type TEXT DEFAULT 'all',
        rules TEXT
    );

    CREATE TABLE campaign_suppressions (
        suppression_id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT UNIQUE NOT NULL,
        reason TEXT NOT NULL,
        notes TEXT,
        source_campaign_id INTEGER,
        unsubscribed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE campaign_templates (
        template_id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        subject TEXT,
        html_body TEXT
    );

    CREATE TABLE campaigns_broadcast (
        campaign_id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_code TEXT UNIQUE NOT NULL,
        name TEXT NOT NULL,
        from_name TEXT,
        from_email TEXT,
        reply_to TEXT,
        template_id INTEGER,
        list_id INTEGER,
        segment_id INTEGER,
        subject_a TEXT,
        subject_b TEXT,
        ab_split_percent INTEGER DEFAULT 100,
        ab_winner_metric TEXT DEFAULT 'open_rate',
        preheader TEXT,
        html_content TEXT,
        plain_text_content TEXT,
        content_sha256 TEXT,
        is_ab_test INTEGER DEFAULT 0,
        track_opens INTEGER DEFAULT 1,
        track_clicks INTEGER DEFAULT 1,
        is_warmup_enabled INTEGER DEFAULT 1,
        send_interval_seconds INTEGER DEFAULT 120,
        use_domain_rotation INTEGER DEFAULT 0,
        sender_pool_json TEXT,
        communication_intent TEXT DEFAULT 'promotional',
        preflight_score INTEGER DEFAULT 100,
        preflight_report_json TEXT,
        pre_send_checklist_passed INTEGER DEFAULT 0,
        pre_send_checklist_json TEXT,
        status TEXT DEFAULT 'draft',
        scheduled_at DATETIME,
        started_at DATETIME,
        completed_at DATETIME,
        paused_reason TEXT,
        total_recipients INTEGER DEFAULT 0,
        sent_count INTEGER DEFAULT 0,
        delivered_count INTEGER DEFAULT 0,
        bounced_count INTEGER DEFAULT 0,
        complained_count INTEGER DEFAULT 0,
        unsubscribed_count INTEGER DEFAULT 0,
        open_count INTEGER DEFAULT 0,
        click_count INTEGER DEFAULT 0,
        created_by INTEGER,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE campaign_recipients (
        recipient_id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        contact_id INTEGER,
        email TEXT NOT NULL,
        first_name TEXT,
        last_name TEXT,
        company_name TEXT,
        subject_variant TEXT DEFAULT 'A',
        status TEXT DEFAULT 'pending',
        provider_message_id TEXT,
        sent_at DATETIME,
        delivered_at DATETIME,
        opened_at DATETIME,
        open_count INTEGER DEFAULT 0,
        clicked_at DATETIME,
        click_count INTEGER DEFAULT 0,
        bounce_type TEXT,
        bounce_reason TEXT,
        unsubscribe_token TEXT
    );

    CREATE TABLE campaign_email_queue (
        queue_id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER NOT NULL,
        recipient_id INTEGER NOT NULL,
        assigned_domain TEXT,
        assigned_from_email TEXT,
        assigned_from_name TEXT,
        assigned_reply_to TEXT,
        sender_domain TEXT,
        sender_email TEXT,
        sender_name TEXT,
        sender_reply_to TEXT,
        status TEXT DEFAULT 'pending',
        priority INTEGER DEFAULT 10,
        attempts INTEGER DEFAULT 0,
        max_attempts INTEGER DEFAULT 3,
        scheduled_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        dispatched_at DATETIME,
        provider_message_id TEXT,
        locked_at DATETIME,
        locked_by TEXT,
        last_error TEXT
    );

    CREATE TABLE campaign_email_events (
        event_id INTEGER PRIMARY KEY AUTOINCREMENT,
        campaign_id INTEGER,
        recipient_id INTEGER,
        contact_id INTEGER,
        event_type TEXT NOT NULL,
        ip_address TEXT,
        user_agent TEXT,
        target_url TEXT,
        payload_json TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE campaign_global_dispatch_state (
        state_id INTEGER PRIMARY KEY,
        last_dispatched_at DATETIME,
        last_campaign_id INTEGER,
        last_recipient_id INTEGER,
        lock_owner TEXT,
        lock_expires_at DATETIME,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
    INSERT INTO campaign_global_dispatch_state (state_id) VALUES (1);

    CREATE TABLE campaign_domain_dispatch_state (
        domain_name TEXT PRIMARY KEY,
        last_dispatched_at DATETIME,
        last_campaign_id INTEGER,
        last_recipient_id INTEGER,
        lock_owner TEXT,
        lock_expires_at DATETIME,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE marketing_consent_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        contact_id INTEGER NOT NULL,
        brand_id INTEGER,
        channel TEXT NOT NULL,
        purpose TEXT NOT NULL,
        action TEXT NOT NULL,
        legal_basis TEXT,
        evidence_ref TEXT,
        notice_version TEXT,
        occurred_at DATETIME NOT NULL
    );

    CREATE TABLE campaign_audit_logs (
        log_id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER,
        action TEXT NOT NULL,
        entity_type TEXT,
        entity_id INTEGER,
        details_json TEXT,
        ip_address TEXT,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    );
");

// Apply Migration 0080 directly
require __DIR__ . '/../migrations/0080_email_infrastructure_optimization.php';
CampaignBroadcast::resetSchemaCache();
EmailQueueService::resetSchemaCache();

// Custom mock adapter with toggleable 454 throttling simulation
class TestInfraMockAdapter extends MockMailerAdapter {
    public static ?MailerSendResult $overrideResult = null;
    public function send(array $message): MailerSendResult {
        if (self::$overrideResult !== null) {
            return self::$overrideResult;
        }
        return parent::send($message);
    }
}

$mockMailer = new TestInfraMockAdapter();
MailerFactory::setAdapter($mockMailer);

echo "[1/12] Testing SMTP transient classification (454 throttling vs permanent 550)...\n";
assertOpt(SmtpAdapter::isTransientSmtpError('454 4.7.0 Throttling failure: Daily message quota exceeded.'), 'SMTP 454 Throttling classified as transient');
assertOpt(SmtpAdapter::isTransientSmtpError('454 Maximum sending rate exceeded'), 'SES maximum sending rate classified as transient');
assertOpt(!SmtpAdapter::isTransientSmtpError('550 5.1.1 User unknown in virtual mailbox table'), 'SMTP 550 permanent reject NOT transient');

echo "[2/12] Testing Migration 0080 tables, Domain Governance & Category Isolation...\n";
$domModel = new CampaignDomain();
$optinDomId = $domModel->createDomain('optin.axiora.test', 'raptor', true);
$coldDomId  = $domModel->createDomain('cold.axiora.test', 'raptor', false);
$txDomId    = $domModel->createDomain('tx.axiora.test', 'raptor', false);
$db->exec("UPDATE campaign_domains SET spf_status='valid', dkim_status='valid', dmarc_status='valid', mx_status='valid'");
$domModel->configureDomainGovernance($optinDomId, [
    'category_scope' => CampaignDomain::CATEGORY_MARKETING_OPTIN,
    'ses_configuration_set' => 'marketing-optin',
    'custom_mail_from_domain' => 'bounce.optin.axiora.test',
    'daily_limit_override' => 5000
]);
$domModel->configureDomainGovernance($coldDomId, [
    'category_scope' => CampaignDomain::CATEGORY_COLD_OUTREACH,
    'ses_configuration_set' => 'marketing-outreach',
    'daily_limit_override' => 720
]);
$domModel->configureDomainGovernance($txDomId, [
    'category_scope' => CampaignDomain::CATEGORY_TRANSACTIONAL,
    'ses_configuration_set' => 'transactional-emails',
    'daily_limit_override' => 20000
]);

$authOptinValid = $domModel->isDomainAuthorizedForCategory('optin.axiora.test', EmailRouterService::CATEGORY_MARKETING_OPTIN);
$authCrossBlock = $domModel->isDomainAuthorizedForCategory('cold.axiora.test', EmailRouterService::CATEGORY_MARKETING_OPTIN);
assertOpt($authOptinValid['authorized'] === true && ($authOptinValid['domain']->ses_configuration_set ?? '') === 'marketing-optin', 'Opt-in domain authorized for marketing_optin with marketing-optin Config Set');
assertOpt($authCrossBlock['authorized'] === false, 'Cold outreach domain blocked from marketing_optin category');

$reqDns = DomainVerificationService::getRequiredDnsRecords($domModel->getById($optinDomId));
assertOpt(isset($reqDns['spf'], $reqDns['dkim'], $reqDns['dmarc'], $reqDns['mx']), 'Domain DNS helper generates complete SPF/DKIM/DMARC/MX guide without touching live DNS');

echo "[3/12] Testing Transactional Queue Isolation, Instant Dispatch & Idempotency...\n";
TestInfraMockAdapter::reset();
TestInfraMockAdapter::$overrideResult = null;
// Simulate recent marketing dispatch so global marketing scheduler is on cooldown
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now') WHERE state_id = 1");

$txBlockedCross = EmailQueueService::enqueueTransactionalEmail([
    'to_email' => 'payroll-user@example.com',
    'from_email' => 'noreply@optin.axiora.test',
    'subject' => 'Cross-domain check',
    'html_body' => '<p>Test</p>'
]);
assertOpt($txBlockedCross['success'] === false, 'Transactional send rejected on marketing_optin-locked domain');

$tx1 = EmailQueueService::enqueueTransactionalEmail([
    'to_email' => 'payroll-user@example.com',
    'from_email' => 'noreply@tx.axiora.test',
    'subject' => 'Payslip Ready',
    'html_body' => '<p>Payslip PDF attached.</p>',
    'idempotency_key' => 'tx-payslip-1001'
]);
$txDup = EmailQueueService::enqueueTransactionalEmail([
    'to_email' => 'payroll-user@example.com',
    'from_email' => 'noreply@tx.axiora.test',
    'subject' => 'Payslip Ready',
    'html_body' => '<p>Duplicate attempt</p>',
    'idempotency_key' => 'tx-payslip-1001'
]);
assertOpt($tx1['success'] === true && $tx1['duplicate_prevented'] === false, 'Transactional email enqueued');
assertOpt($txDup['success'] === true && $txDup['duplicate_prevented'] === true && $txDup['tx_queue_id'] === $tx1['tx_queue_id'], 'Transactional idempotency_key prevents duplicate queuing');

$txRun = EmailQueueService::processTransactionalQueue(10, 'test_tx_worker');
assertOpt($txRun['sent'] === 1 && count(TestInfraMockAdapter::getDispatchedMessages()) === 1, 'Transactional queue dispatches immediately despite active marketing cooldown');

echo "[4/12] Testing Contact Import Validation, Segmentation Isolation & Consents...\n";
$listModel = new CampaignList();
$optinListId = $listModel->createList('Subscribed Newsletter', 'Opt-in subscribers', false, 'double', 1, CampaignList::CATEGORY_MARKETING_OPTIN);
$coldListId  = $listModel->createList('Cold SaaS Prospects', 'Outreach list', false, 'single', 1, CampaignList::CATEGORY_COLD_OUTREACH);

$tmpPurchasedCsv = sys_get_temp_dir() . '/test_purchased_' . uniqid() . '.csv';
file_put_contents($tmpPurchasedCsv, "email\nlead1@example.com\n");
$purchasedRes = ContactImportService::processCsv($tmpPurchasedCsv, [
    'list_ids' => [$optinListId],
    'check_mx' => false,
    'consent_type' => 'explicit_optin',
    'consent_source' => 'purchased'
], 1);
@unlink($tmpPurchasedCsv);
assertOpt($purchasedRes['success'] === false, 'Purchased contact source blocked cleanly');

$tmpMixCsv = sys_get_temp_dir() . '/test_mix_' . uniqid() . '.csv';
file_put_contents($tmpMixCsv, "email\nprospect@b2b-example.com\n");
$mixRes = ContactImportService::processCsv($tmpMixCsv, [
    'list_ids' => [$optinListId],
    'check_mx' => false,
    'consent_type' => 'legitimate_interest',
    'consent_source' => 'b2b_outreach'
], 1);
assertOpt($mixRes['success'] === false, 'Cold B2B prospects prevented from importing into Permission-Based Opt-In list');

$okImport = ContactImportService::processCsv($tmpMixCsv, [
    'list_ids' => [$coldListId],
    'check_mx' => false,
    'consent_type' => 'legitimate_interest',
    'consent_source' => 'b2b_outreach'
], 1);
@unlink($tmpMixCsv);
assertOpt($okImport['success'] === true && $okImport['imported'] === 1, 'Cold B2B CSV imports cleanly into Cold B2B Outreach list');

$contactModel = new CampaignContact();
$cCold = $contactModel->getByEmail('prospect@b2b-example.com');
assertOpt($cCold && ($cCold->verification_status ?? '') === 'syntax_valid' && ($cCold->consent_source ?? '') === 'b2b_outreach', 'Contact persistence records verification_status & consent_source');

echo "[5/12] Testing Intelligent Email Router & Category Pacing Controls...\n";
$contactModel->upsertContact([
    'email' => 'alice@example.com',
    'first_name' => 'Alice',
    'consent_type' => 'explicit_optin',
    'consent_source' => 'webform',
    'verification_status' => 'mx_verified',
    'list_ids' => [$optinListId]
]);
$contactModel->upsertContact([
    'email' => 'bob@example.com',
    'first_name' => 'Bob',
    'consent_type' => 'explicit_optin',
    'consent_source' => 'webform',
    'verification_status' => 'mx_verified',
    'list_ids' => [$optinListId]
]);

assertOpt(MarketingSchedulerService::getEffectiveCategoryInterval('transactional', 120, $db) === 0, 'Transactional interval is 0s');
assertOpt(MarketingSchedulerService::getEffectiveCategoryInterval('marketing_optin', 20, $db) === 20, 'Opt-in marketing honors configurable interval (>= 15s)');
assertOpt(MarketingSchedulerService::getEffectiveCategoryInterval('cold_outreach', 20, $db) === 120, 'Cold outreach clamps aggressive interval up to >= 120s floor');

$eligBad = EmailRouterService::evaluateEligibility([
    'email' => 'throwaway@mailinator.com',
    'category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'from_email' => 'news@optin.axiora.test'
]);
assertOpt($eligBad['eligible'] === false, 'Router blocks disposable email domains upfront');

$eligScraped = EmailRouterService::evaluateEligibility([
    'email' => 'alice@example.com',
    'category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'consent_type' => 'scraped',
    'from_email' => 'news@optin.axiora.test'
]);
assertOpt($eligScraped['eligible'] === false, 'Router blocks scraped consent basis');

echo "[6/12] Testing Campaign Launch, Idempotency Keys, Pause/Resume & SES 454 Backoff...\n";
$bModel = new CampaignBroadcast();
$campId = $bModel->saveCampaign([
    'name' => 'Opt-In Spring Update',
    'from_name' => 'Axiora Marketing',
    'from_email' => 'news@optin.axiora.test',
    'reply_to' => 'support@optin.axiora.test',
    'list_id' => $optinListId,
    'subject_a' => 'Welcome {{first_name}}',
    'html_content' => '<p>Hello {{first_name}}, read our update.</p><p>Axiora Global Solutions, Cyber City, Hyderabad, India | <a href="{{unsubscribe_url}}">Unsubscribe</a></p>',
    'plain_text_content' => "Hello {{first_name}}, read our update.\n\nAxiora Global Solutions, Cyber City, Hyderabad, India | Unsubscribe: {{unsubscribe_url}}",
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'send_interval_seconds' => 20,
    'daily_send_limit' => 200,
    'bounce_pause_threshold' => 2.0,
    'complaint_pause_threshold' => 0.1
], 1);

$launchRes = $bModel->launchCampaign($campId, 1);
if (empty($launchRes['success'])) {
    echo "    [DEBUG] launchCampaign error: " . ($launchRes['error'] ?? 'unknown') . "\n";
}
assertOpt($launchRes['success'] === true && ($launchRes['queued_count'] ?? 0) === 2, 'Campaign launches and queues 2 eligible opt-in subscribers');

$qRows = $db->query("SELECT * FROM campaign_email_queue WHERE campaign_id = {$campId}")->fetchAll(PDO::FETCH_OBJ);
assertOpt(count($qRows) === 2 && !empty($qRows[0]->idempotency_key) && ($qRows[0]->ses_configuration_set ?? '') === 'marketing-optin', 'Queued rows carry idempotency_key and marketing-optin Configuration Set');

$pauseRes = $bModel->pauseCampaign($campId, 'Operator check', 1);
$campAfterPause = $bModel->getById($campId);
assertOpt($pauseRes['success'] === true && $campAfterPause->status === 'paused', 'Campaign pauses cleanly');

$resumeRes = $bModel->resumeCampaign($campId, 1);
$campAfterResume = $bModel->getById($campId);
assertOpt($resumeRes['success'] === true && $campAfterResume->status === 'queued', 'Campaign resumes cleanly');

// Simulate 454 throttling on queue dispatch
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-5 minutes') WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-5 minutes')");
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-10 seconds') WHERE campaign_id = {$campId}");

TestInfraMockAdapter::$overrideResult = MailerSendResult::failure('454 Throttling failure: Maximum sending rate exceeded', '454', true);
$throttleBatch = EmailQueueService::processBatch(1, 5, 'worker_454_test');
$rowRetry = $db->query("SELECT status, attempts, last_error, scheduled_at FROM campaign_email_queue WHERE campaign_id = {$campId} ORDER BY queue_id ASC LIMIT 1")->fetch(PDO::FETCH_OBJ);
assertOpt($rowRetry && $rowRetry->status === 'pending' && (int)$rowRetry->attempts === 1 && str_contains((string)$rowRetry->last_error, '454'), 'SMTP 454 throttling requeues item with attempt counter for exponential backoff');

echo "[7/12] Testing Stale Queue Worker Lock Recovery (Crash/Restart Safety)...\n";
$firstQid  = isset($qRows[0]) ? (int)$qRows[0]->queue_id : 0;
$secondQid = isset($qRows[1]) ? (int)$qRows[1]->queue_id : 0;
if ($firstQid > 0) {
    $db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '+5 minutes') WHERE queue_id = {$firstQid}");
}
if ($secondQid > 0) {
    $db->exec("UPDATE campaign_email_queue SET status = 'processing', locked_by = 'dead_worker_99', locked_at = datetime('now', '-10 minutes'), scheduled_at = datetime('now', '-1 minute') WHERE queue_id = {$secondQid}");
}
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-5 minutes'), lock_owner = NULL, lock_expires_at = NULL WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-5 minutes'), lock_owner = NULL, lock_expires_at = NULL");
TestInfraMockAdapter::$overrideResult = null;
$recoverBatch = EmailQueueService::processBatch(2, 5, 'recovery_worker');
$recoveredRow = $secondQid > 0 ? $db->query("SELECT status FROM campaign_email_queue WHERE queue_id = {$secondQid}")->fetch(PDO::FETCH_OBJ) : null;
assertOpt($recoveredRow && $recoveredRow->status === 'sent' && ($recoverBatch['sent'] ?? 0) >= 1, 'Stale processing lock (>5m old) automatically recovered and dispatched');

echo "[8/12] Testing AWS SNS Cryptographic Signature Verification & SSRF Guard...\n";
assertOpt(SesEventService::isOfficialAwsSnsUrl('https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem'), 'Official AWS SNS HTTPS endpoint passes URL validator');
assertOpt(!SesEventService::isOfficialAwsSnsUrl('https://evil.example.com/sns.pem'), 'Untrusted non-AWS SigningCertURL rejected');
assertOpt(!SesEventService::isOfficialAwsSnsUrl('http://sns.us-east-1.amazonaws.com/sns.pem'), 'Insecure HTTP SNS SigningCertURL rejected');

// Generate temporary OpenSSL RSA certificate/keypair to test verifySnsSignature()
$cnfCandidates = [
    getenv('OPENSSL_CONF') ?: null,
    dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
    'C:/xampp/apache/bin/openssl.cnf',
    '/etc/ssl/openssl.cnf',
];
$opensslCnf = null;
foreach ($cnfCandidates as $cand) {
    if ($cand && file_exists($cand)) {
        $opensslCnf = $cand;
        break;
    }
}
$sslOpts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
if ($opensslCnf) {
    $sslOpts['config'] = $opensslCnf;
}
$snsPrivateKey = @openssl_pkey_new($sslOpts);
$snsVerifiedOk = false;
$snsTamperFail = false;
if ($snsPrivateKey) {
    $csr = @openssl_csr_new(['commonName' => 'sns.us-east-1.amazonaws.com'], $snsPrivateKey, $sslOpts);
    $x509 = $csr ? @openssl_csr_sign($csr, null, $snsPrivateKey, 1, $sslOpts) : false;
    $pubPem = '';
    if ($x509) {
        openssl_x509_export($x509, $pubPem);
    } else {
        $det = openssl_pkey_get_details($snsPrivateKey);
        $pubPem = $det['key'] ?? '';
    }
    if ($pubPem !== '') {
        $sampleMsg = [
            'Type' => 'Notification',
            'MessageId' => 'sns-msg-101',
            'TopicArn' => 'arn:aws:sns:us-east-1:123456789012:ses-events',
            'Subject' => 'Amazon SES Event',
            'Message' => json_encode(['eventType' => 'Send', 'mail' => ['messageId' => 'm-1', 'source' => 'news@optin.axiora.test', 'destination' => ['alice@example.com']]]),
            'Timestamp' => '2026-12-01T12:00:00.000Z',
            'SignatureVersion' => '2',
            'SigningCertURL' => 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-123.pem',
        ];
        $canonical = SesEventService::buildSnsCanonicalString($sampleMsg);
        $rawSig = '';
        openssl_sign($canonical, $rawSig, $snsPrivateKey, OPENSSL_ALGO_SHA256);
        $sampleMsg['Signature'] = base64_encode($rawSig);

        $fetcher = fn(string $u): string => $pubPem;
        $snsVerifiedOk = SesEventService::verifySnsSignature($sampleMsg, $fetcher);

        $tampered = $sampleMsg;
        $tampered['Message'] = '{"eventType":"Complaint"}';
        $snsTamperFail = !SesEventService::verifySnsSignature($tampered, $fetcher);
    }
}
assertOpt($snsVerifiedOk === true, 'Valid OpenSSL SHA256 AWS SNS Notification signature verified');
assertOpt($snsTamperFail === true, 'Tampered AWS SNS payload rejected by signature check');

echo "[9/12] Testing All 7 AWS SES Event Types & Hard Bounce / Complaint Suppression...\n";
$sqBaseMail = [
    'messageId' => 'ses-msg-200',
    'source' => 'news@optin.axiora.test',
    'tags' => [
        'campaign_id' => [(string)$campId],
        'category' => ['marketing_optin'],
        'ses:configuration-set' => ['marketing-optin']
    ]
];

SesEventService::processSqsMessageBody(json_encode([
    'Type' => 'Notification',
    'Message' => json_encode(['eventType' => 'Send', 'mail' => $sqBaseMail + ['destination' => ['alice@example.com']]])
]));
SesEventService::processSqsMessageBody(json_encode([
    'eventType' => 'Delivery',
    'mail' => $sqBaseMail + ['destination' => ['alice@example.com']],
    'delivery' => ['recipients' => ['alice@example.com'], 'smtpResponse' => '250 2.0.0 OK']
]));
SesEventService::processSqsMessageBody(json_encode([
    'eventType' => 'Bounce',
    'mail' => $sqBaseMail + ['destination' => ['softbounce@example.com']],
    'bounce' => ['bounceType' => 'Transient', 'bounceSubType' => 'MailboxFull', 'bouncedRecipients' => [['emailAddress' => 'softbounce@example.com', 'diagnosticCode' => '452 Mailbox full']]]
]));
SesEventService::processSqsMessageBody(json_encode([
    'eventType' => 'Bounce',
    'mail' => $sqBaseMail + ['destination' => ['hardbounce@example.com']],
    'bounce' => ['bounceType' => 'Permanent', 'bounceSubType' => 'General', 'bouncedRecipients' => [['emailAddress' => 'hardbounce@example.com', 'diagnosticCode' => '550 5.1.1 Unknown user']]]
]));
SesEventService::processSqsMessageBody(json_encode([
    'eventType' => 'Complaint',
    'mail' => $sqBaseMail + ['destination' => ['complainer@example.com']],
    'complaint' => ['complaintFeedbackType' => 'abuse', 'complainedRecipients' => [['emailAddress' => 'complainer@example.com']]]
]));
SesEventService::processSqsMessageBody(json_encode([
    'eventType' => 'Reject',
    'mail' => $sqBaseMail + ['destination' => ['virus@example.com']],
    'reject' => ['reason' => 'Bad content']
]));
SesEventService::processSqsMessageBody(json_encode([
    'eventType' => 'DeliveryDelay',
    'mail' => $sqBaseMail + ['destination' => ['delayed@example.com']],
    'deliveryDelay' => ['delayType' => 'MailboxFull', 'delayedRecipients' => [['emailAddress' => 'delayed@example.com']]]
]));
SesEventService::processSqsMessageBody(json_encode([
    'eventType' => 'Subscription',
    'mail' => $sqBaseMail + ['destination' => ['unsub-ses@example.com']],
    'subscription' => ['contactList' => 'marketing-optin-unsub']
]));

$supModel = new CampaignSuppression();
assertOpt($supModel->isSuppressed('hardbounce@example.com'), 'Permanent Hard Bounce auto-added to Global Suppression List');
assertOpt($supModel->isSuppressed('complainer@example.com'), 'Complaint auto-added to Global Suppression List');
assertOpt($supModel->isSuppressed('unsub-ses@example.com'), 'SES Subscription unsubscribe auto-added to Global Suppression List');
assertOpt(!$supModel->isSuppressed('softbounce@example.com'), 'Transient Soft Bounce NOT permanently suppressed');

echo "[10/12] Testing Notify-Only at >=2% Bounce (No Auto-Quarantine) & Manual Quarantine Gate...\n";
for ($i = 0; $i < 20; $i++) {
    SesEventService::processSesEvent([
        'eventType' => 'Send',
        'mail' => ['messageId' => 'q-send-' . $i, 'source' => 'cold@cold.axiora.test', 'destination' => ["rec{$i}@example.com"]]
    ]);
}
SesEventService::processSesEvent([
    'eventType' => 'Bounce',
    'mail' => ['messageId' => 'q-hb-1', 'source' => 'cold@cold.axiora.test', 'destination' => ['bad@example.com']],
    'bounce' => ['bounceType' => 'Permanent', 'bouncedRecipients' => [['emailAddress' => 'bad@example.com', 'diagnosticCode' => '550 User unknown']]]
]);
$coldCheck = $domModel->isDomainAuthorizedForCategory('cold.axiora.test', EmailRouterService::CATEGORY_COLD_OUTREACH);
assertOpt($coldCheck['authorized'] === true, 'Domain is NOT auto-quarantined when hard bounce rate >= 2%');

$domModel->quarantineDomain('cold.axiora.test', 'Manual quarantine test');
$routerQuarantine = EmailRouterService::evaluateEligibility([
    'email' => 'prospect@b2b-example.com',
    'category' => EmailRouterService::CATEGORY_COLD_OUTREACH,
    'from_email' => 'cold@cold.axiora.test'
]);
assertOpt($routerQuarantine['eligible'] === false, 'Intelligent Email Router still blocks sends from manually quarantined domain');

echo "[11/12] Testing Analytics Telemetry, Google Postmaster & Health Report...\n";
$db->exec("INSERT INTO google_postmaster_metrics (domain_name, metric_date, spam_rate, domain_reputation, ip_reputation) VALUES ('optin.axiora.test', '2026-12-01', 0.04, 'HIGH', 'HIGH')");
$sesBreakdown = CampaignAnalyticsService::getSesEventBreakdown(null, 168);
$domStats = CampaignAnalyticsService::getDomainSendingStats(168);
$postmaster = CampaignAnalyticsService::getPostmasterMetrics(5);
$health = DeliverabilityHealthReportService::collectHealthData();

assertOpt(($sesBreakdown['counts']['Delivery'] ?? 0) >= 1 && ($sesBreakdown['counts']['HardBounce'] ?? 0) >= 1 && ($sesBreakdown['counts']['Complaint'] ?? 0) >= 1 && ($sesBreakdown['counts']['Reject'] ?? 0) >= 1 && ($sesBreakdown['counts']['DeliveryDelay'] ?? 0) >= 1 && ($sesBreakdown['counts']['Subscription'] ?? 0) >= 1, 'SES analytics breakdown aggregates all 7 event categories');
assertOpt(count($domStats) >= 2 && count($postmaster) === 1 && (float)$postmaster[0]->spam_rate === 0.04, 'Domain stats and Google Postmaster metrics retrieved cleanly');
assertOpt(isset($health['ses_events'], $health['ses_quota'], $health['postmaster']), 'DeliverabilityHealthReportService includes SES events, quotas & Postmaster telemetry');

echo "[12/12] Testing Daily Campaign Limit Guard...\n";
$eligOverCap = EmailRouterService::evaluateEligibility([
    'email' => 'alice@example.com',
    'category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'from_email' => 'news@optin.axiora.test',
    'campaign_daily_limit' => 100,
    'campaign_sent_today' => 100
]);
assertOpt($eligOverCap['eligible'] === false, 'Campaign daily_send_limit gate blocks excess sends cleanly');

echo "[13/13] Testing Migration 0083 Clean Minimal Formatting & Protected Personal-Style Routing...\n";
$db->exec("ALTER TABLE campaign_templates ADD COLUMN category TEXT");
$db->exec("ALTER TABLE campaign_templates ADD COLUMN subject_default TEXT");
$db->exec("ALTER TABLE campaign_templates ADD COLUMN html_content TEXT");
$db->exec("ALTER TABLE campaign_templates ADD COLUMN plain_text_content TEXT");
$db->exec("ALTER TABLE campaign_templates ADD COLUMN communication_intent TEXT");
$db->exec("ALTER TABLE campaign_templates ADD COLUMN content_sha256 TEXT");
$db->exec("INSERT INTO campaign_templates (name, category, subject_default, html_content, communication_intent) VALUES
    ('College B2B Collaboration Proposal (Axiora Pulse)', 'personal', 'Sub', '<body style=\"font-family: -apple-system, sans-serif;\"><p>Untouched</p></body>', 'personal_style'),
    ('VNK Data Workshop Reg Mail Format', 'personal', 'Personal Invitation: Startup & Business Session — From Idea Validation to Scale', '<head><style>.x{color:red !important;}</style></head><body style=\"font-family: Arial, sans-serif;\"><div style=\"width: 100%; padding: 8px 4px;\"><p>Dear Founder, Confirm Workshop Attendance</p></div></body>', 'promotional')
");
require __DIR__ . '/../migrations/0083_restore_clean_times_new_roman_three_templates.php';

$threeHtmls = [
    'College Webinar' => CampaignTemplate::getPersonalTemplateCollegeWebinar(),
    'Influencer Collab' => CampaignTemplate::getPersonalTemplateInfluencerCollaboration(),
    'Workshop VNK' => CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks(),
];
foreach ($threeHtmls as $lbl => $tHtml) {
    assertOpt(str_contains($tHtml, "'Times New Roman', Times, serif") && !str_contains($tHtml, 'Segoe UI') && !str_contains($tHtml, 'Arial'), "{$lbl} uses only Times New Roman serif stack");
    assertOpt(str_contains($tHtml, 'overflow-wrap: break-word') && str_contains($tHtml, 'word-wrap: break-word'), "{$lbl} preserves fluid auto-wrap");
    assertOpt(!str_contains($tHtml, '<style') && !str_contains($tHtml, '!important') && !str_contains($tHtml, '-webkit-text-size-adjust'), "{$lbl} avoids CSS stylesheet/!important bloat that triggers Gmail Promotions");
    assertOpt(str_contains($tHtml, '<strong>') && !str_contains($tHtml, 'font-weight: 600'), "{$lbl} uses proper <strong> bold tags");
}
$untouchedB2b = $db->query("SELECT html_content FROM campaign_templates WHERE name = 'College B2B Collaboration Proposal (Axiora Pulse)'")->fetchColumn();
$vnkRow = $db->query("SELECT html_content, communication_intent FROM campaign_templates WHERE name = 'VNK Data Workshop Reg Mail Format'")->fetch(PDO::FETCH_OBJ);
assertOpt(str_contains((string)$untouchedB2b, 'sans-serif'), '4th template left untouched ("these 3 mails only")');
assertOpt($vnkRow && !str_contains($vnkRow->html_content, '<style') && $vnkRow->communication_intent === 'personal_style', 'Custom VNK row cleaned and locked to personal_style');
assertOpt(CampaignTemplate::isProtectedPersonalOutreach('Webinar Proposal mail for Colleges', '<p>Validate Before You Build</p>'), 'Protected personal outreach detector identifies Webinar Proposal cleanly');

$qpMime = EmailService::buildMimeMessage('u@example.com', 'Hema', 'contacts@axioraglobalsolutions.in', 'Axiora Global', 'Hello Hema', '<div style="font-family: \'Times New Roman\', Times, serif;"><p>Hi Hema</p></div>', 'Hi Hema', []);
assertOpt(str_contains($qpMime, 'Content-Transfer-Encoding: quoted-printable') && !str_contains($qpMime, "Subject: =?UTF-8?B?"), 'EmailService uses quoted-printable MIME encoding & clean ASCII headers for human inbox parity');
assertOpt(!str_contains(CampaignTemplate::getPersonalTemplateCollegeWebinar(), 'margin-bottom: 5px;') && !str_contains(CampaignTemplate::getPersonalTemplateInfluencerCollaboration(), 'recurring partner revenue'), 'Concise conversational copy eliminates Promotions affiliate/newsletter keywords');

require __DIR__ . '/../migrations/0086_human_compose_three_templates.php';
$wsAfter86 = $db->query("SELECT subject_default, html_content FROM campaign_templates WHERE name = 'VNK Data Workshop Reg Mail Format'")->fetch(PDO::FETCH_OBJ);
assertOpt($wsAfter86 && $wsAfter86->subject_default === "Notes on this week's startup & business discussion" && str_contains($wsAfter86->html_content, 'Times New Roman') && !str_contains($wsAfter86->html_content, '<!DOCTYPE'), 'Migration 0086 updates custom VNK Workshop format cleanly with native human-compose Times New Roman HTML');

echo "[15/15] Testing Explicit Open & Click Tracking on Personal-Style Outreach Campaigns...\n";
$trackedCampId = $bModel->saveCampaign([
    'name' => 'Tracked Workshop Personal',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $optinListId,
    'subject_a' => "Notes on this week's startup & business discussion",
    'html_content' => CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks(),
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
    'track_opens' => 1,
    'track_clicks' => 1,
], 1);
require __DIR__ . '/../migrations/0087_enable_open_click_tracking_preserve_personal.php';
$trackedCampObj = $bModel->getById($trackedCampId);
assertOpt($trackedCampObj && (int)$trackedCampObj->track_opens === 1 && (int)$trackedCampObj->track_clicks === 1 && $trackedCampObj->communication_intent === 'personal_style', 'Explicit track_opens=1 & track_clicks=1 saved alongside personal_style intent');

$db->exec("UPDATE campaigns_broadcast SET status = 'paused' WHERE campaign_id != {$trackedCampId}");
$launchTracked = $bModel->launchCampaign($trackedCampId, 1);
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-5 minutes') WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-5 minutes')");
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-10 seconds') WHERE campaign_id = {$trackedCampId}");

TestInfraMockAdapter::reset();
TestInfraMockAdapter::$overrideResult = null;
MailerFactory::setAdapter(new TestInfraMockAdapter());
$trackedDispatch = EmailQueueService::processBatch(1, 5, 'worker_tracked_test');
$trackedMsgs = TestInfraMockAdapter::getDispatchedMessages();
$trackedHtml = $trackedMsgs[0]['html'] ?? '';
$trackedHeaders = $trackedMsgs[0]['headers'] ?? [];
assertOpt(
    ($trackedDispatch['sent'] ?? 0) === 1
    && str_contains($trackedHtml, 'campaign_tracking/open')
    && str_contains($trackedHtml, 'campaign_tracking/click')
    && !str_contains($trackedHtml, 'display:none')
    && !isset($trackedHeaders['List-Unsubscribe']),
    'Explicitly tracked personal_style email injects non-hidden open pixel & click tracking while keeping List-Unsubscribe omitted'
);

echo "[14/14] Testing SesAdapter 554 Configuration Set Fallback & Migration 0082 Recovery...\n";
SesAdapter::clearMissingConfigSetCache();
$sesCalls = [];
$fallbackSes = new SesAdapter(['configuration_set' => 'marketing-optin'], function (array $smtpCfg, array $msg) use (&$sesCalls): MailerSendResult {
    $sesCalls[] = $msg['headers'];
    if (!empty($msg['headers']['X-SES-CONFIGURATION-SET'])) {
        return MailerSendResult::failure('SMTP DATA send failed: 554 Configuration Set does not exist: marketing-optin', '554', false);
    }
    return MailerSendResult::success('ses-fallback-ok-1');
});

$rFallback = $fallbackSes->send([
    'to' => 'alice@example.com',
    'from_email' => 'news@optin.axiora.test',
    'subject' => 'Test SES Fallback',
    'html' => '<p>Hello</p>',
    'headers' => ['X-SES-CONFIGURATION-SET' => 'marketing-optin', 'X-SES-MESSAGE-TAGS' => 'campaign_id=1,category=marketing_optin']
]);
assertOpt($rFallback->isSuccess() && count($sesCalls) === 2 && !isset($sesCalls[1]['X-SES-CONFIGURATION-SET']), 'SesAdapter detects 554 Configuration Set missing, strips SES headers, and retries immediately');

$sesCalls2 = [];
$fallbackSes2 = new SesAdapter(['configuration_set' => 'marketing-optin'], function (array $smtpCfg, array $msg) use (&$sesCalls2): MailerSendResult {
    $sesCalls2[] = $msg['headers'];
    return MailerSendResult::success('ses-cached-skip-ok');
});
$rCachedSkip = $fallbackSes2->send([
    'to' => 'bob@example.com',
    'from_email' => 'news@optin.axiora.test',
    'subject' => 'Second Send',
    'html' => '<p>Hello</p>',
    'headers' => ['X-SES-CONFIGURATION-SET' => 'marketing-optin']
]);
assertOpt($rCachedSkip->isSuccess() && count($sesCalls2) === 1 && !isset($sesCalls2[0]['X-SES-CONFIGURATION-SET']), 'Cached missing Configuration Set skips doomed first attempt on subsequent sends');

$db->exec("INSERT INTO campaign_recipients (campaign_id, email, status, bounce_reason) VALUES ({$campId}, 'recover554@example.com', 'failed', 'Marketing SMTP Error: SMTP DATA send failed: 554 Configuration Set does not exist')");
$rec554Id = (int)$db->lastInsertId();
$db->exec("INSERT INTO campaign_email_queue (campaign_id, recipient_id, status, attempts, last_error) VALUES ({$campId}, {$rec554Id}, 'failed', 1, 'Marketing SMTP Error: SMTP DATA send failed: 554 Configuration Set does not exist')");
$q554Id = (int)$db->lastInsertId();
require __DIR__ . '/../migrations/0082_ses_config_set_graceful_fallback.php';
$q554After = $db->query("SELECT status, attempts, last_error FROM campaign_email_queue WHERE queue_id = {$q554Id}")->fetch(PDO::FETCH_OBJ);
assertOpt($q554After && $q554After->status === 'pending' && (int)$q554After->attempts === 0 && $q554After->last_error === null, 'Migration 0082 re-queues items failed from 554 Configuration Set error');
SesAdapter::clearMissingConfigSetCache();

echo "[16/16] Testing Audience Reachability Diagnostics & Un-Suppress Restoration...\n";
$noAudienceCampId = $bModel->saveCampaign([
    'name' => 'No Audience Test',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'subject_a' => 'Checking Missing Audience Diagnostic',
    'html_content' => '<p>Hello team, sharing a quick note regarding this week session schedule.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$noAudienceRes = $bModel->launchCampaign($noAudienceCampId, 1);
assertOpt($noAudienceRes['success'] === false && str_contains($noAudienceRes['error'] ?? '', 'no Subscriber List or Dynamic Segment'), 'Launch gives clear diagnostic when no list or segment is attached');

$restoreListId = $listModel->createList('Restore Reachability Test', 'Test list', false, 'single', 1, EmailRouterService::CATEGORY_MARKETING_OPTIN);
$restoreEmail = 'restore.check@example.com';
$restoreContactModel = new CampaignContact();
$restoreContactModel->upsertContact([
    'email' => $restoreEmail,
    'first_name' => 'Restore',
    'last_name' => 'User',
    'status' => 'subscribed',
    'consent_type' => 'explicit_optin',
    'consent_source' => 'webform',
    'verification_status' => 'syntax_valid',
    'list_ids' => [$restoreListId]
]);
$supModel->suppress($restoreEmail, 'unsubscribe', 'Accidental test unsub');
$restoreCampId = $bModel->saveCampaign([
    'name' => 'Suppressed Diagnostic Test',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $restoreListId,
    'subject_a' => 'Hello Restore Session Update',
    'html_content' => '<p>Hello Restore, sharing quick details regarding your upcoming session.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$blockedBySupRes = $bModel->launchCampaign($restoreCampId, 1);
assertOpt($blockedBySupRes['success'] === false && str_contains($blockedBySupRes['error'] ?? '', '1 unsubscribed'), 'Launch reports exact contact status count when all members in list are unsubscribed/suppressed');

$supModel->remove($restoreEmail);
$restoredLaunchRes = $bModel->launchCampaign($restoreCampId, 1);
assertOpt(($restoredLaunchRes['success'] ?? false) === true && ($restoredLaunchRes['queued_count'] ?? 0) === 1, 'Removing address from Global Suppression restores subscribed/active state so campaign launches cleanly');

echo "[17/17] Testing Mid-Day Daily Cap Override & Migration 0088 (100 -> 1100)...\n";
$domModel->createDomain('axioraglobalsolutions.in', 'raptor', false);
$axDom = $domModel->getByName('axioraglobalsolutions.in');
$axDomId = (int)$axDom->domain_id;
$axSenderId = $domModel->addPoolSender('contacts@axioraglobalsolutions.in', 'Axiora Global Solutions', 'contacts@axioraglobalsolutions.com', 100);
$todayStr = date('Y-m-d');
$db->exec("DELETE FROM campaign_warmup_schedules WHERE domain_id = {$axDomId}");
$db->exec("INSERT INTO campaign_warmup_schedules (domain_id, current_stage, daily_cap, sent_today, date_stamp) VALUES ({$axDomId}, 2, 100, 100, '{$todayStr}')");
assertOpt(WarmupScheduleService::canSend('axioraglobalsolutions.in') === false, 'Domain at 100/100 initially reports exhausted daily quota');

require __DIR__ . '/../migrations/0088_set_axiora_daily_cap_1100.php';
$status1100 = WarmupScheduleService::getDailyStatus('axioraglobalsolutions.in');
assertOpt($status1100['daily_cap'] === 1100 && $status1100['remaining_today'] === 1000 && WarmupScheduleService::canSend('axioraglobalsolutions.in') === true, 'Migration 0088 & mid-day override raise axioraglobalsolutions.in daily cap from 100 to 1100');

$domModel->updatePoolSenderDailyCap($axSenderId, 1500);
$status1500 = WarmupScheduleService::getDailyStatus('axioraglobalsolutions.in');
assertOpt($status1500['daily_cap'] === 1500 && $status1500['remaining_today'] === 1400, 'updatePoolSenderDailyCap dynamically updates active daily cap immediately');

echo "[18/18] Testing Per-Sender Quota Isolation & Parallel Same-Domain Campaigns (Migration 0089)...\n";
$domModel->updatePoolSenderDailyCap($axSenderId, 1100);
$growId = $domModel->addPoolSender('grow@axioraglobalsolutions.in', 'Axiora Global Solutions', 'growth@axioraglobalsolutions.com', 1100);
$growingId = $domModel->addPoolSender('growing@axioraglobalsolutions.in', 'Axiora Global Solutions', 'growth@axioraglobalsolutions.com', 1100);
$domModel->addPoolSender('grows@axioraglobalsolutions.in', 'Axiora Global Solutions', 'growth@axioraglobalsolutions.com', 1100);
$domModel->addPoolSender('growth@axioraglobalsolutions.in', 'Axiora Global Solutions', 'growth@axioraglobalsolutions.com', 1100);
$domModel->configureDomainGovernance($axDomId, [
    'category_scope' => 'marketing_optin',
    'ses_configuration_set' => 'marketing-optin',
    'daily_limit_override' => 1100
]);
require __DIR__ . '/../migrations/0089_per_sender_dispatch_and_daily_usage.php';

$db->exec("UPDATE campaign_sender_dispatch_state SET sent_today = 355, date_stamp = '{$todayStr}', last_dispatched_at = datetime('now', '-10 seconds') WHERE sender_email = 'contacts@axioraglobalsolutions.in'");
$senderTel = MarketingSchedulerService::getSenderPoolTelemetry($db);
assertOpt(
    ($senderTel['contacts@axioraglobalsolutions.in']['sent_today'] ?? -1) === 355
    && ($senderTel['grow@axioraglobalsolutions.in']['sent_today'] ?? -1) === 0
    && ($senderTel['growing@axioraglobalsolutions.in']['sent_today'] ?? -1) === 0
    && ($senderTel['contacts@axioraglobalsolutions.in']['seconds_until_next'] ?? 0) > 0
    && ($senderTel['grow@axioraglobalsolutions.in']['seconds_until_next'] ?? -1) === 0,
    'Multi-sender telemetry isolates sent_today and cooldown per mailbox instead of duplicating contacts@ across all 5 rows'
);

$domModel->updatePoolSenderDailyCap($axSenderId, 355);
assertOpt(
    WarmupScheduleService::canSendForSender('contacts@axioraglobalsolutions.in') === false
    && WarmupScheduleService::canSendForSender('grow@axioraglobalsolutions.in') === true,
    'Exhausting contacts@ daily cap does NOT block sibling sender grow@axioraglobalsolutions.in'
);

// Launch 2 separate parallel campaigns using grow@ and growing@ while contacts@ is still in cooldown
$db->exec("UPDATE campaigns_broadcast SET status = 'paused'");
$pCamp1 = $bModel->saveCampaign([
    'name' => 'Parallel Growth 1',
    'from_name' => 'Axiora Global',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $optinListId,
    'subject_a' => 'Parallel Outreach From Grow',
    'html_content' => CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks(),
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$pCamp2 = $bModel->saveCampaign([
    'name' => 'Parallel Growing 2',
    'from_name' => 'Axiora Global',
    'from_email' => 'growing@axioraglobalsolutions.in',
    'list_id' => $optinListId,
    'subject_a' => 'Parallel Outreach From Growing',
    'html_content' => CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks(),
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$lP1 = $bModel->launchCampaign($pCamp1, 1);
$lP2 = $bModel->launchCampaign($pCamp2, 1);
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-5 seconds') WHERE campaign_id IN ({$pCamp1}, {$pCamp2})");

TestInfraMockAdapter::reset();
TestInfraMockAdapter::$overrideResult = null;
MailerFactory::setAdapter(new TestInfraMockAdapter());
$parallelRes = EmailQueueService::processBatch(10, 5, 'worker_parallel_senders');
$parallelFroms = array_map(fn($m) => $m['from_email'], TestInfraMockAdapter::getDispatchedMessages());
assertOpt(
    ($parallelRes['sent'] ?? 0) === 2
    && in_array('grow@axioraglobalsolutions.in', $parallelFroms, true)
    && in_array('growing@axioraglobalsolutions.in', $parallelFroms, true),
    'Single worker tick dispatches multiple campaigns in parallel across different @axioraglobalsolutions.in senders'
);

$afterTel = MarketingSchedulerService::getSenderPoolTelemetry($db);
assertOpt(
    ($afterTel['grow@axioraglobalsolutions.in']['sent_today'] ?? 0) === 1
    && ($afterTel['growing@axioraglobalsolutions.in']['sent_today'] ?? 0) === 1
    && ($afterTel['grows@axioraglobalsolutions.in']['sent_today'] ?? -1) === 0,
    'Parallel dispatches increment only the active senders counters cleanly'
);

echo "[19/19] Testing Custom Template Verbatim Preservation & Visual Editor Non-Destructive Guard...\n";
$createPhpSrc = file_get_contents(__DIR__ . '/../app/views/email_campaigns/campaigns/create.php');
assertOpt(
    str_contains($createPhpSrc, "html.indexOf('data-raptor-ve=\"1\"') === -1")
    && str_contains($createPhpSrc, '<table role="presentation" data-raptor-ve="1"'),
    'Visual Editor parser strictly skips custom HTML templates lacking data-raptor-ve="1"'
);
$customPaidHtml = '<!DOCTYPE html><html lang="en"><body><table role="presentation" width="100%"><tr><td align="center"><table role="presentation" width="640"><tr><td style="background-color:#14284b;padding:34px 32px;"><h1 style="color:#ffffff;">Startup &amp; Business Workshop</h1></td></tr><tr><td style="background-color:#fdfbf4;"><p>Dear Aspiring Founder</p></td></tr></table></td></tr></table></body></html>';
$customCampId = $bModel->saveCampaign([
    'name' => 'Paid Customers Exact Layout',
    'from_name' => 'Axiora Global',
    'from_email' => 'grows@axioraglobalsolutions.in',
    'list_id' => $optinListId,
    'subject_a' => 'Startup & Business Workshop — From Idea Validation to Scale',
    'html_content' => $customPaidHtml,
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
    'track_opens' => 1,
    'track_clicks' => 1,
], 1);
$savedCustomCamp = $bModel->getById($customCampId);
assertOpt(
    $savedCustomCamp
    && str_contains($savedCustomCamp->html_content, 'background-color:#14284b')
    && str_contains($savedCustomCamp->html_content, 'background-color:#fdfbf4')
    && !str_contains($savedCustomCamp->html_content, '#f0f7ff'),
    'Custom styled template saved and preserved verbatim with original colors and structure'
);

echo "[20/20] Testing Single-Pool-Override Launch Behind Busy Primary Campaign & Migration 0090...\n";
$domModel->updatePoolSenderDailyCap($axSenderId, 1100);
$primaryBusyId = $bModel->saveCampaign([
    'name' => 'Primary Busy Paid_Cust',
    'from_name' => 'Axiora Global',
    'from_email' => 'contacts@axioraglobalsolutions.in',
    'list_id' => $optinListId,
    'subject_a' => 'Primary Campaign Running',
    'html_content' => '<p>Hello team, primary campaign running smoothly across the day.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$bModel->launchCampaign($primaryBusyId, 1);
$tenHoursOut = gmdate('Y-m-d H:i:s', time() + 36000);
$db->exec("UPDATE campaign_email_queue SET scheduled_at = '{$tenHoursOut}' WHERE campaign_id = {$primaryBusyId}");
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-5 seconds') WHERE state_id = 1");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-5 seconds') WHERE sender_email = 'contacts@axioraglobalsolutions.in'");

$secCampId = $bModel->saveCampaign([
    'name' => 'acdc Parallel Secondary Sender',
    'from_name' => 'Axiora Global',
    'from_email' => 'contacts@axioraglobalsolutions.in',
    'list_id' => $optinListId,
    'subject_a' => 'Secondary Sender Campaign acdc',
    'html_content' => '<p>Hello, testing secondary sender dispatch while primary is queued.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
    'use_domain_rotation' => 1,
    'sender_pool_emails' => ['grows@axioraglobalsolutions.in'],
], 1);
$bModel->launchCampaign($secCampId, 1);
$secSchedRow = $db->query("SELECT assigned_from_email, scheduled_at FROM campaign_email_queue WHERE campaign_id = {$secCampId} ORDER BY queue_id ASC LIMIT 1")->fetch(PDO::FETCH_OBJ);
assertOpt(
    $secSchedRow
    && $secSchedRow->assigned_from_email === 'grows@axioraglobalsolutions.in'
    && (strtotime($secSchedRow->scheduled_at . ' UTC') <= time() + 5),
    'New campaign with 1 selected pool sender (grows@) schedules immediately instead of queuing 10h behind contacts@'
);

TestInfraMockAdapter::reset();
$secDispatch = EmailQueueService::processBatch(1, 5, 'worker_grows_test');
$secMsgs = TestInfraMockAdapter::getDispatchedMessages();
assertOpt(
    ($secDispatch['sent'] ?? 0) === 1 && ($secMsgs[0]['from_email'] ?? '') === 'grows@axioraglobalsolutions.in',
    'grows@ dispatches immediately even while contacts@ and global state are in active cooldown'
);

// Verify Migration 0090 re-aligns only mismatched future rows without disturbing primary busy campaign
$db->exec("UPDATE campaign_email_queue SET scheduled_at = '{$tenHoursOut}' WHERE campaign_id = {$secCampId} AND status = 'pending'");
require __DIR__ . '/../migrations/0090_fix_mismatched_sender_queue_schedules.php';
$primaryStillUntouched = $db->query("SELECT scheduled_at FROM campaign_email_queue WHERE campaign_id = {$primaryBusyId} LIMIT 1")->fetchColumn();
$secRealigned = $db->query("SELECT scheduled_at FROM campaign_email_queue WHERE campaign_id = {$secCampId} AND status = 'pending' LIMIT 1")->fetchColumn();
assertOpt(
    $primaryStillUntouched === $tenHoursOut && $secRealigned && strtotime($secRealigned . ' UTC') <= time() + 5,
    'Migration 0090 unlocks mismatched future secondary-sender items while leaving primary campaign queue untouched'
);

echo "[21/21] Testing Migration 0091 PDF & Video Attachments + Per-Campaign Live Pacing Metrics...\n";
@$db->exec("ALTER TABLE campaign_templates ADD COLUMN is_prebuilt INTEGER DEFAULT 0");
@$db->exec("ALTER TABLE campaign_templates ADD COLUMN created_by INTEGER");
@$db->exec("ALTER TABLE campaign_templates ADD COLUMN created_at DATETIME NULL");
@$db->exec("ALTER TABLE campaign_templates ADD COLUMN updated_at DATETIME NULL");
require __DIR__ . '/../migrations/0091_template_pdf_video_and_attachments.php';
CampaignTemplate::resetSchemaCache();
CampaignBroadcast::resetSchemaCache();
EmailQueueService::resetSchemaCache();

// 1. Traversal protection on attachment path sanitizer
assertOpt(
    CampaignTemplate::sanitizeAttachmentRelPath('../secret.pdf') === null
    && CampaignTemplate::sanitizeAttachmentRelPath('app/config/database.php') === null
    && CampaignTemplate::sanitizeAttachmentRelPath('public/uploads/campaign_attachments/brochure.pdf') === 'public/uploads/campaign_attachments/brochure.pdf',
    'Attachment relative path sanitizer blocks path traversal while permitting safe uploads folder paths'
);

// 2. Simulated PDF upload + Template persistence + MIME payload dispatch + cleanup
$tmpFakePdf = tempnam(sys_get_temp_dir(), 'fake_pdf_');
file_put_contents($tmpFakePdf, 'NOT A REAL PDF');
$invalidRejected = false;
try {
    CampaignTemplate::handleMediaUpload([
        'pdf_file' => ['name' => 'bad.pdf', 'tmp_name' => $tmpFakePdf, 'size' => 14, 'error' => UPLOAD_ERR_OK]
    ], []);
} catch (InvalidArgumentException $e) {
    $invalidRejected = true;
}
@unlink($tmpFakePdf);
assertOpt($invalidRejected, 'PDF uploader rejects spoofed .pdf file missing %PDF- header');

$tmpRealPdf = tempnam(sys_get_temp_dir(), 'real_pdf_');
file_put_contents($tmpRealPdf, "%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF\n");
$uploadedMedia = CampaignTemplate::handleMediaUpload([
    'pdf_file' => ['name' => 'Workshop Brochure.pdf', 'tmp_name' => $tmpRealPdf, 'size' => filesize($tmpRealPdf), 'error' => UPLOAD_ERR_OK]
], [
    'video_url' => 'https://youtu.be/dQw4w9WgXcQ',
    'video_title' => 'Workshop Walkthrough'
]);
@unlink($tmpRealPdf);

$uploadedAbsPdf = CampaignTemplate::resolveSafeAttachmentAbsPath($uploadedMedia['pdf_attachment_path'] ?? null);
assertOpt(
    !empty($uploadedMedia['pdf_attachment_path']) && $uploadedAbsPdf !== null && file_exists($uploadedAbsPdf)
    && ($uploadedMedia['video_url'] ?? '') === 'https://youtu.be/dQw4w9WgXcQ',
    'Valid PDF & Video URL persisted cleanly into public/uploads/campaign_attachments'
);

$videoCardHtml = CampaignTemplate::renderVideoCardHtml((string)$uploadedMedia['video_url'], (string)$uploadedMedia['video_title']);
assertOpt(
    str_contains($videoCardHtml, 'https://youtu.be/dQw4w9WgXcQ') && str_contains($videoCardHtml, 'Workshop Walkthrough'),
    'Inbox-safe video card renders clickable link & title cleanly'
);

$tplModel = new CampaignTemplate();
$mediaTplId = $tplModel->saveTemplate([
    'name' => 'Brochure + Video Template',
    'category' => 'promotional',
    'subject_default' => 'Workshop Pack',
    'html_content' => '<p>See brochure attached and watch below:</p>' . $videoCardHtml,
    'pdf_attachment_path' => $uploadedMedia['pdf_attachment_path'],
    'pdf_attachment_name' => $uploadedMedia['pdf_attachment_name'],
    'video_url' => $uploadedMedia['video_url'],
    'video_title' => $uploadedMedia['video_title'],
], 1);
$savedMediaTpl = $tplModel->getById($mediaTplId);
assertOpt(
    $savedMediaTpl
    && $savedMediaTpl->pdf_attachment_path === $uploadedMedia['pdf_attachment_path']
    && $savedMediaTpl->video_url === 'https://youtu.be/dQw4w9WgXcQ',
    'CampaignTemplate::saveTemplate persists pdf_attachment_path and video_url columns'
);

$tmpVid = tempnam(sys_get_temp_dir(), 'vid_');
file_put_contents($tmpVid, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free");
$vidMedia = CampaignTemplate::handleMediaUpload([
    'video_file' => ['name' => 'Promo Video.mp4', 'tmp_name' => $tmpVid, 'size' => 50 * 1024 * 1024, 'error' => UPLOAD_ERR_OK]
], [], null, 'https://www.agsraptor.com/public');
@unlink($tmpVid);
$vidRel = str_replace('https://www.agsraptor.com/', '', (string)($vidMedia['video_url'] ?? ''));
$vidAbs = CampaignTemplate::resolveSafeAttachmentAbsPath($vidRel);
if ($vidAbs) { @unlink($vidAbs); }
assertOpt(
    str_starts_with((string)($vidMedia['video_url'] ?? ''), 'https://www.agsraptor.com/public/uploads/campaign_attachments/tpl_vid_')
    && !str_contains((string)($vidMedia['video_url'] ?? ''), '/public/public/'),
    'Video upload up to 100 MB resolves clean absolute URL without double /public/ segment'
);

// Launch a campaign carrying that template's PDF attachment and confirm EmailQueueService attaches it in payload
$pdfCampId = $bModel->saveCampaign([
    'name' => 'Brochure Campaign Dispatch',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $optinListId,
    'template_id' => $mediaTplId,
    'subject_a' => 'Attached PDF Brochure',
    'html_content' => '<p>Hello team, please check the PDF brochure attached to this note.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
    'pdf_attachment_path' => $uploadedMedia['pdf_attachment_path'],
    'pdf_attachment_name' => $uploadedMedia['pdf_attachment_name'],
    'video_url' => $uploadedMedia['video_url'],
    'video_title' => $uploadedMedia['video_title'],
], 1);
$bModel->launchCampaign($pdfCampId, 1);
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-5 seconds') WHERE campaign_id = {$pdfCampId}");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-1 hour') WHERE sender_email = 'news@optin.axiora.test'");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-1 hour') WHERE domain_name = 'optin.axiora.test'");
TestInfraMockAdapter::reset();
EmailQueueService::processBatch(1, 5, 'worker_pdf_test');
$pdfMsgs = TestInfraMockAdapter::getDispatchedMessages();
assertOpt(
    !empty($pdfMsgs[0]['attachments'][0]['path'])
    && ($pdfMsgs[0]['attachments'][0]['type'] ?? '') === 'application/pdf',
    'EmailQueueService attaches campaign PDF file to outgoing mailer payload'
);

// Verify SmtpAdapter::resolveAttachments reads that PDF file cleanly via reflection
$smtpReflect = new ReflectionClass('SmtpAdapter');
$resolveMethod = $smtpReflect->getMethod('resolveAttachments');
$resolveMethod->setAccessible(true);
$smtpDummy = $smtpReflect->newInstanceWithoutConstructor();
$resolvedAtt = $resolveMethod->invoke($smtpDummy, $pdfMsgs[0]);
assertOpt(
    count($resolvedAtt) === 1 && str_starts_with($resolvedAtt[0]['content'] ?? '', '%PDF-1.4'),
    'SmtpAdapter::resolveAttachments loads binary PDF content safely for SMTP/SES MIME dispatch'
);

// Cleanup test PDF file on disk
if ($uploadedAbsPdf && file_exists($uploadedAbsPdf)) {
    @unlink($uploadedAbsPdf);
}

// 2b. Migration 0101: Up to 3 File Attachments + Up to 3 YouTube Video Links
require __DIR__ . '/../migrations/0101_template_multi_attachments_and_videos.php';
CampaignTemplate::resetSchemaCache();
CampaignBroadcast::resetSchemaCache();
EmailQueueService::resetSchemaCache();

// Reject unsupported executable extension (.php)
$tmpBadExt = tempnam(sys_get_temp_dir(), 'bad_ext_');
file_put_contents($tmpBadExt, '<?php echo 1;');
$badExtRejected = false;
try {
    CampaignTemplate::handleMediaUpload([
        'attachment_files' => [
            'name' => ['evil.php'],
            'type' => ['text/x-php'],
            'tmp_name' => [$tmpBadExt],
            'error' => [UPLOAD_ERR_OK],
            'size' => [12]
        ]
    ], ['existing_attachment_paths' => ['']]);
} catch (InvalidArgumentException $e) {
    $badExtRejected = true;
}
@unlink($tmpBadExt);
assertOpt($badExtRejected, 'Multi-attachment uploader rejects dangerous non-document extensions (.php)');

// Upload 3 valid attachments (PDF + DOCX/CSV + PNG) and 3 YouTube URLs
$tmpMulti1 = tempnam(sys_get_temp_dir(), 'm_pdf_');
$tmpMulti2 = tempnam(sys_get_temp_dir(), 'm_csv_');
$tmpMulti3 = tempnam(sys_get_temp_dir(), 'm_png_');
file_put_contents($tmpMulti1, "%PDF-1.4\n1 0 obj <<>> endobj\n%%EOF\n");
file_put_contents($tmpMulti2, "name,email\nAlex,alex@example.com\n");
file_put_contents($tmpMulti3, "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR");

$multiMedia = CampaignTemplate::handleMediaUpload([
    'attachment_files' => [
        'name' => ['Deck.pdf', 'Leads_Sample.csv', 'Agenda.png'],
        'type' => ['application/pdf', 'text/csv', 'image/png'],
        'tmp_name' => [$tmpMulti1, $tmpMulti2, $tmpMulti3],
        'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK, UPLOAD_ERR_OK],
        'size' => [filesize($tmpMulti1), filesize($tmpMulti2), filesize($tmpMulti3)]
    ]
], [
    'existing_attachment_paths' => ['', '', ''],
    'video_urls' => [
        'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'https://youtu.be/9bZkp7q19f0',
        'https://www.youtube.com/shorts/aqz-KE-bpKQ'
    ],
    'video_titles' => ['Keynote Walkthrough', 'Customer Case Study', '2-Min Quick Tour']
]);
@unlink($tmpMulti1);
@unlink($tmpMulti2);
@unlink($tmpMulti3);

$savedMultiTplId = $tplModel->saveTemplate([
    'name' => '3 Attachments & 3 YouTube Videos Pack',
    'category' => 'promotional',
    'subject_default' => 'Complete Resource Pack',
    'html_content' => '<p>Find 3 resources and 3 YouTube sessions attached below.</p>'
        . CampaignTemplate::renderVideoCardHtml('https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'Keynote Walkthrough')
        . CampaignTemplate::renderVideoCardHtml('https://youtu.be/9bZkp7q19f0', 'Customer Case Study')
        . CampaignTemplate::renderVideoCardHtml('https://www.youtube.com/shorts/aqz-KE-bpKQ', '2-Min Quick Tour'),
    'pdf_attachment_path' => $multiMedia['pdf_attachment_path'],
    'pdf_attachment_name' => $multiMedia['pdf_attachment_name'],
    'video_url' => $multiMedia['video_url'],
    'video_title' => $multiMedia['video_title'],
    'attachments_json' => $multiMedia['attachments_json'],
    'video_links_json' => $multiMedia['video_links_json'],
], 1);
$savedMultiTpl = $tplModel->getById($savedMultiTplId);
$decodedTplAtts = CampaignTemplate::normalizeAttachmentsList($savedMultiTpl->attachments_json ?? null, $savedMultiTpl->pdf_attachment_path ?? null, $savedMultiTpl->pdf_attachment_name ?? null);
$decodedTplVids = CampaignTemplate::normalizeVideoLinksList($savedMultiTpl->video_links_json ?? null, $savedMultiTpl->video_url ?? null, $savedMultiTpl->video_title ?? null);

assertOpt(
    count($multiMedia['attachments'] ?? []) === 3
    && count($multiMedia['videos'] ?? []) === 3
    && count($decodedTplAtts) === 3
    && count($decodedTplVids) === 3
    && ($decodedTplVids[0]['youtube_id'] ?? '') === 'dQw4w9WgXcQ'
    && ($decodedTplVids[1]['youtube_id'] ?? '') === '9bZkp7q19f0'
    && ($decodedTplVids[2]['youtube_id'] ?? '') === 'aqz-KE-bpKQ'
    && ($savedMultiTpl->pdf_attachment_name ?? '') === 'Deck.pdf'
    && str_contains(CampaignTemplate::renderVideoCardHtml('https://youtu.be/9bZkp7q19f0', 'Customer Case Study'), 'YOUTUBE VIDEO'),
    'CampaignTemplate supports 3 attachments (PDF/CSV/PNG) + 3 YouTube video links and preserves slot-1 legacy sync'
);

// Launch a campaign inheriting 3 attachments from template and verify EmailQueueService + SmtpAdapter deliver all 3
$multiCampId = $bModel->saveCampaign([
    'name' => 'Multi-Media Dispatch Test',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $optinListId,
    'template_id' => $savedMultiTplId,
    'subject_a' => 'Your 3 Resources & 3 YouTube Sessions',
    'html_content' => '<p>See 3 attached files cleanly dispatched.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
    'attachments_json' => $multiMedia['attachments_json'],
    'video_links_json' => $multiMedia['video_links_json'],
    'pdf_attachment_path' => $multiMedia['pdf_attachment_path'],
    'pdf_attachment_name' => $multiMedia['pdf_attachment_name'],
    'video_url' => $multiMedia['video_url'],
    'video_title' => $multiMedia['video_title'],
], 1);
$bModel->launchCampaign($multiCampId, 1);
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '+1 hour') WHERE campaign_id = {$pdfCampId} AND status = 'pending'");
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-30 seconds') WHERE campaign_id = {$multiCampId}");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-1 hour') WHERE sender_email = 'news@optin.axiora.test'");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-1 hour') WHERE domain_name = 'optin.axiora.test'");
TestInfraMockAdapter::reset();
EmailQueueService::processBatch(1, 5, 'worker_multi_att_test');
$multiMsgs = TestInfraMockAdapter::getDispatchedMessages();
$resolvedMultiAtt = !empty($multiMsgs[0]) ? $resolveMethod->invoke($smtpDummy, $multiMsgs[0]) : [];

assertOpt(
    !empty($multiMsgs[0]['attachments'])
    && count($multiMsgs[0]['attachments']) === 3
    && count($resolvedMultiAtt) === 3
    && ($multiMsgs[0]['attachments'][0]['type'] ?? '') === 'application/pdf'
    && ($multiMsgs[0]['attachments'][1]['type'] ?? '') === 'text/csv'
    && ($multiMsgs[0]['attachments'][2]['type'] ?? '') === 'image/png',
    'EmailQueueService & SmtpAdapter attach and MIME-encode all 3 template attachments cleanly'
);

foreach ($decodedTplAtts as $attRow) {
    $absCleanup = CampaignTemplate::resolveSafeAttachmentAbsPath($attRow['path'] ?? null);
    if ($absCleanup && file_exists($absCleanup)) {
        @unlink($absCleanup);
    }
}

// 2c. 30 MB per-file upload limit & SES-safe hosted download card (> 7 MB MIME threshold)
$tmp20MbPdf = tempnam(sys_get_temp_dir(), 'big_20mb_');
file_put_contents($tmp20MbPdf, "%PDF-1.4\n1 0 obj <<>> endobj\n%%EOF\n");
$bigUpload = CampaignTemplate::handleMediaUpload([
    'attachment_files' => [
        'name' => ['Corporate_Brochure_20MB.pdf'],
        'type' => ['application/pdf'],
        'tmp_name' => [$tmp20MbPdf],
        'error' => [UPLOAD_ERR_OK],
        'size' => [20 * 1024 * 1024]
    ]
], ['existing_attachment_paths' => ['']], null, 'https://www.agsraptor.com/public');

$over30Rejected = false;
try {
    CampaignTemplate::handleMediaUpload([
        'attachment_files' => [
            'name' => ['Too_Large_31MB.pdf'],
            'type' => ['application/pdf'],
            'tmp_name' => [$tmp20MbPdf],
            'error' => [UPLOAD_ERR_OK],
            'size' => [31 * 1024 * 1024]
        ]
    ], ['existing_attachment_paths' => ['']]);
} catch (InvalidArgumentException $e) {
    $over30Rejected = str_contains($e->getMessage(), '30 MB');
}
@unlink($tmp20MbPdf);

$bigAbsPath = CampaignTemplate::resolveSafeAttachmentAbsPath($bigUpload['pdf_attachment_path'] ?? null);
// Expand stored test file briefly to >7 MB to verify prepareAttachmentsForDispatch routes to hosted download card
if ($bigAbsPath && is_file($bigAbsPath)) {
    file_put_contents($bigAbsPath, "%PDF-1.4\n" . str_repeat('0', 8 * 1024 * 1024));
}
$bigDispatchPlan = CampaignTemplate::prepareAttachmentsForDispatch($bigUpload['attachments'] ?? [], 'https://www.agsraptor.com/public');
$bigInjected = CampaignTemplate::injectLargeAttachmentCardsIntoEmail('<html><body><p>Brochure:</p></body></html>', 'Brochure:', $bigDispatchPlan['hosted_links'] ?? []);
if ($bigAbsPath && file_exists($bigAbsPath)) {
    @unlink($bigAbsPath);
}

assertOpt(
    !empty($bigUpload['pdf_attachment_path'])
    && $over30Rejected
    && empty($bigDispatchPlan['mime_attachments'])
    && count($bigDispatchPlan['hosted_links'] ?? []) === 1
    && str_contains((string)$bigInjected['html'], 'Download File')
    && !str_contains((string)$bigInjected['html'], '/public/public/')
    && str_contains((string)$bigInjected['text'], 'Corporate_Brochure_20MB.pdf'),
    'Attachments up to 30 MB succeed, >30 MB rejected cleanly, and >7 MB files auto-route to hosted download cards without breaching AWS SES MIME limits'
);

$tplCreateViewSrc = (string)file_get_contents(dirname(__DIR__) . '/app/views/email_campaigns/templates/create.php');
$campCreateViewSrc = (string)file_get_contents(dirname(__DIR__) . '/app/views/email_campaigns/campaigns/create.php');
assertOpt(
    str_contains($tplCreateViewSrc, 'name="attachment_files[')
    && str_contains($tplCreateViewSrc, 'name="video_urls[')
    && str_contains($tplCreateViewSrc, '30 * 1024 * 1024')
    && str_contains($campCreateViewSrc, 'data-attachments-json')
    && str_contains($campCreateViewSrc, 'data-video-links-json')
    && str_contains($campCreateViewSrc, 'name="attachment_files[')
    && str_contains($campCreateViewSrc, 'name="video_urls[')
    && str_contains($campCreateViewSrc, '30 * 1024 * 1024')
    && str_contains($campCreateViewSrc, 'syncTrackingDefaultsForIntent'),
    'Template & Campaign views enforce 30 MB per-file limit across 3 attachment slots, 3 video slots, Load Template hydration, and personal_style tracking guard'
);

$driveSkipHtml = TrackingService::injectTracking(
    '<p><a href="https://drive.google.com/file/d/1ydhrgUZ3ymq5dVsQ1qmeKBoiXUgTfikk/view">Open Brochure</a> and <a href="https://example.org/info">More Info</a></p>',
    'tok-drive-1',
    false,
    true
);
assertOpt(
    str_contains($driveSkipHtml, 'href="https://drive.google.com/file/d/1ydhrgUZ3ymq5dVsQ1qmeKBoiXUgTfikk/view"')
    && str_contains($driveSkipHtml, 'campaign_tracking/click'),
    'TrackingService leaves drive.google.com links unwrapped to avoid Gmail phishing redirect flags while tracking regular links'
);

// 3. Per-campaign live pacing metrics on CampaignBroadcast::getAllCampaigns() and Monitoring Data
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 seconds') WHERE sender_email = 'contacts@axioraglobalsolutions.in'");
$allCamps = $bModel->getAllCampaigns([], 50, 0);
$primaryCard = null;
foreach ($allCamps as $cand) {
    if ((int)$cand->campaign_id === $primaryBusyId) {
        $primaryCard = $cand;
        break;
    }
}
assertOpt(
    $primaryCard
    && (int)($primaryCard->pending_count ?? 0) > 0
    && !empty($primaryCard->active_sender_email)
    && (int)($primaryCard->pacing_remaining_seconds ?? 0) > 0,
    'CampaignBroadcast::getAllCampaigns populates per-campaign pending_count, active_sender_email, and live pacing_remaining_seconds'
);
$monSummary = MarketingSchedulerService::getGlobalMonitoringData(null, $db);
assertOpt(
    !empty($monSummary['active_campaigns']) && is_array($monSummary['active_campaigns']),
    'MarketingSchedulerService::getGlobalMonitoringData includes active_campaigns summary for header pacing label'
);

echo "[22/22] Testing Next-Mail Queue Lookup & Reconciled Sent/Delivered/Opens/Clicks Accuracy...\n";
assertOpt(
    !empty($primaryCard->next_recipient_email) && str_contains((string)$primaryCard->next_recipient_email, '@'),
    'CampaignBroadcast::getAllCampaigns identifies the exact next_recipient_email going out in queue'
);

// Simulate drifted campaigns_broadcast row where queue/recipients prove exact counts & delivered_count=0 (no SNS webhook)
$driftCampId = $bModel->saveCampaign([
    'name' => 'Metric Drift Verification',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $optinListId,
    'subject_a' => 'Reconcile Stats Test',
    'html_content' => '<p>Hello team, checking reconciled metrics accuracy.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$bModel->launchCampaign($driftCampId, 1);
$db->exec("UPDATE campaign_email_queue SET status = 'sent', dispatched_at = datetime('now', '-1 minute') WHERE campaign_id = {$driftCampId}");
$db->exec("UPDATE campaign_recipients SET status = 'sent', sent_at = datetime('now', '-1 minute'), open_count = 0, click_count = 0 WHERE campaign_id = {$driftCampId}");
// Mark only 1 of the 2 recipients opened and clicked, while corrupting campaigns_broadcast counters intentionally
$firstDriftRecipId = (int)$db->query("SELECT recipient_id FROM campaign_recipients WHERE campaign_id = {$driftCampId} ORDER BY recipient_id ASC LIMIT 1")->fetchColumn();
$db->exec("UPDATE campaign_recipients SET open_count = 3, opened_at = datetime('now'), click_count = 2, clicked_at = datetime('now') WHERE recipient_id = {$firstDriftRecipId}");
$db->exec("UPDATE campaigns_broadcast SET sent_count = 99, delivered_count = 0, open_count = 88, click_count = 0, bounced_count = 0 WHERE campaign_id = {$driftCampId}");

$reconciledList = $bModel->getAllCampaigns([], 50, 0);
$driftCard = null;
foreach ($reconciledList as $cand) {
    if ((int)$cand->campaign_id === $driftCampId) {
        $driftCard = $cand;
        break;
    }
}
assertOpt(
    $driftCard
    && (int)$driftCard->sent_count === 2
    && (int)$driftCard->delivered_count === 2
    && (int)$driftCard->opened_count === 1
    && (int)$driftCard->clicked_count === 1
    && (float)$driftCard->open_rate === 50.0
    && (float)$driftCard->click_rate === 50.0,
    'CampaignBroadcast::getAllCampaigns reconciles Sent (2), Delivered (2), Unique Opens (1), Unique Clicks (1), Open Rate (50%), Click Rate (50%)'
);

$driftAnalytics = CampaignAnalyticsService::getSummaryMetrics($driftCampId);
assertOpt(
    $driftAnalytics['sent'] === 2
    && $driftAnalytics['delivered'] === 2
    && $driftAnalytics['opened'] === 1
    && $driftAnalytics['clicked'] === 1,
    'CampaignAnalyticsService::getSummaryMetrics matches exact reconciled Sent/Delivered/Opens/Clicks'
);

if (!class_exists('Controller')) {
    require_once __DIR__ . '/../app/core/Controller.php';
}
require_once __DIR__ . '/../app/controllers/CampaignTrackingController.php';
$trkReflect = new ReflectionClass('CampaignTrackingController');
$botCheck = $trkReflect->getMethod('isKnownBotUserAgent');
$botCheck->setAccessible(true);
assertOpt(
    $botCheck->invoke(null, 'Googlebot/2.1 (+http://www.google.com/bot.html)') === true
    && $botCheck->invoke(null, 'Mozilla/5.0 (Windows NT 10.0) GoogleImageProxy') === false,
    'CampaignTrackingController filters crawler bots while preserving real GmailImageProxy opens'
);

echo "[23/23] Testing Analytics Phase 1 Fixes & Migration 0092 Feature Flag (Default OFF)...\n";
require_once __DIR__ . '/../app/services/CampaignAnalyticsV2Service.php';
require __DIR__ . '/../migrations/0092_analytics_v2_cache_and_flags.php';
CampaignAnalyticsV2Service::clearMemoryCache();

assertOpt(
    CampaignAnalyticsV2Service::isV2Enabled($db) === false,
    'Migration 0092 seeds analytics_v2_enabled = 0 (default OFF)'
);

// Phase 1 #1: Quota status returns expected keys and safely handles missing keys without PHP notice
$quotaStatus = EmailRouterService::getSesQuotaStatus($db);
assertOpt(
    is_array($quotaStatus)
    && isset($quotaStatus['sent_last_24_hours'], $quotaStatus['max_24_hour_send'])
    && ($quotaStatus['quota_available'] ?? false) === true,
    'SES quota status returns valid array keys and quota_available flag'
);

// Phase 1 #3, #4, #5: Inbox Placement counts actually sent only (excluding queued/failed) & breaks down Corporate / Other
$phase1CampId = $bModel->saveCampaign([
    'name' => 'Phase 1 Analytics Accuracy',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $optinListId,
    'subject_a' => 'Phase 1 Test',
    'html_content' => '<p>Checking analytics accuracy & corporate breakdown.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$db->exec("DELETE FROM campaign_recipients WHERE campaign_id = {$phase1CampId}");
$db->exec("INSERT INTO campaign_contacts (email, first_name, last_name, status) VALUES
    ('corp1@acme.io', 'Alice', 'Corp', 'subscribed'),
    ('corp2@beta.co', 'Bob', 'Beta', 'subscribed'),
    ('queued1@gmail.com', 'Queued', 'User', 'subscribed'),
    ('failed1@yahoo.com', 'Failed', 'User', 'subscribed')");
$cidC1 = (int)$db->query("SELECT contact_id FROM campaign_contacts WHERE email='corp1@acme.io'")->fetchColumn();
$cidC2 = (int)$db->query("SELECT contact_id FROM campaign_contacts WHERE email='corp2@beta.co'")->fetchColumn();
$cidQ1 = (int)$db->query("SELECT contact_id FROM campaign_contacts WHERE email='queued1@gmail.com'")->fetchColumn();
$cidF1 = (int)$db->query("SELECT contact_id FROM campaign_contacts WHERE email='failed1@yahoo.com'")->fetchColumn();
$db->exec("INSERT INTO campaign_recipients (campaign_id, contact_id, email, status, sent_at, open_count, click_count) VALUES
    ({$phase1CampId}, {$cidC1}, 'corp1@acme.io', 'sent', datetime('now', '-2 minutes'), 2, 1),
    ({$phase1CampId}, {$cidC2}, 'corp2@beta.co', 'bounced', datetime('now', '-3 minutes'), 0, 0),
    ({$phase1CampId}, {$cidQ1}, 'queued1@gmail.com', 'queued', NULL, 0, 0),
    ({$phase1CampId}, {$cidF1}, 'failed1@yahoo.com', 'failed', NULL, 0, 0)");

$p1DomainBreakdown = CampaignAnalyticsService::getDomainBreakdown($phase1CampId);
$p1Metrics = CampaignAnalyticsService::getSummaryMetrics($phase1CampId);
$p1CorpRows = CampaignAnalyticsService::getCorporateDomainBreakdown($phase1CampId, 50);
assertOpt(
    $p1DomainBreakdown['Gmail / Google']['sent'] === 0
    && $p1DomainBreakdown['Yahoo / AOL']['sent'] === 0
    && $p1DomainBreakdown['Corporate / Other']['sent'] === 2
    && $p1Metrics['queued'] === 1
    && $p1Metrics['failed'] === 1
    && count($p1CorpRows) === 2,
    'Inbox Placement Dispatched counts sent emails only (excludes queued/failed), tracks queued/failed counts, and breaks down Corporate / Other by domain'
);

echo "[24/24] Testing Phase 2 Analytics V2 Read-Only Engine (Flag ON, Caching, Bot Filtering, UTM, DNS)...\n";
$db->exec("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('analytics_v2_enabled', '1')");
assertOpt(
    CampaignAnalyticsV2Service::isV2Enabled($db) === true,
    'Feature flag analytics_v2_enabled toggles V2 mode cleanly'
);

// Seed engagement events: 1 bot-fast open (1s after send) + 1 human open + 1 UTM click
$recC1Id = (int)$db->query("SELECT recipient_id FROM campaign_recipients WHERE campaign_id = {$phase1CampId} AND email='corp1@acme.io'")->fetchColumn();
$db->exec("INSERT INTO campaign_email_events (campaign_id, recipient_id, contact_id, event_type, user_agent, target_url, created_at) VALUES
    ({$phase1CampId}, {$recC1Id}, {$cidC1}, 'open', 'Proofpoint-Scanner/1.0', NULL, datetime('now', '-119 seconds')),
    ({$phase1CampId}, {$recC1Id}, {$cidC1}, 'open', 'Mozilla/5.0 GoogleImageProxy', NULL, datetime('now', '-10 seconds')),
    ({$phase1CampId}, {$recC1Id}, {$cidC1}, 'click', 'Mozilla/5.0 Chrome', 'https://axiora.test/pricing?utm_source=email&utm_campaign=workshop', datetime('now', '-5 seconds'))");

$p1CampObj = $bModel->getById($phase1CampId);
$v2Payload = CampaignAnalyticsV2Service::getV2DashboardData($phase1CampId, $p1CampObj, $p1Metrics, ['recip_filter' => 'opened', 'recip_page' => 1]);
$kpisV2 = $v2Payload['kpis']['data'] ?? [];
$linksV2 = $v2Payload['links']['data']['links'] ?? [];
$recipV2 = $v2Payload['recipients']['data']['rows'] ?? [];
$progV2 = $v2Payload['progress']['data'] ?? [];

assertOpt(
    ($v2Payload['details']['data']['health']['label'] ?? '') === 'Critical'
    && ($progV2['queued'] ?? 0) === 1
    && ($progV2['failed'] ?? 0) === 1
    && ($kpisV2['likely_bot_opens'] ?? 0) >= 1
    && ($kpisV2['total_opens'] ?? 0) >= 2
    && !empty($linksV2[0]['utm']['utm_source']) && $linksV2[0]['utm']['utm_source'] === 'email'
    && count($recipV2) === 1 && ($recipV2[0]['email'] ?? '') === 'corp1@acme.io',
    'Analytics V2 computes health badge, progress/ETA, bot open separation, total vs unique opens, UTM links, and filtered recipient drill-down'
);

// Domain auth check with mock DNS resolver + 1h caching
CampaignAnalyticsV2Service::clearMemoryCache();
$txtMock = function (string $host, int $type = 0): array {
    if (str_contains($host, '_domainkey')) return [['txt' => 'v=DKIM1; k=rsa; p=MIIBIjANBgkqhki']];
    if (str_starts_with($host, '_dmarc.')) return [['txt' => 'v=DMARC1; p=quarantine;']];
    return [['txt' => 'v=spf1 include:amazonses.com ~all']];
};
// Case A: Not listed
$blNotListed = CampaignAnalyticsV2Service::getDomainAuthAndBlocklist('clean-domain.test', $db, $txtMock, fn(string $h): array => []);
assertOpt(
    ($blNotListed['spf'] ?? '') === 'valid'
    && ($blNotListed['dkim'] ?? '') === 'valid'
    && ($blNotListed['dmarc'] ?? '') === 'valid'
    && ($blNotListed['blocklist_status'] ?? '') === 'clean'
    && ($blNotListed['blocklist_cache_ttl'] ?? 0) === 3600,
    'Analytics V2 validates SPF/DKIM/DMARC and reports Not listed (clean) when DNSBL returns empty'
);

// Case B: Real Spamhaus DBL listing code (127.0.1.2)
$blListed = CampaignAnalyticsV2Service::getDomainAuthAndBlocklist('listed-domain.test', $db, $txtMock, fn(string $h): array => [['ip' => '127.0.1.2']]);
assertOpt(
    ($blListed['blocklist_status'] ?? '') === 'listed'
    && in_array('127.0.1.2', $blListed['blocklist_hits'] ?? [], true),
    'Spamhaus real listing IP (127.0.1.2) reports Listed'
);

// Case C: Spamhaus public resolver error code (127.255.255.254) -> Check unavailable + short cache (5-10m)
$errCallCount = 0;
$blErrorCode = CampaignAnalyticsV2Service::getDomainAuthAndBlocklist('errcode-domain.test', $db, $txtMock, function (string $h) use (&$errCallCount): array {
    $errCallCount++;
    return [['ip' => '127.255.255.254']];
});
$blErrorCached = CampaignAnalyticsV2Service::getDomainAuthAndBlocklist('errcode-domain.test', $db, $txtMock, function (string $h) use (&$errCallCount): array {
    $errCallCount++;
    return [['ip' => '127.0.1.2']];
});
assertOpt(
    ($blErrorCode['blocklist_status'] ?? '') === 'unavailable'
    && ($blErrorCode['blocklist_cache_ttl'] ?? 0) >= 300 && ($blErrorCode['blocklist_cache_ttl'] ?? 0) <= 600
    && ($blErrorCached['blocklist_status'] ?? '') === 'unavailable'
    && $errCallCount === 1,
    'Spamhaus 127.255.255.x resolver refusal maps to Check unavailable (never Listed) and caches 5-10m'
);

// Case D: DNSBL timeout / exception -> Check unavailable + cached
$blTimeout = CampaignAnalyticsV2Service::getDomainAuthAndBlocklist('timeout-domain.test', $db, $txtMock, function (string $h): array {
    throw new RuntimeException('DNS query timed out');
});
assertOpt(
    ($blTimeout['blocklist_status'] ?? '') === 'unavailable'
    && ($blTimeout['blocklist_cache_ttl'] ?? 0) >= 300 && ($blTimeout['blocklist_cache_ttl'] ?? 0) <= 600,
    'DNSBL lookup timeout/exception maps cleanly to Check unavailable (never Listed)'
);

// Duplicate Send Event Deduplication: local SMTP Send row followed by incoming SNS Send notification
$dupMsgBareId = '01000193dedup-' . bin2hex(random_bytes(3));
$dupSmtpMsgId = "<{$dupMsgBareId}@us-east-1.amazonses.com>";
$db->prepare("INSERT INTO ses_event_logs (event_type, campaign_id, queue_channel, domain_name, recipient_email, provider_message_id, ses_configuration_set)
              VALUES ('Send', :cid, 'marketing_optin', 'optin.axiora.test', 'dedup.user@example.com', :pmid, 'marketing-optin')")
   ->execute([':cid' => $phase1CampId, ':pmid' => $dupSmtpMsgId]);

$dupSnsRes = SesEventService::processSesEvent([
    'eventType' => 'Send',
    'mail' => [
        'messageId' => $dupMsgBareId,
        'source' => 'news@optin.axiora.test',
        'destination' => ['dedup.user@example.com'],
        'tags' => ['campaign_id' => [(string)$phase1CampId], 'category' => ['marketing_optin']]
    ]
]);
$sendRowCount = (int)$db->query("SELECT COUNT(*) FROM ses_event_logs WHERE event_type = 'Send' AND recipient_email = 'dedup.user@example.com'")->fetchColumn();
assertOpt(
    ($dupSnsRes['skipped_duplicates'] ?? 0) === 1 && $sendRowCount === 1,
    'Incoming SNS Send event matching existing local Send messageId is ignored so Sent is counted exactly once'
);

$csvLinkExport = CampaignAnalyticsV2Service::exportSectionCsv('links', $phase1CampId, [], $db);
assertOpt(
    str_contains($csvLinkExport['csv'] ?? '', 'utm_source') && str_contains($csvLinkExport['csv'] ?? '', 'Target URL'),
    'Analytics V2 per-section CSV exporter outputs Link Report headers & UTM metadata'
);

// Restore flag back to OFF after test
$db->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'analytics_v2_enabled'");

echo "[25/25] Testing Phase 3 Item 1: CampaignAudit, Migration 0093 & analytics_v3_actions_enabled (Default OFF)...\n";
require_once __DIR__ . '/../app/models/CampaignAudit.php';
require_once __DIR__ . '/../app/services/CampaignAnalyticsV3Service.php';
require __DIR__ . '/../migrations/0093_campaign_audit_log_and_v3_flag.php';

assertOpt(
    CampaignAnalyticsV3Service::isV3Enabled($db) === false,
    'Migration 0093 seeds analytics_v3_actions_enabled = 0 (default OFF)'
);

CampaignAudit::recordAction(1, 'started', $phase1CampId, 'campaign', $phase1CampId, 4, ['note' => 'test start']);
CampaignAudit::log(1, 'campaign.edited', 'campaign', $phase1CampId, ['name' => 'Edited Test']);
CampaignAudit::recordAction(1, 'setting_changed', null, 'settings', null, 1, ['setting' => 'test_flag']);
CampaignAudit::recordAction(1, 'suppression_added', null, 'suppression', null, 1, ['email' => 'x@y.com']);

$auditCampRows = CampaignAnalyticsV3Service::getAuditLogPage(['campaign_id' => $phase1CampId], 1, 20, $db);
$auditAllRows = CampaignAnalyticsV3Service::getAuditLogPage(['action' => 'setting_changed'], 1, 20, $db);
assertOpt(
    count($auditCampRows['rows']) >= 2
    && (int)$auditCampRows['rows'][0]['campaign_id'] === $phase1CampId
    && count($auditAllRows['rows']) >= 1,
    'CampaignAudit records normalized actions into campaign_audit_log and supports campaign/action/user/date filtering'
);

echo "[26/26] Testing Phase 3 Item 2: V3 Pause / Resume / Cancel (Flag Gate, Isolation, Typed Confirm, Zero-Duplicate Resume)...\n";
require __DIR__ . '/../migrations/0094_campaign_recipient_cancellations.php';

// Confirm flag OFF keeps V3 disabled cleanly
assertOpt(CampaignAnalyticsV3Service::isV3Enabled($db) === false, 'V3 flag starts OFF before enabling for tests');

// Enable V3 flag for controlled action verification
$db->exec("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('analytics_v3_actions_enabled', '1')");
assertOpt(CampaignAnalyticsV3Service::isV3Enabled($db) === true, 'V3 flag enables cleanly when setting updated');

// Wrong / non-existent campaign fails cleanly
$badCampRes = CampaignAnalyticsV3Service::pauseSelectedCampaign(999999, 1, 'No campaign', $db);
assertOpt($badCampRes['success'] === false, 'Pause on non-existent campaign ID fails cleanly');

// Completed campaign cannot be paused, resumed, or cancelled
$completedId = $bModel->saveCampaign([
    'name' => 'Completed Guard Campaign',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $optinListId,
    'subject_a' => 'Completed Test',
    'html_content' => '<p>Done campaign</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'completed' WHERE campaign_id = {$completedId}");
assertOpt(
    CampaignAnalyticsV3Service::pauseSelectedCampaign($completedId, 1, 'Try pause', $db)['success'] === false
    && CampaignAnalyticsV3Service::resumeSelectedCampaign($completedId, 1, $db)['success'] === false
    && CampaignAnalyticsV3Service::cancelSelectedCampaign($completedId, 1, 'CANCEL', $db)['success'] === false,
    'Completed campaign rejects Pause, Resume, and Cancel without modifying data'
);

// Create isolated Campaign A (3 recipients) and untouched sibling Campaign B (simulating active Campaign 153)
$db->exec("DELETE FROM campaign_email_queue");
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes') WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");

$campBId = $bModel->saveCampaign([
    'name' => 'Sibling Active Protected 153',
    'from_name' => 'Axiora Global',
    'from_email' => 'news@optin.axiora.test',
    'list_id' => $optinListId,
    'subject_a' => 'Protected Sibling',
    'html_content' => '<p>Sibling stays untouched.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$bModel->launchCampaign($campBId, 1);
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '+2 hours') WHERE campaign_id = {$campBId}");

$campAId = $bModel->saveCampaign([
    'name' => 'Staging Pause Resume Cancel Camp A',
    'from_name' => 'Axiora Global',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $optinListId,
    'subject_a' => 'V3 Control Test A',
    'html_content' => '<p>Testing pause resume cancel cleanly.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$bModel->launchCampaign($campAId, 1);
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-5 seconds') WHERE campaign_id = {$campAId}");

// Dispatch 1 of 2 emails for Camp A
TestInfraMockAdapter::reset();
$tick1 = EmailQueueService::processBatch(1, 5, 'v3_test_worker_1');
$sentEmailFirst = $db->query("SELECT r.email FROM campaign_email_queue q JOIN campaign_recipients r ON q.recipient_id = r.recipient_id WHERE q.campaign_id = {$campAId} AND q.status = 'sent' LIMIT 1")->fetchColumn();
assertOpt(($tick1['sent'] ?? 0) === 1 && !empty($sentEmailFirst), 'Staging Camp A dispatches first recipient cleanly');

// Pause Camp A -> verify affected count=1, double-click pause fails, Camp B untouched, worker skips paused Camp A
$pauseResA = CampaignAnalyticsV3Service::pauseSelectedCampaign($campAId, 1, 'Operator check pause', $db);
$pauseDouble = CampaignAnalyticsV3Service::pauseSelectedCampaign($campAId, 1, 'Double click', $db);
$campBAfterPause = $bModel->getById($campBId);
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
TestInfraMockAdapter::reset();
$tickPaused = EmailQueueService::processBatch(5, 5, 'v3_test_worker_paused');
assertOpt(
    $pauseResA['success'] === true && (int)$pauseResA['affected_count'] === 1
    && $pauseDouble['success'] === false
    && in_array($campBAfterPause->status, ['queued', 'sending'], true)
    && ($tickPaused['sent'] ?? 0) === 0,
    'Pause stops Camp A dispatching, blocks double-click pause, and leaves sibling Camp B untouched'
);

// Resume Camp A -> double-click resume rejected -> worker finishes ONLY remaining unsent recipient (zero duplicates!)
$resumeResA = CampaignAnalyticsV3Service::resumeSelectedCampaign($campAId, 1, $db);
$resumeDouble = CampaignAnalyticsV3Service::resumeSelectedCampaign($campAId, 1, $db);
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-5 seconds') WHERE campaign_id = {$campAId} AND status = 'pending'");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
TestInfraMockAdapter::reset();
$tick2 = EmailQueueService::processBatch(5, 5, 'v3_test_worker_resumed');
$sentCountFirstRecipient = (int)$db->query("SELECT COUNT(*) FROM campaign_email_queue q JOIN campaign_recipients r ON q.recipient_id = r.recipient_id WHERE q.campaign_id = {$campAId} AND r.email = " . $db->quote((string)$sentEmailFirst))->fetchColumn();
$sentTotalA = (int)$db->query("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = {$campAId} AND status = 'sent'")->fetchColumn();
assertOpt(
    $resumeResA['success'] === true
    && $resumeDouble['success'] === false
    && ($tick2['sent'] ?? 0) === 1
    && $sentCountFirstRecipient === 1
    && $sentTotalA === 2,
    'Resume dispatches remaining recipient without re-sending first recipient (zero duplicates)'
);

// Cancel typed confirmation check + preserves rows & marks unsent recipients cancelled
$cancelTargetId = $bModel->saveCampaign([
    'name' => 'Cancel Check Camp C',
    'from_name' => 'Axiora Global',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $optinListId,
    'subject_a' => 'Cancel Subject',
    'html_content' => '<p>Cancel test body.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$bModel->launchCampaign($cancelTargetId, 1);
$cancelWrong = CampaignAnalyticsV3Service::cancelSelectedCampaign($cancelTargetId, 1, 'WRONG', $db);
$cancelOk = CampaignAnalyticsV3Service::cancelSelectedCampaign($cancelTargetId, 1, 'CANCEL', $db);
$cancelDouble = CampaignAnalyticsV3Service::cancelSelectedCampaign($cancelTargetId, 1, 'CANCEL', $db);
$qCancelCount = (int)$db->query("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = {$cancelTargetId} AND status = 'cancelled'")->fetchColumn();
$crcCount = (int)$db->query("SELECT COUNT(*) FROM campaign_recipient_cancellations WHERE campaign_id = {$cancelTargetId}")->fetchColumn();
$campBAfterCancel = $bModel->getById($campBId);
$auditPauseCancel = CampaignAnalyticsV3Service::getAuditLogPage(['campaign_id' => $cancelTargetId, 'action' => 'cancelled'], 1, 10, $db);

assertOpt(
    $cancelWrong['success'] === false
    && $cancelOk['success'] === true
    && $cancelDouble['success'] === false
    && $qCancelCount === 2
    && $crcCount === 2
    && in_array($campBAfterCancel->status, ['queued', 'sending'], true)
    && count($auditPauseCancel['rows']) === 1
    && (int)$auditPauseCancel['rows'][0]['affected_count'] === 2,
    'Cancel enforces typed confirm, marks unsent queue/recipients cancelled without deleting rows, writes audit log, and leaves Camp B untouched'
);

echo "[27/27] Testing Phase 3 Item 3: Retry Failed Emails (Grouped Reasons, Suppression/Bounce/Complaint Skips, 1-Retry Limit, Zero Duplicates)...\n";
require __DIR__ . '/../migrations/0095_campaign_recipient_retries.php';

$retryListId = 9095;
$db->exec("INSERT OR IGNORE INTO campaign_lists (list_id, name) VALUES ({$retryListId}, 'Item3 Retry List')");

$retryCampId = $bModel->saveCampaign([
    'name' => 'Retry Failed Check Camp D',
    'from_name' => 'Axiora Global',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $retryListId,
    'subject_a' => 'Retry Test Subject',
    'html_content' => '<p>Retry mechanism verification email.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'completed', sent_count = 1 WHERE campaign_id = {$retryCampId}");

// Helper to seed contacts, recipients, and queue entries for every classification case
$seedRetryCase = static function (
    int $cid,
    string $email,
    string $recipStatus,
    string $qStatus,
    ?string $lastError,
    string $bounceType = 'none',
    string $contactStatus = 'subscribed'
) use ($db): int {
    $db->prepare("INSERT INTO campaign_contacts (email, first_name, status, consent_type) VALUES (:e, 'Test', :cs, 'explicit_optin')")
       ->execute([':e' => $email, ':cs' => $contactStatus]);
    $contactId = (int)$db->lastInsertId();
    $tok = bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO campaign_recipients (campaign_id, contact_id, email, status, bounce_type, bounce_reason, unsubscribe_token)
                  VALUES (:cid, :ctid, :e, :rs, :bt, :br, :tok)")
       ->execute([':cid' => $cid, ':ctid' => $contactId, ':e' => $email, ':rs' => $recipStatus, ':bt' => $bounceType, ':br' => $lastError, ':tok' => $tok]);
    $rid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO campaign_email_queue (campaign_id, recipient_id, status, priority, attempts, max_attempts, scheduled_at, last_error)
                  VALUES (:cid, :rid, :qs, 10, 3, 3, datetime('now', '-10 minutes'), :err)")
       ->execute([':cid' => $cid, ':rid' => $rid, ':qs' => $qStatus, ':err' => $lastError]);
    return $rid;
};

// Seed 2 eligible failed recipients, 5 skipped failed recipients (suppression, hard bounce, complaint, duplicate sent queue, cancelled), and 1 delivered recipient
$ridElig1 = $seedRetryCase($retryCampId, 'elig1_retry@example.test', 'failed', 'failed', 'SMTP 421 Temporary deferral');
$ridElig2 = $seedRetryCase($retryCampId, 'elig2_retry@example.test', 'failed', 'failed', 'SMTP 421 Temporary deferral');
$ridSupp  = $seedRetryCase($retryCampId, 'supp_retry@example.test', 'failed', 'failed', 'Provider timeout');
$db->exec("INSERT OR IGNORE INTO campaign_suppressions (email, reason) VALUES ('supp_retry@example.test', 'unsubscribe')");
$ridHard  = $seedRetryCase($retryCampId, 'hard_retry@example.test', 'failed', 'failed', '550 5.1.1 User unknown', 'hard', 'bounced');
$ridComp  = $seedRetryCase($retryCampId, 'comp_retry@example.test', 'failed', 'failed', 'Feedback loop block', 'none', 'complained');
$ridDupQ  = $seedRetryCase($retryCampId, 'dupq_retry@example.test', 'failed', 'sent', 'Stale recipient status');
$ridCanc  = $seedRetryCase($retryCampId, 'canc_retry@example.test', 'failed', 'cancelled', 'User cancelled');
$db->exec("INSERT INTO campaign_recipient_cancellations (recipient_id, campaign_id, cancelled_by) VALUES ({$ridCanc}, {$retryCampId}, 1)");
$ridDeliv = $seedRetryCase($retryCampId, 'deliv_retry@example.test', 'delivered', 'sent', null);

// Preview check: grouped failure reasons + exact eligible & skipped breakdowns
$retryPrev = CampaignAnalyticsV3Service::getRetryFailedPreview($retryCampId, false, $db);
assertOpt(
    $retryPrev['success'] === true
    && (int)$retryPrev['total_failed'] === 7
    && (int)$retryPrev['eligible_count'] === 2
    && (int)$retryPrev['skipped_total'] === 5
    && (int)($retryPrev['skipped_breakdown']['global_suppression'] ?? 0) === 1
    && (int)($retryPrev['skipped_breakdown']['hard_bounce'] ?? 0) === 1
    && (int)($retryPrev['skipped_breakdown']['complained'] ?? 0) === 1
    && (int)($retryPrev['skipped_breakdown']['already_queued_or_sent'] ?? 0) === 1
    && (int)($retryPrev['skipped_breakdown']['cancelled'] ?? 0) === 1
    && !empty($retryPrev['failure_reasons'])
    && $retryPrev['failure_reasons'][0]['reason'] === 'SMTP 421 Temporary deferral'
    && (int)$retryPrev['failure_reasons'][0]['count'] === 2,
    'Retry preview groups failure reasons cleanly and skips suppressed, hard-bounced, complained, duplicate-queued, and cancelled recipients'
);

// Cancelled campaign rejects retry without changing data
$cancelledRetryReject = CampaignAnalyticsV3Service::retryFailedRecipients($cancelTargetId, 1, false, false, $db);
assertOpt($cancelledRetryReject['success'] === false, 'Cancelled campaign rejects retry failed operation cleanly');

// Execute first retry: re-queues ONLY the 2 eligible recipients, zero inline dispatches, preserves delivered/skipped rows, writes audit log
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '+2 hours') WHERE campaign_id = {$campBId}");
TestInfraMockAdapter::reset();
$retryRun1 = CampaignAnalyticsV3Service::retryFailedRecipients($retryCampId, 1, false, false, $db);
$inlineSentCount = count(TestInfraMockAdapter::getDispatchedMessages());
$retryCampAfter = $bModel->getById($retryCampId);
$qElig1Status = $db->query("SELECT status FROM campaign_email_queue WHERE recipient_id = {$ridElig1}")->fetchColumn();
$qElig2Status = $db->query("SELECT status FROM campaign_email_queue WHERE recipient_id = {$ridElig2}")->fetchColumn();
$qSuppStatus  = $db->query("SELECT status FROM campaign_email_queue WHERE recipient_id = {$ridSupp}")->fetchColumn();
$qHardStatus  = $db->query("SELECT status FROM campaign_email_queue WHERE recipient_id = {$ridHard}")->fetchColumn();
$qCompStatus  = $db->query("SELECT status FROM campaign_email_queue WHERE recipient_id = {$ridComp}")->fetchColumn();
$auditRetried1 = CampaignAnalyticsV3Service::getAuditLogPage(['campaign_id' => $retryCampId, 'action' => 'retried'], 1, 10, $db);

assertOpt(
    $retryRun1['success'] === true
    && (int)$retryRun1['affected_count'] === 2
    && $inlineSentCount === 0
    && $retryCampAfter->status === 'queued'
    && $qElig1Status === 'pending' && $qElig2Status === 'pending'
    && $qSuppStatus === 'failed' && $qHardStatus === 'failed' && $qCompStatus === 'failed'
    && count($auditRetried1['rows']) === 1
    && (int)$auditRetried1['rows'][0]['affected_count'] === 2,
    'First retry queues only 2 eligible recipients into normal pending queue without inline sending, skips suppressed/bounced/complained, and logs audit entry'
);

// Dispatch re-queued items through normal worker pacing; confirm only elig1 & elig2 send and sibling Camp B stays intact
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes') WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
TestInfraMockAdapter::reset();
$retryWorker1 = EmailQueueService::processBatch(1, 5, 'retry_worker_1');
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes') WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
$retryWorker2 = EmailQueueService::processBatch(1, 5, 'retry_worker_2');
$delivSentCount = (int)$db->query("SELECT COUNT(*) FROM campaign_email_queue WHERE recipient_id = {$ridDeliv}")->fetchColumn();
assertOpt(
    ($retryWorker1['sent'] ?? 0) === 1
    && ($retryWorker2['sent'] ?? 0) === 1
    && $delivSentCount === 1,
    'Normal queue worker dispatches both retried recipients under pacing rules with zero duplicates on already-delivered recipient'
);

// Simulate elig1 failing a second time -> verify 1-retry limit blocks default retry & requires explicit secondary confirmation
$db->exec("UPDATE campaign_recipients SET status = 'failed', bounce_reason = 'Transient 451 again' WHERE recipient_id = {$ridElig1}");
$db->exec("UPDATE campaign_email_queue SET status = 'failed', last_error = 'Transient 451 again' WHERE recipient_id = {$ridElig1}");

$prev2Default = CampaignAnalyticsV3Service::getRetryFailedPreview($retryCampId, false, $db);
$retry2Blocked = CampaignAnalyticsV3Service::retryFailedRecipients($retryCampId, 1, false, false, $db);
$retry2Unconfirmed = CampaignAnalyticsV3Service::retryFailedRecipients($retryCampId, 1, true, false, $db);
$retry2Confirmed = CampaignAnalyticsV3Service::retryFailedRecipients($retryCampId, 1, true, true, $db);
$elig1RetryCount = (int)$db->query("SELECT retry_count FROM campaign_recipient_retries WHERE campaign_id = {$retryCampId} AND recipient_id = {$ridElig1}")->fetchColumn();

assertOpt(
    (int)$prev2Default['eligible_count'] === 0
    && (int)($prev2Default['skipped_breakdown']['already_retried'] ?? 0) === 1
    && $retry2Blocked['success'] === false
    && $retry2Unconfirmed['success'] === false
    && $retry2Confirmed['success'] === true
    && (int)$retry2Confirmed['affected_count'] === 1
    && $elig1RetryCount === 2,
    '1-retry limit blocks repeat retries by default and without secondary confirmation, succeeds only when explicitly re-confirmed while still excluding suppressed/bounced/complained'
);

echo "[28/28] Testing Phase 3 Item 4: Resend to Non-Openers (Preview Counts, Exclusions, Differing Subject, Draft Copy, Duplicate Guard, Normal Queue)...\n";
require __DIR__ . '/../migrations/0096_campaign_resend_non_openers.php';

$origNonOpenListId = 9096;
$db->exec("INSERT OR IGNORE INTO campaign_lists (list_id, name, list_category) VALUES ({$origNonOpenListId}, 'Item4 Orig NonOpener List', 'marketing_optin')");

$origCampId = $bModel->saveCampaign([
    'name' => 'Orig NonOpener Source Camp',
    'from_name' => 'Axiora Global',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $origNonOpenListId,
    'subject_a' => 'Original Workshop Invitation',
    'html_content' => '<p>Hello {{first_name}}, join our workshop. <a href="{{unsubscribe_url}}">Unsubscribe</a> | Axiora Global Solutions, Cyber City, Hyderabad, India</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'personal_style',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'completed', total_recipients = 10, sent_count = 10, delivered_count = 9, open_count = 1 WHERE campaign_id = {$origCampId}");

$seedNonOpenerCase = static function (
    int $cid,
    int $lid,
    string $email,
    string $rStatus,
    int $openCnt = 0,
    ?string $deliveredAt = null,
    ?string $openedAt = null,
    string $bounceType = 'none',
    string $contactStatus = 'subscribed'
) use ($db): int {
    $db->prepare("INSERT INTO campaign_contacts (email, first_name, last_name, status, consent_type, verification_status)
                  VALUES (:e, 'Lead', 'User', :cs, 'explicit_optin', 'valid')")
       ->execute([':e' => $email, ':cs' => $contactStatus]);
    $contactId = (int)$db->lastInsertId();
    $db->prepare("INSERT OR IGNORE INTO campaign_list_contacts (list_id, contact_id, status) VALUES (:lid, :ctid, 'active')")
       ->execute([':lid' => $lid, ':ctid' => $contactId]);
    $tok = bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO campaign_recipients (campaign_id, contact_id, email, status, open_count, opened_at, delivered_at, sent_at, bounce_type, unsubscribe_token)
                  VALUES (:cid, :ctid, :e, :rs, :oc, :oa, :da, datetime('now', '-2 hours'), :bt, :tok)")
       ->execute([
           ':cid' => $cid, ':ctid' => $contactId, ':e' => $email, ':rs' => $rStatus,
           ':oc' => $openCnt, ':oa' => $openedAt, ':da' => $deliveredAt, ':bt' => $bounceType, ':tok' => $tok
       ]);
    return (int)$db->lastInsertId();
};

$nowUtc = gmdate('Y-m-d H:i:s', time() - 3600);
$roElig1 = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_elig1@example.test', 'delivered', 0, $nowUtc);
$roElig2 = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_elig2@example.test', 'delivered', 0, $nowUtc);
$roElig3 = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_elig3@example.test', 'delivered', 0, $nowUtc);
$roOpen1 = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_opened@example.test', 'delivered', 1, $nowUtc, $nowUtc);
$roUnsub = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_unsub@example.test', 'delivered', 0, $nowUtc, null, 'none', 'unsubscribed');
$roComp  = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_comp@example.test', 'complained', 0, $nowUtc, null, 'none', 'complained');
$roHard  = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_hard@example.test', 'bounced', 0, $nowUtc, null, 'hard', 'bounced');
$roSupp  = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_supp@example.test', 'delivered', 0, $nowUtc);
$db->exec("INSERT OR IGNORE INTO campaign_suppressions (email, reason) VALUES ('no_supp@example.test', 'admin_manual')");
$roBot   = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_bot@example.test', 'delivered', 0, $nowUtc);
$db->prepare("INSERT INTO campaign_email_events (campaign_id, recipient_id, event_type, user_agent) VALUES (:cid, :rid, 'open', 'Proofpoint URL Defense Scanner')")
   ->execute([':cid' => $origCampId, ':rid' => $roBot]);
// Note: roBot has an 'open' row in campaign_email_events; also test pure bot event detection cleanly AND sent-only unconfirmed exclusion:
$roSentOnly = $seedNonOpenerCase($origCampId, $origNonOpenListId, 'no_sentonly@example.test', 'sent', 0, null);

// Preview check: note $roBot had open event in campaign_email_events so total_opened counts both roOpen1 + roBot OR wait:
// Wait: let's verify exact counts returned by getResendNonOpenersPreview()!
$rsPrev1 = CampaignAnalyticsV3Service::getResendNonOpenersPreview($origCampId, $db);
assertOpt(
    $rsPrev1['success'] === true
    && (int)$rsPrev1['total_original_recipients'] === 10
    && (int)$rsPrev1['total_delivered'] === 9
    && (int)$rsPrev1['total_opened'] === 1
    && (int)$rsPrev1['total_non_openers'] === 8
    && (int)$rsPrev1['total_eligible'] === 3
    && (int)$rsPrev1['total_excluded'] === 5
    && (int)$rsPrev1['not_delivered_sent_only'] === 1
    && (int)($rsPrev1['excluded_breakdown']['unsubscribed'] ?? 0) === 1
    && (int)($rsPrev1['excluded_breakdown']['complained'] ?? 0) === 1
    && (int)($rsPrev1['excluded_breakdown']['hard_bounced'] ?? 0) === 1
    && (int)($rsPrev1['excluded_breakdown']['global_suppression'] ?? 0) === 1
    && (int)($rsPrev1['excluded_breakdown']['likely_bot_open'] ?? 0) === 1
    && stripos((string)($rsPrev1['accuracy_warning'] ?? ''), 'Apple') !== false,
    'Non-opener preview reconciles Original, Delivered, Opened, Non-Openers, Eligible, and Excluded counts with Apple MPP warning'
);

// Validation checks: same subject, blank subject, empty selection, and excluded recipient IDs rejected without side effects
$sameSubjErr = CampaignAnalyticsV3Service::createNonOpenerResendDraft($origCampId, 'original workshop invitation', [$roElig1], null, 1, $db);
$blankSubjErr = CampaignAnalyticsV3Service::createNonOpenerResendDraft($origCampId, '   ', [$roElig1], null, 1, $db);
$emptySelErr = CampaignAnalyticsV3Service::createNonOpenerResendDraft($origCampId, 'Distinct Subject 2', [], null, 1, $db);
$exclOnlyErr = CampaignAnalyticsV3Service::createNonOpenerResendDraft($origCampId, 'Distinct Subject 2', [$roSupp, $roHard, $roComp, $roUnsub, $roOpen1], null, 1, $db);
assertOpt(
    $sameSubjErr['success'] === false
    && $blankSubjErr['success'] === false
    && $emptySelErr['success'] === false
    && $exclOnlyErr['success'] === false,
    'Resend draft creation rejects identical/blank subjects, empty selections, and excluded recipients without writing drafts'
);

// Admin selects ONLY roElig1 & roElig2 (plus tampered roSupp which server drops), leaving roElig3 unselected
$origBefore = $bModel->getById($origCampId);
TestInfraMockAdapter::reset();
$rsCreate = CampaignAnalyticsV3Service::createNonOpenerResendDraft(
    $origCampId,
    'Second Look: Workshop Recording & Q&A',
    [$roElig1, $roElig2, $roSupp],
    'Resend NonOpeners Batch 1',
    1,
    $db
);
$newResendId = (int)($rsCreate['new_campaign_id'] ?? 0);
$newResendCamp = $newResendId > 0 ? $bModel->getById($newResendId) : null;
$origAfter = $bModel->getById($origCampId);
$origListCount = (int)$db->query("SELECT COUNT(*) FROM campaign_list_contacts WHERE list_id = {$origNonOpenListId}")->fetchColumn();
$newListCount = $newResendCamp ? (int)$db->query("SELECT COUNT(*) FROM campaign_list_contacts WHERE list_id = " . (int)$newResendCamp->list_id)->fetchColumn() : 0;
$auditResent = CampaignAnalyticsV3Service::getAuditLogPage(['campaign_id' => $origCampId, 'action' => 'resent'], 1, 10, $db);

assertOpt(
    $rsCreate['success'] === true
    && (int)$rsCreate['affected_count'] === 2
    && count(TestInfraMockAdapter::getDispatchedMessages()) === 0
    && $newResendCamp !== null
    && $newResendCamp->status === 'draft'
    && $newResendCamp->subject_a === 'Second Look: Workshop Recording & Q&A'
    && (int)$newResendCamp->total_recipients === 2
    && $newListCount === 2
    && $origAfter->status === $origBefore->status
    && $origAfter->subject_a === $origBefore->subject_a
    && $origListCount === 10
    && count($auditResent['rows']) === 1
    && (int)$auditResent['rows'][0]['affected_count'] === 2
    && (int)$auditResent['rows'][0]['entity_id'] === $newResendId,
    'Resend creates new Draft campaign + snapshot list for selected eligible non-openers only, triggers zero inline sends, leaves original untouched, and writes audit log'
);

// Duplicate resend guard: roElig1 & roElig2 are now excluded as already_resent; only roElig3 remains eligible
$rsPrev2 = CampaignAnalyticsV3Service::getResendNonOpenersPreview($origCampId, $db);
$dupResendTry = CampaignAnalyticsV3Service::createNonOpenerResendDraft($origCampId, 'Another Subject Attempt', [$roElig1, $roElig2], null, 1, $db);
assertOpt(
    (int)$rsPrev2['total_eligible'] === 1
    && (int)($rsPrev2['excluded_breakdown']['already_resent'] ?? 0) === 2
    && $dupResendTry['success'] === false,
    'Duplicate resend prevention excludes already-resent recipients in preview and blocks re-creating resends for them'
);

// Launch newly created Draft via normal launchCampaign() + processBatch(): dispatches ONLY selected 2 non-openers under normal pacing/quotas
$launchResend = $bModel->launchCampaign($newResendId, 1);
$resendQueuedRows = (int)$db->query("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = {$newResendId} AND status = 'pending'")->fetchColumn();
$db->exec("UPDATE campaign_email_queue SET scheduled_at = datetime('now', '-5 seconds') WHERE campaign_id = {$newResendId}");
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes') WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
TestInfraMockAdapter::reset();
$rsTick1 = EmailQueueService::processBatch(1, 5, 'resend_worker_1');
$db->exec("UPDATE campaign_global_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes') WHERE state_id = 1");
$db->exec("UPDATE campaign_domain_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
$db->exec("UPDATE campaign_sender_dispatch_state SET last_dispatched_at = datetime('now', '-10 minutes')");
$rsTick2 = EmailQueueService::processBatch(1, 5, 'resend_worker_2');
$dispatchedTos = array_column(TestInfraMockAdapter::getDispatchedMessages(), 'to');
sort($dispatchedTos);

assertOpt(
    !empty($launchResend['success'])
    && $resendQueuedRows === 2
    && ($rsTick1['sent'] ?? 0) === 1
    && ($rsTick2['sent'] ?? 0) === 1
    && $dispatchedTos === ['no_elig1@example.test', 'no_elig2@example.test'],
    'Launching the Resend Draft queues ONLY selected non-openers and normal worker pacing dispatches them cleanly'
);

echo "[29/29] Testing Phase 3 Item 5: Save Openers / Clickers as Contact List (Bot Filter, Segments, Category Isolation, Deduplication, Audit)...\n";
$slSrcListId = 9097;
$slColdListId = 9098;
$slInternalListId = 9099;
$slCompatListId = 9100;
$db->exec("INSERT OR IGNORE INTO campaign_lists (list_id, name, is_internal, list_category) VALUES ({$slSrcListId}, 'Item5 Source Optin List', 0, 'marketing_optin')");
$db->exec("INSERT OR IGNORE INTO campaign_lists (list_id, name, is_internal, list_category) VALUES ({$slColdListId}, 'Item5 Incompatible Cold List', 0, 'cold_outreach')");
$db->exec("INSERT OR IGNORE INTO campaign_lists (list_id, name, is_internal, list_category) VALUES ({$slInternalListId}, 'Item5 Restricted Internal List', 1, 'marketing_optin')");
$db->exec("INSERT OR IGNORE INTO campaign_lists (list_id, name, is_internal, list_category) VALUES ({$slCompatListId}, 'Item5 Compatible Optin Target', 0, 'marketing_optin')");

$slCampId = $bModel->saveCampaign([
    'name' => 'Engaged Export Source Camp',
    'from_name' => 'Axiora Global',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $slSrcListId,
    'subject_a' => 'Engagement Campaign Subject',
    'html_content' => '<p>Hello engaged readers.</p>',
    'campaign_category' => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'communication_intent' => 'promotional',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'completed' WHERE campaign_id = {$slCampId}");

$seedEngagedCase = static function (
    int $cid,
    string $email,
    string $rStatus,
    int $openCnt,
    int $clickCnt,
    string $contactStatus = 'subscribed',
    string $consentType = 'explicit_optin',
    string $bounceType = 'none',
    ?string $evType = null,
    ?string $evUa = null
) use ($db): array {
    $db->prepare("INSERT INTO campaign_contacts (email, first_name, last_name, status, consent_type, verification_status)
                  VALUES (:e, 'Engaged', 'Contact', :cs, :ct, 'valid')")
       ->execute([':e' => $email, ':cs' => $contactStatus, ':ct' => $consentType]);
    $contactId = (int)$db->lastInsertId();
    $tok = bin2hex(random_bytes(16));
    $db->prepare("INSERT INTO campaign_recipients (campaign_id, contact_id, email, status, open_count, opened_at, click_count, clicked_at, sent_at, delivered_at, bounce_type, unsubscribe_token)
                  VALUES (:cid, :ctid, :e, :rs, :oc, :oa, :cc, :ca, datetime('now', '-2 hours'), datetime('now', '-2 hours'), :bt, :tok)")
       ->execute([
           ':cid'  => $cid,
           ':ctid' => $contactId,
           ':e'    => $email,
           ':rs'   => $rStatus,
           ':oc'   => $openCnt,
           ':oa'   => $openCnt > 0 ? gmdate('Y-m-d H:i:s', time() - 1800) : null,
           ':cc'   => $clickCnt,
           ':ca'   => $clickCnt > 0 ? gmdate('Y-m-d H:i:s', time() - 1700) : null,
           ':bt'   => $bounceType,
           ':tok'  => $tok,
       ]);
    $rid = (int)$db->lastInsertId();
    if ($evType !== null) {
        $db->prepare("INSERT INTO campaign_email_events (campaign_id, recipient_id, contact_id, event_type, user_agent, created_at)
                      VALUES (:cid, :rid, :ctid, :et, :ua, :ca)")
           ->execute([
               ':cid'  => $cid,
               ':rid'  => $rid,
               ':ctid' => $contactId,
               ':et'   => $evType,
               ':ua'   => $evUa ?: 'Mozilla/5.0',
               ':ca'   => gmdate('Y-m-d H:i:s', time() - 1800),
           ]);
    }
    return ['contact_id' => $contactId, 'recipient_id' => $rid];
};

$eOpenHuman  = $seedEngagedCase($slCampId, 'sl_open_human@example.test', 'delivered', 1, 0, 'subscribed', 'explicit_optin', 'none', 'open', 'Mozilla/5.0');
$eClickHuman = $seedEngagedCase($slCampId, 'sl_click_human@example.test', 'delivered', 1, 1, 'subscribed', 'explicit_optin', 'none', 'click', 'Mozilla/5.0');
$eClickOnly  = $seedEngagedCase($slCampId, 'sl_click_only@example.test', 'delivered', 0, 1, 'subscribed', 'explicit_optin', 'none', 'click', 'Mozilla/5.0');
$eBotOnly    = $seedEngagedCase($slCampId, 'sl_bot_only@example.test', 'delivered', 1, 0, 'subscribed', 'explicit_optin', 'none', 'open', 'Barracuda Sentinel Scanner');
$eUnsub      = $seedEngagedCase($slCampId, 'sl_unsub@example.test', 'delivered', 1, 0, 'unsubscribed', 'explicit_optin', 'none', 'open', 'Mozilla/5.0');
$eComp       = $seedEngagedCase($slCampId, 'sl_comp@example.test', 'complained', 1, 0, 'complained', 'explicit_optin', 'none', 'open', 'Mozilla/5.0');
$eHard       = $seedEngagedCase($slCampId, 'sl_hard@example.test', 'bounced', 1, 0, 'bounced', 'explicit_optin', 'hard', 'open', 'Mozilla/5.0');
$eSupp       = $seedEngagedCase($slCampId, 'sl_supp@example.test', 'delivered', 1, 0, 'subscribed', 'explicit_optin', 'none', 'open', 'Mozilla/5.0');
$db->exec("INSERT OR IGNORE INTO campaign_suppressions (email, reason) VALUES ('sl_supp@example.test', 'admin_manual')");
$eColdMix    = $seedEngagedCase($slCampId, 'sl_cold_mix@example.test', 'delivered', 1, 0, 'subscribed', 'legitimate_interest', 'none', 'open', 'Mozilla/5.0');

// Seed sl_open_human into $slCompatListId beforehand to test existing-list duplicate prevention
$db->exec("INSERT OR IGNORE INTO campaign_list_contacts (list_id, contact_id, status) VALUES ({$slCompatListId}, {$eOpenHuman['contact_id']}, 'active')");

// Preview checks: Openers, Clickers, Both, Exclude Bots ON vs OFF, and compatible list dropdown
$prevOpeners = CampaignAnalyticsV3Service::getEngagedListPreview($slCampId, 'openers', true, null, $db);
$prevClickers = CampaignAnalyticsV3Service::getEngagedListPreview($slCampId, 'clickers', true, null, $db);
$prevBoth = CampaignAnalyticsV3Service::getEngagedListPreview($slCampId, 'both', true, null, $db);
$prevRawOpeners = CampaignAnalyticsV3Service::getEngagedListPreview($slCampId, 'openers', false, null, $db);
$compatIds = array_map(static fn($l) => (int)$l['list_id'], $prevBoth['compatible_existing_lists'] ?? []);

assertOpt(
    $prevOpeners['success'] === true
    && (int)$prevOpeners['eligible_count'] === 2
    && (int)($prevOpeners['excluded_counts']['likely_bot_excluded'] ?? 0) === 1
    && (int)($prevOpeners['excluded_counts']['unsubscribed'] ?? 0) === 1
    && (int)($prevOpeners['excluded_counts']['complained'] ?? 0) === 1
    && (int)($prevOpeners['excluded_counts']['hard_bounced'] ?? 0) === 1
    && (int)($prevOpeners['excluded_counts']['global_suppression'] ?? 0) === 1
    && (int)($prevOpeners['excluded_counts']['category_isolation'] ?? 0) === 1
    && (int)$prevClickers['eligible_count'] === 2
    && (int)$prevBoth['eligible_count'] === 3
    && (int)$prevRawOpeners['eligible_count'] === 3
    && in_array($slCompatListId, $compatIds, true)
    && !in_array($slColdListId, $compatIds, true)
    && !in_array($slInternalListId, $compatIds, true),
    'Save-list previews separate Openers/Clickers/Both, apply bot/suppression/bounce/complaint/isolation filters, and allow only category-compatible non-internal lists'
);

// Save subset into a NEW contact list (with tampered excluded contact IDs rejected silently); verify zero emails sent & audit log written
TestInfraMockAdapter::reset();
$saveNewRes = CampaignAnalyticsV3Service::saveEngagedContactsToList(
    $slCampId,
    'both',
    [$eOpenHuman['contact_id'], $eClickOnly['contact_id'], $eUnsub['contact_id'], $eSupp['contact_id'], $eColdMix['contact_id']],
    ['target_mode' => 'new', 'new_list_name' => 'Item5 Saved Subset List'],
    true,
    1,
    $db
);
$savedNewListId = (int)($saveNewRes['target_list_id'] ?? 0);
$savedNewListRow = $savedNewListId > 0
    ? $db->query("SELECT list_id, name, is_internal, list_category FROM campaign_lists WHERE list_id = {$savedNewListId}")->fetch(PDO::FETCH_OBJ)
    : null;
$savedNewMembers = $savedNewListId > 0
    ? (int)$db->query("SELECT COUNT(*) FROM campaign_list_contacts WHERE list_id = {$savedNewListId}")->fetchColumn()
    : 0;
$auditListNew = CampaignAnalyticsV3Service::getAuditLogPage(['campaign_id' => $slCampId, 'action' => 'list_saved'], 1, 10, $db);

assertOpt(
    $saveNewRes['success'] === true
    && (int)$saveNewRes['affected_count'] === 2
    && count(TestInfraMockAdapter::getDispatchedMessages()) === 0
    && $savedNewListRow !== null
    && $savedNewListRow->list_category === 'marketing_optin'
    && (int)$savedNewListRow->is_internal === 0
    && $savedNewMembers === 2
    && count($auditListNew['rows']) === 1
    && (int)$auditListNew['rows'][0]['entity_id'] === $savedNewListId
    && (int)$auditListNew['rows'][0]['affected_count'] === 2,
    'Saving selected contacts to a new list creates category-matched list, strips ineligible IDs, sends zero emails, and logs list_saved audit entry'
);

// Existing list isolation guards & duplicate prevention
$saveColdFail = CampaignAnalyticsV3Service::saveEngagedContactsToList(
    $slCampId,
    'both',
    [$eClickHuman['contact_id']],
    ['target_mode' => 'existing', 'existing_list_id' => $slColdListId],
    true,
    1,
    $db
);
$saveInternalFail = CampaignAnalyticsV3Service::saveEngagedContactsToList(
    $slCampId,
    'both',
    [$eClickHuman['contact_id']],
    ['target_mode' => 'existing', 'existing_list_id' => $slInternalListId],
    true,
    1,
    $db
);
$saveCompatOk = CampaignAnalyticsV3Service::saveEngagedContactsToList(
    $slCampId,
    'both',
    [$eOpenHuman['contact_id'], $eClickHuman['contact_id'], $eClickOnly['contact_id']],
    ['target_mode' => 'existing', 'existing_list_id' => $slCompatListId],
    true,
    1,
    $db
);
$compatFinalMembers = (int)$db->query("SELECT COUNT(*) FROM campaign_list_contacts WHERE list_id = {$slCompatListId}")->fetchColumn();
$saveDupOnly = CampaignAnalyticsV3Service::saveEngagedContactsToList(
    $slCampId,
    'both',
    [$eOpenHuman['contact_id'], $eClickHuman['contact_id']],
    ['target_mode' => 'existing', 'existing_list_id' => $slCompatListId],
    true,
    1,
    $db
);

assertOpt(
    $saveColdFail['success'] === false
    && $saveInternalFail['success'] === false
    && $saveCompatOk['success'] === true
    && (int)$saveCompatOk['affected_count'] === 2
    && $compatFinalMembers === 3
    && $saveDupOnly['success'] === false,
    'Existing-list save blocks cross-category and internal lists, adds only non-duplicate contacts, and prevents duplicate inserts on repeat saves'
);

echo "[30/30] Testing Phase 3 Item 6: Duplicate Campaign (Draft Reset, Zero Stats/Recipients, Settings Preserved, Category Isolation, Audit)...\n";
$dupSrcId = $bModel->saveCampaign([
    'name'                      => 'Dup Source Broadcast',
    'subject_a'                 => 'Dup Subject A',
    'subject_b'                 => 'Dup Subject B',
    'ab_split_percent'          => 20,
    'ab_winner_metric'          => 'clicks',
    'preheader'                 => 'Dup Preview Snippet',
    'from_name'                 => 'Axiora Outreach',
    'from_email'                => 'grow@axioraglobalsolutions.in',
    'reply_to'                  => 'reply@axioraglobalsolutions.in',
    'list_id'                   => $slSrcListId,
    'template_id'               => 1,
    'html_content'              => '<p>Hello <a href="https://example.test">link</a> | <a href="{{unsubscribe_url}}">Unsubscribe</a> Axiora Global Solutions, Hyderabad, India</p>',
    'communication_intent'      => 'promotional',
    'campaign_category'         => EmailRouterService::CATEGORY_MARKETING_OPTIN,
    'is_warmup_enabled'         => 1,
    'send_interval_seconds'     => 60,
    'use_domain_rotation'       => 1,
    'sender_pool_emails'        => ['grow@axioraglobalsolutions.in', 'growth@axioraglobalsolutions.in'],
    'daily_send_limit'          => 450,
    'bounce_pause_threshold'    => 3.5,
    'complaint_pause_threshold' => 0.25,
    'track_opens'               => 1,
    'track_clicks'              => 0,
], 1);
$db->exec("UPDATE campaigns_broadcast
           SET status = 'completed',
               scheduled_at = '2026-12-01 09:00:00',
               started_at = '2026-12-01 09:01:00',
               completed_at = '2026-12-01 10:00:00',
               total_recipients = 25,
               sent_count = 24,
               delivered_count = 23,
               bounced_count = 1,
               complained_count = 1,
               unsubscribed_count = 2,
               pre_send_checklist_passed = 1
           WHERE campaign_id = {$dupSrcId}");
$dupSrcRow = $bModel->getById($dupSrcId);

// Seed recipient & queue rows on source campaign to prove NONE get copied
$db->prepare("INSERT INTO campaign_recipients (campaign_id, contact_id, email, status, unsubscribe_token) VALUES (:cid, :ctid, 'src_r@example.test', 'delivered', 'tok_dup_src_1')")
   ->execute([':cid' => $dupSrcId, ':ctid' => $eOpenHuman['contact_id']]);
$srcRecipId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO campaign_email_queue (campaign_id, recipient_id, status) VALUES (:cid, :rid, 'sent')")
   ->execute([':cid' => $dupSrcId, ':rid' => $srcRecipId]);

$dupPrev = CampaignAnalyticsV3Service::getDuplicateCampaignPreview($dupSrcId, $db);
TestInfraMockAdapter::reset();
$dupRes = CampaignAnalyticsV3Service::duplicateSelectedCampaign($dupSrcId, null, 1, $db);
$dupNewId = (int)($dupRes['new_campaign_id'] ?? 0);
$dupNewRow = $dupNewId > 0 ? $bModel->getById($dupNewId) : null;
$dupSrcAfter = $bModel->getById($dupSrcId);
$dupNewRecips = $dupNewId > 0 ? (int)$db->query("SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = {$dupNewId}")->fetchColumn() : -1;
$dupNewQueue = $dupNewId > 0 ? (int)$db->query("SELECT COUNT(*) FROM campaign_email_queue WHERE campaign_id = {$dupNewId}")->fetchColumn() : -1;
$auditDup = CampaignAnalyticsV3Service::getAuditLogPage(['campaign_id' => $dupSrcId, 'action' => 'duplicated'], 1, 10, $db);

assertOpt(
    $dupPrev['success'] === true
    && $dupPrev['suggested_name'] === 'Dup Source Broadcast Copy'
    && $dupRes['success'] === true
    && $dupNewId > 0 && $dupNewId !== $dupSrcId
    && count(TestInfraMockAdapter::getDispatchedMessages()) === 0
    && $dupNewRow !== null
    && $dupNewRow->campaign_code !== $dupSrcRow->campaign_code
    && $dupNewRow->name === 'Dup Source Broadcast Copy'
    && $dupNewRow->status === 'draft'
    && $dupNewRow->scheduled_at === null && $dupNewRow->started_at === null && $dupNewRow->completed_at === null
    && (int)$dupNewRow->total_recipients === 0 && (int)$dupNewRow->sent_count === 0
    && (int)$dupNewRow->delivered_count === 0 && (int)$dupNewRow->bounced_count === 0
    && (int)$dupNewRow->complained_count === 0 && (int)$dupNewRow->unsubscribed_count === 0
    && $dupNewRow->subject_a === 'Dup Subject A' && $dupNewRow->subject_b === 'Dup Subject B'
    && $dupNewRow->from_name === 'Axiora Outreach' && $dupNewRow->from_email === 'grow@axioraglobalsolutions.in'
    && (int)$dupNewRow->list_id === $slSrcListId && (int)$dupNewRow->template_id === 1
    && (int)$dupNewRow->send_interval_seconds === 60
    && (int)$dupNewRow->use_domain_rotation === 1
    && (int)$dupNewRow->track_opens === 1 && (int)$dupNewRow->track_clicks === 0
    && $dupNewRow->campaign_category === EmailRouterService::CATEGORY_MARKETING_OPTIN
    && $dupNewRecips === 0 && $dupNewQueue === 0
    && $dupSrcAfter->status === 'completed' && (int)$dupSrcAfter->sent_count === 24
    && count($auditDup['rows']) === 1
    && (int)$auditDup['rows'][0]['entity_id'] === $dupNewId,
    'Duplicate creates Draft copy with Copy suffix, preserves config & isolation, zeroes stats/schedules/recipients, leaves original intact, and logs audit entry'
);

// Duplicate Cold Outreach (active sending) and Cancelled campaigns + confirm admin can edit the duplicated draft
$coldActiveId = $bModel->saveCampaign([
    'name' => 'Cold Active Broadcast',
    'from_name' => 'Axiora Cold',
    'from_email' => 'outreach@cold.axiora.test',
    'list_id' => $slColdListId,
    'subject_a' => 'Cold Subject',
    'html_content' => '<p>Quick question {{first_name}}.</p>',
    'communication_intent' => 'personal_style',
    'campaign_category' => EmailRouterService::CATEGORY_COLD_OUTREACH,
    'send_interval_seconds' => 150,
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'sending', sent_count = 5 WHERE campaign_id = {$coldActiveId}");

$coldDupRes = CampaignAnalyticsV3Service::duplicateSelectedCampaign($coldActiveId, null, 1, $db);
$coldDupRow = !empty($coldDupRes['new_campaign_id']) ? $bModel->getById((int)$coldDupRes['new_campaign_id']) : null;
$coldSrcAfter = $bModel->getById($coldActiveId);
$cancelDupRes = CampaignAnalyticsV3Service::duplicateSelectedCampaign($cancelTargetId, 'Cancelled Twin Copy', 1, $db);
$cancelDupRow = !empty($cancelDupRes['new_campaign_id']) ? $bModel->getById((int)$cancelDupRes['new_campaign_id']) : null;
$badDupRes = CampaignAnalyticsV3Service::duplicateSelectedCampaign(999999, null, 1, $db);

// Verify admin can edit the duplicated draft before launching
$bModel->saveCampaign([
    'campaign_id' => $dupNewId,
    'name'        => 'Dup Source Broadcast Edited',
    'subject_a'   => 'Edited Subject Line Ready',
    'from_name'   => 'Axiora Outreach',
    'from_email'  => 'grow@axioraglobalsolutions.in',
    'list_id'     => $slSrcListId,
    'html_content'=> '<p>Updated draft content <a href="{{unsubscribe_url}}">Unsubscribe</a> Axiora Global Solutions, Hyderabad, India</p>',
], 1);
$editedDupRow = $bModel->getById($dupNewId);

assertOpt(
    $coldDupRes['success'] === true
    && $coldDupRow !== null && $coldDupRow->status === 'draft'
    && $coldDupRow->campaign_category === EmailRouterService::CATEGORY_COLD_OUTREACH
    && $coldSrcAfter->status === 'sending' && (int)$coldSrcAfter->sent_count === 5,
    'Duplicate supports Active Cold Outreach campaign, preserves cold_outreach isolation, and leaves source Sending intact'
);
assertOpt(
    $cancelDupRes['success'] === true && $cancelDupRow !== null && $cancelDupRow->status === 'draft' && $cancelDupRow->name === 'Cancelled Twin Copy'
    && $badDupRes['success'] === false,
    'Duplicate supports Cancelled campaign with custom Copy name and rejects non-existent campaign cleanly'
);
assertOpt(
    $editedDupRow->name === 'Dup Source Broadcast Edited' && $editedDupRow->subject_a === 'Edited Subject Line Ready' && $editedDupRow->status === 'draft',
    'Admins can edit the duplicated Draft campaign before launching'
);

echo "[31/31] Testing Phase 3 Item 7: Campaign Alerts (All 8 Conditions, Severities, Dedup, Admin Notifications, Resolution, RBAC)...\n";
require_once APPROOT . '/core/Policy.php';
require_once APPROOT . '/services/CampaignAlertService.php';
require __DIR__ . '/../migrations/0097_campaign_alerts_and_settings.php';

// Seed SQLite `notifications` table (mirrors 0013 schema) to test Admin Dashboard integration cleanly
$db->exec("
    CREATE TABLE IF NOT EXISTS notifications (
        notification_id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        title TEXT NOT NULL,
        message TEXT NOT NULL,
        type TEXT DEFAULT 'system',
        action_url TEXT,
        severity TEXT DEFAULT 'info',
        category TEXT,
        dedupe_key TEXT UNIQUE,
        is_read INTEGER DEFAULT 0,
        read_at DATETIME,
        push_status TEXT DEFAULT 'pending',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )
");

// Enable V3 flag for alert tests & confirm invalid threshold settings rejected cleanly
$db->exec("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('analytics_v3_actions_enabled', '1')");
$badSettings = CampaignAlertService::saveSettings(['bounce_warning_pct' => 5.0, 'bounce_critical_pct' => 2.0], 1, $db);
$goodSettings = CampaignAlertService::saveSettings([
    'bounce_warning_pct' => 1.5,
    'bounce_critical_pct' => 2.0,
    'complaint_warning_pct' => 0.08,
    'complaint_critical_pct' => 0.10,
    'delivery_failure_warning_pct' => 5.0,
    'delivery_failure_critical_pct' => 10.0,
    'ses_quota_warning_pct' => 80.0,
    'ses_quota_critical_pct' => 95.0,
    'min_sample_size' => 20,
    'notify_in_app' => 1,
    'notify_email_recipients' => 'alerts@axioraglobalsolutions.com',
], 1, $db);
assertOpt($badSettings['success'] === false && $goodSettings['success'] === true, 'Alert settings reject inverted thresholds and save valid configuration with audit log');

// Seed representative campaigns covering every Item 7 alert scenario:
// A) High bounce (critical 5%) + high complaint (critical 0.5%) + delivery failure (critical 15%) + sending campaign queued stall (>30m)
$aCritId = $bModel->saveCampaign([
    'name' => 'Alert Bounce Complaint Delivery Fail Camp',
    'from_name' => 'Axiora',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $slSrcListId,
    'subject_a' => 'Alert Test A',
    'html_content' => '<p>Body</p>',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'sending', sent_count = 200, delivered_count = 190, bounced_count = 10, complained_count = 1, open_count = 80 WHERE campaign_id = {$aCritId}");
for ($fi = 1; $fi <= 28; $fi++) {
    $db->prepare("INSERT INTO campaign_recipients (campaign_id, contact_id, email, status, unsubscribe_token) VALUES (:cid, :ctid, :em, 'failed', :tok)")
       ->execute([':cid' => $aCritId, ':ctid' => 910000 + $fi, ':em' => "fail{$fi}@example.test", ':tok' => 'tok_a7_' . $fi]);
}
for ($pi = 1; $pi <= 6; $pi++) {
    $db->prepare("INSERT INTO campaign_email_queue (campaign_id, recipient_id, status, scheduled_at) VALUES (:cid, :rid, 'pending', datetime('now', '-45 minutes'))")
       ->execute([':cid' => $aCritId, ':rid' => 920000 + $pi]);
}

// B) Campaign sending failure (status = 'failed', 0 sent, failed queue items)
$aFailId = $bModel->saveCampaign([
    'name' => 'Alert Sending Failure Camp',
    'from_name' => 'Axiora',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $slSrcListId,
    'subject_a' => 'Alert Test B',
    'html_content' => '<p>Body</p>',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'failed', sent_count = 0, paused_reason = 'SES credentials rejected' WHERE campaign_id = {$aFailId}");

// C) Safeguard paused campaign (warning) + Manual paused campaign (informational) + Cancelled campaign (informational)
$aSafePauseId = $bModel->saveCampaign([
    'name' => 'Alert Safeguard Paused Camp',
    'from_name' => 'Axiora',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $slSrcListId,
    'subject_a' => 'Alert Test C1',
    'html_content' => '<p>Body</p>',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'paused', paused_reason = 'Deliverability safeguard threshold breach' WHERE campaign_id = {$aSafePauseId}");

$aCancelId = $bModel->saveCampaign([
    'name' => 'Alert Cancelled Camp',
    'from_name' => 'Axiora',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $slSrcListId,
    'subject_a' => 'Alert Test C2',
    'html_content' => '<p>Body</p>',
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'cancelled' WHERE campaign_id = {$aCancelId}");

// D) Unusual performance: Completed campaign with 0% open rate on 40 delivered emails + daily_send_limit reached warning
$aPerfId = $bModel->saveCampaign([
    'name' => 'Alert Unusual Low Open Camp',
    'from_name' => 'Axiora',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $slSrcListId,
    'subject_a' => 'Alert Test D',
    'html_content' => '<p>Body</p>',
    'daily_send_limit' => 50,
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'completed', sent_count = 40, delivered_count = 40, open_count = 0 WHERE campaign_id = {$aPerfId}");

$aQuotaLimitId = $bModel->saveCampaign([
    'name' => 'Alert Daily Limit Near Camp',
    'from_name' => 'Axiora',
    'from_email' => 'grow@axioraglobalsolutions.in',
    'list_id' => $slSrcListId,
    'subject_a' => 'Alert Test E',
    'html_content' => '<p>Body</p>',
    'daily_send_limit' => 50,
], 1);
$db->exec("UPDATE campaigns_broadcast SET status = 'sending', sent_count = 45 WHERE campaign_id = {$aQuotaLimitId}");

TestInfraMockAdapter::reset();
$sesQuotaWarn = ['sent_last_24_hours' => 42500, 'max_24_hour_send' => 50000, 'quota_available' => true];
$eval1 = CampaignAlertService::evaluateAllAlerts(null, $sesQuotaWarn, $db);
$eval2 = CampaignAlertService::evaluateAllAlerts(null, $sesQuotaWarn, $db); // Duplicate incident check!

$allAlerts = CampaignAlertService::getAlerts([], 1, 100, $db);
$typesSeen = array_unique(array_column($allAlerts['rows'], 'alert_type'));
$sevsSeen = array_unique(array_column($allAlerts['rows'], 'severity'));
$notifCount = (int)$db->query("SELECT COUNT(*) FROM notifications WHERE type = 'campaign_alert'")->fetchColumn();
$campSafePauseAfter = $bModel->getById($aSafePauseId);
$campCritAfter = $bModel->getById($aCritId);

assertOpt(
    $eval1['success'] === true && (int)$eval1['created'] >= 9
    && (int)$eval2['created'] === 0 && (int)$eval2['deduped'] >= 9
    && count(TestInfraMockAdapter::getDispatchedMessages()) === 0
    && in_array('sending_failure', $typesSeen, true)
    && in_array('delivery_failure', $typesSeen, true)
    && in_array('high_bounce_rate', $typesSeen, true)
    && in_array('high_complaint_rate', $typesSeen, true)
    && in_array('campaign_paused', $typesSeen, true)
    && in_array('campaign_cancelled', $typesSeen, true)
    && in_array('ses_quota_warning', $typesSeen, true)
    && in_array('unusual_performance', $typesSeen, true)
    && in_array('critical', $sevsSeen, true)
    && in_array('warning', $sevsSeen, true)
    && in_array('informational', $sevsSeen, true)
    && $notifCount === (int)$eval1['created']
    && $campSafePauseAfter->status === 'paused'
    && $campCritAfter->status === 'sending',
    'All 8 alert conditions, 3 severities, duplicate suppression, Admin notifications, zero marketing dispatches, and zero campaign mutations pass'
);

// Campaign-specific history & read/resolve lifecycle
$campCritAlerts = CampaignAlertService::getAlerts(['campaign_id' => $aCritId], 1, 20, $db);
$firstAlertId = (int)($campCritAlerts['rows'][0]['alert_id'] ?? 0);
$readRes = CampaignAlertService::markAlertRead($firstAlertId, 1, $db);
$afterReadRow = $db->query("SELECT status, read_at FROM campaign_alerts WHERE alert_id = {$firstAlertId}")->fetch(PDO::FETCH_OBJ);
$resolveRes = CampaignAlertService::resolveAlert($firstAlertId, 1, 'Cleaned recipient list', $db);
$afterResolveRow = $db->query("SELECT status, resolved_at, resolution_note, recommended_action FROM campaign_alerts WHERE alert_id = {$firstAlertId}")->fetch(PDO::FETCH_OBJ);
$markAllRes = CampaignAlertService::markAllAlertsRead($aCritId, 1, $db);
$unreadRemainingForCrit = (int)$db->query("SELECT COUNT(*) FROM campaign_alerts WHERE campaign_id = {$aCritId} AND status = 'unread'")->fetchColumn();
$countsSummary = CampaignAlertService::getAlertSummaryCounts(null, $db);

// Permission check: employee lacks email_campaigns view/edit, admin possesses both
$_SESSION['user_id'] = 999;
$_SESSION['user_role'] = 'employee';
$empAllowed = Policy::can('email_campaigns', 'view') || Policy::can('email_campaigns', 'edit');
$_SESSION['user_id'] = 1;
$_SESSION['user_role'] = 'admin';
$adminAllowed = Policy::can('email_campaigns', 'view') && Policy::can('email_campaigns', 'edit');
unset($_SESSION['user_id'], $_SESSION['user_role']);

assertOpt(
    !empty($readRes['success']) && $afterReadRow->status === 'read' && !empty($afterReadRow->read_at)
    && !empty($resolveRes['success']) && $afterResolveRow->status === 'resolved' && !empty($afterResolveRow->resolved_at)
    && $afterResolveRow->resolution_note === 'Cleaned recipient list'
    && !empty($afterResolveRow->recommended_action)
    && !empty($markAllRes['success']) && $unreadRemainingForCrit === 0
    && (int)$countsSummary['resolved'] >= 1
    && $empAllowed === false && $adminAllowed === true,
    'Alert mark-read, resolve with note, mark-all-read, recommended actions, and RBAC permission boundaries pass cleanly'
);

echo "[32/32] Testing Phase 3 Item 8: Scheduled Reports & Secure Shareable Links (Schedules, PDF/CSV, PII Scrub, Hashing, Expiration, Revocation, Rate Limit)...\n";
require_once APPROOT . '/services/CampaignReportService.php';
require __DIR__ . '/../migrations/0098_scheduled_reports_and_shares.php';

// Ensure rate_limits exists on SQLite fixture to verify live IP rate-limiting
$db->exec("
    CREATE TABLE IF NOT EXISTS rate_limits (
        bucket_key TEXT PRIMARY KEY,
        hit_count INTEGER NOT NULL DEFAULT 0,
        window_start DATETIME,
        expires_at DATETIME
    )
");

$db->exec("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('analytics_v3_actions_enabled', '1')");

// 1. Create schedules (daily + weekly custom dates + monthly deferred + invalid guards)
$badFreq = CampaignReportService::createSchedule(['name' => 'Bad', 'frequency' => 'hourly'], 1, $db);
$badDate = CampaignReportService::createSchedule(['name' => 'BadD', 'frequency' => 'daily', 'date_range_mode' => 'custom', 'custom_from_date' => '2026-12-10', 'custom_to_date' => '2026-12-01'], 1, $db);
$schedDaily = CampaignReportService::createSchedule([
    'name' => 'Daily Executive Pulse',
    'frequency' => 'daily',
    'date_range_mode' => 'last_30_days',
    'campaign_ids' => [$aCritId, $aPerfId],
    'format' => 'both',
    'start_immediately' => 1,
], 1, $db);
$schedMonthly = CampaignReportService::createSchedule([
    'name' => 'Monthly Comparison Custom',
    'frequency' => 'monthly',
    'date_range_mode' => 'custom',
    'custom_from_date' => gmdate('Y-m-d', time() - 604800),
    'custom_to_date' => gmdate('Y-m-d', time() + 86400),
    'campaign_ids' => [$aCritId, $aPerfId],
    'format' => 'pdf',
    'start_immediately' => 1,
], 1, $db);
$schedDeferred = CampaignReportService::createSchedule([
    'name' => 'Future Weekly Report',
    'frequency' => 'weekly',
    'date_range_mode' => 'last_7_days',
    'format' => 'csv',
    'start_immediately' => 0,
], 1, $db);

assertOpt(
    $badFreq['success'] === false && $badDate['success'] === false
    && $schedDaily['success'] === true && $schedMonthly['success'] === true && $schedDeferred['success'] === true,
    'Report schedule validation blocks invalid frequencies/date ranges and persists daily/weekly/monthly schedules'
);

// 2. Execute due schedules, test duplicate-period prevention, CSV/PDF output, comparison metrics & strict zero-PII
TestInfraMockAdapter::reset();
$runUtc1 = gmdate('Y-m-d H:i:s', time() + 5);
$cronRun1 = CampaignReportService::runDueScheduledReports($runUtc1, $db);

// Force next_run_at back into the past on daily schedule to verify unique period_key blocks duplicate execution in same day
$db->exec("UPDATE campaign_report_schedules SET next_run_at = " . $db->quote(gmdate('Y-m-d H:i:s', time() - 10)) . " WHERE schedule_id = " . (int)$schedDaily['schedule_id']);
$cronRunDup = CampaignReportService::runDueScheduledReports(gmdate('Y-m-d H:i:s', time() + 15), $db);

$firstRunId = (int)($cronRun1['run_ids'][0] ?? 0);
$runDetail = CampaignReportService::getReportRunById($firstRunId, $db);
$pdfBytes = $runDetail ? CampaignReportService::buildPdfBinary($runDetail['summary']) : '';
$csvBytes = (string)($runDetail['artifact_csv'] ?? '');
$sumJsonStr = (string)($runDetail['summary_json'] ?? '');
$firstCampSummary = $runDetail['summary']['campaigns'][0] ?? [];

assertOpt(
    $cronRun1['success'] === true && (int)$cronRun1['executed'] === 2
    && $cronRunDup['success'] === true && (int)$cronRunDup['executed'] === 0 && (int)$cronRunDup['skipped_duplicate'] === 1
    && count(TestInfraMockAdapter::getDispatchedMessages()) === 0
    && $runDetail !== null && $runDetail['status'] === 'completed'
    && isset($firstCampSummary['total_recipients'], $firstCampSummary['sent'], $firstCampSummary['delivered'], $firstCampSummary['bounced'], $firstCampSummary['complaints'], $firstCampSummary['unsubscribed'], $firstCampSummary['open_rate'], $firstCampSummary['click_rate'], $firstCampSummary['failed'], $firstCampSummary['delta_open_rate'], $firstCampSummary['performance_band'])
    && str_starts_with($pdfBytes, '%PDF-1.4') && str_contains($pdfBytes, '%%EOF')
    && str_contains($csvBytes, 'Open Rate %') && str_contains($csvBytes, 'Performance Band')
    && stripos($sumJsonStr, '@example.test') === false
    && stripos($csvBytes, '@example.test') === false
    && stripos($pdfBytes, '@example.test') === false,
    'Scheduled execution runs due reports once per cycle, builds valid PDF/CSV & comparisons with all 9 metrics, zero marketing emails, and zero recipient PII'
);

// 3. Shareable link: CSPRNG token, SHA-256 hash-only storage, access logging, expiration, revocation, non-enumerable errors, rate limit
$shareRes = CampaignReportService::createShareLink($firstRunId, 24, 'Board Share Link', 1, $db);
$rawShareToken = (string)($shareRes['raw_token'] ?? '');
$shareId = (int)($shareRes['share_id'] ?? 0);
$storedShareRow = $shareId > 0
    ? $db->query("SELECT share_id, token_hash, token_prefix, expires_at, revoked_at, access_count FROM campaign_report_shares WHERE share_id = {$shareId}")->fetch(PDO::FETCH_OBJ)
    : null;

$validResolve = CampaignReportService::resolveShareToken($rawShareToken, 'viewed', '198.51.100.10', 'PHPUnitClient', null, $db, 30, 60);
$expiredResolve = CampaignReportService::resolveShareToken($rawShareToken, 'viewed', '198.51.100.11', 'PHPUnitClient', gmdate('Y-m-d H:i:s', time() + (25 * 3600)), $db, 30, 60);
$badTokenResolve = CampaignReportService::resolveShareToken('not-a-valid-token-at-all', 'viewed', '198.51.100.12', 'Scanner', null, $db, 30, 60);
$unknownHexResolve = CampaignReportService::resolveShareToken(str_repeat('a', 64), 'viewed', '198.51.100.13', 'Scanner', null, $db, 30, 60);

$revokeRes = CampaignReportService::revokeShareLink($shareId, 1, $db);
$revokedResolve = CampaignReportService::resolveShareToken($rawShareToken, 'viewed', '198.51.100.14', 'PHPUnitClient', null, $db, 30, 60);

// Rate-limit test: 3 allowed, 4th from same IP blocked with HTTP 429
$rlIp = '203.0.113.77';
CampaignReportService::resolveShareToken($rawShareToken, 'viewed', $rlIp, 'RL', null, $db, 3, 60);
CampaignReportService::resolveShareToken($rawShareToken, 'viewed', $rlIp, 'RL', null, $db, 3, 60);
CampaignReportService::resolveShareToken($rawShareToken, 'viewed', $rlIp, 'RL', null, $db, 3, 60);
$rateLimitedRes = CampaignReportService::resolveShareToken($rawShareToken, 'viewed', $rlIp, 'RL', null, $db, 3, 60);

$shareAfterRow = $db->query("SELECT access_count, last_accessed_at, revoked_at FROM campaign_report_shares WHERE share_id = {$shareId}")->fetch(PDO::FETCH_OBJ);
$shareLogSuccess = (int)$db->query("SELECT COUNT(*) FROM campaign_report_share_logs WHERE share_id = {$shareId} AND outcome = 'viewed'")->fetchColumn();
$shareAuditCnt = (int)$db->query("SELECT COUNT(*) FROM campaign_audit_log WHERE action IN ('report_share_created', 'report_share_accessed', 'report_share_revoked')")->fetchColumn();

assertOpt(
    $shareRes['success'] === true
    && preg_match('/^[a-f0-9]{64}$/', $rawShareToken) === 1
    && $storedShareRow !== null
    && $storedShareRow->token_hash === hash('sha256', $rawShareToken)
    && $storedShareRow->token_hash !== $rawShareToken
    && $validResolve['success'] === true && (int)$validResolve['http_status'] === 200
    && stripos(json_encode($validResolve['summary']), '@example.test') === false
    && $expiredResolve['success'] === false && (int)$expiredResolve['http_status'] === 404
    && $badTokenResolve['success'] === false && $badTokenResolve['error'] === $expiredResolve['error']
    && $unknownHexResolve['success'] === false && $unknownHexResolve['error'] === $expiredResolve['error']
    && $revokeRes['success'] === true
    && $revokedResolve['success'] === false && $revokedResolve['error'] === $expiredResolve['error']
    && (int)$rateLimitedRes['http_status'] === 429
    && (int)$shareAfterRow->access_count === 1 && !empty($shareAfterRow->last_accessed_at) && !empty($shareAfterRow->revoked_at)
    && $shareLogSuccess === 1
    && $shareAuditCnt >= 3,
    'Share links hash tokens (SHA-256), enforce expiration & revocation with non-enumerable 404s, rate-limit 429s, exclude PII, and log access/revocation audits'
);

// Restore V3 flag OFF at end of tests (must remain default OFF)
$db->exec("UPDATE settings SET setting_value = '0' WHERE setting_key = 'analytics_v3_actions_enabled'");

echo "\n====================================================================\n";
echo "SUMMARY: {$passed} PASSED, {$failed} FAILED\n";
echo "====================================================================\n";

exit($failed > 0 ? 1 : 0);
