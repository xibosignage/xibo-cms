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
use Xibo\Helper\SanitizerService;
use Xibo\Service\BaseDependenciesService;
use Xibo\Service\ConfigServiceInterface;
use Xibo\Service\LibraryStorageServiceInterface;
use Xibo\Service\LogServiceInterface;

/**
 * "Location of the Manual" was removed, but its row stays and Settings still sends its value on save: it is ignored.
 */
class SettingsHelpBaseTest extends TestCase
{
    public static function leftoverProvider(): array
    {
        return [
            'custom address' => ['https://example.com/manual/'],
            'blank' => [''],
        ];
    }

    #[DataProvider('leftoverProvider')]
    public function testALeftoverManualAddressIsIgnoredOnSave(string $leftover): void
    {
        $changed = [];
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('isSettingEditable')->willReturnCallback(
            fn ($setting) => in_array($setting, ['HELP_BASE', 'QUICK_CHART_URL'])
        );
        $config->method('changeSetting')->willReturnCallback(function ($setting, $value) use (&$changed) {
            $changed[$setting] = $value;
        });

        $this->controller($config)->update(
            new ServerRequest((new PsrServerRequest('PUT', '/admin'))->withParsedBody([
                'HELP_BASE' => $leftover,
                'QUICK_CHART_URL' => 'https://example.com/chart',
            ])),
            new Response(new PsrResponse(), new HttpFactory())
        );

        $this->assertSame(['QUICK_CHART_URL' => 'https://example.com/chart'], $changed);
    }

    private function controller(ConfigServiceInterface $config): Settings
    {
        $user = $this->createMock(User::class);
        $user->method('isSuperAdmin')->willReturn(true);

        $base = $this->createMock(BaseDependenciesService::class);
        $base->method('getUser')->willReturn($user);
        $base->method('getConfig')->willReturn($config);
        $base->method('getSanitizer')->willReturn(new SanitizerService());
        $base->method('getLogger')->willReturn($this->createMock(LogServiceInterface::class));
        $base->method('getDispatcher')->willReturn(new EventDispatcher());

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
