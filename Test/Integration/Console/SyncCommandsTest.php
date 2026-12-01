<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Console;

use Yespo\Cdp\Console\Command\SyncCustomersCommand;
use Yespo\Cdp\Console\Command\SyncOrdersCommand;
use Yespo\Cdp\Model\Api\HttpResponse;
use Yespo\Cdp\Model\Queue\Sleeper;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Yespo\Cdp\Test\Integration\Fixture\RecordingSleeper;
use Magento\Framework\Console\Cli;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * yespo:sync:customers and yespo:sync:orders on the test DB.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class SyncCommandsTest extends AbstractYespoIntegrationTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'yespo_cdp/integration/enabled'                  => '1',
            'yespo_cdp/integration/connected_website_id'     => '1',
            'yespo_cdp_contacts/sync/data_sync_enabled'      => '1',
            'yespo_cdp_contacts/sync/custom_field_ids'       => '',
            'yespo_cdp_contacts/sync/contact_fields_mapping' => '',
        ] as $path => $value) {
            $this->setStoredConfig($path, $value);
        }
        $this->objectManager->configure(['preferences' => [Sleeper::class => RecordingSleeper::class]]);
    }

    /**
     * @param class-string $command
     * @param array<string, string> $options
     * @return CommandTester
     */
    private function runCommand(string $command, array $options = []): CommandTester
    {
        $tester = new CommandTester($this->objectManager->create($command));
        $tester->execute($options);
        return $tester;
    }

    /**
     * @param string $path
     * @param string $listKey
     * @param string $idKey
     * @return list<string>
     */
    private function sentIds(string $path, string $listKey, string $idKey): array
    {
        $ids = [];
        foreach ($this->curl->requestsTo('POST', $path) as $request) {
            foreach ((array) (json_decode($request['body'], true)[$listKey] ?? []) as $record) {
                $ids[] = (string) $record[$idKey];
            }
        }
        return $ids;
    }

    /**
     * @param string $fromDate
     * @return list<string>
     */
    private function websiteOrderIds(string $fromDate = '1970-01-01'): array
    {
        $storeIds = $this->objectManager->get(StoreManagerInterface::class)->getWebsite(1)->getStoreIds();
        return array_map('strval', $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('sales_order'), ['increment_id'])
                ->where('store_id IN (?)', array_map('intval', $storeIds))
                ->where('created_at >= ?', $fromDate)
        ));
    }

    /**
     * @param list<string> $expected
     * @param list<string> $actual
     * @return void
     */
    private function assertSameSet(array $expected, array $actual): void
    {
        $this->assertSame(count($actual), count(array_unique($actual)), 'nothing sent twice');
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * @return void
     */
    public function testSyncCustomersSendsEveryCustomerOfTheWebsiteOnce(): void
    {
        $sessions = 0;
        $this->curl->respondWith(static function (string $method, string $uri) use (&$sessions): HttpResponse {
            return str_contains($uri, '/api/v1/contacts')
                ? new HttpResponse(200, (string) json_encode(['asyncSessionId' => 'cli-' . ++$sessions]))
                : new HttpResponse(200);
        });

        $tester = $this->runCommand(SyncCustomersCommand::class, ['--batch-size' => '2']);

        $this->assertSame(Cli::RETURN_SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Sent ', $tester->getDisplay());
        $expected = array_map('strval', $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('customer_entity'), ['entity_id'])->where('website_id = ?', 1)
        ));
        $this->assertSameSet($expected, $this->sentIds('/api/v1/contacts', 'contacts', 'externalCustomerId'));
        $this->assertGreaterThan(1, count($this->curl->requestsTo('POST', '/api/v1/contacts')), 'one request per batch');
    }

    /**
     * @return void
     */
    public function testSyncOrdersFromADateSendsOnlyTheOrdersSinceThen(): void
    {
        $all = $this->websiteOrderIds();
        if (count($all) < 20) {
            $this->markTestSkipped('Needs the orders of the test DB');
        }

        $ids = $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('sales_order'), ['entity_id'])->order('entity_id ASC')
        );
        $this->connection()->update(
            $this->table('sales_order'),
            ['created_at' => '2020-01-01 10:00:00'],
            ['entity_id IN (?)' => array_slice($ids, 0, intdiv(count($ids), 2))]
        );
        $fromDate = '2021-01-01';

        $tester = $this->runCommand(SyncOrdersCommand::class, ['--batch-size' => '50', '--from-date' => $fromDate]);

        $this->assertSame(Cli::RETURN_SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $expected = $this->websiteOrderIds($fromDate);
        $this->assertLessThan(count($all), count($expected), 'the date leaves older orders out');
        $this->assertSameSet($expected, $this->sentIds('/api/v1/orders', 'orders', 'externalOrderId'));
    }

    /**
     * @return void
     */
    public function testARateLimitedPageIsSentAgainAfterTheWait(): void
    {
        $calls = 0;
        $this->curl->respondWith(static function (string $method, string $uri) use (&$calls): HttpResponse {
            if (str_contains($uri, '/api/v1/orders') && ++$calls === 1) {
                return new HttpResponse(429, '{"error":"too many requests"}');
            }
            return new HttpResponse(200, '{"failedOrders":[]}');
        });

        $tester = $this->runCommand(SyncOrdersCommand::class, ['--batch-size' => '1000']);

        $this->assertSame(Cli::RETURN_SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertNotEmpty($this->objectManager->get(RecordingSleeper::class)->waits, 'waited before sending again');
        $this->assertSameSet($this->websiteOrderIds(), array_slice(
            $this->sentIds('/api/v1/orders', 'orders', 'externalOrderId'),
            count($this->websiteOrderIds())
        ));
    }

    /**
     * @return void
     */
    public function testARejectedPageStopsTheCommandAndSaysWhere(): void
    {
        if (count($this->websiteOrderIds()) <= 100) {
            $this->markTestSkipped('Needs more than one page of orders');
        }
        $calls = 0;
        $this->curl->respondWith(static function (string $method, string $uri) use (&$calls): HttpResponse {
            if (str_contains($uri, '/api/v1/orders') && ++$calls === 2) {
                return new HttpResponse(400, '{"error":"bad request"}');
            }
            return new HttpResponse(200, '{"failedOrders":[]}');
        });

        $tester = $this->runCommand(SyncOrdersCommand::class, ['--batch-size' => '100']);

        $this->assertSame(Cli::RETURN_FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Stopped at page 2', $tester->getDisplay());
        $this->assertCount(2, $this->curl->requestsTo('POST', '/api/v1/orders'), 'nothing after the failed page');
    }

    /**
     * @return void
     */
    public function testCommandsRefuseToRunBeforeDataSyncIsEnabled(): void
    {
        $this->setStoredConfig('yespo_cdp_contacts/sync/data_sync_enabled', '0');

        foreach ([SyncCustomersCommand::class, SyncOrdersCommand::class] as $command) {
            $tester = $this->runCommand($command);

            $this->assertSame(Cli::RETURN_FAILURE, $tester->getStatusCode());
            $this->assertStringContainsString('Enable Data sync in the Yespo CDP settings first.', $tester->getDisplay());
        }
        $this->assertSame([], $this->curl->requestsTo('POST', '/api/v1/contacts'));
        $this->assertSame([], $this->curl->requestsTo('POST', '/api/v1/orders'));
    }
}
