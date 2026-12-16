<?php
/**
 * Migration 0101: Add Multi-Attachment (up to 3) & Multi-Video Link (up to 3) Columns
 *
 * Non-destructive nullable column addition to campaign_templates and campaigns_broadcast:
 * - attachments_json: JSON list of up to 3 uploaded attachments ({path, name, type, size})
 * - video_links_json: JSON list of up to 3 YouTube / Video links ({url, title})
 *
 * Fully backward compatible with legacy single-item columns (pdf_attachment_path, video_url).
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

$ensureColumns = function (string $table, array $columns) use ($db, $driver): void {
    $existing = [];
    try {
        if ($driver === 'sqlite') {
            $rows = $db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if (!empty($row['name'])) {
                    $existing[strtolower((string)$row['name'])] = true;
                }
            }
        } else {
            $rows = $db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                if (!empty($row['Field'])) {
                    $existing[strtolower((string)$row['Field'])] = true;
                }
            }
        }
    } catch (Throwable $e) {
        return;
    }

    foreach ($columns as $colName => $colDef) {
        if (!isset($existing[strtolower($colName)])) {
            try {
                $db->exec("ALTER TABLE {$table} ADD COLUMN {$colName} {$colDef}");
            } catch (Throwable $e) {
                // Ignore if concurrently added
            }
        }
    }
};

$multiCols = [
    'attachments_json' => 'TEXT NULL DEFAULT NULL',
    'video_links_json' => 'TEXT NULL DEFAULT NULL',
];

$ensureColumns('campaign_templates', $multiCols);
$ensureColumns('campaigns_broadcast', $multiCols);

echo "Migration 0101: Added attachments_json & video_links_json to campaign_templates and campaigns_broadcast.\n";
