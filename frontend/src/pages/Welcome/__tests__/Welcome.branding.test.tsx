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

import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { vi, beforeEach, describe, test, expect } from 'vitest';

import Welcome from '../Welcome';

import { WHITE_LABEL_BRANDING, XIBO_BRANDING } from '@/components/help/__tests__/fixtures/help';
import { UserProvider } from '@/context/UserContext';
import { buildCurrentUser, PERSONAS } from '@/testUtils/personas';
import { getXiboLinks } from '@/testUtils/xiboLinks';
import type { BrandingConfig } from '@/types/user';

vi.mock('@/services/welcomeApi', () => ({ markWelcomeSeen: vi.fn().mockResolvedValue(undefined) }));

// A super admin sees the most links.
const renderWelcome = (branding: BrandingConfig) =>
  render(
    <UserProvider initialUser={buildCurrentUser(PERSONAS.superAdmin, { branding })}>
      <MemoryRouter>
        <Welcome />
      </MemoryRouter>
    </UserProvider>,
  );

// Video buttons have no name, so they are found as the buttons with no text.
const getVideoButtons = () => screen.getAllByRole('button').filter((b) => !b.textContent);

describe('Welcome page branding', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  test('a white-label CMS has no link to a Xibo site and no Xibo videos', () => {
    const { container } = renderWelcome(WHITE_LABEL_BRANDING);

    expect(getXiboLinks(container)).toEqual([]);
    expect(screen.queryByRole('link', { name: /Learn More/ })).not.toBeInTheDocument();
    expect(getVideoButtons()).toHaveLength(0);
  });

  test('a white-label CMS keeps its own links and uses the brand name', () => {
    renderWelcome(WHITE_LABEL_BRANDING);

    expect(
      screen.getByRole('heading', { name: 'Welcome to the Acme Signage CMS' }),
    ).toBeInTheDocument();
    expect(
      screen.getAllByRole('link', { name: 'Get Started' }).map((link) => link.getAttribute('href')),
    ).toContain('/displays/all-displays');
  });

  test('a Xibo CMS links to the documentation, training and videos', () => {
    const { container } = renderWelcome(XIBO_BRANDING);

    expect(getXiboLinks(container).length).toBeGreaterThan(0);
    expect(screen.getByRole('link', { name: 'Documentation' })).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'Learn More' })).toHaveLength(5);
    expect(getVideoButtons()).toHaveLength(5);
  });
});
