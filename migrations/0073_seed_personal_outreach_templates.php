<?php
/**
 * Migration 0073: Seed 4 Personal-Style Outreach Email Templates
 *
 * Adds the 4 personal outreach templates requested for Primary Inbox delivery:
 * 1. College Webinar Proposal (Validate Before You Build)
 * 2. College B2B Collaboration Proposal (Axiora Pulse)
 * 3. Influencer & Creator Collaboration Proposal (Axiora Pulse)
 * 4. Workshop Registration Invitation (Startup & Business Workshop)
 *
 * Each template defaults to `communication_intent = 'personal_style'` and clean,
 * unboxed HTML + plain-text alternative with zero promotional footer/banner triggers.
 */

$appRoot = defined('APPROOT') ? APPROOT : (dirname(__DIR__) . '/app');
if (!class_exists('Model') && file_exists($appRoot . '/core/Model.php')) {
    require_once $appRoot . '/core/Model.php';
}
if (!class_exists('CampaignTemplate') && file_exists($appRoot . '/models/CampaignTemplate.php')) {
    require_once $appRoot . '/models/CampaignTemplate.php';
}

$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

// Inspect columns on campaign_templates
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

$templates = CampaignTemplate::getPersonalOutreachTemplates();

foreach ($templates as $tpl) {
    $chk = $db->prepare("SELECT template_id FROM campaign_templates WHERE name = :name LIMIT 1");
    $chk->execute([':name' => $tpl['name']]);
    $existing = $chk->fetch(PDO::FETCH_ASSOC);

    $plain = CampaignTemplate::htmlToPlainText($tpl['html']);
    $cHash = hash('sha256', (string)json_encode([
        'name' => $tpl['name'],
        'category' => $tpl['category'],
        'subject' => $tpl['subject_default'],
        'html' => $tpl['html'],
        'plain' => $plain,
        'intent' => $tpl['intent']
    ]));

    if ($existing) {
        $upSql = "UPDATE campaign_templates SET
                  category = :cat,
                  subject_default = :subj,
                  html_content = :html,
                  plain_text_content = :plain"
               . ($hasIntent ? ", communication_intent = :intent" : "")
               . ($hasCHash ? ", content_sha256 = :chash" : "")
               . " WHERE template_id = :id";
        $params = [
            ':cat' => $tpl['category'],
            ':subj' => $tpl['subject_default'],
            ':html' => $tpl['html'],
            ':plain' => $plain,
            ':id' => $existing['template_id']
        ];
        if ($hasIntent) $params[':intent'] = $tpl['intent'];
        if ($hasCHash) $params[':chash'] = $cHash;
        $db->prepare($upSql)->execute($params);
    } else {
        $insSql = "INSERT INTO campaign_templates
                   (name, category, subject_default, html_content, plain_text_content, is_prebuilt"
                . ($hasIntent ? ", communication_intent" : "")
                . ($hasCHash ? ", content_sha256" : "")
                . ") VALUES (:name, :cat, :subj, :html, :plain, 0"
                . ($hasIntent ? ", :intent" : "")
                . ($hasCHash ? ", :chash" : "")
                . ")";
        $params = [
            ':name' => $tpl['name'],
            ':cat' => $tpl['category'],
            ':subj' => $tpl['subject_default'],
            ':html' => $tpl['html'],
            ':plain' => $plain
        ];
        if ($hasIntent) $params[':intent'] = $tpl['intent'];
        if ($hasCHash) $params[':chash'] = $cHash;
        $db->prepare($insSql)->execute($params);
    }
}

echo "Migration 0073 completed: 4 personal-style outreach templates seeded.\n";
