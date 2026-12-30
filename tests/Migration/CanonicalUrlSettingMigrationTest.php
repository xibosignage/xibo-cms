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

namespace Xibo\Tests\Migration;

use Phinx\Db\Adapter\AdapterInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The CMS Address for Displays setting has to be there, empty and editable, after an upgrade, and an upgrade must never
 * change an address someone has already set.
 */
class CanonicalUrlSettingMigrationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../db/migrations/20261125120000_add_canonical_url_setting_migration.php';
        require_once __DIR__ . '/../../db/migrations/20261208120000_unlock_canonical_url_setting_migration.php';
    }

    public function testAnUpgradeAddsAnEmptySettingAdministratorsCanChange(): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('fetchRow')->willReturn(false);
        $adapter->expects($this->once())->method('bulkinsert')->willReturnCallback(
            function ($table, array $rows): void {
                $this->assertSame([[
                    'setting' => 'CANONICAL_URL',
                    'value' => '',
                    'userSee' => 1,
                    'userChange' => 1,
                ]], $rows);
            }
        );

        $this->add($adapter);
    }

    public function testAnAddressAlreadySetIsKept(): void
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('fetchRow')->willReturn(['setting' => 'CANONICAL_URL']);
        $adapter->expects($this->never())->method('bulkinsert');
        $adapter->expects($this->never())->method('execute');

        $this->add($adapter);
    }

    /** Saving Settings before the upgrade finished made the row locked, so the field stayed disabled for good. */
    public function testALockedSettingIsUnlockedWithoutChangingItsAddress(): void
    {
        $executed = [];
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('execute')->willReturnCallback(function (string $sql) use (&$executed): int {
            $executed[] = $sql;
            return 1;
        });

        $migration = new \UnlockCanonicalUrlSettingMigration('test', 20261208120000, null, new BufferedOutput());
        $migration->setAdapter($adapter);
        $migration->up();

        $this->assertSame(
            ['UPDATE `setting` SET `userSee` = 1, `userChange` = 1 WHERE `setting` = \'CANONICAL_URL\''],
            $executed
        );
    }

    private function add(AdapterInterface $adapter): void
    {
        $migration = new \AddCanonicalUrlSettingMigration('test', 20261125120000, null, new BufferedOutput());
        $migration->setAdapter($adapter);
        $migration->up();
    }
}
