<?php
/**
 * Migration 0083: Restore Ultra-Clean Primary-Inbox HTML for the 3 Personal Outreach Emails
 *
 * Keeps strict Times New Roman typography, fluid auto-wrap, and clean <strong> emphasis
 * WITHOUT embedded <style> stylesheets, !important flags, -webkit-text-size-adjust,
 * or repeated inline style attributes on every paragraph (which trigger Gmail Promotions).
 * Also repairs any existing custom templates or active/draft broadcasts matching ONLY those
 * 3 emails so they dispatch with communication_intent = 'personal_style', tracking off,
 * and zero bulk promotional footers/headers.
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

$hasTplIntent = isset($tplCols['communication_intent']);
$hasTplHash   = isset($tplCols['content_sha256']);
$hasCampIntent = isset($campCols['communication_intent']);
$hasCampTrackOpens = isset($campCols['track_opens']);
$hasCampTrackClicks = isset($campCols['track_clicks']);

$targets = [
    [
        'name' => 'College Webinar Proposal (Validate Before You Build)',
        'subject' => '90% of Startups Fail — Help Your Students Validate Before They Build',
        'html' => CampaignTemplate::getPersonalTemplateCollegeWebinar(),
    ],
    [
        'name' => 'Influencer & Creator Collaboration Proposal (Axiora Pulse)',
        'subject' => 'Collaboration Proposal with Axiora Pulse | Create Impact & Build Recurring Revenue',
        'html' => CampaignTemplate::getPersonalTemplateInfluencerCollaboration(),
    ],
    [
        'name' => 'Workshop Registration Invitation (Startup & Business Workshop)',
        'subject' => 'Personal Invitation: Startup & Business Session — From Idea Validation to Scale',
        'html' => CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks(),
    ],
];

$canonicalNames = [];
foreach ($targets as $t) {
    $canonicalNames[] = $t['name'];
    $plain = CampaignTemplate::htmlToPlainText($t['html']);
    $cHash = hash('sha256', (string)json_encode([
        'name' => $t['name'],
        'category' => 'personal',
        'subject' => $t['subject'],
        'html' => $t['html'],
        'plain' => $plain,
        'intent' => 'personal_style',
    ]));

    $chk = $db->prepare("SELECT template_id FROM campaign_templates WHERE name = :name LIMIT 1");
    $chk->execute([':name' => $t['name']]);
    $existing = $chk->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        $sql = "UPDATE campaign_templates SET
                html_content = :html,
                plain_text_content = :plain,
                subject_default = :subj"
             . ($hasTplIntent ? ", communication_intent = 'personal_style'" : "")
             . ($hasTplHash ? ", content_sha256 = :chash" : "")
             . " WHERE template_id = :id";
        $params = [
            ':html' => $t['html'],
            ':plain' => $plain,
            ':subj' => $t['subject'],
            ':id' => $existing['template_id'],
        ];
        if ($hasTplHash) {
            $params[':chash'] = $cHash;
        }
        $db->prepare($sql)->execute($params);
    }
}

$stripPromoHtmlBloat = function (string $html): string {
    // Remove embedded <style> stylesheets & mobile text-adjust hacks that trigger Promotions
    $clean = preg_replace('#<style\b[^>]*>.*?</style>#is', '', $html);
    $clean = str_replace([
        'width: 100% !important; ',
        '-webkit-text-size-adjust: 100%; -ms-text-size-adjust: 100%;',
        'max-width: 100%; box-sizing: border-box; ',
        'white-space: normal; ',
    ], '', $clean);
    $clean = preg_replace(
        '/font-family\s*:[^;"\']*(?:Arial|Helvetica|Roboto|Segoe UI|sans-serif|Inter|Poppins|system-ui)[^;"\']*/i',
        "font-family: 'Times New Roman', Times, serif",
        $clean
    );
    // Remove auto-appended promotional unsubscribe footer if present in any saved copy of these 3 emails
    $clean = preg_replace(
        '#<div[^>]*>\s*Axiora Global Solutions,\s*Cyber City,\s*Hyderabad,\s*India\s*\|\s*<a[^>]*>.*?Unsubscribe.*?</a>\s*</div>#is',
        '',
        $clean
    );
    return $clean;
};

// Normalize custom templates matching ONLY the 3 emails
try {
    $customStmt = $db->query("SELECT template_id, name, html_content FROM campaign_templates
                              WHERE (name LIKE '%Webinar Proposal%'
                                 OR name LIKE '%Influencer%'
                                 OR name LIKE '%Creator Collaboration%'
                                 OR name LIKE '%VNK%'
                                 OR name LIKE '%Startup & Business Workshop%')");
    $customRows = $customStmt ? $customStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $updSql = "UPDATE campaign_templates SET html_content = :html, plain_text_content = :plain"
            . ($hasTplIntent ? ", communication_intent = 'personal_style'" : "")
            . " WHERE template_id = :id";
    $updTpl = $db->prepare($updSql);
    foreach ($customRows as $row) {
        if (in_array($row['name'], $canonicalNames, true)) {
            continue;
        }
        $orig = (string)($row['html_content'] ?? '');
        if ($orig === '') {
            continue;
        }
        $clean = $stripPromoHtmlBloat($orig);
        $updTpl->execute([
            ':html' => $clean,
            ':plain' => CampaignTemplate::htmlToPlainText($clean),
            ':id' => $row['template_id'],
        ]);
    }
} catch (Throwable $e) {}

// Repair active/queued/draft campaigns matching ONLY these 3 emails so retries/launches dispatch as clean 1-to-1 personal_style
try {
    $cStmt = $db->query("SELECT campaign_id, name, subject_a, html_content, status FROM campaigns_broadcast");
    $cRows = $cStmt ? $cStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $sets = ["html_content = :html", "plain_text_content = :plain"];
    if ($hasCampIntent) {
        $sets[] = "communication_intent = 'personal_style'";
    }
    if ($hasCampTrackOpens) {
        $sets[] = "track_opens = 0";
    }
    if ($hasCampTrackClicks) {
        $sets[] = "track_clicks = 0";
    }
    $updCamp = $db->prepare("UPDATE campaigns_broadcast SET " . implode(', ', $sets) . " WHERE campaign_id = :id");

    foreach ($cRows as $crow) {
        $titleSub = (string)($crow['name'] ?? '') . ' ' . (string)($crow['subject_a'] ?? '');
        $html = (string)($crow['html_content'] ?? '');
        if (stripos($titleSub, 'College B2B') !== false) {
            continue;
        }
        if (CampaignTemplate::isProtectedPersonalOutreach($titleSub, $html)) {
            // If matches one of the 3 canonical subjects closely, swap to exact clean canonical HTML; else strip bloat
            if (stripos($titleSub, 'Validate Before You Build') !== false || stripos($html, 'Validate Before You Build') !== false) {
                $cleanHtml = CampaignTemplate::getPersonalTemplateCollegeWebinar();
            } elseif (stripos($titleSub, 'Collaboration Proposal with Axiora Pulse') !== false || stripos($html, 'As an Axiora Pulse Partner') !== false) {
                $cleanHtml = CampaignTemplate::getPersonalTemplateInfluencerCollaboration();
            } else {
                $cleanHtml = $stripPromoHtmlBloat($html);
            }
            $updCamp->execute([
                ':html' => $cleanHtml,
                ':plain' => CampaignTemplate::htmlToPlainText($cleanHtml),
                ':id' => $crow['campaign_id'],
            ]);
        }
    }
} catch (Throwable $e) {}

echo "Migration 0083: Restored clean minimal Times New Roman HTML and forced personal_style delivery for the 3 outreach emails.\n";
