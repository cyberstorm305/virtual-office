// DOM pieces for Claude usage: the "Claude Max" gauge (shared plan: two small bars for the 5-hour
// and weekly windows, plus the team's tokens today) and a person's one-line usage. Used by the 3D
// header (compact), the 2D page and the senior desk tags. textContent only.
import { gaugeData, usageLine } from './usage.js';

const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };

// overall: feed.usageOverall. Hidden when there is neither a fresh shared plan nor a team total.
export function renderGauge(box, overall, nowMs, { compact = false } = {}) {
  if (!box) return;
  const g = gaugeData(overall, nowMs);
  box.hidden = !g.windows.length && !g.team;
  if (box.hidden) { box.replaceChildren(); return; }
  const parts = [];
  if (g.windows.length) parts.push(el('span', 'g-title', 'Claude Max'));
  for (const w of g.windows) {
    const win = el('span', `g-win ${w.level}`.trim());
    const bar = el('span', 'g-bar'), fill = el('span', 'g-fill');
    fill.style.width = `${Math.min(100, Math.max(0, w.left))}%`;   // the bar shows what's left
    bar.append(fill);
    win.append(el('span', 'g-label', w.label), bar);
    if (w.at) win.append(el('span', 'g-reset', compact ? `↻${w.at}` : w.reset));
    parts.push(win);
  }
  if (g.team) parts.push(el('span', 'g-team', compact ? g.team.replace(/^Team (today|yesterday): /, (m, d) => (d === 'today' ? 'Team ' : 'Team yesterday ')) : g.team));
  box.replaceChildren(...parts);
  const facts = g.windows.map((w) => `${w.label}${w.reset ? ` (${w.reset})` : ''}`);
  if (g.observedBy) facts.push(`seen on ${g.observedBy}'s Mac`);
  if (g.team) facts.push(g.team);
  box.title = (g.windows.length ? 'Claude Max plan usage: ' : '') + facts.join(' · ');
}

// A person's line into `box`: "1.2M tokens today · 5h 34% · wk 61%" (the % in amber ≥ 75, red ≥ 90).
// Returns false (and empties the box) when there is nothing to show.
export function renderUsageLine(box, usage, nowMs, shared) {
  const line = usageLine(usage, nowMs, shared);
  const parts = [];
  if (line.tokens) parts.push(el('span', 'u-tok', line.tokens));
  for (const p of line.plan) {
    if (parts.length) parts.push(document.createTextNode(' · '));
    parts.push(el('span', `u-pct ${p.level}`.trim(), p.text));
  }
  box.replaceChildren(...parts);
  box.hidden = !parts.length;
  return parts.length > 0;
}
