<?php /** Milestones of a project; the project manager can add, complete and delete them. */ ?>
<div class="ts-card mb-4" id="milestones">
    <h6 class="fw-bold mb-3"><i class="fa-solid fa-flag-checkered me-2 text-primary"></i>Milestones</h6>
    <?php if ($can_manage): ?>
    <form method="POST" action="index.php?route=projects/addMilestone/<?php echo $pjId; ?>" class="row g-2 align-items-end mb-3">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <div class="col-md-6"><label class="ts-label" for="ms-title">Milestone</label><input class="form-control form-control-sm" id="ms-title" name="title" maxlength="150" required placeholder="e.g. Design approved"></div>
        <div class="col-6 col-md-3"><label class="ts-label" for="ms-due">Due</label><input type="date" class="form-control form-control-sm" id="ms-due" name="due_date" required></div>
        <div class="col-6 col-md-3"><button class="btn btn-sm btn-primary w-100" type="submit"><i class="fa-solid fa-plus me-1"></i>Add</button></div>
    </form>
    <?php endif; ?>
    <?php if (empty($milestones)): ?>
        <div class="ts-muted">No milestones yet.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table ts-table align-middle mb-0">
            <tbody>
            <?php foreach ($milestones as $msM): ?>
                <?php $msLate = !$msM->completed_at && $msM->due_date < date('Y-m-d'); ?>
                <tr>
                    <td class="fw-semibold"><?php echo htmlspecialchars($msM->title); ?></td>
                    <td class="text-nowrap <?php echo $msLate ? 'pj-overdue' : ''; ?>"><?php echo date('M d, Y', strtotime($msM->due_date)); ?></td>
                    <td><span class="ts-status ts-status-<?php echo $msM->completed_at ? 'approved' : ($msLate ? 'rejected' : 'draft'); ?>"><?php echo $msM->completed_at ? 'Done' : ($msLate ? 'Overdue' : 'Open'); ?></span></td>
                    <?php if ($can_manage): ?>
                    <td class="text-end text-nowrap">
                        <form method="POST" action="index.php?route=projects/toggleMilestone/<?php echo $pjId; ?>" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="milestone_id" value="<?php echo (int) $msM->milestone_id; ?>">
                            <button class="btn btn-sm btn-outline-<?php echo $msM->completed_at ? 'secondary' : 'success'; ?>" type="submit"><?php echo $msM->completed_at ? 'Reopen' : 'Mark done'; ?></button>
                        </form>
                        <form method="POST" action="index.php?route=projects/deleteMilestone/<?php echo $pjId; ?>" class="d-inline" onsubmit="return confirm('Delete this milestone?');">
                            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                            <input type="hidden" name="milestone_id" value="<?php echo (int) $msM->milestone_id; ?>">
                            <button class="btn btn-sm btn-outline-danger" type="submit" title="Delete" aria-label="Delete milestone"><i class="fa-solid fa-trash"></i></button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
