<?php include __DIR__ . '/_top.php';
$kept = $_SESSION['wish_form'] ?? null; unset($_SESSION['wish_form']);
$v = $kept ?? ($wish ? ['audiences' => explode(',', $wish->audiences), 'channels' => explode(',', $wish->channels), 'send_time' => substr($wish->send_time, 0, 5)] + (array) $wish
    : ['festival_date_id' => $selected, 'audiences' => ['employees'], 'channels' => ['email', 'in_app'], 'subject' => '', 'body' => '', 'advance_days' => 0, 'send_time' => '09:00']);
$v += ['festival_date_id' => $selected, 'audiences' => [], 'channels' => [], 'subject' => '', 'body' => '', 'poster_id' => 0, 'whatsapp_template_id' => 0, 'advance_days' => 0, 'send_time' => '09:00'];
$raw = fn($x) => json_encode($x, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$byId = []; foreach ($options as $o) { $byId[$o->festival_date_id] = ['name' => $o->name, 'greeting' => $o->greeting, 'theme' => $o->theme, 'year' => $o->year, 'date' => $o->festival_date, 'confirmed' => (bool) $o->is_confirmed, 'subject' => $o->subject, 'body' => $o->body, 'template' => $o->template_id, 'time' => substr($o->send_time, 0, 5)]; }
$tpl = []; foreach ($templates as $t) { $tpl[$t->template_id] = ['subject' => $t->subject, 'body' => $t->body]; }
?>
<script type="application/json" id="fw-options"><?php echo $raw((object) $byId); ?></script>
<script type="application/json" id="fw-templates"><?php echo $raw((object) $tpl); ?></script>
<div class="row g-4">
    <div class="col-lg-7"><form method="POST" action="index.php?route=wishes/save" class="fw-card" id="fw-compose" data-company="<?php echo $h($company); ?>" data-kept="<?php echo $wish || $kept ? 1 : 0; ?>"><?php echo $csrf; ?><input type="hidden" name="wish_id" value="<?php echo (int) ($wish->wish_id ?? 0); ?>">
        <h3><?php echo $wish ? 'Change wish' : 'New wish'; ?></h3>
        <?php if ($wish && $wish->status === 'approved'): ?><p class="fw-help">This wish is approved. Saving a change sends it back for approval.</p><?php endif; ?>
        <div class="row g-3">
            <div class="col-md-7"><label class="form-label" for="wc-f">Festival</label><select name="festival_date_id" id="wc-f" class="form-select" required><option value="">Choose a festival</option><?php foreach ($options as $o): ?><option value="<?php echo (int) $o->festival_date_id; ?>" <?php echo (int) $v['festival_date_id'] === (int) $o->festival_date_id ? 'selected' : ''; ?>><?php echo $h(date('d M Y', strtotime($o->festival_date)) . ' · ' . $o->name); ?></option><?php endforeach; ?></select></div>
            <div class="col-md-5"><label class="form-label" for="wc-t">Start from a template</label><select name="template" id="wc-t" class="form-select"><option value="">Keep my text</option><?php foreach ($templates as $t): ?><option value="<?php echo (int) $t->template_id; ?>"><?php echo $h($t->name); ?></option><?php endforeach; ?></select></div>
            <fieldset class="col-md-6"><legend class="form-label fs-6">Send to</legend><?php foreach (Festival::AUDIENCES as $k => $l): ?><label class="d-block"><input type="checkbox" class="form-check-input me-2" name="audiences[]" value="<?php echo $k; ?>" <?php echo in_array($k, (array) $v['audiences'], true) ? 'checked' : ''; ?>><?php echo $l; ?></label><?php endforeach; ?></fieldset>
            <fieldset class="col-md-6"><legend class="form-label fs-6">Send by</legend><?php foreach (Festival::CHANNELS as $k => $l): ?><label class="d-block"><input type="checkbox" class="form-check-input me-2" name="channels[]" value="<?php echo $k; ?>" <?php echo in_array($k, (array) $v['channels'], true) ? 'checked' : ''; ?>><?php echo $l . ($k === 'in_app' ? ' (employees only)' : ''); ?></label><?php endforeach; ?></fieldset>
            <div class="col-12" id="fw-wa" hidden><label class="form-label" for="wc-w">WhatsApp template</label><select name="whatsapp_template_id" id="wc-w" class="form-select"><option value="">Choose an approved template</option><?php foreach ($wa_templates as $t): ?><option value="<?php echo (int) $t->template_id; ?>" <?php echo (int) $v['whatsapp_template_id'] === (int) $t->template_id ? 'selected' : ''; ?>><?php echo $h("{$t->name}: " . mb_strimwidth($t->body_text, 0, 90, '…')); ?></option><?php endforeach; ?></select>
                <p class="fw-help mb-0 mt-1">WhatsApp sends the wording Meta approved, not the message below. {{1}} becomes the name, {{2}} the festival and {{3}} the company. Send only to people who agreed to WhatsApp messages.</p></div>
            <div class="col-12"><label class="form-label" for="wc-s">Subject</label><input name="subject" id="wc-s" class="form-control" maxlength="150" value="<?php echo $h($v['subject']); ?>" required></div>
            <div class="col-12"><label class="form-label" for="wc-b">Message</label><textarea name="body" id="wc-b" class="form-control" rows="5" maxlength="2000" required><?php echo $h($v['body']); ?></textarea><p class="fw-help mb-0 mt-1">You can use {name}, {festival}, {company_name} and {year}. "Dear {name}" is added for you.</p></div>
            <div class="col-12"><label class="form-label" for="wc-p">Poster</label><select name="poster_id" id="wc-p" class="form-select"><option value="">No poster</option><?php foreach ($posters as $p): ?><option value="<?php echo (int) $p->poster_id; ?>" data-src="index.php?route=file/show&amp;key=<?php echo $h(urlencode($p->storage_key)); ?>" <?php echo (int) $v['poster_id'] === (int) $p->poster_id ? 'selected' : ''; ?>><?php echo $h($p->title . ($p->festival_name ? " ({$p->festival_name})" : '')); ?></option><?php endforeach; ?></select></div>
            <div class="col-6"><label class="form-label" for="wc-a">Days before the festival</label><input type="number" name="advance_days" id="wc-a" min="0" max="<?php echo Wish::MAX_ADVANCE_DAYS; ?>" class="form-control" value="<?php echo (int) $v['advance_days']; ?>"></div>
            <div class="col-6"><label class="form-label" for="wc-h">Time</label><input type="time" name="send_time" id="wc-h" min="<?php echo Wish::DAY_START; ?>" max="20:59" class="form-control" value="<?php echo $h($v['send_time']); ?>" required></div>
            <p class="fw-help mb-0" id="fw-when" aria-live="polite"></p>
            <div class="col-12"><button class="btn btn-primary">Save and check recipients</button></div>
        </div></form></div>
    <div class="col-lg-5"><div class="fw-preview"><div class="fw-mini">
        <div class="fw-scene" id="fw-live-scene" data-scene="confetti" data-focus="centre"><canvas aria-hidden="true"></canvas></div>
        <img id="fw-live-poster" alt="Chosen poster" hidden>
        <div class="fw-mini-text"><span class="fw-sub" id="fw-live-subject"></span><h4 id="fw-live-title"></h4><p id="fw-live-body"></p></div>
    </div><p class="fw-help mt-2">People see this animation on their card page. Email programs do not play animation, so the email shows a still card with a button that opens it.</p></div></div>
</div>
