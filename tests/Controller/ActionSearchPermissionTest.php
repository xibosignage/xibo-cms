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

namespace Xibo\Tests\Controller;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest as PsrServerRequest;
use PHPUnit\Framework\TestCase;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Controller\Action as ActionController;
use Xibo\Entity\User;
use Xibo\Factory\ActionFactory;
use Xibo\Factory\LayoutFactory;
use Xibo\Factory\ModuleFactory;
use Xibo\Factory\RegionFactory;
use Xibo\Factory\UserFactory;
use Xibo\Factory\WidgetFactory;
use Xibo\Helper\ApplicationState;
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\PdoStorageService;

/**
 * Searching actions only returns actions on layouts the user can view.
 */
class ActionSearchPermissionTest extends TestCase
{
    private const USER_ID = 5;
    private const LAYOUT_OWNER_ID = 1;

    public function testAUserWithNoAccessToTheLayoutDoesNotGetItsActions(): void
    {
        $this->assertSame([], $this->search($this->user(false)));
    }

    public function testASuperAdminGetsActionsOnEveryLayout(): void
    {
        $actions = $this->search($this->user(true));

        $this->assertCount(1, $actions);
        $this->assertSame(10, $actions[0]['actionId']);
    }

    private function user(bool $isSuperAdmin): User
    {
        $user = $this->createMock(User::class);
        $user->userId = self::USER_ID;
        $user->userName = 'user';
        $user->userTypeId = $isSuperAdmin ? 1 : 3;
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);

        return $user;
    }

    /**
     * Stands in for the database: the action is on a layout owned by someone else, and the user has no
     * permission rows, so a query limited to what the user can view finds nothing.
     */
    private function store(): PdoStorageService
    {
        $store = $this->createMock(PdoStorageService::class);
        $store->method('select')->willReturnCallback(function (string $sql, array $params) {
            $limitedToUser = ($params['currentUserId'] ?? null) === self::USER_ID
                && str_contains($sql, '`campaign`.campaignId IN')
                && str_contains($sql, '`layout`.userId = :currentUserId2');

            if ($limitedToUser) {
                return [];
            }

            return [[
                'actionId' => 10,
                'ownerId' => self::LAYOUT_OWNER_ID,
                'triggerType' => 'touch',
                'triggerCode' => null,
                'actionType' => 'next',
                'source' => 'layout',
                'sourceId' => 2,
                'target' => 'screen',
                'targetId' => null,
                'widgetId' => null,
                'layoutCode' => null,
                'layoutId' => 2,
            ]];
        });

        return $store;
    }

    private function search(User $user): array
    {
        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getStore')->willReturn($this->store());
        $base->method('getSanitizer')->willReturn(new SanitizerService());
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));
        $base->method('getDispatcher')->willReturn(new EventDispatcher());
        $base->method('getState')->willReturn(new ApplicationState());
        $base->method('getUser')->willReturn($user);

        $actionFactory = new ActionFactory($user, $this->createMock(UserFactory::class));
        $actionFactory->useBaseDependenciesService($base);

        $controller = new ActionController(
            $actionFactory,
            $this->createMock(LayoutFactory::class),
            $this->createMock(RegionFactory::class),
            $this->createMock(WidgetFactory::class),
            $this->createMock(ModuleFactory::class)
        );
        $controller->useBaseDependenciesService($base);

        $request = new ServerRequest(
            (new PsrServerRequest('GET', '/action'))
                ->withAttribute('_entryPoint', 'json')
                ->withQueryParams(['disablePaging' => 1])
        );

        $response = $controller->grid($request, new Response(new PsrResponse(), new HttpFactory()));

        return json_decode((string)$response->getBody(), true);
    }
}
