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
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, test, vi } from 'vitest';

import Layouts from '../Layouts';
import { useLayoutFilterOptions } from '../hooks/useLayoutFilterOptions';

import { EMPTY_LAYOUT_TABLE, mockLayoutData, mockUser } from './layoutTestUtils';

import { UserProvider } from '@/context/UserContext';
import { fetchUserPreference, saveUserPreference } from '@/services/userApi';
import { testQueryClient } from '@/setupTests';

// The page keeps its folder tree shown or hidden through the user preference for this page.
// https://github.com/xibosignage/xibo/issues/4110

vi.mock('@/services/folderApi', () => ({
  fetchFolderById: vi.fn().mockResolvedValue({ id: 1, text: 'Root' }),
  fetchFolderTree: vi.fn().mockResolvedValue([]),
  searchFolders: vi.fn().mockResolvedValue([]),
  fetchContextButtons: vi.fn().mockResolvedValue({ create: true }),
  selectFolder: vi.fn().mockResolvedValue({ success: true }),
}));
vi.mock('@/services/userApi', () => ({
  fetchUserPreference: vi.fn(),
  saveUserPreference: vi.fn().mockResolvedValue(undefined),
}));
vi.mock('../hooks/useLayoutData', () => ({ useLayoutData: vi.fn() }));
vi.mock('../hooks/useLayoutFilterOptions', () => ({ useLayoutFilterOptions: vi.fn() }));
vi.mock('@/hooks/useOwner', () => ({
  useOwner: vi.fn().mockReturnValue({ owner: null, loading: false }),
}));
vi.mock('@/components/ui/FolderActionModals', () => ({ default: () => null }));
vi.mock('@/components/ui/modals/Modal');
vi.mock('@/components/ui/FolderSidebar', () => ({
  default: ({ isOpen, onClose }: { isOpen: boolean; onClose: () => void }) => (
    <div data-testid="folder-sidebar" data-open={String(isOpen)}>
      <button type="button" onClick={onClose}>
        Close folder tree
      </button>
    </div>
  ),
}));
vi.mock('@/components/ui/FolderBreadCrumb', () => ({
  default: ({ onToggleSidebar }: { onToggleSidebar: () => void }) => (
    <button type="button" onClick={onToggleSidebar}>
      Toggle folder tree
    </button>
  ),
}));

const PAGE_KEY = 'layout_page_folderTreeVisible';

// What the server has stored, by preference name.
let stored: Record<string, unknown>;

const perPageUser = {
  ...mockUser,
  settings: { ...mockUser.settings, rememberFolderTreeStateGlobally: 0 },
};

const renderLayouts = () =>
  render(
    <QueryClientProvider client={testQueryClient}>
      <UserProvider initialUser={perPageUser}>
        <MemoryRouter>
          <Layouts />
        </MemoryRouter>
      </UserProvider>
    </QueryClientProvider>,
  );

const sidebar = () => screen.findByTestId('folder-sidebar');

// The folder tree saves for this page; the table saves its own preferences too.
const treeSaves = () =>
  vi
    .mocked(saveUserPreference)
    .mock.calls.map(([arg]) => arg)
    .filter((arg) => arg.option === PAGE_KEY);

// Clicks a button, then waits for the tree's new state and every save made so far.
const clickAndExpect = async (button: string, open: boolean, saved: boolean[]) => {
  fireEvent.click(screen.getByRole('button', { name: button }));
  await waitFor(() =>
    expect(screen.getByTestId('folder-sidebar')).toHaveAttribute('data-open', String(open)),
  );
  await waitFor(() =>
    expect(treeSaves()).toEqual(saved.map((value) => ({ option: PAGE_KEY, value }))),
  );
};

beforeEach(() => {
  testQueryClient.clear();
  vi.clearAllMocks();
  stored = {};
  vi.mocked(fetchUserPreference).mockImplementation(async (key) => (stored[key] ?? null) as never);
  vi.mocked(useLayoutFilterOptions).mockReturnValue({ filterOptions: [], isLoading: false });
  mockLayoutData(EMPTY_LAYOUT_TABLE);
});

describe('folder tree', () => {
  test('opens shown when it was saved as shown for this page', async () => {
    stored[PAGE_KEY] = true;

    renderLayouts();

    expect(await sidebar()).toHaveAttribute('data-open', 'true');
    expect(fetchUserPreference).toHaveBeenCalledWith(PAGE_KEY);
  });

  test('the toggle and close save the state for this page', async () => {
    renderLayouts();
    expect(await sidebar()).toHaveAttribute('data-open', 'false');
    expect(treeSaves()).toEqual([]);

    // Open, close, open again with the toggle, then close with the sidebar's own button.
    await clickAndExpect('Toggle folder tree', true, [true]);
    await clickAndExpect('Toggle folder tree', false, [true, false]);
    await clickAndExpect('Toggle folder tree', true, [true, false, true]);
    await clickAndExpect('Close folder tree', false, [true, false, true, false]);
  });
});
