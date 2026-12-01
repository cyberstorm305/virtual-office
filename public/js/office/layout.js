// Pure world-layout helpers for the shared office. World units; office spans
// x -15..15, z -10..10. No DOM, no Three.js.

export const BOUNDS = { x: [-15, 15], z: [-10, 10] };
export const SENIOR_STRIP = { x: [-14, 14], z: [3, 10] };
// Dev floor: x -15..3, front edge z 3; its back wall is planDevFloor(...).zMin (at most -10).
// Meeting and break rooms keep z -10..3; only the area behind the dev floor moves with zMin.
export const DEV_FLOOR = { x: [-15, 3], zFront: 3 };
export const MEETING_ROOM = { x: [3, 15], z: [-10, -4] };
export const BREAK_ROOM = { x: [3, 15], z: [-4, 3] };

// ---- senior (executive) desks: ~2.6 wide, 0.9 clearance between desks
export const SENIOR_DESK_WIDTH = 2.6;
const SENIOR_PITCH = 3.5;
const SENIOR_X0 = -12;
const SENIOR_PER_ROW = 8; // -12 .. 12.5
const SENIOR_ROWS_Z = [5.5, 8.8, 3.3];

export function seniorDeskPosition(order) {
  const o = Math.max(0, order | 0);
  const row = Math.floor(o / SENIOR_PER_ROW) % SENIOR_ROWS_Z.length;
  return { x: SENIOR_X0 + (o % SENIOR_PER_ROW) * SENIOR_PITCH, z: SENIOR_ROWS_Z[row] };
}

// Standing queue for waiting agents, in front of (toward -z) the owner's desk.
// Spots sit on a 0.85 grid inside the owner's 3.5-wide lane: 4 per row, rows 0.85 apart,
// spot 0 exactly 1.1 in front of the desk. Front-row owners get 5 rows (20 spots, down to
// z = 1.0, in the aisle in front of the dev floor). Back-row owners only have the aisle line between the two
// desk rows (8 spots: 7.7 and 6.85); a third row (owners 16+) has no queue room (capacity 0). Past capacity the result
// carries overflow: true and a stable position (the last spot) so the scene can show "+N".
export const EXEC_DESK = { w: 2.6, d: 1.4, margin: 0.3 };
const LANE_X = [0.425, -0.425, 1.275, -1.275];
const QUEUE_PITCH = 0.85;
export function seniorQueueCapacity(order) {
  const row = Math.floor(Math.max(0, order | 0) / SENIOR_PER_ROW);
  return row === 0 ? 20 : row === 1 ? 8 : 0;
}
export function seniorStandingSpot(order, i) {
  const d = seniorDeskPosition(order);
  const cap = seniorQueueCapacity(order);
  const k = Math.max(0, i | 0);
  const j = Math.max(0, Math.min(k, cap - 1));
  const spot = { x: d.x + LANE_X[j % 4], z: d.z - 1.1 - QUEUE_PITCH * Math.floor(j / 4) };
  return k >= cap ? { ...spot, overflow: true } : spot;
}

// ---- dev floor: one pod per person (2 desk columns x rows), planned from desk counts.
// slotCounts[order] = desks needed (highest desk index + 1). Pods fill left to right and wrap
// to pod rows further back (more negative z), so the floor grows past z -10 when needed.
// Pod x,z is its first desk centre; later desk rows go toward -z. Desk bodies are ~1.4 x 0.8.
export const DEV_FRONT_Z = -0.3;  // front dev desk row: bodies end at 0.1, leaving the front aisle to the senior queues (down to z 1.0)
const DEV_X0 = -13.8, DEV_POD_PITCH_X = 4.6, DEV_PODS_PER_ROW = 4;
const DESK_PITCH = 1.8, POD_COLS = 2, POD_AISLE = 2.6, WALL_MARGIN = 0.6;

export function planDevFloor(slotCounts) {
  const pods = [];
  let z = DEV_FRONT_Z, rowDepth = 0, zMin = -10;
  slotCounts.forEach((count, i) => {
    const col = i % DEV_PODS_PER_ROW;
    if (i > 0 && col === 0) { z -= rowDepth + POD_AISLE; rowDepth = 0; }
    const rows = Math.max(2, Math.ceil(Math.max(0, count | 0) / POD_COLS));
    pods.push({ x: DEV_X0 + col * DEV_POD_PITCH_X, z, cols: POD_COLS, rows });
    rowDepth = Math.max(rowDepth, (rows - 1) * DESK_PITCH);
    zMin = Math.min(zMin, z - (rows - 1) * DESK_PITCH - 0.4 - WALL_MARGIN);
  });
  return { pods, zMin };
}

export function deskPosition(plan, order, slot) {
  const p = plan.pods[order];
  if (!p || !Number.isInteger(slot) || slot < 0 || slot >= p.cols * p.rows) throw new RangeError(`no desk ${order}/${slot} in plan`);
  return { x: p.x + (slot % p.cols) * DESK_PITCH, z: p.z - Math.floor(slot / p.cols) * DESK_PITCH };
}

// ---- break room: 4 sofas (3 seats each), then a standing grid on the free floor
export const SOFA_SPOTS = [[6.6, -2.7], [11.6, -2.7], [6.6, 1.3], [11.6, 1.3]];
const SEATS_PER_SOFA = 3;
export const SOFA_CAPACITY = SOFA_SPOTS.length * SEATS_PER_SOFA;

const STAND_SPOTS = (() => {
  const out = [];
  for (let z = -3.4; z <= 2.7; z += 0.85) for (let x = 3.6; x <= 14.4; x += 0.85) {
    const blocked = SOFA_SPOTS.some(([sx, sz]) =>
      (Math.abs(x - sx) < 2.05 && Math.abs(z - sz) < 0.8) ||           // sofa incl. arms + margin
      (Math.abs(x - sx) < 1.0 && z > sz + 0.65 && z < sz + 1.85));     // coffee table + margin
    const jukebox = x < 4.4 && Math.abs(z + 0.7) < 0.9;                  // the jukebox on the west wall
    if (!blocked && !jukebox) out.push({ x, z });
  }
  return out;
})();
export const BREAK_CAPACITY = SOFA_CAPACITY + STAND_SPOTS.length;

export function sofaSeat(i) {
  const n = Math.max(0, i | 0);
  if (n < SOFA_CAPACITY) {
    const [sx, sz] = SOFA_SPOTS[Math.floor(n / SEATS_PER_SOFA)];
    return { x: sx + ((n % SEATS_PER_SOFA) - 1) * 0.95, z: sz + 0.02, pose: 'sofa' };
  }
  const k = n - SOFA_CAPACITY;
  if (k >= STAND_SPOTS.length) return { ...STAND_SPOTS[STAND_SPOTS.length - 1], pose: 'stand', overflow: true };
  return { ...STAND_SPOTS[k], pose: 'stand' };
}

// ---- meeting room: 4 tables in a 2x2 grid, 1 lead + up to 4 juniors each
const TABLE_CENTERS = [[6.5, -8.5], [11.5, -8.5], [6.5, -5.5], [11.5, -5.5]];
const MEETING_SEATS = [[0, -1.1], [-1, -0.5], [-1, 0.5], [1, -0.5], [1, 0.5]]; // head, then sides
export const MEETING_TABLES = TABLE_CENTERS.length;
export const MEETING_JUNIORS = 4;

export function meetingSeat(leadIndex, seat) {
  if (!Number.isInteger(leadIndex) || leadIndex < 0 || leadIndex >= TABLE_CENTERS.length) throw new RangeError(`bad leadIndex ${leadIndex}`);
  if (!Number.isInteger(seat) || seat < 0 || seat >= MEETING_SEATS.length) throw new RangeError(`bad seat ${seat}`);
  const [cx, cz] = TABLE_CENTERS[leadIndex];
  const [dx, dz] = MEETING_SEATS[seat];
  return { x: cx + dx, z: cz + dz };
}
