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
use Xibo\Entity\Display;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LibraryStorageRegistryInterface;
use Xibo\Service\LibraryStorageServiceInterface;
use Xibo\Xmds\PlayerFileLink;

/**
 * Tizen (sssp) and webOS (lg) players before v420 can't use storage links: the player encodes a link that is already
 * encoded, and the storage refuses it. They are linked through the CMS until they upgrade.
 */
class TizenWebOsDownloadLinkTest extends TestCase
{
    use TizenLinkEncodingTrait;

    private const HOST = 'acme.displays.cloud';

    public static function storedFileProvider(): array
    {
        $files = [
            'media' => ['M', '5.mp4', null],
            'layout' => ['L', '12.xlf', null],
            'font' => ['P', 'Railway.ttf', 'font'],
            // Fonts from older CMS versions kept their spaces, which is why the player encodes its links.
            'font with spaces' => ['P', 'Open Sans Normal 400.woff', 'font'],
            'font with accents' => ['P', 'Café Menü.ttf', 'font'],
            'font css' => ['P', 'fonts.css', 'fontCss'],
            'player software' => ['P', 'Xibo_v4.wgt', 'playersoftware'],
            'data connector' => ['P', '3.js', 'data_connector'],
            'player bundle' => ['P', 'bundle.min.js', 'bundle'],
            'module asset' => ['P', 'clock.js', 'asset'],
        ];

        $cases = [];
        foreach (['sssp', 'lg'] as $clientType) {
            foreach ($files as $name => $file) {
                $cases[$clientType . ' ' . $name] = [$clientType, ...$file];
            }
        }
        return $cases;
    }

    #[DataProvider('storedFileProvider')]
    public function testALinkBeforeV420StillWorksAfterThePlayerEncodesIt(
        string $clientType,
        string $type,
        string $saveAs,
        ?string $fileType
    ): void {
        [$url, $isDirect] = $this->link()->get($this->display($clientType, 419), $type, 1, $saveAs, $fileType);

        $this->assertTizenCanDownload($url, self::HOST, $saveAs, $clientType . ' ' . $saveAs);
        $this->assertFalse($isDirect);
    }

    public static function versionProvider(): array
    {
        $cases = [];
        foreach (['sssp', 'lg'] as $clientType) {
            // A display that has not reported a version yet is treated as an old one.
            foreach ([null, '', 0, 100, 400, 419, '419'] as $clientCode) {
                $cases[$clientType . ' ' . var_export($clientCode, true)] = [$clientType, $clientCode, false];
            }
            foreach ([420, '420', 421, 500] as $clientCode) {
                $cases[$clientType . ' ' . var_export($clientCode, true)] = [$clientType, $clientCode, true];
            }
        }

        // The version rule is only for Tizen and webOS.
        $cases['android 419'] = ['android', 419, true];
        $cases['windows 419'] = ['windows', 419, true];
        $cases['linux 419'] = ['linux', 419, true];
        return $cases;
    }

    #[DataProvider('versionProvider')]
    public function testStorageLinksStartAtV420(string $clientType, mixed $clientCode, bool $isStorageLink): void
    {
        [$url, $isDirect] = $this->link()->get($this->display($clientType, $clientCode), 'M', 5, '5.mp4');

        $this->assertSame(
            $isStorageLink ? 'storage.example.com' : self::HOST,
            parse_url($url, PHP_URL_HOST)
        );
        $this->assertSame($isStorageLink, $isDirect);
    }

    #[DataProvider('clientTypeProvider')]
    public function testAFileInStorageIsNeverLinkedOnTheCdnBeforeV420(string $clientType): void
    {
        // The CDN fetches from the CMS's own disk, which doesn't have the file.
        $link = $this->link('cdn.example.com/?dl=', true);

        [$url] = $link->get($this->display($clientType, 419), 'M', 5, '5.mp4', null, false, 's3');

        $this->assertTizenCanDownload($url, self::HOST, '5.mp4', $clientType);
    }

    #[DataProvider('clientTypeProvider')]
    public function testAFileWaitingToBeCopiedToStorageIsLinkedThroughTheCms(string $clientType): void
    {
        foreach ([419, 420] as $clientCode) {
            [$url, $isDirect] = $this->link('', true)
                ->get($this->display($clientType, $clientCode), 'M', 5, '5.mp4', null, false, 'local');

            $this->assertTizenCanDownload($url, self::HOST, '5.mp4', $clientType . ' ' . $clientCode);
            $this->assertFalse($isDirect);
        }
    }

    #[DataProvider('clientTypeProvider')]
    public function testTheCachedLinksAreMadeAgainWhenThePlayerCrossesV420(string $clientType): void
    {
        $fingerprint = fn ($clientCode) => $this->link()
            ->getFingerprint(true, $this->display($clientType, $clientCode));

        $this->assertNotSame($fingerprint(419), $fingerprint(420), 'an upgrade or a downgrade changes the links');
        $this->assertSame($fingerprint(400), $fingerprint(419), 'an upgrade that stays before v420 does not');
        $this->assertSame($fingerprint(420), $fingerprint(421), 'nor does one after it');
    }

    public static function clientTypeProvider(): array
    {
        return ['Tizen' => ['sssp'], 'webOS' => ['lg']];
    }

    private function display(string $clientType, mixed $clientCode): Display
    {
        $display = $this->getMockBuilder(Display::class)->disableOriginalConstructor()
            ->onlyMethods(['getSetting'])->getMock();
        $display->method('getSetting')->willReturnCallback(fn ($key, $default = null) => $default);
        $display->displayId = 7;
        $display->clientType = $clientType;
        $display->clientCode = $clientCode;
        return $display;
    }

    /**
     * The link maker of a CMS that keeps its files in storage.
     */
    private function link(string $cdnUrl = '', bool $hasFilesToMove = false): PlayerFileLink
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getApiKeyDetails')->willReturn(['encryptionKey' => 'secret']);
        $config->method('getSetting')->willReturnCallback(fn ($key) => $key === 'CDN_URL' ? $cdnUrl : null);

        $remote = $this->createMock(LibraryStorageServiceInterface::class);
        $remote->method('hasLocalFiles')->willReturn(false);
        $remote->method('getDirectDownloadUrl')->willReturnCallback(
            fn ($key) => 'https://storage.example.com/' . rawurlencode($key) . '?X-Amz-Signature=x'
        );
        $local = $this->createMock(LibraryStorageServiceInterface::class);
        $local->method('hasLocalFiles')->willReturn(true);
        $local->method('getDirectDownloadUrl')->willReturn(null);

        $registry = $this->createMock(LibraryStorageRegistryInterface::class);
        $registry->method('get')->willReturnCallback(
            fn (string $asset, ?string $engine = null) => $engine === 'local' ? $local : $remote
        );
        $registry->method('hasFilesToMove')->willReturn($hasFilesToMove);

        return new PlayerFileLink($config, $registry, 'https://' . self::HOST);
    }
}
