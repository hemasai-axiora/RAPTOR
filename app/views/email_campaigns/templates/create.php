<?php
// Raptor CRM - Template Visual Editor with Live Preview
?>
<div class="container-fluid px-0">
    <div class="d-flex align-items-center mb-4 gap-3">
        <a href="index.php?route=email_campaigns/templates" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
            <h3 class="fw-bold mb-1"><?php echo $template ? 'Edit Email Template' : 'Create Email Template'; ?></h3>
            <p class="text-secondary small mb-0">Craft responsive, table-based HTML email with auto-generated plain-text alternative.</p>
        </div>
    </div>

    <!-- Flash Messages -->
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show border-0 shadow-sm" role="alert">
            <i class="fa-solid fa-triangle-exclamation me-2"></i><?php echo $_SESSION['flash_error']; unset($_SESSION['flash_error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <form method="POST" action="index.php?route=email_campaigns/templateSave" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ($csrf_token ?? ''); ?>">
        <?php if ($template): ?>
            <input type="hidden" name="template_id" value="<?php echo $template->template_id; ?>">
        <?php endif; ?>

        <!-- Top Settings Row -->
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body p-3">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Template Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control form-control-sm" placeholder="e.g. Monthly Newsletter 2026" value="<?php echo htmlspecialchars($template->name ?? ''); ?>" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Category</label>
                        <select name="category" class="form-select form-select-sm">
                            <option value="personal" <?php echo (($template->category ?? '') === 'personal') ? 'selected' : ''; ?>>Personal / Outreach</option>
                            <option value="newsletter" <?php echo (($template->category ?? '') === 'newsletter') ? 'selected' : ''; ?>>Newsletter</option>
                            <option value="announcement" <?php echo (($template->category ?? '') === 'announcement') ? 'selected' : ''; ?>>Corporate Announcement</option>
                            <option value="promotional" <?php echo (($template->category ?? '') === 'promotional') ? 'selected' : ''; ?>>Product / Promotional</option>
                            <option value="transactional" <?php echo (($template->category ?? '') === 'transactional') ? 'selected' : ''; ?>>Notification / Alerts</option>
                            <option value="general" <?php echo (($template->category ?? 'general') === 'general') ? 'selected' : ''; ?>>General</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold">Intent</label>
                        <select name="communication_intent" class="form-select form-select-sm">
                            <option value="promotional" <?php echo (($template->communication_intent ?? 'promotional') === 'promotional') ? 'selected' : ''; ?>>Promotional</option>
                            <option value="personal_style" <?php echo (($template->communication_intent ?? '') === 'personal_style') ? 'selected' : ''; ?>>Personal-Style</option>
                            <option value="operational" <?php echo (($template->communication_intent ?? '') === 'operational') ? 'selected' : ''; ?>>Operational</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Default Subject Line</label>
                        <input type="text" name="subject_default" class="form-control form-control-sm" placeholder="Subject for this template" value="<?php echo htmlspecialchars($template->subject_default ?? ''); ?>">
                    </div>
                </div>
            </div>
        </div>

        <!-- Merge Tags Palette Bar -->
        <div class="card border-0 shadow-sm mb-3 bg-light">
            <div class="card-body p-2 d-flex flex-wrap align-items-center gap-1">
                <span class="small fw-bold text-muted me-2"><i class="fa-solid fa-tags me-1"></i>Insert Tag:</span>
                <?php foreach ($merge_tags as $tag => $label): ?>
                    <button type="button" class="btn btn-xs btn-outline-secondary py-1 px-2 btn-insert-tag" data-tag="<?php echo htmlspecialchars($tag); ?>" title="<?php echo htmlspecialchars($label); ?>" style="font-size: 0.75rem;">
                        <code><?php echo htmlspecialchars($tag); ?></code>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Editor & Live Split-Screen Preview -->
        <div class="row g-3 mb-4">
            <!-- Left: HTML Code / Plain Text Tabs -->
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white py-2">
                        <ul class="nav nav-tabs card-header-tabs" id="editorTabs" role="tablist">
                            <li class="nav-item">
                                <button class="nav-link active small fw-bold" id="html-tab" data-bs-toggle="tab" data-bs-target="#tab-html" type="button"><i class="fa-brands fa-html5 text-danger me-1"></i>HTML Source</button>
                            </li>
                            <li class="nav-item">
                                <button class="nav-link small fw-bold" id="plain-tab" data-bs-toggle="tab" data-bs-target="#tab-plain" type="button"><i class="fa-solid fa-align-left text-primary me-1"></i>Plain Text (Alternative)</button>
                            </li>
                        </ul>
                    </div>
                    <div class="card-body p-0">
                        <div class="tab-content h-100">
                            <!-- HTML Editor Tab -->
                            <div class="tab-pane fade show active p-3" id="tab-html">
                                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                    <span class="small text-muted">Paste HTML or plain draft text below (max 100 KB).</span>
                                    <div class="d-flex align-items-center gap-2">
                                        <button type="button" class="btn btn-outline-success btn-xs py-1 px-2" id="btn-tpl-convert-to-html"><i class="fa-solid fa-wand-magic-sparkles me-1"></i>Convert Draft to Clean HTML</button>
                                        <span class="badge bg-secondary-subtle text-secondary" id="html-size-badge">0 KB</span>
                                    </div>
                                </div>
                                <textarea name="html_content" id="html_content" rows="22" class="form-control font-monospace small" style="font-size: 13px; line-height: 1.4; resize: vertical;" placeholder="Paste HTML or plain text email draft here..."><?php echo htmlspecialchars($template->html_content ?? CampaignTemplate::getPrebuiltTemplateAnnouncement()); ?></textarea>
                            </div>
                            <!-- Plain Text Tab -->
                            <div class="tab-pane fade p-3" id="tab-plain">
                                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                    <span class="small text-muted">Mandatory plain-text part for non-HTML mail clients.</span>
                                    <div class="d-flex gap-2">
                                        <button type="button" class="btn btn-outline-success btn-xs py-1 px-2" id="btn-tpl-plain-to-html"><i class="fa-solid fa-wand-magic-sparkles me-1"></i>Convert Plain Text to Clean HTML</button>
                                        <button type="button" class="btn btn-outline-primary btn-xs py-1 px-2" id="btn-sync-plain"><i class="fa-solid fa-arrows-rotate me-1"></i>Auto-Generate from HTML</button>
                                    </div>
                                </div>
                                <textarea name="plain_text_content" id="plain_text_content" rows="22" class="form-control font-monospace small" style="font-size: 13px; line-height: 1.4; resize: vertical;" placeholder="Plain text alternative will auto-generate if left blank..."><?php echo htmlspecialchars($template->plain_text_content ?? ''); ?></textarea>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Right: Live Sandboxed Preview -->
            <div class="col-lg-6">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                        <span class="small fw-bold text-primary"><i class="fa-solid fa-eye me-1"></i>Live Render Preview</span>
                        <div class="btn-group btn-group-sm">
                            <button type="button" class="btn btn-outline-secondary active btn-preview-size" data-width="100%"><i class="fa-solid fa-desktop me-1"></i>Desktop</button>
                            <button type="button" class="btn btn-outline-secondary btn-preview-size" data-width="380px"><i class="fa-solid fa-mobile-screen me-1"></i>Mobile (380px)</button>
                        </div>
                    </div>
                    <div class="card-body p-2 bg-light d-flex justify-content-center align-items-stretch" style="min-height: 480px;">
                        <iframe id="preview-frame" style="width: 100%; height: 520px; border: 1px solid #cbd5e1; border-radius: 6px; background: #ffffff;" sandbox="allow-same-origin"></iframe>
                    </div>
                </div>
            </div>
        </div>

        <!-- PDF & Video Attachments Card -->
        <?php
            $existingPdfPath = $template->pdf_attachment_path ?? '';
            $existingPdfName = $template->pdf_attachment_name ?? '';
            $existingVideoUrl = $template->video_url ?? '';
            $existingVideoTitle = $template->video_title ?? '';
        ?>
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center">
                <span class="small fw-bold text-dark"><i class="fa-solid fa-paperclip text-primary me-1"></i>PDF Attachment &amp; Video Option</span>
                <span class="small text-muted">PDFs are sent as real email attachments (max 5 MB). Videos use an inbox-safe playable link/card.</span>
            </div>
            <div class="card-body p-3">
                <div class="row g-3">
                    <!-- PDF Upload -->
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold"><i class="fa-solid fa-file-pdf text-danger me-1"></i>Attach PDF Document (Optional)</label>
                        <input type="file" name="pdf_file" id="tpl_pdf_file" class="form-control form-control-sm" accept=".pdf,application/pdf">
                        <?php if (!empty($existingPdfPath)): ?>
                            <div class="mt-2 d-flex align-items-center justify-content-between bg-light border rounded px-2 py-1 small">
                                <span class="text-truncate">
                                    <i class="fa-solid fa-file-pdf text-danger me-1"></i>
                                    <a href="<?php echo htmlspecialchars($existingPdfPath); ?>" target="_blank" class="text-decoration-none fw-semibold"><?php echo htmlspecialchars($existingPdfName ?: basename($existingPdfPath)); ?></a>
                                </span>
                                <label class="form-check-label text-danger ms-2 small text-nowrap">
                                    <input type="checkbox" name="remove_pdf" value="1" class="form-check-input me-1">Remove
                                </label>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Video Link / Upload -->
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold"><i class="fa-solid fa-video text-primary me-1"></i>Attach / Link Video (URL or MP4, max 100 MB)</label>
                        <div class="row g-2">
                            <div class="col-sm-7">
                                <input type="url" name="video_url" id="tpl_video_url" class="form-control form-control-sm" placeholder="Paste YouTube / Vimeo / MP4 URL..." value="<?php echo htmlspecialchars($existingVideoUrl); ?>">
                            </div>
                            <div class="col-sm-5">
                                <input type="text" name="video_title" id="tpl_video_title" class="form-control form-control-sm" placeholder="Button Title (both URL & MP4)" value="<?php echo htmlspecialchars($existingVideoTitle); ?>">
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2 mt-2 flex-wrap">
                            <input type="file" name="video_file" id="tpl_video_file" class="form-control form-control-sm" style="max-width: 240px;" accept="video/mp4,video/webm,video/quicktime">
                            <button type="button" class="btn btn-outline-primary btn-xs py-1 px-2" id="btn-insert-video-card">
                                <i class="fa-solid fa-circle-play me-1"></i>Insert Video Card into Email
                            </button>
                            <span class="small text-muted d-none" id="tpl-video-upload-status"></span>
                            <?php if (!empty($existingVideoUrl)): ?>
                                <label class="form-check-label text-danger small text-nowrap ms-auto">
                                    <input type="checkbox" name="remove_video" value="1" class="form-check-input me-1">Remove
                                </label>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mb-5">
            <a href="index.php?route=email_campaigns/templates" class="btn btn-outline-secondary">Cancel</a>
            <button type="submit" class="btn btn-primary px-4"><i class="fa-solid fa-check me-2"></i>Save Template</button>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const htmlArea = document.getElementById('html_content');
    const plainArea = document.getElementById('plain_text_content');
    const previewFrame = document.getElementById('preview-frame');
    const sizeBadge = document.getElementById('html-size-badge');
    const btnSyncPlain = document.getElementById('btn-sync-plain');

    function updatePreview() {
        const raw = htmlArea.value;
        const bytes = new Blob([raw]).size;
        const kb = (bytes / 1024).toFixed(1);
        sizeBadge.textContent = kb + ' KB / 100 KB';
        if (bytes > 102400) {
            sizeBadge.className = 'badge bg-danger';
        } else {
            sizeBadge.className = 'badge bg-secondary-subtle text-secondary';
        }

        // Mock sample merge tags for live rendering
        let rendered = raw
            .replace(/\{\{\s*first_name(?:\|([^}]+))?\s*\}\}/g, '$1' || 'John')
            .replace(/\{\{\s*last_name\s*\}\}/g, 'Doe')
            .replace(/\{\{\s*company_name\s*\}\}/g, 'Acme Corp')
            .replace(/\{\{\s*unsubscribe_url\s*\}\}/g, '#preview-unsubscribe')
            .replace(/\{\{\s*company_address\s*\}\}/g, 'Axiora Global Solutions, Cyber City, Hyderabad, India')
            .replace(/\{\{\s*current_year\s*\}\}/g, '2026');

        const doc = previewFrame.contentDocument || previewFrame.contentWindow.document;
        doc.open();
        doc.write(rendered);
        doc.close();
    }

    htmlArea.addEventListener('input', updatePreview);
    updatePreview();

    // Responsive toggle
    document.querySelectorAll('.btn-preview-size').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('.btn-preview-size').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            previewFrame.style.width = this.getAttribute('data-width');
        });
    });

    // Tag insertion
    document.querySelectorAll('.btn-insert-tag').forEach(btn => {
        btn.addEventListener('click', function() {
            const tag = this.getAttribute('data-tag');
            const start = htmlArea.selectionStart;
            const end = htmlArea.selectionEnd;
            htmlArea.value = htmlArea.value.substring(0, start) + tag + htmlArea.value.substring(end);
            htmlArea.focus();
            htmlArea.selectionStart = htmlArea.selectionEnd = start + tag.length;
            updatePreview();
        });
    });

    // Auto-generate plain text
    btnSyncPlain.addEventListener('click', function() {
        let text = htmlArea.value
            .replace(/<style[^>]*>.*?<\/style>/gis, '')
            .replace(/<script[^>]*>.*?<\/script>/gis, '')
            .replace(/<a\s+[^>]*href=["']([^"']*)["'][^>]*>(.*?)<\/a>/gis, '$2 ($1)')
            .replace(/<\/(h[1-6]|p|div|tr)>/gi, '\n\n')
            .replace(/<br\s*\/?>/gi, '\n')
            .replace(/<li[^>]*>/gi, '• ')
            .replace(/<\/li>/gi, '\n');
        
        const temp = document.createElement('div');
        temp.innerHTML = text;
        plainArea.value = (temp.textContent || temp.innerText || '').trim();
    });

    function convertTplDraftToHtml(rawText) {
        if (!rawText || !rawText.trim()) return '';
        const trimmed = rawText.trim();
        if (/<(?:html|body|div|table|p)\b/i.test(trimmed)) return trimmed;

        const lines = trimmed.split(/\r?\n/);
        let htmlLines = [];
        let inList = false;
        for (let i = 0; i < lines.length; i++) {
            let line = lines[i].trim();
            if (!line) {
                if (inList) { htmlLines.push('</ul>'); inList = false; }
                continue;
            }
            if (/^[•\-\*\+·●]\s*/.test(line)) {
                if (!inList) {
                    htmlLines.push('<ul style="padding-left:20px;margin:0 0 16px;">');
                    inList = true;
                }
                let item = line.replace(/^[•\-\*\+·●]\s*/, '').replace(/(https?:\/\/[^\s]+)/g, '<a href="$1" style="color:#2563eb;text-decoration:underline;">$1</a>');
                htmlLines.push('<li style="margin-bottom:5px;">' + item + '</li>');
                continue;
            } else if (inList) {
                htmlLines.push('</ul>');
                inList = false;
            }
            line = line.replace(/(https?:\/\/[^\s]+)/g, '<a href="$1" style="color:#2563eb;text-decoration:underline;">$1</a>');
            htmlLines.push('<p style="margin:0 0 14px 0;">' + line + '</p>');
        }
        if (inList) htmlLines.push('</ul>');

        return `<!DOCTYPE html>
<html>
<head>
  <meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
</head>
<body style="margin:0;padding:0;background-color:#ffffff;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1e293b;">
  <div style="width:100%;padding:8px 4px;font-size:15px;line-height:1.65;color:#1e293b;">
${htmlLines.join('\n')}
  </div>
</body>
</html>`;
    }

    const btnConvertHtml = document.getElementById('btn-tpl-convert-to-html');
    if (btnConvertHtml) {
        btnConvertHtml.addEventListener('click', function() {
            const raw = htmlArea.value.trim();
            if (!raw) { alert('Please enter or paste text first.'); return; }
            htmlArea.value = convertTplDraftToHtml(raw);
            updatePreview();
        });
    }

    const btnConvertPlain = document.getElementById('btn-tpl-plain-to-html');
    if (btnConvertPlain) {
        btnConvertPlain.addEventListener('click', function() {
            const raw = plainArea.value.trim();
            if (!raw) { alert('Please enter plain text first.'); return; }
            htmlArea.value = convertTplDraftToHtml(raw);
            updatePreview();
            const htmlTab = document.getElementById('html-tab');
            if (htmlTab && window.bootstrap && bootstrap.Tab) new bootstrap.Tab(htmlTab).show();
        });
    }

    const btnInsertVideoCard = document.getElementById('btn-insert-video-card');
    if (btnInsertVideoCard) {
        const insertTplVideoCard = function(vidUrl, vidTitle) {
            const safeTitle = (vidTitle || '').trim() || 'Watch Video Presentation';
            const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            const cardHtml = '\n<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:20px 0;background-color:#0f172a;border-radius:10px;overflow:hidden;">\n  <tr>\n    <td align="center" style="padding:28px 20px;">\n      <a href="' + esc(vidUrl) + '" target="_blank" style="display:inline-block;text-decoration:none;color:#ffffff;">\n        <div style="width:56px;height:56px;line-height:56px;border-radius:50%;background-color:#2563eb;color:#ffffff;font-size:22px;font-weight:bold;margin:0 auto 12px auto;">&#9658;</div>\n        <div style="font-size:17px;font-weight:700;color:#ffffff;margin-bottom:6px;">' + esc(safeTitle) + '</div>\n        <div style="font-size:13px;color:#cbd5e1;">Click here to watch the video</div>\n      </a>\n    </td>\n  </tr>\n</table>\n';

            if (/<\/body>/i.test(htmlArea.value)) {
                htmlArea.value = htmlArea.value.replace(/<\/body>/i, cardHtml + '</body>');
            } else {
                htmlArea.value += cardHtml;
            }
            updatePreview();
        };

        btnInsertVideoCard.addEventListener('click', function() {
            const vidUrlInput = document.getElementById('tpl_video_url');
            const vidTitleInput = document.getElementById('tpl_video_title');
            const vidFileInput = document.getElementById('tpl_video_file');
            const statusEl = document.getElementById('tpl-video-upload-status');

            const vidUrl = vidUrlInput ? vidUrlInput.value.trim() : '';
            const vidTitle = (vidTitleInput && vidTitleInput.value.trim()) ? vidTitleInput.value.trim() : 'Watch Video Presentation';
            const hasFile = !!(vidFileInput && vidFileInput.files && vidFileInput.files[0]);

            if (hasFile) {
                const file = vidFileInput.files[0];
                if (file.size > 100 * 1024 * 1024) {
                    alert('Video file exceeds the 100 MB upload limit. Paste an external video link instead.');
                    return;
                }
                const csrfInput = tplForm ? tplForm.querySelector('input[name="csrf_token"]') : document.querySelector('input[name="csrf_token"]');
                const fd = new FormData();
                if (csrfInput) fd.append('csrf_token', csrfInput.value);
                fd.append('video_file', file);
                fd.append('video_title', vidTitle);

                btnInsertVideoCard.disabled = true;
                btnInsertVideoCard.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i>Uploading Video...';
                if (statusEl) {
                    statusEl.textContent = 'Uploading ' + file.name + '...';
                    statusEl.className = 'small text-primary';
                }

                fetch('index.php?route=email_campaigns/uploadMediaAjax', {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    body: fd
                })
                .then(res => res.text().then(txt => {
                    try { return { ok: res.ok, status: res.status, data: JSON.parse(txt) }; }
                    catch (e) { return { ok: false, status: res.status, data: { error: txt || ('HTTP ' + res.status) } }; }
                }))
                .then(r => {
                    btnInsertVideoCard.disabled = false;
                    btnInsertVideoCard.innerHTML = '<i class="fa-solid fa-circle-play me-1"></i>Insert Video Card into Email';
                    if (!r.ok || !r.data || !r.data.success || !r.data.video_url) {
                        const errTxt = (r.data && r.data.error) ? String(r.data.error).replace(/<[^>]*>/g, ' ').trim() : ('Upload failed (HTTP ' + r.status + ')');
                        if (statusEl) {
                            statusEl.textContent = errTxt;
                            statusEl.className = 'small text-danger';
                        }
                        alert(errTxt);
                        return;
                    }
                    if (vidUrlInput) vidUrlInput.value = r.data.video_url;
                    if (vidFileInput) vidFileInput.value = '';
                    if (statusEl) {
                        statusEl.textContent = 'Uploaded & inserted: ' + vidTitle;
                        statusEl.className = 'small text-success';
                    }
                    insertTplVideoCard(r.data.video_url, vidTitle);
                })
                .catch(() => {
                    btnInsertVideoCard.disabled = false;
                    btnInsertVideoCard.innerHTML = '<i class="fa-solid fa-circle-play me-1"></i>Insert Video Card into Email';
                    if (statusEl) {
                        statusEl.textContent = 'Network error uploading video.';
                        statusEl.className = 'small text-danger';
                    }
                    alert('Network error uploading video.');
                });
                return;
            }

            if (!vidUrl) {
                alert('Paste a Video URL or select an MP4 file first.');
                return;
            }
            if (statusEl) {
                statusEl.textContent = 'Inserted card: ' + vidTitle;
                statusEl.className = 'small text-success';
            }
            insertTplVideoCard(vidUrl, vidTitle);
        });
    }

    const tplForm = htmlArea.closest('form');
    if (tplForm) {
        tplForm.addEventListener('submit', function(e) {
            const pdfInput = tplForm.querySelector('input[name="pdf_file"]');
            if (pdfInput && pdfInput.files && pdfInput.files[0] && pdfInput.files[0].size > 5 * 1024 * 1024) {
                e.preventDefault();
                alert('PDF attachment exceeds the 5 MB limit.');
                return;
            }
            const vidInput = tplForm.querySelector('input[name="video_file"]');
            if (vidInput && vidInput.files && vidInput.files[0] && vidInput.files[0].size > 100 * 1024 * 1024) {
                e.preventDefault();
                alert('Video file exceeds the 100 MB upload limit. Paste an external video link instead.');
                return;
            }
            if (!htmlArea.value.trim() && plainArea.value.trim()) {
                htmlArea.value = convertTplDraftToHtml(plainArea.value);
            } else if (htmlArea.value.trim() && !/<[a-z][\s\S]*>/i.test(htmlArea.value.trim())) {
                htmlArea.value = convertTplDraftToHtml(htmlArea.value);
            }
            if (!htmlArea.value.trim()) {
                e.preventDefault();
                alert('Please provide email content before saving the template.');
            }
        });
    }
});
</script>

