<?php
/**
 * Raptor CRM - Campaign List Model
 */

class CampaignList extends Model {

    public const CATEGORY_MARKETING_OPTIN = 'marketing_optin';
    public const CATEGORY_COLD_OUTREACH    = 'cold_outreach';

    private function hasColumn(string $column): bool {
        try {
            $db = Database::getInstance()->getConnection();
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $stmt = $db->query('PRAGMA table_info(campaign_lists)');
                $cols = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($cols as $col) {
                    if (strcasecmp($col['name'] ?? '', $column) === 0) {
                        return true;
                    }
                }
                return false;
            }
            $stmt = $db->prepare('SHOW COLUMNS FROM campaign_lists LIKE :col');
            $stmt->execute([':col' => $column]);
            return (bool)$stmt->fetch();
        } catch (Throwable $e) {
            return false;
        }
    }

    public function getAllLists(): array {
        $this->query('SELECT l.*, 
                             COUNT(DISTINCT lc.contact_id) AS total_contacts,
                             SUM(CASE WHEN lc.status = "active" AND c.status = "subscribed" THEN 1 ELSE 0 END) AS active_subscribers,
                             u.name AS creator_name
                      FROM campaign_lists l
                      LEFT JOIN campaign_list_contacts lc ON l.list_id = lc.list_id
                      LEFT JOIN campaign_contacts c ON lc.contact_id = c.contact_id
                      LEFT JOIN users u ON l.created_by = u.user_id
                      GROUP BY l.list_id
                      ORDER BY l.is_internal DESC, l.name ASC');
        return $this->resultSet() ?: [];
    }

    public function getById(int $listId) {
        $this->query('SELECT l.*, 
                             COUNT(DISTINCT lc.contact_id) AS total_contacts,
                             SUM(CASE WHEN lc.status = "active" AND c.status = "subscribed" THEN 1 ELSE 0 END) AS active_subscribers
                      FROM campaign_lists l
                      LEFT JOIN campaign_list_contacts lc ON l.list_id = lc.list_id
                      LEFT JOIN campaign_contacts c ON lc.contact_id = c.contact_id
                      WHERE l.list_id = :id
                      GROUP BY l.list_id');
        $this->bind(':id', $listId);
        return $this->single();
    }

    public function createList(string $name, ?string $description = null, bool $isInternal = false, string $optinMode = 'single', ?int $userId = null, string $listCategory = 'marketing_optin'): int {
        $cleanName = trim($name);
        if (empty($cleanName)) {
            throw new InvalidArgumentException('List name cannot be empty');
        }

        $cleanCategory = in_array($listCategory, [self::CATEGORY_MARKETING_OPTIN, self::CATEGORY_COLD_OUTREACH], true)
            ? $listCategory
            : self::CATEGORY_MARKETING_OPTIN;

        if ($this->hasColumn('list_category')) {
            $this->query('INSERT INTO campaign_lists (name, description, is_internal, optin_mode, list_category, created_by)
                          VALUES (:name, :desc, :internal, :optin, :cat, :uid)');
            $this->bind(':name', $cleanName);
            $this->bind(':desc', $description);
            $this->bind(':internal', $isInternal ? 1 : 0);
            $this->bind(':optin', in_array($optinMode, ['single', 'double'], true) ? $optinMode : 'single');
            $this->bind(':cat', $cleanCategory);
            $this->bind(':uid', $userId);
        } else {
            $this->query('INSERT INTO campaign_lists (name, description, is_internal, optin_mode, created_by)
                          VALUES (:name, :desc, :internal, :optin, :uid)');
            $this->bind(':name', $cleanName);
            $this->bind(':desc', $description);
            $this->bind(':internal', $isInternal ? 1 : 0);
            $this->bind(':optin', in_array($optinMode, ['single', 'double'], true) ? $optinMode : 'single');
            $this->bind(':uid', $userId);
        }
        $this->execute();
        return (int)$this->lastInsertId();
    }

    public function updateList(int $listId, string $name, ?string $description = null, string $optinMode = 'single', ?string $listCategory = null): bool {
        $cleanName = trim($name);
        if (empty($cleanName)) {
            return false;
        }

        if ($listCategory !== null && $this->hasColumn('list_category')) {
            $cleanCategory = in_array($listCategory, [self::CATEGORY_MARKETING_OPTIN, self::CATEGORY_COLD_OUTREACH], true)
                ? $listCategory
                : self::CATEGORY_MARKETING_OPTIN;
            $this->query('UPDATE campaign_lists 
                          SET name = :name, description = :desc, optin_mode = :optin, list_category = :cat, updated_at = NOW() 
                          WHERE list_id = :id');
            $this->bind(':cat', $cleanCategory);
        } else {
            $this->query('UPDATE campaign_lists 
                          SET name = :name, description = :desc, optin_mode = :optin, updated_at = NOW() 
                          WHERE list_id = :id');
        }
        $this->bind(':name', $cleanName);
        $this->bind(':desc', $description);
        $this->bind(':optin', in_array($optinMode, ['single', 'double'], true) ? $optinMode : 'single');
        $this->bind(':id', $listId);
        return $this->execute();
    }

    public function deleteList(int $listId): bool {
        $this->query('DELETE FROM campaign_lists WHERE list_id = :id');
        $this->bind(':id', $listId);
        return $this->execute();
    }
}

