import test from 'node:test';
import assert from 'node:assert/strict';
import { safeArtUrl, safeTrackUrl, nowPlayingView, progressAt, progressFrac, fmtTime, fmtProgress, trackLine, notesOn } from '../../public/js/office/nowplaying.js';

const ART = 'https://i.scdn.co/image/ab67616d00001e02ff9ca10b55ce82ae553c8228';
const TRACK = 'https://open.spotify.com/track/6GyFP1nfCDB8lbD2bG0Hq9';

test('safeArtUrl: only https://i.scdn.co/image/<hex>', () => {
  assert.equal(safeArtUrl(ART), ART);
  for (const u of [
    'http://i.scdn.co/image/ab67616d00001e02ff9ca10b', 'https://i.scdn.co.evil.test/image/ab67616d00001e02ff9ca10b',
    'https://evil.test/image/ab67616d00001e02ff9ca10b', 'https://i.scdn.co@evil.test/image/ab67616d00001e02ff9ca10b',
    'https://i.scdn.co/image/ab67616d00001e02ff9ca10b?x=1', 'https://i.scdn.co/image/ab67616d00001e02ff9ca10b\n', 'https://i.scdn.co/image/XYZ',
    'https://i.scdn.co:8443/image/ab67616d00001e02ff9ca10b', 'javascript:alert(1)', 'data:image/png;base64,AAAA', '', null, undefined, 42, {},
  ]) assert.equal(safeArtUrl(u), null, String(u));
});

test('safeTrackUrl: only https://open.spotify.com/track/<id>', () => {
  assert.equal(safeTrackUrl(TRACK), TRACK);
  for (const u of [
    'http://open.spotify.com/track/abc', 'https://open.spotify.com.evil.test/track/abc', 'https://open.spotify.com@evil.test/track/abc',
    'https://evil.test/track/abc', 'https://open.spotify.com/episode/abc', 'https://open.spotify.com/track/', 'https://open.spotify.com/track/a?b=c',
    'https://open.spotify.com/track/a/../../x', 'javascript:alert(1)', null, 7,
  ]) assert.equal(safeTrackUrl(u), null, String(u));
});

test('nowPlayingView: null for nothing, safe and capped fields otherwise', () => {
  assert.equal(nowPlayingView(null), null);
  assert.equal(nowPlayingView({ title: '  ' }), null);
  assert.equal(nowPlayingView({ title: 5 }), null);
  const v = nowPlayingView({ title: 'Midnight City', artists: 'M83', album: 'Hurry Up', art: ART, trackUrl: TRACK, isPlaying: true, progressMs: 83000, durationMs: 243000, observedAt: 1000 });
  assert.deepEqual({ ...v, key: undefined }, { key: undefined, title: 'Midnight City', artists: 'M83', album: 'Hurry Up', art: ART, trackUrl: TRACK, isPlaying: true, progressMs: 83000, durationMs: 243000, observedAt: 1000 });
  const bad = nowPlayingView({ title: '<img src=x onerror=alert(1)>'.repeat(20), art: 'https://evil.test/a.png', trackUrl: 'javascript:alert(1)', isPlaying: 'yes', progressMs: -5, durationMs: NaN });
  assert.equal(bad.title.length, 120);
  assert.equal(bad.art, null); assert.equal(bad.trackUrl, null); assert.equal(bad.isPlaying, false);
  assert.equal(bad.progressMs, 0); assert.equal(bad.durationMs, 0); assert.equal(bad.artists, '');
  assert.notEqual(nowPlayingView({ title: 'a', artists: 'x' }).key, nowPlayingView({ title: 'a', artists: 'y' }).key);
});

test('progressAt interpolates while playing and clamps to the end', () => {
  const v = { isPlaying: true, progressMs: 10000, durationMs: 60000, observedAt: 1000 };
  assert.equal(progressAt(v, 6000), 15000);
  assert.equal(progressAt(v, 500), 10000);          // clock behind: never goes backwards
  assert.equal(progressAt(v, 1_000_000), 60000);
  assert.equal(progressAt({ ...v, isPlaying: false }, 6000), 10000);
  assert.equal(progressFrac(v, 31000), 40000 / 60000);
  assert.equal(progressFrac({ ...v, durationMs: 0 }, 31000), 0);
});

test('fmtTime / fmtProgress', () => {
  assert.equal(fmtTime(0), '0:00');
  assert.equal(fmtTime(83000), '1:23');
  assert.equal(fmtTime(59999), '0:59');
  assert.equal(fmtTime(3723000), '1:02:03');
  assert.equal(fmtTime(-1), '0:00');
  assert.equal(fmtTime(NaN), '0:00');
  assert.equal(fmtProgress({ isPlaying: false, progressMs: 83000, durationMs: 243000, observedAt: 0 }, 0), '1:23 / 4:03');
  assert.equal(fmtProgress({ isPlaying: false, progressMs: 83000, durationMs: 0, observedAt: 0 }, 0), '1:23');
});

test('trackLine', () => {
  assert.equal(trackLine({ isPlaying: true, title: 'T', artists: 'A, B' }), '🎵 T — A, B');
  assert.equal(trackLine({ isPlaying: false, title: 'T', artists: '' }), '⏸ T');
});

test('notesOn: while Spotify plays, or with a Jam set when no Spotify account is linked', () => {
  const playing = { isPlaying: true }, paused = { isPlaying: false };
  assert.equal(notesOn(playing, false, true), true);
  assert.equal(notesOn(playing, true, true), true);
  assert.equal(notesOn(paused, true, true), false);    // linked and paused: quiet, even with a Jam
  assert.equal(notesOn(null, true, true), false);      // linked, nothing playing
  assert.equal(notesOn(null, true, false), true);      // Task-19 behaviour: Jam set, no Spotify linked
  assert.equal(notesOn(paused, true, false), true);
  assert.equal(notesOn(null, false, false), false);
});
