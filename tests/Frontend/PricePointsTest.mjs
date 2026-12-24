import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const context = vm.createContext({ window: {} });
vm.runInContext(await readFile('public/build/hifi/hf-book.js', 'utf8'), context);

test('prices sit on their own dates and reach from the first day to now', () => {
  const now = Date.parse('2026-12-24T12:00:00Z');
  const points = context.hfPricePoints({
    current: 9,
    history: [
      { date: '2026-12-10', price: '10.00' },
      { date: '2026-10-01', price: '14.00' },
      { date: '2026-11-01', price: '12.00' },
      { date: '2026-12-12', price: null },
    ],
  }, now);

  assert.deepEqual(
    [...points].map(({ t, v }) => [new Date(t).toISOString().slice(0, 10), v]),
    [['2026-11-24', 12], ['2026-12-10', 10], ['2026-12-24', 9]],
  );
});
