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
import userEvent from '@testing-library/user-event';
import { describe, expect, test } from 'vitest';

import DataTableRowActions from '../DataTableRowActions';

describe('DataTableRowActions', () => {
  test('focuses "More actions" before running an action, so a modal it opens can return focus there', async () => {
    const user = userEvent.setup();
    let focusedWhenRun: Element | null = null;

    render(
      <DataTableRowActions
        row={{ id: 1 }}
        actions={[
          {
            label: 'Move',
            onClick: () => {
              focusedWhenRun = document.activeElement;
            },
          },
        ]}
      />,
    );
    const trigger = screen.getByRole('button', { name: 'More actions' });

    await user.click(trigger);
    await user.click(screen.getByRole('button', { name: 'Move' }));

    expect(focusedWhenRun).toBe(trigger);
    expect(trigger).toHaveFocus();
  });
});
