<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\PendingDeleteTracker;
use Yespo\Cdp\Model\Contact\PendingResyncTracker;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Order\PendingOrderResyncTracker;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Replays the changes recorded while Data sync was paused.
 */
class PendingResyncConsumer
{
    public const TOPIC = 'yespo.pending.resync';

    private const TOPIC_CONTACT_SYNC   = 'yespo.contact.sync';
    private const TOPIC_CONTACT_DELETE = 'yespo.contact.delete';
    private const TOPIC_ORDER_SYNC     = 'yespo.order.sync';

    /**
     * @param Config $config
     * @param PendingResyncTracker $pendingResyncTracker
     * @param PendingDeleteTracker $pendingDeleteTracker
     * @param PendingOrderResyncTracker $pendingOrderResyncTracker
     * @param Publisher $publisher
     * @param RetryQueue $retryQueue
     * @param SerializerInterface $serializer
     * @param Logger $logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly PendingResyncTracker $pendingResyncTracker,
        private readonly PendingDeleteTracker $pendingDeleteTracker,
        private readonly PendingOrderResyncTracker $pendingOrderResyncTracker,
        private readonly Publisher $publisher,
        private readonly RetryQueue $retryQueue,
        private readonly SerializerInterface $serializer,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function process(string $message): void
    {
        $retryId = $this->retryIdOf($message);

        if (!$this->config->isEnabledRaw() || !$this->config->isDataSyncEnabledRaw()) {
            $this->dropRetry($retryId);
            return;
        }

        $limit = $this->config->getPendingResyncBatchSize();

        try {
            $customers = $this->replayCustomers($limit);
            $deletes   = $this->replayDeletes($limit);
            $orders    = $this->replayOrders($limit);
        } catch (\Throwable $e) {
            $this->handleFailure($e, $retryId);
            return;
        }

        $this->dropRetry($retryId);
        $this->logReplayed($customers, $deletes, $orders);

        if ($customers === $limit || $deletes === $limit || $orders === $limit) {
            $this->publisher->publish(self::TOPIC, []);
        }
    }

    /**
     * @param string $message
     * @return int|null
     */
    private function retryIdOf(string $message): ?int
    {
        try {
            $payload = $this->serializer->unserialize($message);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return is_array($payload) && isset($payload['_retry_id']) ? (int) $payload['_retry_id'] : null;
    }

    /**
     * @param int|null $retryId
     * @return void
     */
    private function dropRetry(?int $retryId): void
    {
        if ($retryId !== null) {
            $this->retryQueue->delete($retryId);
        }
    }

    /**
     * @param int $customers
     * @param int $deletes
     * @param int $orders
     * @return void
     */
    private function logReplayed(int $customers, int $deletes, int $orders): void
    {
        if ($customers + $deletes + $orders > 0) {
            $this->logger->info(sprintf(
                'Yespo CDP: replayed pending changes -- %d customer(s), %d deletion(s), %d order(s).',
                $customers,
                $deletes,
                $orders
            ));
        }
    }

    /**
     * @param \Throwable $e
     * @param int|null $retryId
     * @return void
     */
    private function handleFailure(\Throwable $e, ?int $retryId): void
    {
        $message = 'Replaying changes recorded while Data sync was off failed: ' . ThrowableFormatter::describe($e);
        $this->logger->error('Yespo CDP: ' . $message);

        try {
            if ($retryId !== null) {
                $this->retryQueue->recordAttemptFailure(
                    $retryId,
                    EventCode::DATA_SYNC_FAILED,
                    'Replaying changes recorded while Data sync was off failed: '
                    . ThrowableFormatter::describeForRemote($e)
                );
                return;
            }
            $this->retryQueue->createFirstFailure(self::TOPIC, []);
        } catch (\Throwable $retryError) {
            $this->logger->error(
                'Yespo CDP: could not schedule the pending resync retry: ' . ThrowableFormatter::describe($retryError)
            );
        }
    }

    /**
     * @param int $limit
     * @return int
     */
    private function replayCustomers(int $limit): int
    {
        $batch = $this->pendingResyncTracker->getBatch($limit);
        foreach ($batch as $customerId => $resetAbsent) {
            $message = ['customer_id' => $customerId];
            if ($resetAbsent) {
                $message['reset_absent'] = true;
            }
            $this->publisher->publish(self::TOPIC_CONTACT_SYNC, $message);
        }
        $this->pendingResyncTracker->deleteReplayed($batch);

        return count($batch);
    }

    /**
     * @param int $limit
     * @return int
     */
    private function replayDeletes(int $limit): int
    {
        $rows        = $this->pendingDeleteTracker->getBatch($limit);
        $customerIds = [];
        foreach ($rows as $row) {
            $this->publisher->publish(self::TOPIC_CONTACT_DELETE, [
                'customer_id' => $row['customer_id'],
                'erase'       => $row['erase'],
                'storeId'     => $row['store_id'],
            ]);
            $customerIds[] = $row['customer_id'];
        }
        $this->pendingDeleteTracker->delete($customerIds);

        return count($rows);
    }

    /**
     * @param int $limit
     * @return int
     */
    private function replayOrders(int $limit): int
    {
        $orderIds = $this->pendingOrderResyncTracker->getBatch($limit);
        foreach ($orderIds as $orderId) {
            $this->publisher->publish(self::TOPIC_ORDER_SYNC, ['order_id' => $orderId]);
        }
        $this->pendingOrderResyncTracker->delete($orderIds);

        return count($orderIds);
    }
}
