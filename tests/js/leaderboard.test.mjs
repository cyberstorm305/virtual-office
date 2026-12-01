import test from 'node:test';
import assert from 'node:assert/strict';
import { leaderboardRows, leaderboardTitle } from '../../public/js/office/leaderboard.js';
import { fmtTokens } from '../../public/js/office/usage.js';

const lb = {
  weekOf: '2026-11-30',
  rows: [
    { userId: 7, name: 'Priya Shah', total: 4_200_000, share: 0.5612 },
    { userId: 3, name: 'Dana Reyes', total: 2_000_000, share: 0.2671 },
    { userId: 9, name: '  Tom  ', total: 950, share: 0.0049 },
  ],
};

test('leaderboardRows: ranks from 1, fmtTokens totals, whole-number pct, first names', () => {
  assert.deepEqual(leaderboardRows(lb), [
    { rank: 1, name: 'Priya', tokens: '4.2M', pct: 56 },
    { rank: 2, name: 'Dana', tokens: fmtTokens(2_000_000), pct: 27 },
    { rank: 3, name: 'Tom', tokens: '950', pct: 0 },
  ]);
});

test('leaderboardRows: missing or empty input gives []', () => {
  assert.deepEqual(leaderboardRows(undefined), []);
  assert.deepEqual(leaderboardRows(null), []);
  assert.deepEqual(leaderboardRows({}), []);
  assert.deepEqual(leaderboardRows({ weekOf: '2026-11-30', rows: [] }), []);
});

test('leaderboardRows: bad share or total do not throw', () => {
  assert.deepEqual(leaderboardRows({ rows: [{ name: 'Ann Lee', total: null, share: undefined }] }), [{ rank: 1, name: 'Ann', tokens: '0', pct: 0 }]);
});

test('leaderboardTitle', () => {
  assert.equal(leaderboardTitle(lb), "This week's tokens");
  assert.equal(leaderboardTitle(null), "This week's tokens");
});

test('leaderboardRows: a shared first name gets the last initial, others stay first name only', () => {
  const rows = leaderboardRows({ rows: [
    { name: 'Matt Turner', total: 3, share: 0.3 },
    { name: 'Priya Shah', total: 2, share: 0.2 },
    { name: 'matt  O\'Brien', total: 1, share: 0.1 },
    { name: 'Matt', total: 1, share: 0.1 },
  ] });
  assert.deepEqual(rows.map((r) => r.name), ['Matt T', 'Priya', "matt O", 'Matt']);
});
