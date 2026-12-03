<?php
/**
 * Raptor CRM - IP & Domain Warm-Up Schedule Engine
 * 
 * Protects sender reputation by enforcing gradual volume ramp-up over 4-6 weeks:
 * Stage 1: 50 emails/day
 * Stage 2: 100 emails/day
 * Stage 3: 250 emails/day
 * Stage 4: 500 emails/day
 * Stage 5: 1,000 emails/day
 * Stage 6: 2,500 emails/day
 * Stage 7: 5,000+ emails/day (Fully warmed)
 */

class WarmupScheduleService {

    public const STAGES = [
        1 => ['days' => 3, 'cap' => 50],
        2 => ['days' => 4, 'cap' => 100],
        3 => ['days' => 7, 'cap' => 250],
        4 => ['days' => 7, 'cap' => 500],
        5 => ['days' => 7, 'cap' => 1000],
        6 => ['days' => 7, 'cap' => 2500],
        7 => ['days' => 999, 'cap' => 10000]
    ];

    /**
     * Check if domain has available daily warm-up quota.
     */
    public static function canSend(string $domain): bool {
        $status = self::getDailyStatus($domain);
        return $status['remaining_today'] > 0;
    }

    /**
     * Check if a specific sender email (or its domain fallback) has available daily quota.
     */
    public static function canSendForSender(string $senderEmail, string $domain = ''): bool {
        $cleanSender = strtolower(trim($senderEmail));
        $cleanDomain = strtolower(trim($domain)) ?: strtolower(trim((string)substr(strrchr($cleanSender, '@') ?: '', 1)));
        if ($cleanSender !== '' && self::hasActivePoolSender($cleanSender)) {
            $status = self::getSenderDailyStatus($cleanSender, $cleanDomain);
            return $status['remaining_today'] > 0;
        }
        return self::canSend($cleanDomain);
    }

    /**
     * Record a successful dispatch against domain's (and optionally sender's) daily warm-up counter.
     */
    public static function recordSenderSend(string $senderEmail, string $domain = ''): void {
        $cleanSender = strtolower(trim($senderEmail));
        $cleanDomain = strtolower(trim($domain)) ?: strtolower(trim((string)substr(strrchr($cleanSender, '@') ?: '', 1)));
        if ($cleanDomain !== '') {
            self::recordSend($cleanDomain);
        }
        if ($cleanSender === '') {
            return;
        }

        $db = Database::getInstance()->getConnection();
        $today = date('Y-m-d');
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        try {
            if ($driver === 'sqlite') {
                $sql = "INSERT INTO campaign_sender_dispatch_state (sender_email, domain_name, sent_today, date_stamp)
                        VALUES (:email, :dom, 1, :today)
                        ON CONFLICT(sender_email) DO UPDATE SET
                            domain_name = COALESCE(NULLIF(:dom2, ''), domain_name),
                            sent_today = CASE WHEN date_stamp = :today2 THEN sent_today + 1 ELSE 1 END,
                            date_stamp = :today3";
                $stmt = $db->prepare($sql);
                $stmt->execute([
                    ':email' => $cleanSender, ':dom' => $cleanDomain, ':today' => $today,
                    ':dom2' => $cleanDomain, ':today2' => $today, ':today3' => $today
                ]);
            } else {
                $sql = "INSERT INTO campaign_sender_dispatch_state (sender_email, domain_name, sent_today, date_stamp)
                        VALUES (:email, :dom, 1, :today)
                        ON DUPLICATE KEY UPDATE
                            domain_name = COALESCE(NULLIF(VALUES(domain_name), ''), domain_name),
                            sent_today = IF(date_stamp = VALUES(date_stamp), sent_today + 1, 1),
                            date_stamp = VALUES(date_stamp)";
                $stmt = $db->prepare($sql);
                $stmt->execute([':email' => $cleanSender, ':dom' => $cleanDomain, ':today' => $today]);
            }
        } catch (Throwable $e) {}
    }

    /**
     * Get daily stage, cap, sent_today, and remaining quota for a specific sender email.
     */
    public static function getSenderDailyStatus(string $senderEmail, string $domain = ''): array {
        $cleanSender = strtolower(trim($senderEmail));
        $cleanDomain = strtolower(trim($domain)) ?: strtolower(trim((string)substr(strrchr($cleanSender, '@') ?: '', 1)));
        $domainStatus = $cleanDomain !== '' ? self::getDailyStatus($cleanDomain) : ['stage' => 1, 'daily_cap' => 50, 'sent_today' => 0, 'remaining_today' => 50, 'date' => date('Y-m-d')];

        if ($cleanSender === '') {
            return $domainStatus;
        }

        $db = Database::getInstance()->getConnection();
        $today = date('Y-m-d');
        $domainId = $cleanDomain !== '' ? self::resolveDomainId($cleanDomain) : 0;

        $stage = (int)($domainStatus['stage'] ?? 1);
        $cap   = self::STAGES[$stage]['cap'] ?? 50;
        $override = self::resolveCapOverride($db, $domainId, $cleanDomain, $cleanSender);
        if ($override !== null) {
            $cap = $override;
        }

        try {
            $stmt = $db->prepare('SELECT sent_today, date_stamp FROM campaign_sender_dispatch_state WHERE LOWER(sender_email) = :email LIMIT 1');
            $stmt->execute([':email' => $cleanSender]);
            $sRow = $stmt->fetch(PDO::FETCH_OBJ);
            if ($sRow) {
                $sent = ((string)($sRow->date_stamp ?? '') === $today) ? (int)$sRow->sent_today : 0;
                return [
                    'stage'           => $stage,
                    'daily_cap'       => $cap,
                    'sent_today'      => $sent,
                    'remaining_today' => max(0, $cap - $sent),
                    'date'            => $today
                ];
            }
            // Table exists but this newly added sender has sent 0 today
            return [
                'stage'           => $stage,
                'daily_cap'       => $cap,
                'sent_today'      => 0,
                'remaining_today' => $cap,
                'date'            => $today
            ];
        } catch (Throwable $e) {
            // Table absent in legacy fixtures: fall back to domain status with sender cap override
            $sent = (int)($domainStatus['sent_today'] ?? 0);
            return [
                'stage'           => $stage,
                'daily_cap'       => $cap,
                'sent_today'      => $sent,
                'remaining_today' => max(0, $cap - $sent),
                'date'            => $today
            ];
        }
    }

    private static function hasActivePoolSender(string $senderEmail): bool {
        try {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare('SELECT 1 FROM campaign_sender_pool WHERE LOWER(from_email) = :email AND is_active = 1 LIMIT 1');
            $stmt->execute([':email' => $senderEmail]);
            return (bool)$stmt->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Record a successful dispatch against domain's daily warm-up counter.
     */
    public static function recordSend(string $domain): void {
        $cleanDomain = strtolower(trim($domain));
        if (empty($cleanDomain)) return;

        $db = Database::getInstance()->getConnection();
        $today = date('Y-m-d');
        $domainId = self::resolveDomainId($cleanDomain);
        $status = self::getDailyStatus($cleanDomain);
        $stage = (int)($status['stage'] ?? 1);
        $cap = (int)($status['daily_cap'] ?? 50);

        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $sql = 'INSERT INTO campaign_warmup_schedules (domain_id, current_stage, daily_cap, sent_today, date_stamp)
                    VALUES (:did, :stage, :cap, 1, :today)
                    ON CONFLICT(domain_id, date_stamp) DO UPDATE SET 
                        sent_today = sent_today + 1';
        } else {
            $sql = 'INSERT INTO campaign_warmup_schedules (domain_id, current_stage, daily_cap, sent_today, date_stamp)
                    VALUES (:did, :stage, :cap, 1, :today)
                    ON DUPLICATE KEY UPDATE 
                        sent_today = sent_today + 1';
        }

        try {
            $stmt = $db->prepare($sql);
            $stmt->execute([':did' => $domainId, ':stage' => $stage, ':cap' => $cap, ':today' => $today]);
        } catch (Throwable $e) {}
    }

    /**
     * Get current stage, daily cap, and remaining quota for a domain.
     */
    public static function getDailyStatus(string $domain): array {
        $cleanDomain = strtolower(trim($domain));
        $today = date('Y-m-d');
        $db = Database::getInstance()->getConnection();
        $domainId = self::resolveDomainId($cleanDomain);

        // Fetch current active record for today
        $stmt = $db->prepare('SELECT * FROM campaign_warmup_schedules WHERE domain_id = :did AND date_stamp = :today LIMIT 1');
        $stmt->execute([':did' => $domainId, ':today' => $today]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);

        if (!$row) {
            // Determine active stage based on total history
            $stage = self::calculateCurrentStage($domainId);
            $cap = self::STAGES[$stage]['cap'] ?? 50;

            $overrideCap = self::resolveCapOverride($db, $domainId, $cleanDomain);
            if ($overrideCap !== null) {
                $cap = $overrideCap;
            }

            return [
                'stage' => $stage,
                'daily_cap' => $cap,
                'sent_today' => 0,
                'remaining_today' => $cap,
                'date' => $today
            ];
        }

        $cap = (int)$row->daily_cap;
        $overrideCap = self::resolveCapOverride($db, $domainId, $cleanDomain);
        if ($overrideCap !== null) {
            $cap = $overrideCap;
        }
        $sent = (int)$row->sent_today;
        return [
            'stage' => (int)$row->current_stage,
            'daily_cap' => $cap,
            'sent_today' => $sent,
            'remaining_today' => max(0, $cap - $sent),
            'date' => $today
        ];
    }

    /**
     * Resolve explicit daily cap override configured on a specific sender pool entry, domain governance, or domain pool.
     */
    private static function resolveCapOverride(PDO $db, int $domainId, string $cleanDomain, string $senderEmail = ''): ?int {
        if ($senderEmail !== '') {
            try {
                $sOvr = $db->prepare('SELECT daily_cap_override FROM campaign_sender_pool WHERE LOWER(from_email) = :email AND daily_cap_override IS NOT NULL AND daily_cap_override > 0 LIMIT 1');
                $sOvr->execute([':email' => strtolower(trim($senderEmail))]);
                $senderOverride = $sOvr->fetchColumn();
                if (!empty($senderOverride) && (int)$senderOverride > 0) {
                    return (int)$senderOverride;
                }
            } catch (Throwable $e) {}
        }

        try {
            $ovr = $db->prepare('SELECT daily_limit_override FROM campaign_domains WHERE domain_id = :did LIMIT 1');
            $ovr->execute([':did' => $domainId]);
            $domOverride = $ovr->fetchColumn();
            if (!empty($domOverride) && (int)$domOverride > 0) {
                return (int)$domOverride;
            }
        } catch (Throwable $e) {}

        try {
            $pOvr = $db->prepare('SELECT MAX(daily_cap_override) FROM campaign_sender_pool WHERE (domain_id = :did OR LOWER(domain_name) = :dom) AND is_active = 1 AND daily_cap_override IS NOT NULL AND daily_cap_override > 0');
            $pOvr->execute([':did' => $domainId, ':dom' => $cleanDomain]);
            $poolOverride = $pOvr->fetchColumn();
            if (!empty($poolOverride) && (int)$poolOverride > 0) {
                return (int)$poolOverride;
            }
        } catch (Throwable $e) {}

        return null;
    }

    /**
     * Resolve or register domain_id in campaign_domains table.
     */
    public static function resolveDomainId(string $domain): int {
        $cleanDomain = strtolower(trim($domain));
        $db = Database::getInstance()->getConnection();

        $stmt = $db->prepare('SELECT domain_id FROM campaign_domains WHERE domain_name = :d LIMIT 1');
        $stmt->execute([':d' => $cleanDomain]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        if ($row) {
            return (int)$row->domain_id;
        }

        $ins = $db->prepare('INSERT INTO campaign_domains (domain_name, is_default) VALUES (:d, 0)');
        try {
            $ins->execute([':d' => $cleanDomain]);
            return (int)$db->lastInsertId();
        } catch (Throwable $e) {
            $stmt->execute([':d' => $cleanDomain]);
            $row = $stmt->fetch(PDO::FETCH_OBJ);
            return (int)($row ? $row->domain_id : 1);
        }
    }

    /**
     * Calculate what warm-up stage a domain has achieved based on days active.
     */
    private static function calculateCurrentStage(int $domainId): int {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare('SELECT COUNT(DISTINCT date_stamp) as days_active FROM campaign_warmup_schedules WHERE domain_id = :did AND sent_today >= 10');
        $stmt->execute([':did' => $domainId]);
        $row = $stmt->fetch(PDO::FETCH_OBJ);
        $days = (int)($row ? $row->days_active : 0);

        if ($days >= 35) return 7;
        if ($days >= 28) return 6;
        if ($days >= 21) return 5;
        if ($days >= 14) return 4;
        if ($days >= 7) return 3;
        if ($days >= 3) return 2;
        return 1;
    }
}

