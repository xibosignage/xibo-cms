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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Xibo\Controller\MenuBoardCategory;
use Xibo\Entity\MenuBoard;
use Xibo\Entity\MenuBoardCategory as MenuBoardCategoryEntity;
use Xibo\Entity\User;
use Xibo\Factory\MediaFactory;
use Xibo\Factory\MenuBoardCategoryFactory;
use Xibo\Factory\MenuBoardFactory;
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\LogServiceInterface;
use Xibo\Support\Exception\AccessDeniedException;

/**
 * Copying a category adds to its board, so it needs the same check as adding one.
 */
class MenuBoardCategoryCopyTest extends TestCase
{
    private MenuBoard&MockObject $menuBoard;

    private MenuBoardCategoryEntity&MockObject $category;

    protected function setUp(): void
    {
        $this->menuBoard = $this->createMock(MenuBoard::class);
        $this->category = $this->createMock(MenuBoardCategoryEntity::class);
        $this->category->menuId = 2;
    }

    public function testViewOnlyUserIsDeniedAndNothingIsAdded(): void
    {
        $this->category->expects($this->never())->method('copyWithCascade');
        $this->menuBoard->expects($this->never())->method('touch');

        $this->expectException(AccessDeniedException::class);
        $this->copy(isEditable: false);
    }

    public function testUserWhoCanEditTheBoardCopiesTheCategory(): void
    {
        $this->category->expects($this->once())->method('copyWithCascade')
            ->with(2, 'Lunch copy')
            ->willReturn($this->createMock(MenuBoardCategoryEntity::class));
        $this->menuBoard->expects($this->once())->method('touch');

        $this->assertSame(201, $this->copy(isEditable: true)->getStatusCode());
    }

    private function copy(bool $isEditable): Response
    {
        $user = $this->createMock(User::class);
        $user->method('checkViewable')->willReturn(true);
        $user->method('checkEditable')->with($this->menuBoard)->willReturn($isEditable);

        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getUser')->willReturn($user);
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));
        $base->method('getSanitizer')->willReturn(new SanitizerService());

        $menuBoardFactory = $this->createMock(MenuBoardFactory::class);
        $menuBoardFactory->method('getByMenuCategoryId')->with(4)->willReturn($this->menuBoard);

        $menuBoardCategoryFactory = $this->createMock(MenuBoardCategoryFactory::class);
        $menuBoardCategoryFactory->method('getById')->with(4)->willReturn($this->category);

        $controller = new MenuBoardCategory(
            $menuBoardFactory,
            $menuBoardCategoryFactory,
            $this->createMock(MediaFactory::class)
        );
        $controller->useBaseDependenciesService($base);

        $request = (new PsrServerRequest('POST', '/menuboard/category/copy/4'))
            ->withParsedBody(['name' => 'Lunch copy']);

        return $controller->copy(
            new ServerRequest($request),
            new Response(new PsrResponse(), new HttpFactory()),
            4
        );
    }
}
