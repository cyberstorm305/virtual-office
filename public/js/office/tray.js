// Triage: the in-tray on my exec desk and the N key. Click my tray or press N to open the agent that
// has waited longest for me; N again opens the next one (wrapping). Esc closes the panel (native
// <dialog>), and the camera goes back to where it was. N is ignored while typing.
import { trayOrder, nextInTray } from './triage.js';

// ctx: { agents() feed agents, me() my user id, current() open panel key, open(key), focus(key), restore() }
export function initTray(ctx) {
  function openNext() {
    const next = nextInTray(trayOrder(ctx.agents(), ctx.me()), ctx.current());
    if (!next) return false;
    ctx.focus(next); ctx.open(next);
    return true;
  }
  addEventListener('keydown', (e) => {
    if ((e.key !== 'n' && e.key !== 'N') || e.ctrlKey || e.metaKey || e.altKey || e.repeat) return;
    const el = e.target;
    if (el && (/^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) || el.isContentEditable)) return;
    if (document.getElementById('board-dlg')?.open) return;   // the whiteboard list is in front
    e.preventDefault(); openNext();
  });
  document.getElementById('dlg').addEventListener('close', () => ctx.restore());
  return { openNext };
}
