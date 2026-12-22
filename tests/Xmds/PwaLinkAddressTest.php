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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Entity\Display;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LibraryStorageRegistryInterface;
use Xibo\Service\LibraryStorageServiceInterface;
use Xibo\Xmds\Soap;
use Xibo\Xmds\Soap7;

/**
 * The CDN links a PWA is given point at xmds.php in the CMS root, whether it asks on xmds.php or on /pwa.
 */
class PwaLinkAddressTest extends TestCase
{
    private array $server = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    public static function requestProvider(): array
    {
        $cases = [];
        foreach ([417, 418] as $clientCode) {
            foreach (['', 'https://acme.displays.cloud'] as $canonicalUrl) {
                foreach (['/pwa/index.php', '/xmds.php'] as $scriptName) {
                    $cases[$clientCode . ' canonical=[' . $canonicalUrl . '] ' . $scriptName] = [
                        $clientCode,
                        $canonicalUrl,
                        $scriptName,
                    ];
                }
            }
        }
        return $cases;
    }

    #[DataProvider('requestProvider')]
    public function testTheLinkIsOnTheCmsRoot(int $clientCode, string $canonicalUrl, string $scriptName): void
    {
        $_SERVER['HTTP_HOST'] = 'acme.xibo.cloud';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SCRIPT_NAME'] = $scriptName;
        $_SERVER['REQUEST_URI'] = $scriptName;

        [$url] = $this->playerFileLink($canonicalUrl)
            ->get($this->display($clientCode), 'P', 1, 'bundle.min.js', 'bundle', $scriptName === '/pwa/index.php');

        $this->assertStringStartsWith('https://cdn.example.com/?dl=', $url);
        $this->assertMatchesRegularExpression(
            '#^https://acme\.(xibo|displays)\.cloud/xmds\.php\?file=bundle\.min\.js&#',
            urldecode(substr($url, strlen('https://cdn.example.com/?dl=')))
        );
    }

    /**
     * The link maker of the real Soap7, with no anchor URL: a dispatcher with no listeners leaves the address as it is.
     */
    private function playerFileLink(string $canonicalUrl): \Xibo\Xmds\PlayerFileLink
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getSetting')->willReturnCallback(fn ($setting, $default = null) => match ($setting) {
            'CDN_URL' => 'cdn.example.com/?dl=',
            'CANONICAL_URL' => $canonicalUrl,
            default => $default,
        });
        $config->method('getApiKeyDetails')->willReturn(['encryptionKey' => 'secret']);

        $storage = $this->createMock(LibraryStorageServiceInterface::class);
        $storage->method('hasLocalFiles')->willReturn(true);
        $registry = $this->createMock(LibraryStorageRegistryInterface::class);
        $registry->method('get')->willReturn($storage);

        $soap = (new \ReflectionClass(Soap7::class))->newInstanceWithoutConstructor();
        $base = new \ReflectionClass(Soap::class);
        $base->getProperty('configService')->setValue($soap, $config);
        $base->getProperty('libraryStorageRegistry')->setValue($soap, $registry);
        $base->getProperty('dispatcher')->setValue($soap, new EventDispatcher());

        return $base->getMethod('getPlayerFileLink')->invoke($soap);
    }

    private function display(int $clientCode): Display
    {
        $display = $this->createMock(Display::class);
        $display->method('getSetting')->willReturnCallback(fn ($key, $default = null) => $default);
        $display->method('isPwa')->willReturn(true);
        $display->displayId = 7;
        $display->clientType = 'chromeOS';
        $display->clientCode = $clientCode;
        return $display;
    }
}
