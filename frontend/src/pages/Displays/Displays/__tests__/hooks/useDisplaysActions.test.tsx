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

import '@/testUtils/notifyMock';

import { renderHook, act } from '@testing-library/react';
import type { TFunction } from 'i18next';
import { MemoryRouter } from 'react-router-dom';
import { describe, it, expect, vi, beforeEach } from 'vitest';

import { useDisplaysActions } from '../../hooks/useDisplaysActions';
import { buildDisplay } from '../fixtures/display';

import { toggleDisplayAuthorised, toggleDisplaysAuthorised } from '@/services/displaysApi';
import {
  mockNotifyError,
  mockNotifyInfo,
  mockNotifySuccess,
  mockNotifyWarning,
} from '@/testUtils/notifyMock';
import { trackSequentialCalls } from '@/testUtils/sequentialMock';

vi.mock('@/services/displaysApi', () => ({
  checkLicence: vi.fn(),
  collectNow: vi.fn(),
  deleteDisplay: vi.fn(),
  moveCms: vi.fn(),
  moveCmsCancel: vi.fn(),
  purgeAll: vi.fn(),
  requestScreenShot: vi.fn(),
  sendCommand: vi.fn(),
  setBandwidthLimitMultiple: vi.fn(),
  setDefaultLayout: vi.fn(),
  toggleDisplayAuthorised: vi.fn(),
  toggleDisplaysAuthorised: vi.fn(),
  triggerWebhook: vi.fn(),
  wakeOnLan: vi.fn(),
}));

const mockSelectFolder = vi.fn();
vi.mock('@/services/folderApi', () => ({
  selectFolder: (...args: unknown[]) => mockSelectFolder(...args),
}));

describe('useDisplaysActions - handleConfirmMove', () => {
  const mockT = ((str: string) => str) as unknown as TFunction;
  const mockHandleRefresh = vi.fn();
  const mockCloseModal = vi.fn();
  const mockSetRowSelection = vi.fn();
  const mockRevealThumbnailColumns = vi.fn();

  const renderActions = () =>
    renderHook(
      () =>
        useDisplaysActions({
          t: mockT,
          handleRefresh: mockHandleRefresh,
          closeModal: mockCloseModal,
          setRowSelection: mockSetRowSelection,
          showThumbnailColumn: false,
          revealThumbnailColumns: mockRevealThumbnailColumns,
        }),
      { wrapper: ({ children }) => <MemoryRouter>{children}</MemoryRouter> },
    );

  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('moves all items, shows success notification, and resets row selection', async () => {
    mockSelectFolder.mockResolvedValue({ success: true });
    const { result } = renderActions();

    const itemsToMove = [
      buildDisplay({ displayId: 1, displayGroupId: 1 }),
      buildDisplay({ displayId: 2, displayGroupId: 2 }),
    ];

    await act(async () => {
      await result.current.handleConfirmMove(itemsToMove, 10);
    });

    expect(mockSelectFolder).toHaveBeenCalledTimes(2);
    expect(mockSelectFolder).toHaveBeenCalledWith({
      folderId: 10,
      targetId: 1,
      targetType: 'displaygroup',
    });
    expect(mockNotifyInfo).toHaveBeenCalled();
    expect(mockSetRowSelection).toHaveBeenCalledWith({});
  });

  it('shows error notification when all moves fail', async () => {
    mockSelectFolder.mockResolvedValue({ success: false });
    const { result } = renderActions();

    await act(async () => {
      await result.current.handleConfirmMove(
        [buildDisplay({ displayId: 1, displayGroupId: 1 })],
        10,
      );
    });

    expect(mockNotifyError).toHaveBeenCalledWith('Failed to move items.');
  });

  it('shows warning notification when some moves fail', async () => {
    mockSelectFolder
      .mockResolvedValueOnce({ success: true })
      .mockResolvedValueOnce({ success: false });
    const { result } = renderActions();

    await act(async () => {
      await result.current.handleConfirmMove(
        [
          buildDisplay({ displayId: 1, displayGroupId: 1 }),
          buildDisplay({ displayId: 2, displayGroupId: 2 }),
        ],
        10,
      );
    });

    expect(mockNotifyWarning).toHaveBeenCalled();
  });

  it('does nothing when itemsToMove is empty', async () => {
    const { result } = renderActions();

    await act(async () => {
      await result.current.handleConfirmMove([], 10);
    });

    expect(mockSelectFolder).not.toHaveBeenCalled();
  });

  // Regression test — see trackSequentialCalls in testUtils/sequentialMock.ts
  // for why sequencing (not just call count) is what's being proven here.
  it('sends move requests sequentially, not concurrently', async () => {
    const tracker = trackSequentialCalls(mockSelectFolder);

    const { result } = renderActions();
    const itemsToMove = [
      buildDisplay({ displayId: 1, displayGroupId: 1 }),
      buildDisplay({ displayId: 2, displayGroupId: 2 }),
      buildDisplay({ displayId: 3, displayGroupId: 3 }),
    ];

    await act(async () => {
      await result.current.handleConfirmMove(itemsToMove, 10);
    });

    expect(mockSelectFolder).toHaveBeenCalledTimes(3);
    expect(tracker.maxInFlight).toBe(1);
    expect(tracker.callOrder).toEqual([1, 2, 3]);
  });
});

// Bulk authorise sends the whole selection in one request, so the CMS counts it against the free licences (#2235).
describe('useDisplaysActions - confirmBulkAuthorise', () => {
  const mockT = ((str: string) => str) as unknown as TFunction;
  const mockHandleRefresh = vi.fn();
  const mockCloseModal = vi.fn();
  const mockSetRowSelection = vi.fn();

  const renderActions = () =>
    renderHook(
      () =>
        useDisplaysActions({
          t: mockT,
          handleRefresh: mockHandleRefresh,
          closeModal: mockCloseModal,
          setRowSelection: mockSetRowSelection,
          showThumbnailColumn: false,
          revealThumbnailColumns: vi.fn(),
        }),
      { wrapper: ({ children }) => <MemoryRouter>{children}</MemoryRouter> },
    );

  const items = [buildDisplay({ displayId: 1 }), buildDisplay({ displayId: 2 })];

  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('toggles every selected display in one request', async () => {
    vi.mocked(toggleDisplaysAuthorised).mockResolvedValue(undefined);
    const { result } = renderActions();

    await act(async () => {
      await result.current.confirmBulkAuthorise(items);
    });

    expect(toggleDisplaysAuthorised).toHaveBeenCalledTimes(1);
    expect(toggleDisplaysAuthorised).toHaveBeenCalledWith([1, 2]);
    expect(toggleDisplayAuthorised).not.toHaveBeenCalled();
    expect(mockNotifySuccess).toHaveBeenCalled();
    expect(mockSetRowSelection).toHaveBeenCalledWith({});
    expect(mockCloseModal).toHaveBeenCalled();
  });

  it.each([
    'Only 1 more Displays can be authorised (9 of 10 licences in use). 2 were selected.',
    'Every display licence is in use (10 of 10). No more Displays can be authorised.',
  ])(
    'shows the CMS message when the selection does not fit the free licences: %s',
    async (message) => {
      vi.mocked(toggleDisplaysAuthorised).mockRejectedValue({
        isAxiosError: true,
        response: { status: 422, data: { message } },
      });
      const { result } = renderActions();

      await act(async () => {
        await result.current.confirmBulkAuthorise(items);
      });

      expect(result.current.actionError).toBe(message);
      expect(mockNotifySuccess).not.toHaveBeenCalled();
      expect(mockCloseModal).not.toHaveBeenCalled();
    },
  );
});

describe('useDisplaysActions - confirmAuthorise', () => {
  const mockT = ((str: string) => str) as unknown as TFunction;
  const mockHandleRefresh = vi.fn();
  const mockCloseModal = vi.fn();
  const display = buildDisplay({ displayId: 7, licensed: 0 });
  const message = 'Displays are disabled on this subscription.';

  const renderActions = () =>
    renderHook(
      () =>
        useDisplaysActions({
          t: mockT,
          handleRefresh: mockHandleRefresh,
          closeModal: mockCloseModal,
          setRowSelection: vi.fn(),
          showThumbnailColumn: false,
          revealThumbnailColumns: vi.fn(),
        }),
      { wrapper: ({ children }) => <MemoryRouter>{children}</MemoryRouter> },
    );

  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('shows the CMS refusal in the modal and keeps it open', async () => {
    vi.mocked(toggleDisplayAuthorised).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { message } },
    });
    const { result } = renderActions();

    await act(async () => {
      await result.current.confirmAuthorise(display);
    });

    expect(toggleDisplayAuthorised).toHaveBeenCalledWith(7);
    expect(result.current.actionError).toBe(message);
    expect(mockCloseModal).not.toHaveBeenCalled();
    expect(mockHandleRefresh).not.toHaveBeenCalled();
  });

  it('on auto-submit the refusal is a toast', async () => {
    vi.mocked(toggleDisplayAuthorised).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { message } },
    });
    const { result } = renderActions();

    await act(async () => {
      await result.current.confirmAuthorise(display, { notifyOnError: true });
    });

    expect(mockNotifyError).toHaveBeenCalledWith(message);
    expect(result.current.actionError).toBeNull();
  });

  it('falls back to a generic message without a server message', async () => {
    vi.mocked(toggleDisplayAuthorised).mockRejectedValue(new Error('network'));
    const { result } = renderActions();

    await act(async () => {
      await result.current.confirmAuthorise(display);
    });

    expect(result.current.actionError).toBe('Failed to toggle authorisation.');
  });
});
