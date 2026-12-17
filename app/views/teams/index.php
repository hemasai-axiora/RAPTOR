<?php $csrf = $_SESSION['csrf_token']; ?>

<?php
if (!function_exists('renderOrgTree')) {
    function orgNodeInitials(string $name): string {
        $parts = preg_split('/\s+/', trim($name));
        $init = '';
        foreach ($parts as $p) {
            if ($p !== '') {
                $init .= strtoupper(mb_substr($p, 0, 1));
            }
            if (strlen($init) >= 2) break;
        }
        return $init ?: 'U';
    }

    function renderOrgTree($nodes, int $depth = 0, bool $isLeafStack = false) {
        $isEditor = (($_SESSION['user_role'] ?? '') === 'admin' || ($_SESSION['user_role'] ?? '') === 'ceo');
        $ulClass = $isLeafStack ? ' class="org-leaf-stack"' : '';
        echo '<ul' . $ulClass . '>';
        foreach ($nodes as $node) {
            $hasChildren = !empty($node->children);
            $childrenAreLeaves = false;
            if ($hasChildren) {
                $childrenAreLeaves = true;
                foreach ($node->children as $ch) {
                    if (!empty($ch->children)) {
                        $childrenAreLeaves = false;
                        break;
                    }
                }
            }

            $roleLower = strtolower((string)($node->role_name ?? 'employee'));
            $isExec = ($depth === 0 && in_array($roleLower, ['ceo', 'admin'], true));
            $initials = htmlspecialchars(orgNodeInitials((string)$node->name));
            $empId = !empty($node->employee_code) ? htmlspecialchars($node->employee_code) : 'N/A';
            $jobOrRole = !empty($node->job_title) ? htmlspecialchars($node->job_title) : strtoupper(htmlspecialchars($node->role_name));
            $badgeLabel = !empty($node->team_name)
                ? htmlspecialchars($node->team_name)
                : ($isExec ? 'EXECUTIVE LEADERSHIP' : strtoupper(htmlspecialchars($node->role_name)));

            $cardClasses = 'org-node org-card-modern position-relative';
            if ($isExec) $cardClasses .= ' org-card-exec';
            if ($isLeafStack) $cardClasses .= ' org-card-leaf';
            if ($isEditor) $cardClasses .= ' draggable-node drop-zone';

            $dragAttributes = $isEditor
                ? ' draggable="true" class="' . $cardClasses . '" data-user-id="' . (int)$node->user_id . '" data-user-name="' . htmlspecialchars($node->name) . '" data-manager-id="' . (int)($node->reporting_manager_id ?? 0) . '" data-team-id="' . (int)($node->team_id ?? 0) . '"'
                : ' class="' . $cardClasses . '"';

            $editButton = $isEditor
                ? '<button class="btn btn-sm btn-link p-0 text-secondary position-absolute edit-hierarchy-btn" style="top: 8px; right: 8px; z-index: 10;" data-user-id="' . (int)$node->user_id . '" data-user-name="' . htmlspecialchars($node->name) . '" data-manager-id="' . (int)($node->reporting_manager_id ?? 0) . '" data-team-id="' . (int)($node->team_id ?? 0) . '" title="Edit Hierarchy"><i class="fa-solid fa-pencil"></i></button>'
                : '';

            echo '<li>';
            echo '<div' . $dragAttributes . '>';
            echo $editButton;

            $avatarCircleClass = $isLeafStack ? 'org-init-circle org-init-leaf' : ('org-init-circle ' . ($isExec ? 'org-init-exec' : 'org-init-mgr'));
            $avatarHtml = !empty($node->profile_photo)
                ? '<img src="index.php?route=file/show&key=' . urlencode($node->profile_photo) . '" alt="' . htmlspecialchars($node->name) . '" class="' . $avatarCircleClass . '" style="object-fit: cover; padding: 0;">'
                : '<div class="' . $avatarCircleClass . '">' . $initials . '</div>';

            if ($isLeafStack) {
                echo '  <div class="org-leaf-row">';
                echo '    ' . $avatarHtml;
                echo '    <div class="text-start overflow-hidden">';
                echo '      <div class="org-node-name fw-bold text-truncate">' . htmlspecialchars($node->name) . '</div>';
                echo '      <div class="org-node-sub text-truncate">' . $jobOrRole . ' &middot; ' . $empId . '</div>';
                echo '    </div>';
                echo '  </div>';
            } else {
                $reportCount = $hasChildren ? count($node->children) : 0;
                $reportLabel = ($depth === 0)
                    ? ($reportCount . ' Direct ' . ($reportCount === 1 ? 'Division' : 'Divisions'))
                    : ($reportCount . ' ' . ($reportCount === 1 ? 'Report' : 'Reports'));
                echo '  <div class="org-card-top">';
                echo '    ' . $avatarHtml;
                echo '    <div class="text-start overflow-hidden flex-grow-1">';
                echo '      <span class="org-badge ' . ($isExec ? 'org-badge-exec' : 'org-badge-mgr') . '">' . $badgeLabel . '</span>';
                echo '      <div class="org-node-name fw-bold mt-1 text-truncate">' . htmlspecialchars($node->name) . '</div>';
                echo '      <div class="org-node-sub text-truncate">' . $jobOrRole . ' &middot; ID: ' . $empId . '</div>';
                echo '    </div>';
                echo '  </div>';
                echo '  <div class="org-card-foot">';
                echo '    <span class="org-report-pill"><i class="fa-solid fa-users me-1"></i>' . $reportLabel . '</span>';
                if ($hasChildren) {
                    echo '    <button type="button" class="org-toggle-btn btn btn-sm btn-outline-primary border-0 rounded-circle p-0" title="Minimize / Expand Sub-tree" style="width: 24px; height: 24px; line-height: 22px; font-size: 0.7rem; background: var(--primary-soft);"><i class="fa-solid fa-minus"></i></button>';
                }
                echo '  </div>';
            }

            echo '</div>';
            if ($hasChildren) {
                renderOrgTree($node->children, $depth + 1, $childrenAreLeaves);
            }
            echo '</li>';
        }
        echo '</ul>';
    }
}
?>
<style>
/* CSS for Org Chart / Tree */
.org-tree-wrapper {
    width: 100%;
    overflow-x: auto;
    padding: 30px 10px;
    background: var(--surface-soft);
    border-radius: 12px;
    border: 1px solid var(--border-color);
}
.org-tree {
    display: inline-block;
    min-width: 100%;
    text-align: center;
}
.org-tree ul {
    padding-top: 20px; 
    position: relative;
    transition: all 0.5s;
    display: flex;
    justify-content: center;
}
.org-tree li {
    float: left; 
    text-align: center;
    list-style-type: none;
    position: relative;
    padding: 20px 8px 0 8px;
    transition: all 0.5s;
}
/* Connector lines */
.org-tree li::before, .org-tree li::after {
    content: '';
    position: absolute; 
    top: 0; 
    right: 50%;
    border-top: 2px solid var(--border-strong);
    width: 50%; 
    height: 20px;
}
.org-tree li::after {
    right: auto; 
    left: 50%;
    border-left: 2px solid var(--border-strong);
}
.org-tree li:only-child::after, .org-tree li:only-child::before {
    display: none;
}
.org-tree li:only-child { 
    padding-top: 0;
}
.org-tree li:first-child::before, .org-tree li:last-child::after {
    border: 0 none;
}
.org-tree li:last-child::before {
    border-right: 2px solid var(--border-strong);
    border-radius: 0 5px 0 0;
}
.org-tree li:first-child::after {
    border-radius: 5px 0 0 0;
}
.org-tree ul ul::before {
    content: '';
    position: absolute; 
    top: 0; 
    left: 50%;
    border-left: 2px solid var(--border-strong);
    width: 0; 
    height: 20px;
}
/* Modern Org Chart Cards & Stacked Direct Reports (no call/mail/profile buttons) */
.org-card-modern { width: 250px; min-width: 220px; max-width: 270px; padding: 12px 14px; border-radius: 12px; background: var(--panel-dark); border: 1px solid var(--border-color); box-shadow: var(--shadow-soft); text-align: left; }
.org-card-exec { border: 2px solid #2563eb; background: rgba(37, 99, 235, 0.08); }
.org-card-top { display: flex; align-items: center; gap: 10px; padding-right: 16px; }
.org-init-circle { width: 38px; height: 38px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 0.85rem; flex-shrink: 0; }
.org-init-exec { background: #2563eb; color: #fff; }
.org-init-mgr { background: #64748b; color: #fff; }
.org-init-leaf { width: 32px; height: 32px; font-size: 0.76rem; background: rgba(37, 99, 235, 0.14); color: #2563eb; }
.org-badge { display: inline-block; font-size: 0.65rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; letter-spacing: 0.3px; }
.org-badge-exec { background: #2563eb; color: #fff; }
.org-badge-mgr { background: rgba(14, 165, 233, 0.16); color: #0284c7; }
.org-node-name { font-size: 0.88rem; color: var(--text-primary); }
.org-node-sub { font-size: 0.72rem; color: var(--text-secondary); }
.org-card-foot { display: flex; align-items: center; justify-content: space-between; margin-top: 10px; padding-top: 8px; border-top: 1px solid var(--border-color); }
.org-report-pill { font-size: 0.72rem; font-weight: 600; color: var(--text-secondary); background: var(--surface-soft); padding: 2px 8px; border-radius: 6px; }
.org-tree li.node-collapsed > ul { display: none !important; }
.org-tree ul.org-leaf-stack { display: grid; grid-template-columns: repeat(2, minmax(200px, 1fr)); gap: 10px; padding-top: 16px; max-width: 500px; margin: 0 auto; }
.org-tree ul.org-leaf-stack:has(> li:only-child) { grid-template-columns: minmax(220px, 260px); justify-content: center; }
.org-tree ul.org-leaf-stack > li { float: none; padding: 0; width: 100%; display: flex; justify-content: center; }
.org-tree ul.org-leaf-stack > li::before, .org-tree ul.org-leaf-stack > li::after { display: none !important; }
.org-card-leaf { width: 100% !important; min-width: 200px; max-width: 250px; padding: 8px 12px !important; }
.org-leaf-row { display: flex; align-items: center; gap: 10px; padding-right: 14px; }

/* Auto-Grid mode: wraps large teams into responsive grids so all profiles fit on screen */
.org-tree.org-auto-grid {
    display: block;
    width: 100%;
    text-align: center;
}
.org-tree.org-auto-grid > ul {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    align-items: flex-start;
    gap: 20px 16px;
    padding: 0;
    margin: 0;
}
.org-tree.org-auto-grid > ul > li {
    float: none;
    flex: 1 1 280px;
    max-width: 100%;
    padding: 8px;
}
.org-tree.org-auto-grid ul ul {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 12px;
    padding: 18px 0 0 0;
    margin: 0 auto;
    width: 100%;
}
.org-tree.org-auto-grid ul ul > li {
    float: none;
    padding: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
}
.org-tree.org-auto-grid li::before,
.org-tree.org-auto-grid li::after {
    display: none;
}
.org-tree.org-auto-grid ul ul::before {
    height: 16px;
}
.org-tree.org-auto-grid .org-node {
    width: 100%;
    min-width: 145px;
    max-width: 210px;
    padding: 10px 12px;
}

/* Node styling */
.org-node {
    border: 1px solid var(--border-color);
    padding: 12px 18px;
    text-decoration: none;
    color: var(--text-primary);
    display: inline-block;
    border-radius: 12px;
    background-color: var(--panel-dark);
    box-shadow: var(--shadow-soft);
    transition: all 0.25s ease-in-out;
    min-width: 150px;
    text-align: center;
}
.org-node:hover {
    background: var(--surface-muted);
    border-color: var(--primary);
    transform: translateY(-4px);
    box-shadow: var(--shadow-hover);
}
.org-node-avatar {
    width: 42px;
    height: 42px;
    background: var(--surface-soft);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto 8px auto;
    border: 1px solid var(--border-color);
}
.draggable-node {
    cursor: grab;
}
.draggable-node:active {
    cursor: grabbing;
}
.dragging {
    opacity: 0.4;
    border: 2px dashed var(--primary) !important;
}
.drag-over {
    border: 2px dashed var(--success) !important;
    background: rgba(46, 196, 182, 0.05) !important;
    transform: scale(1.05);
}
/* Fullscreen / Maximize view styling */
.pulse-card.tree-fullscreen {
    position: fixed !important;
    top: 0 !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 0 !important;
    width: 100vw !important;
    height: 100vh !important;
    z-index: 99999 !important;
    border-radius: 0 !important;
    margin: 0 !important;
    overflow-y: auto !important;
    background-color: var(--panel-dark) !important;
    padding: 1.75rem !important;
}
.pulse-card.tree-fullscreen .org-tree-wrapper {
    max-height: calc(100vh - 120px) !important;
    min-height: calc(100vh - 140px) !important;
}
.org-toggle-btn {
    transition: transform 0.2s ease, background-color 0.2s ease;
}
.org-toggle-btn:hover {
    transform: scale(1.15);
}
</style>

<?php if (!empty($_SESSION['team_error'])): ?>
    <div class="alert alert-danger border-0 shadow mb-3" style="background: rgba(220, 53, 69, 0.15); color: #e63946;">
        <i class="fa-solid fa-triangle-exclamation me-2"></i> <?php echo $_SESSION['team_error']; unset($_SESSION['team_error']); ?>
    </div>
<?php endif; ?>
<?php if (!empty($_SESSION['team_success'])): ?>
    <div class="alert alert-success border-0 shadow mb-3" style="background: rgba(25, 135, 84, 0.15); color: #2ec4b6;">
        <i class="fa-solid fa-circle-check me-2"></i> <?php echo $_SESSION['team_success']; unset($_SESSION['team_success']); ?>
    </div>
<?php endif; ?>

<!-- Section tabs -->
<ul class="nav nav-pills mb-3 gap-2" id="orgTabs" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="pill" data-bs-target="#tab-teams" type="button"><i class="fa-solid fa-people-group me-2"></i>Teams</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-hierarchy" type="button"><i class="fa-solid fa-sitemap me-2"></i>Hierarchy Tree</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-branches" type="button"><i class="fa-solid fa-building me-2"></i>Branches</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-territories" type="button"><i class="fa-solid fa-map-location-dot me-2"></i>Territories</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tab-geofences" type="button"><i class="fa-solid fa-location-crosshairs me-2"></i>Geofences</button></li>
</ul>

<div class="tab-content">
    <!-- ===================== HIERARCHY TREE ===================== -->
    <div class="tab-pane fade" id="tab-hierarchy">
        <div class="pulse-card" id="tree-card">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-4">
                <div>
                    <h4 class="text-white mb-1">Organization Hierarchy Tree</h4>
                    <p class="text-secondary small mb-0">Visualize organizational reporting structure. Use controls to zoom, minimize, or maximize view.</p>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <input type="search" id="tree-node-search" class="form-control form-control-sm" placeholder="Search employee..." style="width: 190px;" aria-label="Search employee in tree">
                    <div class="btn-group btn-group-sm me-1" role="group" aria-label="Zoom Controls">
                        <button type="button" class="btn btn-outline-secondary" id="btn-tree-zoom-out" title="Zoom Out"><i class="fa-solid fa-minus"></i></button>
                        <button type="button" class="btn btn-outline-secondary disabled fw-semibold text-primary" id="tree-zoom-val" style="min-width: 50px;">100%</button>
                        <button type="button" class="btn btn-outline-secondary" id="btn-tree-zoom-in" title="Zoom In"><i class="fa-solid fa-plus"></i></button>
                        <button type="button" class="btn btn-outline-secondary" id="btn-tree-zoom-reset" title="Reset Zoom"><i class="fa-solid fa-rotate-left"></i></button>
                    </div>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-tree-fit" title="Fit All Profiles in One Screen"><i class="fa-solid fa-compress me-1"></i> Fit Screen</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm active" id="btn-tree-grid-toggle" title="Toggle Auto-Grid / Classic Tree"><i class="fa-solid fa-grip me-1"></i> Auto Grid</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-tree-expand-all" title="Expand All Nodes"><i class="fa-solid fa-folder-open me-1"></i> Expand All</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btn-tree-collapse-all" title="Minimize All Sub-nodes"><i class="fa-solid fa-folder me-1"></i> Minimize All</button>
                    <button type="button" class="btn btn-primary btn-sm" id="btn-tree-fullscreen" style="background: var(--primary); border: none;" title="Maximize / Minimize View"><i class="fa-solid fa-expand me-1"></i> Maximize</button>
                </div>
            </div>
            <div class="org-tree-wrapper">
                <div class="org-tree org-auto-grid">
                    <?php renderOrgTree($hierarchy_tree); ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ===================== TEAMS ===================== -->
    <div class="tab-pane fade show active" id="tab-teams">
        <div class="pulse-card">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-4">
                <h4 class="text-white mb-0">Teams</h4>
                <div class="d-flex gap-2">
                    <button class="btn btn-outline-light btn-sm" data-bs-toggle="modal" data-bs-target="#assignModal"><i class="fa-solid fa-user-plus me-2"></i>Assign Member</button>
                    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addTeamModal" style="background: var(--primary); border: none;"><i class="fa-solid fa-plus me-2"></i>New Team</button>
                </div>
            </div>

            <div class="table-scroll">
                <table class="table table-dark table-hover align-middle table-stack">
                    <thead>
                        <tr class="text-secondary">
                            <th>Team</th><th>Leader</th><th>Manager</th><th>Branch</th><th>Territory</th><th>Members</th><th>Status</th><th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($teams)): ?>
                        <tr><td colspan="8" class="text-center text-secondary py-4">No teams yet. Create your first team.</td></tr>
                    <?php else: foreach ($teams as $t): ?>
                        <tr>
                            <td data-label="Team" class="text-white fw-semibold"><?php echo htmlspecialchars($t->name); ?></td>
                            <td data-label="Leader"><?php echo htmlspecialchars($t->leader_name ?? '—'); ?></td>
                            <td data-label="Manager"><?php echo htmlspecialchars($t->manager_name ?? '—'); ?></td>
                            <td data-label="Branch"><?php echo htmlspecialchars($t->branch_name ?? '—'); ?></td>
                            <td data-label="Territory"><?php echo htmlspecialchars($t->territory_name ?? '—'); ?></td>
                            <td data-label="Members">
                                <button class="badge bg-info-subtle text-info border border-info-subtle btn-view-members"
                                    style="cursor: pointer; background: transparent; text-align: left;"
                                    data-team-name="<?php echo htmlspecialchars($t->name); ?>"
                                    data-bs-toggle="modal" data-bs-target="#teamMembersModal">
                                    <?php echo (int) $t->member_count; ?>
                                </button>
                            </td>
                            <td data-label="Status"><span class="badge bg-<?php echo $t->status === 'active' ? 'success' : 'danger'; ?>-subtle text-<?php echo $t->status === 'active' ? 'success' : 'danger'; ?>"><?php echo strtoupper($t->status); ?></span></td>
                            <td data-label="Actions" class="text-end">
                                <div class="d-inline-flex gap-2">
                                    <button class="btn btn-outline-info btn-sm btn-edit-team"
                                        data-id="<?php echo $t->team_id; ?>"
                                        data-name="<?php echo htmlspecialchars($t->name); ?>"
                                        data-leader="<?php echo (int) $t->team_leader_user_id; ?>"
                                        data-manager="<?php echo (int) $t->manager_user_id; ?>"
                                        data-branch="<?php echo (int) $t->branch_id; ?>"
                                        data-territory="<?php echo (int) $t->territory_id; ?>"
                                        data-status="<?php echo $t->status; ?>"
                                        data-bs-toggle="modal" data-bs-target="#editTeamModal"><i class="fa-solid fa-pen"></i></button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="pulse-card mt-4">
            <h4 class="text-white mb-4"><?php echo $_SESSION['user_role'] === 'manager' ? 'My Team Members' : 'Assigned Team Members'; ?></h4>
            <div class="table-scroll">
                <table class="table table-dark table-hover align-middle table-stack">
                    <thead>
                        <tr class="text-secondary">
                            <th>Employee</th>
                            <th>Email</th>
                            <th>Assigned Team</th>
                            <th>Reporting Manager</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($team_members)): ?>
                        <tr><td colspan="4" class="text-center text-secondary py-4">No team members assigned yet.</td></tr>
                    <?php else: foreach ($team_members as $m): ?>
                        <tr>
                            <td data-label="Employee" class="text-white fw-semibold"><?php echo htmlspecialchars($m->name); ?></td>
                            <td data-label="Email"><?php echo htmlspecialchars($m->email); ?></td>
                            <td data-label="Assigned Team">
                                <?php if ($m->team_name): ?>
                                    <span class="badge bg-primary-subtle text-primary"><?php echo htmlspecialchars($m->team_name); ?></span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-subtle text-secondary">No Team</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Reporting Manager"><?php echo htmlspecialchars($m->manager_name ?? '—'); ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ===================== BRANCHES ===================== -->
    <div class="tab-pane fade" id="tab-branches">
        <div class="row g-3">
            <div class="col-12 col-lg-8">
                <div class="pulse-card">
                    <h4 class="text-white mb-4">Branches</h4>
                    <div class="table-scroll">
                        <table class="table table-dark table-hover align-middle table-stack">
                            <thead><tr class="text-secondary"><th>Name</th><th>Address</th><th>Coordinates</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                            <tbody>
                            <?php if (empty($branches)): ?>
                                <tr><td colspan="5" class="text-center text-secondary py-4">No branches yet.</td></tr>
                            <?php else: foreach ($branches as $b): ?>
                                <tr>
                                    <td data-label="Name" class="text-white fw-semibold"><?php echo htmlspecialchars($b->name); ?></td>
                                    <td data-label="Address"><?php echo htmlspecialchars($b->address ?? '—'); ?></td>
                                    <td data-label="Coordinates" class="font-monospace small"><?php echo ($b->lat !== null) ? htmlspecialchars($b->lat . ', ' . $b->lng) : '—'; ?></td>
                                    <td data-label="Status"><span class="badge bg-<?php echo $b->status === 'active' ? 'success' : 'danger'; ?>-subtle text-<?php echo $b->status === 'active' ? 'success' : 'danger'; ?>"><?php echo strtoupper($b->status); ?></span></td>
                                    <td data-label="Actions" class="text-end">
                                        <span class="badge bg-secondary-subtle text-secondary" title="Deletion is disabled by governance policy">No delete</span>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-4">
                <div class="pulse-card">
                    <h5 class="text-white mb-3">Add Branch</h5>
                    <form action="index.php?route=teams/addBranch" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <div class="mb-3"><label class="form-label text-secondary">Name *</label><input name="name" required class="form-control bg-dark border-secondary text-white"></div>
                        <div class="mb-3"><label class="form-label text-secondary">Address</label><textarea name="address" rows="2" class="form-control bg-dark border-secondary text-white"></textarea></div>
                        <div class="row g-2 mb-3">
                            <div class="col"><label class="form-label text-secondary">Latitude</label><input name="lat" type="number" step="any" class="form-control bg-dark border-secondary text-white"></div>
                            <div class="col"><label class="form-label text-secondary">Longitude</label><input name="lng" type="number" step="any" class="form-control bg-dark border-secondary text-white"></div>
                        </div>
                        <button class="btn btn-primary w-100" style="background: var(--primary); border: none;">Save Branch</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- ===================== TERRITORIES ===================== -->
    <div class="tab-pane fade" id="tab-territories">
        <div class="row g-3">
            <div class="col-12 col-lg-8">
                <div class="pulse-card">
                    <h4 class="text-white mb-4">Territories</h4>
                    <div class="table-scroll">
                        <table class="table table-dark table-hover align-middle table-stack">
                            <thead><tr class="text-secondary"><th>Name</th><th>Description</th><th>Status</th><th class="text-end">Actions</th></tr></thead>
                            <tbody>
                            <?php if (empty($territories)): ?>
                                <tr><td colspan="4" class="text-center text-secondary py-4">No territories yet.</td></tr>
                            <?php else: foreach ($territories as $tr): ?>
                                <tr>
                                    <td data-label="Name" class="text-white fw-semibold"><?php echo htmlspecialchars($tr->name); ?></td>
                                    <td data-label="Description"><?php echo htmlspecialchars($tr->description ?? '—'); ?></td>
                                    <td data-label="Status"><span class="badge bg-<?php echo $tr->status === 'active' ? 'success' : 'danger'; ?>-subtle text-<?php echo $tr->status === 'active' ? 'success' : 'danger'; ?>"><?php echo strtoupper($tr->status); ?></span></td>
                                    <td data-label="Actions" class="text-end">
                                        <span class="badge bg-secondary-subtle text-secondary" title="Deletion is disabled by governance policy">No delete</span>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-4">
                <div class="pulse-card">
                    <h5 class="text-white mb-3">Add Territory</h5>
                    <form action="index.php?route=teams/addTerritory" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <div class="mb-3"><label class="form-label text-secondary">Name *</label><input name="name" required class="form-control bg-dark border-secondary text-white"></div>
                        <div class="mb-3"><label class="form-label text-secondary">Description</label><textarea name="description" rows="2" class="form-control bg-dark border-secondary text-white"></textarea></div>
                        <button class="btn btn-primary w-100" style="background: var(--primary); border: none;">Save Territory</button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- ===================== GEOFENCES ===================== -->
    <div class="tab-pane fade" id="tab-geofences">
        <div class="pulse-card mb-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h5 class="text-white mb-1">Geofence Enforcement</h5>
                    <p class="text-secondary small mb-0">When ON, check-ins outside every active office fence are flagged and sent for approval.</p>
                </div>
                <form action="index.php?route=teams/toggleGeofence" method="POST" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                    <input type="hidden" name="enabled" value="<?php echo $geofence_enabled ? '0' : '1'; ?>">
                    <span class="badge bg-<?php echo $geofence_enabled ? 'success' : 'secondary'; ?>-subtle text-<?php echo $geofence_enabled ? 'success' : 'secondary'; ?>">
                        <?php echo $geofence_enabled ? 'ENABLED' : 'DISABLED'; ?>
                    </span>
                    <button class="btn btn-sm btn-outline-<?php echo $geofence_enabled ? 'danger' : 'success'; ?>">
                        Turn <?php echo $geofence_enabled ? 'Off' : 'On'; ?>
                    </button>
                </form>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-12 col-lg-8">
                <div class="pulse-card">
                    <h4 class="text-white mb-4">Office Geofences</h4>
                    <div class="table-scroll">
                        <table class="table table-dark table-hover align-middle table-stack">
                            <thead><tr class="text-secondary"><th>Name</th><th>Type</th><th>Center</th><th>Radius</th><th>Active</th><th class="text-end">Actions</th></tr></thead>
                            <tbody>
                            <?php if (empty($geofences)): ?>
                                <tr><td colspan="6" class="text-center text-secondary py-4">No geofences defined.</td></tr>
                            <?php else: foreach ($geofences as $g): ?>
                                <tr>
                                    <td data-label="Name" class="text-white fw-semibold"><?php echo htmlspecialchars($g->name); ?></td>
                                    <td data-label="Type"><span class="badge bg-info-subtle text-info"><?php echo strtoupper($g->type); ?></span></td>
                                    <td data-label="Center" class="font-monospace small"><?php echo htmlspecialchars($g->center_lat . ', ' . $g->center_lng); ?></td>
                                    <td data-label="Radius"><?php echo (int)$g->radius_m; ?> m</td>
                                    <td data-label="Active"><span class="badge bg-<?php echo $g->active ? 'success' : 'secondary'; ?>-subtle text-<?php echo $g->active ? 'success' : 'secondary'; ?>"><?php echo $g->active ? 'YES' : 'NO'; ?></span></td>
                                    <td data-label="Actions" class="text-end">
                                        <span class="badge bg-secondary-subtle text-secondary" title="Deletion is disabled by governance policy">No delete</span>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-4">
                <div class="pulse-card">
                    <h5 class="text-white mb-3">Add Geofence</h5>
                    <form action="index.php?route=teams/addGeofence" method="POST">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <div class="mb-3"><label class="form-label text-secondary">Name *</label><input name="name" required class="form-control bg-dark border-secondary text-white" placeholder="Head Office"></div>
                        <div class="mb-3"><label class="form-label text-secondary">Type</label>
                            <select name="type" class="form-select bg-dark border-secondary text-white">
                                <option value="office">Office</option><option value="client">Client</option><option value="territory">Territory</option>
                            </select>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col"><label class="form-label text-secondary">Latitude *</label><input name="center_lat" type="number" step="any" required class="form-control bg-dark border-secondary text-white"></div>
                            <div class="col"><label class="form-label text-secondary">Longitude *</label><input name="center_lng" type="number" step="any" required class="form-control bg-dark border-secondary text-white"></div>
                        </div>
                        <div class="mb-3"><label class="form-label text-secondary">Radius (m)</label><input name="radius_m" type="number" value="200" class="form-control bg-dark border-secondary text-white"></div>
                        <button class="btn btn-primary w-100" style="background: var(--primary); border: none;">Save Geofence</button>
                        <p class="text-secondary small mt-2 mb-0"><i class="fa-solid fa-circle-info me-1"></i>Tip: open the office in Google/OpenStreetMap and copy the lat, lng.</p>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ===================== MODALS ===================== -->
<?php
// Reusable option renderers
function leaderOptions($leaders, $selected = 0) {
    foreach ($leaders as $l) {
        $sel = ((int)$selected === (int)$l->user_id) ? 'selected' : '';
        echo '<option value="' . (int)$l->user_id . '" ' . $sel . '>' . htmlspecialchars($l->name) . ' (' . htmlspecialchars($l->role_name) . ')</option>';
    }
}
function branchOptions($branches, $selected = 0) {
    foreach ($branches as $b) {
        $sel = ((int)$selected === (int)$b->branch_id) ? 'selected' : '';
        echo '<option value="' . (int)$b->branch_id . '" ' . $sel . '>' . htmlspecialchars($b->name) . '</option>';
    }
}
function territoryOptions($territories, $selected = 0) {
    foreach ($territories as $t) {
        $sel = ((int)$selected === (int)$t->territory_id) ? 'selected' : '';
        echo '<option value="' . (int)$t->territory_id . '" ' . $sel . '>' . htmlspecialchars($t->name) . '</option>';
    }
}
?>

<!-- Add Team -->
<div class="modal fade" id="addTeamModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content bg-dark text-white border-secondary">
    <div class="modal-header border-secondary"><h5 class="modal-title">New Team</h5><button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
    <form action="index.php?route=teams/add" method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
        <div class="modal-body">
            <div class="mb-3"><label class="form-label text-secondary">Team Name *</label><input name="name" required class="form-control bg-dark border-secondary text-white"></div>
            <div class="mb-3"><label class="form-label text-secondary">Team Leader</label><select name="team_leader_user_id" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php leaderOptions($leaders); ?></select></div>
            <div class="mb-3"><label class="form-label text-secondary">Manager</label><select name="manager_user_id" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php leaderOptions($leaders); ?></select></div>
            <div class="mb-3"><label class="form-label text-secondary">Branch</label><select name="branch_id" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php branchOptions($branches); ?></select></div>
            <div class="mb-3"><label class="form-label text-secondary">Territory</label><select name="territory_id" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php territoryOptions($territories); ?></select></div>
        </div>
        <div class="modal-footer border-secondary"><button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" style="background: var(--primary); border: none;">Create</button></div>
    </form>
</div></div></div>

<!-- Edit Team -->
<div class="modal fade" id="editTeamModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content bg-dark text-white border-secondary">
    <div class="modal-header border-secondary"><h5 class="modal-title">Edit Team</h5><button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
    <form action="index.php?route=teams/edit" method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
        <input type="hidden" name="team_id" id="et_id">
        <div class="modal-body">
            <div class="mb-3"><label class="form-label text-secondary">Team Name *</label><input name="name" id="et_name" required class="form-control bg-dark border-secondary text-white"></div>
            <div class="mb-3"><label class="form-label text-secondary">Team Leader</label><select name="team_leader_user_id" id="et_leader" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php leaderOptions($leaders); ?></select></div>
            <div class="mb-3"><label class="form-label text-secondary">Manager</label><select name="manager_user_id" id="et_manager" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php leaderOptions($leaders); ?></select></div>
            <div class="mb-3"><label class="form-label text-secondary">Branch</label><select name="branch_id" id="et_branch" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php branchOptions($branches); ?></select></div>
            <div class="mb-3"><label class="form-label text-secondary">Territory</label><select name="territory_id" id="et_territory" class="form-select bg-dark border-secondary text-white"><option value="">—</option><?php territoryOptions($territories); ?></select></div>
            <div class="mb-3"><label class="form-label text-secondary">Status</label><select name="status" id="et_status" class="form-select bg-dark border-secondary text-white"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
        </div>
        <div class="modal-footer border-secondary"><button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" style="background: var(--primary); border: none;">Save</button></div>
    </form>
</div></div></div>

<!-- Assign Member -->
<div class="modal fade" id="assignModal" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content bg-dark text-white border-secondary">
    <div class="modal-header border-secondary"><h5 class="modal-title">Assign Employee to Team</h5><button class="btn-close btn-close-white" data-bs-dismiss="modal"></button></div>
    <form action="index.php?route=teams/assign" method="POST">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
        <div class="modal-body">
            <div class="mb-3"><label class="form-label text-secondary">Employee *</label>
                <select name="user_id" id="assign_user_id" required class="form-select bg-dark border-secondary text-white raptor-searchable">
                    <option value="">-- Select --</option>
                    <?php foreach ($salespersons as $sp): ?><option value="<?php echo (int)$sp->user_id; ?>"><?php echo htmlspecialchars($sp->name); ?></option><?php endforeach; ?>
                </select>
                <?php if (empty($salespersons)): ?><small class="text-warning">No employee users yet. Create them in Employee Management first.</small><?php endif; ?>
            </div>
            <div class="mb-3"><label class="form-label text-secondary">Team *</label>
                <select name="team_id" required class="form-select bg-dark border-secondary text-white">
                    <option value="">-- Select --</option>
                    <option value="remove">-- No Team / Remove from Team --</option>
                    <?php foreach ($teams as $t): ?><option value="<?php echo (int)$t->team_id; ?>"><?php echo htmlspecialchars($t->name); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3"><label class="form-label text-secondary">Reporting Manager</label>
                <select name="reporting_manager_id" id="assign_mgr_id" class="form-select bg-dark border-secondary text-white raptor-searchable"><option value="">—</option><?php leaderOptions($leaders); ?></select>
            </div>
        </div>
        <div class="modal-footer border-secondary"><button type="button" class="btn btn-outline-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" style="background: var(--primary); border: none;">Assign</button></div>
    </form>
</div></div></div>

<!-- View Team Members Modal -->
<div class="modal fade" id="teamMembersModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content bg-dark text-white border-secondary">
            <div class="modal-header border-secondary">
                <h5 class="modal-title" id="teamMembersModalLabel">Team Members</h5>
                <button class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="table-responsive">
                    <table class="table table-dark table-hover align-middle">
                        <thead>
                            <tr class="text-secondary">
                                <th>Name</th>
                                <th>Email</th>
                                <th>Reporting Manager</th>
                            </tr>
                        </thead>
                        <tbody id="team-members-list">
                            <!-- Populated dynamically -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(function () {
    $('.btn-edit-team').on('click', function () {
        $('#et_id').val($(this).data('id'));
        $('#et_name').val($(this).data('name'));
        $('#et_leader').val(String($(this).data('leader')) === '0' ? '' : $(this).data('leader'));
        $('#et_manager').val(String($(this).data('manager')) === '0' ? '' : $(this).data('manager'));
        $('#et_branch').val(String($(this).data('branch')) === '0' ? '' : $(this).data('branch'));
        $('#et_territory').val(String($(this).data('territory')) === '0' ? '' : $(this).data('territory'));
        $('#et_status').val($(this).data('status'));
    });

    const teamMembers = <?php echo json_encode($team_members); ?>;
    
    $('.btn-view-members').on('click', function () {
        const teamName = $(this).data('team-name');
        $('#teamMembersModalLabel').text('Members of ' + teamName);
        const tbody = $('#team-members-list');
        tbody.empty();
        
        const members = teamMembers.filter(m => m.team_name === teamName);
        if (members.length === 0) {
            tbody.append('<tr><td colspan="3" class="text-center text-secondary py-3">No members in this team.</td></tr>');
        } else {
            members.forEach(m => {
                tbody.append(
                    '<tr>' +
                    '<td class="text-white fw-semibold">' + $('<div>').text(m.name).html() + '</td>' +
                    '<td>' + $('<div>').text(m.email).html() + '</td>' +
                    '<td>' + $('<div>').text(m.manager_name || '—').html() + '</td>' +
                    '</tr>'
                );
            });
        }
    });

    // --- Edit Hierarchy Modal Population & Submission ---
    let ehModal = null;
    if (document.getElementById('editNodeHierarchyModal')) {
        ehModal = new bootstrap.Modal(document.getElementById('editNodeHierarchyModal'));
    }

    $('.edit-hierarchy-btn').on('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        
        const userId = $(this).data('user-id');
        const userName = $(this).data('user-name');
        const managerId = $(this).data('manager-id');
        const teamId = $(this).data('team-id');
        
        $('#eh_user_id').val(userId);
        $('#eh_user_name').val(userName);
        
        // Disable option for self in reporting manager select
        $('#eh_manager_id option').prop('disabled', false);
        $('#eh_manager_id option[value="' + userId + '"]').prop('disabled', true);
        
        $('#eh_manager_id').val(managerId);
        $('#eh_team_id').val(teamId);
        $('#eh-error-msg').hide();
        
        if (ehModal) ehModal.show();
    });

    // Hierarchy Tree live employee search + scroll to match
    $('#tree-node-search').on('input', function () {
        var q = ($(this).val() || '').toLowerCase().trim();
        var firstMatch = null;
        $('.org-tree .org-node-card, .org-tree .draggable-node').each(function () {
            $(this).css('outline', '');
            if (q === '') return;
            var txt = ($(this).text() || '').toLowerCase();
            if (txt.indexOf(q) !== -1) {
                $(this).css('outline', '2px solid #2563eb');
                $(this).parents('ul').show();
                if (!firstMatch) firstMatch = this;
            }
        });
        if (firstMatch) {
            firstMatch.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
        }
    });

    // Restore active tab from URL hash (e.g. #tab-hierarchy)
    if (window.location.hash) {
        var hashBtn = document.querySelector('[data-bs-target="' + window.location.hash + '"]');
        if (hashBtn) { new bootstrap.Tab(hashBtn).show(); }
    }

    $(document).on('submit', '#edit-hierarchy-form', function (e) {
        e.preventDefault();
        const btn = $('#btn-save-hierarchy').prop('disabled', true).text('Saving…');
        const fd = new FormData(this);
        
        fetch('index.php?route=teams/updateHierarchy', {
            method: 'POST',
            body: fd
        })
        .then(r => r.json())
        .then(d => {
            if (d.success) {
                if (ehModal) ehModal.hide();
                window.location.href = 'index.php?route=teams/index#tab-hierarchy';
                window.location.reload();
            } else {
                $('#eh-error-msg').text(d.message).show();
                btn.prop('disabled', false).text('Save Changes');
            }
        })
        .catch(() => {
            $('#eh-error-msg').text('Network error.').show();
            btn.prop('disabled', false).text('Save Changes');
        });
    });

    // --- Drag & Drop Hierarchy Handling ---
    let draggedNode = null;

    $('.draggable-node').on('dragstart', function (e) {
        draggedNode = this;
        $(this).addClass('dragging');
        e.originalEvent.dataTransfer.setData('text/plain', $(this).data('user-id'));
        e.originalEvent.dataTransfer.effectAllowed = 'move';
    });

    $('.draggable-node').on('dragend', function () {
        $(this).removeClass('dragging');
        $('.draggable-node').removeClass('drag-over');
        draggedNode = null;
    });

    $('.drop-zone').on('dragover', function (e) {
        e.preventDefault();
        const targetUserId = $(this).data('user-id');
        const draggedUserId = draggedNode ? $(draggedNode).data('user-id') : null;
        
        if (targetUserId === draggedUserId) return;
        
        $(this).addClass('drag-over');
        e.originalEvent.dataTransfer.dropEffect = 'move';
    });

    $('.drop-zone').on('dragleave', function () {
        $(this).removeClass('drag-over');
    });

    $('.drop-zone').on('drop', function (e) {
        e.preventDefault();
        $(this).removeClass('drag-over');
        
        const targetUserId = $(this).data('user-id');
        const draggedUserId = parseInt(e.originalEvent.dataTransfer.getData('text/plain'), 10);
        
        if (!draggedUserId || draggedUserId === targetUserId) return;
        
        const draggedName = $(draggedNode).data('user-name');
        const targetName = $(this).data('user-name');
        
        if (confirm('Change reporting manager of ' + draggedName + ' to ' + targetName + '?')) {
            const fd = new FormData();
            fd.append('csrf_token', '<?php echo $_SESSION['csrf_token']; ?>');
            fd.append('user_id', draggedUserId);
            fd.append('manager_id', targetUserId);
            fd.append('team_id', $(draggedNode).data('team-id'));
            
            fetch('index.php?route=teams/updateHierarchy', {
                method: 'POST',
                body: fd
            })
            .then(r => r.json())
            .then(d => {
                if (d.success) {
                    window.location.href = 'index.php?route=teams/index#tab-hierarchy';
                    window.location.reload();
                } else {
                    alert(d.message);
                }
            })
            .catch(() => {
                alert('Network error while saving hierarchy.');
            });
        }
    });

    // --- Hierarchy Tree Maximize / Minimize & Zoom Controls ---
    $(document).on('click', '.org-toggle-btn', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        var $node = $btn.closest('li');
        var $subList = $node.children('ul');

        if (!$node.hasClass('node-collapsed')) {
            $node.addClass('node-collapsed');
            $subList.hide();
            $btn.html('<i class="fa-solid fa-plus"></i>').attr('title', 'Expand Sub-tree');
        } else {
            $node.removeClass('node-collapsed');
            $subList.css('display', '');
            $btn.html('<i class="fa-solid fa-minus"></i>').attr('title', 'Minimize Sub-tree');
        }
    });

    $('#btn-tree-expand-all').on('click', function() {
        $('.org-tree li').removeClass('node-collapsed');
        $('.org-tree ul').css('display', '');
        $('.org-toggle-btn').html('<i class="fa-solid fa-minus"></i>').attr('title', 'Minimize Sub-tree');
    });

    $('#btn-tree-collapse-all').on('click', function() {
        $('.org-tree ul ul').each(function() {
            $(this).hide();
            var $li = $(this).parent('li');
            $li.addClass('node-collapsed');
            $li.find('> .org-node .org-toggle-btn').html('<i class="fa-solid fa-plus"></i>').attr('title', 'Expand Sub-tree');
        });
    });

    var treeScale = 1.0;
    function applyTreeScale(scale) {
        treeScale = Math.min(2.0, Math.max(0.4, scale));
        $('.org-tree').css({
            'transform': 'scale(' + treeScale + ')',
            'transform-origin': 'top center',
            'transition': 'transform 0.2s ease-in-out'
        });
        $('#tree-zoom-val').text(Math.round(treeScale * 100) + '%');
    }

    $('#btn-tree-zoom-in').on('click', function() { applyTreeScale(treeScale + 0.15); });
    $('#btn-tree-zoom-out').on('click', function() { applyTreeScale(treeScale - 0.15); });
    $('#btn-tree-zoom-reset').on('click', function() { applyTreeScale(1.0); });

    function fitTreeToScreen() {
        var $wrap = $('.org-tree-wrapper');
        var $tree = $('.org-tree');
        if (!$wrap.length || !$tree.length) return;
        $tree.css({ 'transform': 'scale(1)' });
        var availW = Math.max(300, $wrap.innerWidth() - 24);
        var treeW = Math.max(1, $tree[0].scrollWidth);
        var scale = Math.min(1.0, Math.max(0.4, availW / treeW));
        applyTreeScale(scale);
    }

    $('#btn-tree-fit').on('click', fitTreeToScreen);
    $('#btn-tree-grid-toggle').on('click', function() {
        var $tree = $('.org-tree');
        $tree.toggleClass('org-auto-grid');
        $(this).toggleClass('active', $tree.hasClass('org-auto-grid'));
        applyTreeScale(1.0);
    });

    $('#btn-tree-fullscreen').on('click', function() {
        var $card = $('#tree-card');
        if ($card.hasClass('tree-fullscreen')) {
            $card.removeClass('tree-fullscreen');
            $('body').css('overflow', '');
            $(this).html('<i class="fa-solid fa-expand me-1"></i> Maximize').attr('title', 'Maximize View');
        } else {
            $card.addClass('tree-fullscreen');
            $('body').css('overflow', 'hidden');
            $(this).html('<i class="fa-solid fa-compress me-1"></i> Minimize').attr('title', 'Minimize View');
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape' && $('#tree-card').hasClass('tree-fullscreen')) {
            $('#tree-card').removeClass('tree-fullscreen');
            $('body').css('overflow', '');
            $('#btn-tree-fullscreen').html('<i class="fa-solid fa-expand me-1"></i> Maximize').attr('title', 'Maximize View');
        }
    });
});
</script>

<?php
$dbConn = Database::getInstance()->getConnection();
// Fetch active users for reporting selection
$allUsersStmt = $dbConn->query("SELECT u.user_id, u.name, r.role_name FROM users u JOIN roles r ON u.role_id = r.role_id WHERE u.status = 'active' ORDER BY u.name ASC");
$allUsers = $allUsersStmt->fetchAll(PDO::FETCH_OBJ);

// Fetch active teams
$allTeamsStmt = $dbConn->query("SELECT team_id, name FROM teams WHERE status = 'active' ORDER BY name ASC");
$allTeams = $allTeamsStmt->fetchAll(PDO::FETCH_OBJ);
?>

<!-- Edit Node Hierarchy Modal -->
<div class="modal fade" id="editNodeHierarchyModal" tabindex="-1" aria-labelledby="editNodeHierarchyModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content text-white border-0 shadow-lg" style="background: var(--panel-dark); border-radius: 16px; border: 1px solid var(--border-color) !important;">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold text-white" id="editNodeHierarchyModalLabel"><i class="fa-solid fa-sitemap me-2 text-primary"></i>Edit Employee Hierarchy</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="edit-hierarchy-form" method="POST" action="index.php?route=teams/updateHierarchy">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <input type="hidden" id="eh_user_id" name="user_id">
                
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label text-secondary small fw-bold text-uppercase">Employee Name</label>
                        <input type="text" id="eh_user_name" class="form-control bg-dark text-white border-secondary shadow-none" readonly style="border-radius: 8px;">
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-secondary small fw-bold text-uppercase">Reporting Manager</label>
                        <select id="eh_manager_id" name="manager_id" class="form-select bg-dark text-white border-secondary shadow-none raptor-searchable" style="border-radius: 8px;">
                            <option value="0">— None (Top Level) —</option>
                            <?php foreach ($allUsers as $u): ?>
                                <option value="<?php echo $u->user_id; ?>"><?php echo htmlspecialchars($u->name); ?> (<?php echo strtoupper($u->role_name); ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text text-muted small mt-1">Select the person this employee reports to directly.</div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label text-secondary small fw-bold text-uppercase">Assign to Team</label>
                        <select id="eh_team_id" name="team_id" class="form-select bg-dark text-white border-secondary shadow-none raptor-searchable" style="border-radius: 8px;">
                            <option value="0">— None —</option>
                            <?php foreach ($allTeams as $t): ?>
                                <option value="<?php echo $t->team_id; ?>"><?php echo htmlspecialchars($t->name); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text text-muted small mt-1">Assign this employee to a specific sales team.</div>
                    </div>
                    
                    <div id="eh-error-msg" class="text-danger small mt-2" style="display: none;"></div>
                </div>
                
                <div class="modal-footer border-0 pt-0 justify-content-end gap-2">
                    <button type="button" class="btn btn-outline-secondary px-4 py-2 border-0 shadow-none" data-bs-dismiss="modal" style="border-radius: 8px;">Cancel</button>
                    <button type="submit" id="btn-save-hierarchy" class="btn btn-primary px-4 py-2 border-0 shadow-sm" style="background: var(--primary); border: none; border-radius: 8px;">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

