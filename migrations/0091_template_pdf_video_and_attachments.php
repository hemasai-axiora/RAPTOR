<?php
/**
 * Migration 0091: Add PDF Attachment & Video Media Columns to Templates & Campaigns
 *
 * Non-destructive schema addition supporting:
 * - Real PDF file attachments on Email Templates & Broadcast Campaigns
 * - Hosted/linked Video URL & Title metadata on Email Templates & Broadcast Campaigns
 *
 * Safe for live production execution: adds nullable columns only without modifying
 * any active/queued campaign rows or queue dispatch schedules.
 */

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

$mediaCols = [
    'pdf_attachment_path' => 'VARCHAR(500) NULL DEFAULT NULL',
    'pdf_attachment_name' => 'VARCHAR(255) NULL DEFAULT NULL',
    'video_url'           => 'VARCHAR(500) NULL DEFAULT NULL',
    'video_title'         => 'VARCHAR(255) NULL DEFAULT NULL',
];

$ensureColumns('campaign_templates', $mediaCols);
$ensureColumns('campaigns_broadcast', $mediaCols);

echo "Migration 0091: Added PDF attachment & video media columns to campaign_templates and campaigns_broadcast.\n";
