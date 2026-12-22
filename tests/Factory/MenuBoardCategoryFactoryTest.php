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

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Entity\Media;
use Xibo\Entity\User;
use Xibo\Event\MediaDeleteEvent;
use Xibo\Event\MenuBoardProductRequest;
use Xibo\Factory\MenuBoardCategoryFactory;
use Xibo\Factory\MenuBoardFactory;
use Xibo\Factory\MenuBoardProductOptionFactory;
use Xibo\Factory\UserFactory;
use Xibo\Helper\SanitizerService;
use Xibo\Listener\MenuBoardProviderListener;
use Xibo\Listener\OnMediaDelete\MenuBoardListener;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\PdoStorageService;
use Xibo\Widget\Provider\DataProviderInterface;

/**
 * Menu board products are limited to the boards the user can view, unless the user check is turned off.
 */
class MenuBoardCategoryFactoryTest extends TestCase
{
    private const USER_ID = 7;

    /** @var array<int, array{sql: string, params: array}> queries on menu_product, in order */
    private array $queries = [];

    public function testWithoutMenuIdProductsAreLimitedToViewableBoards(): void
    {
        $this->factory()->getProductData(null, ['menuId' => null]);

        $this->assertCount(1, $this->queries);
        $this->assertLimitedToViewableBoards($this->queries[0]);
    }

    public function testTheTotalCountIsLimitedToo(): void
    {
        $factory = $this->factory();
        $factory->getProductData(null, ['start' => 0, 'length' => 10]);

        $this->assertCount(2, $this->queries);
        $this->assertStringContainsString('COUNT(*)', $this->queries[1]['sql']);
        $this->assertLimitedToViewableBoards($this->queries[1]);
        $this->assertSame(1, $factory->countLast());
    }

    public function testSuperAdminGetsEveryProduct(): void
    {
        $this->factory(isSuperAdmin: true)->getProductData();

        $this->assertCount(1, $this->queries);
        $this->assertNotLimited($this->queries[0]);
    }

    public function testCategoryProductsAreNotLimited(): void
    {
        $category = $this->factory()->createEmpty();
        $category->menuCategoryId = 3;

        $category->getProducts();
        $category->getAvailableProducts();

        $this->assertCount(2, $this->queries);
        $this->assertNotLimited($this->queries[0]);
        $this->assertNotLimited($this->queries[1]);
    }

    public function testWidgetDataIsNotLimited(): void
    {
        $dataProvider = $this->createMock(DataProviderInterface::class);
        $dataProvider->method('getProperty')->willReturnCallback(
            fn (string $property, $default = null) => $property === 'menuId' ? 5 : $default
        );

        (new MenuBoardProviderListener($this->createMock(MenuBoardFactory::class), $this->factory()))
            ->onProductRequest(new MenuBoardProductRequest($dataProvider));

        $this->assertCount(1, $this->queries);
        $this->assertSame(5, $this->queries[0]['params']['menuId']);
        $this->assertNotLimited($this->queries[0]);
    }

    public function testDeletingMediaIsNotLimited(): void
    {
        $media = $this->createMock(Media::class);
        $media->mediaId = 9;

        (new MenuBoardListener($this->factory(), $this->createMock(MenuBoardFactory::class)))(
            new MediaDeleteEvent($media)
        );

        $this->assertNotEmpty($this->queries);
        $this->assertSame(9, $this->queries[0]['params']['mediaId']);
        $this->assertNotLimited($this->queries[0]);
    }

    private function assertLimitedToViewableBoards(array $query): void
    {
        $this->assertStringContainsString('INNER JOIN `menu_board`', $query['sql']);
        $this->assertStringContainsString('AND (`menu_board`.menuId IN (', $query['sql']);
        $this->assertStringContainsString('OR `menu_board`.userId = :currentUserId2', $query['sql']);
        $this->assertStringContainsString('OR `menu_board`.permissionsFolderId IN (', $query['sql']);
        $this->assertSame('Xibo\Entity\MenuBoard', $query['params']['permissionEntity']);
        $this->assertSame(self::USER_ID, $query['params']['currentUserId']);
    }

    private function assertNotLimited(array $query): void
    {
        $this->assertStringNotContainsString('`permission`', $query['sql']);
        $this->assertArrayNotHasKey('currentUserId', $query['params']);
    }

    private function factory(bool $isSuperAdmin = false): MenuBoardCategoryFactory
    {
        $user = $this->createMock(User::class);
        $user->userId = self::USER_ID;
        $user->userName = 'user';
        $user->userTypeId = $isSuperAdmin ? 1 : 3;
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);

        $store = $this->createMock(PdoStorageService::class);
        $store->method('select')->willReturnCallback(function (string $sql, array $params) {
            if (!str_contains($sql, 'FROM menu_product')) {
                return [];
            }

            $this->queries[] = ['sql' => $sql, 'params' => $params];

            return str_contains($sql, 'COUNT(*)')
                ? [['total' => 1]]
                : [['menuProductId' => 1, 'menuId' => 5, 'menuCategoryId' => 3, 'name' => 'Coffee']];
        });

        $dependencies = new BaseDependenciesService();
        $dependencies->setStore($store);
        $dependencies->setLogger($this->createMock(LogServiceInterface::class));
        $dependencies->setSanitizer(new SanitizerService());
        $dependencies->setDispatcher(new EventDispatcher());

        $factory = new MenuBoardCategoryFactory(
            $user,
            $this->createMock(UserFactory::class),
            $this->createMock(MenuBoardProductOptionFactory::class)
        );
        $factory->useBaseDependenciesService($dependencies);

        return $factory;
    }
}
