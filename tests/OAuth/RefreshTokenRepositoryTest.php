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

use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Stash\Driver\Ephemeral;
use Stash\Pool;
use Xibo\Factory\ApplicationFactory;
use Xibo\OAuth\RefreshTokenRepository;
use Xibo\Service\LogServiceInterface;

/**
 * A refresh token is refused once the user's approval of the application is gone.
 */
class RefreshTokenRepositoryTest extends TestCase
{
    private const REFRESH_TOKEN_ID = 'refresh-token';
    private const ACCESS_TOKEN_ID = 'access-token';
    private const CLIENT_ID = 'client';
    private const USER_ID = '7';

    private Pool $pool;

    protected function setUp(): void
    {
        $this->pool = new Pool(new Ephemeral());
    }

    public function testARefreshTokenIsAcceptedWhileTheApprovalExists(): void
    {
        $repository = $this->repository(true);
        $repository->persistNewRefreshToken($this->refreshToken());
        $this->pool->commit();

        $this->assertFalse($repository->isRefreshTokenRevoked(self::REFRESH_TOKEN_ID));
    }

    public function testARefreshTokenIsRefusedOnceTheApprovalIsRemoved(): void
    {
        $repository = $this->repository(false);
        $repository->persistNewRefreshToken($this->refreshToken());
        $this->pool->commit();

        $this->assertTrue($repository->isRefreshTokenRevoked(self::REFRESH_TOKEN_ID));
    }

    public function testARefreshTokenIssuedBeforeARevokeIsRefusedAfterTheUserApprovesAgain(): void
    {
        $repository = $this->repository(true, true);
        $repository->persistNewRefreshToken($this->refreshToken());
        $this->pool->commit();

        $this->assertTrue($repository->isRefreshTokenRevoked(self::REFRESH_TOKEN_ID));
    }

    public function testARefreshTokenIsRefusedAfterItsAccessTokenExpiredOnceTheApprovalIsRemoved(): void
    {
        $repository = $this->repository(false);
        $repository->persistNewRefreshToken($this->refreshToken());
        $this->pool->commit();
        $this->pool->getItem('C_' . self::ACCESS_TOKEN_ID)->clear();

        $this->assertTrue($repository->isRefreshTokenRevoked(self::REFRESH_TOKEN_ID));
    }

    public function testARefreshTokenCachedWithoutItsUserKeepsTheAccessTokenCheck(): void
    {
        $factory = $this->createMock(ApplicationFactory::class);
        $factory->expects($this->never())->method('checkAuthorised');
        $factory->expects($this->never())->method('isIssuedBeforeRevoke');
        $repository = new RefreshTokenRepository($this->createMock(LogServiceInterface::class), $this->pool, $factory);

        $this->cache('R_' . self::REFRESH_TOKEN_ID, ['accessToken' => self::ACCESS_TOKEN_ID]);

        $this->assertFalse($repository->isRefreshTokenRevoked(self::REFRESH_TOKEN_ID));

        $this->cache('C_' . self::ACCESS_TOKEN_ID, ['client' => self::CLIENT_ID, 'userIdentifier' => self::USER_ID]);

        $this->assertTrue($repository->isRefreshTokenRevoked(self::REFRESH_TOKEN_ID));
    }

    private function repository(bool $authorised, bool $issuedBeforeRevoke = false): RefreshTokenRepository
    {
        $factory = $this->createMock(ApplicationFactory::class);
        $factory->method('checkAuthorised')
            ->with(self::CLIENT_ID, self::USER_ID)
            ->willReturn($authorised);
        $factory->method('isIssuedBeforeRevoke')
            ->with(self::CLIENT_ID, self::USER_ID, $this->isType('int'))
            ->willReturn($issuedBeforeRevoke);

        return new RefreshTokenRepository($this->createMock(LogServiceInterface::class), $this->pool, $factory);
    }

    private function refreshToken(): RefreshTokenEntityInterface&MockObject
    {
        $client = $this->createMock(ClientEntityInterface::class);
        $client->method('getIdentifier')->willReturn(self::CLIENT_ID);

        $accessToken = $this->createMock(AccessTokenEntityInterface::class);
        $accessToken->method('getIdentifier')->willReturn(self::ACCESS_TOKEN_ID);
        $accessToken->method('getClient')->willReturn($client);
        $accessToken->method('getUserIdentifier')->willReturn(self::USER_ID);

        $refreshToken = $this->createMock(RefreshTokenEntityInterface::class);
        $refreshToken->method('getIdentifier')->willReturn(self::REFRESH_TOKEN_ID);
        $refreshToken->method('getAccessToken')->willReturn($accessToken);
        $refreshToken->method('getExpiryDateTime')->willReturn(new \DateTimeImmutable('+1 month'));

        return $refreshToken;
    }

    private function cache(string $key, array $data): void
    {
        $item = $this->pool->getItem($key);
        $item->set($data);
        $item->expiresAfter(3600);
        $this->pool->save($item);
    }
}
