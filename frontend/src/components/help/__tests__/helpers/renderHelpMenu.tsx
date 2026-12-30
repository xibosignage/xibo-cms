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

import { QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router-dom';

import { mockUser, queryKeys } from '../fixtures/help';

import HelpIconMenu from '@/components/help/HelpIconMenu';
import { BrandingProvider } from '@/context/BrandingContext';
import { UserProvider } from '@/context/UserContext';
import { testQueryClient } from '@/setupTests';
import type { BrandingConfig } from '@/types/user';

// Opens Help on the Layouts page and waits until the guides have arrived from the API.
export async function openHelpMenu(branding: BrandingConfig) {
  const user = userEvent.setup();
  render(
    <QueryClientProvider client={testQueryClient}>
      <UserProvider initialUser={mockUser}>
        <BrandingProvider branding={branding}>
          <MemoryRouter initialEntries={['/design/layout']}>
            <HelpIconMenu />
            <Routes>
              <Route path="/design/layout" element={null} />
              <Route path="/welcome" element={<h1>Welcome page</h1>} />
            </Routes>
          </MemoryRouter>
        </BrandingProvider>
      </UserProvider>
    </QueryClientProvider>,
  );

  await user.click(screen.getByRole('button', { name: 'Help & Support' }));
  const dialog = await screen.findByRole('dialog', { name: 'Help Centre' });
  await waitFor(() => {
    if (testQueryClient.getQueryState(queryKeys.layoutHelp)?.status !== 'success') {
      throw new Error('The guides have not loaded yet');
    }
  });

  return { user, dialog };
}
