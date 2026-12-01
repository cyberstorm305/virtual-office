// Polls the hub's office feed every 2.5 s and hands { me, people, agents, doneToday, now (server ms),
// receivedAt (client ms), sharedPlan, usageOverall, music, leaderboard (null when the setting is off) }
// to the callback.
// onError(error, kind): kind 'network' when the feed couldn't be fetched, 'render' when onData threw.
export const POLL_MS = 2500;

export function startFeed(onData, onError) {
  let timer = null, stopped = false, inFlight = false, again = false;
  async function poll() {
    if (inFlight) { again = true; return; }   // one request at a time; a refresh during one polls right after
    inFlight = true; clearTimeout(timer);
    try {
      let data = null;
      try {
        const r = await fetch('/api/v1/office', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if ([401, 403, 419].includes(r.status)) { stopped = true; location.reload(); return; }   // signed out or 2FA reset: reload goes to login
        if (!r.ok) throw new Error(`HTTP ${r.status}`);
        data = await r.json();
      } catch (e) {
        onError?.(e, 'network');
        return;
      }
      try {
        onData({ me: data.me, people: data.people || [], agents: data.agents || [], doneToday: data.doneToday || [], now: data.now, receivedAt: Date.now(),
          sharedPlan: !!data.sharedPlan, usageOverall: data.usageOverall || null, music: data.music || null,
          leaderboard: data.leaderboard || null });
      } catch (e) {
        console.error(e);
        onError?.(e, 'render');
      }
    } finally {
      inFlight = false;
      if (!stopped) timer = setTimeout(poll, again ? 0 : POLL_MS);
      again = false;
    }
  }
  poll();
  return { refresh: poll, stop() { stopped = true; clearTimeout(timer); } };
}
