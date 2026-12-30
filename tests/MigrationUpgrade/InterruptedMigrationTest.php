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

namespace Xibo\Tests\MigrationUpgrade;

/**
 * A CMS where the 2026.12.58 upgrade failed half way is repaired by the next one (#2436).
 */
class InterruptedMigrationTest extends UpgradeTestCase
{
    public function testRepairsACmsWhereTheMigrationFailed(): void
    {
        $this->leaveTableWithoutKeys();

        $this->migrate();

        $this->assertRepaired();
    }

    // The failed migration ran again, found the table, skipped it and was marked done.
    public function testRepairsACmsWhereTheRetryHidTheFailure(): void
    {
        $this->leaveTableWithoutKeys();
        $this->db->exec('
            INSERT INTO `phinxlog` (`version`, `migration_name`, `start_time`, `end_time`)
            VALUES (20261209120000, \'AddOauthClientUserRevokedMigration\', NOW(), NOW())
        ');

        $this->migrate();

        $this->assertRepaired();
    }

    /**
     * The table as the failed migration left it, with a row for a known application and user, and one each for an
     * application and a user deleted since.
     */
    private function leaveTableWithoutKeys(): void
    {
        $this->convert(self::OAUTH_TABLES, 'utf8mb3', 'utf8mb3_general_ci');
        $this->db->exec('
            INSERT INTO `oauth_clients` (`id`, `secret`, `name`, `userId`, `authCode`, `clientCredentials`)
            VALUES (\'known\', \'secret\', \'Known\', 1, 1, 0)
        ');
        $this->db->exec('
            CREATE TABLE `oauth_client_user_revoked` (
                `clientId` VARCHAR(254) NOT NULL,
                `userId` INT NOT NULL,
                `revokedAt` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`clientId`, `userId`)
            ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
        ');
        $this->db->exec('
            INSERT INTO `oauth_client_user_revoked`
            VALUES (\'known\', 1, 100), (\'deleted\', 1, 100), (\'known\', 999999, 100)
        ');
    }

    private function assertRepaired(): void
    {
        $this->assertUpgraded();
        $this->assertSame(
            [['clientId' => 'known', 'userId' => 1, 'revokedAt' => 100]],
            $this->db->query('SELECT * FROM `oauth_client_user_revoked`')->fetchAll(\PDO::FETCH_ASSOC),
            'Only the rows of deleted applications and users are removed.'
        );
    }
}
