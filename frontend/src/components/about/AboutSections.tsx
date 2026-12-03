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

export const linkClass = 'text-blue-600 hover:underline';

const FONTS = [
  {
    name: 'Aileron Regular (CC-0)',
    url: 'https://fontlibrary.org/en/font/aileron#Aileron-Regular',
  },
  { name: 'Aileron Heavy (CC-0)', url: 'https://fontlibrary.org/en/font/aileron#Aileron-Heavy' },
  { name: 'Dancing Script (OFL)', url: 'https://fontlibrary.org/en/font/dancing' },
  {
    name: 'Linear Regular (OFL)',
    url: 'https://fontlibrary.org/en/font/linear-regular#Linear-Regular',
  },
  { name: 'Open Sans (OFL)', url: 'https://fonts.google.com/specimen/Open+Sans' },
  { name: 'Poppins (OFL)', url: 'https://fonts.google.com/specimen/Poppins' },
  { name: 'Railway Regular (OFL)', url: 'https://fontlibrary.org/en/font/railway-sans' },
];

export interface AboutInfo {
  appName: string;
  version: string;
  revision: string;
}

interface AboutHeaderProps {
  title: string;
  tagline?: string;
  showXiboLinks: boolean;
  version: string;
  revision: string;
}

export function AboutHeader({
  title,
  tagline,
  showXiboLinks,
  version,
  revision,
}: AboutHeaderProps) {
  const currentYear = new Date().getFullYear();

  return (
    <section>
      <h2 className="text-xl font-semibold text-gray-900 mb-2">
        {title}
        {tagline && <span className="text-base font-semibold text-gray-500"> - {tagline}</span>}
      </h2>
      <p>
        {showXiboLinks && (
          <>
            Xibo Digital Signage -{' '}
            <a
              target="_blank"
              rel="noreferrer"
              href="https://xibosignage.com"
              className={linkClass}
            >
              xibosignage.com
            </a>
            .<br />
          </>
        )}
        Copyright &copy; 2006-{currentYear} Xibo Signage Ltd and the{' '}
        <a
          target="_blank"
          rel="noreferrer"
          href="https://github.com/orgs/xibosignage/people"
          className={linkClass}
        >
          Xibo Developers
        </a>
        .
      </p>
      <AboutVersion version={version} revision={revision} />
    </section>
  );
}

interface AboutVersionProps {
  version: string;
  revision: string;
}

// Bug: the SHA badge shows even when revision is empty (xibosignage/xibo#4074).
export function AboutVersion({ version, revision }: AboutVersionProps) {
  if (!version) {
    return null;
  }

  return (
    <p className="mt-2 font-medium">
      Version {version} <br />
      <span className="inline-block mt-1 px-2 py-0.5 bg-blue-100 text-blue-800 text-xs rounded-md">
        SHA: {revision}
      </span>
    </p>
  );
}

// Bug: font links open in the CMS tab, not a new tab (xibosignage/xibo#4075).
export function AboutFontList() {
  return (
    <ul className="list-disc pl-5 space-y-1">
      {FONTS.map((font) => (
        <li key={font.name}>
          <strong>{font.name}</strong>:{' '}
          <a href={font.url} className={linkClass}>
            {font.url}
          </a>
        </li>
      ))}
    </ul>
  );
}

// Bug: the OFL and CC-0 links open in the CMS tab, not a new tab (xibosignage/xibo#4075).
export function AboutFonts() {
  return (
    <>
      <h3 className="text-md font-semibold text-gray-800 mt-4 mb-2">Fonts</h3>
      <p className="mb-2">
        Xibo includes fonts licensed under the{' '}
        <a href="http://scripts.sil.org/OFL_web" className={linkClass}>
          OFL
        </a>{' '}
        and{' '}
        <a href="http://creativecommons.org/publicdomain/zero/1.0/" className={linkClass}>
          CC-0
        </a>
        .
      </p>
      <AboutFontList />
    </>
  );
}

// Bug: the weather links open in the CMS tab, not a new tab (xibosignage/xibo#4075).
export function AboutWeather() {
  return (
    <section>
      <h2 className="text-lg font-semibold text-gray-900 mb-2">Weather</h2>
      <p>
        Weather data provided by{' '}
        <a href="https://openweathermap.org/" className={linkClass}>
          OpenWeather
        </a>{' '}
        is provided under{' '}
        <a href="http://creativecommons.org/licenses/by-sa/4.0/" className={linkClass}>
          CC BY-SA 4.0
        </a>{' '}
        and{' '}
        <a href="http://opendatacommons.org/licenses/odbl/" className={linkClass}>
          ODbL
        </a>
        .
      </p>
    </section>
  );
}

interface AboutFeedbackProps {
  helpButtonName: string;
}

export function AboutFeedback({ helpButtonName }: AboutFeedbackProps) {
  return (
    <section>
      <h2 className="text-lg font-semibold text-gray-900 mb-2">Feedback</h2>
      <p>
        Feedback can be submitted via the {helpButtonName} and feedback forms contained within the
        CMS. Feedback helps us improve our products and services. When you submit feedback, we
        collect your name and email address, along with your comments and any attachments. This
        information is used and stored in accordance with our{' '}
        <a href="https://xibosignage.com/privacy" className={linkClass}>
          privacy notice
        </a>{' '}
        and{' '}
        <a href="https://xibosignage.com/dpa" className={linkClass}>
          data processing agreement
        </a>
        .
      </p>
    </section>
  );
}
