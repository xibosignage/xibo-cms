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

namespace Xibo\Tests\Helper;

use PHPUnit\Framework\TestCase;
use Xibo\Helper\Environment;

class EnvironmentTest extends TestCase
{
    private string $path;

    private string $gitDir;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'xibo-version-');
        $this->gitDir = sys_get_temp_dir() . '/xibo-git-' . uniqid();
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }

        if (is_file($this->gitDir . '/HEAD')) {
            unlink($this->gitDir . '/HEAD');
        }

        if (is_dir($this->gitDir)) {
            rmdir($this->gitDir);
        } elseif (is_file($this->gitDir)) {
            unlink($this->gitDir);
        }
    }

    public function testReadsStampedVersion()
    {
        // As written by the Dockerfile: echo adds a trailing newline.
        file_put_contents($this->path, "2026.09.01\n");

        $this->assertSame('2026.09.01', Environment::readVersionFile($this->path));
    }

    public function testMissingFileHasNoVersion()
    {
        unlink($this->path);

        $this->assertNull(Environment::readVersionFile($this->path));
    }

    public function testEmptyFileHasNoVersion()
    {
        file_put_contents($this->path, "  \n");

        $this->assertNull(Environment::readVersionFile($this->path));
    }

    public function testDirectoryHasNoVersion()
    {
        $this->assertNull(Environment::readVersionFile(sys_get_temp_dir()));
    }

    public function testReadsBranch()
    {
        $this->writeHead("ref: refs/heads/feature/version-branch\n");

        $this->assertSame('feature/version-branch', Environment::readGitHead($this->gitDir));
    }

    public function testDetachedHeadReadsShortSha()
    {
        $this->writeHead("dde0868ae1b2c3d4e5f60718293a4b5c6d7e8f90\n");

        $this->assertSame('dde0868', Environment::readGitHead($this->gitDir));
    }

    public function testUnknownHeadHasNoBranch()
    {
        $this->writeHead("ref: refs/remotes/origin/main\n");

        $this->assertNull(Environment::readGitHead($this->gitDir));
    }

    public function testWorktreeHasNoBranch()
    {
        // A worktree's .git is a file pointing at the main repository.
        file_put_contents($this->gitDir, "gitdir: /src/xibo/.git/worktrees/other\n");

        $this->assertNull(Environment::readGitHead($this->gitDir));
    }

    public function testMissingGitHasNoBranch()
    {
        $this->assertNull(Environment::readGitHead($this->gitDir));
    }

    private function writeHead(string $head): void
    {
        mkdir($this->gitDir);
        file_put_contents($this->gitDir . '/HEAD', $head);
    }
}
