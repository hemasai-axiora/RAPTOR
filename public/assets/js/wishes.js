/** Festival & Wishes pages: edit dialogs, live preview, filters and full-screen animation. */
(function () {
    'use strict';
    const $ = (s, root) => (root || document).querySelector(s), all = (s, root) => [...(root || document).querySelectorAll(s)];

    all('form[data-confirm]').forEach((f) => f.addEventListener('submit', (e) => { if (!window.confirm(f.dataset.confirm)) { e.preventDefault(); } }));

    all('[data-filter]').forEach((input) => input.addEventListener('input', () => {
        const q = input.value.trim().toLowerCase();
        all(input.dataset.filter).forEach((row) => { row.hidden = q !== '' && !row.textContent.toLowerCase().includes(q) && !(row.dataset.words || '').toLowerCase().includes(q); });
    }));

    // "Confirm all shown" follows the search box.
    const tickAll = $('#fw-tick-all');
    if (tickAll) { tickAll.addEventListener('click', () => all('tbody tr:not([hidden]) input[data-confirm-date]').forEach((b) => { if ($('input[type="date"]', b.closest('tr')).value) { b.checked = true; } })); }

    // Dialogs filled from the row's data.
    function fill(form, data) {
        form.reset();
        all('[name]', form).forEach((el) => {
            const key = el.name.replace('[]', '');
            if (!(key in data)) { return; }
            if (el.type === 'checkbox') { el.checked = el.name.endsWith('[]') ? String(data[key]).split(',').includes(el.value) : Number(data[key]) === 1; }
            else { el.value = data[key] === null ? '' : data[key]; }
        });
        form.dispatchEvent(new Event('fw:filled'));
    }
    all('[data-edit]').forEach((btn) => btn.addEventListener('click', () => {
        const modal = $(btn.dataset.target), data = JSON.parse(btn.dataset.edit);
        $('.modal-title', modal).textContent = data.heading;
        fill($('form', modal), data);
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }));
    const kind = $('#fw-rule-kind');
    if (kind) {
        const sync = () => all('[data-rule]').forEach((el) => { el.hidden = el.dataset.rule !== kind.value; });
        kind.addEventListener('change', sync); kind.form.addEventListener('fw:filled', sync); sync();
        const theme = kind.form.elements.theme, scene = $('.fw-scene', kind.form), show = () => window.FestivalScenes.set(scene, theme.value);
        theme.addEventListener('change', show); kind.form.addEventListener('fw:filled', show);
    }

    // Automate Wishes: sync festival defaults on Create, and populate View modal.
    const autoForm = $('#fw-auto-form');
    if (autoForm) {
        const festSel = $('#fa-festival_id', autoForm);
        let isCreate = false;
        autoForm.addEventListener('fw:filled', () => {
            isCreate = $('.modal-title', autoForm.closest('.modal')).textContent.startsWith('Create');
        });
        festSel.addEventListener('change', () => {
            if (!isCreate) { return; }
            const opt = festSel.selectedOptions[0];
            if (opt && opt.dataset.template) { $('#fa-template_id', autoForm).value = opt.dataset.template; }
            if (opt && opt.dataset.time) { $('#fa-send_time', autoForm).value = opt.dataset.time; }
        });
    }
    all('[data-auto-view]').forEach((btn) => btn.addEventListener('click', () => {
        const d = JSON.parse(btn.dataset.autoView), modal = $('#fw-auto-view');
        $('#fv-greeting', modal).textContent = d.greeting || d.name;
        $('#fv-subject', modal).textContent = d.subject || '';
        $('#fv-body', modal).textContent = d.body || '';
        $('#fv-name', modal).textContent = d.name;
        $('#fv-date', modal).textContent = d.date_label;
        $('#fv-time', modal).textContent = d.time_label;
        $('#fv-audiences', modal).textContent = d.audiences_label;
        $('#fv-channels', modal).textContent = d.channels_label;
        const st = $('#fv-status', modal);
        st.textContent = d.status_label;
        st.className = 'fw-tag ' + (d.status_class || 'is-approved');
        const link = $('#fv-wish-link', modal);
        if (d.wish_id) { link.href = 'index.php?route=wishes/show/' + d.wish_id; link.hidden = false; } else { link.hidden = true; }
        window.FestivalScenes.set($('#fv-scene', modal), d.theme || 'confetti');
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }));

    // Full-screen animation.
    all('button.fw-scene').forEach((b) => b.addEventListener('click', () => {
        const d = document.createElement('dialog'); d.className = 'fw-stage'; d.setAttribute('aria-label', b.getAttribute('aria-label'));
        d.innerHTML = '<div class="fw-scene"><canvas aria-hidden="true"></canvas><button type="button" class="btn btn-light">Close</button></div>';
        document.body.append(d);
        const scene = d.firstChild; scene.dataset.scene = b.dataset.scene; scene.dataset.focus = 'centre';
        $('.btn', d).addEventListener('click', () => d.close()); d.addEventListener('close', () => d.remove());
        d.showModal(); window.FestivalScenes.mount(scene);
    }));

    // Composer.
    const form = $('#fw-compose');
    if (form) {
        const f = form.elements, options = JSON.parse($('#fw-options').textContent), templates = JSON.parse($('#fw-templates').textContent);
        const scene = $('#fw-live-scene'), chosen = () => options[f.festival_date_id.value];
        const short = (n) => n.replace(/\s*\([^)]*\)|\s+\/\s.*$|\s+begins\b/g, '').trim() || n;
        const render = (s) => { const o = chosen(), v = { name: 'Priya', festival: o ? short(o.name) : 'the festival', company_name: form.dataset.company, year: o ? o.year : '' }; return s.replace(/\{(\w+)\}/g, (m, k) => (k in v ? v[k] : m)); };
        const preview = () => {
            const o = chosen();
            $('#fw-live-title').textContent = o ? o.greeting : 'Choose a festival';
            $('#fw-live-subject').textContent = render(f.subject.value); $('#fw-live-body').textContent = render(f.body.value);
            const pic = f.poster_id.selectedOptions[0], img = $('#fw-live-poster'), src = pic && pic.dataset.src;
            img.hidden = !src; if (src && img.getAttribute('src') !== src) { img.src = src; }
            if (o && scene.dataset.scene !== o.theme) { window.FestivalScenes.set(scene, o.theme); }
            $('#fw-wa').hidden = !form.querySelector('input[value="whatsapp"]').checked;
            const when = $('#fw-when');
            if (o) { const d = new Date(o.date + 'T12:00'); d.setDate(d.getDate() - Number(f.advance_days.value || 0)); when.textContent = 'Sends ' + d.toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }) + ' at ' + f.send_time.value + (o.confirmed ? '' : '. The festival date still needs to be confirmed.'); } else { when.textContent = ''; }
        };
        let typed = form.dataset.kept === '1';
        const use = (t) => { if (t) { f.subject.value = t.subject; f.body.value = t.body; typed = false; } };
        f.festival_date_id.addEventListener('change', () => { const o = chosen(); if (o && !typed) { use(o); f.template.value = o.template; f.send_time.value = o.time; } preview(); });
        f.template.addEventListener('change', () => { use(templates[f.template.value]); preview(); });
        [f.subject, f.body].forEach((el) => el.addEventListener('input', () => { typed = true; }));
        form.addEventListener('input', preview); form.addEventListener('change', preview);
        if (chosen() && !typed) { const o = chosen(); use(o); f.template.value = o.template; f.send_time.value = o.time; }
        preview();
    }
})();
