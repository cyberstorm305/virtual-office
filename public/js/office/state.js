// Pure state rules for the shared office: where an agent goes, who gets notified.
import { seniorStandingSpot, deskPosition, planDevFloor, sofaSeat, meetingSeat, MEETING_TABLES } from './layout.js';

const NEEDS = ['waiting', 'blocked', 'idle'];
export const needsAttention = (state) => NEEDS.includes(state);

const orderOf = (people, id) => (people || []).find((p) => p.id === id)?.order ?? 0;

// Desks needed per person (index = person order): highest desk index + 1 over their agents.
export function slotCountsFor(people, agents) {
  const counts = [];
  for (const p of people || []) counts[p.order ?? 0] = 0;
  for (const a of agents) {
    const o = orderOf(people, a.ownerId);
    counts[o] = Math.max(counts[o] || 0, (a.desk ?? 0) + 1);
  }
  return Array.from(counts, (n) => n || 0);
}

// plan: planDevFloor(slotCountsFor(people, allAgents)). Callers should pass one shared plan;
// without it a fallback is built from people[].agents plus this agent's own desk.
export function targetFor(agent, people, finishedIndex, waitingIndex, meetingIndex = 0, plan = null) {
  const order = orderOf(people, agent.ownerId);
  const deskTarget = () => {
    const counts = slotCountsFor(people, [agent]);
    for (const p of people || []) counts[p.order ?? 0] = Math.max(counts[p.order ?? 0] || 0, p.agents || 0);
    const use = plan || planDevFloor(counts);
    return { zone: 'desk', ...deskPosition(use, order, agent.desk ?? 0), pose: 'desk' };
  };
  if (agent.offline) return deskTarget();
  if (agent.parked) return { zone: 'sofa', ...sofaSeat(finishedIndex) };
  if (needsAttention(agent.state)) return { zone: 'senior', ...seniorStandingSpot(order, waitingIndex), pose: 'stand' };
  if (agent.state === 'busy') {
    if ((agent.subagents || 0) > 0 && meetingIndex < MEETING_TABLES) {
      return { zone: 'meeting', ...meetingSeat(meetingIndex, 0), pose: 'desk' };
    }
    return deskTarget();
  }
  return { zone: 'sofa', ...sofaSeat(finishedIndex) };
}

// Explicitly MUTATES prevStates (agent key -> state): records every agent's current state and
// deletes entries for agents that are gone. `first` marks the first poll: record only, notify
// nothing. Afterwards an agent newly entering a needs-attention state notifies, including one absent
// from the map, i.e. a new agent that immediately needs you (even if the office was empty before).
export function notificationsFor(prevStates, agents, meId, { first = false } = {}) {
  const out = [];
  const present = new Set();
  for (const a of agents) {
    present.add(a.key);
    const prev = prevStates.get(a.key);
    prevStates.set(a.key, a.state);
    if (first || prev === a.state) continue;
    if (!a.mine || a.offline || a.parked) continue;
    if (meId != null && a.ownerId !== meId) continue;
    if (!needsAttention(a.state) || (prev !== undefined && needsAttention(prev))) continue;
    const what = a.state === 'idle' ? 'is idle' : a.state === 'blocked' ? 'is blocked' : 'is waiting for you';
    out.push({ title: `${a.name} ${what}`, body: a.project ? `Project: ${a.project}` : 'Open the office to respond', tag: `${a.key}:${a.state}` });
  }
  for (const id of [...prevStates.keys()]) if (!present.has(id)) prevStates.delete(id);
  return out;
}

export function tagLabel(agent, people) {
  const owner = (people || []).find((p) => p.id === agent.ownerId)?.name;
  const text = owner ? `${owner} · ${agent.name}` : String(agent.name);
  return text.length > 40 ? text.slice(0, 39) + '…' : text;
}

export const leadChip = (agent) => ((agent.subagents || 0) > 0 ? `leading ${agent.subagents}` : '');

export function fmtAge(ms) {
  if (!Number.isFinite(ms) || ms < 0) return 'just now';
  const m = Math.floor(ms / 60000);
  return m < 1 ? 'just now' : m < 60 ? `${m}m` : `${Math.floor(m / 60)}h${m % 60}m`;
}

// One placement pass per feed update: a single shared dev-floor plan, stable meeting tables,
// per-owner waiting queues (most urgent first) and the break-room order (parked agents first).
// `tables` (agent key -> table index) is MUTATED so a lead keeps its table while it leads.
// Returns targets per key plus the overflow counts the scene shows as "+N".
export function placeAll(people, agents, tables = new Map()) {
  const plan = planDevFloor(slotCountsFor(people, agents));
  const isLead = (a) => !a.offline && !a.parked && a.state === 'busy' && (a.subagents || 0) > 0;
  const leads = new Set(agents.filter(isLead).map((a) => a.key));
  for (const k of [...tables.keys()]) if (!leads.has(k)) tables.delete(k);
  for (const a of agents) {
    if (!leads.has(a.key) || tables.has(a.key)) continue;
    const used = new Set(tables.values());
    let k = 0;
    while (k < MEETING_TABLES && used.has(k)) k++;
    if (k < MEETING_TABLES) tables.set(a.key, k);
  }

  const waitIdx = new Map(), perOwner = new Map();
  agents.filter((a) => !a.offline && !a.parked && needsAttention(a.state))
    .sort((a, b) => NEEDS.indexOf(a.state) - NEEDS.indexOf(b.state))
    .forEach((a) => { const n = perOwner.get(a.ownerId) || 0; waitIdx.set(a.key, n); perOwner.set(a.ownerId, n + 1); });
  const breakIdx = new Map(agents
    .filter((a) => !a.offline && (a.parked || (!needsAttention(a.state) && a.state !== 'busy')))
    .sort((a, b) => (b.parked ? 1 : 0) - (a.parked ? 1 : 0))
    .map((a, i) => [a.key, i]));

  const targets = new Map(), seniorOverflow = new Map();
  let breakOverflow = 0;
  for (const a of agents) {
    const table = tables.has(a.key) ? tables.get(a.key) : MEETING_TABLES;
    const t = targetFor(a, people, breakIdx.get(a.key) ?? 0, waitIdx.get(a.key) ?? 0, table, plan);
    if (t.zone === 'meeting') t.table = table;
    if (t.overflow && t.zone === 'senior') seniorOverflow.set(a.ownerId, (seniorOverflow.get(a.ownerId) || 0) + 1);
    if (t.overflow && t.zone === 'sofa') breakOverflow++;
    targets.set(a.key, t);
  }
  return { plan, targets, seniorOverflow, breakOverflow };
}
