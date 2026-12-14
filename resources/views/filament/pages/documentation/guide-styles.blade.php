<style>
    .task-guide {
        --paper: #fff; --ink: #142d42; --sub: #475f73; --line: #dbe5ed; --mist: #f3f7fa;
        --accent: #116b64; --tint: #e5f6f2;
        color: var(--ink); font: 1rem/1.85 'Tajawal', Tahoma, sans-serif;
        text-align: start; min-width: 0; container-type: inline-size;
    }
    .dark .task-guide {
        --paper: #172535; --ink: #f1f5f9; --sub: #c2d0dd; --line: #34485e; --mist: #1d3044;
    }
    .task-guide .tg-assignments { --accent: #1d5cb2; --tint: #e8f1ff; }
    .task-guide .tg-notes { --accent: #964712; --tint: #fff0db; }
    .task-guide :is(h2,h3,h4,p,ol) { margin: 0; }
    .task-guide :is(h2,h3,h4,summary) { font-weight: 800; line-height: 1.55; }
    .task-guide h2 { font-size: clamp(1.5rem, 4cqi, 2.1rem); }
    .task-guide h3 { font-size: 1.23rem; }
    .task-guide p { color: var(--sub); }
    .task-guide :is(button,a,summary) { cursor: pointer; }
    .task-guide :focus-visible { outline: 3px solid #38a5ec; outline-offset: 3px; }
    .task-guide .tg-row { display: flex; align-items: center; flex-wrap: wrap; gap: .65rem; }
    .task-guide .tg-stack { display: grid; gap: 1.1rem; grid-template-columns: minmax(0,1fr); }
    .task-guide .tg-hero {
        padding: clamp(1.2rem,4cqi,2.3rem); border-radius: 20px; color: white;
        background: radial-gradient(circle at 7% 115%, #ffffff18 0 20%, transparent 20.2% 25%, #ffffff0e 25.2% 32%, transparent 32.2%),
                    linear-gradient(115deg,var(--accent),#102c45 92%);
    }
    .task-guide .tg-hero p { color: #eef6ff; max-width: 65ch; margin-top: .4rem; }
    .task-guide .tg-label { font-size: .88rem; font-weight: 700; }
    .task-guide .tg-hero .tg-label { color: #cdeae9; margin-bottom: .35rem; }
    .task-guide .tg-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fit,minmax(min(100%,16rem),1fr)); }
    .task-guide .tg-panel {
        min-width: 0; padding: clamp(1rem, 2.6cqi, 1.65rem); border-radius: 18px;
        border: 1px solid var(--line); background: var(--paper); box-shadow: 0 4px 16px #12325306;
        scroll-margin-block-start: 7rem;
    }
    .task-guide .tg-panel > * + * { margin-block-start: 1rem; }
    .task-guide .tg-cover { display: flex; flex-direction: column; border-top: 4px solid var(--accent); }
    .task-guide .tg-cover p { flex: 1; }
    .task-guide .tg-icon, .task-guide .tg-steps li::before {
        background: var(--tint); color: var(--accent); width: 3rem; height: 3rem;
        display: grid; place-items: center; border-radius: 14px; flex-shrink: 0;
    }
    .task-guide .tg-icon svg { width: 1.6rem; height: 1.6rem; }
    .task-guide .tg-btn, .task-guide .tg-search {
        display: inline-flex; gap: .4rem; align-items: center; justify-content: center;
        padding: .6rem .9rem; border-radius: 11px; background: var(--paper);
        color: var(--ink); border: 1px solid var(--line); font-size: .93rem;
        line-height: 1.55; min-height: 44px; font-weight: 700; text-decoration: none;
    }
    .task-guide .tg-search { flex: 1 1 14rem; min-width: 0; font-weight: 500; }
    .task-guide .tg-search::placeholder { color: var(--sub); }
    .task-guide .tg-btn svg { width: 1.1rem; height: 1.1rem; flex-shrink: 0; }
    .task-guide .tg-btn:hover, .task-guide .tg-btn[aria-current="page"] {
        background: var(--tint); color: var(--accent); border-color: var(--accent);
    }
    .task-guide .tg-btn.tg-primary { background: var(--accent); border-color: var(--accent); color: white; }
    .task-guide .tg-primary:hover { filter: brightness(.9); }
    .task-guide .tg-cover .tg-primary { width: 100%; }
    .task-guide .tg-quick { padding-block-end: .9rem; border-bottom: 1px solid var(--line); }
    .task-guide .tg-quick a { color: var(--sub); font-weight: 700; font-size: .94rem; padding: .3rem .5rem; }
    .task-guide .tg-quick a:hover { text-decoration: underline; }
    .task-guide .tg-steps { list-style: none; counter-reset: step; padding: 0; }
    .task-guide .tg-steps li { position: relative; padding-inline-start: 3.2rem; min-height: 2.25rem; counter-increment: step; }
    .task-guide .tg-steps li:not(:last-child) { padding-bottom: 1.2rem; }
    .task-guide .tg-steps li:not(:last-child)::after {
        content: ""; position: absolute; inset-inline-start: 1.1rem; inset-block: 2.2rem 0; border-inline-start: 2px solid var(--line);
    }
    .task-guide .tg-steps li::before {
        content: counter(step); position: absolute; inset-inline-start: 0; top: 0;
        border-radius: 50%; width: 2.25rem; height: 2.25rem; font-weight: 800;
    }
    .task-guide .tg-note, .task-guide .tg-detail { padding: 1rem; background: var(--mist); border-radius: 12px; }
    .task-guide .tg-note { border-inline-start: 4px solid var(--accent); }
    .task-guide .tg-sample { border-inline-start: 5px solid var(--accent); }
    .task-guide .tg-sample h3 { display: inline-block; padding: .25rem .8rem; background: var(--tint); color: var(--accent); border-radius: 9px; font-size: 1rem; }
    .task-guide .tg-detail p { margin-top: .4rem; }
    .task-guide details { padding-block: .85rem; border-top: 1px solid var(--line); }
    .task-guide summary { display: flex; justify-content: space-between; gap: .8rem; list-style: none; }
    .task-guide summary::-webkit-details-marker { display: none; }
    .task-guide summary::after { content: "+"; color: var(--sub); }
    .task-guide details[open] summary::after { content: "−"; }
    .task-guide details p { padding-top: .6rem; }
    .task-guide video { display: block; margin-inline: auto; border-radius: 14px; width: 100%; max-height: 65vh; aspect-ratio: 16/9; background: #102132; }
    .task-guide .orcal-svg-chart-shell { margin: 0 !important; background: var(--paper) !important; border-color: var(--line) !important; }
    .task-guide .orcal-svg-chart-shell > div:first-child > div > div { color: var(--ink) !important; }
    .task-guide .orcal-diagram-svg { border-radius: 12px; }
    .task-guide .tg-swipe { display: none; }
    @container (max-width: 720px) {
        .task-guide .tg-swipe { display: flex; margin-bottom: .5rem; }
        .task-guide .orcal-svg-chart-shell { padding: 12px !important; }
        .task-guide .orcal-diagram-svg { min-width: 820px !important; }
    }
    @container (max-width: 600px) {
        .task-guide .tg-row { gap: .45rem; }
        .task-guide .tg-btn { flex: 1 1 auto; padding-inline: .65rem; font-size: .87rem; }
        .task-guide .tg-search { flex-basis: 100%; }
        .task-guide .tg-quick { flex-wrap: nowrap; overflow-x: auto; white-space: nowrap; }
    }
    @media print {
        .task-guide { container-type: normal; --paper: white; --ink: black; --sub: #222; --mist: white; }
        .task-guide .tg-tools, .task-guide .tg-btn, .task-guide .tg-video { display: none !important; }
        .task-guide .tg-hero, .task-guide .tg-hero :is(p,.tg-label) { color: black; background: none; }
        .task-guide .tg-stack, .task-guide .tg-grid { display: block; }
        .task-guide :is(li,details,.tg-detail,.orcal-svg-chart-shell) { break-inside: avoid; }
        .task-guide .orcal-diagram-svg { min-width: 0 !important; }
        .task-guide details::details-content { content-visibility: visible; }
    }
</style>
