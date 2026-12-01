<style>
  /* agent panel */
  dialog { border: 1px solid var(--line); border-radius: 16px; background: var(--card); color: var(--ink);
           padding: 18px; width: min(380px, calc(100vw - 32px)); box-shadow: 0 20px 50px rgba(0,0,0,.25); }
  dialog::backdrop { background: rgba(10,28,38,.35); }
  .dlg-top { display: flex; gap: 12px; align-items: center; }
  .avatar { width: 48px; height: 48px; border-radius: 50%; flex: none; display: grid; place-items: center;
            color: #fff; font-weight: 800; font-size: 18px; font-family: ui-monospace, Menlo, monospace; }
  .dlg-name { font-weight: 700; font-size: 16px; line-height: 1.25; word-break: break-word; }
  .dlg-where { color: var(--muted); font-size: 12.5px; word-break: break-word; }
  .dlg-actions { display: grid; gap: 8px; margin-top: 16px; }
  .dlg-actions button { padding: 9px 12px; font-size: 14px; text-align: left; }
  .dlg-actions .primary { background: linear-gradient(90deg, var(--teal-a), var(--teal-b)); color: #0a1c26; border-color: transparent; font-weight: 600; }
  .dlg-actions .danger { color: var(--red); }
  .dlg-actions button:disabled { opacity: .55; cursor: progress; }
  .dlg-note { font-size: 13px; color: var(--muted); margin-top: 12px; }
  .dlg-note a { color: var(--teal-a); font-weight: 600; }
  .dlg-msg { font-size: 13px; color: var(--muted); margin-top: 12px; min-height: 1em; white-space: pre-wrap; }
  .dlg-msg.bad { color: var(--red); }
</style>
