// The break-room jukebox: a low-poly cabinet on the west wall, a teal glowing top while an office Jam
// is set or Spotify is playing, a "now playing" screen (title, artists, progress; fillText only) and
// little bouncing notes (when: nowplaying.js notesOn). Its tag shows the album art (validated i.scdn.co URL
// only, via nowplaying.js) beside the track. Click it (hit mesh) to open the Jam dialog.
import { THREE, scene, box, std, canvasTex, label } from './scene.js';
import { progressFrac, fmtProgress } from './nowplaying.js';

export const JUKEBOX = { x: 3.45, z: -0.7 };   // layout.js keeps the standing grid clear of it
const hitMat = new THREE.MeshBasicMaterial({ visible: false });
const noteTex = canvasTex(64, 64, (g, w, h) => {
  g.fillStyle = '#75e6e2'; g.font = '700 52px Poppins, sans-serif'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText('♪', w / 2, h / 2 + 2);
});
const SCREEN_W = 512, SCREEN_H = 256, PROGRESS_REDRAW_MS = 5000;

export function addJukebox() {
  const g = new THREE.Group(); g.position.set(JUKEBOX.x, 0, JUKEBOX.z); g.rotation.y = Math.PI / 2; scene.add(g);   // front (+z) faces the room
  const body = std('#3a2a52'), trim = std('#19a09b', { emissive: '#19a09b', emissiveIntensity: 0.25 }), dark = std('#1b1428');
  box(0.9, 0.12, 0.5, dark, 0, 0.06, 0, g);                       // plinth
  box(0.84, 1.1, 0.46, body, 0, 0.67, 0, g);                      // cabinet
  const glow = std('#19a09b', { emissive: '#75e6e2', emissiveIntensity: 0 });
  const top = new THREE.Mesh(new THREE.CylinderGeometry(0.42, 0.42, 0.46, 20, 1, false, 0, Math.PI), glow);   // arched top
  top.rotation.x = Math.PI / 2; top.rotation.y = Math.PI / 2; top.position.set(0, 1.22, 0); top.castShadow = true; g.add(top);
  const screenTex = canvasTex(SCREEN_W, SCREEN_H, drawIdle);
  const screen = new THREE.Mesh(new THREE.PlaneGeometry(0.66, 0.33), new THREE.MeshBasicMaterial({ map: screenTex, toneMapped: false }));
  screen.position.set(0, 1.04, 0.232); g.add(screen);              // now-playing screen
  const grille = canvasTex(128, 128, (c, w, h) => {
    c.fillStyle = '#1b1428'; c.fillRect(0, 0, w, h);
    c.fillStyle = '#4a3a66'; for (let y = 8; y < h; y += 16) c.fillRect(8, y, w - 16, 7);
  });
  const gr = new THREE.Mesh(new THREE.PlaneGeometry(0.62, 0.5), new THREE.MeshStandardMaterial({ map: grille, roughness: 0.9 }));
  gr.position.set(0, 0.55, 0.232); g.add(gr);                      // speaker grille
  box(0.62, 0.05, 0.04, trim, 0, 0.84, 0.235, g);
  for (const s of [-1, 1]) box(0.05, 1.0, 0.04, trim, s * 0.4, 0.66, 0.235, g);

  const hit = new THREE.Mesh(new THREE.BoxGeometry(1.0, 1.9, 0.8), hitMat);
  hit.position.set(0, 0.95, 0.1); hit.userData.jukebox = true; g.add(hit);

  const notes = [0, 1, 2].map((i) => {
    const s = new THREE.Sprite(new THREE.SpriteMaterial({ map: noteTex, transparent: true, depthWrite: false, opacity: 0 }));
    s.scale.setScalar(0.3); s.userData.phase = i / 3; g.add(s); return s;
  });
  const tag = label('', 'roomsign jamsign', JUKEBOX.x, 2.15, JUKEBOX.z);
  const art = document.createElement('img'); art.className = 'jam-art'; art.alt = ''; art.referrerPolicy = 'no-referrer'; art.width = 26; art.height = 26; art.hidden = true;
  const tagText = document.createElement('span'); tagText.className = 'jam-track'; tagText.textContent = '🎵 Office Jam';
  tag.element.replaceChildren(art, tagText);

  let jam = false, notesVisible = false, np = null, drawnId = null, drawnAt = -Infinity;
  const redraw = (nowMs) => {
    const c = screenTex.image.getContext('2d');
    if (np) drawTrack(c, SCREEN_W, SCREEN_H, np, nowMs); else drawIdle(c, SCREEN_W, SCREEN_H);
    screenTex.needsUpdate = true; drawnAt = performance.now();
  };
  const lit = () => { glow.emissiveIntensity = jam || np?.isPlaying ? 0.9 : 0; tag.element.classList.toggle('on', jam || !!np); };
  return {
    hit,
    setOn(v) { jam = !!v; lit(); },
    setNotes(v) { notesVisible = !!v; },
    // `view` from nowPlayingView() (or null); `nowMs` the server clock. Redraws only when the track or its state changes.
    setNowPlaying(view, nowMs) {
      np = view;
      tagText.textContent = np ? `${np.title}${np.artists ? ` — ${np.artists}` : ''}` : '🎵 Office Jam';
      tag.element.classList.toggle('playing', !!np);
      if (np?.art) { if (art.getAttribute('src') !== np.art) art.src = np.art; art.hidden = false; }
      else { art.hidden = true; art.removeAttribute('src'); }
      const id = np ? `${np.key}|${np.isPlaying}|${np.progressMs}|${np.durationMs}` : null;
      if (id !== drawnId) { drawnId = id; redraw(nowMs); }
      lit();
    },
    // `t` seconds (animation clock), `nowMs` the server clock: while playing, the progress is redrawn every 5 s.
    tick(t, nowMs) {
      if (np?.isPlaying && performance.now() - drawnAt >= PROGRESS_REDRAW_MS) redraw(nowMs);
      for (const s of notes) {
        s.visible = notesVisible; if (!notesVisible) continue;
        const f = (t * 0.35 + s.userData.phase) % 1;
        s.position.set(Math.sin(f * 7 + s.userData.phase * 6) * 0.3, 1.55 + f * 0.7 + Math.abs(Math.sin(t * 4 + s.userData.phase * 5)) * 0.05, 0.15);
        s.material.opacity = 0.9 * Math.sin(f * Math.PI);
      }
    },
  };
}

function drawIdle(c, w, h) {
  c.fillStyle = '#0d1a22'; c.fillRect(0, 0, w, h);
  c.globalAlpha = 0.55; c.fillStyle = '#19a09b'; c.font = '600 48px Poppins, sans-serif'; c.textAlign = 'center'; c.textBaseline = 'middle';
  c.fillText('♪   ♫   ♪', w / 2, h / 2); c.globalAlpha = 1;
}

// Title, artists and a progress bar, fillText only (the strings come from the feed).
function drawTrack(c, w, h, np, nowMs) {
  c.fillStyle = '#0d1a22'; c.fillRect(0, 0, w, h);
  c.textAlign = 'left'; c.textBaseline = 'alphabetic';
  c.fillStyle = '#75e6e2'; c.font = '600 24px Poppins, sans-serif'; c.fillText(np.isPlaying ? '♪ NOW PLAYING' : '❚❚ PAUSED', 28, 46);
  c.fillStyle = '#f1f5f7'; c.font = '700 48px Poppins, sans-serif'; c.fillText(fit(c, np.title, w - 56), 28, 108);
  c.fillStyle = '#a9bec8'; c.font = '500 34px Poppins, sans-serif'; c.fillText(fit(c, np.artists, w - 56), 28, 156);
  c.fillStyle = '#23404d'; c.fillRect(28, 186, w - 56, 12);
  c.fillStyle = '#19a09b'; c.fillRect(28, 186, (w - 56) * progressFrac(np, nowMs), 12);
  c.fillStyle = '#a9bec8'; c.font = '500 24px Poppins, sans-serif'; c.textAlign = 'right'; c.fillText(fmtProgress(np, nowMs), w - 28, 234);
}

// Ellipsise to fit the screen width.
function fit(c, text, max) {
  if (c.measureText(text).width <= max) return text;
  let s = text;
  while (s.length > 1 && c.measureText(`${s}…`).width > max) s = s.slice(0, -1);
  return `${s}…`;
}
