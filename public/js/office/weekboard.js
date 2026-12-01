// weekboard.js: the weekly token leaderboard as a small board on the dev floor's back wall, right of the clock
// (the whiteboard is left of the clock; the meeting-room signs are on the other room's wall).
// It lives in boardGroup, so it follows the back wall when the dev floor grows. Drawn with canvas
// fillText only, so names can't inject markup. The canvas is redrawn (and needsUpdate set) only when
// the rows change; the board is removed, and its geometry, material and texture disposed, when the
// feed has no `leaderboard` (admin setting off). Clicking it opens /leaderboard (main.js).
import { THREE, canvasTex, boardGroup } from './scene.js';
import { leaderboardRows, leaderboardTitle } from './leaderboard.js';

const W = 900, H = 570, FONT = 'Poppins, system-ui, sans-serif';
export const LEADERBOARD_POS = { x: 0.6, y: 1.75, w: 3.0, h: 1.9 };   // clock at x -2.2 (r 0.5); glass wall at x 3
const MEDAL = ['#d4a017', '#9aa3ad', '#b87333'];
const clip = (g, text, maxW) => { text = String(text ?? ''); if (g.measureText(text).width <= maxW) return text; while (text.length > 1 && g.measureText(text + '…').width > maxW) text = text.slice(0, -1); return text + '…'; };

function draw(g, title, rows) {
  g.clearRect(0, 0, W, H);
  g.fillStyle = '#fbfbf8'; g.fillRect(0, 0, W, H); g.strokeStyle = '#8a7a63'; g.lineWidth = 14; g.strokeRect(0, 0, W, H);
  g.textBaseline = 'alphabetic'; g.textAlign = 'left'; g.lineCap = 'round';
  g.save(); g.translate(40, 72); g.rotate(-0.012);
  g.fillStyle = '#19a09b'; g.font = `700 44px ${FONT}`; g.fillText(`🏆 ${title}`, 0, 0);
  g.strokeStyle = '#19a09b'; g.lineWidth = 5; g.beginPath(); g.moveTo(0, 14); g.bezierCurveTo(160, 8, 330, 20, 500, 12); g.stroke(); g.restore();
  if (!rows.length) { g.fillStyle = '#6b7280'; g.font = `400 30px ${FONT}`; g.fillText('No tokens yet this week.', 44, 180); return; }
  const top = 150, rowH = 80, barX = 44, barW = W - 88;
  rows.slice(0, 5).forEach((r, i) => {
    const y = top + i * rowH;
    g.fillStyle = MEDAL[i] || '#14323f'; g.font = `700 34px ${FONT}`; g.fillText(String(r.rank), 44, y);
    g.fillStyle = '#14323f'; g.font = `700 34px ${FONT}`; g.fillText(clip(g, r.name, 420), 96, y);
    g.textAlign = 'right';
    g.fillStyle = '#6b7280'; g.font = `400 28px ${FONT}`; g.fillText(`${r.pct}%`, W - 44, y);
    g.fillStyle = '#14323f'; g.font = `700 34px ${FONT}`; g.fillText(r.tokens, W - 150, y);
    g.textAlign = 'left';
    g.fillStyle = 'rgba(20,50,63,0.10)'; g.fillRect(barX, y + 14, barW, 10);
    g.fillStyle = '#19a09b'; g.fillRect(barX, y + 14, Math.round(barW * Math.min(100, Math.max(0, r.pct)) / 100), 10);
  });
}

let mesh = null, tex = null, sig = null;
export const leaderboardMesh = () => mesh;

function build() {
  tex = canvasTex(W, H, () => {});
  const mat = new THREE.MeshStandardMaterial({ map: tex, roughness: 0.9, emissive: '#ffffff', emissiveMap: tex, emissiveIntensity: 0.35 });
  mesh = new THREE.Mesh(new THREE.PlaneGeometry(LEADERBOARD_POS.w, LEADERBOARD_POS.h), mat);
  mesh.position.set(LEADERBOARD_POS.x, LEADERBOARD_POS.y, 0); mesh.name = 'leaderboard';
  boardGroup.add(mesh);
}

function remove() {
  boardGroup.remove(mesh);
  mesh.geometry.dispose(); mesh.material.dispose(); tex.dispose();
  mesh = null; tex = null; sig = null;
}

// lb: feed.leaderboard, or undefined when the setting is off. Called once per feed update.
export function updateLeaderboardBoard(lb) {
  if (!lb) { if (mesh) remove(); return; }
  if (!mesh) build();
  const rows = leaderboardRows(lb), title = leaderboardTitle(lb), s = JSON.stringify(rows);
  if (s === sig) return;
  sig = s;
  draw(tex.image.getContext('2d'), title, rows);
  tex.needsUpdate = true;
}
