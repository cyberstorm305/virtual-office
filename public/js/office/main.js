// The office page: wires the feed to the scene. One placement pass per feed update
// (state.placeAll builds the single shared dev-floor plan), then desks, people and agents follow,
// plus the delight layer: boards, props, swivel chairs, coffee runs, clock, triage and ambience.
import { THREE, renderer, scene, camera, labelRenderer, controls, buildOffice, setDevFloorDepth, frameCamera, camHint, clampTarget, signs, clockFace, easeCamera, cameraPose, tickCamera } from './scene.js';
import { PRODUCT_NAME } from './grouping.js';
import { Dev, lookFromSeed } from './dev.js';
import { syncDesks, syncPods, syncSeniors, tickDesks, deskSeat, safeAccent, directorsDebug, trayHits, trayHover } from './desks.js';
import { startFeed } from './feed.js';
import { probeOnLoad, initPanel, openPanel, renderPanel, initNotifyButton, notify, currentPanel, LABELS } from './controls.js';
import { placeAll, notificationsFor, needsAttention, tagLabel, fmtAge } from './state.js';
import { meetingSeat, seniorDeskPosition, MEETING_JUNIORS, MEETING_TABLES } from './layout.js';
import { isStuck, isSlow, clockSkew, trayOrder } from './triage.js';
import { createCoffee } from './coffee.js';
import { addCoffeeCorner, addTableProps, tickProps } from './props.js';
import { buildBoards, updateBoards, openBoardList, boardMesh } from './boards.js';
import { updateLeaderboardBoard, leaderboardMesh } from './weekboard.js';
import { renderGauge } from './gauge.js';
import { buildClock, tickClock, startTimeOfDay, initSound, chime, ding, sounds } from './ambience.js';
import { initTray } from './tray.js';
import { addJukebox } from './jukebox.js';
import { initJam, updateJam, openJam, jamOn, nowPlaying, spotifyLinked } from './music.js';
import { notesOn } from './nowplaying.js';

const $ = (id) => document.getElementById(id);
const SHORT = { waiting: 'Waiting', blocked: 'Blocked', idle: 'Your turn' };
const DOOR = { x: 0, z: 12.5 };
const params = new URLSearchParams(location.search);
const SPIN_NOW = params.get('spin') === 'now';

if (!renderer) {
  const box = document.createElement('div'); box.className = 'nogl';
  const p = document.createElement('p'); p.textContent = "This browser can't show the 3D office (WebGL is off).";
  box.append(p); $('stage').append(box);
  throw new Error('no webgl');
}

try { await Promise.race([Promise.all([document.fonts.load('700 40px Poppins'), document.fonts.load('400 24px Poppins'), document.fonts.ready]), new Promise((r) => setTimeout(r, 3000))]); } catch { /* fonts are optional */ }
await buildOffice();   // `controls` is a live binding, set by buildOffice
addCoffeeCorner();
for (let k = 0; k < MEETING_TABLES; k++) { const h = meetingSeat(k, 0); addTableProps(h.x, h.z + 1.1); }
buildBoards();
const jukebox = addJukebox();
initJam();
buildClock();
startTimeOfDay();
initSound();
let userMovedCamera = !!camHint;
controls.addEventListener('start', () => { userMovedCamera = true; });

// ------------------------------------------------------------------ state
const devs = new Map();       // agent key -> Dev (with .ownerId and .zone for chairs and directors)
const juniors = new Map();    // "<key>:sub:<i>" -> small Dev
const tables = new Map();     // agent key -> meeting table (stable while it leads)
const prevStates = new Map(); // for notificationsFor
let notesPrimed = false;      // the first poll only records states, it never notifies
const coffee = createCoffee({ t0: Date.now(), forceNow: params.get('coffee') === 'now' });
let data = { me: null, people: [], agents: [], doneToday: [] };
let skew = 0;                 // server clock - this browser's clock (feed `now`)
let queues = new Map();       // owner id -> Devs in that owner's senior queue (rebuilt per feed update)
let firstLoad = true;
const serverNow = () => Date.now() + skew;
const inState = (a) => (Number.isFinite(a?.stateSince) ? serverNow() - a.stateSince : NaN);

initPanel({
  agent: (key) => data.agents.find((a) => a.key === key),
  person: (id) => data.people.find((p) => p.id === id),
  dev: (key) => devs.get(key),
  since: (key) => inState(data.agents.find((a) => a.key === key)),
  refresh: () => feed.refresh(),
});
initNotifyButton();
probeOnLoad().then(renderPanel);

// N / my in-tray: open the longest-waiting of my agents and glide the camera to it.
let camBefore = null;
const tray = initTray({
  agents: () => data.agents, me: () => data.me, current: currentPanel, open: openPanel,
  focus: (key) => {
    const dev = devs.get(key), a = data.agents.find((x) => x.key === key);
    let p = dev && !dev.hidden ? dev.root.position : null;
    if (!p && a) {   // no room in the queue ("+N"): look at the owner's desk instead
      const owner = data.people.find((x) => x.id === a.ownerId);
      if (owner) { const d = seniorDeskPosition(owner.order); p = { x: d.x, z: d.z - 1.1 }; }
    }
    if (!p) return;
    if (!camBefore) camBefore = cameraPose();
    easeCamera(new THREE.Vector3(p.x, 6, p.z + 8), new THREE.Vector3(p.x, 1, p.z));
  },
  restore: () => { if (camBefore) { easeCamera(camBefore[0], camBefore[1]); camBefore = null; } },
});

// Compact desk label: "Firstname · agent", or just the agent name when the owner is unknown.
function shortLabel(owner, a) {
  const first = String(owner?.name || '').trim().split(/\s+/)[0];
  return first ? `${first} · ${a.name}` : String(a.name);
}

function chipFor(a, stuck) {
  const age = fmtAge(inState(a));
  if (a.parked) return `Parked · ${age}`;
  if (needsAttention(a.state)) return `${stuck ? '⚠ ' : ''}${SHORT[a.state]} · ${age}`;
  const n = a.subagents || 0;
  if (a.state === 'busy' && n > 0) return `Working · leading ${n} agent${n === 1 ? '' : 's'}`;
  return LABELS[a.state] || a.state;
}

// Feed target -> where the figure goes and how it sits/stands.
function seatFor(t, a) {
  if (t.zone === 'desk') return { ...deskSeat(t), pose: 'desk', rot: 0, col: (a.desk ?? 0) % 2 };
  if (t.zone === 'meeting') {
    const head = meetingSeat(t.table, 0);
    return { x: head.x, z: head.z, pose: 'desk', rot: 0, meet: true, lead: true };
  }
  return { x: t.x, z: t.z, pose: t.pose || 'stand', rot: 0, hoverTag: t.zone === 'senior' };
}

function update(next) {
  data = next;
  skew = clockSkew(next.now, next.receivedAt ?? Date.now());
  const { me, people, agents, doneToday } = data, now = serverNow();
  if (agents.length) $('first-run')?.remove();   // the first agent arrived: no more first-run card
  const { plan, targets, seniorOverflow, breakOverflow } = placeAll(people, agents, tables);
  const zones = new Map(), flags = new Map();
  for (const a of agents) { zones.set(a.key, targets.get(a.key).zone); flags.set(a.key, { stuck: isStuck(a, now), slow: isSlow(a, now) }); }
  if (setDevFloorDepth(plan.zMin) && !userMovedCamera) frameCamera();
  syncDesks(agents, people, plan, { zones, flags, now });
  syncPods(people, plan);
  syncSeniors(people, me, seniorOverflow, { now, shared: !!data.sharedPlan });

  const seen = new Set();
  const counts = { needMe: 0, waiting: 0, working: 0, meeting: 0, onBreak: 0 };
  for (const a of agents) {
    seen.add(a.key);
    const t = targets.get(a.key), owner = people.find((p) => p.id === a.ownerId);
    let dev = devs.get(a.key), isNew = false;
    if (!dev) {
      dev = new Dev(a.key, lookFromSeed(a.key), { onClick: openPanel }); devs.set(a.key, dev); isNew = true;
      if (!firstLoad) dev.root.position.set(DOOR.x, 0, DOOR.z);   // newcomers walk in through the front
    }
    dev.leaving = false; dev.ownerId = a.ownerId; dev.zone = t.zone;
    dev.hidden = !!t.overflow; dev.root.visible = !t.overflow;   // no room left: counted as "+N" instead
    dev.setOffline(a.offline);
    // Finished at the desk: one happy spin on the chair before getting up (and a ding if it's mine).
    if (!isNew && dev.state === 'busy' && a.state === 'done' && !a.parked && !a.offline && dev.seatedAtDesk()) {
      dev.happySpin();
      if (a.mine) ding();
    }
    let seat = seatFor(t, a);
    seat = coffee.seatFor(a, t.zone, seat, dev.root.position, Date.now());   // the occasional coffee run
    dev.update(a.state, a.parked, seat, (isNew && firstLoad) || !!t.overflow || !!seat.teleport);
    dev.setTag({
      name: tagLabel(a, people), short: shortLabel(owner, a), chip: chipFor(a, flags.get(a.key).stuck), accent: safeAccent(owner?.company?.accent),
      title: [owner?.company?.name, a.project].filter(Boolean).join(' · '), stuck: flags.get(a.key).stuck,
      mini: t.zone === 'meeting', badge: t.zone === 'meeting' ? `👥 ${a.subagents}` : '', mine: a.mine,
    });
    if (t.zone === 'senior') { counts.waiting++; if (a.mine) counts.needMe++; }
    else if (t.zone === 'meeting') counts.meeting++;
    else if (t.zone === 'sofa') counts.onBreak++;
    else if (a.state === 'busy' && !a.offline) counts.working++;
  }
  coffee.prune(seen);
  queues = new Map();
  for (const dev of devs.values()) if (dev.zone === 'senior') { const q = queues.get(dev.ownerId); if (q) q.push(dev); else queues.set(dev.ownerId, [dev]); }
  renderer.shadowMap.needsUpdate = true;   // desks, devs or juniors may have changed
  for (const [key, dev] of devs) {
    if (!seen.has(key) && !dev.leaving) { dev.leaving = true; dev.hidden = false; dev.root.visible = true; dev.update(dev.state, false, { x: DOOR.x, z: DOOR.z, pose: 'stand', rot: 0 }, false); }
  }

  // juniors: min(subagents, 4) small figures at their lead's own table, typing
  const wantJ = new Set();
  for (const a of agents) {
    const t = targets.get(a.key); if (t.zone !== 'meeting') continue;
    const n = Math.min(a.subagents || 0, MEETING_JUNIORS);
    const head = meetingSeat(t.table, 0), cx = head.x, cz = head.z + 1.1;
    for (let i = 0; i < n; i++) {
      const id = `${a.key}:sub:${i}`; wantJ.add(id);
      const s = meetingSeat(t.table, i + 1);
      let j = juniors.get(id);
      if (!j) { j = new Dev(id, lookFromSeed(id), { junior: true }); juniors.set(id, j); }
      j.update('busy', false, { x: s.x, z: s.z, pose: 'desk', rot: Math.atan2(cx - s.x, cz - s.z) }, true);
    }
  }
  for (const [id, j] of juniors) if (!wantJ.has(id)) { j.dispose(); juniors.delete(id); }

  updateBoards({ agents, people, doneToday, now, tables, usageOverall: data.usageOverall, shared: !!data.sharedPlan });
  updateLeaderboardBoard(next.leaderboard);   // removed (and disposed) when the setting is off
  renderGauge($('gauge'), data.usageOverall, now, { compact: true });
  updateJam(next.music, now); jukebox.setOn(jamOn()); jukebox.setNowPlaying(nowPlaying(), now);
  jukebox.setNotes(notesOn(nowPlaying(), jamOn(), spotifyLinked()));

  signs.seniors.element.textContent = `🧑‍💼 Leads (${counts.waiting} waiting)`;
  signs.floor.element.textContent = `💻 Dev floor (${counts.working})`;
  signs.meeting.element.textContent = `🤝 Meeting room (${counts.meeting})`;
  signs.breakRoom.element.textContent = `☕ Break room (${counts.onBreak})` + (breakOverflow ? ` +${breakOverflow}` : '');
  const chip = (text, cls) => { const s = document.createElement('span'); s.className = 'count ' + cls; s.textContent = text; return s; };
  $('counts').replaceChildren(
    chip(`${counts.needMe} need you`, 'needs'),
    chip(`${counts.working + counts.meeting} working`, 'busy'),
    chip(`${counts.onBreak} on a break`, 'done'),
  );
  document.title = counts.needMe ? `(${counts.needMe}) 👋 ${PRODUCT_NAME}` : PRODUCT_NAME;
  const notes = notificationsFor(prevStates, agents, me, { first: !notesPrimed });   // my agents newly needing me
  notesPrimed = true;
  for (const n of notes) chime(n.tag.split(':')[0]);   // tag = "<agent key>:<state>"; throttled in ambience.js
  notify(notes);
  renderPanel();
  $('error').hidden = true;
  $('meta').textContent = `Updated ${new Date().toLocaleTimeString()}`;
  firstLoad = false;
}

const feed = startFeed(update, (err, kind) => {
  const e = $('error'); e.hidden = false;
  e.textContent = kind === 'render' ? 'Something went wrong drawing the office — reload to try again.' : "Can't reach the office right now. Retrying…";
});
// debug hooks (headless checks): GPU geometries/textures, directors' turns, triage and sounds
window.__officeStats = () => ({ ...renderer.info.memory });
window.__officeDirectors = directorsDebug;
window.__officeTriage = () => ({ tray: trayOrder(data.agents, data.me), open: currentPanel(), sounds: [...sounds.played], coffee: coffee.active(), skew,
  stuck: [...devs.values()].filter((d) => d.tag.element.classList.contains('stuck')).map((d) => d.tagEls.chip.textContent) });
window.__officeTrayAt = () => {   // screen position of my in-tray (to click it in headless checks)
  const hit = trayHits().find((h) => h.userData.trayOf === data.me); if (!hit) return null;
  const v = hit.getWorldPosition(new THREE.Vector3()).project(camera);
  return { x: Math.round((v.x + 1) / 2 * innerWidth), y: Math.round((1 - v.y) / 2 * innerHeight) };
};

// ------------------------------------------------------------------ click / hover
const ray = new THREE.Raycaster(), ptr = new THREE.Vector2();
let downAt = null, hoveredId = null, hoverTrayOf = null, hoverClock = false;
function pick(e) {
  ptr.set((e.clientX / innerWidth) * 2 - 1, -(e.clientY / innerHeight) * 2 + 1);
  ray.setFromCamera(ptr, camera);
  const targets = [...devs.values()].filter((d) => !d.leaving && !d.hidden).map((d) => d.hit).concat(trayHits(), boardMesh(), clockFace, jukebox.hit);
  const lbMesh = leaderboardMesh(); if (lbMesh) targets.push(lbMesh);
  const o = ray.intersectObjects(targets, false)[0]?.object;
  return { dev: o?.userData.devId || null, tray: o?.userData.trayOf ?? null, board: o === boardMesh(), leaderboard: !!lbMesh && o === lbMesh, jukebox: o === jukebox.hit, clock: o === clockFace };
}
renderer.domElement.addEventListener('pointerdown', (e) => { downAt = [e.clientX, e.clientY]; });
renderer.domElement.addEventListener('pointerup', (e) => {
  if (!downAt || Math.hypot(e.clientX - downAt[0], e.clientY - downAt[1]) > 5) return;
  const h = pick(e);
  if (h.dev) openPanel(h.dev);
  else if (h.tray !== null && h.tray === data.me) tray.openNext();
  else if (h.board) openBoardList();
  else if (h.leaderboard) location.assign('/leaderboard');
  else if (h.jukebox) openJam();
});
renderer.domElement.addEventListener('pointermove', (e) => {
  const h = pick(e);
  hoveredId = h.dev; hoverTrayOf = h.tray; hoverClock = h.clock;
  renderer.domElement.style.cursor = h.dev || h.board || h.leaderboard || h.jukebox || (h.tray !== null && h.tray === data.me) ? 'pointer' : '';
});
$('board-close').onclick = () => $('board-dlg').close();
$('board-dlg').addEventListener('click', (e) => { if (e.target === $('board-dlg')) $('board-dlg').close(); });

// ------------------------------------------------------------------ render loop
// Capped at ~30 fps: frames in between are skipped; animations are time-based (dt), so they stay smooth.
const clock = new THREE.Clock();
const FRAME_MS = 1000 / 30;
// Shadows: the map is cached (autoUpdate off) but refreshed at least every 100 ms, so typing arms,
// waving, sipping, fidgets and sofa sway never look frozen, and at once when something walks,
// spins, turns, a desk tweens or a feed update lands.
const SHADOW_MS = 100;
let lastSpinNow = -10, lastFrameAt = 0, lastShadowAt = 0;
renderer.setAnimationLoop((time) => {
  if (time - lastFrameAt < FRAME_MS - 2) return;
  lastFrameAt = time;
  const dt = Math.min(clock.getDelta(), 0.1), t = clock.elapsedTime;
  let moved = false;
  if (SPIN_NOW && t - lastSpinNow > 3) {   // ?spin=now: a seated dev spins every 3 s (for screenshots)
    for (const dev of devs.values()) if (dev.zone === 'desk' && dev.seatedAtDesk() && dev.spinT < 0) { dev.happySpin(false); lastSpinNow = t; break; }
  }
  for (const [id, dev] of devs) {
    dev.tick(dt, t, hoveredId);
    moved ||= dev.moving;
    if (dev.leaving && Math.hypot(dev.root.position.x - DOOR.x, dev.root.position.z - DOOR.z) < 0.1) { dev.dispose(); devs.delete(id); }
  }
  for (const j of juniors.values()) { j.tick(dt, t, null); moved ||= j.moving; }
  if (tickDesks(dt, t, devs, queues)) moved = true;
  if (moved || time - lastShadowAt >= SHADOW_MS) renderer.shadowMap.needsUpdate = true;
  if (renderer.shadowMap.needsUpdate) lastShadowAt = time;   // also counts feed-update refreshes
  tickProps(t);
  jukebox.tick(t, serverNow());
  tickClock(hoverClock);
  trayHover(hoverTrayOf);
  tickCamera(dt);
  clampTarget();
  controls.update();
  renderer.render(scene, camera);
  labelRenderer.render(scene, camera);
});
