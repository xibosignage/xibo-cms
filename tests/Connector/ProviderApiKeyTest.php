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

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Xibo\Connector\XiboDashboardConnector;
use Xibo\Connector\XiboSspConnector;
use Xibo\Entity\Connector;
use Xibo\Event\MaintenanceRegularEvent;
use Xibo\Factory\ConnectorFactory;
use Xibo\Helper\SanitizerService;

/**
 * Saving the Xibo Dashboard Service and Xibo SSP connector forms when the API key is a provider setting, and moving
 * the SSP connector from a previous API key.
 */
class ProviderApiKeyTest extends TestCase
{
    private const PROVIDER_KEY = 'provider-key';

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    public function testDashboardKeepsItsCredentialsWithAProviderApiKey(): void
    {
        $connector = $this->dashboard([
            new Response(200, [], json_encode([['type' => 'powerbi']])),
        ]);
        $credentials = ['powerbi' => ['userName' => 'someone', 'id' => 7, 'status' => true]];
        $connector->useSettings(['credentials' => $credentials]);
        $connector->useSettings(['apiKey' => self::PROVIDER_KEY], true);

        $settings = $connector->processSettingsForm($this->params([]), ['credentials' => $credentials]);

        $this->assertSame($credentials, $settings['credentials']);
        $this->assertArrayNotHasKey('apiKey', $settings);
        $this->assertSame(['GET'], $this->methods());
        $this->assertSame(self::PROVIDER_KEY, $this->history[0]['request']->getHeaderLine('X-API-KEY'));
    }

    public function testDashboardStillSavesAnApiKeyEnteredInTheForm(): void
    {
        $connector = $this->dashboard([
            new Response(200, [], json_encode([['type' => 'powerbi']])),
        ]);

        $settings = $connector->processSettingsForm($this->params(['apiKey' => 'entered-key']), []);

        $this->assertSame('entered-key', $settings['apiKey']);
        $this->assertSame('entered-key', $this->history[0]['request']->getHeaderLine('X-API-KEY'));
    }

    public function testSspSavesPartnersWithAProviderApiKey(): void
    {
        $connector = $this->ssp([
            new Response(200, [], json_encode(['available' => ['partner1' => []], 'partners' => []])),
            new Response(200),
            new Response(200),
        ]);
        $connector->useSettings(['cmsUrl' => 'https://cms.example.com']);
        $connector->useSettings(['apiKey' => self::PROVIDER_KEY], true);

        $settings = $connector->processSettingsForm(
            $this->params(['cmsUrl' => 'https://cms.example.com', 'partner1_currency' => 'GBP']),
            ['cmsUrl' => 'https://cms.example.com']
        );

        $this->assertArrayNotHasKey('apiKey', $settings);
        $this->assertSame(['GET', 'POST', 'POST'], $this->methods());
        foreach ($this->history as $entry) {
            $this->assertSame(self::PROVIDER_KEY, $entry['request']->getHeaderLine('X-API-KEY'));
        }

        $configure = json_decode((string)$this->history[1]['request']->getBody(), true);
        $this->assertSame('partner1', $configure['partners'][0]['name']);
        $this->assertSame('GBP', $configure['partners'][0]['currency']);
    }

    public function testSspStillSavesAnApiKeyEnteredInTheForm(): void
    {
        $connector = $this->ssp([]);

        $settings = $connector->processSettingsForm(
            $this->params(['apiKey' => 'entered-key', 'cmsUrl' => 'https://cms.example.com']),
            []
        );

        $this->assertSame('entered-key', $settings['apiKey']);
        $this->assertSame([], $this->methods());
    }

    public function testSspCopiesThePartnersFromThePreviousApiKey(): void
    {
        $partner = ['name' => 'partner1', 'enabled' => true, 'sov' => 20];
        $saved = $this->savedConnector();
        $connector = $this->ssp([
            $this->partnersResponse([]),
            $this->partnersResponse([$partner]),
            new Response(204),
            new Response(204),
            $this->partnersResponse([]),
        ], $saved['factory']);
        $connector->useSettings(['cmsUrl' => 'https://cms.example.com']);
        $connector->useSettings(['apiKey' => self::PROVIDER_KEY, 'previousApiKey' => 'old-key'], true);

        $connector->onRegularMaintenance(new MaintenanceRegularEvent());

        $this->assertSame(['GET', 'GET', 'POST', 'POST', 'GET'], $this->methods());
        $this->assertSame(
            [self::PROVIDER_KEY, 'old-key', self::PROVIDER_KEY, 'old-key', self::PROVIDER_KEY],
            $this->apiKeys()
        );

        $copied = json_decode((string)$this->history[2]['request']->getBody(), true);
        $this->assertStringEndsWith('/configure', $this->history[2]['request']->getUri()->getPath());
        $this->assertSame([$partner], $copied['partners']);

        $oldDisplays = json_decode((string)$this->history[3]['request']->getBody(), true);
        $this->assertStringEndsWith('/displays', $this->history[3]['request']->getUri()->getPath());
        $this->assertSame('https://cms.example.com', $oldDisplays['cmsUrl']);
        $this->assertSame([], $oldDisplays['displays']);

        $this->assertSame(['cmsUrl' => 'https://cms.example.com'], $saved['entity']->settings);
    }

    public function testSspKeepsPartnersAlreadySavedWithTheCurrentApiKey(): void
    {
        $saved = $this->savedConnector();
        $connector = $this->ssp([
            $this->partnersResponse([['name' => 'partner2', 'enabled' => true]]),
            $this->partnersResponse([['name' => 'partner1', 'enabled' => true]]),
            new Response(204),
            $this->partnersResponse([]),
        ], $saved['factory']);
        $connector->useSettings(['apiKey' => self::PROVIDER_KEY, 'previousApiKey' => 'old-key'], true);

        $connector->onRegularMaintenance(new MaintenanceRegularEvent());

        $this->assertSame(['GET', 'GET', 'POST', 'GET'], $this->methods());
        $this->assertStringEndsWith('/displays', $this->history[2]['request']->getUri()->getPath());
        $this->assertSame('old-key', $this->history[2]['request']->getHeaderLine('X-API-KEY'));
        $this->assertSame(['cmsUrl' => 'https://cms.example.com'], $saved['entity']->settings);
    }

    public function testSspForgetsAPreviousApiKeyThatIsRefused(): void
    {
        $saved = $this->savedConnector();
        $connector = $this->ssp([
            $this->partnersResponse([]),
            new Response(401),
            $this->partnersResponse([]),
        ], $saved['factory']);
        $connector->useSettings(['apiKey' => self::PROVIDER_KEY, 'previousApiKey' => 'old-key'], true);

        $connector->onRegularMaintenance(new MaintenanceRegularEvent());

        $this->assertSame(['GET', 'GET', 'GET'], $this->methods());
        $this->assertSame(['cmsUrl' => 'https://cms.example.com'], $saved['entity']->settings);
    }

    public function testSspKeepsThePreviousApiKeyWhenTheServiceCantBeReached(): void
    {
        $saved = $this->savedConnector(false);
        $connector = $this->ssp([
            new Response(500),
            $this->partnersResponse([]),
        ], $saved['factory']);
        $connector->useSettings(['apiKey' => self::PROVIDER_KEY, 'previousApiKey' => 'old-key'], true);

        $connector->onRegularMaintenance(new MaintenanceRegularEvent());

        $this->assertSame(['GET', 'GET'], $this->methods());
        $this->assertSame('old-key', $saved['entity']->settings['apiKey']);
    }

    public function testSspMovesNothingWithoutAPreviousApiKey(): void
    {
        $saved = $this->savedConnector(false);
        $connector = $this->ssp([
            $this->partnersResponse([]),
        ], $saved['factory']);
        $connector->useSettings(['apiKey' => self::PROVIDER_KEY], true);

        $connector->onRegularMaintenance(new MaintenanceRegularEvent());

        $this->assertSame(['GET'], $this->methods());
        $this->assertSame([self::PROVIDER_KEY], $this->apiKeys());
    }

    /**
     * A saved SSP connector with the previous API key, and a connector factory that returns it.
     * @return array{entity: Connector, factory: ConnectorFactory}
     */
    private function savedConnector(bool $expectSave = true): array
    {
        $entity = $this->getMockBuilder(Connector::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['save'])
            ->getMock();
        $entity->settings = ['apiKey' => 'old-key', 'cmsUrl' => 'https://cms.example.com'];
        $entity->expects($expectSave ? $this->once() : $this->never())->method('save');

        $factory = $this->createMock(ConnectorFactory::class);
        $factory->method('getByClassName')->with('\\Xibo\\Connector\\XiboSspConnector')->willReturn([$entity]);

        return ['entity' => $entity, 'factory' => $factory];
    }

    private function partnersResponse(array $partners): Response
    {
        return new Response(200, [], json_encode(['available' => [], 'partners' => $partners]));
    }

    private function dashboard(array $responses): XiboDashboardConnector
    {
        $client = $this->client($responses);
        $connector = new class($client) extends XiboDashboardConnector {
            public function __construct(private readonly Client $testClient)
            {
            }

            public function getClient(): Client
            {
                return $this->testClient;
            }
        };
        $connector->useLogger(new NullLogger());
        return $connector;
    }

    private function ssp(array $responses, ?ConnectorFactory $connectorFactory = null): XiboSspConnector
    {
        $client = $this->client($responses);
        $connector = new class($client, $connectorFactory) extends XiboSspConnector {
            public function __construct(private readonly Client $testClient, ?ConnectorFactory $connectorFactory)
            {
                $this->connectorFactory = $connectorFactory;
            }

            public function getClient(): Client
            {
                return $this->testClient;
            }
        };
        $connector->useLogger(new NullLogger());
        return $connector;
    }

    private function client(array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        return new Client(['handler' => $stack]);
    }

    private function params(array $values): \Xibo\Support\Sanitizer\SanitizerInterface
    {
        return (new SanitizerService())->getSanitizer($values);
    }

    /**
     * @return string[]
     */
    private function apiKeys(): array
    {
        $apiKeys = [];
        foreach ($this->history as $entry) {
            $apiKeys[] = $entry['request']->getHeaderLine('X-API-KEY');
        }
        return $apiKeys;
    }

    /**
     * @return string[]
     */
    private function methods(): array
    {
        $methods = [];
        foreach ($this->history as $entry) {
            $methods[] = $entry['request']->getMethod();
        }
        return $methods;
    }
}
