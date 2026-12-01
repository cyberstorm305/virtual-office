// The 2D view of the live office: the same feed, helpers and panel as the 3D page, as a list.
// People are grouped by company; my agents open the shared panel (controls.js). Every
// user-supplied string goes through textContent.
import { startFeed } from './feed.js';
import { notificationsFor, fmtAge } from './state.js';
import { clockSkew, fmtDur } from './triage.js';
import { groupByCompany, officeCounts, companyIconSrc, PRODUCT_NAME } from './grouping.js';
import { probeOnLoad, initPanel, openPanel, renderPanel, initNotifyButton, notify, currentPanel } from './controls.js';
import { initTray } from './tray.js';
import { initSound, chime, ding } from './sound.js';
import { renderGauge, renderUsageLine } from './gauge.js';
import { usageTitle } from './usage.js';
import { leaderboardRows, leaderboardTitle } from './leaderboard.js';
import { jamView } from './jam.js';
import { nowPlayingView, progressFrac, fmtProgress } from './nowplaying.js';

const $ = (id) => document.getElementById(id);
const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };

let data = { me: null, people: [], agents: [], doneToday: [], sharedPlan: false };
let skew = 0;
const prevStates = new Map();   // for notificationsFor
const prevSeen = new Map();     // agent key -> last state, for the "finished" ding
let notesPrimed = false;        // the first poll only records states, it never notifies
const serverNow = () => Date.now() + skew;
const inState = (a) => (Number.isFinite(a?.stateSince) ? serverNow() - a.stateSince : NaN);

const STATUS = { waiting: ['Waiting', 'needs'], blocked: ['Blocked', 'needs'], idle: ['Your turn', 'needs'], busy: ['Working', 'busy'] };
function statusOf(a) {
  if (a.offline) return ['💤 Mac offline', 'offline'];
  if (a.parked) return ['Parked', 'parked'];
  return STATUS[a.state] || [a.state, 'offline'];
}

initPanel({
  agent: (key) => data.agents.find((a) => a.key === key),
  person: (id) => data.people.find((p) => p.id === id),
  dev: () => null,   // no 3D figure here: the panel falls back to the brand colour
  since: (key) => inState(data.agents.find((a) => a.key === key)),
  refresh: () => feed.refresh(),
});
initNotifyButton();
initSound();
probeOnLoad().then(renderPanel);
initTray({ agents: () => data.agents, me: () => data.me, current: currentPanel, open: openPanel, focus() {}, restore() {} });

function companyIcon(company) {
  const src = companyIconSrc(company.slug);
  if (!src) return null;
  const i = el('img', 'cico'); i.src = src; i.alt = ''; i.setAttribute('aria-hidden', 'true');
  return i;
}

function agentRow({ a, stuck, slow }) {
  const [label, cls] = statusOf(a);
  const mine = !!a.mine;
  const row = el(mine ? 'button' : 'div', `agent ${cls}${stuck ? ' stuck' : ''}${mine ? ' mine' : ''}`);
  if (mine) { row.type = 'button'; row.onclick = () => openPanel(a.key); }
  const top = el('div', 'a-top');
  const chip = el('span', 'chip', label);
  top.append(el('span', 'a-name', a.name), chip);
  const age = inState(a);
  if (!a.offline && Number.isFinite(age)) chip.textContent = `${label} · ${fmtAge(age)}`;
  if (stuck) top.append(el('span', 'warn', '⚠ stuck'));
  if (slow) top.append(el('span', 'warn', '🐢 slow'));
  const meta = el('div', 'a-meta');
  if (a.project) meta.append(el('span', null, a.project));
  if ((a.subagents || 0) > 0 && a.state === 'busy' && !a.offline && !a.parked) meta.append(el('span', null, `👥 leading ${a.subagents}`));
  if (Number.isFinite(a.startedAt)) meta.append(el('span', null, `running ${fmtDur(serverNow() - a.startedAt)}`));
  row.append(top, meta);
  return row;
}

function personBlock({ person, rows, waiting }, meId) {
  const box = el('section', `person${person.online ? '' : ' away'}`);
  const head = el('div', 'p-head');
  head.append(el('span', 'p-name', person.name));
  if (person.id === meId) head.append(el('span', 'you', 'you'));
  head.append(el('span', `dot ${person.online ? 'on' : 'off'}`), el('span', 'p-state', person.online ? 'online' : 'away'));
  const n = rows.length;
  head.append(el('span', 'p-count', `${n} agent${n === 1 ? '' : 's'} · ${waiting} waiting`));
  box.append(head);
  const use = el('div', 'p-usage');   // Claude usage: "1.2M tokens today · 5h 34% · wk 61%"
  if (renderUsageLine(use, person.usage, serverNow(), data.sharedPlan)) {
    use.title = usageTitle(person.usage, serverNow(), data.sharedPlan);
    box.append(use);
  }
  const list = el('div', 'agents');
  if (!rows.length) list.append(el('div', 'none', 'No agents running'));
  for (const r of rows) list.append(agentRow(r));
  box.append(list);
  return box;
}

function renderDone() {
  const ul = $('done'); ul.replaceChildren();
  const rows = data.doneToday;
  $('done-empty').hidden = rows.length > 0;
  for (const d of rows) {
    const owner = data.people.find((p) => p.id === d.ownerId);
    const li = el('li');
    li.append(el('span', 'who', `${owner ? owner.name + ' · ' : ''}${d.name}`));
    if (d.project) li.append(el('span', 'proj', d.project));
    li.append(el('span', 'dur', fmtDur(d.durationMs)));
    ul.append(li);
  }
}

// "🎵 Office Jam — <label> [Join] [QR]" plus what the office DJ is playing on Spotify (art, title,
// artists, progress, "Open in Spotify"); hidden when there's neither. Links and art are host-checked
// (jam.js / nowplaying.js); text goes through textContent.
let jamId = null, npId = null;
function renderJam(music, nowMs) {
  const box = $('jam'), v = jamView(music), np = nowPlayingView(music?.nowPlaying);
  box.hidden = !v && !np;
  const id = v ? `${v.url}|${v.label}|${v.setAt}` : '';
  if (id !== jamId) {   // keep the QR image from reloading on every poll
    jamId = id;
    const row = $('jam-row'); row.replaceChildren();
    if (v) {
      const join = el('a', 'btn', 'Join'); join.href = v.url; join.target = '_blank'; join.rel = 'noopener noreferrer';
      const qr = el('img'); qr.src = v.qr; qr.width = 64; qr.height = 64; qr.alt = 'QR code to join the office Jam';
      row.append(el('span', 'j-title', '🎵 Office Jam'), ...(v.label ? [el('span', 'j-label', `— ${v.label}`)] : []), join, qr);
    }
    row.hidden = !v;
  }
  const npBox = $('jam-np');
  npBox.hidden = !np;
  if (!np) { npBox.replaceChildren(); npId = null; return; }
  const nid = `${np.key}|${np.art}`;
  if (nid !== npId) {
    npId = nid;
    const parts = [];
    if (np.art) { const art = el('img', 'np-art'); art.referrerPolicy = 'no-referrer'; art.src = np.art; art.alt = ''; art.width = 56; art.height = 56; parts.push(art); }
    const text = el('div', 'np-text');
    const bar = el('div', 'np-bar'); bar.append(el('span'));
    const foot = el('div', 'np-foot'); foot.append(el('span', 'np-time'));
    if (np.trackUrl) { const open = el('a', 'np-open', 'Open in Spotify'); open.href = np.trackUrl; open.target = '_blank'; open.rel = 'noopener noreferrer'; foot.append(open); }
    text.append(el('div', 'np-state'), el('div', 'np-title', np.title), el('div', 'np-artists', [np.artists, np.album].filter(Boolean).join(' · ')), bar, foot);
    parts.push(text);
    npBox.replaceChildren(...parts);
  }
  npBox.querySelector('.np-state').textContent = np.isPlaying ? '🎵 Now playing' : '⏸ Paused';
  npBox.querySelector('.np-bar span').style.width = `${(progressFrac(np, nowMs) * 100).toFixed(1)}%`;
  npBox.querySelector('.np-time').textContent = fmtProgress(np, nowMs);
}

// The weekly leaderboard card (the whole card links to /leaderboard). Hidden when the feed has no
// `leaderboard` (admin setting off). Rebuilt only when the rows change.
let lbKey = null;
function renderLeaderboard(lb) {
  const box = $('leaderboard');
  if (!box) return;
  box.hidden = !lb;
  const rows = leaderboardRows(lb), key = lb ? JSON.stringify(rows) : '';
  if (key === lbKey) return;
  lbKey = key;
  box.querySelector('.lb-title').textContent = leaderboardTitle(lb);
  if (!rows.length) { box.querySelector('.lb-rows').replaceChildren(el('li', 'muted', 'No tokens yet this week.')); return; }
  box.querySelector('.lb-rows').replaceChildren(...rows.map((r) => {
    const li = el('li');
    li.append(el('span', 'lb-rank', String(r.rank)), el('span', 'lb-name', r.name), el('span', 'lb-tok', r.tokens), el('span', 'lb-pct', `${r.pct}%`));
    return li;
  }));
}

function update(feedData) {
  if (feedData.agents?.length) $('first-run')?.remove();   // the first agent arrived: no more first-run card
  const { me, people, agents, doneToday, now, receivedAt } = feedData;
  data = { me, people, agents, doneToday, sharedPlan: !!feedData.sharedPlan };
  skew = clockSkew(now, receivedAt);
  const t = serverNow();
  renderGauge($('gauge'), feedData.usageOverall, t);
  renderLeaderboard(feedData.leaderboard);
  renderJam(feedData.music, t);

  const groups = $('groups'); groups.replaceChildren();
  for (const g of groupByCompany(people, agents, me, t)) {
    const sec = el('div', 'company');
    sec.style.setProperty('--accent', /^#[0-9a-f]{3,8}$/i.test(g.company.accent || '') ? g.company.accent : '#19a09b');
    const h = el('h2');
    const ico = companyIcon(g.company);
    if (ico) h.append(ico);
    h.append(el('span', null, g.company.name));
    const people2 = el('div', 'people');
    for (const p of g.people) people2.append(personBlock(p, me));
    sec.append(h, people2);
    groups.append(sec);
  }
  renderDone();

  const c = officeCounts(agents, me);
  const chip = (text, cls) => el('span', `count ${cls}`, text);
  $('counts').replaceChildren(chip(`${c.needMe} need you`, 'needs'), chip(`${c.working} working`, 'busy'), chip(`${c.onBreak} on a break`, 'done'));
  document.title = c.needMe ? `(${c.needMe}) 👋 ${PRODUCT_NAME}` : PRODUCT_NAME;

  for (const a of agents) {   // one of my agents finished: ding (throttled in sound.js)
    if (a.mine && prevSeen.get(a.key) === 'busy' && a.state === 'done' && !a.parked && !a.offline) ding();
  }
  prevSeen.clear(); for (const a of agents) prevSeen.set(a.key, a.state);
  const notes = notificationsFor(prevStates, agents, me, { first: !notesPrimed });
  notesPrimed = true;
  for (const n of notes) chime(n.tag.split(':')[0]);   // tag = "<agent key>:<state>"
  notify(notes);
  renderPanel();
  $('error').hidden = true;
  $('meta').textContent = `Updated ${new Date().toLocaleTimeString()}`;
}

const feed = startFeed(update, (err, kind) => {
  const e = $('error'); e.hidden = false;
  e.textContent = kind === 'render' ? "Something went wrong showing the office. It'll retry." : "Can't reach the office right now. Retrying…";
});
