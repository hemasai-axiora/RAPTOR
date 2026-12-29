<?php include __DIR__ . '/_top.php';
/** Break a rule into the dialog's fields. */
$ruleFields = function (string $rule): array {
    [$kind, $arg] = explode(':', $rule, 2) + [1 => ''];
    $p = $kind === 'easter' ? [] : array_map('intval', explode('-', $arg));
    return ['rule_kind' => $kind, 'rule_month' => $kind === 'fixed' ? $p[0] : 1, 'rule_day' => $kind === 'fixed' ? $p[1] : 1,
        'rule_nth_month' => $kind === 'nth' ? $p[0] : 1, 'rule_weekday' => $kind === 'nth' ? $p[1] : 0, 'rule_nth' => $kind === 'nth' ? $p[2] : 1, 'rule_offset' => $kind === 'easter' ? (int) $arg : 0];
};
$blank = ['heading' => 'Add festival', 'festival_id' => 0, 'name' => '', 'greeting' => '', 'category' => '', 'region' => 'India', 'date_note' => '', 'theme' => 'confetti', 'template_id' => $templates[0]->template_id ?? '', 'send_time' => '09:00', 'show_in_app' => 1, 'is_active' => 1, 'auto_send' => 0, 'auto_audiences' => 'employees', 'auto_channels' => 'email,in_app'] + $ruleFields('variable');
$months = array_map(fn($m) => date('F', mktime(12, 0, 0, $m, 1)), array_combine(range(1, 12), range(1, 12)));
$select = function (string $name, array $options) use ($h) { $o = ''; foreach ($options as $k => $l) { $o .= '<option value="' . $h($k) . '">' . $h($l) . '</option>'; } return "<select name=\"{$name}\" id=\"ff-{$name}\" class=\"form-select\">{$o}</select>"; };
?>
<section class="fw-card">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <a class="btn btn-outline-secondary btn-sm" href="index.php?route=wishes/festivals&amp;year=<?php echo $year - 1; ?>" aria-label="Previous year"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></a>
        <h3 class="mb-0"><?php echo (int) $year; ?></h3>
        <a class="btn btn-outline-secondary btn-sm" href="index.php?route=wishes/festivals&amp;year=<?php echo $year + 1; ?>" aria-label="Next year"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a>
        <input type="search" class="form-control form-control-sm ms-md-auto" style="max-width:16rem" placeholder="Search festivals" aria-label="Search festivals" data-filter="#fw-festivals tbody tr">
        <?php if ($can_manage): ?><button type="button" class="btn btn-primary btn-sm" data-target="#fw-festival" data-edit="<?php echo $json($blank); ?>">Add festival</button><?php endif; ?>
    </div>
    <p class="fw-help">Fixed dates repeat on their own. Enter lunar and regional dates each year, check them against a trusted calendar, then tick Confirmed. Unconfirmed dates are never shown to employees or used for sending.</p>
    <form method="POST" action="index.php?route=wishes/saveDates"><?php echo $csrf; ?><input type="hidden" name="year" value="<?php echo (int) $year; ?>">
        <div class="table-responsive"><table class="fw-table" id="fw-festivals"><thead><tr><th>Festival</th><th>Date in <?php echo (int) $year; ?></th><th>Confirmed</th><th>Animation</th><th>Sending</th><th></th></tr></thead><tbody>
        <?php foreach ($festivals as $f): $id = (int) $f->festival_id; $var = $f->date_rule === 'variable'; $name = $h($f->name); ?>
        <tr class="<?php echo $f->is_active ? '' : 'is-off'; ?>" data-words="<?php echo $h($f->category); ?>">
            <td><strong><?php echo $name; ?></strong><span class="fw-sub"><?php echo $h($f->region); ?></span></td>
            <td><?php if ($var && $can_manage): ?><input type="date" class="form-control form-control-sm" name="dates[<?php echo $id; ?>]" value="<?php echo $h($f->festival_date); ?>" min="<?php echo $year; ?>-01-01" max="<?php echo $year; ?>-12-31" aria-label="Date of <?php echo $name; ?>"><?php else: echo $f->festival_date ? date('D, d M Y', strtotime($f->festival_date)) : 'Not set'; endif; ?><span class="fw-sub"><?php echo $h($var ? $f->date_note : Festival::ruleLabel($f->date_rule)); ?></span></td>
            <td><?php if ($var): ?><input type="checkbox" class="form-check-input" data-confirm-date name="confirmed[<?php echo $id; ?>]" value="1" <?php echo $f->is_confirmed ? 'checked' : ''; ?> <?php echo $can_manage ? '' : 'disabled'; ?> aria-label="<?php echo $name; ?> date confirmed"><?php else: ?>Yes<?php endif; ?></td>
            <td><?php echo $h(Festival::THEMES[$f->theme][0] ?? $f->theme); ?></td>
            <td><?php echo !$f->is_active ? 'Off' : ($f->auto_send ? '<span class="fw-tag is-approved">Automatic</span>' : 'On approval'); ?></td>
            <td class="text-end"><?php if ($can_manage): ?><button type="button" class="btn btn-outline-primary btn-sm" aria-label="Change <?php echo $name; ?>" data-target="#fw-festival" data-edit="<?php echo $json(['heading' => 'Change ' . $f->name, 'send_time' => substr($f->send_time, 0, 5)] + $ruleFields($f->date_rule) + array_intersect_key((array) $f, $blank)); ?>">Change</button><?php endif; ?></td>
        </tr><?php endforeach; ?></tbody></table></div>
        <?php if ($can_manage): ?><div class="fw-savebar"><button class="btn btn-primary">Save dates</button><button type="button" class="btn btn-outline-secondary" id="fw-tick-all">Tick all shown</button></div><?php endif; ?>
    </form>
</section>
<?php if ($can_manage): ?>
<section class="fw-card"><h3>Import dates for <?php echo (int) $year; ?></h3>
    <p class="fw-help">Save the workbook's Festival Master sheet as CSV. The Date and Festival columns are used, and festivals are matched by name. Imported dates still need confirming.</p>
    <form method="POST" action="index.php?route=wishes/importDates" enctype="multipart/form-data" class="d-flex flex-wrap gap-2"><?php echo $csrf; ?><input type="hidden" name="year" value="<?php echo (int) $year; ?>">
        <input type="file" name="csv" accept=".csv,text/csv" class="form-control" style="max-width:24rem" aria-label="CSV file" required><button class="btn btn-outline-primary">Import dates</button></form>
</section>
<div class="modal fade" id="fw-festival" tabindex="-1" aria-labelledby="fw-festival-t" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-scrollable"><form method="POST" action="index.php?route=wishes/saveFestival" class="modal-content"><?php echo $csrf; ?><input type="hidden" name="festival_id"><input type="hidden" name="year" value="<?php echo (int) $year; ?>">
    <div class="modal-header"><h5 class="modal-title" id="fw-festival-t">Festival</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div class="row g-3">
        <div class="col-md-6"><label class="form-label" for="ff-name">Name</label><input name="name" id="ff-name" class="form-control" maxlength="120" required></div>
        <div class="col-md-6"><label class="form-label" for="ff-greeting">Headline</label><input name="greeting" id="ff-greeting" class="form-control" maxlength="120" placeholder="Happy Diwali"></div>
        <div class="col-md-6"><label class="form-label" for="ff-category">Category</label><input name="category" id="ff-category" class="form-control" maxlength="60"></div>
        <div class="col-md-6"><label class="form-label" for="ff-region">Region or audience</label><input name="region" id="ff-region" class="form-control" maxlength="100"></div>
        <div class="col-md-6"><label class="form-label" for="fw-rule-kind">Date</label><select name="rule_kind" id="fw-rule-kind" class="form-select"><option value="variable">Set each year (lunar or regional)</option><option value="fixed">Same date every year</option><option value="nth">A weekday of a month</option><option value="easter">Counted from Easter</option></select></div>
        <div class="col-md-6"><label class="form-label" for="ff-date_note">Note about the date</label><input name="date_note" id="ff-date_note" class="form-control" maxlength="150"></div>
        <div class="col-12" data-rule="fixed" hidden><div class="row g-2"><div class="col-6"><label class="form-label" for="ff-rule_month">Month</label><?php echo $select('rule_month', $months); ?></div><div class="col-6"><label class="form-label" for="ff-rule_day">Day</label><input type="number" name="rule_day" id="ff-rule_day" min="1" max="31" class="form-control"></div></div></div>
        <div class="col-12" data-rule="nth" hidden><div class="row g-2"><div class="col-4"><label class="form-label" for="ff-rule_nth">Which</label><?php echo $select('rule_nth', [1 => 'First', 2 => 'Second', 3 => 'Third', 4 => 'Fourth', 5 => 'Fifth']); ?></div><div class="col-4"><label class="form-label" for="ff-rule_weekday">Weekday</label><?php echo $select('rule_weekday', Festival::WEEKDAYS); ?></div><div class="col-4"><label class="form-label" for="ff-rule_nth_month">Month</label><?php echo $select('rule_nth_month', $months); ?></div></div></div>
        <div class="col-12" data-rule="easter" hidden><label class="form-label" for="ff-rule_offset">Days from Easter Sunday (minus for before)</label><input type="number" name="rule_offset" id="ff-rule_offset" min="-60" max="60" class="form-control"></div>
        <div class="col-md-4"><label class="form-label" for="ff-theme">Animation</label><?php echo $select('theme', array_map(fn($t) => $t[0], Festival::THEMES)); ?></div>
        <div class="col-md-5"><label class="form-label" for="ff-template_id">Template</label><?php echo $select('template_id', array_column($templates, 'name', 'template_id')); ?></div>
        <div class="col-md-3"><label class="form-label" for="ff-send_time">Send time</label><input type="time" name="send_time" id="ff-send_time" min="<?php echo Wish::DAY_START; ?>" max="20:59" class="form-control" required></div>
        <div class="col-12"><div class="fw-scene" data-scene="confetti" style="height:150px;border-radius:12px"><canvas aria-hidden="true"></canvas></div></div>
        <div class="col-12"><label class="me-4"><input type="checkbox" class="form-check-input me-1" name="is_active" value="1">Active</label><label><input type="checkbox" class="form-check-input me-1" name="show_in_app" value="1">Show the animated banner to employees on the day</label></div>
        <?php if ($can_approve): ?><fieldset class="col-12"><legend class="fs-6 fw-bold">Automatic wishes</legend>
            <label class="d-block mb-2"><input type="checkbox" class="form-check-input me-1" name="auto_send" value="1">Send every year without asking again</label>
            <?php foreach (Festival::AUDIENCES as $k => $l): ?><label class="me-3"><input type="checkbox" class="form-check-input me-1" name="auto_audiences[]" value="<?php echo $k; ?>"><?php echo $l; ?></label><?php endforeach; ?><br>
            <?php foreach (array_diff_key(Festival::CHANNELS, ['whatsapp' => 1]) as $k => $l): ?><label class="me-3"><input type="checkbox" class="form-check-input me-1" name="auto_channels[]" value="<?php echo $k; ?>"><?php echo $l; ?></label><?php endforeach; ?>
            <p class="fw-help mt-2 mb-0">The wish appears <?php echo WishSender::AUTO_LEAD_DAYS; ?> days before, so it can still be changed or cancelled. It waits for a confirmed date. WhatsApp wishes are always approved one by one.</p></fieldset><?php endif; ?>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save festival</button></div></form></div></div>
<?php endif; ?>
