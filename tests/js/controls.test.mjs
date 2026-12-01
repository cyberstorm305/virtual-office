import test from 'node:test';
import assert from 'node:assert/strict';
import { checkHelper, probeOnLoad, helperPaired, PAIRED_KEY } from '../../public/js/office/controls.js';

// A tiny localStorage and a fetch that records the URLs it was asked for.
function fakeStorage(init = {}) {
  const m = new Map(Object.entries(init));
  return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, String(v)), removeItem: (k) => m.delete(k) };
}
function recordFetch(reply) {
  const calls = [];
  globalThis.fetch = async (url) => { calls.push(String(url)); if (reply instanceof Error) throw reply; return reply; };
  return calls;
}
const healthy = { ok: true, json: async () => ({ ok: true }) };

test('a browser that never paired does not probe localhost on page load', async () => {
  globalThis.localStorage = fakeStorage();
  const calls = recordFetch(healthy);
  assert.equal(await probeOnLoad(), false);
  assert.deepEqual(calls, []);
});

test('a browser that paired before probes the helper on page load', async () => {
  globalThis.localStorage = fakeStorage({ [PAIRED_KEY]: '1' });
  const calls = recordFetch(healthy);
  assert.equal(await probeOnLoad(), true);
  assert.deepEqual(calls, ['http://localhost:7777/health']);
});

test('finding the helper remembers this browser as paired', async () => {
  globalThis.localStorage = fakeStorage();
  recordFetch(healthy);
  assert.equal(helperPaired(), false);
  assert.equal(await checkHelper(), true);
  assert.equal(helperPaired(), true);
});

test('a failed probe is swallowed and does not mark the browser', async () => {
  globalThis.localStorage = fakeStorage();
  recordFetch(new TypeError('Failed to fetch'));
  assert.equal(await checkHelper(), false);
  assert.equal(helperPaired(), false);
});

test('blocked storage (private mode) means no probe and no crash', async () => {
  Object.defineProperty(globalThis, 'localStorage', { configurable: true, get() { throw new Error('SecurityError'); } });
  const calls = recordFetch(healthy);
  assert.equal(await probeOnLoad(), false);
  assert.deepEqual(calls, []);
  delete globalThis.localStorage;
});
