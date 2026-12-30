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

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An older CMS, whose tables are still on an old character set, upgrades to the same schema as a new install.
 */
class LegacyCharsetUpgradeTest extends UpgradeTestCase
{
    public static function oldCharsets(): array
    {
        return [
            'utf8mb3' => ['utf8mb3', 'utf8mb3_general_ci'],
            'latin1' => ['latin1', 'latin1_swedish_ci'],
            'utf8mb4_general_ci' => ['utf8mb4', 'utf8mb4_general_ci'],
        ];
    }

    #[DataProvider('oldCharsets')]
    public function testUpgradesWithTheOauthTablesOnAnOldCharset(string $charset, string $collation): void
    {
        $this->convert(self::OAUTH_TABLES, $charset, $collation);

        $this->migrate();

        $this->assertUpgraded();
        $this->assertSame($collation, $this->collationOf('oauth_client_user_revoked', 'clientId'));
    }

    // The 2023 conversion skipped every table already on utf8mb4_general_ci, so a whole database can be on it.
    public function testUpgradesWithTheWholeDatabaseOnUtf8mb4GeneralCi(): void
    {
        $this->convert($this->tables(), 'utf8mb4', 'utf8mb4_general_ci');

        $this->migrate();

        $this->assertUpgraded();
    }
}
