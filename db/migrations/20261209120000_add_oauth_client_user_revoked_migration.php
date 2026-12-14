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
 * Adds oauth_client_user_revoked: when a user's approval of an application was last revoked, so tokens issued
 * before then stay refused after the user approves the application again.
 */
class AddOauthClientUserRevokedMigration extends AbstractMigration
{
    /** @inheritDoc */
    public function up(): void
    {
        if ($this->hasTable('oauth_client_user_revoked')) {
            return;
        }

        $this->table('oauth_client_user_revoked', ['id' => false, 'primary_key' => ['clientId', 'userId']])
            ->addColumn('clientId', 'string', ['length' => 254])
            ->addColumn('userId', 'integer')
            ->addColumn('revokedAt', 'integer', ['signed' => false])
            ->addForeignKey('clientId', 'oauth_clients', 'id', ['delete' => 'CASCADE'])
            ->addForeignKey('userId', 'user', 'userId', ['delete' => 'CASCADE'])
            ->create();
    }

    /** @inheritDoc */
    public function down(): void
    {
        if ($this->hasTable('oauth_client_user_revoked')) {
            $this->table('oauth_client_user_revoked')->drop()->save();
        }
    }
}
