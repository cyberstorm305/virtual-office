// Desk props and small furniture, ported from office3d.html: laptop screens, angled nameplates,
// mugs with steam (+1 empty cup per hour running), seeded desk plants, the cobweb on a stuck
// agent's laptop, the in-tray and director's mug on exec desks, the coffee machine and the
// meeting-table water jugs. Geometries and plain materials are shared caches; the only per-desk
// GPU resources are two canvas textures (screen, nameplate), redrawn in place (needsUpdate) and
// disposed with the desk (texture.userData.owned). All text is drawn with fillText.
import { THREE, scene, box, std, canvasTex, legMat } from './scene.js';
import { hash } from './triage.js';
import { needsAttention } from './state.js';

// ------------------------------------------------------------------ shared caches
const mugGeo = new THREE.CylinderGeometry(0.06, 0.06, 0.13, 12);
const MATS = new Map();
export const mat = (c) => { let m = MATS.get(c); if (!m) { m = std(c); MATS.set(c, m); } return m; };
const MUG_COLORS = ['#e2604f', '#3d8bd9', '#ffd166', '#3fa66b', '#9a5bd1', '#2bb3a8', '#f4f1ea', '#e89b2f'];
const EMPTY_COLORS = ['#d9d4c8', '#c8d4d9', '#d9c8c8', '#cfd9c8'];
const EMPTY_POS = [[0.62, -0.02], [0.42, 0.13], [0.63, 0.19], [0.34, -0.3]];
const laptopMat = std('#9aa1ad'), stickerMat = std('#19a09b');
const screenGeo = new THREE.PlaneGeometry(0.45, 0.29), plateFaceGeo = new THREE.PlaneGeometry(0.38, 0.12), stickerGeo = new THREE.CircleGeometry(0.06, 16);
const plateBody = std('#0a1c26'), plateEdge = std('#19a09b', { emissive: '#19a09b', emissiveIntensity: 0.3 });
const sheetGeo = new THREE.BoxGeometry(0.34, 0.012, 0.25), sheetMat = std('#fbfbf8'), trayHitGeo = new THREE.BoxGeometry(0.6, 0.45, 0.5);
const hitMat = new THREE.MeshBasicMaterial({ visible: false });
export const INTRAY_MAX = 10;

const puffTex = canvasTex(64, 64, (g, w, h) => { const r = g.createRadialGradient(32, 32, 2, 32, 32, 30); r.addColorStop(0, 'rgba(255,255,255,0.9)'); r.addColorStop(1, 'rgba(255,255,255,0)'); g.fillStyle = r; g.fillRect(0, 0, w, h); });
const webMat = new THREE.SpriteMaterial({ map: canvasTex(128, 128, (g) => {
  g.strokeStyle = 'rgba(235,238,242,0.9)'; g.lineWidth = 1.6;
  for (let i = 0; i < 6; i++) { const a = i * Math.PI / 12; g.beginPath(); g.moveTo(0, 0); g.lineTo(Math.cos(a) * 128, Math.sin(a) * 128); g.stroke(); }
  for (let r = 22; r < 128; r += 22) { g.beginPath(); for (let i = 0; i <= 6; i++) { const a = i * Math.PI / 12, rr = r * (0.85 + (i % 2) * 0.12); g.lineTo(Math.cos(a) * rr, Math.sin(a) * rr); } g.stroke(); }
}), transparent: true, depthWrite: false });

// ------------------------------------------------------------------ steam (moves existing sprites only)
const steamers = new Set();
function makeSteam(parent, x, y, z) {
  const sprites = [0, 1, 2].map(() => {
    const m = new THREE.SpriteMaterial({ map: puffTex, transparent: true, depthWrite: false, opacity: 0 });
    m.userData.owned = true;   // disposed with its desk; the puff texture is shared
    const s = new THREE.Sprite(m); parent.add(s); return s;
  });
  const st = { sprites, x, y, z, phase: (hash(`${x}|${z}|${steamers.size}`) % 100) / 100, on: true, group: parent };
  steamers.add(st);
  return st;
}
export function tickProps(t) {
  for (const st of steamers) {
    let root = st.group; while (root.parent) root = root.parent;
    if (root !== scene) { steamers.delete(st); continue; }   // its desk was removed
    for (let k = 0; k < 3; k++) {
      const f = (t * 0.3 + st.phase + k / 3) % 1, s = st.sprites[k];
      s.visible = st.on;
      s.position.set(st.x + Math.sin((f + k) * 6) * 0.02, st.y + f * 0.32, st.z);
      s.material.opacity = 0.45 * Math.sin(f * Math.PI); s.scale.setScalar(0.08 + f * 0.1);
    }
  }
}
export function stopSteam(group) { for (const st of steamers) { let o = st.group; while (o && o !== group) o = o.parent; if (o === group) steamers.delete(st); } }

// ------------------------------------------------------------------ plants: 4 kinds on one pot, one visible
const POT_COLORS = ['#b56a3c', '#f1efe8', '#19a09b', '#1f3a4d'];
const potGeo = new THREE.CylinderGeometry(0.09, 0.07, 0.14, 10);
const succGeo = new THREE.IcosahedronGeometry(0.075, 0), coneGeo = new THREE.ConeGeometry(0.035, 0.17, 5), cactusGeo = new THREE.CylinderGeometry(0.045, 0.05, 0.22, 8);
const armGeo = new THREE.CylinderGeometry(0.022, 0.022, 0.09, 6), leafGeo = new THREE.SphereGeometry(0.07, 6, 5), stemGeo = new THREE.CylinderGeometry(0.01, 0.012, 0.18, 5);
const greens = ['#4f9d5d', '#79b86a', '#2f7d4a'].map((c) => std(c));
function plantSet(parent, x, y, z, k = 1) {
  const root = new THREE.Group(); root.position.set(x, y, z); root.scale.setScalar(k); parent.add(root);
  const pot = new THREE.Mesh(potGeo, mat(POT_COLORS[0])); pot.position.y = 0.07; pot.castShadow = true; root.add(pot);
  const mesh = (geo, m, px, py, pz, grp) => { const o = new THREE.Mesh(geo, m); o.position.set(px, py, pz); o.castShadow = true; grp.add(o); return o; };
  const kinds = [0, 1, 2, 3].map(() => { const g = new THREE.Group(); g.position.y = 0.14; g.visible = false; root.add(g); return g; });
  for (const [a, h] of [[0, 0.04], [2.1, 0.03], [4.2, 0.05]]) mesh(succGeo, greens[1], Math.cos(a) * 0.05, h, Math.sin(a) * 0.05, kinds[0]).scale.y = 0.7;
  mesh(cactusGeo, greens[2], 0, 0.11, 0, kinds[1]); mesh(armGeo, greens[2], 0.06, 0.12, 0, kinds[1]); mesh(armGeo, greens[2], -0.05, 0.16, 0, kinds[1]);
  mesh(stemGeo, greens[2], 0, 0.09, 0, kinds[2]); mesh(leafGeo, greens[0], 0.06, 0.17, 0, kinds[2]).scale.set(1, 0.35, 0.7); mesh(leafGeo, greens[0], -0.06, 0.13, 0, kinds[2]).scale.set(1, 0.35, 0.7);
  for (let i = 0; i < 6; i++) { const a = i / 6 * Math.PI * 2, c = mesh(coneGeo, greens[i % 3], Math.cos(a) * 0.04, 0.09, Math.sin(a) * 0.04, kinds[3]); c.rotation.set(Math.sin(a) * 0.6, 0, -Math.cos(a) * 0.6); }
  return { root, pot, kinds, base: k, sig: '' };
}
function setPlant(set, seed, grow) {
  const sig = `${seed}|${grow.toFixed(2)}`; if (sig === set.sig) return; set.sig = sig;
  set.kinds.forEach((g, i) => { g.visible = i === seed % 4; });
  set.pot.material = mat(POT_COLORS[(seed >>> 3) % 4]);
  set.root.scale.setScalar(set.base * grow);
}

const cup = (parent, x, y, z, color, k = 1) => { const m = new THREE.Mesh(mugGeo, mat(color)); m.position.set(x, y, z); m.scale.setScalar(k); m.castShadow = true; parent.add(m); return m; };
const ownedTex = (w, h) => { const t = canvasTex(w, h, () => {}); t.userData.owned = true; return t; };
const ownedMat = (map) => { const m = new THREE.MeshBasicMaterial({ map }); m.userData.owned = true; return m; };
const clip = (g, txt, maxW) => { txt = String(txt); if (g.measureText(txt).width <= maxW) return txt; while (txt.length > 1 && g.measureText(txt + '…').width > maxW) txt = txt.slice(0, -1); return txt + '…'; };

// ------------------------------------------------------------------ laptop screen
const CODE_COLORS = ['#8b949e', '#58a6ff', '#d2a8ff', '#7ee787', '#ffa657'];
// mode: off | working | waiting | blocked | idle | saver
function drawScreen(tex, mode, a, ownerFirst) {
  const g = tex.image.getContext('2d'), w = 256, h = 166, proj = a?.project || '';
  g.textBaseline = 'alphabetic'; g.textAlign = 'left'; g.globalAlpha = 1;
  if (mode === 'off') { g.fillStyle = '#05070a'; g.fillRect(0, 0, w, h); }
  else if (mode === 'working') {
    g.fillStyle = '#0d1117'; g.fillRect(0, 0, w, h); g.fillStyle = '#161b22'; g.fillRect(0, 0, w, 32);
    g.fillStyle = '#19a09b'; g.fillRect(8, 28, 112, 4);
    g.fillStyle = '#75e6e2'; g.font = '700 20px Poppins, system-ui, sans-serif'; g.fillText(clip(g, proj || a.name, 230), 12, 22);
    let seed = hash(a.key);
    for (let i = 0; i < 6; i++) { seed = Math.imul(seed ^ (seed >>> 13), 1274126177) >>> 0; const ind = (seed % 3) * 18, len = 50 + (seed >>> 4) % 110; g.fillStyle = CODE_COLORS[(seed >>> 9) % 5]; g.globalAlpha = 0.85; g.fillRect(16 + ind, 50 + i * 18, len, 7); }
    g.globalAlpha = 1;
  } else if (mode === 'saver') {
    g.fillStyle = '#05090c'; g.fillRect(0, 0, w, h);
    g.fillStyle = '#19a09b'; g.globalAlpha = 0.35; g.beginPath(); g.arc(w / 2, h / 2, 14, 0, 7); g.fill(); g.globalAlpha = 1;
  } else {
    const [txt, col, bg] = mode === 'blocked' ? ['⛔ blocked', '#ff7b73', '#1d0d0d']
      : mode === 'idle' ? ['💬 your turn', '#f2c063', '#1a1405']
      : [ownerFirst ? `⏳ waiting for ${ownerFirst}` : '⏳ waiting', '#f2c063', '#1a1405'];
    g.fillStyle = bg; g.fillRect(0, 0, w, h); g.fillStyle = col; g.textAlign = 'center';
    g.font = '700 24px Poppins, system-ui, sans-serif'; g.fillText(clip(g, txt, w - 16), w / 2, 78);
    g.fillStyle = '#9ca3af'; g.font = '400 18px Poppins, system-ui, sans-serif'; g.fillText(clip(g, proj, w - 24), w / 2, 112);
  }
  tex.needsUpdate = true;
}
function drawPlate(tex, name, proj, slow) {
  const g = tex.image.getContext('2d'), w = 320, h = 112;
  g.clearRect(0, 0, w, h); g.fillStyle = '#0a1c26'; g.fillRect(0, 0, w, h);
  g.fillStyle = '#19a09b'; g.fillRect(0, h - 8, w, 8);
  g.textAlign = 'center'; g.textBaseline = 'alphabetic';
  g.fillStyle = '#fff'; g.font = '700 36px Poppins, system-ui, sans-serif'; g.fillText(clip(g, name, w - (slow ? 70 : 24)), w / 2, 50);
  g.fillStyle = '#9fb3bd'; g.font = '400 24px Poppins, system-ui, sans-serif'; g.fillText(clip(g, proj, w - 24), w / 2, 86);
  if (slow) { g.font = '28px system-ui, sans-serif'; g.textAlign = 'right'; g.fillText('🐢', w - 8, 36); }
  tex.needsUpdate = true;
}

// ------------------------------------------------------------------ dev desk (1.4 x 0.8, top at y 0.99)
export function addDeskProps(g) {
  box(0.5, 0.03, 0.34, laptopMat, 0, 1.005, -0.08, g);
  const lid = box(0.5, 0.34, 0.03, laptopMat, 0, 1.17, 0.1, g); lid.rotation.x = -0.18;
  const screenTex = ownedTex(256, 166);
  const scr = new THREE.Mesh(screenGeo, ownedMat(screenTex)); scr.position.z = -0.017; scr.rotation.y = Math.PI; lid.add(scr);
  const sticker = new THREE.Mesh(stickerGeo, stickerMat); sticker.position.z = 0.017; lid.add(sticker);
  drawScreen(screenTex, 'off');
  const mug = cup(g, 0.5, 1.055, -0.2, '#f4f1ea');
  const steam = makeSteam(g, 0.5, 1.15, -0.2);
  const empties = EMPTY_POS.map(([x, z], k) => { const m = cup(g, x, 1.055, z, EMPTY_COLORS[k], 0.9); m.visible = false; return m; });
  const plant = plantSet(g, -0.52, 0.99, 0.2);
  const web = new THREE.Sprite(webMat); web.position.set(0.12, 1.24, 0.02); web.scale.setScalar(0.42); web.visible = false; g.add(web);
  const plate = new THREE.Group(); plate.position.set(0.4, 1.04, 0.33); plate.rotation.x = -0.55; g.add(plate);
  box(0.4, 0.14, 0.02, plateBody, 0, 0, 0, plate); box(0.4, 0.014, 0.024, plateEdge, 0, -0.07, 0, plate);
  const plateTex = ownedTex(320, 112);
  const face = new THREE.Mesh(plateFaceGeo, ownedMat(plateTex)); face.position.z = 0.0115; plate.add(face);
  return { screen: { tex: screenTex, sig: '' }, plate: { tex: plateTex, sig: '' }, mug, steam, empties, plant, web };
}

// a: feed agent; ownerFirst: owner's first name; zone: its placement zone; flags: { stuck, slow }; now: server ms
export function updateDeskProps(p, a, ownerFirst, zone, flags, now) {
  const attention = needsAttention(a.state);
  const mode = a.offline ? 'off' : a.parked ? 'saver' : a.state === 'busy' ? 'working' : attention ? a.state : 'saver';
  const ssig = `${mode}|${a.name}|${a.project}|${ownerFirst}`;
  if (ssig !== p.screen.sig) { p.screen.sig = ssig; drawScreen(p.screen.tex, mode, a, ownerFirst); }
  const psig = `${a.name}\n${a.project}\n${flags.slow ? 1 : 0}`;
  if (psig !== p.plate.sig) { p.plate.sig = psig; drawPlate(p.plate.tex, a.name, a.project || '', flags.slow); }
  const ran = Number.isFinite(a.startedAt) ? Math.max(0, now - a.startedAt) : 0;
  setPlant(p.plant, hash(a.key), 0.8 + 0.25 * Math.min(1, ran / (3 * 3600000)));
  p.mug.material = mat(MUG_COLORS[(hash(a.key) >>> 5) % MUG_COLORS.length]);
  p.steam.on = zone === 'desk' && a.state === 'busy' && !a.offline && !a.parked;
  const n = Math.min(4, Math.floor(ran / 3600000));
  p.empties.forEach((m, k) => { m.visible = k < n; });
  p.web.visible = flags.stuck;
}

// ------------------------------------------------------------------ exec desk: in-tray, director's mug, bigger plant
export function addExecProps(g, personId) {
  cup(g, -1.05, 1.07, 0.05, '#f4f1ea', 1.25);
  makeSteam(g, -1.05, 1.22, 0.05);
  setPlant(plantSet(g, -1.05, 1.0, -0.42, 1.6), hash(`person-plant:${personId}`), 1);
  const tray = new THREE.Group(); tray.position.set(0.6, 1.0, 0.38); g.add(tray);
  box(0.42, 0.03, 0.32, legMat, 0, 0.015, 0, tray);
  const sheets = [];
  for (let i = 0; i < INTRAY_MAX; i++) {
    const m = new THREE.Mesh(sheetGeo, sheetMat); m.position.set(Math.sin(i * 2.1) * 0.02, 0.04 + i * 0.022, Math.cos(i * 1.7) * 0.016);
    m.rotation.y = Math.sin(i * 3.3) * 0.12; m.castShadow = true; m.visible = false; tray.add(m); sheets.push(m);
  }
  const hit = new THREE.Mesh(trayHitGeo, hitMat); hit.position.y = 0.2; hit.userData.trayOf = personId; tray.add(hit);
  return { tray, sheets, hit, n: 0 };
}
export function setTray(t, n) { t.n = n; t.sheets.forEach((m, i) => { m.visible = i < Math.min(n, INTRAY_MAX); }); }

// ------------------------------------------------------------------ static: coffee machine, meeting-table jugs
export function addCoffeeCorner() {
  const counter = new THREE.Group(); counter.position.set(14.5, 0, -0.6); scene.add(counter);
  box(0.7, 1.0, 2.2, mat('#c99b6b'), 0, 0.5, 0, counter);
  box(0.76, 0.06, 2.3, mat('#d8cfbf'), 0, 1.03, 0, counter);
  box(0.5, 0.62, 0.46, mat('#3b3f4a'), 0, 1.37, -0.4, counter);                    // the machine
  box(0.05, 0.16, 0.26, std('#7ee787', { emissive: '#7ee787', emissiveIntensity: 0.5 }), -0.26, 1.48, -0.4, counter);
  box(0.3, 0.04, 0.2, mat('#2a2a2e'), -0.12, 1.08, -0.4, counter);
  cup(counter, -0.1, 1.125, 0.35, '#f4f1ea', 0.9); cup(counter, -0.1, 1.125, 0.6, '#e2604f', 0.9); cup(counter, 0.1, 1.125, 0.5, '#3d8bd9', 0.9);
}
const jugGeo = new THREE.CylinderGeometry(0.07, 0.06, 0.22, 12);
const jugMat = new THREE.MeshStandardMaterial({ color: '#8fd0f0', transparent: true, opacity: 0.65, roughness: 0.2 });
export function addTableProps(cx, cz) {
  const jug = new THREE.Mesh(jugGeo, jugMat); jug.position.set(cx + 0.42, 1.105, cz + 0.36); scene.add(jug);
  for (const [dx, dz] of [[-0.4, -0.32], [0.36, -0.4], [-0.44, 0.38]]) cup(scene, cx + dx, 1.05, cz + dz, '#f4f1ea', 0.8);
}
