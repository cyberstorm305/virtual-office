// Pure grouping for the 2D view (no DOM): people by company, each person's agents in triage order,
// and the header counts. `now` is server-clock milliseconds (Date.now() + clockSkew).
import { needsAttention } from './state.js';
import { boardRows } from './triage.js';

// Team logos: a fixed list keyed by team slug, never built from user data. Empty by default; to show
// a logo beside a team's name tags, put the image under public/brand/ and add it here, for example
// { acme: '/brand/acme.svg' }.
export const COMPANY_ICONS = {};
const wsMeta = typeof document === 'undefined' ? null : document.querySelector('meta[name="office-workspace"]');
export const OFFICE_NAME = wsMeta?.content || '';
export const PRODUCT_NAME = wsMeta?.dataset.product || 'Virtual Office';
export const companyIconSrc = (slug) => (Object.hasOwn(COMPANY_ICONS, slug) ? COMPANY_ICONS[slug] : null);

// Header chips, same rules as the 3D office: needs-you = online, not parked, needing attention;
// working = busy and online; on a break = parked or finished (Mac online).
export function officeCounts(agents, meId) {
  const c = { needMe: 0, waiting: 0, working: 0, onBreak: 0 };
  for (const a of agents) {
    if (a.offline) continue;
    if (a.parked || a.state === 'done' || a.state === 'stopped' || a.state === 'unknown') c.onBreak++;
    else if (needsAttention(a.state)) { c.waiting++; if (a.ownerId === meId) c.needMe++; }
    else if (a.state === 'busy') c.working++;
  }
  return c;
}

// -> [{ company: {slug,name,accent}, people: [{ person, rows: [{a, stuck, slow}], waiting }] }]
// My company first and me first inside it; otherwise the feed's order. Finished agents are left out
// of the rows (they appear in "Done today"); a person with no agents still shows.
export function groupByCompany(people, agents, meId, now) {
  const groups = new Map();
  for (const person of people || []) {
    const slug = person.company?.slug || '';
    if (!groups.has(slug)) groups.set(slug, { company: person.company || { slug: '', name: '', accent: '#19a09b' }, people: [] });
    const theirs = agents.filter((a) => a.ownerId === person.id);
    groups.get(slug).people.push({
      person,
      rows: boardRows(theirs, now),
      waiting: theirs.filter((a) => !a.offline && !a.parked && needsAttention(a.state)).length,
    });
  }
  const isMe = (x) => (x.person.id === meId ? 1 : 0);
  const out = [...groups.values()];
  for (const g of out) g.people.sort((x, y) => isMe(y) - isMe(x) || (x.person.order ?? 0) - (y.person.order ?? 0));
  const hasMe = (g) => (g.people.some((p) => p.person.id === meId) ? 1 : 0);
  return out.sort((x, y) => hasMe(y) - hasMe(x));
}
