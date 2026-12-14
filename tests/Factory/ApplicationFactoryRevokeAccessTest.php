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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Stash\Driver\Ephemeral;
use Stash\Pool;
use Xibo\Entity\User;
use Xibo\Factory\ApplicationFactory;
use Xibo\Factory\ApplicationRedirectUriFactory;
use Xibo\Factory\ApplicationScopeFactory;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\PdoStorageService;

/**
 * Revoking a user's approval of an application removes it, records when, and ends the tokens issued before then.
 */
class ApplicationFactoryRevokeAccessTest extends TestCase
{
    private const CLIENT_ID = 'abcdefgh-client-id';
    private const USER_ID = 7;

    private Pool $pool;

    private PdoStorageService&MockObject $store;

    private LogServiceInterface&MockObject $log;

    protected function setUp(): void
    {
        $this->pool = new Pool(new Ephemeral());
        $this->store = $this->createMock(PdoStorageService::class);
        $this->log = $this->createMock(LogServiceInterface::class);
    }

    public function testRevokingAccessRemovesTheApprovalRecordsWhenAndClearsTheCache(): void
    {
        $item = $this->pool->getItem('C_' . self::CLIENT_ID . '/' . self::USER_ID);
        $item->set(['client' => self::CLIENT_ID, 'userIdentifier' => self::USER_ID]);
        $this->pool->save($item);

        $this->store->expects($this->once())
            ->method('update')
            ->with(
                $this->stringContains('DELETE FROM `oauth_lkclientuser`'),
                ['userId' => self::USER_ID, 'clientId' => self::CLIENT_ID]
            );
        $this->store->expects($this->once())
            ->method('insert')
            ->with(
                $this->stringContains('INSERT INTO `oauth_client_user_revoked`'),
                $this->callback(fn ($params) => $params['clientId'] === self::CLIENT_ID
                    && $params['userId'] === self::USER_ID
                    && abs($params['revokedAt'] - time()) <= 1)
            );
        $this->log->expects($this->once())
            ->method('audit')
            ->with('Auth', 0, 'Application access revoked', [
                'Application identifier ends with' => 'lient-id',
                'Application Name' => 'App',
                'Reason' => 'Password changed',
            ]);

        $this->factory()->revokeAccess(self::CLIENT_ID, 'App', self::USER_ID, 'Password changed');

        $this->assertTrue($this->pool->getItem('C_' . self::CLIENT_ID . '/' . self::USER_ID)->isMiss());
    }

    public function testRevokingAccessBeforeTheMigrationRanStillRemovesTheApproval(): void
    {
        $this->store->expects($this->once())->method('update');
        $this->store->method('insert')->willThrowException($this->noTable());
        $this->log->expects($this->once())->method('audit');

        $this->factory()->revokeAccess(self::CLIENT_ID, 'App', self::USER_ID);
    }

    public function testRevokingAccessRethrowsOtherDatabaseErrors(): void
    {
        $this->store->method('insert')->willThrowException(new \PDOException('Lost connection'));

        $this->expectException(\PDOException::class);
        $this->factory()->revokeAccess(self::CLIENT_ID, 'App', self::USER_ID);
    }

    public function testNoRevokeIsRecordedBeforeTheMigrationRan(): void
    {
        $this->store->method('select')->willThrowException($this->noTable());

        $this->assertNull($this->factory()->getRevokedAt(self::CLIENT_ID, self::USER_ID));
    }

    public function testATokenIsNotEarlierThanARevokeThatNeverHappened(): void
    {
        $this->store->method('select')->willReturn([]);

        $this->assertFalse($this->factory()->isIssuedBeforeRevoke(self::CLIENT_ID, self::USER_ID, 100));
    }

    public function testATokenIssuedAtOrBeforeTheRevokeIsEarlier(): void
    {
        $this->store->method('select')->willReturn([['revokedAt' => 100]]);
        $factory = $this->factory();

        $this->assertTrue($factory->isIssuedBeforeRevoke(self::CLIENT_ID, self::USER_ID, 99));
        $this->assertTrue($factory->isIssuedBeforeRevoke(self::CLIENT_ID, self::USER_ID, 100));
        $this->assertFalse($factory->isIssuedBeforeRevoke(self::CLIENT_ID, self::USER_ID, 101));
    }

    public function testATokenCachedWithoutItsIssueTimeIsEarlierThanARevoke(): void
    {
        $this->store->method('select')->willReturn([['revokedAt' => 100]]);

        $this->assertTrue($this->factory()->isIssuedBeforeRevoke(self::CLIENT_ID, self::USER_ID, null));
    }

    private function factory(): ApplicationFactory
    {
        $dependencies = new BaseDependenciesService();
        $dependencies->setStore($this->store);
        $dependencies->setLogger($this->log);

        $factory = new ApplicationFactory(
            $this->createMock(User::class),
            $this->createMock(ApplicationRedirectUriFactory::class),
            $this->createMock(ApplicationScopeFactory::class),
            $this->pool
        );
        $factory->useBaseDependenciesService($dependencies);

        return $factory;
    }

    private function noTable(): \PDOException
    {
        return new class ('Base table or view not found') extends \PDOException {
            protected $code = '42S02';
        };
    }
}
