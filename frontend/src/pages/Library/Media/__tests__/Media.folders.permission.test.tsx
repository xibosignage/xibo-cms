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
// Test type: Page integration test
// Mocks: folderApi, useMediaData, Modal, userApi
// Tests: folder sidebar visibility and bulk/row-action permissions by user role
// Bugs documented: selection not cleared after a move
// =============================================================================

import { screen, fireEvent, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { vi, describe, test, expect, beforeEach } from 'vitest';

import {
  MEDIA_ITEMS_IN_DIFFERENT_FOLDERS,
  ONE_MEDIA_ITEM,
  mockArchiveFolder,
  mockDesignFolder,
  mockMediaData,
  renderAs,
  userWithFolders,
  userWithoutFolders,
} from './mediaTestUtils';

import { fetchFolderTree, selectFolder } from '@/services/folderApi';

vi.mock('@/services/userApi', () => ({
  fetchUserPreference: vi.fn().mockResolvedValue(null),
  saveUserPreference: vi.fn().mockResolvedValue(undefined),
}));
vi.mock('@/components/ui/modals/Modal');
vi.mock('@/services/folderApi', () => ({
  fetchFolderById: vi.fn().mockResolvedValue({ id: 1, text: 'Root' }),
  fetchFolderTree: vi.fn().mockResolvedValue([]),
  searchFolders: vi.fn().mockResolvedValue([]),
  fetchContextButtons: vi.fn().mockResolvedValue({ create: true }),
  selectFolder: vi.fn(),
}));
vi.mock('@/pages/Library/Media/hooks/useMediaFilterOptions', () => ({
  useMediaFilterOptions: vi.fn().mockReturnValue({ filterOptions: [], isLoading: false }),
}));
vi.mock('../hooks/useMediaData', () => ({
  useMediaData: vi.fn(),
}));

// =============================================================================
// Tests
// =============================================================================

describe('Media page – folder permissions', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockMediaData(ONE_MEDIA_ITEM);
  });

  // -------------------------------------------------------------------------
  // Folder sidebar visibility
  // -------------------------------------------------------------------------

  describe('folder sidebar', () => {
    // -------------------------------------------------------------------------
    // A user without folder permission should not see the folder panel at all.
    // -------------------------------------------------------------------------
    test('folder sidebar is not rendered for a user without folder.view permission', async () => {
      renderAs(userWithoutFolders);

      await screen.findByRole('table');

      expect(screen.queryByText('Select Folder')).not.toBeInTheDocument();
    });

    // -------------------------------------------------------------------------
    // A user with folder permission should see the folder panel toggle button.
    // -------------------------------------------------------------------------
    test('folder sidebar toggle is present for a user with folder.view permission', async () => {
      renderAs(userWithFolders);

      await screen.findByRole('table');

      // The sidebar waits for the saved folder tree state before it renders.
      expect(await screen.findByText('Select Folder')).toBeInTheDocument();
    });
  });

  // -------------------------------------------------------------------------
  // Bulk action bar — Move button
  // -------------------------------------------------------------------------

  describe('bulk action bar Move button', () => {
    // -------------------------------------------------------------------------
    // Selecting rows shows a bulk action bar. A user without folder permission
    // should not see a Move button there.
    // -------------------------------------------------------------------------
    test('Move button is absent from the bulk action bar for a user without folder.view', async () => {
      renderAs(userWithoutFolders);

      const checkboxes = await screen.findAllByRole('checkbox', { name: /Select row/i });
      fireEvent.click(checkboxes[0]!);

      await waitFor(() => {
        expect(screen.queryByRole('button', { name: /^Move$/i })).not.toBeInTheDocument();
      });
    });

    // -------------------------------------------------------------------------
    // A user with folder permission should see the Move button in the bulk bar.
    // -------------------------------------------------------------------------
    test('Move button appears in the bulk action bar for a user with folder.view', async () => {
      renderAs(userWithFolders);

      const checkboxes = await screen.findAllByRole('checkbox', { name: /Select row/i });
      fireEvent.click(checkboxes[0]!);

      expect(await screen.findByRole('button', { name: /^Move$/i })).toBeInTheDocument();
    });
  });

  // -------------------------------------------------------------------------
  // Row action menu — Move option
  // -------------------------------------------------------------------------

  describe('row action menu Move option', () => {
    // -------------------------------------------------------------------------
    // Each row has a three-dot menu of actions. A user without folder permission
    // should not see Move listed there.
    // -------------------------------------------------------------------------
    test('Move is absent from the row action menu for a user without folder.view', async () => {
      renderAs(userWithoutFolders);

      await screen.findByText('sample.jpg');

      // Open the row action dropdown (the last button in the actions cell)
      const actionButtons = screen.getAllByRole('button');
      const actionsDropdownBtn = actionButtons.find((btn) =>
        btn.closest('[data-column-id="tableActions"]'),
      );

      if (actionsDropdownBtn) {
        fireEvent.click(actionsDropdownBtn);
        await waitFor(() => {
          expect(screen.queryByRole('menuitem', { name: /^Move$/i })).not.toBeInTheDocument();
        });
      }
    });
  });

  // -------------------------------------------------------------------------
  // Moving items that come from different folders
  // -------------------------------------------------------------------------

  describe('inconsistent results when moving items from different folders', () => {
    // -------------------------------------------------------------------------
    // Both files should move successfully even if one is already in the
    // target folder — useMediaActions skips items whose folderId already
    // matches the destination instead of sending them to the API.
    // -------------------------------------------------------------------------
    test('all selected items are moved when they come from different folders', async () => {
      vi.mocked(fetchFolderTree).mockResolvedValue([mockDesignFolder]);
      // Item 1 moves successfully. Item 2 is already in Design, so it must
      // never reach selectFolder — this resolved value would surface as a
      // failure if the already-there skip regressed.
      vi.mocked(selectFolder)
        .mockResolvedValueOnce({ success: true, data: undefined })
        .mockResolvedValueOnce({ success: false, error: 'Already in destination folder' });

      mockMediaData(MEDIA_ITEMS_IN_DIFFERENT_FOLDERS);

      renderAs(userWithFolders);

      // Select both rows. Re-query the checkbox list between clicks — reusing
      // an array captured before the first click's re-render can hand the
      // second `userEvent.click` a stale element reference that never
      // registers with the table's row-selection state.
      const user = userEvent.setup();
      const firstPassCheckboxes = await screen.findAllByRole('checkbox', { name: /Select row/i });
      await user.click(firstPassCheckboxes[0]!);
      const secondPassCheckboxes = await screen.findAllByRole('checkbox', {
        name: /Select row/i,
      });
      await user.click(secondPassCheckboxes[1]!);

      // Open the Move modal and pick Design as the destination
      fireEvent.click(await screen.findByRole('button', { name: /^Move$/i }));
      const dialog = await screen.findByRole('dialog');
      fireEvent.click(await within(dialog).findByText('Design'));

      const modalMoveBtn = within(dialog).getByRole('button', { name: /^Move$/i });
      await waitFor(() => expect(modalMoveBtn).not.toBeDisabled());
      fireEvent.click(modalMoveBtn);

      // Wait for handleConfirmMove to fully finish (closeModal unmounts the
      // dialog) before inspecting the mock. Polling the call count instead
      // races against the sequential per-item awaits inside the handler —
      // it can catch count===1 between the two calls and pass regardless of
      // whether the second (already-there) item was skipped.
      await waitFor(() => {
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
      });

      // The file already in the destination should be skipped so the move
      // completes cleanly with no partial-failure message.
      await waitFor(() => {
        expect(vi.mocked(selectFolder)).toHaveBeenCalledTimes(1);
      });
      expect(vi.mocked(selectFolder)).toHaveBeenCalledWith(
        expect.objectContaining({ targetId: 1, folderId: mockDesignFolder.id }),
      );
    });
  });

  // -------------------------------------------------------------------------
  // Checkbox state after a successful move
  // -------------------------------------------------------------------------

  describe('selection state after move', () => {
    // -------------------------------------------------------------------------
    // After moving files to another folder, the tick marks on those rows
    // should disappear. The grid re-renders after the move, so the checkbox
    // is found again rather than reusing the element from before: the old
    // one is detached from the page and keeps its last state. (This was a
    // test.fails until 2026-10-20 for that reason; the move was already
    // clearing the selection, confirmed on a live CMS.)
    // -------------------------------------------------------------------------
    test('row checkboxes are cleared after a successful move', async () => {
      vi.mocked(fetchFolderTree).mockResolvedValue([mockArchiveFolder]);
      vi.mocked(selectFolder).mockResolvedValue({ success: true, data: undefined });

      renderAs(userWithFolders);

      // Tick a row to show the bulk action bar
      const checkboxes = await screen.findAllByRole('checkbox', { name: /Select row/i });
      const checkbox = checkboxes[0]!;
      fireEvent.click(checkbox);
      expect(checkbox).toBeChecked();

      // Open the Move modal and pick Archive as the destination
      fireEvent.click(await screen.findByRole('button', { name: /^Move$/i }));
      const dialog = await screen.findByRole('dialog');
      fireEvent.click(await within(dialog).findByText('Archive'));

      // Wait for the Move button to become clickable — picking a folder
      // takes a moment to register before the button enables.
      const modalMoveBtn = within(dialog).getByRole('button', { name: /^Move$/i });
      await waitFor(() => expect(modalMoveBtn).not.toBeDisabled());
      fireEvent.click(modalMoveBtn);

      // Once the move is done, no row is ticked.
      await waitFor(() => {
        expect(selectFolder).toHaveBeenCalledTimes(1);
      });
      await waitFor(() => {
        const movedRow = screen.getByRole('row', { name: /sample\.jpg/ });
        expect(within(movedRow).getByRole('checkbox', { name: /Select row/i })).not.toBeChecked();
      });
    });
  });
});
