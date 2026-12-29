<?php require APPROOT . '/views/timesheets/_styles.php'; ?>
<style>
/* Project management — scoped styles on layout + RAPTOR design tokens. */
.pj-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 1rem; }
.pj-card { background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: var(--raptor-radius-xl, 16px); padding: 1.1rem 1.2rem; box-shadow: var(--shadow-soft); transition: box-shadow var(--raptor-transition-base, 180ms ease); display: flex; flex-direction: column; gap: .5rem; }
.pj-card:hover { box-shadow: var(--shadow-hover); }
.pj-card a.pj-title { font-weight: 700; color: var(--text-primary); text-decoration: none; font-size: 1rem; }
.pj-card a.pj-title:hover { color: var(--primary); }
.pj-meta { font-size: .78rem; color: var(--text-secondary); }
.pj-bar { height: 6px; border-radius: var(--raptor-radius-full, 9999px); background: var(--surface-soft); overflow: hidden; }
.pj-bar > span { display: block; height: 100%; background: var(--primary); }
.pj-bar.pj-bar-hours > span { background: var(--success); }
.pj-bar.pj-bar-over > span { background: var(--danger); }
.pj-stat { text-align: center; }
.pj-stat .v { font-size: 1.35rem; font-weight: 800; color: var(--text-primary); }
.pj-stat .l { font-size: .7rem; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; letter-spacing: .4px; }
.ts-status-planning  { background: var(--primary-soft); color: var(--primary-strong); border: 1px solid var(--border-strong); }
.ts-status-active    { background: rgba(16, 185, 129, .12); color: var(--success); border: 1px solid rgba(16, 185, 129, .35); }
.ts-status-on_hold   { background: rgba(245, 158, 11, .12); color: var(--warning); border: 1px solid rgba(245, 158, 11, .35); }
.ts-status-completed { background: var(--surface-soft); color: var(--text-secondary); border: 1px solid var(--border-strong); }
.ts-status-cancelled { background: rgba(239, 68, 68, .10); color: var(--danger); border: 1px solid rgba(239, 68, 68, .35); }
.ts-status-pending   { background: var(--surface-soft); color: var(--text-secondary); border: 1px solid var(--border-strong); }
.ts-status-in_progress { background: var(--primary-soft); color: var(--primary-strong); border: 1px solid var(--border-strong); }
.ts-status-blocked   { background: rgba(239, 68, 68, .10); color: var(--danger); border: 1px solid rgba(239, 68, 68, .35); }
.pj-prio-high { color: var(--danger); font-weight: 700; }
.pj-prio-medium { color: var(--warning); font-weight: 700; }
.pj-prio-low { color: var(--text-secondary); font-weight: 700; }
.pj-overdue, .ts-table td.pj-overdue { color: var(--danger); font-weight: 700; }
.pj-progress-cell { min-width: 110px; }
.pj-rate-input { width: 135px; }
.pj-feed { list-style: none; margin: 0; padding: 0; max-height: 520px; overflow-y: auto; }
.pj-feed li { border-left: 3px solid var(--border-strong); padding: .35rem 0 .45rem .75rem; margin-bottom: .55rem; font-size: .84rem; color: var(--text-primary); }
.pj-feed li.pj-f-blocked { border-left-color: var(--danger); }
.pj-feed li.pj-f-completed { border-left-color: var(--success); }
.pj-feed li.pj-f-in_progress { border-left-color: var(--primary); }
</style>
