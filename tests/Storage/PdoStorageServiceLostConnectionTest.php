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

namespace Xibo\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\PdoStorageService;

/**
 * A connection the server has closed is reconnected: "server has gone away" (2006) and, from MySQL 8.0.24,
 * "disconnected because of inactivity" (4031). Any other error is passed on.
 */
class PdoStorageServiceLostConnectionTest extends TestCase
{
    public static function errorCodes(): array
    {
        return [
            'gone away' => [2006, true],
            'inactivity' => [4031, true],
            'gone away as a string' => ['2006', true],
            'inactivity as a string' => ['4031', true],
            'syntax error' => [1064, false],
            'SQLSTATE without a driver code' => ['HY000', false],
        ];
    }

    #[DataProvider('errorCodes')]
    public function testLostConnectionCodes(int|string $errorCode, bool $expected): void
    {
        $store = new PdoStorageService($this->createMock(LogServiceInterface::class));
        $method = new \ReflectionMethod(PdoStorageService::class, 'isLostConnection');

        $this->assertSame($expected, $method->invoke($store, $errorCode));
    }
}
