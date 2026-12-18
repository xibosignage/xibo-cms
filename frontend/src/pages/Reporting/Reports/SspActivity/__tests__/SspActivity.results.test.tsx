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
// Test type: Page integration — SSP Activity results
// =============================================================================

import { screen, waitFor, within } from '@testing-library/react';
import userEvent, { type UserEvent } from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { vi, afterAll, beforeAll, beforeEach, describe, test, expect } from 'vitest';

import {
  buildSspRow,
  SSP_CONNECTOR_ID,
  SSP_PARTNERS,
  SSP_RESPONSE,
} from '../../__tests__/fixtures/reportRows';
import { stubIntersectionObserver } from '../../__tests__/helpers/domStubs';
import {
  applyButton,
  pickOption,
  renderReportPage,
  superAdmin,
} from '../../__tests__/helpers/renderReportPage';
import { setupOptionServiceMocks } from '../../__tests__/mocks/optionServices';
import SspActivity from '../SspActivity';

import { fetchConnectors } from '@/services/connectorApi';
import { fetchSspActivity, fetchSspPartners } from '@/services/sspActivityApi';
import type { SspActivityResponse } from '@/services/sspActivityApi';
import { testQueryClient } from '@/setupTests';
import { setTimezone } from '@/testUtils/timezone';
import type { Connector } from '@/types/connector';

// =============================================================================
// Module mocks
// =============================================================================

const mockNavigate = vi.fn();
vi.mock('react-router-dom', async (importOriginal) => ({
  ...((await importOriginal()) as object),
  useNavigate: () => mockNavigate,
}));
vi.mock('@/services/displaysApi', async (o) => ({
  ...((await o()) as object),
  fetchDisplays: vi.fn(),
}));
vi.mock('@/services/displayGroupApi', async (o) => ({
  ...((await o()) as object),
  fetchDisplayGroups: vi.fn(),
}));
vi.mock('@/services/layoutsApi', async (o) => ({
  ...((await o()) as object),
  fetchLayouts: vi.fn(),
}));
vi.mock('@/services/mediaApi', async (o) => ({ ...((await o()) as object), fetchMedia: vi.fn() }));
vi.mock('@/services/campaignApi', async (o) => ({
  ...((await o()) as object),
  fetchCampaigns: vi.fn(),
}));
vi.mock('@/services/userGroupApi', async (o) => ({
  ...((await o()) as object),
  fetchUserGroups: vi.fn(),
}));
vi.mock('@/services/userApi', () => ({
  fetchUserPreference: vi.fn().mockResolvedValue(null),
  saveUserPreference: vi.fn().mockResolvedValue(undefined),
  fetchUsers: vi.fn(),
}));
vi.mock('@/services/reportApi', () => ({
  fetchReports: vi.fn().mockResolvedValue({}),
}));
vi.mock('@/components/ui/Notification', () => ({
  notify: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() },
}));
vi.mock('@/components/ui/modals/Modal');
vi.mock('@/services/connectorApi', async (o) => ({
  ...((await o()) as object),
  fetchConnectors: vi.fn(),
}));
vi.mock('@/services/sspActivityApi', async (o) => ({
  ...((await o()) as object),
  fetchSspActivity: vi.fn(),
  fetchSspPartners: vi.fn(),
}));
// Plain inputs so a test can type the ISO string the real date picker emits.
vi.mock('@/components/ui/forms/DatePickerInput', () => ({
  default: ({
    label,
    value,
    onChange,
  }: {
    label: string;
    value: string;
    onChange: (v: string) => void;
  }) => <input aria-label={label} value={value} onChange={(e) => onChange(e.target.value)} />,
}));
// Recharts measures 0×0 in jsdom, so use named stand-ins.
vi.mock('recharts', () => {
  const box = (label: string) =>
    function Stub({ children }: { children?: ReactNode }) {
      return (
        <div role="img" aria-label={label}>
          {children}
        </div>
      );
    };
  return {
    ResponsiveContainer: ({ children }: { children?: ReactNode }) => <div>{children}</div>,
    PieChart: box('pie chart'),
    Tooltip: () => null,
    Legend: () => null,
    Pie: ({ data }: { data: { name: string; value: number }[] }) => (
      <>
        {data.map((d) => (
          <span key={d.name}>{`slice ${d.name} ${d.value}`}</span>
        ))}
      </>
    ),
  };
});

// =============================================================================
// Helpers
// =============================================================================

const SSP_CONNECTOR = {
  connectorId: SSP_CONNECTOR_ID,
  className: 'Xibo\\\\Connector\\\\XiboSspConnector',
  isEnabled: 1,
  isVisible: 1,
  isSystem: false,
  title: 'Xibo SSP',
  description: '',
  thumbnail: '',
} as unknown as Connector;

const serveSsp = (activity: SspActivityResponse) => {
  vi.mocked(fetchSspPartners).mockResolvedValue(SSP_PARTNERS);
  vi.mocked(fetchSspActivity).mockResolvedValue(activity);
};

const renderPage = () =>
  renderReportPage(SspActivity, {
    route: '/reporting/ssp-activity',
    settingsKey: 'ssp_activity_report_page',
  });

const runReport = async (user: UserEvent) => {
  await screen.findByRole('button', { name: /^apply$/i });
  await user.click(applyButton());
  await screen.findByRole('button', { name: 'Detailed' });
};

const headings = () => screen.getAllByRole('columnheader').map((th) => th.textContent);

// Twelve rows, one per day, so the grouped summary has two pages.
const TWELVE_DAYS: SspActivityResponse = {
  success: true,
  data: Array.from({ length: 12 }, (_, i) =>
    buildSspRow({ scheduledAt: `2027-01-${String(i + 1).padStart(2, '0')}T00:00:00+00:00` }),
  ),
};

const originalTz = process.env.TZ;

// =============================================================================
// Tests
// =============================================================================

describe('SSP Activity - results', () => {
  beforeAll(() => {
    stubIntersectionObserver();
    process.env.TZ = 'UTC';
  });
  afterAll(() => {
    setTimezone(originalTz);
  });

  beforeEach(() => {
    testQueryClient.clear();
    vi.clearAllMocks();
    vi.mocked(fetchConnectors).mockReset().mockResolvedValue([SSP_CONNECTOR]);
    vi.mocked(fetchSspPartners).mockReset();
    vi.mocked(fetchSspActivity).mockReset();
    serveSsp(SSP_RESPONSE);
    setupOptionServiceMocks();
  });

  test("Summary is the default view, grouped by day with the exchange's totals", async () => {
    const user = userEvent.setup({ delay: null });
    renderPage();
    await runReport(user);

    expect(screen.getByRole('combobox', { name: /^filter options$/i })).toHaveTextContent('Day');
    expect(headings()).toEqual(['Date', 'Requests', 'Impressions', 'Misses', 'Errors']);
    const [row] = screen.getAllByRole('row').slice(1);
    expect(
      within(row!)
        .getAllByRole('cell')
        .map((c) => c.textContent),
    ).toEqual(['2027-01-01', '14', '7', '6', '1']);
  });

  test('Detailed lists every row with its partner name and totals', async () => {
    const user = userEvent.setup({ delay: null });
    renderPage();
    await runReport(user);

    await user.click(screen.getByRole('button', { name: 'Detailed' }));

    expect(headings()).toEqual([
      'Date',
      'Display ID',
      'Partner',
      'Requests',
      'Impressions',
      'Misses',
      'Errors',
    ]);
    const rows = screen.getAllByRole('row').slice(1);
    expect(rows).toHaveLength(2);
    expect(within(rows[0]!).getByRole('cell', { name: 'Partner A' })).toBeInTheDocument();
    expect(within(rows[1]!).getByRole('cell', { name: 'Partner B' })).toBeInTheDocument();
  });

  test('grouping by partner swaps the date column for the partner', async () => {
    const user = userEvent.setup({ delay: null });
    renderPage();
    await runReport(user);

    await pickOption(user, /^filter options$/i, 'Partner');

    await waitFor(() => expect(headings()).not.toContain('Date'));
    expect(headings()[0]).toBe('Partner');
    expect(screen.getByRole('cell', { name: 'Partner B' })).toBeInTheDocument();
  });

  // The summary table is rebuilt per grouping, so it starts again from the first page.
  test('changing the grouping returns the summary to page 1', async () => {
    const user = userEvent.setup({ delay: null });
    serveSsp(TWELVE_DAYS);
    renderPage();
    await runReport(user);
    await user.click(screen.getByRole('button', { name: /next/i }));
    await screen.findByRole('cell', { name: '2027-01-11' });

    await pickOption(user, /^filter options$/i, 'Partner');
    await pickOption(user, /^filter options$/i, 'Day');

    await screen.findByRole('cell', { name: '2027-01-01' });
    expect(screen.queryByRole('cell', { name: '2027-01-11' })).not.toBeInTheDocument();
  }, 30_000); // ~8.1 s locally under load; 15 s is too tight on a 2-vCPU runner

  test('the chart shows impressions, errors and misses as percentages', async () => {
    const user = userEvent.setup({ delay: null });
    renderPage();
    await runReport(user);

    expect(screen.getByRole('heading', { name: 'Summary Chart' })).toBeInTheDocument();
    expect(screen.getByText('slice Impressions 50')).toBeInTheDocument();
    expect(screen.getByText('slice Errors 7.14')).toBeInTheDocument();
    expect(screen.getByText('slice Misses 42.86')).toBeInTheDocument();
  });

  test('with no impressions, errors or misses every share is 0', async () => {
    const user = userEvent.setup({ delay: null });
    serveSsp({
      success: true,
      data: [buildSspRow({ requests: 3, misses: 0, impressions: 0, errors: 0 })],
    });
    renderPage();
    await runReport(user);

    expect(screen.getByText('slice Impressions 0')).toBeInTheDocument();
    expect(screen.getByText('slice Errors 0')).toBeInTheDocument();
    expect(screen.getByText('slice Misses 0')).toBeInTheDocument();
  });
});

describe('SSP Activity - results (CMS 5 hours behind UTC)', () => {
  const behindUtc = {
    ...superAdmin,
    settings: { ...superAdmin.settings, defaultTimezone: 'America/New_York' },
  } as typeof superAdmin;

  beforeAll(() => {
    stubIntersectionObserver();
    process.env.TZ = 'Pacific/Auckland';
  });
  afterAll(() => {
    setTimezone(originalTz);
  });

  beforeEach(() => {
    testQueryClient.clear();
    vi.clearAllMocks();
    vi.mocked(fetchConnectors).mockReset().mockResolvedValue([SSP_CONNECTOR]);
    vi.mocked(fetchSspPartners).mockReset();
    vi.mocked(fetchSspActivity).mockReset();
    serveSsp(SSP_RESPONSE);
    setupOptionServiceMocks();
  });

  test('a day stays on its UTC day, not the day before in the CMS timezone', async () => {
    const user = userEvent.setup({ delay: null });
    renderReportPage(SspActivity, {
      route: '/reporting/ssp-activity',
      settingsKey: 'ssp_activity_report_page',
      user: behindUtc,
    });
    await runReport(user);

    expect(screen.getByRole('cell', { name: '2027-01-01' })).toBeInTheDocument();
    expect(screen.queryByRole('cell', { name: '2026-12-31' })).not.toBeInTheDocument();
  });
});
