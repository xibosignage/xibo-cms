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

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\ServerRequest as PsrServerRequest;
use Psr\Http\Message\RequestInterface;
use Slim\Http\Response;
use Slim\Http\ServerRequest;
use Stash\Driver\Ephemeral;
use Stash\Pool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Controller\Base;
use Xibo\Controller\Display;
use Xibo\Controller\DisplayClaim;
use Xibo\Entity\Notification;
use Xibo\Entity\User;
use Xibo\Entity\UserGroup;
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
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LibraryStorageRegistryInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Service\PlayerActionServiceInterface;
use Xibo\Storage\StorageServiceInterface;

/**
 * Runs the two ways a display is given the CMS address: the details an operator types into a Player, and an
 * activation code. Settings are kept in $settings, so what the CMS saves is what it reads next.
 */
trait GivesDisplaysAnAddressTrait
{
    private const SERVER_KEY = 'cms-key';

    /** @var array<string, string> */
    private array $settings = ['SERVER_KEY' => self::SERVER_KEY];

    private string $whitelistHosts = '';

    /** The body of the notification left for the operator while an activation code waits for its Player. */
    private ?string $notificationBody = null;

    private array $originalServer = [];

    /** Opens the CMS on this address, for example in the operator's browser. */
    private function openCmsOn(string $url): void
    {
        $parts = parse_url($url);
        $_SERVER['HTTP_HOST'] = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $_SERVER['HTTPS'] = $parts['scheme'] === 'https' ? 'on' : 'off';
        $_SERVER['SCRIPT_NAME'] = ($parts['path'] ?? '') . '/index.php';
        $_SERVER['REQUEST_URI'] = ($parts['path'] ?? '') . '/display/connect/details';
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    /** What Add Display > Manually Configure shows: ['cmsAddress' => ..., 'cmsKey' => ...]. */
    private function manualDetails(?EventDispatcher $dispatcher = null): array
    {
        $config = $this->addressConfig();
        $controller = new DisplayClaim(
            $this->createMock(DisplayFactory::class),
            new Pool(new Ephemeral()),
            $config,
            $this->createMock(NotificationFactory::class),
            $this->createMock(UserGroupFactory::class),
            $this->createMock(DisplayGroupFactory::class),
            $this->createMock(FolderFactory::class)
        );
        $state = $this->useDependencies($controller, $config, $dispatcher);

        $controller->connectDetails(
            new ServerRequest(new PsrServerRequest('GET', '/display/connect/details')),
            new Response(new PsrResponse(), new HttpFactory())
        );

        return $state->getData();
    }

    /**
     * Adds a display with an activation code and returns the form sent to the authentication service, which the
     * Player collects. Nothing leaves the test.
     */
    private function activationCodeForm(string $code = 'AB12', ?EventDispatcher $dispatcher = null): array
    {
        $sent = [];
        $config = $this->addressConfig(function (RequestInterface $request) use (&$sent): PromiseInterface {
            $this->assertSame('https://auth.signlicence.co.uk/addDetails', (string)$request->getUri());
            parse_str((string)$request->getBody(), $sent[]);
            return Create::promiseFor(new PsrResponse(200, [], '{"message":"Added"}'));
        });

        $userGroupFactory = $this->createMock(UserGroupFactory::class);
        $userGroupFactory->method('query')->willReturn([$this->createMock(UserGroup::class)]);
        $notification = $this->createMock(Notification::class);
        $notification->method('save')->willReturnCallback(function () use ($notification) {
            $this->notificationBody = $notification->body;
        });
        $notificationFactory = $this->createMock(NotificationFactory::class);
        $notificationFactory->method('createEmpty')->willReturn($notification);

        $controller = new Display(
            $this->createMock(StorageServiceInterface::class),
            new Pool(new Ephemeral()),
            $this->createMock(PlayerActionServiceInterface::class),
            $this->createMock(DisplayFactory::class),
            $this->createMock(DisplayGroupFactory::class),
            $this->createMock(DisplayTypeFactory::class),
            $this->createMock(LayoutFactory::class),
            $this->createMock(DisplayProfileFactory::class),
            $this->createMock(DisplayEventFactory::class),
            $this->createMock(RequiredFileFactory::class),
            $this->createMock(TagFactory::class),
            $notificationFactory,
            $userGroupFactory,
            $this->createMock(PlayerVersionFactory::class),
            $this->createMock(DayPartFactory::class),
            $this->createMock(LibraryStorageRegistryInterface::class),
            $this->createMock(FolderFactory::class)
        );
        $this->useDependencies($controller, $config, $dispatcher);

        $controller->addViaCode(
            (new ServerRequest(new PsrServerRequest('POST', '/display/addViaCode')))
                ->withParsedBody(['user_code' => $code]),
            new Response(new PsrResponse(), new HttpFactory())
        );

        $this->assertCount(1, $sent, 'the authentication service is called once');
        return $sent[0];
    }

    /**
     * @param callable|null $http answers outgoing requests, in place of the network
     */
    private function addressConfig(?callable $http = null): ConfigServiceInterface
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getSetting')->willReturnCallback(
            fn ($name, $default = null) => $this->settings[$name] ?? $default
        );
        $config->method('changeSetting')->willReturnCallback(function ($name, $value): void {
            $this->settings[$name] = $value;
        });
        $config->method('getWhitelistHosts')->willReturnCallback(fn () => $this->whitelistHosts);
        $config->method('getHttpsDetectionTrustedProxyIpList')->willReturn([]);
        $config->method('getGuzzleProxy')->willReturnCallback(
            fn ($options = []) => $http === null ? $options : $options + ['handler' => $http]
        );

        return $config;
    }

    private function useDependencies(
        Base $controller,
        ConfigServiceInterface $config,
        ?EventDispatcher $dispatcher
    ): ApplicationState {
        $user = $this->createMock(User::class);
        $user->userId = 7;

        $state = new ApplicationState();
        $dependencies = new BaseDependenciesService();
        $dependencies->setConfig($config);
        $dependencies->setLogger($this->createMock(LogServiceInterface::class));
        $dependencies->setSanitizer(new SanitizerService());
        $dependencies->setUser($user);
        $dependencies->setState($state);
        $dependencies->setDispatcher($dispatcher ?? new EventDispatcher());
        $controller->useBaseDependenciesService($dependencies);
        $controller->setNoOutput();

        return $state;
    }

    private function keepServer(): void
    {
        $this->originalServer = $_SERVER;
    }

    private function restoreServer(): void
    {
        $_SERVER = $this->originalServer;
    }
}
