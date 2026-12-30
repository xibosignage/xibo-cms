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
import { describe, test, expect, vi } from 'vitest';

import {
  getBaseFilterKeys,
  getDisplayItemActions,
  type DisplayActionsProps,
} from '../../DisplaysConfig';
import { buildDisplay } from '../fixtures/display';

const t = ((key: string) => key) as unknown as TFunction;

const labelsFor = (clientType: string | null) =>
  getDisplayItemActions({ t } as unknown as DisplayActionsProps)(buildDisplay({ clientType })).map(
    (action) => action.label,
  );

describe('Displays page - Check Licence row action', () => {
  test.each(['android', 'lg', 'sssp', 'chromeOS'])('shows for %s', (clientType) => {
    expect(labelsFor(clientType)).toContain('Check Licence');
  });

  test.each(['windows', 'linux', null])('is hidden for %s', (clientType) => {
    expect(labelsFor(clientType)).not.toContain('Check Licence');
  });

  test('calls the handler with the display', () => {
    const onCheckLicence = vi.fn();
    const display = buildDisplay({ clientType: 'sssp' });
    const actions = getDisplayItemActions({ t, onCheckLicence } as unknown as DisplayActionsProps)(
      display,
    );

    actions.find((action) => action.label === 'Check Licence')?.onClick?.();

    expect(onCheckLicence).toHaveBeenCalledWith(display);
  });
});

describe('Displays page - Commercial Licence filter', () => {
  test('offers every licence state', () => {
    const filter = getBaseFilterKeys(t).find((item) => item.name === 'commercialLicence');

    expect(filter?.options).toEqual([
      { label: 'All', value: '' },
      { label: 'Licensed fully', value: '1' },
      { label: 'Trial', value: '2' },
      { label: 'Not licenced', value: '0' },
      { label: 'Not applicable', value: '3' },
    ]);
  });
});
