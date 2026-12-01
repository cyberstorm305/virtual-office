import test from 'node:test';
import assert from 'node:assert/strict';
import {
  seniorDeskPosition, seniorStandingSpot, planDevFloor, deskPosition, sofaSeat, meetingSeat,
  SOFA_CAPACITY, BREAK_CAPACITY,
} from '../../public/js/office/layout.js';

const dist = (a, b) => Math.hypot(a.x - b.x, a.z - b.z);
const within = (p, x, z) => p.x >= x[0] && p.x <= x[1] && p.z >= z[0] && p.z <= z[1];

function allDesks(counts) {
  const plan = planDevFloor(counts);
  const out = [];
  counts.forEach((c, o) => { const p = plan.pods[o]; for (let s = 0; s < p.cols * p.rows; s++) out.push({ ...deskPosition(plan, o, s), o, s }); });
  return { plan, out };
}

function checkDesks(counts) {
  const { plan, out } = allDesks(counts);
  for (let i = 0; i < out.length; i++) for (let j = i + 1; j < out.length; j++) assert.ok(dist(out[i], out[j]) >= 1.6, `${out[i].o}.${out[i].s} / ${out[j].o}.${out[j].s}`);
  for (const d of out) {
    // body 1.4 x 0.8: inside x -14.5..2.5, at least 0.3 below the senior strip (z <= 2.7), above zMin
    assert.ok(d.x - 0.7 >= -14.5 && d.x + 0.7 <= 2.5, `x ${d.x}`);
    assert.ok(d.z + 0.4 <= 2.7 && d.z - 0.4 >= plan.zMin, `z ${d.z}`);
  }
  return plan;
}

test('12 people x 12 agents: unique desks, 1.6+ pitch, inside the plan bounds', () => {
  const plan = checkDesks(Array(12).fill(12));
  assert.ok(plan.zMin < -10);
});
test('3 people with [1, 20, 2] agents: taller pod for the busy one', () => {
  const plan = checkDesks([1, 20, 2]);
  assert.equal(plan.pods[1].rows, 10);
  assert.equal(plan.pods[0].rows, 2);
});
test('a small team stays inside the base floor', () => {
  assert.ok(planDevFloor([3, 3]).zMin >= -10);
});
test('deskPosition rejects slots outside the pod', () => {
  const plan = planDevFloor([2]);
  assert.throws(() => deskPosition(plan, 0, 4), RangeError);
  assert.throws(() => deskPosition(plan, 3, 0), RangeError);
});

const inExec = (s, d) => Math.abs(s.x - d.x) < 1.3 + 0.3 && Math.abs(s.z - d.z) < 0.7 + 0.3;
function checkQueues(owners, perOwner) {
  const desks = Array.from({ length: owners }, (_, o) => seniorDeskPosition(o));
  const spots = [];
  for (let o = 0; o < owners; o++) for (let i = 0; i < perOwner; i++) spots.push({ o, i, ...seniorStandingSpot(o, i) });
  for (const s of spots) {
    assert.ok(!s.overflow, `overflow ${s.o}/${s.i}`);
    assert.ok(desks.every((d) => !inExec(s, d)), `inside a desk ${s.o}/${s.i}`);
    assert.ok(s.x >= -15 && s.x <= 15 && s.z >= 1 && s.z <= 10);
  }
  for (let i = 0; i < spots.length; i++) for (let j = i + 1; j < spots.length; j++) assert.ok(dist(spots[i], spots[j]) >= 0.85 - 1e-9, `${spots[i].o}.${spots[i].i} / ${spots[j].o}.${spots[j].i}`);
}

test('12 senior desks fit the strip with 0.8+ clearance between 2.6-wide desks', () => {
  const ds = Array.from({ length: 12 }, (_, i) => seniorDeskPosition(i));
  for (const d of ds) assert.ok(d.x - 1.3 >= -14 && d.x + 1.3 <= 14 && d.z >= 3 && d.z <= 10);
  for (let i = 0; i < ds.length; i++) for (let j = i + 1; j < ds.length; j++) {
    const gapX = Math.abs(ds[i].x - ds[j].x) - 2.6, gapZ = Math.abs(ds[i].z - ds[j].z) - 1.4;
    assert.ok(gapX >= 0.8 || gapZ >= 0.8, `${i}/${j}`);
  }
});
test('queues: 12 owners x 8 waiting never overlap each other or a desk', () => checkQueues(12, 8));
test('queues: 1 owner x 20 waiting', () => checkQueues(1, 20));
test('spot 0 is exactly 1.1 in front of the desk; past capacity overflows stably', () => {
  for (const o of [0, 3, 9]) assert.ok(Math.abs(seniorStandingSpot(o, 0).z - (seniorDeskPosition(o).z - 1.1)) < 1e-9);
  const a = seniorStandingSpot(0, 20), b = seniorStandingSpot(0, 35);
  assert.equal(a.overflow, true); assert.deepEqual(a, b);
  assert.equal(seniorStandingSpot(9, 8).overflow, true);
});

test('meeting seats stay inside the room, apart, clear of the partition', () => {
  const all = [];
  for (let l = 0; l < 4; l++) for (let s = 0; s <= 4; s++) all.push(meetingSeat(l, s));
  for (const p of all) { assert.ok(within(p, [3, 15], [-10, -4])); assert.ok(p.z <= -4.5); }
  for (let i = 0; i < all.length; i++) for (let j = i + 1; j < all.length; j++) assert.ok(dist(all[i], all[j]) >= 0.9, `${i}/${j}`);
});
test('meetingSeat throws RangeError outside 0..3 / 0..4', () => {
  for (const [l, s] of [[-1, 0], [4, 0], [0, -1], [0, 5], [0.5, 0], [0, NaN]]) assert.throws(() => meetingSeat(l, s), RangeError);
});

test('break room: 30 and 40 finished agents get unique spots; overflow flagged past capacity', () => {
  for (const n of [30, 40]) {
    const seats = Array.from({ length: n }, (_, i) => sofaSeat(i));
    const real = seats.filter((s) => !s.overflow);
    assert.equal(real.length, Math.min(n, BREAK_CAPACITY));
    real.forEach((p) => assert.ok(within(p, [3, 15], [-4, 3])));
    for (let i = 0; i < real.length; i++) for (let j = i + 1; j < real.length; j++) assert.ok(dist(real[i], real[j]) >= 0.85 - 1e-9, `${i}/${j}`);
  }
  assert.ok(BREAK_CAPACITY > SOFA_CAPACITY);
  assert.equal(sofaSeat(BREAK_CAPACITY).overflow, true);
  assert.equal(sofaSeat(0).pose, 'sofa'); assert.equal(sofaSeat(SOFA_CAPACITY).pose, 'stand');
});
