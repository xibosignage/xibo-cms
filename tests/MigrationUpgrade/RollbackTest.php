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
 * The migrations of #2436 can be rolled back and applied again on an older CMS.
 */
class RollbackTest extends UpgradeTestCase
{
    // Stops here, as a later migration may not be reversible.
    private const REPAIR = '20261223120000';

    public function testRollingBackAndMigratingAgainGivesTheSameSchema(): void
    {
        $this->convert(self::OAUTH_TABLES, 'utf8mb3', 'utf8mb3_general_ci');
        $this->migrate(self::REPAIR);

        $this->rollBackToBaseline();
        $this->assertSame(self::BASELINE, max($this->migrated()));

        $this->migrate();
        $this->assertUpgraded();
    }
}
