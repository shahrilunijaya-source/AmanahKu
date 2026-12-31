{{-- Profile cards, rows, edit grid and bars. Drawn once; the classes are the ones in the approved design (pf-*). --}}
<style>
[data-profile-back]{min-height:32px}
.pf-ico.chev{transition:transform .15s}.pf-ico.chev.flip{transform:rotate(180deg)}
.pf-ico{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round;flex:none}
.pf-btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;height:40px;padding:0 14px;font-size:13px;white-space:nowrap;cursor:pointer;text-decoration:none}
.pf-btn.sm{height:36px;padding:0 12px;font-size:12.5px}
.pf-hero{display:flex;gap:18px;align-items:center;flex-wrap:wrap;padding:20px}
.pf-av{width:68px;height:68px;border-radius:50%;color:#fff;display:grid;place-items:center;font-size:22px;font-weight:600;flex:none}
.pf-id{flex:1;min-width:260px}
.pf-nm{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.pf-nm h3{margin:0 6px 0 0;font-size:20px;font-weight:600;letter-spacing:-.02em;color:var(--ink)}
.pf-pill{display:inline-flex;align-items:center;height:24px;padding:0 10px;border-radius:99px;border:1px solid var(--hairline);font-size:12px;font-weight:600;color:var(--body);background:#fff}
.pf-chp{display:inline-flex;align-items:center;height:24px;padding:0 9px;border-radius:7px;background:var(--hairline-soft);border:1px solid var(--hairline);font-size:12px;font-weight:600;color:var(--body)}
.pf-sub{font-size:13.5px;color:var(--body);margin-top:6px}
.pf-meta{font-size:12.5px;color:var(--muted);margin-top:4px;line-height:1.5}
.pf-acts{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto;position:relative}
.pf-cover{display:flex;align-items:center;justify-content:space-between;gap:12px;min-height:44px;padding:0 20px;background:var(--shelf);border-radius:12px 12px 0 0;font-size:12.5px;color:var(--ink);flex-wrap:wrap}
.pf-facts{display:flex;border-top:1px solid var(--hairline-soft)}
.pf-fact{flex:1 1 0;padding:14px 20px;border-left:1px solid var(--hairline-soft);min-width:0}
.pf-fact:first-child{border-left:0}
.pf-fact .k{font-size:12px;color:var(--muted);font-weight:600}
.pf-fact .v{font-size:18px;font-weight:600;color:var(--ink);margin-top:2px}
.pf-fact .s{font-size:12px;color:var(--muted);margin-top:2px}
.pf-g2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;align-items:stretch}
.pf-g2>.pf-card{height:100%;margin:0}
.pf-stack{display:flex;flex-direction:column;gap:16px}
.pf-sh{display:flex;align-items:center;gap:10px;padding:14px 20px 10px;flex-wrap:wrap}
.pf-sh h3{margin:0;font-size:15px;font-weight:600;color:var(--ink);flex:1;min-width:140px}
.pf-sh .who{font-size:12px;color:var(--muted)}
.pf-rows{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));column-gap:28px;padding:0 20px 8px;margin:0}
.pf-rows.c3{grid-template-columns:repeat(3,minmax(0,1fr))}.pf-rows.c4{grid-template-columns:repeat(4,minmax(0,1fr))}
.pf-r{padding:9px 0;border-top:1px solid var(--hairline-soft);min-width:0}
.pf-r dt{font-size:12px;color:var(--muted);font-weight:600}
.pf-r dd{margin:2px 0 0;font-size:14px;color:var(--ink);overflow-wrap:anywhere}
.pf-r dd.mis{color:var(--amber-ink);font-weight:600}
.pf-r.full{grid-column:1 / -1}
.pf-li{display:flex;align-items:center;gap:12px;padding:10px 20px;min-height:56px;border-top:1px solid var(--hairline-soft);text-decoration:none;color:inherit}
.pf-li .t{flex:1;min-width:0}
.pf-li .t1{font-size:14px;color:var(--ink);font-weight:500}
.pf-li .t2{font-size:12.5px;color:var(--muted);margin-top:1px}
.pf-li .d{font-family:var(--font-mono);font-size:12px;color:var(--muted);min-width:96px}
.pf-li .wait{font-size:12.5px;color:var(--muted);white-space:nowrap}
a.pf-li:hover{background:#fbfbf9}
.pf-foot{padding:10px 20px 14px;border-top:1px solid var(--hairline-soft);font-size:12px;color:var(--muted);line-height:1.5}
.pf-note{display:flex;gap:10px;align-items:flex-start;border:1px solid var(--hairline);background:#fff;border-radius:10px;padding:12px 14px;font-size:12.5px;color:var(--body);line-height:1.5;margin:0 20px 12px}
.pf-note.edit{border-color:var(--ink)}.pf-note b{color:var(--ink)}
.pf-note .pf-ico{margin-top:1px;color:var(--muted)}
.pf-strip{display:flex;gap:10px;align-items:flex-start;padding:10px 16px;border:1px solid var(--amber-line);background:var(--amber-tint);border-radius:10px;font-size:13px;color:var(--amber-ink);line-height:1.45}
.pf-strip b{font-weight:700}.pf-strip .pf-ico{margin-top:1px}
.pf-need{border-color:var(--amber-line);overflow:hidden}
.pf-need .pf-sh{background:var(--amber-tint)}
.pf-need .pf-sh h3,.pf-need .pf-sh .ic{color:var(--amber-ink)}
.pf-need .pf-lst{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}
.pf-ed{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px 16px;padding:4px 20px 16px}
.pf-ed .pf-f{min-width:0}
.pf-f label{display:flex;align-items:center;min-height:22px;font-size:12px;font-weight:600;color:var(--muted);margin-bottom:4px}
.pf-f input:not([type=checkbox]):not([type=radio]),.pf-f select,.pf-f textarea{width:100%;min-height:44px;padding:0 12px;border:1px solid var(--hairline);border-radius:10px;background:#fff;font-size:13px;color:var(--ink);outline:none}
.pf-f textarea{padding:10px 12px}
.pf-f input:focus,.pf-f select:focus,.pf-f textarea:focus{border-color:var(--ink)}
.pf-f.chg input,.pf-f.chg select,.pf-f.chg textarea{border-color:var(--ink);box-shadow:inset 3px 0 0 var(--ink)}
.pf-f .was{font-size:12px;color:var(--muted);margin-top:4px}
.pf-f .chgtag{display:inline-flex;margin-left:6px;height:20px;align-items:center;padding:0 6px;border-radius:5px;background:var(--ink);color:#fff;font-size:12px;font-weight:700}
.pf-f.bad input,.pf-f.bad select,.pf-f.bad textarea{border-color:var(--error,#b3261e)!important;box-shadow:0 0 0 1px var(--error,#b3261e)}
.pf-f .err{font-size:12px;color:var(--error,#b3261e);margin-top:4px;line-height:1.4}
.pf-f.warn select{border-color:var(--amber-line);background:var(--amber-tint)}
.pf-f .hint{display:flex;gap:6px;align-items:flex-start;font-size:12px;color:var(--amber-ink);margin-top:4px;line-height:1.4}
.pf-f.full{grid-column:1 / -1}
.pf-sticky{position:static;display:flex;align-items:center;gap:12px;flex-wrap:wrap;justify-content:space-between;padding:12px 20px;border-top:1px solid var(--hairline);background:#fff;border-radius:0 0 12px 12px}
.pf-sticky .s{font-size:13px;color:var(--ink)}.pf-sticky .s span{color:var(--muted)}
.pf-menu{position:absolute;right:0;top:48px;z-index:20;width:268px;background:#fff;border:1px solid var(--hairline);border-radius:12px;box-shadow:0 8px 24px rgba(31,30,26,.14);padding:6px}
.pf-card{padding:0;overflow:visible}
.pf-card[data-editing]{border-color:var(--ink)}
.pf-btn:focus-visible,.pf-li:focus-visible,.pf-card a:focus-visible,.pf-card button:focus-visible{outline:2px solid var(--ink);outline-offset:2px}
@media (max-width:1100px){.pf-ed{grid-template-columns:repeat(2,minmax(0,1fr))}.pf-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}.pf-fact:nth-child(3){border-left:0}.pf-fact:nth-child(n+3){border-top:1px solid var(--hairline-soft)}.pf-rows.c3,.pf-rows.c4{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:760px){
 .pf-g2{display:flex;flex-direction:column}
 .pf-hero{padding:16px}.pf-acts{margin-left:0;width:100%}.pf-btn,.pf-btn.sm{height:44px}
 .pf-find{min-height:44px;height:44px;box-sizing:border-box}.pf-nav select,[data-group-select]{min-height:44px;height:44px;box-sizing:border-box}
 main button:not(.pf-li),main .uj-btn-ghost,main .uj-btn-primary,[data-profile-back],.uj-guide-trigger{min-height:44px}
 .pf-acts>div>button{height:44px!important}
 .pf-acts.one-line{flex-wrap:nowrap}.pf-acts.one-line>*{flex:1 1 0;min-width:0}.pf-acts.one-line .pf-btn,.pf-acts.one-line>div>button{width:100%;padding:0 6px!important;font-size:12px!important;justify-content:center;white-space:normal;line-height:1.15;text-align:center;gap:4px!important}.pf-acts.one-line{gap:6px}
 .pf-fact{padding:12px 16px}
 .pf-rows,.pf-rows.c3,.pf-rows.c4{grid-template-columns:minmax(0,1fr);padding:0 16px 8px}
 .pf-sh,.pf-li,.pf-foot{padding-left:16px;padding-right:16px}
 .pf-note{margin:0 16px 12px}
 .pf-ed{grid-template-columns:minmax(0,1fr);padding:4px 16px 16px}
 .pf-sticky{padding:12px 16px}.pf-sticky .pf-btn{flex:1}
 .pf-need .pf-lst{grid-template-columns:minmax(0,1fr)}
 .pf-li .d{display:none}
 .pf-cover{padding:8px 16px}
}
</style>
<style>
.pf-nav{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.pf-tabs{display:flex;gap:2px;padding:3px;border:1px solid var(--hairline);background:var(--hairline-soft);border-radius:9px;flex-wrap:wrap}
.pf-tabs button{display:inline-flex;align-items:center;gap:6px;min-height:40px;padding:0 12px;border:0;border-radius:7px;background:transparent;font-size:13px;font-weight:500;color:var(--body);white-space:nowrap;cursor:pointer}
.pf-tabs button[aria-selected=true]{background:#fff;color:var(--ink);box-shadow:0 1px 2px rgba(31,30,26,.12)}
.pf-tabs button:focus-visible,.pf-find:focus-within{outline:2px solid var(--ink);outline-offset:2px}
.pf-tabs .n{display:inline-grid;place-items:center;min-width:20px;height:20px;padding:0 5px;border-radius:99px;background:var(--amber-tint);border:1px solid var(--amber-line);color:var(--amber-ink);font-size:12px;font-weight:700}
.pf-find{display:flex;align-items:center;gap:8px;height:44px;padding:0 12px;border:1px solid var(--hairline);border-radius:10px;background:#fff;color:var(--muted);margin-left:auto;min-width:240px;flex:0 1 292px}
.pf-find input{flex:1;min-width:0;height:42px;min-height:42px;border:0;outline:0;background:none;font:inherit;font-size:13.5px;color:var(--ink)}
@media (min-width:1400px){.pf-nav{flex-wrap:nowrap}.pf-tabs{flex-wrap:nowrap}}
@media (max-width:720px){.pf-find{margin-left:0;flex:1 1 100%;min-width:0}}
</style>
