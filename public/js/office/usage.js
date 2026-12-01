// Claude usage on the board, as words: tokens today ("1.2M") and plan usage % ("5h 34% · wk 61%").
// Pure functions shared by the 3D and 2D pages. Plan readings (epoch seconds) older than 12 h are
// ignored. `shared` (feed.sharedPlan): the team shares one Claude plan, so the % is shown once in
// the "Claude Max" gauge and not per person.
const PLAN_MAX_AGE_MS = 12 * 3600 * 1000;
const WINDOWS = [['fiveHour', '5h', '5h'], ['sevenDay', 'wk', 'weekly']];

export function fmtTokens(n) {
  if (!Number.isFinite(n) || n < 0) return '0';
  const unit = (v, s) => `${v < 100 ? (Math.round(v * 10) / 10).toString() : Math.round(v)}${s}`;
  if (n < 1000) return String(Math.round(n));
  if (n < 999_950) return unit(n / 1e3, 'k');
  if (n < 999_950_000) return unit(n / 1e6, 'M');
  return unit(n / 1e9, 'B');
}

// '' under 75 %, 'warn' (amber) from 75, 'high' (red) from 90.
export const pctLevel = (pct) => (pct >= 90 ? 'high' : pct >= 75 ? 'warn' : '');

const fresh = (plan, nowMs) => !!plan && Number.isFinite(plan.observedAt) && nowMs - plan.observedAt * 1000 <= PLAN_MAX_AGE_MS;

// When a window resets: the time today ("15:40"), else the weekday ("Fri"), else the date ("21 Nov").
export function fmtReset(epochS, nowMs, timeZone) {
  if (!Number.isFinite(epochS)) return '';
  const at = new Date(epochS * 1000), now = new Date(nowMs), tz = timeZone ? { timeZone } : {};
  const day = (d) => d.toLocaleDateString('en-GB', { ...tz, year: 'numeric', month: '2-digit', day: '2-digit' });
  if (day(at) === day(now)) return at.toLocaleTimeString('en-GB', { ...tz, hour: '2-digit', minute: '2-digit' });
  if (epochS * 1000 - nowMs < 6 * 86400_000) return at.toLocaleDateString('en-GB', { ...tz, weekday: 'short' });
  return at.toLocaleDateString('en-GB', { ...tz, day: 'numeric', month: 'short' });
}

// The plan's windows that are present: [{ key, short, long, pct, text: '5h 34%', level, resetsAt }].
// A window whose reset time has passed is back at 0 % with no reset time.
export function planParts(plan, nowMs) {
  if (!fresh(plan, nowMs)) return [];
  const out = [];
  for (const [key, short, long] of WINDOWS) {
    const pct = plan[`${key}Pct`];
    if (!Number.isFinite(pct)) continue;
    const at = plan[`${key}ResetsAt`], reset = Number.isFinite(at) && at * 1000 <= nowMs;
    const p = reset ? 0 : Math.round(pct);
    out.push({ key, short, long, pct: p, text: `${short} ${p}%`, level: pctLevel(p), resetsAt: reset || !Number.isFinite(at) ? null : at });
  }
  return out;
}

// The viewer's local date as YYYY-MM-DD.
export const localDate = (nowMs, timeZone) => new Date(nowMs).toLocaleDateString('en-CA', { ...(timeZone ? { timeZone } : {}), year: 'numeric', month: '2-digit', day: '2-digit' });

// 'today', or 'yesterday' when the count is from before the viewer's local date (a Mac that hasn't
// reported since midnight).
export const tokensDay = (tokens, nowMs, timeZone) => (tokens?.date && tokens.date < localDate(nowMs, timeZone) ? 'yesterday' : 'today');

// "5h 34% · wk 61%", or null when the plan is missing, stale or has no window.
export function planLabel(plan, nowMs) {
  const parts = planParts(plan, nowMs);
  return parts.length ? parts.map((p) => p.text).join(' · ') : null;
}

// One person's line: { tokens: '1.2M tokens today' | null, plan: planParts (none when shared) }.
export function usageLine(usage, nowMs, shared = false, timeZone) {
  const total = usage?.tokensToday?.total;
  return {
    tokens: Number.isFinite(total) ? `${fmtTokens(total)} tokens ${tokensDay(usage.tokensToday, nowMs, timeZone)}` : null,
    plan: shared ? [] : planParts(usage?.plan, nowMs),
  };
}

// The full breakdown for a hover title or panel, one fact per line.
export function usageTitle(usage, nowMs, shared = false, timeZone) {
  const lines = [];
  const t = usage?.tokensToday;
  if (t && Number.isFinite(t.total)) {
    lines.push(`Claude tokens ${tokensDay(t, nowMs, timeZone)}: ${fmtTokens(t.total)}`);
    lines.push(`input ${fmtTokens(t.input)} · output ${fmtTokens(t.output)} · cache read ${fmtTokens(t.cacheRead)} · cache write ${fmtTokens(t.cacheCreation)}`);
  }
  if (!shared) {
    for (const p of planParts(usage?.plan, nowMs)) {
      const r = fmtReset(p.resetsAt, nowMs, timeZone);
      lines.push(`${p.long} ${p.pct}%${r ? ` · ${p.long} resets ${r}` : ''}`);
    }
  }
  return lines.join('\n');
}

// Whiteboard strip: up to `max` people by tokens today (desc): [{ name (first), tokens, pct, level }].
// pct is the 5-hour (else weekly) % — left out when the plan is shared. Yesterday's counts are left out.
export function usageStrip(people, nowMs, shared = false, max = 6, timeZone) {
  const rows = [];
  for (const p of people || []) {
    const t = p.usage?.tokensToday, total = t && tokensDay(t, nowMs, timeZone) === 'today' ? t.total : NaN;
    const parts = shared ? [] : planParts(p.usage?.plan, nowMs);
    if (!Number.isFinite(total) && !parts.length) continue;
    rows.push({
      name: String(p.name || '').trim().split(/\s+/)[0], total: Number.isFinite(total) ? total : 0,
      tokens: fmtTokens(Number.isFinite(total) ? total : 0), pct: parts[0]?.pct ?? null, level: parts[0]?.level ?? '',
    });
  }
  return rows.sort((a, b) => b.total - a.total).slice(0, max);
}

// The "Claude Max" gauge: { windows: [{ label: '5h 34%', short, pct, level, reset: 'resets 15:40', at: '15:40' }], team, observedBy }.
// windows is empty when there is no fresh shared plan; team is null when nobody reported tokens.
export function gaugeData(overall, nowMs, timeZone) {
  const windows = planParts(overall?.plan, nowMs).map((p) => {
    const r = fmtReset(p.resetsAt, nowMs, timeZone);
    // The team gauge reads as what's LEFT (people want to know what's left); level still follows usage.
    const left = Math.max(0, 100 - p.pct);
    return { label: `${p.short} ${left}% left`, short: p.short, pct: p.pct, left, level: p.level, reset: r ? `resets ${r}` : '', at: r };
  });
  const total = overall?.tokensToday?.total;
  return {
    windows,
    team: Number.isFinite(total) ? `Team ${tokensDay(overall.tokensToday, nowMs, timeZone)}: ${fmtTokens(total)} tokens` : null,
    observedBy: windows.length ? String(overall.plan.observedBy || '') : '',
  };
}

// Per-person plan bars for the whiteboard (each person has their own Claude Max account; shown to the
// whole team for transparency): [{ name (first), windows: [{ short, pct, left, level, at }] }], the person
// with the least left first, at most `max`. People with no fresh plan reading are left out.
export function peopleGauges(people, nowMs, timeZone, max = 6) {
  const out = [];
  for (const p of people || []) {
    const windows = planParts(p.usage?.plan, nowMs).map((w) => ({
      short: w.short, pct: w.pct, left: Math.max(0, 100 - w.pct), level: w.level, at: fmtReset(w.resetsAt, nowMs, timeZone) || '',
    }));
    if (windows.length) out.push({ name: String(p.name || '').trim().split(/\s+/)[0], windows });
  }
  const least = (g) => Math.min(...g.windows.map((w) => w.left));
  return out.sort((a, b) => least(a) - least(b)).slice(0, max);
}
