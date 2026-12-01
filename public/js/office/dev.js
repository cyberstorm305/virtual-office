// A little developer figure (agents, juniors and the seated seniors). Ported from the Dev class in
// ~/MyApps/agent-board/office3d.html: an explicit look model, poses, bubbles, ring and a name tag
// whose text is only ever set with textContent.
import { THREE, CSS2DObject, scene, canvasTex, std } from './scene.js';
import { hash } from './triage.js';

export { hash };
const pick = (arr, h, salt) => arr[(h >>> salt) % arr.length];

const SKIN = ['#f5d0b5', '#e8b48f', '#c98e64', '#a26a42', '#7a4b2a', '#f1c7a0'];
const HAIR = ['#2b2118', '#5a3a22', '#a0622d', '#d9a441', '#8c8c8c', '#b5462f', '#1f2a44', '#e7e1d4'];
const TOP = ['#2d3748', '#3d8bd9', '#3fa66b', '#9a5bd1', '#e2604f', '#2bb3a8', '#d94f8f', '#5a6bd8', '#e89b2f', '#262626'];
const PANTS = ['#3b4a6b', '#2f3542', '#5b4636', '#4a5a3c', '#26324a'];
const ACCENT = ['#e2604f', '#3d8bd9', '#ffd166', '#3fa66b', '#9a5bd1', '#2bb3a8'];
const LOGO = ['</>', '{ }', '$_', '#!', 'λ', '=>', '[ ]', '&&'];
const HEADWEAR = ['none', 'headphones', 'beanie', 'cap', 'headphones', 'none'];

// look = { skin, hairStyle 0..4, hairColor, top, glasses 0|1|2, beard, headphones, hat: "none"|"beanie"|"cap" }
export function lookFromSeed(id) {
  const h = hash(id), hw = pick(HEADWEAR, h, 19);
  return { skin: pick(SKIN, h, 0), hairStyle: (h >>> 11) % 4, hairColor: pick(HAIR, h, 3), top: pick(TOP, h, 7),
           glasses: (h >>> 23) % 3, beard: (h >>> 25) % 5 === 0, headphones: hw === 'headphones', hat: hw === 'beanie' || hw === 'cap' ? hw : 'none' };
}
// people[].avatar (validated by the hub) -> look
export const lookFromAvatar = (a) => ({ skin: a.skin, hairStyle: a.hairStyle, hairColor: a.hairColor, top: a.top,
  glasses: a.glasses ? 1 : 0, beard: !!a.beard, headphones: !!a.headphones, hat: a.hat ? 'cap' : 'none' });

const G = {
  thigh: new THREE.BoxGeometry(0.19, 0.38, 0.21).translate(0, -0.19, 0),
  shin: new THREE.BoxGeometry(0.17, 0.36, 0.19).translate(0, -0.18, 0),
  shoe: new THREE.BoxGeometry(0.2, 0.08, 0.3).translate(0, -0.4, 0.04),
  sole: new THREE.BoxGeometry(0.205, 0.025, 0.31),
  torso: new THREE.CapsuleGeometry(0.26, 0.38, 6, 14),
  arm: new THREE.CapsuleGeometry(0.075, 0.42, 4, 8).translate(0, -0.29, 0),
  hand: new THREE.SphereGeometry(0.085, 12, 8).translate(0, -0.6, 0),
  head: new THREE.SphereGeometry(0.3, 24, 18),
  eye: new THREE.SphereGeometry(0.035, 8, 6),
  hairCap: new THREE.SphereGeometry(0.315, 24, 12, 0, Math.PI * 2, 0, Math.PI * 0.42),
  beard: new THREE.SphereGeometry(0.31, 20, 12, 0, Math.PI * 2, Math.PI * 0.58, Math.PI * 0.42),
  smile: new THREE.TorusGeometry(0.07, 0.016, 6, 14, Math.PI),
  hitbox: new THREE.CylinderGeometry(0.5, 0.5, 2.3, 8).translate(0, 1.15, 0),
};
const hitMat = new THREE.MeshBasicMaterial({ visible: false });
// Every Dev shares its geometries (one per shape), so only per-instance materials need disposing.
const GEOS = new Map();
const geo = (key, make) => { let g = GEOS.get(key); if (!g) { g = make(); GEOS.set(key, g); } return g; };
const RING_RED = new THREE.Color('#d6453d'), RING_TEAL = new THREE.Color('#19a09b');

function bubbleTex(sym, color) {
  return canvasTex(128, 150, (g) => {
    g.fillStyle = color; g.beginPath(); g.arc(64, 62, 56, 0, 7); g.fill();
    g.beginPath(); g.moveTo(44, 108); g.lineTo(64, 146); g.lineTo(84, 108); g.fill();
    g.fillStyle = '#fff'; g.font = '800 82px system-ui, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(sym, 64, 66);
  });
}
const BUBBLES = { blocked: bubbleTex('!', '#d6453d'), idle: bubbleTex('?', '#d99a2b'), sleep: bubbleTex('z', '#8b8f99'), coffee: bubbleTex('☕', '#8a5a36') };
const SPIN_S = 1.2, HOLD_S = 1.3;
const logoTexs = new Map();
function logoTex(text) {
  if (!logoTexs.has(text)) logoTexs.set(text, canvasTex(128, 64, (g, w, h) => {
    g.fillStyle = '#fff'; g.globalAlpha = 0.9; g.font = '800 40px ui-monospace, Menlo, monospace'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(text, w / 2, h / 2 + 2);
  }));
  return logoTexs.get(text);
}

const lerpAngle = (a, b, f) => { const d = ((b - a + Math.PI) % (Math.PI * 2) + Math.PI * 2) % (Math.PI * 2) - Math.PI; return a + d * f; };
// How a state is drawn: waiting jumps like blocked, parked agents nap like finished ones.
export const lookOf = (state, parked) => (parked ? 'done' : state === 'waiting' ? 'blocked' : state);

export class Dev {
  // opts: { junior, tagless, onClick(id) }
  constructor(id, look, opts = {}) {
    this.id = id;
    const h = hash(id);
    this.phase = (h % 1000) / 1000 * Math.PI * 2;
    this.root = new THREE.Group(); scene.add(this.root);
    this.body = new THREE.Group(); this.root.add(this.body);
    this.buildBody(look || lookFromSeed(id));
    this.bubble = new THREE.Sprite(new THREE.SpriteMaterial({ map: BUBBLES.blocked, depthTest: false }));
    this.bubble.scale.set(0.55, 0.65, 1); this.bubble.renderOrder = 10; this.root.add(this.bubble);
    this.ring = new THREE.Mesh(geo('ring', () => new THREE.RingGeometry(0.5, 0.66, 32)), new THREE.MeshBasicMaterial({ color: '#d6453d', transparent: true, opacity: 0.6 }));
    this.ring.rotation.x = -Math.PI / 2; this.ring.position.y = 0.08; this.root.add(this.ring);
    this.hit = new THREE.Mesh(G.hitbox, hitMat); this.hit.userData.devId = id; this.root.add(this.hit);
    this.junior = !!opts.junior; this.tagless = !!opts.tagless || this.junior;
    const tag = document.createElement('div');
    this.tagEls = { stripe: document.createElement('span'), n: document.createElement('div'), chip: document.createElement('span'), badge: document.createElement('span') };
    this.tagEls.full = document.createElement('span'); this.tagEls.full.className = 'full';
    this.tagEls.short = document.createElement('span'); this.tagEls.short.className = 'short';
    this.tagEls.n.append(this.tagEls.full, this.tagEls.short);
    this.tagEls.stripe.className = 'stripe'; this.tagEls.n.className = 'n'; this.tagEls.chip.className = 'chip'; this.tagEls.badge.className = 'badge';
    tag.append(this.tagEls.stripe, this.tagEls.n, this.tagEls.chip, this.tagEls.badge);
    if (opts.onClick) tag.addEventListener('click', () => opts.onClick(id));
    this.tag = new CSS2DObject(tag); this.tag.center.set(0.5, 0); this.root.add(this.tag);
    this.target = { x: 0, z: 0, pose: 'stand', rot: 0 };
    this.state = 'busy'; this.lk = 'busy'; this.leaving = false; this.gray = false; this.offline = false; this.hidden = false;
    this.fidget = 11 + (h % 7); this.spinT = -1; this.holdT = 0; this.pending = null;
    if (this.junior) { this.root.scale.setScalar(0.7); this.hit.visible = false; }
  }

  buildBody(L) {   // everything about the way the dev looks comes from the options object L
    const h = hash(this.id); this.lookModel = L;
    this.colors = { skin: L.skin, hair: L.hairColor, top: L.top, pants: pick(PANTS, h, 10), accent: pick(ACCENT, h, 13) };
    const logo = pick(LOGO, h, 16), hairStyle = L.hairStyle, hoodie = ((h >>> 22) & 1) === 0, glasses = L.glasses, beard = L.beard, hat = L.hat, phones = L.headphones;
    this.logo = logo;
    this.mats = [];
    const M = (c, extra) => { const m = std(c, extra); m.userData.base = new THREE.Color(c); this.mats.push(m); return m; };
    const C = this.colors;
    const skin = M(C.skin), hair = M(C.hair), top = M(C.top), pants = M(C.pants), accent = M(C.accent);
    const dark = M('#1c1c1c'), white = M('#f2f2f2');
    const add = (geo, mat, x = 0, y = 0, z = 0, parent = this.body) => { const m = new THREE.Mesh(geo, mat); m.position.set(x, y, z); m.castShadow = true; parent.add(m); return m; };

    this.legs = [-0.11, 0.11].map((x) => {
      const hip = new THREE.Group(); hip.position.set(x, 0.8, 0); this.body.add(hip);
      add(G.thigh, pants, 0, 0, 0, hip);
      const knee = new THREE.Group(); knee.position.y = -0.38; hip.add(knee);
      add(G.shin, pants, 0, 0, 0, knee); add(G.shoe, white, 0, 0, 0, knee);
      add(G.sole, accent, 0, -0.37, 0.04, knee);
      return { hip, knee };
    });
    this.torso = add(G.torso, top, 0, 1.12, 0);
    const logoPlane = new THREE.Mesh(geo('PlaneGeometry(0.3, 0.15)', () => new THREE.PlaneGeometry(0.3, 0.15)), new THREE.MeshBasicMaterial({ map: logoTex(logo), transparent: true }));
    logoPlane.position.set(0, 1.2, 0.262); this.body.add(logoPlane); this.mats.push(logoPlane.material);
    logoPlane.material.userData.skip = true;
    if (hoodie) {
      const hood = add(geo('TorusGeometry(0.2, 0.075, 8, 18)', () => new THREE.TorusGeometry(0.2, 0.075, 8, 18)), M(new THREE.Color(C.top).multiplyScalar(0.8)), 0, 1.5, -0.06); hood.rotation.x = Math.PI / 2;
      add(geo('CylinderGeometry(0.012, 0.012, 0.16)', () => new THREE.CylinderGeometry(0.012, 0.012, 0.16)), white, -0.07, 1.38, 0.255); add(geo('CylinderGeometry(0.012, 0.012, 0.16)', () => new THREE.CylinderGeometry(0.012, 0.012, 0.16)), white, 0.07, 1.38, 0.255);
      add(geo('BoxGeometry(0.32, 0.12, 0.03)', () => new THREE.BoxGeometry(0.32, 0.12, 0.03)), M(new THREE.Color(C.top).multiplyScalar(0.88)), 0, 0.95, 0.25);
    }
    this.arms = [-0.34, 0.34].map((x) => {
      const sh = new THREE.Group(); sh.position.set(x, 1.45, 0); this.body.add(sh);
      add(G.arm, top, 0, 0, 0, sh); add(G.hand, skin, 0, 0, 0, sh); return sh;
    });
    this.mug = new THREE.Group(); this.mug.position.set(0, -0.66, 0.06); this.arms[0].add(this.mug);
    add(geo('CylinderGeometry(0.075, 0.075, 0.15, 14)', () => new THREE.CylinderGeometry(0.075, 0.075, 0.15, 14)), white, 0, 0, 0, this.mug);
    add(geo('BoxGeometry(0.152, 0.04, 0.152)', () => new THREE.BoxGeometry(0.152, 0.04, 0.152)), accent, 0, 0, 0, this.mug);
    this.head = new THREE.Group(); this.head.position.y = 1.82; this.body.add(this.head);
    add(G.head, skin, 0, 0, 0, this.head);
    this.eyes = [-0.1, 0.1].map((x) => add(G.eye, dark, x, 0.04, 0.275, this.head));
    const mz = beard ? 0.312 : 0.287;
    this.smile = add(G.smile, dark, 0, -0.07, mz, this.head); this.smile.rotation.z = Math.PI;
    this.mouthO = add(geo('SphereGeometry(0.05, 10, 8)', () => new THREE.SphereGeometry(0.05, 10, 8)), M('#7a2a22'), 0, -0.08, mz - 0.01, this.head); this.mouthO.scale.set(1, 1.25, 0.5);
    if (beard) add(G.beard, hair, 0, 0, 0.005, this.head);
    if (glasses) {
      const frame = M('#1c1c1c');
      for (const x of [-0.1, 0.1]) {
        const ring = add(geo(`glasses${glasses}`, () => new THREE.TorusGeometry(0.075, 0.013, 6, glasses === 1 ? 18 : 4)), frame, x, 0.04, 0.3, this.head);
        if (glasses === 2) ring.rotation.z = Math.PI / 4;
      }
      add(geo('BoxGeometry(0.06, 0.015, 0.015)', () => new THREE.BoxGeometry(0.06, 0.015, 0.015)), frame, 0, 0.05, 0.3, this.head);
    }
    const hatted = hat !== 'none';
    if (!hatted && hairStyle !== 4) { const cap = add(G.hairCap, hair, 0, 0, 0, this.head); cap.rotation.x = -0.28; }
    if (hairStyle === 1 && !hatted) add(geo('BoxGeometry(0.5, 0.48, 0.12)', () => new THREE.BoxGeometry(0.5, 0.48, 0.12)), hair, 0, -0.16, -0.22, this.head);
    if (hairStyle === 2 && !hatted) add(geo('SphereGeometry(0.12, 12, 10)', () => new THREE.SphereGeometry(0.12, 12, 10)), hair, 0, 0.3, -0.12, this.head);
    if (hairStyle === 3 && !hatted) for (let i = 0; i < 6; i++) {
      const a = (i / 6) * Math.PI * 2, sp = add(geo('ConeGeometry(0.07, 0.2, 6)', () => new THREE.ConeGeometry(0.07, 0.2, 6)), hair, Math.cos(a) * 0.15, 0.3, Math.sin(a) * 0.15 - 0.03, this.head);
      sp.rotation.set(Math.sin(a) * 0.5, 0, -Math.cos(a) * 0.5);
    }
    if (hat === 'beanie') {
      add(geo('SphereGeometry(0.335, 24, 12, 0, Math.PI * 2, 0, Math.PI * 0.5)', () => new THREE.SphereGeometry(0.335, 24, 12, 0, Math.PI * 2, 0, Math.PI * 0.5)), accent, 0, 0.02, 0, this.head);
      const band = add(geo('TorusGeometry(0.33, 0.055, 8, 28)', () => new THREE.TorusGeometry(0.33, 0.055, 8, 28)), M(new THREE.Color(C.accent).multiplyScalar(0.8)), 0, 0.05, 0, this.head); band.rotation.x = Math.PI / 2;
      add(geo('SphereGeometry(0.08, 10, 8)', () => new THREE.SphereGeometry(0.08, 10, 8)), M(new THREE.Color(C.accent).multiplyScalar(0.8)), 0, 0.37, 0, this.head);
    } else if (hat === 'cap') {
      add(geo('SphereGeometry(0.325, 24, 12, 0, Math.PI * 2, 0, Math.PI * 0.45)', () => new THREE.SphereGeometry(0.325, 24, 12, 0, Math.PI * 2, 0, Math.PI * 0.45)), accent, 0, 0.03, 0, this.head);
      const brim = add(geo('CylinderGeometry(0.22, 0.22, 0.025, 20)', () => new THREE.CylinderGeometry(0.22, 0.22, 0.025, 20)), M(new THREE.Color(C.accent).multiplyScalar(0.75)), 0, 0.1, 0.27, this.head);
      brim.scale.set(1, 1, 0.75); brim.rotation.x = 0.12;
    }
    if (phones) {
      add(geo('TorusGeometry(0.335, 0.03, 8, 24, Math.PI)', () => new THREE.TorusGeometry(0.335, 0.03, 8, 24, Math.PI)), dark, 0, 0.02, 0, this.head);
      for (const x of [-0.33, 0.33]) { const cup = add(geo('CylinderGeometry(0.11, 0.11, 0.09, 16)', () => new THREE.CylinderGeometry(0.11, 0.11, 0.09, 16)), accent, x, 0, 0, this.head); cup.rotation.z = Math.PI / 2; }
    }
    if (this.gray) { this.gray = false; this.applyGray(true); }
  }

  rebuild(L) {   // re-skin in place (a person changed their avatar)
    const gray = this.gray;
    for (const m of this.mats) m.dispose();   // geometries are shared (GEOS); textures are cached (logoTex)
    this.body.clear(); this.gray = gray; this.buildBody(L);
  }

  applyGray(gray) {
    if (gray === this.gray) return;
    this.gray = gray;
    for (const m of this.mats) {
      if (m.userData.skip) { m.opacity = gray ? 0.4 : 1; continue; }
      const c = m.userData.base.clone();
      if (gray) { const hsl = {}; c.getHSL(hsl); c.setHSL(0, 0, hsl.l * 0.9); }
      m.color.copy(c);
    }
  }

  // Grey materials and the "💤 Mac offline" tag.
  setOffline(offline) {
    this.offline = !!offline;
    this.applyGray(this.offline || this.state === 'stopped');
    if (this.offline) { this.tagEls.chip.textContent = '💤 Mac offline'; this.tag.element.classList.add('offline'); }
    else this.tag.element.classList.remove('offline');
  }

  // tag: { name, short (compact desk label), chip, accent, title, badge, mini, mine, stuck }
  setTag(tag) {
    const div = this.tag.element, e = this.tagEls;
    div.className = 'tag ' + this.lk + (tag.mini ? ' mini' : '') + (tag.mine ? ' mine' : '') + (this.offline ? ' offline' : '') + (tag.stuck ? ' stuck' : '');
    e.full.textContent = tag.name; e.short.textContent = tag.short || tag.name;
    e.chip.textContent = this.offline ? '💤 Mac offline' : tag.chip;
    e.badge.textContent = tag.badge || '';
    e.stripe.style.background = tag.accent || 'transparent';
    div.title = tag.title || '';
  }

  // state drives the pose/bubble; target = { x, z, pose: 'desk'|'sofa'|'stand', rot, lead, meet, sip, bubble }
  // During a happy spin the new target waits until the spin is over (then the dev gets up).
  update(state, parked, target, teleport) {
    this.state = state; this.lk = lookOf(state, parked);
    if (this.holdT > 0) this.pending = target; else this.target = target;
    if (teleport) this.root.position.set(target.x, 0, target.z);
    this.applyGray(this.offline || state === 'stopped');
  }

  // Seated at a dev-floor desk (not walking, not in the meeting room).
  seatedAtDesk() {
    const tg = this.target, p = this.root.position;
    return tg.pose === 'desk' && !tg.meet && Math.hypot(tg.x - p.x, tg.z - p.z) < 0.15;
  }
  // One 360° spin on the chair; with hold, the dev stays seated until it is over.
  happySpin(hold = true) {
    this.spinT = 0;
    if (hold) { this.holdT = HOLD_S; this.pending = null; }
  }

  tick(dt, t, hoveredId) {
    if (this.holdT > 0) { this.holdT -= dt; if (this.holdT <= 0 && this.pending) { this.target = this.pending; this.pending = null; } }
    let spin = 0;
    if (this.spinT >= 0) {
      this.spinT += dt; const u = this.spinT / SPIN_S;
      if (u >= 1) this.spinT = -1; else spin = Math.PI * 2 * (u < 0.5 ? 2 * u * u : 1 - Math.pow(-2 * u + 2, 2) / 2);
    }
    const p = this.root.position, tg = this.target;
    const dx = tg.x - p.x, dz = tg.z - p.z, dist = Math.hypot(dx, dz);
    const walking = dist > 0.05;
    this.moving = walking || this.spinT >= 0;   // main redraws the shadow map while any dev moves
    if (walking) {
      const step = Math.min(dist, 3.2 * dt);
      p.x += (dx / dist) * step; p.z += (dz / dist) * step;
      this.root.rotation.y = lerpAngle(this.root.rotation.y, Math.atan2(dx, dz), Math.min(1, dt * 10));
    } else {
      p.x = tg.x; p.z = tg.z;
      this.root.rotation.y = lerpAngle(this.root.rotation.y, tg.rot || 0, Math.min(1, dt * 6));
    }
    const pose = walking ? 'walk' : tg.pose;
    const lk = this.offline ? 'offline' : this.lk, T = t + this.phase;
    const [armL, armR] = this.arms, [legL, legR] = this.legs;
    let bodyY = 0, headX = 0, headZ = 0, eyeY = 1, sway = 0;
    armL.rotation.set(0, 0, -0.12); armR.rotation.set(0, 0, 0.12);
    for (const l of this.legs) { l.hip.rotation.x = 0; l.knee.rotation.x = 0; }
    this.mug.visible = false;
    this.body.rotation.z = 0;

    if (pose === 'walk') {
      const s = Math.sin(T * 10);
      legL.hip.rotation.x = s * 0.6; legR.hip.rotation.x = -s * 0.6;
      legL.knee.rotation.x = Math.max(0, -s) * 0.7; legR.knee.rotation.x = Math.max(0, s) * 0.7;
      armL.rotation.x = -s * 0.5; armR.rotation.x = s * 0.5;
      bodyY = Math.abs(Math.cos(T * 10)) * 0.05;
    } else if (pose === 'desk' || pose === 'sofa') {
      bodyY = -0.3;
      for (const l of this.legs) { l.hip.rotation.x = -Math.PI / 2; l.knee.rotation.x = Math.PI / 2; }
      if (pose === 'desk' && lk !== 'offline') {
        armL.rotation.set(-1.25 + Math.sin(T * 18) * 0.07, 0, 0.22);
        armR.rotation.set(-1.25 + Math.sin(T * 18 + 2) * 0.07, 0, -0.22);
        headX = 0.12 + Math.sin(T * 1.6) * 0.03;
      } else if (pose === 'desk') {   // Mac offline: slumped over the desk, asleep
        armL.rotation.set(-1.1, 0, 0.3); armR.rotation.set(-1.1, 0, -0.3);
        headX = 0.45; eyeY = 0.15;
      } else {
        armL.rotation.set(-0.3, 0, -0.25); armR.rotation.set(-0.3, 0, 0.25);
        headZ = 0.32; headX = 0.18; eyeY = 0.15;
        sway = Math.sin(T * 1.4) * 0.01;
      }
    } else if (tg.sip) {   // at the coffee machine
      armL.rotation.set(-1.9 + Math.sin(T * 2.2) * 0.12, 0, -0.1); this.mug.visible = true;
    } else if (lk === 'blocked') {
      bodyY = Math.abs(Math.sin(T * 6)) * 0.22;
      armL.rotation.z = -(2.65 + Math.sin(T * 13) * 0.35);
      armR.rotation.z = 2.65 + Math.sin(T * 13 + Math.PI) * 0.35;
    } else if (lk === 'idle') {
      armR.rotation.z = 2.6 + Math.sin(T * 7) * 0.35;
      armL.rotation.set(-1.0, 0, -0.1); this.mug.visible = true;
      this.body.rotation.z = Math.sin(T * 2) * 0.04;
    }
    // Seated at a dev desk: the happy spin and an occasional seeded fidget (devs aren't in sync).
    let sw = 0;
    if (pose === 'desk' && !tg.meet && !this.tagless && lk !== 'offline') { const c = (t + this.phase * 3) % this.fidget; if (c < 2) sw = 0.17 * Math.sin(c * Math.PI / 2); }
    this.body.rotation.y = pose === 'desk' && !this.tagless ? spin + sw : 0;
    this.body.position.y = bodyY;
    this.torso.scale.set(1, 1 + sway * 2, 1);
    this.head.rotation.set(headX, 0, headZ);
    for (const e of this.eyes) e.scale.y = eyeY;
    this.smile.visible = lk !== 'blocked' && pose !== 'sofa'; this.mouthO.visible = lk === 'blocked' && pose !== 'sofa';

    const bub = tg.bubble && !walking ? BUBBLES[tg.bubble] : lk === 'blocked' ? BUBBLES.blocked : lk === 'idle' ? BUBBLES.idle : (pose === 'sofa' || lk === 'offline') ? BUBBLES.sleep : null;
    this.bubble.visible = !!bub && !walking && !this.junior;
    if (bub && this.bubble.material.map !== bub) { this.bubble.material.map = bub; this.bubble.material.needsUpdate = true; }
    this.bubble.position.set(0.32, 2.55 + bodyY + Math.sin(T * 3) * 0.06 + (pose === 'sofa' ? -0.35 : 0), 0);
    this.ring.visible = (lk === 'blocked' || lk === 'busy') && !walking && !this.tagless;
    if (this.ring.visible && lk === 'blocked') { this.ring.material.color.copy(RING_RED); const k = 1 + (Math.sin(T * 5) + 1) * 0.15; this.ring.scale.set(k, k, k); this.ring.material.opacity = 0.75 - (k - 1) * 1.5; }
    else if (this.ring.visible) { this.ring.material.color.copy(RING_TEAL); this.ring.scale.set(1, 1, 1); this.ring.material.opacity = 0.45; }
    const hovered = hoveredId === this.id;
    // Desk tags are one short line (state on hover); the two desk columns of a pod sit half a row apart.
    const cl = this.tag.element.classList;
    cl.toggle('hover', hovered); cl.toggle('compact', pose === 'desk' && !tg.meet);
    this.tag.position.set(0, tg.meet && !walking ? 2.7 : 0, tg.meet && !walking ? 0 : pose === 'desk' ? (tg.col ? 0.55 : 1.45) : pose === 'sofa' ? 1.0 : 0.45);
    // on the sofas and in the senior queues tags would overlap, so they only show on hover
    this.tag.visible = !this.tagless && !this.hidden && ((pose !== 'sofa' && !(tg.hoverTag && !walking)) || hovered);
  }

  dispose() {
    scene.remove(this.root); this.tag.element.remove();
    for (const m of this.mats) m.dispose();
    this.bubble.material.dispose(); this.ring.material.dispose();   // ring geometry is shared
  }
}
