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

import { DateTime } from 'luxon';

import type { SspActivityRow } from '@/services/sspActivityApi';

export interface SspActivityFilter {
  displayId: number | null;
  partnerId: string;
  activityFromDt: string;
  activityToDt: string;
}

export type SspSummaryGroupBy = 'day' | 'display' | 'partner';

export const SUMMARY_GROUP_OPTIONS: { value: SspSummaryGroupBy; label: string }[] = [
  { value: 'day', label: 'Day' },
  { value: 'display', label: 'Display' },
  { value: 'partner', label: 'Partner' },
];

export function getInitialFilterState(timeZone?: string): SspActivityFilter {
  const startOfToday = DateTime.now()
    .setZone(timeZone || 'local')
    .startOf('day');
  return {
    displayId: null,
    partnerId: '',
    activityFromDt: startOfToday.toUTC().toISO() ?? '',
    activityToDt: startOfToday.plus({ days: 1, minutes: -1 }).toUTC().toISO() ?? '',
  };
}

export const ACTIVE_FILTER_KEYS: (keyof SspActivityFilter)[] = [
  'displayId',
  'partnerId',
  'activityFromDt',
  'activityToDt',
];

export interface SspSummaryRow {
  key: string;
  scheduledAt: string | null;
  displayId: number | null;
  partnerId: string | null;
  requests: number;
  misses: number;
  impressions: number;
  errors: number;
}

export interface SspSummaryStats {
  totalRequests: number;
  totalMisses: number;
  totalImpressions: number;
  totalErrors: number;
}

export interface SspSummary {
  rows: SspSummaryRow[];
  stats: SspSummaryStats;
}

// Days stay on the exchange's UTC day: converting midnight UTC to a CMS timezone behind UTC
// would move every row to the day before.
function utcDayOf(scheduledAt: string): string {
  const date = new Date(scheduledAt);
  return Number.isNaN(date.getTime()) ? '' : date.toISOString().slice(0, 10);
}

function groupKeyOf(row: SspActivityRow, groupBy: SspSummaryGroupBy): string {
  if (groupBy === 'display') {
    return String(row.displayId);
  }
  if (groupBy === 'partner') {
    return row.partnerId;
  }
  return utcDayOf(row.scheduledAt);
}

export function aggregateSummary(rows: SspActivityRow[], groupBy: SspSummaryGroupBy): SspSummary {
  const groups = new Map<string, SspSummaryRow>();

  for (const row of rows) {
    const key = groupKeyOf(row, groupBy);
    const acc =
      groups.get(key) ??
      ({
        key,
        scheduledAt: groupBy === 'day' ? row.scheduledAt : null,
        displayId: groupBy === 'display' ? row.displayId : null,
        partnerId: groupBy === 'partner' ? row.partnerId : null,
        requests: 0,
        misses: 0,
        impressions: 0,
        errors: 0,
      } satisfies SspSummaryRow);

    acc.requests += row.requests ?? 0;
    acc.misses += row.misses ?? 0;
    acc.impressions += row.impressions ?? 0;
    acc.errors += row.errors ?? 0;

    groups.set(key, acc);
  }

  const aggregated = Array.from(groups.values()).sort((a, b) =>
    a.key.localeCompare(b.key, undefined, { numeric: true }),
  );

  const stats: SspSummaryStats = {
    totalRequests: 0,
    totalMisses: 0,
    totalImpressions: 0,
    totalErrors: 0,
  };
  for (const row of aggregated) {
    stats.totalRequests += row.requests;
    stats.totalMisses += row.misses;
    stats.totalImpressions += row.impressions;
    stats.totalErrors += row.errors;
  }

  return { rows: aggregated, stats };
}
