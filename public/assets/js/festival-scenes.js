/**
 * Festival animation scenes, drawn on canvas.
 *
 *   <div class="fw-scene" data-scene="diyas"><canvas></canvas> ...text... </div>
 *
 * Every scene is a function of time only, so it can start anywhere, pause, and be shown as one still frame for people
 * who ask their system to reduce motion. Scenes run only while they are on screen.
 * Scene names match Festival::THEMES.
 */
(function () {
    'use strict';
    const TAU = Math.PI * 2;
    const { sin, cos, abs, floor, min, max, PI } = Math;
    const frac = (n) => n - floor(n);
    const hash = (a, b) => frac(sin(a * 127.1 + b * 311.7) * 43758.5453);
    const range = (n, f) => Array.from({ length: n }, (_, i) => f(i));
    const ease = (p) => 1 - Math.pow(1 - p, 3);
    const clamp = (n) => max(0, min(1, n));

    // ── Drawing helpers ────────────────────────────────────────────────────
    function disc(c, x, y, r, fill) { c.fillStyle = fill; c.beginPath(); c.arc(x, y, max(0, r), 0, TAU); c.fill(); }
    function glow(c, x, y, r, rgb, a) {
        const g = c.createRadialGradient(x, y, 0, x, y, r);
        g.addColorStop(0, `rgba(${rgb},${a})`); g.addColorStop(1, `rgba(${rgb},0)`);
        c.fillStyle = g; c.fillRect(x - r, y - r, r * 2, r * 2);
    }
    function at(c, x, y, angle, draw) { c.save(); c.translate(x, y); c.rotate(angle); draw(); c.restore(); }
    function flame(c, x, y, s, t, seed) {
        const f = 1 + 0.13 * sin(t * 9 + seed * 7) + 0.07 * sin(t * 17 + seed * 3), lean = sin(t * 3 + seed * 5) * s * 0.12;
        glow(c, x, y - s * 0.6, s * 3.4, '255,176,59', 0.3 + 0.05 * sin(t * 8 + seed));
        [['#F97316', 1], ['#FBBF24', 0.7], ['#FEF9C3', 0.38]].forEach(([col, k]) => {
            const w = s * 0.42 * k, h = s * 1.7 * k * f;
            c.fillStyle = col; c.beginPath(); c.moveTo(x, y);
            c.bezierCurveTo(x - w * 1.5, y - h * 0.3, x - w * 0.5 + lean, y - h * 0.7, x + lean, y - h);
            c.bezierCurveTo(x + w * 0.5 + lean, y - h * 0.7, x + w * 1.5, y - h * 0.3, x, y); c.fill();
        });
    }
    function lamp(c, x, y, s, t, seed) {
        flame(c, x, y - s * 0.1, s * 0.75, t, seed);
        c.fillStyle = '#B45309'; c.beginPath(); c.moveTo(x - s, y - s * 0.12);
        c.quadraticCurveTo(x, y + s * 1.15, x + s, y - s * 0.12); c.quadraticCurveTo(x, y + s * 0.18, x - s, y - s * 0.12); c.fill();
        c.strokeStyle = '#FCD34D'; c.lineWidth = max(1, s * 0.07); c.beginPath(); c.moveTo(x - s, y - s * 0.12); c.quadraticCurveTo(x, y + s * 0.18, x + s, y - s * 0.12); c.stroke();
    }
    function petal(c, len, wide, fill) { c.fillStyle = fill; c.beginPath(); c.moveTo(0, 0); c.quadraticCurveTo(wide, -len * 0.55, 0, -len); c.quadraticCurveTo(-wide, -len * 0.55, 0, 0); c.fill(); }
    function heart(c, x, y, s, fill) {
        c.fillStyle = fill; c.beginPath(); c.moveTo(x, y + s * 0.9);
        c.bezierCurveTo(x - s * 1.5, y - s * 0.1, x - s * 0.75, y - s * 1.1, x, y - s * 0.35);
        c.bezierCurveTo(x + s * 0.75, y - s * 1.1, x + s * 1.5, y - s * 0.1, x, y + s * 0.9); c.fill();
    }
    function star(c, x, y, r, points, inner, fill, turn) {
        c.fillStyle = fill; c.beginPath();
        for (let i = 0; i < points * 2; i++) { const a = (i * PI) / points - PI / 2 + (turn || 0), q = i % 2 ? r * inner : r; c.lineTo(x + cos(a) * q, y + sin(a) * q); }
        c.closePath(); c.fill();
    }
    function nightSky(w, h, n, r) { const s = range(n, () => [r() * w, r() * h, 0.4 + r() * 1.1, r() * 6]); return (c, t) => s.forEach(([x, y, q, o]) => disc(c, x, y, q, `rgba(255,255,255,${0.3 + 0.35 * sin(t * 1.4 + o)})`)); }
    /** Things that fall (dir 1) or rise (dir -1) for ever, swaying as they go. */
    function drift(w, h, n, r, dir, speed, draw) {
        const p = range(n, (i) => ({ i, x: r() * w, o: r(), v: speed * (0.6 + r() * 0.8), sway: 6 + r() * 18, f: 0.5 + r(), k: r() }));
        return (c, t) => p.forEach((q) => { const u = frac(q.o + t * q.v), y = (dir > 0 ? u : 1 - u) * (h + 60) - 30; draw(c, q.x + sin(t * q.f + q.o * 9) * q.sway, y, q, t, u); });
    }

    // ── Scenes: (width, height, random, focus) => (context, seconds) ───────
    // focus.x / focus.y is where the main object goes, clear of the text; focus.u is a size unit.
    const scenes = {
        fireworks(w, h, r, f) {
            const sky = nightSky(w, h, 40, r), cols = ['#FDE047', '#F472B6', '#67E8F9', '#A7F3D0', '#FDBA74', '#C4B5FD'];
            const shells = range(max(4, min(8, floor(w / 150))), () => ({ per: 2.4 + r() * 1.6, off: r() * 4 }));
            return (c, t) => {
                sky(c, t);
                shells.forEach((s, i) => {
                    const T = (t + s.off) / s.per, n = floor(T), p = T - n;
                    const x = w * (0.08 + 0.84 * hash(i + 1, n)), y = h * (0.14 + 0.36 * hash(i + 9, n)), col = cols[floor(hash(i + 3, n) * cols.length)];
                    if (p < 0.28) {
                        const q = ease(p / 0.28), yy = h + (y - h) * q;
                        const g = c.createLinearGradient(x, yy, x, yy + h * 0.16); g.addColorStop(0, col); g.addColorStop(1, 'rgba(255,255,255,0)');
                        c.strokeStyle = g; c.lineWidth = 2; c.beginPath(); c.moveTo(x, yy); c.lineTo(x, yy + h * 0.16); c.stroke();
                        return;
                    }
                    const q = (p - 0.28) / 0.72, R = f.u * (22 + 14 * hash(i + 5, n)) * ease(q), a = Math.pow(1 - q, 1.3);
                    if (q < 0.15) { glow(c, x, y, f.u * 30, '255,255,255', 0.5 * (1 - q / 0.15)); }
                    c.globalAlpha = a; c.strokeStyle = col; c.lineWidth = max(1, f.u * 0.55);
                    range(28, (j) => {
                        const an = (j * TAU) / 14 + (j > 13 ? 0.22 : 0), k = j > 13 ? 0.6 : 1, fall = q * q * f.u * 11;
                        const px = x + cos(an) * R * k, py = y + sin(an) * R * k + fall;
                        c.beginPath(); c.moveTo(x + cos(an) * R * k * 0.72, y + sin(an) * R * k * 0.72 + fall * 0.6); c.lineTo(px, py); c.stroke();
                        disc(c, px, py, f.u * 0.7, '#FFFFFF');
                    });
                    c.globalAlpha = 1;
                });
            };
        },

        diyas(w, h, r, f) {
            const sky = nightSky(w, h * 0.6, 26, r), s = f.u * 5.2, gap = s * 3.3, n = Math.ceil(w / gap) + 1;
            const sparks = drift(w, h, 22, r, -1, 0.09, (c, x, y, q, t, u) => disc(c, x, y, 1 + q.k * 1.4, `rgba(253,224,71,${0.8 * (1 - u)})`));
            return (c, t) => {
                sky(c, t); sparks(c, t);
                range(n, (i) => lamp(c, i * gap + gap * 0.1, h - s * 2.6, s * 0.62, t, i + 20));
                range(n, (i) => lamp(c, i * gap - gap * 0.4, h - s * 1.05, s, t, i));
                // One large lamp on a turning rangoli.
                at(c, f.x, f.y, t * 0.12, () => range(12, (i) => at(c, 0, 0, (i * TAU) / 12, () => { c.globalAlpha = 0.5; petal(c, f.u * 24, f.u * 5, i % 2 ? '#F59E0B' : '#DB2777'); c.globalAlpha = 1; })));
                lamp(c, f.x, f.y + f.u * 3, f.u * 11, t, 99);
            };
        },

        colours(w, h, r, f) {
            const cols = ['236,72,153', '250,204,21', '34,211,238', '74,222,128', '251,146,60', '192,132,252'];
            const puffs = range(max(7, floor(w / 95)), () => ({ per: 3.6 + r() * 2.4, off: r() * 6 }));
            return (c, t) => puffs.forEach((s, i) => {
                const T = (t + s.off) / s.per, n = floor(T), p = T - n, rgb = cols[floor(hash(i + 2, n) * cols.length)];
                const x = w * hash(i + 1, n), y = h * (0.12 + 0.76 * hash(i + 7, n)), R = f.u * (18 + 24 * hash(i + 4, n)) * ease(p), a = Math.pow(1 - p, 1.4);
                range(5, (j) => { const an = hash(i + j, n) * TAU; glow(c, x + cos(an) * R * 0.4, y + sin(an) * R * 0.4 - p * f.u * 6, max(1, R * 0.85), rgb, 0.42 * a); });
                range(22, (j) => {
                    const an = hash(i * 31 + j, n) * TAU, d = R * (0.5 + 1.1 * hash(j + 40, n + i));
                    disc(c, x + cos(an) * d, y + sin(an) * d + p * p * f.u * 16, f.u * (0.4 + 0.9 * hash(j, n + i)), `rgba(${rgb},${0.95 * a})`);
                });
            });
        },

        kites(w, h, r, f) {
            const cols = [['#F43F5E', '#FDE047'], ['#22C55E', '#FFFFFF'], ['#F97316', '#7DD3FC'], ['#FACC15', '#DB2777'], ['#A78BFA', '#FDE68A'], ['#06B6D4', '#FFFFFF']];
            const kites = range(max(3, min(7, floor(w / 170))), (i) => ({ x: 0.5 + r() * 0.5, y: 0.12 + r() * 0.5, s: f.u * (6 + r() * 5), o: r() * 9, col: cols[i % cols.length] }));
            kites[0] = { x: f.x / w, y: min(0.42, f.y / h), s: f.u * 15, o: 0, col: cols[0] };
            if (w < h * 1.6) { kites.forEach((k, i) => { if (i) { k.x = 0.1 + 0.8 * hash(i, 4); k.y *= 0.8; } }); }
            const clouds = range(4, () => [r(), 0.1 + r() * 0.5, f.u * (6 + r() * 6), 0.004 + r() * 0.006]);
            return (c, t) => {
                clouds.forEach(([x, y, s, v]) => { const X = frac(x + t * v) * (w + s * 8) - s * 4; [[-1.3, 0.2, 0.8], [0, 0, 1.15], [1.3, 0.2, 0.85]].forEach(([dx, dy, q]) => disc(c, X + dx * s, y * h + dy * s, s * q, 'rgba(255,255,255,0.13)')); });
                kites.forEach((k) => {
                    const x = k.x * w + sin(t * 0.7 + k.o) * k.s * 1.3, y = k.y * h + cos(t * 0.9 + k.o) * k.s * 0.6, a = 0.25 * sin(t * 0.7 + k.o) + 0.2, s = k.s;
                    c.strokeStyle = 'rgba(255,255,255,0.45)'; c.lineWidth = 1; c.beginPath(); c.moveTo(x, y); c.quadraticCurveTo(x - s * 2, y + (h - y) * 0.6, x - s * 5, h + 10); c.stroke();
                    at(c, x, y, a, () => {
                        [[0, -s, s * 0.8, 0, k.col[0]], [s * 0.8, 0, 0, s, k.col[1]], [0, s, -s * 0.8, 0, k.col[0]], [-s * 0.8, 0, 0, -s, k.col[1]]].forEach(([x1, y1, x2, y2, col]) => { c.fillStyle = col; c.beginPath(); c.moveTo(0, 0); c.lineTo(x1, y1); c.lineTo(x2, y2); c.fill(); });
                        c.strokeStyle = 'rgba(15,23,42,0.45)'; c.beginPath(); c.moveTo(0, -s); c.lineTo(0, s); c.moveTo(-s * 0.8, 0); c.quadraticCurveTo(0, -s * 0.35, s * 0.8, 0); c.stroke();
                        range(5, (i) => at(c, sin(t * 4 + i * 0.8) * s * 0.18, s * (1.15 + i * 0.27), sin(t * 4 + i) * 0.4, () => { c.fillStyle = k.col[i % 2]; c.beginPath(); c.moveTo(0, 0); c.lineTo(-s * 0.16, -s * 0.1); c.lineTo(-s * 0.16, s * 0.1); c.moveTo(0, 0); c.lineTo(s * 0.16, -s * 0.1); c.lineTo(s * 0.16, s * 0.1); c.fill(); }));
                    });
                });
            };
        },

        bonfire(w, h, r, f) {
            const sky = nightSky(w, h, 36, r), base = min(h - f.u * 7, f.y + f.u * 28);
            const sparks = range(46, () => ({ o: r(), v: 0.16 + r() * 0.22, dx: (r() - 0.5) * f.u * 50, s: 0.7 + r() * 1.7 }));
            return (c, t) => {
                sky(c, t);
                glow(c, f.x, base - f.u * 14, f.u * 75, '249,115,22', 0.4 + 0.05 * sin(t * 7));
                sparks.forEach((q) => { const u = frac(q.o + t * q.v); disc(c, f.x + q.dx * u + sin(t * 3 + q.o * 20) * f.u * 2, base - u * h * 0.95, q.s, `rgba(253,186,116,${1 - u})`); });
                [[-9, 0.65, 1], [8, 0.7, 2], [-4, 0.95, 3], [5, 0.9, 4], [0, 1.2, 5]].forEach(([dx, k, seed]) => flame(c, f.x + dx * f.u, base, f.u * 24 * k, t * 0.8, seed));
                [0.3, -0.3, 0].forEach((a, i) => at(c, f.x, base + f.u * (i === 2 ? 2.4 : 0), a, () => { c.fillStyle = ['#78350F', '#92400E', '#451A03'][i]; c.beginPath(); c.roundRect(-f.u * 17, -f.u * 2.2, f.u * 34, f.u * 4.4, f.u * 2); c.fill(); }));
            };
        },

        sunrise(w, h, r, f) {
            const sea = h * 0.72, birds = range(5, () => [r(), 0.12 + r() * 0.25, 0.012 + r() * 0.012, r() * 9]);
            return (c, t) => {
                const y = sea - f.u * (13 + 3 * sin(t * 0.35)), R = f.u * 15;
                glow(c, f.x, y, f.u * 100, '253,186,116', 0.55);
                at(c, f.x, y, t * 0.08, () => range(16, (i) => at(c, 0, 0, (i * TAU) / 16, () => { c.fillStyle = `rgba(254,240,138,${0.15 + 0.07 * sin(t * 1.5 + i)})`; c.beginPath(); c.moveTo(-f.u * 2, -R * 1.15); c.lineTo(f.u * 2, -R * 1.15); c.lineTo(f.u * 7, -R * 4.4); c.lineTo(-f.u * 7, -R * 4.4); c.fill(); })));
                disc(c, f.x, y, R, '#FDE68A'); disc(c, f.x, y, R * 0.86, '#FEF3C7');
                c.strokeStyle = 'rgba(69,26,3,0.65)'; c.lineWidth = max(1, f.u * 0.6);
                birds.forEach(([x, by, v, o]) => { const X = frac(x + t * v) * (w + 60) - 30, Y = by * h + sin(t + o) * 4, q = f.u * (2 + sin(t * 6 + o)); c.beginPath(); c.moveTo(X - f.u * 3.4, Y - q * 0.5); c.quadraticCurveTo(X - f.u, Y - q, X, Y); c.quadraticCurveTo(X + f.u, Y - q, X + f.u * 3.4, Y - q * 0.5); c.stroke(); });
                c.fillStyle = '#7C2D12'; c.fillRect(0, sea, w, h - sea);
                range(9, (i) => { const yy = sea + ((i + 0.6) / 9) * (h - sea), ww = f.u * (30 - i * 1.6) * (0.8 + 0.25 * sin(t * 1.7 + i * 1.3)); c.fillStyle = `rgba(254,215,170,${0.62 - i * 0.05})`; c.beginPath(); c.ellipse(f.x + sin(t * 1.2 + i) * f.u * 2.5, yy, ww / 2, max(1, f.u * 0.55), 0, 0, TAU); c.fill(); });
            };
        },

        tricolour(w, h, r, f) {
            const bands = ['#FF9933', '#FFFFFF', '#138808'], fw = f.u * 74, fh = f.u * 46, steps = 30;
            const bits = drift(w, h, 34, r, 1, 0.08, (c, x, y, q, t) => at(c, x, y, t * 2 * q.f + q.o * 6, () => { c.globalAlpha = 0.75; c.fillStyle = bands[q.i % 3]; c.fillRect(-3, -1.8 * abs(cos(t * 2 + q.o * 5)) - 0.5, 6, 3.6 * abs(cos(t * 2 + q.o * 5)) + 1); c.globalAlpha = 1; }));
            return (c, t) => {
                bits(c, t);
                const x0 = f.x - fw / 2, y0 = f.y - fh / 2, wave = (u) => sin(u * 6.5 - t * 2.6) * f.u * 2.6 * u;
                c.fillStyle = '#CBD5E1'; c.fillRect(x0 - f.u * 1.8, y0 - f.u * 4, f.u * 1.8, h); disc(c, x0 - f.u * 0.9, y0 - f.u * 4.5, f.u * 1.9, '#FCD34D');
                bands.forEach((col, b) => {
                    c.fillStyle = col; c.beginPath();
                    for (let i = 0; i <= steps; i++) { c.lineTo(x0 + (fw * i) / steps, y0 + (fh * b) / 3 + wave(i / steps)); }
                    for (let i = steps; i >= 0; i--) { c.lineTo(x0 + (fw * i) / steps, y0 + (fh * (b + 1)) / 3 + wave(i / steps) + 0.5); }
                    c.fill();
                });
                for (let i = 0; i < steps; i++) { const u = i / steps, s = cos(u * 6.5 - t * 2.6) * 0.16 * u; c.fillStyle = s > 0 ? `rgba(15,23,42,${s})` : `rgba(255,255,255,${-s})`; c.fillRect(x0 + fw * u, y0 + wave(u), fw / steps + 0.6, fh); }
                const R = fh * 0.145;
                at(c, x0 + fw / 2, y0 + fh / 2 + wave(0.5), 0, () => {
                    c.strokeStyle = '#000080'; c.lineWidth = max(1, f.u * 0.55); c.beginPath(); c.arc(0, 0, R, 0, TAU); c.stroke();
                    c.lineWidth = max(0.6, f.u * 0.25); range(24, (i) => { const a = (i * TAU) / 24; c.beginPath(); c.moveTo(0, 0); c.lineTo(cos(a) * R, sin(a) * R); c.stroke(); }); disc(c, 0, 0, R * 0.17, '#000080');
                });
            };
        },

        crescent(w, h, r, f) {
            const sky = nightSky(w, h, 60, r), moon = document.createElement('canvas'), R = f.u * 21;
            moon.width = moon.height = Math.ceil(R * 2 + 4);
            const m = moon.getContext('2d'); disc(m, R + 2, R + 2, R, '#FEF3C7'); m.globalCompositeOperation = 'destination-out'; disc(m, R * 1.45, R * 0.82, R * 0.86, '#000');
            const n = max(3, min(6, floor(w / 190))), lamps = range(n, (i) => ({ x: (w * (i + 0.5)) / n + (r() - 0.5) * 24, len: h * (0.13 + r() * 0.2), s: f.u * (4 + r() * 1.8), o: r() * 6 }));
            const cols = [['#F59E0B', '#FEF3C7'], ['#0D9488', '#FDE68A'], ['#BE185D', '#FDE68A']];
            return (c, t) => {
                sky(c, t);
                glow(c, f.x, f.y + f.u * 3, R * 3.2, '254,243,199', 0.24 + 0.04 * sin(t));
                at(c, f.x, f.y + f.u * 3, sin(t * 0.4) * 0.05, () => c.drawImage(moon, -R - 2, -R - 2));
                star(c, f.x + R * 0.42, f.y + f.u * 3 - R * 0.18, f.u * 5.4, 5, 0.42, '#FEF3C7', t * 0.25);
                lamps.forEach((l, i) => at(c, l.x, -4, sin(t * 0.9 + l.o) * 0.09, () => {
                    const s = l.s, [col, lit] = cols[i % 3];
                    c.strokeStyle = 'rgba(253,230,138,0.7)'; c.lineWidth = 1; c.beginPath(); c.moveTo(0, 0); c.lineTo(0, l.len); c.stroke();
                    glow(c, 0, l.len + s * 2.2, s * 5, '252,211,77', 0.32 + 0.07 * sin(t * 4 + l.o));
                    c.fillStyle = col; c.beginPath(); c.moveTo(0, l.len); c.lineTo(s * 1.1, l.len + s); c.lineTo(-s * 1.1, l.len + s); c.fill();
                    c.fillStyle = lit; c.beginPath(); c.moveTo(-s, l.len + s); c.lineTo(s, l.len + s); c.lineTo(s * 1.25, l.len + s * 2.2); c.lineTo(s * 0.8, l.len + s * 3.6); c.lineTo(-s * 0.8, l.len + s * 3.6); c.lineTo(-s * 1.25, l.len + s * 2.2); c.fill();
                    c.strokeStyle = col; c.lineWidth = max(1, s * 0.2); c.stroke(); c.beginPath(); c.moveTo(0, l.len + s); c.lineTo(0, l.len + s * 3.6); c.stroke();
                    c.fillStyle = col; c.fillRect(-s * 0.9, l.len + s * 3.5, s * 1.8, s * 0.5); c.fillRect(-0.7, l.len + s * 4, 1.4, s * 1.2);
                }));
            };
        },

        snow(w, h, r, f) {
            const flakes = drift(w, h, max(50, floor(w / 11)), r, 1, 0.075, (c, x, y, q) => disc(c, x, y, 0.8 + q.k * 2.4, `rgba(255,255,255,${0.45 + q.k * 0.5})`));
            const ground = h - f.u * 8, H = min(f.u * 70, ground * 0.86), bulbs = ['#FDE047', '#F43F5E', '#38BDF8', '#FFFFFF', '#FB923C'];
            return (c, t) => {
                const top = ground - H;
                c.fillStyle = '#5B3A1E'; c.fillRect(f.x - f.u * 2.4, ground - f.u * 7, f.u * 4.8, f.u * 8);
                [[0.08, 0.44, 0.17], [0.27, 0.68, 0.25], [0.48, 0.92, 0.34]].forEach(([a, b, hw], i) => { c.fillStyle = ['#22A05A', '#1B8A4C', '#15713E'][i]; c.beginPath(); c.moveTo(f.x, top + H * a); c.lineTo(f.x + H * hw, top + H * b); c.quadraticCurveTo(f.x, top + H * (b + 0.06), f.x - H * hw, top + H * b); c.fill(); });
                range(20, (i) => { const v = 0.2 + 0.7 * (i / 20), half = H * 0.33 * v * 0.86, x = f.x + sin(i * 2.4) * half, y = top + H * v, on = 0.55 + 0.45 * sin(t * 3 + i * 1.9), col = bulbs[i % 5]; c.globalAlpha = on; glow(c, x, y, f.u * 3.6, '255,255,255', 0.35); disc(c, x, y, f.u * 1.05, col); c.globalAlpha = 1; });
                glow(c, f.x, top + H * 0.05, f.u * 16, '253,224,71', 0.45 + 0.12 * sin(t * 2.4)); star(c, f.x, top + H * 0.05, f.u * 5, 5, 0.45, '#FDE047', sin(t) * 0.12);
                c.fillStyle = '#F1F5F9'; c.beginPath(); c.moveTo(0, h); for (let x = 0; x <= w + 20; x += 20) { c.lineTo(x, ground + sin(x * 0.011 + 1) * f.u * 2.4); } c.lineTo(w, h); c.fill();
                flakes(c, t);
            };
        },

        flowers(w, h, r, f) {
            const cols = ['#F97316', '#FACC15', '#F472B6', '#FFFFFF', '#FB7185'];
            const fall = drift(w, h, max(18, floor(w / 32)), r, 1, 0.06, (c, x, y, q, t) => at(c, x, y, t * q.f + q.o * 6, () => { c.globalAlpha = 0.9; range(6, (i) => at(c, 0, 0, (i * TAU) / 6, () => petal(c, f.u * (2 + q.k * 1.6), f.u * 1.3, cols[q.i % 5]))); disc(c, 0, 0, f.u * 0.7, '#B45309'); c.globalAlpha = 1; }));
            const rings = [[31, 24, '#F97316'], [25, 20, '#FACC15'], [19.5, 16, '#DB2777'], [14, 12, '#FFFFFF'], [9, 8, '#7C3AED']];
            return (c, t) => {
                glow(c, f.x, f.y, f.u * 50, '253,224,71', 0.2);
                rings.forEach(([R, n, col], k) => { const open = clamp(t * 0.9 - k * 0.12); at(c, f.x, f.y, (k % 2 ? -1 : 1) * t * 0.14, () => range(n, (i) => at(c, 0, 0, (i * TAU) / n, () => { c.translate(0, -f.u * R * open * 0.72); petal(c, f.u * R * 0.42 * open, f.u * R * 0.13, col); }))); });
                disc(c, f.x, f.y, f.u * 4 * (1 + 0.05 * sin(t * 2)), '#FACC15');
                fall(c, t);
            };
        },

        garland(w, h, r, f) {
            const leaves = ['#65A30D', '#4D7C0F', '#84CC16'], n = max(3, floor(w / 230)), span = w / n;
            const fall = drift(w, h, 16, r, 1, 0.055, (c, x, y, q, t) => at(c, x, y, sin(t * q.f + q.o * 6) * 1.2, () => petal(c, f.u * 5, f.u * 1.5, q.i % 3 ? '#FACC15' : '#F97316')));
            return (c, t) => {
                range(n, (k) => range(13, (i) => {
                    const u = i / 12, x = (k + u) * span, y = f.u * 3 + 4 * u * (1 - u) * f.u * 12, sway = sin(t * 1.3 + x * 0.013) * 0.16;
                    if (i % 2) { at(c, x, y, PI + sway, () => { petal(c, f.u * 14, f.u * 4, leaves[(i + k) % 3]); c.strokeStyle = 'rgba(254,249,195,0.5)'; c.lineWidth = 0.8; c.beginPath(); c.moveTo(0, 0); c.lineTo(0, -f.u * 12); c.stroke(); }); }
                    else { at(c, x, y + f.u, sway, () => { range(9, (j) => at(c, 0, 0, (j * TAU) / 9, () => petal(c, f.u * 3.8, f.u * 1.6, j % 2 ? '#F97316' : '#FB923C'))); disc(c, 0, 0, f.u * 1.5, '#FACC15'); }); }
                }));
                // The kalash: brass pot, mango leaves and coconut.
                const y = min(h - f.u * 17, f.y + f.u * 20), s = f.u * 12;
                glow(c, f.x, y, s * 4, '253,224,71', 0.24 + 0.05 * sin(t * 1.6));
                [-1.05, -0.62, -0.2, 0.2, 0.62, 1.05].forEach((a, i) => at(c, f.x, y - s * 0.95, a + sin(t * 1.4 + i) * 0.04, () => petal(c, s * 1.45, s * 0.42, leaves[i % 3])));
                c.fillStyle = '#92400E'; c.beginPath(); c.ellipse(f.x, y - s * 1.35, s * 0.5, s * 0.62, 0, 0, TAU); c.fill();
                c.fillStyle = '#D97706'; c.beginPath(); c.ellipse(f.x, y, s * 1.15, s * 0.95, 0, 0, TAU); c.fill(); c.fillRect(f.x - s * 0.62, y - s * 1.08, s * 1.24, s * 0.5); c.fillRect(f.x - s * 0.55, y + s * 0.8, s * 1.1, s * 0.3);
                c.fillStyle = '#FCD34D'; c.fillRect(f.x - s * 0.82, y - s * 1.15, s * 1.64, s * 0.2); disc(c, f.x, y, s * 0.22, '#B91C1C');
                const shine = frac(t * 0.22) * 2 - 0.5; c.strokeStyle = `rgba(255,251,235,${0.65 * clamp(1 - abs(shine - 0.5) * 1.6)})`; c.lineWidth = s * 0.13; c.beginPath(); c.ellipse(f.x, y, s * 0.85, s * 0.68, 0, PI * (0.8 + shine * 0.5), PI * (1 + shine * 0.5)); c.stroke();
                fall(c, t);
            };
        },

        lotus(w, h, r, f) {
            const water = f.y + f.u * 13, motes = drift(w, h, 30, r, -1, 0.045, (c, x, y, q, t, u) => disc(c, x, y, 0.8 + q.k * 1.6, `rgba(251,207,232,${0.7 * sin(u * PI)})`));
            return (c, t) => {
                range(4, (i) => { const u = frac(t * 0.13 + i / 4); c.strokeStyle = `rgba(233,213,255,${0.4 * (1 - u)})`; c.lineWidth = 1.4; c.beginPath(); c.ellipse(f.x, water, f.u * (18 + 62 * u), f.u * (4 + 15 * u), 0, 0, TAU); c.stroke(); });
                glow(c, f.x, f.y - f.u * 4, f.u * 48, '244,114,182', 0.32 + 0.06 * sin(t * 1.2));
                const open = 0.72 + 0.28 * sin(t * 0.55);
                [[7, 1.5, 27, 7.5, '#BE185D'], [6, 1.12, 26, 7, '#EC4899'], [5, 0.75, 23, 6.5, '#F9A8D4'], [3, 0.36, 19, 6, '#FCE7F3']].forEach(([n, spread, len, wide, col]) => range(n, (i) => at(c, f.x, water, (n > 1 ? (i / (n - 1)) * 2 - 1 : 0) * spread * open, () => petal(c, f.u * len, f.u * wide, col))));
                glow(c, f.x, water - f.u * 14, f.u * 13, '254,240,138', 0.5);
                c.fillStyle = '#15803D'; [[-23, 3, 13], [24, 4, 11]].forEach(([dx, dy, s]) => { c.beginPath(); c.ellipse(f.x + dx * f.u, water + dy * f.u + sin(t + dx) * 0.8, f.u * s, f.u * s * 0.27, 0, 0.12, TAU - 0.12); c.lineTo(f.x + dx * f.u, water + dy * f.u); c.fill(); });
                motes(c, t);
            };
        },

        bells(w, h, r, f) {
            const petals = drift(w, h, max(16, floor(w / 45)), r, 1, 0.06, (c, x, y, q, t) => at(c, x, y, t * q.f + q.o * 6, () => { c.globalAlpha = 0.85; petal(c, f.u * 3.6, f.u * 1.6, q.i % 2 ? '#F97316' : '#FACC15'); c.globalAlpha = 1; }));
            const bells = [[0, 0.17, 15], [-31, 0.05, 10], [31, 0.08, 10]];
            return (c, t) => {
                at(c, f.x, -f.u * 6, 0, () => range(9, (i) => at(c, 0, 0, PI + (i - 4) * 0.24 + sin(t * 0.3) * 0.05, () => { const g = c.createLinearGradient(0, 0, 0, -h * 1.1); g.addColorStop(0, `rgba(254,240,138,${0.17 + 0.05 * sin(t + i)})`); g.addColorStop(1, 'rgba(254,240,138,0)'); c.fillStyle = g; c.beginPath(); c.moveTo(-2, 0); c.lineTo(2, 0); c.lineTo(f.u * 7, -h * 1.1); c.lineTo(-f.u * 7, -h * 1.1); c.fill(); })));
                petals(c, t);
                bells.forEach(([dx, dy, k], i) => {
                    const s = f.u * k, len = h * dy + f.u * 7, a = sin(t * 2.1 + i * 0.9) * 0.2;
                    at(c, f.x + dx * f.u, -2, a, () => {
                        c.strokeStyle = '#FCD34D'; c.lineWidth = max(1.4, s * 0.09); c.setLineDash([s * 0.18, s * 0.12]); c.beginPath(); c.moveTo(0, 0); c.lineTo(0, len); c.stroke(); c.setLineDash([]);
                        glow(c, 0, len + s, s * 3, '252,211,77', 0.2);
                        disc(c, sin(t * 2.1 + i * 0.9 - 0.7) * s * 0.4, len + s * 2.02, s * 0.23, '#92400E');
                        const g = c.createLinearGradient(-s, 0, s, 0); g.addColorStop(0, '#B45309'); g.addColorStop(0.38, '#FDE68A'); g.addColorStop(1, '#92400E');
                        c.fillStyle = g; c.beginPath(); c.moveTo(0, len); c.bezierCurveTo(-s * 0.95, len + s * 0.12, -s * 0.55, len + s * 1.35, -s * 1.12, len + s * 1.82); c.lineTo(s * 1.12, len + s * 1.82); c.bezierCurveTo(s * 0.55, len + s * 1.35, s * 0.95, len + s * 0.12, 0, len); c.fill();
                        c.fillStyle = '#D97706'; c.beginPath(); c.roundRect(-s * 1.18, len + s * 1.74, s * 2.36, s * 0.2, s * 0.1); c.fill(); disc(c, 0, len, s * 0.17, '#FCD34D');
                    });
                    const p = frac((t * 2.1) / TAU + i * 0.3); c.strokeStyle = `rgba(254,243,199,${0.32 * (1 - p)})`; c.lineWidth = 1.2; c.beginPath(); c.arc(f.x + dx * f.u, len + s, s * (1.6 + p * 1.8), 0.25 * PI, 0.75 * PI); c.stroke();
                });
            };
        },

        candles(w, h, r, f) {
            const list = [[-19, 21], [0, 31], [19, 17]], base = min(h, f.y + f.u * 40);
            const motes = drift(w, h, 14, r, -1, 0.022, (c, x, y, q, t, u) => disc(c, x, y, 1, `rgba(254,243,199,${0.35 * sin(u * PI)})`));
            return (c, t) => {
                motes(c, t);
                glow(c, f.x, base - f.u * 34, f.u * 72, '251,191,36', 0.18 + 0.02 * sin(t * 1.1));
                list.forEach(([dx, len], i) => {
                    const x = f.x + dx * f.u, top = base - len * f.u, s = f.u * 5;
                    const g = c.createLinearGradient(0, top, 0, base); g.addColorStop(0, '#FEF3C7'); g.addColorStop(0.35, '#D6D3D1'); g.addColorStop(1, '#78716C');
                    c.fillStyle = g; c.fillRect(x - s, top, s * 2, h - top); c.fillStyle = '#FFFBEB'; c.beginPath(); c.ellipse(x, top, s, s * 0.3, 0, 0, TAU); c.fill();
                    c.fillStyle = '#292524'; c.fillRect(x - 0.7, top - s * 0.5, 1.4, s * 0.5); flame(c, x, top - s * 0.35, f.u * 6, t * 0.45, i + 1);
                });
            };
        },

        hearts(w, h, r, f) {
            const cols = ['#FDA4AF', '#FB7185', '#FECDD3', '#F9A8D4'];
            const rise = drift(w, h, max(16, floor(w / 48)), r, -1, 0.07, (c, x, y, q, t, u) => { c.globalAlpha = 0.85 * sin(u * PI); heart(c, x, y, f.u * (1.6 + q.k * 2.8), cols[q.i % 4]); c.globalAlpha = 1; });
            return (c, t) => {
                rise(c, t);
                const b = frac(t * 0.9), beat = 1 + 0.09 * Math.exp(-pow2((b - 0.12) / 0.07)) + 0.06 * Math.exp(-pow2((b - 0.34) / 0.07)), s = f.u * 19 * beat;
                range(2, (i) => { const u = frac(t * 0.45 + i / 2); c.globalAlpha = 0.28 * (1 - u); heart(c, f.x, f.y, s * (1 + u * 0.9), '#FB7185'); c.globalAlpha = 1; });
                heart(c, f.x, f.y, s, '#F43F5E'); heart(c, f.x - s * 0.06, f.y - s * 0.07, s * 0.8, '#FB7185');
                c.fillStyle = 'rgba(255,255,255,0.6)'; c.beginPath(); c.ellipse(f.x - s * 0.52, f.y - s * 0.36, s * 0.13, s * 0.22, 0.6, 0, TAU); c.fill();
            };
        },

        leaves(w, h, r, f) {
            const cols = ['#4ADE80', '#86EFAC', '#A3E635', '#22C55E'], ground = min(h - f.u * 5, f.y + f.u * 36);
            const fall = drift(w, h, max(14, floor(w / 60)), r, 1, 0.05, (c, x, y, q, t) => at(c, x, y, sin(t * q.f + q.o * 6) * 1.4 + 2, () => { c.globalAlpha = 0.8; petal(c, f.u * (3.4 + q.k * 2.6), f.u * 1.7, cols[q.i % 4]); c.globalAlpha = 1; }));
            const pairs = [[0.3, 13], [0.48, 16], [0.66, 14], [0.84, 11]];
            return (c, t) => {
                glow(c, f.x, f.y, f.u * 58, '187,247,208', 0.24);
                const cycle = t % 14, g = ease(clamp(cycle / 4.5)) * (cycle > 13 ? 14 - cycle : 1), H = f.u * 58 * g, sway = sin(t * 0.9) * f.u * 2.4 * g, px = (u) => f.x + sway * u * u;
                c.strokeStyle = '#A16207'; c.lineWidth = f.u * 1.7; c.lineCap = 'round'; c.beginPath(); c.moveTo(f.x, ground); c.quadraticCurveTo(f.x, ground - H * 0.5, px(1), ground - H); c.stroke(); c.lineCap = 'butt';
                pairs.forEach(([u, len], i) => { const k = clamp((g - u * 0.8) * 5); if (!k) { return; } [-1, 1].forEach((side) => at(c, px(u), ground - H * u, side * (1.05 + sin(t * 1.3 + i) * 0.07), () => petal(c, f.u * len * k, f.u * 5 * k, side > 0 ? '#4ADE80' : '#22C55E'))); });
                at(c, px(1), ground - H, sway * 0.02, () => petal(c, f.u * 10 * g, f.u * 3.4 * g, '#BBF7D0'));
                c.fillStyle = '#713F12'; c.beginPath(); c.ellipse(f.x, ground + f.u * 2, f.u * 23, f.u * 5, 0, PI, TAU); c.fill(); c.fillStyle = '#14532D'; c.fillRect(0, ground + f.u * 1.8, w, h);
                fall(c, t);
            };
        },

        chalk(w, h, r, f) {
            const dust = drift(w, h, 34, r, 1, 0.03, (c, x, y, q, t, u) => disc(c, x, y, 0.7 + q.k, `rgba(255,255,255,${0.45 * sin(u * PI)})`));
            const marks = ['A', 'B', 'C', '1', '2', '3', '+', '=', 'π', '√', '∑', '?'], notes = range(max(7, floor(w / 95)), (i) => [w * r(), h * (0.12 + r() * 0.76), marks[i % 12], r() * 6]);
            return (c, t) => {
                dust(c, t);
                c.textAlign = 'center'; c.font = `600 ${f.u * 8}px "Comic Sans MS", "Segoe Print", cursive`;
                notes.forEach(([x, y, s, o]) => { c.fillStyle = `rgba(255,255,255,${0.12 + 0.12 * sin(t * 0.8 + o)})`; c.fillText(s, x, y + sin(t * 0.7 + o) * 4); });
                // Open book, turning a page.
                const s = f.u * 25, y = f.y + f.u * 13;
                glow(c, f.x, y - s * 0.4, s * 2.2, '254,240,138', 0.28);
                [-1, 1].forEach((d) => { c.fillStyle = d < 0 ? '#F8FAFC' : '#E2E8F0'; c.beginPath(); c.moveTo(f.x, y); c.quadraticCurveTo(f.x + d * s * 0.5, y - s * 0.32, f.x + d * s, y - s * 0.1); c.lineTo(f.x + d * s, y - s * 0.78); c.quadraticCurveTo(f.x + d * s * 0.5, y - s, f.x, y - s * 0.68); c.fill(); });
                const turn = cos(clamp(frac(t * 0.28) * 1.8) * PI); c.fillStyle = '#FFFFFF'; c.strokeStyle = '#94A3B8'; c.lineWidth = 0.8; c.beginPath(); c.moveTo(f.x, y); c.quadraticCurveTo(f.x + turn * s * 0.5, y - s * (0.32 + 0.3 * (1 - abs(turn))), f.x + turn * s, y - s * (0.1 + 0.4 * (1 - abs(turn)))); c.lineTo(f.x + turn * s, y - s * (0.78 + 0.4 * (1 - abs(turn)))); c.quadraticCurveTo(f.x + turn * s * 0.5, y - s * (1 + 0.3 * (1 - abs(turn))), f.x, y - s * 0.68); c.fill(); c.stroke();
                range(5, (i) => { const u = frac(t * 0.2 + i / 5); star(c, f.x + sin(i * 2.3 + t * 0.5) * s * 0.9, y - s * (0.9 + u * 1.1), f.u * 2.8 * sin(u * PI), 5, 0.45, '#FDE047', t); });
            };
        },

        balloons(w, h, r, f) {
            const cols = ['#F43F5E', '#FACC15', '#22D3EE', '#A78BFA', '#4ADE80', '#FB923C'];
            const draw = (c, x, y, s, col, t, o) => at(c, x, y, sin(t * 0.9 + o) * 0.1, () => {
                c.strokeStyle = 'rgba(255,255,255,0.55)'; c.lineWidth = 1; c.beginPath(); c.moveTo(0, s * 1.25); c.bezierCurveTo(s * 0.4, s * 2, -s * 0.4, s * 2.6, sin(t + o) * s * 0.3, s * 3.4); c.stroke();
                c.fillStyle = col; c.beginPath(); c.ellipse(0, 0, s, s * 1.2, 0, 0, TAU); c.fill(); c.beginPath(); c.moveTo(0, s * 1.12); c.lineTo(-s * 0.16, s * 1.36); c.lineTo(s * 0.16, s * 1.36); c.fill();
                c.fillStyle = 'rgba(255,255,255,0.42)'; c.beginPath(); c.ellipse(-s * 0.38, -s * 0.45, s * 0.17, s * 0.32, 0.5, 0, TAU); c.fill();
            });
            const rise = drift(w, h, max(6, floor(w / 105)), r, -1, 0.045, (c, x, y, q, t) => { c.globalAlpha = 0.72; draw(c, x, y, f.u * (4.5 + q.k * 4), cols[q.i % 6], t, q.o * 9); c.globalAlpha = 1; });
            return (c, t) => { rise(c, t); [[-13, 2, 12, 0], [13, 0, 12, 2], [0, -11, 13.5, 1]].forEach(([dx, dy, s, k]) => draw(c, f.x + dx * f.u, f.y + dy * f.u + sin(t * 1.1 + k) * f.u * 2, f.u * s, cols[k], t, k)); };
        },

        confetti(w, h, r, f) {
            const cols = ['#FDE047', '#F472B6', '#67E8F9', '#A7F3D0', '#FDBA74', '#C4B5FD'];
            const fall = drift(w, h, max(44, floor(w / 13)), r, 1, 0.11, (c, x, y, q, t) => at(c, x, y, t * q.f * 2 + q.o * 6, () => { c.fillStyle = cols[q.i % 6]; const s = f.u * (1.3 + q.k); q.i % 4 ? c.fillRect(-s, -s * 0.55 * cos(t * 3 * q.f + q.o * 9), s * 2, s * 1.1 * cos(t * 3 * q.f + q.o * 9)) : disc(c, 0, 0, s * 0.75, cols[q.i % 6]); }));
            return (c, t) => {
                fall(c, t);
                // A party popper that goes off every few seconds.
                const p = (t % 3.6) / 3.6, x = f.x - f.u * 15, y = f.y + f.u * 21, kick = p < 0.08 ? sin((p / 0.08) * PI) * 0.12 : 0;
                range(34, (i) => { const an = -PI / 4 + (hash(i, 1) - 0.5) * 1.25, d = f.u * (30 + 44 * hash(i, 2)) * ease(clamp(p * 1.7)); at(c, x + f.u * 9 + cos(an) * d, y - f.u * 9 + sin(an) * d + p * p * f.u * 58, i + t * 5, () => { c.globalAlpha = clamp(1.35 - p * 1.5); c.fillStyle = cols[i % 6]; c.fillRect(-f.u * 1.4, -f.u * 0.7, f.u * 2.8, f.u * 1.4); c.globalAlpha = 1; }); });
                at(c, x, y, PI / 4 - kick, () => { c.fillStyle = '#FACC15'; c.beginPath(); c.moveTo(0, f.u * 13); c.lineTo(-f.u * 7.5, -f.u * 12); c.lineTo(f.u * 7.5, -f.u * 12); c.fill(); c.fillStyle = '#DB2777'; [[-4, 2.4], [3, 4.4]].forEach(([yy, ww]) => c.fillRect(-f.u * (7.4 - ww), f.u * -yy, f.u * (7.4 - ww) * 2, f.u * 2.6)); c.fillStyle = '#7C2D12'; c.beginPath(); c.ellipse(0, -f.u * 12, f.u * 7.5, f.u * 2.1, 0, 0, TAU); c.fill(); });
            };
        },
    };
    function pow2(n) { return n * n; }

    // ── Player ─────────────────────────────────────────────────────────────
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    const players = new WeakMap();

    function mount(box) {
        if (players.has(box)) { players.get(box).restart(); return; }
        const canvas = box.querySelector('canvas'), ctx = canvas && canvas.getContext('2d');
        if (!ctx) { return; }
        let draw = null, w = 0, h = 0, seen = false, frame = 0, start = 0, name = '';

        function build() {
            const rect = box.getBoundingClientRect(), dpr = min(2, window.devicePixelRatio || 1);
            w = Math.round(rect.width); h = Math.round(rect.height); name = box.dataset.scene;
            if (!w || !h) { draw = null; return; }
            canvas.width = w * dpr; canvas.height = h * dpr; ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            let seed = 7; const random = () => hash(seed++, 13);
            const wide = w > h * 1.6 && box.dataset.focus !== 'centre';
            const focus = { x: wide ? w * (w > h * 3 ? 0.84 : 0.76) : w / 2, y: h * (box.dataset.focus === 'top' ? 0.27 : wide ? 0.5 : 0.42), u: max(0.8, min(h, w * 0.75) / (box.dataset.focus === 'top' ? 190 : 100)) };
            draw = (scenes[name] || scenes.confetti)(w, h, random, focus);
        }
        function paint(t) { ctx.clearRect(0, 0, w, h); ctx.save(); draw(ctx, t); ctx.restore(); }
        function tick(now) {
            frame = 0;
            if (!seen || !draw) { return; }
            if (calm.matches) { paint(5); return; }
            start = start || now - 2000; // Begin part-way in, so nothing opens on an empty scene.
            paint((now - start) / 1000);
            frame = requestAnimationFrame(tick);
        }
        function play() { if (!frame && seen) { frame = requestAnimationFrame(tick); } }
        const player = { restart() { build(); start = 0; play(); } };
        players.set(box, player);
        new ResizeObserver(() => { const r = box.getBoundingClientRect(); if (Math.round(r.width) !== w || Math.round(r.height) !== h || box.dataset.scene !== name) { build(); play(); } }).observe(box);
        new IntersectionObserver((e) => { seen = e[e.length - 1].isIntersecting; play(); }).observe(box);
        calm.addEventListener('change', play);
        build();
    }

    window.FestivalScenes = { names: Object.keys(scenes), mount, set(box, name) { box.dataset.scene = name; mount(box); }, mountAll(root) { (root || document).querySelectorAll('.fw-scene').forEach(mount); } };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', () => window.FestivalScenes.mountAll()); } else { window.FestivalScenes.mountAll(); }
})();
