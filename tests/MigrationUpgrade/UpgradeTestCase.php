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

namespace Xibo\Tests\MigrationUpgrade;

use PHPUnit\Framework\TestCase;

/**
 * Upgrades real MySQL databases, starting from the last migration before 2026.12.58, whose upgrade failed on older
 * CMSs (#2436). Every later migration runs too, so new ones are covered without a new test.
 *
 * Needs MIGRATION_TEST_DB_HOST (with an optional :port), _USER and _PASSWORD for a user that can create databases.
 */
abstract class UpgradeTestCase extends TestCase
{
    protected const BASELINE = '20261208120000';

    // Tables the 2023 utf8mb4 conversion left on their old character set.
    protected const OAUTH_TABLES = ['oauth_clients', 'oauth_scopes', 'oauth_client_scopes', 'oauth_lkclientuser'];

    private const ROOT = __DIR__ . '/../..';

    private const PREFIX = 'xibo_upgrade_';

    private static ?\PDO $server = null;

    /** The schema of a new install, once built. */
    private static ?array $newInstall = null;

    protected \PDO $db;

    private string $database;

    protected function setUp(): void
    {
        if (self::$newInstall === null) {
            // Fail, never skip: a skipped upgrade test looks like a pass.
            $this->assertNotEmpty(getenv('MIGRATION_TEST_DB_HOST'), 'MIGRATION_TEST_DB_HOST is not set');
            self::$server = $this->connect();
            $this->createDatabase('baseline');
            $this->phinx('baseline', 'migrate', '-t', self::BASELINE);
            $this->copyBaseline('new');
            $this->phinx('new', 'migrate');
            self::$newInstall = $this->schema($this->connect('new'));
        }

        $this->database = 'test';
        $this->copyBaseline($this->database);
        $this->db = $this->connect($this->database);
    }

    protected function migrate(?string $target = null): void
    {
        $this->phinx($this->database, 'migrate', ...($target === null ? [] : ['-t', $target]));
    }

    protected function rollBackToBaseline(): void
    {
        $this->phinx($this->database, 'rollback', '-t', self::BASELINE);
    }

    /**
     * @param string[] $tables
     */
    protected function convert(array $tables, string $charset, string $collation): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $this->db->exec('ALTER TABLE `' . $table . '` CONVERT TO CHARACTER SET ' . $charset
                . ' COLLATE ' . $collation);
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @return string[]
     */
    protected function tables(): array
    {
        return $this->db->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
    }

    protected function assertUpgraded(): void
    {
        $files = array_map(
            fn (string $file) => substr(basename($file), 0, 14),
            glob(self::ROOT . '/db/migrations*/[0-9]*.php')
        );
        sort($files);

        $this->assertSame($files, $this->migrated(), 'Every migration is marked done.');
        // Marked done isn't enough: a migration that failed half way and ran again was marked done without its keys.
        $schema = $this->schema($this->db);
        $this->assertSame(
            ['missing' => [], 'extra' => []],
            [
                'missing' => array_values(array_diff(self::$newInstall, $schema)),
                'extra' => array_values(array_diff($schema, self::$newInstall)),
            ],
            'The schema is the one a new install has.'
        );
    }

    /**
     * @return string[] the versions marked done
     */
    protected function migrated(): array
    {
        $versions = $this->db->query('SELECT `version` FROM `phinxlog` ORDER BY `version`');
        return array_map('strval', $versions->fetchAll(\PDO::FETCH_COLUMN));
    }

    protected function collationOf(string $table, string $column): string
    {
        $query = $this->db->prepare('
            SELECT COLLATION_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
        ');
        $query->execute([$table, $column]);
        return (string)$query->fetchColumn();
    }

    /**
     * Columns, indexes and foreign keys, one line each. Collations are left out, as an older CMS keeps its own.
     *
     * @return string[]
     */
    private function schema(\PDO $db): array
    {
        $rows = fn (string $kind, string $sql) => array_map(
            fn (array $row) => $kind . ': ' . implode(' | ', array_map(fn ($value) => $value ?? 'NULL', $row)),
            $db->query($sql)->fetchAll(\PDO::FETCH_NUM)
        );

        $lines = [
            ...$rows('column', '
                SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
                  FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
            '),
            ...$rows('index', '
                SELECT TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE
                  FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE()
            '),
            ...$rows('foreign key', '
                SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                       r.DELETE_RULE, r.UPDATE_RULE
                  FROM information_schema.KEY_COLUMN_USAGE k
                  JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                    ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
                   AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                   AND r.TABLE_NAME = k.TABLE_NAME
                 WHERE k.TABLE_SCHEMA = DATABASE()
            '),
        ];

        // Numbers repeated lines, so a foreign key added twice shows as extra.
        $seen = [];
        return array_map(function (string $line) use (&$seen) {
            $seen[$line] = ($seen[$line] ?? 0) + 1;
            return $seen[$line] === 1 ? $line : $line . ' #' . $seen[$line];
        }, $lines);
    }

    private function connect(?string $name = null): \PDO
    {
        [$host, $port] = explode(':', getenv('MIGRATION_TEST_DB_HOST') . ':3306');
        return new \PDO(
            'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4'
                . ($name === null ? '' : ';dbname=' . self::PREFIX . $name),
            getenv('MIGRATION_TEST_DB_USER'),
            getenv('MIGRATION_TEST_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
    }

    private function createDatabase(string $name): void
    {
        self::$server->exec('DROP DATABASE IF EXISTS `' . self::PREFIX . $name . '`');
        self::$server->exec('CREATE DATABASE `' . self::PREFIX . $name
            . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    private function copyBaseline(string $name): void
    {
        $this->createDatabase($name);
        $from = $this->connect('baseline');
        $to = $this->connect($name);
        $to->exec('SET FOREIGN_KEY_CHECKS = 0');
        // Keeps rows whose id is 0.
        $to->exec('SET SESSION sql_mode = \'NO_AUTO_VALUE_ON_ZERO\'');
        foreach ($from->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
            $to->exec($from->query('SHOW CREATE TABLE `' . $table . '`')->fetchColumn(1));
            $to->exec('INSERT INTO `' . $table . '` SELECT * FROM `' . self::PREFIX . 'baseline`.`' . $table . '`');
        }
    }

    /**
     * Runs Phinx the way the CMS does, with its phinx.php, which reads web/settings.php from the working directory.
     */
    private function phinx(string $name, string ...$arguments): void
    {
        $directory = sys_get_temp_dir() . '/' . uniqid('upgrade_', true);
        mkdir($directory . '/web', 0700, true);
        file_put_contents($directory . '/web/settings.php', '<?php' . implode('', array_map(
            fn (string $key, string $value) => ' $' . $key . ' = ' . var_export($value, true) . ';',
            ['dbhost', 'dbname', 'dbuser', 'dbpass'],
            [
                getenv('MIGRATION_TEST_DB_HOST'),
                self::PREFIX . $name,
                getenv('MIGRATION_TEST_DB_USER'),
                getenv('MIGRATION_TEST_DB_PASSWORD'),
            ]
        )));

        $process = proc_open(
            [PHP_BINARY, self::ROOT . '/vendor/bin/phinx', ...$arguments, '-c', self::ROOT . '/phinx.php'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $directory
        );
        $output = stream_get_contents($pipes[1]);
        $exitCode = proc_close($process);

        unlink($directory . '/web/settings.php');
        rmdir($directory . '/web');
        rmdir($directory);

        // The error, without its stack trace.
        $error = substr(preg_replace('/^#\d+ .*\n?/m', '', $output), -1000);
        $this->assertSame(0, $exitCode, 'phinx ' . implode(' ', $arguments) . " failed:\n" . $error);
    }
}
