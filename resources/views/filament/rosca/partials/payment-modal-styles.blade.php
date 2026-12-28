<style>
    .rosca-pay-modal { font-size: .83rem; line-height: 1.45; color: #0f172a; display: flex; flex-direction: column; gap: .65rem; }
    .dark .rosca-pay-modal { color: #f1f5f9; }
    .rosca-pay-modal__meta { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .5rem .75rem; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .65rem; padding: .55rem .85rem; }
    .dark .rosca-pay-modal__meta { background: #1e293b; border-color: #334155; }
    .rosca-pay-modal__meta-label { font-size: .7rem; font-weight: 700; color: #64748b; margin-bottom: .1rem; }
    .dark .rosca-pay-modal__meta-label { color: #94a3b8; }
    .rosca-pay-modal__meta-val { font-size: .83rem; font-weight: 800; color: #0f172a; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .dark .rosca-pay-modal__meta-val { color: #f8fafc; }
    .rosca-pay-modal__grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .6rem; }
    .rosca-pay-modal__stat { background: #ffffff; border: 1px solid #e2e8f0; border-top: 3px solid #082c50; border-radius: .65rem; padding: .6rem .75rem; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); }
    .dark .rosca-pay-modal__stat { background: #1e293b; border-color: #334155; border-top-color: #38bdf8; }
    .rosca-pay-modal__stat--emerald { border-top-color: #16a34a; }
    .rosca-pay-modal__stat--amber { border-top-color: #d97706; }
    .rosca-pay-modal__stat--sky { border-top-color: #0284c7; }
    .rosca-pay-modal__stat-head { display: flex; align-items: center; justify-content: space-between; gap: .35rem; margin-bottom: .25rem; }
    .rosca-pay-modal__stat-label { font-size: .71rem; font-weight: 700; color: #64748b; margin-bottom: .25rem; }
    .rosca-pay-modal__stat-head .rosca-pay-modal__stat-label { margin-bottom: 0; }
    .dark .rosca-pay-modal__stat-label { color: #94a3b8; }
    .rosca-pay-modal__stat-val { font-size: .96rem; font-weight: 800; color: #0f172a; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .dark .rosca-pay-modal__stat-val { color: #f8fafc; }
    .rosca-pay-modal__stat-val--emerald { color: #15803d; }
    .dark .rosca-pay-modal__stat-val--emerald { color: #4ade80; }
    .rosca-pay-modal__stat-val--amber { color: #b45309; }
    .dark .rosca-pay-modal__stat-val--amber { color: #fbbf24; }
    .rosca-pay-modal__stat-val--muted { color: #64748b; }
    .dark .rosca-pay-modal__stat-val--muted { color: #94a3b8; }
    .rosca-pay-modal__pill { display: inline-block; padding: .1rem .45rem; border-radius: 999px; font-size: .66rem; font-weight: 700; white-space: nowrap; }
    .rosca-pay-modal__pill--paid { background: #dcfce7; color: #166534; }
    .dark .rosca-pay-modal__pill--paid { background: rgba(22, 163, 74, .22); color: #86efac; }
    .rosca-pay-modal__pill--partial { background: #fef3c7; color: #92400e; }
    .dark .rosca-pay-modal__pill--partial { background: rgba(217, 119, 6, .22); color: #fcd34d; }
    .rosca-pay-modal__pill--unpaid { background: #f1f5f9; color: #475569; }
    .dark .rosca-pay-modal__pill--unpaid { background: #334155; color: #cbd5e1; }
    .rosca-pay-modal__alert { border-radius: .65rem; padding: .6rem .85rem; font-size: .79rem; font-weight: 600; border: 1px solid #bfdbfe; border-inline-start: 4px solid #2563eb; background: #eff6ff; color: #1e3a8a; }
    .dark .rosca-pay-modal__alert { background: rgba(30, 58, 138, .25); border-color: #3b82f6; color: #bfdbfe; }
    .rosca-pay-modal__alert--danger { border-color: #fecaca; border-inline-start-color: #dc2626; background: #fef2f2; color: #991b1b; }
    .dark .rosca-pay-modal__alert--danger { background: rgba(185, 28, 28, .2); border-color: #dc2626; color: #fecaca; }
    .rosca-pay-modal__alert--warn { border-color: #fde68a; border-inline-start-color: #d97706; background: #fffbeb; color: #92400e; }
    .dark .rosca-pay-modal__alert--warn { background: rgba(180, 83, 9, .18); border-color: #b45309; color: #fde68a; }
    .rosca-pay-modal__alert ul { margin: .3rem 0 0; padding-inline-start: 1.25rem; list-style: disc; }
    .rosca-pay-modal__empty { border-radius: .65rem; padding: 1rem .9rem; text-align: center; font-size: .82rem; font-weight: 600; color: #475569; background: #f8fafc; border: 1.5px dashed #cbd5e1; }
    .dark .rosca-pay-modal__empty { color: #cbd5e1; background: rgba(30, 41, 59, .55); border-color: #475569; }
    .rosca-pay-modal__table-wrap { max-height: 250px; overflow: auto; border: 1px solid #cbd5e1; border-radius: .65rem; background: #ffffff; box-shadow: 0 1px 2px rgba(15, 23, 42, .04); }
    .dark .rosca-pay-modal__table-wrap { border-color: #334155; background: #0f172a; }
    table.rosca-pay-modal__table { width: 100%; border-collapse: collapse; font-size: .78rem; }
    table.rosca-pay-modal__table th { position: sticky; top: 0; background: #082c50; color: #ffffff; padding: .55rem .7rem; font-weight: 700; text-align: start; white-space: nowrap; }
    .dark table.rosca-pay-modal__table th { background: #1e293b; color: #e2e8f0; }
    table.rosca-pay-modal__table td { padding: .5rem .7rem; border-bottom: 1px solid #e2e8f0; color: #1e293b; vertical-align: middle; text-align: start; }
    .dark table.rosca-pay-modal__table td { border-bottom-color: #1e293b; color: #e2e8f0; }
    table.rosca-pay-modal__table tbody tr:nth-child(even) td { background: #f8fafc; }
    .dark table.rosca-pay-modal__table tbody tr:nth-child(even) td { background: rgba(30, 41, 59, .45); }
    table.rosca-pay-modal__table tbody tr:hover td { background: #f1f5f9; }
    .dark table.rosca-pay-modal__table tbody tr:hover td { background: rgba(51, 65, 85, .55); }
    table.rosca-pay-modal__table tbody tr.is-skipped td { opacity: .78; }
    table.rosca-pay-modal__table td.is-num { white-space: nowrap; font-variant-numeric: tabular-nums; }
    table.rosca-pay-modal__table td.is-name { font-weight: 700; }
    .rosca-pay-modal__badge { display: inline-block; padding: .18rem .5rem; border-radius: 999px; font-size: .7rem; font-weight: 700; white-space: nowrap; }
    .rosca-pay-modal__badge--ok { background: #dcfce7; color: #166534; }
    .dark .rosca-pay-modal__badge--ok { background: rgba(22, 163, 74, .22); color: #86efac; }
    .rosca-pay-modal__badge--skip { background: #fef3c7; color: #92400e; }
    .dark .rosca-pay-modal__badge--skip { background: rgba(217, 119, 6, .22); color: #fcd34d; }
    .rosca-pay-modal__note { font-size: .76rem; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .6rem; padding: .5rem .8rem; }
    .dark .rosca-pay-modal__note { color: #94a3b8; background: #1e293b; border-color: #334155; }
    .rosca-pay-modal__strip { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .4rem .75rem; font-size: .76rem; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: .6rem; padding: .5rem .8rem; }
    .dark .rosca-pay-modal__strip { color: #cbd5e1; background: #1e293b; border-color: #334155; }
    .rosca-pay-modal__strip strong { color: #0f172a; font-variant-numeric: tabular-nums; }
    .dark .rosca-pay-modal__strip strong { color: #f8fafc; }
    .rosca-confirm-grid-end > .fi-grid { align-items: end; }
    .rosca-confirm-grid-end .fi-fo-field-label-ctn { align-items: center; gap: .35rem; }
    .rosca-confirm-grid-end .fi-fo-field-label,
    .rosca-confirm-grid-end .fi-fo-field-wrp-label { white-space: nowrap; }
    @media (max-width: 640px) {
        .rosca-pay-modal__meta,
        .rosca-pay-modal__grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .rosca-pay-modal__strip { grid-template-columns: 1fr; }
    }
</style>
