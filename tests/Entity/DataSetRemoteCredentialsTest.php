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

namespace Xibo\Tests\Entity;

use PHPUnit\Framework\TestCase;
use Stash\Pool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Entity\DataSet;
use Xibo\Entity\Layout;
use Xibo\Entity\Playlist;
use Xibo\Entity\Region;
use Xibo\Entity\Widget;
use Xibo\Factory\DataSetColumnFactory;
use Xibo\Factory\DataSetFactory;
use Xibo\Factory\FontFactory;
use Xibo\Factory\LayoutFactory;
use Xibo\Factory\MediaFactory;
use Xibo\Factory\PermissionFactory;
use Xibo\Factory\WidgetDataFactory;
use Xibo\Helper\SanitizerService;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\DisplayNotifyServiceInterface;
use Xibo\Service\LibraryStorageServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\StorageServiceInterface;
use Xibo\Support\Exception\NotFoundException;

/**
 * The remote credentials of a DataSet are write only: they work inside the CMS but are never in its JSON.
 */
class DataSetRemoteCredentialsTest extends TestCase
{
    private const FIELDS = ['username', 'password', 'customHeaders'];

    public function testTheJsonSaysCredentialsAreSavedWithoutIncludingThem(): void
    {
        $dataSet = $this->dataSet();

        $this->assertCredentialsHidden($this->json($dataSet));
        $this->assertCredentialsHidden($this->json(clone $dataSet));
        $this->assertCredentialsHidden($dataSet->toArray());
        $this->assertSame('remote-user', $dataSet->username);
        $this->assertSame('remote-password', $dataSet->password);
        $this->assertSame('X-Key: remote-key', $dataSet->customHeaders);
    }

    /**
     * @dataProvider flags
     */
    public function testTheFlagsFollowTheSavedValues(array $values, bool $hasRemoteAuth, bool $hasCustomHeaders): void
    {
        $json = $this->json($this->dataSet($values));

        $this->assertSame($hasRemoteAuth, $json['hasRemoteAuth']);
        $this->assertSame($hasCustomHeaders, $json['hasCustomHeaders']);
    }

    public static function flags(): array
    {
        $none = ['username' => null, 'password' => null, 'customHeaders' => null];

        return [
            'nothing saved' => [$none, false, false],
            'empty strings' => [['username' => '', 'password' => '', 'customHeaders' => ''], false, false],
            'username only' => [['username' => 'u'] + $none, true, false],
            'password only' => [['password' => '0'] + $none, true, false],
            'custom headers only' => [['customHeaders' => 'X-Key: k'] + $none, false, true],
        ];
    }

    public function testALayoutExportLeavesThemOut(): void
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'xibo-export-test-');
        $storage = $this->createMock(LibraryStorageServiceInterface::class);
        $storage->method('downloadToTemp')->willThrowException(new NotFoundException());
        $layoutFactory = $this->createMock(LayoutFactory::class);
        $layoutFactory->method('getThumbnailStorage')->willReturn($storage);
        $mediaFactory = $this->createMock(MediaFactory::class);
        $mediaFactory->method('getByLayoutId')->willReturn([]);

        $playlist = $this->createMock(Playlist::class);
        $playlist->widgets = [$this->widget('dataset')];
        $region = $this->createMock(Region::class);
        $region->regionId = 3;
        $region->name = 'main';
        $region->method('getPlaylist')->willReturn($playlist);

        $layout = (new \ReflectionClass(Layout::class))->newInstanceWithoutConstructor();
        $dependencies = [
            'mediaFactory' => $mediaFactory,
            'layoutFactory' => $layoutFactory,
            'fontFactory' => $this->createMock(FontFactory::class),
            'libraryStorageService' => $storage,
            'log' => $this->createMock(LogServiceInterface::class),
            'loaded' => true,
        ];
        foreach ($dependencies as $name => $value) {
            (new \ReflectionProperty(Layout::class, $name))->setValue($layout, $value);
        }
        $layout->layoutId = 1;
        $layout->campaignId = 2;
        $layout->regions = [$region];

        try {
            $layout->toZip($this->dataSetFactory(), $this->createMock(WidgetDataFactory::class), $zipPath);

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($zipPath));
            $dataSets = json_decode($zip->getFromName('dataSet.json'), true);
            $zip->close();
        } finally {
            @unlink($zipPath);
        }

        $this->assertCount(1, $dataSets);
        $this->assertCredentialsHidden($dataSets[0]);
    }

    public function testANestedPlaylistExportLeavesThemOut(): void
    {
        $playlist = (new \ReflectionClass(Playlist::class))->newInstanceWithoutConstructor();
        $mappings = $definitions = $dataSetIds = $dataSets = [];
        $count = 1;

        $playlist->generatePlaylistMapping(
            [$this->widget('datasetview')],
            1,
            $mappings,
            $count,
            $definitions,
            $dataSetIds,
            $dataSets,
            $this->dataSetFactory(),
            false
        );

        $this->assertCount(1, $dataSets);
        $this->assertCredentialsHidden($this->json($dataSets[0]));
    }

    private function assertCredentialsHidden(array $json): void
    {
        foreach (self::FIELDS as $field) {
            $this->assertArrayNotHasKey($field, $json);
        }
        $this->assertStringNotContainsString('remote-', json_encode($json));
        $this->assertSame('https://api.example.com/prices', $json['uri']);
        $this->assertTrue($json['hasRemoteAuth']);
        $this->assertTrue($json['hasCustomHeaders']);
    }

    private function json(DataSet $dataSet): array
    {
        return json_decode(json_encode($dataSet), true);
    }

    private function widget(string $type): Widget
    {
        $widget = $this->createMock(Widget::class);
        $widget->type = $type;
        $widget->widgetOptions = [];
        $widget->method('getOptionValue')->willReturn(9);

        return $widget;
    }

    private function dataSetFactory(): DataSetFactory
    {
        $factory = $this->createMock(DataSetFactory::class);
        $factory->method('getById')->with(9)->willReturn($this->dataSet());

        return $factory;
    }

    private function dataSet(array $values = []): DataSet
    {
        $dataSet = new DataSet(
            $this->createMock(StorageServiceInterface::class),
            $this->createMock(LogServiceInterface::class),
            new EventDispatcher(),
            new SanitizerService(),
            $this->createMock(ConfigServiceInterface::class),
            new Pool(),
            $this->createMock(DataSetFactory::class),
            $this->createMock(DataSetColumnFactory::class),
            $this->createMock(PermissionFactory::class),
            $this->createMock(DisplayNotifyServiceInterface::class)
        );

        return $dataSet->hydrate($values + [
            'dataSetId' => 9,
            'dataSet' => 'Prices',
            'isRemote' => 1,
            'uri' => 'https://api.example.com/prices',
            'authentication' => 'basic',
            'username' => 'remote-user',
            'password' => 'remote-password',
            'customHeaders' => 'X-Key: remote-key',
        ]);
    }
}
