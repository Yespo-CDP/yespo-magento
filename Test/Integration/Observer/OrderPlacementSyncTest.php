<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Test\Integration\Observer;

use Yespo\Cdp\Model\Queue\Consumer\OrderConsumer;
use Yespo\Cdp\Test\Integration\AbstractYespoIntegrationTestCase;
use Yespo\Cdp\Test\Integration\Fixture\OrderPlacer;
use Magento\Sales\Model\Order;

/**
 * A placed order reaches Yespo.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class OrderPlacementSyncTest extends AbstractYespoIntegrationTestCase
{
    private const TOPIC = 'yespo.order.sync';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setConfig('yespo_cdp/integration/enabled', '1');
        $this->setConfig('yespo_cdp/integration/connected_website_id', '1');
        $this->setConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setConfig('yespo_cdp_contacts/sync/data_sync_ever_started', '1');
        $this->setRawConfig('yespo_cdp/integration/enabled', '1');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '1');
        $this->setConfig('yespo_cdp_web/events/enabled', '0');
        $this->setConfig('tax/sales_display/price', '1');
        $this->setConfig('carriers/flatrate/active', '1');
        $this->setConfig('payment/checkmo/active', '1');
        $this->connection()->delete($this->table('queue_message'), ['topic_name = ?' => self::TOPIC]);
    }

    /**
     * @return OrderPlacer
     */
    private function placer(): OrderPlacer
    {
        return $this->objectManager->create(OrderPlacer::class);
    }

    /**
     * @param Order $order
     * @return array<string, mixed>
     */
    private function syncQueuedOrder(Order $order): array
    {
        $payloads = array_values(array_filter(
            $this->queuedPayloads(self::TOPIC),
            static fn (array $payload): bool => (int) ($payload['order_id'] ?? 0) === (int) $order->getId()
        ));
        $this->assertCount(1, $payloads, 'placing the order queues exactly one sync');

        $this->curl->respond(200, ['failedOrders' => []]);
        $this->objectManager->get(OrderConsumer::class)->processSyncMessage((string) json_encode($payloads[0]));

        $this->assertCount(1, $this->curl->requests);
        $body = json_decode($this->curl->requests[0]['body'], true);
        $this->assertCount(1, $body['orders']);

        return $body['orders'][0];
    }

    /**
     * @return void
     */
    public function testACustomerOrderCarriesTheCustomerId(): void
    {
        $customerId = (int) $this->connection()->fetchOne(
            $this->connection()->select()->from($this->table('customer_entity'), ['entity_id'])
                ->where('website_id = ?', 1)->limit(1)
        );
        if ($customerId === 0) {
            $this->markTestSkipped('No customer of website 1 in the test DB');
        }

        $order = $this->placer()->asCustomer($customerId, 'yespo.customer@example.com')->add(239)->place();

        $this->assertSame((string) $customerId, $this->syncQueuedOrder($order)['externalCustomerId']);
    }

    /**
     * @return void
     */
    public function testAnOrderPlacedWhileDataSyncIsPausedIsRecordedInsteadOfQueued(): void
    {
        $this->setConfig('yespo_cdp_contacts/sync/data_sync_enabled', '0');
        $this->setRawConfig('yespo_cdp_contacts/sync/data_sync_enabled', '0');

        $order = $this->placer()->asGuest('yespo.paused.' . uniqid() . '@example.com')->add(239)->place();

        $this->assertSame([], $this->queuedPayloads(self::TOPIC));
        $recorded = $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('yespo_cdp_pending_order_resync'), ['order_id'])
        );
        $this->assertContains((string) $order->getId(), array_map('strval', $recorded));
    }
}
