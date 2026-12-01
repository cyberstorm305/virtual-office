import test from 'node:test';
import assert from 'node:assert/strict';
import { targetFor, needsAttention, notificationsFor, tagLabel, leadChip, fmtAge, slotCountsFor } from '../../public/js/office/state.js';
import { seniorDeskPosition, planDevFloor } from '../../public/js/office/layout.js';

const P = [{ id: 3, order: 1, name: 'Sam' }];
const base = { ownerId: 3, offline: false, desk: 2, subagents: 0 };

test("waiting agent walks to its owner's senior desk", () => {
  const t = targetFor({ ...base, state: 'waiting' }, P, 0, 0);
  assert.equal(t.zone, 'senior'); assert.equal(t.pose, 'stand');
  assert.ok(Math.abs(t.z - (seniorDeskPosition(1).z - 1.1)) < 0.01);
});
test('routing priority', () => {
  assert.equal(targetFor({ ...base, state: 'busy', subagents: 2 }, P, 0, 0).zone, 'meeting');
  assert.equal(targetFor({ ...base, state: 'busy', subagents: 2 }, P, 0, 0, 4).zone, 'desk');
  assert.equal(targetFor({ ...base, state: 'busy' }, P, 0, 0).zone, 'desk');
  assert.equal(targetFor({ ...base, state: 'waiting', subagents: 2 }, P, 0, 0).zone, 'senior');
  assert.equal(targetFor({ ...base, state: 'waiting', offline: true }, P, 0, 0).zone, 'desk');
  assert.equal(targetFor({ ...base, state: 'waiting', parked: true }, P, 0, 0).zone, 'sofa');
  for (const s of ['done', 'stopped', 'unknown']) assert.equal(targetFor({ ...base, state: s }, P, 0, 0).zone, 'sofa');
});
test('needsAttention', () => {
  for (const s of ['waiting', 'blocked', 'idle']) assert.ok(needsAttention(s));
  for (const s of ['busy', 'done', 'stopped', 'unknown']) assert.ok(!needsAttention(s));
});
test('only my own agents notify, once, never on first load', () => {
  const a = (o) => ({ key: 'a1', ownerId: 3, name: 'x', mine: true, offline: false, parked: false, state: 'waiting', ...o });
  assert.deepEqual(notificationsFor(new Map(), [a()], 3, { first: true }), []);
  assert.deepEqual(notificationsFor(new Map([['a1', 'busy']]), [a()], 3, { first: true }), []);
  const prev = new Map([['a1', 'busy']]);
  assert.equal(notificationsFor(prev, [a()], 3).length, 1);
  assert.equal(notificationsFor(prev, [a()], 3).length, 0); // already waiting
  assert.equal(notificationsFor(new Map([['a1', 'busy']]), [a({ mine: false })], 3).length, 0);
  assert.equal(notificationsFor(new Map([['a1', 'busy']]), [a({ offline: true })], 3).length, 0);
  assert.equal(notificationsFor(new Map([['a1', 'busy']]), [a({ parked: true })], 3).length, 0);
  assert.equal(notificationsFor(new Map([['a1', 'busy']]), [a({ state: 'done' })], 3).length, 0);
});
test('notifications: new agent that needs you notifies, gone agents are pruned', () => {
  const a = (o) => ({ key: 'a2', ownerId: 3, name: 'y', mine: true, offline: false, parked: false, state: 'blocked', ...o });
  const prev = new Map([['a1', 'busy'], ['a9', 'busy']]);
  assert.equal(notificationsFor(prev, [a(), { ...a({ key: 'a1', state: 'busy' }) }], 3).length, 1);
  assert.deepEqual([...prev.keys()].sort(), ['a1', 'a2']);
  assert.equal(notificationsFor(prev, [a({ key: 'a3', state: 'busy' })], 3).length, 0); // new but busy
});
test('notifications: an office empty at load still notifies the first agent that needs me', () => {
  const a = (o) => ({ key: 'a1', ownerId: 3, name: 'x', mine: true, offline: false, parked: false, state: 'waiting', ...o });
  const prev = new Map();
  assert.deepEqual(notificationsFor(prev, [], 3, { first: true }), []);   // first poll: nobody here
  assert.equal(prev.size, 0);
  const notes = notificationsFor(prev, [a()], 3);                          // next poll: arrives needing me
  assert.equal(notes.length, 1);
  assert.equal(notes[0].tag, 'a1:waiting');
  assert.equal(notificationsFor(prev, [], 3).length, 0);                   // leaves: map empties again
  assert.equal(notificationsFor(prev, [a({ state: 'blocked' })], 3).length, 1); // and still notifies
});
test('desk targets use the shared plan', () => {
  const people = [{ id: 3, order: 0, name: 'Sam' }];
  const plan = planDevFloor(slotCountsFor(people, [{ ownerId: 3, desk: 11 }]));
  const t = targetFor({ ...base, state: 'busy', desk: 11 }, people, 0, 0, 0, plan);
  assert.equal(t.zone, 'desk');
  assert.ok(t.z < -3);
});
test('tagLabel keeps HTML as text and truncates', () => {
  assert.equal(tagLabel({ ownerId: 1, name: '<img src=x onerror=alert(1)>' }, [{ id: 1, name: 'Sam' }]), 'Sam · <img src=x onerror=alert(1)>');
  const t = tagLabel({ ownerId: 1, name: 'x'.repeat(100) }, [{ id: 1, name: 'Sam' }]);
  assert.ok(t.endsWith('…')); assert.equal(t.length, 40);
});
test('leadChip', () => {
  assert.equal(leadChip({ subagents: 3 }), 'leading 3');
  assert.equal(leadChip({ subagents: 0 }), '');
});
test('fmtAge formats', () => {
  assert.equal(fmtAge(59000), 'just now');
  assert.equal(fmtAge(4 * 60000 + 5000), '4m');
  assert.equal(fmtAge((2 * 60 + 14) * 60000), '2h14m');
  for (const bad of [NaN, -5, Infinity, undefined]) assert.equal(fmtAge(bad), 'just now');
});
