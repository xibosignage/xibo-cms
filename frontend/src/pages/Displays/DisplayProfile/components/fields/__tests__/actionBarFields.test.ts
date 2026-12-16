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

import type { TFunction } from 'i18next';
import { describe, expect, test } from 'vitest';

import { getFieldMetaForType } from '../fieldMetadata';

const t = ((key: string) => key) as unknown as TFunction;

const advancedKeys = (clientType: string) =>
  Object.entries(getFieldMetaForType(clientType, t))
    .filter(([, meta]) => meta.tab === 'advanced')
    .map(([key]) => key);

describe('Action Bar display profile fields', () => {
  test.each(['linux', 'windows', 'lg', 'sssp'])(
    '%s has Action Bar Mode (Hide, Timed) and Display Duration',
    (clientType) => {
      const fields = getFieldMetaForType(clientType, t);

      expect(fields.actionBarMode?.tab).toBe('advanced');
      expect(fields.actionBarMode?.options?.map((option) => option.value)).toEqual(['0', '1']);
      expect(fields.actionBarDisplayDuration?.inputType).toBe('number');
      expect(fields.actionBarDisplayDuration?.min).toBe(0);
      expect(fields).not.toHaveProperty('actionBarIntent');
    },
  );

  test('android keeps Run Intent', () => {
    const fields = getFieldMetaForType('android', t);

    expect(fields.actionBarMode?.options?.map((option) => option.value)).toEqual(['0', '1', '2']);
    expect(fields).toHaveProperty('actionBarIntent');
  });

  test('chromeOS has no Action Bar fields', () => {
    expect(getFieldMetaForType('chromeOS', t)).not.toHaveProperty('actionBarMode');
  });

  test.each(['linux', 'windows'])(
    '%s shows the Action Bar fields after the shell command allow list',
    (clientType) => {
      const keys = advancedKeys(clientType);
      const allowList = keys.indexOf('shellCommandAllowList');

      expect(allowList).toBeGreaterThanOrEqual(0);
      expect(keys.slice(allowList + 1, allowList + 4)).toEqual([
        'actionBarMode',
        'actionBarDisplayDuration',
        'screenShotRequestInterval',
      ]);
    },
  );

  test('linux keeps the other Advanced fields in order', () => {
    expect(advancedKeys('linux')).toEqual([
      'enableShellCommands',
      'sendCurrentLayoutAsStatusUpdate',
      'expireModifiedLayouts',
      'maxConcurrentDownloads',
      'shellCommandAllowList',
      'actionBarMode',
      'actionBarDisplayDuration',
      'screenShotRequestInterval',
      'screenShotSize',
      'maxLogFileUploads',
      'embeddedServerPort',
      'embeddedServerAllowWan',
      'preventSleep',
    ]);
  });
});
