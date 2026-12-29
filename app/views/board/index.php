<?php
/**
 * Work Board — Kanban for project / team tasks and individual tasks.
 * Cards, drawer and live updates are rendered by public/assets/js/raptor-workboard.js
 * from the JSON boot payload below; this template is only the shell.
 */
$wbProjectId = $project ? (int) $project->project_id : 0;
$wbTitle = $scope === 'project' ? $project->name : ($scope === 'all' ? 'All issues' : 'My issues');
$wbJson = json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
?>
<link href="<?php echo URLROOT; ?>/assets/css/raptor-workboard.css?v=1.1.0" rel="stylesheet">

<div class="wb wb-hide-backlog" id="wb">
    <!-- Horizontal secondary navigation: views + projects -->
    <nav class="wb-nav" aria-label="Work Board views">
        <div class="wb-nav-group">
            <span class="wb-nav-label">Views</span>
            <a class="wb-nav-item <?php echo $scope === 'mine' ? 'active' : ''; ?>" href="index.php?route=board/index">
                <i class="fa-regular fa-circle-user"></i><span>My issues</span>
            </a>
            <a class="wb-nav-item <?php echo $scope === 'all' ? 'active' : ''; ?>" href="index.php?route=board/index&amp;view=all">
                <i class="fa-solid fa-layer-group"></i><span>All issues</span>
            </a>
        </div>

        <span class="wb-nav-sep" aria-hidden="true"></span>

        <div class="wb-nav-group wb-nav-projects">
            <span class="wb-nav-label">Projects</span>
            <?php foreach ($sidebar as $wbP): ?>
                <?php $wbOpen = max(0, (int) $wbP->task_total - (int) $wbP->task_done); ?>
                <a class="wb-nav-item <?php echo $wbProjectId === (int) $wbP->project_id ? 'active' : ''; ?>"
                   href="index.php?route=board/index&amp;project=<?php echo (int) $wbP->project_id; ?>">
                    <i class="fa-regular fa-folder"></i>
                    <span class="wb-nav-text"><?php echo htmlspecialchars($wbP->name); ?></span>
                    <span class="wb-count" title="Open tasks"><?php echo $wbOpen; ?></span>
                </a>
            <?php endforeach; ?>
            <a class="wb-nav-item wb-nav-muted" href="index.php?route=projects/index"><i class="fa-solid fa-diagram-project"></i><span>All projects</span></a>
            <?php if ($can_create_project): ?>
                <a href="index.php?route=projects/index" class="wb-nav-add" title="New project" aria-label="New project"><i class="fa-solid fa-plus"></i></a>
            <?php endif; ?>
        </div>
    </nav>

    <!-- Board -->
    <section class="wb-main">
        <header class="wb-head">
            <h5>
                <i class="fa-regular <?php echo $scope === 'project' ? 'fa-folder' : 'fa-rectangle-list'; ?>"></i>
                <?php echo htmlspecialchars($wbTitle); ?>
            </h5>
            <?php if ($scope === 'project' && !empty($project->team_name)): ?>
                <span class="wb-team-chip"><i class="fa-solid fa-people-group"></i> <?php echo htmlspecialchars($project->team_name); ?></span>
            <?php endif; ?>
            <span class="wb-live" id="wb-live" title="This board updates automatically"><i></i><span>Live</span></span>

            <div class="wb-tools">
                <input type="search" class="form-control form-control-sm wb-search" id="wb-search" placeholder="Filter tasks…" aria-label="Filter tasks">
                <?php if ($scope !== 'mine'): ?>
                    <select class="form-select form-select-sm wb-filter" id="wb-filter-assignee" aria-label="Filter by assignee">
                        <option value="">Everyone</option>
                    </select>
                <?php endif; ?>
                <select class="form-select form-select-sm wb-filter" id="wb-filter-priority" aria-label="Filter by priority">
                    <option value="">Any priority</option><option value="high">High</option><option value="medium">Medium</option><option value="low">Low</option>
                </select>
                <select class="form-select form-select-sm wb-filter" id="wb-filter-due" aria-label="Filter by deadline">
                    <option value="">Any deadline</option><option value="overdue">Overdue</option><option value="week">Next 7 days</option>
                </select>
                <?php if ($scope === 'project'): ?>
                    <a class="btn btn-sm btn-outline-secondary" href="index.php?route=projects/show/<?php echo $wbProjectId; ?>" title="Project details, members and hours">
                        <i class="fa-solid fa-<?php echo $can_manage_project ? 'gear' : 'circle-info'; ?>"></i>
                    </a>
                <?php endif; ?>
                <button class="btn btn-sm wb-backlog-toggle" type="button" id="wb-toggle-backlog" title="Show or hide Backlog column" aria-pressed="false">
                    <i class="fa-regular fa-eye-slash"></i>
                    <span>Backlog</span>
                    <span class="wb-backlog-badge" id="wb-backlog-count">0</span>
                </button>
                <button class="wb-new-btn" type="button" id="wb-new" aria-label="New Task" title="New Task">
                    <i class="fa-solid fa-plus wb-new-icon"></i>
                    <span class="wb-new-label">New Task</span>
                </button>
            </div>
        </header>

        <div class="wb-cols" id="wb-cols" aria-live="polite"></div>
    </section>

    <!-- Task side panel -->
    <aside class="wb-drawer" id="wb-drawer" aria-hidden="true" aria-label="Task details">
        <div class="wb-d-head" id="wb-d-head"></div>
        <div class="wb-d-body" id="wb-d-body"></div>
        <form class="wb-d-foot" id="wb-comment-form">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
            <textarea class="form-control form-control-sm" name="body" rows="2" maxlength="2000" placeholder="Leave a comment… (Ctrl+Enter to send)" aria-label="Comment" required></textarea>
            <div class="d-flex justify-content-end mt-2">
                <button class="btn btn-sm btn-primary" type="submit"><i class="fa-regular fa-paper-plane me-1"></i>Comment</button>
            </div>
        </form>
    </aside>
</div>

<!-- New task dialog -->
<div class="modal fade" id="wb-modal" tabindex="-1" aria-labelledby="wb-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="wb-form" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
            <div class="modal-header">
                <h5 class="modal-title" id="wb-modal-title"><i class="fa-solid fa-plus me-2"></i>New task<?php echo $scope === 'project' ? ' · ' . htmlspecialchars($project->name) : ''; ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger d-none" id="wb-form-error" role="alert"></div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold" for="wb-f-title">Title</label>
                    <input class="form-control" id="wb-f-title" name="title" maxlength="150" required placeholder="What needs to be done?">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold" for="wb-f-desc">Description</label>
                    <textarea class="form-control" id="wb-f-desc" name="description" rows="3" maxlength="5000" placeholder="Details, acceptance criteria, links…"></textarea>
                </div>
                <div class="row g-2">
                    <?php if ($scope === 'project'): ?>
                        <input type="hidden" name="project_id" id="wb-f-project" value="<?php echo $wbProjectId; ?>">
                    <?php else: ?>
                        <div class="col-12">
                            <label class="form-label small fw-semibold" for="wb-f-project">Project</label>
                            <select class="form-select form-select-sm" id="wb-f-project" name="project_id">
                                <option value="0">No project — individual task</option>
                                <?php foreach ($sidebar as $wbP): ?>
                                    <option value="<?php echo (int) $wbP->project_id; ?>"><?php echo htmlspecialchars($wbP->name); ?><?php echo !empty($wbP->team_name) ? ' (' . htmlspecialchars($wbP->team_name) . ')' : ''; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="col-6">
                        <label class="form-label small fw-semibold" for="wb-f-assignee">Assignee</label>
                        <select class="form-select form-select-sm" id="wb-f-assignee" name="assigned_to_user_id"></select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold" for="wb-f-due">Due</label>
                        <input type="datetime-local" class="form-control form-control-sm" id="wb-f-due" name="deadline" min="<?php echo date('Y-m-d\T00:00'); ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold" for="wb-f-column">Status</label>
                        <select class="form-select form-select-sm" id="wb-f-column" name="column">
                            <?php foreach (TaskBoardService::COLUMNS as $wbK => $wbL): ?>
                                <option value="<?php echo $wbK; ?>" <?php echo $wbK === 'todo' ? 'selected' : ''; ?>><?php echo $wbL; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold" for="wb-f-priority">Priority</label>
                        <select class="form-select form-select-sm" id="wb-f-priority" name="priority">
                            <option value="high">High</option>
                            <option value="medium" selected>Medium</option>
                            <option value="low">Low</option>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-sm btn-primary" id="wb-f-submit"><i class="fa-solid fa-check me-1"></i>Create task</button>
            </div>
        </form>
    </div>
</div>

<div class="wb-toasts" id="wb-toasts" aria-live="polite"></div>

<script type="application/json" id="wb-boot"><?php echo $wbJson; ?></script>
<script src="<?php echo URLROOT; ?>/assets/js/raptor-workboard.js?v=1.1.0"></script>
