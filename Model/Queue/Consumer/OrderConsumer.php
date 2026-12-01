<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Order\FailedOrdersExtractor;
use Yespo\Cdp\Model\Order\OrderMapper;
use Yespo\Cdp\Model\Queue\InactiveMessageHolder;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * Queue consumer: sends a single order to Yespo.
 */
class OrderConsumer
{
    private const TOPIC = 'yespo.order.sync';

    /**
     * @param SerializerInterface $serializer
     * @param OrderFactory $orderFactory
     * @param OrderResource $orderResource
     * @param OrderMapper $orderMapper
     * @param ApiClientInterface $apiClient
     * @param RetryQueue $retryQueue
     * @param Config $config
     * @param Logger $logger
     * @param MonitoringLogger $monitoringLogger
     * @param DataSyncState $dataSyncState
     * @param FailedOrdersExtractor $failedOrdersExtractor
     * @param InactiveMessageHolder $messageHolder
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly OrderFactory $orderFactory,
        private readonly OrderResource $orderResource,
        private readonly OrderMapper $orderMapper,
        private readonly ApiClientInterface $apiClient,
        private readonly RetryQueue $retryQueue,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly DataSyncState $dataSyncState,
        private readonly FailedOrdersExtractor $failedOrdersExtractor,
        private readonly InactiveMessageHolder $messageHolder
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function processSyncMessage(string $message): void
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->decode($message);
        $orderId = (int) ($payload['order_id'] ?? 0);
        $retryId = isset($payload['_retry_id']) ? (int) $payload['_retry_id'] : null;

        if ($orderId <= 0) {
            return;
        }

        if (!$this->messageHolder->isActive()) {
            $this->messageHolder->holdOrder($orderId);
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            return;
        }

        try {
            $order = $this->orderFactory->create();
            $this->orderResource->load($order, $orderId);
            if (!$order->getId()) {
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                return;
            }

            if (!$this->orderMapper->isSyncable($order)) {
                $this->orderMapper->logSkipped([$order]);
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                return;
            }

            $this->orderMapper->resetCaches();
            $response = $this->apiClient->ordersBulkUpdate(['orders' => [$this->orderMapper->map($order)]]);
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }

            $failedOrders = $this->failedOrdersExtractor->extract($response);
            if ($failedOrders !== []) {
                $reason = $this->failedOrdersExtractor->describe($failedOrders);
                $this->logger->error(sprintf('Yespo CDP: Yespo rejected order #%d: %s', $orderId, $reason));
                $this->monitoringLogger->logError(
                    EventCode::SEND_ORDER_FAILED,
                    $reason,
                    $this->monitoringLogger->buildData(['orderId' => $orderId])
                );
                return;
            }

            $this->logger->info(sprintf('Yespo CDP: synced order #%d.', $orderId));
        } catch (\Throwable $e) {
            $this->handleFailure($payload, $retryId, $e, $orderId);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param int|null $retryId
     * @param \Throwable $e
     * @param int $orderId
     * @return void
     */
    private function handleFailure(array $payload, ?int $retryId, \Throwable $e, int $orderId): void
    {
        $this->logger->error(sprintf(
            'Yespo CDP: %s failed for order #%d: %s',
            self::TOPIC,
            $orderId,
            ThrowableFormatter::describe($e)
        ));

        if ($e instanceof ApiException && $e->getCode() === 401) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->markInvalidKey($orderId);
            $this->messageHolder->parkOrder($orderId);
            return;
        }

        if ($e instanceof ApiException && !$e->isRetryable()) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->monitoringLogger->logError(
                EventCode::SEND_ORDER_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['orderId' => $orderId])
            );
            return;
        }

        if ($retryId !== null) {
            $exhausted = $this->retryQueue->recordAttemptFailure(
                $retryId,
                EventCode::SEND_ORDER_FAILED,
                ThrowableFormatter::describeForRemote($e),
                ['orderId' => $orderId],
                RetryQueue::PROFILE_REALTIME,
                $e instanceof ApiException ? $e->getRetryAfter() : 0
            );
            if ($exhausted) {
                $this->messageHolder->parkOrder($orderId);
            }
            return;
        }

        unset($payload['_retry_id']);
        $this->retryQueue->createFirstFailure(
            self::TOPIC,
            $payload,
            RetryQueue::PROFILE_REALTIME,
            $e instanceof ApiException ? $e->getRetryAfter() : 0
        );
    }

    /**
     * @param int $orderId
     * @return void
     */
    private function markInvalidKey(int $orderId): void
    {
        if ($this->config->getContactsErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY
            || $this->config->getOrdersErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY
        ) {
            return;
        }

        $this->dataSyncState->markActiveRowInvalidKey();
        $this->monitoringLogger->logError(
            EventCode::SEND_ORDER_FAILED,
            'Invalid API key detected during ongoing order sync.',
            $this->monitoringLogger->buildData(['orderId' => $orderId])
        );
    }

    /**
     * @param string $message
     * @return array<string, mixed>
     */
    private function decode(string $message): array
    {
        try {
            /** @var array<string, mixed> */
            return (array) $this->serializer->unserialize($message);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Yespo CDP: skipped a queue message that could not be read: ' . $e->getMessage());

            return [];
        }
    }
}
