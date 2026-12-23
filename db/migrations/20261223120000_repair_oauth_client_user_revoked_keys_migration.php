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

/**
 * @phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace
 */

use Phinx\Migration\AbstractMigration;

/**
 * Adds the foreign keys of oauth_client_user_revoked where they are missing: a CMS where an earlier version of
 * 20261209120000 failed and then ran again has the table, marked as migrated, without them. The table is converted
 * to the charset and collation of oauth_clients.id first, as MySQL refuses the keys otherwise.
 */
class RepairOauthClientUserRevokedKeysMigration extends AbstractMigration
{
    /** @inheritDoc */
    public function up(): void
    {
        if (!$this->hasTable('oauth_client_user_revoked')) {
            return;
        }

        $table = $this->table('oauth_client_user_revoked');
        $hasClientKey = $table->hasForeignKey('clientId');
        $hasUserKey = $table->hasForeignKey('userId');

        if ($hasClientKey && $hasUserKey) {
            return;
        }

        $clientId = $this->fetchRow('
            SELECT `CHARACTER_SET_NAME`, `COLLATION_NAME`
              FROM `information_schema`.`COLUMNS`
             WHERE `TABLE_SCHEMA` = DATABASE()
               AND `TABLE_NAME` = \'oauth_clients\'
               AND `COLUMN_NAME` = \'id\'
        ');

        $this->execute('ALTER TABLE `oauth_client_user_revoked` CONVERT TO CHARACTER SET '
            . $clientId['CHARACTER_SET_NAME'] . ' COLLATE ' . $clientId['COLLATION_NAME']);

        if (!$hasClientKey) {
            $this->execute('
                DELETE FROM `oauth_client_user_revoked`
                 WHERE `clientId` NOT IN (SELECT `id` FROM `oauth_clients`)
            ');
            $table->addForeignKey('clientId', 'oauth_clients', 'id', ['delete' => 'CASCADE']);
        }

        if (!$hasUserKey) {
            $this->execute('
                DELETE FROM `oauth_client_user_revoked`
                 WHERE `userId` NOT IN (SELECT `userId` FROM `user`)
            ');
            $table->addForeignKey('userId', 'user', 'userId', ['delete' => 'CASCADE']);
        }

        $table->save();
    }

    /** @inheritDoc */
    public function down(): void
    {
    }
}
