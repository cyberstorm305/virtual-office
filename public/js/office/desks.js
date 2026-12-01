// Furniture that follows the feed: one dev desk per agent key (spawn/fade) with its props, one pod
// marker per person on the dev floor, and one executive desk (with an in-tray) per person in
// "Senior devs & directors". Swivel chairs turn towards devs getting up or sitting down.
import { THREE, CSS2DObject, scene, box, std, canvasTex, companyImage, companyIconSrc, deskMat, legMat, execWood, swivelChair, lounge, dark } from './scene.js';
import { deskPosition, seniorDeskPosition } from './layout.js';
import { Dev, lookFromAvatar, lookFromSeed } from './dev.js';
import { addDeskProps, updateDeskProps, addExecProps, setTray, stopSteam, INTRAY_MAX } from './props.js';
import { hash } from './triage.js';
import { renderUsageLine } from './gauge.js';
import { usageTitle } from './usage.js';

const SPAWN = 0.6, FADE = 0.8, DIRECTOR_TURN = (140 * Math.PI) / 180;
const now = () => performance.now() / 1000;
const easeOut = (u) => 1 - Math.pow(1 - u, 3);
// A small company mark for DOM tags: a fixed-path <img> picked from the slug whitelist, hidden for unknown companies.
function iconEl() { const i = document.createElement('img'); i.className = 'cico'; i.alt = ''; i.setAttribute('aria-hidden', 'true'); i.hidden = true; return i; }
function setIcon(img, slug) { const src = companyIconSrc(slug); if (!src) { img.hidden = true; return; } if (img.getAttribute('src') !== src) img.src = src; img.hidden = false; }
export const safeAccent = (c) => (/^#[0-9a-f]{6}$/i.test(c || '') ? c : '#75e6e2');
const orderOf = (people, id) => people.find((p) => p.id === id)?.order ?? 0;

// ------------------------------------------------------------------ dev desks
// Shared geometries and materials. Per-desk materials and canvas textures are marked userData.owned
// and disposed with their desk; materials cloned for a fade-out are owned too (shared maps are not).
const monitorScreenGeo = new THREE.PlaneGeometry(0.72, 0.38);
const plateGeo = new THREE.PlaneGeometry(0.72, 0.2), patchGeo = new THREE.PlaneGeometry(1, 1);
function disposeOwned(group) {
  scene.remove(group); stopSteam(group);
  group.traverse((o) => {
    if (!o.material?.userData.owned) return;
    if (o.material.map?.userData.owned) o.material.map.dispose();
    o.material.dispose();
  });
}
const lerpAngle = (a, b, f) => { const d = ((b - a + Math.PI) % (Math.PI * 2) + Math.PI * 2) % (Math.PI * 2) - Math.PI; return a + d * f; };
function makeDesk(key) {
  const g = new THREE.Group(); scene.add(g);
  box(1.4, 0.08, 0.8, deskMat, 0, 0.95, 0, g);
  for (const [lx, lz] of [[-0.64, -0.34], [0.64, -0.34], [-0.64, 0.34], [0.64, 0.34]]) box(0.06, 0.92, 0.06, legMat, lx, 0.46, lz, g);
  const props = addDeskProps(g);
  const chair = swivelChair(g, 0, -0.75);
  const askew = ((hash(`chair:${key}`) % 100) / 100 - 0.5) * 1.4;   // an empty chair is left a little askew
  chair.rotation.y = askew;
  return { group: g, props, chair, askew };
}
const desks = new Map();   // key -> { group, props, chair, askew, born, dying }

function fadeOut(d) {
  d.dying = now(); stopSteam(d.group);
  d.group.traverse((o) => {
    if (!o.material) return;
    if (!o.material.userData.owned) { o.material = o.material.clone(); o.material.userData.owned = true; }
    o.material.transparent = true; o.castShadow = false;
  });
}

// One desk per agent at deskPosition(plan, owner order, desk slot). New keys scale 0 -> 1 over 0.6 s
// (ease-out); keys that disappear fade out over 0.8 s.
// info: { zones: Map key -> placement zone, flags: Map key -> { stuck, slow }, now: server ms }
export function syncDesks(agents, people, plan, info) {
  const want = new Set();
  for (const a of agents) {
    let pos;
    try { pos = deskPosition(plan, orderOf(people, a.ownerId), a.desk ?? 0); } catch { continue; }
    want.add(a.key);
    let d = desks.get(a.key);
    if (d && d.dying) { disposeOwned(d.group); d = null; }   // came back while fading: start fresh
    if (!d) { d = { ...makeDesk(a.key), born: now(), dying: 0 }; d.group.scale.setScalar(0.001); desks.set(a.key, d); }
    d.group.position.set(pos.x, 0, pos.z);
    const owner = people.find((p) => p.id === a.ownerId);
    const first = String(owner?.name || '').trim().split(/\s+/)[0];
    updateDeskProps(d.props, a, first, info.zones.get(a.key), info.flags.get(a.key) || {}, info.now);
  }
  for (const [key, d] of desks) if (!want.has(key) && !d.dying) fadeOut(d);
}
export const deskSeat = (pos) => ({ x: pos.x, z: pos.z - 0.75 });   // where the dev sits (chair behind the desk)

// ------------------------------------------------------------------ pods (one per person)
const pods = new Map();   // person id -> { patch, sign }
export function syncPods(people, plan) {
  const live = new Set();
  for (const p of people) {
    const pod = plan.pods[p.order]; if (!pod) continue;
    live.add(p.id);
    let o = pods.get(p.id);
    if (!o) {
      const patch = new THREE.Mesh(patchGeo, new THREE.MeshBasicMaterial({ transparent: true, opacity: dark ? 0.16 : 0.22, depthWrite: false }));
      patch.rotation.x = -Math.PI / 2; patch.position.y = 0.065; scene.add(patch);
      const div = document.createElement('div'); div.className = 'podsign';
      const stripe = document.createElement('span'); stripe.className = 'stripe';
      const name = document.createElement('span'), ico = iconEl();
      div.append(stripe, ico, name);
      const sign = new CSS2DObject(div); scene.add(sign);
      o = { patch, sign, stripe, name, ico }; pods.set(p.id, o);
    }
    const accent = safeAccent(p.company?.accent);
    const w = (pod.cols - 1) * 1.8 + 1.9, zFront = pod.z + 0.55, zBack = pod.z - (pod.rows - 1) * 1.8 - 1.25;
    o.patch.scale.set(w, zFront - zBack, 1);
    o.patch.position.set(pod.x + (pod.cols - 1) * 0.9, 0.065, (zFront + zBack) / 2);
    o.patch.material.color.set(accent);
    o.sign.position.set(pod.x + (pod.cols - 1) * 0.9, 0.1, zBack);   // behind the pod, clear of the agents' tags
    o.stripe.style.background = accent;
    o.name.textContent = p.name; setIcon(o.ico, p.company?.slug);
    o.sign.element.title = p.company?.name || '';
  }
  for (const [id, o] of pods) if (!live.has(id)) { scene.remove(o.patch, o.sign); o.patch.material.dispose(); o.sign.element.remove(); pods.delete(id); }
}

// ------------------------------------------------------------------ executive desks
const monitorMat = std('#1b1c20'), monitorStand = std('#2a2a2e'), screenOn = new THREE.MeshBasicMaterial({ color: '#16324a' });
export const lampGlow = std('#ffd166', { emissive: '#ffd166', emissiveIntensity: 0.6 });   // time of day sets the intensity
function drawPlate(tex, name, accent, slug) {
  const g = tex.image.getContext('2d'), w = 320, h = 90;
  g.clearRect(0, 0, w, h); g.fillStyle = '#0a1c26'; g.fillRect(0, 0, w, h);
  g.fillStyle = accent; g.fillRect(0, h - 10, w, 10); g.fillRect(0, 0, 10, h - 10);
  g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillStyle = '#fff'; g.font = '700 38px Poppins, system-ui, sans-serif';
  const img = companyImage(slug), ic = img ? 44 : 0, gap = img ? 10 : 0;
  let n = String(name); const full = n;
  while (n.length > 1 && g.measureText(n + (n === full ? '' : '…')).width > w - 40 - ic - gap) n = n.slice(0, -1);
  const txt = n === full ? n : n + '…', tw = g.measureText(txt).width, x0 = 5 + (w - 5 - (tw + ic + gap)) / 2;
  if (img) g.drawImage(img, x0, (h - 10 - ic) / 2, ic, ic);
  g.textAlign = 'left'; g.fillText(txt, x0 + ic + gap, h / 2 - 3);
  tex.needsUpdate = true;
}
function makeExecDesk(personId) {
  const g = new THREE.Group(); scene.add(g);
  box(2.6, 0.1, 1.4, execWood, 0, 0.95, 0, g);
  box(0.1, 0.9, 1.3, execWood, -1.2, 0.45, 0, g); box(0.1, 0.9, 1.3, execWood, 1.2, 0.45, 0, g);
  box(2.3, 0.6, 0.06, execWood, 0, 0.55, -0.6, g);                            // modesty panel on the visitors' side
  for (const mx of [-0.5, 0.5]) {                                               // two monitors facing the chair (+z)
    box(0.1, 0.2, 0.1, monitorStand, mx, 1.1, -0.3, g);
    box(0.8, 0.46, 0.04, monitorMat, mx, 1.43, -0.3, g);
    const scr = new THREE.Mesh(monitorScreenGeo, screenOn); scr.position.set(mx, 1.43, -0.278); g.add(scr);
  }
  box(0.18, 0.03, 0.18, monitorStand, 1.05, 1.015, 0.2, g); box(0.03, 0.45, 0.03, monitorStand, 1.05, 1.24, 0.2, g);
  box(0.2, 0.11, 0.2, lampGlow, 0.97, 1.5, 0.2, g);
  const tex = canvasTex(320, 90, () => {});
  const plateMat = new THREE.MeshBasicMaterial({ map: tex }); plateMat.userData.owned = true;   // disposed with its texture
  const plate = new THREE.Mesh(plateGeo, plateMat);
  plate.position.set(-0.8, 1.03, 0.42); plate.rotation.x = -1.15; g.add(plate);
  const chair = swivelChair(g, 0, 0.85, 1.25, false, Math.PI);   // low back, so the director stays visible
  const tray = addExecProps(g, personId);
  const trayDiv = document.createElement('div'); trayDiv.className = 'tag traytag';
  const trayTag = new CSS2DObject(trayDiv); trayTag.center.set(0.5, 0); trayTag.position.set(0, 0.45, 0); trayTag.visible = false; tray.tray.add(trayTag);

  const div = document.createElement('div'); div.className = 'tag senior';
  const els = { stripe: document.createElement('span'), n: document.createElement('div'), ico: iconEl(), nt: document.createElement('span'), you: document.createElement('span'), chip: document.createElement('span'), more: document.createElement('span'), use: document.createElement('div') };
  els.stripe.className = 'stripe'; els.n.className = 'n'; els.n.append(els.ico, els.nt); els.you.className = 'you'; els.you.textContent = 'You'; els.chip.className = 'chip'; els.more.className = 'more'; els.use.className = 'use';
  div.append(els.stripe, els.n, els.chip, els.more, els.use);
  const tag = new CSS2DObject(div); tag.center.set(0.5, 0); tag.position.set(0, 0.05, 1.75); g.add(tag);   // on the floor behind the chair, clear of the queue
  return { group: g, plateTex: tex, plateSig: '', tag, els, dev: null, lookSig: '', chair, tray, trayTag };
}
const seniors = new Map();   // person id -> exec desk

// people: feed people[]; overflow: Map ownerId -> waiting agents with no room in the queue.
// usage: { now: server ms, shared: feed.sharedPlan } for the Claude usage line and hover breakdown.
export function syncSeniors(people, meId, overflow, usage = { now: Date.now(), shared: false }) {
  lounge.visible = people.length <= 6;   // past 6 people the front row of desks reaches the lounge corner
  const live = new Set();
  for (const p of people) {
    live.add(p.id);
    let d = seniors.get(p.id);
    if (!d) { d = makeExecDesk(p.id); seniors.set(p.id, d); }
    const pos = seniorDeskPosition(p.order);
    d.group.position.set(pos.x, 0, pos.z);
    const accent = safeAccent(p.company?.accent);
    const slug = p.company?.slug, sig = p.name + '|' + accent + '|' + slug;
    if (sig !== d.plateSig) { d.plateSig = sig; drawPlate(d.plateTex, p.name, accent, slug); }
    const e = d.els, mine = p.id === meId;
    e.stripe.style.background = accent;
    e.nt.textContent = p.online ? p.name : `${p.name} · away`; setIcon(e.ico, slug);
    if (mine) e.n.append(' ', e.you); else e.you.remove();
    e.chip.textContent = `${p.agents} agent${p.agents === 1 ? '' : 's'} · ${p.waiting} waiting`;
    const more = overflow.get(p.id) || 0;
    e.more.textContent = more ? `+${more}` : '';
    e.more.hidden = !more;
    setTray(d.tray, p.waiting || 0);   // non-parked, online agents waiting on this person
    d.mine = mine;
    d.tag.element.className = 'tag senior' + (p.online ? '' : ' away') + (mine ? ' mine' : '') + (p.waiting ? ' needs' : '');
    renderUsageLine(e.use, p.usage, usage.now, usage.shared);   // "1.2M tokens today · 5h 34% · wk 61%"
    d.tag.element.title = [p.company?.name, usageTitle(p.usage, usage.now, usage.shared)].filter(Boolean).join('\n');
    if (p.online) {
      const look = p.avatar ? lookFromAvatar(p.avatar) : lookFromSeed('person:' + p.id), lookSig = JSON.stringify(look);
      if (!d.dev) d.dev = new Dev('person:' + p.id, look, { tagless: true });
      else if (lookSig !== d.lookSig) d.dev.rebuild(look);
      d.lookSig = lookSig;
      // Always turned towards the default camera (so your own avatar never shows its back); waiting agents
      // queue and wave behind the director, so the viewer sees both faces.
      d.waiting = p.waiting;
      const seat = { x: pos.x, z: pos.z + 0.85, pose: 'desk', rot: Math.PI - DIRECTOR_TURN };
      d.dev.update('busy', false, seat, true);
    } else if (d.dev) { d.dev.dispose(); d.dev = null; d.lookSig = ''; }
  }
  for (const [id, d] of seniors) if (!live.has(id)) {
    disposeOwned(d.group); d.tag.element.remove(); d.trayTag.element.remove(); if (d.dev) d.dev.dispose(); seniors.delete(id);
  }
}

// Debug (window.__officeDirectors): each director's turn and the waiting count that drove it.
export const directorsDebug = () => [...seniors].map(([id, d]) => ({ id, waiting: d.waiting, target: d.dev?.target.rot ?? null, rot: d.dev ? +d.dev.root.rotation.y.toFixed(3) : null, chair: +d.chair.rotation.y.toFixed(3) }));

// In-tray hit targets for raycasting (userData.trayOf = person id) and the tray hover label.
export const trayHits = () => [...seniors.values()].map((d) => d.tray.hit);
export function trayHover(personId) {
  for (const [id, d] of seniors) {
    const n = d.tray.n, hov = id === personId, sig = `${n}|${hov}|${d.mine}`;
    if (sig === d.traySig) continue;   // only rebuilt when the count, the hover or "mine" changes
    d.traySig = sig;
    const txt = hov ? `${n} waiting${d.mine && n ? ' · click or press N' : ''}` : n > INTRAY_MAX ? `+${n - INTRAY_MAX}` : '';
    d.trayTag.visible = n > 0 && txt !== '';
    d.trayTag.element.textContent = txt;
  }
}

// devs: agent key -> Dev; queues: owner id -> Devs placed in that owner's senior queue (built once per
// feed update by main). Chairs only tween rotations. Returns true while a desk spawns or fades or a
// director moves or turns (the shadow map must be redrawn now).
export function tickDesks(dt, t, devs, queues) {
  const n = now();
  let tweening = false;
  for (const [key, d] of desks) {
    if (d.dying || d.group.scale.x < 1) tweening = true;
    if (d.dying) {
      const u = Math.min(1, (n - d.dying) / FADE);
      d.group.traverse((o) => { if (o.material) o.material.opacity = 1 - u; });
      if (u >= 1) { disposeOwned(d.group); desks.delete(key); }
      continue;
    }
    if (d.group.scale.x < 1) d.group.scale.setScalar(Math.max(0.001, easeOut(Math.min(1, (n - d.born) / SPAWN))));
    // Swivel: askew when empty; turned towards its dev getting up or coming back; with the dev when seated.
    const occ = devs.get(key);
    let goal = d.askew, rate = 3;
    if (occ && !occ.leaving) {
      const dx = occ.root.position.x - d.group.position.x, dz = occ.root.position.z - (d.group.position.z - 0.75), dist = Math.hypot(dx, dz);
      if (dist < 0.12 && occ.target.pose === 'desk') { goal = occ.body.rotation.y; rate = 14; }   // seated: fidget and happy spin
      else if (dist < 2.2) { goal = Math.atan2(dx, dz); rate = 8; }
    }
    d.chair.rotation.y = lerpAngle(d.chair.rotation.y, goal, 1 - Math.exp(-rate * dt));
  }
  for (const [id, d] of seniors) {
    if (d.dev) {
      // Turn towards an agent arriving at my queue (walking, within 4 m), then back to the queue.
      const me = d.dev.root.position;
      let arriving = null, best = 4;
      for (const dev of queues.get(id) || []) {
        if (dev.zone !== 'senior' || dev.leaving) continue;
        const p = dev.root.position, walking = Math.hypot(dev.target.x - p.x, dev.target.z - p.z) > 0.1, dist = Math.hypot(p.x - me.x, p.z - me.z);
        if (walking && dist < best) { best = dist; arriving = p; }
      }
      if (arriving) d.dev.target.rot = Math.atan2(arriving.x - me.x, arriving.z - me.z);
      d.dev.tick(dt, t, null);
      if (d.dev.moving || arriving) tweening = true;   // a director turning moves their shadow
    }
    d.chair.rotation.y = d.dev ? d.dev.root.rotation.y - Math.PI : 0;   // the chair turns with the director
  }
  return tweening;
}
