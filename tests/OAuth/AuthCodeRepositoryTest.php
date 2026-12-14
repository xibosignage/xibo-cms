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

namespace Xibo\Tests\OAuth;

use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use PHPUnit\Framework\TestCase;
use Stash\Driver\Ephemeral;
use Stash\Pool;
use Xibo\Factory\ApplicationFactory;
use Xibo\OAuth\AuthCodeRepository;

/**
 * An approval code issued before the user's approval was revoked can't be exchanged afterwards.
 */
class AuthCodeRepositoryTest extends TestCase
{
    private const AUTH_CODE_ID = 'auth-code';
    private const CLIENT_ID = 'client';
    private const USER_ID = '7';

    private Pool $pool;

    protected function setUp(): void
    {
        $this->pool = new Pool(new Ephemeral());
    }

    public function testACodeIsAcceptedWhenItWasNotIssuedBeforeARevoke(): void
    {
        $this->assertFalse($this->repositoryWithCode(false)->isAuthCodeRevoked(self::AUTH_CODE_ID));
    }

    public function testACodeIssuedBeforeARevokeIsRefused(): void
    {
        $this->assertTrue($this->repositoryWithCode(true)->isAuthCodeRevoked(self::AUTH_CODE_ID));
    }

    public function testAUsedCodeIsRefused(): void
    {
        $repository = $this->repositoryWithCode(false);
        $repository->revokeAuthCode(self::AUTH_CODE_ID);
        $this->pool->commit();

        $this->assertTrue($repository->isAuthCodeRevoked(self::AUTH_CODE_ID));
    }

    public function testACodeCachedWithoutItsUserOnlyChecksWhetherItWasUsed(): void
    {
        $factory = $this->createMock(ApplicationFactory::class);
        $factory->expects($this->never())->method('isIssuedBeforeRevoke');

        $item = $this->pool->getItem('A_' . self::AUTH_CODE_ID);
        $item->set(['used' => false]);
        $item->expiresAfter(600);
        $this->pool->save($item);

        $this->assertFalse((new AuthCodeRepository($this->pool, $factory))->isAuthCodeRevoked(self::AUTH_CODE_ID));
    }

    private function repositoryWithCode(bool $issuedBeforeRevoke): AuthCodeRepository
    {
        $factory = $this->createMock(ApplicationFactory::class);
        $factory->method('isIssuedBeforeRevoke')
            ->with(self::CLIENT_ID, self::USER_ID, $this->isType('int'))
            ->willReturn($issuedBeforeRevoke);

        $client = $this->createMock(ClientEntityInterface::class);
        $client->method('getIdentifier')->willReturn(self::CLIENT_ID);

        $authCode = $this->createMock(AuthCodeEntityInterface::class);
        $authCode->method('getIdentifier')->willReturn(self::AUTH_CODE_ID);
        $authCode->method('getClient')->willReturn($client);
        $authCode->method('getUserIdentifier')->willReturn(self::USER_ID);
        $authCode->method('getExpiryDateTime')->willReturn(new \DateTimeImmutable('+10 minutes'));

        $repository = new AuthCodeRepository($this->pool, $factory);
        $repository->persistNewAuthCode($authCode);
        $this->pool->commit();

        return $repository;
    }
}
