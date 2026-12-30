<?php
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$initials = fn(string $n) => mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($n)) ?: [], 0, 2))));
$photoUrl = !empty($me->photo) ? 'index.php?route=file/show&key=' . urlencode((string) $me->photo) : '';
$rankPct = ($total_evaluated > 1 && $rank > 0) ? max(5, min(98, round((1 - ($rank - 1) / ($total_evaluated - 1)) * 100))) : ($rank === 1 ? 98 : 50);
$maxWk = max(1, max($weeks));
?>
<style>
.rc-shell { position: relative; background: radial-gradient(circle at 20% 20%, rgba(37,99,235,0.22), transparent 45%), radial-gradient(circle at 80% 75%, rgba(220,38,38,0.16), transparent 45%), #070a12; border-radius: 20px; padding: 1.5rem; color: #f8fafc; min-height: 560px; overflow: hidden; box-shadow: 0 24px 60px rgba(2,6,23,0.55); }
.rc-topbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem; margin-bottom: 1rem; position: relative; z-index: 5; }
.rc-dots { position: fixed; right: 28px; top: 50%; transform: translateY(-50%); display: flex; flex-direction: column; gap: 8px; z-index: 20; }
@media (min-width: 992px) { .rc-dots { position: absolute; right: 18px; } }
.rc-dot { width: 6px; height: 14px; border-radius: 999px; background: rgba(255,255,255,0.25); border: 0; padding: 0; cursor: pointer; transition: all .25s ease; }
.rc-dot.active { height: 28px; background: #a3e635; }
.rc-slide { display: none; animation: rcFade .38s ease; min-height: 450px; flex-direction: column; justify-content: center; padding: 1rem 2rem 1rem 1rem; }
.rc-slide.active { display: flex; }
@keyframes rcFade { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: translateY(0); } }
.rc-avatar-stack { position: relative; width: 120px; height: 145px; margin: 1.25rem auto; }
.rc-card-tilt { position: absolute; inset: 0; border-radius: 16px; }
.rc-photo { position: relative; width: 120px; height: 145px; border-radius: 16px; overflow: hidden; background: #1e293b; border: 2px solid rgba(255,255,255,0.22); display: flex; align-items: center; justify-content: center; font-size: 2.4rem; font-weight: 800; color: #fff; box-shadow: 0 18px 36px rgba(0,0,0,0.45); }
.rc-photo img { width: 100%; height: 100%; object-fit: cover; }
.rc-pill-tag { position: absolute; font-size: .72rem; font-weight: 700; padding: 4px 10px; border-radius: 999px; color: #fff; box-shadow: 0 6px 16px rgba(0,0,0,0.35); }
.rc-num-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(135px, 1fr)); gap: 1rem; margin-top: 1.5rem; }
.rc-num-card { border-radius: 16px; padding: 1.25rem 1rem; min-height: 165px; display: flex; flex-direction: column; justify-content: space-between; color: #fff; transition: transform .2s ease; }
.rc-num-card:hover { transform: translateY(-4px); }
.rc-num-val { font-size: 2.35rem; font-weight: 800; line-height: 1; letter-spacing: -0.02em; }
.rc-rank-bar { height: 6px; border-radius: 999px; background: rgba(255,255,255,0.16); position: relative; margin: 1.5rem 0 .75rem; }
.rc-rank-fill { height: 100%; border-radius: 999px; background: linear-gradient(90deg, #3b82f6, #60a5fa); }
.rc-rank-knob { position: absolute; top: 50%; transform: translate(-50%, -50%); width: 16px; height: 16px; border-radius: 50%; background: #fff; border: 4px solid #2563eb; box-shadow: 0 0 14px rgba(59,130,246,0.9); }
.rc-tilt-box { border-radius: 16px; padding: 1.25rem; color: #fff; text-align: left; }
.rc-bars { display: flex; align-items: flex-end; gap: 12px; height: 170px; padding: 1rem; background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.08); border-radius: 16px; }
.rc-bar-col { flex: 1; display: flex; flex-direction: column; align-items: center; height: 100%; justify-content: flex-end; gap: 6px; }
.rc-bar { width: 100%; max-width: 44px; border-radius: 8px 8px 4px 4px; background: rgba(255,255,255,0.22); transition: height .4s ease; }
.rc-bar.is-peak { background: #ef4444; box-shadow: 0 0 18px rgba(239,68,68,0.45); }
.rc-next-btn { background: none; border: 0; color: #cbd5e1; font-size: .85rem; font-weight: 600; cursor: pointer; padding: 0; }
.rc-next-btn:hover { color: #fff; }
</style>

<div class="rc-shell" id="rc-deck">
    <div class="rc-topbar">
        <form method="GET" action="index.php" class="d-flex align-items-center gap-2">
            <input type="hidden" name="route" value="recap/index">
            <input type="month" name="month" value="<?php echo $h($month); ?>" class="form-control form-control-sm bg-dark text-white border-secondary" style="max-width: 170px;" onchange="this.form.submit()">
        </form>
        <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-outline-light" id="rc-prev-btn"><i class="fa-solid fa-arrow-up"></i></button>
            <button type="button" class="btn btn-sm btn-outline-light" id="rc-next-btn"><i class="fa-solid fa-arrow-down"></i></button>
            <a href="index.php?route=attendance/index" class="btn btn-sm btn-outline-secondary text-white">Back to My Attendance</a>
        </div>
    </div>

    <div class="rc-dots" aria-label="Recap slides">
        <?php for ($i = 0; $i < 6; $i++): ?>
            <button type="button" class="rc-dot <?php echo $i === 0 ? 'active' : ''; ?>" data-slide="<?php echo $i; ?>" aria-label="Slide <?php echo $i + 1; ?>"></button>
        <?php endfor; ?>
    </div>

    <!-- Slide 1: Welcome -->
    <section class="rc-slide active text-center" data-idx="0">
        <div class="text-uppercase small fw-semibold" style="letter-spacing:.18em;color:#94a3b8;"><?php echo $h(strtoupper($month_label)); ?> RECAP</div>
        <h1 class="display-5 fw-bold mt-2">Hello, <span style="color:#94a3b8;"><?php echo $h($me->name); ?>.</span></h1>
        <div class="rc-avatar-stack">
            <div class="rc-card-tilt" style="background:#dc2626;transform:rotate(-14deg) translateX(-14px);"></div>
            <div class="rc-card-tilt" style="background:#2563eb;transform:rotate(-7deg) translateX(-7px);"></div>
            <div class="rc-card-tilt" style="background:#eab308;transform:rotate(6deg) translateX(7px);"></div>
            <div class="rc-photo">
                <?php if ($photoUrl): ?><img src="<?php echo $h($photoUrl); ?>" alt="" onerror="this.remove()"><?php else: echo $h($initials($me->name)); endif; ?>
            </div>
            <span class="rc-pill-tag" style="background:#2563eb;top:-10px;left:-42px;transform:rotate(-10deg);">Recap</span>
            <span class="rc-pill-tag" style="background:#16a34a;top:-8px;right:-34px;transform:rotate(12deg);"><?php echo $h($short_month); ?></span>
        </div>
        <p class="text-secondary mb-3">Ready for a walk down memory lane?</p>
        <div><button type="button" class="btn btn-light fw-bold px-4 py-2 rounded-pill rc-go-next">Rewind <?php echo $h($short_month); ?></button></div>
    </section>

    <!-- Slide 2: Month in Numbers -->
    <section class="rc-slide" data-idx="1">
        <div class="small fw-bold text-uppercase text-danger mb-1">Congrats! You did it</div>
        <h2 class="display-6 fw-bold mb-1">Your month in numbers.</h2>
        <p class="text-secondary mb-0">Every check-in, hour, and completed task added value to your team.</p>
        <div class="rc-num-grid">
            <div class="rc-num-card" style="background:#dc2626;"><i class="fa-solid fa-calendar-check"></i><div><div class="rc-num-val"><?php echo (int) $days_present; ?></div><div class="small opacity-75">Days present</div></div></div>
            <div class="rc-num-card" style="background:#2563eb;"><i class="fa-solid fa-clock"></i><div><div class="rc-num-val"><?php echo $hours_worked; ?>h</div><div class="small opacity-75">Hours logged</div></div></div>
            <div class="rc-num-card" style="background:#f59e0b;"><i class="fa-solid fa-circle-check"></i><div><div class="rc-num-val"><?php echo (int) $tasks_completed; ?></div><div class="small opacity-75">Tasks completed</div></div></div>
            <div class="rc-num-card" style="background:#15803d;"><i class="fa-solid fa-bolt"></i><div><div class="rc-num-val"><?php echo (int) $checkins_count; ?></div><div class="small opacity-75">Hourly updates</div></div></div>
            <div class="rc-num-card" style="background:#1e293b;border:1px solid rgba(255,255,255,0.12);"><i class="fa-solid fa-video"></i><div><div class="rc-num-val"><?php echo (int) $meetings_count; ?></div><div class="small opacity-75">Meetings</div></div></div>
        </div>
        <div class="text-end mt-4"><button type="button" class="rc-next-btn rc-go-next">Next: See how you stack up ↓</button></div>
    </section>

    <!-- Slide 3: Stack Up -->
    <section class="rc-slide" data-idx="2">
        <div class="row align-items-center g-4">
            <div class="col-md-6">
                <div class="small text-uppercase text-secondary fw-semibold mb-1">Stack</div>
                <h2 class="display-6 fw-bold">See how you stack up <span class="text-secondary">against your colleagues</span></h2>
                <p class="text-secondary mb-0">Your contributions are moving the needle. Here is your current performance standing.</p>
            </div>
            <div class="col-md-6 d-flex justify-content-center align-items-center gap-3">
                <div class="p-3 rounded-4 text-center" style="background:#111827;border:1px solid rgba(255,255,255,0.1);transform:rotate(-6deg);min-width:95px;">
                    <div class="small text-secondary">Total</div>
                    <div class="h3 fw-bold mb-0"><?php echo $total_evaluated ?: '—'; ?></div>
                    <div class="small text-secondary">evaluated</div>
                </div>
                <div class="p-3 rounded-4 text-center position-relative" style="background:linear-gradient(145deg,#1d4ed8,#0f172a);border:2px solid #60a5fa;min-width:135px;">
                    <span class="rc-pill-tag" style="background:#2563eb;top:-12px;left:50%;transform:translateX(-50%);">You are here</span>
                    <div class="display-5 fw-bold mt-2 mb-0"><?php echo $rank ? '#' . $rank : '—'; ?></div>
                    <div class="small text-info"><?php echo $my_score ? number_format($my_score, 1) . '%' : 'Pending'; ?></div>
                </div>
                <div class="p-3 rounded-4 text-center" style="background:#111827;border:1px solid rgba(255,255,255,0.1);transform:rotate(6deg);min-width:95px;">
                    <div class="small text-secondary">Top</div>
                    <div class="h3 fw-bold mb-0">#1</div>
                    <div class="small text-secondary"><?php echo $top_score ? number_format($top_score, 1) . '%' : '—'; ?></div>
                </div>
            </div>
        </div>
        <div class="rc-rank-bar"><div class="rc-rank-fill" style="width:<?php echo $rankPct; ?>%;"></div><div class="rc-rank-knob" style="left:<?php echo $rankPct; ?>%;"></div></div>
        <div class="d-flex justify-content-between small text-secondary"><span>Start</span><span>You are here</span><span>#1</span></div>
        <div class="text-end mt-3"><button type="button" class="rc-next-btn rc-go-next">Next: Your score breakdown ↓</button></div>
    </section>

    <!-- Slide 4: Breakdown -->
    <section class="rc-slide" data-idx="3">
        <div class="small text-uppercase text-secondary fw-semibold mb-1">At a glance</div>
        <h2 class="display-6 fw-bold mb-4">Your performance <span class="text-secondary">breakdown.</span></h2>
        <div class="row g-3 align-items-center">
            <div class="col-md-4 text-center">
                <div class="d-inline-flex flex-column align-items-center justify-content-center rounded-circle" style="width:170px;height:170px;border:12px solid #2563eb;background:rgba(37,99,235,0.08);">
                    <div class="h2 fw-bold mb-0"><?php echo $my_score ? number_format($my_score, 1) . '%' : '—'; ?></div>
                    <div class="small text-secondary">Overall Score</div>
                </div>
            </div>
            <div class="col-md-8 d-flex flex-wrap gap-3">
                <div class="rc-tilt-box flex-fill" style="background:#f59e0b;transform:rotate(-2deg);min-width:140px;"><div class="small opacity-75">Attendance</div><div class="display-6 fw-bold"><?php echo round($att_score); ?>%</div></div>
                <div class="rc-tilt-box flex-fill" style="background:#2563eb;min-width:140px;"><div class="small opacity-75">Punctuality</div><div class="display-6 fw-bold"><?php echo round($punct_score); ?>%</div></div>
                <div class="rc-tilt-box flex-fill" style="background:#dc2626;transform:rotate(2deg);min-width:140px;"><div class="small opacity-75">Task Completion</div><div class="display-6 fw-bold"><?php echo round($task_score); ?>%</div></div>
            </div>
        </div>
        <div class="text-end mt-4"><button type="button" class="rc-next-btn rc-go-next">Next: Your busiest week ↓</button></div>
    </section>

    <!-- Slide 5: Busiest Week -->
    <section class="rc-slide" data-idx="4">
        <div class="row g-4 align-items-center">
            <div class="col-md-5">
                <div class="small text-uppercase text-secondary fw-semibold mb-1"><?php echo $h($month_label); ?> in focus</div>
                <h2 class="display-6 fw-bold">Your busiest week: <span style="color:#3b82f6;">Week <?php echo (int) $busiest_week; ?></span></h2>
                <p class="text-secondary">Week <?php echo (int) $busiest_week; ?> led the month with <?php echo (int) $weeks[$busiest_week]; ?> active work day(s).</p>
            </div>
            <div class="col-md-7">
                <div class="rc-bars">
                    <?php foreach ($weeks as $wk => $cnt): $pct = $cnt > 0 ? max(18, round($cnt / $maxWk * 100)) : 8; ?>
                    <div class="rc-bar-col">
                        <span class="small text-secondary"><?php echo (int) $cnt; ?>d</span>
                        <div class="rc-bar <?php echo $wk === $busiest_week && $cnt > 0 ? 'is-peak' : ''; ?>" style="height:<?php echo $pct; ?>%;"></div>
                        <span class="small text-secondary">W<?php echo (int) $wk; ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <div class="text-end mt-4"><button type="button" class="rc-next-btn rc-go-next">Next: Your team &amp; top peers ↓</button></div>
    </section>

    <!-- Slide 6: Work BFFs / Team -->
    <section class="rc-slide" data-idx="5">
        <div class="row g-4 align-items-center">
            <div class="col-md-6">
                <div class="small text-uppercase text-secondary fw-semibold mb-1">Your people</div>
                <h2 class="display-5 fw-bold">Work <span class="text-secondary">Team!</span></h2>
                <p class="text-secondary">Take a moment to appreciate the teammates who collaborated with you this month — teamwork makes the dream work!</p>
                <div class="d-flex gap-2 mt-3">
                    <button type="button" class="btn btn-light fw-bold rounded-pill px-4" onclick="window.rcGo(0)">Replay Recap</button>
                    <a href="index.php?route=attendance/index" class="btn btn-outline-light rounded-pill px-4">Done</a>
                </div>
            </div>
            <div class="col-md-6 d-flex flex-column gap-2">
                <?php foreach ($bffs as $b): $bPhoto = !empty($b->photo) ? 'index.php?route=file/show&key=' . urlencode((string) $b->photo) : ''; ?>
                <div class="d-flex align-items-center gap-3 p-3 rounded-4" style="background:rgba(255,255,255,0.06);border:1px solid rgba(255,255,255,0.1);">
                    <div class="rounded-circle d-flex align-items-center justify-content-center fw-bold" style="width:46px;height:46px;background:#2563eb;overflow:hidden;flex-shrink:0;">
                        <?php if ($bPhoto): ?><img src="<?php echo $h($bPhoto); ?>" alt="" style="width:100%;height:100%;object-fit:cover;" onerror="this.remove()"><?php else: echo $h($initials((string) $b->name)); endif; ?>
                    </div>
                    <div>
                        <div class="fw-bold"><?php echo $h($b->name); ?></div>
                        <div class="small text-secondary"><?php echo $h($b->job_title ?? 'Team Member'); ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
</div>

<script>
(function () {
    const slides = [...document.querySelectorAll('.rc-slide')], dots = [...document.querySelectorAll('.rc-dot')];
    let cur = 0;
    window.rcGo = function (i) {
        cur = (i + slides.length) % slides.length;
        slides.forEach((s, idx) => s.classList.toggle('active', idx === cur));
        dots.forEach((d, idx) => d.classList.toggle('active', idx === cur));
    };
    dots.forEach((d) => d.addEventListener('click', () => window.rcGo(Number(d.dataset.slide))));
    document.querySelectorAll('.rc-go-next').forEach((b) => b.addEventListener('click', () => window.rcGo(cur + 1)));
    document.getElementById('rc-next-btn').addEventListener('click', () => window.rcGo(cur + 1));
    document.getElementById('rc-prev-btn').addEventListener('click', () => window.rcGo(cur - 1));
    document.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowRight') { window.rcGo(cur + 1); }
        if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') { window.rcGo(cur - 1); }
    });
})();
</script>
