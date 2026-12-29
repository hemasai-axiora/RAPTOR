/* ==========================================================================
   Raptor Work Board — client.
   Renders the Kanban from the JSON boot payload, polls board/data for live
   changes (animating cards to their new column), and drives the side panel,
   comments, drag-and-drop moves and the "New task" dialog.
   All user text is written with textContent — never innerHTML.
   ========================================================================== */
(function () {
    'use strict';

    var bootEl = document.getElementById('wb-boot');
    if (!bootEl) { return; }
    var boot = JSON.parse(bootEl.textContent);

    var BASE = 'index.php?route=board/';
    var POLL_MS = 6000;
    var COLS = boot.columns;
    var COL_KEYS = Object.keys(COLS);
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var csrfInput = document.querySelector('#wb-form input[name="csrf_token"]');
    var csrf = csrfInput ? csrfInput.value : '';

    var state = {
        scope: boot.scope,
        project: boot.project,
        cards: new Map(),
        cursor: boot.cursor || 0,
        skewMs: (boot.now * 1000) - Date.now(),
        filterText: '',
        filterAssignee: '',
        filterPriority: '',
        filterDue: '',
        selected: 0,
        dragId: 0,
        pending: new Set(),
        inflight: false,
        people: boot.people || [],
        canAssignOthers: !!boot.can_assign_others
    };

    // ------------------------------------------------------------------ utils
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined && text !== null) { e.textContent = String(text); }
        return e;
    }
    function icon(cls) { var i = el('i', cls); i.setAttribute('aria-hidden', 'true'); return i; }
    function scopeQuery() {
        if (state.scope === 'project' && state.project) { return '&project=' + state.project.id; }
        return state.scope === 'all' ? '&view=all' : '';
    }
    function nowSec() { return (Date.now() + state.skewMs) / 1000; }
    function ago(ts) {
        var s = Math.max(0, Math.round(nowSec() - ts));
        if (s < 45) { return 'just now'; }
        var m = Math.round(s / 60);
        if (m < 60) { return m + 'm ago'; }
        var h = Math.round(m / 60);
        if (h < 24) { return h + 'h ago'; }
        var d = Math.round(h / 24);
        if (d < 7) { return d + 'd ago'; }
        return new Date(ts * 1000).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    }
    function dueText(ts) {
        return new Date(ts * 1000).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    }
    function dueFull(ts) {
        return new Date(ts * 1000).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }
    function cap(s) { s = String(s || ''); return s.charAt(0).toUpperCase() + s.slice(1); }

    function api(path, body) {
        var init = {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        };
        if (body) {
            var fd;
            if (body instanceof FormData) {
                fd = body;
            } else {
                fd = new FormData();
                Object.keys(body).forEach(function (k) { fd.append(k, body[k]); });
            }
            fd.set('csrf_token', csrf);
            init.method = 'POST';
            init.body = fd;
            init.headers['X-CSRF-Token'] = csrf;
        }
        return fetch(BASE + path, init).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (json) {
                if (!res.ok || !json || !json.success) {
                    throw new Error((json && json.message) || 'Something went wrong. Please try again.');
                }
                return json.data;
            });
        });
    }

    // ------------------------------------------------------------------ toasts
    var toasts = document.getElementById('wb-toasts');
    function toast(text, isError) {
        var t = el('div', 'wb-toast' + (isError ? ' is-error' : ''));
        t.setAttribute('role', isError ? 'alert' : 'status');
        t.append(icon(isError ? 'fa-solid fa-circle-exclamation' : 'fa-solid fa-bolt'), el('span', null, text));
        toasts.append(t);
        setTimeout(function () {
            t.classList.add('is-out');
            setTimeout(function () { t.remove(); }, 300);
        }, isError ? 6000 : 4200);
    }

    // ------------------------------------------------------------------ small widgets
    function statusDot(col) { var s = el('span', 'wb-sdot s-' + col); s.setAttribute('aria-hidden', 'true'); return s; }
    function prioBars(p) {
        var s = el('span', 'wb-prio p-' + p);
        s.title = cap(p) + ' priority';
        s.append(el('b'), el('b'), el('b'));
        return s;
    }
    function avatar(initials, name, large) {
        var a = el('span', 'wb-avatar' + (large ? ' is-lg' : ''), initials || '?');
        a.title = name || '';
        return a;
    }

    // ------------------------------------------------------------------ columns
    var colsWrap = document.getElementById('wb-cols');
    var colEls = {};
    COL_KEYS.forEach(function (key) {
        var col = el('div', 'wb-col');
        col.dataset.col = key;
        var head = el('div', 'wb-col-head');
        var cnt = el('span', 'wb-col-count', '0');
        var add = el('button', 'wb-col-add');
        add.type = 'button';
        add.title = 'New task in ' + COLS[key];
        add.setAttribute('aria-label', 'New task in ' + COLS[key]);
        add.append(icon('fa-solid fa-plus'));
        add.addEventListener('click', function () { openCreate(key); });
        head.append(statusDot(key), el('span', null, COLS[key]), cnt, add);
        var body = el('div', 'wb-col-body');
        col.append(head, body);
        colsWrap.append(col);
        colEls[key] = { col: col, body: body, cnt: cnt };

        col.addEventListener('dragover', function (e) {
            if (!state.dragId) { return; }
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            col.classList.add('is-over');
        });
        col.addEventListener('dragleave', function (e) {
            if (!col.contains(e.relatedTarget)) { col.classList.remove('is-over'); }
        });
        col.addEventListener('drop', function (e) {
            e.preventDefault();
            col.classList.remove('is-over');
            var id = state.dragId;
            state.dragId = 0;
            if (id) { moveCard(id, key); }
        });
    });

    // ------------------------------------------------------------------ cards
    function renderCard(c, index, isExisting) {
        var card = el('article', 'wb-card' + (isExisting ? ' is-static' : ''));
        card.dataset.id = c.id;
        card.tabIndex = 0;
        card.setAttribute('role', 'button');
        card.setAttribute('aria-label', c.key + ': ' + c.title + ', ' + COLS[c.column] + ', assigned to ' + c.assignee_name);
        card.style.setProperty('--i', Math.min(index, 18));
        if (c.id === state.selected) { card.classList.add('is-selected'); }
        if (state.pending.has(c.id)) { card.classList.add('is-pending'); }

        var top = el('div', 'wb-card-top');
        top.append(prioBars(c.priority), el('span', null, c.key));
        if (c.working) {
            var w = el('span', 'wb-working');
            w.title = 'Recently updated by the assignee';
            w.append(el('i'), document.createTextNode('Working'));
            top.append(w);
        }
        card.append(top, el('div', 'wb-card-title', c.title));

        if (state.scope !== 'project' && c.project_name) {
            var meta = el('div', 'wb-card-meta');
            var chip = el('span', 'wb-chip');
            chip.append(icon('fa-regular fa-folder me-1'), document.createTextNode(c.project_name));
            meta.append(chip);
            card.append(meta);
        }

        var foot = el('div', 'wb-card-foot');
        foot.append(avatar(c.assignee_initials, c.assignee_name), el('span', 'wb-name', c.assignee_name));
        if (c.comments > 0) {
            var cm = el('span', 'wb-comments');
            cm.append(icon('fa-regular fa-comment me-1'), document.createTextNode(c.comments));
            foot.append(cm);
        }
        if (c.column !== 'done') {
            var due = el('span', 'wb-due' + (c.overdue ? ' is-overdue' : ''), dueText(c.due_ts));
            due.title = (c.overdue ? 'Overdue — was due ' : 'Due ') + dueFull(c.due_ts);
            foot.append(due);
        }
        var time = el('span', 'wb-time', ago(c.updated_ts));
        time.dataset.ts = c.updated_ts;
        foot.append(time);
        card.append(foot);

        if ((c.column === 'in_progress' || c.column === 'in_review') && c.progress > 0) {
            var bar = el('div', 'wb-progress');
            var fill = el('span');
            fill.style.setProperty('--p', Math.min(100, c.progress) + '%');
            bar.append(fill);
            card.append(bar);
        }

        card.addEventListener('click', function () { openTask(c.id); });
        card.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openTask(c.id); }
        });
        if (c.can_move) {
            card.draggable = true;
            card.addEventListener('dragstart', function (e) {
                state.dragId = c.id;
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', String(c.id));
                requestAnimationFrame(function () { card.classList.add('is-dragging'); });
            });
            card.addEventListener('dragend', function () {
                card.classList.remove('is-dragging');
                state.dragId = 0;
                COL_KEYS.forEach(function (k) { colEls[k].col.classList.remove('is-over'); });
            });
        }
        return card;
    }

    function matches(c) {
        if (state.filterAssignee && String(c.assignee_id) !== state.filterAssignee) { return false; }
        if (state.filterPriority && c.priority !== state.filterPriority) { return false; }
        if (state.filterDue === 'overdue' && !c.overdue) { return false; }
        if (state.filterDue === 'week' && (c.column === 'done' || c.overdue || c.due_ts > nowSec() + 7 * 86400)) { return false; }
        if (!state.filterText) { return true; }
        var hay = (c.key + ' ' + c.title + ' ' + c.assignee_name + ' ' + (c.project_name || '')).toLowerCase();
        return hay.indexOf(state.filterText) !== -1;
    }

    function signature(c) {
        return [c.column, c.title, c.priority, c.assignee_id, c.comments, c.working ? 1 : 0, c.progress, c.overdue ? 1 : 0, c.due_ts].join('|');
    }

    var firstRender = true;
    /** Re-render every column. Cards that moved glide from their old spot (FLIP); `flashIds` pulse. */
    function render(flashIds) {
        var prevRects = new Map();
        if (!firstRender && !reduceMotion) {
            colsWrap.querySelectorAll('.wb-card').forEach(function (n) {
                prevRects.set(Number(n.dataset.id), n.getBoundingClientRect());
            });
        }

        var byCol = {};
        COL_KEYS.forEach(function (k) { byCol[k] = []; });
        state.cards.forEach(function (c) {
            if (byCol[c.column] && matches(c)) { byCol[c.column].push(c); }
        });

        COL_KEYS.forEach(function (k) {
            var ref = colEls[k];
            var list = byCol[k];
            var frag = document.createDocumentFragment();
            list.forEach(function (c, i) {
                frag.append(renderCard(c, i, !firstRender && prevRects.has(c.id)));
            });
            if (!list.length) {
                frag.append(el('div', 'wb-empty', state.filterText || state.filterAssignee || state.filterPriority || state.filterDue ? 'No matching tasks' : 'No tasks'));
            }
            ref.body.replaceChildren(frag);

            var newCount = String(list.length);
            if (ref.cnt.textContent !== newCount) {
                ref.cnt.textContent = newCount;
                if (!firstRender && !reduceMotion) {
                    ref.cnt.classList.remove('is-bump');
                    void ref.cnt.offsetWidth; // restart the animation
                    ref.cnt.classList.add('is-bump');
                }
            }
            if (k === 'backlog') {
                var blCountEl = document.getElementById('wb-backlog-count');
                if (blCountEl) { blCountEl.textContent = newCount; }
            }
        });

        if (prevRects.size) {
            colsWrap.querySelectorAll('.wb-card').forEach(function (n) {
                var before = prevRects.get(Number(n.dataset.id));
                if (!before) { return; }
                var after = n.getBoundingClientRect();
                var dx = before.left - after.left;
                var dy = before.top - after.top;
                if (Math.abs(dx) > 1 || Math.abs(dy) > 1) {
                    n.animate(
                        [{ transform: 'translate(' + dx + 'px,' + dy + 'px)' }, { transform: 'none' }],
                        { duration: 460, easing: 'cubic-bezier(.2,.8,.2,1)' }
                    );
                }
            });
        }
        (flashIds || []).forEach(function (id) {
            var n = colsWrap.querySelector('.wb-card[data-id="' + id + '"]');
            if (n && !reduceMotion) {
                n.classList.add('is-flash');
                n.addEventListener('animationend', function () { n.classList.remove('is-flash'); }, { once: true });
            }
        });
        firstRender = false;
        refreshAssigneeFilter();
    }

    function setCards(list) {
        var m = new Map();
        list.forEach(function (c) { m.set(c.id, c); });
        state.cards = m;
    }

    function refreshTimes() {
        document.querySelectorAll('.wb-time[data-ts], .wb-tl-time[data-ts]').forEach(function (n) {
            n.textContent = ago(Number(n.dataset.ts));
        });
    }

    // ------------------------------------------------------------------ filters
    var search = document.getElementById('wb-search');
    var assigneeFilter = document.getElementById('wb-filter-assignee');
    var searchTimer = 0;
    search.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            state.filterText = search.value.trim().toLowerCase();
            render([]);
        }, 120);
    });
    if (assigneeFilter) {
        assigneeFilter.addEventListener('change', function () {
            state.filterAssignee = assigneeFilter.value;
            render([]);
        });
    }
    [['wb-filter-priority', 'filterPriority'], ['wb-filter-due', 'filterDue']].forEach(function (f) {
        var select = document.getElementById(f[0]);
        select.value = '';
        select.addEventListener('change', function () { state[f[1]] = select.value; render([]); });
    });
    var filterSig = '';
    function refreshAssigneeFilter() {
        if (!assigneeFilter) { return; }
        var people = new Map();
        state.cards.forEach(function (c) { if (c.assignee_id) { people.set(c.assignee_id, c.assignee_name); } });
        var sorted = Array.from(people.entries()).sort(function (a, b) { return a[1].localeCompare(b[1]); });
        var sig = sorted.map(function (p) { return p[0]; }).join(',');
        if (sig === filterSig) { return; }
        filterSig = sig;
        var keep = assigneeFilter.value;
        assigneeFilter.replaceChildren(new Option('Everyone', ''));
        sorted.forEach(function (p) { assigneeFilter.append(new Option(p[1], String(p[0]))); });
        assigneeFilter.value = people.has(Number(keep)) ? keep : '';
        state.filterAssignee = assigneeFilter.value;
    }

    // ------------------------------------------------------------------ live polling
    var live = document.getElementById('wb-live');
    function setLive(ok) {
        live.classList.toggle('is-paused', !ok);
        live.querySelector('span').textContent = ok ? 'Live' : 'Reconnecting…';
    }

    function describe(a) {
        var card = state.cards.get(a.task_id);
        var key = card ? card.key : ('#' + a.task_id);
        switch (a.kind) {
            case 'status': return a.user_name + ' moved ' + key + ' to ' + a.to;
            case 'assigned': return a.user_name + ' assigned ' + key + ' to ' + a.to;
            case 'comment': return a.user_name + ' commented on ' + key;
            case 'created': return a.user_name + ' created ' + key;
            case 'priority': return a.user_name + ' set ' + key + ' to ' + cap(a.to) + ' priority';
            default: return a.user_name + ' updated ' + key;
        }
    }

    function poll() {
        if (document.hidden || state.dragId || state.inflight) { return; }
        state.inflight = true;
        api('data' + scopeQuery() + '&since=' + state.cursor).then(function (data) {
            state.skewMs = (data.now * 1000) - Date.now();
            var changed = [];
            var next = new Map();
            data.cards.forEach(function (c) {
                if (state.pending.has(c.id)) {
                    // A move of ours is still in flight: keep our optimistic copy.
                    next.set(c.id, state.cards.get(c.id) || c);
                    return;
                }
                var old = state.cards.get(c.id);
                if (!old || signature(old) !== signature(c)) { changed.push(c.id); }
                next.set(c.id, c);
            });
            var removed = false;
            state.cards.forEach(function (_, id) { if (!next.has(id)) { removed = true; } });
            state.cards = next;
            if (changed.length || removed) { render(changed); } else { refreshTimes(); }

            var others = (data.activity || []).filter(function (a) { return a.user_id !== boot.me.id; });
            others.slice(-3).forEach(function (a) { toast(describe(a)); });
            if (state.selected && (data.activity || []).some(function (a) { return a.task_id === state.selected; })) {
                openTask(state.selected, true);
            }
            state.cursor = data.cursor;
            setLive(true);
        }).catch(function () {
            setLive(false);
        }).then(function () {
            state.inflight = false;
        });
    }

    // ------------------------------------------------------------------ moves
    function moveCard(id, col) {
        var c = state.cards.get(id);
        if (!c || c.column === col) { return Promise.resolve(); }
        if (!c.can_move) {
            toast('Only the assignee, the task creator or a manager can move ' + c.key + '.', true);
            return Promise.resolve();
        }
        var before = Object.assign({}, c);
        var optimistic = Object.assign({}, c, { column: col, updated_ts: nowSec(), progress: col === 'done' ? 100 : c.progress });
        state.cards.set(id, optimistic);
        state.pending.add(id);
        render([]);
        return api('move', { task_id: id, column: col }).then(function (d) {
            state.pending.delete(id);
            state.cards.set(id, d.card);
            render([id]);
            if (state.selected === id) { openTask(id, true); }
        }).catch(function (err) {
            state.pending.delete(id);
            state.cards.set(id, before);
            render([id]);
            toast(err.message, true);
        });
    }

    // ------------------------------------------------------------------ drawer
    var drawer = document.getElementById('wb-drawer');
    var dHead = document.getElementById('wb-d-head');
    var dBody = document.getElementById('wb-d-body');
    var commentForm = document.getElementById('wb-comment-form');
    var drawerSeq = 0;

    function markSelected() {
        colsWrap.querySelectorAll('.wb-card').forEach(function (n) {
            n.classList.toggle('is-selected', Number(n.dataset.id) === state.selected);
        });
    }
    function setUrlTask(id) {
        try {
            var url = new URL(window.location.href);
            if (id) { url.searchParams.set('task', id); } else { url.searchParams.delete('task'); }
            window.history.replaceState(null, '', url.toString());
        } catch (e) { /* older browsers: ignore */ }
    }

    function openTask(id, silent) {
        state.selected = id;
        markSelected();
        var seq = ++drawerSeq;
        if (!silent) {
            setUrlTask(id);
            dHead.replaceChildren(closeButton());
            dBody.replaceChildren(el('div', 'wb-skel is-title'), el('div', 'wb-skel'), el('div', 'wb-skel is-short'), el('div', 'wb-skel'));
            drawer.classList.add('is-open');
            drawer.setAttribute('aria-hidden', 'false');
        }
        return api('task/' + id).then(function (d) {
            if (seq !== drawerSeq || state.selected !== id) { return; }
            var keepScroll = silent ? dBody.scrollTop : 0;
            renderDrawer(d);
            dBody.scrollTop = silent ? keepScroll : 0;
            // Keep the card in sync with the freshest copy.
            if (state.cards.has(id) && !state.pending.has(id)) {
                var fresh = {};
                Object.keys(state.cards.get(id)).forEach(function (k) { fresh[k] = d.task[k]; });
                state.cards.set(id, fresh);
            }
        }).catch(function (err) {
            if (!silent) { toast(err.message, true); closeDrawer(); }
        });
    }

    function closeDrawer() {
        drawerSeq++;
        state.selected = 0;
        drawer.classList.remove('is-open');
        drawer.setAttribute('aria-hidden', 'true');
        markSelected();
        setUrlTask(0);
    }

    function closeButton() {
        var b = el('button', 'wb-d-close');
        b.type = 'button';
        b.setAttribute('aria-label', 'Close task panel');
        b.append(icon('fa-solid fa-xmark'));
        b.addEventListener('click', closeDrawer);
        return b;
    }

    function selectProp(iconCls, options, value, onChange, label) {
        var wrap = el('label', 'wb-prop');
        wrap.append(icon(iconCls));
        var s = el('select');
        s.setAttribute('aria-label', label);
        options.forEach(function (o) { s.append(new Option(o[1], o[0])); });
        s.value = String(value);
        s.addEventListener('change', function () { onChange(s.value, s); });
        wrap.append(s);
        return wrap;
    }
    function textProp(node, text, extraCls) {
        var p = el('span', 'wb-prop' + (extraCls ? ' ' + extraCls : ''));
        p.append(node, document.createTextNode(text));
        return p;
    }

    function renderDrawer(d) {
        var t = d.task;

        // Header: breadcrumb + live badge + close
        var crumbs = [];
        if (t.project_id) {
            var pl = el('a', null, t.project_name);
            pl.href = 'index.php?route=board/index&project=' + t.project_id;
            crumbs.push(icon('fa-regular fa-folder'), pl, el('span', null, '›'));
        } else {
            crumbs.push(icon('fa-regular fa-user'), el('span', null, 'Individual task'), el('span', null, '›'));
        }
        crumbs.push(el('span', 'wb-crumb-key', t.key));
        if (t.working) {
            var w = el('span', 'wb-working');
            w.append(el('i'), document.createTextNode(t.assignee_name.split(' ')[0] + ' is working'));
            crumbs.push(w);
        }
        crumbs.push(closeButton());
        dHead.replaceChildren.apply(dHead, crumbs);

        var frag = document.createDocumentFragment();
        frag.append(el('h3', 'wb-d-title', t.title));

        // Properties
        var props = el('div', 'wb-props');
        if (t.can_move) {
            var statusSel = selectProp('fa-solid fa-circle-half-stroke', COL_KEYS.map(function (k) { return [k, COLS[k]]; }), t.column, function (v) {
                moveCard(t.id, v);
            }, 'Status');
            props.append(statusSel);
            props.append(selectProp('fa-solid fa-signal', [['high', 'High'], ['medium', 'Medium'], ['low', 'Low']], t.priority, function (v, s) {
                s.disabled = true;
                api('priority', { task_id: t.id, priority: v }).then(function (r) {
                    state.cards.set(t.id, r.card);
                    render([t.id]);
                    openTask(t.id, true);
                }).catch(function (err) { toast(err.message, true); s.value = t.priority; }).then(function () { s.disabled = false; });
            }, 'Priority'));
        } else {
            props.append(textProp(statusDot(t.column), ' ' + COLS[t.column]));
            props.append(textProp(prioBars(t.priority), ' ' + cap(t.priority)));
        }
        if (d.can_assign && d.people && d.people.length) {
            var opts = d.people.map(function (p) { return [String(p.id), p.name]; });
            if (!d.people.some(function (p) { return p.id === t.assignee_id; })) { opts.unshift([String(t.assignee_id), t.assignee_name]); }
            props.append(selectProp('fa-regular fa-user', opts, t.assignee_id, function (v, s) {
                s.disabled = true;
                api('assign', { task_id: t.id, user_id: v }).then(function (r) {
                    state.cards.set(t.id, r.card);
                    render([t.id]);
                    openTask(t.id, true);
                    toast(r.card.key + ' assigned to ' + r.card.assignee_name);
                }).catch(function (err) { toast(err.message, true); s.value = String(t.assignee_id); }).then(function () { s.disabled = false; });
            }, 'Assignee'));
        } else {
            props.append(textProp(avatar(t.assignee_initials, t.assignee_name), ' ' + t.assignee_name));
        }
        props.append(textProp(icon('fa-regular fa-calendar'), ' ' + dueFull(t.due_ts), t.overdue ? 'is-overdue' : ''));
        if (t.creator_name) { props.append(textProp(icon('fa-solid fa-pen-nib'), ' by ' + t.creator_name)); }
        frag.append(props);

        frag.append(el('div', 'wb-d-desc' + (t.description ? '' : ' is-empty'), t.description || 'No description.'));

        // Activity timeline
        frag.append(el('div', 'wb-d-section', 'Activity'));
        var tl = el('ul', 'wb-tl');
        (d.activity || []).forEach(function (a) { tl.append(activityItem(a)); });
        if (!(d.activity || []).length) { tl.append(el('li', 'wb-tl-item', 'No activity yet.')); }
        frag.append(tl);

        dBody.replaceChildren(frag);
    }

    function activityItem(a) {
        var time = el('span', 'wb-tl-time', ago(a.ts));
        time.dataset.ts = a.ts;
        time.title = new Date(a.ts * 1000).toLocaleString();

        if (a.kind === 'comment') {
            var li = el('li', 'wb-comment');
            var head = el('div', 'wb-comment-head');
            head.append(avatar(a.user_initials, a.user_name, true), el('span', null, a.user_name), time);
            li.append(head, el('div', 'wb-comment-body', a.body || ''));
            return li;
        }
        var item = el('li', 'wb-tl-item');
        var ic = { created: 'fa-solid fa-circle-plus', status: 'fa-solid fa-arrow-right-arrow-left', assigned: 'fa-solid fa-user-check', priority: 'fa-solid fa-signal' }[a.kind] || 'fa-solid fa-circle';
        var text = el('span');
        text.append(el('strong', null, a.user_name));
        if (a.kind === 'created') {
            text.append(document.createTextNode(' created this task in '), el('strong', null, a.to));
        } else if (a.kind === 'status') {
            text.append(document.createTextNode(' changed status from '), el('strong', null, a.from), document.createTextNode(' to '), el('strong', null, a.to));
        } else if (a.kind === 'assigned') {
            text.append(document.createTextNode(a.from ? ' reassigned from ' + a.from + ' to ' : ' assigned to '), el('strong', null, a.to));
        } else if (a.kind === 'priority') {
            text.append(document.createTextNode(' changed priority from ' + cap(a.from) + ' to '), el('strong', null, cap(a.to)));
        }
        var iconWrap = el('span', 'wb-tl-icon');
        iconWrap.append(icon(ic));
        item.append(iconWrap, text, time);
        return item;
    }

    commentForm.addEventListener('submit', function (e) {
        e.preventDefault();
        if (!state.selected) { return; }
        var ta = commentForm.querySelector('textarea');
        var btn = commentForm.querySelector('button[type="submit"]');
        var body = ta.value.trim();
        if (!body) { ta.focus(); return; }
        btn.disabled = true;
        var id = state.selected;
        api('comment', { task_id: id, body: body }).then(function () {
            ta.value = '';
            var c = state.cards.get(id);
            if (c) { c.comments += 1; render([]); }
            return openTask(id, true);
        }).then(function () {
            dBody.scrollTop = dBody.scrollHeight;
        }).catch(function (err) { toast(err.message, true); }).then(function () { btn.disabled = false; });
    });
    commentForm.querySelector('textarea').addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); commentForm.requestSubmit(); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && drawer.classList.contains('is-open') && !document.querySelector('.modal.show')) { closeDrawer(); }
    });

    // ------------------------------------------------------------------ create dialog
    var modalEl = document.getElementById('wb-modal');
    var form = document.getElementById('wb-form');
    var formError = document.getElementById('wb-form-error');
    var fProject = document.getElementById('wb-f-project');
    var fAssignee = document.getElementById('wb-f-assignee');
    var fDue = document.getElementById('wb-f-due');
    var fColumn = document.getElementById('wb-f-column');
    var fSubmit = document.getElementById('wb-f-submit');
    var modal = (window.bootstrap && window.bootstrap.Modal) ? window.bootstrap.Modal.getOrCreateInstance(modalEl) : null;

    function fillAssignees(people, canOthers) {
        var me = boot.me.id;
        fAssignee.replaceChildren();
        var list = canOthers ? people.slice() : people.filter(function (p) { return p.id === me; });
        if (!list.some(function (p) { return p.id === me; })) {
            list.unshift({ id: me, name: (boot.me.name || 'Me') });
        }
        list.forEach(function (p) {
            fAssignee.append(new Option(p.id === me ? p.name + ' (me)' : p.name, String(p.id)));
        });
        fAssignee.value = String(me);
        fAssignee.disabled = !canOthers;
    }

    function defaultDue() {
        var d = new Date(Date.now() + 7 * 86400000);
        d.setHours(18, 0, 0, 0);
        var pad = function (n) { return String(n).padStart(2, '0'); };
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T18:00';
    }

    function openCreate(column) {
        form.reset();
        formError.classList.add('d-none');
        fColumn.value = column || 'todo';
        fDue.value = defaultDue();
        if (state.scope === 'project') {
            fillAssignees(state.people, state.canAssignOthers);
        } else {
            fProject.value = '0';
            fillAssignees(state.people, state.canAssignOthers);
        }
        if (modal) { modal.show(); } else { modalEl.classList.add('show'); }
        setTimeout(function () { document.getElementById('wb-f-title').focus(); }, 180);
    }

    if (fProject && fProject.tagName === 'SELECT') {
        fProject.addEventListener('change', function () {
            fAssignee.disabled = true;
            api('people&project=' + encodeURIComponent(fProject.value)).then(function (d) {
                fillAssignees(d.people, d.can_assign_others);
            }).catch(function (err) {
                formError.textContent = err.message;
                formError.classList.remove('d-none');
            });
        });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        formError.classList.add('d-none');
        var fd = new FormData(form);
        if (fAssignee.disabled) { fd.set('assigned_to_user_id', String(boot.me.id)); }
        fSubmit.disabled = true;
        api('create', fd).then(function (d) {
            var c = d.card;
            var visibleHere = state.scope === 'all'
                || (state.scope === 'mine' && c.assignee_id === boot.me.id)
                || (state.scope === 'project' && state.project && c.project_id === state.project.id);
            if (visibleHere) {
                // New cards go to the top of their column.
                var next = new Map([[c.id, c]]);
                state.cards.forEach(function (v, k) { next.set(k, v); });
                state.cards = next;
                render([c.id]);
            }
            if (modal) { modal.hide(); }
            toast('Created ' + c.key + (c.assignee_id !== boot.me.id ? ' and assigned it to ' + c.assignee_name : ''));
        }).catch(function (err) {
            formError.textContent = err.message;
            formError.classList.remove('d-none');
        }).then(function () { fSubmit.disabled = false; });
    });

    document.getElementById('wb-new').addEventListener('click', function () { openCreate('todo'); });

    var wbRoot = document.getElementById('wb');
    var backlogBtn = document.getElementById('wb-toggle-backlog');
    if (wbRoot && backlogBtn) {
        var applyBacklogState = function (show) {
            wbRoot.classList.toggle('wb-hide-backlog', !show);
            backlogBtn.classList.toggle('is-shown', show);
            backlogBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
            var ic = backlogBtn.querySelector('i');
            if (ic) { ic.className = show ? 'fa-regular fa-eye' : 'fa-regular fa-eye-slash'; }
        };
        var initialShow = false;
        try { initialShow = localStorage.getItem('raptor_wb_show_backlog') === '1'; } catch (e) {}
        applyBacklogState(initialShow);
        backlogBtn.addEventListener('click', function () {
            var nextShow = wbRoot.classList.contains('wb-hide-backlog');
            applyBacklogState(nextShow);
            try { localStorage.setItem('raptor_wb_show_backlog', nextShow ? '1' : '0'); } catch (e) {}
        });
    }

    // ------------------------------------------------------------------ start
    setCards(boot.cards || []);
    render([]);
    setInterval(poll, POLL_MS);
    setInterval(refreshTimes, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
    if (boot.open_task) { openTask(boot.open_task); }
})();
