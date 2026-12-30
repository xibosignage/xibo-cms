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

namespace Xibo\Tests\Xmds;

use Xibo\Helper\LinkSigner;

/**
 * What a Tizen player does to a download link before it asks for the file.
 */
trait TizenLinkEncodingTrait
{
    /**
     * JavaScript's encodeURI(), which a Tizen player runs on every download link. It encodes a "%" again, so a link
     * that is already encoded is changed.
     */
    private static function encodeUri(string $url): string
    {
        return strtr(rawurlencode($url), [
            '%3B' => ';', '%2C' => ',', '%2F' => '/', '%3F' => '?', '%3A' => ':', '%40' => '@', '%26' => '&',
            '%3D' => '=', '%2B' => '+', '%24' => '$', '%23' => '#', '%21' => '!', '%2A' => '*', '%27' => "'",
            '%28' => '(', '%29' => ')',
        ]);
    }

    /**
     * Asserts the CMS accepts a link after a Tizen player has encoded it, and is asked for the right file.
     */
    private function assertTizenCanDownload(string $url, string $host, string $file, string $message = ''): void
    {
        $asked = self::encodeUri($url);
        $this->assertSame('/xmds.php', parse_url($asked, PHP_URL_PATH), $message . ' is linked through the CMS');
        $this->assertSame($host, parse_url($asked, PHP_URL_HOST), $message);

        // The same values xmds.php reads from the request.
        parse_str((string)parse_url($asked, PHP_URL_QUERY), $query);
        $this->assertSame($file, $query['file'] ?? null, $message);
        $this->assertTrue(
            LinkSigner::isValidXmdsLink([$host], $query, 'secret'),
            $message . ' has a valid signature after the player encodes it'
        );
        $this->assertGreaterThan(time(), (int)($query['X-Amz-Expires'] ?? 0), $message);
    }
}
