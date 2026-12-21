<?php
/**
 * Hourly task check-in prompt — included by the main layout for logged-in staff.
 * Polls checkins/due every 5 minutes; when an update is due it opens a modal
 * (and a browser notification if the user allowed them). Submitting posts to
 * checkins/submit, which updates the task and writes the timesheet entry.
 */
?>
<style>
#ci-prompt .modal-content { background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: var(--raptor-radius-xl, 16px); box-shadow: var(--shadow-hover); animation: ci-pop 280ms cubic-bezier(.2, .9, .3, 1.15); }
#ci-prompt .modal-header { background: var(--primary-soft); border-bottom: 1px solid var(--border-color); border-radius: var(--raptor-radius-xl, 16px) var(--raptor-radius-xl, 16px) 0 0; }
#ci-prompt .modal-title { color: var(--primary-strong); font-weight: 700; font-size: 1rem; display: flex; align-items: center; gap: 8px; }
#ci-prompt .ci-bell { display: inline-block; animation: ci-ring 1.6s ease-in-out infinite; transform-origin: top center; }
#ci-prompt .ci-label { display: block; font-size: .74rem; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; letter-spacing: .4px; margin-bottom: .3rem; }
#ci-prompt .ci-msg { font-size: .85rem; }
#ci-toast { position: fixed; right: 1rem; bottom: 1rem; z-index: 2000; max-width: 360px; }
#ci-toast .alert { animation: ci-slide-in 260ms cubic-bezier(.2, .8, .2, 1); }
#ci-banner {
    position: fixed;
    top: 14px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 2050;
    width: min(760px, calc(100vw - 24px));
    background: linear-gradient(135deg, #1d4ed8, #2563eb);
    color: #ffffff;
    border-radius: 14px;
    padding: 12px 16px;
    box-shadow: 0 14px 36px rgba(29, 78, 216, 0.38);
    display: none;
    align-items: center;
    gap: 12px;
    animation: ci-banner-drop 320ms cubic-bezier(.2, .9, .3, 1.15);
}
#ci-banner.is-visible { display: flex; flex-wrap: wrap; }
#ci-banner .ci-bell { display: inline-block; animation: ci-ring 1.6s ease-in-out infinite; transform-origin: top center; font-size: 1.1rem; }
#ci-banner .ci-b-text { flex: 1 1 260px; min-width: 0; }
#ci-banner .ci-b-title { font-weight: 700; font-size: .92rem; line-height: 1.25; }
#ci-banner .ci-b-sub { font-size: .78rem; opacity: .9; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
#ci-banner .ci-b-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
#ci-banner #ci-banner-snooze {
    background: rgba(255, 255, 255, 0.16);
    color: #ffffff !important;
    border: 1px solid rgba(255, 255, 255, 0.65);
    font-weight: 600;
}
#ci-banner #ci-banner-snooze:hover {
    background: rgba(255, 255, 255, 0.28);
    color: #ffffff !important;
}
@keyframes ci-pop { from { opacity: 0; transform: scale(.94) translateY(10px); } to { opacity: 1; transform: none; } }
@keyframes ci-banner-drop { from { opacity: 0; transform: translate(-50%, -22px); } to { opacity: 1; transform: translate(-50%, 0); } }
@keyframes ci-ring { 0%, 100% { transform: rotate(0deg); } 10%, 30% { transform: rotate(14deg); } 20%, 40% { transform: rotate(-14deg); } 50% { transform: rotate(0deg); } }
@keyframes ci-slide-in { from { opacity: 0; transform: translateX(24px); } to { opacity: 1; transform: none; } }
</style>

<div id="ci-banner" role="alert" aria-live="assertive">
    <i class="fa-solid fa-bell ci-bell"></i>
    <div class="ci-b-text">
        <div class="ci-b-title">Hourly Task Update Due</div>
        <div class="ci-b-sub" id="ci-banner-sub">Share what you worked on in the last hour.</div>
    </div>
    <div class="ci-b-actions">
        <button type="button" class="btn btn-sm btn-warning fw-semibold d-none" id="ci-enable-desktop"><i class="fa-regular fa-bell me-1"></i>Enable Tab/Desktop Banner</button>
        <button type="button" class="btn btn-sm btn-light text-primary fw-bold" id="ci-banner-open"><i class="fa-solid fa-pen-to-square me-1"></i>Update Now</button>
        <button type="button" class="btn btn-sm btn-outline-light" id="ci-banner-snooze">Snooze 15m</button>
    </div>
</div>

<div class="modal fade" id="ci-prompt" tabindex="-1" aria-labelledby="ci-prompt-title" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="ci-prompt-title"><i class="fa-solid fa-bell ci-bell"></i>Hourly update — what are you working on?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="ci-form">
                <div class="modal-body">
                    <input type="hidden" name="source" value="prompt">
                    <div class="mb-3">
                        <label class="ci-label" for="ci-task">Task</label>
                        <select class="form-select" id="ci-task" name="task_id" required></select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-5">
                            <label class="ci-label" for="ci-status">Status</label>
                            <select class="form-select" id="ci-status" name="work_status">
                                <option value="in_progress">In progress</option>
                                <option value="blocked">Blocked</option>
                                <option value="completed">Completed</option>
                            </select>
                        </div>
                        <div class="col-3">
                            <label class="ci-label" for="ci-progress">Progress %</label>
                            <input type="number" class="form-control" id="ci-progress" name="progress" min="0" max="100" required>
                        </div>
                        <div class="col-4">
                            <label class="ci-label" for="ci-duration">Time spent</label>
                            <input type="text" class="form-control" id="ci-duration" name="duration" required title="1:00, 1.5 or 45m">
                        </div>
                    </div>
                    <div class="mb-2">
                        <label class="ci-label" for="ci-note">What did you do?</label>
                        <textarea class="form-control" id="ci-note" name="note" rows="3" maxlength="2000" required placeholder="Short summary of the last hour…"></textarea>
                    </div>
                    <div class="ci-msg text-danger d-none" id="ci-error"></div>
                    <div class="ci-msg text-secondary">This will be added to your timesheet automatically.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="ci-snooze">Remind me in 15 min</button>
                    <button type="submit" class="btn btn-primary btn-sm" id="ci-send"><i class="fa-solid fa-paper-plane me-1"></i>Send Update</button>
                </div>
            </form>
        </div>
    </div>
</div>
<div id="ci-toast"></div>

<script>
(function () {
    var POLL_MS = 5 * 60 * 1000;
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var modalEl = document.getElementById('ci-prompt');
    if (!modalEl || typeof bootstrap === 'undefined') { return; }
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    var form = document.getElementById('ci-form');
    var taskSel = document.getElementById('ci-task');
    var progress = document.getElementById('ci-progress');
    var status = document.getElementById('ci-status');
    var errBox = document.getElementById('ci-error');
    var tasks = [];
    var dismissedAt = 0;
    var baseTitle = document.title;
    var titleTimer = null;
    var reNotifyTimer = null;
    var bannerEl = document.getElementById('ci-banner');
    var bannerSub = document.getElementById('ci-banner-sub');
    var enableDesktopBtn = document.getElementById('ci-enable-desktop');
    var bc = (typeof BroadcastChannel !== 'undefined') ? new BroadcastChannel('raptor_checkin') : null;
    var audioCtx = null;

    function unlockAudio() {
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) { return; }
            if (!audioCtx) { audioCtx = new Ctx(); }
            if (audioCtx.state === 'suspended') { audioCtx.resume().catch(function () {}); }
        } catch (e) {}
    }
    document.addEventListener('click', unlockAudio, { passive: true });
    document.addEventListener('keydown', unlockAudio, { passive: true });

    function playChime() {
        try {
            var Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) { return; }
            if (!audioCtx) { audioCtx = new Ctx(); }
            if (audioCtx.state === 'suspended') { audioCtx.resume().catch(function () {}); }
            var now = audioCtx.currentTime;
            [[587.33, 0, 0.16], [880, 0.14, 0.28]].forEach(function (n) {
                var osc = audioCtx.createOscillator();
                var gain = audioCtx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(n[0], now + n[1]);
                gain.gain.setValueAtTime(0.18, now + n[1]);
                gain.gain.exponentialRampToValueAtTime(0.001, now + n[1] + n[2]);
                osc.connect(gain);
                gain.connect(audioCtx.destination);
                osc.start(now + n[1]);
                osc.stop(now + n[1] + n[2] + 0.02);
            });
        } catch (e) {}
    }

    function startTitleFlash() {
        if (titleTimer) { return; }
        var on = false;
        titleTimer = setInterval(function () {
            on = !on;
            document.title = on ? '⏰ Hourly Update Due — RAPTOR' : baseTitle;
        }, 1200);
    }

    function stopTitleFlash() {
        if (titleTimer) { clearInterval(titleTimer); titleTimer = null; }
        document.title = baseTitle;
    }

    function refreshDesktopBtn() {
        if (!enableDesktopBtn || !('Notification' in window)) { return; }
        if (Notification.permission === 'default') {
            enableDesktopBtn.classList.remove('d-none');
            enableDesktopBtn.textContent = 'Enable Tab/Desktop Banner';
        } else if (Notification.permission === 'denied') {
            enableDesktopBtn.classList.remove('d-none');
            enableDesktopBtn.textContent = 'Unblock Browser Notifications';
            enableDesktopBtn.title = 'Click the lock/settings icon in the address bar and allow Notifications to see banners on other tabs.';
        } else {
            enableDesktopBtn.classList.add('d-none');
        }
    }

    function sendDesktopBanner() {
        if (!('Notification' in window) || Notification.permission !== 'granted' || !tasks.length) { return; }
        try {
            var firstTask = tasks[0];
            var n = new Notification('Hourly Task Update Due — RAPTOR', {
                body: 'Update "' + firstTask.title + '" (' + firstTask.project + ') — managers & admins will be notified.',
                tag: 'raptor-hourly-checkin',
                renotify: true,
                silent: false,
                requireInteraction: true
            });
            n.onclick = function () {
                window.focus();
                if (bannerEl) { bannerEl.classList.add('is-visible'); }
                modal.show();
                n.close();
            };
        } catch (e) {}
    }

    function hideAlertState() {
        if (bannerEl) { bannerEl.classList.remove('is-visible'); }
        if (reNotifyTimer) { clearInterval(reNotifyTimer); reNotifyTimer = null; }
        stopTitleFlash();
    }

    function toast(msg, ok) {
        var box = document.getElementById('ci-toast');
        var el = document.createElement('div');
        el.className = 'alert ' + (ok ? 'alert-success' : 'alert-warning') + ' shadow-sm mb-2';
        el.textContent = msg;
        box.appendChild(el);
        setTimeout(function () { el.remove(); }, 6000);
    }

    function fmt(min) { return Math.floor(min / 60) + ':' + String(min % 60).padStart(2, '0'); }

    function fillProgress() {
        var t = tasks.find(function (x) { return String(x.task_id) === taskSel.value; });
        if (t) { progress.value = t.progress; }
    }

    function open(data) {
        tasks = data.tasks || [];
        if (!tasks.length) { return; }
        taskSel.innerHTML = '';
        tasks.forEach(function (t) {
            var o = document.createElement('option');
            o.value = t.task_id;
            o.textContent = t.title + ' — ' + t.project + ' (' + t.progress + '%)';
            taskSel.appendChild(o);
        });
        fillProgress();
        status.value = 'in_progress';
        document.getElementById('ci-duration').value = fmt(data.suggested_minutes || 60);
        document.getElementById('ci-note').value = '';
        errBox.classList.add('d-none');
        if (bannerSub && tasks[0]) {
            bannerSub.textContent = tasks[0].title + ' (' + tasks[0].project + ') — managers & admins will be notified.';
        }
        if (bannerEl) { bannerEl.classList.add('is-visible'); }
        refreshDesktopBtn();
        modal.show();
        playChime();
        startTitleFlash();
        sendDesktopBanner();
        if (!reNotifyTimer) {
            reNotifyTimer = setInterval(function () {
                if (document.hidden && bannerEl && bannerEl.classList.contains('is-visible')) {
                    sendDesktopBanner();
                }
            }, 2 * 60 * 1000);
        }
    }

    function poll() {
        if (modalEl.classList.contains('show')) { return; }
        // Closing the modal with × hides it until the next poll cycle.
        if (Date.now() - dismissedAt < POLL_MS - 1000) { return; }
        fetch('index.php?route=checkins/due', { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) { if (res && res.data && res.data.due) { open(res.data); } })
            .catch(function () { /* not checked in / session expired — stay quiet */ });
    }

    function post(url, body) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token },
            body: body
        }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, body: j }; }); });
    }

    taskSel.addEventListener('change', fillProgress);
    status.addEventListener('change', function () { if (status.value === 'completed') { progress.value = 100; } });
    modalEl.addEventListener('hidden.bs.modal', function () { dismissedAt = Date.now(); stopTitleFlash(); });
    if (document.getElementById('ci-banner-open')) {
        document.getElementById('ci-banner-open').addEventListener('click', function () { modal.show(); });
    }
    if (document.getElementById('ci-banner-snooze')) {
        document.getElementById('ci-banner-snooze').addEventListener('click', function () {
            document.getElementById('ci-snooze').click();
        });
    }
    if (enableDesktopBtn) {
        enableDesktopBtn.addEventListener('click', function () {
            if ('Notification' in window) {
                Notification.requestPermission().then(function (perm) {
                    refreshDesktopBtn();
                    if (perm === 'granted') { sendDesktopBanner(); }
                }).catch(function () {});
            }
        });
    }
    if (bc) {
        bc.onmessage = function (ev) {
            if (ev && ev.data === 'resolved') {
                modal.hide();
                hideAlertState();
            }
        };
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var fd = new FormData(form);
        fd.append('csrf_token', token);
        document.getElementById('ci-send').disabled = true;
        post('index.php?route=checkins/submit', fd).then(function (res) {
            document.getElementById('ci-send').disabled = false;
            if (res.ok && res.body && res.body.success !== false) {
                modal.hide();
                hideAlertState();
                if (bc) { bc.postMessage('resolved'); }
                toast(res.body.message || 'Update saved.', true);
            } else {
                errBox.textContent = (res.body && res.body.message) || 'Could not save your update.';
                errBox.classList.remove('d-none');
            }
        }).catch(function () {
            document.getElementById('ci-send').disabled = false;
            errBox.textContent = 'Network error — please try again.';
            errBox.classList.remove('d-none');
        });
    });

    document.getElementById('ci-snooze').addEventListener('click', function () {
        var fd = new FormData();
        fd.append('csrf_token', token);
        post('index.php?route=checkins/snooze', fd).finally(function () {
            modal.hide();
            hideAlertState();
            if (bc) { bc.postMessage('resolved'); }
            toast('Okay — I\'ll ask again in 15 minutes.', true);
        });
    });

    if ('Notification' in window && Notification.permission === 'default') {
        var askDesktopPerm = function () {
            if (Notification.permission === 'default') {
                Notification.requestPermission().catch(function () {});
            }
        };
        document.addEventListener('click', askDesktopPerm, { once: true });
    }
    document.addEventListener('visibilitychange', function () {
        if (document.hidden && bannerEl && bannerEl.classList.contains('is-visible')) {
            sendDesktopBanner();
        } else if (!document.hidden) {
            poll();
        }
    });
    window.addEventListener('focus', poll);
    setTimeout(poll, 4000);
    setInterval(poll, POLL_MS);
})();
</script>
