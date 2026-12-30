/* Monthly Recap: slide navigation, count-ups, autoplay and confetti. */
(function () {
    const deck = document.getElementById('rc-deck');
    if (!deck) { return; }
    const slides = [...deck.querySelectorAll('.rc-slide')];
    const segs = [...deck.querySelectorAll('.rc-seg')];
    const playBtn = document.getElementById('rc-play');
    const live = document.getElementById('rc-live');
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    const SLIDE_MS = 7000;
    let cur = 0, timer = 0, playing = false, stopConfetti = () => {};

    // Entrance order within each slide.
    slides.forEach((s) => s.querySelectorAll('.rc-in, .rc-flip, .rc-pop').forEach((el, i) => el.style.setProperty('--i', i)));
    deck.style.setProperty('--rc-dur', SLIDE_MS + 'ms');

    /* Count every number in the text up from 0, then put the server's exact text back. */
    const counters = [...deck.querySelectorAll('[data-count]')].map((el) => ({ el, text: el.textContent, frame: 0 }));
    function count(c) {
        cancelAnimationFrame(c.frame);
        c.el.textContent = c.text;
        if (calm.matches || !/\d/.test(c.text)) { return; }
        const t0 = performance.now() + 250;
        (function tick(t) {
            const p = Math.min(1, Math.max(0, (t - t0) / 1100));
            if (p >= 1) { c.el.textContent = c.text; return; }
            const e = 1 - Math.pow(1 - p, 3);
            c.el.textContent = c.text.replace(/\d[\d,]*(\.\d+)?/g, (m, dec) =>
                (parseFloat(m.replace(/,/g, '')) * e).toLocaleString('en-US', {
                    minimumFractionDigits: dec ? dec.length - 1 : 0, maximumFractionDigits: dec ? dec.length - 1 : 0,
                    minimumIntegerDigits: /^0\d/.test(m) ? m.length : 1,
                }));
            c.frame = requestAnimationFrame(tick);
        })(performance.now());
    }
    function settle(slide) {
        counters.filter((c) => slide.contains(c.el)).forEach((c) => { cancelAnimationFrame(c.frame); c.el.textContent = c.text; });
    }

    function go(i) {
        i = Math.max(0, Math.min(slides.length - 1, i));
        const from = slides[cur], to = slides[i];
        if (from !== to) {
            settle(from);
            slides.forEach((s) => s.classList.remove('is-leaving'));
            deck.classList.toggle('is-back', i < cur);
            from.classList.remove('is-active');
            if (!calm.matches) {
                from.classList.add('is-leaving');
                setTimeout(() => from.classList.remove('is-leaving'), 340);
            }
            to.classList.remove('is-leaving');
        }
        cur = i;
        to.classList.add('is-active');
        deck.dataset.current = to.dataset.slide;
        segs.forEach((s, n) => {
            s.classList.toggle('is-done', n < i);
            s.classList.toggle('is-current', n === i);
            if (n === i) { s.setAttribute('aria-current', 'step'); } else { s.removeAttribute('aria-current'); }
        });
        counters.filter((c) => to.contains(c.el)).forEach(count);
        live.textContent = to.getAttribute('aria-label') + ', slide ' + (i + 1) + ' of ' + slides.length;
        stopConfetti();
        if (to.dataset.slide === 'finale' && !calm.matches) { stopConfetti = confetti(); }
        schedule();
    }

    function schedule() {
        clearTimeout(timer);
        if (!playing) { return; }
        if (cur === slides.length - 1) { play(false); return; }
        timer = setTimeout(() => go(cur + 1), SLIDE_MS);
    }
    function play(on) {
        playing = on;
        deck.classList.toggle('is-playing', on);
        playBtn.setAttribute('aria-pressed', String(on));
        playBtn.setAttribute('aria-label', on ? 'Pause autoplay' : 'Autoplay');
        playBtn.title = on ? 'Pause' : 'Autoplay';
        playBtn.firstElementChild.className = 'fa-solid ' + (on ? 'fa-pause' : 'fa-play');
        clearTimeout(timer);
        if (on) { if (cur === slides.length - 1) { go(0); } else { schedule(); } }
    }

    function confetti() {
        const cv = document.getElementById('rc-confetti'), ctx = cv.getContext('2d');
        const css = getComputedStyle(deck);
        const colors = ['blue', 'cyan', 'emerald', 'amber', 'rose'].map((n) => css.getPropertyValue('--raptor-brand-' + n).trim() || '#F59E0B');
        const w = cv.width = deck.clientWidth, ht = cv.height = deck.clientHeight;
        const bits = Array.from({ length: 130 }, (_, i) => ({
            x: i % 2 ? 0 : w, y: ht * 0.75, vx: (i % 2 ? 1 : -1) * (3 + Math.random() * w / 110), vy: -(8 + Math.random() * 12),
            s: 5 + Math.random() * 6, r: Math.random() * 6, c: colors[i % colors.length],
        }));
        let id = 0, left = 260;
        (function draw() {
            ctx.clearRect(0, 0, w, ht);
            if (left-- <= 0) { return; }
            ctx.globalAlpha = Math.min(1, left / 60);
            bits.forEach((b) => {
                b.x += b.vx; b.y += b.vy; b.vy += 0.28; b.vx *= 0.985; b.r += 0.12;
                ctx.save(); ctx.translate(b.x, b.y); ctx.rotate(b.r); ctx.fillStyle = b.c;
                ctx.fillRect(-b.s / 2, -b.s / 4, b.s, b.s / 2); ctx.restore();
            });
            id = requestAnimationFrame(draw);
        })();
        return () => { cancelAnimationFrame(id); ctx.clearRect(0, 0, w, ht); };
    }

    deck.addEventListener('click', (e) => {
        const jump = e.target.closest('[data-rc-go]');
        if (jump) { go(Number(jump.dataset.rcGo)); } else if (e.target.closest('[data-rc-next]')) { go(cur + 1); }
    });
    document.getElementById('rc-next').addEventListener('click', () => go(cur + 1));
    document.getElementById('rc-prev').addEventListener('click', () => go(cur - 1));
    playBtn.addEventListener('click', () => play(!playing));
    document.addEventListener('keydown', (e) => {
        // Leave arrows alone while someone is typing or picking a month.
        if (e.ctrlKey || e.metaKey || e.altKey || e.target.closest('input, select, textarea, [contenteditable], .modal')) { return; }
        if (e.key === 'ArrowRight') { go(cur + 1); }
        if (e.key === 'ArrowLeft') { go(cur - 1); }
    });
    let x0 = null, y0 = 0;
    deck.addEventListener('touchstart', (e) => { x0 = e.touches[0].clientX; y0 = e.touches[0].clientY; }, { passive: true });
    deck.addEventListener('touchend', (e) => {
        if (x0 === null) { return; }
        const dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0;
        x0 = null;
        if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) { go(cur + (dx < 0 ? 1 : -1)); }
    });
    document.addEventListener('visibilitychange', () => { if (document.hidden && playing) { play(false); } });

    deck.classList.add('rc-ready');
    go(0);
})();
