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

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, renderHook, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';

import { useFolderTreeVisible } from '../useFolderTreeVisible';

import { useUserContext } from '@/context/UserContext';
import { fetchUserPreference, saveUserPreference } from '@/services/userApi';
import { deferred } from '@/testUtils/deferred';
import { mockNotifyError } from '@/testUtils/notifyMock';

// Whether a folder page shows its folder tree, saved as a user preference: one state for every
// page when "Remember Folder tree state globally?" is on, otherwise one per page.
// https://github.com/xibosignage/xibo/issues/4110

vi.mock('@/services/userApi', () => ({
  fetchUserPreference: vi.fn(),
  saveUserPreference: vi.fn(),
}));

vi.mock('@/context/UserContext', () => ({
  useUserContext: vi.fn(),
}));

const GLOBAL = 'folderTreeVisible';
const LAYOUTS = 'layout_page';
const CAMPAIGNS = 'campaign_page';
const LAYOUTS_KEY = `${LAYOUTS}_folderTreeVisible`;

// What the server has stored, by preference name. A missing name is a preference never saved.
let stored: Record<string, unknown>;

const setRememberGlobally = (on: boolean) =>
  vi.mocked(useUserContext).mockReturnValue({
    user: { settings: { rememberFolderTreeStateGlobally: on ? 1 : 0 } },
    isAuthenticated: true,
    logout: vi.fn(),
    updateUser: vi.fn(),
  } as unknown as ReturnType<typeof useUserContext>);

let queryClient: QueryClient;

const wrapper = ({ children }: { children: ReactNode }) => (
  <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
);

const loadStatus = (key: string) => queryClient.getQueryState(['userPref', key])?.status;

// Renders the hook for a page and waits until its saved state has loaded (or failed to).
const renderPage = async (pageKey: string, key = GLOBAL) => {
  const view = renderHook(() => useFolderTreeVisible(pageKey), { wrapper });
  await waitFor(() => expect(['success', 'error']).toContain(loadStatus(key)));
  return view;
};

// Runs everything already queued, promises included, without waiting a fixed time.
const nextTask = () => act(() => new Promise<void>((resolve) => setTimeout(resolve, 0)));

const fetchesOf = (option: string) =>
  vi.mocked(fetchUserPreference).mock.calls.filter(([key]) => key === option).length;

const savesOf = (option: string) =>
  vi
    .mocked(saveUserPreference)
    .mock.calls.map(([arg]) => arg)
    .filter((arg) => arg.option === option);

beforeEach(() => {
  queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  stored = {};
  vi.mocked(fetchUserPreference).mockImplementation(async (key) => stored[key] as never);
  vi.mocked(saveUserPreference).mockImplementation(async ({ option, value }) => {
    stored[option] = value;
  });
  setRememberGlobally(true);
});

afterEach(() => {
  queryClient.clear();
  vi.clearAllMocks();
});

describe('remembered for every page', () => {
  test('showing the tree saves it for every page, and other pages open with it shown', async () => {
    expect(stored).not.toHaveProperty(GLOBAL);
    const layouts = await renderPage(LAYOUTS);
    expect(layouts.result.current.isFolderTreeVisible).toBe(false);

    act(() => layouts.result.current.setFolderTreeVisible(true));

    await waitFor(() => expect(layouts.result.current.isFolderTreeVisible).toBe(true));
    await waitFor(() => expect(savesOf(GLOBAL)).toEqual([{ option: GLOBAL, value: true }]));

    const campaigns = await renderPage(CAMPAIGNS);
    expect(campaigns.result.current.isFolderTreeVisible).toBe(true);
    expect(fetchesOf(GLOBAL)).toBe(1);
  });

  test('a tree saved as shown is shown', async () => {
    stored[GLOBAL] = true;

    const { result } = await renderPage(CAMPAIGNS);

    expect(loadStatus(GLOBAL)).toBe('success');
    expect(result.current.isFolderTreeVisible).toBe(true);
  });

  test('closing the tree saves it as hidden', async () => {
    stored[GLOBAL] = true;
    const { result } = await renderPage(LAYOUTS);
    expect(result.current.isFolderTreeVisible).toBe(true);

    act(() => result.current.setFolderTreeVisible(false));

    await waitFor(() => expect(result.current.isFolderTreeVisible).toBe(false));
    await waitFor(() => expect(savesOf(GLOBAL)).toEqual([{ option: GLOBAL, value: false }]));
  });
});

describe('remembered per page', () => {
  beforeEach(() => setRememberGlobally(false));

  test('showing the tree saves it for this page only', async () => {
    expect(stored).toEqual({});
    const layouts = await renderPage(LAYOUTS, LAYOUTS_KEY);
    expect(layouts.result.current.isFolderTreeVisible).toBe(false);

    act(() => layouts.result.current.setFolderTreeVisible(true));

    await waitFor(() =>
      expect(savesOf(LAYOUTS_KEY)).toEqual([{ option: LAYOUTS_KEY, value: true }]),
    );
    expect(savesOf(GLOBAL)).toEqual([]);

    const campaigns = await renderPage(CAMPAIGNS, `${CAMPAIGNS}_folderTreeVisible`);
    expect(loadStatus(`${CAMPAIGNS}_folderTreeVisible`)).toBe('success');
    expect(campaigns.result.current.isFolderTreeVisible).toBe(false);
  });

  test('each page opens with its own saved state', async () => {
    stored[LAYOUTS_KEY] = true;
    stored[GLOBAL] = false;

    const { result } = await renderPage(LAYOUTS, LAYOUTS_KEY);

    expect(result.current.isFolderTreeVisible).toBe(true);
  });

  test('turning the preference off does not carry the shared state over', async () => {
    setRememberGlobally(true);
    stored[GLOBAL] = true;
    const view = await renderPage(LAYOUTS);
    expect(view.result.current.isFolderTreeVisible).toBe(true);
    expect(stored).not.toHaveProperty(LAYOUTS_KEY);

    setRememberGlobally(false);
    view.rerender();

    await waitFor(() => expect(loadStatus(LAYOUTS_KEY)).toBe('success'));
    await waitFor(() => expect(view.result.current.isFolderTreeVisible).toBe(false));
  });

  test('turning the preference back on uses the shared state again', async () => {
    stored[GLOBAL] = true;
    stored[LAYOUTS_KEY] = false;
    const view = await renderPage(LAYOUTS, LAYOUTS_KEY);
    expect(view.result.current.isFolderTreeVisible).toBe(false);

    setRememberGlobally(true);
    view.rerender();

    await waitFor(() => expect(loadStatus(GLOBAL)).toBe('success'));
    await waitFor(() => expect(view.result.current.isFolderTreeVisible).toBe(true));
  });
});

describe('loading and saving', () => {
  test('with nothing saved the tree is hidden', async () => {
    expect(stored).toEqual({});

    const { result } = await renderPage(LAYOUTS);

    expect(loadStatus(GLOBAL)).toBe('success');
    expect(result.current.isFolderTreeVisible).toBe(false);
  });

  test('a failed load leaves the tree hidden', async () => {
    vi.mocked(fetchUserPreference).mockRejectedValue(new Error('Load failed'));

    const { result } = await renderPage(LAYOUTS);

    expect(loadStatus(GLOBAL)).toBe('error');
    expect(result.current.isFolderTreeVisible).toBe(false);
    expect(result.current.isFolderTreeStatePending).toBe(false);
  });

  test('the state is pending until the saved state loads', async () => {
    const load = deferred<boolean>();
    vi.mocked(fetchUserPreference).mockReturnValue(load.promise as never);
    const { result } = renderHook(() => useFolderTreeVisible(LAYOUTS), { wrapper });
    await waitFor(() => expect(fetchesOf(GLOBAL)).toBe(1));
    expect(result.current.isFolderTreeStatePending).toBe(true);

    await act(async () => load.resolve(true));

    await waitFor(() => expect(result.current.isFolderTreeStatePending).toBe(false));
    expect(result.current.isFolderTreeVisible).toBe(true);
  });

  test('a click before the saved state loads is not undone by it', async () => {
    const load = deferred<boolean>();
    vi.mocked(fetchUserPreference).mockReturnValue(load.promise as never);
    const { result } = renderHook(() => useFolderTreeVisible(LAYOUTS), { wrapper });
    await waitFor(() => expect(fetchesOf(GLOBAL)).toBe(1));
    expect(result.current.isFolderTreeVisible).toBe(false);
    expect(result.current.isFolderTreeStatePending).toBe(true);

    act(() => result.current.setFolderTreeVisible(true));
    await waitFor(() => expect(result.current.isFolderTreeVisible).toBe(true));
    expect(result.current.isFolderTreeStatePending).toBe(false);
    await act(async () => load.resolve(false));

    // One task lets the late result's promises settle; a second lets React Query pass it on.
    await nextTask();
    await nextTask();
    expect(queryClient.getQueryData(['userPref', GLOBAL])).toBe(true);
    expect(result.current.isFolderTreeVisible).toBe(true);
  });

  test('a page opened before the save finishes shows the new state', async () => {
    const save = deferred<void>();
    vi.mocked(saveUserPreference).mockReturnValue(save.promise);
    const layouts = await renderPage(LAYOUTS);
    expect(layouts.result.current.isFolderTreeVisible).toBe(false);

    act(() => layouts.result.current.setFolderTreeVisible(true));
    await waitFor(() => expect(savesOf(GLOBAL)).toHaveLength(1));
    const campaigns = await renderPage(CAMPAIGNS);

    expect(campaigns.result.current.isFolderTreeVisible).toBe(true);
    await act(async () => save.resolve());
  });

  test('a failed save keeps the choice for this visit and shows an error', async () => {
    vi.mocked(saveUserPreference).mockRejectedValue(new Error('Save failed'));
    const { result } = await renderPage(LAYOUTS);
    expect(result.current.isFolderTreeVisible).toBe(false);
    expect(mockNotifyError).not.toHaveBeenCalled();

    act(() => result.current.setFolderTreeVisible(true));

    await waitFor(() => expect(savesOf(GLOBAL)).toHaveLength(1));
    await waitFor(() =>
      expect(mockNotifyError).toHaveBeenCalledWith('Failed to save the folder tree state'),
    );
    expect(mockNotifyError).toHaveBeenCalledTimes(1);
    expect(result.current.isFolderTreeVisible).toBe(true);
  });

  test('a successful save shows no message', async () => {
    const { result } = await renderPage(LAYOUTS);

    act(() => result.current.setFolderTreeVisible(true));

    await waitFor(() => expect(stored[GLOBAL]).toBe(true));
    await nextTask();
    expect(mockNotifyError).not.toHaveBeenCalled();
  });
});
