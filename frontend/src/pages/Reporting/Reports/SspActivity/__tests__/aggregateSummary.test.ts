/*
 * Xibo Digital Signage
 * Copyright (C) 2006-2026 Xibo Signage Ltd
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * This program is also available under a commercial licence from
 * Xibo Signage Ltd. See https://xibosignage.com/terms
 */

// =============================================================================
// Test type: Unit — aggregateSummary (SSP Activity)
// =============================================================================

import { afterAll, beforeAll, describe, test, expect } from 'vitest';

import { buildSspRow } from '../../__tests__/fixtures/reportRows';
import { aggregateSummary } from '../SspActivityConfig';

import { setTimezone } from '@/testUtils/timezone';

const originalTz = process.env.TZ;

describe('aggregateSummary', () => {
  // Behind UTC, so a day bucketed on the browser's clock would move to the day before.
  beforeAll(() => {
    process.env.TZ = 'America/New_York';
  });
  afterAll(() => {
    setTimezone(originalTz);
  });

  test('groups by UTC day, by display, or by partner', () => {
    const rows = [
      buildSspRow({ scheduledAt: '2027-01-01T00:00:00+00:00', displayId: 2, partnerId: 'b' }),
      buildSspRow({ scheduledAt: '2027-01-01T00:00:00+00:00', displayId: 10, partnerId: 'a' }),
      buildSspRow({ scheduledAt: '2027-01-02T00:00:00+00:00', displayId: 2, partnerId: 'a' }),
    ];

    expect(aggregateSummary(rows, 'day').rows.map((r) => r.key)).toEqual([
      '2027-01-01',
      '2027-01-02',
    ]);
    expect(aggregateSummary(rows, 'display').rows.map((r) => r.key)).toEqual(['2', '10']);
    expect(aggregateSummary(rows, 'partner').rows.map((r) => r.key)).toEqual(['a', 'b']);
  });

  test("sums the exchange's totals instead of counting rows", () => {
    const rows = [
      buildSspRow({ requests: 10, misses: 2, impressions: 7, errors: 1 }),
      buildSspRow({ partnerId: 'partnerB', requests: 4, misses: 4, impressions: 0, errors: 0 }),
    ];

    const [group] = aggregateSummary(rows, 'day').rows;

    expect(group).toEqual(
      expect.objectContaining({ requests: 14, misses: 6, impressions: 7, errors: 1 }),
    );
  });

  test('a group keeps only the field it is grouped by', () => {
    const row = buildSspRow({ displayId: 3, partnerId: 'partnerA' });

    expect(aggregateSummary([row], 'day').rows[0]).toEqual(
      expect.objectContaining({ scheduledAt: row.scheduledAt, displayId: null, partnerId: null }),
    );
    expect(aggregateSummary([row], 'display').rows[0]).toEqual(
      expect.objectContaining({ scheduledAt: null, displayId: 3, partnerId: null }),
    );
    expect(aggregateSummary([row], 'partner').rows[0]).toEqual(
      expect.objectContaining({ scheduledAt: null, displayId: null, partnerId: 'partnerA' }),
    );
  });

  test('totals add up across groups', () => {
    const rows = [
      buildSspRow({ scheduledAt: '2027-01-01T00:00:00+00:00' }),
      buildSspRow({
        scheduledAt: '2027-01-02T00:00:00+00:00',
        requests: 4,
        misses: 4,
        impressions: 0,
        errors: 0,
      }),
    ];

    expect(aggregateSummary(rows, 'day').stats).toEqual({
      totalRequests: 14,
      totalMisses: 6,
      totalImpressions: 7,
      totalErrors: 1,
    });
  });

  test('no rows give no groups and zero totals', () => {
    expect(aggregateSummary([], 'day')).toEqual({
      rows: [],
      stats: { totalRequests: 0, totalMisses: 0, totalImpressions: 0, totalErrors: 0 },
    });
  });
});
