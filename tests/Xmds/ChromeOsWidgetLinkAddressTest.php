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

use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Views\Twig;
use Stash\Driver\Ephemeral;
use Stash\Pool;
use Xibo\Entity\Display;
use Xibo\Factory\BandwidthFactory;
use Xibo\Factory\LayoutFactory;
use Xibo\Factory\ModuleFactory;
use Xibo\Storage\StorageServiceInterface;
use Xibo\Tests\Helper\RecordingOutput;
use Xibo\Widget\Render\WidgetHtmlRenderer;
use Xibo\Xmds\HttpFileSender;
use Xibo\Xmds\PlayerFileLink;

/**
 * A ChromeOS player keeps each file it downloads under its link, then its widgets ask for the file by the link in their
 * own HTML, data and CSS. The two have to be the same address, or the files download and the layout stays blank.
 */
class ChromeOsWidgetLinkAddressTest extends TestCase
{
    use CollectsLinksTrait;

    private const OLD = 'https://acme.xibo.cloud';
    private const DISPLAYS = 'https://acme.displays.cloud';
    private const CDN = 'cdn.example.com/index.php?dl=';

    public static function requestProvider(): array
    {
        $cases = [];
        foreach ([417, 418] as $clientCode) {
            foreach (['CDN' => self::CDN, 'no CDN' => ''] as $cdn => $cdnUrl) {
                foreach (['local' => false, 'storage' => true] as $library => $isInStorage) {
                    foreach ([self::OLD, self::DISPLAYS, self::OLD . '/xibo'] as $address) {
                        foreach (['with' => self::DISPLAYS, 'without' => ''] as $has => $displaysAddress) {
                            $case = ['v' . $clientCode, $cdn, $library, $address, $has . ' a displays address'];
                            $cases[implode(', ', $case)] = [
                                $clientCode,
                                $cdnUrl,
                                $isInStorage,
                                $address,
                                $displaysAddress,
                            ];
                        }
                    }
                }
            }
        }
        return $cases;
    }

    #[DataProvider('requestProvider')]
    public function testWidgetsAskForFilesWhereRequiredFilesDownloadedThem(
        int $clientCode,
        string $cdnUrl,
        bool $isInStorage,
        string $address,
        string $displaysAddress
    ): void {
        $this->canonicalUrl = $displaysAddress;
        $this->cdnUrl = $cdnUrl;
        $this->isInStorage = $isInStorage;
        $display = $this->display('chromeOS', $clientCode);

        // The list of files comes from xmds.php, and the widgets from /pwa.
        $this->connectOn($address);
        $downloaded = $this->routes($this->collect($display));
        $this->connectOn($address, '/pwa/index.php');

        $html = explode('|', $this->widgetHtml(
            $display,
            '[[PlayerBundle]]|[[FontBundle]]|[[mediaId=5]]|[[libraryId=5]]'
        ));
        $this->assertSame($downloaded['bundle.min.js'], $this->route($html[0], 'bundle.min.js'));
        $this->assertSame($downloaded['fonts.css'], $this->route($html[1], 'fonts.css'));
        $this->assertSame($downloaded['5.mp4'], $this->route($html[2], '5.mp4'));
        $this->assertSame($downloaded['5.mp4'], $this->route($html[3], '5.mp4'));

        $data = $this->getData($display);
        $this->assertSame($downloaded['5.mp4'], $this->route($data['data'][0]['image'], '5.mp4'), 'widget data');
        $this->assertSame($downloaded['5.mp4'], $this->route($data['files'][0]['path'], '5.mp4'), 'its files');
    }

    /**
     * The font files are named in fonts.css, which is linked as it is sent. With the CDN, it is the CDN that asks for it,
     * on the address in the link.
     */
    #[DataProvider('requestProvider')]
    public function testFontCssAsksForFontsWhereRequiredFilesDownloadedThem(
        int $clientCode,
        string $cdnUrl,
        bool $isInStorage,
        string $address,
        string $displaysAddress
    ): void {
        $this->canonicalUrl = $displaysAddress;
        $this->cdnUrl = $cdnUrl;
        $this->isInStorage = $isInStorage;
        $display = $this->display('chromeOS', $clientCode);
        $this->connectOn($address);
        $downloaded = $this->routes($this->collect($display));

        $this->connectOn(explode(' ', $downloaded['fonts.css'])[1]);
        $css = $this->sendFontCss($display);

        $this->assertSame(1, preg_match("/url\('(.*?)'\)/", $css, $matches));
        $this->assertSame($downloaded['Railway.ttf'], $this->route($matches[1], 'Railway.ttf'));
    }

    private function widgetHtml(Display $display, string $html): string
    {
        return (new WidgetHtmlRenderer(
            $this->registry(),
            $this->createMock(StorageServiceInterface::class),
            new Pool(new Ephemeral()),
            $this->createMock(Twig::class),
            $this->config(),
            $this->createMock(ModuleFactory::class)
        ))->decorateForPlayer($this->playerFileLink($display), $display, $html, [5 => '5.mp4']);
    }

    /**
     * What xmds.php sends for fonts.css. It makes its own link maker, which has no displays address.
     */
    private function sendFontCss(Display $display): string
    {
        $storage = $this->storage($this->isInStorage);
        $css = "@font-face { font-family: 'Railway'; src: url('Railway.ttf'); }";
        $storage->method('readStream')->willReturnCallback(fn () => Utils::streamFor($css));
        $library = sys_get_temp_dir() . '/xibo-font-css-' . uniqid() . '/';
        mkdir($library);
        file_put_contents($library . 'fonts.css', $css);

        $file = $this->rows['fonts.css'];
        $file->fileType = 'fontCss';
        $file->setUnmatchedProperty('storage', $storage);
        $file->setUnmatchedProperty('storageKey', 'fonts.css');

        $output = new RecordingOutput();
        try {
            (new HttpFileSender(
                $output,
                $storage,
                $this->createMock(LayoutFactory::class),
                $this->requiredFileFactory(),
                new PlayerFileLink($this->config(), $this->registry()),
                $this->createMock(BandwidthFactory::class),
                $this->createMock(StorageServiceInterface::class),
                new NullLogger(),
                'Apache',
                $library,
                $this->registry()
            ))->send($file, $display);
        } finally {
            unlink($library . 'fonts.css');
            rmdir($library);
        }
        return $output->body;
    }
}
