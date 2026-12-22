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

namespace Xibo\Tests\Helper;

use PHPUnit\Framework\TestCase;
use Xibo\Helper\DatabaseLogHandler;

/**
 * The log tidy reports how many rows it deleted, and a failure is passed on with the log connection dropped, so the
 * next log write opens a new one.
 */
class DatabaseLogHandlerTidyLogsTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->setStatic('pdo', null);
        $this->setStatic('statement', null);
    }

    private function setStatic(string $name, $value): void
    {
        (new \ReflectionProperty(DatabaseLogHandler::class, $name))->setValue(null, $value);
    }

    private function getStatic(string $name)
    {
        return (new \ReflectionProperty(DatabaseLogHandler::class, $name))->getValue();
    }

    private function connectionWith(\PDOStatement $delete): \PDO
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('prepare')->willReturn($delete);

        return $pdo;
    }

    public function testItReturnsTheRowsDeletedAcrossBatches(): void
    {
        $delete = $this->createMock(\PDOStatement::class);
        $delete->expects($this->exactly(3))->method('execute')->with(['maxage' => '2026-01-01 00:00:00']);
        $delete->method('rowCount')->willReturnOnConsecutiveCalls(10000, 5, 0);
        $this->setStatic('pdo', $this->connectionWith($delete));

        $this->assertSame(10005, DatabaseLogHandler::tidyLogs('2026-01-01 00:00:00'));
    }

    public function testAFailureDropsTheConnectionAndIsPassedOn(): void
    {
        $failure = new \PDOException('disconnected because of inactivity');
        $failure->errorInfo = ['HY000', 4031, 'disconnected because of inactivity'];

        $delete = $this->createMock(\PDOStatement::class);
        $delete->method('execute')->willThrowException($failure);
        $this->setStatic('pdo', $this->connectionWith($delete));
        $this->setStatic('statement', $this->createMock(\PDOStatement::class));

        try {
            DatabaseLogHandler::tidyLogs('2026-01-01 00:00:00');
            $this->fail('the failure must be passed on');
        } catch (\PDOException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertNull($this->getStatic('pdo'));
        $this->assertNull($this->getStatic('statement'));
    }
}
