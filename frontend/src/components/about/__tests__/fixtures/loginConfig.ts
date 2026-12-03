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

import type { LoginConfig } from '@/login/types';

// -----------------------------------------------------------------------------
// window.__LOGIN_CONFIG__ for the login footer (About / Source link) tests.
// LoginApp reads it at import, so build it inside vi.hoisted and change its fields
// (never replace the object):
//   const loginConfig = await vi.hoisted(async () => {
//     const { buildLoginConfig } = await import('../fixtures/loginConfig');
//     const config = buildLoginConfig();
//     window.__LOGIN_CONFIG__ = config;
//     return config;
//   });
//   beforeEach(() => Object.assign(loginConfig, buildLoginConfig()));
//   Object.assign(loginConfig, NO_SOURCE_URL_LOGIN_CONFIG); // per test
//
// version: '4.4.0' — asserted in the footer badge
// appName: 'Xibo' — what the CMS sends by default
// sourceUrl: GitHub URL — the default value; the Source link's href
// removeLicenceFromLogin: false — footer shows About and Source
// i18n about/close/source labels — accessible names the tests query by
// -----------------------------------------------------------------------------
export const buildLoginConfig = (overrides: Partial<LoginConfig> = {}): LoginConfig => ({
  priorRoute: '',
  logoUrl: '',
  logoDarkUrl: '',
  passwordReminderEnabled: false,
  authCASEnabled: false,
  version: '4.4.0',
  appName: 'Xibo',
  supportUrl: '',
  sourceUrl: 'https://github.com/xibosignage/xibo-cms',
  removeLicenceFromLogin: false,
  i18n: { aboutLabel: 'About', closeLabel: 'Close', sourceLabel: 'Source' },
  ...overrides,
});

// No source address: the Source link is left out, About still shows.
export const NO_SOURCE_URL_LOGIN_CONFIG = buildLoginConfig({ sourceUrl: '' });

// Theme setting remove_licence_from_login on: hides About and Source.
export const LICENCE_REMOVED_LOGIN_CONFIG = buildLoginConfig({ removeLicenceFromLogin: true });
