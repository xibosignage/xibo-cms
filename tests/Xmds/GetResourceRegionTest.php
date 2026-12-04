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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Entity\Display;
use Xibo\Entity\Module;
use Xibo\Entity\Region;
use Xibo\Entity\RequiredFile;
use Xibo\Entity\Widget;
use Xibo\Factory\ModuleFactory;
use Xibo\Factory\RegionFactory;
use Xibo\Factory\RequiredFileFactory;
use Xibo\Factory\WidgetFactory;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Support\Exception\NotFoundException;
use Xibo\Support\Sanitizer\SanitizerInterface;
use Xibo\Widget\Render\WidgetHtmlRenderer;
use Xibo\Xmds\LogProcessor;
use Xibo\Xmds\Soap;
use Xibo\Xmds\Soap7;

/**
 * GetResource renders a widget in the widget's own region, whatever regionId the player sends.
 */
class GetResourceRegionTest extends TestCase
{
    private RegionFactory&MockObject $regionFactory;
    private LogServiceInterface&MockObject $log;

    /** The region and widgets GetResource rendered. */
    private ?Region $renderedRegion = null;
    private array $renderedWidgets = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->regionFactory = $this->createMock(RegionFactory::class);
        $this->log = $this->createMock(LogServiceInterface::class);
    }

    public function testRendersInTheWidgetsRegion(): void
    {
        $widget = $this->widget(10, 100);
        $ownRegion = $this->region(1, 'zone');
        $this->regionFactory->method('getByWidgetPlaylistId')->with(100)->willReturn([$ownRegion]);
        $this->regionFactory->expects($this->never())->method('getById');
        $this->log->expects($this->never())->method('info');

        $this->getResource($widget, '1');

        $this->assertSame($ownRegion, $this->renderedRegion);
        $this->assertSame([$widget], $this->renderedWidgets);
    }

    public function testIgnoresARegionThatDoesNotHoldTheWidget(): void
    {
        // Region 99 is a canvas on another layout. It must not be loaded or rendered.
        $widget = $this->widget(10, 100);
        $ownRegion = $this->region(1, 'zone');
        $this->regionFactory->method('getByWidgetPlaylistId')->with(100)->willReturn([$ownRegion]);
        $this->regionFactory->expects($this->never())->method('getById');
        $this->log->expects($this->once())->method('info')
            ->with($this->stringContains('regionId 99 does not hold widgetId 10'));

        $this->getResource($widget, '99');

        $this->assertSame($ownRegion, $this->renderedRegion);
        $this->assertSame([$widget], $this->renderedWidgets);
    }

    public function testUsesTheWidgetsRegionWhenNoRegionIsSent(): void
    {
        $widget = $this->widget(10, 100);
        $ownRegion = $this->region(1, 'zone');
        $this->regionFactory->method('getByWidgetPlaylistId')->willReturn([$ownRegion]);

        $this->assertSame($ownRegion, $this->getResourceRegion($widget, null));
    }

    public function testPicksTheRequestedRegionForASubPlaylistWidget(): void
    {
        // A sub-playlist used in two regions: the player's regionId picks between them.
        $widget = $this->widget(20, 200);
        $first = $this->region(3, 'playlist');
        $second = $this->region(4, 'playlist');
        $this->regionFactory->method('getByWidgetPlaylistId')->with(200)->willReturn([$first, $second]);
        $this->log->expects($this->never())->method('info');

        $this->assertSame($second, $this->getResourceRegion($widget, '4'));
    }

    public function testFallsBackToTheFirstRegionForASubPlaylistWidget(): void
    {
        $widget = $this->widget(20, 200);
        $first = $this->region(3, 'playlist');
        $second = $this->region(4, 'playlist');
        $this->regionFactory->method('getByWidgetPlaylistId')->willReturn([$first, $second]);
        $this->log->expects($this->once())->method('info');

        $this->assertSame($first, $this->getResourceRegion($widget, '99'));
    }

    public function testWidgetWithoutARegionIsNotFound(): void
    {
        $this->regionFactory->method('getByWidgetPlaylistId')->willReturn([]);

        $this->expectException(NotFoundException::class);

        $this->getResourceRegion($this->widget(30, 300), '1');
    }

    /**
     * Call GetResource (XMDS v7) for this widget, stopping once it has rendered.
     */
    private function getResource(Widget $widget, string $regionId): void
    {
        $soap = $this->soap([
            'serverKey' => 'key',
            'hardwareKey' => 'hardware',
            'regionId' => $regionId,
            'mediaId' => (string)$widget->widgetId,
        ]);

        $requiredFileFactory = $this->createMock(RequiredFileFactory::class);
        $requiredFileFactory->method('getByDisplayAndWidget')
            ->willReturn($this->getMockBuilder(RequiredFile::class)->disableOriginalConstructor()->getMock());

        $widgetFactory = $this->createMock(WidgetFactory::class);
        $widgetFactory->method('loadByWidgetId')->willReturn($widget);
        $widgetFactory->method('getTemplatesForWidgets')->willReturn([]);

        $renderer = $this->createMock(WidgetHtmlRenderer::class);
        $renderer->method('renderOrCache')->willReturnCallback(function ($region, $widgets) {
            $this->renderedRegion = $region;
            $this->renderedWidgets = $widgets;
            throw new \SoapFault('Receiver', 'Rendered');
        });

        $moduleFactory = $this->createMock(ModuleFactory::class);
        $moduleFactory->method('getByType')
            ->willReturn($this->getMockBuilder(Module::class)->disableOriginalConstructor()->getMock());
        $moduleFactory->method('createWidgetHtmlRenderer')->willReturn($renderer);

        \Closure::bind(function () use ($requiredFileFactory, $widgetFactory, $moduleFactory) {
            $this->requiredFileFactory = $requiredFileFactory;
            $this->widgetFactory = $widgetFactory;
            $this->moduleFactory = $moduleFactory;
        }, $soap, Soap::class)();

        try {
            $soap->GetResource('key', 'hardware', 0, $regionId, (string)$widget->widgetId);
            $this->fail('GetResource did not render');
        } catch (\SoapFault $fault) {
            $this->assertSame('Rendered', $fault->getMessage());
        }
    }

    private function getResourceRegion(Widget $widget, ?string $regionId): Region
    {
        $soap = $this->soap([]);

        return \Closure::bind(
            fn () => $this->getResourceRegion($widget, $regionId),
            $soap,
            Soap::class
        )();
    }

    /**
     * A Soap object for an authorised display within its bandwidth limit.
     */
    private function soap(array $params): Soap7
    {
        $sanitizer = $this->createMock(SanitizerInterface::class);
        $sanitizer->method('getString')->willReturnCallback(fn ($key) => $params[$key] ?? null);

        $soap = $this->getMockBuilder(Soap7::class)->disableOriginalConstructor()
            ->onlyMethods(['getSanitizer', 'getConfig', 'isValidServerKey', 'authDisplay', 'checkBandwidth', 'getLog'])
            ->getMock();
        $soap->method('getSanitizer')->willReturn($sanitizer);
        $soap->method('getConfig')->willReturn($this->createMock(ConfigServiceInterface::class));
        $soap->method('isValidServerKey')->willReturn(true);
        $soap->method('authDisplay')->willReturn(true);
        $soap->method('checkBandwidth')->willReturn(true);
        $soap->method('getLog')->willReturn($this->log);

        $display = $this->getMockBuilder(Display::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $display->displayId = 7;

        $regionFactory = $this->regionFactory;
        \Closure::bind(function () use ($display, $regionFactory) {
            $this->logProcessor = (new \ReflectionClass(LogProcessor::class))->newInstanceWithoutConstructor();
            $this->display = $display;
            $this->dispatcher = new EventDispatcher();
            $this->regionFactory = $regionFactory;
        }, $soap, Soap::class)();

        return $soap;
    }

    private function widget(int $widgetId, int $playlistId): Widget
    {
        $widget = $this->getMockBuilder(Widget::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $widget->widgetId = $widgetId;
        $widget->playlistId = $playlistId;
        $widget->type = 'text';

        return $widget;
    }

    private function region(int $regionId, string $type): Region
    {
        $region = $this->getMockBuilder(Region::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $region->regionId = $regionId;
        $region->type = $type;

        return $region;
    }
}
