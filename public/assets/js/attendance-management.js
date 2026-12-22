// Day dialog on the muster and calendar, employee search in pick lists, and small form toggles.
(function () {
    const modalEl = document.getElementById('attm-day-modal');
    const text = (sel, v) => { const el = modalEl.querySelector(sel); if (el) { el.textContent = v; } };

    if (modalEl) {
        const modal = () => bootstrap.Modal.getOrCreateInstance(modalEl);
        document.addEventListener('click', (ev) => {
            const cell = ev.target.closest('[data-attm-day]');
            if (!cell) { return; }
            const d = cell.dataset;
            text('[data-f=title]', d.name + ' — ' + d.dateLabel);
            text('[data-f=status]', d.label || 'Not marked');
            text('[data-f=shift]', d.shift);
            text('[data-f=times]', (d.login || '—') + ' to ' + (d.logout || '—') + (d.hours ? ' (' + d.hours + ')' : ''));
            text('[data-f=flags]', d.flags || 'None');
            modalEl.querySelectorAll('[name=user_id]').forEach((i) => { i.value = d.user; });
            modalEl.querySelectorAll('[name="user_ids[]"]').forEach((i) => { i.value = d.user; });
            modalEl.querySelectorAll('[name=work_date], [name=from]').forEach((i) => { i.value = d.date; });
            const setVal = (name, v) => { const i = modalEl.querySelector('[name="' + name + '"]'); if (i) { i.value = v || ''; } };
            setVal('login', d.login); setVal('logout', d.logout);
            const code = modalEl.querySelector('[name=code]');
            if (code) { code.value = Array.from(code.options).some((o) => o.value === d.code) ? d.code : ''; }
            const shift = modalEl.querySelector('[name="shift_ids[]"]');
            if (shift && d.shiftId) { shift.value = d.shiftId; }
            const can = (d.can || '').split(' ');
            modalEl.querySelectorAll('[data-needs]').forEach((s) => { s.hidden = !can.includes(s.dataset.needs); });
            modalEl.querySelectorAll('form').forEach((f) => { f.querySelectorAll('[name=reason]').forEach((r) => { r.value = ''; }); });

            const list = modalEl.querySelector('[data-f=history]');
            list.textContent = 'Loading…';
            fetch('index.php?route=attendance/history&user_id=' + encodeURIComponent(d.user) + '&date=' + encodeURIComponent(d.date), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then((r) => r.json())
                .then((res) => {
                    list.textContent = '';
                    if (!res.success) { list.textContent = res.message; return; }
                    if (!res.data.length) { list.textContent = 'No corrections.'; return; }
                    res.data.forEach((c) => {
                        const li = document.createElement('div');
                        li.textContent = c.when + ' · ' + c.by + ': ' + (c.before || 'unmarked') + ' → ' + (c.after || 'unmarked') + ' — ' + c.reason;
                        list.appendChild(li);
                    });
                })
                .catch(() => { list.textContent = 'The history could not be loaded.'; });
            modal().show();
        });
    }

    document.querySelectorAll('[data-attm-search]').forEach((input) => {
        const items = document.querySelectorAll(input.dataset.attmSearch);
        input.addEventListener('input', () => {
            const q = input.value.trim().toLowerCase();
            items.forEach((i) => { i.hidden = !i.textContent.toLowerCase().includes(q); });
        });
    });

    // Show elements only for one value of a select, e.g. rotation fields.
    document.querySelectorAll('[data-attm-toggle]').forEach((sel) => {
        const apply = () => document.querySelectorAll('[data-attm-when="' + sel.name + '"]').forEach((el) => {
            el.hidden = !el.dataset.value.split(' ').includes(sel.value);
            el.querySelectorAll('input, select').forEach((i) => { i.disabled = el.hidden; });
        });
        sel.addEventListener('change', apply);
        apply();
    });

    document.querySelectorAll('form[data-confirm]').forEach((f) => {
        f.addEventListener('submit', (ev) => { if (!window.confirm(f.dataset.confirm)) { ev.preventDefault(); } });
    });
})();
