<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Model\Queue\Consumer;

use Yespo\Cdp\Model\Queue\Consumer\OrderConsumer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;

/**
 * One consumer syncing the same order twice.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class OrderConsumerRepeatedOrderTest extends AbstractYespoIntegrationTestCase
{
    private const ORDER_ID = 471;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setConfig('yespo_cdp/integration/enabled', '1');
        $this->setConfig('yespo_cdp/integration/connected_website_id', '1');
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
    }

    /**
     * @param string $status
     * @return void
     */
    private function setLinkStatus(string $status): void
    {
        $connection = $this->connection();
        $purchasedIds = $connection->fetchCol(
            $connection->select()->from($this->table('downloadable_link_purchased'), ['purchased_id'])
                ->where('order_id = ?', self::ORDER_ID)
        );
        if ($purchasedIds === []) {
            $this->markTestSkipped('Order ' . self::ORDER_ID . ' has no downloadable links in this test DB');
        }
        $connection->update(
            $this->table('downloadable_link_purchased_item'),
            ['status' => $status],
            ['purchased_id IN (?)' => $purchasedIds]
        );
    }

    /**
     * @param int $index
     * @return string
     */
    private function sentDescriptions(int $index): string
    {
        $payload = json_decode($this->curl->requests[$index]['body'], true);
        return implode(' | ', array_map(
            static fn (array $item): string => (string) ($item['description'] ?? ''),
            (array) ($payload['orders'][0]['items'] ?? [])
        ));
    }

    /**
     * @return void
     */
    public function testLinksAvailableAfterTheFirstSyncAreSentByTheSecond(): void
    {
        $consumer = $this->objectManager->get(OrderConsumer::class);
        $message  = (string) json_encode(['order_id' => self::ORDER_ID]);

        $this->setLinkStatus('pending');
        $this->curl->respond(200, ['failedOrders' => []]);
        $consumer->processSyncMessage($message);

        $this->setLinkStatus('available');
        $this->curl->respond(200, ['failedOrders' => []]);
        $consumer->processSyncMessage($message);

        $this->assertCount(2, $this->curl->requests);
        $this->assertStringNotContainsString('Downloads:', $this->sentDescriptions(0), 'not paid yet: no links');
        $this->assertStringContainsString('Downloads:', $this->sentDescriptions(1));
    }
}
