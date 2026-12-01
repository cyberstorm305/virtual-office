// "Now playing" from the feed's music.nowPlaying, re-checked on the client before any URL is used. Pure (no DOM).
// Mirrors App\Support\NowPlaying: art only from https://i.scdn.co/image/<hex>, links only to
// https://open.spotify.com/track/<id>; text is capped and only ever rendered with textContent / fillText.
const ART = /^https:\/\/i\.scdn\.co\/image\/[0-9a-f]{16,80}$/;
const TRACK = /^https:\/\/open\.spotify\.com\/track\/[A-Za-z0-9]{1,64}$/;

export const safeArtUrl = (u) => (typeof u === 'string' && ART.test(u) ? u : null);
export const safeTrackUrl = (u) => (typeof u === 'string' && TRACK.test(u) ? u : null);

const text = (s, n = 120) => (typeof s === 'string' ? s.slice(0, n) : '');
const ms = (v) => (Number.isFinite(v) && v >= 0 ? v : 0);

// null (nothing playing / malformed) or { key, title, artists, album, art, trackUrl, isPlaying, progressMs, durationMs, observedAt }.
export function nowPlayingView(np) {
  const title = text(np?.title).trim();
  if (!title) return null;
  const artists = text(np.artists), trackUrl = safeTrackUrl(np.trackUrl);
  return {
    key: `${title}\n${artists}\n${trackUrl || ''}`,
    title, artists, album: text(np.album), art: safeArtUrl(np.art), trackUrl,
    isPlaying: np.isPlaying === true, progressMs: ms(np.progressMs), durationMs: ms(np.durationMs), observedAt: ms(np.observedAt),
  };
}

// Progress at server time `nowMs`: advances from observedAt while playing, never past the track's end.
export function progressAt(v, nowMs) {
  let p = v.progressMs;
  if (v.isPlaying && v.observedAt && Number.isFinite(nowMs)) p += Math.max(0, nowMs - v.observedAt);
  return v.durationMs > 0 ? Math.min(p, v.durationMs) : p;
}

// 0..1 for a progress bar.
export const progressFrac = (v, nowMs) => (v.durationMs > 0 ? progressAt(v, nowMs) / v.durationMs : 0);

// 83000 → "1:23", 3723000 → "1:02:03".
export function fmtTime(msVal) {
  const s = Math.floor(ms(msVal) / 1000), h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = String(s % 60).padStart(2, '0');
  return h ? `${h}:${String(m).padStart(2, '0')}:${sec}` : `${m}:${sec}`;
}

// "1:23 / 4:03" (or just the elapsed time when the length is unknown).
export const fmtProgress = (v, nowMs) => (v.durationMs > 0 ? `${fmtTime(progressAt(v, nowMs))} / ${fmtTime(v.durationMs)}` : fmtTime(progressAt(v, nowMs)));

// Jukebox notes: while Spotify plays, or — when no Spotify account is linked to tell us — while a Jam is set.
export const notesOn = (np, jamOn, spotifyLinked) => !!np?.isPlaying || (!!jamOn && !spotifyLinked);

// The header chip / tag line: "🎵 Title — Artists" (⏸ when paused).
export const trackLine = (v) => `${v.isPlaying ? '🎵' : '⏸'} ${v.title}${v.artists ? ` — ${v.artists}` : ''}`;
