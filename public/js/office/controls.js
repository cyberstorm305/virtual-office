// The click panel for an agent, the helper on this Mac (open/stop via http://localhost:7777),
// parking via the hub, and browser notifications. Every name goes through textContent.
import { fmtAge } from './state.js';
import { PRODUCT_NAME } from './grouping.js';

export const HELPER = 'http://localhost:7777';
export let helperAvailable = false;

// Only browsers that have paired a Mac (or found its helper) probe localhost on page load. Everyone else
// would just get a console error, and on an https hub maybe a "local network access" prompt.
export const PAIRED_KEY = 'vo.helperPaired';
function storage() { try { return globalThis.localStorage ?? null; } catch { return null; } }
export function helperPaired() { try { return storage()?.getItem(PAIRED_KEY) === '1'; } catch { return false; } }
export function markHelperPaired() { try { storage()?.setItem(PAIRED_KEY, '1'); } catch { /* storage off */ } }

// The helper answers /health only on the Mac it runs on; 1.5 s is plenty for loopback. Errors are swallowed.
let checkedAt = 0;
export async function checkHelper(maxAgeMs = 0) {
  if (maxAgeMs && Date.now() - checkedAt < maxAgeMs) return helperAvailable;
  checkedAt = Date.now();
  try {
    const r = await fetch(`${HELPER}/health`, { signal: AbortSignal.timeout(1500), cache: 'no-store' });
    helperAvailable = r.ok && (await r.json()).ok === true;
  } catch { helperAvailable = false; }
  if (helperAvailable) markHelperPaired();
  return helperAvailable;
}

// Page load: probe only on a browser that has paired before. Opening one of your own agents probes anyway.
export function probeOnLoad() { return helperPaired() ? checkHelper() : Promise.resolve(false); }

export const LABELS = { waiting: 'Waiting on you', blocked: 'Blocked: needs you', idle: 'Your turn', busy: 'Working', done: 'Done', stopped: 'Stopped', unknown: 'Unknown' };
export function panelLabels(a) {
  const bg = a.kind === 'background', finished = a.state === 'done' || a.state === 'stopped';
  return {
    open: bg ? (finished ? 'Open in Terminal (resume)' : 'Open in Terminal') : 'Show its Terminal window',
    close: bg ? (finished ? 'Remove from list' : 'Stop agent') : 'Quit this session',
  };
}
const canPark = (a) => !a.parked && !a.offline && !['busy', 'done', 'stopped'].includes(a.state);

const $ = (id) => document.getElementById(id);
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
let ctx = null, panelKey = null, busy = false;

// ctx: { agent(key), person(id), dev(key), since(key) -> ms in this state, refresh() }
export function initPanel(context) {
  ctx = context;
  const dlg = $('dlg');
  $('dlg-open').onclick = () => helperAction('open');
  $('dlg-close').onclick = () => helperAction('close');
  $('dlg-park').onclick = () => park();
  $('dlg-cancel').onclick = () => dlg.close();
  dlg.addEventListener('click', (e) => { if (e.target === dlg) dlg.close(); });
  dlg.addEventListener('close', () => { panelKey = null; });
}

export const currentPanel = () => panelKey;

// Auto-close only the panel the action belonged to (not one opened for another agent since).
function closeLater(ms, key) { setTimeout(() => { if (panelKey === key) $('dlg').close(); }, ms); }
function setMsg(text, bad) { const m = $('dlg-msg'); m.textContent = text; m.classList.toggle('bad', !!bad); }
function setBusy(b) { busy = b; for (const id of ['dlg-open', 'dlg-close', 'dlg-park']) $(id).disabled = b; }

export function openPanel(key) {
  if (!ctx.agent(key)) return;
  panelKey = key; setMsg(''); setBusy(false);
  renderPanel();
  if (!$('dlg').open) $('dlg').showModal();
  if (ctx.agent(key).mine) checkHelper(10000).then(renderPanel);   // my agent: the helper may be on this Mac
}

// Re-render the open panel after a feed update (state, labels, buttons); the message stays.
export function renderPanel() {
  if (!panelKey) return;
  const a = ctx.agent(panelKey);
  if (!a) { setMsg('This agent has left the office.'); for (const id of ['dlg-open', 'dlg-close', 'dlg-park']) $(id).hidden = true; $('dlg-helperless').hidden = true; return; }
  const owner = ctx.person(a.ownerId), dev = ctx.dev(panelKey);
  const pic = $('dlg-pic');
  pic.style.background = dev ? dev.colors.top : '#19a09b';
  pic.textContent = dev ? dev.logo : '';
  pic.style.fontSize = dev && dev.logo.length > 2 ? '13px' : '18px';
  $('dlg-name').textContent = a.name;
  $('dlg-owner').textContent = owner ? `${owner.name} · ${owner.company?.name || ''}` : '';
  $('dlg-where').textContent = a.project ? `Project: ${a.project}` : '';
  const age = fmtAge(ctx.since(panelKey));
  const what = a.offline ? '💤 Mac offline' : a.parked ? 'Parked' : (LABELS[a.state] || a.state);
  $('dlg-chip').textContent = `${what} · ${age === 'just now' ? 'just now' : 'for ' + age}`;
  $('dlg').className = a.offline ? 'offline' : a.parked ? 'done' : (a.state === 'waiting' ? 'blocked' : a.state);

  const mine = !!a.mine, controls = mine && helperAvailable && !a.offline && !!a.sessionId;
  const L = panelLabels(a);
  $('dlg-open').hidden = !controls; $('dlg-open').textContent = L.open;
  $('dlg-close').hidden = !controls; $('dlg-close').textContent = L.close;
  $('dlg-helperless').hidden = !mine || controls;
  const pk = $('dlg-park');
  pk.hidden = !mine || !(a.parked || canPark(a));
  pk.dataset.action = a.parked ? 'unpark' : 'park';
  pk.textContent = a.parked ? '👋 Wake up' : '☕ Send to break room';
  $('dlg-info').hidden = mine;
}

async function helperAction(action) {
  const key = panelKey, a = ctx.agent(key); if (!a || busy) return;
  setBusy(true);
  setMsg(action === 'open' ? 'Opening…' : 'Confirm on your Mac…');
  try {
    const r = await fetch(`${HELPER}/api/session/${action}`, {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ sessionId: a.sessionId, app: 'terminal' }),
    });
    let body = {};
    try { body = await r.json(); } catch { /* no JSON body */ }
    const message = typeof body.message === 'string' && body.message ? body.message
      : r.status === 409 ? 'Cancelled on the Mac.' : r.ok ? 'Done.' : "Couldn't do that on the Mac.";
    const ok = r.ok && body.ok !== false;
    setMsg(message, !ok);   // the helper's text, verbatim (textContent)
    if (ok) closeLater(action === 'open' ? 900 : 1800, key);
    ctx.refresh();
  } catch {
    setMsg("Couldn't reach the helper on this Mac.", true);
    checkHelper().then(renderPanel);
  } finally { setBusy(false); }
}

async function park() {
  const key = panelKey, a = ctx.agent(key); if (!a || busy || a.id == null) return;
  const action = $('dlg-park').dataset.action;
  setBusy(true); setMsg('Working…');
  try {
    const r = await fetch(`/api/v1/agents/${encodeURIComponent(a.id)}/${action}`, {
      method: 'POST', credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf(), 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (r.status === 419) { location.reload(); return; }
    if (!r.ok) throw new Error(String(r.status));
    setMsg(action === 'park' ? 'Sent to the break room.' : 'Woken up.');
    closeLater(700, key);
    ctx.refresh();
  } catch { setMsg("Couldn't do that. Try again.", true); }
  finally { setBusy(false); }
}

// ------------------------------------------------------------------ browser notifications
export function notify(list) {
  if (!('Notification' in window) || Notification.permission !== 'granted') return;
  for (const n of list) {
    const note = new Notification(n.title, { body: n.body, tag: n.tag, renotify: true });
    note.onclick = () => { window.focus(); note.close(); };
  }
}
export function initNotifyButton() {
  const b = $('notify'), meta = $('meta');
  const label = () => {
    if (!('Notification' in window)) { b.hidden = true; return; }
    b.textContent = Notification.permission === 'granted' ? '🔔 Notifications on'
      : Notification.permission === 'denied' ? '🔕 Notifications blocked' : '🔔 Turn on notifications';
  };
  b.onclick = async () => {
    if (!('Notification' in window)) return;
    if (Notification.permission === 'default') await Notification.requestPermission();
    label();
    if (Notification.permission === 'granted') notify([{ title: `👋 ${PRODUCT_NAME}`, body: "You'll hear from your agents here when they need you.", tag: 'test' }]);
    else if (Notification.permission === 'denied') meta.textContent = 'Notifications are blocked for this site. Allow them in the browser’s site settings.';
  };
  label();
}
