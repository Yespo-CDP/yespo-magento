<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\DeleteEraseRateLimiter;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Customer\Model\CustomerFactory;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Class ContactConsumer
 * @package Yespo\Cdp\Model\Queue\Consumer
 */
class ContactConsumer
{
    private const TOPIC_DELETE = 'yespo.contact.delete';

    /**
     * ContactConsumer constructor.
     * @param SerializerInterface $serializer
     * @param CustomerFactory $customerFactory
     * @param CustomerMapper $customerMapper
     * @param ApiClientInterface $apiClient
     * @param RetryQueue $retryQueue
     * @param Config $config
     * @param Logger $logger
     * @param DeleteEraseRateLimiter $deleteEraseRateLimiter
     * @param MonitoringLogger $monitoringLogger
     * @param DataSyncState $dataSyncState
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly CustomerFactory $customerFactory,
        private readonly CustomerMapper $customerMapper,
        private readonly ApiClientInterface $apiClient,
        private readonly RetryQueue $retryQueue,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly DeleteEraseRateLimiter $deleteEraseRateLimiter,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly DataSyncState $dataSyncState
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function processSyncMessage(string $message): void
    {
        $payload    = $this->decode($message);
        $customerId = (int) ($payload['customer_id'] ?? 0);
        $retryId    = isset($payload['_retry_id']) ? (int) $payload['_retry_id'] : null;

        if ($customerId <= 0) {
            return;
        }

        if (!$this->config->isEnabled()) {
            return;
        }

        if (!$this->config->isDataSyncEnabledRaw()) {
            return;
        }

        try {
            $customer = $this->customerFactory->create()->load($customerId);
            if (!$customer->getId()) {
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                return;
            }

            $this->apiClient->addOrUpdateContact($this->customerMapper->map($customer));
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->logger->info(sprintf('Yespo CDP: synced contact for customer #%d.', $customerId));
        } catch (\Throwable $e) {
            $this->handleFailure('yespo.contact.sync', $payload, $retryId, $e, EventCode::SEND_CONTACT_FAILED, $customerId);
        }
    }

    /**
     * @param string $message
     * @return void
     */
    public function processDeleteMessage(string $message): void
    {
        $payload    = $this->decode($message);
        $customerId = (int) ($payload['customer_id'] ?? 0);
        $erase      = (bool) ($payload['erase'] ?? true);
        $retryId    = isset($payload['_retry_id']) ? (int) $payload['_retry_id'] : null;

        if ($customerId <= 0) {
            return;
        }

        if (!$this->config->isEnabled()) {
            return;
        }

        if (!$this->config->isDataSyncEnabledRaw()) {
            return;
        }

        if ($erase && !$this->deleteEraseRateLimiter->tryReserveSlot()) {
            $this->deferForEraseRateLimit($payload, $retryId, $customerId);
            return;
        }

        try {
            $this->apiClient->deleteContactByExternalId((string) $customerId, $erase);
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->logger->info(sprintf('Yespo CDP: deleted contact for customer #%d.', $customerId));
        } catch (\Throwable $e) {
            $this->handleFailure(self::TOPIC_DELETE, $payload, $retryId, $e, EventCode::DELETE_CONTACT_FAILED, $customerId);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param int|null $retryId
     * @param int $customerId
     * @return void
     */
    private function deferForEraseRateLimit(array $payload, ?int $retryId, int $customerId): void
    {
        $this->logger->info(sprintf(
            'Yespo CDP: deferred GDPR-erase delete for customer #%d - hourly rate limit reached.',
            $customerId
        ));

        if ($retryId !== null) {
            return;
        }

        unset($payload['_retry_id']);
        $this->retryQueue->createDeferred(self::TOPIC_DELETE, $payload);
    }

    /**
     * @param string $topic
     * @param array<string, mixed> $payload
     * @param int|null $retryId
     * @param \Throwable $e
     * @param string $eventCode
     * @param int $customerId
     * @return void
     */
    private function handleFailure(
        string $topic,
        array $payload,
        ?int $retryId,
        \Throwable $e,
        string $eventCode,
        int $customerId
    ): void {
        $this->logger->error(sprintf(
            'Yespo CDP: %s failed for customer #%d: %s',
            $topic,
            $customerId,
            ThrowableFormatter::describe($e)
        ));

        if ($e instanceof ApiException && $e->getCode() === 401) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->markInvalidKey($eventCode, $customerId);
            return;
        }

        if ($e instanceof ApiException && !$e->isRetryable()) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->monitoringLogger->logError(
                $eventCode,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['customerId' => $customerId])
            );
            return;
        }

        if ($retryId !== null) {
            $this->retryQueue->recordAttemptFailure(
                $retryId,
                $eventCode,
                ThrowableFormatter::describe($e),
                ['customerId' => $customerId],
                RetryQueue::PROFILE_REALTIME
            );
            return;
        }

        unset($payload['_retry_id']);
        $this->retryQueue->createFirstFailure($topic, $payload, RetryQueue::PROFILE_REALTIME);
    }

    /**
     * @param string $eventCode
     * @param int $customerId
     * @return void
     */
    private function markInvalidKey(string $eventCode, int $customerId): void
    {
        if ($this->config->getContactsErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY) {
            return;
        }

        $this->dataSyncState->save([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
        ]);
        $this->monitoringLogger->logError(
            $eventCode,
            'Invalid API key detected during ongoing contact sync.',
            $this->monitoringLogger->buildData(['customerId' => $customerId])
        );
    }

    /**
     * @param string $message
     * @return array<string, mixed>
     */
    private function decode(string $message): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = (array) $this->serializer->unserialize($message);
        return $decoded;
    }
}
