// Pure triage and ambience rules (no DOM, no Three.js): stuck / slow detection, whiteboard row
// order, the in-tray order for N, server-clock skew, time-of-day keyframes and coffee timing.
// Times are server-clock milliseconds: callers pass `now` = Date.now() + clockSkew(...).
import { needsAttention } from './state.js';

export const STUCK_WAIT_MS = 20 * 60000;      // needs attention this long: cobweb + red chip ring + ⚠
export const SLOW_BUSY_MS = 3 * 3600000;      // busy this long since it started: 🐢

export function hash(str) { let h = 2166136261; for (const c of String(str)) { h ^= c.charCodeAt(0); h = Math.imul(h, 16777619); } return h >>> 0; }

export function fmtDur(ms) {
  if (!Number.isFinite(ms) || ms < 60000) return '<1m';
  const m = Math.floor(ms / 60000);
  return m < 60 ? `${m}m` : `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
}

const live = (a) => !a.offline && !a.parked;
export const isStuck = (a, now) => live(a) && needsAttention(a.state) && Number.isFinite(a.stateSince) && now - a.stateSince > STUCK_WAIT_MS;
export const isSlow = (a, now) => live(a) && a.state === 'busy' && Number.isFinite(a.startedAt) && now - a.startedAt > SLOW_BUSY_MS;

// Whiteboard rows: agents that aren't finished. Needs-you first (longest waiting first), then
// working (newest first), then parked, then offline; ⚠ (stuck or slow) rows lead their group.
export function boardRows(agents, now) {
  const rank = (a) => (a.offline ? 3 : a.parked ? 2 : needsAttention(a.state) ? 0 : a.state === 'busy' ? 1 : 9);
  return agents
    .map((a, i) => ({ a, i, rank: rank(a), stuck: isStuck(a, now), slow: isSlow(a, now) }))
    .filter((r) => r.rank < 9)
    .sort((x, y) => x.rank - y.rank
      || (y.stuck || y.slow) - (x.stuck || x.slow)
      || (x.rank === 0 ? (x.a.stateSince ?? 0) - (y.a.stateSince ?? 0) : x.rank === 1 ? (y.a.startedAt ?? 0) - (x.a.startedAt ?? 0) : 0)
      || x.i - y.i);
}

// My agents waiting on me (the in-tray): not parked, Mac online, longest waiting first.
export function trayOrder(agents, meId) {
  return agents
    .filter((a) => a.ownerId === meId && live(a) && needsAttention(a.state))
    .sort((x, y) => (x.stateSince ?? 0) - (y.stateSince ?? 0) || String(x.key).localeCompare(String(y.key)))
    .map((a) => a.key);
}
// N: the one after the open panel's agent, wrapping; the first when nothing (or a non-tray agent) is open.
export function nextInTray(order, currentKey) {
  if (!order.length) return null;
  return order[(order.indexOf(currentKey) + 1) % order.length];
}

export const clockSkew = (serverNow, clientNow) => (Number.isFinite(serverNow) ? serverNow - clientNow : 0);

// ---- time of day (viewer's clock or ?time=HH:MM)
export function parseTime(q) {
  const m = /^(\d{2}):(\d{2})$/.exec(q || '');
  if (!m || +m[1] > 23 || +m[2] > 59) return null;
  return +m[1] + +m[2] / 60;
}
// sunK / hemiK scale the theme's base intensities; win = window glass; lamp 0..1 (desk lamps, exec lamps)
const TOD = [
  { h: 0, sun: '#7f93d8', sunK: 0.12, hemi: '#5468a6', hemiK: 0.38, bgK: 0.55, win: '#0b1630', lamp: 1 },
  { h: 5, sun: '#7f93d8', sunK: 0.12, hemi: '#5468a6', hemiK: 0.38, bgK: 0.55, win: '#0b1630', lamp: 1 },
  { h: 7.5, sun: '#ffd7a0', sunK: 0.85, hemi: '#ffe6c8', hemiK: 0.95, bgK: 0.95, win: '#ffd9a8', lamp: 0.25 },
  { h: 13, sun: '#fff6e8', sunK: 1, hemi: null, hemiK: 1, bgK: 1, win: null, lamp: 0 },
  { h: 17, sun: '#fff6e8', sunK: 1, hemi: null, hemiK: 1, bgK: 1, win: null, lamp: 0 },
  { h: 19, sun: '#ff9a5a', sunK: 0.8, hemi: '#ff9f7a', hemiK: 0.78, bgK: 0.85, win: '#ff9a5a', lamp: 0.55 },
  { h: 21, sun: '#6f86d8', sunK: 0.3, hemi: '#6f7fb8', hemiK: 0.5, bgK: 0.65, win: '#14244a', lamp: 1 },
  { h: 24, sun: '#7f93d8', sunK: 0.12, hemi: '#5468a6', hemiK: 0.38, bgK: 0.55, win: '#0b1630', lamp: 1 },
];
const rgb = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
const mixHex = (a, b, f) => '#' + rgb(a).map((v, i) => Math.round(v + (rgb(b)[i] - v) * f).toString(16).padStart(2, '0')).join('');
// theme: { hemiSky, win } for daytime; returns colours as #rrggbb and plain numbers.
export function todAt(hour, theme) {
  const hr = Math.max(0, Math.min(23.999, hour));
  let i = 0; while (i < TOD.length - 2 && hr >= TOD[i + 1].h) i++;
  const a = TOD[i], b = TOD[i + 1], f = Math.max(0, Math.min(1, (hr - a.h) / (b.h - a.h)));
  const L = (x, y) => x + (y - x) * f, C = (x, y) => mixHex(x, y, f);
  const hemiA = a.hemi || theme.hemiSky, hemiB = b.hemi || theme.hemiSky, winA = a.win || theme.win, winB = b.win || theme.win;
  return { sun: C(a.sun, b.sun), sunK: L(a.sunK, b.sunK), hemi: C(hemiA, hemiB), hemiK: L(a.hemiK, b.hemiK), bgK: L(a.bgK, b.bgK), win: C(winA, winB), lamp: L(a.lamp, b.lamp) };
}

// ---- coffee runs: seeded gap between runs per agent, 8..15 min
export const coffeeGap = (key, n) => (8 + (hash(`${key}:${n}`) % 7000) / 1000) * 60000;

// ---- sound cue throttling: at most once per key every perKeyMs and once every globalMs overall
export function createCueGate({ perKeyMs = 0, globalMs = 0 }) {
  let last = -Infinity; const byKey = new Map();
  return (key, now) => {
    if (now - last < globalMs || now - (byKey.get(key) ?? -Infinity) < perKeyMs) return false;
    last = now; byKey.set(key, now);
    if (byKey.size > 500) byKey.clear();   // bounded; old entries are long past perKeyMs anyway
    return true;
  };
}
