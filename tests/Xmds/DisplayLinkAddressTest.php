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

namespace Xibo\Tests\Xmds;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Xibo\Xmds\Soap5;

/**
 * Which address each player's download links are on, once a CMS has a displays address and some players still connect
 * on the old one.
 *
 * The CDN only fetches from the displays address, so a CDN link has that address inside. Two players are different.
 * A Linux player before v400 never gets the CDN. A ChromeOS player before v418 can't play files linked on another
 * address, so its CDN links keep its own; on the old address, they only download while the CDN still accepts it.
 */
class DisplayLinkAddressTest extends TestCase
{
    use CollectsLinksTrait;

    private const OLD = 'https://acme.xibo.cloud';
    private const DISPLAYS = 'https://acme.displays.cloud';
    private const CDN = 'cdn.example.com/index.php?dl=';

    /**
     * Each player's route with the CDN, without it, and with cloud storage. "own" is the address the player
     * connected on, and "displays" the displays address.
     */
    private const PLAYERS = [
        'Android' => ['android', 413, 'cdn displays', 'cms displays', 'storage'],
        'Windows' => ['windows', 406, 'cdn displays', 'cms displays', 'storage'],
        'Tizen before v420' => ['sssp', 419, 'cdn displays', 'cms displays', 'cms displays'],
        'Tizen from v420' => ['sssp', 420, 'cdn displays', 'cms displays', 'storage'],
        'webOS before v420' => ['lg', 419, 'cdn displays', 'cms displays', 'cms displays'],
        'webOS from v420' => ['lg', 420, 'cdn displays', 'cms displays', 'storage'],
        'Linux before v400' => ['linux', 399, 'cms own', 'cms own', 'cms own'],
        'Linux from v400' => ['linux', 400, 'cdn displays', 'cms displays', 'storage'],
        'ChromeOS before v418' => ['chromeOS', 417, 'cdn own', 'cms own', 'cms own'],
        'ChromeOS from v418' => ['chromeOS', 418, 'cdn displays', 'cms own', 'cms own'],
    ];

    public static function gridProvider(): array
    {
        $cases = [];
        foreach (self::PLAYERS as $player => [$clientType, $clientCode, $withCdn, $withoutCdn, $inStorage]) {
            foreach (['old' => self::OLD, 'displays' => self::DISPLAYS] as $name => $address) {
                $route = fn (string $route) => strtr($route, ['own' => $address, 'displays' => self::DISPLAYS]);
                $case = $player . ' on the ' . $name . ' address, ';
                $cases[$case . 'CDN'] = [$clientType, $clientCode, $address, self::CDN, false, $route($withCdn)];
                $cases[$case . 'no CDN'] = [$clientType, $clientCode, $address, '', false, $route($withoutCdn)];

                // The CDN can only serve what the CMS holds, so it isn't used even when it is set. The player bundle
                // is part of the CMS, so it is never in storage.
                $cases[$case . 'cloud storage'] = [
                    $clientType,
                    $clientCode,
                    $address,
                    self::CDN,
                    true,
                    $route($inStorage),
                    $route($withoutCdn),
                ];
            }
        }
        return $cases;
    }

    #[DataProvider('gridProvider')]
    public function testEveryFileIsOnTheRightRouteAndAddress(
        string $clientType,
        int $clientCode,
        string $address,
        string $cdnUrl,
        bool $isInStorage,
        string $route,
        ?string $bundleRoute = null
    ): void {
        $this->canonicalUrl = self::DISPLAYS;
        $this->cdnUrl = $cdnUrl;
        $this->isInStorage = $isInStorage;
        $this->connectOn($address);
        $display = $this->display($clientType, $clientCode);
        $except = ['bundle.min.js' => $bundleRoute ?? $route];

        $this->assertEveryLinkIs($route, $this->collect($display), $except);
        $this->assertEveryLinkIs($route, $this->collect($display), $except, 'the same from the cached list');
        $this->assertSame(1, $this->builds);
    }

    public static function playerProvider(): array
    {
        return array_map(fn (array $player) => [$player[0], $player[1], $player[2]], self::PLAYERS);
    }

    /**
     * A display that keeps collecting on the old address through a move, with the list it had before still cached.
     */
    #[DataProvider('playerProvider')]
    public function testACachedListIsNotLeftOnTheOldAddressWhenTheCmsMoves(
        string $clientType,
        int $clientCode,
        string $route
    ): void {
        $this->cdnUrl = self::CDN;
        $this->connectOn(self::OLD);
        $display = $this->display($clientType, $clientCode);
        $isLinuxBeforeV400 = $clientType === 'linux' && $clientCode < 400;
        $this->assertEveryLinkIs(($isLinuxBeforeV400 ? 'cms ' : 'cdn ') . self::OLD, $this->collect($display));

        $this->canonicalUrl = self::DISPLAYS;

        $this->assertEveryLinkIs(
            strtr($route, ['own' => self::OLD, 'displays' => self::DISPLAYS]),
            $this->collect($display)
        );
    }

    #[DataProvider('playerProvider')]
    public function testACachedListFollowsTheCdnBeingTurnedOnAndOff(
        string $clientType,
        int $clientCode,
        string $route
    ): void {
        $this->canonicalUrl = self::DISPLAYS;
        $this->connectOn(self::OLD);
        $display = $this->display($clientType, $clientCode);
        $before = $this->routes($this->collect($display));

        $this->cdnUrl = self::CDN;
        $this->assertEveryLinkIs(
            strtr($route, ['own' => self::OLD, 'displays' => self::DISPLAYS]),
            $this->collect($display)
        );

        $this->cdnUrl = '';
        $this->assertEquals($before, $this->routes($this->collect($display)));
    }

    public static function versionProvider(): array
    {
        $own = self::OLD;
        $displays = self::DISPLAYS;
        $cases = [];

        // A display that has not reported a version yet is treated as an old one.
        foreach ([null, '', 0, 417, '417'] as $code) {
            $cases['ChromeOS ' . var_export($code, true)] = ['chromeOS', $code, 'cdn ' . $own];
        }
        foreach ([418, '418', 419, 500] as $code) {
            $cases['ChromeOS ' . var_export($code, true)] = ['chromeOS', $code, 'cdn ' . $displays];
        }
        foreach ([null, '', 0, 109, 399, '399'] as $code) {
            $cases['Linux ' . var_export($code, true)] = ['linux', $code, 'cms ' . $own];
        }
        foreach ([400, '400', 417, 500] as $code) {
            $cases['Linux ' . var_export($code, true)] = ['linux', $code, 'cdn ' . $displays];
        }

        // The version rules are only for ChromeOS and Linux.
        foreach (['android', 'windows', 'sssp', 'lg'] as $clientType) {
            foreach ([null, 100, 399] as $code) {
                $cases[$clientType . ' ' . var_export($code, true)] = [$clientType, $code, 'cdn ' . $displays];
            }
        }
        return $cases;
    }

    #[DataProvider('versionProvider')]
    public function testTheCdnLinkDependsOnThePlayersVersion(string $clientType, mixed $clientCode, string $route): void
    {
        $this->canonicalUrl = self::DISPLAYS;
        $this->cdnUrl = self::CDN;
        $this->connectOn(self::OLD);

        [$url] = $this->playerFileLink($this->display($clientType, $clientCode))
            ->get($this->display($clientType, $clientCode), 'M', 5, '5.mp4');

        $this->assertSame($route, $this->route($url, '5.mp4'));
    }

    public static function upgradeProvider(): array
    {
        return [
            'ChromeOS to v418' => ['chromeOS', 417, 418, 'cdn ' . self::OLD, 'cdn ' . self::DISPLAYS],
            'Linux to v400' => ['linux', 399, 400, 'cms ' . self::OLD, 'cdn ' . self::DISPLAYS],
        ];
    }

    #[DataProvider('upgradeProvider')]
    public function testAPlayerThatChangesVersionGetsItsNewLinksWithoutWaitingForTheCache(
        string $clientType,
        int $before,
        int $after,
        string $routeBefore,
        string $routeAfter
    ): void {
        $this->canonicalUrl = self::DISPLAYS;
        $this->cdnUrl = self::CDN;
        $this->connectOn(self::OLD);

        $this->assertEveryLinkIs($routeBefore, $this->collect($this->display($clientType, $before)));
        $this->assertEveryLinkIs($routeAfter, $this->collect($this->display($clientType, $after)), [], 'upgraded');
        $this->assertEveryLinkIs($routeBefore, $this->collect($this->display($clientType, $before)), [], 'went back');
    }

    public static function waitingProvider(): array
    {
        return [
            'Android' => ['android', 413, 'cdn ' . self::DISPLAYS],
            'Tizen before v420' => ['sssp', 419, 'cdn ' . self::DISPLAYS],
            'Linux before v400' => ['linux', 399, 'cms ' . self::OLD],
            'Linux from v400' => ['linux', 400, 'cdn ' . self::DISPLAYS],
            'ChromeOS before v418' => ['chromeOS', 417, 'cdn ' . self::OLD],
            'ChromeOS from v418' => ['chromeOS', 418, 'cdn ' . self::DISPLAYS],
        ];
    }

    /**
     * While the library is copied to storage, a file still on the CMS's disk is linked as it would be without storage.
     */
    #[DataProvider('waitingProvider')]
    public function testAFileWaitingToBeCopiedToStorageIsLinkedLikeALocalOne(
        string $clientType,
        int $clientCode,
        string $route
    ): void {
        $this->canonicalUrl = self::DISPLAYS;
        $this->cdnUrl = self::CDN;
        $this->isInStorage = true;
        $this->isMediaWaiting = true;
        $this->connectOn(self::OLD);
        $display = $this->display($clientType, $clientCode);

        $this->assertSame($route, $this->route($this->collect($display)['5.mp4'], '5.mp4'));
        $this->assertSame($route, $this->route($this->collect($display)['5.mp4'], '5.mp4'), 'from the cached list');
    }

    #[DataProvider('playerProvider')]
    public function testAnOlderXmdsVersionGivesTheSameLinks(string $clientType, int $clientCode, string $route): void
    {
        $this->canonicalUrl = self::DISPLAYS;
        $this->cdnUrl = self::CDN;
        $this->connectOn(self::OLD);
        $display = $this->display($clientType, $clientCode);
        $route = strtr($route, ['own' => self::OLD, 'displays' => self::DISPLAYS]);

        $this->assertEveryLinkIs($route, $this->collect($display, Soap5::class));
        $this->assertEveryLinkIs($route, $this->collect($display, Soap5::class), [], 'from the cached list');
    }

    /**
     * A CMS with one address has nothing to swap, so its players keep the address they connected on.
     */
    #[DataProvider('playerProvider')]
    public function testACmsWithoutADisplaysAddressLinksToTheAddressItWasAskedOn(
        string $clientType,
        int $clientCode
    ): void {
        $this->cdnUrl = self::CDN;
        $isLinuxBeforeV400 = $clientType === 'linux' && $clientCode < 400;

        foreach (['https://cms.example.com', 'https://cms.example.com/xibo'] as $address) {
            $this->connectOn($address);
            $this->assertEveryLinkIs(
                ($isLinuxBeforeV400 ? 'cms ' : 'cdn ') . $address,
                $this->collect($this->display($clientType, $clientCode))
            );
        }
    }
}
