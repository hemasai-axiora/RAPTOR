<?php
/** Projects list + create form. */
require APPROOT . '/views/projects/_styles.php';
require APPROOT . '/views/projects/_flash.php';
$pjStatuses = ['' => 'All', 'active' => 'Active', 'planning' => 'Planning', 'on_hold' => 'On hold', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
?>

<div class="ts-card mb-4">
    <div class="ts-header">
        <i class="fa-solid fa-diagram-project"></i>
        <h4>Projects</h4>
        <div class="ms-auto d-flex flex-wrap justify-content-end gap-2">
            <a href="index.php?route=board/index" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-table-columns me-1"></i>Work Board</a>
            <a href="index.php?route=projects/dashboard" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-chart-pie me-1"></i>Projects Workboard</a>
            <a href="index.php?route=checkins/index" class="btn btn-sm btn-outline-primary"><i class="fa-solid fa-list-check me-1"></i>My Tasks</a>
            <?php if ($can_create): ?>
                <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#pj-create"><i class="fa-solid fa-plus me-1"></i>New Project</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($can_create): ?>
    <div class="collapse mb-4" id="pj-create">
        <form method="POST" action="index.php?route=projects/create" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
            <div class="col-md-4"><label class="ts-label" for="pj-name">Project name</label><input class="form-control form-control-sm" id="pj-name" name="name" maxlength="150" required></div>
            <div class="col-md-2"><label class="ts-label" for="pj-code">Code</label><input class="form-control form-control-sm" id="pj-code" name="code" maxlength="20" placeholder="e.g. RAP-01"></div>
            <div class="col-md-3"><label class="ts-label" for="pj-client">Client</label><input class="form-control form-control-sm" id="pj-client" name="client_name" maxlength="150"></div>
            <div class="col-md-3">
                <label class="ts-label" for="pj-mgr">Project manager</label>
                <select class="form-select form-select-sm" id="pj-mgr" name="manager_user_id">
                    <option value="0">Me</option>
                    <?php foreach ($users as $pjU): ?>
                        <?php if ((int) $pjU->user_id === (int) $_SESSION['user_id']) { continue; } ?>
                        <option value="<?php echo (int) $pjU->user_id; ?>"><?php echo htmlspecialchars($pjU->name); ?> (<?php echo htmlspecialchars($pjU->role_name); ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="ts-label" for="pj-status">Status</label>
                <select class="form-select form-select-sm" id="pj-status" name="status">
                    <?php foreach (array_slice($pjStatuses, 1, null, true) as $pjK => $pjL): ?>
                        <option value="<?php echo $pjK; ?>"><?php echo $pjL; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="ts-label" for="pj-team">Assign to team</label>
                <select class="form-select form-select-sm" id="pj-team" name="team_id">
                    <option value="0">No team (add members manually)</option>
                    <?php foreach ($teams as $pjTm): ?>
                        <option value="<?php echo (int) $pjTm->team_id; ?>"><?php echo htmlspecialchars($pjTm->name); ?> (<?php echo (int) $pjTm->member_count; ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2"><label class="ts-label" for="pj-sd">Start</label><input type="date" class="form-control form-control-sm" id="pj-sd" name="start_date" value="<?php echo date('Y-m-d'); ?>"></div>
            <div class="col-md-2"><label class="ts-label" for="pj-ed">End</label><input type="date" class="form-control form-control-sm" id="pj-ed" name="end_date"></div>
            <div class="col-md-2"><label class="ts-label" for="pj-bh">Budget (hours)</label><input type="number" step="0.5" min="0" class="form-control form-control-sm" id="pj-bh" name="budget_hours"></div>
            <div class="col-md-12"><label class="ts-label" for="pj-desc">Description</label><input class="form-control form-control-sm" id="pj-desc" name="description" maxlength="5000"></div>
            <div class="col-12 text-end"><button class="btn btn-sm btn-success" type="submit"><i class="fa-solid fa-check me-1"></i>Create Project</button></div>
        </form>
    </div>
    <?php endif; ?>

    <div class="d-flex flex-wrap gap-2 mb-3">
        <?php foreach ($pjStatuses as $pjK => $pjL): ?>
            <a href="index.php?route=projects/index<?php echo $pjK !== '' ? '&status=' . $pjK : ''; ?>"
               class="btn btn-sm <?php echo $status === $pjK ? 'btn-primary' : 'btn-outline-secondary'; ?>"><?php echo $pjL; ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (empty($projects)): ?>
        <div class="ts-empty"><i class="fa-solid fa-diagram-project fa-2x d-block mb-2"></i>
            <?php echo $can_create ? 'No projects yet — create the first one with “New Project”.' : 'You are not a member of any project yet.'; ?>
        </div>
    <?php else: ?>
    <div class="pj-grid">
        <?php foreach ($projects as $pjP): ?>
            <?php
                $pjTaskPct  = CheckinService::percent((float) $pjP->task_done, (float) $pjP->task_total);
                $pjHours    = round(((int) $pjP->logged_minutes) / 60, 1);
                $pjBudget   = (float) ($pjP->budget_hours ?? 0);
                $pjHoursPct = CheckinService::percent($pjHours, $pjBudget);
                $pjOverdue  = $pjP->end_date && $pjP->end_date < date('Y-m-d') && !in_array($pjP->status, ['completed', 'cancelled'], true);
            ?>
            <div class="pj-card">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <a class="pj-title" href="index.php?route=projects/show/<?php echo (int) $pjP->project_id; ?>">
                        <?php echo htmlspecialchars($pjP->name); ?>
                        <?php if ($pjP->code): ?><span class="pj-meta">· <?php echo htmlspecialchars($pjP->code); ?></span><?php endif; ?>
                    </a>
                    <span class="ts-status ts-status-<?php echo htmlspecialchars($pjP->status); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $pjP->status)); ?></span>
                </div>
                <div class="pj-meta">
                    <?php if ($pjP->client_name): ?><i class="fa-solid fa-building me-1"></i><?php echo htmlspecialchars($pjP->client_name); ?> · <?php endif; ?>
                    <i class="fa-solid fa-user-tie me-1"></i><?php echo htmlspecialchars($pjP->manager_name ?? 'No manager'); ?>
                    · <i class="fa-solid fa-users me-1"></i><?php echo (int) $pjP->member_count; ?>
                    <?php if (!empty($pjP->team_name)): ?> · <i class="fa-solid fa-people-group me-1"></i><?php echo htmlspecialchars($pjP->team_name); ?><?php endif; ?>
                </div>
                <div class="pj-meta d-flex justify-content-between"><span>Tasks <?php echo (int) $pjP->task_done; ?>/<?php echo (int) $pjP->task_total; ?></span><span><?php echo $pjTaskPct; ?>%</span></div>
                <div class="pj-bar"><span style="width: <?php echo $pjTaskPct; ?>%"></span></div>
                <div class="pj-meta d-flex justify-content-between">
                    <span>Hours <?php echo $pjHours; ?><?php echo $pjBudget > 0 ? ' / ' . rtrim(rtrim(number_format($pjBudget, 1), '0'), '.') : ''; ?></span>
                    <?php if ($pjP->end_date): ?><span class="<?php echo $pjOverdue ? 'pj-overdue' : ''; ?>">Due <?php echo date('M d, Y', strtotime($pjP->end_date)); ?></span><?php endif; ?>
                </div>
                <?php if ($pjBudget > 0): ?>
                    <div class="pj-bar pj-bar-hours <?php echo $pjHours > $pjBudget ? 'pj-bar-over' : ''; ?>"><span style="width: <?php echo $pjHoursPct; ?>%"></span></div>
                <?php endif; ?>
                <a class="btn btn-sm btn-outline-primary mt-1 align-self-start" href="index.php?route=board/index&amp;project=<?php echo (int) $pjP->project_id; ?>"><i class="fa-solid fa-table-columns me-1"></i>Open board</a>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
