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
use Xibo\Factory\CommandFactory;
use Xibo\Factory\DisplayProfileFactory;
use Xibo\Service\ConfigServiceInterface;

/**
 * Tests the Action Bar settings in each display profile type's definition.
 */
class DisplayProfileActionBarSettingsTest extends TestCase
{
    /**
     * The Electron player (linux and windows) shows the action bar, Timed, for 5 seconds by default.
     */
    public function testLinuxAndWindowsHaveTheActionBarSettings(): void
    {
        foreach (['linux', 'windows'] as $type) {
            $settings = $this->settings($type);

            $this->assertSame(1, $settings['actionBarMode']['default'] ?? null, $type);
            $this->assertSame(5, $settings['actionBarDisplayDuration']['default'] ?? null, $type);
            $this->assertArrayNotHasKey('actionBarIntent', $settings, $type);
        }
    }

    public function testOtherTypesKeepTheirActionBarSettings(): void
    {
        foreach (['android', 'lg', 'sssp', 'hisense'] as $type) {
            $settings = $this->settings($type);

            $this->assertSame(1, $settings['actionBarMode']['default'] ?? null, $type);
            $this->assertSame(30, $settings['actionBarDisplayDuration']['default'] ?? null, $type);
        }

        $this->assertArrayHasKey('actionBarIntent', $this->settings('android'));
        $this->assertArrayNotHasKey('actionBarMode', $this->settings('chromeOS'));
    }

    /**
     * The display profile definition for a player type, keyed by setting name.
     */
    private function settings(string $type): array
    {
        $config = $this->createMock(ConfigServiceInterface::class);
        $config->method('getSetting')->willReturnCallback(fn ($setting, $default = null) => $default);
        $factory = new DisplayProfileFactory($config, $this->createMock(CommandFactory::class));

        $settings = [];
        foreach ($factory->loadForType($type) as $setting) {
            $settings[$setting['name']] = $setting;
        }

        return $settings;
    }
}
