import assert from 'node:assert/strict';
import test from 'node:test';

import { formatDate, parseDate } from '../src/utils/date.js';

test('calendar date parsing accepts ISO and SQL datetime values', () => {
    assert.equal(parseDate('2026-12-08'), '2026-12-08');
    assert.equal(parseDate('2026-12-08T00:00:00.000Z'), '2026-12-08');
    assert.equal(parseDate('2026-12-08 12:30:00'), '2026-12-08');
});

test('calendar date parsing rejects invalid dates in datetime values', () => {
    assert.equal(parseDate('2026-02-30T12:30:00'), '');
});

test('date formatting and calendar parsing agree on datetime values', () => {
    const value = '2026-12-08T12:30:00.000Z';
    assert.equal(formatDate(value), '08-12-2026');
    assert.equal(parseDate(value), '2026-12-08');
});
