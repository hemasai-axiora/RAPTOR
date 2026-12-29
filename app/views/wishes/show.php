<?php include __DIR__ . '/_top.php';
$sample = ['name' => 'Priya', 'festival' => Wish::shortName($wish->festival_name), 'company_name' => $company, 'year' => $wish->year];
$byGroup = []; foreach ($reach['list'] as $r) { $byGroup[$r->channel][$r->audience] = ($byGroup[$r->channel][$r->audience] ?? 0) + 1; }
$form = fn(string $action, string $label, string $class, string $confirm = '', string $extra = '') => '<form method="POST" action="index.php?route=wishes/' . $action . '"' . ($confirm ? ' data-confirm="' . $h($confirm) . '"' : '') . '>' . $csrf . '<input type="hidden" name="wish_id" value="' . (int) $wish->wish_id . '">' . $extra . '<button class="btn ' . $class . '">' . $h($label) . '</button></form>';
$hours = fn(int $m) => $m < 60 ? "{$m} minutes" : round($m / 60, 1) . ' hours';
$total = count($reach['list']) - $already;
?>
<div class="row g-4">
    <div class="col-lg-7"><section class="fw-card">
        <div class="d-flex flex-wrap justify-content-between gap-2"><h3 class="mb-1"><?php echo $h($wish->festival_name); ?></h3><span><span class="fw-tag is-<?php echo $h($wish->status); ?>"><?php echo $statusName[$wish->status]; ?></span></span></div>
        <p class="fw-help">Festival on <?php echo date('l j F Y', strtotime($wish->festival_date)); ?>. <?php echo $open ? 'Sends' : 'Send time'; ?> <?php echo date('j F Y, g:i A', strtotime($wish->send_at)); ?>.<?php if ($wish->approved_by_name): ?> Approved by <?php echo $h($wish->approved_by_name . ($wish->auto_key ? ' (automatic wishes)' : '')); ?>.<?php endif; ?></p>
        <?php if ($paused && in_array($wish->status, ['approved', 'sending'], true)): ?><div class="alert alert-warning">All festival wishes are paused, so this will not be sent until sending is resumed.</div><?php endif; ?>
        <?php if ($open): ?>
            <?php if ($byGroup): ?><table class="fw-table mb-3"><thead><tr><th>Channel</th><?php foreach (Festival::AUDIENCES as $l): ?><th><?php echo $l; ?></th><?php endforeach; ?></tr></thead><tbody><?php foreach ($byGroup as $c => $g): ?><tr><td><?php echo Festival::CHANNELS[$c]; ?></td><?php foreach (Festival::AUDIENCES as $k => $l): ?><td><?php echo (int) ($g[$k] ?? 0); ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table><?php endif; ?>
            <ul class="fw-help">
                <?php if ($reach['no_address']): ?><li><?php echo (int) $reach['no_address']; ?> left out: no valid email or phone number.</li><?php endif; ?>
                <?php if ($reach['opted_out']): ?><li><?php echo (int) $reach['opted_out']; ?> left out: unsubscribed or on the do-not-disturb list.</li><?php endif; ?>
                <?php if ($already): ?><li><?php echo (int) $already; ?> will be skipped: another wish already greets them for this festival on the same channel.</li><?php endif; ?>
                <?php if ($external): ?><li>Client and customer emails go out one at a time to protect the sender's reputation. These <?php echo (int) $external; ?> need about <?php echo $hours($external_minutes); ?>.</li><?php endif; ?>
            </ul>
            <?php if ($external_minutes > $window_minutes): ?><div class="alert alert-warning">There is time for only about <?php echo $hours($window_minutes); ?> of sending before the festival ends. Send more days early, or some clients will not be reached.</div><?php endif; ?>
            <?php if ($blockers && $wish->status === 'draft'): ?><div class="alert alert-warning"><strong>Cannot be approved yet</strong><ul class="mb-0"><?php foreach ($blockers as $b): ?><li><?php echo $h($b); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php else: ?><p><?php echo (int) $wish->sent_count; ?> sent, <?php echo (int) $wish->waiting_count; ?> waiting, <?php echo (int) $wish->failed_count; ?> not sent.</p><?php endif; ?>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($can_approve && $wish->status === 'draft' && !$blockers) { echo $form('approve', 'Approve ' . $total . ' message' . ($total === 1 ? '' : 's'), 'btn-primary', "Send {$total} message(s) for {$wish->festival_name} " . (strtotime($wish->send_at) <= time() ? 'now' : 'on ' . date('j F Y, g:i A', strtotime($wish->send_at))) . '?', '<input type="hidden" name="seen" value="' . sha1("{$wish->subject}|{$wish->body}|{$wish->audiences}|{$wish->channels}|{$wish->send_at}") . '">'); } ?>
            <?php if ($can_manage && $open): ?><a class="btn btn-outline-primary" href="index.php?route=wishes/compose/<?php echo (int) $wish->wish_id; ?>">Change</a><?php echo $form('test', 'Email me a test', 'btn-outline-primary'); endif; ?>
            <?php if ($can_approve && $wish->failed_count && $wish->festival_date >= date('Y-m-d') && in_array($wish->status, ['sending', 'sent'], true)) { echo $form('retry', 'Try failed again', 'btn-outline-primary'); } ?>
            <?php if ($can_manage && in_array($wish->status, ['draft', 'approved', 'sending'], true)) { echo $form('cancel', 'Cancel wish', 'btn-outline-danger', 'Cancel this wish? Messages already sent cannot be taken back.'); } ?>
        </div>
        <?php if ($wish->status === 'draft' && !$can_approve): ?><p class="fw-help mt-3 mb-0">An admin needs to approve this wish before it is sent.</p><?php endif; ?>
    </section>
    <?php if ($deliveries): ?><section class="fw-card"><h3>Messages</h3><input type="search" class="form-control form-control-sm mb-2" placeholder="Search recipients" aria-label="Search recipients" data-filter="#fw-deliveries tbody tr"><div class="table-responsive"><table class="fw-table" id="fw-deliveries"><thead><tr><th>Name</th><th>Channel</th><th>Address</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($deliveries as $d): ?><tr><td><?php echo $h($d->recipient_name); ?><span class="fw-sub"><?php echo Festival::AUDIENCES[$d->audience]; ?></span></td><td><?php echo Festival::CHANNELS[$d->channel]; ?></td><td><?php echo $d->channel === 'in_app' ? 'Raptor' : $h($d->address); ?></td><td><span class="fw-tag is-<?php echo $h($d->status); ?>"><?php echo ['pending' => 'Waiting', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'Skipped'][$d->status]; ?></span><span class="fw-sub"><?php echo $h($d->detail); ?></span></td></tr><?php endforeach; ?>
    </tbody></table></div></section><?php endif; ?></div>
    <div class="col-lg-5"><div class="fw-preview"><div class="fw-mini">
        <div class="fw-scene" data-scene="<?php echo $h($wish->theme); ?>" data-focus="centre"><canvas aria-hidden="true"></canvas></div>
        <?php if ($wish->poster_key): ?><img src="index.php?route=file/show&amp;key=<?php echo $h(urlencode($wish->poster_key)); ?>" alt="Poster"><?php endif; ?>
        <div class="fw-mini-text"><span class="fw-sub"><?php echo $h(Wish::render($wish->subject, $sample)); ?></span><h4><?php echo $h($wish->greeting); ?></h4><p><?php echo $h(Wish::render($wish->body, $sample)); ?></p></div>
    </div></div></div>
</div>
