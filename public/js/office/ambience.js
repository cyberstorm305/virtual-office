// Ambience: the working wall clock (viewer's clock, HH:MM on hover), time-of-day lighting from the
// viewer's clock (or ?time=HH:MM) and the sound cues (tiny WebAudio tones, no files; armed by the
// first click because of autoplay rules; mute kept in localStorage).
import { THREE, CSS2DObject, scene, sun, hemi, windowMat, clockGroup, CLOCK_POS, P, dark } from './scene.js';
import { lampGlow } from './desks.js';
import { todAt, parseTime } from './triage.js';

// ------------------------------------------------------------------ clock
const hands = [];
function hand(len, w, color, z) {
  const pivot = new THREE.Group(); pivot.position.set(CLOCK_POS.x, CLOCK_POS.y, z); clockGroup.add(pivot);
  pivot.add(new THREE.Mesh(new THREE.BoxGeometry(w, len, 0.008).translate(0, len / 2 - len * 0.12, 0), new THREE.MeshBasicMaterial({ color })));
  hands.push(pivot); return pivot;
}
let clockTag = null;
export function buildClock() {
  hand(0.24, 0.035, '#1c1b19', 0.015); hand(0.36, 0.025, '#1c1b19', 0.025); hand(0.4, 0.01, '#d6453d', 0.035);
  const div = document.createElement('div'); div.className = 'tag clocktag';
  clockTag = new CSS2DObject(div); clockTag.center.set(0.5, 0); clockTag.position.set(CLOCK_POS.x, CLOCK_POS.y - 0.75, 0.2); clockTag.visible = false; clockGroup.add(clockTag);
}
const hhmm = (d) => `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
const clockNow = new Date();   // reused every frame
let clockLabelMin = -1;
export function tickClock(hovered) {
  const d = clockNow; d.setTime(Date.now());
  const s = d.getSeconds() + d.getMilliseconds() / 1000, m = d.getMinutes() + s / 60, h = (d.getHours() % 12) + m / 60;
  const [hr, mn, sc] = hands;
  hr.rotation.z = -h / 12 * Math.PI * 2; mn.rotation.z = -m / 60 * Math.PI * 2; sc.rotation.z = -s / 60 * Math.PI * 2;
  clockTag.visible = !!hovered;
  const min = d.getHours() * 60 + d.getMinutes();
  if (hovered && min !== clockLabelMin) { clockLabelMin = min; clockTag.element.textContent = hhmm(d); }
}

// ------------------------------------------------------------------ time of day
const forcedHour = parseTime(new URLSearchParams(location.search).get('time'));
const theme = { hemiSky: P.hemiSky, win: dark ? '#2b4a6b' : '#bfe3f7' };
const bg = new THREE.Color(P.bg);
export const todHour = () => { if (forcedHour !== null) return forcedHour; const d = new Date(); return d.getHours() + d.getMinutes() / 60; };
export function applyTime() {
  const k = todAt(todHour(), theme);
  sun.color.set(k.sun); sun.intensity = P.sun * k.sunK;
  hemi.color.set(k.hemi); hemi.intensity = P.hemi * k.hemiK;
  scene.background.copy(bg).multiplyScalar(k.bgK);
  windowMat.color.set(k.win); windowMat.emissive.copy(windowMat.color).multiplyScalar(0.6);
  lampGlow.emissiveIntensity = 0.3 + k.lamp * 1.1;
  return k;
}
export function startTimeOfDay() { applyTime(); setInterval(applyTime, 60000); }


// Sound cues live in sound.js (shared with the 2D view).
export { initSound, chime, ding, sounds } from './sound.js';
