<?php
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

namespace Xibo\Helper;

use Xibo\Service\ConfigServiceInterface;

/**
 * The address displays are given for this CMS, when one is set, instead of the address a request came in on.
 */
class CanonicalUrl
{
    public const SETTING = 'CANONICAL_URL';

    /**
     * The canonical URL without a trailing slash, or null when it isn't set or isn't an http(s) URL.
     */
    public static function get(ConfigServiceInterface $config): ?string
    {
        return self::normalise((string)$config->getSetting(self::SETTING, ''));
    }

    /**
     * $url rebuilt from its scheme, host, port and path, without a trailing slash, or null when it is empty, isn't an
     * http(s) URL, or has anything else (a query, fragment, user, password or a space): links are added to its end.
     */
    public static function normalise(?string $url): ?string
    {
        $url = trim((string)$url);
        $parts = $url === '' || preg_match('/\s/', $url) ? false : parse_url($url);

        if ($parts === false
            || empty($parts['host'])
            || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path']) !== []
            || !self::isHost($parts['host'])
        ) {
            return null;
        }

        return strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . rtrim($parts['path'] ?? '', '/');
    }

    private static function isHost(string $host): bool
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
