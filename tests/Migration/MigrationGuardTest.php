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

namespace Xibo\Tests\Migration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * "If the table exists, return" accepts a table left half built by a failed run, and marks the migration done (#2436).
 */
class MigrationGuardTest extends TestCase
{
    private const GUARD = '/if\s*\(\s*\$this->(?:hasTable\([^)]*\)|table\([^)]*\)->exists\(\))\s*\)'
        . '\s*(?:\{[^{}]*)?\breturn\b/';

    public function testNoMigrationReturnsWhenItsTableExists(): void
    {
        $files = glob(__DIR__ . '/../../db/migrations*/*.php');
        $this->assertNotEmpty($files);

        $guarded = array_filter($files, fn (string $file) => $this->hasGuard(file_get_contents($file)));

        $this->assertSame(
            [],
            array_map('basename', array_values($guarded)),
            'Check for each column, index and foreign key instead, so a second run finishes the table.'
        );
    }

    public static function guards(): array
    {
        return [
            'returns when the table exists' => ['if ($this->hasTable(\'a\')) { return; }', true],
            'over several lines' => ["if (\$this->hasTable('a')) {\n    return;\n}", true],
            'after a comment' => ["if (\$this->hasTable('a')) {\n// {x}\n    return;\n}", true],
            'after a statement' => ['if ($this->hasTable(\'a\')) { $this->log(\'a\'); return; }', true],
            'without braces' => ['if ($this->hasTable(\'a\')) return;', true],
            'with exists()' => ['if ($this->table(\'a\')->exists()) { return; }', true],
            'returns when it is missing' => ['if (!$this->hasTable(\'a\')) { return; }', false],
            'drops it when there' => ['if ($this->hasTable(\'a\')) { $this->table(\'a\')->drop(); } return;', false],
        ];
    }

    #[DataProvider('guards')]
    public function testTheCheckFindsOnlyThatGuard(string $code, bool $expected): void
    {
        $this->assertSame($expected, $this->hasGuard('<?php ' . $code));
    }

    private function hasGuard(string $code): bool
    {
        $withoutComments = '';
        foreach (\PhpToken::tokenize($code) as $token) {
            $withoutComments .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text;
        }

        return preg_match(self::GUARD, $withoutComments) === 1;
    }
}
