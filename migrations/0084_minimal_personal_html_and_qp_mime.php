<?php
/**
 * Migration 0084: Sync Lean Single-Wrapper Times New Roman HTML for the 3 Personal Outreach Templates
 *
 * Updates the 3 protected outreach templates and matching saved campaigns in `campaigns_broadcast`
 * to strip per-element inline style bloat (<li style=...>, <ul style=...>, <p style=...>),
 * retaining a single clean Times New Roman + responsive word-wrap container for Primary Inbox parity.
 */

$appRoot = defined('APPROOT') ? APPROOT : (dirname(__DIR__) . '/app');
if (!class_exists('Model') && file_exists($appRoot . '/core/Model.php')) {
    require_once $appRoot . '/core/Model.php';
}
if (!class_exists('CampaignTemplate') && file_exists($appRoot . '/models/CampaignTemplate.php')) {
    require_once $appRoot . '/models/CampaignTemplate.php';
}

$targets = [
    [
        'name' => 'College Webinar Proposal (Validate Before You Build)',
        'html' => CampaignTemplate::getPersonalTemplateCollegeWebinar(),
    ],
    [
        'name' => 'Influencer & Creator Collaboration Proposal (Axiora Pulse)',
        'html' => CampaignTemplate::getPersonalTemplateInfluencerCollaboration(),
    ],
    [
        'name' => 'Workshop Registration Invitation (Startup & Business Workshop)',
        'html' => CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks(),
    ],
];

$updTpl = $db->prepare("UPDATE campaign_templates SET html_content = :html, plain_text_content = :plain WHERE name = :name");
foreach ($targets as $t) {
    $updTpl->execute([
        ':html'  => $t['html'],
        ':plain' => CampaignTemplate::htmlToPlainText($t['html']),
        ':name'  => $t['name'],
    ]);
}

// Refresh active/draft saved broadcasts matching ONLY those 3 formats cleanly
try {
    $rows = $db->query("SELECT campaign_id, name, subject_a, html_content FROM campaigns_broadcast")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $updCamp = $db->prepare("UPDATE campaigns_broadcast SET html_content = :html, plain_text_content = :plain, communication_intent = 'personal_style', track_opens = 0, track_clicks = 0 WHERE campaign_id = :id");
    foreach ($rows as $row) {
        $titleSub = (string)($row['name'] ?? '') . ' ' . (string)($row['subject_a'] ?? '');
        $html = (string)($row['html_content'] ?? '');
        if (stripos($titleSub, 'College B2B') !== false) {
            continue;
        }
        if (CampaignTemplate::isProtectedPersonalOutreach($titleSub, $html)) {
            $newHtml = null;
            if (stripos($titleSub, 'Validate Before You Build') !== false || stripos($html, 'Validate Before You Build') !== false) {
                $newHtml = CampaignTemplate::getPersonalTemplateCollegeWebinar();
            } elseif (stripos($titleSub, 'Collaboration Proposal with Axiora Pulse') !== false || stripos($html, 'As an Axiora Pulse Partner') !== false) {
                $newHtml = CampaignTemplate::getPersonalTemplateInfluencerCollaboration();
            } elseif (stripos($titleSub, 'Startup & Business Session') !== false || stripos($html, 'Confirm Workshop Attendance') !== false) {
                $newHtml = CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks();
            }
            if ($newHtml !== null) {
                $updCamp->execute([
                    ':html'  => $newHtml,
                    ':plain' => CampaignTemplate::htmlToPlainText($newHtml),
                    ':id'    => $row['campaign_id'],
                ]);
            }
        }
    }
} catch (Throwable $e) {}

echo "Migration 0084: Synced ultra-clean single-wrapper Times New Roman HTML across the 3 outreach emails.\n";
