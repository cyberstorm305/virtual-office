import test from 'node:test';
import assert from 'node:assert/strict';
import { fmtTokens, pctLevel, planLabel, planParts, fmtReset, usageLine, usageTitle, usageStrip, gaugeData, localDate, tokensDay, peopleGauges } from '../../public/js/office/usage.js';

// 2026-11-18 12:00 UTC
const NOW = Date.UTC(2026, 10, 18, 12, 0);
const S = NOW / 1000;
const plan = (o) => ({ fiveHourPct: 34.2, fiveHourResetsAt: S + 3.5 * 3600, sevenDayPct: 61, sevenDayResetsAt: S + 2 * 86400, observedAt: S - 60, ...o });
const tokens = (total) => ({ input: 10, output: 20, cacheRead: total - 40, cacheCreation: 10, total, date: '2026-11-18' });

test('fmtTokens', () => {
  assert.equal(fmtTokens(0), '0');
  assert.equal(fmtTokens(950), '950');
  assert.equal(fmtTokens(1000), '1k');
  assert.equal(fmtTokens(12_400), '12.4k');
  assert.equal(fmtTokens(123_456), '123k');
  assert.equal(fmtTokens(999_960), '1M');
  assert.equal(fmtTokens(1_234_567), '1.2M');
  assert.equal(fmtTokens(345_000_000), '345M');
  assert.equal(fmtTokens(2_100_000_000), '2.1B');
  assert.equal(fmtTokens(NaN), '0');
  assert.equal(fmtTokens(-5), '0');
});

test('pctLevel: amber from 75, red from 90', () => {
  assert.equal(pctLevel(74), '');
  assert.equal(pctLevel(75), 'warn');
  assert.equal(pctLevel(89), 'warn');
  assert.equal(pctLevel(90), 'high');
  assert.equal(pctLevel(100), 'high');
});

test('planLabel: both windows, one window, stale, absent', () => {
  assert.equal(planLabel(plan(), NOW), '5h 34% · wk 61%');
  assert.equal(planLabel(plan({ fiveHourPct: null }), NOW), 'wk 61%');
  assert.equal(planLabel(plan({ sevenDayPct: undefined }), NOW), '5h 34%');
  assert.equal(planLabel(plan({ fiveHourPct: null, sevenDayPct: null }), NOW), null);
  assert.equal(planLabel(plan({ observedAt: S - 12 * 3600 }), NOW), '5h 34% · wk 61%');
  assert.equal(planLabel(plan({ observedAt: S - 12 * 3600 - 1 }), NOW), null);
  assert.equal(planLabel(null, NOW), null);
  assert.deepEqual(planParts(plan({ fiveHourPct: 91 }), NOW).map((p) => p.level), ['high', '']);
});

test('fmtReset: time today, weekday this week, date later', () => {
  assert.equal(fmtReset(S + 3.5 * 3600, NOW, 'UTC'), '15:30');
  assert.equal(fmtReset(S + 2 * 86400, NOW, 'UTC'), 'Fri');
  assert.equal(fmtReset(S + 10 * 86400, NOW, 'UTC'), '28 Nov');
  assert.equal(fmtReset(null, NOW, 'UTC'), '');
});

test('usageLine: tokens plus plan, plan hidden when shared', () => {
  const u = { tokensToday: tokens(1_200_000), plan: plan() };
  assert.deepEqual(usageLine(u, NOW).tokens, '1.2M tokens today');
  assert.deepEqual(usageLine(u, NOW).plan.map((p) => p.text), ['5h 34%', 'wk 61%']);
  assert.deepEqual(usageLine(u, NOW, true).plan, []);
  assert.deepEqual(usageLine(null, NOW), { tokens: null, plan: [] });
});

test('usageTitle: full breakdown and reset times; text only', () => {
  const t = usageTitle({ tokensToday: tokens(1_200_000), plan: plan() }, NOW, false, 'UTC');
  assert.equal(t, 'Claude tokens today: 1.2M\ninput 10 · output 20 · cache read 1.2M · cache write 10\n5h 34% · 5h resets 15:30\nweekly 61% · weekly resets Fri');
  assert.equal(usageTitle({ tokensToday: tokens(1000), plan: plan() }, NOW, true, 'UTC').split('\n').length, 2);
  assert.equal(usageTitle(null, NOW), '');
});

test('usageStrip: sorted by tokens, max 6, first names, % hidden when shared', () => {
  const people = [
    { name: 'Dana Reyes', usage: { tokensToday: tokens(500_000), plan: plan({ fiveHourPct: 80 }) } },
    { name: 'Priya Shah', usage: { tokensToday: tokens(1_200_000), plan: null } },
    { name: 'Tom', usage: null },
    ...Array.from({ length: 6 }, (_, i) => ({ name: `P${i}`, usage: { tokensToday: tokens(1000 + i), plan: null } })),
  ];
  const s = usageStrip(people, NOW);
  assert.equal(s.length, 6);
  assert.deepEqual(s.slice(0, 2), [
    { name: 'Priya', total: 1_200_000, tokens: '1.2M', pct: null, level: '' },
    { name: 'Dana', total: 500_000, tokens: '500k', pct: 80, level: 'warn' },
  ]);
  assert.equal(usageStrip(people, NOW, true)[1].pct, null);
});

test('gaugeData: the shared plan with resets and the team total', () => {
  const g = gaugeData({ tokensToday: tokens(3_400_000), plan: plan({ sevenDayPct: 92, observedBy: 'Priya' }) }, NOW, 'UTC');
  assert.deepEqual(g.windows, [
    { label: '5h 66% left', short: '5h', pct: 34, left: 66, level: '', reset: 'resets 15:30', at: '15:30' },
    { label: 'wk 8% left', short: 'wk', pct: 92, left: 8, level: 'high', reset: 'resets Fri', at: 'Fri' },
  ]);
  assert.equal(g.team, 'Team today: 3.4M tokens');
  assert.equal(g.observedBy, 'Priya');
  const stale = gaugeData({ tokensToday: null, plan: plan({ observedAt: S - 13 * 3600 }) }, NOW);
  assert.deepEqual(stale, { windows: [], team: null, observedBy: '' });
});

test('a window whose reset time has passed shows 0% and no reset time', () => {
  const parts = planParts(plan({ fiveHourPct: 97, fiveHourResetsAt: S - 1 }), NOW);
  assert.deepEqual(parts.map((p) => [p.text, p.level, p.resetsAt]), [['5h 0%', '', null], ['wk 61%', '', S + 2 * 86400]]);
  assert.equal(planLabel(plan({ fiveHourPct: 97, fiveHourResetsAt: S }), NOW), '5h 0% · wk 61%');
  const g = gaugeData({ plan: plan({ sevenDayPct: 95, sevenDayResetsAt: S - 60 }) }, NOW, 'UTC');
  assert.deepEqual(g.windows[1], { label: 'wk 100% left', short: 'wk', pct: 0, left: 100, level: '', reset: '', at: '' });
});

test("yesterday's tokens are labelled as such, and left off the board strip", () => {
  assert.equal(localDate(NOW, 'UTC'), '2026-11-18');
  assert.equal(tokensDay({ date: '2026-11-18' }, NOW, 'UTC'), 'today');
  assert.equal(tokensDay({ date: '2026-11-17' }, NOW, 'UTC'), 'yesterday');
  const old = { tokensToday: { ...tokens(2_000_000), date: '2026-11-17' }, plan: null };
  assert.equal(usageLine(old, NOW, false, 'UTC').tokens, '2M tokens yesterday');
  assert.ok(usageTitle(old, NOW, false, 'UTC').startsWith('Claude tokens yesterday: 2M'));
  assert.deepEqual(usageStrip([{ name: 'Old', usage: old }, { name: 'New', usage: { tokensToday: tokens(5000) } }], NOW, false, 6, 'UTC').map((r) => r.name), ['New']);
  assert.equal(gaugeData({ tokensToday: { ...tokens(3_400_000), date: '2026-11-17' } }, NOW, 'UTC').team, 'Team yesterday: 3.4M tokens');
});

test('peopleGauges: one set of bars per person, least left first, people without a plan left out', () => {
  const ppl = [
    { name: 'Dana Reyes', usage: { plan: plan({ fiveHourPct: 34, sevenDayPct: 61 }) } },
    { name: 'Priya Shah', usage: { plan: plan({ fiveHourPct: 90, sevenDayPct: 20 }) } },
    { name: 'Tom Becker', usage: { tokensToday: tokens(1000) } },
  ];
  const g = peopleGauges(ppl, NOW, 'UTC');
  assert.deepEqual(g.map((p) => p.name), ['Priya', 'Dana']);
  assert.deepEqual(g[0].windows.map((w) => [w.short, w.left, w.level]), [['5h', 10, 'high'], ['wk', 80, '']]);
  assert.equal(peopleGauges(ppl, NOW, 'UTC', 1).length, 1);
});
