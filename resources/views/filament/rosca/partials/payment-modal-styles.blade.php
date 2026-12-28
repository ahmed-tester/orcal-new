<style>
    .rosca-pay-modal { font-size: .85rem; line-height: 1.55; color: #0f172a; display: flex; flex-direction: column; gap: .9rem; }
    .dark .rosca-pay-modal { color: #f1f5f9; }
    .rosca-pay-modal__meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(145px, 1fr)); gap: .6rem 1rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .75rem; padding: .75rem 1rem; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); }
    .dark .rosca-pay-modal__meta { background: #1e293b; border-color: #334155; }
    .rosca-pay-modal__meta-label { font-size: .72rem; font-weight: 700; color: #64748b; margin-bottom: .15rem; }
    .dark .rosca-pay-modal__meta-label { color: #94a3b8; }
    .rosca-pay-modal__meta-val { font-size: .88rem; font-weight: 800; color: #0f172a; }
    .dark .rosca-pay-modal__meta-val { color: #f8fafc; }
    .rosca-pay-modal__grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: .75rem; }
    .rosca-pay-modal__stat { background: #ffffff; border: 1px solid #e2e8f0; border-top: 3px solid #082c50; border-radius: .75rem; padding: .8rem .95rem; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); }
    .dark .rosca-pay-modal__stat { background: #1e293b; border-color: #334155; border-top-color: #38bdf8; }
    .rosca-pay-modal__stat--emerald { border-top-color: #16a34a; }
    .rosca-pay-modal__stat--amber { border-top-color: #d97706; }
    .rosca-pay-modal__stat--sky { border-top-color: #0284c7; }
    .rosca-pay-modal__stat-label { font-size: .74rem; font-weight: 700; color: #64748b; margin-bottom: .35rem; }
    .dark .rosca-pay-modal__stat-label { color: #94a3b8; }
    .rosca-pay-modal__stat-val { font-size: 1.05rem; font-weight: 800; color: #0f172a; font-variant-numeric: tabular-nums; }
    .dark .rosca-pay-modal__stat-val { color: #f8fafc; }
    .rosca-pay-modal__stat-val--emerald { color: #15803d; }
    .dark .rosca-pay-modal__stat-val--emerald { color: #4ade80; }
    .rosca-pay-modal__stat-val--amber { color: #b45309; }
    .dark .rosca-pay-modal__stat-val--amber { color: #fbbf24; }
    .rosca-pay-modal__stat-val--muted { color: #64748b; }
    .dark .rosca-pay-modal__stat-val--muted { color: #94a3b8; }
    .rosca-pay-modal__stat-sub { font-size: .73rem; font-weight: 700; margin-top: .25rem; color: #64748b; }
    .dark .rosca-pay-modal__stat-sub { color: #94a3b8; }
    .rosca-pay-modal__alert { border-radius: .75rem; padding: .8rem 1rem; font-size: .82rem; font-weight: 600; border: 1px solid #bfdbfe; border-inline-start: 4px solid #2563eb; background: #eff6ff; color: #1e3a8a; }
    .dark .rosca-pay-modal__alert { background: rgba(30, 58, 138, .25); border-color: #3b82f6; color: #bfdbfe; }
    .rosca-pay-modal__alert--danger { border-color: #fecaca; border-inline-start-color: #dc2626; background: #fef2f2; color: #991b1b; }
    .dark .rosca-pay-modal__alert--danger { background: rgba(185, 28, 28, .2); border-color: #dc2626; color: #fecaca; }
    .rosca-pay-modal__alert--warn { border-color: #fde68a; border-inline-start-color: #d97706; background: #fffbeb; color: #92400e; }
    .dark .rosca-pay-modal__alert--warn { background: rgba(180, 83, 9, .18); border-color: #b45309; color: #fde68a; }
    .rosca-pay-modal__alert ul { margin: .35rem 0 0; padding-inline-start: 1.25rem; list-style: disc; }
    .rosca-pay-modal__empty { border-radius: .75rem; padding: 1.25rem 1rem; text-align: center; font-size: .84rem; font-weight: 600; color: #475569; background: #f8fafc; border: 1.5px dashed #cbd5e1; }
    .dark .rosca-pay-modal__empty { color: #cbd5e1; background: rgba(30, 41, 59, .55); border-color: #475569; }
    .rosca-pay-modal__table-wrap { max-height: 265px; overflow: auto; border: 1px solid #cbd5e1; border-radius: .75rem; background: #ffffff; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); }
    .dark .rosca-pay-modal__table-wrap { border-color: #334155; background: #0f172a; }
    table.rosca-pay-modal__table { width: 100%; border-collapse: collapse; font-size: .79rem; }
    table.rosca-pay-modal__table th { position: sticky; top: 0; background: #082c50; color: #ffffff; padding: .6rem .75rem; font-weight: 700; text-align: start; white-space: nowrap; }
    .dark table.rosca-pay-modal__table th { background: #1e293b; color: #e2e8f0; }
    table.rosca-pay-modal__table td { padding: .55rem .75rem; border-bottom: 1px solid #e2e8f0; color: #1e293b; vertical-align: middle; text-align: start; }
    .dark table.rosca-pay-modal__table td { border-bottom-color: #1e293b; color: #e2e8f0; }
    table.rosca-pay-modal__table tbody tr:nth-child(even) td { background: #f8fafc; }
    .dark table.rosca-pay-modal__table tbody tr:nth-child(even) td { background: rgba(30, 41, 59, .45); }
    table.rosca-pay-modal__table tbody tr:hover td { background: #f1f5f9; }
    .dark table.rosca-pay-modal__table tbody tr:hover td { background: rgba(51, 65, 85, .55); }
    table.rosca-pay-modal__table tbody tr.is-skipped td { opacity: .78; }
    table.rosca-pay-modal__table td.is-num { white-space: nowrap; font-variant-numeric: tabular-nums; }
    table.rosca-pay-modal__table td.is-name { font-weight: 700; }
    .rosca-pay-modal__badge { display: inline-block; padding: .2rem .55rem; border-radius: 999px; font-size: .71rem; font-weight: 700; white-space: nowrap; }
    .rosca-pay-modal__badge--ok { background: #dcfce7; color: #166534; }
    .dark .rosca-pay-modal__badge--ok { background: rgba(22, 163, 74, .22); color: #86efac; }
    .rosca-pay-modal__badge--skip { background: #fef3c7; color: #92400e; }
    .dark .rosca-pay-modal__badge--skip { background: rgba(217, 119, 6, .22); color: #fcd34d; }
    .rosca-pay-modal__note { font-size: .78rem; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .65rem; padding: .65rem .9rem; }
    .dark .rosca-pay-modal__note { color: #94a3b8; background: #1e293b; border-color: #334155; }
    .rosca-pay-modal__strip { display: flex; flex-wrap: wrap; gap: .6rem 1.25rem; justify-content: space-between; font-size: .79rem; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .65rem; padding: .65rem .9rem; }
    .dark .rosca-pay-modal__strip { color: #cbd5e1; background: #1e293b; border-color: #334155; }
    .rosca-pay-modal__strip strong { color: #0f172a; font-variant-numeric: tabular-nums; }
    .dark .rosca-pay-modal__strip strong { color: #f8fafc; }
</style>
