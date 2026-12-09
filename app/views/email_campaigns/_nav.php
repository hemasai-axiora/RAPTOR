<?php
/**
 * Shared Email Marketing Sub-Navigation Tabs
 * Keeps tab order, labels, and active highlighting 100% consistent across all Marketing pages.
 */
$navActiveTab = $active_tab ?? '';
$navRoute = $_GET['route'] ?? '';
if ($navActiveTab === '' && $navRoute !== '') {
    if (strpos($navRoute, 'email_campaigns/template') === 0) {
        $navActiveTab = 'email_campaigns_templates';
    } elseif (strpos($navRoute, 'email_campaigns/contact') === 0 || strpos($navRoute, 'email_campaigns/import') === 0) {
        $navActiveTab = 'email_campaigns_contacts';
    } elseif (strpos($navRoute, 'email_campaigns/list') === 0) {
        $navActiveTab = 'email_campaigns_lists';
    } elseif (strpos($navRoute, 'email_campaigns/segment') === 0) {
        $navActiveTab = 'email_campaigns_segments';
    } elseif (strpos($navRoute, 'email_campaigns/bounced') === 0) {
        $navActiveTab = 'email_campaigns_bounced';
    } elseif (strpos($navRoute, 'email_campaigns/suppression') === 0) {
        $navActiveTab = 'email_campaigns_suppressions';
    } elseif (strpos($navRoute, 'email_campaigns/domain') === 0 || $navRoute === 'email_campaigns/deliverabilityGuidance' || $navRoute === 'email_campaigns/healthReport') {
        $navActiveTab = 'email_campaigns_domains';
    } elseif (strpos($navRoute, 'email_campaigns/analytic') === 0 || strpos($navRoute, 'email_campaigns/alert') === 0 || strpos($navRoute, 'email_campaigns/audit') === 0) {
        $navActiveTab = 'email_campaigns_analytics';
    } elseif (strpos($navRoute, 'email_campaigns/') === 0) {
        $navActiveTab = 'email_campaigns_broadcasts';
    }
}

$isDomainsTab = in_array($navActiveTab, ['email_campaigns_domains', 'email_campaigns_guidance', 'email_campaigns_health'], true);
$isAnalyticsTab = in_array($navActiveTab, ['email_campaigns_analytics', 'email_campaigns_alerts'], true);
?>
<ul class="nav nav-pills mb-4 gap-2 border-bottom pb-3 flex-wrap" id="marketing-module-nav">
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $navActiveTab === 'email_campaigns_broadcasts' ? 'active' : 'text-secondary'; ?>" href="index.php?route=email_campaigns/campaigns">
            <i class="fa-solid fa-paper-plane me-1"></i>Campaigns<?php echo ($navActiveTab === 'email_campaigns_broadcasts' && isset($total_count)) ? ' (' . number_format((int)$total_count) . ')' : ''; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $navActiveTab === 'email_campaigns_templates' ? 'active' : 'text-secondary'; ?>" href="index.php?route=email_campaigns/templates">
            <i class="fa-solid fa-file-code me-1"></i>Templates<?php echo ($navActiveTab === 'email_campaigns_templates' && isset($templates) && is_array($templates)) ? ' (' . count($templates) . ')' : ''; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $navActiveTab === 'email_campaigns_contacts' ? 'active' : 'text-secondary'; ?>" href="index.php?route=email_campaigns/contacts">
            <i class="fa-solid fa-users me-1"></i>Contacts<?php echo ($navActiveTab === 'email_campaigns_contacts' && isset($total_count)) ? ' (' . number_format((int)$total_count) . ')' : ''; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $navActiveTab === 'email_campaigns_lists' ? 'active' : 'text-secondary'; ?>" href="index.php?route=email_campaigns/lists">
            <i class="fa-solid fa-layer-group me-1"></i>Contact Lists<?php echo ($navActiveTab === 'email_campaigns_lists' && isset($lists) && is_array($lists)) ? ' (' . count($lists) . ')' : ''; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $navActiveTab === 'email_campaigns_segments' ? 'active' : 'text-secondary'; ?>" href="index.php?route=email_campaigns/segments">
            <i class="fa-solid fa-filter me-1"></i>Segments<?php echo ($navActiveTab === 'email_campaigns_segments' && isset($segments) && is_array($segments)) ? ' (' . count($segments) . ')' : ''; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $isDomainsTab ? 'active' : 'text-secondary'; ?>" href="index.php?route=email_campaigns/domains">
            <i class="fa-solid fa-shield-halved me-1"></i>Domains &amp; DNS
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $isAnalyticsTab ? 'active' : 'text-secondary'; ?>" href="index.php?route=email_campaigns/analytics">
            <i class="fa-solid fa-chart-pie me-1"></i>Analytics &amp; Health
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $navActiveTab === 'email_campaigns_bounced' ? 'active bg-danger text-white' : 'text-danger'; ?>" href="index.php?route=email_campaigns/bounced">
            <i class="fa-solid fa-envelope-circle-xmark me-1"></i>Bounced Emails<?php echo ($navActiveTab === 'email_campaigns_bounced' && isset($total_count)) ? ' (' . number_format((int)$total_count) . ')' : ''; ?>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link fw-medium rounded-pill px-3 py-2 <?php echo $navActiveTab === 'email_campaigns_suppressions' ? 'active bg-danger text-white' : 'text-danger'; ?>" href="index.php?route=email_campaigns/suppressions">
            <i class="fa-solid fa-ban me-1"></i>Global Suppression<?php echo ($navActiveTab === 'email_campaigns_suppressions' && isset($total_count)) ? ' (' . number_format((int)$total_count) . ')' : ''; ?>
        </a>
    </li>
</ul>
