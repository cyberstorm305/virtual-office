import test from 'node:test';
import assert from 'node:assert/strict';
import { fmtDur, isStuck, isSlow, boardRows, trayOrder, nextInTray, clockSkew, todAt, parseTime, coffeeGap, createCueGate, STUCK_WAIT_MS, SLOW_BUSY_MS } from '../../public/js/office/triage.js';
import { createCoffee, COFFEE_SPOTS } from '../../public/js/office/coffee.js';

const NOW = 1_800_000_000_000;
const ag = (o) => ({ key: 'a', ownerId: 1, state: 'busy', offline: false, parked: false, subagents: 0, stateSince: NOW - 60000, startedAt: NOW - 60000, ...o });

test('fmtDur', () => {
  assert.equal(fmtDur(30000), '<1m');
  assert.equal(fmtDur(12 * 60000), '12m');
  assert.equal(fmtDur(3 * 3600000 + 5 * 60000), '3h 05m');
  assert.equal(fmtDur(-5), '<1m');
  assert.equal(fmtDur(NaN), '<1m');
});

test('stuck: needs attention for more than 20 minutes, not parked or offline', () => {
  assert.ok(isStuck(ag({ state: 'waiting', stateSince: NOW - STUCK_WAIT_MS - 1 }), NOW));
  assert.ok(!isStuck(ag({ state: 'waiting', stateSince: NOW - STUCK_WAIT_MS }), NOW));
  assert.ok(isStuck(ag({ state: 'idle', stateSince: NOW - 23 * 60000 }), NOW));
  assert.ok(!isStuck(ag({ state: 'waiting', parked: true, stateSince: NOW - 3600000 }), NOW));
  assert.ok(!isStuck(ag({ state: 'waiting', offline: true, stateSince: NOW - 3600000 }), NOW));
  assert.ok(!isStuck(ag({ state: 'busy', stateSince: NOW - 3600000 }), NOW));
  assert.ok(!isStuck(ag({ state: 'waiting', stateSince: null }), NOW));
});

test('slow: busy for more than 3 hours since it started', () => {
  assert.ok(isSlow(ag({ startedAt: NOW - SLOW_BUSY_MS - 1 }), NOW));
  assert.ok(!isSlow(ag({ startedAt: NOW - SLOW_BUSY_MS + 1000 }), NOW));
  assert.ok(!isSlow(ag({ state: 'waiting', startedAt: NOW - 5 * 3600000 }), NOW));
  assert.ok(!isSlow(ag({ parked: true, startedAt: NOW - 5 * 3600000 }), NOW));
});

test('whiteboard rows: needs-you, then working, then parked, then offline; flagged rows first in their group; finished left out', () => {
  const list = [
    ag({ key: 'busy-new', startedAt: NOW - 60000 }),
    ag({ key: 'busy-old', startedAt: NOW - 3600000 }),
    ag({ key: 'busy-slow', startedAt: NOW - 4 * 3600000 }),
    ag({ key: 'parked', state: 'waiting', parked: true }),
    ag({ key: 'idle', state: 'idle', stateSince: NOW - 5 * 60000 }),
    ag({ key: 'waiting-long', state: 'waiting', stateSince: NOW - 10 * 60000 }),
    ag({ key: 'blocked', state: 'blocked', stateSince: NOW - 2 * 60000 }),
    ag({ key: 'stuck', state: 'idle', stateSince: NOW - 30 * 60000 }),
    ag({ key: 'done', state: 'done' }),
    ag({ key: 'stopped', state: 'stopped' }),
    ag({ key: 'offline', state: 'busy', offline: true }),
    ag({ key: 'done-parked', state: 'done', parked: true }),
  ];
  const rows = boardRows(list, NOW);
  assert.deepEqual(rows.map((r) => r.a.key), [
    'stuck', 'waiting-long', 'idle', 'blocked',
    'busy-slow', 'busy-new', 'busy-old',
    'parked', 'done-parked',
    'offline',
  ]);
  assert.equal(rows[0].stuck, true);
  assert.equal(rows[4].slow, true);
  assert.equal(rows[1].stuck, false);
});

test('in-tray: only my non-parked, online agents that need me, longest waiting first; N wraps', () => {
  const list = [
    ag({ key: 'w1', state: 'waiting', stateSince: NOW - 5000 }),
    ag({ key: 'w2', state: 'idle', stateSince: NOW - 90000 }),
    ag({ key: 'w3', state: 'blocked', stateSince: NOW - 30000 }),
    ag({ key: 'theirs', ownerId: 2, state: 'waiting', stateSince: NOW - 999999 }),
    ag({ key: 'parked', state: 'waiting', parked: true, stateSince: NOW - 999999 }),
    ag({ key: 'off', state: 'waiting', offline: true, stateSince: NOW - 999999 }),
    ag({ key: 'busy' }),
  ];
  const order = trayOrder(list, 1);
  assert.deepEqual(order, ['w2', 'w3', 'w1']);
  assert.equal(nextInTray(order, null), 'w2');
  assert.equal(nextInTray(order, 'w2'), 'w3');
  assert.equal(nextInTray(order, 'w1'), 'w2');
  assert.equal(nextInTray(order, 'gone'), 'w2');
  assert.equal(nextInTray([], null), null);
});

test('clock skew from the feed `now`', () => {
  assert.equal(clockSkew(NOW + 5000, NOW), 5000);
  assert.equal(clockSkew(undefined, NOW), 0);
  assert.equal(clockSkew('x', NOW), 0);
});

test('time of day: ?time=HH:MM and keyframe blending', () => {
  assert.equal(parseTime('07:30'), 7.5);
  assert.equal(parseTime('23:00'), 23);
  assert.equal(parseTime('25:00'), null);
  assert.equal(parseTime('7:3'), null);
  assert.equal(parseTime(null), null);
  const theme = { hemiSky: '#ffffff', win: '#bfe3f7' };
  const noon = todAt(13, theme), night = todAt(23, theme), dawn = todAt(7.5, theme), dusk = todAt(19, theme);
  assert.equal(noon.sunK, 1); assert.equal(noon.lamp, 0); assert.equal(noon.win, '#bfe3f7'); assert.equal(noon.hemi, '#ffffff');
  assert.ok(night.sunK < 0.3 && night.lamp === 1 && night.bgK < 0.7);
  assert.equal(dawn.sun, '#ffd7a0');
  assert.equal(dusk.win, '#ff9a5a');
  const mid = todAt(6.25, theme);   // halfway from 05:00 to 07:30
  assert.ok(mid.sunK > 0.12 && mid.sunK < 0.85);
  assert.match(mid.sun, /^#[0-9a-f]{6}$/);
});

test('coffee gap is 8..15 minutes and seeded', () => {
  for (const k of ['a1', 'a2', 'a99', 'x']) for (let n = 0; n < 5; n++) {
    const g = coffeeGap(k, n);
    assert.ok(g >= 8 * 60000 && g <= 15 * 60000, `${k}:${n} ${g}`);
    assert.equal(g, coffeeGap(k, n));
  }
});

test('coffee runs: never in the first minute, max 2 at once, sip then back, state changes cancel', () => {
  const t0 = NOW;
  const c = createCoffee({ t0 });
  const desk = { x: -10, z: -1, pose: 'desk', rot: 0 };
  const far = { x: -10, z: -1 };
  const a = (key) => ag({ key });
  // first minute: nobody goes
  assert.equal(c.seatFor(a('a1'), 'desk', desk, far, t0 + 30000), desk);
  // much later all three are due, but only two go
  const late = t0 + 60 * 60000;
  const s1 = c.seatFor(a('a1'), 'desk', desk, far, late);
  const s2 = c.seatFor(a('a2'), 'desk', desk, far, late);
  const s3 = c.seatFor(a('a3'), 'desk', desk, far, late);
  assert.equal(s1.pose, 'stand'); assert.equal(s2.pose, 'stand'); assert.equal(s3, desk);
  assert.notDeepEqual([s1.x, s1.z], [s2.x, s2.z]);
  assert.ok(COFFEE_SPOTS.some((p) => p.x === s1.x && p.z === s1.z));
  // a1 arrives and sips, then goes back after 6..8 s
  const there = c.seatFor(a('a1'), 'desk', desk, { x: s1.x, z: s1.z }, late + 1000);
  assert.equal(there.sip, true);
  assert.equal(c.seatFor(a('a1'), 'desk', desk, { x: s1.x, z: s1.z }, late + 9500), desk);
  // its next run is 8..15 min away
  assert.equal(c.seatFor(a('a1'), 'desk', desk, far, late + 9500 + 60000), desk);
  // a2 stops being plain busy (needs attention): its run is cancelled
  assert.equal(c.seatFor(a('a2'), 'senior', desk, far, late + 2000), desk);
  assert.equal(c.active(), 0);
  // a lead in the meeting room never goes; offline / parked never go
  assert.equal(c.seatFor(ag({ key: 'L', subagents: 2 }), 'meeting', desk, far, late), desk);
  assert.equal(c.seatFor(ag({ key: 'o', offline: true }), 'desk', desk, far, late), desk);
  // agents that left the feed are dropped
  c.seatFor(a('a3'), 'desk', desk, far, late);
  assert.equal(c.active(), 1);
  c.prune(new Set());
  assert.equal(c.active(), 0);
});

test('?coffee=now sends one working dev straight to the machine, once', () => {
  const c = createCoffee({ t0: NOW, forceNow: true });
  const desk = { x: -10, z: -1, pose: 'desk', rot: 0 };
  const s = c.seatFor(ag({ key: 'k' }), 'desk', desk, { x: -10, z: -1 }, NOW + 1000);
  assert.equal(s.sip, true); assert.equal(s.teleport, true);
  assert.equal(c.seatFor(ag({ key: 'k2' }), 'desk', desk, { x: -10, z: -1 }, NOW + 1000), desk);
});

test('sound cue gate: once per key per 2 min, once per 20 s overall', () => {
  const gate = createCueGate({ perKeyMs: 120000, globalMs: 20000 });
  assert.equal(gate('a', 0), true);
  assert.equal(gate('b', 5000), false);      // global window
  assert.equal(gate('b', 20000), true);
  assert.equal(gate('a', 60000), false);     // a: per-key window
  assert.equal(gate('a', 120000), true);
  const ding = createCueGate({ globalMs: 10000 });
  assert.equal(ding('x', 0), true); assert.equal(ding('y', 9999), false); assert.equal(ding('y', 10000), true);
});
