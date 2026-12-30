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
use Stash\Driver\Ephemeral;
use Stash\Pool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Entity\Display;
use Xibo\Entity\Layout;
use Xibo\Entity\Module;
use Xibo\Entity\RequiredFile;
use Xibo\Entity\Widget;
use Xibo\Event\XmdsDependencyListEvent;
use Xibo\Factory\BandwidthFactory;
use Xibo\Factory\LayoutFactory;
use Xibo\Factory\ModuleFactory;
use Xibo\Factory\RequiredFileFactory;
use Xibo\Factory\ScheduleFactory;
use Xibo\Factory\WidgetFactory;
use Xibo\Helper\SanitizerService;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LibraryStorageRegistryInterface;
use Xibo\Service\LibraryStorageServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\StorageServiceInterface;
use Xibo\Widget\Provider\DataProvider as WidgetDataProvider;
use Xibo\Widget\Render\WidgetDataProviderCache;
use Xibo\Xmds\LogProcessor;
use Xibo\Xmds\Soap;
use Xibo\Xmds\Soap5;
use Xibo\Xmds\Soap7;

/**
 * The links a Tizen or webOS player is given by RequiredFiles and GetData when the CMS keeps its files in storage.
 */
class TizenWebOsRequiredFilesTest extends TestCase
{
    use TizenLinkEncodingTrait;

    private const HOST = 'acme.displays.cloud';
    private const FONT = 'Open Sans Normal 400.woff';

    /** The files the display needs, each with what its xmds.php link asks for. */
    private const FILES = [
        self::FONT => 'type=P&itemId=3&fileType=font&',
        'fonts.css' => 'type=P&itemId=1&fileType=fontCss&',
        'bundle.min.js' => 'type=P&itemId=1&fileType=bundle&',
        '5.mp4' => 'type=M&itemId=5&',
        '12.xlf' => 'type=L&itemId=12&',
    ];

    /** The only one of them that is part of the CMS, so it is never in storage. */
    private const BUNDLE = 'bundle.min.js';

    private Pool $pool;

    /** @var array<string, RequiredFile> the display's requiredfile rows, by the name of the file */
    private array $rows = [];

    /** @var int how many times the list was built, rather than read from the cache */
    private int $builds = 0;

    private string $sendFileMode = 'Apache';

    protected function setUp(): void
    {
        $this->pool = new Pool(new Ephemeral());
    }

    public static function playerProvider(): array
    {
        return [
            'Tizen' => ['sssp', Soap7::class],
            'webOS' => ['lg', Soap7::class],
            'Tizen on an older XMDS version' => ['sssp', Soap5::class],
            'webOS on an older XMDS version' => ['lg', Soap5::class],
        ];
    }

    #[DataProvider('playerProvider')]
    public function testEveryRequiredFileIsLinkedThroughTheCmsBeforeV420(string $clientType, string $soap): void
    {
        $this->assertLinkedThroughTheCms($this->requiredFiles($soap, $clientType, 419));
        $this->assertEquals(array_fill_keys(array_keys(self::FILES), 0), $this->isDirect());
    }

    #[DataProvider('playerProvider')]
    public function testEveryStoredFileIsLinkedToStorageFromV420(string $clientType, string $soap): void
    {
        $this->assertLinkedToStorage($this->requiredFiles($soap, $clientType, 420));

        // Only a file the CMS doesn't send is counted when the player says it has it.
        $this->assertEquals(
            [self::FONT => 1, 'fonts.css' => 1, self::BUNDLE => 0, '5.mp4' => 1, '12.xlf' => 1],
            $this->isDirect()
        );
    }

    #[DataProvider('playerProvider')]
    public function testCachedLinksAreSignedAgainThroughTheCmsBeforeV420(string $clientType, string $soap): void
    {
        $this->requiredFiles($soap, $clientType, 419);
        $this->replaceCachedLinks();
        $this->rows['5.mp4']->isDirect = 1;

        $this->assertLinkedThroughTheCms($this->requiredFiles($soap, $clientType, 419));
        $this->assertSame(1, $this->builds, 'the second list came from the cache');
        $this->assertSame(0, $this->isDirect()['5.mp4'], 'the CMS counts the file as it sends it');
    }

    #[DataProvider('playerProvider')]
    public function testCachedLinksAreSignedAgainToStorageFromV420(string $clientType, string $soap): void
    {
        $this->requiredFiles($soap, $clientType, 420);
        $this->replaceCachedLinks();
        $this->rows['5.mp4']->isDirect = 0;

        $this->assertLinkedToStorage($this->requiredFiles($soap, $clientType, 420));
        $this->assertSame(1, $this->builds, 'the second list came from the cache');
        $this->assertSame(1, $this->isDirect()['5.mp4'], 'the file is counted when the player says it has it');
    }

    #[DataProvider('playerProvider')]
    public function testAPlayerThatUpgradesToV420GetsStorageLinksWithoutWaitingForTheCache(
        string $clientType,
        string $soap
    ): void {
        $this->requiredFiles($soap, $clientType, 419);

        $this->assertLinkedToStorage($this->requiredFiles($soap, $clientType, 420));
        $this->assertSame(1, $this->isDirect()['5.mp4']);
        $this->assertSame(2, $this->builds);
    }

    #[DataProvider('playerProvider')]
    public function testAPlayerThatGoesBackBeforeV420GetsCmsLinksWithoutWaitingForTheCache(
        string $clientType,
        string $soap
    ): void {
        $this->requiredFiles($soap, $clientType, 420);

        $this->assertLinkedThroughTheCms($this->requiredFiles($soap, $clientType, 419));
        $this->assertSame(0, $this->isDirect()['5.mp4']);
        $this->assertSame(2, $this->builds);
    }

    #[DataProvider('playerProvider')]
    public function testAListCachedWithStorageLinksBeforeACmsUpdateIsNotReused(string $clientType, string $soap): void
    {
        // The link mode saved by a CMS version that sent these players to storage.
        $this->requiredFiles($soap, $clientType, 420);
        $this->replaceCachedLinks('http=1;local=0;cdn=0');

        $this->assertLinkedThroughTheCms($this->requiredFiles($soap, $clientType, 419));
        $this->assertSame(2, $this->builds);
    }

    #[DataProvider('playerProvider')]
    public function testNoLinksAreGivenWhenHttpDownloadsAreOff(string $clientType, string $soap): void
    {
        $this->sendFileMode = 'Off';

        foreach ([419, 420] as $clientCode) {
            $document = new \DOMDocument();
            $document->loadXML($this->requiredFiles($soap, $clientType, $clientCode));
            $files = $document->getElementsByTagName('file');

            $this->assertSame(count(self::FILES), $files->length);
            foreach ($files as $file) {
                $this->assertSame('xmds', $file->getAttribute('download'));
                $this->assertStringNotContainsString('://', $file->getAttribute('path'));
            }
            $this->assertSame([0], array_values(array_unique($this->isDirect())));
        }
    }

    #[DataProvider('widgetDataProvider')]
    public function testWidgetDataFilesAreLinkedLikeRequiredFiles(
        string $clientType,
        int $clientCode,
        bool $isStorageLink
    ): void {
        $response = json_decode($this->getData($clientType, $clientCode), true);

        $this->assertCount(1, $response['files']);
        $url = $response['files'][0]['path'];
        if ($isStorageLink) {
            $this->assertSame($this->storageUrl('5.mp4'), $url);
        } else {
            $this->assertCmsLink($url, '5.mp4');
        }
        $this->assertSame($isStorageLink ? 1 : 0, $this->isDirect()['5.mp4']);

        // The widget itself reads the file the player saved, so it is given a name and not a link.
        $this->assertSame('5.mp4', $response['files'][0]['saveAs']);
        $this->assertSame([['image' => '5.mp4']], $response['data']);
    }

    public static function widgetDataProvider(): array
    {
        return [
            'Tizen before v420' => ['sssp', 419, false],
            'webOS before v420' => ['lg', 419, false],
            'Tizen from v420' => ['sssp', 420, true],
            'webOS from v420' => ['lg', 420, true],
        ];
    }

    private function assertLinkedThroughTheCms(string $xml): void
    {
        foreach ($this->links($xml) as $saveAs => $url) {
            $this->assertCmsLink($url, $saveAs);
        }
    }

    private function assertLinkedToStorage(string $xml): void
    {
        foreach ($this->links($xml) as $saveAs => $url) {
            if ($saveAs === self::BUNDLE) {
                $this->assertCmsLink($url, $saveAs);
            } else {
                // The player uses the link exactly as it is signed.
                $this->assertSame($this->storageUrl($saveAs), $url);
            }
        }
    }

    private function assertCmsLink(string $url, string $saveAs): void
    {
        $this->assertTizenCanDownload($url, self::HOST, $saveAs, $saveAs);
        $this->assertStringContainsString('&displayId=7&' . self::FILES[$saveAs], $url);
    }

    /**
     * The link of every file the display needs, by the name the player saves it as.
     * @return array<string, string>
     */
    private function links(string $xml): array
    {
        $document = new \DOMDocument();
        $document->loadXML($xml);

        $links = [];
        foreach ($document->getElementsByTagName('file') as $file) {
            $this->assertSame('http', $file->getAttribute('download'), $file->getAttribute('saveAs'));
            $links[$file->getAttribute('saveAs')] = $file->getAttribute('path');
        }
        $this->assertEqualsCanonicalizing(array_keys(self::FILES), array_keys($links));
        return $links;
    }

    /**
     * @return array<string, int> whether each file was recorded as sent by the storage, by its name
     */
    private function isDirect(): array
    {
        return array_map(fn (RequiredFile $file) => $file->isDirect, $this->rows);
    }

    private function storageUrl(string $key): string
    {
        return 'https://storage.example.com/' . rawurlencode($key) . '?X-Amz-Credential=k%2Fs3&X-Amz-Signature=x';
    }

    /**
     * Makes the links in the cached list out of date, so a list read from the cache only passes with new links.
     */
    private function replaceCachedLinks(?string $linkMode = null): void
    {
        $item = $this->pool->getItem($this->display('sssp', 419)->getCacheKey() . '/requiredFiles');
        $this->assertTrue($item->isHit());

        $document = new \DOMDocument();
        $document->loadXML($item->get());
        foreach ($document->getElementsByTagName('file') as $file) {
            $file->setAttribute('path', 'https://old.example.com/' . rawurlencode($file->getAttribute('saveAs')));
        }
        if ($linkMode !== null) {
            $document->documentElement->setAttribute('linkMode', $linkMode);
        }
        $this->pool->save($item->set($document->saveXML()));
    }

    private function requiredFiles(string $soap, string $clientType, int $clientCode): string
    {
        $result = $this->soap($soap, $this->display($clientType, $clientCode))->RequiredFiles('key', 'hardware');
        $this->assertIsString($result, $result instanceof \SoapFault ? $result->getMessage() : '');
        return $result;
    }

    private function getData(string $clientType, int $clientCode): string
    {
        $widget = $this->createMock(Widget::class);
        $widget->type = 'dataset';
        $widget->widgetId = 4;
        $widgetFactory = $this->createMock(WidgetFactory::class);
        $widgetFactory->method('loadByWidgetId')->willReturn($widget);

        $provider = $this->createMock(WidgetDataProvider::class);
        $provider->method('getData')->willReturn([['image' => '[[mediaId=5]]']]);
        $provider->method('getMeta')->willReturn([]);
        $module = $this->createMock(Module::class);
        $module->method('isDataProviderExpected')->willReturn(true);
        $module->method('createDataProvider')->willReturn($provider);

        $cache = $this->getMockBuilder(WidgetDataProviderCache::class)
            ->setConstructorArgs([$this->pool])
            ->onlyMethods(['decorateWithCache', 'getCachedMediaIds'])->getMock();
        $cache->method('decorateWithCache')->willReturn(true);
        $cache->method('getCachedMediaIds')->willReturn([5]);
        $moduleFactory = $this->createMock(ModuleFactory::class);
        $moduleFactory->method('getByType')->willReturn($module);
        $moduleFactory->method('determineCacheKey')->willReturn('key');
        $moduleFactory->method('createWidgetDataProviderCache')->willReturn($cache);

        return $this->soap(Soap7::class, $this->display($clientType, $clientCode), [
            'widgetFactory' => $widgetFactory,
            'moduleFactory' => $moduleFactory,
        ])->GetData('key', 'hardware', 4);
    }

    private function display(string $clientType, int $clientCode): Display
    {
        $display = $this->getMockBuilder(Display::class)->disableOriginalConstructor()
            ->onlyMethods(['getSetting'])->getMock();
        $display->method('getSetting')->willReturnCallback(fn ($key, $default = null) => $default);
        $display->displayId = 7;
        $display->display = 'Lobby';
        $display->clientType = $clientType;
        $display->clientCode = $clientCode;
        $display->defaultLayoutId = 12;
        return $display;
    }

    /**
     * XMDS for an authorised display of a CMS that keeps its files in storage.
     * @param array<string, object> $properties
     */
    private function soap(string $class, Display $display, array $properties = []): Soap
    {
        $soap = $this->getMockBuilder($class)->disableOriginalConstructor()
            ->onlyMethods(['isValidServerKey', 'authDisplay', 'checkBandwidth'])->getMock();
        $soap->method('isValidServerKey')->willReturn(true);
        $soap->method('authDisplay')->willReturn(true);
        $soap->method('checkBandwidth')->willReturn(true);

        $storage = $this->createMock(LibraryStorageServiceInterface::class);
        $storage->method('hasLocalFiles')->willReturn(false);
        $storage->method('getDirectDownloadUrl')->willReturnCallback(fn ($key) => $this->storageUrl($key));
        $registry = $this->createMock(LibraryStorageRegistryInterface::class);
        $registry->method('get')->willReturn($storage);

        $moduleFactory = $this->createMock(ModuleFactory::class);
        $moduleFactory->method('getKeyedArrayOfModules')->willReturn([]);
        $scheduleFactory = $this->createMock(ScheduleFactory::class);
        $scheduleFactory->method('getForXmds')->willReturn([]);

        $properties += [
            'display' => $display,
            'pool' => $this->pool,
            'logProcessor' => $this->createMock(LogProcessor::class),
            'logService' => $this->createMock(LogServiceInterface::class),
            'sanitizerService' => new SanitizerService(),
            'configService' => $this->config(),
            'store' => $this->store(),
            'dispatcher' => $this->dispatcher(),
            'requiredFileFactory' => $this->requiredFileFactory(),
            'layoutFactory' => $this->layoutFactory(),
            'moduleFactory' => $moduleFactory,
            'scheduleFactory' => $scheduleFactory,
            'bandwidthFactory' => $this->createMock(BandwidthFactory::class),
            'libraryStorageService' => $storage,
            'libraryStorageRegistry' => $registry,
        ];
        foreach ($properties as $name => $value) {
            (new \ReflectionProperty(Soap::class, $name))->setValue($soap, $value);
        }
        return $soap;
    }

    private function config(): ConfigServiceInterface
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getApiKeyDetails')->willReturn(['encryptionKey' => 'secret']);
        $config->method('getSetting')->willReturnCallback(fn ($key, $default = null) => match ($key) {
            'CANONICAL_URL' => 'https://' . self::HOST,
            'SENDFILE_MODE' => $this->sendFileMode,
            'LIBRARY_LOCATION' => '/library/',
            default => $default,
        });
        return $config;
    }

    /**
     * A database where the display needs media 5 and has the requiredfile rows made so far.
     */
    private function store(): StorageServiceInterface
    {
        $media = [
            'path' => '5.mp4',
            'storedAs' => '5.mp4',
            'id' => 5,
            'mediaId' => 5,
            'displayMediaId' => 5,
            'MD5' => 'abc',
            'md5' => 'abc',
            'FileSize' => 10,
            'fileSize' => 10,
            'released' => 1,
            'storageEngine' => 's3',
        ];

        $connection = $this->createMock(\PDO::class);
        $connection->method('prepare')->willReturnCallback(function (string $sql) use ($media) {
            $statement = $this->createMock(\PDOStatement::class);
            $statement->method('fetchAll')->willReturn(str_contains($sql, 'DownloadOrder') ? [$media] : []);
            return $statement;
        });

        $store = $this->createMock(StorageServiceInterface::class);
        $store->method('getConnection')->willReturn($connection);
        $store->method('select')->willReturnCallback(fn (string $sql) => match (true) {
            str_contains($sql, '`display_media`') => [$media],
            str_contains($sql, '`isDirect`') => array_map(fn (RequiredFile $file) => [
                'itemId' => $file->itemId,
                'isDirect' => $file->isDirect,
                'complete' => 0,
                'bytesRequested' => 0,
            ], array_values(array_filter($this->rows, fn (RequiredFile $file) => $file->type === 'M'))),
            default => [],
        });
        $store->method('update')->willReturnCallback(function (string $sql, array $params) {
            if (str_contains($sql, 'SET `isDirect`')) {
                $this->assertStringContainsString('`itemId` IN (5)', $sql);
                $this->rows['5.mp4']->isDirect = $params['isDirect'];
            }
            return 1;
        });
        return $store;
    }

    private function dispatcher(): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('xmds.dependency.list', function (XmdsDependencyListEvent $event) {
            $this->builds++;
            $event->addDependency('font', 3, 'fonts/' . self::FONT, 10, 'abc', true, 1);
            $event->addDependency('fontCss', 1, 'fonts/fonts.css', 10, 'abc', true, 2);
            $event->addDependency('bundle', 1, self::BUNDLE, 10, 'abc', true, 3);
        });
        return $dispatcher;
    }

    private function layoutFactory(): LayoutFactory
    {
        $layout = $this->createMock(Layout::class);
        $layout->method('getXlfDetails')->willReturn(['size' => 10, 'md5' => 'abc']);
        $layout->layoutId = 12;
        $layout->modifiedDt = '2026-12-01 09:00:00';
        $layout->regions = [];
        $layout->drawers = [];

        $factory = $this->createMock(LayoutFactory::class);
        $factory->method('loadById')->willReturn($layout);
        $factory->method('buildXlfLocked')->willReturn($layout);
        return $factory;
    }

    /**
     * Keeps the row of each file, as the database would.
     */
    private function requiredFileFactory(): RequiredFileFactory
    {
        $row = function (string $type, $itemId, string $path): RequiredFile {
            if (!isset($this->rows[$path])) {
                $file = $this->getMockBuilder(RequiredFile::class)->disableOriginalConstructor()
                    ->onlyMethods(['save'])->getMock();
                $rfId = count($this->rows) + 1;
                $file->method('save')->willReturnCallback(function () use ($file, $rfId) {
                    $file->rfId = $rfId;
                    return $file;
                });
                $file->type = $type;
                $file->itemId = $itemId;
                $this->rows[$path] = $file;
            }
            return $this->rows[$path];
        };

        $factory = $this->createMock(RequiredFileFactory::class);
        $factory->method('createForGetDependency')->willReturnCallback(
            fn ($displayId, $fileType, $id, $realId, $path) => $row('P', $id, $path)
        );
        $factory->method('createForMedia')->willReturnCallback(
            fn ($displayId, $mediaId, $size, $path) => $row('M', $mediaId, $path)
        );
        $factory->method('createForLayout')->willReturnCallback(
            fn ($displayId, $layoutId, $size, $path) => $row('L', $layoutId, $path)
        );
        $data = $this->createMock(RequiredFile::class);
        $factory->method('getByDisplayAndWidget')->willReturn($data);
        return $factory;
    }
}
