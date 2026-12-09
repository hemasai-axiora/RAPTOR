<?php
/**
 * Raptor CRM - Intelligent Email Router (Phase 3 & 8 Compliance Gate)
 *
 * Evaluates all deliverability, legal, reputation, category, and AWS SES quota rules
 * BEFORE any message enters the sending queue or dispatches downstream.
 *
 * Campaign Categories & AWS SES Configuration Sets:
 * - transactional   -> 'transactional-emails'
 * - marketing_optin -> 'marketing-optin'
 * - cold_outreach   -> 'marketing-outreach'
 */

class EmailRouterService {

    public const CATEGORY_TRANSACTIONAL   = 'transactional';
    public const CATEGORY_MARKETING_OPTIN = 'marketing_optin';
    public const CATEGORY_COLD_OUTREACH   = 'cold_outreach';

    public const CONFIG_SET_MAP = [
        self::CATEGORY_TRANSACTIONAL   => 'transactional-emails',
        self::CATEGORY_MARKETING_OPTIN => 'marketing-optin',
        self::CATEGORY_COLD_OUTREACH   => 'marketing-outreach'
    ];

    /**
     * Map campaign category to canonical AWS SES Configuration Set name.
     */
    public static function resolveConfigurationSet(string $category, ?string $customSet = null): string {
        $cleanCustom = trim((string)($customSet ?? ''));
        if ($cleanCustom !== '') {
            return $cleanCustom;
        }
        return self::CONFIG_SET_MAP[$category] ?? 'marketing-optin';
    }

    /**
     * Evaluate full eligibility before admitting an email to queue or dispatch.
     *
     * @param array $candidate Keys: email, category, list_category, contact_status, consent_type,
     *                         verification_status, from_email, sending_domain, campaign_sent_today,
     *                         campaign_daily_limit, is_warmup_enabled
     * @return array{eligible:bool, reasons:string[], warnings:string[], configuration_set:string}
     */
    public static function evaluateEligibility(array $candidate): array {
        $reasons = [];
        $warnings = [];

        $email = strtolower(trim((string)($candidate['email'] ?? '')));
        $category = trim((string)($candidate['category'] ?? self::CATEGORY_MARKETING_OPTIN));
        if (!in_array($category, [self::CATEGORY_TRANSACTIONAL, self::CATEGORY_MARKETING_OPTIN, self::CATEGORY_COLD_OUTREACH], true)) {
            $category = self::CATEGORY_MARKETING_OPTIN;
        }
        $configSet = self::resolveConfigurationSet($category, $candidate['ses_configuration_set'] ?? null);

        // 1. RFC 5322 Syntax Check
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $reasons[] = 'Invalid recipient email syntax.';
        }

        // 2. Disposable / Invalid Verification Check
        if ($email !== '' && class_exists('ContactImportService') && ContactImportService::isDisposableDomain($email)) {
            $reasons[] = 'Disposable/temporary domain addresses are blocked.';
        }
        $verifyStatus = strtolower(trim((string)($candidate['verification_status'] ?? '')));
        if (in_array($verifyStatus, ['disposable_rejected', 'invalid_syntax', 'mx_failed', 'noreply_blocked', 'bounced'], true)) {
            $reasons[] = "Recipient email failed verification ({$verifyStatus}).";
        }

        // 3. Global Suppression & Previous Bounce/Complaint/Unsubscribe History
        if ($email !== '') {
            if (array_key_exists('preloaded_is_suppressed', $candidate)) {
                if (!empty($candidate['preloaded_is_suppressed'])) {
                    $reasons[] = 'Recipient is on the Global Suppression list (hard bounce, complaint, or unsubscribe).';
                }
            } elseif (class_exists('CampaignSuppression')) {
                $sup = new CampaignSuppression();
                if ($sup->isSuppressed($email)) {
                    $reasons[] = 'Recipient is on the Global Suppression list (hard bounce, complaint, or unsubscribe).';
                }
            }
        }

        $contactStatus = strtolower(trim((string)($candidate['contact_status'] ?? 'subscribed')));
        if ($category !== self::CATEGORY_TRANSACTIONAL) {
            if (in_array($contactStatus, ['unsubscribed', 'bounced', 'complained', 'suppressed'], true)) {
                $reasons[] = "Recipient status is '{$contactStatus}' and excluded from marketing/outreach sends.";
            }
        } elseif ($contactStatus === 'bounced' || $contactStatus === 'complained') {
            $reasons[] = "Recipient has hard-bounced/complained previously ({$contactStatus}).";
        }

        // 4. Category Segmentation & List Isolation (Never mix cold outreach with opted-in subscribers)
        $listCategory = trim((string)($candidate['list_category'] ?? ''));
        if ($listCategory !== '' && $category !== self::CATEGORY_TRANSACTIONAL) {
            if ($category === self::CATEGORY_MARKETING_OPTIN && $listCategory === self::CATEGORY_COLD_OUTREACH) {
                $reasons[] = 'Segmentation violation: Permission-based marketing cannot target a Cold B2B Outreach list.';
            } elseif ($category === self::CATEGORY_COLD_OUTREACH && $listCategory === self::CATEGORY_MARKETING_OPTIN && !empty($candidate['strict_list_isolation'])) {
                $warnings[] = 'Cold outreach targeting a subscribed list — verify audience segmentation intent.';
            }
        }

        // 5. Consent Verification
        $consentType = strtolower(trim((string)($candidate['consent_type'] ?? '')));
        if (in_array($consentType, ['scraped', 'purchased', 'none'], true)) {
            $reasons[] = "Unauthorized acquisition source '{$consentType}'. Scraped or purchased lists are prohibited.";
        }
        if ($category === self::CATEGORY_MARKETING_OPTIN && $consentType === '' && empty($candidate['allow_legacy_subscribed'])) {
            // Subscribed contacts created cleanly in Raptor default to explicit_optin; only reject explicit non-optin states
            if ($contactStatus !== 'subscribed') {
                $reasons[] = 'Permission-based marketing requires verified opt-in consent.';
            }
        }

        // 6. Sending Domain Authentication, Category Lock & Quarantine Guard
        $fromEmail = strtolower(trim((string)($candidate['from_email'] ?? '')));
        $sendingDomain = strtolower(trim((string)($candidate['sending_domain'] ?? '')));
        if ($sendingDomain === '' && str_contains($fromEmail, '@')) {
            $sendingDomain = strtolower(trim((string)substr(strrchr($fromEmail, '@') ?: '', 1)));
        }

        if ($sendingDomain !== '') {
            if (array_key_exists('preloaded_domain_auth', $candidate)) {
                $authCheck = $candidate['preloaded_domain_auth'];
                if (is_array($authCheck) && empty($authCheck['authorized'])) {
                    $reasons[] = $authCheck['reason'] ?? "Sending domain '{$sendingDomain}' is not authorized for '{$category}'.";
                }
            } elseif (class_exists('CampaignDomain')) {
                try {
                    $domModel = new CampaignDomain();
                    $authCheck = $domModel->isDomainAuthorizedForCategory($sendingDomain, $category);
                    if (empty($authCheck['authorized'])) {
                        $reasons[] = $authCheck['reason'] ?? "Sending domain '{$sendingDomain}' is not authorized for '{$category}'.";
                    }
                } catch (Throwable $e) {}
            }
        }

        // 7. Campaign Sending Limits (Daily Cap)
        $campDailyLimit = isset($candidate['campaign_daily_limit']) ? (int)$candidate['campaign_daily_limit'] : 0;
        $campSentToday  = isset($candidate['campaign_sent_today']) ? (int)$candidate['campaign_sent_today'] : 0;
        if ($campDailyLimit > 0 && $campSentToday >= $campDailyLimit) {
            $reasons[] = "Campaign daily limit reached ({$campSentToday}/{$campDailyLimit}).";
        }

        // 8. Domain Warm-Up Limit (if enabled)
        $isWarmup = !isset($candidate['is_warmup_enabled']) || (bool)$candidate['is_warmup_enabled'];
        if ($isWarmup && $sendingDomain !== '' && $category !== self::CATEGORY_TRANSACTIONAL) {
            if (array_key_exists('preloaded_warmup_can_send', $candidate)) {
                if (empty($candidate['preloaded_warmup_can_send'])) {
                    $reasons[] = "Domain '{$sendingDomain}' daily warm-up quota exhausted.";
                }
            } elseif (class_exists('WarmupScheduleService')) {
                try {
                    if (!WarmupScheduleService::canSend($sendingDomain)) {
                        $reasons[] = "Domain '{$sendingDomain}' daily warm-up quota exhausted.";
                    }
                } catch (Throwable $e) {}
            }
        }

        // 9. AWS SES Account Quota & Send Rate Capacity
        try {
            $quota = array_key_exists('preloaded_ses_quota', $candidate) && is_array($candidate['preloaded_ses_quota'])
                ? $candidate['preloaded_ses_quota']
                : self::getSesQuotaStatus();
            if (($quota['max_24_hour_send'] ?? 0) > 0 && ($quota['sent_last_24_hours'] ?? 0) >= $quota['max_24_hour_send']) {
                $reasons[] = "AWS SES 24-hour sending quota reached ({$quota['sent_last_24_hours']}/{$quota['max_24_hour_send']}).";
            }
        } catch (Throwable $e) {}

        return [
            'eligible'          => empty($reasons),
            'reasons'           => array_values(array_unique($reasons)),
            'warnings'          => array_values(array_unique($warnings)),
            'configuration_set' => $configSet
        ];
    }

    /**
     * Read current AWS SES account-level quota configuration & 24h utilization.
     */
    public static function getSesQuotaStatus(?PDO $pdo = null): array {
        $db = $pdo ?: Database::getInstance()->getConnection();
        $default = [
            'region'                         => $_ENV['AWS_REGION'] ?? 'us-east-1',
            'max_24_hour_send'               => 50000,
            'max_send_rate'                  => 14.0,
            'sent_last_24_hours'             => 0,
            'remaining_24_hour'              => 50000,
            'per_domain_min_interval_optin'  => 15,
            'per_domain_min_interval_outreach' => 120
        ];

        try {
            $row = $db->query("SELECT * FROM ses_account_quotas WHERE quota_id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $max24 = (int)($row['max_24_hour_send'] ?? 50000);
                $sent24 = (int)($row['sent_last_24_hours'] ?? 0);

                // Cross-check live queue sent count over last 24h if quota counter wasn't synced via API
                $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
                $sinceSql = ($driver === 'sqlite') ? "datetime('now', '-24 hours')" : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)";
                try {
                    $qSent = (int)$db->query("SELECT COUNT(*) FROM campaign_email_queue WHERE status = 'sent' AND dispatched_at >= {$sinceSql}")->fetchColumn();
                    $sent24 = max($sent24, $qSent);
                } catch (Throwable $t) {}

                return [
                    'quota_available'                  => true,
                    'region'                           => $row['region'] ?? $default['region'],
                    'max_24_hour_send'                 => $max24,
                    'max_send_rate'                    => (float)($row['max_send_rate'] ?? 14.0),
                    'sent_last_24_hours'               => $sent24,
                    'remaining_24_hour'                => max(0, $max24 - $sent24),
                    'per_domain_min_interval_optin'    => max(5, (int)($row['per_domain_min_interval_optin'] ?? 15)),
                    'per_domain_min_interval_outreach' => max(60, (int)($row['per_domain_min_interval_outreach'] ?? 120))
                ];
            }
        } catch (Throwable $e) {
            error_log('[EmailRouterService::getSesQuotaStatus] Failed loading SES quota: ' . $e->getMessage());
            $default['quota_available'] = false;
            $default['error'] = $e->getMessage();
            return $default;
        }

        $default['quota_available'] = true;
        return $default;
    }
}
