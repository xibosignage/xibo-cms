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
use Xibo\Helper\LinkSigner;
use Xibo\Helper\SanitizerService;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LibraryStorageRegistryInterface;
use Xibo\Service\LibraryStorageServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\StorageServiceInterface;
use Xibo\Widget\Provider\DataProvider;
use Xibo\Widget\Render\WidgetDataProviderCache;
use Xibo\Xmds\LogProcessor;
use Xibo\Xmds\PlayerFileLink;
use Xibo\Xmds\Soap;
use Xibo\Xmds\Soap7;

/**
 * A CMS a display can collect from with the real XMDS classes, and the links it is given.
 */
trait CollectsLinksTrait
{
    /** What each file's xmds.php link asks for, by the name the player saves it as. */
    private static array $files = [
        'Railway.ttf' => 'type=P&itemId=3&fileType=font&',
        'fonts.css' => 'type=P&itemId=1&fileType=fontCss&',
        'bundle.min.js' => 'type=P&itemId=1&fileType=bundle&',
        '5.mp4' => 'type=M&itemId=5&',
        '12.xlf' => 'type=L&itemId=12&',
    ];

    /** The CMS settings, which a test may change between two collections. */
    private string $canonicalUrl = '';
    private string $cdnUrl = '';
    private bool $isInStorage = false;

    /** Whether media 5 is still in the local library, waiting to be copied to storage. */
    private bool $isMediaWaiting = false;

    private EventDispatcher $dispatcher;
    private Pool $pool;

    /** @var array<string, RequiredFile> the display's requiredfile rows, by the name of the file */
    private array $rows = [];

    /** @var int how many times the list of files was built, rather than read from the cache */
    private int $builds = 0;

    private array $server = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->pool = new Pool(new Ephemeral());
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addListener('xmds.dependency.list', function (XmdsDependencyListEvent $event) {
            $this->builds++;
            $event->addDependency('font', 3, 'fonts/Railway.ttf', 10, 'abc', true, 1);
            $event->addDependency('fontCss', 1, 'fonts/fonts.css', 10, 'abc', true, 2);
            $event->addDependency('bundle', 1, 'bundle.min.js', 10, 'abc', true, 3);
        });
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    /**
     * The address the player uses for this CMS, and the entry point it calls there.
     */
    private function connectOn(string $address, string $entryPoint = '/xmds.php'): void
    {
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        $_SERVER['HTTPS'] = parse_url($address, PHP_URL_SCHEME) === 'https' ? 'on' : 'off';
        $_SERVER['HTTP_HOST'] = parse_url($address, PHP_URL_HOST);
        $_SERVER['SCRIPT_NAME'] = parse_url($address, PHP_URL_PATH) . $entryPoint;
        $_SERVER['REQUEST_URI'] = $_SERVER['SCRIPT_NAME'];
    }

    private function display(string $clientType, mixed $clientCode): Display
    {
        $display = $this->getMockBuilder(Display::class)->disableOriginalConstructor()
            ->onlyMethods(['getSetting'])->getMock();
        $display->method('getSetting')->willReturnCallback(fn ($key, $default = null) => $default);
        $display->displayId = 7;
        $display->display = 'Lobby';
        $display->license = 'hardware';
        $display->clientType = $clientType;
        $display->clientCode = $clientCode;
        $display->defaultLayoutId = 12;
        return $display;
    }

    /**
     * The link of every file in RequiredFiles, by the name the player saves it as.
     * @return array<string, string>
     */
    private function collect(Display $display, string $soap = Soap7::class): array
    {
        $result = $this->soap($soap, $display)->RequiredFiles('key', 'hardware');
        $this->assertIsString($result, $result instanceof \SoapFault ? $result->getMessage() : '');

        $document = new \DOMDocument();
        $document->loadXML($result);
        $links = [];
        foreach ($document->getElementsByTagName('file') as $file) {
            $links[$file->getAttribute('saveAs')] = $file->getAttribute('path');
        }
        $this->assertEqualsCanonicalizing(array_keys(self::$files), array_keys($links));
        return $links;
    }

    /**
     * How a link reaches the file and the address in it, such as "cdn https://acme.displays.cloud". The link inside a
     * CDN link is the one the CDN asks the CMS for, so it has to be a link the CMS accepts on that address.
     */
    private function route(string $url, string $saveAs): string
    {
        if (str_starts_with($url, 'https://storage.example.com/')) {
            return 'storage';
        }

        $route = 'cms';
        $cdn = 'https://cdn.example.com/index.php?dl=';
        if (str_starts_with($url, $cdn)) {
            $route = 'cdn';
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $this->assertSame(['dl'], array_keys($query), 'the whole link is inside the CDN link');
            $url = $query['dl'];
        }

        [$address, $request] = explode('/xmds.php?', $url, 2) + [1 => ''];
        parse_str($request, $query);
        $this->assertSame($saveAs, $query['file'] ?? null);
        $this->assertStringContainsString('&displayId=7&' . (self::$files[$saveAs] ?? ''), $request);
        $this->assertTrue(
            LinkSigner::isValidXmdsLink([parse_url($address, PHP_URL_HOST)], $query, 'secret'),
            $saveAs . ' is signed for the address it is on'
        );
        return $route . ' ' . $address;
    }

    /**
     * @param array<string, string> $links
     * @return array<string, string> the route of each link
     */
    private function routes(array $links): array
    {
        return array_combine(
            array_keys($links),
            array_map(fn ($url, $saveAs) => $this->route($url, $saveAs), $links, array_keys($links))
        );
    }

    /**
     * Asserts every file in RequiredFiles is given on the same route, apart from any in $except.
     * @param array<string, string> $except
     */
    private function assertEveryLinkIs(string $route, array $links, array $except = [], string $message = ''): void
    {
        $expected = $except + array_fill_keys(array_keys(self::$files), $route);
        $this->assertEquals($expected, $this->routes($links), $message);
    }

    /**
     * XMDS for an authorised display.
     * @param array<string, object> $properties
     */
    private function soap(string $class, Display $display, array $properties = []): Soap
    {
        $soap = $this->getMockBuilder($class)->disableOriginalConstructor()
            ->onlyMethods(['isValidServerKey', 'authDisplay', 'checkBandwidth'])->getMock();
        $soap->method('isValidServerKey')->willReturn(true);
        $soap->method('authDisplay')->willReturn(true);
        $soap->method('checkBandwidth')->willReturn(true);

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
            'dispatcher' => $this->dispatcher,
            'requiredFileFactory' => $this->requiredFileFactory(),
            'layoutFactory' => $this->layoutFactory(),
            'moduleFactory' => $moduleFactory,
            'scheduleFactory' => $scheduleFactory,
            'bandwidthFactory' => $this->createMock(BandwidthFactory::class),
            'libraryStorageService' => $this->storage($this->isInStorage),
            'libraryStorageRegistry' => $this->registry(),
        ];
        foreach ($properties as $name => $value) {
            (new \ReflectionProperty(Soap::class, $name))->setValue($soap, $value);
        }
        return $soap;
    }

    /**
     * The link maker XMDS gives to the widgets of a display.
     */
    private function playerFileLink(Display $display): PlayerFileLink
    {
        return (new \ReflectionMethod(Soap::class, 'getPlayerFileLink'))->invoke($this->soap(Soap7::class, $display));
    }

    /**
     * GetData for a widget that shows media 5.
     * @return array{data: array, files: array}
     */
    private function getData(Display $display): array
    {
        $widget = $this->createMock(Widget::class);
        $widget->type = 'dataset';
        $widget->widgetId = 4;
        $widgetFactory = $this->createMock(WidgetFactory::class);
        $widgetFactory->method('loadByWidgetId')->willReturn($widget);

        $provider = $this->createMock(DataProvider::class);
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

        return json_decode($this->soap(Soap7::class, $display, [
            'widgetFactory' => $widgetFactory,
            'moduleFactory' => $moduleFactory,
        ])->GetData('key', 'hardware', 4), true);
    }

    private function config(): ConfigServiceInterface
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getApiKeyDetails')->willReturn(['encryptionKey' => 'secret']);
        $config->method('getSetting')->willReturnCallback(fn ($key, $default = null) => match ($key) {
            'CANONICAL_URL' => $this->canonicalUrl,
            'CDN_URL' => $this->cdnUrl,
            'SENDFILE_MODE' => 'Apache',
            'LIBRARY_LOCATION' => '/library/',
            default => $default,
        });
        return $config;
    }

    private function storage(bool $isRemote): LibraryStorageServiceInterface
    {
        $storage = $this->createMock(LibraryStorageServiceInterface::class);
        $storage->method('hasLocalFiles')->willReturn(!$isRemote);
        $storage->method('getDirectDownloadUrl')->willReturnCallback(
            fn ($key) => $isRemote ? 'https://storage.example.com/' . $key . '?X-Amz-Signature=x' : null
        );
        return $storage;
    }

    private function registry(): LibraryStorageRegistryInterface
    {
        $registry = $this->createMock(LibraryStorageRegistryInterface::class);
        $registry->method('get')->willReturnCallback(
            fn ($asset, $storageEngine = null) => $this->storage($this->isInStorage && $storageEngine !== 'local')
        );
        $registry->method('hasFilesToMove')->willReturnCallback(fn () => $this->isMediaWaiting);
        return $registry;
    }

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
            'storageEngine' => $this->isInStorage && !$this->isMediaWaiting ? 's3' : 'local',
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
            str_contains($sql, '`storageEngine` = :local') => $this->isMediaWaiting ? [$media] : [],
            default => [],
        });
        return $store;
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

    private function requiredFileFactory(): RequiredFileFactory
    {
        $row = function (string $type, $itemId, string $path): RequiredFile {
            if (!isset($this->rows[$path])) {
                $file = $this->getMockBuilder(RequiredFile::class)->disableOriginalConstructor()
                    ->onlyMethods(['save'])->getMock();
                $file->method('save')->willReturnSelf();
                $file->rfId = count($this->rows) + 1;
                $file->type = $type;
                $file->itemId = $itemId;
                $file->realId = $itemId;
                $file->path = $path;
                $this->rows[$path] = $file;
            }
            return $this->rows[$path];
        };

        $factory = $this->createMock(RequiredFileFactory::class);
        $factory->method('createForGetDependency')->willReturnCallback(
            fn ($displayId, $fileType, $id, $realId, $path) => $row('P', $realId, $path)
        );
        $factory->method('createForMedia')->willReturnCallback(
            fn ($displayId, $mediaId, $size, $path) => $row('M', $mediaId, $path)
        );
        $factory->method('createForLayout')->willReturnCallback(
            fn ($displayId, $layoutId, $size, $path) => $row('L', $layoutId, $path)
        );
        $factory->method('getByDisplayAndDependencyPath')->willReturnCallback(
            fn ($displayId, $path) => $this->rows[$path]
        );
        $factory->method('getByDisplayAndWidget')->willReturn($this->createMock(RequiredFile::class));
        return $factory;
    }
}
