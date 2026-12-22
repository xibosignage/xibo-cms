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

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, test } from 'vitest';

import Modal from '../Modal';

// The app renders into #root and modals portal to the body beside it, as in main.tsx.
let root: HTMLDivElement;

beforeEach(() => {
  root = document.createElement('div');
  root.id = 'root';
  document.body.appendChild(root);
});

afterEach(() => {
  root.remove();
});

function Page() {
  const [first, setFirst] = useState(false);
  const [second, setSecond] = useState(false);

  return (
    <>
      <button type="button" onClick={() => setFirst(true)}>
        Open
      </button>
      <button
        type="button"
        onClick={() => {
          setFirst(true);
          setSecond(true);
        }}
      >
        Open both
      </button>
      <Modal
        isOpen={first}
        onClose={() => setFirst(false)}
        title="First"
        actions={[{ label: 'Close', onClick: () => setFirst(false) }]}
      >
        <button type="button" onClick={() => setSecond(true)}>
          Open second
        </button>
        <button
          type="button"
          onClick={() => {
            setFirst(false);
            setSecond(true);
          }}
        >
          Swap to second
        </button>
      </Modal>
      <Modal
        isOpen={second}
        onClose={() => setSecond(false)}
        title="Second"
        actions={[
          { label: 'Done', onClick: () => setSecond(false) },
          // Closes the modal underneath, as a form under "Session expired" can.
          { label: 'Close first', onClick: () => setFirst(false) },
        ]}
      >
        <p>Second body</p>
      </Modal>
    </>
  );
}

const renderPage = () =>
  render(
    <QueryClientProvider client={new QueryClient()}>
      <Page />
    </QueryClientProvider>,
    { container: root },
  );

describe('Modal', () => {
  test('is a named modal dialog, and the page behind is inert only while it is open', async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(screen.getByRole('button', { name: 'Open' }));

    expect(screen.getByRole('dialog', { name: 'First' })).toHaveAttribute('aria-modal', 'true');
    expect(root).toHaveAttribute('inert');

    await user.click(screen.getByRole('button', { name: 'Close' }));

    expect(root).not.toHaveAttribute('inert');
  });

  test('moves focus into the dialog, and back to where it was on close', async () => {
    const user = userEvent.setup();
    renderPage();
    const trigger = screen.getByRole('button', { name: 'Open' });

    await user.click(trigger);
    expect(screen.getByRole('button', { name: 'Open second' })).toHaveFocus();

    await user.click(screen.getByRole('button', { name: 'Close' }));
    expect(trigger).toHaveFocus();
  });

  test('a modal opened from another makes the first inert until it closes', async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(screen.getByRole('button', { name: 'Open' }));
    const openSecond = screen.getByRole('button', { name: 'Open second' });
    await user.click(openSecond);

    const firstContainer = document.querySelector('[data-modal]');
    expect(firstContainer).toHaveAttribute('inert');
    expect(screen.getByRole('button', { name: 'Done' })).toHaveFocus();

    await user.click(screen.getByRole('button', { name: 'Done' }));

    expect(firstContainer).not.toHaveAttribute('inert');
    expect(root).toHaveAttribute('inert');
    expect(openSecond).toHaveFocus();
  });

  test('leaves a field with autoFocus focused, and still returns focus on close', async () => {
    const user = userEvent.setup();

    // Mounted only while open, as MoveModal is.
    function AutoFocusPage() {
      const [open, setOpen] = useState(false);

      return (
        <>
          <button type="button" onClick={() => setOpen(true)}>
            Move
          </button>
          {open && (
            <Modal
              onClose={() => setOpen(false)}
              title="Form"
              actions={[{ label: 'Cancel', onClick: () => setOpen(false) }]}
            >
              <button type="button">Before</button>
              <input aria-label="Name" autoFocus />
            </Modal>
          )}
        </>
      );
    }

    render(
      <QueryClientProvider client={new QueryClient()}>
        <AutoFocusPage />
      </QueryClientProvider>,
      { container: root },
    );
    const trigger = screen.getByRole('button', { name: 'Move' });

    await user.click(trigger);
    expect(screen.getByRole('textbox', { name: 'Name' })).toHaveFocus();

    await user.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(trigger).toHaveFocus();
  });

  test('a modal that replaces another in one click returns focus to the first opener', async () => {
    const user = userEvent.setup();
    renderPage();
    const trigger = screen.getByRole('button', { name: 'Open' });

    await user.click(trigger);
    await user.click(screen.getByRole('button', { name: 'Swap to second' }));
    expect(screen.queryByRole('dialog', { name: 'First' })).not.toBeInTheDocument();
    expect(root).toHaveAttribute('inert');

    await user.click(screen.getByRole('button', { name: 'Done' }));
    expect(root).not.toHaveAttribute('inert');
    expect(trigger).toHaveFocus();
  });

  test('Escape closing two stacked modals returns focus to what opened the first', async () => {
    const user = userEvent.setup();
    renderPage();

    const trigger = screen.getByRole('button', { name: 'Open' });
    await user.click(trigger);
    await user.click(screen.getByRole('button', { name: 'Open second' }));
    await user.keyboard('{Escape}');

    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(root).not.toHaveAttribute('inert');
    expect(trigger).toHaveFocus();
  });

  test('closing the modal underneath leaves the page inert and focus in the one on top', async () => {
    const user = userEvent.setup();
    renderPage();

    const trigger = screen.getByRole('button', { name: 'Open' });
    await user.click(trigger);
    await user.click(screen.getByRole('button', { name: 'Open second' }));
    const closeFirst = screen.getByRole('button', { name: 'Close first' });
    await user.click(closeFirst);

    expect(screen.queryByRole('dialog', { name: 'First' })).not.toBeInTheDocument();
    expect(root).toHaveAttribute('inert');
    expect(document.querySelector('[data-modal]')).not.toHaveAttribute('inert');
    expect(closeFirst).toHaveFocus();

    // The button that opened it went with the first modal, so focus goes where the first would have returned it.
    await user.click(screen.getByRole('button', { name: 'Done' }));
    expect(root).not.toHaveAttribute('inert');
    expect(trigger).toHaveFocus();
  });

  test('of two modals opened together, only the later one is active', async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(screen.getByRole('button', { name: 'Open both' }));

    const [first, second] = document.querySelectorAll('[data-modal]');
    expect(first).toHaveAttribute('inert');
    expect(second).not.toHaveAttribute('inert');
    expect(screen.getByRole('button', { name: 'Done' })).toHaveFocus();
  });

  test('skips a control that refuses focus, such as an input hidden with CSS', () => {
    render(
      <QueryClientProvider client={new QueryClient()}>
        <Modal onClose={() => {}} title="Replace file">
          <input
            type="file"
            aria-label="File"
            ref={(el) => {
              // jsdom has no CSS, so refuse focus as a display: none input does in a browser.
              if (el) Object.defineProperty(el, 'focus', { value: () => {} });
            }}
          />
          <button type="button">Browse</button>
        </Modal>
      </QueryClientProvider>,
      { container: root },
    );

    expect(screen.getByRole('button', { name: 'Browse' })).toHaveFocus();
  });

  test('keeps an element that was already inert inert after closing', async () => {
    const user = userEvent.setup();
    renderPage();
    root.setAttribute('inert', '');

    await user.click(screen.getByRole('button', { name: 'Open' }));
    await user.click(screen.getByRole('button', { name: 'Close' }));

    expect(root).toHaveAttribute('inert');
  });
});
