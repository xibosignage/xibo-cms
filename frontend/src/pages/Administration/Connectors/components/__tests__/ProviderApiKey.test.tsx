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
import type { ReactElement } from 'react';
import { beforeEach, describe, expect, test, vi } from 'vitest';

import DashboardConnectorForm from '../DashboardConnectorForm';
import SspConnectorForm from '../SspConnectorForm';

import { fetchConnectorProxy } from '@/services/connectorApi';
import type { Connector, ConnectorField } from '@/types/connector';

vi.mock('@/services/connectorApi', () => ({
  fetchConnectorProxy: vi.fn(),
  updateConnector: vi.fn(),
}));

const connector: Connector = {
  connectorId: 3,
  className: '\\Xibo\\Connector\\XiboDashboardConnector',
  isEnabled: 1,
  isVisible: 1,
  isSystem: false,
  title: 'Connector',
  description: '',
  thumbnail: '',
};

const apiKeyField = (providerOnly: boolean): ConnectorField => ({
  name: 'apiKey',
  type: 'text',
  label: 'API Key',
  providerOnly,
});

const commonProps = {
  connector,
  connectorId: '3',
  enabledLabel: 'Enable',
  enabledDescription: '',
  onSave: () => {},
  startTransition: (callback: () => void) => callback(),
};

const renderWithQuery = (element: ReactElement) =>
  render(
    <QueryClientProvider
      client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}
    >
      {element}
    </QueryClientProvider>,
  );

describe('connector forms with an API key from the server', () => {
  beforeEach(() => {
    vi.mocked(fetchConnectorProxy).mockReset();
  });

  test('the Dashboard form loads the services when the API key is provider only', async () => {
    vi.mocked(fetchConnectorProxy).mockResolvedValue([]);

    renderWithQuery(
      <DashboardConnectorForm {...commonProps} fields={[apiKeyField(true)]} settings={{}} />,
    );

    expect(
      await screen.findByText('No services are available for your API key.'),
    ).toBeInTheDocument();
    expect(screen.queryByText(/please enter your API key/)).not.toBeInTheDocument();
    expect(screen.queryByLabelText('API Key')).not.toBeInTheDocument();
  });

  test('the Dashboard form still asks for an API key when none is saved', () => {
    renderWithQuery(
      <DashboardConnectorForm {...commonProps} fields={[apiKeyField(false)]} settings={{}} />,
    );

    expect(screen.getByText(/please enter your API key/)).toBeInTheDocument();
    expect(fetchConnectorProxy).not.toHaveBeenCalled();
  });

  test('the SSP form loads the partners when the API key is provider only', async () => {
    vi.mocked(fetchConnectorProxy).mockResolvedValue({});

    renderWithQuery(
      <SspConnectorForm {...commonProps} fields={[apiKeyField(true)]} settings={{}} />,
    );

    expect(await screen.findByText('Your API key is connected.')).toBeInTheDocument();
    expect(screen.queryByText(/please enter your API key/)).not.toBeInTheDocument();
  });

  test('the SSP form still asks for an API key when none is saved', () => {
    renderWithQuery(
      <SspConnectorForm {...commonProps} fields={[apiKeyField(false)]} settings={{}} />,
    );

    expect(screen.getByText(/please enter your API key/)).toBeInTheDocument();
    expect(fetchConnectorProxy).not.toHaveBeenCalled();
  });
});
