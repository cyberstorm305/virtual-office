// The office building: renderer, camera, theme, rooms and static furniture. Ported from
// ~/MyApps/agent-board/office3d.html. Office spans x -15..15, z -10..10; the dev floor's back
// wall moves to plan.zMin when a big team needs more pod rows (setDevFloorDepth).
import * as THREE from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { CSS2DRenderer, CSS2DObject } from 'three/addons/renderers/CSS2DRenderer.js';
import { COMPANY_ICONS, companyIconSrc, OFFICE_NAME } from './grouping.js';
import { SOFA_SPOTS, MEETING_TABLES, meetingSeat } from './layout.js';

export { THREE, CSS2DObject };

// ------------------------------------------------------------------ theme
const forced = document.documentElement.dataset.theme;
export const dark = forced ? forced === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
if (!forced) matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => location.reload());
export const P = dark ? {
  bg: '#0a1c26', base: '#1a2024', tileA: '#33312e', tileB: '#2a2826', woodA: '#5a4530', woodB: '#4a3826', carpet: '#2f3d31',
  wall: '#3a3940', wallTop: '#4c4a52', desk: '#7a5a3c', leg: '#2a2a2e', chair: '#202228', sofa: '#4350a8', rug: '#5b3a40',
  hemiSky: '#9aa6c8', hemiGround: '#2a2622', hemi: 0.9, sun: 1.3,
} : {
  bg: '#efe9df', base: '#cdbfa6', tileA: '#f1ede6', tileB: '#e2dccf', woodA: '#dcb98d', woodB: '#c9a374', carpet: '#b9cbb2',
  wall: '#f4f0e8', wallTop: '#d8cfbf', desk: '#c99b6b', leg: '#4a4a50', chair: '#3b3f4a', sofa: '#5a6bd8', rug: '#e8b4b8',
  hemiSky: '#ffffff', hemiGround: '#b9a98e', hemi: 1.15, sun: 1.7,
};

// ------------------------------------------------------------------ renderer / scene
export const stage = document.getElementById('stage');
export function makeRenderer() {
  try { return new THREE.WebGLRenderer({ antialias: true }); } catch { return null; }
}
export const renderer = makeRenderer();
export const scene = new THREE.Scene();
export const camera = new THREE.PerspectiveCamera(34, 1, 0.1, 300);
export const labelRenderer = new CSS2DRenderer();
export let controls = null;

// ------------------------------------------------------------------ building helpers
export function canvasTex(w, h, draw, repeat) {
  const c = document.createElement('canvas'); c.width = w; c.height = h;
  draw(c.getContext('2d'), w, h);
  const t = new THREE.CanvasTexture(c);
  t.colorSpace = THREE.SRGBColorSpace; t.anisotropy = 4;
  if (repeat) { t.wrapS = t.wrapT = THREE.RepeatWrapping; t.repeat.set(...repeat); }
  return t;
}
export const std = (color, extra = {}) => new THREE.MeshStandardMaterial({ color, roughness: 0.85, ...extra });
// Box geometries are shared per size, so desks that come and go never allocate new ones.
const BOX_GEOS = new Map();
export function boxGeo(w, h, d) {
  const key = `${w}|${h}|${d}`;
  let g = BOX_GEOS.get(key);
  if (!g) { g = new THREE.BoxGeometry(w, h, d); BOX_GEOS.set(key, g); }
  return g;
}
export function box(w, h, d, mat, x = 0, y = 0, z = 0, parent = scene, geometry = boxGeo(w, h, d)) {
  const m = new THREE.Mesh(geometry, mat);
  m.position.set(x, y, z); m.castShadow = true; m.receiveShadow = true; parent.add(m); return m;
}
// A CSS2D label whose text is set with textContent only.
export function label(text, cls, x, y, z, parent = scene) {
  const div = document.createElement('div'); div.className = cls; div.textContent = text;
  const o = new CSS2DObject(div); o.position.set(x, y, z); parent.add(o); return o;
}

export const deskMat = std(P.desk), legMat = std(P.leg), chairMat = std(P.chair);
export const execWood = std(dark ? '#5b3f2a' : '#8a5a36');

// Swivel chair: 5-star base, gas-lift post and a seat+back group (static in 14a; 14b animates it).
const starArm = new THREE.BoxGeometry(0.3, 0.03, 0.05).translate(0.15, 0, 0), postGeo = new THREE.CylinderGeometry(0.03, 0.03, 0.34, 8);
const seatGeo = new THREE.BoxGeometry(0.62, 0.1, 0.58), backGeo = new THREE.BoxGeometry(0.62, 0.7, 0.1), backTallGeo = new THREE.BoxGeometry(0.62, 0.95, 0.1);
const restGeo = new THREE.BoxGeometry(0.7, 0.08, 0.1), casterGeo = new THREE.SphereGeometry(0.03, 6, 5);
export function swivelChair(parent, x, z, k = 1, tall = false, rot = 0) {
  const base = new THREE.Group(); base.position.set(x, 0, z); base.scale.setScalar(k); base.rotation.y = rot; parent.add(base);
  for (let i = 0; i < 5; i++) {
    const arm = new THREE.Mesh(starArm, legMat); arm.rotation.y = i * Math.PI * 2 / 5; arm.position.y = 0.07; arm.castShadow = true; base.add(arm);
    const c = new THREE.Mesh(casterGeo, legMat); c.position.set(Math.cos(arm.rotation.y) * -0.3, 0.04, Math.sin(arm.rotation.y) * 0.3); base.add(c);
  }
  const post = new THREE.Mesh(postGeo, legMat); post.position.y = 0.25; base.add(post);
  const swivel = new THREE.Group(); base.add(swivel);
  const seat = new THREE.Mesh(seatGeo, chairMat); seat.position.y = 0.45; seat.castShadow = true; swivel.add(seat);
  const back = new THREE.Mesh(tall ? backTallGeo : backGeo, chairMat); back.position.set(0, tall ? 0.95 : 0.85, -0.3); back.castShadow = true; swivel.add(back);
  if (tall) { const rest = new THREE.Mesh(restGeo, chairMat); rest.position.set(0, 1.46, -0.3); swivel.add(rest); }
  return swivel;
}

function sofa(parent, x, z, rot = 0, k = 1) {
  const g = new THREE.Group(); g.position.set(x, 0, z); g.rotation.y = rot; g.scale.setScalar(k); parent.add(g);
  const sm = std(P.sofa), sd = std(new THREE.Color(P.sofa).multiplyScalar(0.8));
  box(3.2, 0.42, 0.9, sd, 0, 0.21, 0, g); box(3.2, 0.8, 0.3, sm, 0, 0.7, -0.45, g);
  box(0.3, 0.65, 0.95, sm, -1.6, 0.42, 0, g); box(0.3, 0.65, 0.95, sm, 1.6, 0.42, 0, g);
  box(0.5, 0.35, 0.14, std('#ffd166'), -1.15, 0.65, -0.25, g).rotation.z = 0.25;
  return g;
}
function coffeeTable(parent, x, z, w = 1.4, d = 0.6, y = 0.42, mat = deskMat) {
  box(w, 0.06, d, mat, x, y, z, parent);
  for (const lx of [-(w / 2 - 0.1), w / 2 - 0.1]) box(0.06, y - 0.02, d - 0.1, legMat, x + lx, (y - 0.02) / 2, z, parent);
}
function plant(x, z, s = 1, parent = scene) {
  const g = new THREE.Group(); g.position.set(x, 0, z); g.scale.setScalar(s); parent.add(g);
  const pot = new THREE.Mesh(new THREE.CylinderGeometry(0.32, 0.24, 0.55, 16), std('#b56a3c')); pot.position.y = 0.28; pot.castShadow = true; g.add(pot);
  const leaf = std('#4f9d5d');
  [[0, 1.0, 0, 0.45], [0.22, 0.8, 0.1, 0.32], [-0.2, 0.85, -0.08, 0.34], [0.05, 1.35, 0.05, 0.3]].forEach(([lx, ly, lz, r]) => {
    const m = new THREE.Mesh(new THREE.IcosahedronGeometry(r, 0), leaf); m.position.set(lx, ly, lz); m.castShadow = true; g.add(m);
  });
  return g;
}

// Team logos: a fixed list keyed by team slug (never built from user data).
// (The list itself lives in grouping.js so the 2D view can use it without Three.js.)
export { COMPANY_ICONS, companyIconSrc };
const iconImgs = {};   // slug -> loaded Image, or null when it failed to load (signs/plates then draw without it)
export const companyImage = (slug) => iconImgs[slug] || null;
const loadIcon = (slug) => new Promise((res) => {
  const im = new Image(); im.width = im.height = 128;   // an SVG with only a viewBox needs an explicit size for drawImage
  im.onload = () => { iconImgs[slug] = im; res(); }; im.onerror = () => { iconImgs[slug] = null; res(); };
  im.src = COMPANY_ICONS[slug];
});
function officeSign(g, w, h) {   // the office's own name on a navy plate (text only)
  g.fillStyle = '#0a1c26'; g.beginPath(); g.roundRect(0, 0, w, h, h * 0.16); g.fill();
  g.strokeStyle = '#19a09b'; g.lineWidth = Math.max(2, h * 0.025); g.beginPath(); g.roundRect(h * 0.03, h * 0.03, w - h * 0.06, h - h * 0.06, h * 0.13); g.stroke();
  const name = OFFICE_NAME || 'Our office';
  let size = h * 0.4; g.font = `700 ${size}px Poppins, system-ui, sans-serif`;
  while (size > h * 0.16 && g.measureText(name).width > w * 0.86) { size -= 2; g.font = `700 ${size}px Poppins, system-ui, sans-serif`; }
  const grad = g.createLinearGradient(w * 0.2, 0, w * 0.8, 0); grad.addColorStop(0, '#19a09b'); grad.addColorStop(1, '#75e6e2');
  g.fillStyle = grad; g.textAlign = 'center'; g.textBaseline = 'alphabetic'; g.fillText(name, w / 2, h * 0.58);
  g.fillStyle = '#cfe3e8'; g.font = `400 ${h * 0.17}px Poppins, system-ui, sans-serif`; g.fillText('virtual office', w / 2, h * 0.82);
}

// ------------------------------------------------------------------ camera
const view = { zMin: -10 };
export function frameCamera() {
  const depth = 10 - view.zMin, k = 1.12 * Math.max(1, 1.5 / camera.aspect) * Math.max(1, depth / 20);
  controls.target.set(0, 0, (10 + view.zMin) / 2 + 0.5);
  camera.position.set(0, 21 * k, controls.target.z + 24.5 * k);
  controls.maxDistance = 70 * Math.max(1, depth / 20);
  controls.update();
}
const CAMS = {   // ?cam=meeting|seniors aims the camera (handy for screenshots)
  meeting: [[9, 0.5, -7.2], [9, 12, 2]],
  jukebox: [[5, 0.9, -0.7], [10.5, 4.5, 5.5]],  // the break-room jukebox, seen from the room
  seniors: [[-8, 0.8, 5], [-8, 8.5, 14]],
  floor: [[-6, 0, -3], [-6, 16, 12]],
  queue: [[-10, 1.2, 5.6], [-10, 4.5, -0.6]],   // from behind the queues, looking at the directors' faces
  board: [[-7.5, 1.75, -10], [-7.5, 2.3, -1.4]],  // the live whiteboard (default floor depth)
  clock: [[-2.2, 2.3, -10], [-2.2, 2.4, -7.2]],
  leaderboard: [[0.6, 1.75, -10], [0.6, 2.2, -5.6]],  // the weekly leaderboard board, right of the clock
  easel: [[6.5, 1.2, -7.6], [7.2, 2.6, -5.0]],    // meeting table 0's board
  desk: [[-13.0, 1.0, -0.3], [-11.0, 2.6, -2.9]], // first pod's front desks, from behind the chairs
  plate: [[-13.0, 1.0, -0.3], [-12.2, 2.5, 2.2]], // the same desks from the front (nameplates)
  tray: [[-11.2, 1.0, 5.6], [-9.6, 3.6, 8.6]],    // the first exec desk and its in-tray
  coffee: [[13.6, 1.0, -0.6], [10.2, 3.4, 2.6]],  // the break-room coffee machine
};
export const camHint = CAMS[new URLSearchParams(location.search).get('cam')] || null;
export function clampTarget() {   // keep the orbit target over the building
  const t = controls.target;
  t.x = Math.max(-15, Math.min(15, t.x)); t.z = Math.max(view.zMin, Math.min(10, t.z)); t.y = Math.max(0, Math.min(4, t.y));
}

// ------------------------------------------------------------------ dev floor (grows with zMin)
let devFloorParts = [], devFloorOwned = [];
const boxMesh = (...args) => box(...args);   // setDevFloorDepth shadows `box` with an uncached variant
const baseMat = std(P.base);
let woodTex, wallMat, trimMat;
export const windowMat = new THREE.MeshStandardMaterial({ color: dark ? '#2b4a6b' : '#bfe3f7', emissive: dark ? '#1b3550' : '#9fd3f2', emissiveIntensity: 0.35 });
export const devFloorSign = { obj: null };
// The whiteboard (boards.js) and the clock hands (ambience.js) hang on the dev floor's back wall.
export const boardGroup = new THREE.Group(), clockGroup = new THREE.Group();
export const CLOCK_POS = { x: -2.2, y: 2.4 };
export function setDevFloorDepth(zMin) {
  zMin = Math.min(-10, zMin);
  if (devFloorParts.length && zMin === view.zMin) return false;
  view.zMin = zMin;
  // These parts are sized by zMin, so they own their geometry (and the floor its material and texture).
  for (const m of devFloorParts) { scene.remove(m); m.geometry.dispose(); }
  for (const o of devFloorOwned) o.dispose();
  devFloorParts = []; devFloorOwned = [];
  const keep = (m) => { devFloorParts.push(m); return m; };
  const box = (w, h, d, mat, x, y, z) => keep(boxMesh(w, h, d, mat, x, y, z, scene, new THREE.BoxGeometry(w, h, d)));
  const depth = 3 - zMin;
  const map = woodTex.clone(); map.repeat.set(5, depth / 3.25); map.needsUpdate = true;
  const fmat = std('#fff', { map });
  devFloorOwned.push(map, fmat);
  const f = keep(new THREE.Mesh(new THREE.BoxGeometry(18, 0.06, depth), fmat));
  f.position.set(-6, 0.03, (3 + zMin) / 2); f.receiveShadow = true; scene.add(f);
  const base = box(18.3, 0.3, depth + 0.3, baseMat, -6.15, -0.15, (3 + zMin) / 2 - 0.15);
  base.castShadow = false;
  box(18.3, 3.2, 0.3, wallMat, -6.15, 1.6, zMin - 0.15);                 // dev floor back wall
  box(18.3, 0.12, 0.34, trimMat, -6.15, 3.24, zMin - 0.15);
  const left = 10 - zMin;                                                      // left wall: zMin..10
  box(0.3, 3.2, left, wallMat, -15.15, 1.6, (10 + zMin) / 2);
  box(0.34, 0.12, left, trimMat, -15.15, 3.24, (10 + zMin) / 2);
  if (zMin < -10) {                                                            // side wall behind the meeting room
    box(0.3, 3.2, -10 - zMin, wallMat, 3.15, 1.6, (zMin - 10) / 2);
    box(0.34, 0.12, -10 - zMin, trimMat, 3.15, 3.24, (zMin - 10) / 2);
  }
  for (let z = 5.5; z > zMin + 1.6; z -= 5.5) {                                 // windows along the left wall
    box(0.06, 1.7, 3, windowMat, -14.97, 1.9, z);
    box(0.1, 0.08, 3.1, trimMat, -14.95, 1.9, z);
    box(0.1, 1.8, 0.08, trimMat, -14.95, 1.9, z);
  }
  boardGroup.position.z = zMin + 0.02; clockGroup.position.z = zMin + 0.02;
  if (devFloorSign.obj) devFloorSign.obj.position.z = zMin;
  sun.shadow.camera.bottom = Math.min(-18, zMin - 8); sun.shadow.camera.updateProjectionMatrix();
  return true;
}
export const getZMin = () => view.zMin;

// ------------------------------------------------------------------ lights
export const sun = new THREE.DirectionalLight('#fff6e8', P.sun);
export const hemi = new THREE.HemisphereLight(P.hemiSky, P.hemiGround, P.hemi);

// ------------------------------------------------------------------ camera easing (in-tray / N)
let camTween = null;
export function easeCamera(pos, target) {
  camTween = { p0: camera.position.clone(), t0: controls.target.clone(), p1: pos.clone(), t1: target.clone(), u: 0 };
}
export const cameraPose = () => [camera.position.clone(), controls.target.clone()];
export function tickCamera(dt) {
  if (!camTween) return;
  camTween.u = Math.min(1, camTween.u + dt / 0.6); const e = camTween.u * camTween.u * (3 - 2 * camTween.u);
  camera.position.lerpVectors(camTween.p0, camTween.p1, e); controls.target.lerpVectors(camTween.t0, camTween.t1, e);
  if (camTween.u >= 1) camTween = null;
}

// ------------------------------------------------------------------ build everything static
export const signs = {};
export const lounge = new THREE.Group();
export let clockFace = null;

export async function buildOffice() {
  await Promise.all(Object.keys(COMPANY_ICONS).map(loadIcon));

  renderer.setPixelRatio(Math.min(devicePixelRatio, 2));
  renderer.shadowMap.enabled = true;
  renderer.shadowMap.type = THREE.PCFSoftShadowMap;
  renderer.shadowMap.autoUpdate = false;   // main.js sets needsUpdate when something casting a shadow moved
  renderer.shadowMap.needsUpdate = true;
  stage.append(renderer.domElement);
  labelRenderer.domElement.className = 'labels';
  stage.append(labelRenderer.domElement);
  scene.background = new THREE.Color(P.bg);
  controls = new OrbitControls(camera, renderer.domElement);
  controls.enableDamping = true;
  controls.maxPolarAngle = Math.PI * 0.44;
  controls.minDistance = camHint ? 2 : 8;
  controls.maxDistance = 70;

  scene.add(hemi);
  sun.position.set(-10, 22, 14);
  sun.castShadow = true;
  sun.shadow.mapSize.set(2048, 2048);
  Object.assign(sun.shadow.camera, { left: -22, right: 22, top: 18, bottom: -18, near: 1, far: 80 });
  sun.shadow.bias = -0.0005;
  scene.add(sun);

  // floors: senior strip (front), meeting + break rooms (back right); the dev floor is in setDevFloorDepth
  box(12.3, 0.3, 13.3, std(P.base), 9.15, -0.15, -3.35).castShadow = false;
  box(30.6, 0.3, 7.3, std(P.base), 0, -0.15, 6.65).castShadow = false;
  const floor = (x0, x1, z0, z1, tex) => {
    const m = new THREE.Mesh(new THREE.BoxGeometry(x1 - x0, 0.06, z1 - z0), std('#fff', { map: tex }));
    m.position.set((x0 + x1) / 2, 0.03, (z0 + z1) / 2); m.receiveShadow = true; scene.add(m);
  };
  floor(-15, 15, 3, 10, canvasTex(128, 128, (g, w, h) => {
    g.fillStyle = P.tileA; g.fillRect(0, 0, w, h); g.fillStyle = P.tileB; g.fillRect(0, 0, w / 2, h / 2); g.fillRect(w / 2, h / 2, w / 2, h / 2);
  }, [15, 3.5]));
  woodTex = canvasTex(256, 256, (g, w, h) => {
    g.fillStyle = P.woodA; g.fillRect(0, 0, w, h);
    for (let i = 0; i < 8; i++) { g.fillStyle = P.woodB; g.fillRect(0, i * 32, w, 2); g.fillRect(((i * 97) % w), i * 32, 2, 32); }
  }, [5, 4]);
  floor(3, 15, -4, 3, canvasTex(128, 128, (g, w, h) => {
    g.fillStyle = P.carpet; g.fillRect(0, 0, w, h);
    for (let i = 0; i < 700; i++) { g.fillStyle = `rgba(0,0,0,${Math.random() * 0.06})`; g.fillRect(Math.random() * w, Math.random() * h, 2, 2); }
  }, [4, 4]));
  floor(3, 15, -10, -4, canvasTex(128, 128, (g, w, h) => {
    g.fillStyle = dark ? '#2d3340' : '#c9d3de'; g.fillRect(0, 0, w, h);
    for (let i = 0; i < 500; i++) { g.fillStyle = `rgba(0,0,0,${Math.random() * 0.05})`; g.fillRect(Math.random() * w, Math.random() * h, 2, 2); }
  }, [4, 2]));

  // walls: back of the meeting room, right side, glass partitions
  wallMat = std(P.wall); trimMat = std(P.wallTop);
  box(12.3, 3.2, 0.3, wallMat, 9.15, 1.6, -10.15);
  box(12.3, 0.12, 0.34, trimMat, 9.15, 3.24, -10.15);
  box(0.3, 3.2, 20, wallMat, 15.15, 1.6, 0);
  box(0.34, 0.12, 20, trimMat, 15.15, 3.24, 0);
  const glassMat = new THREE.MeshStandardMaterial({ color: '#bfe3f7', transparent: true, opacity: 0.28, roughness: 0.1 });
  const tealGlow = std('#19a09b', { emissive: '#19a09b', emissiveIntensity: 0.35 });
  const glass = new THREE.Mesh(new THREE.BoxGeometry(0.08, 2.2, 6), glassMat); glass.position.set(3, 1.1, -7); scene.add(glass);
  box(0.14, 0.1, 6, tealGlow, 3, 2.25, -7);
  const glass2 = new THREE.Mesh(new THREE.BoxGeometry(12, 2.2, 0.08), glassMat); glass2.position.set(9, 1.1, -4); scene.add(glass2);
  box(12, 0.1, 0.14, tealGlow, 9, 2.25, -4);

  // dev floor back wall: the live whiteboard (boards.js) and the clock face (hands: ambience.js)
  scene.add(boardGroup, clockGroup);
  clockFace = new THREE.Mesh(new THREE.PlaneGeometry(1, 1), new THREE.MeshStandardMaterial({ transparent: true, roughness: 0.9, map: canvasTex(128, 128, (g) => {
    g.fillStyle = '#fbfbf8'; g.beginPath(); g.arc(64, 64, 58, 0, 7); g.fill(); g.lineWidth = 8; g.strokeStyle = '#8a7a63'; g.stroke();
    g.strokeStyle = '#1c1b19'; g.lineCap = 'round'; g.lineWidth = 3;
    for (let i = 0; i < 12; i++) { const a = i * Math.PI / 6, r0 = i % 3 === 0 ? 42 : 47; g.beginPath(); g.moveTo(64 + Math.sin(a) * r0, 64 - Math.cos(a) * r0); g.lineTo(64 + Math.sin(a) * 52, 64 - Math.cos(a) * 52); g.stroke(); }
  }) }));
  clockFace.position.set(CLOCK_POS.x, CLOCK_POS.y, 0); clockGroup.add(clockFace);

  // The office's name on the meeting-room back wall (that wall stays at z = -10 however far the dev floor grows).
  const sign = new THREE.Mesh(new THREE.PlaneGeometry(6, 1.3), new THREE.MeshStandardMaterial({ map: canvasTex(1200, 260, officeSign), roughness: 0.9 }));
  sign.position.set(9.0, 2.3, -9.98); scene.add(sign);

  plant(-14.2, 9.2); plant(14.2, 9.2); plant(14.3, -3.4, 0.8); plant(3.6, 2.4, 0.7);
  const cooler = new THREE.Group(); cooler.position.set(14.4, 0, 2.5); scene.add(cooler);
  box(0.5, 1.1, 0.5, std('#e9e9e9'), 0, 0.55, 0, cooler);
  const jug = new THREE.Mesh(new THREE.CylinderGeometry(0.22, 0.22, 0.55, 16), new THREE.MeshStandardMaterial({ color: '#7cc4ef', transparent: true, opacity: 0.7 }));
  jug.position.y = 1.38; cooler.add(jug);

  // break room: rug and the four sofas with coffee tables (seats come from layout.sofaSeat)
  const rug = new THREE.Mesh(new THREE.CylinderGeometry(3.2, 3.2, 0.02, 40), std(P.rug));
  rug.position.set(9.1, 0.07, -0.7); rug.receiveShadow = true; scene.add(rug);
  for (const [x, z] of SOFA_SPOTS) { sofa(scene, x, z); coffeeTable(scene, x, z + 1.25); }

  // meeting room: tables at layout.meetingSeat, a head chair and 4 side chairs each
  for (let t = 0; t < MEETING_TABLES; t++) {
    const head = meetingSeat(t, 0), cx = head.x, cz = head.z + 1.1;
    box(1.3, 0.09, 1.3, deskMat, cx, 0.95, cz);
    box(0.5, 0.9, 0.5, legMat, cx, 0.45, cz);
    box(0.4, 0.03, 0.28, std('#e8e4da'), cx - 0.15, 1.01, cz + 0.1).rotation.y = 0.2;
    for (let s = 0; s < 5; s++) {
      const p = meetingSeat(t, s), rot = Math.atan2(cx - p.x, cz - p.z);
      const ch = new THREE.Group(); ch.position.set(p.x, 0, p.z); ch.rotation.y = rot; scene.add(ch);
      box(0.5, 0.08, 0.46, chairMat, 0, 0.45, 0, ch); box(0.5, 0.6, 0.08, chairMat, 0, 0.8, -0.24, ch);
      box(0.06, 0.4, 0.06, legMat, 0, 0.22, 0, ch); box(0.48, 0.04, 0.06, legMat, 0, 0.03, 0, ch); box(0.06, 0.04, 0.48, legMat, 0, 0.03, 0, ch);
    }
  }

  // senior lounge: two sofas facing each other over a coffee table (hidden once desks reach it)
  scene.add(lounge);
  const lrug = new THREE.Mesh(new THREE.CylinderGeometry(2.6, 2.6, 0.02, 40), std(P.rug)); lrug.position.set(11.6, 0.07, 6.6); lrug.receiveShadow = true; lounge.add(lrug);
  sofa(lounge, 11.6, 4.7, 0, 0.95); sofa(lounge, 11.6, 8.5, Math.PI, 0.95);
  coffeeTable(lounge, 11.6, 6.6, 2.0, 0.9, 0.5, execWood);

  // room signs (counts are added by main.js)
  signs.seniors = label('🧑‍💼 Senior devs & directors', 'roomsign', -1, 0.1, 10.4);
  signs.floor = label('💻 Dev floor', 'roomsign', -6, 3.6, -10);
  devFloorSign.obj = signs.floor;
  signs.meeting = label('🤝 Meeting room', 'roomsign', 9, 3.6, -10);
  signs.breakRoom = label('☕ Break room', 'roomsign', 9, 0.1, 3.2);

  setDevFloorDepth(-10);
  const resize = () => {
    const w = innerWidth, h = innerHeight;
    renderer.setSize(w, h); labelRenderer.setSize(w, h);
    camera.aspect = w / h; camera.updateProjectionMatrix();
  };
  addEventListener('resize', resize);
  resize();
  if (camHint) { controls.target.set(...camHint[0]); camera.position.set(...camHint[1]); controls.update(); } else frameCamera();
}
