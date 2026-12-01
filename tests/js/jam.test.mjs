import test from 'node:test';
import assert from 'node:assert/strict';
import { safeJamUrl, jamView } from '../../public/js/office/jam.js';

test('accepts Spotify Jam / share links', () => {
  for (const u of [
    'https://open.spotify.com/socialsession/abc123?si=x', 'https://open.spotify.com/playlist/37i9', 'https://open.spotify.com/album/1',
    'https://open.spotify.com/track/1', 'https://spotify.link/AbCd', 'https://spotify.app.link/xyz?a=b',
  ]) assert.equal(safeJamUrl(u), u);
});

test('rejects everything else', () => {
  for (const u of [
    'javascript:alert(1)', 'data:text/html,hi', 'http://open.spotify.com/socialsession/a', 'https://open.spotify.com.evil.test/socialsession/a',
    'https://evilopen.spotify.com/socialsession/a', 'https://example.test/x', 'https://u:p@open.spotify.com/socialsession/a',
    'https://open.spotify.com@evil.test/socialsession/a', 'https://evil.test@open.spotify.com/socialsession/a', 'https://evil.test\\@open.spotify.com/socialsession/a',
    'https://open.spotify.com:8443/socialsession/a', 'https://open.spotify.com/user/x', 'https://open.spotify.com/socialsession/', 'https://open.spotify.com',
    'https://open.spotify.com/socialsession/a b', `https://open.spotify.com/socialsession/${'a'.repeat(300)}`, 'open.spotify.com/socialsession/a', '', null, undefined, 42, {},
  ]) assert.equal(safeJamUrl(u), null, String(u));
});

test('jamView: null for none or unsafe, trimmed fields and a versioned QR otherwise', () => {
  assert.equal(jamView(null), null);
  assert.equal(jamView({ url: 'https://evil.test/x', label: 'x' }), null);
  const v = jamView({ url: 'https://open.spotify.com/socialsession/demo', label: 'Focus', setBy: 'Matt', setAt: 1234 });
  assert.deepEqual(v, { url: 'https://open.spotify.com/socialsession/demo', label: 'Focus', setBy: 'Matt', setAt: 1234, qr: '/music/qr.svg?v=1234' });
  assert.equal(jamView({ url: 'https://spotify.link/a', label: 5 }).label, '');
});
