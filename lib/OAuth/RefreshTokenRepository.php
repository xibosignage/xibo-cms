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

namespace Xibo\OAuth;

use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use Stash\Interfaces\PoolInterface;
use Xibo\Factory\ApplicationFactory;

class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    /**
     * @var \Xibo\Service\LogServiceInterface
     */
    private $logger;
    /**
     * @var PoolInterface
     */
    private $pool;

    private ApplicationFactory $applicationFactory;

    /**
     * RefreshTokenRepository constructor.
     * @param \Xibo\Service\LogServiceInterface $logger
     * @param PoolInterface $pool
     * @param ApplicationFactory $applicationFactory
     */
    public function __construct(
        \Xibo\Service\LogServiceInterface $logger,
        PoolInterface $pool,
        ApplicationFactory $applicationFactory
    ) {
        $this->logger = $logger;
        $this->pool = $pool;
        $this->applicationFactory = $applicationFactory;
    }

    /**
     * {@inheritdoc}
     */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $date = clone $refreshTokenEntity->getExpiryDateTime();
        // since stash cache sets expiresAt at up to provided date
        // with up to 15% less than the provided date
        // add more time to normal refresh token expire, to ensure cache does not expire before the token.
        $date = $date->add(new \DateInterval('P15D'));

        // cache with refresh token identifier
        $cache = $this->pool->getItem('R_' . $refreshTokenEntity->getIdentifier());
        $cache->set(
            [
                'accessToken' => $refreshTokenEntity->getAccessToken()->getIdentifier(),
                'client' => $refreshTokenEntity->getAccessToken()->getClient()->getIdentifier(),
                'userIdentifier' => $refreshTokenEntity->getAccessToken()->getUserIdentifier(),
                'issuedAt' => time(),
            ]
        );
        $cache->expiresAt($date);
        $this->pool->saveDeferred($cache);
    }

    /**
     * {@inheritdoc}
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->pool->getItem('R_' . $tokenId)->clear();
    }

    /**
     * {@inheritdoc}
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        // get cache by refresh token identifier
        $cache = $this->pool->getItem('R_' . $tokenId);
        $refreshTokenData = $cache->get();

        if ($cache->isMiss() || empty($refreshTokenData)) {
            return true;
        }

        // refresh tokens only come from an approval (auth code), so the approval must still exist, and must not
        // have been revoked since the token was issued. tokens cached before the client and user were stored skip
        // this and keep the check below.
        if (isset($refreshTokenData['client'], $refreshTokenData['userIdentifier'])) {
            $client = $refreshTokenData['client'];
            $userId = $refreshTokenData['userIdentifier'];

            if (!$this->applicationFactory->checkAuthorised($client, $userId)) {
                return true;
            }

            if ($this->applicationFactory->isIssuedBeforeRevoke($client, $userId, $refreshTokenData['issuedAt'] ?? null)) {
                return true;
            }
        }

        // get access token cache by access token identifier
        $tokenCache = $this->pool->getItem('C_' . $refreshTokenData['accessToken']);
        $tokenCacheData = $tokenCache->get();

        // if the token itself not expired yet
        // check if it was unauthorised by the specific user
        // we cannot always check this as it would revoke refresh token if the access token already expired.
        if (!$tokenCache->isMiss() && !empty($tokenCacheData)) {
            // check access token cache by client and user identifiers
            // (see if application got changed secret/revoked access)
            $cache2 = $this->pool->getItem('C_' . $tokenCacheData['client'] . '/' . $tokenCacheData['userIdentifier']);
            $data2 = $cache2->get();

            if ($cache2->isMiss() || empty($data2)) {
                return true;
            }
        }

        return false; // The refresh token has not been revoked
    }

    /**
     * {@inheritdoc}
     */
    public function getNewRefreshToken(): RefreshTokenEntity
    {
        return new RefreshTokenEntity();
    }
}
