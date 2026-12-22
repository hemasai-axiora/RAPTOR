<?php
// Request table shared by the employee and approval pages. Expects $list, $mode ('own', 'review' or 'log').
$statusText = ['pending' => ['Pending', 'warning text-dark'], 'manager_approved' => ['Manager approved', 'info text-dark'], 'hr_approved' => ['HR approved', 'success'], 'rejected' => ['Rejected', 'danger'], 'cancelled' => ['Cancelled', 'secondary']];
if (!$list): ?><p class="attm-help mb-0">No requests.</p><?php else: ?>
<div class="table-responsive"><table class="table att-table mb-0"><thead><tr><?php if ($mode !== 'own'): ?><th>Employee</th><?php endif; ?><th>Date</th><th>Type</th><th>Minutes</th><th>Reason</th><th>Status</th><th>History</th><th></th></tr></thead><tbody>
<?php foreach ($list as $r): [$label, $color] = $statusText[$r->status]; ?>
<tr><?php if ($mode !== 'own'): ?><td><?php echo $h($r->employee_name); ?><span class="attm-sub"><?php echo $h($r->department ?? ''); ?></span></td><?php endif; ?>
    <td class="text-nowrap"><?php echo date('d M Y', strtotime($r->work_date)); ?><?php if ($r->login_at): ?><span class="attm-sub"><?php echo date('H:i', strtotime($r->login_at)) . '–' . ($r->logout_at ? date('H:i', strtotime($r->logout_at)) : '…'); ?></span><?php endif; ?></td>
    <td><?php echo $r->type === 'late_login' ? 'Late login' : 'Early logout'; ?></td><td><?php echo (int) $r->minutes; ?></td>
    <td><?php echo nl2br($h($r->reason)); ?><?php if ($r->supporting_document): ?><br><a href="index.php?route=file/show&amp;key=<?php echo $h(urlencode($r->supporting_document)); ?>" target="_blank" rel="noopener">Document</a><?php endif; ?></td>
    <td><span class="badge bg-<?php echo $color; ?>"><?php echo $label; ?></span></td>
    <td><?php foreach ($r->events as $v): ?><span class="attm-sub"><?php echo formatToLocalTime($v->created_at, 'd M, h:i A') . ' · ' . $h($v->actor_name ?? 'System') . ': ' . $h(str_replace('_', ' ', $v->action)) . ($v->comment && $v->action !== 'submitted' ? ' — ' . $h($v->comment) : ''); ?></span><?php endforeach; ?></td>
    <td><?php if ($mode === 'review'): ?><form method="POST" action="index.php?route=regularization/decide/<?php echo (int) $r->request_id; ?>"><?php echo $csrf; ?><input name="comment" class="form-control form-control-sm mb-1" placeholder="Comment (needed to reject)" aria-label="Comment"><button name="decision" value="approve" class="btn btn-success btn-sm">Approve</button> <button name="decision" value="reject" class="btn btn-outline-danger btn-sm">Reject</button></form>
        <?php elseif ($mode === 'own' && in_array($r->status, ['pending', 'manager_approved'], true)): ?><form method="POST" action="index.php?route=regularization/cancel/<?php echo (int) $r->request_id; ?>" data-confirm="Cancel this request?"><?php echo $csrf; ?><button class="btn btn-outline-danger btn-sm">Cancel</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?>
