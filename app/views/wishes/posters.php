<?php include __DIR__ . '/_top.php'; ?>
<?php if ($can_manage): ?><section class="fw-card"><h3>Add a poster</h3>
    <form method="POST" action="index.php?route=wishes/uploadPoster" enctype="multipart/form-data" class="row g-3 align-items-end"><?php echo $csrf; ?>
        <div class="col-md-3"><label class="form-label" for="fp-t">Title</label><input name="title" id="fp-t" class="form-control" maxlength="100" required></div>
        <div class="col-md-4"><label class="form-label" for="fp-f">Festival</label><select name="festival_id" id="fp-f" class="form-select"><option value="">Any festival</option><?php foreach ($festivals as $f): ?><option value="<?php echo (int) $f->festival_id; ?>"><?php echo $h($f->name); ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label" for="fp-p">Picture (JPG, PNG or WebP, up to 3 MB)</label><input type="file" name="poster" id="fp-p" accept="image/jpeg,image/png,image/webp" class="form-control" required></div>
        <div class="col-md-2"><button class="btn btn-primary w-100">Add poster</button></div></form></section><?php endif; ?>
<section class="fw-card"><h3>Posters</h3>
    <?php if (!$posters): ?><p class="fw-help mb-0">No posters yet. Wishes without one use the festival animation.</p><?php endif; ?>
    <div class="fw-gallery"><?php foreach ($posters as $p): ?><figure><img src="index.php?route=file/show&amp;key=<?php echo $h(urlencode($p->storage_key)); ?>" alt="<?php echo $h($p->title); ?>" loading="lazy">
        <figcaption class="d-flex justify-content-between align-items-start gap-2"><span><?php echo $h($p->title); ?><span class="fw-sub"><?php echo $h($p->festival_name ?? 'Any festival'); ?></span></span><?php if ($can_manage): ?><form method="POST" action="index.php?route=wishes/archivePoster" data-confirm="Archive this poster?"><?php echo $csrf; ?><input type="hidden" name="poster_id" value="<?php echo (int) $p->poster_id; ?>"><button class="btn btn-outline-danger btn-sm">Archive</button></form><?php endif; ?></figcaption></figure><?php endforeach; ?></div>
</section>
