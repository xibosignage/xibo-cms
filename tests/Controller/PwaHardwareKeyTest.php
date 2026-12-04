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

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest as PsrServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Xibo\Controller\Pwa;
use Xibo\Entity\Display;
use Xibo\Factory\DisplayFactory;
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\LogServiceInterface;
use Xibo\Support\Exception\AccessDeniedException;
use Xibo\Support\Exception\NotFoundException;

/**
 * /pwa/getResource and /pwa/getData refuse a request without a hardware key with a 404.
 */
class PwaHardwareKeyTest extends TestCase
{
    private function call(string $method, array $query, DisplayFactory $displayFactory): void
    {
        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));
        $base->method('getSanitizer')->willReturn(new SanitizerService());

        $controller = new Pwa($displayFactory, $this->createMock(ContainerInterface::class));
        $controller->useBaseDependenciesService($base);

        $controller->$method(
            new ServerRequest((new PsrServerRequest('GET', '/pwa/' . $method))->withQueryParams($query)),
            new Response(new PsrResponse(), new HttpFactory())
        );
    }

    public static function requests(): array
    {
        return [
            'getResource, no key' => ['getResource', ['v' => 7, 'layoutId' => 6, 'regionId' => 1, 'mediaId' => 1]],
            'getResource, empty key' => ['getResource', ['v' => 7, 'hardwareKey' => '', 'layoutId' => 6]],
            'getData, no key' => ['getData', ['v' => 7, 'widgetId' => 7]],
            'getData, empty key' => ['getData', ['v' => 7, 'hardwareKey' => '', 'widgetId' => 7]],
        ];
    }

    #[DataProvider('requests')]
    public function testAMissingHardwareKeyIsNotFound(string $method, array $query)
    {
        $displayFactory = $this->createMock(DisplayFactory::class);
        // A missing key is passed on as '', for which getByLicence() throws its own 404.
        $displayFactory->expects($this->once())->method('getByLicence')->with('')
            ->willThrowException(new NotFoundException('Hardware key cannot be empty'));

        $this->expectException(NotFoundException::class);
        $this->call($method, $query, $displayFactory);
    }

    public function testAKnownKeyIsStillLookedUp()
    {
        $display = $this->createMock(Display::class);
        $display->method('isPwa')->willReturn(false);
        $displayFactory = $this->createMock(DisplayFactory::class);
        $displayFactory->expects($this->once())->method('getByLicence')->with('abc')->willReturn($display);

        $this->expectException(AccessDeniedException::class);
        $this->call('getData', ['v' => 7, 'hardwareKey' => 'abc', 'widgetId' => 7], $displayFactory);
    }
}
