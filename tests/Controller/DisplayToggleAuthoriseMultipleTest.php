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
use Stash\Interfaces\PoolInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Controller\Display;
use Xibo\Entity\Display as DisplayEntity;
use Xibo\Entity\User;
use Xibo\Event\DisplayLimitEvent;
use Xibo\Factory\DayPartFactory;
use Xibo\Factory\DisplayEventFactory;
use Xibo\Factory\DisplayFactory;
use Xibo\Factory\DisplayGroupFactory;
use Xibo\Factory\DisplayProfileFactory;
use Xibo\Factory\DisplayTypeFactory;
use Xibo\Factory\FolderFactory;
use Xibo\Factory\LayoutFactory;
use Xibo\Factory\NotificationFactory;
use Xibo\Factory\PlayerVersionFactory;
use Xibo\Factory\RequiredFileFactory;
use Xibo\Factory\TagFactory;
use Xibo\Factory\UserGroupFactory;
use Xibo\Helper\ApplicationState;
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\LibraryStorageRegistryInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Service\PlayerActionServiceInterface;
use Xibo\Storage\StorageServiceInterface;
use Xibo\Support\Exception\AccessDeniedException;
use Xibo\Support\Exception\InvalidArgumentException;

/**
 * Toggling authorised for several displays at once: the displays being authorised are counted together against the
 * display licences still free, and none are changed when they don't all fit (#2235).
 */
class DisplayToggleAuthoriseMultipleTest extends TestCase
{
    private EventDispatcher $dispatcher;

    /** @var array<int, DisplayEntity&MockObject> */
    private array $displays = [];

    private bool $canEdit = true;

    private ApplicationState $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher = new EventDispatcher();
        $this->state = new ApplicationState();
    }

    public function testDisplaysThatFitAreAllToggled(): void
    {
        $this->limit(10, 7);
        $this->display(1, 0, saved: 1);
        $this->display(2, 0, saved: 1);
        $this->display(3, 0, saved: 1);
        $this->display(4, 1, saved: 1);

        $this->toggle([1, 2, 3, 4]);

        $this->assertSame('3 Displays authorised and 1 un-authorised.', $this->state->message);
        $this->assertSame(1, $this->displays[1]->licensed);
        $this->assertSame(1, $this->displays[3]->licensed);
        $this->assertSame(0, $this->displays[4]->licensed);
    }

    public function testTooManyToAuthoriseChangesNoneAndSaysHowManyCanStillBe(): void
    {
        $this->limit(3, 1);
        foreach ([1, 2, 3] as $id) {
            $this->display($id, 0, saved: 0);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Only 2 more Displays can be authorised (1 of 3 licences in use). 3 were selected.'
        );

        $this->toggle([1, 2, 3]);
    }

    public function testEveryLicenceInUseRefusesTheBatch(): void
    {
        $this->limit(3, 3);
        $this->display(1, 0, saved: 0);
        $this->display(2, 1, saved: 0);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every display licence is in use (3 of 3). No more Displays can be authorised.');

        $this->toggle([1, 2]);
    }

    public function testALimitOfZeroRefusesAnyAuthorisation(): void
    {
        $this->limit(0, 0);
        $this->display(1, 0, saved: 0);
        $this->display(2, 0, saved: 0);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every display licence is in use (0 of 0). No more Displays can be authorised.');

        $this->toggle([1, 2]);
    }

    public function testOnlyUnauthorisingIsNotCountedAgainstTheLimit(): void
    {
        $this->limit(3, 5);
        $this->display(1, 1, saved: 1);
        $this->display(2, 1, saved: 1);

        $this->toggle([1, 2]);

        $this->assertSame(0, $this->displays[1]->licensed);
    }

    public function testNoLimitAuthorisesEverySelectedDisplay(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->display($id, 0, saved: 1);
        }

        $this->toggle([1, 2, 3]);
    }

    public function testEveryAuthorisedDisplayIsCountedWhenNoListenerGivesTheSlotsInUse(): void
    {
        $this->dispatcher->addListener(DisplayLimitEvent::$NAME, function (DisplayLimitEvent $event) {
            $event->setLimit(3, true);
        });
        $this->display(1, 0, saved: 0);
        $this->display(2, 0, saved: 0);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Only 1 more Displays can be authorised (2 of 3 licences in use). 2 were selected.'
        );

        $this->toggle([1, 2], countLicensed: 2);
    }

    public function testADisplayTheUserCannotEditStopsTheBatch(): void
    {
        $this->canEdit = false;
        $this->display(1, 0, saved: 0);

        $this->expectException(AccessDeniedException::class);

        $this->toggle([1]);
    }

    public function testNoDisplaysSelectedIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->toggle([]);
    }

    private function limit(int $limit, int $used): void
    {
        $this->dispatcher->addListener(
            DisplayLimitEvent::$NAME,
            function (DisplayLimitEvent $event) use ($limit, $used) {
                $event->setLimit($limit, true);
                $event->setUsed($used);
            }
        );
    }

    private function display(int $id, int $licensed, int $saved): void
    {
        $display = $this->createMock(DisplayEntity::class);
        $display->displayId = $id;
        $display->display = 'Display ' . $id;
        $display->licensed = $licensed;
        $display->expects($this->exactly($saved))->method('save')->with(['validate' => false]);

        $this->displays[$id] = $display;
    }

    private function toggle(array $ids, int $countLicensed = 0): void
    {
        $displayFactory = $this->createMock(DisplayFactory::class);
        $displayFactory->method('getById')->willReturnCallback(fn ($id) => $this->displays[$id]);
        $displayFactory->method('countLicensed')->willReturn($countLicensed);

        $user = $this->createMock(User::class);
        $user->method('checkEditable')->willReturn($this->canEdit);

        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getUser')->willReturn($user);
        $base->method('getSanitizer')->willReturn(new SanitizerService());
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));
        $base->method('getDispatcher')->willReturn($this->dispatcher);
        $base->method('getState')->willReturn($this->state);

        $controller = new Display(
            $this->createMock(StorageServiceInterface::class),
            $this->createMock(PoolInterface::class),
            $this->createMock(PlayerActionServiceInterface::class),
            $displayFactory,
            $this->createMock(DisplayGroupFactory::class),
            $this->createMock(DisplayTypeFactory::class),
            $this->createMock(LayoutFactory::class),
            $this->createMock(DisplayProfileFactory::class),
            $this->createMock(DisplayEventFactory::class),
            $this->createMock(RequiredFileFactory::class),
            $this->createMock(TagFactory::class),
            $this->createMock(NotificationFactory::class),
            $this->createMock(UserGroupFactory::class),
            $this->createMock(PlayerVersionFactory::class),
            $this->createMock(DayPartFactory::class),
            $this->createMock(LibraryStorageRegistryInterface::class),
            $this->createMock(FolderFactory::class)
        );
        $controller->useBaseDependenciesService($base);

        $controller->toggleAuthoriseMultiple(
            new ServerRequest((new PsrServerRequest('PUT', '/display/authorise'))->withParsedBody(['ids' => $ids])),
            new Response(new PsrResponse(), new HttpFactory())
        );
    }
}
