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

namespace Xibo\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xibo\Helper\CanonicalUrl;

/**
 * The address a display is given when it is added: the CMS Address for Displays when one is set, else the address the
 * operator has the CMS open on. Both ways of adding a display must agree, as a display keeps the address it is given.
 */
class DisplayGivenAddressTest extends TestCase
{
    use GivesDisplaysAnAddressTrait;

    protected function setUp(): void
    {
        $this->keepServer();
        $this->openCmsOn('https://office.example.com');
    }

    protected function tearDown(): void
    {
        $this->restoreServer();
    }

    public static function setAddressProvider(): array
    {
        return [
            'another host' => ['https://cms.example.com', 'https://cms.example.com'],
            'LAN address and port' => ['http://192.168.1.10:8080', 'http://192.168.1.10:8080'],
            'sub-folder' => ['https://example.com/cms', 'https://example.com/cms'],
            'trailing slash saved by hand' => ['https://cms.example.com/', 'https://cms.example.com'],
        ];
    }

    #[DataProvider('setAddressProvider')]
    public function testADisplayIsGivenTheAddressForDisplays(string $setting, string $expected): void
    {
        $this->settings[CanonicalUrl::SETTING] = $setting;

        $this->assertSame($expected, $this->manualDetails()['cmsAddress']);
        $this->assertSame($expected, $this->activationCodeForm()['cmsAddress']);
    }

    public static function noAddressProvider(): array
    {
        return [
            'before the setting exists' => [null, 'https://office.example.com'],
            'empty' => ['', 'https://office.example.com'],
            'not usable' => ['cms.example.com', 'https://office.example.com'],
            'empty, with a port' => ['', 'http://192.168.1.10:8080'],
            'empty, in a sub-folder' => ['', 'https://example.com/cms'],
        ];
    }

    #[DataProvider('noAddressProvider')]
    public function testWithoutOneADisplayIsGivenTheAddressTheCmsIsOpenOn(?string $setting, string $openOn): void
    {
        if ($setting !== null) {
            $this->settings[CanonicalUrl::SETTING] = $setting;
        }
        $this->openCmsOn($openOn);

        $this->assertSame($openOn, $this->manualDetails()['cmsAddress']);
        $this->assertSame($openOn, $this->activationCodeForm()['cmsAddress']);
    }

    public function testClearingTheAddressGoesBackToTheOneTheCmsIsOpenOn(): void
    {
        $this->settings[CanonicalUrl::SETTING] = 'https://cms.example.com';
        $this->assertSame('https://cms.example.com', $this->manualDetails()['cmsAddress']);

        $this->settings[CanonicalUrl::SETTING] = '';
        $this->assertSame('https://office.example.com', $this->manualDetails()['cmsAddress']);
    }

    /** A made-up Host header must not reach a display, whichever way it is added. */
    public function testAHostThatIsNotAllowedIsNotGivenToADisplay(): void
    {
        $this->whitelistHosts = 'cms.example.com';
        $this->openCmsOn('https://attacker.example.net');

        $this->assertSame('https://cms.example.com', $this->manualDetails()['cmsAddress']);
        $this->assertSame('https://cms.example.com', $this->activationCodeForm()['cmsAddress']);
    }

    public function testTheKeyIsGivenWithTheAddress(): void
    {
        $this->settings[CanonicalUrl::SETTING] = 'https://cms.example.com';

        $this->assertSame(self::SERVER_KEY, $this->manualDetails()['cmsKey']);
        $this->assertSame([
            'user_code' => 'AB12',
            'cmsAddress' => 'https://cms.example.com',
            // The Player sends the code back with the key, which is how the CMS recognises it.
            'cmsKey' => self::SERVER_KEY . '||AB12',
        ], $this->activationCodeForm('AB12'));
    }

    /** The operator may not be able to open the address displays use, so their own link stays where they are. */
    public function testTheOperatorsLinkBackStaysOnTheAddressTheyHaveOpen(): void
    {
        $this->settings[CanonicalUrl::SETTING] = 'https://cms.example.com';

        $this->activationCodeForm('AB12');

        $this->assertStringContainsString(
            'href="https://office.example.com/displays/all-displays?addCode=AB12"',
            $this->notificationBody
        );
        $this->assertStringNotContainsString('cms.example.com', $this->notificationBody);
    }
}
