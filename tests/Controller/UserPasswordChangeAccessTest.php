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
use Xibo\Controller\User as UserController;
use Xibo\Entity\Homepage;
use Xibo\Entity\User;
use Xibo\Factory\ApplicationFactory;
use Xibo\Factory\PermissionFactory;
use Xibo\Factory\SessionFactory;
use Xibo\Factory\UserFactory;
use Xibo\Factory\UserGroupFactory;
use Xibo\Factory\UserTypeFactory;
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\BrandServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Service\MediaService;
use Xibo\Support\Exception\AccessDeniedException;

/**
 * A changed password ends the user's other sessions and the access of every application they approved.
 * The session making the change stays when it is the user's own.
 */
class UserPasswordChangeAccessTest extends TestCase
{
    private const USER_ID = 7;
    private const ADMIN_ID = 1;
    private const APPLICATIONS = [
        ['id' => 'first-application', 'name' => 'First'],
        ['id' => 'second-application', 'name' => 'Second'],
    ];

    public function testChangingMyPasswordInMyProfileEndsMyOtherSessions(): void
    {
        $sessions = $this->createMock(SessionFactory::class);
        $sessions->expects($this->once())
            ->method('expireByUserIdExceptSessionId')
            ->with(self::USER_ID, session_id());
        $sessions->expects($this->never())->method('expireByUserId');

        $this->editProfile($sessions, ['newPassword' => 'new-password', 'retypeNewPassword' => 'new-password']);
    }

    public function testSavingMyProfileWithoutANewPasswordKeepsMySessions(): void
    {
        $sessions = $this->createMock(SessionFactory::class);
        $sessions->expects($this->never())->method('expireByUserIdExceptSessionId');
        $sessions->expects($this->never())->method('expireByUserId');

        $this->editProfile($sessions, []);
    }

    public function testASuperAdminSettingAUsersPasswordEndsAllTheirSessions(): void
    {
        $sessions = $this->createMock(SessionFactory::class);
        $sessions->expects($this->once())->method('expireByUserId')->with(self::USER_ID);
        $sessions->expects($this->never())->method('expireByUserIdExceptSessionId');

        $this->adminEdit($sessions, self::USER_ID, 'new-password');
    }

    public function testASuperAdminSettingTheirOwnPasswordKeepsThisSession(): void
    {
        $sessions = $this->createMock(SessionFactory::class);
        $sessions->expects($this->once())
            ->method('expireByUserIdExceptSessionId')
            ->with(self::ADMIN_ID, session_id());
        $sessions->expects($this->never())->method('expireByUserId');

        $this->adminEdit($sessions, self::ADMIN_ID, 'new-password');
    }

    public function testASuperAdminEditingAUserWithoutAPasswordKeepsTheirSessions(): void
    {
        $sessions = $this->createMock(SessionFactory::class);
        $sessions->expects($this->never())->method('expireByUserId');
        $sessions->expects($this->never())->method('expireByUserIdExceptSessionId');

        $this->adminEdit($sessions, self::USER_ID, '');
    }

    public function testAForcedPasswordChangeEndsMyOtherSessions(): void
    {
        $sessions = $this->createMock(SessionFactory::class);
        $sessions->expects($this->once())
            ->method('expireByUserIdExceptSessionId')
            ->with(self::USER_ID, session_id());
        $sessions->expects($this->never())->method('expireByUserId');

        $this->forceChangePassword($sessions);
    }

    public function testChangingMyPasswordInMyProfileRevokesTheApplicationsIApproved(): void
    {
        $this->editProfile(
            $this->createMock(SessionFactory::class),
            ['newPassword' => 'new-password', 'retypeNewPassword' => 'new-password'],
            $this->applicationsRevokedFor(self::USER_ID)
        );
    }

    public function testSavingMyProfileWithoutANewPasswordKeepsMyApplications(): void
    {
        $this->editProfile($this->createMock(SessionFactory::class), [], $this->applicationsKept());
    }

    public function testASuperAdminSettingAUsersPasswordRevokesTheApplicationsTheyApproved(): void
    {
        $this->adminEdit(
            $this->createMock(SessionFactory::class),
            self::USER_ID,
            'new-password',
            $this->applicationsRevokedFor(self::USER_ID)
        );
    }

    public function testASuperAdminEditingAUserWithoutAPasswordKeepsTheirApplications(): void
    {
        $this->adminEdit($this->createMock(SessionFactory::class), self::USER_ID, '', $this->applicationsKept());
    }

    public function testAForcedPasswordChangeRevokesTheApplicationsIApproved(): void
    {
        $this->forceChangePassword(
            $this->createMock(SessionFactory::class),
            $this->applicationsRevokedFor(self::USER_ID)
        );
    }

    private function applicationsRevokedFor(int $userId): ApplicationFactory
    {
        $applications = $this->createMock(ApplicationFactory::class);
        $applications->method('getAuthorisedByUserId')->with($userId)->willReturn(self::APPLICATIONS);

        $expected = array_map(
            fn ($application) => [$application['id'], $application['name'], $userId, 'Password changed'],
            self::APPLICATIONS
        );
        $applications->expects($this->exactly(count($expected)))
            ->method('revokeAccess')
            ->willReturnCallback(function (...$arguments) use (&$expected) {
                $this->assertSame(array_shift($expected), $arguments);
            });

        return $applications;
    }

    private function applicationsKept(): ApplicationFactory
    {
        $applications = $this->createMock(ApplicationFactory::class);
        $applications->expects($this->never())->method('getAuthorisedByUserId');
        $applications->expects($this->never())->method('revokeAccess');

        return $applications;
    }

    private function forceChangePassword(SessionFactory $sessions, ?ApplicationFactory $applications = null): void
    {
        $user = $this->user(self::USER_ID);
        $user->isPasswordChangeRequired = 1;
        $user->method('checkPassword')->willThrowException(new AccessDeniedException());

        $this->controller($sessions, $user, applications: $applications)->forceChangePassword(
            $this->request('PUT', '/user/password/forceChange', [
                'newPassword' => 'new-password',
                'retypeNewPassword' => 'new-password',
            ]),
            $this->response()
        );
    }

    private function editProfile(
        SessionFactory $sessions,
        array $params,
        ?ApplicationFactory $applications = null
    ): void {
        $params += ['password' => 'old-password', 'twoFactorTypeId' => 0];

        $this->controller($sessions, $this->user(self::USER_ID), applications: $applications)->editProfile(
            $this->request('PUT', '/user/profile/edit', $params),
            $this->response()
        );
    }

    private function adminEdit(
        SessionFactory $sessions,
        int $userId,
        string $password,
        ?ApplicationFactory $applications = null
    ): void {
        $admin = $this->user(self::ADMIN_ID);
        $admin->userTypeId = 1;
        $admin->method('isSuperAdmin')->willReturn(true);
        $admin->method('checkEditable')->willReturn(true);

        $userFactory = $this->createMock(UserFactory::class);
        $userFactory->method('getById')->with($userId)->willReturn($this->user($userId));

        $userGroupFactory = $this->createMock(UserGroupFactory::class);
        $userGroupFactory->method('getHomepageByName')->willReturn(new Homepage('statusdashboard.view', null, '', ''));

        $this->controller($sessions, $admin, $userFactory, $userGroupFactory, $applications)->edit(
            $this->request('PUT', '/user/' . $userId, [
                'userName' => 'pwtest',
                'homePageId' => 'statusdashboard.view',
                'userTypeId' => 3,
                'newPassword' => $password,
                'retypeNewPassword' => $password,
            ]),
            $this->response(),
            $userId
        );
    }

    private function user(int $userId): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->userId = $userId;
        $user->userTypeId = 3;

        return $user;
    }

    private function controller(
        SessionFactory $sessions,
        User $currentUser,
        ?UserFactory $userFactory = null,
        ?UserGroupFactory $userGroupFactory = null,
        ?ApplicationFactory $applications = null
    ): UserController {
        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getUser')->willReturn($currentUser);
        $base->method('getSanitizer')->willReturn(new SanitizerService());
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));

        $controller = new UserController(
            $userFactory ?? $this->createMock(UserFactory::class),
            $this->createMock(UserTypeFactory::class),
            $userGroupFactory ?? $this->createMock(UserGroupFactory::class),
            $this->createMock(PermissionFactory::class),
            $applications ?? $this->createMock(ApplicationFactory::class),
            $sessions,
            $this->createMock(MediaService::class),
            $this->createMock(BrandServiceInterface::class)
        );
        $controller->useBaseDependenciesService($base);
        $controller->setNoOutput();

        return $controller;
    }

    private function request(string $method, string $uri, array $params): ServerRequest
    {
        return new ServerRequest((new PsrServerRequest($method, $uri))->withParsedBody($params));
    }

    private function response(): Response
    {
        return new Response(new PsrResponse(), new HttpFactory());
    }
}
