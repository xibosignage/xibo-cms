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

import { screen, waitFor } from '@testing-library/react';
import userEvent, { type UserEvent } from '@testing-library/user-event';
import { vi, beforeEach, describe, test, expect } from 'vitest';

import { buildSettings } from './fixtures/settings';
import { renderSettingsPage } from './helpers/renderSettingsPage';
import { mockFetchSettings, mockUpdateSettings } from './mocks/settingsApi';

import { updateSettings } from '@/services/settingsApi';
import { testQueryClient } from '@/setupTests';
import type { SettingsData } from '@/types/settings';

// =============================================================================
// Module mocks
// =============================================================================

vi.mock('@/services/settingsApi');

vi.mock('@/hooks/useFilteredTabs', () => ({
  useFilteredTabs: vi.fn(() => [{ name: 'Settings', path: '/administration/settings' }]),
}));

vi.mock('@/lib/i18n', () => ({
  reloadAppLanguage: vi.fn().mockResolvedValue(undefined),
}));

vi.mock('@/components/ui/Notification', () => ({
  notify: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('@/services/layoutsApi', () => ({
  fetchLayouts: vi.fn().mockResolvedValue({ rows: [], totalCount: 0 }),
}));

vi.mock('@/services/userApi', () => ({
  fetchCurrentUser: vi.fn().mockResolvedValue({ userId: 1, userName: 'TestUser', userTypeId: 1 }),
  fetchUserPreference: vi.fn().mockResolvedValue(null),
  saveUserPreference: vi.fn().mockResolvedValue(undefined),
}));

vi.mock('@/components/ui/forms/SelectFolder', () => ({
  default: () => null,
}));

// =============================================================================
// Helpers
// =============================================================================

type SettingMeta = SettingsData['settings'][string];

const SAVED = 'https://cms.example.com';

/** The Displays tab, with the address as the CMS has it and one other setting to change. */
const openDisplaysTab = async (address: Partial<SettingMeta> = {}): Promise<UserEvent> => {
  mockFetchSettings(
    buildSettings({
      settings: {
        CANONICAL_URL: { value: SAVED, userSee: 1, userChange: 1, ...address },
        DISPLAY_AUTO_AUTH: { value: '0', userSee: 1, userChange: 1 },
      },
    }),
  );
  const user = userEvent.setup();
  renderSettingsPage();
  await user.click(await screen.findByRole('button', { name: 'Displays' }));
  await screen.findByRole('heading', { name: 'Displays' });
  return user;
};

const addressField = () => screen.getByRole('textbox', { name: 'CMS Address for Displays' });
const save = (user: UserEvent) => user.click(screen.getByRole('button', { name: 'Save' }));

// =============================================================================
// Tests
// =============================================================================

describe('Settings page - CMS Address for Displays', () => {
  beforeEach(() => {
    testQueryClient.clear();
    vi.clearAllMocks();
    mockUpdateSettings();
  });

  test('shows the saved address', async () => {
    await openDisplaysTab();

    expect(addressField()).toHaveValue(SAVED);
    expect(addressField()).toBeEnabled();
  });

  test('is empty when no address has been set', async () => {
    await openDisplaysTab({ value: '' });

    expect(addressField()).toHaveValue('');
  });

  test('Save sends the new address', async () => {
    const user = await openDisplaysTab();

    await user.clear(addressField());
    await user.type(addressField(), 'http://192.168.1.10:8080');
    await save(user);

    await waitFor(() => expect(updateSettings).toHaveBeenCalledTimes(1));
    expect(updateSettings).toHaveBeenCalledWith(
      expect.objectContaining({ CANONICAL_URL: 'http://192.168.1.10:8080' }),
    );
  });

  // Empty means "use the address each request comes in on", so it has to be sent, not left out.
  test('Save sends an empty address after it is cleared', async () => {
    const user = await openDisplaysTab();

    await user.clear(addressField());
    await save(user);

    await waitFor(() => expect(updateSettings).toHaveBeenCalledTimes(1));
    expect(updateSettings).toHaveBeenCalledWith(expect.objectContaining({ CANONICAL_URL: '' }));
  });

  // The page sends every setting, and an address left out would be cleared.
  test('Save keeps the address when another setting changes', async () => {
    const user = await openDisplaysTab();

    await user.click(screen.getByRole('switch', { name: /automatically authorise new displays/i }));
    await save(user);

    await waitFor(() => expect(updateSettings).toHaveBeenCalledTimes(1));
    expect(updateSettings).toHaveBeenCalledWith(
      expect.objectContaining({ CANONICAL_URL: SAVED, DISPLAY_AUTO_AUTH: '1' }),
    );
  });

  test('a refused address shows why and stays in the field to correct', async () => {
    const user = await openDisplaysTab();
    const message = 'Please enter a full address starting with http:// or https://';
    vi.mocked(updateSettings).mockRejectedValueOnce(
      Object.assign(new Error('Request failed with status code 422'), {
        isAxiosError: true,
        response: { status: 422, data: { message, property: 'CANONICAL_URL' } },
      }),
    );

    await user.clear(addressField());
    await user.type(addressField(), 'cms.example.com');
    await save(user);

    expect(await screen.findByRole('alert')).toHaveTextContent(message);
    expect(addressField()).toHaveValue('cms.example.com');

    // Corrected and saved again, the error goes.
    await user.clear(addressField());
    await user.type(addressField(), 'https://new.example.com');
    await user.click(await screen.findByRole('button', { name: 'Save' }));

    await waitFor(() =>
      expect(updateSettings).toHaveBeenLastCalledWith(
        expect.objectContaining({ CANONICAL_URL: 'https://new.example.com' }),
      ),
    );
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument());
  });

  test('Cancel puts the saved address back', async () => {
    const user = await openDisplaysTab();

    await user.clear(addressField());
    await user.type(addressField(), 'https://wrong.example.com');
    await user.click(screen.getByRole('button', { name: 'Cancel' }));

    await waitFor(() => expect(addressField()).toHaveValue(SAVED));
    expect(updateSettings).not.toHaveBeenCalled();
  });

  test('is read-only when the CMS says it cannot be changed', async () => {
    await openDisplaysTab({ userChange: 0 });

    expect(addressField()).toHaveValue(SAVED);
    expect(addressField()).toBeDisabled();
  });

  test('is not shown when the CMS hides it, and other settings still save', async () => {
    const user = await openDisplaysTab({ userSee: 0, userChange: 0 });

    const autoAuthorise = screen.getByRole('switch', {
      name: /automatically authorise new displays/i,
    });
    expect(
      screen.queryByRole('textbox', { name: 'CMS Address for Displays' }),
    ).not.toBeInTheDocument();

    await user.click(autoAuthorise);
    await save(user);

    await waitFor(() =>
      expect(updateSettings).toHaveBeenCalledWith(
        expect.objectContaining({ DISPLAY_AUTO_AUTH: '1' }),
      ),
    );
  });
});
