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


namespace Xibo\Tests\Factory;

use PHPUnit\Framework\TestCase;
use Xibo\Factory\DisplayFactory;
use Xibo\Service\BaseDependenciesService;
use Xibo\Storage\PdoStorageService;

class DisplayFactoryCountLicensedTest extends TestCase
{
    private string $sql = '';

    public function testEveryAuthorisedDisplayOfAnyTypeIsCounted(): void
    {
        $this->assertSame(7, $this->factory([['CountLicensed' => '7']])->countLicensed());
        $this->assertSame(
            'SELECT COUNT(DisplayID) AS CountLicensed FROM `display` WHERE licensed = 1',
            trim(preg_replace('/\s+/', ' ', $this->sql))
        );
    }

    public function testNoRowsCountsZero(): void
    {
        $this->assertSame(0, $this->factory([])->countLicensed());
    }

    private function factory(array $rows): DisplayFactory
    {
        $store = $this->createMock(PdoStorageService::class);
        $store->method('select')->willReturnCallback(function (string $sql) use ($rows) {
            $this->sql = $sql;
            return $rows;
        });

        $dependencies = new BaseDependenciesService();
        $dependencies->setStore($store);

        $factory = $this->getMockBuilder(DisplayFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $factory->useBaseDependenciesService($dependencies);

        return $factory;
    }
}
