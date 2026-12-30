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

import { screen, within } from '@testing-library/react';
import { vi, beforeEach, describe, test, expect } from 'vitest';

import { buildBranding, buildHelpPageLinks, WHITE_LABEL_BRANDING } from './fixtures/help';
import { openHelpMenu } from './helpers/renderHelpMenu';
import { mockHelpPageLinks } from './mocks/helpApi';

import { testQueryClient } from '@/setupTests';
import { getXiboLinks } from '@/testUtils/xiboLinks';

vi.mock('@/services/helpApi');

// The API still sends the manual and guides on a white-label CMS, so the menu must hide them (#2431).
describe('Help menu on a white-label CMS', () => {
  beforeEach(() => {
    testQueryClient.clear();
    vi.clearAllMocks();
    mockHelpPageLinks(buildHelpPageLinks());
  });

  test('the guides and the user manual are hidden', { tags: ['smoke'] }, async () => {
    const { dialog } = await openHelpMenu(WHITE_LABEL_BRANDING);

    expect(within(dialog).queryByText('Guides')).not.toBeInTheDocument();
    expect(within(dialog).queryByRole('link', { name: /Layout/ })).not.toBeInTheDocument();
    expect(within(dialog).queryByRole('link', { name: /User Manual/ })).not.toBeInTheDocument();
  });

  test('nothing in the menu links to a Xibo site', { tags: ['smoke'] }, async () => {
    const { dialog } = await openHelpMenu(WHITE_LABEL_BRANDING);

    expect(getXiboLinks(dialog)).toEqual([]);
  });

  test('the introduction uses the brand name and opens the Welcome page', async () => {
    const { user, dialog } = await openHelpMenu(WHITE_LABEL_BRANDING);

    await user.click(within(dialog).getByRole('link', { name: /Introduction to Acme Signage/ }));

    await screen.findByRole('heading', { name: 'Welcome page' });
  });

  test('Feedback and Training are hidden', async () => {
    const { dialog } = await openHelpMenu(WHITE_LABEL_BRANDING);

    expect(within(dialog).queryByRole('button', { name: /Feedback/ })).not.toBeInTheDocument();
    expect(within(dialog).queryByRole('link', { name: /Training/ })).not.toBeInTheDocument();
  });

  test('a brand called "xibo" in lower case counts as white-label', async () => {
    const { dialog } = await openHelpMenu(buildBranding({ appName: 'xibo' }));

    expect(getXiboLinks(dialog)).toEqual([]);
  });
});
