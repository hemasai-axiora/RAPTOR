<?php
/**
 * Migration 0078: Add Founders WhatsApp Community Link to Workshop Personal Template
 *
 * Updates the 'Workshop Registration Invitation (Startup & Business Workshop)' template
 * with both the attendance confirmation link and the Founders WhatsApp Community link in
 * clean fluid-desktop conversational paragraphs after Primary Inbox verification of the
 * single-link baseline.
 */

$appRoot = defined('APPROOT') ? APPROOT : (dirname(__DIR__) . '/app');
if (!class_exists('Model') && file_exists($appRoot . '/core/Model.php')) {
    require_once $appRoot . '/core/Model.php';
}
if (!class_exists('CampaignTemplate') && file_exists($appRoot . '/models/CampaignTemplate.php')) {
    require_once $appRoot . '/models/CampaignTemplate.php';
}

$html  = CampaignTemplate::getPersonalTemplateWorkshopInviteWithBothLinks();
$plain = CampaignTemplate::htmlToPlainText($html);
$subj  = 'Personal Invitation: Startup & Business Session — From Idea Validation to Scale';
$name  = 'Workshop Registration Invitation (Startup & Business Workshop)';

$chk = $db->prepare("SELECT template_id FROM campaign_templates WHERE name = :name LIMIT 1");
$chk->execute([':name' => $name]);
$existing = $chk->fetch(PDO::FETCH_ASSOC);

if ($existing) {
    $stmt = $db->prepare("UPDATE campaign_templates
                          SET subject_default = :subj,
                              html_content = :html,
                              plain_text_content = :plain,
                              communication_intent = 'personal_style'
                          WHERE template_id = :id");
    $stmt->execute([
        ':subj' => $subj,
        ':html' => $html,
        ':plain' => $plain,
        ':id' => $existing['template_id']
    ]);
    echo "Migration 0078: Updated Workshop Invitation template (ID {$existing['template_id']}) with both session & WhatsApp links.\n";
} else {
    $stmt = $db->prepare("INSERT INTO campaign_templates
                          (name, category, subject_default, html_content, plain_text_content, communication_intent, is_prebuilt)
                          VALUES (:name, 'personal', :subj, :html, :plain, 'personal_style', 0)");
    $stmt->execute([
        ':name' => $name,
        ':subj' => $subj,
        ':html' => $html,
        ':plain' => $plain
    ]);
    echo "Migration 0078: Inserted dual-link Workshop Invitation template.\n";
}
