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

namespace Xibo\Helper;

use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Xibo\Storage\PdoStorageService;

/**
 * Class DatabaseLogHandler
 * @package Xibo\Helper
 */
class DatabaseLogHandler extends AbstractProcessingHandler
{
    /** @var \PDO */
    private static $pdo;

    /** @var \PDOStatement|null */
    private static $statement;

    /** @var int Track the number of failures since a success */
    private $failureCount = 0;

    /**
     * @param int $level The minimum logging level at which this handler will be triggered
     */
    public function __construct($level = Logger::ERROR)
    {
        parent::__construct($level);
    }

    /**
     * @inheritDoc
     * @throws \Exception
     */
    protected function write(LogRecord $record): void
    {
        if (self::$statement == null) {
            self::$pdo = PdoStorageService::newConnection('log');

            $SQL = '
                INSERT INTO `log` (
                  `runNo`,
                  `logdate`,
                  `channel`,
                  `type`,
                  `page`,
                  `function`,
                  `message`,
                  `userid`,
                  `displayid`,
                  `sessionHistoryId`,
                  `requestId`
                ) VALUES (
                  :runNo,
                  :logdate,
                  :channel,
                  :type,
                  :page,
                  :function,
                  :message,
                  :userid,
                  :displayid,
                  :sessionHistoryId,
                  :requestId
                )
            ';

            self::$statement = self::$pdo->prepare($SQL);
        }

        $params = [
            'runNo' => $record['extra']['uid'] ?? '',
            'logdate' => $record['datetime']->format('Y-m-d H:i:s'),
            'type' => $record['level_name'],
            'channel' => $record['channel'],
            'page' => $record['extra']['route'] ?? '',
            'function' => $record['extra']['method'] ?? '',
            'message' => $record['message'],
            'userid' => $record['extra']['userId'] ?? 0,
            'displayid' => $record['extra']['displayId'] ?? 0,
            'sessionHistoryId' => $record['extra']['sessionHistoryId'] ?? 0,
            'requestId' => $record['extra']['requestId'] ?? 0,
        ];

        try {
            // Insert
            self::$statement->execute($params);

            // Reset failure count
            $this->failureCount = 0;

            // Successful write
            PdoStorageService::incrementStat('log', 'insert');
        } catch (\Exception $e) {
            // Increment failure count
            $this->failureCount++;

            // Try to create a new statement
            if ($this->failureCount <= 1) {
                // Clear the stored statement, and try again
                // this will rebuild the connection
                self::$statement = null;

                // Try again.
                $this->write($record);
            }
            // If the failureCount is > 1, then we ignore the error.
        }
    }

    /**
     * Deleting logs must happen on the same DB connection as the log handler writes logs
     *  otherwise we can end up with a deadlock where the log handler has written things, locked the table
     *  and, we're then trying to get the same lock.
     * @param string $cutOff
     * @return int the number of log rows deleted
     * @throws \PDOException when a delete fails; the connection is dropped so the next use opens a new one
     */
    public static function tidyLogs(string $cutOff): int
    {
        $deleted = 0;

        try {
            if (self::$pdo === null) {
                self::$pdo = PdoStorageService::newConnection('log');
            }

            $statement = self::$pdo->prepare('DELETE FROM `log` WHERE logdate < :maxage LIMIT 10000');

            do {
                // Execute statement
                $statement->execute(['maxage' => $cutOff]);

                // initialize number of rows deleted
                $rowsDeleted = $statement->rowCount();
                $deleted += $rowsDeleted;

                PdoStorageService::incrementStat('log', 'delete');

                // pause for a second
                sleep(2);
            } while ($rowsDeleted > 0);
        } catch (\PDOException $exception) {
            self::$pdo = null;
            self::$statement = null;
            throw $exception;
        }

        return $deleted;
    }
}
