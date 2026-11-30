<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Api\ApiClientInterface;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressBatchLoader;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Contact\FailedContactsExtractor;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\BulkPageCursor;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Sends one batch of the contacts import.
 */
class ContactBulkBatchConsumer
{
    private const TOPIC = 'yespo.contact.bulk_batch';

    /**
     * @param SerializerInterface $serializer
     * @param CustomerCollectionFactory $customerCollectionFactory
     * @param AddressBatchLoader $addressBatchLoader
     * @param CustomerMapper $customerMapper
     * @param ApiClientInterface $apiClient
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param BulkSessionTracker $bulkSessionTracker
     * @param Publisher $publisher
     * @param RetryQueue $retryQueue
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     * @param FailedContactsExtractor $failedContactsExtractor
     * @param BulkPageCursor $pageCursor
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly CustomerCollectionFactory $customerCollectionFactory,
        private readonly AddressBatchLoader $addressBatchLoader,
        private readonly CustomerMapper $customerMapper,
        private readonly ApiClientInterface $apiClient,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly BulkSessionTracker $bulkSessionTracker,
        private readonly Publisher $publisher,
        private readonly RetryQueue $retryQueue,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger,
        private readonly FailedContactsExtractor $failedContactsExtractor,
        private readonly BulkPageCursor $pageCursor
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function processBatch(string $message): void
    {
        $payload = $this->decode($message);
        if (!$this->config->isDataSyncEnabledRaw()) {
            if (isset($payload['_retry_id'])) {
                $this->retryQueue->delete((int) $payload['_retry_id']);
            }
            $this->logger->info('Yespo CDP: skipping contact bulk batch -- data sync is disabled.');
            return;
        }

        $batch   = (int) ($payload['batch'] ?? 0);
        if ($batch <= 0) {
            $this->logger->warning(sprintf(
                'Yespo CDP: skipping contact bulk batch message with invalid batch number: %s',
                $this->serializer->serialize($payload)
            ));
            return;
        }

        $runId   = isset($payload['run_id']) ? (int) $payload['run_id'] : null;
        $retryId = isset($payload['_retry_id']) ? (int) $payload['_retry_id'] : null;
        if ($runId !== null && $runId !== $this->config->getDataSyncRunId()) {
            $this->logger->info(sprintf(
                'Yespo CDP: skipping stale contact bulk batch #%d (run %d, current run %d).',
                $batch,
                $runId,
                $this->config->getDataSyncRunId()
            ));
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            return;
        }

        if ($this->isAlreadyDispatched($batch, $retryId)) {
            return;
        }

        if ($this->config->isPausedRaw()) {
            $this->deferWhilePaused($batch, $runId, $retryId);
            return;
        }

        try {
            $this->processBatchInternal($batch, $runId, $retryId);
        } catch (\Throwable $e) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $described = ThrowableFormatter::describe($e);
            $this->logger->error(sprintf('Yespo CDP: contact bulk batch #%d failed: %s', $batch, $described));
            $this->dataSyncState->save([
                'contacts_row_state' => Config::DATA_SYNC_STATE_ERROR,
                'data_sync_state'    => Config::DATA_SYNC_STATE_ERROR,
                'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
            ]);
            $this->monitoringLogger->logError(
                EventCode::SEND_CONTACTS_BULK_FAILED,
                ThrowableFormatter::describeForRemote($e),
                $this->monitoringLogger->buildData(['batch' => $batch])
            );
        }
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @return void
     * @throws LocalizedException
     */
    private function processBatchInternal(int $batch, ?int $runId, ?int $retryId): void
    {
        $websiteId = $this->config->getConnectedWebsiteIdRaw();
        if ($websiteId === null) {
            $this->logger->warning(sprintf(
                'Yespo CDP: skipping contact bulk batch #%d -- no connected website configured.',
                $batch
            ));
            return;
        }

        $pageCustomers = $this->loadPage($batch, $websiteId, $retryId);
        if ($pageCustomers === null) {
            return;
        }

        $contacts = $this->mapContacts($pageCustomers);
        $payload  = $this->buildPayload(
            $contacts,
            $websiteId,
            $this->config->getCustomFieldIds(),
            $this->config->getSubscriptionGroupNames(),
            $this->config->getEventKeyForNewContacts()
        );

        $result = $this->postBatch($payload, $batch, count($contacts), $runId, $retryId);
        if ($result === null) {
            return;
        }

        if ($this->isRunGone($batch, $runId)) {
            return;
        }

        $lastId = (int) $pageCustomers[array_key_last($pageCustomers)]->getId();
        $this->recordDispatched($batch, count($contacts), $result['sessionId'], $result['failedCount'], $lastId);
        $this->queueNextBatch($batch, $runId);
    }

    /**
     * @param int $batch
     * @param int $websiteId
     * @param int|null $retryId
     * @return list<Customer>|null
     * @throws LocalizedException
     */
    private function loadPage(int $batch, int $websiteId, ?int $retryId): ?array
    {
        $collection = $this->customerCollectionFactory->create();
        $collection->addAttributeToSelect(array_merge(
            $this->customerMapper->getAttributeCodesToSelect($websiteId),
            ['default_billing', 'default_shipping']
        ));
        $customerWebsiteId = $this->config->areCustomersSharedAcrossWebsites() ? null : $websiteId;
        if ($customerWebsiteId !== null) {
            $collection->addFieldToFilter('website_id', $customerWebsiteId);
        }

        $batchSize = $this->config->getContactsRunBatchSize();
        $collection->addFieldToFilter(
            'entity_id',
            ['gt' => $this->pageCursor->contactsAfterId($batch, $customerWebsiteId, $batchSize)]
        );
        $collection->setOrder('entity_id', 'ASC');
        $collection->setPageSize($batchSize);
        $collection->setCurPage(1);

        /** @var list<Customer> $pageCustomers */
        $pageCustomers = [];
        foreach ($collection as $customer) {
            $pageCustomers[] = $customer;
        }
        if ($pageCustomers === []) {
            $this->markAllBatchesDispatched($retryId, sprintf(
                'Yespo CDP: all contact bulk batches dispatched (batch #%d returned no customers).',
                $batch
            ));
            return null;
        }

        return $pageCustomers;
    }

    /**
     * @param list<Customer> $customers
     * @return list<array<string, mixed>>
     */
    private function mapContacts(array $customers): array
    {
        $defaultAddresses = $this->addressBatchLoader->loadDefaultAddress($customers);

        $contacts = [];
        foreach ($customers as $customer) {
            $contacts[] = $this->customerMapper->map(
                $customer,
                $defaultAddresses[(int) $customer->getId()] ?? null
            );
        }

        return $contacts;
    }

    /**
     * @param int $batch
     * @param int $count
     * @param string|null $sessionId
     * @param int $failedCount
     * @param int $lastId
     * @return void
     */
    private function recordDispatched(int $batch, int $count, ?string $sessionId, int $failedCount, int $lastId): void
    {
        if ($sessionId !== null) {
            $this->bulkSessionTracker->create($batch, $sessionId, $count - $failedCount);
        }

        $this->dataSyncState->saveProgress([
            'contacts_next_batch' => (string) ($batch + 1),
            'contacts_last_id'    => (string) $lastId,
        ]);
        $this->dataSyncState->increment([
            'contacts_synchronized' => $count,
            'contacts_failed'       => $failedCount,
        ]);
        $this->logger->info(sprintf(
            'Yespo CDP: dispatched contact bulk batch #%d (%d contacts, %d rejected inline, session %s).',
            $batch,
            $count,
            $failedCount,
            $sessionId ?? 'none'
        ));
        $this->monitoringLogger->logInfo(
            EventCode::SEND_CONTACTS_BULK_SUCCESS,
            $this->monitoringLogger->buildData(['batch' => $batch, 'offset' => $count])
        );
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @return void
     */
    private function queueNextBatch(int $batch, ?int $runId): void
    {
        if (!$this->config->isDataSyncEnabledRaw()
            || ($runId !== null && $runId !== $this->config->getDataSyncRunId())
        ) {
            return;
        }

        $next = ['batch' => $batch + 1];
        if ($runId !== null) {
            $next['run_id'] = $runId;
        }
        $this->publisher->publish(self::TOPIC, $next);
    }

    /**
     * @param int|null $retryId
     * @param string $logMessage
     * @return void
     */
    private function markAllBatchesDispatched(?int $retryId, string $logMessage): void
    {
        if ($retryId !== null) {
            $this->retryQueue->delete($retryId);
        }
        $this->dataSyncState->saveProgress(['contacts_all_batches_dispatched' => '1']);
        $this->logger->info($logMessage);
    }

    /**
     * @param list<array<string, mixed>> $contacts
     * @param int $websiteId
     * @param int[] $customFieldIds
     * @param string[] $groupNames
     * @param string $eventKeyForNew
     * @return array<string, mixed>
     */
    private function buildPayload(
        array $contacts,
        int $websiteId,
        array $customFieldIds,
        array $groupNames,
        string $eventKeyForNew
    ): array {
        $payload = [
            'contacts'      => $contacts,
            'dedupeOn'      => 'externalCustomerId',
            'contactFields' => $this->customerMapper->getContactFieldsToUpdate($websiteId),
        ];
        if ($customFieldIds !== []) {
            $payload['customFieldsIDs'] = $customFieldIds;
        }
        if ($groupNames !== []) {
            $payload['groupNames'] = $groupNames;
        }
        if ($eventKeyForNew !== '') {
            $payload['eventKeyForNewContacts'] = $eventKeyForNew;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param int $batch
     * @param int $count
     * @param int|null $runId
     * @param int|null $retryId
     * @return array{sessionId: string|null, failedCount: int}|null
     */
    private function postBatch(array $payload, int $batch, int $count, ?int $runId, ?int $retryId): ?array
    {
        try {
            $response       = $this->apiClient->contactsBulkUpdate($payload);
            $failedContacts = $this->failedContactsExtractor->extract($response);
            $sessionId      = (string) ($response['asyncSessionId'] ?? '');

            if ($sessionId === '' && $failedContacts === []) {
                throw new ApiException(
                    'Yespo API did not return an asyncSessionId. Response: '
                    . substr((string) $this->serializer->serialize($response), 0, 1000),
                    true
                );
            }

            if ($failedContacts !== []) {
                $this->logger->warning(sprintf(
                    'Yespo CDP: contact bulk batch #%d had %d contact(s) rejected inline: %s',
                    $batch,
                    count($failedContacts),
                    $this->config->isDebugEnabled()
                        ? substr((string) $this->serializer->serialize($failedContacts), 0, 1000)
                        : $this->failedContactsExtractor->describeErrors($failedContacts)
                ));
            }

            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            return [
                'sessionId'   => $sessionId !== '' ? $sessionId : null,
                'failedCount' => count($failedContacts),
            ];
        } catch (ApiException $e) {
            if (!$e->isRetryable()) {
                if ($retryId !== null) {
                    $this->retryQueue->delete($retryId);
                }
                $this->handleBatchFailure($e, $batch, $count);
                return null;
            }
            $this->deferRetry($e, $batch, $runId, $retryId, $count);
            return null;
        }
    }

    /**
     * @param ApiException $e
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @param int $count
     * @return void
     */
    private function deferRetry(ApiException $e, int $batch, ?int $runId, ?int $retryId, int $count): void
    {
        if ($retryId === null) {
            $payload = ['batch' => $batch];
            if ($runId !== null) {
                $payload['run_id'] = $runId;
            }
            $this->retryQueue->createFirstFailure(self::TOPIC, $payload, RetryQueue::PROFILE_BULK, $e->getRetryAfter());
            $this->logger->info(sprintf(
                'Yespo CDP: contact bulk batch #%d deferred for retry: %s',
                $batch,
                $e->getMessage()
            ));
            return;
        }

        $exhausted = $this->retryQueue->recordAttemptFailure(
            $retryId,
            EventCode::SEND_CONTACTS_BULK_FAILED,
            $e->getMessage(),
            ['batch' => $batch, 'count' => $count],
            RetryQueue::PROFILE_BULK,
            $e->getRetryAfter()
        );
        if ($exhausted) {
            $this->handleBatchFailure($e, $batch, $count, false);
            return;
        }
        $this->logger->info(sprintf(
            'Yespo CDP: contact bulk batch #%d deferred for retry: %s',
            $batch,
            $e->getMessage()
        ));
    }

    /**
     * @param ApiException $e
     * @param int $batch
     * @param int $count
     * @param bool $sendMonitoringLog
     * @return void
     */
    private function handleBatchFailure(ApiException $e, int $batch, int $count, bool $sendMonitoringLog = true): void
    {
        $this->logger->error(sprintf(
            'Yespo CDP: contact bulk batch #%d failed: %s',
            $batch,
            $e->getMessage()
        ));

        $errorType = match ($e->getCode()) {
            401     => Config::CONTACTS_ERROR_TYPE_INVALID_KEY,
            400     => Config::CONTACTS_ERROR_TYPE_HTTP_400,
            default => Config::CONTACTS_ERROR_TYPE_BATCH,
        };

        $this->dataSyncState->save([
            'contacts_row_state'  => Config::DATA_SYNC_STATE_ERROR,
            'data_sync_state'     => Config::DATA_SYNC_STATE_ERROR,
            'contacts_error_type' => $errorType,
        ]);

        if ($sendMonitoringLog) {
            $this->monitoringLogger->logError(
                EventCode::SEND_CONTACTS_BULK_FAILED,
                $e->getMessage(),
                $this->monitoringLogger->buildData(['batch' => $batch, 'count' => $count])
            );
        }
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @return void
     */
    private function deferWhilePaused(int $batch, ?int $runId, ?int $retryId): void
    {
        if ($retryId === null) {
            $payload = ['batch' => $batch];
            if ($runId !== null) {
                $payload['run_id'] = $runId;
            }
            $this->retryQueue->createDeferred(self::TOPIC, $payload);
        }
        $this->logger->info(sprintf(
            'Yespo CDP: contact bulk batch #%d deferred - data transfer is paused.',
            $batch
        ));
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @return bool
     */
    private function isRunGone(int $batch, ?int $runId): bool
    {
        if ($this->config->isConnectedRaw()
            && ($runId === null || $runId === $this->config->getDataSyncRunId())
        ) {
            return false;
        }

        $this->logger->info(sprintf(
            'Yespo CDP: contact bulk batch #%d was sent, but the run it belongs to is over - progress not recorded.',
            $batch
        ));

        return true;
    }

    /**
     * @param int $batch
     * @param int|null $retryId
     * @return bool
     */
    private function isAlreadyDispatched(int $batch, ?int $retryId): bool
    {
        if ($batch >= $this->config->getContactsNextBatch()) {
            return false;
        }

        $this->logger->info(sprintf(
            'Yespo CDP: skipping contact bulk batch #%d -- it was already dispatched (next batch #%d).',
            $batch,
            $this->config->getContactsNextBatch()
        ));
        if ($retryId !== null) {
            $this->retryQueue->delete($retryId);
        }

        return true;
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
