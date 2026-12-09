<?php
/**
 * Raptor CRM - Campaign Sending Domain Model
 * 
 * Manages sending domains, 2048-bit DKIM keypair generation,
 * expected DNS records, and authentication states.
 */

class CampaignDomain extends Model {

    public const STATUS_UNVERIFIED = 'unverified';
    public const STATUS_VALID = 'valid';
    public const STATUS_INVALID = 'invalid';

    public const CATEGORY_TRANSACTIONAL   = 'transactional';
    public const CATEGORY_MARKETING_OPTIN = 'marketing_optin';
    public const CATEGORY_COLD_OUTREACH   = 'cold_outreach';
    public const CATEGORY_ALL             = 'all';

    public const REPUTATION_HEALTHY     = 'healthy';
    public const REPUTATION_WARNING     = 'warning';
    public const REPUTATION_QUARANTINED = 'quarantined';

    public function getAllDomains(): array {
        $this->query('SELECT * FROM campaign_domains ORDER BY is_default DESC, domain_name ASC');
        return $this->resultSet() ?: [];
    }

    public function getById(int $domainId) {
        $this->query('SELECT * FROM campaign_domains WHERE domain_id = :id LIMIT 1');
        $this->bind(':id', $domainId);
        return $this->single();
    }

    public function getByName(string $domainName) {
        $clean = strtolower(trim($domainName));
        $this->query('SELECT * FROM campaign_domains WHERE domain_name = :name LIMIT 1');
        $this->bind(':name', $clean);
        return $this->single();
    }

    public function getDefaultDomain() {
        $this->query('SELECT * FROM campaign_domains WHERE is_default = 1 LIMIT 1');
        $domain = $this->single();
        if (!$domain) {
            $this->query('SELECT * FROM campaign_domains ORDER BY domain_id ASC LIMIT 1');
            $domain = $this->single();
        }
        return $domain;
    }

    /**
     * Create a new sending domain with an auto-generated 2048-bit DKIM keypair.
     */
    public function createDomain(string $domainName, string $selector = 'raptor', bool $isDefault = false): int {
        $clean = strtolower(trim($domainName));
        if (empty($clean) || !filter_var('test@' . $clean, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid sending domain format. Use a valid domain or subdomain (e.g. mail.company.com).');
        }

        // Generate 2048-bit RSA DKIM Keypair
        $keypair = self::generateDkimKeypair();

        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($isDefault) {
            $db->exec('UPDATE campaign_domains SET is_default = 0');
        }

        $expectedSpf = 'v=spf1 include:_spf.raptor.internal ~all';

        $this->query('INSERT INTO campaign_domains 
            (domain_name, is_default, spf_status, spf_record_expected, dkim_status, dkim_selector, dkim_public_key, dkim_private_key_encrypted, dmarc_status, dmarc_policy, mx_status, last_checked_at)
            VALUES 
            (:name, :is_default, "unverified", :spf, "unverified", :selector, :pub_key, :priv_key, "unverified", "none", "unverified", NULL)');

        $this->bind(':name', $clean);
        $this->bind(':is_default', $isDefault ? 1 : 0);
        $this->bind(':spf', $expectedSpf);
        $this->bind(':selector', trim($selector) ?: 'raptor');
        $this->bind(':pub_key', $keypair['public_key_clean']);
        $this->bind(':priv_key', self::encryptPrivateKey($keypair['private_key']));

        $this->execute();
        $domainId = (int)$this->lastInsertId();

        // Also initialize warm-up schedule record
        try {
            $dateToday = date('Y-m-d');
            $db->prepare('INSERT INTO campaign_warmup_schedules (domain_id, current_stage, daily_cap, sent_today, date_stamp, is_active)
                          VALUES (:did, 1, 50, 0, :today, 1)')->execute([':did' => $domainId, ':today' => $dateToday]);
        } catch (Throwable $e) {}

        return $domainId;
    }

    /**
     * Find local OpenSSL configuration file path across platforms.
     */
    private static function findOpensslConfig(): ?string {
        $candidates = [
            $_ENV['OPENSSL_CONF'] ?? null,
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY) . '/openssl.cnf',
            'C:/Program Files/Common Files/SSL/openssl.cnf',
            'C:/xampp/apache/bin/openssl.cnf',
            'C:/wamp/bin/apache/openssl.cnf',
            '/etc/ssl/openssl.cnf',
            '/usr/lib/ssl/openssl.cnf',
            '/etc/pki/tls/openssl.cnf'
        ];

        foreach ($candidates as $c) {
            if ($c && file_exists($c)) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Generate 2048-bit RSA Keypair for DKIM signing.
     */
    public static function generateDkimKeypair(): array {
        $cnf = self::findOpensslConfig();

        $config = [
            'digest_alg' => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        if ($cnf) {
            $config['config'] = $cnf;
        }

        $res = openssl_pkey_new($config);
        if ($res === false && !$cnf) {
            // Try standard fallback
            $res = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
        }

        if ($res === false) {
            $err = '';
            while ($msg = openssl_error_string()) $err .= ' ' . $msg;
            throw new RuntimeException('Failed to generate 2048-bit RSA DKIM keypair via OpenSSL.' . ($err ? " ({$err})" : ''));
        }

        $exportConfig = $cnf ? ['config' => $cnf] : null;
        openssl_pkey_export($res, $privateKey, null, $exportConfig);
        $details = openssl_pkey_get_details($res);
        $publicKey = $details['key'] ?? '';

        // Strip headers and newlines for clean DNS TXT representation
        $cleanPub = preg_replace('/^-+.*?-+/m', '', $publicKey);
        $cleanPub = str_replace(["\r", "\n", ' '], '', $cleanPub);

        return [
            'private_key' => $privateKey,
            'public_key' => $publicKey,
            'public_key_clean' => $cleanPub
        ];
    }

    /**
     * Encrypt private key using APP_KEY.
     */
    private static function encryptPrivateKey(string $key): string {
        $secret = $_ENV['APP_KEY'] ?? 'raptor-campaign-crypto-key-928172';
        $iv = openssl_random_pseudo_bytes(16);
        $encrypted = openssl_encrypt($key, 'AES-256-CBC', substr(hash('sha256', $secret, true), 0, 32), 0, $iv);
        return base64_encode($iv . '::' . $encrypted);
    }

    /**
     * Decrypt private key.
     */
    public static function decryptPrivateKey(string $encryptedPayload): ?string {
        $secret = $_ENV['APP_KEY'] ?? 'raptor-campaign-crypto-key-928172';
        $raw = base64_decode($encryptedPayload);
        if (!$raw || !str_contains($raw, '::')) return null;

        [$iv, $encrypted] = explode('::', $raw, 2);
        return openssl_decrypt($encrypted, 'AES-256-CBC', substr(hash('sha256', $secret, true), 0, 32), 0, $iv) ?: null;
    }

    /**
     * Update domain verification statuses.
     */
    public function updateStatuses(int $domainId, array $statuses): void {
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "NOW()";

        $sql = "UPDATE campaign_domains SET 
                    spf_status = :spf,
                    dkim_status = :dkim,
                    dmarc_status = :dmarc,
                    mx_status = :mx,
                    last_checked_at = {$nowSql}
                WHERE domain_id = :id";

        $stmt = $db->prepare($sql);
        $stmt->execute([
            ':spf' => $statuses['spf_status'] ?? 'unverified',
            ':dkim' => $statuses['dkim_status'] ?? 'unverified',
            ':dmarc' => $statuses['dmarc_status'] ?? 'unverified',
            ':mx' => $statuses['mx_status'] ?? 'unverified',
            ':id' => $domainId
        ]);
    }

    public function deleteDomain(int $domainId): bool {
        $this->query('DELETE FROM campaign_domains WHERE domain_id = :id');
        $this->bind(':id', $domainId);
        return $this->execute();
    }

    // =========================================================================
    // MULTI-DOMAIN SENDER ROTATION POOL MANAGEMENT
    // =========================================================================

    public function getSenderPool(bool $activeOnly = false): array {
        $db = Database::getInstance()->getConnection();
        try {
            $where = $activeOnly ? 'WHERE is_active = 1' : '';
            $stmt = $db->query("SELECT * FROM campaign_sender_pool {$where} ORDER BY is_active DESC, domain_name ASC, from_email ASC");
            return $stmt ? ($stmt->fetchAll(PDO::FETCH_OBJ) ?: []) : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    public function addPoolSender(
        string $fromEmail,
        string $fromName = 'Axiora Global Solutions',
        string $replyTo = '',
        ?int $dailyCapOverride = null,
        string $categoryScope = self::CATEGORY_MARKETING_OPTIN,
        ?string $sesConfigurationSet = null
    ): int {
        $cleanEmail = strtolower(trim($fromEmail));
        if (empty($cleanEmail) || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Please enter a valid sender email address.');
        }

        $cleanName = trim($fromName) ?: 'Axiora Global Solutions';
        $cleanReplyTo = trim($replyTo);
        if ($cleanReplyTo !== '' && !filter_var($cleanReplyTo, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Reply-To address is invalid.');
        }

        $cleanScope = in_array($categoryScope, [
            self::CATEGORY_TRANSACTIONAL,
            self::CATEGORY_MARKETING_OPTIN,
            self::CATEGORY_COLD_OUTREACH,
            self::CATEGORY_ALL
        ], true) ? $categoryScope : self::CATEGORY_MARKETING_OPTIN;

        $domainName = strtolower(trim((string)substr(strrchr($cleanEmail, '@') ?: '', 1)));
        $db = Database::getInstance()->getConnection();

        $dupStmt = $db->prepare('SELECT sender_id FROM campaign_sender_pool WHERE LOWER(from_email) = :fe LIMIT 1');
        $dupStmt->execute([':fe' => $cleanEmail]);
        if ($dupStmt->fetchColumn()) {
            throw new InvalidArgumentException("Sender email '{$cleanEmail}' already exists in the rotation pool.");
        }

        $domainId = null;
        try {
            $domStmt = $db->prepare('SELECT domain_id FROM campaign_domains WHERE domain_name = :d LIMIT 1');
            $domStmt->execute([':d' => $domainName]);
            $found = $domStmt->fetchColumn();
            if ($found) {
                $domainId = (int)$found;
            }
        } catch (Throwable $e) {}

        try {
            $ins = $db->prepare('INSERT INTO campaign_sender_pool (domain_id, domain_name, from_name, from_email, reply_to, daily_cap_override, category_scope, ses_configuration_set, is_active)
                                 VALUES (:did, :dom, :fn, :fe, :rt, :cap, :scope, :cset, 1)');
            $ins->execute([
                ':did'   => $domainId,
                ':dom'   => $domainName,
                ':fn'    => $cleanName,
                ':fe'    => $cleanEmail,
                ':rt'    => $cleanReplyTo ?: null,
                ':cap'   => ($dailyCapOverride !== null && $dailyCapOverride > 0) ? $dailyCapOverride : null,
                ':scope' => $cleanScope,
                ':cset'  => $sesConfigurationSet ? trim($sesConfigurationSet) : null
            ]);
        } catch (Throwable $fallback) {
            $ins = $db->prepare('INSERT INTO campaign_sender_pool (domain_id, domain_name, from_name, from_email, reply_to, daily_cap_override, is_active)
                                 VALUES (:did, :dom, :fn, :fe, :rt, :cap, 1)');
            $ins->execute([
                ':did' => $domainId,
                ':dom' => $domainName,
                ':fn'  => $cleanName,
                ':fe'  => $cleanEmail,
                ':rt'  => $cleanReplyTo ?: null,
                ':cap' => ($dailyCapOverride !== null && $dailyCapOverride > 0) ? $dailyCapOverride : null
            ]);
        }

        return (int)$db->lastInsertId();
    }

    public function configureDomainGovernance(int $domainId, array $opts): bool {
        $db = Database::getInstance()->getConnection();
        $scope = in_array($opts['category_scope'] ?? '', [
            self::CATEGORY_TRANSACTIONAL,
            self::CATEGORY_MARKETING_OPTIN,
            self::CATEGORY_COLD_OUTREACH,
            self::CATEGORY_ALL
        ], true) ? $opts['category_scope'] : self::CATEGORY_MARKETING_OPTIN;

        $customMailFrom = strtolower(trim((string)($opts['custom_mail_from_domain'] ?? '')));
        $configSet = trim((string)($opts['ses_configuration_set'] ?? ''));
        $dailyLimit = !empty($opts['daily_limit_override']) ? max(10, (int)$opts['daily_limit_override']) : null;

        try {
            $stmt = $db->prepare("UPDATE campaign_domains
                                  SET category_scope = :scope,
                                      ses_configuration_set = :cset,
                                      custom_mail_from_domain = :mf,
                                      daily_limit_override = :dlim
                                  WHERE domain_id = :id");
            $ok = $stmt->execute([
                ':scope' => $scope,
                ':cset'  => $configSet ?: null,
                ':mf'    => $customMailFrom ?: null,
                ':dlim'  => $dailyLimit,
                ':id'    => $domainId
            ]);
            if ($ok && $dailyLimit !== null) {
                $this->syncDailyCapForDomain($db, $domainId, $dailyLimit);
            }
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Update a pool sender's custom daily cap override and immediately sync domain/warmup quota.
     */
    public function updatePoolSenderDailyCap(int $senderId, ?int $dailyCapOverride): bool {
        $db = Database::getInstance()->getConnection();
        $cleanCap = ($dailyCapOverride !== null && $dailyCapOverride > 0) ? max(10, min(50000, $dailyCapOverride)) : null;
        try {
            $rowStmt = $db->prepare('SELECT domain_id, domain_name FROM campaign_sender_pool WHERE sender_id = :id LIMIT 1');
            $rowStmt->execute([':id' => $senderId]);
            $sender = $rowStmt->fetch(PDO::FETCH_OBJ);
            if (!$sender) {
                return false;
            }

            $uStmt = $db->prepare('UPDATE campaign_sender_pool SET daily_cap_override = :cap WHERE sender_id = :id');
            $uStmt->execute([':cap' => $cleanCap, ':id' => $senderId]);

            $domainId = !empty($sender->domain_id) ? (int)$sender->domain_id : 0;
            if ($domainId <= 0 && !empty($sender->domain_name)) {
                $dStmt = $db->prepare('SELECT domain_id FROM campaign_domains WHERE LOWER(domain_name) = :dom LIMIT 1');
                $dStmt->execute([':dom' => strtolower(trim((string)$sender->domain_name))]);
                $domainId = (int)($dStmt->fetchColumn() ?: 0);
            }
            if ($domainId > 0) {
                $cntStmt = $db->prepare('SELECT COUNT(*) FROM campaign_sender_pool WHERE (domain_id = :did OR LOWER(domain_name) = :dom) AND is_active = 1');
                $cntStmt->execute([':did' => $domainId, ':dom' => strtolower(trim((string)$sender->domain_name))]);
                $poolCount = (int)$cntStmt->fetchColumn();
                if ($poolCount <= 1) {
                    try {
                        $db->prepare('UPDATE campaign_domains SET daily_limit_override = :cap WHERE domain_id = :did')
                           ->execute([':cap' => $cleanCap, ':did' => $domainId]);
                    } catch (Throwable $e) {}
                    if ($cleanCap !== null) {
                        $today = date('Y-m-d');
                        try {
                            $db->prepare('UPDATE campaign_warmup_schedules SET daily_cap = :cap WHERE domain_id = :did AND date_stamp = :today')
                               ->execute([':cap' => $cleanCap, ':did' => $domainId, ':today' => $today]);
                        } catch (Throwable $e) {}
                    }
                }
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private function syncDailyCapForDomain(PDO $db, int $domainId, int $dailyCap): void {
        try {
            $today = date('Y-m-d');
            $db->prepare('UPDATE campaign_warmup_schedules SET daily_cap = :cap WHERE domain_id = :did AND date_stamp = :today')
               ->execute([':cap' => $dailyCap, ':did' => $domainId, ':today' => $today]);
        } catch (Throwable $e) {}
        try {
            $db->prepare('UPDATE campaign_sender_pool SET daily_cap_override = :cap WHERE domain_id = :did')
               ->execute([':cap' => $dailyCap, ':did' => $domainId]);
        } catch (Throwable $e) {}
    }

    public function quarantineDomain(string $domainName, string $reason): void {
        $cleanDom = strtolower(trim($domainName));
        if ($cleanDom === '') {
            return;
        }
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $nowSql = ($driver === 'sqlite') ? "datetime('now')" : "UTC_TIMESTAMP()";

        try {
            $db->prepare("UPDATE campaign_domains
                          SET reputation_status = 'quarantined',
                              quarantine_reason = :reason,
                              quarantined_at = {$nowSql}
                          WHERE domain_name = :dom")
               ->execute([':reason' => substr($reason, 0, 250), ':dom' => $cleanDom]);

            // Never automatically rotate onto healthy domains to bypass reputation failure;
            // disable quarantined domain entries inside rotation pool as well.
            $db->prepare("UPDATE campaign_sender_pool SET is_active = 0 WHERE domain_name = :dom")
               ->execute([':dom' => $cleanDom]);
        } catch (Throwable $e) {}
    }

    public function unquarantineDomain(int $domainId): bool {
        $db = Database::getInstance()->getConnection();
        try {
            $stmt = $db->prepare("UPDATE campaign_domains
                                  SET reputation_status = 'healthy',
                                      quarantine_reason = NULL,
                                      quarantined_at = NULL
                                  WHERE domain_id = :id");
            return $stmt->execute([':id' => $domainId]);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Validate whether a sending domain is healthy and authorized for a specific campaign category.
     * Enforces strict isolation between transactional and marketing/cold-outreach identities.
     *
     * @return array{authorized:bool, reason:?string, domain:?object}
     */
    public function isDomainAuthorizedForCategory(string $domainName, string $category): array {
        $cleanDom = strtolower(trim($domainName));
        $dom = $this->getByName($cleanDom);
        if (!$dom) {
            return ['authorized' => true, 'reason' => null, 'domain' => null];
        }

        if (($dom->reputation_status ?? self::REPUTATION_HEALTHY) === self::REPUTATION_QUARANTINED) {
            return [
                'authorized' => false,
                'reason'     => "Domain '{$cleanDom}' is quarantined due to reputation threshold breach: " . ($dom->quarantine_reason ?? 'High bounce/complaint rate'),
                'domain'     => $dom
            ];
        }

        $scope = $dom->category_scope ?? self::CATEGORY_ALL;
        if ($scope !== self::CATEGORY_ALL && $category !== '' && $scope !== $category) {
            // Backward compatibility: older seeded rows default to 'marketing_optin' until reassigned by admin;
            // only block when explicitly scoped to a conflicting channel ('transactional' vs marketing/outreach)
            $isStrictConflict = ($scope === self::CATEGORY_TRANSACTIONAL && $category !== self::CATEGORY_TRANSACTIONAL)
                             || ($category === self::CATEGORY_TRANSACTIONAL && $scope !== self::CATEGORY_TRANSACTIONAL)
                             || ($scope === self::CATEGORY_COLD_OUTREACH && $category === self::CATEGORY_MARKETING_OPTIN)
                             || ($scope === self::CATEGORY_MARKETING_OPTIN && $category === self::CATEGORY_COLD_OUTREACH && !empty($dom->ses_configuration_set));
            if ($isStrictConflict) {
                return [
                    'authorized' => false,
                    'reason'     => "Domain '{$cleanDom}' is locked to category '{$scope}' and cannot send '{$category}' campaigns.",
                    'domain'     => $dom
                ];
            }
        }

        return ['authorized' => true, 'reason' => null, 'domain' => $dom];
    }

    public function togglePoolSender(int $senderId): bool {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare('UPDATE campaign_sender_pool SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE sender_id = :id');
        return $stmt->execute([':id' => $senderId]);
    }

    public function deletePoolSender(int $senderId): bool {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare('DELETE FROM campaign_sender_pool WHERE sender_id = :id');
        return $stmt->execute([':id' => $senderId]);
    }

    /**
     * Parse single or comma/newline-separated sender addresses or local-parts for a domain.
     *
     * @return string[] Deduplicated valid lowercase email addresses
     */
    public static function parsePoolEmailCandidates(string $rawInput, string $selectedDomain = ''): array {
        $cleanDomain = strtolower(trim($selectedDomain));
        $tokens = preg_split('/[\r\n,;]+/', $rawInput) ?: [];
        $emails = [];
        foreach ($tokens as $tok) {
            $item = strtolower(trim($tok));
            if ($item === '') {
                continue;
            }
            if (strpos($item, '@') === false && $cleanDomain !== '') {
                $item .= '@' . $cleanDomain;
            }
            if (filter_var($item, FILTER_VALIDATE_EMAIL)) {
                $emails[$item] = $item;
            }
        }
        return array_values($emails);
    }

    /**
     * Return registered sending domains together with their configured sender emails.
     * Includes pool-only domains so every active sender can always be picked under a domain.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getDomainsWithSenders(bool $activeSendersOnly = true): array {
        $domains = $this->getAllDomains();
        $senders = $this->getSenderPool($activeSendersOnly);

        $grouped = [];
        foreach ($domains as $d) {
            $domKey = strtolower(trim((string)($d->domain_name ?? '')));
            if ($domKey === '') {
                continue;
            }
            $grouped[$domKey] = [
                'domain_id'             => (int)($d->domain_id ?? 0),
                'domain_name'           => $domKey,
                'is_default'            => !empty($d->is_default),
                'reputation_status'     => (string)($d->reputation_status ?? 'healthy'),
                'category_scope'        => (string)($d->category_scope ?? self::CATEGORY_MARKETING_OPTIN),
                'ses_configuration_set' => $d->ses_configuration_set ?? null,
                'senders'               => [],
            ];
        }

        foreach ($senders as $s) {
            $email = strtolower(trim((string)($s->from_email ?? '')));
            if ($email === '') {
                continue;
            }
            $domKey = strtolower(trim((string)($s->domain_name ?? '')));
            if ($domKey === '' && strrchr($email, '@') !== false) {
                $domKey = strtolower(trim((string)substr(strrchr($email, '@'), 1)));
            }
            if ($domKey === '') {
                continue;
            }
            if (!isset($grouped[$domKey])) {
                $grouped[$domKey] = [
                    'domain_id'             => (int)($s->domain_id ?? 0),
                    'domain_name'           => $domKey,
                    'is_default'            => false,
                    'reputation_status'     => 'healthy',
                    'category_scope'        => (string)($s->category_scope ?? self::CATEGORY_MARKETING_OPTIN),
                    'ses_configuration_set' => $s->ses_configuration_set ?? null,
                    'senders'               => [],
                ];
            }
            $grouped[$domKey]['senders'][] = [
                'sender_id'          => (int)($s->sender_id ?? 0),
                'from_email'         => $email,
                'from_name'          => trim((string)($s->from_name ?? '')) ?: 'Axiora Global Solutions',
                'reply_to'           => trim((string)($s->reply_to ?? '')),
                'is_active'          => !isset($s->is_active) || !empty($s->is_active),
                'category_scope'     => (string)($s->category_scope ?? self::CATEGORY_MARKETING_OPTIN),
                'daily_cap_override' => !empty($s->daily_cap_override) ? (int)$s->daily_cap_override : null,
            ];
        }

        return array_values($grouped);
    }
}
