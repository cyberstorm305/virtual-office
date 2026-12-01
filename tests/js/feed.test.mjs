import test from 'node:test';
import assert from 'node:assert/strict';
import { startFeed } from '../../public/js/office/feed.js';

// One poll against a stubbed fetch; resolves with what onData received.
function pollOnce(body) {
  globalThis.fetch = async () => ({ ok: true, status: 200, json: async () => body });
  return new Promise((resolve, reject) => {
    const feed = startFeed((d) => { feed.stop(); resolve(d); }, (e) => { feed.stop(); reject(e); });
  });
}

test('the feed passes the weekly leaderboard through, and null when the hub omits it', async () => {
  const lb = { weekOf: '2026-11-30', rows: [{ userId: 1, name: 'Dana Reyes', total: 10, share: 1 }] };
  assert.deepEqual((await pollOnce({ now: 1, leaderboard: lb })).leaderboard, lb);
  assert.equal((await pollOnce({ now: 1 })).leaderboard, null);
});
