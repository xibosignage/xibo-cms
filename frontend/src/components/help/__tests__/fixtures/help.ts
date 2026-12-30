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

import { buildCurrentUser, PERSONAS } from '@/testUtils/personas';
import type { HelpLink, HelpPageLinks } from '@/types/help';
import type { BrandingConfig, User } from '@/types/user';

// The API still sends isAllowWhiteLabel, which must not bring the guides back.
export const buildHelpLink = (
  overrides: Partial<HelpLink> = {},
): HelpLink & { isAllowWhiteLabel: boolean } => ({
  isAllowWhiteLabel: true,
  title: 'Layouts',
  summary: 'Create a Layout',
  url: 'https://docs.xibosignage.com/layouts',
  ...overrides,
});

// The API sends the manual and guides whatever the brand is.
export const buildHelpPageLinks = (overrides: Partial<HelpPageLinks> = {}): HelpPageLinks => ({
  landingPage: 'https://docs.xibosignage.com/manual-home',
  links: [
    buildHelpLink(),
    buildHelpLink({
      title: 'Layout Editor',
      summary: 'Design a Layout',
      url: 'https://docs.xibosignage.com/layouts/editor',
    }),
  ],
  ...overrides,
});

export const buildBranding = (overrides: Partial<BrandingConfig> = {}): BrandingConfig => ({
  productName: '',
  appName: 'Xibo',
  logoUrl: '',
  logoDarkUrl: '',
  faviconUrl: '',
  cssUrl: null,
  supportUrl: '',
  ...overrides,
});

export const XIBO_BRANDING = buildBranding();

export const WHITE_LABEL_BRANDING = buildBranding({ appName: 'Acme Signage' });

export const mockUser: User = buildCurrentUser(PERSONAS.user);

export const queryKeys = {
  layoutHelp: ['help', 'pageLinks', 'layout.view'] as const,
};
