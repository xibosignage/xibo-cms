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

namespace Xibo\Tests\Service;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Xibo\Service\HelpService;

/**
 * The guides the Help menu gets: the manual's address goes in front of relative ones, and only the CMS's own guide
 * file is read.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class HelpServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/' . uniqid('help_', true);
        mkdir($this->root . '/custom', 0700, true);
        // HelpService finds this constant before the global one, so the CMS's own guide files aren't touched.
        define('Xibo\Service\PROJECT_ROOT', $this->root);
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...glob($this->root . '/*.yaml'), ...glob($this->root . '/custom/*.yaml')]);
        rmdir($this->root . '/custom');
        rmdir($this->root);
    }

    public function testOnlyRelativeGuidesGetTheManualAddress(): void
    {
        $this->writeGuides('/help-links.yaml', [
            'Relative' => 'layouts.html',
            'Full' => 'https://example.com/layouts',
        ]);

        $service = new HelpService();
        $links = $service->getLinksForPage('layout.view');

        $this->assertStringStartsWith('https://', $service->getLandingPage());
        $this->assertSame(
            [$service->getLandingPage() . 'layouts.html', 'https://example.com/layouts'],
            array_column($links, 'url')
        );
    }

    public function testACustomGuideFileIsIgnored(): void
    {
        $this->writeGuides('/help-links.yaml', ['Built in' => 'layouts.html']);
        $this->writeGuides('/custom/help-links.yaml', ['Custom' => 'custom.html']);

        $links = (new HelpService())->getLinksForPage('layout.view');

        $this->assertSame(['Built in'], array_column($links, 'title'));
    }

    public function testWithoutAGuideFileThereAreNoGuides(): void
    {
        $this->assertSame([], (new HelpService())->getLinksForPage('layout.view'));
    }

    /**
     * @param array<string, string> $guides each guide's address by title
     */
    private function writeGuides(string $file, array $guides): void
    {
        $yaml = "layout.view:\n";
        foreach ($guides as $title => $url) {
            $yaml .= "  - title: '" . $title . "'\n    url: '" . $url . "'\n";
        }
        file_put_contents($this->root . $file, $yaml);
    }
}
