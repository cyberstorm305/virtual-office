// Live whiteboards, ported from office3d.html. The dev-floor whiteboard "What everyone's working on"
// (unfinished agents, ⚠ for stuck/slow, plus a "Done today ✓" column from the feed) and a small
// marker board on an easel at each meeting table. Everything is drawn with canvas fillText, so names
// can't inject markup; the click-through list uses textContent. One cached texture per board, redrawn
// in place when its data (or the minute) changes.
import { THREE, scene, box, std, canvasTex, legMat, boardGroup } from './scene.js';
import { meetingSeat, MEETING_TABLES } from './layout.js';
import { lookFromSeed } from './dev.js';
import { boardRows, fmtDur, hash } from './triage.js';
import { safeAccent } from './desks.js';
import { usageStrip, gaugeData, peopleGauges } from './usage.js';

const W = 1480, H = 580, LW = 1060, ROW_H = 40, Y0 = 104, SHOW = 10, SHOW_DONE = 8;
const FONT = 'Poppins, system-ui, sans-serif';
const STATUS = { waiting: ['Waiting', '#d6453d'], blocked: ['Blocked', '#d6453d'], idle: ['Your turn', '#d98a00'], busy: ['Working', '#1f9d63'] };
const first = (p) => String(p?.name || '').trim().split(/\s+/)[0];
const ownerName = (people, id) => people.find((p) => p.id === id);
const LEVEL = { warn: '#d98a00', high: '#d6453d' };
const clip = (g, text, maxW) => { text = String(text ?? ''); if (g.measureText(text).width <= maxW) return text; while (text.length > 1 && g.measureText(text + '…').width > maxW) text = text.slice(0, -1); return text + '…'; };

// One row's words: state word + colour and how long (server clock).
export function rowInfo(r, people, now) {
  const a = r.a, owner = ownerName(people, a.ownerId);
  const [word, color] = a.offline ? ['Offline', '#8b8f99'] : a.parked ? ['Parked', '#8b8f99'] : STATUS[a.state] || [a.state, '#8b8f99'];
  const from = a.state === 'busy' && !a.parked && !a.offline ? a.startedAt : a.stateSince;
  return {
    who: owner ? `${first(owner)} · ${a.name}` : String(a.name), project: a.project || '', word, color,
    dur: fmtDur(now - from), subs: a.state === 'busy' && !a.parked && !a.offline ? a.subagents || 0 : 0,
    warn: r.stuck || r.slow, slow: r.slow, needs: r.rank === 0, accent: safeAccent(owner?.company?.accent),
  };
}
const doneInfo = (d, people) => { const o = ownerName(people, d.ownerId); return { who: o ? `${first(o)} · ${d.name}` : String(d.name), project: d.project || '', dur: fmtDur(d.durationMs) }; };

// Bottom row, full width, above the usage strip (so the gauge is always on the board):
// "Claude Max   5h [bar of what's left] 22% left · resets 18:45     wk [bar] 39% left · resets Sat     via Dana"
const GAUGE_Y = H - 84;
function drawGauge(g, gauge) {
  if (!gauge.windows.length) return;
  const y = GAUGE_Y;
  g.textBaseline = 'alphabetic'; g.textAlign = 'left';
  g.strokeStyle = 'rgba(20,50,63,0.25)'; g.lineWidth = 2; g.beginPath(); g.moveTo(40, y - 34); g.lineTo(W - 40, y - 34); g.stroke();
  g.fillStyle = '#19a09b'; g.font = `700 21px ${FONT}`; g.fillText('Claude Max', 44, y);
  const titleW = g.measureText('Claude Max').width;   // measured now, before the font changes
  let right = W - 44;
  if (gauge.observedBy) { g.fillStyle = '#9ca3af'; g.font = `400 16px ${FONT}`; g.textAlign = 'right'; const via = clip(g, `via ${gauge.observedBy}`, 160); g.fillText(via, right, y); right -= g.measureText(via).width + 24; g.textAlign = 'left'; }
  let x = 44 + titleW + 30;
  const slot = Math.floor((right - x) / gauge.windows.length);   // each window gets an equal share of the row
  gauge.windows.forEach((w) => {
    const color = LEVEL[w.level] || '#14323f', barW = Math.max(90, Math.min(220, slot - 300));
    g.fillStyle = '#14323f'; g.font = `700 20px ${FONT}`; g.fillText(w.short, x, y);
    const bx = x + 36;
    g.fillStyle = 'rgba(20,50,63,0.12)'; g.fillRect(bx, y - 14, barW, 12);
    g.fillStyle = LEVEL[w.level] || '#19a09b'; g.fillRect(bx, y - 14, Math.round(barW * Math.min(100, Math.max(0, w.left)) / 100), 12);
    const tx = bx + barW + 12, left = `${w.left}% left`;
    g.fillStyle = color; g.font = `700 20px ${FONT}`; g.fillText(left, tx, y);
    if (w.reset) { const lw = g.measureText(left).width; g.fillStyle = '#6b7280'; g.font = `400 17px ${FONT}`; g.fillText(clip(g, ` · ${w.reset}`, Math.max(0, x + slot - tx - lw - 16)), tx + lw, y); }
    x += slot;
  });
}

// Bottom rows, per person (each has their own Claude Max): up to 3 people per row, each
// "Dana  5h [bar] 66%  wk [bar] 39%" where the bars show what's LEFT; the least left comes first.
const PER_ROW = 3, PG_ROW_H = 34;
function drawPeopleGauges(g, list) {
  if (!list.length) return;
  const rows = Math.ceil(list.length / PER_ROW), top = H - 84 - (rows - 1) * PG_ROW_H;
  g.textBaseline = 'alphabetic'; g.textAlign = 'left';
  g.strokeStyle = 'rgba(20,50,63,0.25)'; g.lineWidth = 2; g.beginPath(); g.moveTo(40, top - 34); g.lineTo(W - 40, top - 34); g.stroke();
  g.fillStyle = '#19a09b'; g.font = `700 21px ${FONT}`; g.fillText('Claude Max', 44, top);
  const tw = g.measureText('Claude Max').width; g.fillStyle = '#6b7280'; g.font = `400 16px ${FONT}`; g.fillText('% left', 44 + tw + 8, top);
  const titleW = tw + 8 + g.measureText('% left').width, x0 = 44 + titleW + 24, colW = Math.floor((W - 44 - x0) / PER_ROW);
  list.forEach((p, i) => {
    const y = top + Math.floor(i / PER_ROW) * PG_ROW_H; let x = x0 + (i % PER_ROW) * colW;
    g.fillStyle = '#14323f'; g.font = `700 19px ${FONT}`; const name = clip(g, p.name, 86); g.fillText(name, x, y); x += 92;
    for (const w of p.windows) {
      g.fillStyle = '#6b7280'; g.font = `600 15px ${FONT}`; g.fillText(w.short, x, y); x += 26;
      g.fillStyle = 'rgba(20,50,63,0.12)'; g.fillRect(x, y - 12, 66, 10);
      g.fillStyle = LEVEL[w.level] || '#19a09b'; g.fillRect(x, y - 12, Math.round(66 * Math.min(100, Math.max(0, w.left)) / 100), 10); x += 72;
      g.fillStyle = LEVEL[w.level] || '#14323f'; g.font = `700 16px ${FONT}`; const t = `${w.left}%`; g.fillText(t, x, y); x += g.measureText(t).width + 16;
    }
  });
}

// Bottom strip: "Claude usage today", "Name 1.2M · 34%" per person (most tokens first), and the
// team's total on the right.
function drawStrip(g, strip, team) {
  const y = H - 30;
  g.strokeStyle = 'rgba(20,50,63,0.25)'; g.lineWidth = 2; g.beginPath(); g.moveTo(40, H - 66); g.lineTo(W - 40, H - 66); g.stroke();
  g.textBaseline = 'alphabetic'; g.textAlign = 'left';
  g.fillStyle = '#19a09b'; g.font = `700 21px ${FONT}`; g.fillText('Claude usage today', 44, y);
  let right = W - 44;
  if (team) { g.fillStyle = '#14323f'; g.font = `700 20px ${FONT}`; g.textAlign = 'right'; g.fillText(team, right, y); right -= g.measureText(team).width + 30; g.textAlign = 'left'; }
  let x = 44 + g.measureText('Claude usage today').width + 28;
  for (const r of strip) {   // each entry is measured first: one that would reach the team total is left out
    const pct = r.pct != null ? ` · ${r.pct}%` : '', pctFont = `${r.level ? 700 : 400} 20px ${FONT}`;
    g.font = `700 20px ${FONT}`; const name = clip(g, r.name, 140), nw = g.measureText(name).width + 7;
    g.font = `400 20px ${FONT}`; const tw = g.measureText(r.tokens).width;
    g.font = pctFont; const pw = pct ? g.measureText(pct).width : 0;
    if (x + nw + tw + pw > right) break;
    g.font = `700 20px ${FONT}`; g.fillStyle = '#14323f'; g.fillText(name, x, y); x += nw;
    g.font = `400 20px ${FONT}`; g.fillText(r.tokens, x, y); x += tw;
    if (pct) { g.font = pctFont; g.fillStyle = LEVEL[r.level] || '#6b7280'; g.fillText(pct, x, y); x += pw; }
    x += 30;
  }
}

function drawBoard(g, rows, done, strip = [], gauge = { windows: [], team: null }, people = []) {
  // The bottom rows (Claude Max gauge, usage strip) take the lower rows' room.
  const pgRows = Math.ceil(people.length / PER_ROW), hasGauge = gauge.windows.length > 0 || pgRows > 0;
  const bottom = (gauge.windows.length ? 2 : 0) + (pgRows ? pgRows + 1 : 0) + (strip.length ? 1 : 0);
  const show = SHOW - bottom, showDone = SHOW_DONE - bottom;
  g.clearRect(0, 0, W, H);
  g.fillStyle = '#fbfbf8'; g.fillRect(0, 0, W, H); g.strokeStyle = '#8a7a63'; g.lineWidth = 14; g.strokeRect(0, 0, W, H);
  g.textBaseline = 'alphabetic'; g.lineCap = 'round'; g.textAlign = 'left';
  g.save(); g.translate(44, 66); g.rotate(-0.012);   // title, written like marker
  g.fillStyle = '#19a09b'; g.font = `700 44px ${FONT}`; g.fillText("What everyone's working on", 0, 0);
  g.strokeStyle = '#19a09b'; g.lineWidth = 5; g.beginPath(); g.moveTo(0, 14); g.bezierCurveTo(200, 8, 420, 20, 640, 12); g.stroke(); g.restore();
  if (!rows.length) { g.fillStyle = '#6b7280'; g.font = `400 28px ${FONT}`; g.fillText("Nobody's around. Quiet day.", 48, Y0 + 50); }
  drawGauge(g, gauge);
  drawPeopleGauges(g, people);
  rows.slice(0, show).forEach((r, i) => {
    const y = Y0 + i * ROW_H + 30;
    if (r.warn) { g.fillStyle = '#d6453d'; g.font = `700 22px ${FONT}`; g.fillText(r.slow ? '🐢' : '⚠', 12, y - 2); }   // its own column
    g.fillStyle = r.accent; g.fillRect(42, y - 24, 6, 30);
    g.fillStyle = r.color; g.beginPath(); g.arc(66, y - 9, 10, 0, 7); g.fill();
    g.fillStyle = '#14323f'; g.font = `700 25px ${FONT}`; g.fillText(clip(g, r.who, 330), 84, y);
    g.fillStyle = '#6b7280'; g.font = `400 21px ${FONT}`; g.fillText(clip(g, r.project, 165), 428, y);
    if (r.subs > 0) { g.fillStyle = '#14323f'; g.font = `600 22px ${FONT}`; g.fillText(`👥 ${r.subs}`, 604, y); }
    g.fillStyle = r.color; g.font = `700 23px ${FONT}`; g.fillText(clip(g, r.word, 150), 690, y);
    g.fillStyle = '#14323f'; g.font = `600 23px ${FONT}`; g.textAlign = 'right'; g.fillText(r.dur, LW - 40, y); g.textAlign = 'left';
    g.strokeStyle = 'rgba(20,50,63,0.12)'; g.lineWidth = 2; g.beginPath(); g.moveTo(40, y + 10 + Math.sin(i) * 1.5); g.lineTo(LW - 40, y + 10 - Math.sin(i) * 1.5); g.stroke();
  });
  if (rows.length > show) { g.fillStyle = '#6b7280'; g.font = `600 24px ${FONT}`; g.fillText(`+${rows.length - show} more`, 84, Y0 + show * ROW_H + 32); }
  // right-hand column: done today, newest first
  g.strokeStyle = 'rgba(20,50,63,0.25)'; g.lineWidth = 3; g.setLineDash([8, 8]); g.beginPath(); g.moveTo(LW + 6, 40); g.lineTo(LW + 6, hasGauge ? H - 84 - Math.max(0, pgRows - 1) * PG_ROW_H - 44 : strip.length ? H - 80 : H - 40); g.stroke(); g.setLineDash([]);
  g.save(); g.translate(LW + 36, 66); g.rotate(0.01); g.fillStyle = '#1f9d63'; g.font = `700 38px ${FONT}`; g.fillText('Done today ✓', 0, 0);
  g.strokeStyle = '#1f9d63'; g.lineWidth = 4; g.beginPath(); g.moveTo(0, 12); g.bezierCurveTo(90, 7, 220, 16, 300, 10); g.stroke(); g.restore();
  if (!done.length) { g.fillStyle = '#9ca3af'; g.font = `400 22px ${FONT}`; g.fillText('Nothing yet', LW + 40, Y0 + 50); }
  done.slice(0, showDone).forEach((d, i) => {
    const y = Y0 + i * ROW_H + 30;
    g.fillStyle = '#14323f'; g.font = `600 21px ${FONT}`; g.fillText(clip(g, d.who, 270), LW + 36, y);
    g.fillStyle = '#6b7280'; g.font = `400 20px ${FONT}`; g.textAlign = 'right'; g.fillText(d.dur, W - 34, y); g.textAlign = 'left';
  });
  if (done.length > showDone) { g.fillStyle = '#6b7280'; g.font = `600 22px ${FONT}`; g.fillText(`+${done.length - showDone} more`, LW + 36, Y0 + showDone * ROW_H + 32); }
  if (strip.length) drawStrip(g, strip, gauge.team);
}

// ------------------------------------------------------------------ meeting-table easels
function wob(g, pts) { g.beginPath(); pts.forEach(([x, y], i) => { if (i) g.lineTo(x + Math.sin(i * 2.3) * 1.2, y + Math.cos(i * 1.7) * 1.2); else g.moveTo(x, y); }); g.stroke(); }
function doodle(g, kind, x0, y0, alpha) {   // box-and-arrow, checklist with ticks, or bar chart
  g.save(); g.globalAlpha = alpha; g.lineCap = 'round'; g.lineJoin = 'round'; g.lineWidth = 3.5;
  if (kind === 0) { g.strokeStyle = '#3d8bd9'; g.strokeRect(x0, y0 + 10, 56, 36); g.strokeRect(x0 + 120, y0 + 10, 56, 36); g.strokeStyle = '#e2604f'; wob(g, [[x0 + 60, y0 + 28], [x0 + 112, y0 + 28]]); wob(g, [[x0 + 104, y0 + 21], [x0 + 114, y0 + 28], [x0 + 104, y0 + 35]]); }
  else if (kind === 1) { for (let i = 0; i < 3; i++) { g.strokeStyle = '#14323f'; g.strokeRect(x0, y0 + i * 20, 14, 14); g.strokeStyle = '#6b7280'; wob(g, [[x0 + 24, y0 + 8 + i * 20], [x0 + 110 - i * 14, y0 + 8 + i * 20]]); if (i < 2) { g.strokeStyle = '#1f9d63'; wob(g, [[x0 + 2, y0 + 7 + i * 20], [x0 + 6, y0 + 12 + i * 20], [x0 + 13, y0 + 1 + i * 20]]); } } }
  else { g.strokeStyle = '#19a09b'; [18, 32, 24, 44, 36].forEach((hh, i) => wob(g, [[x0 + 8 + i * 22, y0 + 54], [x0 + 8 + i * 22, y0 + 54 - hh]])); g.strokeStyle = '#14323f'; wob(g, [[x0, y0 + 56], [x0 + 120, y0 + 56]]); }
  g.restore();
}
function drawTableBoard(tex, lead, owner, k, now) {
  const g = tex.image.getContext('2d'), w = 360, h = 270;
  g.clearRect(0, 0, w, h); g.fillStyle = '#fbfbf8'; g.fillRect(0, 0, w, h); g.textBaseline = 'alphabetic'; g.textAlign = 'left';
  if (!lead) {
    g.fillStyle = '#9ca3af'; g.font = `700 46px ${FONT}`; g.fillText('Free', 24, 70);
    doodle(g, k % 3, 120, 150, 0.25); tex.needsUpdate = true; return;
  }
  const n = lead.subagents || 0;
  g.fillStyle = '#14323f'; g.font = `700 26px ${FONT}`; g.fillText(clip(g, owner ? `${first(owner)} · ${lead.name}` : lead.name, w - 30), 16, 40);
  g.fillStyle = '#6b7280'; g.font = `400 19px ${FONT}`; g.fillText(clip(g, lead.project || '', w - 30), 16, 64);
  g.fillStyle = '#19a09b'; g.font = `600 21px ${FONT}`; g.fillText(`👥 ${n} agent${n === 1 ? '' : 's'} on it`, 16, 96);
  for (let i = 0; i < Math.min(n, 6); i++) {   // post-its tinted like the juniors' tops
    g.save(); g.translate(16 + i * 36, 106); g.rotate(((i % 3) - 1) * 0.06);
    g.fillStyle = lookFromSeed(`${lead.key}:sub:${i}`).top; g.fillRect(0, 0, 28, 28);
    g.fillStyle = 'rgba(255,255,255,0.8)'; g.beginPath(); g.arc(14, 11, 5, 0, 7); g.fill(); g.fillRect(8, 17, 12, 7); g.restore();
  }
  if (n > 6) { g.fillStyle = '#14323f'; g.font = `600 20px ${FONT}`; g.fillText(`+${n - 6}`, 16 + 6 * 36, 128); }
  const ago = fmtDur(now - lead.startedAt);
  g.fillStyle = '#6b7280'; g.font = `400 19px ${FONT}`; g.fillText(`Started ${ago === '<1m' ? 'just now' : ago + ' ago'}`, 16, 160);
  doodle(g, hash(lead.key) % 3, 150, 188, 1);
  tex.needsUpdate = true;
}

// ------------------------------------------------------------------ build + update
let board = null, boardTex = null, boardSig = '', last = null;
const easels = [];
export const boardMesh = () => board;

export function buildBoards() {
  boardTex = canvasTex(W, H, (g) => drawBoard(g, [], []));
  board = new THREE.Mesh(new THREE.PlaneGeometry(7.4, 2.9), new THREE.MeshStandardMaterial({ map: boardTex, roughness: 0.9, emissive: '#ffffff', emissiveMap: boardTex, emissiveIntensity: 0.35 }));
  board.position.set(-7.5, 1.72, 0); board.name = 'whiteboard'; boardGroup.add(board);
  const frame = std('#8a7a63');
  for (let k = 0; k < MEETING_TABLES; k++) {
    const head = meetingSeat(k, 0), cx = head.x, cz = head.z + 1.1;
    const grp = new THREE.Group(); grp.position.set(cx, 0, cz + 0.98); scene.add(grp);
    const tex = canvasTex(360, 270, () => {});
    box(0.96, 0.72, 0.03, frame, 0, 1.36, 0, grp);
    const face = new THREE.Mesh(new THREE.PlaneGeometry(0.9, 0.675), new THREE.MeshBasicMaterial({ map: tex })); face.position.set(0, 1.36, 0.017); grp.add(face);
    for (const lx of [-0.36, 0.36]) box(0.03, 1.5, 0.03, legMat, lx, 0.75, -0.05, grp).rotation.x = -0.08;
    box(0.03, 1.5, 0.03, legMat, 0, 0.75, -0.3, grp).rotation.x = 0.2;
    box(0.9, 0.03, 0.07, legMat, 0, 0.98, 0.04, grp);
    drawTableBoard(tex, null, null, k, 0);
    easels.push({ tex, sig: '' });
  }
}

// data: { agents, people, doneToday, now (server ms), tables: Map agent key -> meeting table,
//         usageOverall (feed), shared (feed.sharedPlan) }
export function updateBoards(data) {
  last = data;
  const { agents, people, doneToday, now, tables } = data, minute = Math.floor(now / 60000);
  const rows = boardRows(agents, now).map((r) => rowInfo(r, people, now));
  const done = doneToday.map((d) => doneInfo(d, people));
  const strip = usageStrip(people, now, true);   // tokens only: the % lives in the bars above it
  const gauge = gaugeData(data.usageOverall, now);
  const pg = data.shared ? [] : peopleGauges(people, now);
  const sig = JSON.stringify([rows.slice(0, SHOW + 1), rows.length, done.slice(0, SHOW_DONE), done.length, strip, gauge, pg]);   // durations are in the rows
  if (sig !== boardSig) { boardSig = sig; drawBoard(boardTex.image.getContext('2d'), rows, done, strip, gauge, pg); boardTex.needsUpdate = true; }
  easels.forEach((b, k) => {
    const lead = agents.find((a) => tables.get(a.key) === k) || null, owner = lead && ownerName(people, lead.ownerId);
    const s = lead ? `${lead.key}|${lead.name}|${lead.project}|${lead.subagents}|${owner?.name}|${minute}` : 'free';
    if (s !== b.sig) { b.sig = s; drawTableBoard(b.tex, lead, owner, k, now); }
  });
}

// ------------------------------------------------------------------ click: the same lists as text
export function openBoardList() {
  const dlg = document.getElementById('board-dlg'); if (!dlg || !last) return;
  const { agents, people, doneToday, now } = last;
  const li = (parts, cls) => { const e = document.createElement('li'); if (cls) e.className = cls; for (const [t, c] of parts) { const s = document.createElement('span'); s.className = c; s.textContent = t; e.append(s); } return e; };
  const rows = boardRows(agents, now).map((r) => rowInfo(r, people, now));
  document.getElementById('board-working').replaceChildren(...(rows.length ? rows.map((r) => li([
    [r.warn ? (r.slow ? '🐢' : '⚠') : '', 'warn'], [r.who, 'who'], [r.project, 'proj'], [r.subs ? `👥 ${r.subs}` : '', 'subs'], [`${r.word} · ${r.dur}`, 'state'],
  ], r.needs ? 'needs' : '')) : [li([["Nobody's around. Quiet day.", 'who']])]));
  const done = doneToday.map((d) => doneInfo(d, people));
  document.getElementById('board-done').replaceChildren(...(done.length ? done.map((d) => li([[d.who, 'who'], [d.project, 'proj'], [d.dur, 'state']])) : [li([['Nothing yet', 'who']])]));
  dlg.showModal();
}
