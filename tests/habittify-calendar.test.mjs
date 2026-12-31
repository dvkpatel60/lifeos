import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeMonth, toISODate } from '../public_html/habittify/static/calendar-math.mjs';

test('log keys are zero-padded local dates', () => {
  assert.equal(toISODate(new Date(2026, 2, 1)), '2026-03-01');
  assert.equal(toISODate(new Date(2026, 11, 31)), '2026-12-31');
});

test('month navigation crosses the year boundary in both directions', () => {
  assert.deepEqual(normalizeMonth(2026, 13), {y:2027, m:1});
  assert.deepEqual(normalizeMonth(2026, 0), {y:2025, m:12});
});
