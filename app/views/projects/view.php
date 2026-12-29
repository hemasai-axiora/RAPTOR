<?php
/** Project detail: summary, tasks (create/assign/reassign), members, hourly update feed. */
require APPROOT . '/views/projects/_styles.php';
require APPROOT . '/views/projects/_flash.php';
$pjId = (int) $project->project_id;
$pjHours = round($logged_minutes / 60, 1);
$pjBudget = (float) ($project->budget_hours ?? 0);
$pjMemberIds = array_map(fn($m) => (int) $m->user_id, $members);
?>

<div class="ts-card mb-4">
    <div class="ts-header flex-wrap">
        <i class="fa-solid fa-diagram-project"></i>
        <h4><?php echo htmlspecialchars($project->name); ?><?php if ($project->code): ?> <span class="pj-meta">· <?php echo htmlspecialchars($project->code); ?></span><?php endif; ?></h4>
        <span class="ts-status ts-status-<?php echo htmlspecialchars($project->status); ?> ms-2"><?php echo htmlspecialchars(str_replace('_', ' ', $project->status)); ?></span>
        <div class="ms-auto d-flex flex-wrap gap-2">
            <?php if ($can_manage): ?>
                <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#pj-edit"><i class="fa-solid fa-pen me-1"></i>Edit</button>
            <?php endif; ?>
            <a href="index.php?route=board/index&amp;project=<?php echo $pjId; ?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-table-columns me-1"></i>Open Board</a>
            <a href="index.php?route=projects/index" class="btn btn-sm btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i>All Projects</a>
        </div>
    </div>

    <div class="pj-meta mb-3">
        <?php if ($project->client_name): ?><i class="fa-solid fa-building me-1"></i><?php echo htmlspecialchars($project->client_name); ?> · <?php endif; ?>
        <i class="fa-solid fa-user-tie me-1"></i>Manager: <?php echo htmlspecialchars($project->manager_name ?? '—'); ?>
        <?php if (!empty($project->team_name)): ?> · <i class="fa-solid fa-people-group me-1"></i>Team: <?php echo htmlspecialchars($project->team_name); ?><?php endif; ?>
        <?php if ($project->start_date || $project->end_date): ?>
            · <i class="fa-regular fa-calendar me-1"></i><?php echo $project->start_date ? date('M d, Y', strtotime($project->start_date)) : '…'; ?> → <?php echo $project->end_date ? date('M d, Y', strtotime($project->end_date)) : '…'; ?>
        <?php endif; ?>
    </div>
    <?php if ($project->description): ?><p class="ts-desc mb-3"><?php echo htmlspecialchars($project->description); ?></p><?php endif; ?>

    <div class="row g-3 mb-2">
        <div class="col-6 col-md-3 pj-stat"><div class="v"><?php echo $tasks_done; ?>/<?php echo count($tasks); ?></div><div class="l">Tasks done</div></div>
        <div class="col-6 col-md-3 pj-stat"><div class="v"><?php echo $task_pct; ?>%</div><div class="l">Complete</div></div>
        <div class="col-6 col-md-3 pj-stat"><div class="v"><?php echo $pjHours; ?>h</div><div class="l">Logged<?php echo $pjBudget > 0 ? ' of ' . rtrim(rtrim(number_format($pjBudget, 1), '0'), '.') . 'h' : ''; ?></div></div>
        <div class="col-6 col-md-3 pj-stat"><div class="v"><?php echo count($members); ?></div><div class="l">Members</div></div>
    </div>
    <div class="pj-bar mb-1"><span style="width: <?php echo $task_pct; ?>%"></span></div>
    <?php if ($pjBudget > 0): ?><div class="pj-bar pj-bar-hours <?php echo $pjHours > $pjBudget ? 'pj-bar-over' : ''; ?>"><span style="width: <?php echo $budget_pct; ?>%"></span></div><?php endif; ?>

    <?php if ($can_manage): ?>
    <div class="collapse mt-4" id="pj-edit">
        <form method="POST" action="index.php?route=projects/update/<?php echo $pjId; ?>" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
            <div class="col-md-4"><label class="ts-label">Name</label><input class="form-control form-control-sm" name="name" maxlength="150" required value="<?php echo htmlspecialchars($project->name); ?>"></div>
            <div class="col-md-2"><label class="ts-label">Code</label><input class="form-control form-control-sm" name="code" maxlength="20" value="<?php echo htmlspecialchars($project->code ?? ''); ?>"></div>
            <div class="col-md-3"><label class="ts-label">Client</label><input class="form-control form-control-sm" name="client_name" maxlength="150" value="<?php echo htmlspecialchars($project->client_name ?? ''); ?>"></div>
            <div class="col-md-3"><label class="ts-label">Manager</label>
                <select class="form-select form-select-sm" name="manager_user_id">
                    <?php foreach ($users as $pjU): ?>
                        <option value="<?php echo (int) $pjU->user_id; ?>" <?php echo (int) $pjU->user_id === (int) $project->manager_user_id ? 'selected' : ''; ?>><?php echo htmlspecialchars($pjU->name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2"><label class="ts-label">Status</label>
                <select class="form-select form-select-sm" name="status">
                    <?php foreach (CheckinService::PROJECT_STATUSES as $pjS): ?>
                        <option value="<?php echo $pjS; ?>" <?php echo $pjS === $project->status ? 'selected' : ''; ?>><?php echo ucfirst(str_replace('_', ' ', $pjS)); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3"><label class="ts-label">Team</label>
                <select class="form-select form-select-sm" name="team_id">
                    <option value="0">No team</option>
                    <?php foreach ($teams as $pjTm): ?>
                        <option value="<?php echo (int) $pjTm->team_id; ?>" <?php echo (int) $pjTm->team_id === (int) ($project->team_id ?? 0) ? 'selected' : ''; ?>><?php echo htmlspecialchars($pjTm->name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2"><label class="ts-label">Start</label><input type="date" class="form-control form-control-sm" name="start_date" value="<?php echo htmlspecialchars($project->start_date ?? ''); ?>"></div>
            <div class="col-md-2"><label class="ts-label">End</label><input type="date" class="form-control form-control-sm" name="end_date" value="<?php echo htmlspecialchars($project->end_date ?? ''); ?>"></div>
            <div class="col-md-2"><label class="ts-label">Budget (h)</label><input type="number" step="0.5" min="0" class="form-control form-control-sm" name="budget_hours" value="<?php echo htmlspecialchars((string) ($project->budget_hours ?? '')); ?>"></div>
            <div class="col-md-9"><label class="ts-label">Description</label><input class="form-control form-control-sm" name="description" maxlength="5000" value="<?php echo htmlspecialchars($project->description ?? ''); ?>"></div>
            <div class="col-12 text-end"><button class="btn btn-sm btn-success" type="submit"><i class="fa-solid fa-floppy-disk me-1"></i>Save</button></div>
        </form>
    </div>
    <?php endif; ?>
</div>

<?php if ($finance !== null) { require APPROOT . '/views/projects/_finance.php'; } ?>

<div class="row g-4">
    <div class="col-xl-8">
        <?php require APPROOT . '/views/projects/_milestones.php'; ?>

        <!-- Tasks -->
        <div class="ts-card mb-4">
            <h6 class="fw-bold mb-3"><i class="fa-solid fa-list-check me-2 text-primary"></i>Tasks</h6>

            <?php if ($can_manage): ?>
                <?php if (empty($members)): ?>
                    <div class="ts-notice ts-notice-info"><i class="fa-solid fa-circle-info me-2"></i>Add team members first, then assign tasks to them.</div>
                <?php else: ?>
                <form method="POST" action="index.php?route=projects/addTask/<?php echo $pjId; ?>" class="row g-2 align-items-end mb-4">
                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                    <div class="col-md-4"><label class="ts-label" for="pj-t-title">Task</label><input class="form-control form-control-sm" id="pj-t-title" name="title" maxlength="150" required placeholder="What needs to be done?"></div>
                    <div class="col-md-3"><label class="ts-label" for="pj-t-who">Assign to</label>
                        <select class="form-select form-select-sm" id="pj-t-who" name="assigned_to_user_id" required>
                            <option value="">Choose…</option>
                            <?php foreach ($members as $pjM): ?><option value="<?php echo (int) $pjM->user_id; ?>"><?php echo htmlspecialchars($pjM->name); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2"><label class="ts-label" for="pj-t-prio">Priority</label>
                        <select class="form-select form-select-sm" id="pj-t-prio" name="priority"><option value="medium">Medium</option><option value="high">High</option><option value="low">Low</option></select>
                    </div>
                    <div class="col-md-3"><label class="ts-label" for="pj-t-dl">Deadline</label><input type="datetime-local" class="form-control form-control-sm" id="pj-t-dl" name="deadline" required min="<?php echo date('Y-m-d\T00:00'); ?>"></div>
                    <div class="col-md-2"><label class="ts-label" for="pj-t-est">Estimate (h)</label><input type="number" step="0.25" min="0" max="999" class="form-control form-control-sm" id="pj-t-est" name="estimated_hours" value="0"></div>
                    <div class="col-md-8"><label class="ts-label" for="pj-t-desc">Details</label><input class="form-control form-control-sm" id="pj-t-desc" name="description" maxlength="5000"></div>
                    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit"><i class="fa-solid fa-plus me-1"></i>Assign</button></div>
                </form>
                <?php endif; ?>
            <?php endif; ?>

            <div class="table-responsive">
                <table class="table ts-table align-middle mb-0">
                    <thead><tr><th>Task</th><th>Assignee</th><th>Status</th><th>Progress</th><th>Hours</th><th>Deadline</th><th>Last update</th></tr></thead>
                    <tbody>
                    <?php if (empty($tasks)): ?>
                        <tr><td colspan="7" class="ts-empty">No tasks on this project yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($tasks as $pjT): ?>
                            <?php
                                $pjLate = $pjT->status !== 'completed' && strtotime($pjT->deadline) < time();
                                $pjShow = $pjT->status === 'in_progress' && $pjT->last_work_status === 'blocked' ? 'blocked' : $pjT->status;
                            ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?php echo htmlspecialchars($pjT->title); ?></div>
                                    <span class="pj-meta pj-prio-<?php echo htmlspecialchars($pjT->priority); ?>"><?php echo ucfirst($pjT->priority); ?></span>
                                    <?php if ($pjT->description): ?><div class="ts-desc"><?php echo htmlspecialchars($pjT->description); ?></div><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($can_manage && $pjT->status !== 'completed' && count($members) > 1): ?>
                                        <form method="POST" action="index.php?route=projects/reassign/<?php echo $pjId; ?>" class="d-flex gap-1">
                                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                            <input type="hidden" name="task_id" value="<?php echo (int) $pjT->task_id; ?>">
                                            <select class="form-select form-select-sm" name="assigned_to_user_id" onchange="this.form.submit()" aria-label="Reassign">
                                                <?php foreach ($members as $pjM): ?>
                                                    <option value="<?php echo (int) $pjM->user_id; ?>" <?php echo (int) $pjM->user_id === (int) $pjT->assigned_to_user_id ? 'selected' : ''; ?>><?php echo htmlspecialchars($pjM->name); ?></option>
                                                <?php endforeach; ?>
                                                <?php if (!in_array((int) $pjT->assigned_to_user_id, $pjMemberIds, true)): ?>
                                                    <option value="<?php echo (int) $pjT->assigned_to_user_id; ?>" selected><?php echo htmlspecialchars($pjT->assignee_name ?? 'Unassigned'); ?></option>
                                                <?php endif; ?>
                                            </select>
                                        </form>
                                    <?php else: ?>
                                        <?php echo htmlspecialchars($pjT->assignee_name ?? 'Unassigned'); ?>
                                    <?php endif; ?>
                                </td>
                                <td><span class="ts-status ts-status-<?php echo $pjShow; ?>"><?php echo str_replace('_', ' ', $pjShow); ?></span></td>
                                <td class="text-nowrap pj-progress-cell">
                                    <div class="pj-bar"><span style="width: <?php echo (int) $pjT->progress_percent; ?>%"></span></div>
                                    <span class="pj-meta"><?php echo (int) $pjT->progress_percent; ?>%</span>
                                </td>
                                <td class="text-nowrap"><?php echo TimesheetService::formatMinutes((int) $pjT->logged_minutes); ?><?php if ((float) $pjT->estimated_hours > 0): ?><span class="pj-meta"> / <?php echo rtrim(rtrim((string) $pjT->estimated_hours, '0'), '.'); ?>h</span><?php endif; ?></td>
                                <td class="text-nowrap <?php echo $pjLate ? 'pj-overdue' : ''; ?>"><?php echo date('M d, h:i A', strtotime($pjT->deadline)); ?></td>
                                <td class="pj-meta text-nowrap"><?php echo $pjT->last_checkin_at ? date('M d, h:i A', strtotime($pjT->last_checkin_at)) : '—'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Members -->
        <div class="ts-card">
            <h6 class="fw-bold mb-3"><i class="fa-solid fa-users me-2 text-primary"></i>Team</h6>
            <?php if ($can_manage): ?>
            <form method="POST" action="index.php?route=projects/addMember/<?php echo $pjId; ?>" class="row g-2 align-items-end mb-3">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <div class="col-md-5"><label class="ts-label" for="pj-m-user">Add person</label>
                    <select class="form-select form-select-sm" id="pj-m-user" name="user_id" required>
                        <option value="">Choose…</option>
                        <?php foreach ($users as $pjU): ?>
                            <?php if (in_array((int) $pjU->user_id, $pjMemberIds, true)) { continue; } ?>
                            <option value="<?php echo (int) $pjU->user_id; ?>"><?php echo htmlspecialchars($pjU->name); ?> (<?php echo htmlspecialchars($pjU->role_name); ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4"><label class="ts-label" for="pj-m-role">Role on project</label><input class="form-control form-control-sm" id="pj-m-role" name="role_label" maxlength="60" placeholder="e.g. Developer"></div>
                <div class="col-md-3"><button class="btn btn-sm btn-primary w-100" type="submit"><i class="fa-solid fa-user-plus me-1"></i>Add</button></div>
            </form>
            <?php endif; ?>
            <div class="table-responsive">
                <table class="table ts-table align-middle mb-0">
                    <thead><tr><th>Name</th><th>Role</th><th>Open tasks</th><th>Hours logged</th><?php if ($can_manage): ?><th></th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php if (empty($members)): ?>
                        <tr><td colspan="5" class="ts-empty">No members yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($members as $pjM): ?>
                        <tr>
                            <td class="fw-semibold"><?php echo htmlspecialchars($pjM->name); ?></td>
                            <td><?php echo htmlspecialchars($pjM->role_label ?? ucfirst((string) $pjM->role_name)); ?></td>
                            <td><?php echo (int) $pjM->open_tasks; ?></td>
                            <td><?php echo TimesheetService::formatMinutes((int) $pjM->logged_minutes); ?></td>
                            <?php if ($can_manage): ?>
                            <td class="text-end">
                                <?php if ((int) $pjM->user_id !== (int) $project->manager_user_id): ?>
                                <form method="POST" action="index.php?route=projects/removeMember/<?php echo $pjId; ?>" onsubmit="return confirm('Remove this member from the project?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                                    <input type="hidden" name="user_id" value="<?php echo (int) $pjM->user_id; ?>">
                                    <button class="btn btn-sm btn-outline-danger" type="submit" title="Remove"><i class="fa-solid fa-user-minus"></i></button>
                                </form>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- Hourly update feed -->
    <div class="col-xl-4">
        <div class="ts-card">
            <h6 class="fw-bold mb-3"><i class="fa-solid fa-clock-rotate-left me-2 text-primary"></i>Hourly Updates</h6>
            <?php if (empty($checkins)): ?>
                <div class="ts-muted">No updates yet. Assignees are asked for one every hour while they're checked in.</div>
            <?php else: ?>
                <ul class="pj-feed">
                    <?php foreach ($checkins as $pjC): ?>
                        <li class="pj-f-<?php echo htmlspecialchars($pjC->work_status); ?>">
                            <strong><?php echo htmlspecialchars($pjC->user_name); ?></strong>
                            <span class="ts-status ts-status-<?php echo htmlspecialchars($pjC->work_status); ?> ms-1"><?php echo str_replace('_', ' ', $pjC->work_status); ?></span>
                            <div class="pj-meta"><?php echo htmlspecialchars($pjC->task_title); ?> · <?php echo (int) $pjC->progress_percent; ?>% · <?php echo TimesheetService::formatMinutes((int) $pjC->minutes); ?></div>
                            <div class="ts-desc"><?php echo htmlspecialchars($pjC->note); ?></div>
                            <div class="pj-meta"><?php echo date('M d, h:i A', strtotime($pjC->created_at)); ?></div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>
