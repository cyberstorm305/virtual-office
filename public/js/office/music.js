// The "Office Jam" dialog (3D page): the invite link as a button, what the office DJ is playing on
// Spotify (art, title, artists, progress, "Open in Spotify"), the Jam QR and who set it, plus the header
// chip ("🎵 Jam on", or "🎵 Title — Artist" while something plays). Links and art only ever come from
// jam.js / nowplaying.js (host-checked); every string goes through textContent / properties.
import { jamView } from './jam.js';
import { nowPlayingView, progressFrac, fmtProgress, trackLine } from './nowplaying.js';
import { fmtAge } from './state.js';

const $ = (id) => document.getElementById(id);
let view = null, np = null, linked = false;

export function initJam() {
  const dlg = $('jam-dlg');
  $('jam-close').onclick = () => dlg.close();
  dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
  $('jam-chip').onclick = openJam;
}

export const jamOn = () => view !== null;
export const nowPlaying = () => np;
export const spotifyLinked = () => linked;   // feed music.spotify: a Spotify account is connected

// Called on every feed update: `music` is feed.music, `nowMs` the server clock.
export function updateJam(music, nowMs) {
  view = jamView(music);
  np = nowPlayingView(music?.nowPlaying);
  linked = music?.spotify === true;
  const on = !!view;

  const chip = $('jam-chip');
  chip.hidden = !on && !np;
  chip.textContent = np ? trackLine(np) : '🎵 Jam on';
  chip.title = np ? `${np.title}${np.artists ? ` — ${np.artists}` : ''}` : 'Join the office Jam';
  $('jam-title').textContent = on || !np ? '🎵 Office Jam' : '🎵 Now playing';

  renderNowPlaying(nowMs);

  $('jam-on').hidden = !on; $('jam-qrbox').hidden = !on; $('jam-off').hidden = on;
  if (!on) { $('jam-join').removeAttribute('href'); return; }
  $('jam-label').textContent = view.label || 'Office Jam';
  const join = $('jam-join');
  if (join.getAttribute('href') !== view.url) join.href = view.url;
  const qr = $('jam-qr');
  if (qr.dataset.v !== String(view.setAt)) { qr.dataset.v = String(view.setAt); qr.src = view.qr; }
  const age = view.setAt ? fmtAge(nowMs - view.setAt) : '';
  $('jam-by').textContent = [view.setBy ? `set by ${view.setBy}` : 'set', age && (age === 'just now' ? age : `${age} ago`)].filter(Boolean).join(' · ');
}

function renderNowPlaying(nowMs) {
  $('np').hidden = !np;
  const art = $('np-art'), open = $('np-open');
  if (!np) { art.removeAttribute('src'); art.hidden = true; open.removeAttribute('href'); open.hidden = true; return; }
  if (np.art) { if (art.getAttribute('src') !== np.art) art.src = np.art; art.hidden = false; }
  else { art.removeAttribute('src'); art.hidden = true; }
  $('np-state').textContent = np.isPlaying ? 'Now playing' : 'Paused';
  $('np-title').textContent = np.title;
  $('np-artists').textContent = [np.artists, np.album].filter(Boolean).join(' · ');
  $('np-fill').style.width = `${(progressFrac(np, nowMs) * 100).toFixed(1)}%`;
  $('np-time').textContent = fmtProgress(np, nowMs);
  if (np.trackUrl) { if (open.getAttribute('href') !== np.trackUrl) open.href = np.trackUrl; open.hidden = false; }
  else { open.removeAttribute('href'); open.hidden = true; }
}

export function openJam() {
  const dlg = $('jam-dlg');
  if (!dlg.open) dlg.showModal();
}
