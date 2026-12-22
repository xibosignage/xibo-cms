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
use Stash\Pool;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Controller\DataSet as DataSetController;
use Xibo\Entity\DataSet;
use Xibo\Entity\User;
use Xibo\Factory\DataSetColumnFactory;
use Xibo\Factory\DataSetFactory;
use Xibo\Factory\FolderFactory;
use Xibo\Factory\PermissionFactory;
use Xibo\Factory\UserFactory;
use Xibo\Helper\ApplicationState;
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\DisplayNotifyServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Storage\StorageServiceInterface;
use Xibo\Support\Exception\AccessDeniedException;
use Xibo\Support\Exception\InvalidArgumentException;
use Xibo\Support\Exception\NotFoundException;

/**
 * Responses leave the remote credentials out, so saving or testing a DataSet works without sending them back.
 */
class DataSetRemoteCredentialsTest extends TestCase
{
    private const SAVED = [
        'username' => 'remote-user',
        'password' => 'remote-password',
        'customHeaders' => 'X-Key: remote-key',
    ];
    private const OTHER_SERVER = 'https://other.example.com/prices';

    private ApplicationState $state;
    private string $savedUri = 'https://api.example.com/prices';

    /** @var array|null the parameters of the last write to the dataset table */
    private ?array $written = null;

    protected function setUp(): void
    {
        $this->state = new ApplicationState();
    }

    /**
     * @dataProvider edits
     */
    public function testEdit(array $params, array $expected): void
    {
        $this->edit($params);

        $this->assertEquals($expected, array_intersect_key($this->written, self::SAVED));
        $this->assertStringNotContainsString('remote-', json_encode($this->state->getData()));
    }

    public static function edits(): array
    {
        $cleared = ['username' => '', 'password' => '', 'customHeaders' => ''];
        $new = ['username' => 'new-user', 'password' => 'new-password', 'customHeaders' => 'X-New: 1'];

        return [
            'not sent keeps them' => [[], self::SAVED],
            'null keeps them' => [['username' => null, 'password' => null, 'customHeaders' => null], self::SAVED],
            'empty clears them' => [$cleared, $cleared],
            'new values replace them' => [$new, $new],
            'one new value keeps the others' => [
                ['password' => 'new-password'],
                ['password' => 'new-password'] + self::SAVED,
            ],
            'no authentication clears the login' => [
                ['authentication' => 'none'],
                ['username' => null, 'password' => null] + self::SAVED,
            ],
            'bearer clears the username' => [['authentication' => 'bearer'], ['username' => null] + self::SAVED],
            'another path on the same server keeps them' => [
                ['uri' => 'https://API.example.com:443/stock?page=1'],
                self::SAVED,
            ],
            'another server with new values' => [['uri' => self::OTHER_SERVER] + $new, $new],
            'another server with everything cleared' => [['uri' => self::OTHER_SERVER] + $cleared, $cleared],
        ];
    }

    /**
     * @dataProvider otherServers
     */
    public function testEditAsksForThemAgainForAnotherServer(array $params, string $property): void
    {
        try {
            $this->edit($params);
            $this->fail('The saved credentials were kept for another server');
        } catch (InvalidArgumentException $e) {
            $this->assertSame($property, (new \ReflectionMethod($e, 'getErrorData'))->invoke($e)['property']);
            $this->assertNull($this->written);
        }
    }

    public static function otherServers(): array
    {
        return [
            'another host' => [['uri' => self::OTHER_SERVER], 'username'],
            'another port' => [['uri' => 'https://api.example.com:8443/prices'], 'username'],
            'without encryption' => [['uri' => 'http://api.example.com/prices'], 'username'],
            'a host ending in a column value' => [['uri' => 'https://api.example.com{{COL.Host}}/'], 'username'],
            'the host as a username' => [['uri' => 'https://api.example.com@other.example.com/'], 'username'],
            'password missing' => [['uri' => self::OTHER_SERVER, 'username' => 'new-user'], 'password'],
            'custom headers missing' => [
                ['uri' => self::OTHER_SERVER, 'username' => 'new-user', 'password' => 'new-password'],
                'customHeaders',
            ],
            'custom headers missing without authentication' => [
                ['uri' => self::OTHER_SERVER, 'authentication' => 'none'],
                'customHeaders',
            ],
        ];
    }

    public function testAUriWithoutASchemeOnlyKeepsThemWhenUnchanged(): void
    {
        $this->savedUri = 'api.example.com/prices';
        $this->edit(['uri' => $this->savedUri]);
        $this->assertEquals(self::SAVED, array_intersect_key($this->written, self::SAVED));

        $this->expectException(InvalidArgumentException::class);
        $this->edit(['uri' => 'other.example.com/prices']);
    }

    public function testACopyKeepsThem(): void
    {
        $this->controller($this->factory())->copy($this->request(['dataSet' => 'Copy']), $this->response(), 9);

        $this->assertSame(self::SAVED, array_intersect_key($this->written, self::SAVED));
        $this->assertStringNotContainsString('remote-', json_encode($this->state->getData()));
    }

    public function testATestRequestUsesTheSavedValues(): void
    {
        $this->assertSame(self::SAVED, $this->testRequest(['testDataSetId' => 9]));
    }

    public function testATestRequestUsesTheValuesInTheForm(): void
    {
        $new = ['username' => 'new-user', 'password' => 'new-password', 'customHeaders' => 'X-New: 1'];

        $this->assertSame($new, $this->testRequest(['testDataSetId' => 9, 'uri' => self::OTHER_SERVER] + $new));
        $this->assertSame($new, $this->testRequest(['testDataSetId' => 0] + $new));
    }

    public function testATestRequestNeedsEditPermission(): void
    {
        $factory = $this->factory();
        $factory->expects($this->never())->method('callRemoteService');

        $this->expectException(AccessDeniedException::class);
        $this->controller($factory, false)->testRemoteRequest(
            $this->request($this->form(['testDataSetId' => 9])),
            $this->response()
        );
    }

    public function testATestRequestDoesNotSendThemToAnotherServer(): void
    {
        $factory = $this->factory();
        $factory->expects($this->never())->method('callRemoteService');

        $this->expectException(InvalidArgumentException::class);
        $this->controller($factory)->testRemoteRequest(
            $this->request($this->form(['testDataSetId' => 9, 'uri' => self::OTHER_SERVER])),
            $this->response()
        );
    }

    private function edit(array $params): void
    {
        $this->controller($this->factory())->edit($this->request($this->form($params)), $this->response(), 9);
    }

    /**
     * @return array the credentials the remote service was called with
     */
    private function testRequest(array $params): array
    {
        $used = [];
        $factory = $this->factory();
        $factory->expects($this->once())
            ->method('callRemoteService')
            ->willReturnCallback(function (DataSet $dataSet) use (&$used) {
                $used = [
                    'username' => $dataSet->username,
                    'password' => $dataSet->password,
                    'customHeaders' => $dataSet->customHeaders,
                ];

                return (object)['entries' => [], 'number' => 0];
            });

        $this->controller($factory)->testRemoteRequest($this->request($this->form($params)), $this->response());

        return $used;
    }

    private function form(array $params): array
    {
        return $params + [
            'dataSet' => 'Prices',
            'isRemote' => 1,
            'method' => 'GET',
            'uri' => 'https://api.example.com/prices',
            'postData' => '',
            'authentication' => 'basic',
            'sourceId' => 1,
        ];
    }

    private function factory(): DataSetFactory
    {
        $factory = $this->createMock(DataSetFactory::class);
        $factory->method('getByName')->willThrowException(new NotFoundException());
        $factory->method('createEmpty')->willReturnCallback(fn () => $this->dataSet($factory));
        $factory->method('getById')->with(9)->willReturnCallback(fn () => $this->dataSet($factory)->hydrate([
            'dataSetId' => 9,
            'dataSet' => 'Prices',
            'isRemote' => 1,
            'uri' => $this->savedUri,
            'authentication' => 'basic',
            'folderId' => 1,
        ] + self::SAVED));

        return $factory;
    }

    private function dataSet(DataSetFactory $factory): DataSet
    {
        $write = function (string $sql, array $params) {
            if (array_key_exists('password', $params)) {
                $this->written = $params;
            }

            return 10;
        };
        $store = $this->createMock(StorageServiceInterface::class);
        $store->method('insert')->willReturnCallback($write);
        $store->method('update')->willReturnCallback($write);

        $columnFactory = $this->createMock(DataSetColumnFactory::class);
        $columnFactory->method('getByDataSetId')->willReturn([]);

        $notify = $this->createMock(DisplayNotifyServiceInterface::class);
        $notify->method('init')->willReturnSelf();
        $notify->method('collectNow')->willReturnSelf();

        return new DataSet(
            $store,
            $this->createMock(LogServiceInterface::class),
            new EventDispatcher(),
            new SanitizerService(),
            $this->createMock(ConfigServiceInterface::class),
            new Pool(),
            $factory,
            $columnFactory,
            $this->createMock(PermissionFactory::class),
            $notify
        );
    }

    private function controller(DataSetFactory $factory, bool $canEdit = true): DataSetController
    {
        $user = $this->createMock(User::class);
        $user->userId = 3;
        $user->method('checkEditable')->willReturn($canEdit);

        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getUser')->willReturn($user);
        $base->method('getState')->willReturn($this->state);
        $base->method('getSanitizer')->willReturn(new SanitizerService());
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));

        $controller = new DataSetController(
            $factory,
            $this->createMock(DataSetColumnFactory::class),
            $this->createMock(UserFactory::class),
            $this->createMock(FolderFactory::class)
        );
        $controller->useBaseDependenciesService($base);
        $controller->setNoOutput();

        return $controller;
    }

    private function request(array $params): ServerRequest
    {
        return new ServerRequest((new PsrServerRequest('POST', '/dataset'))->withParsedBody($params));
    }

    private function response(): Response
    {
        return new Response(new PsrResponse(), new HttpFactory());
    }
}
