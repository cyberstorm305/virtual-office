import test from 'node:test';
import assert from 'node:assert/strict';
import { officeCounts, groupByCompany } from '../../public/js/office/grouping.js';

const NOW = 1_800_000_000_000;
const home = { slug: 'initech', name: 'Initech', accent: '#75e6e2' }, pc = { slug: 'globex', name: 'Globex', accent: '#6590a3' };
const people = [
  { id: 1, name: 'Ann', order: 0, company: pc }, { id: 2, name: 'Me', order: 1, company: home }, { id: 3, name: 'Bo', order: 2, company: home },
];
const ag = (o) => ({ ownerId: 3, state: 'busy', offline: false, parked: false, stateSince: NOW - 60000, startedAt: NOW - 60000, ...o });

test('my company and me come first, others keep feed order', () => {
  const g = groupByCompany(people, [], 2, NOW);
  assert.deepEqual(g.map((x) => x.company.slug), ['initech', 'globex']);
  assert.deepEqual(g[0].people.map((p) => p.person.name), ['Me', 'Bo']);
});

test('rows: needs-you first, finished left out, stuck marked, waiting counted', () => {
  const agents = [
    ag({ key: 'w', state: 'busy' }), ag({ key: 'n', state: 'waiting', stateSince: NOW - 30 * 60000 }),
    ag({ key: 'd', state: 'done' }), ag({ key: 'p', state: 'idle', parked: true }),
  ];
  const bo = groupByCompany(people, agents, 2, NOW)[0].people[1];
  assert.deepEqual(bo.rows.map((r) => r.a.key), ['n', 'w', 'p']);
  assert.equal(bo.rows[0].stuck, true);
  assert.equal(bo.waiting, 1);
});

test('counts follow the 3D rules', () => {
  const agents = [
    ag({ key: 'a', ownerId: 2, state: 'waiting' }), ag({ key: 'b', ownerId: 3, state: 'blocked' }),
    ag({ key: 'c', state: 'busy' }), ag({ key: 'd', state: 'done' }), ag({ key: 'e', parked: true, state: 'idle' }),
    ag({ key: 'f', offline: true, state: 'waiting' }),
  ];
  assert.deepEqual(officeCounts(agents, 2), { needMe: 1, waiting: 2, working: 1, onBreak: 2 });
});
