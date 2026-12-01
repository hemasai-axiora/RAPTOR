<?php
/**
 * Migration 0077: Switch All Templates & Saved Campaigns from Mobile-Clamped Width to Fluid Desktop Width
 *
 * Updates all 4 personal outreach templates (and any custom/saved templates) to use fluid
 * full-pane width instead of narrow 640px/600px left-clamped blocks that appear as mobile
 * view on desktop Gmail/webmail screens.
 */

$appRoot = defined('APPROOT') ? APPROOT : (dirname(__DIR__) . '/app');
if (!class_exists('Model') && file_exists($appRoot . '/core/Model.php')) {
    require_once $appRoot . '/core/Model.php';
}
if (!class_exists('CampaignTemplate') && file_exists($appRoot . '/models/CampaignTemplate.php')) {
    require_once $appRoot . '/models/CampaignTemplate.php';
}

// 1. Refresh all 4 canonical Personal-Style templates directly from CampaignTemplate definitions
$personalTemplates = CampaignTemplate::getPersonalOutreachTemplates();
$updPersonal = $db->prepare("UPDATE campaign_templates
                             SET html_content = :html,
                                 plain_text_content = :plain,
                                 subject_default = :subj,
                                 communication_intent = 'personal_style'
                             WHERE name = :name");
foreach ($personalTemplates as $tpl) {
    $updPersonal->execute([
        ':html'  => $tpl['html'],
        ':plain' => CampaignTemplate::htmlToPlainText($tpl['html']),
        ':subj'  => $tpl['subject_default'],
        ':name'  => $tpl['name']
    ]);
}

// 2. Widen all remaining saved templates (corporate prebuilt + custom user templates) cleanly
$rows = $db->query("SELECT template_id, html_content FROM campaign_templates")->fetchAll(PDO::FETCH_ASSOC);
$updCustom = $db->prepare("UPDATE campaign_templates SET html_content = :html WHERE template_id = :id");

$replacements = [
    'max-width: 640px; padding: 16px 8px;' => 'width: 100%; padding: 8px 4px;',
    'max-width:640px;padding:16px 8px;'   => 'width:100%;padding:8px 4px;',
    'max-width: 640px;'                    => 'width: 100%;',
    'max-width:640px;'                     => 'width:100%;',
    'width="600" style="max-width: 600px;' => 'width="100%" style="max-width: 820px;',
    'width="550" style="max-width: 550px;' => 'width="100%" style="max-width: 780px;',
    'style="max-width: 600px; width: 100%; text-align: left; padding: 0 16px;"' => 'style="width: 100%; text-align: left; padding: 0 8px;"',
    'max-width:600px;background-color:#ffffff;' => 'max-width:820px;background-color:#ffffff;'
];

foreach ($rows as $row) {
    $origHtml = (string)($row['html_content'] ?? '');
    if ($origHtml === '') {
        continue;
    }
    $newHtml = strtr($origHtml, $replacements);
    if ($newHtml !== $origHtml) {
        $updCustom->execute([
            ':html' => $newHtml,
            ':id'   => $row['template_id']
        ]);
    }
}

// 3. Also widen existing drafts/campaigns in campaigns_broadcast so re-sending saved campaigns immediately uses desktop fluid width
try {
    $campRows = $db->query("SELECT campaign_id, html_content FROM campaigns_broadcast")->fetchAll(PDO::FETCH_ASSOC);
    $updCamp = $db->prepare("UPDATE campaigns_broadcast SET html_content = :html WHERE campaign_id = :id");
    foreach ($campRows as $crow) {
        $origHtml = (string)($crow['html_content'] ?? '');
        if ($origHtml === '') {
            continue;
        }
        $newHtml = strtr($origHtml, $replacements);
        if ($newHtml !== $origHtml) {
            $updCamp->execute([
                ':html' => $newHtml,
                ':id'   => $crow['campaign_id']
            ]);
        }
    }
} catch (Throwable $t) {
    // Ignore if campaigns_broadcast is unavailable in isolated template test fixtures
}

echo "Migration 0077: Updated all campaign_templates and campaigns_broadcast from narrow mobile clamping to fluid desktop layout.\n";
