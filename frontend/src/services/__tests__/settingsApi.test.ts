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

import { afterEach, beforeEach, describe, expect, test } from 'vitest';

import { fetchSettings, updateSettings } from '@/services/settingsApi';
import {
  installHttpStub,
  lastRequest,
  respondWith,
  restoreHttpStub,
} from '@/testUtils/httpAdapter';

beforeEach(installHttpStub);
afterEach(restoreHttpStub);

describe('fetchSettings', () => {
  test('reads the settings of the CMS', async () => {
    const settings = { settings: { CANONICAL_URL: { value: '', userSee: 1, userChange: 1 } } };
    respondWith({ data: settings });

    expect(await fetchSettings()).toEqual(settings);

    const { method, path } = lastRequest();
    expect(method).toBe('GET');
    expect(path).toBe('/json/admin');
  });
});

describe('updateSettings', () => {
  test('puts the settings as a form, with an address whole', async () => {
    await updateSettings({ CANONICAL_URL: 'https://cms.example.com:8443/cms', PHONE_HOME: '1' });

    const { method, path, body } = lastRequest();
    expect(method).toBe('PUT');
    expect(path).toBe('/json/admin');
    expect(Object.fromEntries(body)).toEqual({
      CANONICAL_URL: 'https://cms.example.com:8443/cms',
      PHONE_HOME: '1',
    });
  });

  // An empty value clears a setting, so it can't be dropped from the form.
  test('sends an empty setting', async () => {
    await updateSettings({ CANONICAL_URL: '' });

    expect(lastRequest().body.get('CANONICAL_URL')).toBe('');
  });
});
