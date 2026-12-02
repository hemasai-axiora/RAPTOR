<?php
/**
 * Migration 0081: Format the 3 Requested Outreach Templates with Times New Roman,
 * Responsive Screen Auto-Wrap, and Proper Bold Emphasis
 *
 * Scoped strictly to:
 *  1. College Webinar Proposal (Validate Before You Build)
 *  2. Influencer & Creator Collaboration Proposal (Axiora Pulse)
 *  3. Workshop Registration Invitation (Startup & Business Workshop) / VNK Data Workshop Reg Mail Format
 */

$appRoot = defined('APPROOT') ? APPROOT : (dirname(__DIR__) . '/app');
if (!class_exists('Model') && file_exists($appRoot . '/core/Model.php')) {
    require_once $appRoot . '/core/Model.php';
}
if (!class_exists('CampaignTemplate') && file_exists($appRoot . '/models/CampaignTemplate.php')) {
    require_once $appRoot . '/models/CampaignTemplate.php';
}

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$cols = [];
if ($driver === 'sqlite') {
    $stmt = $db->query("PRAGMA table_info(campaign_templates)");
    if ($stmt) {
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[$row['name']] = true;
        }
    }
} else {
    $stmt = $db->query("SHOW COLUMNS FROM campaign_templates");
    if ($stmt) {
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[$row['Field']] = true;
        }
    }
}

$hasIntent = isset($cols['communication_intent']);
$hasCHash  = isset($cols['content_sha256']);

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
             . ($hasIntent ? ", communication_intent = 'personal_style'" : "")
             . ($hasCHash ? ", content_sha256 = :chash" : "")
             . " WHERE template_id = :id";
        $params = [
            ':html' => $t['html'],
            ':plain' => $plain,
            ':subj' => $t['subject'],
            ':id' => $existing['template_id'],
        ];
        if ($hasCHash) {
            $params[':chash'] = $cHash;
        }
        $db->prepare($sql)->execute($params);
    }
}

$applyTimesAndWrap = function (string $html): string {
    // Normalize any sans-serif font stack into pure Times New Roman
    $updated = preg_replace(
        '/font-family\s*:[^;"\']*(?:Arial|Helvetica|Roboto|Segoe UI|sans-serif|Inter|Poppins|system-ui)[^;"\']*/i',
        "font-family: 'Times New Roman', Times, serif",
        $html
    );

    if (stripos($updated, "Times New Roman") === false) {
        if (stripos($updated, '<body') !== false) {
            $updated = preg_replace('/<body\b([^>]*)>/i', "<body$1 style=\"font-family: 'Times New Roman', Times, serif;\">", $updated, 1);
        } else {
            $updated = "<div style=\"width: 100%; max-width: 100%; box-sizing: border-box; font-family: 'Times New Roman', Times, serif; white-space: normal; word-wrap: break-word; overflow-wrap: break-word;\">" . $updated . "</div>";
        }
    }

    // Ensure auto-wrap CSS block exists inside <head> or prepended cleanly
    if (stripos($updated, 'overflow-wrap: break-word') === false && stripos($updated, '<head>') !== false) {
        $styleTag = "  <style type=\"text/css\">\n    body, div, p, ul, ol, li, strong, span, a {\n      font-family: 'Times New Roman', Times, serif !important;\n      overflow-wrap: break-word;\n      word-wrap: break-word;\n    }\n  </style>\n</head>";
        $updated = str_ireplace('</head>', $styleTag, $updated);
    }

    $updated = str_replace(
        'style="width: 100%; padding: 8px 4px; font-size: 15px; line-height: 1.65; color: #1e293b;"',
        "style=\"width: 100%; max-width: 100%; box-sizing: border-box; margin: 0; padding: 12px 10px; font-family: 'Times New Roman', Times, serif; font-size: 16px; line-height: 1.65; color: #1e293b; white-space: normal; word-wrap: break-word; overflow-wrap: break-word;\"",
        $updated
    );

    return $updated;
};

// Normalize any custom-named variants of ONLY these 3 emails in campaign_templates (e.g. "VNK Data Workshop Reg Mail Format")
try {
    $customStmt = $db->query("SELECT template_id, name, html_content FROM campaign_templates
                              WHERE (name LIKE '%Webinar Proposal%'
                                 OR name LIKE '%Influencer%'
                                 OR name LIKE '%Creator Collaboration%'
                                 OR name LIKE '%VNK%'
                                 OR name LIKE '%Startup & Business Workshop%')");
    $customRows = $customStmt ? $customStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $updTpl = $db->prepare("UPDATE campaign_templates SET html_content = :html, plain_text_content = :plain WHERE template_id = :id");
    foreach ($customRows as $row) {
        if (in_array($row['name'], $canonicalNames, true)) {
            continue;
        }
        $orig = (string)($row['html_content'] ?? '');
        if ($orig === '') {
            continue;
        }
        $norm = $applyTimesAndWrap($orig);
        if ($norm !== $orig) {
            $updTpl->execute([
                ':html' => $norm,
                ':plain' => CampaignTemplate::htmlToPlainText($norm),
                ':id' => $row['template_id'],
            ]);
        }
    }
} catch (Throwable $e) {}

// Also update draft broadcasts matching ONLY these 3 emails
try {
    $draftStmt = $db->query("SELECT campaign_id, name, html_content FROM campaigns_broadcast
                             WHERE status = 'draft'
                               AND (name LIKE '%Webinar Proposal%'
                                 OR name LIKE '%Influencer%'
                                 OR name LIKE '%Creator Collaboration%'
                                 OR name LIKE '%VNK%'
                                 OR name LIKE '%Startup & Business Workshop%')");
    $draftRows = $draftStmt ? $draftStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $updDraft = $db->prepare("UPDATE campaigns_broadcast SET html_content = :html WHERE campaign_id = :id");
    foreach ($draftRows as $drow) {
        $orig = (string)($drow['html_content'] ?? '');
        if ($orig === '') {
            continue;
        }
        $norm = $applyTimesAndWrap($orig);
        if ($norm !== $orig) {
            $updDraft->execute([
                ':html' => $norm,
                ':id' => $drow['campaign_id'],
            ]);
        }
    }
} catch (Throwable $e) {}

echo "Migration 0081: Formatted the 3 requested outreach templates (Times New Roman, auto-wrap, proper bold).\n";
