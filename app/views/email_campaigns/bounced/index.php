<?php
// Raptor CRM - Bounced Emails Directory View
$sum = $summary ?? ['total_bounced' => 0, 'hard_bounce' => 0, 'soft_bounce_repeat' => 0];
$role = $_SESSION['user_role'] ?? '';
$isSuperAdmin = in_array($role, ['admin', 'ceo'], true);
?>
<div class="container-fluid px-0">
    <!-- Header -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold mb-1 text-danger"><i class="fa-solid fa-envelope-circle-xmark me-2"></i>Bounced Emails</h3>
            <p class="text-secondary small mb-0">Dedicated list of permanently undeliverable and repeated bounce addresses automatically blocked from all future campaigns.</p>
        </div>
        <div class="d-flex gap-2">
            <?php
                $exportQs = http_build_query(array_filter([
                    'route'       => 'email_campaigns/bouncedExport',
                    'search'      => $filters['search'] ?? '',
                    'bounce_type' => $filters['bounce_type'] ?? '',
                    'campaign_id' => !empty($filters['campaign_id']) ? (int)$filters['campaign_id'] : null,
                ]));
            ?>
            <a href="index.php?<?php echo htmlspecialchars($exportQs); ?>" class="btn btn-outline-primary btn-sm px-3">
                <i class="fa-solid fa-file-csv me-1"></i>Export Bounced CSV
            </a>
            <a href="index.php?route=email_campaigns/suppressions" class="btn btn-outline-secondary btn-sm px-3">
                <i class="fa-solid fa-ban me-1"></i>All Suppressions
            </a>
        </div>
    </div>

    <!-- Unified Sub-navigation Tabs -->
    <?php require __DIR__ . '/../_nav.php'; ?>

    <!-- Flash Messages -->
    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show border-0 shadow-sm" role="alert">
            <i class="fa-solid fa-circle-check me-2"></i><?php echo htmlspecialchars((string)$_SESSION['flash_success']); unset($_SESSION['flash_success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm" role="alert">
            <i class="fa-solid fa-triangle-exclamation me-2"></i><?php echo htmlspecialchars((string)$_SESSION['flash_error']); unset($_SESSION['flash_error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Summary Tiles -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card border-0 shadow-sm border-start border-4 border-danger">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold">TOTAL BOUNCED EMAILS</div>
                    <div class="fs-3 fw-bold text-danger"><?php echo number_format((int)$sum['total_bounced']); ?></div>
                    <div class="small text-muted">Automatically excluded before every launch</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm border-start border-4 border-dark">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold">HARD BOUNCES (PERMANENT)</div>
                    <div class="fs-3 fw-bold text-dark"><?php echo number_format((int)$sum['hard_bounce']); ?></div>
                    <div class="small text-muted">Non-existent inbox, dead domain, or rejected</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card border-0 shadow-sm border-start border-4 border-warning">
                <div class="card-body py-3">
                    <div class="text-muted small fw-semibold">REPEATED SOFT BOUNCES</div>
                    <div class="fs-3 fw-bold text-warning-emphasis"><?php echo number_format((int)$sum['soft_bounce_repeat']); ?></div>
                    <div class="small text-muted">Full mailbox or repeated temporary failure</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter Toolbar -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-3">
            <form method="GET" action="index.php" class="row g-2 align-items-center">
                <input type="hidden" name="route" value="email_campaigns/bounced">
                <div class="col-md-4">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-transparent border-end-0"><i class="fa-solid fa-magnifying-glass text-muted"></i></span>
                        <input type="text" name="search" class="form-control form-control-sm border-start-0" placeholder="Search bounced email or reason..." value="<?php echo htmlspecialchars((string)($filters['search'] ?? '')); ?>">
                    </div>
                </div>
                <div class="col-md-3">
                    <select name="bounce_type" class="form-select form-select-sm">
                        <option value="">All Bounce Types</option>
                        <option value="hard_bounce" <?php echo (($filters['bounce_type'] ?? '') === 'hard_bounce') ? 'selected' : ''; ?>>Hard Bounce (Permanent)</option>
                        <option value="soft_bounce_repeat" <?php echo (($filters['bounce_type'] ?? '') === 'soft_bounce_repeat') ? 'selected' : ''; ?>>Repeated Soft Bounce</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <select name="campaign_id" class="form-select form-select-sm">
                        <option value="">All Source Campaigns</option>
                        <?php foreach (($campaigns ?? []) as $campOpt): ?>
                            <option value="<?php echo (int)$campOpt->campaign_id; ?>" <?php echo ((int)($filters['campaign_id'] ?? 0) === (int)$campOpt->campaign_id) ? 'selected' : ''; ?>>
                                #<?php echo (int)$campOpt->campaign_id; ?> &mdash; <?php echo htmlspecialchars((string)$campOpt->name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-flex gap-1">
                    <button type="submit" class="btn btn-sm btn-primary w-100">Filter</button>
                    <a href="index.php?route=email_campaigns/bounced" class="btn btn-sm btn-outline-secondary" title="Reset Filters"><i class="fa-solid fa-arrow-rotate-left"></i></a>
                </div>
            </form>
        </div>
    </div>

    <!-- Bounced Emails Table -->
    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr class="small text-uppercase text-secondary">
                        <th>Bounced Email</th>
                        <th>Contact / Company</th>
                        <th>Bounce Type</th>
                        <th>Source Campaign</th>
                        <th>Diagnostic / Reason</th>
                        <th>Bounced At</th>
                        <th class="text-end">Protection</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bounced)): ?>
                        <tr>
                            <td colspan="7" class="text-center py-5 text-muted">
                                <i class="fa-solid fa-circle-check fs-2 mb-2 text-success d-block"></i>
                                No bounced email addresses match the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($bounced as $b): ?>
                            <?php
                                $cName = trim((string)($b->first_name ?? '') . ' ' . (string)($b->last_name ?? ''));
                                $isHard = (($b->reason ?? '') === 'hard_bounce');
                                $tsLabel = !empty($b->created_at) ? htmlspecialchars((string)$b->created_at) : '--';
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark"><?php echo htmlspecialchars((string)$b->email); ?></div>
                                </td>
                                <td class="small">
                                    <?php if ($cName !== '' || !empty($b->company_name)): ?>
                                        <div class="fw-medium text-dark"><?php echo htmlspecialchars($cName ?: '--'); ?></div>
                                        <?php if (!empty($b->company_name)): ?>
                                            <div class="text-muted"><?php echo htmlspecialchars((string)$b->company_name); ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted">--</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?php echo $isHard ? 'bg-danger-subtle text-danger border border-danger-subtle' : 'bg-warning-subtle text-warning border border-warning-subtle'; ?>">
                                        <?php echo $isHard ? 'Hard Bounce' : 'Soft Bounce (3+)'; ?>
                                    </span>
                                </td>
                                <td class="small">
                                    <?php if (!empty($b->source_campaign_id)): ?>
                                        <a href="index.php?route=email_campaigns/analytics&campaign_id=<?php echo (int)$b->source_campaign_id; ?>" class="text-decoration-none">
                                            <?php echo htmlspecialchars((string)($b->campaign_name ?: ('Campaign #' . (int)$b->source_campaign_id))); ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">AWS SES Sync</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-muted" style="max-width: 280px;">
                                    <?php echo htmlspecialchars((string)($b->notes ?: 'Permanent delivery failure recorded by AWS SES')); ?>
                                </td>
                                <td class="small text-muted"><?php echo $tsLabel; ?></td>
                                <td class="text-end">
                                    <div class="d-inline-flex align-items-center gap-1">
                                        <span class="badge bg-secondary-subtle text-secondary border" title="Automatically blocked from all future campaigns">Blocked</span>
                                        <?php if ($isSuperAdmin): ?>
                                            <form method="POST" action="index.php?route=email_campaigns/suppressionRemove" class="d-inline" onsubmit="return confirm('Restore <?php echo htmlspecialchars((string)$b->email, ENT_QUOTES); ?>? Only do this if you verified the mailbox is now valid.');">
                                                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
                                                <input type="hidden" name="email" value="<?php echo htmlspecialchars((string)$b->email); ?>">
                                                <input type="hidden" name="return_to" value="bounced">
                                                <button type="submit" class="btn btn-outline-secondary btn-sm py-0 px-2" title="Restore Email">
                                                    <i class="fa-solid fa-rotate-left"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if (($total_pages ?? 1) > 1): ?>
            <div class="card-footer bg-white d-flex justify-content-between align-items-center py-2">
                <div class="small text-muted">Showing <?php echo count($bounced); ?> of <?php echo number_format((int)$total_count); ?> bounced emails</div>
                <nav>
                    <ul class="pagination pagination-sm mb-0">
                        <?php
                            $baseQs = array_filter([
                                'route'       => 'email_campaigns/bounced',
                                'search'      => $filters['search'] ?? '',
                                'bounce_type' => $filters['bounce_type'] ?? '',
                                'campaign_id' => !empty($filters['campaign_id']) ? (int)$filters['campaign_id'] : null,
                            ]);
                        ?>
                        <?php for ($p = 1; $p <= min(15, (int)$total_pages); $p++): ?>
                            <li class="page-item <?php echo ((int)$current_page === $p) ? 'active' : ''; ?>">
                                <a class="page-link" href="index.php?<?php echo htmlspecialchars(http_build_query($baseQs + ['page' => $p])); ?>"><?php echo $p; ?></a>
                            </li>
                        <?php endfor; ?>
                    </ul>
                </nav>
            </div>
        <?php endif; ?>
    </div>
</div>
