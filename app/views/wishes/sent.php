<?php include __DIR__ . '/_top.php'; ?>
<section class="fw-card">
    <div class="d-flex flex-wrap gap-2 mb-3"><?php foreach (['' => 'All'] + $statusName as $k => $l): ?><a class="btn btn-sm <?php echo $status === $k ? 'btn-primary' : 'btn-outline-secondary'; ?>" href="index.php?route=wishes/sent<?php echo $k ? "&amp;status={$k}" : ''; ?>"><?php echo $l; ?></a><?php endforeach; ?></div>
    <?php if (!$wishes): ?><p class="fw-help mb-0">No wishes here yet.</p><?php else: ?>
    <div class="table-responsive"><table class="fw-table"><thead><tr><th>Festival</th><th>Sends</th><th>To</th><th>Channels</th><th>Status</th><th>Sent</th><th>Not sent</th></tr></thead><tbody>
        <?php foreach ($wishes as $w): ?><tr>
            <td><a href="index.php?route=wishes/show/<?php echo (int) $w->wish_id; ?>"><strong><?php echo $h($w->festival_name); ?></strong></a><span class="fw-sub"><?php echo date('j M Y', strtotime($w->festival_date)) . ($w->auto_key ? ' · Automatic' : ''); ?></span></td>
            <td><?php echo date('j M Y, g:i A', strtotime($w->send_at)); ?></td><td><?php echo $h($labels($w->audiences, Festival::AUDIENCES)); ?></td><td><?php echo $h($labels($w->channels, Festival::CHANNELS)); ?></td>
            <td><span class="fw-tag is-<?php echo $h($w->status); ?>"><?php echo $statusName[$w->status]; ?></span></td><td><?php echo (int) $w->sent_count; ?></td><td><?php echo (int) $w->failed_count; ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>
