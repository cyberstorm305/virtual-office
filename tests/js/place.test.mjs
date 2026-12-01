import test from 'node:test';
import assert from 'node:assert/strict';
import { placeAll } from '../../public/js/office/state.js';
import { deskPosition, planDevFloor, seniorStandingSpot, MEETING_TABLES } from '../../public/js/office/layout.js';

const people = [{ id: 1, order: 0, name: 'A' }, { id: 2, order: 1, name: 'B' }];
const ag = (key, o) => ({ key, ownerId: 1, state: 'busy', desk: 0, subagents: 0, offline: false, parked: false, ...o });

test('every desk target comes from one shared plan sized for all agents', () => {
  const agents = [ag('a1', { desk: 0 }), ag('a2', { desk: 9 }), ag('a3', { ownerId: 2, desk: 1 })];
  const { plan, targets } = placeAll(people, agents);
  assert.deepEqual(plan, planDevFloor([10, 2]));
  const t = targets.get('a3');
  assert.deepEqual({ x: t.x, z: t.z }, deskPosition(plan, 1, 1));
  assert.ok(plan.zMin <= -10);
});

test('waiting queues are per owner, most urgent first', () => {
  const agents = [ag('a1', { state: 'idle' }), ag('a2', { state: 'waiting' }), ag('a3', { ownerId: 2, state: 'blocked' })];
  const { targets } = placeAll(people, agents);
  const at = (k) => ({ x: targets.get(k).x, z: targets.get(k).z });
  assert.deepEqual(at('a2'), seniorStandingSpot(0, 0));
  assert.deepEqual(at('a1'), seniorStandingSpot(0, 1));
  assert.deepEqual(at('a3'), seniorStandingSpot(1, 0));
});

test('meeting tables are stable per lead and freed when it stops leading', () => {
  const tables = new Map();
  const lead = (k) => ag(k, { subagents: 2 });
  placeAll(people, [lead('a1'), lead('a2')], tables);
  assert.deepEqual([...tables], [['a1', 0], ['a2', 1]]);
  const r = placeAll(people, [lead('a2'), lead('a3')], tables);
  assert.equal(tables.get('a2'), 1);
  assert.equal(tables.get('a3'), 0);
  assert.ok(!tables.has('a1'));
  assert.equal(r.targets.get('a2').zone, 'meeting');
  assert.equal(r.targets.get('a2').table, 1);
  const many = Array.from({ length: MEETING_TABLES + 1 }, (_, i) => lead('m' + i));
  assert.equal(placeAll(people, many, new Map()).targets.get('m' + MEETING_TABLES).zone, 'desk');
});

test('parked agents take the first sofa seats; overflow is counted, not stacked', () => {
  const { targets } = placeAll(people, [ag('a1', { state: 'done' }), ag('a2', { state: 'waiting', parked: true })]);
  assert.equal(targets.get('a2').zone, 'sofa');
  assert.ok(targets.get('a2').x < targets.get('a1').x);
  const crowd = Array.from({ length: 30 }, (_, i) => ag('w' + i, { state: 'waiting', ownerId: 2 }));
  assert.equal(placeAll(people, crowd).seniorOverflow.get(2), 10);
  const lots = Array.from({ length: 200 }, (_, i) => ag('d' + i, { state: 'done' }));
  assert.ok(placeAll(people, lots).breakOverflow > 0);
});

test('offline agents stay at their desk and never queue', () => {
  const { targets, seniorOverflow } = placeAll(people, [ag('a1', { state: 'waiting', offline: true })]);
  assert.equal(targets.get('a1').zone, 'desk');
  assert.equal(seniorOverflow.size, 0);
});
