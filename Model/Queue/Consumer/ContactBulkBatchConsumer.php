<?php
/**
 * Copyright © Yespo CDP. All rights reserved.
 */

declare(strict_types=1);

namespace Yespo\Cdp\Model\Queue\Consumer;

use Yespo\Cdp\Exception\ApiException;
use Yespo\Cdp\Logger\Logger;
use Yespo\Cdp\Logger\ThrowableFormatter;
use Yespo\Cdp\Model\Api\ApiClient;
use Yespo\Cdp\Model\Config;
use Yespo\Cdp\Model\Contact\AddressBatchLoader;
use Yespo\Cdp\Model\Contact\BulkSessionTracker;
use Yespo\Cdp\Model\Contact\CustomerMapper;
use Yespo\Cdp\Model\Contact\DataSyncState;
use Yespo\Cdp\Model\Logging\EventCode;
use Yespo\Cdp\Model\Logging\MonitoringLogger;
use Yespo\Cdp\Model\Queue\Publisher;
use Yespo\Cdp\Model\Queue\RetryQueue;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer\CollectionFactory as CustomerCollectionFactory;
use Magento\Framework\Serialize\SerializerInterface;

/**
 * Class ContactBulkBatchConsumer
 * @package Yespo\Cdp\Model\Queue\Consumer
 */
class ContactBulkBatchConsumer
{
    private const TOPIC = 'yespo.contact.bulk_batch';

    /**
     * ContactBulkBatchConsumer constructor.
     * @param SerializerInterface $serializer
     * @param CustomerCollectionFactory $customerCollectionFactory
     * @param AddressBatchLoader $addressBatchLoader
     * @param CustomerMapper $customerMapper
     * @param ApiClient $apiClient
     * @param Config $config
     * @param DataSyncState $dataSyncState
     * @param BulkSessionTracker $bulkSessionTracker
     * @param Publisher $publisher
     * @param RetryQueue $retryQueue
     * @param MonitoringLogger $monitoringLogger
     * @param Logger $logger
     */
    public function __construct(
        private readonly SerializerInterface $serializer,
        private readonly CustomerCollectionFactory $customerCollectionFactory,
        private readonly AddressBatchLoader $addressBatchLoader,
        private readonly CustomerMapper $customerMapper,
        private readonly ApiClient $apiClient,
        private readonly Config $config,
        private readonly DataSyncState $dataSyncState,
        private readonly BulkSessionTracker $bulkSessionTracker,
        private readonly Publisher $publisher,
        private readonly RetryQueue $retryQueue,
        private readonly MonitoringLogger $monitoringLogger,
        private readonly Logger $logger
    ) {
    }

    /**
     * @param string $message
     * @return void
     */
    public function processBatch(string $message): void
    {
        if (!$this->config->isDataSyncEnabledRaw()) {
            $this->logger->info('Yespo CDP: skipping contact bulk batch -- data sync is disabled.');
            return;
        }

        /** @var array<string, mixed> $payload */
        $payload = (array) $this->serializer->unserialize($message);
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

        try {
            $this->processBatchInternal($batch, $runId, $retryId);
        } catch (\Throwable $e) {
            $described = ThrowableFormatter::describe($e);
            $this->logger->error(sprintf('Yespo CDP: contact bulk batch #%d failed: %s', $batch, $described));
            $this->dataSyncState->save([
                'contacts_row_state' => Config::DATA_SYNC_STATE_ERROR,
                'data_sync_state'    => Config::DATA_SYNC_STATE_ERROR,
                'contacts_error_type' => Config::CONTACTS_ERROR_TYPE_BATCH,
            ]);
            $this->monitoringLogger->logError(
                EventCode::SEND_CONTACTS_BULK_FAILED,
                $described,
                $this->monitoringLogger->buildData(['batch' => $batch])
            );
        }
    }

    /**
     * @param int $batch
     * @param int|null $runId
     * @param int|null $retryId
     * @return void
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    private function processBatchInternal(int $batch, ?int $runId, ?int $retryId): void
    {
        $websiteId = $this->config->getConnectedWebsiteId();
        if ($websiteId === null) {
            $this->logger->warning(sprintf(
                'Yespo CDP: skipping contact bulk batch #%d -- no connected website configured.',
                $batch
            ));
            return;
        }

        $addressAttributeCode = $this->config->getAddressType() === Config::ADDRESS_TYPE_SHIPPING
            ? 'default_shipping'
            : 'default_billing';

        $collection = $this->customerCollectionFactory->create();
        $collection->addAttributeToSelect(['firstname', 'lastname', 'email', $addressAttributeCode]);
        $collection->addFieldToFilter('website_id', $websiteId);

        $batchSize = $this->config->getContactsBulkBatchSize();
        $offset    = ($batch - 1) * $batchSize;
        if ($offset >= (int) $collection->getSize()) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->dataSyncState->saveProgress(['contacts_all_batches_dispatched' => '1']);
            $this->logger->info(sprintf(
                'Yespo CDP: all contact bulk batches dispatched (last checked at batch #%d, offset %d >= %d).',
                $batch,
                $offset,
                $collection->getSize()
            ));
            return;
        }

        $collection->setPageSize($batchSize);
        $collection->setCurPage($batch);

        /** @var list<Customer> $pageCustomers */
        $pageCustomers = [];
        foreach ($collection as $customer) {
            $pageCustomers[] = $customer;
        }
        if ($pageCustomers === []) {
            if ($retryId !== null) {
                $this->retryQueue->delete($retryId);
            }
            $this->dataSyncState->saveProgress(['contacts_all_batches_dispatched' => '1']);
            $this->logger->info(sprintf(
                'Yespo CDP: all contact bulk batches dispatched (batch #%d returned no customers).',
                $batch
            ));
            return;
        }

        $defaultAddresses = $this->addressBatchLoader->loadDefaultAddress($pageCustomers, $addressAttributeCode);
        $customFieldIds   = $this->config->getCustomFieldIds();
        $groupNames       = $this->config->getSubscriptionGroupNames();
        $eventKeyForNew   = $this->config->getEventKeyForNewContacts();

        $contacts = [];
        foreach ($pageCustomers as $customer) {
            $contacts[] = $this->customerMapper->map(
                $customer,
                $defaultAddresses[(int) $customer->getId()] ?? null
            );
        }

        $payload = ['contacts' => $contacts, 'dedupeOn' => 'externalCustomerId'];
        if ($customFieldIds !== []) {
            $payload['customFieldsIDs'] = $customFieldIds;
        }
        if ($groupNames !== []) {
            $payload['groupNames'] = $groupNames;
        }
        if ($eventKeyForNew !== '') {
            $payload['eventKeyForNewContacts'] = $eventKeyForNew;
        }

        $result = $this->postBatch($payload, $batch, count($contacts), $runId, $retryId);
        if ($result === null) {
            return;
        }

        $sessionId   = $result['sessionId'];
        $failedCount = $result['failedCount'];

        if ($sessionId !== null) {
            $this->bulkSessionTracker->create($batch, $sessionId, count($contacts) - $failedCount);
        }

        $progress = [
            'contacts_next_batch'   => (string) ($batch + 1),
            'contacts_synchronized' => (string) ($this->config->getContactsSynchronized() + count($contacts)),
        ];
        if ($failedCount > 0) {
            $progress['contacts_failed'] = (string) ($this->config->getContactsFailed() + $failedCount);
        }
        $this->dataSyncState->saveProgress($progress);
        $this->logger->info(sprintf(
            'Yespo CDP: dispatched contact bulk batch #%d (%d contacts, %d rejected inline, session %s).',
            $batch,
            count($contacts),
            $failedCount,
            $sessionId ?? 'none'
        ));
        $this->monitoringLogger->logInfo(
            EventCode::SEND_CONTACTS_BULK_SUCCESS,
            $this->monitoringLogger->buildData(['batch' => $batch, 'offset' => count($contacts)])
        );

        if ($this->config->isDataSyncEnabledRaw()
            && ($runId === null || $runId === $this->config->getDataSyncRunId())
        ) {
            $next = ['batch' => $batch + 1];
            if ($runId !== null) {
                $next['run_id'] = $runId;
            }
            $this->publisher->publish(self::TOPIC, $next);
        }
    }

    /**
     * @param array $payload
     * @param int $batch
     * @param int $count
     * @param int|null $runId
     * @param int|null $retryId
     * @return array|null
     */
    private function postBatch(array $payload, int $batch, int $count, ?int $runId, ?int $retryId): ?array
    {
        try {
            $response       = $this->apiClient->contactsBulkUpdate($payload);
            $failedContacts = $this->normalizeFailedContacts($response['failedContacts'] ?? null);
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
                    substr((string) $this->serializer->serialize($failedContacts), 0, 1000)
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
            $this->retryQueue->createFirstFailure(self::TOPIC, $payload, RetryQueue::PROFILE_BULK);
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
            RetryQueue::PROFILE_BULK
        );
        if ($exhausted) {
            $this->handleBatchFailure($e, $batch, $count);
            return;
        }
        $this->logger->info(sprintf(
            'Yespo CDP: contact bulk batch #%d deferred for retry: %s',
            $batch,
            $e->getMessage()
        ));
    }

    /**
     * @param mixed $failedContacts
     * @return list<array<string, mixed>>
     */
    private function normalizeFailedContacts(mixed $failedContacts): array
    {
        if (!is_array($failedContacts) || $failedContacts === []) {
            return [];
        }
        if (isset($failedContacts['error']) || isset($failedContacts['channels'])) {
            return [$failedContacts];
        }
        return array_values($failedContacts);
    }

    /**
     * @param ApiException $e
     * @param int $batch
     * @param int $count
     * @return void
     */
    private function handleBatchFailure(ApiException $e, int $batch, int $count): void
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

        $this->monitoringLogger->logError(
            EventCode::SEND_CONTACTS_BULK_FAILED,
            $e->getMessage(),
            $this->monitoringLogger->buildData(['batch' => $batch, 'count' => $count])
        );
    }
}
