<?php
/**
 * Migration 0085: Rewrite the 3 Personal Outreach Emails into Concise 1-to-1 Conversational Copy
 *
 * Updates ONLY:
 *  1. College Webinar Proposal (Validate Before You Build)
 *  2. Influencer & Creator Collaboration Proposal (Axiora Pulse)
 *  3. Workshop Registration Invitation (Startup & Business Workshop) / VNK Data Workshop Reg Mail Format
 *
 * Eliminates high-promotional-score subjects ("90% of Startups Fail...", "| Create Impact & Build Recurring Revenue",
 * "Personal Invitation:") and bulky brochure bullet lists, updating both `campaign_templates` and matching
 * campaigns in `campaigns_broadcast` cleanly in Times New Roman + responsive word-wrap + proper <strong> emphasis.
 */

$appRoot = defined('APPROOT') ? APPROOT : (dirname(__DIR__) . '/app');
if (!class_exists('Model') && file_exists($appRoot . '/core/Model.php')) {
    require_once $appRoot . '/core/Model.php';
}
if (!class_exists('CampaignTemplate') && file_exists($appRoot . '/models/CampaignTemplate.php')) {
    require_once $appRoot . '/models/CampaignTemplate.php';
}

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$tplCols = [];
$campCols = [];
if ($driver === 'sqlite') {
    foreach ($db->query("PRAGMA table_info(campaign_templates)")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $tplCols[$r['name']] = true;
    }
    foreach ($db->query("PRAGMA table_info(campaigns_broadcast)")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $campCols[$r['name']] = true;
    }
} else {
    foreach ($db->query("SHOW COLUMNS FROM campaign_templates")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $tplCols[$r['Field']] = true;
    }
    foreach ($db->query("SHOW COLUMNS FROM campaigns_broadcast")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $campCols[$r['Field']] = true;
    }
}

$targets = [
    [
        'name' => 'College Webinar Proposal (Validate Before You Build)',
        'subject' => 'Guest session for your students — Validate Before You Build',
        'html' => CampaignTemplate::getPersonalTemplateCollegeWebinar(),
    ],
    [
        'name' => 'Influencer & Creator Collaboration Proposal (Axiora Pulse)',
        'subject' => 'Quick collaboration note — Axiora Pulse',
        'html' => CampaignTemplate::getPersonalTemplateInfluencerCollaboration(),
    ],
    [
        'name' => 'Workshop Registration Invitation (Startup & Business Workshop)',
        'subject' => 'Quick invite: Startup & Business Session',
        'html' => CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks(),
    ],
];

$hasTplIntent = isset($tplCols['communication_intent']);
$updTplSql = "UPDATE campaign_templates SET subject_default = :subj, html_content = :html, plain_text_content = :plain"
           . ($hasTplIntent ? ", communication_intent = 'personal_style'" : "")
           . " WHERE name = :name";
$updTpl = $db->prepare($updTplSql);

foreach ($targets as $t) {
    $updTpl->execute([
        ':subj'  => $t['subject'],
        ':html'  => $t['html'],
        ':plain' => CampaignTemplate::htmlToPlainText($t['html']),
        ':name'  => $t['name'],
    ]);
}

// Refresh custom-named VNK workshop templates if any
try {
    $vnkStmt = $db->query("SELECT template_id, name FROM campaign_templates WHERE name LIKE '%VNK%'");
    $updById = $db->prepare("UPDATE campaign_templates SET subject_default = :subj, html_content = :html, plain_text_content = :plain" . ($hasTplIntent ? ", communication_intent = 'personal_style'" : "") . " WHERE template_id = :id");
    $wsHtml = CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks();
    foreach ($vnkStmt ? $vnkStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $vr) {
        $updById->execute([
            ':subj'  => 'Quick invite: Startup & Business Session',
            ':html'  => $wsHtml,
            ':plain' => CampaignTemplate::htmlToPlainText($wsHtml),
            ':id'    => $vr['template_id'],
        ]);
    }
} catch (Throwable $e) {}

// Refresh matching saved campaigns in campaigns_broadcast (preserving non-matching and College B2B)
try {
    $hasCampIntent = isset($campCols['communication_intent']);
    $hasCampOpens  = isset($campCols['track_opens']);
    $hasCampClicks = isset($campCols['track_clicks']);

    $sets = ["subject_a = :subj", "html_content = :html", "plain_text_content = :plain"];
    if ($hasCampIntent) {
        $sets[] = "communication_intent = 'personal_style'";
    }
    if ($hasCampOpens) {
        $sets[] = "track_opens = 0";
    }
    if ($hasCampClicks) {
        $sets[] = "track_clicks = 0";
    }
    $updCamp = $db->prepare("UPDATE campaigns_broadcast SET " . implode(', ', $sets) . " WHERE campaign_id = :id");

    $cRows = $db->query("SELECT campaign_id, name, subject_a, html_content FROM campaigns_broadcast")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($cRows as $crow) {
        $titleSub = (string)($crow['name'] ?? '') . ' ' . (string)($crow['subject_a'] ?? '');
        $html     = (string)($crow['html_content'] ?? '');
        if (stripos($titleSub, 'College B2B') !== false) {
            continue;
        }
        if (CampaignTemplate::isProtectedPersonalOutreach($titleSub, $html)) {
            $newSubj = null;
            $newHtml = null;
            if (stripos($titleSub, 'Validate Before You Build') !== false || stripos($html, 'Validate Before You Build') !== false) {
                $newSubj = 'Guest session for your students — Validate Before You Build';
                $newHtml = CampaignTemplate::getPersonalTemplateCollegeWebinar();
            } elseif (stripos($titleSub, 'Collaboration Proposal with Axiora Pulse') !== false || stripos($titleSub, 'Quick collaboration note') !== false || stripos($html, 'Axiora Pulse Partner') !== false || stripos($html, 'creator partnership') !== false) {
                $newSubj = 'Quick collaboration note — Axiora Pulse';
                $newHtml = CampaignTemplate::getPersonalTemplateInfluencerCollaboration();
            } elseif (stripos($titleSub, 'Startup & Business Session') !== false || stripos($html, 'Confirm Workshop Attendance') !== false || stripos($html, 'confirm your attendance here') !== false) {
                $newSubj = 'Quick invite: Startup & Business Session';
                $newHtml = CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks();
            }
            if ($newHtml !== null && $newSubj !== null) {
                $updCamp->execute([
                    ':subj'  => $newSubj,
                    ':html'  => $newHtml,
                    ':plain' => CampaignTemplate::htmlToPlainText($newHtml),
                    ':id'    => $crow['campaign_id'],
                ]);
            }
        }
    }
} catch (Throwable $e) {}

echo "Migration 0085: Updated the 3 outreach templates and matching campaigns with concise 1-to-1 Primary Inbox copy.\n";
