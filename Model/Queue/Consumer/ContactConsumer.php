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
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Queue consumer: sends a single customer to Yespo, or removes the contact.
 */
class ContactConsumer
{
    private const TOPIC_DELETE = 'yespo.contact.delete';
    private const HTTP_DUPLICATED_REQUEST = 409;

    /**
     * @param SerializerInterface $serializer
     * @param CustomerFactory $customerFactory
     * @param CustomerResource $customerResource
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
        private readonly CustomerResource $customerResource,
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

        if (!$this->config->isEnabledRaw()) {
            return;
        }

        if (!$this->config->isDataSyncEnabledRaw()) {
            return;
        }

        try {
            $customer = $this->customerFactory->create();
            $this->customerResource->load($customer, $customerId);
            if (!$customer->getId()) {
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                return;
            }

            $contact = $this->customerMapper->map($customer);
            if (!empty($payload['reset_absent'])) {
                $this->sendResettingAbsentFields($contact, (int) $customer->getWebsiteId(), $customerId);
            } else {
                $this->apiClient->addOrUpdateContact($contact);
            }
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->logger->info(sprintf('Yespo CDP: synced contact for customer #%d.', $customerId));
        } catch (\Throwable $e) {
            if ($e instanceof ApiException && $e->getCode() === self::HTTP_DUPLICATED_REQUEST) {
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                $this->logger->info(sprintf(
                    'Yespo CDP: contact for customer #%d was already sent within the last minute (HTTP 409), nothing to do.',
                    $customerId
                ));
                return;
            }
            $this->handleFailure('yespo.contact.sync', $payload, $retryId, $e, EventCode::SEND_CONTACT_FAILED, $customerId);
        }
    }

    /**
     * @param array<string, mixed> $contact
     * @param int $websiteId
     * @param int $customerId
     * @return void
     * @throws ApiException
     */
    private function sendResettingAbsentFields(array $contact, int $websiteId, int $customerId): void
    {
        $payload = [
            'contacts'      => [$contact],
            'dedupeOn'      => 'externalCustomerId',
            'contactFields' => $this->customerMapper->getContactFieldsToUpdate($websiteId),
        ];
        $customFieldIds = $this->config->getCustomFieldIds();
        if ($customFieldIds !== []) {
            $payload['customFieldsIDs'] = $customFieldIds;
        }

        $response = $this->apiClient->contactsBulkUpdate($payload);
        if (!empty($response['failedContacts'])) {
            $this->logger->warning(sprintf(
                'Yespo CDP: contact for customer #%d was rejected: %s',
                $customerId,
                substr((string) $this->serializer->serialize($response['failedContacts']), 0, 1000)
            ));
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

        if (!$this->config->isEnabledRaw()) {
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
            if ($e instanceof ApiException && $this->isContactNotFound($e)) {
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                $this->logger->info(sprintf(
                    'Yespo CDP: contact for customer #%d is not in Yespo, nothing to delete.',
                    $customerId
                ));
                return;
            }
            $this->handleFailure(self::TOPIC_DELETE, $payload, $retryId, $e, EventCode::DELETE_CONTACT_FAILED, $customerId);
        }
    }

    /**
     * @param ApiException $e
     * @return bool
     */
    private function isContactNotFound(ApiException $e): bool
    {
        return $e->getCode() === 400 && str_contains($e->getMessage(), 'was not found');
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
                RetryQueue::PROFILE_REALTIME,
                $e instanceof ApiException ? $e->getRetryAfter() : 0
            );
            return;
        }

        unset($payload['_retry_id']);
        $this->retryQueue->createFirstFailure(
            $topic,
            $payload,
            RetryQueue::PROFILE_REALTIME,
            $e instanceof ApiException ? $e->getRetryAfter() : 0
        );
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

        if (!$this->config->isContactsImportCompleteRaw() || !$this->config->isOrdersImportCompleteRaw()) {
            $this->dataSyncState->save([
                'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
                'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
                'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
            ]);
        }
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
        try {
            /** @var array<string, mixed> */
            return (array) $this->serializer->unserialize($message);
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning('Yespo CDP: skipped a queue message that could not be read: ' . $e->getMessage());

            return [];
        }
    }
}
