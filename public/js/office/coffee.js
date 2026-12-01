// Coffee runs (client-side, seeded per agent): a plain working dev at a dev-floor desk walks to the
// break-room coffee machine every 8..15 min (never in the page's first minute, at most 2 at once),
// sips for 6..8 s and walks back. Any real change (state, parked, offline, leading, gone) cancels.
// No DOM or Three.js: positions come in, a seat goes out.
import { hash, coffeeGap } from './triage.js';

export const COFFEE_SPOTS = [{ x: 13.55, z: -1.0 }, { x: 13.55, z: -0.2 }];   // in front of the machine on the right wall
const MAX_RUNS = 2;

// opts: { t0 (page start, ms), forceNow (?coffee=now: one dev goes immediately and is shown sipping) }
export function createCoffee({ t0, forceNow = false }) {
  const runs = new Map();     // key -> { spot, phase: 'go' | 'there', until, n }
  const next = new Map(), count = new Map();
  let forcedDone = false;

  // zone: the agent's placement zone; desk: its desk seat; pos: where its figure is now.
  function seatFor(a, zone, desk, pos, now) {
    const key = a.key;
    const eligible = zone === 'desk' && a.state === 'busy' && !a.offline && !a.parked && !(a.subagents > 0);
    if (!eligible) { runs.delete(key); return desk; }
    if (!next.has(key)) next.set(key, t0 + 60000 + (hash(key) % coffeeGap(key, 0)));
    let run = runs.get(key);
    const forced = forceNow && !forcedDone;
    if (!run && runs.size < MAX_RUNS && (forced || now >= next.get(key))) {
      const taken = new Set([...runs.values()].map((r) => r.spot));
      const spot = COFFEE_SPOTS.findIndex((_, k) => !taken.has(k));
      if (spot >= 0) {
        run = { spot, phase: 'go', until: 0, n: count.get(key) || 0 };
        runs.set(key, run);
        if (forced) { forcedDone = true; run.phase = 'there'; run.until = now + 90000; run.teleport = true; }
      }
    }
    if (!run) return desk;
    const sp = COFFEE_SPOTS[run.spot];
    if (run.phase === 'go' && pos && Math.hypot(pos.x - sp.x, pos.z - sp.z) < 0.2) { run.phase = 'there'; run.until = now + 6000 + (hash(`${key}:sip`) % 2000); }
    if (run.phase === 'there' && now >= run.until) {
      runs.delete(key); count.set(key, run.n + 1); next.set(key, now + coffeeGap(key, run.n + 1));
      return desk;
    }
    const seat = { x: sp.x, z: sp.z, pose: 'stand', rot: Math.PI / 2, sip: run.phase === 'there', bubble: run.phase === 'there' ? 'coffee' : null };
    if (run.teleport) { seat.teleport = true; run.teleport = false; }
    return seat;
  }

  // Drop runs (and schedules) of agents that left the feed.
  function prune(liveKeys) {
    for (const k of [...runs.keys()]) if (!liveKeys.has(k)) runs.delete(k);
    for (const k of [...next.keys()]) if (!liveKeys.has(k)) { next.delete(k); count.delete(k); }
  }

  return { seatFor, prune, active: () => runs.size };
}
