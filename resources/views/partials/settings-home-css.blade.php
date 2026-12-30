{{-- Styles for Settings and the setup steps (/app/setup), from the approved design
     (amanahku-notes/company-settings, Zara, 30 Dec 2026). The page is full width: no cap. --}}
<style>
    .uj-main--full > .uj-head-stack, .uj-main--full > .uj-fade { max-width: none; }
    .uj-sh-ico { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 1.9; stroke-linecap: round; stroke-linejoin: round; flex: none; }
    .uj-sh-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; height: 36px; padding: 0 12px; font-size: 12.5px; white-space: nowrap; cursor: pointer; text-decoration: none; }
    .uj-sh-btn:focus-visible, .uj-sh-chip:focus-visible, .uj-sh-seg a:focus-visible { outline: 2px solid var(--ink); outline-offset: 2px; }
    .uj-sh-top { display: flex; flex-direction: column; gap: 12px; padding: 16px 20px; }
    .uj-sh-meta { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; font-size: var(--t-sm); color: var(--muted); }
    .uj-sh-meta b { color: var(--ink); font-weight: 600; }
    .uj-sh-jump { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
    .uj-sh-jump .l { font-size: 12px; color: var(--muted); margin-right: 2px; }
    .uj-sh-chip { display: inline-flex; align-items: center; height: 36px; padding: 0 12px; border-radius: 9px; border: 1px solid var(--hairline); background: #fff; font-size: 12.5px; color: var(--body); font-weight: 500; white-space: nowrap; text-decoration: none; cursor: pointer; }
    .uj-sh-chip:hover { border-color: var(--ink); color: var(--ink); }
    .uj-sh-yr { margin-top: 16px; padding: 0; }
    .uj-sh-yrhead { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; flex-wrap: wrap; padding: 16px 20px 4px; }
    .uj-sh-yrhead h3 { margin: 0; font-size: 15px; font-weight: 600; color: var(--ink); }
    .uj-sh-yrhead p { margin: 0; font-size: var(--t-sm); color: var(--muted); }
    .uj-sh-yrgrid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; padding: 12px 20px 20px; }
    .uj-sh-yc { display: flex; flex-direction: column; gap: 6px; padding: 14px; border: 1px solid var(--hairline); border-radius: 10px; background: #fff; min-width: 0; }
    .uj-sh-yc.act { border-color: color-mix(in srgb, var(--amber) 40%, var(--hairline)); background: color-mix(in srgb, var(--amber) 9%, #fff); }
    .uj-sh-yc .k { font-size: 12px; font-weight: 600; color: var(--muted); letter-spacing: .02em; }
    .uj-sh-yc .t1 { font-size: 15px; font-weight: 600; color: var(--ink); }
    .uj-sh-yc .t2 { font-size: var(--t-sm); color: var(--body); line-height: 1.45; flex: 1; }
    .uj-sh-yc .st { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; font-weight: 600; color: var(--amber-ink); }
    .uj-sh-yc .st .uj-sh-ico { width: 14px; height: 14px; }
    .uj-sh-yc .uj-sh-btn { margin-top: 6px; align-self: flex-start; }
    @media (max-width: 1100px) { .uj-sh-yrgrid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    .uj-sh-pairs { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; align-items: stretch; margin-top: 16px; }
    .uj-sh-grp { scroll-margin-top: 84px; padding: 0; overflow: hidden; }
    .uj-sh-gh { display: flex; align-items: center; gap: 8px; padding: 14px 20px 10px; }
    .uj-sh-gh h3 { margin: 0; font-size: 15px; font-weight: 600; color: var(--ink); }
    .uj-sh-gh .n { font-size: 12px; color: var(--muted); }
    .uj-sh-row { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, auto) 20px; gap: 14px; align-items: center; padding: 10px 20px; min-height: 60px; border-top: 1px solid var(--hairline-soft); text-decoration: none; color: inherit; scroll-margin-top: 84px; }
    .uj-sh-row:hover { background: #fbfbf9; }
    .uj-sh-row:focus-visible { outline: 2px solid var(--ink); outline-offset: -2px; }
    .uj-sh-row:target { box-shadow: inset 0 0 0 2px var(--ink); }
    .uj-sh-row .t1 { font-size: var(--t-base); font-weight: 500; color: var(--ink); }
    .uj-sh-row .t2 { font-size: var(--t-sm); color: var(--muted); margin-top: 2px; line-height: 1.4; }
    .uj-sh-row .v { font-size: 12.5px; color: var(--body); text-align: right; max-width: 260px; }
    .uj-sh-row .v small { display: block; font-size: 12px; font-weight: 400; color: var(--muted); }
    .uj-sh-row .v.warn { color: var(--amber-ink); font-weight: 600; display: inline-flex; align-items: center; gap: 6px; justify-content: flex-end; }
    .uj-sh-row .v.warn .uj-sh-ico { width: 14px; height: 14px; }
    .uj-sh-row .go { color: var(--muted); display: grid; }
    .uj-sh-yearly { display: inline-flex; align-items: center; height: 22px; padding: 0 7px; margin-left: 8px; border-radius: 6px; border: 1px solid var(--hairline); font-size: 12px; font-weight: 600; color: var(--muted); vertical-align: 1px; }
    .uj-sh-gnote { padding: 10px 20px 14px; border-top: 1px solid var(--hairline-soft); font-size: 12px; color: var(--muted); line-height: 1.5; }
    @media (max-width: 760px) {
        .uj-sh-pairs { grid-template-columns: minmax(0, 1fr); }
        .uj-sh-yrgrid { grid-template-columns: minmax(0, 1fr); padding: 12px 16px 16px; }
        .uj-sh-yrhead { padding-left: 16px; padding-right: 16px; }
        .uj-sh-top { padding: 14px 16px; }
        .uj-sh-gh, .uj-sh-gnote { padding-left: 16px; padding-right: 16px; }
        .uj-sh-row { grid-template-columns: minmax(0, 1fr) 20px; row-gap: 4px; padding: 12px 16px; min-height: 64px; }
        .uj-sh-row .v, .uj-sh-row .v.warn { grid-column: 1; grid-row: 2; text-align: left; max-width: none; justify-content: flex-start; align-self: start; }
        .uj-sh-row .go { grid-column: 2; grid-row: 1 / span 2; align-self: center; }
        .uj-sh-chip, .uj-sh-btn { height: 44px; }
    }
</style>
