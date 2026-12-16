<style>
/* Timesheet module — scoped styles built on layout + RAPTOR design tokens (no inline styles). */
.ts-card { background: var(--panel-dark); border: 1px solid var(--border-color); border-radius: var(--raptor-radius-xl, 16px); padding: 1.5rem; box-shadow: var(--shadow-soft); }
.ts-header { display: flex; align-items: center; gap: .75rem; background: var(--primary-soft); padding: .85rem 1.1rem; border-radius: var(--raptor-radius-lg, 12px); border-left: 4px solid var(--primary); margin-bottom: 1.25rem; }
.ts-header h4 { margin: 0; font-size: 1.05rem; font-weight: 700; color: var(--primary-strong); }
.ts-header i { color: var(--primary); }
.ts-label { display: block; font-size: .74rem; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; letter-spacing: .4px; margin-bottom: .3rem; }
.ts-muted { color: var(--text-secondary); font-size: .85rem; }
.ts-week-nav { display: flex; align-items: center; justify-content: space-between; gap: .75rem; flex-wrap: wrap; margin-bottom: 1.25rem; }
.ts-week-title { font-weight: 700; color: var(--text-primary); font-size: 1rem; }
.ts-status { display: inline-block; padding: .2rem .65rem; border-radius: var(--raptor-radius-full, 9999px); font-size: .75rem; font-weight: 700; text-transform: uppercase; letter-spacing: .3px; }
.ts-status-draft     { background: var(--surface-soft); color: var(--text-secondary); border: 1px solid var(--border-strong); }
.ts-status-submitted { background: rgba(245, 158, 11, .12); color: var(--warning); border: 1px solid rgba(245, 158, 11, .35); }
.ts-status-approved  { background: rgba(16, 185, 129, .12); color: var(--success); border: 1px solid rgba(16, 185, 129, .35); }
.ts-status-rejected  { background: rgba(239, 68, 68, .10); color: var(--danger); border: 1px solid rgba(239, 68, 68, .35); }
.ts-days { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: .5rem; margin-bottom: 1.25rem; }
@media (max-width: 767px) { .ts-days { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
.ts-day { border: 1px solid var(--border-color); border-radius: var(--raptor-radius-lg, 12px); padding: .65rem .75rem; background: var(--surface-soft); }
.ts-day-today { border-color: var(--primary); box-shadow: 0 0 0 2px var(--primary-glow); }
.ts-day-off { opacity: .8; }
.ts-day-name { font-size: .72rem; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; }
.ts-day-total { font-size: 1.15rem; font-weight: 800; color: var(--text-primary); }
.ts-day-meta { font-size: .72rem; color: var(--text-muted); }
.ts-tag { display: inline-block; font-size: .68rem; font-weight: 700; padding: .05rem .45rem; border-radius: var(--raptor-radius-sm, 6px); margin-top: .25rem; }
.ts-tag-holiday { background: rgba(245, 158, 11, .14); color: var(--warning); }
.ts-tag-leave   { background: rgba(6, 182, 212, .14); color: var(--info); }
.ts-tag-diff    { background: rgba(239, 68, 68, .10); color: var(--danger); }
.ts-table th { font-size: .74rem; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; letter-spacing: .4px; background: var(--surface-muted); border-bottom: 2px solid var(--border-strong); }
.ts-table td { font-size: .87rem; color: var(--text-primary); vertical-align: middle; }
.ts-desc { color: var(--text-secondary); font-size: .8rem; white-space: pre-line; }
.ts-total-row td { font-weight: 800; background: var(--surface-muted); }
.ts-history { list-style: none; padding: 0; margin: 0; }
.ts-history li { border-left: 3px solid var(--border-strong); padding: .35rem 0 .35rem .75rem; margin-bottom: .5rem; font-size: .84rem; color: var(--text-primary); }
.ts-history li.ts-h-approved  { border-left-color: var(--success); }
.ts-history li.ts-h-rejected  { border-left-color: var(--danger); }
.ts-history li.ts-h-submitted { border-left-color: var(--warning); }
.ts-notice { border-radius: var(--raptor-radius-lg, 12px); padding: .85rem 1rem; margin-bottom: 1rem; font-size: .88rem; }
.ts-notice-danger { background: rgba(239, 68, 68, .08); color: var(--danger); border: 1px solid rgba(239, 68, 68, .3); }
.ts-notice-info   { background: var(--primary-soft); color: var(--primary-strong); border: 1px solid var(--border-color); }
.ts-notice-ok     { background: rgba(16, 185, 129, .08); color: var(--success); border: 1px solid rgba(16, 185, 129, .3); }
.ts-empty { text-align: center; padding: 2.5rem 1rem; color: var(--text-secondary); }
.ts-recent a { color: var(--text-primary); text-decoration: none; }
.ts-recent a:hover { color: var(--primary); }
</style>
