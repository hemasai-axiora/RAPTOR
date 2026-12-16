<?php
$logoUrl = (defined('URLROOT') && URLROOT !== '') ? rtrim(URLROOT, '/') . '/logo.png' : 'logo.png';
$logoUrlEsc = htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Raptor — Transform Business Data Into Intelligent Decisions</title>
<meta name="description" content="Raptor unifies Sales, Billing, Operations, and Executive Analytics into one intelligent enterprise platform.">
<link rel="icon" type="image/png" href="<?php echo $logoUrlEsc; ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<script src="https://cdn.tailwindcss.com" defer></script>
<script src="https://unpkg.com/lucide@latest/dist/umd/lucide.js" defer></script>
<style>
  :root{
    --bg: #F6F9FD;
    --bg-soft: #EEF3FA;
    --surface: rgba(255,255,255,0.72);
    --surface-solid: #FFFFFF;
    --border: rgba(16,23,40,0.09);
    --border-strong: rgba(16,23,40,0.16);
    --ink-1: #0F1728;
    --ink-2: #47526B;
    --ink-3: #8996B0;
    --blue: #2F6FED;
    --violet: #7C3AED;
    --cyan: #0891B2;
  }
  *{ box-sizing:border-box; }
  html,body{ height:100%; }
  body{
    background: var(--bg);
    color: var(--ink-1);
    font-family:'Inter', sans-serif;
    position:relative;
    overflow:hidden; /* no whole-page scroll: nav drives which panel shows */
    display:flex; flex-direction:column;
  }
  h1,h2,h3,h4,.display{ font-family:'Plus Jakarta Sans', sans-serif; }
  .mono{ font-family:'JetBrains Mono', monospace; }
  ::selection{ background: rgba(124,58,237,0.18); color:var(--ink-1); }
  ::-webkit-scrollbar{ width:8px; height:8px; }
  ::-webkit-scrollbar-track{ background:transparent; }
  ::-webkit-scrollbar-thumb{ background:linear-gradient(var(--blue),var(--violet)); border-radius:10px; }
  @media (prefers-reduced-motion: reduce){
    *{ animation-duration:0.01ms !important; animation-iteration-count:1 !important; transition-duration:0.01ms !important; }
  }

  /* ---------- Ambient background ---------- */
  .bg-grid{
    position:fixed; inset:0; z-index:0; pointer-events:none;
    background-image:
      linear-gradient(rgba(16,23,40,0.035) 1px, transparent 1px),
      linear-gradient(90deg, rgba(16,23,40,0.035) 1px, transparent 1px);
    background-size:52px 52px;
    mask-image: radial-gradient(ellipse 90% 70% at 50% 0%, black 20%, transparent 78%);
  }
  .blob{ position:fixed; border-radius:50%; filter:blur(100px); pointer-events:none; z-index:0; opacity:0.45; will-change:transform; }
  .blob-1{ width:560px; height:560px; background:radial-gradient(circle, #9DBBFB, transparent 70%); top:-200px; left:-140px; animation:float1 24s ease-in-out infinite; }
  .blob-2{ width:520px; height:520px; background:radial-gradient(circle, #C9B4F9, transparent 70%); top:120px; right:-180px; animation:float2 27s ease-in-out infinite; }
  .blob-3{ width:460px; height:460px; background:radial-gradient(circle, #9EDCE8, transparent 70%); bottom:-160px; left:30%; opacity:0.35; animation:float3 30s ease-in-out infinite; }
  @keyframes float1{ 0%,100%{ transform:translate(0,0) scale(1);} 50%{ transform:translate(50px,60px) scale(1.06);} }
  @keyframes float2{ 0%,100%{ transform:translate(0,0) scale(1);} 50%{ transform:translate(-60px,50px) scale(0.96);} }
  @keyframes float3{ 0%,100%{ transform:translate(0,0) scale(1);} 50%{ transform:translate(30px,-40px) scale(1.08);} }
  #particles{ position:fixed; inset:0; z-index:0; pointer-events:none; opacity:0.5; }
  .cursor-glow{
    position:fixed; width:460px; height:460px; border-radius:50%; pointer-events:none; z-index:1;
    background:radial-gradient(circle, rgba(124,58,237,0.10), rgba(47,111,237,0.05) 45%, transparent 70%);
    transform:translate(-50%,-50%); will-change:transform;
  }

  header, main, footer{ position:relative; z-index:2; }

  /* ---------- Glass ---------- */
  .glass{ background:var(--surface); border:1px solid var(--border); backdrop-filter:blur(16px); -webkit-backdrop-filter:blur(16px); }
  .glass-card{
    background:linear-gradient(180deg, rgba(255,255,255,0.9), rgba(255,255,255,0.62));
    border:1px solid var(--border);
    backdrop-filter:blur(14px); -webkit-backdrop-filter:blur(14px);
    box-shadow:0 1px 2px rgba(16,23,40,0.04);
    transition:transform 0.35s cubic-bezier(.2,.8,.2,1), border-color 0.35s ease, box-shadow 0.35s ease;
  }
  .glass-card:hover{
    transform:translateY(-4px);
    border-color:rgba(124,58,237,0.35);
    box-shadow:0 20px 40px -18px rgba(47,111,237,0.28), 0 0 0 1px rgba(124,58,237,0.12);
  }
  .grad-border{ position:relative; }
  .grad-border::before{
    content:''; position:absolute; inset:0; border-radius:inherit; padding:1px;
    background:linear-gradient(135deg, rgba(47,111,237,0.55), rgba(124,58,237,0.1) 40%, rgba(124,58,237,0.55));
    -webkit-mask:linear-gradient(#fff 0 0) content-box, linear-gradient(#fff 0 0);
    -webkit-mask-composite: xor; mask-composite: exclude;
    opacity:0; transition:opacity 0.35s ease; pointer-events:none;
  }
  .glass-card:hover .grad-border::before{ opacity:1; }

  /* ---------- Buttons ---------- */
  .btn-glow{
    position:relative; overflow:hidden;
    background:linear-gradient(135deg, var(--blue), var(--violet));
    box-shadow:0 8px 24px -8px rgba(47,111,237,0.5);
    transition:box-shadow 0.35s ease, transform 0.3s ease;
  }
  .btn-glow:hover{ box-shadow:0 12px 34px -6px rgba(124,58,237,0.55); transform:translateY(-2px); }
  .btn-ghost{ border:1px solid var(--border-strong); background:rgba(255,255,255,0.6); color:var(--ink-1); transition:all 0.3s ease; }
  .btn-ghost:hover{ border-color:rgba(47,111,237,0.4); background:#fff; }

  .text-grad{
    background:linear-gradient(135deg, var(--blue) 10%, var(--violet) 55%, var(--cyan) 100%);
    -webkit-background-clip:text; background-clip:text; color:transparent;
    background-size:200% auto; animation:shine 7s linear infinite;
  }
  @keyframes shine{ to{ background-position:200% center; } }

  /* ---------- Layout shell: header + panel area + footer bar, no page scroll ---------- */
  .hidden{ display:none; }
  #navbar{ flex:0 0 auto; }
  #panelArea{ flex:1 1 auto; position:relative; min-height:0; }
  .panel{
    position:absolute; inset:0;
    display:none;
    opacity:0; transform:translateY(10px);
    overflow-y:auto; overflow-x:hidden;
    padding:1.75rem 1.5rem 1.25rem;
  }
  .panel.active{ display:block; opacity:1; transform:translateY(0); animation:panelIn 0.4s cubic-bezier(.2,.8,.2,1) both; }
  @keyframes panelIn{ from{ opacity:0; transform:translateY(14px);} to{ opacity:1; transform:translateY(0);} }
  #footerBar{ flex:0 0 auto; }

  .nav-link{ position:relative; color:var(--ink-2); transition:color 0.3s ease; cursor:pointer; }
  .nav-link::after{
    content:''; position:absolute; left:0; bottom:-4px; width:0; height:2px; border-radius:2px;
    background:linear-gradient(90deg,var(--blue),var(--violet)); transition:width 0.3s ease;
  }
  .nav-link:hover{ color:var(--ink-1); }
  .nav-link.active{ color:var(--ink-1); }
  .nav-link.active::after{ width:100%; }

  .float-dash{ animation:floatY 6s ease-in-out infinite; }
  @keyframes floatY{ 0%,100%{ transform:translateY(0) rotate(0.2deg);} 50%{ transform:translateY(-12px) rotate(-0.2deg);} }
  .float-chip{ animation:floatY2 5s ease-in-out infinite; }
  @keyframes floatY2{ 0%,100%{ transform:translateY(0);} 50%{ transform:translateY(-8px);} }
  .pulse-dot{ animation:pulseDot 2s ease-in-out infinite; }
  @keyframes pulseDot{ 0%,100%{ opacity:1; transform:scale(1);} 50%{ opacity:0.45; transform:scale(0.8);} }

  .bar{ transform-origin:bottom; transform:scaleY(0); transition:transform 0.9s cubic-bezier(.2,.8,.2,1); }
  .panel.active .bar{ transform:scaleY(1); }
  .line-path{ stroke-dasharray:600; stroke-dashoffset:600; transition:stroke-dashoffset 1.3s cubic-bezier(.2,.7,.2,1); }
  .panel.active .line-path{ stroke-dashoffset:0; }
  .ring-fill{ stroke-dasharray:283; stroke-dashoffset:283; transition:stroke-dashoffset 1.2s cubic-bezier(.2,.7,.2,1); }
  .panel.active .ring-fill{ stroke-dashoffset:var(--ring-offset,80); }

  .marquee-track{ display:flex; gap:3.5rem; animation:marquee 26s linear infinite; width:max-content; }
  @keyframes marquee{ from{ transform:translateX(0);} to{ transform:translateX(-50%);} }
  .fade-edge{ mask-image:linear-gradient(to right, transparent, black 6%, black 94%, transparent); }

  .pricing-pro{ background:linear-gradient(180deg, rgba(47,111,237,0.09), rgba(124,58,237,0.05)); border:1px solid rgba(124,58,237,0.32); }

  a:focus-visible, button:focus-visible{ outline:2px solid var(--cyan); outline-offset:3px; border-radius:6px; }
  .eyebrow{ letter-spacing:0.14em; }

  .logo-img{ width:38px; height:38px; border-radius:10px; object-fit:cover; box-shadow:0 4px 14px -4px rgba(47,111,237,0.5); }
</style>
</head>
<body class="antialiased">

<div class="bg-grid"></div>
<div class="blob blob-1"></div>
<div class="blob blob-2"></div>
<div class="blob blob-3"></div>
<canvas id="particles"></canvas>
<div class="cursor-glow" id="cursorGlow"></div>

<!-- ============ NAVBAR ============ -->
<header id="navbar" class="glass border-b" style="border-color:var(--border)">
  <nav class="max-w-7xl mx-auto px-6 lg:px-8 h-[76px] flex items-center justify-between">
    <a href="#" data-tab="home" class="tab-trigger flex items-center gap-2.5 group">
      <img src="<?php echo $logoUrlEsc; ?>" alt="Raptor logo" class="logo-img">
      <span class="text-lg font-bold tracking-tight">Raptor</span>
    </a>
    <div class="hidden lg:flex items-center gap-8 text-sm font-medium">
      <span class="nav-link tab-trigger active" data-tab="home">Home</span>
      <span class="nav-link tab-trigger" data-tab="features">Features</span>
      <span class="nav-link tab-trigger" data-tab="solutions">Solutions</span>
      <span class="nav-link tab-trigger" data-tab="analytics">Analytics</span>
      <span class="nav-link tab-trigger" data-tab="about">About</span>
      <span class="nav-link tab-trigger" data-tab="contact">Contact</span>
    </div>
    <div class="flex items-center gap-2 sm:gap-3">
      <a href="index.php?route=auth/login" class="px-3.5 py-1.5 sm:px-4 sm:py-2 text-xs sm:text-sm font-semibold text-white bg-gradient-to-r from-[var(--blue)] to-[var(--violet)] hover:opacity-95 transition-all rounded-xl shadow-md flex items-center gap-1.5 cursor-pointer">
        <i data-lucide="log-in" class="w-3.5 h-3.5 sm:w-4 sm:h-4"></i>
        <span>Log in</span>
      </a>
      <span class="hidden md:inline-flex tab-trigger btn-glow px-5 py-2.5 rounded-xl text-sm font-semibold text-white cursor-pointer" data-tab="contact">Get Started</span>
      <button id="menuBtn" class="lg:hidden w-9 h-9 sm:w-10 sm:h-10 rounded-lg glass flex items-center justify-center text-[var(--ink-1)] hover:bg-[var(--surface-hover)] transition-colors" aria-label="Toggle Navigation">
        <i data-lucide="menu" class="w-5 h-5"></i>
      </button>
    </div>
  </nav>
  <div id="mobileMenu" class="hidden lg:hidden glass mx-4 mb-3 rounded-2xl p-5 flex flex-col gap-3 text-sm font-medium border border-[var(--border)] shadow-xl">
    <span class="nav-link tab-trigger py-2 px-3 rounded-lg hover:bg-[var(--surface-hover)] flex items-center gap-2.5" data-tab="home">
      <i data-lucide="home" class="w-4 h-4 text-[var(--blue)]"></i> Home
    </span>
    <span class="nav-link tab-trigger py-2 px-3 rounded-lg hover:bg-[var(--surface-hover)] flex items-center gap-2.5" data-tab="features">
      <i data-lucide="layers" class="w-4 h-4 text-[var(--blue)]"></i> Features
    </span>
    <span class="nav-link tab-trigger py-2 px-3 rounded-lg hover:bg-[var(--surface-hover)] flex items-center gap-2.5" data-tab="solutions">
      <i data-lucide="briefcase" class="w-4 h-4 text-[var(--blue)]"></i> Solutions
    </span>
    <span class="nav-link tab-trigger py-2 px-3 rounded-lg hover:bg-[var(--surface-hover)] flex items-center gap-2.5" data-tab="analytics">
      <i data-lucide="bar-chart-3" class="w-4 h-4 text-[var(--blue)]"></i> Analytics
    </span>
    <span class="nav-link tab-trigger py-2 px-3 rounded-lg hover:bg-[var(--surface-hover)] flex items-center gap-2.5" data-tab="about">
      <i data-lucide="info" class="w-4 h-4 text-[var(--blue)]"></i> About
    </span>
    <span class="nav-link tab-trigger py-2 px-3 rounded-lg hover:bg-[var(--surface-hover)] flex items-center gap-2.5" data-tab="contact">
      <i data-lucide="mail" class="w-4 h-4 text-[var(--blue)]"></i> Contact
    </span>
    <div class="pt-3 border-t border-[var(--border)] flex flex-col gap-2.5">
      <a href="index.php?route=auth/login" class="w-full py-2.5 px-4 text-center text-sm font-semibold text-white bg-gradient-to-r from-[var(--blue)] to-[var(--violet)] rounded-xl shadow-md flex items-center justify-center gap-2 hover:opacity-95 transition-all">
        <i data-lucide="log-in" class="w-4 h-4"></i> Log in to Platform
      </a>
      <span class="tab-trigger btn-glow w-full py-2.5 px-4 text-center text-sm font-semibold text-white rounded-xl cursor-pointer" data-tab="contact">Get Started</span>
    </div>
  </div>
</header>

<!-- ============ PANEL AREA ============ -->
<main id="panelArea">

  <!-- ---------- HOME ---------- -->
  <section id="panel-home" class="panel active">
    <div class="max-w-7xl mx-auto w-full h-full grid lg:grid-cols-2 gap-10 items-center">
      <div>
        <div class="inline-flex items-center gap-2 px-4 py-1.5 rounded-full glass text-xs font-semibold eyebrow text-[var(--ink-2)] mb-6">
          <span class="w-1.5 h-1.5 rounded-full bg-[var(--cyan)] pulse-dot"></span>
          ENTERPRISE INTELLIGENCE PLATFORM
        </div>
        <h1 class="text-[2.1rem] leading-[1.12] sm:text-5xl font-extrabold tracking-tight mb-5">
          Transform Business Data Into <span class="text-grad">Intelligent Decisions</span>
        </h1>
        <p class="text-base sm:text-lg text-[var(--ink-2)] leading-relaxed max-w-xl mb-8">
          Unify Sales, Billing, Operations, and Executive Analytics into one powerful platform. Monitor KPIs, forecast growth, and make data-driven decisions in real time.
        </p>
        <div class="flex flex-wrap items-center gap-4 mb-10">
          <span class="tab-trigger btn-glow px-6 py-3.5 rounded-xl font-semibold text-white flex items-center gap-2 cursor-pointer" data-tab="analytics">
            Launch Dashboard <i data-lucide="arrow-right" class="w-4 h-4"></i>
          </span>
          <span class="tab-trigger btn-ghost px-6 py-3.5 rounded-xl font-semibold flex items-center gap-2 cursor-pointer" data-tab="analytics">
            <i data-lucide="play-circle" class="w-4 h-4"></i> Watch Demo
          </span>
        </div>
        <div class="flex flex-wrap sm:flex-nowrap items-center gap-4 sm:gap-8">
          <div>
            <div class="text-2xl font-bold mono text-grad" data-counter="5" data-suffix="M+">5M+</div>
            <div class="text-xs text-[var(--ink-3)] mt-1">Records Processed</div>
          </div>
          <div class="w-px h-10" style="background:var(--border-strong)"></div>
          <div>
            <div class="text-2xl font-bold mono text-grad" data-counter="99.9" data-suffix="%" data-decimal="1">99.9%</div>
            <div class="text-xs text-[var(--ink-3)] mt-1">Platform Availability</div>
          </div>
          <div class="w-px h-10" style="background:var(--border-strong)"></div>
          <div>
            <div class="text-2xl font-bold mono text-grad" data-counter="250" data-suffix="+">250+</div>
            <div class="text-xs text-[var(--ink-3)] mt-1">Dashboards Live</div>
          </div>
        </div>
      </div>

      <!-- Dashboard Mockup -->
      <div class="relative hidden md:block">
        <div class="float-dash relative rounded-3xl glass shadow-[0_30px_90px_-30px_rgba(47,111,237,0.35)] p-5">
          <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-2">
              <span class="w-2.5 h-2.5 rounded-full bg-red-400/70"></span>
              <span class="w-2.5 h-2.5 rounded-full bg-yellow-400/70"></span>
              <span class="w-2.5 h-2.5 rounded-full bg-green-400/70"></span>
            </div>
            <div class="text-xs mono text-[var(--ink-3)] flex items-center gap-1.5"><i data-lucide="shield-check" class="w-3.5 h-3.5"></i> Live · Secure</div>
          </div>
          <div class="grid grid-cols-2 gap-3 mb-3">
            <div class="glass-card rounded-2xl p-4">
              <div class="flex items-center justify-between mb-2"><span class="text-xs text-[var(--ink-3)]">Revenue</span><i data-lucide="trending-up" class="w-3.5 h-3.5 text-[var(--cyan)]"></i></div>
              <div class="text-xl font-bold mono">₹38.6Cr</div>
              <div class="text-xs text-emerald-600 mt-1">+18.4%</div>
            </div>
            <div class="glass-card rounded-2xl p-4">
              <div class="flex items-center justify-between mb-2"><span class="text-xs text-[var(--ink-3)]">Active Users</span><i data-lucide="users" class="w-3.5 h-3.5 text-[var(--violet)]"></i></div>
              <div class="text-xl font-bold mono">38,204</div>
              <div class="text-xs text-emerald-600 mt-1">+6.1%</div>
            </div>
          </div>
          <div class="glass-card rounded-2xl p-4">
            <div class="flex items-center justify-between mb-3"><span class="text-xs text-[var(--ink-3)]">Revenue Trend</span><span class="text-xs mono text-[var(--cyan)]">12mo</span></div>
            <svg viewBox="0 0 300 70" class="w-full h-14">
              <defs>
                <linearGradient id="lineGrad" x1="0" x2="1"><stop offset="0%" stop-color="#2F6FED"/><stop offset="100%" stop-color="#7C3AED"/></linearGradient>
                <linearGradient id="fillGrad" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#7C3AED" stop-opacity="0.22"/><stop offset="100%" stop-color="#7C3AED" stop-opacity="0"/></linearGradient>
              </defs>
              <path d="M0,55 L30,48 L60,50 L90,35 L120,38 L150,22 L180,27 L210,13 L240,18 L270,7 L300,11 L300,70 L0,70 Z" fill="url(#fillGrad)"/>
              <path class="line-path" d="M0,55 L30,48 L60,50 L90,35 L120,38 L150,22 L180,27 L210,13 L240,18 L270,7 L300,11" fill="none" stroke="url(#lineGrad)" stroke-width="2.5" stroke-linecap="round"/>
            </svg>
          </div>
          <div class="float-chip absolute -right-5 top-8 glass-card rounded-2xl px-4 py-3 shadow-xl hidden xl:block">
            <div class="flex items-center gap-2 text-xs"><i data-lucide="bell-ring" class="w-3.5 h-3.5 text-[var(--violet)]"></i><span class="font-medium">Forecast updated</span></div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- ---------- FEATURES ---------- -->
  <section id="panel-features" class="panel">
    <div class="max-w-7xl mx-auto w-full">
      <div class="max-w-2xl mb-8">
        <p class="eyebrow text-xs font-semibold text-[var(--violet)] mb-3">KEY FEATURES</p>
        <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight mb-3">Built for how analytics teams actually work</h2>
        <p class="text-[var(--ink-2)]">Everything a revenue and operations team needs, in one connected workspace.</p>
      </div>
      <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="glass-card rounded-2xl p-5"><i data-lucide="activity" class="w-5 h-5 text-[var(--cyan)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Real-Time Dashboards</h4><p class="text-xs text-[var(--ink-3)]">Data refreshes live, no manual pulls.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="file-bar-chart" class="w-5 h-5 text-[var(--blue)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Interactive Reports</h4><p class="text-xs text-[var(--ink-3)]">Drill into any metric on the page.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="brain-circuit" class="w-5 h-5 text-[var(--violet)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">AI-Powered Insights</h4><p class="text-xs text-[var(--ink-3)]">Surfaces anomalies before you look.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="gauge" class="w-5 h-5 text-[var(--cyan)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">KPI Monitoring</h4><p class="text-xs text-[var(--ink-3)]">Track targets against live performance.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="trending-up" class="w-5 h-5 text-[var(--blue)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Predictive Forecasting</h4><p class="text-xs text-[var(--ink-3)]">Project outcomes with statistical models.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="pie-chart" class="w-5 h-5 text-[var(--violet)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Data Visualization</h4><p class="text-xs text-[var(--ink-3)]">Charts that make patterns obvious.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="send" class="w-5 h-5 text-[var(--cyan)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Automated Reporting</h4><p class="text-xs text-[var(--ink-3)]">Scheduled reports, delivered on time.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="lock" class="w-5 h-5 text-[var(--blue)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Secure Role-Based Access</h4><p class="text-xs text-[var(--ink-3)]">Fine-grained permissions by team.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="bell" class="w-5 h-5 text-[var(--violet)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Smart Alerts</h4><p class="text-xs text-[var(--ink-3)]">Get notified the moment metrics shift.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="building-2" class="w-5 h-5 text-[var(--cyan)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Multi-Tenant Architecture</h4><p class="text-xs text-[var(--ink-3)]">Isolated, scalable per business unit.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="workflow" class="w-5 h-5 text-[var(--blue)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Workflow Automation</h4><p class="text-xs text-[var(--ink-3)]">Trigger actions from live data events.</p></div>
        <div class="glass-card rounded-2xl p-5"><i data-lucide="cloud" class="w-5 h-5 text-[var(--violet)] mb-3"></i><h4 class="font-semibold mb-1 text-sm">Cloud Ready</h4><p class="text-xs text-[var(--ink-3)]">Deploys anywhere, scales on demand.</p></div>
      </div>
    </div>
  </section>

  <!-- ---------- SOLUTIONS ---------- -->
  <section id="panel-solutions" class="panel">
    <div class="max-w-7xl mx-auto w-full">
      <div class="max-w-2xl mb-8">
        <p class="eyebrow text-xs font-semibold text-[var(--blue)] mb-3">PLATFORM MODULES</p>
        <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight mb-3">One platform, every function of the revenue engine</h2>
        <p class="text-[var(--ink-2)]">Six connected modules share a single source of truth.</p>
      </div>
      <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-5 mb-8">
        <div class="glass-card grad-border rounded-3xl p-6">
          <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[var(--blue)] to-[var(--cyan)] flex items-center justify-center mb-4"><i data-lucide="line-chart" class="w-5 h-5 text-white"></i></div>
          <h3 class="text-base font-bold mb-1.5">Sales Performance Analytics</h3>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed">Track quota attainment, rep performance, and pipeline velocity live.</p>
        </div>
        <div class="glass-card grad-border rounded-3xl p-6">
          <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[var(--violet)] to-[var(--blue)] flex items-center justify-center mb-4"><i data-lucide="users-round" class="w-5 h-5 text-white"></i></div>
          <h3 class="text-base font-bold mb-1.5">Customer Analytics</h3>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed">Surface customer health and churn risk before they become problems.</p>
        </div>
        <div class="glass-card grad-border rounded-3xl p-6">
          <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[var(--cyan)] to-[var(--violet)] flex items-center justify-center mb-4"><i data-lucide="receipt" class="w-5 h-5 text-white"></i></div>
          <h3 class="text-base font-bold mb-1.5">Billing &amp; Invoice Analytics</h3>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed">Reconcile revenue and catch billing anomalies automatically.</p>
        </div>
        <div class="glass-card grad-border rounded-3xl p-6">
          <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[var(--blue)] to-[var(--violet)] flex items-center justify-center mb-4"><i data-lucide="layout-dashboard" class="w-5 h-5 text-white"></i></div>
          <h3 class="text-base font-bold mb-1.5">Executive Dashboard</h3>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed">A boardroom-ready view of company-wide KPIs.</p>
        </div>
        <div class="glass-card grad-border rounded-3xl p-6">
          <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[var(--violet)] to-[var(--cyan)] flex items-center justify-center mb-4"><i data-lucide="wand-sparkles" class="w-5 h-5 text-white"></i></div>
          <h3 class="text-base font-bold mb-1.5">Forecast &amp; Predictive Analytics</h3>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed">Model future revenue and demand with confidence intervals.</p>
        </div>
        <div class="glass-card grad-border rounded-3xl p-6">
          <div class="w-11 h-11 rounded-2xl bg-gradient-to-br from-[var(--cyan)] to-[var(--blue)] flex items-center justify-center mb-4"><i data-lucide="shield-check" class="w-5 h-5 text-white"></i></div>
          <h3 class="text-base font-bold mb-1.5">Role-Based Secure Access</h3>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed">Give every team exactly the data they need.</p>
        </div>
      </div>

      <div class="max-w-2xl mb-6">
        <p class="eyebrow text-xs font-semibold text-[var(--cyan)] mb-3">PRICING</p>
        <h2 class="text-2xl font-extrabold tracking-tight">Plans that scale with your data</h2>
      </div>
      <div class="grid lg:grid-cols-3 gap-5 max-w-4xl">
        <div class="glass-card rounded-2xl p-6">
          <h3 class="font-bold mb-1">Starter</h3>
          <p class="text-xs text-[var(--ink-3)] mb-4">For small teams getting started</p>
          <div class="text-2xl font-extrabold mono mb-4">₹9,999<span class="text-sm font-medium text-[var(--ink-3)]">/mo</span></div>
          <span class="tab-trigger btn-ghost block text-center py-2.5 rounded-xl text-sm font-semibold cursor-pointer" data-tab="contact">Start Free Trial</span>
        </div>
        <div class="pricing-pro rounded-2xl p-6 relative">
          <span class="absolute -top-3 left-1/2 -translate-x-1/2 px-3 py-1 rounded-full text-[10px] font-bold bg-gradient-to-r from-[var(--blue)] to-[var(--violet)] text-white">MOST POPULAR</span>
          <h3 class="font-bold mb-1">Professional</h3>
          <p class="text-xs text-[var(--ink-3)] mb-4">For growing revenue teams</p>
          <div class="text-2xl font-extrabold mono mb-4">₹24,999<span class="text-sm font-medium text-[var(--ink-3)]">/mo</span></div>
          <span class="tab-trigger btn-glow block text-center py-2.5 rounded-xl text-sm font-semibold text-white cursor-pointer" data-tab="contact">Start Free Trial</span>
        </div>
        <div class="glass-card rounded-2xl p-6">
          <h3 class="font-bold mb-1">Enterprise</h3>
          <p class="text-xs text-[var(--ink-3)] mb-4">For complex, multi-unit orgs</p>
          <div class="text-2xl font-extrabold mono mb-4">Custom</div>
          <span class="tab-trigger btn-ghost block text-center py-2.5 rounded-xl text-sm font-semibold cursor-pointer" data-tab="contact">Talk to Sales</span>
        </div>
      </div>
    </div>
  </section>

  <!-- ---------- ANALYTICS ---------- -->
  <section id="panel-analytics" class="panel">
    <div class="max-w-7xl mx-auto w-full">
      <div class="max-w-2xl mb-6">
        <p class="eyebrow text-xs font-semibold text-[var(--blue)] mb-3">SEE IT IN ACTION</p>
        <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight mb-3">Every metric, one command center</h2>
      </div>

      <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 mb-6">
        <div class="glass-card rounded-2xl p-3.5 text-center"><div class="text-lg font-extrabold mono text-grad" data-counter="250" data-suffix="+">250+</div><p class="text-[10px] text-[var(--ink-3)] mt-1">Dashboards</p></div>
        <div class="glass-card rounded-2xl p-3.5 text-center"><div class="text-lg font-extrabold mono text-grad" data-counter="20" data-suffix="+">20+</div><p class="text-[10px] text-[var(--ink-3)] mt-1">Modules</p></div>
        <div class="glass-card rounded-2xl p-3.5 text-center"><div class="text-lg font-extrabold mono text-grad" data-counter="5" data-suffix="M+">5M+</div><p class="text-[10px] text-[var(--ink-3)] mt-1">Records</p></div>
        <div class="glass-card rounded-2xl p-3.5 text-center"><div class="text-lg font-extrabold mono text-grad" data-counter="99.9" data-decimal="1" data-suffix="%">99.9%</div><p class="text-[10px] text-[var(--ink-3)] mt-1">Uptime</p></div>
        <div class="glass-card rounded-2xl p-3.5 text-center col-span-2 sm:col-span-1"><div class="text-lg font-extrabold mono text-grad" data-counter="95" data-suffix="%">95%</div><p class="text-[10px] text-[var(--ink-3)] mt-1">Satisfaction</p></div>
      </div>

      <div class="grid lg:grid-cols-12 gap-4">
        <div class="lg:col-span-7 glass-card rounded-2xl p-5">
          <div class="flex items-center justify-between mb-3"><span class="text-sm font-semibold">Revenue by Region</span><i data-lucide="bar-chart-3" class="w-4 h-4 text-[var(--ink-3)]"></i></div>
          <div class="flex items-end gap-3 h-28">
            <div class="bar flex-1 rounded-t-lg bg-gradient-to-t from-[var(--blue)]/25 to-[var(--blue)] relative" style="height:60%"><span class="absolute -top-4 left-1/2 -translate-x-1/2 text-[10px] font-semibold mono text-[var(--ink-2)]">₹42L</span></div>
            <div class="bar flex-1 rounded-t-lg bg-gradient-to-t from-[var(--blue)]/25 to-[var(--blue)] relative" style="height:85%"><span class="absolute -top-4 left-1/2 -translate-x-1/2 text-[10px] font-semibold mono text-[var(--ink-2)]">₹61L</span></div>
            <div class="bar flex-1 rounded-t-lg bg-gradient-to-t from-[var(--violet)]/25 to-[var(--violet)] relative" style="height:45%"><span class="absolute -top-4 left-1/2 -translate-x-1/2 text-[10px] font-semibold mono text-[var(--ink-2)]">₹31L</span></div>
            <div class="bar flex-1 rounded-t-lg bg-gradient-to-t from-[var(--violet)]/25 to-[var(--violet)] relative" style="height:70%"><span class="absolute -top-4 left-1/2 -translate-x-1/2 text-[10px] font-semibold mono text-[var(--ink-2)]">₹49L</span></div>
            <div class="bar flex-1 rounded-t-lg bg-gradient-to-t from-[var(--cyan)]/25 to-[var(--cyan)] relative" style="height:95%"><span class="absolute -top-4 left-1/2 -translate-x-1/2 text-[10px] font-semibold mono text-[var(--ink-2)]">₹68L</span></div>
            <div class="bar flex-1 rounded-t-lg bg-gradient-to-t from-[var(--cyan)]/25 to-[var(--cyan)] relative" style="height:55%"><span class="absolute -top-4 left-1/2 -translate-x-1/2 text-[10px] font-semibold mono text-[var(--ink-2)]">₹38L</span></div>
          </div>
          <div class="flex justify-between text-[10px] text-[var(--ink-3)] mt-2 mono">
            <span>Hyderabad</span><span>Vizag</span><span>Vijayawada</span><span>Guntur</span><span>Warangal</span><span>Other</span>
          </div>
        </div>
        <div class="lg:col-span-5 glass-card rounded-2xl p-5">
          <div class="flex items-center justify-between mb-3"><span class="text-sm font-semibold">Sales Funnel</span><i data-lucide="filter" class="w-4 h-4 text-[var(--ink-3)]"></i></div>
          <div class="space-y-2.5">
            <div class="flex items-center gap-3"><span class="text-[10px] w-14 text-[var(--ink-3)] mono">Leads</span><div class="flex-1 h-3 rounded-full relative" style="background:var(--bg-soft)"><div class="bar h-3 rounded-full bg-gradient-to-r from-[var(--blue)] to-[var(--cyan)]" style="width:100%"></div></div><span class="text-[10px] w-14 text-right font-semibold mono text-[var(--ink-2)]">3,240</span></div>
            <div class="flex items-center gap-3"><span class="text-[10px] w-14 text-[var(--ink-3)] mono">Qualified</span><div class="flex-1 h-3 rounded-full relative" style="background:var(--bg-soft)"><div class="bar h-3 rounded-full bg-gradient-to-r from-[var(--blue)] to-[var(--cyan)]" style="width:72%"></div></div><span class="text-[10px] w-14 text-right font-semibold mono text-[var(--ink-2)]">2,333</span></div>
            <div class="flex items-center gap-3"><span class="text-[10px] w-14 text-[var(--ink-3)] mono">Proposal</span><div class="flex-1 h-3 rounded-full relative" style="background:var(--bg-soft)"><div class="bar h-3 rounded-full bg-gradient-to-r from-[var(--violet)] to-[var(--blue)]" style="width:48%"></div></div><span class="text-[10px] w-14 text-right font-semibold mono text-[var(--ink-2)]">1,555</span></div>
            <div class="flex items-center gap-3"><span class="text-[10px] w-14 text-[var(--ink-3)] mono">Closed</span><div class="flex-1 h-3 rounded-full relative" style="background:var(--bg-soft)"><div class="bar h-3 rounded-full bg-gradient-to-r from-[var(--violet)] to-[var(--cyan)]" style="width:24%"></div></div><span class="text-[10px] w-14 text-right font-semibold mono text-[var(--ink-2)]">778</span></div>
          </div>
        </div>
        <div class="lg:col-span-5 glass-card rounded-2xl p-5">
          <span class="text-sm font-semibold block mb-3">Engagement Heatmap</span>
          <div class="grid grid-cols-7 gap-1.5" id="heatmap"></div>
        </div>
        <div class="lg:col-span-7 glass-card rounded-2xl p-5 flex flex-col">
          <span class="text-sm font-semibold block mb-2">Process Flow</span>
          <div class="flex-1 flex items-center justify-between gap-1 text-center">
            <div class="flex-1"><div class="w-9 h-9 rounded-xl glass-card flex items-center justify-center mx-auto mb-1"><i data-lucide="database" class="w-4 h-4 text-[var(--cyan)]"></i></div><p class="text-[9px] text-[var(--ink-3)]">Sources</p><p class="text-[10px] font-bold mono text-grad">18</p></div>
            <i data-lucide="chevron-right" class="w-3 h-3 text-[var(--ink-3)]"></i>
            <div class="flex-1"><div class="w-9 h-9 rounded-xl glass-card flex items-center justify-center mx-auto mb-1"><i data-lucide="git-merge" class="w-4 h-4 text-[var(--blue)]"></i></div><p class="text-[9px] text-[var(--ink-3)]">Integration</p><p class="text-[10px] font-bold mono text-grad">5.2M</p></div>
            <i data-lucide="chevron-right" class="w-3 h-3 text-[var(--ink-3)]"></i>
            <div class="flex-1"><div class="w-9 h-9 rounded-xl glass-card flex items-center justify-center mx-auto mb-1"><i data-lucide="cpu" class="w-4 h-4 text-[var(--violet)]"></i></div><p class="text-[9px] text-[var(--ink-3)]">Engine</p><p class="text-[10px] font-bold mono text-grad">120ms</p></div>
            <i data-lucide="chevron-right" class="w-3 h-3 text-[var(--ink-3)]"></i>
            <div class="flex-1"><div class="w-9 h-9 rounded-xl glass-card flex items-center justify-center mx-auto mb-1"><i data-lucide="layout-panel-top" class="w-4 h-4 text-[var(--cyan)]"></i></div><p class="text-[9px] text-[var(--ink-3)]">Dashboards</p><p class="text-[10px] font-bold mono text-grad">250+</p></div>
            <i data-lucide="chevron-right" class="w-3 h-3 text-[var(--ink-3)]"></i>
            <div class="flex-1"><div class="w-9 h-9 rounded-xl glass-card flex items-center justify-center mx-auto mb-1"><i data-lucide="target" class="w-4 h-4 text-[var(--blue)]"></i></div><p class="text-[9px] text-[var(--ink-3)]">Decisions</p><p class="text-[10px] font-bold mono text-grad">1.4K/day</p></div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- ---------- ABOUT ---------- -->
  <section id="panel-about" class="panel">
    <div class="max-w-7xl mx-auto w-full">
      <div class="max-w-2xl mb-8">
        <p class="eyebrow text-xs font-semibold text-[var(--violet)] mb-3">ABOUT RAPTOR</p>
        <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight mb-3">Built in the Telugu states, trusted by teams nationwide</h2>
        <p class="text-[var(--ink-2)] leading-relaxed">Raptor started in Hyderabad to help pharma manufacturers, real estate developers, and IT services firms across Andhra Pradesh and Telangana replace scattered spreadsheets with one live source of truth for revenue, operations, and customer data.</p>
      </div>

      <p class="eyebrow text-xs font-semibold text-[var(--ink-3)] mb-4">TRUSTED BY PHARMA, REAL ESTATE &amp; IT LEADERS ACROSS ANDHRA PRADESH &amp; TELANGANA</p>
      <div class="overflow-hidden fade-edge mb-10">
        <div class="marquee-track">
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>Sai Life Sciences</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>ASBL</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>ValueLabs</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>Virchow Biotech</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>Lansum Properties</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>Cyient</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>SMS Pharmaceuticals</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>Aliens Group</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>Cigniti Technologies</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>Aizant Drug Research</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>Janapriya Engineers</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>Innominds</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>Granules India</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>Hallmark Builders</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>TechVedika</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>Lee Pharma</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>Makuta Developers</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>Pragma Edge</span>
          <!-- duplicate set for seamless loop -->
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>Sai Life Sciences</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>ASBL</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>ValueLabs</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="flask-conical" class="w-4 h-4"></i>Virchow Biotech</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="building-2" class="w-4 h-4"></i>Lansum Properties</span>
          <span class="text-lg font-bold text-[var(--ink-3)] tracking-tight flex items-center gap-2"><i data-lucide="laptop-2" class="w-4 h-4"></i>Cyient</span>
        </div>
      </div>

      <div class="grid md:grid-cols-3 gap-5">
        <div class="glass-card rounded-2xl p-6">
          <div class="flex gap-1 mb-4">
            <i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i>
          </div>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed mb-5">"Raptor replaced four separate spreadsheets across our formulation plants. Our leadership team finally looks at one number and trusts it."</p>
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-full bg-gradient-to-br from-[var(--blue)] to-[var(--violet)] flex items-center justify-center font-bold text-xs text-white">RM</div>
            <div><div class="font-semibold text-sm">Ravi Mohan</div><div class="text-xs text-[var(--ink-3)]">VP Operations, Sai Life Sciences</div></div>
          </div>
        </div>
        <div class="glass-card rounded-2xl p-6">
          <div class="flex gap-1 mb-4">
            <i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i>
          </div>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed mb-5">"Tracking bookings and collections across our Hyderabad and Amaravati projects used to take days. Now it's live on one dashboard."</p>
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-full bg-gradient-to-br from-[var(--violet)] to-[var(--cyan)] flex items-center justify-center font-bold text-xs text-white">SK</div>
            <div><div class="font-semibold text-sm">Sunitha Kondapalli</div><div class="text-xs text-[var(--ink-3)]">Head of Sales, Lansum Properties</div></div>
          </div>
        </div>
        <div class="glass-card rounded-2xl p-6">
          <div class="flex gap-1 mb-4">
            <i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i><i data-lucide="star" class="w-3.5 h-3.5 fill-[var(--cyan)] text-[var(--cyan)]"></i>
          </div>
          <p class="text-sm text-[var(--ink-2)] leading-relaxed mb-5">"Rolling Raptor out across our Hyderabad and Vizag delivery centers took days, not months, thanks to the multi-tenant setup."</p>
          <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-full bg-gradient-to-br from-[var(--blue)] to-[var(--cyan)] flex items-center justify-center font-bold text-xs text-white">AN</div>
            <div><div class="font-semibold text-sm">Anil Nair</div><div class="text-xs text-[var(--ink-3)]">CIO, Cyient</div></div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- ---------- CONTACT ---------- -->
  <section id="panel-contact" class="panel">
    <div class="max-w-6xl mx-auto w-full">
      <div class="max-w-2xl mb-8">
        <p class="eyebrow text-xs font-semibold text-[var(--cyan)] mb-3">CONTACT</p>
        <h2 class="text-3xl sm:text-4xl font-extrabold tracking-tight mb-3">Ready to unlock smarter business decisions?</h2>
        <p class="text-[var(--ink-2)]">Experience enterprise analytics that transform data into action.</p>
      </div>
      <div class="grid lg:grid-cols-5 gap-8">
        <div class="lg:col-span-3 glass-card rounded-3xl p-7">
          <div class="grid sm:grid-cols-2 gap-4 mb-4">
            <div>
              <label class="text-xs text-[var(--ink-3)] mb-1.5 block">Full name</label>
              <input type="text" placeholder="Your name" class="w-full rounded-xl px-4 py-2.5 text-sm outline-none" style="background:var(--bg-soft); border:1px solid var(--border)">
            </div>
            <div>
              <label class="text-xs text-[var(--ink-3)] mb-1.5 block">Work email</label>
              <input type="email" placeholder="you@company.com" class="w-full rounded-xl px-4 py-2.5 text-sm outline-none" style="background:var(--bg-soft); border:1px solid var(--border)">
            </div>
          </div>
          <div class="mb-4">
            <label class="text-xs text-[var(--ink-3)] mb-1.5 block">Company</label>
            <input type="text" placeholder="Company name" class="w-full rounded-xl px-4 py-2.5 text-sm outline-none" style="background:var(--bg-soft); border:1px solid var(--border)">
          </div>
          <div class="mb-5">
            <label class="text-xs text-[var(--ink-3)] mb-1.5 block">Message</label>
            <textarea rows="3" placeholder="Tell us what you're looking to solve" class="w-full rounded-xl px-4 py-2.5 text-sm outline-none resize-none" style="background:var(--bg-soft); border:1px solid var(--border)"></textarea>
          </div>
          <button type="button" class="btn-glow px-6 py-3 rounded-xl font-semibold text-white flex items-center gap-2">Schedule Demo <i data-lucide="arrow-right" class="w-4 h-4"></i></button>
        </div>
        <div class="lg:col-span-2 flex flex-col gap-4">
          <div class="glass-card rounded-2xl p-5 flex items-center gap-4">
            <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-[var(--blue)] to-[var(--violet)] flex items-center justify-center"><i data-lucide="mail" class="w-4 h-4 text-white"></i></div>
            <div><div class="text-sm font-semibold">Email</div><div class="text-xs text-[var(--ink-3)]">hello@raptor.io</div></div>
          </div>
          <div class="glass-card rounded-2xl p-5 flex items-center gap-4">
            <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-[var(--violet)] to-[var(--cyan)] flex items-center justify-center"><i data-lucide="phone" class="w-4 h-4 text-white"></i></div>
            <div><div class="text-sm font-semibold">Phone</div><div class="text-xs text-[var(--ink-3)]">+91 40 4567 8900</div></div>
          </div>
          <div class="glass-card rounded-2xl p-5 flex items-center gap-4">
            <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-[var(--cyan)] to-[var(--blue)] flex items-center justify-center"><i data-lucide="map-pin" class="w-4 h-4 text-white"></i></div>
            <div><div class="text-sm font-semibold">Office</div><div class="text-xs text-[var(--ink-3)]">HITEC City, Hyderabad, Telangana</div></div>
          </div>
        </div>
      </div>
    </div>
  </section>

</main>

<!-- ============ PERSISTENT FOOTER BAR ============ -->
<footer id="footerBar" class="glass border-t" style="border-color:var(--border)">
  <div class="max-w-7xl mx-auto px-6 lg:px-8 h-12 flex items-center justify-between text-xs text-[var(--ink-3)]">
    <div class="flex items-center gap-2">
      <img src="<?php echo $logoUrlEsc; ?>" alt="Raptor" class="w-5 h-5 rounded-md object-cover">
      <span>© 2026 Raptor. All rights reserved.</span>
    </div>
    <div class="hidden sm:flex items-center gap-5">
      <a href="#" class="hover:text-[var(--ink-1)] transition-colors">Privacy</a>
      <a href="#" class="hover:text-[var(--ink-1)] transition-colors">Terms</a>
      <a href="#" class="hover:text-[var(--ink-1)] transition-colors"><i data-lucide="linkedin" class="w-3.5 h-3.5"></i></a>
      <a href="#" class="hover:text-[var(--ink-1)] transition-colors"><i data-lucide="twitter" class="w-3.5 h-3.5"></i></a>
    </div>
  </div>
</footer>

<script>
(function () {
  function initLanding() {
    if (typeof lucide !== 'undefined' && typeof lucide.createIcons === 'function') {
      try { lucide.createIcons(); } catch (e) {}
    }

    // Heatmap cells (deterministic-ish random)
    const heatmapEl = document.getElementById('heatmap');
    if (heatmapEl) {
      heatmapEl.innerHTML = Array.from({length:35}).map(() => {
        const intensity = Math.random()*0.7+0.08;
        const value = Math.round(intensity * 140);
        return `<div class="aspect-square rounded-sm" title="${value} sessions" style="background:rgba(124,58,237,${intensity.toFixed(2)})"></div>`;
      }).join('');
    }

    // ---------- Tab navigation (no whole-page scroll; switch panels) ----------
    const triggers = document.querySelectorAll('.tab-trigger');
    const panels = document.querySelectorAll('.panel');
    const navLinks = document.querySelectorAll('.nav-link');
    const mobileMenu = document.getElementById('mobileMenu');

    // Animated counters (re-usable across tab switches)
    const counterIO = ('IntersectionObserver' in window) ? new IntersectionObserver((entries) => {
      entries.forEach(entry => {
        if (!entry.isIntersecting) return;
        const el = entry.target;
        if (el.dataset.done) return;
        const target = parseFloat(el.dataset.counter);
        const decimals = parseInt(el.dataset.decimal || '0', 10);
        const suffix = el.dataset.suffix || '';
        const duration = 1400;
        const start = performance.now();
        function tick(now) {
          const p = Math.min((now - start) / duration, 1);
          const eased = 1 - Math.pow(1 - p, 3);
          const val = target * eased;
          el.textContent = (decimals ? val.toFixed(decimals) : Math.round(val)) + suffix;
          if (p < 1) requestAnimationFrame(tick); else el.dataset.done = '1';
        }
        requestAnimationFrame(tick);
      });
    }, { threshold: 0.05 }) : null;

    if (counterIO) {
      document.querySelectorAll('[data-counter]').forEach(el => counterIO.observe(el));
    }

    function activateTab(tab){
      if (!tab) return;
      panels.forEach(p => p.classList.toggle('active', p.id === 'panel-' + tab));
      navLinks.forEach(n => n.classList.toggle('active', n.dataset.tab === tab));
      const activePanel = document.getElementById('panel-' + tab);
      if (activePanel) {
        activePanel.scrollTop = 0;
        if (counterIO) {
          activePanel.querySelectorAll('[data-counter]').forEach(el => counterIO.observe(el));
        }
      }
      if (mobileMenu) mobileMenu.classList.add('hidden');
      try { history.replaceState(null, '', '#' + tab); } catch (e) {}
    }

    triggers.forEach(t => t.addEventListener('click', (e) => {
      e.preventDefault();
      activateTab(t.dataset.tab);
    }));

    const initial = (location.hash || '#home').replace('#','');
    if ([...panels].some(p => p.id === 'panel-' + initial)) activateTab(initial);

    // Mobile menu
    const menuBtn = document.getElementById('menuBtn');
    if (menuBtn && mobileMenu) {
      menuBtn.addEventListener('click', () => mobileMenu.classList.toggle('hidden'));
    }

    // Cursor glow (desktop only)
    const glow = document.getElementById('cursorGlow');
    if (glow) {
      if (window.matchMedia('(hover: hover)').matches) {
        window.addEventListener('mousemove', (e) => {
          glow.style.transform = `translate(${e.clientX}px, ${e.clientY}px) translate(-50%,-50%)`;
        }, { passive:true });
      } else {
        glow.style.display = 'none';
      }
    }

    // Particle network canvas
    const canvas = document.getElementById('particles');
    const ctx = canvas && canvas.getContext ? canvas.getContext('2d') : null;
    if (canvas && ctx) {
      let particles = [];
      function resize(){ canvas.width = window.innerWidth; canvas.height = window.innerHeight; }
      function initParticles(){
        const count = window.innerWidth < 768 ? 26 : 55;
        particles = Array.from({ length: count }, () => ({
          x: Math.random()*canvas.width, y: Math.random()*canvas.height,
          vx:(Math.random()-0.5)*0.3, vy:(Math.random()-0.5)*0.3, r:Math.random()*1.5+0.5
        }));
      }
      function drawParticles(){
        ctx.clearRect(0,0,canvas.width,canvas.height);
        for (let i=0;i<particles.length;i++){
          const p = particles[i];
          p.x+=p.vx; p.y+=p.vy;
          if (p.x<0||p.x>canvas.width) p.vx*=-1;
          if (p.y<0||p.y>canvas.height) p.vy*=-1;
          ctx.beginPath(); ctx.arc(p.x,p.y,p.r,0,Math.PI*2);
          ctx.fillStyle='rgba(124,58,237,0.4)'; ctx.fill();
          for (let j=i+1;j<particles.length;j++){
            const q = particles[j];
            const dx=p.x-q.x, dy=p.y-q.y, dist=Math.sqrt(dx*dx+dy*dy);
            if (dist<120){
              ctx.beginPath(); ctx.moveTo(p.x,p.y); ctx.lineTo(q.x,q.y);
              ctx.strokeStyle=`rgba(47,111,237,${0.10*(1-dist/120)})`; ctx.lineWidth=1; ctx.stroke();
            }
          }
        }
        requestAnimationFrame(drawParticles);
      }
      resize(); initParticles(); drawParticles();
      window.addEventListener('resize', () => { resize(); initParticles(); }, { passive:true });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initLanding);
  } else {
    initLanding();
  }
})();
</script>
</body>
</html>
