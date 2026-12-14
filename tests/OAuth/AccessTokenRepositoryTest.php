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
use PHPUnit\Framework\TestCase;
use Stash\Driver\Ephemeral;
use Stash\Pool;
use Xibo\Entity\Application;
use Xibo\Factory\ApplicationFactory;
use Xibo\OAuth\AccessTokenRepository;
use Xibo\Service\LogServiceInterface;

/**
 * An access token issued before the user's approval was revoked stays refused after the user approves again.
 */
class AccessTokenRepositoryTest extends TestCase
{
    private const ACCESS_TOKEN_ID = 'access-token';
    private const CLIENT_ID = 'client';
    private const USER_ID = '7';

    public function testAnAccessTokenIsAcceptedWhenItWasNotIssuedBeforeARevoke(): void
    {
        $this->assertFalse($this->isRevoked(false));
    }

    public function testAnAccessTokenIssuedBeforeARevokeIsRefused(): void
    {
        $this->assertTrue($this->isRevoked(true));
    }

    private function isRevoked(bool $issuedBeforeRevoke): bool
    {
        $application = $this->createMock(Application::class);
        $application->clientCredentials = 1;
        $application->authCode = 1;

        $factory = $this->createMock(ApplicationFactory::class);
        $factory->method('getClientEntity')->willReturn($application);
        $factory->expects($this->once())
            ->method('isIssuedBeforeRevoke')
            ->with(self::CLIENT_ID, self::USER_ID, $this->isType('int'))
            ->willReturn($issuedBeforeRevoke);

        $pool = new Pool(new Ephemeral());
        $repository = new AccessTokenRepository($this->createMock(LogServiceInterface::class), $pool, $factory);
        $repository->persistNewAccessToken($this->accessToken());
        $pool->commit();

        return $repository->isAccessTokenRevoked(self::ACCESS_TOKEN_ID);
    }

    private function accessToken(): AccessTokenEntityInterface
    {
        $client = $this->createMock(ClientEntityInterface::class);
        $client->method('getIdentifier')->willReturn(self::CLIENT_ID);

        $accessToken = $this->createMock(AccessTokenEntityInterface::class);
        $accessToken->method('getIdentifier')->willReturn(self::ACCESS_TOKEN_ID);
        $accessToken->method('getClient')->willReturn($client);
        $accessToken->method('getUserIdentifier')->willReturn(self::USER_ID);
        $accessToken->method('getExpiryDateTime')->willReturn(new \DateTimeImmutable('+1 hour'));

        return $accessToken;
    }
}
