<style>
  /* Claude usage: the "Claude Max" gauge (shared plan) and a person's usage line */
  .gauge { display: flex; align-items: center; flex-wrap: wrap; gap: 4px 14px; font-size: 12.5px; }
  .gauge[hidden] { display: none; }
  .gauge .g-title { font-weight: 700; color: var(--teal-a); }
  .gauge .g-win { display: inline-flex; align-items: center; gap: 6px; font-weight: 650; }
  .gauge .g-bar { display: inline-block; width: 64px; height: 7px; border-radius: 999px; background: var(--grey-bg); overflow: hidden; }
  .gauge .g-fill { display: block; height: 100%; border-radius: 999px; background: var(--teal-a); }
  .gauge .g-win.warn .g-label { color: var(--amber); } .gauge .g-win.warn .g-fill { background: var(--amber); }
  .gauge .g-win.high .g-label { color: var(--red); } .gauge .g-win.high .g-fill { background: var(--red); }
  .gauge .g-reset { font-weight: 400; color: var(--muted); font-size: 11.5px; }
  .gauge .g-team { color: var(--muted); font-weight: 600; }
  .gauge.compact { gap: 2px 10px; font-size: 11.5px; padding: 2px 10px; border-radius: 999px; border: 1px solid var(--line); background: var(--card); }
  .gauge.compact .g-bar { width: 36px; height: 6px; }
  .u-pct { font-weight: 700; } .u-pct.warn { color: var(--amber); } .u-pct.high { color: var(--red); }
</style>
