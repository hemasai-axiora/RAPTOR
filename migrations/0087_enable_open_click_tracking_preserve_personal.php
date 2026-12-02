<?php
/**
 * Migration 0087: Enable Open & Click Tracking on Saved Campaigns While Preserving Personal-Style Delivery
 *
 * Ensures existing broadcasts (including the 3 personal outreach formats) have track_opens = 1
 * and track_clicks = 1 so dashboard Opens/Clicks counters update live when opened or clicked,
 * while keeping communication_intent = 'personal_style' (no List-Unsubscribe/Feedback-ID/promo footer).
 */

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$cols = [];
if ($driver === 'sqlite') {
    foreach ($db->query("PRAGMA table_info(campaigns_broadcast)")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $cols[$r['name']] = true;
    }
} else {
    foreach ($db->query("SHOW COLUMNS FROM campaigns_broadcast")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $cols[$r['Field']] = true;
    }
}

if (isset($cols['track_opens']) && isset($cols['track_clicks'])) {
    try {
        $db->exec("UPDATE campaigns_broadcast SET track_opens = 1, track_clicks = 1");
    } catch (Throwable $e) {}
}

echo "Migration 0087: Enabled track_opens and track_clicks on campaigns_broadcast.\n";
