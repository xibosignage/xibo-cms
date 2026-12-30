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
use Symfony\Component\EventDispatcher\EventDispatcher;
use Xibo\Controller\Settings;
use Xibo\Entity\User;
use Xibo\Factory\LayoutFactory;
use Xibo\Factory\TransitionFactory;
use Xibo\Factory\UserFactory;
use Xibo\Factory\UserGroupFactory;
use Xibo\Helper\CanonicalUrl;
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\ConfigService;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LibraryStorageServiceInterface;
use Xibo\Service\LogServiceInterface;
use Xibo\Support\Exception\InvalidArgumentException;

/**
 * Saving the canonical URL in Settings: an http(s) URL without its trailing slash, or empty, and left alone when it
 * can't be changed.
 */
class SettingsCanonicalUrlTest extends TestCase
{
    public static function savedProvider(): array
    {
        return [
            'URL' => ['https://cms.example.com', 'https://cms.example.com'],
            'trailing slash and spaces' => [' https://cms.example.com/cms/ ', 'https://cms.example.com/cms'],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('savedProvider')]
    public function testSavesTheCanonicalUrl(string $value, string $expected): void
    {
        $config = $this->config();
        $config->expects($this->once())->method('changeSetting')->with(CanonicalUrl::SETTING, $expected);

        $this->update($config, $value);
    }

    public static function rejectedProvider(): array
    {
        return [
            'no scheme' => ['cms.example.com'],
            'not http' => ['ftp://cms.example.com'],
        ];
    }

    #[DataProvider('rejectedProvider')]
    public function testRejectsAnAddressThatIsNotAUrl(string $value): void
    {
        $config = $this->config();
        $config->expects($this->never())->method('changeSetting');

        $this->expectException(InvalidArgumentException::class);
        $this->update($config, $value);
    }

    /** The Settings page shows this message, so it has to say what to type. */
    public function testARefusedAddressSaysWhatToEnter(): void
    {
        try {
            $this->update($this->config(), 'cms.example.com');
            $this->fail('The address was saved.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Please enter a full address starting with http:// or https://', $e->getMessage());
            $this->assertSame(
                CanonicalUrl::SETTING,
                json_decode((string)$e->generateHttpResponse(new PsrResponse())->getBody(), true)['property'],
                'the answer names the field'
            );
        }
    }

    /** Displays move to a new address with this, so the audit log has to show who changed it, and from what. */
    public function testAChangedAddressIsAudited(): void
    {
        $config = $this->config();
        $config->method('getSetting')->willReturn('https://old.example.com');
        $log = $this->createMock(LogServiceInterface::class);
        $log->expects($this->once())->method('audit')->with('Settings', 0, 'Updated', [
            CanonicalUrl::SETTING => 'https://old.example.com > https://cms.example.com',
        ]);

        $this->update($config, 'https://cms.example.com/', new EventDispatcher(), $log);
    }

    public function testTheSameAddressIsNotAudited(): void
    {
        $config = $this->config();
        $config->method('getSetting')->willReturn('https://cms.example.com');
        $log = $this->createMock(LogServiceInterface::class);
        $log->expects($this->never())->method('audit');

        $this->update($config, 'HTTPS://CMS.example.com/', new EventDispatcher(), $log);
    }

    public function testLeavesALockedCanonicalUrl(): void
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('isSettingEditable')->willReturn(false);
        $config->expects($this->never())->method('changeSetting');

        $this->update($config, 'https://cms.example.com');
    }

    public function testShowsTheCanonicalUrl(): void
    {
        $setting = $this->get(new EventDispatcher())['settings'][CanonicalUrl::SETTING];

        $this->assertSame(1, $setting['userSee']);
        $this->assertSame(1, $setting['userChange']);
    }

    private function get(EventDispatcher $dispatcher): array
    {
        $config = $this->createMock(ConfigService::class);
        $config->method('getAllSettingsWithMeta')->willReturn([
            CanonicalUrl::SETTING => ['value' => '', 'userSee' => 1, 'userChange' => 1],
        ]);

        $response = $this->controller($config, $dispatcher)->get(
            new ServerRequest(new PsrServerRequest('GET', '/admin')),
            new Response(new PsrResponse(), new HttpFactory())
        );

        return json_decode((string)$response->getBody(), true);
    }

    private function config(): ConfigServiceInterface&MockObject
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('isSettingEditable')->willReturnCallback(fn ($setting) => $setting === CanonicalUrl::SETTING);

        return $config;
    }

    private function update(
        ConfigServiceInterface $config,
        string $value,
        EventDispatcher $dispatcher = new EventDispatcher(),
        ?LogServiceInterface $log = null
    ): void {
        $this->controller($config, $dispatcher, $log)->update(
            new ServerRequest(
                (new PsrServerRequest('PUT', '/admin'))->withParsedBody([CanonicalUrl::SETTING => $value])
            ),
            new Response(new PsrResponse(), new HttpFactory())
        );
    }

    private function controller(
        ConfigServiceInterface $config,
        EventDispatcher $dispatcher,
        ?LogServiceInterface $log = null
    ): Settings {
        $user = $this->createMock(User::class);
        $user->method('isSuperAdmin')->willReturn(true);

        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getUser')->willReturn($user);
        $base->method('getConfig')->willReturn($config);
        $base->method('getSanitizer')->willReturn(new SanitizerService());
        $base->method('getLogger')->willReturn($log ?? $this->createMock(LogServiceInterface::class));
        $base->method('getDispatcher')->willReturn($dispatcher);

        $controller = new Settings(
            $this->createMock(LayoutFactory::class),
            $this->createMock(UserGroupFactory::class),
            $this->createMock(TransitionFactory::class),
            $this->createMock(UserFactory::class),
            $this->createMock(LibraryStorageServiceInterface::class)
        );
        $controller->useBaseDependenciesService($base);

        return $controller;
    }
}
