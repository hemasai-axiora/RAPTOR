<?php
/**
 * Raptor CRM - Pre-Campaign Audience Email Verification & Bounce Prevention Service
 *
 * Evaluates a target campaign list or dynamic segment BEFORE campaign launch to catch
 * high-bounce risks without sending any email:
 * 1. Already bounced / globally suppressed / unsubscribed / complained recipients
 * 2. RFC 5322 email syntax failures
 * 3. Disposable / temporary email domains
 * 4. Common recipient domain typos (e.g., gamil.com -> gmail.com, .con -> .com)
 * 5. Live DNS Mail Server (MX / A / RFC 7505 Null-MX) verification (domain-deduplicated)
 * 6. No-reply / trap addresses (noreply@, mailer-daemon@, postmaster@) & role accounts
 */

class AudienceVerificationService {

    public const TYPO_DOMAIN_MAP = [
        'gamil.com'     => 'gmail.com',
        'gmial.com'     => 'gmail.com',
        'gmaill.com'    => 'gmail.com',
        'gnail.com'     => 'gmail.com',
        'gmil.com'      => 'gmail.com',
        'gmail.co'      => 'gmail.com',
        'gmail.con'     => 'gmail.com',
        'yaho.com'      => 'yahoo.com',
        'yahooo.com'    => 'yahoo.com',
        'yhoo.com'      => 'yahoo.com',
        'yahoo.co'      => 'yahoo.com',
        'yahoo.con'     => 'yahoo.com',
        'hotmal.com'    => 'hotmail.com',
        'hotnail.com'   => 'hotmail.com',
        'hotmai.com'    => 'hotmail.com',
        'hotmail.con'   => 'hotmail.com',
        'outlok.com'    => 'outlook.com',
        'outllok.com'   => 'outlook.com',
        'outlook.con'   => 'outlook.com',
        'rediffmal.com' => 'rediffmail.com',
        'redifmail.com' => 'rediffmail.com',
        'iclod.com'     => 'icloud.com',
        'icloud.co'     => 'icloud.com',
        'protonmal.com' => 'protonmail.com',
    ];

    public const NOREPLY_PREFIXES = [
        'noreply', 'no-reply', 'no_reply', 'donotreply', 'do-not-reply',
        'mailer-daemon', 'postmaster', 'bounces', 'bounce-handler',
    ];

    public const EXCLUDED_VERIFICATION_STATUSES = [
        'disposable_rejected',
        'invalid_syntax',
        'mx_failed',
        'noreply_blocked',
        'bounced',
    ];

    public static function suggestTypoDomain(string $domain): ?string {
        $dom = strtolower(trim($domain));
        if ($dom === '') {
            return null;
        }
        if (isset(self::TYPO_DOMAIN_MAP[$dom])) {
            return self::TYPO_DOMAIN_MAP[$dom];
        }
        if (str_ends_with($dom, '.con')) {
            return substr($dom, 0, -4) . '.com';
        }
        return null;
    }

    public static function isNoReplyAddress(string $email): bool {
        $parts = explode('@', strtolower(trim($email)));
        if (count($parts) !== 2) {
            return false;
        }
        return in_array($parts[0], self::NOREPLY_PREFIXES, true);
    }

    /**
     * Verify whether a domain accepts mail via DNS MX (rejecting RFC 7505 Null-MX ".").
     */
    public static function checkDomainAcceptsMail(string $domain): bool {
        $dom = strtolower(trim($domain));
        if ($dom === '' || strpos($dom, '.') === false) {
            return false;
        }

        if (function_exists('dns_get_record')) {
            $mxRecords = @dns_get_record($dom, DNS_MX);
            if (is_array($mxRecords) && !empty($mxRecords)) {
                foreach ($mxRecords as $rec) {
                    $target = trim((string)($rec['target'] ?? ''));
                    if ($target !== '' && $target !== '.') {
                        return true;
                    }
                }
                // Explicit Null MX (0 .) means domain refuses all email
                return false;
            }
        }

        if (class_exists('ContactImportService')) {
            return ContactImportService::hasValidMx($dom);
        }
        return true;
    }

    /**
     * Inspect a target list/segment or campaign audience before launch.
     *
     * @param array{
     *     mx_checker?: callable(string):bool,
     *     force_recheck?: bool,
     *     max_dns_domains?: int,
     *     persist_status?: bool
     * } $opts
     */
    public static function verifyTargetAudience(PDO $db, int $listId = 0, int $segmentId = 0, array $opts = []): array {
        $forceRecheck = !empty($opts['force_recheck']);
        $maxDnsDomains = isset($opts['max_dns_domains']) ? max(10, (int)$opts['max_dns_domains']) : 300;
        $persistStatus = !array_key_exists('persist_status', $opts) || !empty($opts['persist_status']);
        $mxChecker = (isset($opts['mx_checker']) && is_callable($opts['mx_checker']))
            ? $opts['mx_checker']
            : [self::class, 'checkDomainAcceptsMail'];

        $rows = self::fetchAudienceRows($db, $listId, $segmentId);
        $suppressedSet = class_exists('CampaignSuppression')
            ? CampaignSuppression::getSuppressedEmailSet($db)
            : [];

        $mxCache = [];
        $dnsCheckedCount = 0;
        $dnsSkippedCap = 0;

        $counts = [
            'total_audience'           => count($rows),
            'ready_to_send'            => 0,
            'already_bounced'          => 0,
            'already_suppressed_other' => 0,
            'invalid_syntax'           => 0,
            'mx_failed'                => 0,
            'disposable'               => 0,
            'domain_typo'              => 0,
            'noreply_risk'             => 0,
            'role_accounts'            => 0,
            'unverified_remaining'     => 0,
        ];

        $sampleIssues = [];
        $flaggedUpdates = []; // status => [contact_id, ...]
        $flaggedRiskyIds = [];
        $verifiedIds = [];

        foreach ($rows as $row) {
            $cid = (int)($row['contact_id'] ?? 0);
            $email = strtolower(trim((string)($row['email'] ?? '')));
            $contactStatus = strtolower(trim((string)($row['status'] ?? 'subscribed')));
            $listStatus = strtolower(trim((string)($row['list_status'] ?? 'active')));
            $prevVerif = strtolower(trim((string)($row['verification_status'] ?? '')));

            // 1. Already bounced or suppressed / unsubscribed / complained
            if ($contactStatus === 'bounced' || $prevVerif === 'bounced') {
                $counts['already_bounced']++;
                continue;
            }
            if ($contactStatus !== 'subscribed' || $listStatus !== 'active' || isset($suppressedSet[$email])) {
                $counts['already_suppressed_other']++;
                continue;
            }

            // 2. Syntax check
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $counts['invalid_syntax']++;
                if ($cid > 0) {
                    $flaggedUpdates['invalid_syntax'][] = $cid;
                    $flaggedRiskyIds[$cid] = true;
                }
                self::pushSample($sampleIssues, $email ?: '(empty)', 'Invalid Syntax', 'Email format fails RFC 5322 validation.', '', $cid);
                continue;
            }

            $domain = strtolower(trim((string)substr(strrchr($email, '@') ?: '', 1)));

            // 3. Disposable domain check
            if (class_exists('ContactImportService') && ContactImportService::isDisposableDomain($email)) {
                $counts['disposable']++;
                if ($cid > 0) {
                    $flaggedUpdates['disposable_rejected'][] = $cid;
                    $flaggedRiskyIds[$cid] = true;
                }
                self::pushSample($sampleIssues, $email, 'Disposable Domain', 'Temporary/disposable mailbox domain.', 'Exclude', $cid);
                continue;
            }

            // 4. Common domain typo detection (gamil.com, hotmal.com, .con, etc.)
            $suggestedDomain = self::suggestTypoDomain($domain);
            if ($suggestedDomain !== null) {
                $counts['domain_typo']++;
                $localPart = substr($email, 0, (int)strpos($email, '@'));
                $suggestionEmail = $localPart . '@' . $suggestedDomain;
                if ($cid > 0) {
                    $flaggedUpdates['mx_failed'][] = $cid;
                    $flaggedRiskyIds[$cid] = true;
                }
                self::pushSample($sampleIssues, $email, 'Domain Typo', "Likely typo for '{$suggestedDomain}'.", $suggestionEmail, $cid);
                continue;
            }

            // 5. No-reply / bounce trap prefixes
            if (self::isNoReplyAddress($email)) {
                $counts['noreply_risk']++;
                if ($cid > 0) {
                    $flaggedUpdates['noreply_blocked'][] = $cid;
                    $flaggedRiskyIds[$cid] = true;
                }
                self::pushSample($sampleIssues, $email, 'No-Reply / System Box', 'Automated/no-reply address cannot engage and often bounces.', 'Exclude', $cid);
                continue;
            }

            // 6. Domain DNS MX verification (cached per domain; skips already mx_verified unless forceRecheck)
            $needsDnsCheck = $forceRecheck || $prevVerif === '' || $prevVerif === 'unverified' || $prevVerif === 'syntax_valid';
            if ($prevVerif === 'mx_failed') {
                $counts['mx_failed']++;
                if ($cid > 0) {
                    $flaggedRiskyIds[$cid] = true;
                }
                self::pushSample($sampleIssues, $email, 'No Mail Server (MX Failed)', "Domain '{$domain}' has no active MX record.", 'Exclude', $cid);
                continue;
            }
            if (in_array($prevVerif, ['invalid_syntax', 'disposable_rejected', 'noreply_blocked'], true)) {
                $counts['mx_failed']++;
                if ($cid > 0) {
                    $flaggedRiskyIds[$cid] = true;
                }
                self::pushSample($sampleIssues, $email, 'Flagged Invalid', "Previously flagged as {$prevVerif}.", 'Exclude', $cid);
                continue;
            }

            if ($needsDnsCheck) {
                if (!array_key_exists($domain, $mxCache)) {
                    if ($dnsCheckedCount < $maxDnsDomains) {
                        $mxCache[$domain] = (bool)$mxChecker($domain);
                        $dnsCheckedCount++;
                    } else {
                        $dnsSkippedCap++;
                        $counts['unverified_remaining']++;
                        $counts['ready_to_send']++;
                        continue;
                    }
                }
                if (!$mxCache[$domain]) {
                    $counts['mx_failed']++;
                    if ($cid > 0) {
                        $flaggedUpdates['mx_failed'][] = $cid;
                        $flaggedRiskyIds[$cid] = true;
                    }
                    self::pushSample($sampleIssues, $email, 'No Mail Server (No MX)', "Domain '{$domain}' has no MX/mail server DNS record.", 'Exclude', $cid);
                    continue;
                }
                if ($cid > 0) {
                    $verifiedIds[] = $cid;
                }
            }

            if (class_exists('ContactImportService') && ContactImportService::isRoleAccount($email)) {
                $counts['role_accounts']++;
            }
            $counts['ready_to_send']++;
        }

        if ($persistStatus) {
            self::persistVerificationStatuses($db, $verifiedIds, $flaggedUpdates);
        }

        $flaggedRiskyTotal = $counts['invalid_syntax'] + $counts['mx_failed'] + $counts['disposable'] + $counts['domain_typo'] + $counts['noreply_risk'];
        $excludedTotal = $counts['already_bounced'] + $counts['already_suppressed_other'];

        return [
            'success'               => true,
            'counts'                => $counts,
            'flagged_risky_total'   => $flaggedRiskyTotal,
            'already_excluded_total'=> $excludedTotal,
            'flagged_contact_ids'   => array_keys($flaggedRiskyIds),
            'sample_issues'         => $sampleIssues,
            'dns_domains_checked'   => $dnsCheckedCount,
            'dns_skipped_cap'       => $dnsSkippedCap,
            'smtp_mailbox_note'     => 'Verified live DNS Mail Server (MX), RFC syntax, disposable domains, common typos, no-reply traps, and prior bounce/suppression history. Note: AWS EC2 restricts outbound SMTP port 25, so individual mailbox usernames on valid domains (e.g. Gmail/Microsoft) cannot be probed without a third-party SMTP verification API or an SES send.',
        ];
    }

    /**
     * Suppress/mark risky contact IDs explicitly so they cannot enter campaign queues.
     */
    public static function markContactsExcluded(PDO $db, array $contactIds, string $reasonNote = 'Pre-campaign verification blocked dead/invalid email domain'): int {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $contactIds), fn($id) => $id > 0)));
        if (empty($cleanIds)) {
            return 0;
        }
        $affected = 0;
        foreach (array_chunk($cleanIds, 400) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $sql = "UPDATE campaign_contacts SET verification_status = CASE WHEN verification_status IN ('invalid_syntax','disposable_rejected','noreply_blocked') THEN verification_status ELSE 'mx_failed' END WHERE contact_id IN ({$placeholders})";
            $stmt = $db->prepare($sql);
            $stmt->execute($chunk);
            $affected += $stmt->rowCount();
        }
        return $affected;
    }

    private static function fetchAudienceRows(PDO $db, int $listId, int $segmentId): array {
        if ($segmentId > 0 && class_exists('CampaignSegment')) {
            $segModel = new CampaignSegment();
            $seg = $segModel->getById($segmentId);
            if ($seg) {
                $compiled = $segModel->compileSegmentSql($seg->rules, $seg->match_type ?? 'all');
                $sql = "SELECT c.contact_id, c.email, c.status, c.verification_status, 'active' AS list_status
                        FROM campaign_contacts c
                        WHERE " . $compiled['where'];
                $stmt = $db->prepare($sql);
                foreach ($compiled['params'] as $k => $v) {
                    $stmt->bindValue($k, $v);
                }
                $stmt->execute();
                return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        }

        if ($listId === -1) {
            $stmt = $db->query("SELECT contact_id, email, status, verification_status, 'active' AS list_status FROM campaign_contacts");
            return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        }

        if ($listId > 0) {
            $stmt = $db->prepare("SELECT c.contact_id, c.email, c.status, c.verification_status, lc.status AS list_status
                                  FROM campaign_contacts c
                                  JOIN campaign_list_contacts lc ON c.contact_id = lc.contact_id
                                  WHERE lc.list_id = :lid");
            $stmt->execute([':lid' => $listId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        return [];
    }

    private static function persistVerificationStatuses(PDO $db, array $verifiedIds, array $flaggedUpdates): void {
        try {
            if (!empty($verifiedIds)) {
                foreach (array_chunk(array_values(array_unique($verifiedIds)), 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $stmt = $db->prepare("UPDATE campaign_contacts SET verification_status = 'mx_verified' WHERE contact_id IN ({$ph})");
                    $stmt->execute($chunk);
                }
            }
            foreach ($flaggedUpdates as $status => $ids) {
                if (empty($ids)) {
                    continue;
                }
                foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $stmt = $db->prepare("UPDATE campaign_contacts SET verification_status = ? WHERE contact_id IN ({$ph})");
                    $stmt->execute(array_merge([$status], $chunk));
                }
            }
        } catch (Throwable $e) {
            // Gracefully ignore if verification_status column is absent in legacy minimal schema
        }
    }

    private static function pushSample(array &$samples, string $email, string $label, string $reason, string $suggestion, int $cid): void {
        if (count($samples) >= 35) {
            return;
        }
        $samples[] = [
            'contact_id' => $cid,
            'email'      => $email,
            'issue'      => $label,
            'reason'     => $reason,
            'suggestion' => $suggestion,
        ];
    }
}
