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

import { useEffect, useState } from 'react';

import {
  AboutFeedback,
  AboutFonts,
  AboutHeader,
  type AboutInfo,
  AboutWeather,
  linkClass,
} from './AboutSections';

import { withPublicPath } from '@/config/publicPath';

interface AboutConfig extends AboutInfo {
  sourceUrl: string;
  aboutText: string;
}

export function AboutModalContent() {
  const [config, setConfig] = useState<AboutConfig | null>(null);
  const [isLoading, setIsLoading] = useState(true);

  useEffect(() => {
    fetch(withPublicPath('about/config'))
      .then((r) => r.json())
      .then((data: AboutConfig) => setConfig(data))
      .catch(() => {})
      .finally(() => setIsLoading(false));
  }, []);

  const version = config?.version ?? '';
  const revision = config?.revision ?? '';
  const appName = config?.appName ?? 'Xibo';
  const sourceUrl = config?.sourceUrl ?? 'https://github.com/xibosignage/xibo-cms';
  const aboutText = config?.aboutText ?? '';
  const isXibo = appName === 'Xibo';

  // Bug: the spinner has no role or name, so screen readers don't announce it (xibosignage/xibo#4073).
  if (isLoading) {
    return (
      <div className="flex justify-center items-center py-12">
        <div className="animate-spin h-8 w-8 rounded-full border-4 border-xibo-blue-200 border-t-xibo-blue-600" />
      </div>
    );
  }

  if (aboutText) {
    return <div dangerouslySetInnerHTML={{ __html: aboutText }} />;
  }

  return (
    <>
      {/* Copyright notice is retained regardless of branding, as the AGPL requires. */}
      <AboutHeader
        title={appName}
        tagline={isXibo ? 'Simple. Intuitive. Impactful. Secure.' : undefined}
        showXiboLinks={isXibo}
        version={version}
        revision={revision}
      />

      <section>
        <h2 className="text-lg font-semibold text-gray-900 mb-2">Licence</h2>
        <div className="space-y-2">
          <p>
            Xibo is free software: you can redistribute it and/or modify it under the terms of the
            GNU Affero General Public License as published by the Free Software Foundation, either
            version 3 of the License, or any later version.
          </p>
          <p>
            Xibo is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
            without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR
            PURPOSE. See the GNU Affero General Public License for more details.
          </p>
          <p>
            You should have received a copy of the GNU Affero General Public License along with
            Xibo. If not, see:{' '}
            <a
              target="_blank"
              rel="noreferrer"
              href="http://opensource.org/licenses/AGPL-3.0"
              className={linkClass}
            >
              opensource.org/licenses/AGPL-3.0
            </a>
            .
          </p>
          {/* Bug: the EULA link opens in the CMS tab, not a new tab (xibosignage/xibo#4075). */}
          <p>
            Further guidance is available{' '}
            <a href="https://xibosignage.com/eula" className={linkClass}>
              here
            </a>
            . If in doubt, please seek professional legal advice.
          </p>
          <p>
            Xibo is also available in a Pro edition under a commercial licence. Xibo Pro offers
            commercial players, support, and Pro-only features. You can find more information on our
            website:{' '}
            <a
              target="_blank"
              rel="noreferrer"
              href="https://xibosignage.com/xibo-pro"
              className={linkClass}
            >
              https://xibosignage.com/xibo-pro
            </a>
          </p>
        </div>
      </section>

      <section>
        <h2 className="text-lg font-semibold text-gray-900 mb-2">Source Code</h2>
        <p>
          As an end user of the Xibo software you are entitled to download and view the source code.
          You may do so from{' '}
          <a target="_blank" rel="noreferrer" href={sourceUrl} className={linkClass}>
            GitHub
          </a>
          . As a service provider you <strong>MUST</strong> provide your end users notification of
          and access to the source code.
        </p>
      </section>

      <section>
        <h2 className="text-lg font-semibold text-gray-900 mb-2">Third Party Licences</h2>
        <p className="mb-2">
          Xibo uses some third party libraries and fonts - these are provided with the software
          under licences compatible with the AGPLv3. All licences for third party libraries are
          included with their library and attributed in the code.
        </p>
        <AboutFonts />
      </section>

      <AboutWeather />

      {isXibo && <AboutFeedback helpButtonName="help button" />}
    </>
  );
}
