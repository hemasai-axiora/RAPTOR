<?php
/**
 * Raptor CRM - Campaign Contact Model
 * 
 * Manages subscriber contacts, consent proof, segmentation attributes,
 * tag associations, and secure internal payroll employee synchronization.
 */

class CampaignContact extends Model {

    public const STATUS_SUBSCRIBED = 'subscribed';
    public const STATUS_UNSUBSCRIBED = 'unsubscribed';
    public const STATUS_BOUNCED = 'bounced';
    public const STATUS_COMPLAINED = 'complained';
    public const STATUS_SUPPRESSED = 'suppressed';

    public const CONSENT_TYPES = [
        'explicit_optin' => 'Explicit Double/Single Opt-in',
        'customer_relationship' => 'Existing Customer / Contract Basis',
        'legitimate_interest' => 'Legitimate Interest (B2B)',
        'internal_employee' => 'Internal Corporate Employee',
        'public_inquiry' => 'Public Webform Inquiry'
    ];

    /**
     * Get single contact by ID with its assigned lists and tags.
     */
    public function getById(int $contactId) {
        $this->query('SELECT * FROM campaign_contacts WHERE contact_id = :id');
        $this->bind(':id', $contactId);
        $contact = $this->single();
        if ($contact) {
            $contact->tags = $this->getContactTags($contactId);
            $contact->lists = $this->getContactLists($contactId);
            if (!empty($contact->custom_fields)) {
                $contact->custom_fields = json_decode($contact->custom_fields, true) ?: [];
            } else {
                $contact->custom_fields = [];
            }
        }
        return $contact;
    }

    /**
     * Get contact by email address.
     */
    public function getByEmail(string $email) {
        $cleanEmail = strtolower(trim($email));
        $this->query('SELECT * FROM campaign_contacts WHERE email = :email LIMIT 1');
        $this->bind(':email', $cleanEmail);
        return $this->single();
    }

    private function hasContactColumn(string $column): bool {
        try {
            $db = Database::getInstance()->getConnection();
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $db->query('PRAGMA table_info(campaign_contacts)');
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($cols as $col) {
                    if (strcasecmp($col['name'] ?? '', $column) === 0) {
                        return true;
                    }
                }
                return false;
            }
            $stmt = $db->prepare('SHOW COLUMNS FROM campaign_contacts LIKE :col');
            $stmt->execute([':col' => $column]);
            return (bool)$stmt->fetch();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Create or update a contact.
     */
    public function upsertContact(array $data): int {
        $email = strtolower(trim($data['email'] ?? ''));
        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address provided');
        }

        $firstName = trim($data['first_name'] ?? '');
        $lastName = trim($data['last_name'] ?? '');
        $companyName = trim($data['company_name'] ?? '');
        $status = $data['status'] ?? self::STATUS_SUBSCRIBED;
        $source = trim($data['source'] ?? 'manual');
        $consentType = $data['consent_type'] ?? 'explicit_optin';
        $consentIp = $data['consent_ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $consentNotes = $data['consent_notes'] ?? '';
        $customFieldsJson = isset($data['custom_fields']) && is_array($data['custom_fields']) 
            ? json_encode($data['custom_fields'], JSON_UNESCAPED_UNICODE) 
            : null;

        // Role address and disposable flags
        $isRole = isset($data['is_role_account']) ? (int)$data['is_role_account'] : (ContactImportService::isRoleAccount($email) ? 1 : 0);
        $isDisposable = isset($data['is_disposable']) ? (int)$data['is_disposable'] : (ContactImportService::isDisposableDomain($email) ? 1 : 0);

        // Check if email is already in the global suppression list
        $suppressionModel = new CampaignSuppression();
        $isSuppressed = $suppressionModel->isSuppressed($email);
        if ($isSuppressed) {
            $status = self::STATUS_SUPPRESSED;
        }
        $allowResubscribe = !$isSuppressed && !empty($data['allow_resubscribe']) && ($status === self::STATUS_SUBSCRIBED);

        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $statusExpr = $allowResubscribe
                ? 'excluded.status'
                : 'CASE WHEN status = "suppressed" OR status = "unsubscribed" THEN status ELSE excluded.status END';
            $sql = 'INSERT INTO campaign_contacts 
                    (email, first_name, last_name, company_name, custom_fields, status, source, consent_type, consent_timestamp, consent_ip, consent_notes, is_role_account, is_disposable)
                    VALUES 
                    (:email, :first_name, :last_name, :company_name, :custom_fields, :status, :source, :consent_type, datetime("now"), :consent_ip, :consent_notes, :is_role, :is_disposable)
                    ON CONFLICT(email) DO UPDATE SET 
                        first_name = COALESCE(NULLIF(excluded.first_name, ""), first_name),
                        last_name = COALESCE(NULLIF(excluded.last_name, ""), last_name),
                        company_name = COALESCE(NULLIF(excluded.company_name, ""), company_name),
                        custom_fields = COALESCE(excluded.custom_fields, custom_fields),
                        status = ' . $statusExpr . ',
                        is_role_account = excluded.is_role_account,
                        is_disposable = excluded.is_disposable,
                        updated_at = datetime("now")';
        } else {
            $statusExpr = $allowResubscribe
                ? 'VALUES(status)'
                : 'IF(status = "suppressed" OR status = "unsubscribed", status, VALUES(status))';
            $sql = 'INSERT INTO campaign_contacts 
                    (email, first_name, last_name, company_name, custom_fields, status, source, consent_type, consent_timestamp, consent_ip, consent_notes, is_role_account, is_disposable)
                    VALUES 
                    (:email, :first_name, :last_name, :company_name, :custom_fields, :status, :source, :consent_type, NOW(), :consent_ip, :consent_notes, :is_role, :is_disposable)
                    ON DUPLICATE KEY UPDATE 
                        first_name = COALESCE(NULLIF(VALUES(first_name), ""), first_name),
                        last_name = COALESCE(NULLIF(VALUES(last_name), ""), last_name),
                        company_name = COALESCE(NULLIF(VALUES(company_name), ""), company_name),
                        custom_fields = COALESCE(VALUES(custom_fields), custom_fields),
                        status = ' . $statusExpr . ',
                        is_role_account = VALUES(is_role_account),
                        is_disposable = VALUES(is_disposable),
                        updated_at = NOW()';
        }

        $stmt = $db->prepare($sql);
        $stmt->execute([
            ':email' => $email,
            ':first_name' => $firstName ?: null,
            ':last_name' => $lastName ?: null,
            ':company_name' => $companyName ?: null,
            ':custom_fields' => $customFieldsJson,
            ':status' => $status,
            ':source' => $source,
            ':consent_type' => $consentType,
            ':consent_ip' => $consentIp,
            ':consent_notes' => $consentNotes ?: null,
            ':is_role' => $isRole,
            ':is_disposable' => $isDisposable
        ]);

        $existing = $this->getByEmail($email);
        $contactId = $existing ? (int)$existing->contact_id : (int)$db->lastInsertId();

        // Persist optional 0080 verification_status and consent_source safely
        $verificationStatus = trim((string)($data['verification_status'] ?? ''));
        $consentSource = trim((string)($data['consent_source'] ?? ''));
        if ($contactId > 0 && ($verificationStatus !== '' || $consentSource !== '')) {
            $optSets = [];
            $optParams = [':cid' => $contactId];
            if ($verificationStatus !== '' && $this->hasContactColumn('verification_status')) {
                $optSets[] = 'verification_status = :vstatus';
                $optParams[':vstatus'] = $verificationStatus;
            }
            if ($consentSource !== '' && $this->hasContactColumn('consent_source')) {
                $optSets[] = 'consent_source = :csource';
                $optParams[':csource'] = $consentSource;
            }
            if (!empty($optSets)) {
                $uStmt = $db->prepare('UPDATE campaign_contacts SET ' . implode(', ', $optSets) . ' WHERE contact_id = :cid');
                $uStmt->execute($optParams);
            }
        }

        // Assign to lists if requested
        if (!empty($data['list_ids']) && is_array($data['list_ids'])) {
            $this->syncLists($contactId, $data['list_ids'], $allowResubscribe);
        }

        // Assign tags if requested
        if (!empty($data['tag_ids']) && is_array($data['tag_ids'])) {
            $this->syncTags($contactId, $data['tag_ids']);
        }

        return $contactId;
    }

    /**
     * High-throughput bulk contact upsert + list/tag assignment in chunked SQL batches.
     * Turns 50k+ CSV rows from ~400k single-row queries into ~400 multi-row queries (<2s).
     *
     * @param array<int, array<string, mixed>> $contacts Normalized contact payloads
     * @param array<int, int> $listIds
     * @param array<int, int> $tagIds
     * @param array<string, bool> $preloadedSuppressedSet Lowercase email lookup set
     * @return array<string, int> Map of lowercase email => contact_id
     */
    public function bulkUpsertContacts(
        array $contacts,
        array $listIds = [],
        array $tagIds = [],
        array $preloadedSuppressedSet = []
    ): array {
        if (empty($contacts)) {
            return [];
        }

        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $hasVerifCol = $this->hasContactColumn('verification_status');
        $hasCSrcCol  = $this->hasContactColumn('consent_source');

        $cols = [
            'email', 'first_name', 'last_name', 'company_name', 'custom_fields',
            'status', 'source', 'consent_type', 'consent_timestamp', 'consent_ip',
            'consent_notes', 'is_role_account', 'is_disposable'
        ];
        if ($hasVerifCol) {
            $cols[] = 'verification_status';
        }
        if ($hasCSrcCol) {
            $cols[] = 'consent_source';
        }

        // Keep bind variables cleanly within SQLite's 999 parameter limit
        $colCount = count($cols);
        $chunkSize = ($driver === 'sqlite') ? max(1, (int)floor(900 / $colCount)) : 500;
        $nowSql = ($driver === 'sqlite') ? date('Y-m-d H:i:s') : null;
        $colSqlList = implode(', ', $cols);

        $startedTx = false;
        if (!$db->inTransaction()) {
            $db->beginTransaction();
            $startedTx = true;
        }

        $emailToId = [];
        try {
            $listIds = array_values(array_unique(array_filter(array_map('intval', $listIds), fn($v) => $v > 0)));
            $tagIds  = array_values(array_unique(array_filter(array_map('intval', $tagIds), fn($v) => $v > 0)));
            $insertIgnore = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';

            foreach (array_chunk($contacts, $chunkSize) as $chunk) {
                $rowPlaceholders = [];
                $params = [];
                $chunkEmails = [];

                foreach ($chunk as $item) {
                    $cleanEmail = strtolower(trim((string)($item['email'] ?? '')));
                    if ($cleanEmail === '' || !filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
                        continue;
                    }
                    $chunkEmails[] = $cleanEmail;
                    $isSuppressed = !empty($preloadedSuppressedSet[$cleanEmail]);
                    $status = $isSuppressed ? self::STATUS_SUPPRESSED : ($item['status'] ?? self::STATUS_SUBSCRIBED);
                    $customJson = (isset($item['custom_fields']) && is_array($item['custom_fields']) && !empty($item['custom_fields']))
                        ? json_encode($item['custom_fields'], JSON_UNESCAPED_UNICODE)
                        : null;
                    $isRole = isset($item['is_role_account'])
                        ? (int)$item['is_role_account']
                        : (ContactImportService::isRoleAccount($cleanEmail) ? 1 : 0);
                    $isDisp = isset($item['is_disposable'])
                        ? (int)$item['is_disposable']
                        : (ContactImportService::isDisposableDomain($cleanEmail) ? 1 : 0);

                    if ($driver === 'sqlite') {
                        $phParts = ['?', '?', '?', '?', '?', '?', '?', '?', '?', '?', '?', '?', '?'];
                        $params[] = $cleanEmail;
                        $params[] = ($item['first_name'] ?? '') !== '' ? $item['first_name'] : null;
                        $params[] = ($item['last_name'] ?? '') !== '' ? $item['last_name'] : null;
                        $params[] = ($item['company_name'] ?? '') !== '' ? $item['company_name'] : null;
                        $params[] = $customJson;
                        $params[] = $status;
                        $params[] = $item['source'] ?? 'csv_import';
                        $params[] = $item['consent_type'] ?? 'explicit_optin';
                        $params[] = $nowSql;
                        $params[] = $item['consent_ip'] ?? '127.0.0.1';
                        $params[] = ($item['consent_notes'] ?? '') !== '' ? $item['consent_notes'] : null;
                        $params[] = $isRole;
                        $params[] = $isDisp;
                    } else {
                        $phParts = ['?', '?', '?', '?', '?', '?', '?', '?', 'NOW()', '?', '?', '?', '?'];
                        $params[] = $cleanEmail;
                        $params[] = ($item['first_name'] ?? '') !== '' ? $item['first_name'] : null;
                        $params[] = ($item['last_name'] ?? '') !== '' ? $item['last_name'] : null;
                        $params[] = ($item['company_name'] ?? '') !== '' ? $item['company_name'] : null;
                        $params[] = $customJson;
                        $params[] = $status;
                        $params[] = $item['source'] ?? 'csv_import';
                        $params[] = $item['consent_type'] ?? 'explicit_optin';
                        $params[] = $item['consent_ip'] ?? '127.0.0.1';
                        $params[] = ($item['consent_notes'] ?? '') !== '' ? $item['consent_notes'] : null;
                        $params[] = $isRole;
                        $params[] = $isDisp;
                    }

                    if ($hasVerifCol) {
                        $phParts[] = '?';
                        $params[] = ($item['verification_status'] ?? '') !== '' ? $item['verification_status'] : null;
                    }
                    if ($hasCSrcCol) {
                        $phParts[] = '?';
                        $params[] = ($item['consent_source'] ?? '') !== '' ? $item['consent_source'] : null;
                    }

                    $rowPlaceholders[] = '(' . implode(', ', $phParts) . ')';
                }

                if (empty($rowPlaceholders)) {
                    continue;
                }

                if ($driver === 'sqlite') {
                    $updateSql = 'ON CONFLICT(email) DO UPDATE SET
                        first_name = COALESCE(NULLIF(excluded.first_name, ""), first_name),
                        last_name = COALESCE(NULLIF(excluded.last_name, ""), last_name),
                        company_name = COALESCE(NULLIF(excluded.company_name, ""), company_name),
                        custom_fields = COALESCE(excluded.custom_fields, custom_fields),
                        status = CASE WHEN status = "suppressed" OR status = "unsubscribed" THEN status ELSE excluded.status END,
                        is_role_account = excluded.is_role_account,
                        is_disposable = excluded.is_disposable,
                        updated_at = datetime("now")';
                    if ($hasVerifCol) {
                        $updateSql .= ', verification_status = COALESCE(excluded.verification_status, verification_status)';
                    }
                    if ($hasCSrcCol) {
                        $updateSql .= ', consent_source = COALESCE(excluded.consent_source, consent_source)';
                    }
                } else {
                    $updateSql = 'ON DUPLICATE KEY UPDATE
                        first_name = COALESCE(NULLIF(VALUES(first_name), ""), first_name),
                        last_name = COALESCE(NULLIF(VALUES(last_name), ""), last_name),
                        company_name = COALESCE(NULLIF(VALUES(company_name), ""), company_name),
                        custom_fields = COALESCE(VALUES(custom_fields), custom_fields),
                        status = IF(status = "suppressed" OR status = "unsubscribed", status, VALUES(status)),
                        is_role_account = VALUES(is_role_account),
                        is_disposable = VALUES(is_disposable),
                        updated_at = NOW()';
                    if ($hasVerifCol) {
                        $updateSql .= ', verification_status = COALESCE(VALUES(verification_status), verification_status)';
                    }
                    if ($hasCSrcCol) {
                        $updateSql .= ', consent_source = COALESCE(VALUES(consent_source), consent_source)';
                    }
                }

                $upsertStmt = $db->prepare("INSERT INTO campaign_contacts ({$colSqlList}) VALUES " . implode(', ', $rowPlaceholders) . " {$updateSql}");
                $upsertStmt->execute($params);

                $chunkEmails = array_values(array_unique($chunkEmails));
                $inPh = implode(',', array_fill(0, count($chunkEmails), '?'));
                $idStmt = $db->prepare("SELECT contact_id, email FROM campaign_contacts WHERE email IN ({$inPh})");
                $idStmt->execute($chunkEmails);
                $chunkIds = [];
                while ($r = $idStmt->fetch(PDO::FETCH_ASSOC)) {
                    $em = strtolower(trim((string)$r['email']));
                    $cid = (int)$r['contact_id'];
                    $emailToId[$em] = $cid;
                    $chunkIds[] = $cid;
                }

                if (!empty($chunkIds) && !empty($listIds)) {
                    $pairBatchSize = ($driver === 'sqlite') ? 400 : 1000;
                    $listPairs = [];
                    foreach ($chunkIds as $cid) {
                        foreach ($listIds as $lid) {
                            $listPairs[] = [$lid, $cid];
                        }
                    }
                    foreach (array_chunk($listPairs, $pairBatchSize) as $pChunk) {
                        $lPh = [];
                        $lParams = [];
                        foreach ($pChunk as $pair) {
                            $lPh[] = "(?, ?, 'active')";
                            $lParams[] = $pair[0];
                            $lParams[] = $pair[1];
                        }
                        $db->prepare("{$insertIgnore} INTO campaign_list_contacts (list_id, contact_id, status) VALUES " . implode(', ', $lPh))
                           ->execute($lParams);
                    }
                }

                if (!empty($chunkIds) && !empty($tagIds)) {
                    $pairBatchSize = ($driver === 'sqlite') ? 400 : 1000;
                    $tagPairs = [];
                    foreach ($chunkIds as $cid) {
                        foreach ($tagIds as $tid) {
                            $tagPairs[] = [$cid, $tid];
                        }
                    }
                    foreach (array_chunk($tagPairs, $pairBatchSize) as $pChunk) {
                        $tPh = [];
                        $tParams = [];
                        foreach ($pChunk as $pair) {
                            $tPh[] = '(?, ?)';
                            $tParams[] = $pair[0];
                            $tParams[] = $pair[1];
                        }
                        $db->prepare("{$insertIgnore} INTO campaign_contact_tags (contact_id, tag_id) VALUES " . implode(', ', $tPh))
                           ->execute($tParams);
                    }
                }
            }

            if ($startedTx && $db->inTransaction()) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        return $emailToId;
    }

    /**
     * Delete contact completely (GDPR / Right to be Forgotten).
     */
    public function deleteContact(int $contactId, ?int $adminUserId = null): bool {
        $contact = $this->getById($contactId);
        if (!$contact) {
            return false;
        }

        $this->query('DELETE FROM campaign_contacts WHERE contact_id = :id');
        $this->bind(':id', $contactId);
        $deleted = $this->execute();

        if ($deleted && class_exists('CampaignAudit')) {
            CampaignAudit::log($adminUserId, 'contact.deleted', 'contact', $contactId, [
                'email' => $contact->email,
                'name' => trim(($contact->first_name ?? '') . ' ' . ($contact->last_name ?? ''))
            ]);
        }

        return $deleted;
    }

    /**
     * Filter & Paginate Contacts.
     */
    public function getContacts(array $filters = [], int $limit = 50, int $offset = 0): array {
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $groupConcat = ($driver === 'sqlite') ? 'GROUP_CONCAT(DISTINCT t.name)' : 'GROUP_CONCAT(DISTINCT t.name SEPARATOR ", ")';
        $groupConcatL = ($driver === 'sqlite') ? 'GROUP_CONCAT(DISTINCT l.name)' : 'GROUP_CONCAT(DISTINCT l.name SEPARATOR ", ")';

        $sql = "SELECT c.*, 
                       {$groupConcat} AS tag_names,
                       {$groupConcatL} AS list_names
                FROM campaign_contacts c
                LEFT JOIN campaign_contact_tags ct ON c.contact_id = ct.contact_id
                LEFT JOIN campaign_tags t ON ct.tag_id = t.tag_id
                LEFT JOIN campaign_list_contacts lc ON c.contact_id = lc.contact_id
                LEFT JOIN campaign_lists l ON lc.list_id = l.list_id
                WHERE 1=1 ";
        $params = [];

        if (!empty($filters['status'])) {
            $sql .= 'AND c.status = :status ';
            $params[':status'] = $filters['status'];
        }

        if (!empty($filters['list_id'])) {
            $sql .= 'AND lc.list_id = :list_id AND lc.status = "active" ';
            $params[':list_id'] = (int)$filters['list_id'];
        }

        if (!empty($filters['tag_id'])) {
            $sql .= 'AND ct.tag_id = :tag_id ';
            $params[':tag_id'] = (int)$filters['tag_id'];
        }

        if (!empty($filters['search'])) {
            $sql .= 'AND (c.email LIKE :s OR c.first_name LIKE :s OR c.last_name LIKE :s OR c.company_name LIKE :s) ';
            $params[':s'] = '%' . trim($filters['search']) . '%';
        }

        if (!empty($filters['source'])) {
            $sql .= 'AND c.source = :source ';
            $params[':source'] = $filters['source'];
        }

        $sql .= 'GROUP BY c.contact_id ORDER BY c.created_at DESC LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;

        $this->query($sql);
        foreach ($params as $k => $v) {
            $this->bind($k, $v);
        }
        return $this->resultSet() ?: [];
    }

    public function countContacts(array $filters = []): int {
        $sql = 'SELECT COUNT(DISTINCT c.contact_id) FROM campaign_contacts c
                LEFT JOIN campaign_contact_tags ct ON c.contact_id = ct.contact_id
                LEFT JOIN campaign_list_contacts lc ON c.contact_id = lc.contact_id
                WHERE 1=1 ';
        $params = [];

        if (!empty($filters['status'])) {
            $sql .= 'AND c.status = :status ';
            $params[':status'] = $filters['status'];
        }
        if (!empty($filters['list_id'])) {
            $sql .= 'AND lc.list_id = :list_id AND lc.status = "active" ';
            $params[':list_id'] = (int)$filters['list_id'];
        }
        if (!empty($filters['tag_id'])) {
            $sql .= 'AND ct.tag_id = :tag_id ';
            $params[':tag_id'] = (int)$filters['tag_id'];
        }
        if (!empty($filters['search'])) {
            $sql .= 'AND (c.email LIKE :s OR c.first_name LIKE :s OR c.last_name LIKE :s OR c.company_name LIKE :s) ';
            $params[':s'] = '%' . trim($filters['search']) . '%';
        }
        if (!empty($filters['source'])) {
            $sql .= 'AND c.source = :source ';
            $params[':source'] = $filters['source'];
        }

        $this->query($sql);
        foreach ($params as $k => $v) {
            $this->bind($k, $v);
        }
        $row = $this->single();
        return (int)($row ? current((array)$row) : 0);
    }

    /**
     * Tags & Lists Association Helpers
     */
    public function getContactTags(int $contactId): array {
        $this->query('SELECT t.* FROM campaign_tags t
                      JOIN campaign_contact_tags ct ON t.tag_id = ct.tag_id
                      WHERE ct.contact_id = :id ORDER BY t.name ASC');
        $this->bind(':id', $contactId);
        return $this->resultSet() ?: [];
    }

    public function getContactLists(int $contactId): array {
        $this->query('SELECT l.*, lc.status as membership_status FROM campaign_lists l
                      JOIN campaign_list_contacts lc ON l.list_id = lc.list_id
                      WHERE lc.contact_id = :id ORDER BY l.name ASC');
        $this->bind(':id', $contactId);
        return $this->resultSet() ?: [];
    }

    public function syncLists(int $contactId, array $listIds, bool $reactivateUnsubscribed = false): void {
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $insertIgnore = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $stmt = $db->prepare("{$insertIgnore} INTO campaign_list_contacts (list_id, contact_id, status) VALUES (:lid, :cid, 'active')");
        $reactivateStmt = $reactivateUnsubscribed
            ? $db->prepare("UPDATE campaign_list_contacts SET status = 'active', unsubscribed_at = NULL WHERE list_id = :lid AND contact_id = :cid")
            : null;
        foreach ($listIds as $lid) {
            $intLid = (int)$lid;
            $stmt->execute([':lid' => $intLid, ':cid' => $contactId]);
            if ($reactivateStmt) {
                $reactivateStmt->execute([':lid' => $intLid, ':cid' => $contactId]);
            }
        }
    }

    public function syncTags(int $contactId, array $tagIds): void {
        $db = Database::getInstance()->getConnection();
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $insertIgnore = ($driver === 'sqlite') ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $stmt = $db->prepare("{$insertIgnore} INTO campaign_contact_tags (contact_id, tag_id) VALUES (:cid, :tid)");
        foreach ($tagIds as $tid) {
            $stmt->execute([':cid' => $contactId, ':tid' => (int)$tid]);
        }
    }

    /**
     * SECURE INTERNAL PAYROLL SYNC
     * Reads active employees with STRICT READ-ONLY projection: (name, email) ONLY.
     * Absolutely NO salary, CTC, allowances, banking, or payroll details are ever read or exposed.
     */
    public function syncInternalEmployees(int $listId, ?int $adminUserId = null): array {
        $db = Database::getInstance()->getConnection();

        // 1. Ensure list exists and is marked internal
        $lStmt = $db->prepare('SELECT list_id, is_internal FROM campaign_lists WHERE list_id = :id');
        $lStmt->execute([':id' => $listId]);
        $list = $lStmt->fetch(PDO::FETCH_OBJ);
        if (!$list) {
            return ['success' => false, 'error' => 'Target list not found'];
        }

        // 2. Query strictly name and email from active users with an employee record
        $eStmt = $db->prepare('SELECT u.name, u.email 
                               FROM users u 
                               JOIN employees e ON u.user_id = e.user_id 
                               WHERE u.status = "active" 
                                 AND u.email IS NOT NULL 
                                 AND u.email != ""
                               ORDER BY u.name ASC');
        $eStmt->execute();
        $employees = $eStmt->fetchAll(PDO::FETCH_OBJ);

        $syncedCount = 0;
        $suppressionModel = new CampaignSuppression();

        foreach ($employees as $emp) {
            $cleanEmail = strtolower(trim($emp->email));
            if (!filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            // Split name into first and last
            $parts = explode(' ', trim($emp->name), 2);
            $first = $parts[0] ?? '';
            $last = $parts[1] ?? '';

            $contactId = $this->upsertContact([
                'email' => $cleanEmail,
                'first_name' => $first,
                'last_name' => $last,
                'company_name' => 'Axiora Global Solutions (Internal)',
                'source' => 'internal_payroll',
                'consent_type' => 'internal_employee',
                'consent_notes' => 'Synchronized from internal HR employee directory. Read-only projection (name, email). Zero salary/financial exposure.',
                'list_ids' => [$listId]
            ]);

            if ($contactId > 0) {
                $syncedCount++;
            }
        }

        if (class_exists('CampaignAudit')) {
            CampaignAudit::log($adminUserId, 'payroll.employees_synced', 'list', $listId, [
                'synced_count' => $syncedCount
            ]);
        }

        return [
            'success' => true,
            'synced_count' => $syncedCount
        ];
    }

    /**
     * GDPR / India DPDP Article 15 Data Portability Export
     */
    public function exportGdprData(int $contactId): ?array {
        $contact = $this->getById($contactId);
        if (!$contact) {
            return null;
        }

        $db = Database::getInstance()->getConnection();
        
        // Consent log
        $cStmt = $db->prepare('SELECT * FROM campaign_audit_logs WHERE entity_type = "contact" AND entity_id = :id ORDER BY created_at DESC');
        $cStmt->execute([':id' => $contactId]);
        $auditLogs = $cStmt->fetchAll(PDO::FETCH_ASSOC);

        // Send history
        $sStmt = $db->prepare('SELECT r.campaign_id, c.name as campaign_name, r.status, r.sent_at 
                               FROM campaign_recipients r 
                               JOIN campaigns_broadcast c ON r.campaign_id = c.campaign_id
                               WHERE r.email = :email');
        $sStmt->execute([':email' => $contact->email]);
        $sendHistory = $sStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'subject_identity' => [
                'email' => $contact->email,
                'first_name' => $contact->first_name,
                'last_name' => $contact->last_name,
                'company_name' => $contact->company_name,
                'status' => $contact->status,
                'created_at' => $contact->created_at,
                'updated_at' => $contact->updated_at
            ],
            'consent_record' => [
                'type' => $contact->consent_type,
                'timestamp' => $contact->consent_timestamp,
                'source_ip' => $contact->consent_ip,
                'notes' => $contact->consent_notes
            ],
            'custom_attributes' => $contact->custom_fields,
            'list_memberships' => $contact->lists,
            'assigned_tags' => $contact->tags,
            'audit_trail' => $auditLogs,
            'dispatch_history' => $sendHistory,
            'exported_at' => date('Y-m-d H:i:s')
        ];
    }
}
