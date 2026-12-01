// The office Jam link, re-checked on the client before it is ever used as an href. Pure (no DOM).
// Mirrors App\Support\JamLink on the hub: https, no userinfo or port, an exact Spotify host.
const OPEN_PATHS = ['/socialsession/', '/playlist/', '/album/', '/track/'];
const ANY_PATH_HOSTS = ['spotify.link', 'spotify.app.link'];

// The normalised URL string when `raw` is an acceptable Spotify link, else null.
export function safeJamUrl(raw) {
  if (typeof raw !== 'string' || raw.length > 300 || !/^[\x21-\x7e]+$/.test(raw) || raw.includes('\\')) return null;
  let u;
  try { u = new URL(raw); } catch { return null; }
  if (u.protocol !== 'https:' || u.port !== '' || u.username !== '' || u.password !== '') return null;
  if (raw.slice(8).split('/')[0].includes('@')) return null;
  const ok = ANY_PATH_HOSTS.includes(u.hostname)
    || (u.hostname === 'open.spotify.com' && OPEN_PATHS.some((p) => u.pathname.startsWith(p) && u.pathname.length > p.length));
  return ok ? u.href : null;
}

// What the office shows for a feed `music` value: null (nothing / unsafe) or { url, label, setBy, setAt, qr }.
export function jamView(music) {
  const url = safeJamUrl(music?.url);
  if (!url) return null;
  const setAt = Number.isFinite(music.setAt) ? music.setAt : 0;
  return {
    url,
    label: typeof music.label === 'string' ? music.label.slice(0, 40) : '',
    setBy: typeof music.setBy === 'string' ? music.setBy.slice(0, 40) : '',
    setAt,
    qr: `/music/qr.svg?v=${setAt}`,
  };
}
