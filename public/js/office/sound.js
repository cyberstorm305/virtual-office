// Sound cues shared by the 3D office and the 2D view (tiny WebAudio tones, no files; armed by the first
// click because of autoplay rules; mute kept in localStorage under rvo-mute). No Three.js here.
import { createCueGate } from './triage.js';

// ------------------------------------------------------------------ sound cues
// Not noisy: the "needs you" chime plays at most once per agent every 2 min and once every 20 s
// overall; the finish ding at most once every 10 s. Mute silences everything.
const CHIME_PER_AGENT_MS = 120000, CHIME_GLOBAL_MS = 20000, DING_GLOBAL_MS = 10000;
const chimeGate = createCueGate({ perKeyMs: CHIME_PER_AGENT_MS, globalMs: CHIME_GLOBAL_MS });
const dingGate = createCueGate({ globalMs: DING_GLOBAL_MS });
let muted = false, audio = null;
try { muted = localStorage.getItem('rvo-mute') === '1'; } catch { /* storage blocked: sound stays on */ }
export function initSound() {
  const b = document.getElementById('mute');
  const paint = () => { b.textContent = muted ? '🔕 Sound off' : '🔊 Sound on'; b.setAttribute('aria-pressed', muted ? 'true' : 'false'); };
  b.onclick = () => { muted = !muted; try { localStorage.setItem('rvo-mute', muted ? '1' : '0'); } catch { /* not remembered */ } paint(); };
  paint();
  addEventListener('pointerdown', () => {
    if (!audio) { try { audio = new (window.AudioContext || window.webkitAudioContext)(); } catch { audio = null; } }
    if (audio && audio.state === 'suspended') audio.resume();
  });
}
function tone(freq, start, dur, vol) {
  const t0 = audio.currentTime + start, o = audio.createOscillator(), g = audio.createGain();
  o.type = 'sine'; o.frequency.value = freq;
  g.gain.setValueAtTime(0.0001, t0); g.gain.exponentialRampToValueAtTime(vol, t0 + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur);
  o.connect(g).connect(audio.destination); o.start(t0); o.stop(t0 + dur + 0.05);
}
export const sounds = { played: [] };   // debug: the last cues that passed the gates (played, or due if audio isn't armed yet)
const log = (cue) => { sounds.played.push(cue); if (sounds.played.length > 20) sounds.played.shift(); };
export function chime(agentKey) {   // one of my agents needs me
  if (muted || !chimeGate(agentKey, Date.now())) return;
  log('chime'); if (audio) { tone(659.25, 0, 0.35, 0.05); tone(880, 0.16, 0.45, 0.05); }
}
export function ding() {            // one of my agents finished
  if (muted || !dingGate('ding', Date.now())) return;
  log('ding'); if (audio) tone(1318.5, 0, 0.22, 0.04);
}
