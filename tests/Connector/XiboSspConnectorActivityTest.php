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

namespace Xibo\Tests\Connector;

use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Xibo\Connector\XiboSspConnector;
use Xibo\Helper\SanitizerService;

class XiboSspConnectorActivityTest extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        Carbon::setTestNow();
    }

    public function testRunsWithoutADisplay(): void
    {
        $rows = ['recordsTotal' => 1, 'data' => [['displayId' => 1, 'requests' => 3]]];
        $connector = $this->connector([new Response(200, [], json_encode($rows))]);

        $result = $connector->activity($this->params([
            'activityFromDt' => '2026-12-15 00:00:00',
            'activityToDt' => '2026-12-15 23:59:00',
        ]));

        $this->assertSame($rows, $result);
        $this->assertArrayNotHasKey('displayId', $this->query());
    }

    public function testSendsTheDisplayWhenOneIsChosen(): void
    {
        $connector = $this->connector([new Response(200, [], json_encode(['data' => []]))]);

        $connector->activity($this->params([
            'displayId' => 7,
            'partnerId' => 'partner1',
            'activityFromDt' => '2026-12-15 00:00:00',
            'activityToDt' => '2026-12-15 23:59:00',
        ]));

        $query = $this->query();
        $this->assertSame('7', $query['displayId']);
        $this->assertSame('partner1', $query['campaignId']);
    }

    public function testSendsWholeUtcDaysIncludingTheLastDayForACmsBehindUtc(): void
    {
        date_default_timezone_set('America/New_York');
        $connector = $this->connector([new Response(200, [], json_encode(['data' => []]))]);

        $connector->activity($this->params([
            'activityFromDt' => '2026-01-26 00:00:00',
            'activityToDt' => '2026-01-26 23:59:00',
        ]));

        $query = $this->query();
        $this->assertSame('2026-01-26T00:00:00+00:00', $query['fromDt']);
        $this->assertSame('2026-01-27T00:00:00+00:00', $query['toDt']);
    }

    public function testDefaultsToTodayInTheCmsTimezone(): void
    {
        date_default_timezone_set('Pacific/Auckland');
        Carbon::setTestNow(Carbon::parse('2026-12-15T20:00:00+00:00'));
        $connector = $this->connector([new Response(200, [], json_encode(['data' => []]))]);

        $connector->activity($this->params([]));

        $query = $this->query();
        $this->assertSame('2026-12-16T00:00:00+00:00', $query['fromDt']);
        $this->assertSame('2026-12-17T00:00:00+00:00', $query['toDt']);
    }

    private function connector(array $responses): XiboSspConnector
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $client = new Client(['handler' => $stack]);

        $connector = new class($client) extends XiboSspConnector {
            public function __construct(private readonly Client $testClient)
            {
            }

            public function getClient(): Client
            {
                return $this->testClient;
            }
        };
        $connector->useLogger(new NullLogger());
        $connector->useSettings(['apiKey' => 'key', 'cmsUrl' => 'https://cms.example.com']);
        return $connector;
    }

    private function params(array $values): \Xibo\Support\Sanitizer\SanitizerInterface
    {
        return (new SanitizerService())->getSanitizer($values);
    }

    /**
     * @return array<string, string>
     */
    private function query(): array
    {
        $this->assertCount(1, $this->history);
        parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
        return $query;
    }
}
