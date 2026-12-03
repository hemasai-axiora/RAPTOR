<?php
// Raptor CRM - Read-Only Campaign Audit Log View (Gated by analytics_v3_actions_enabled)
$f = $filters ?? [];
$ld = $logs_data ?? ['rows' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
$rows = $ld['rows'] ?? [];
?>
<div class="container-fluid px-0">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
        <div>
            <h3 class="fw-bold mb-1"><i class="fa-solid fa-clipboard-check text-primary me-2"></i>Campaign Audit Log</h3>
            <p class="text-secondary small mb-0">Read-only compliance &amp; action history across campaigns, suppressions, lists, and settings.</p>
        </div>
        <a href="index.php?route=email_campaigns/analytics<?php echo !empty($f['campaign_id']) ? ('&campaign_id=' . (int)$f['campaign_id']) : ''; ?>" class="btn btn-outline-secondary btn-sm">
            <i class="fa-solid fa-arrow-left me-1"></i>Back to Analytics
        </a>
    </div>

    <?php if (!empty($ld['error'])): ?>
        <div class="alert alert-warning small"><?php echo htmlspecialchars((string)$ld['error']); ?></div>
    <?php endif; ?>

    <!-- Filters: Campaign, User, Action, Date Range -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-3">
            <form method="GET" action="index.php" class="row g-2 align-items-end">
                <input type="hidden" name="route" value="email_campaigns/auditLog">
                <div class="col-md-3">
                    <label class="form-label small fw-semibold mb-1">Campaign</label>
                    <select name="campaign_id" class="form-select form-select-sm">
                        <option value="">All Campaigns</option>
                        <?php foreach (($campaigns ?? []) as $camp): ?>
                            <option value="<?php echo (int)$camp->campaign_id; ?>" <?php echo ((int)($f['campaign_id'] ?? 0) === (int)$camp->campaign_id) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars((string)$camp->name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">User</label>
                    <select name="user_id" class="form-select form-select-sm">
                        <option value="">All Users</option>
                        <?php foreach (($users ?? []) as $u): ?>
                            <option value="<?php echo (int)$u['user_id']; ?>" <?php echo ((int)($f['user_id'] ?? 0) === (int)$u['user_id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars((string)$u['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">Action</label>
                    <select name="action" class="form-select form-select-sm">
                        <option value="">All Actions</option>
                        <?php foreach (($actions ?? []) as $act): ?>
                            <option value="<?php echo htmlspecialchars((string)$act); ?>" <?php echo (($f['action'] ?? '') === $act) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars((string)$act); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">From Date</label>
                    <input type="date" name="from_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($f['from_date'] ?? '')); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold mb-1">To Date</label>
                    <input type="date" name="to_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars((string)($f['to_date'] ?? '')); ?>">
                </div>
                <div class="col-md-1 d-grid gap-1">
                    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Audit Records Table -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-primary">Audit Entries (<?php echo number_format((int)$ld['total']); ?>)</h6>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.84rem;">
                <thead class="table-light">
                    <tr>
                        <th>Timestamp (UTC)</th>
                        <th>User</th>
                        <th>Action</th>
                        <th>Campaign</th>
                        <th>Affected</th>
                        <th>Details</th>
                        <th>IP</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="7" class="text-center py-4 text-muted">No audit log entries match your filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td class="small text-muted text-nowrap"><?php echo htmlspecialchars((string)$row['created_at']); ?></td>
                                <td><?php echo htmlspecialchars((string)($row['user_name'] ?? 'System')); ?></td>
                                <td><span class="badge bg-primary-subtle text-primary border"><?php echo htmlspecialchars((string)$row['action']); ?></span></td>
                                <td>
                                    <?php if (!empty($row['campaign_id'])): ?>
                                        <span class="fw-semibold"><?php echo htmlspecialchars((string)($row['campaign_name'] ?? ('#' . $row['campaign_id']))); ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="fw-semibold"><?php echo number_format((int)($row['affected_count'] ?? 0)); ?></td>
                                <td class="small text-muted text-truncate" style="max-width: 280px;" title="<?php echo htmlspecialchars((string)($row['details_json'] ?? '')); ?>">
                                    <?php echo htmlspecialchars((string)($row['details_json'] ?? '—')); ?>
                                </td>
                                <td class="small font-monospace text-muted"><?php echo htmlspecialchars((string)($row['ip_address'] ?? '—')); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ((int)($ld['total_pages'] ?? 1) > 1): ?>
            <div class="card-footer bg-white d-flex justify-content-between align-items-center py-2">
                <span class="small text-muted">Page <?php echo (int)$ld['page']; ?> of <?php echo (int)$ld['total_pages']; ?></span>
                <div class="btn-group btn-group-sm">
                    <?php
                        $curP = (int)$ld['page'];
                        $totP = (int)$ld['total_pages'];
                        $pUrl = static fn(int $p): string => 'index.php?route=email_campaigns/auditLog&page=' . $p
                            . (!empty($f['campaign_id']) ? '&campaign_id=' . (int)$f['campaign_id'] : '')
                            . (!empty($f['user_id']) ? '&user_id=' . (int)$f['user_id'] : '')
                            . (!empty($f['action']) ? '&action=' . urlencode((string)$f['action']) : '')
                            . (!empty($f['from_date']) ? '&from_date=' . urlencode((string)$f['from_date']) : '')
                            . (!empty($f['to_date']) ? '&to_date=' . urlencode((string)$f['to_date']) : '');
                    ?>
                    <a href="<?php echo $pUrl(max(1, $curP - 1)); ?>" class="btn btn-outline-secondary <?php echo $curP <= 1 ? 'disabled' : ''; ?>">Prev</a>
                    <a href="<?php echo $pUrl(min($totP, $curP + 1)); ?>" class="btn btn-outline-secondary <?php echo $curP >= $totP ? 'disabled' : ''; ?>">Next</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
