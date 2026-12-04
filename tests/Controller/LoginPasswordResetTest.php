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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Slim\Interfaces\RouteParserInterface;
use Slim\Routing\RouteContext;
use Slim\Routing\RoutingResults;
use Stash\Driver\Ephemeral;
use Psr\Cache\CacheItemInterface;
use Stash\Pool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Controller\Login;
use Xibo\Entity\User;
use Xibo\Factory\UserFactory;
use Xibo\Helper\ApplicationState;
use Xibo\Helper\SanitizerService;
use Xibo\Helper\Session;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\BrandServiceInterface;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Support\Exception\AccessDeniedException;

/**
 * Who can get a password reset link, and what using one does.
 */
class LoginPasswordResetTest extends TestCase
{
    private const NONCE_KEY = 'user-reset-password-abc';

    protected function setUp(): void
    {
        $_SESSION = [];
    }

    public static function forgottenProvider(): array
    {
        return [
            'user' => ['On', [], false, true],
            'retired user' => ['On', ['retired' => 1], false, false],
            'super admin, On' => ['On', ['userTypeId' => 1], true, true],
            'super admin, On except Admin' => ['On except Admin', ['userTypeId' => 1], true, false],
            'group admin, On except Admin' => ['On except Admin', ['userTypeId' => 2], false, true],
        ];
    }

    #[DataProvider('forgottenProvider')]
    public function testForgottenPasswordSendsALinkOnlyWhenAllowed(
        string $setting,
        array $properties,
        bool $isSuperAdmin,
        bool $linkCreated
    ): void {
        $pool = $this->recordingPool();
        $factory = $this->createMock(UserFactory::class);
        $factory->method('getByLoginIdentifier')->willReturn($this->user($properties, $isSuperAdmin));

        // The mail can't be sent here; the link is stored before that.
        set_error_handler(fn () => true);
        try {
            $response = $this->controller($setting, $factory, $pool)->forgottenPassword(
                $this->request('POST', '/login/forgotten', ['username' => 'someone']),
                $this->response()
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame($linkCreated, $this->linkCreated($pool));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('ok', json_decode((string)$response->getBody(), true)['status']);
    }

    public function testResetLinkSignsInAUser(): void
    {
        $session = $this->session();
        $session->expects($this->once())->method('setUser')->with(5);

        $response = $this->useLink('On', $this->user(), $session);

        $this->assertSame(302, $response->getStatusCode());
    }

    public static function refusedProvider(): array
    {
        return [
            'retired user' => ['On', ['retired' => 1], false],
            'super admin, On except Admin' => ['On except Admin', ['userTypeId' => 1], true],
            'reminders switched off' => ['Off', [], false],
        ];
    }

    #[DataProvider('refusedProvider')]
    public function testResetLinkRefusesAUserWhoCannotUseIt(
        string $setting,
        array $properties,
        bool $isSuperAdmin
    ): void {
        $config = $this->loginConfig($this->useLink(
            $setting,
            $this->user($properties, $isSuperAdmin),
            $this->sessionNeverSignedIn()
        ));

        $this->assertSame('This link has expired.', $config['loginError']);
        $this->assertFalse($config['tfaRequired']);
        $this->assertArrayNotHasKey('tfaUsername', $_SESSION);
    }

    public function testResetLinkAsksForTheTwoFactorCodeThenForcesAPasswordChange(): void
    {
        $user = $this->twoFactorUser();
        $user->expects($this->once())->method('touch')->with(true);

        $config = $this->loginConfig($this->useLink('On', $user, $this->sessionNeverSignedIn()));

        $this->assertTrue($config['tfaRequired']);
        $this->assertSame('', $config['loginError']);
        $this->assertSame('someone', $_SESSION['tfaUsername']);

        $session = $this->session();
        $session->expects($this->once())->method('expireAllSessionsForUser')->with(5);
        $session->expects($this->once())->method('setUser')->with(5);

        $result = $this->enterRecoveryCode($user, $session);

        $this->assertSame('ok', $result['status']);
        $this->assertTrue($result['isPasswordChangeRequired']);
        $this->assertArrayNotHasKey('tfaPasswordReset', $_SESSION);
    }

    public function testTwoFactorSignInWithoutAResetLinkIsUnchanged(): void
    {
        $_SESSION['tfaUsername'] = 'someone';
        $user = $this->twoFactorUser();
        $user->expects($this->once())->method('touch')->with(false);

        $session = $this->session();
        $session->expects($this->never())->method('expireAllSessionsForUser');
        $session->expects($this->once())->method('setUser')->with(5);

        $result = $this->enterRecoveryCode($user, $session);

        $this->assertSame('ok', $result['status']);
        $this->assertFalse($result['isPasswordChangeRequired']);
    }

    public function testAnAbandonedResetLinkDoesNotForceAPasswordChangeLater(): void
    {
        $user = $this->twoFactorUser();
        $user->expects($this->once())->method('touch')->with(false);

        $this->useLink('On', $user, $this->sessionNeverSignedIn());

        $factory = $this->createMock(UserFactory::class);
        $factory->method('getByLoginIdentifier')->willReturn($user);

        $response = $this->controller('On', $factory, new Pool(new Ephemeral()))->login(
            $this->request('POST', '/login', ['username' => 'someone', 'password' => 'password']),
            $this->response()
        );

        $this->assertSame('2fa_required', json_decode((string)$response->getBody(), true)['status']);
        $this->assertArrayNotHasKey('tfaPasswordReset', $_SESSION);

        $session = $this->session();
        $session->expects($this->never())->method('expireAllSessionsForUser');

        $this->assertFalse($this->enterRecoveryCode($user, $session)['isPasswordChangeRequired']);
    }

    public function testARetiredUserCannotFinishTheTwoFactorStep(): void
    {
        $_SESSION['tfaUsername'] = 'someone';
        $user = $this->user([
            'retired' => 1,
            'twoFactorTypeId' => 2,
            'twoFactorRecoveryCodes' => json_encode(['recovery-1']),
        ]);

        $this->expectException(AccessDeniedException::class);
        $this->enterRecoveryCode($user, $this->sessionNeverSignedIn());
    }

    private function twoFactorUser(): User&MockObject
    {
        return $this->user([
            'twoFactorTypeId' => 2,
            'twoFactorRecoveryCodes' => json_encode(['recovery-1']),
            'isPasswordChangeRequired' => 0,
        ]);
    }

    private function enterRecoveryCode(User $user, Session $session): array
    {
        $factory = $this->createMock(UserFactory::class);
        $factory->method('getByName')->with('someone')->willReturn($user);

        $response = $this->controller('On', $factory, new Pool(new Ephemeral()), $session)->twoFactorAuthValidate(
            $this->request('POST', '/tfa', ['recoveryCode' => 'recovery-1']),
            $this->response()
        );

        return json_decode((string)$response->getBody(), true);
    }

    private function useLink(string $setting, User $user, Session $session): Response
    {
        $pool = new Pool(new Ephemeral());
        $item = $pool->getItem('/nonce/' . self::NONCE_KEY);
        $item->set(['action' => self::NONCE_KEY, 'hash' => password_hash('secret', PASSWORD_DEFAULT), 'userId' => 5]);
        $pool->save($item);

        $factory = $this->createMock(UserFactory::class);
        $factory->method('getById')->willReturn($user);

        $response = $this->controller($setting, $factory, $pool, $session)->loginForm(
            $this->request('GET', '/login', ['nonce' => self::NONCE_KEY . '::secret']),
            $this->response()
        );

        $this->assertTrue($pool->getItem('/nonce/' . self::NONCE_KEY)->isMiss(), 'The link was used up.');

        return $response;
    }

    private function loginConfig(Response $response): array
    {
        return json_decode(json_decode((string)$response->getBody(), true)['loginConfigJson'], true);
    }

    private function user(array $properties = [], bool $isSuperAdmin = false): User&MockObject
    {
        $user = $this->createMock(User::class);
        $user->method('isSuperAdmin')->willReturn($isSuperAdmin);
        foreach (array_merge([
            'userId' => 5,
            'userName' => 'someone',
            'email' => 'someone@example.com',
            'userTypeId' => 3,
            'retired' => 0,
            'twoFactorTypeId' => 0,
        ], $properties) as $name => $value) {
            $user->{$name} = $value;
        }

        return $user;
    }

    /**
     * Session::get() is static, so it stays real.
     */
    private function session(): Session&MockObject
    {
        return $this->getMockBuilder(Session::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setUser', 'regenerateSessionId', 'setIsExpired', 'expireAllSessionsForUser', 'persist'])
            ->getMock();
    }

    private function sessionNeverSignedIn(): Session
    {
        $session = $this->session();
        $session->expects($this->never())->method('regenerateSessionId');
        $session->expects($this->never())->method('setUser');

        return $session;
    }

    /**
     * A pool that remembers the keys it saved.
     */
    private function recordingPool(): Pool
    {
        return new class (new Ephemeral()) extends Pool {
            public array $savedKeys = [];

            public function save(CacheItemInterface $item): bool
            {
                $this->savedKeys[] = $item->getKey();
                return parent::save($item);
            }
        };
    }

    private function linkCreated(Pool $pool): bool
    {
        foreach ($pool->savedKeys as $key) {
            if (str_contains($key, 'user-reset-password-')) {
                return true;
            }
        }

        return false;
    }

    private function controller(
        string $setting,
        UserFactory $factory,
        Pool $pool,
        ?Session $session = null
    ): Login {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getSetting')->willReturnCallback(fn ($name) => match ($name) {
            'PASSWORD_REMINDER_ENABLED' => $setting,
            'mail_from' => 'cms@example.com',
            default => null,
        });
        $config->method('rootUri')->willReturn('/');

        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getConfig')->willReturn($config);
        $base->method('getSanitizer')->willReturn(new SanitizerService());
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));
        $base->method('getDispatcher')->willReturn(new EventDispatcher());
        $base->method('getState')->willReturn(new ApplicationState());

        $controller = new Login(
            $session ?? $this->createMock(Session::class),
            $factory,
            $pool,
            $this->createMock(BrandServiceInterface::class)
        );
        $controller->useBaseDependenciesService($base);

        return $controller;
    }

    private function request(string $method, string $path, array $params): ServerRequest
    {
        $routeParser = $this->createMock(RouteParserInterface::class);
        $routeParser->method('urlFor')->willReturnCallback(fn ($route) => '/' . $route);

        $psr = (new PsrServerRequest($method, $path))
            ->withAttribute('_entryPoint', 'json')
            ->withAttribute('ip_address', '203.0.113.5')
            ->withAttribute(RouteContext::ROUTE_PARSER, $routeParser)
            ->withAttribute(RouteContext::ROUTING_RESULTS, $this->createMock(RoutingResults::class))
            ->withAttribute(RouteContext::BASE_PATH, '');

        $psr = $method === 'GET' ? $psr->withQueryParams($params) : $psr->withParsedBody($params);

        return new ServerRequest($psr);
    }

    private function response(): Response
    {
        return new Response(new PsrResponse(), new HttpFactory());
    }
}
