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

import { Info } from 'lucide-react';
import { twMerge } from 'tailwind-merge';

import { type UIStatus } from '@/types/uiStatus';

interface InfoBannerProps {
  type?: UIStatus;
  children: React.ReactNode;
  className?: string;
  hideInfoIcon?: boolean;
  /** null when a wrapper is already the live region. */
  role?: 'status' | 'alert' | null;
}

const STYLE_VARIANTS: Record<UIStatus, string> = {
  success: 'bg-teal-100 text-teal-800',
  warning: 'bg-yellow-50 border-yellow-200 text-yellow-800',
  danger: 'bg-red-50 border-red-200 text-red-800',
  info: 'bg-blue-50 border-blue-200 text-blue-800',
  neutral: 'bg-gray-50 border-gray-200 text-gray-800',
  light: 'bg-gray-50 border-gray-200 text-gray-800',
  dark: 'bg-gray-800 border-gray-700 text-gray-100',
};

export default function InfoBanner({
  type = 'info',
  children,
  className,
  hideInfoIcon = false,
  role = type === 'danger' ? 'alert' : 'status',
}: InfoBannerProps) {
  return (
    <div
      className={twMerge(
        'flex items-start gap-3 rounded-lg p-4 text-sm w-fit mx-auto',
        STYLE_VARIANTS[type],
        className,
      )}
      role={role ?? undefined}
    >
      {!hideInfoIcon && <Info size={18} className="shrink-0 mt-0.5" />}
      <div className="flex-1">{children}</div>
    </div>
  );
}
