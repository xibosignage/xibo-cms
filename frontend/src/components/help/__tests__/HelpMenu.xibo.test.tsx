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

import { within } from '@testing-library/react';
import { vi, beforeEach, describe, test, expect } from 'vitest';

import { buildHelpPageLinks, XIBO_BRANDING } from './fixtures/help';
import { openHelpMenu } from './helpers/renderHelpMenu';
import { mockHelpPageLinks } from './mocks/helpApi';

import { getHelpPageLinks } from '@/services/helpApi';
import { testQueryClient } from '@/setupTests';

vi.mock('@/services/helpApi');

describe('Help menu on a Xibo CMS', () => {
  beforeEach(() => {
    testQueryClient.clear();
    vi.clearAllMocks();
  });

  test('each guide and the user manual open the address the API sent, in a new tab', async () => {
    const response = buildHelpPageLinks();
    mockHelpPageLinks(response);
    const { dialog } = await openHelpMenu(XIBO_BRANDING);

    const expected = [
      [/^Layouts/, response.links[0]!.url],
      [/^Layout Editor/, response.links[1]!.url],
      [/^User Manual/, response.landingPage],
    ] as const;
    for (const [name, url] of expected) {
      const link = await within(dialog).findByRole('link', { name });
      expect(link).toHaveAttribute('href', url);
      expect(link).toHaveAttribute('target', '_blank');
    }
    expect(within(dialog).getByText('Guides')).toBeInTheDocument();
    expect(getHelpPageLinks).toHaveBeenCalledWith('layout.view', expect.any(AbortSignal));
  });

  test('a page with no guides still offers the user manual', async () => {
    mockHelpPageLinks(buildHelpPageLinks({ links: [] }));
    const { dialog } = await openHelpMenu(XIBO_BRANDING);

    await within(dialog).findByRole('link', { name: /User Manual/ });
  });

  test('with no guides and no manual address, the Guides section is left out', async () => {
    mockHelpPageLinks(buildHelpPageLinks({ links: [], landingPage: '' }));
    const { dialog } = await openHelpMenu(XIBO_BRANDING);

    expect(within(dialog).queryByText('Guides')).not.toBeInTheDocument();
    expect(within(dialog).getByRole('link', { name: /Introduction to Xibo/ })).toBeInTheDocument();
  });
});
