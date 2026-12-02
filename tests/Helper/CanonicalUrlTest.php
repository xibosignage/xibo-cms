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

namespace Xibo\Tests\Helper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xibo\Helper\CanonicalUrl;
use Xibo\Service\ConfigServiceInterface;

/**
 * The canonical URL displays are given, from the CANONICAL_URL setting.
 */
class CanonicalUrlTest extends TestCase
{
    public static function usableProvider(): array
    {
        return [
            'https' => ['https://acme.displays.cloud', 'https://acme.displays.cloud'],
            'http with a port' => ['http://192.168.1.10:8080', 'http://192.168.1.10:8080'],
            'trailing slash' => ['https://acme.displays.cloud/', 'https://acme.displays.cloud'],
            'sub-folder' => ['https://example.com/cms/', 'https://example.com/cms'],
            'spaces' => ['  https://acme.displays.cloud  ', 'https://acme.displays.cloud'],
            'upper case' => ['HTTPS://Acme.Displays.Cloud/CMS', 'https://acme.displays.cloud/CMS'],
            'IPv4' => ['http://192.168.1.10', 'http://192.168.1.10'],
            'IPv6 with a port' => ['http://[fd00::10]:8080', 'http://[fd00::10]:8080'],
        ];
    }

    #[DataProvider('usableProvider')]
    public function testGivesTheSetting(string $setting, string $expected): void
    {
        $this->assertSame($expected, CanonicalUrl::get($this->config($setting)));
    }

    public static function notUsableProvider(): array
    {
        return [
            'not set' => [null],
            'empty' => [''],
            'spaces' => ['   '],
            'no scheme' => ['acme.displays.cloud'],
            'not http' => ['ftp://acme.displays.cloud'],
            'no host' => ['https://'],
            'not a URL' => ['http:///nope'],
            'query' => ['https://cms.example.com?x=1'],
            'empty query' => ['https://cms.example.com/?'],
            'fragment' => ['https://cms.example.com/#top'],
            'user' => ['https://admin@cms.example.com'],
            'user and password' => ['https://admin:secret@cms.example.com'],
            'space in the host' => ['https://cms example.com'],
            'space in the path' => ['https://cms.example.com/my cms'],
            'not a host name' => ['https://cms_example!.com'],
        ];
    }

    #[DataProvider('notUsableProvider')]
    public function testNullWithoutAUsableSetting(?string $setting): void
    {
        $this->assertNull(CanonicalUrl::get($this->config($setting)));
    }

    private function config(?string $setting): ConfigServiceInterface
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getSetting')
            ->with(CanonicalUrl::SETTING)
            ->willReturnCallback(fn ($name, $default = null) => $setting ?? $default);

        return $config;
    }
}
