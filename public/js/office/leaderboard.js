// The weekly token leaderboard (feed.leaderboard) as display rows, shared by the 3D board and 2D card.
// Pure functions: no DOM, no Three.
import { fmtTokens } from './usage.js';

// [{ rank, name (first), tokens: '4.2M', pct: 56 }]; [] when the feed has no leaderboard or no rows.
export function leaderboardRows(lb) {
  const rows = Array.isArray(lb?.rows) ? lb.rows : [];
  const parts = rows.map((r) => String(r?.name || '').trim().split(/\s+/));
  const firstCount = {};
  for (const p of parts) firstCount[p[0].toLowerCase()] = (firstCount[p[0].toLowerCase()] || 0) + 1;
  return rows.map((r, i) => {
    const total = Number(r?.total), share = Number(r?.share);
    const [first, ...rest] = parts[i];
    // Two people with the same first name: "Sam T" for each of them (first name alone if no surname).
    const last = rest.length ? rest[rest.length - 1] : '';
    return {
      rank: i + 1,
      name: firstCount[first.toLowerCase()] > 1 && last ? `${first} ${Array.from(last)[0]}` : first,
      tokens: fmtTokens(Number.isFinite(total) ? total : 0),
      pct: Number.isFinite(share) ? Math.round(share * 100) : 0,
    };
  });
}

export const leaderboardTitle = () => "This week's tokens";
