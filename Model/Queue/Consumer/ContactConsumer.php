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
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\DeleteEraseRateLimiter;
use Yespo\Cdp\Model\Contact\FailedContactsExtractor;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\InactiveMessageHolder;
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
    private const DUPLICATED_REQUEST_RETRY_SECONDS = 60;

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
     * @param InactiveMessageHolder $messageHolder
     * @param FailedContactsExtractor $failedContactsExtractor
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
        private readonly DataSyncState $dataSyncState,
        private readonly InactiveMessageHolder $messageHolder,
        private readonly FailedContactsExtractor $failedContactsExtractor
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

        if (!$this->messageHolder->isActive()) {
            $this->messageHolder->holdCustomer($customerId, !empty($payload['reset_absent']));
            $this->dropRetry($retryId);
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
                $this->retryDuplicatedRequest($payload, $retryId, $customerId);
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

        $response       = $this->apiClient->contactsBulkUpdate($payload);
        $failedContacts = $this->failedContactsExtractor->extract($response);
        if ($failedContacts !== []) {
            $this->logger->warning(sprintf(
                'Yespo CDP: contact for customer #%d was rejected: %s',
                $customerId,
                $this->config->isDebugEnabled()
                    ? substr((string) $this->serializer->serialize($failedContacts), 0, 1000)
                    : $this->failedContactsExtractor->describeErrors($failedContacts)
            ));
        }
    }

    /**
     * A 409 may hide a newer change, so it is sent once more.
     *
     * @param array<string, mixed> $payload
     * @param int|null $retryId
     * @param int $customerId
     * @return void
     */
    private function retryDuplicatedRequest(array $payload, ?int $retryId, int $customerId): void
    {
        if ($retryId !== null) {
            $this->retryQueue->delete($retryId);
            $this->logger->info(sprintf(
                'Yespo CDP: contact for customer #%d was already sent within the last minute (HTTP 409), nothing to do.',
                $customerId
            ));
            return;
        }

        unset($payload['_retry_id']);
        $this->retryQueue->createFirstFailure(
            'yespo.contact.sync',
            $payload,
            RetryQueue::PROFILE_REALTIME,
            self::DUPLICATED_REQUEST_RETRY_SECONDS
        );
        $this->logger->info(sprintf(
            'Yespo CDP: contact for customer #%d was sent within the last minute (HTTP 409), sending again in a minute.',
            $customerId
        ));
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

        if (!$this->messageHolder->isActive()) {
            $this->messageHolder->holdDelete($customerId, $erase, (int) ($payload['storeId'] ?? 0));
            $this->dropRetry($retryId);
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
            if ($erase && $e instanceof ApiException && ($e->getCode() === 0 || $e->getCode() >= 500)) {
                $this->deleteEraseRateLimiter->releaseSlot();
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
        return $e->getCode() === 400 && str_contains($this->apiClient->getLastResponseBody(), 'was not found');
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

        $delaySeconds = $this->deleteEraseRateLimiter->secondsUntilNextSlot();
        if ($retryId !== null) {
            $this->retryQueue->postpone($retryId, $delaySeconds);
            return;
        }

        unset($payload['_retry_id']);
        $this->retryQueue->createDeferred(self::TOPIC_DELETE, $payload, $delaySeconds);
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
            $this->park($topic, $payload, $customerId);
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
            $exhausted = $this->retryQueue->recordAttemptFailure(
                $retryId,
                $eventCode,
                ThrowableFormatter::describeForRemote($e),
                ['customerId' => $customerId],
                RetryQueue::PROFILE_REALTIME,
                $e instanceof ApiException ? $e->getRetryAfter() : 0
            );
            if ($exhausted) {
                $this->park($topic, $payload, $customerId);
            }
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
     * @param string $topic
     * @param array<string, mixed> $payload
     * @param int $customerId
     * @return void
     */
    private function park(string $topic, array $payload, int $customerId): void
    {
        if ($topic === self::TOPIC_DELETE) {
            $this->messageHolder->holdDelete(
                $customerId,
                (bool) ($payload['erase'] ?? true),
                (int) ($payload['storeId'] ?? 0)
            );
            return;
        }
        $this->messageHolder->parkCustomer($customerId, !empty($payload['reset_absent']));
    }

    /**
     * @param string $eventCode
     * @param int $customerId
     * @return void
     */
    private function markInvalidKey(string $eventCode, int $customerId): void
    {
        if ($this->config->getContactsErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY
            || $this->config->getOrdersErrorTypeRaw() === Config::CONTACTS_ERROR_TYPE_INVALID_KEY
        ) {
            return;
        }

        $this->dataSyncState->markActiveRowInvalidKey();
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
